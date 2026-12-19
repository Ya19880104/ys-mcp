<?php
/**
 * YS MCP 1.2.0 自我測試：Elementor 官方 abilities 收進 YS MCP 單一入口。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-120.php --user=<管理員>
 * 涵蓋（編號＝測項分組）：
 * 1 REST 通道：路徑有一段是 mcp 或 mcp- 開頭的路由全部方法封鎖（其他 MCP 端點、MCP 代理）；授權頁不能授權；
 *   已存的授權（例：namespace 根）呼叫時也拒絕；/mcpx、/ys-mcp 自己的判斷不變。
 * 2 CLI：wp ys-mcp grant set 遇到封鎖的 ability（mcp-adapter/、filter 加的）拒絕並說明，不寫入；其他照常。
 * 3 elementor/ 的工具回「成功」但頂層 status=error：回 isError、稽核記 error；partial_error 照舊成功；其他命名空間不變（filter 可加）。
 * 4 風險：elementor/ 沒有 annotations、meta.mcp.type=resource 當讀取；Elementor 官方 13 支永遠要核准（只有管理員能核准；第二輪再加 3 支，見 8）；
 *   manage-elements 有 delete、build-composition 用 replace_children、目標是全站區塊（elementor_library 等）→ 破壞性、要核准；
 *   帶 post_id 的寫入先查 edit_post，沒有就拒絕、不開單；授權頁分組「Elementor 官方能力」。
 * 5 授權頁說明只顯示前幾行、可展開全文；tools/list 的說明不截斷。
 * 6 YS 的 elementor 寫入工具遇到比正式版新的待發布內容（自動儲存修訂版）拒絕。
 * 7 單一入口模式（預設關）：開了擋 Elementor／mcp-adapter 的 MCP 端點、MCP 代理、/wp-abilities/…/run；不擋 YS MCP 自己與 Elementor 的 MCP 設定開關。
 * 8 審查第二輪：整數 ID 欄位只收正整數（B1）、annotations 跟說明對不上的覆寫成破壞性（S1）、reorder-classes 永遠要核准與
 *   全站區塊判斷套所有帶文章 ID 的寫入（S2）、publish-document 拒發比正式版舊的自動儲存（S3）、依輸入升級的單只限網站管理員核准
 *   （S4，含預覽警示列寫原因 M6；開單後才升級的舊單重送也擋）、資源當讀取只限 elementor/（M2）、ys_risk_when 跟內建規則取較嚴（M3）、物件結果的 status=error（M4）、
 *   修訂版對回原文（M7）、別人的待發布內容不叫綁定帳號捨棄（M9）。
 * V 文件（guides、README、CHANGELOG 1.2.0 段）。
 * 自建的東西一律帶 ysmcp03 前綴：只在這個程序註冊的假 ability（站上沒有 Elementor 時才註冊 elementor/ 的假工具；有的話那幾項記 SKIP，
 * 交站上實測）、假 REST 路由 /ysmcp03-120/v1/*、代理 ysmcp03-120-agent／ysmcp03-120-cli（含核准單與稽核）、文章 ysmcp03-120 *。
 * single_entry 設定測前記原值、結束時寫回（原本沒有這一列就刪掉）。結束時讀回比對：wp_options 名稱跟測前一樣、沒有留下文章。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（還沒修）新方法不存在時，該項以例外或不符記 FAIL，不會中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConnectAjax;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Server\YSSingleEntry;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\Core\YSRestRoutes;
use YangSheep\MCP\Tools\Core\YSRestTools;
use YangSheep\MCP\Tools\Elementor\YSElementorDocument;
use YangSheep\MCP\Tools\Elementor\YSElementorOfficial;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

$t_fail  = 0;
$t_pass  = 0;
$t_skip  = 0;
$t_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$t_fail, &$t_pass ): void {
	if ( $ok ) {
		++$t_pass;
		echo "PASS  {$label}\n";
	} else {
		++$t_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$t_skipped = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$t_try = static function ( string $label, callable $fn ) use ( $t_check ): void {
	try {
		$r = $fn();
		$t_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$t_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$t_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$t_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb, $wp_current_filter;
$t_exists = static fn( string $n ): bool => function_exists( 'wp_has_ability' ) ? wp_has_ability( $n ) : ( function_exists( 'wp_get_ability' ) && wp_get_ability( $n ) instanceof \WP_Ability );
$t_admin  = get_current_user_id();
$t_agent  = 0;
$t_cli    = 0;
$t_reg    = [];
$t_posts  = [];
$t_temp_type = false;

foreach ( YSAgentRepository::all() as $t_row ) {
	if ( 0 === strpos( (string) $t_row['name'], 'ysmcp03-120' ) ) {
		echo "FAIL  已經有名稱 ysmcp03-120 開頭的代理（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
		exit( 1 );
	}
}
$t_left_sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $wpdb->esc_like( 'ysmcp03-120' ) . '%' ); // phpcs:ignore WordPress.DB
if ( (int) $wpdb->get_var( $t_left_sql ) > 0 ) { // phpcs:ignore WordPress.DB
	echo "FAIL  已經有標題含 ysmcp03-120 的文章（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
$t_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$t_opt_names = (array) $wpdb->get_col( $t_opt_sql ); // phpcs:ignore WordPress.DB
$t_posts_all = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
$t_settings  = YSTableMaker::table( 'settings' );
$t_se_sql    = $wpdb->prepare( "SELECT setting_value FROM {$t_settings} WHERE setting_key = %s", 'single_entry' ); // phpcs:ignore WordPress.DB
$t_se_raw    = $wpdb->get_var( $t_se_sql ); // phpcs:ignore WordPress.DB

$GLOBALS['ysmcp03_120_calls'] = [];
$GLOBALS['ysmcp03_120_ret']   = [];
$t_cat = function_exists( 'wp_get_ability' ) && $t_exists( 'ys-mcp/site-overview' ) ? (string) wp_get_ability( 'ys-mcp/site-overview' )->get_category() : '';

// 假 ability 的定義：elementor/ 的只在站上沒有 Elementor 時註冊（有的話是真的，呼叫會改到資料，那幾項 SKIP）。
$t_long = str_repeat( 'ysmcp03 長說明：這一行是測試 tools/list 不截斷用的。', 120 );
$t_ops  = [
	'type'  => 'array',
	'items' => [
		'type'       => 'object',
		'properties' => [
			'action'     => [
				'type' => 'string',
				'enum' => [ 'update', 'delete', 'move', 'duplicate' ],
			],
			'element_id' => [ 'type' => 'string' ],
		],
		'required'   => [ 'action', 'element_id' ],
	],
];
$t_defs = [
	'elementor/manage-elements'     => [
		'ann'    => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ],
		'desc'   => $t_long,
		'schema' => [
			'type'                 => 'object',
			'properties'           => [
				'post_id'    => [ 'type' => 'integer' ],
				'operations' => $t_ops,
			],
			'required'             => [ 'post_id', 'operations' ],
			'additionalProperties' => false,
		],
	],
	'elementor/build-composition'   => [
		'ann'    => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ],
		'desc'   => 'ysmcp03 假 build-composition。',
		'schema' => [
			'type'                 => 'object',
			'properties'           => [
				'post_id'       => [ 'type' => 'integer' ],
				'xml_structure' => [ 'type' => 'string' ],
				'parent_id'     => [ 'type' => 'string' ],
				'mode'          => [
					'type' => 'string',
					'enum' => [ 'append', 'replace_children' ],
				],
			],
			'required'             => [ 'post_id', 'xml_structure' ],
			'additionalProperties' => false,
		],
	],
	'elementor/publish-document'    => [
		'ann'    => [ 'readonly' => false, 'destructive' => true, 'idempotent' => true ],
		'desc'   => 'ysmcp03 假 publish-document。',
		'schema' => [
			'type'                 => 'object',
			'properties'           => [ 'post_id' => [ 'type' => 'integer' ] ],
			'required'             => [ 'post_id' ],
			'additionalProperties' => false,
		],
	],
	'elementor/update-page-settings' => [
		'ann'    => [ 'readonly' => false, 'destructive' => true, 'idempotent' => false ],
		'desc'   => 'ysmcp03 假 update-page-settings。',
		'schema' => [
			'type'                 => 'object',
			'properties'           => [
				'post_id'  => [ 'type' => 'integer' ],
				'settings' => [ 'type' => 'object' ],
			],
			'required'             => [ 'post_id', 'settings' ],
			'additionalProperties' => false,
		],
	],
	'ysmcp03-120x/status'           => [
		'ann'    => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ],
		'desc'   => 'ysmcp03 假的其他提供者（回 status=error 當資料）。',
		'schema' => [],
	],
	'ysmcp03-120x/blocked'          => [
		'ann'    => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
		'desc'   => 'ysmcp03 假的封鎖 ability（filter 加的）。',
		'schema' => [],
	],
	'ysmcp03-120x/ok'               => [
		'ann'    => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
		'desc'   => 'ysmcp03 假的一般 ability。',
		'schema' => [],
	],
	'mcp-adapter/ysmcp03-120-exec'  => [
		'ann'    => [ 'readonly' => false, 'destructive' => true, 'idempotent' => false ],
		'desc'   => 'ysmcp03 假的 mcp-adapter（能代為執行 ability 的那種）。',
		'schema' => [],
	],
];
$t_real_elementor = $t_exists( 'elementor/manage-elements' ) || $t_exists( 'elementor/build-composition' ) || $t_exists( 'elementor/publish-document' );
if ( '' !== $t_cat && function_exists( 'wp_register_ability' ) ) {
	$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊測試 ability 時模擬 hook 中
	try {
		foreach ( $t_defs as $t_n => $t_def ) {
			if ( $t_exists( $t_n ) ) {
				continue;
			}
			$t_args = [
				'label'               => 'ysmcp03 120 ' . $t_n,
				'description'         => $t_def['desc'],
				'category'            => $t_cat,
				'execute_callback'    => static function ( $input = null ) use ( $t_n ) {
					unset( $input );
					$GLOBALS['ysmcp03_120_calls'][ $t_n ] = (int) ( $GLOBALS['ysmcp03_120_calls'][ $t_n ] ?? 0 ) + 1;
					return $GLOBALS['ysmcp03_120_ret'][ $t_n ] ?? [
						'status'  => 'ok',
						'results' => [],
					];
				},
				'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
				'meta'                => [
					'annotations'  => $t_def['ann'],
					'show_in_rest' => false,
					'mcp'          => [ 'public' => true ],
				],
			];
			if ( [] !== $t_def['schema'] ) {
				$t_args['input_schema'] = $t_def['schema'];
			}
			$t_ab = wp_register_ability( $t_n, $t_args );
			if ( $t_ab instanceof \WP_Ability ) {
				$t_reg[] = $t_n;
			}
		}
	} finally {
		array_pop( $wp_current_filter );
	}
}
$t_has = static fn( string $n ): bool => in_array( $n, $t_reg, true );

// 假 REST 路由（只在這個程序註冊）：mcp、mcp-proxy、mcp-settings、plain。
$t_route_hits = [];
$t_routes     = static function () use ( &$t_route_hits ): void {
	foreach ( [ 'mcp', 'mcp-proxy', 'mcp-settings', 'plain' ] as $t_r ) {
		register_rest_route(
			'ysmcp03-120/v1',
			'/' . $t_r,
			[
				'methods'             => 'GET',
				'callback'            => static function () use ( $t_r, &$t_route_hits ) {
					$t_route_hits[ $t_r ] = (int) ( $t_route_hits[ $t_r ] ?? 0 ) + 1;
					return [ 'ok' => $t_r ];
				},
				'permission_callback' => '__return_true',
			]
		);
	}
};
if ( isset( $GLOBALS['wp_rest_server'] ) && $GLOBALS['wp_rest_server'] instanceof \WP_REST_Server ) {
	$wp_current_filter[] = 'rest_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊測試路由時模擬 hook 中
	try {
		$t_routes();
	} finally {
		array_pop( $wp_current_filter );
	}
} else {
	add_action( 'rest_api_init', $t_routes );
	rest_get_server();
}
YSRestRoutes::reset();

$t_new_post = static function ( array $args ) use ( &$t_posts ): int {
	$id = wp_insert_post( $args + [ 'post_status' => 'draft', 'post_type' => 'page' ], true );
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試文章失敗：' . $id->get_error_message() );
	}
	$t_posts[] = (int) $id;
	return (int) $id;
};
$t_last_audit = static function ( int $agent, string $ability ) use ( $wpdb ): array {
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT result, error_code, message FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d AND ability = %s ORDER BY id DESC LIMIT 1', $agent, $ability ), ARRAY_A ); // phpcs:ignore WordPress.DB
	return is_array( $row ) ? $row : [];
};
$t_count_approvals = static function ( int $agent ) use ( $wpdb ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $agent ) ); // phpcs:ignore WordPress.DB
};
$t_call = static function ( string $ability, array $args ): array {
	$res = YSToolCaller::call( 120, [ 'name' => YSAbilityPolicy::tool_name( $ability ), 'arguments' => $args ] );
	$r   = (array) ( $res['result'] ?? [] );
	return [
		'error'       => true === ( $r['isError'] ?? null ),
		'code'        => (string) ( $r['structuredContent']['code'] ?? '' ),
		'text'        => (string) ( $r['content'][0]['text'] ?? '' ),
		'approval_id' => (int) ( $r['structuredContent']['approval_id'] ?? 0 ),
		'raw'         => $res,
	];
};
// 模擬「我的核准單」的 admin-ajax（YSConnectAjax::approval_decide；wp_die 改成丟例外、輸出收起來）。
$t_ajax_decide = static function ( int $approval_id, string $decision ): array {
	$doing = static fn() => true;
	$die   = static fn() => static function () {
		throw new \RuntimeException( 'ysmcp03-ajax-die' );
	};
	add_filter( 'wp_doing_ajax', $doing, PHP_INT_MAX );
	add_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
	$nonce                   = wp_create_nonce( YSConnectPage::NONCE_ACTION );
	$_POST['nonce']          = $nonce; // phpcs:ignore WordPress.Security.NonceVerification
	$_REQUEST['nonce']       = $nonce; // phpcs:ignore WordPress.Security.NonceVerification
	$_POST['approval_id']    = (string) $approval_id; // phpcs:ignore WordPress.Security.NonceVerification
	$_POST['decision']       = $decision; // phpcs:ignore WordPress.Security.NonceVerification
	ob_start();
	$died  = false;
	$other = null;
	try {
		YSConnectAjax::approval_decide();
	} catch ( \Throwable $e ) {
		if ( 'ysmcp03-ajax-die' === $e->getMessage() ) {
			$died = true;
		} else {
			$other = $e;
		}
	}
	$out = (string) ob_get_clean();
	remove_filter( 'wp_doing_ajax', $doing, PHP_INT_MAX );
	remove_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
	unset( $_POST['nonce'], $_REQUEST['nonce'], $_POST['approval_id'], $_POST['decision'] ); // phpcs:ignore WordPress.Security.NonceVerification
	if ( $other instanceof \Throwable ) {
		throw $other;
	}
	return [
		'died' => $died,
		'json' => json_decode( $out, true ),
		'raw'  => $out,
	];
};

$t_elementor_13 = [ 'manage-classes', 'manage-global-variable', 'manage-default-styles', 'manage-component', 'manage-experiments', 'clear-cache', 'publish-document', 'manage-revisions', 'upload-media', 'request-media-upload', 'enable-agent-ready', 'create-preview-link', 'get-system-info' ];

try {
	// 代理（綁目前的管理員）。
	$t_made = YSAgentRepository::create( [ 'name' => 'ysmcp03-120-agent', 'user_id' => $t_admin ], $t_admin );
	if ( is_wp_error( $t_made ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $t_made->get_error_message() );
	}
	$t_agent = (int) $t_made[0];
	$t_use   = static function ( array $grants, array $routes = [] ) use ( &$t_agent ): void {
		YSGrantRepository::replace( $t_agent, $grants, YSGrantRepository::SET_BY_ADMIN );
		YSGrantRepository::replace_routes( $t_agent, $routes );
		YSRequestContext::set( YSAgentRepository::find( $t_agent ), '127.0.0.1' );
	};

	// ═══════════════ 1. REST 通道 ═══════════════
	$t_try(
		'[1] 路徑有一段是 mcp 或 mcp- 開頭：GET／POST／DELETE 都封鎖，原因講明是其他 MCP 端點或代理、會繞過逐工具授權與核准',
		static function () use ( $t_json ) {
			$bad = [ '/elementor/mcp', '/elementor/v1/mcp-proxy', '/elementor/v1/mcp-media-upload', '/elementor-mcp-composer/v1.0.22/mcp-settings', '/acme/v2/MCP-Bridge/x', '/acme/mcp/' ];
			$got = [];
			foreach ( $bad as $route ) {
				foreach ( [ 'GET', 'POST', 'DELETE' ] as $m ) {
					$got[ $m . ' ' . $route ] = YSRestRoutes::blocked( $route, $m );
				}
			}
			$hard = YSRestRoutes::hard_blocked( '/elementor/v1/mcp-proxy' );
			$ok   = [] === array_filter( $got, static fn( $why ) => '' === $why )
				&& false !== strpos( $hard, 'MCP' ) && false !== strpos( $hard, '代理' ) && false !== strpos( $hard, '逐工具' ) && false !== strpos( $hard, '核准' );
			return $ok ? true : $t_json( [ $got, $hard ] );
		}
	);
	$t_try(
		'[1] 不誤傷：/mcpx、/acme/v1/xmcp、/elementor/v1/documents、/wp/v2/pages 照舊不封鎖；/ys-mcp/v1/mcp 照舊封鎖（YS MCP 自己的原因）',
		static function () use ( $t_json ) {
			$got = [
				'mcpx'  => YSRestRoutes::blocked( '/mcpx/v1/x', 'GET' ),
				'xmcp'  => YSRestRoutes::blocked( '/acme/v1/xmcp', 'GET' ),
				'docs'  => YSRestRoutes::blocked( '/elementor/v1/documents', 'GET' ),
				'pages' => YSRestRoutes::blocked( '/wp/v2/pages', 'GET' ),
				'own'   => YSRestRoutes::blocked( '/ys-mcp/v1/mcp', 'GET' ),
			];
			$ok = '' === $got['mcpx'] && '' === $got['xmcp'] && '' === $got['docs'] && '' === $got['pages'] && false !== strpos( $got['own'], 'YS MCP 自己' );
			return $ok ? true : $t_json( $got );
		}
	);
	$t_try(
		'[1] 授權頁不能授權：grantable() 對假路由 /ysmcp03-120/v1/mcp-proxy 回 ys_mcp_route_blocked；namespace 根照樣可以授權',
		static function () use ( $t_json ) {
			$a = YSRestRoutes::grantable( 'GET', '/ysmcp03-120/v1/mcp-proxy' );
			$b = YSRestRoutes::grantable( 'GET', '/ysmcp03-120/v1/mcp' );
			$c = YSRestRoutes::grantable( 'GET', '/ysmcp03-120/v1' );
			$ok = is_wp_error( $a ) && 'ys_mcp_route_blocked' === $a->get_error_code() && is_wp_error( $b ) && 'ys_mcp_route_blocked' === $b->get_error_code() && true === $c;
			return $ok ? true : $t_json( [ $a, $b, $c ] );
		}
	);
	$t_try(
		'[1] 已存的授權（namespace 根 GET /ysmcp03-120/v1）呼叫 mcp-proxy、mcp 時拒絕 ys_mcp_rest_blocked；一般路由照常',
		static function () use ( $t_use, $t_json ) {
			$t_use( [], [ 'GET /ysmcp03-120/v1' => 'auto' ] );
			$a  = YSRestTools::plan( [ 'method' => 'GET', 'path' => '/ysmcp03-120/v1/mcp-proxy' ] );
			$b  = YSRestTools::plan( [ 'method' => 'GET', 'path' => '/ysmcp03-120/v1/mcp' ] );
			$c  = YSRestTools::plan( [ 'method' => 'GET', 'path' => '/ysmcp03-120/v1/plain' ] );
			$ok = is_wp_error( $a ) && 'ys_mcp_rest_blocked' === $a->get_error_code() && is_wp_error( $b ) && 'ys_mcp_rest_blocked' === $b->get_error_code() && is_array( $c );
			return $ok ? true : $t_json( [ $a, $b, is_array( $c ) ? $c['template'] : $c ] );
		}
	);
	$t_try(
		'[1] 授權頁的列：mcp-proxy、mcp-settings 三個方法都是 blocked 狀態；plain 照樣可以選',
		static function () use ( $t_json ) {
			$groups = YSRestRoutes::admin_groups( [] );
			$rows   = [];
			foreach ( $groups as $group ) {
				foreach ( (array) ( $group['rows'] ?? [] ) as $row ) {
					$prefix = (string) ( $row['prefix'] ?? '' );
					if ( 0 === strpos( $prefix, '/ysmcp03-120/v1/' ) ) {
						$rows[ $prefix ] = $row;
					}
				}
			}
			$state = static function ( $row ): string {
				$out = [];
				foreach ( (array) ( $row['cells'] ?? [] ) as $cat => $cell ) {
					$out[] = $cat . '=' . (string) ( is_array( $cell ) ? ( $cell['state'] ?? '' ) : $cell );
				}
				return implode( ',', $out );
			};
			$proxy  = isset( $rows['/ysmcp03-120/v1/mcp-proxy'] ) ? $state( $rows['/ysmcp03-120/v1/mcp-proxy'] ) : 'missing';
			$plain  = isset( $rows['/ysmcp03-120/v1/plain'] ) ? $state( $rows['/ysmcp03-120/v1/plain'] ) : 'missing';
			$ok     = false !== strpos( $proxy, 'GET=blocked' ) && false === strpos( $proxy, 'select' ) && false !== strpos( $plain, 'GET=select' );
			return $ok ? true : $t_json( [ $proxy, $plain ] );
		}
	);

	// ═══════════════ 2. CLI ═══════════════
	$t_try(
		'[2] wp ys-mcp grant set：mcp-adapter/ 與 filter 封鎖的 ability 不寫入（說明封鎖原因），其他照常寫入',
		static function () use ( $t_has, $t_json, $t_admin, &$t_cli ) {
			if ( ! $t_has( 'mcp-adapter/ysmcp03-120-exec' ) || ! $t_has( 'ysmcp03-120x/blocked' ) || ! $t_has( 'ysmcp03-120x/ok' ) ) {
				return '註冊不了測試用的 ability';
			}
			if ( ! class_exists( '\WP_CLI' ) ) {
				return '不是在 WP-CLI 裡跑';
			}
			$made = YSAgentRepository::create( [ 'name' => 'ysmcp03-120-cli', 'user_id' => $t_admin ], $t_admin );
			if ( is_wp_error( $made ) ) {
				return '建立 CLI 測試代理失敗';
			}
			$t_cli  = (int) $made[0];
			$filter = static fn( $list ) => array_merge( (array) $list, [ 'ysmcp03-120x/blocked' ] );
			add_filter( 'ys_mcp_blocked_abilities', $filter );
			try {
				$reason = YSAbilityPolicy::blocked_reason( 'mcp-adapter/ysmcp03-120-exec' );
				$other  = YSAbilityPolicy::blocked_reason( 'ysmcp03-120x/blocked' );
				$none   = YSAbilityPolicy::blocked_reason( 'ysmcp03-120x/ok' );
				ob_start();
				( new \YangSheep\MCP\Cli\YSMcpCommand() )->grant( [ 'set', (string) $t_cli, 'mcp-adapter/ysmcp03-120-exec', 'ysmcp03-120x/blocked', 'ysmcp03-120x/ok' ], [] );
				ob_end_clean();
			} finally {
				remove_filter( 'ys_mcp_blocked_abilities', $filter );
			}
			$saved = YSGrantRepository::for_agent( $t_cli );
			$ok    = ! isset( $saved['mcp-adapter/ysmcp03-120-exec'] ) && ! isset( $saved['ysmcp03-120x/blocked'] ) && isset( $saved['ysmcp03-120x/ok'] )
				&& false !== strpos( $reason, '封鎖' ) && false !== strpos( $reason, '核准' ) && '' !== $other && '' === $none;
			return $ok ? true : $t_json( [ $saved, $reason, $other, $none ] );
		}
	);

	// ═══════════════ 3. status=error ═══════════════
	$t_page = $t_new_post( [ 'post_title' => 'ysmcp03-120 頁面' ] );
	if ( $t_real_elementor || ! $t_has( 'elementor/manage-elements' ) || ! $t_has( 'elementor/build-composition' ) || ! $t_has( 'elementor/publish-document' ) ) {
		$t_skipped( '[3][4] 呼叫流程（假 elementor/ 工具）', $t_real_elementor ? '站上有真的 Elementor abilities，交站上實測' : '註冊不了測試用的 ability' );
	} else {
		$t_grants = [
			'elementor/manage-elements'   => 'auto',
			'elementor/build-composition' => 'auto',
			'elementor/publish-document'  => 'approval',
			'ysmcp03-120x/status'         => 'auto',
		];
		$t_try(
			'[3] elementor/ 回頂層 status=error：isError=true、代碼 tool_reported_error、訊息列出失敗項目、稽核記 error',
			static function () use ( $t_use, $t_grants, $t_call, $t_last_audit, &$t_agent, $t_page, $t_json ) {
				$t_use( $t_grants );
				$GLOBALS['ysmcp03_120_ret']['elementor/manage-elements'] = [
					'status'  => 'error',
					'results' => [
						[
							'index'   => 0,
							'action'  => 'update',
							'status'  => 'error',
							'code'    => 'element_not_found',
							'message' => 'Element ysmcp03x was not found.',
						],
					],
				];
				try {
					$r = $t_call( 'elementor/manage-elements', [ 'post_id' => $t_page, 'operations' => [ [ 'action' => 'update', 'element_id' => 'ysmcp03x' ] ] ] );
				} finally {
					unset( $GLOBALS['ysmcp03_120_ret']['elementor/manage-elements'] );
				}
				$audit = $t_last_audit( $t_agent, 'elementor/manage-elements' );
				$ok    = $r['error'] && 'tool_reported_error' === $r['code'] && false !== strpos( $r['text'], 'element_not_found' )
					&& 'error' === ( $audit['result'] ?? '' ) && 'tool_reported_error' === ( $audit['error_code'] ?? '' );
				return $ok ? true : $t_json( [ $r['code'], $r['text'], $audit ] );
			}
		);
		$t_try(
			'[3] partial_error（有一部分已存）照舊成功、稽核記 success 並註明部分失敗；其他命名空間回 status=error 照舊成功；filter 加了命名空間就算失敗',
			static function () use ( $t_use, $t_grants, $t_call, $t_last_audit, &$t_agent, $t_page, $t_json ) {
				$t_use( $t_grants );
				$GLOBALS['ysmcp03_120_ret']['elementor/manage-elements'] = [
					'status'  => 'partial_error',
					'results' => [
						[ 'index' => 0, 'action' => 'update', 'status' => 'ok' ],
						[ 'index' => 1, 'action' => 'update', 'status' => 'error', 'code' => 'x', 'message' => 'y' ],
					],
				];
				$GLOBALS['ysmcp03_120_ret']['ysmcp03-120x/status']       = [ 'status' => 'error' ];
				$filter = static fn( $list ) => array_merge( (array) $list, [ 'ysmcp03-120x/' ] );
				try {
					$a  = $t_call( 'elementor/manage-elements', [ 'post_id' => $t_page, 'operations' => [ [ 'action' => 'update', 'element_id' => 'a' ], [ 'action' => 'update', 'element_id' => 'b' ] ] ] );
					$aa = $t_last_audit( $t_agent, 'elementor/manage-elements' );
					$b  = $t_call( 'ysmcp03-120x/status', [] );
					add_filter( 'ys_mcp_status_error_namespaces', $filter );
					$c = $t_call( 'ysmcp03-120x/status', [] );
				} finally {
					remove_filter( 'ys_mcp_status_error_namespaces', $filter );
					unset( $GLOBALS['ysmcp03_120_ret']['elementor/manage-elements'], $GLOBALS['ysmcp03_120_ret']['ysmcp03-120x/status'] );
				}
				$ok = ! $a['error'] && 'success' === ( $aa['result'] ?? '' ) && false !== strpos( (string) ( $aa['message'] ?? '' ), 'partial_error' )
					&& ! $b['error'] && $c['error'] && 'tool_reported_error' === $c['code'];
				return $ok ? true : $t_json( [ $a['error'], $aa, $b['error'], $c['code'] ] );
			}
		);

		// ═══════════════ 4. 依輸入升級風險、edit_post 先查、永遠要核准 ═══════════════
		$t_try(
			'[4] manage-elements：一般 update 自動執行；operations 有 delete → 破壞性、開核准單、沒有執行',
			static function () use ( $t_use, $t_grants, $t_call, $t_page, $t_json, $wpdb, &$t_agent ) {
				$t_use( $t_grants );
				$before = (int) ( $GLOBALS['ysmcp03_120_calls']['elementor/manage-elements'] ?? 0 );
				$a      = $t_call( 'elementor/manage-elements', [ 'post_id' => $t_page, 'operations' => [ [ 'action' => 'update', 'element_id' => 'a' ] ] ] );
				$mid    = (int) ( $GLOBALS['ysmcp03_120_calls']['elementor/manage-elements'] ?? 0 );
				$b      = $t_call( 'elementor/manage-elements', [ 'post_id' => $t_page, 'operations' => [ [ 'action' => 'update', 'element_id' => 'a' ], [ 'action' => 'delete', 'element_id' => 'b' ] ] ] );
				$after  = (int) ( $GLOBALS['ysmcp03_120_calls']['elementor/manage-elements'] ?? 0 );
				$risk   = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT risk FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d AND ability = %s ORDER BY id DESC LIMIT 1', $t_agent, 'elementor/manage-elements' ) ); // phpcs:ignore WordPress.DB
				$ok     = ! $a['error'] && $mid === $before + 1 && $b['error'] && 'approval_required' === $b['code'] && $after === $mid && 'destructive' === $risk;
				return $ok ? true : $t_json( [ $a['error'], $a['text'], $b['code'], $b['text'], $before, $mid, $after, $risk ] );
			}
		);
		$t_try(
			'[4] build-composition：mode=append 自動執行；mode=replace_children → 開核准單、沒有執行',
			static function () use ( $t_use, $t_grants, $t_call, $t_page, $t_json ) {
				$t_use( $t_grants );
				$GLOBALS['ysmcp03_120_ret']['elementor/build-composition'] = [ 'success' => true ];
				try {
					$before = (int) ( $GLOBALS['ysmcp03_120_calls']['elementor/build-composition'] ?? 0 );
					$a      = $t_call( 'elementor/build-composition', [ 'post_id' => $t_page, 'xml_structure' => '<e-heading/>', 'mode' => 'append' ] );
					$mid    = (int) ( $GLOBALS['ysmcp03_120_calls']['elementor/build-composition'] ?? 0 );
					$b      = $t_call( 'elementor/build-composition', [ 'post_id' => $t_page, 'xml_structure' => '<e-heading/>', 'mode' => 'replace_children', 'parent_id' => 'p1' ] );
					$after  = (int) ( $GLOBALS['ysmcp03_120_calls']['elementor/build-composition'] ?? 0 );
				} finally {
					unset( $GLOBALS['ysmcp03_120_ret']['elementor/build-composition'] );
				}
				$ok = ! $a['error'] && $mid === $before + 1 && $b['error'] && 'approval_required' === $b['code'] && $after === $mid;
				return $ok ? true : $t_json( [ $a['text'], $b['code'], $b['text'], $before, $mid, $after ] );
			}
		);
		$t_try(
			'[4] tools/list：manage-elements 的說明完整（不截斷）並寫出依輸入要核准的條件；inputSchema 有 _ys_approval_id',
			static function () use ( $t_use, $t_grants, $t_long, $t_json ) {
				$t_use( $t_grants );
				$tool = null;
				foreach ( YSToolCatalog::list_tools() as $t ) {
					if ( YSAbilityPolicy::tool_name( 'elementor/manage-elements' ) === $t['name'] ) {
						$tool = $t;
					}
				}
				if ( null === $tool ) {
					return 'tools/list 沒有 manage-elements';
				}
				$desc = (string) $tool['description'];
				$ok   = false !== strpos( $desc, $t_long ) && false !== strpos( $desc, 'delete' ) && false !== strpos( $desc, '全站' )
					&& isset( $tool['inputSchema']['properties'][ YSToolCatalog::APPROVAL_ARG ] );
				return $ok ? true : $t_json( [ mb_strlen( $desc ), mb_substr( $desc, -300 ), array_keys( (array) ( $tool['inputSchema']['properties'] ?? [] ) ) ] );
			}
		);
		$t_try(
			'[4] publish-document：一律要核准、只有網站管理員能核准（訊息指向 MCP 主控台的核准單）',
			static function () use ( $t_use, $t_grants, $t_call, $t_page, $t_json, $t_admin ) {
				$t_use( $t_grants );
				$r  = $t_call( 'elementor/publish-document', [ 'post_id' => $t_page ] );
				$ok = $r['error'] && 'approval_required' === $r['code'] && false !== strpos( $r['text'], '「MCP 主控台 → 核准單」' ) && false === strpos( $r['text'], '核准佇列' ) && false !== strpos( $r['text'], '只有網站管理員' )
					&& YSApprovalRules::admin_only_ability( 'elementor/publish-document' ) && ! YSApprovalRules::can_self_approve_ability( $t_admin, 'elementor/publish-document' );
				return $ok ? true : $t_json( [ $r['code'], $r['text'] ] );
			}
		);
		$t_try(
			'[4] 帶 post_id 的寫入：沒有 edit_post（或文章不存在）直接拒絕 forbidden、不開核准單、不執行（永遠要核准的 publish-document 也一樣）',
			static function () use ( $t_use, $t_grants, $t_call, $t_page, $t_json, $t_count_approvals, &$t_agent ) {
				$t_use( $t_grants );
				$deny   = static function ( $caps, $cap, $uid, $args ) use ( $t_page ) {
					unset( $uid );
					return 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $t_page ? [ 'do_not_allow' ] : $caps;
				};
				$calls  = $GLOBALS['ysmcp03_120_calls'];
				$before = $t_count_approvals( $t_agent );
				add_filter( 'map_meta_cap', $deny, 10, 4 );
				try {
					$a = $t_call( 'elementor/publish-document', [ 'post_id' => $t_page ] );
					$b = $t_call( 'elementor/manage-elements', [ 'post_id' => $t_page, 'operations' => [ [ 'action' => 'delete', 'element_id' => 'b' ] ] ] );
				} finally {
					remove_filter( 'map_meta_cap', $deny, 10 );
				}
				$c     = $t_call( 'elementor/manage-elements', [ 'post_id' => 999999999, 'operations' => [ [ 'action' => 'update', 'element_id' => 'a' ] ] ] );
				$after = $t_count_approvals( $t_agent );
				$ok    = $a['error'] && 'forbidden' === $a['code'] && $b['error'] && 'forbidden' === $b['code'] && $c['error'] && 'forbidden' === $c['code']
					&& false !== strpos( $a['text'], (string) $t_page ) && $before === $after && $calls === $GLOBALS['ysmcp03_120_calls'];
				return $ok ? true : $t_json( [ $a['code'], $a['text'], $b['code'], $c['code'], $c['text'], $before, $after ] );
			}
		);
	}
	$t_try(
		'[4] 資源：elementor/ 沒有 annotations、meta.mcp.type=resource 當讀取；annotations 有寫的照 annotations；沒有 meta.mcp 的照舊當破壞性',
		static function () use ( $t_json ) {
			$null = [ 'readonly' => null, 'destructive' => null, 'idempotent' => null ];
			$got  = [
				'res'      => YSAbilityPolicy::risk_from_meta( 'elementor/global-classes-resource', [ 'annotations' => $null, 'mcp' => [ 'type' => 'resource', 'public' => true ] ] ),
				'res_bare' => YSAbilityPolicy::risk_from_meta( 'elementor/ysmcp03-120-resource', [ 'mcp' => [ 'type' => 'resource' ] ] ),
				'res_dest' => YSAbilityPolicy::risk_from_meta( 'acme/thing', [ 'annotations' => [ 'destructive' => true ], 'mcp' => [ 'type' => 'resource' ] ] ),
				'res_wr'   => YSAbilityPolicy::risk_from_meta( 'acme/thing', [ 'annotations' => [ 'readonly' => false, 'destructive' => false ], 'mcp' => [ 'type' => 'resource' ] ] ),
				'tool'     => YSAbilityPolicy::risk_from_meta( 'acme/thing', [ 'annotations' => $null, 'mcp' => [ 'type' => 'tool' ] ] ),
				'plain'    => YSAbilityPolicy::risk_from_meta( 'acme/thing', [ 'annotations' => $null ] ),
			];
			$want = [
				'res'      => 'read',
				'res_bare' => 'read',
				'res_dest' => 'destructive',
				'res_wr'   => 'write',
				'tool'     => 'destructive',
				'plain'    => 'destructive',
			];
			return $want === $got ? true : $t_json( $got );
		}
	);
	$t_try(
		'[4] Elementor 官方 13 支在 ALWAYS_APPROVAL（只有管理員能核准）；不在清單的 manage-elements 不是',
		static function () use ( $t_elementor_13, $t_json ) {
			$miss = [];
			foreach ( $t_elementor_13 as $n ) {
				if ( ! in_array( 'elementor/' . $n, YSAbilityPolicy::ALWAYS_APPROVAL, true ) || ! YSApprovalRules::admin_only_ability( 'elementor/' . $n ) ) {
					$miss[] = $n;
				}
			}
			return [] === $miss && ! YSAbilityPolicy::is_always_approval_name( 'elementor/manage-elements' ) ? true : $t_json( $miss );
		}
	);
	$t_try(
		'[4] 依輸入升級（純判斷）：delete、replace_children、全站區塊（elementor_library 的頁首）→ 破壞性；一般頁面 update／append → 不升級',
		static function () use ( $t_new_post, $t_page, $t_json, &$t_temp_type ) {
			// 站上沒有 Elementor 時先暫時註冊範本庫的文章類型（只在這個程序，結束時取消），免得其他外掛的存檔 hook 讀不到類型。
			if ( ! post_type_exists( 'elementor_library' ) ) {
				register_post_type( 'elementor_library', [ 'public' => false ] );
				$t_temp_type = true;
			}
			$lib = $t_new_post(
				[
					'post_title'  => 'ysmcp03-120 頁首範本',
					'post_type'   => 'elementor_library',
					'post_status' => 'draft',
				]
			);
			update_post_meta( $lib, '_elementor_template_type', 'header' );
			$got  = [
				'upd'     => YSAbilityPolicy::known_risk_when( 'elementor/manage-elements', [ 'post_id' => $t_page, 'operations' => [ [ 'action' => 'update', 'element_id' => 'a' ] ] ] ),
				'del'     => YSAbilityPolicy::known_risk_when( 'elementor/manage-elements', [ 'post_id' => $t_page, 'operations' => [ [ 'action' => 'move', 'element_id' => 'a' ], [ 'action' => 'DELETE', 'element_id' => 'b' ] ] ] ),
				'append'  => YSAbilityPolicy::known_risk_when( 'elementor/build-composition', [ 'post_id' => $t_page, 'mode' => 'append' ] ),
				'replace' => YSAbilityPolicy::known_risk_when( 'elementor/build-composition', [ 'post_id' => $t_page, 'mode' => 'replace_children' ] ),
				'lib_upd' => YSAbilityPolicy::known_risk_when( 'elementor/manage-elements', [ 'post_id' => $lib, 'operations' => [ [ 'action' => 'update', 'element_id' => 'a' ] ] ] ),
				'lib_app' => YSAbilityPolicy::known_risk_when( 'elementor/build-composition', [ 'post_id' => $lib, 'mode' => 'append' ] ),
				'other'   => YSAbilityPolicy::known_risk_when( 'acme/manage-elements', [ 'operations' => [ [ 'action' => 'delete' ] ] ] ),
				'part'    => YSElementorOfficial::site_part( $lib ),
				'page'    => YSElementorOfficial::site_part( $t_page ),
			];
			$ok = null === $got['upd'] && 'destructive' === $got['del'] && null === $got['append'] && 'destructive' === $got['replace']
				&& 'destructive' === $got['lib_upd'] && 'destructive' === $got['lib_app'] && null === $got['other']
				&& false !== strpos( (string) $got['part'], 'header' ) && '' === $got['page'];
			return $ok ? true : $t_json( $got );
		}
	);
	$t_try(
		'[4] 授權頁分組：elementor/ 在「Elementor 官方能力」（ys-official:elementor），跟本外掛的 Elementor 工具包分開',
		static function () use ( $t_json ) {
			$g   = YSPackRegistry::official_group( 'elementor/manage-elements' );
			$own = YSPackRegistry::category_label( 'ys-mcp-elementor' );
			$ok  = 'ys-official:elementor' === $g && 'Elementor 官方能力' === YSPackRegistry::category_label( $g ) && 'Elementor 官方能力' !== $own
				&& '' === YSPackRegistry::official_group( 'ys-mcp/elementor-page-read' );
			return $ok ? true : $t_json( [ $g, $own ] );
		}
	);

	// ═══════════════ 5. 授權頁說明 ═══════════════
	$t_try(
		'[5] 說明摘要：超過三行或 200 字只留前面（cut=true），短的原樣（cut=false）；模板用摘要＋可展開的全文（既有 ys-mcp-preview），全文放既有的 ys-mcp-pre 捲動框',
		static function () use ( $t_read, $t_json ) {
			$long  = "第一行\n第二行\n第三行\n第四行\n第五行";
			$wide  = str_repeat( '字', 500 );
			$short = '短短的說明。';
			$a     = YSAdminMenu::description_excerpt( $long );
			$b     = YSAdminMenu::description_excerpt( $wide );
			$c     = YSAdminMenu::description_excerpt( $short );
			$tpl   = $t_read( 'templates/partials/grants-table.php' );
			$ok    = true === $a['cut'] && false === strpos( $a['text'], '第四行' ) && false !== strpos( $a['text'], '第三行' )
				&& true === $b['cut'] && mb_strlen( $b['text'] ) <= 201
				&& false === $c['cut'] && $short === $c['text']
				&& false !== strpos( $tpl, 'description_excerpt' ) && false !== strpos( $tpl, 'ys-mcp-preview' ) && false !== strpos( $tpl, 'ys-mcp-pre-wrap' )
				&& false !== strpos( $tpl, '<pre class="ys-mcp-pre">' ); // 全文放既有的捲動框（最高 320px），展開後整列不會拉到上萬像素
			return $ok ? true : $t_json( [ $a, mb_strlen( $b['text'] ), $c ] );
		}
	);

	// ═══════════════ 6. 待發布內容 ═══════════════
	$t_try(
		'[6] prepare_write：有比正式版新的自動儲存（待發布內容）→ elementor_pending_draft（訊息要 AI 先 publish-document 或捨棄）；自動儲存比正式版舊 → 照常',
		static function () use ( $t_new_post, $t_json, $wpdb ) {
			$data = '[{"id":"ysmcp03a","elType":"container","settings":[],"elements":[]}]';
			$live = $t_new_post(
				[
					'post_title'  => 'ysmcp03-120 已發布',
					'post_status' => 'publish',
				]
			);
			update_post_meta( $live, '_elementor_edit_mode', 'builder' );
			update_post_meta( $live, '_elementor_data', wp_slash( $data ) );
			$past = gmdate( 'Y-m-d H:i:s', time() - 600 );
			$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => $past, 'post_modified' => get_date_from_gmt( $past ) ], [ 'ID' => $live ] ); // phpcs:ignore WordPress.DB
			clean_post_cache( $live );
			$input = [
				'post_id'           => $live,
				'expected_hash'     => md5( $data ),
				'expected_modified' => $past,
			];
			$clean = YSElementorDocument::prepare_write( $input, false );
			$auto  = $t_new_post(
				[
					'post_title'  => 'ysmcp03-120 已發布',
					'post_type'   => 'revision',
					'post_status' => 'inherit',
					'post_parent' => $live,
					'post_name'   => $live . '-autosave-v1',
				]
			);
			$staged = YSElementorDocument::prepare_write( $input, false );
			$older  = gmdate( 'Y-m-d H:i:s', time() - 1200 );
			$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => $older, 'post_modified' => get_date_from_gmt( $older ) ], [ 'ID' => $auto ] ); // phpcs:ignore WordPress.DB
			clean_post_cache( $auto );
			$stale = YSElementorDocument::prepare_write( $input, false );
			$ok    = is_array( $clean ) && is_wp_error( $staged ) && 'elementor_pending_draft' === $staged->get_error_code()
				&& false !== strpos( $staged->get_error_message(), 'publish-document' ) && false !== strpos( $staged->get_error_message(), '捨棄' )
				&& is_array( $stale );
			return $ok ? true : $t_json( [ is_wp_error( $clean ) ? $clean->get_error_code() : 'ok', $t_json( $staged ), is_wp_error( $stale ) ? $stale->get_error_code() : 'ok' ] );
		}
	);

	// ═══════════════ 7. 單一入口 ═══════════════
	$t_try(
		'[7] 單一入口要擋的路由（純判斷）：Elementor／mcp-adapter 的 MCP 端點、mcp-proxy、mcp-media-upload、/wp-abilities/…/run；不擋 YS MCP 自己、Elementor 的 MCP 設定開關、ability 清單',
		static function () use ( $t_json ) {
			$yes = [ '/elementor/mcp', '/Elementor/MCP/', '/mcp/mcp-adapter-default-server', '/mcp', '/elementor/v1/mcp-proxy', '/elementor/v1/mcp-proxy/x', '/elementor/v1/mcp-media-upload', '/wp-abilities/v1/abilities/elementor/manage-elements/run', '/wp-abilities/v1/abilities/(?P<name>[a-zA-Z0-9\-\/]+?)/run', '//elementor//mcp' ];
			$no  = [ '/ys-mcp/v1/mcp', '/ys-mcp/v1/oauth/token', '/elementor-mcp-composer/v1.0.22/mcp-settings', '/wp-abilities/v1/abilities', '/wp-abilities/v1/abilities/elementor/manage-elements', '/elementor/v1/documents', '/wp/v2/pages', '/mcpx/v1/x' ];
			$bad = [];
			foreach ( $yes as $r ) {
				if ( ! YSSingleEntry::blocked_route( $r ) ) {
					$bad[] = '該擋沒擋 ' . $r;
				}
			}
			foreach ( $no as $r ) {
				if ( YSSingleEntry::blocked_route( $r ) ) {
					$bad[] = '不該擋 ' . $r;
				}
			}
			return [] === $bad ? true : $t_json( $bad );
		}
	);
	$t_try(
		'[7] 單一入口：預設關；開了 GET /ysmcp03-120/v1/mcp 回 403 ys_mcp_single_entry、沒進回呼；mcp-settings、plain 照常；關了 mcp 照常',
		static function () use ( $t_json, &$t_route_hits ) {
			$default = YSSettings::DEFAULTS['single_entry'] ?? null;
			$hits0   = $t_route_hits;
			YSSettings::set( 'single_entry', 1 );
			$a = rest_do_request( new \WP_REST_Request( 'GET', '/ysmcp03-120/v1/mcp' ) );
			$b = rest_do_request( new \WP_REST_Request( 'GET', '/ysmcp03-120/v1/mcp-settings' ) );
			$c = rest_do_request( new \WP_REST_Request( 'GET', '/ysmcp03-120/v1/plain' ) );
			$hits1 = $t_route_hits;
			YSSettings::set( 'single_entry', 0 );
			$d     = rest_do_request( new \WP_REST_Request( 'GET', '/ysmcp03-120/v1/mcp' ) );
			$ad    = $a->get_data();
			$ok    = 0 === $default && 403 === $a->get_status() && 'ys_mcp_single_entry' === ( $ad['code'] ?? '' ) && ( $hits1['mcp'] ?? 0 ) === ( $hits0['mcp'] ?? 0 )
				&& 200 === $b->get_status() && 200 === $c->get_status() && 200 === $d->get_status();
			return $ok ? true : $t_json( [ $default, $a->get_status(), $ad, $b->get_status(), $c->get_status(), $d->get_status() ] );
		}
	);
	$t_try(
		'[7] 設定頁有單一入口開關與警語（Elementor 編輯器的 Angie／瀏覽器 AI 可能不能用）；儲存設定會收 single_entry',
		static function () use ( $t_read ) {
			$tpl  = $t_read( 'templates/admin/settings.php' );
			$ajax = $t_read( 'src/Admin/YSAdminAjax.php' );
			return false !== strpos( $tpl, 'name="single_entry"' ) && false !== strpos( $tpl, 'Angie' ) && false !== strpos( $ajax, "'single_entry'" )
				&& 1 === YSSettings::sanitize( 'single_entry', '1' ) && 0 === YSSettings::sanitize( 'single_entry', 'x' ) ? true : '設定頁或儲存沒有 single_entry';
		}
	);

	// ═══════════════ 8. 審查第二輪 ═══════════════
	// 共用：頁首範本（elementor_library＋_elementor_template_type=header）與它的一份修訂版。
	if ( ! post_type_exists( 'elementor_library' ) ) {
		register_post_type( 'elementor_library', [ 'public' => false ] );
		$t_temp_type = true;
	}
	$t_hdr = $t_new_post(
		[
			'post_title'  => 'ysmcp03-120 頁首範本（第二輪）',
			'post_type'   => 'elementor_library',
			'post_status' => 'draft',
		]
	);
	update_post_meta( $t_hdr, '_elementor_template_type', 'header' );
	$t_hdr_rev = $t_new_post(
		[
			'post_title'  => 'ysmcp03-120 頁首範本（第二輪）',
			'post_type'   => 'revision',
			'post_status' => 'inherit',
			'post_parent' => $t_hdr,
			'post_name'   => $t_hdr . '-revision-v1',
		]
	);
	$t_ids_schema = [
		'type'       => 'object',
		'properties' => [
			'post_id'       => [ 'type' => 'integer' ],
			'page'          => [ 'type' => 'integer' ],
			'operations'    => [
				'type'  => 'array',
				'items' => [
					'type'       => 'object',
					'properties' => [
						'post_id'       => [ 'type' => 'integer' ],
						'submission_id' => [ 'type' => 'integer' ],
						'element_id'    => [ 'type' => 'string' ],
						'index'         => [ 'type' => [ 'integer', 'null' ] ],
					],
				],
			],
			'component_ids' => [
				'type'  => 'array',
				'items' => [ 'type' => 'integer' ],
			],
		],
	];

	$t_try(
		'[8][B1] id_format_error（純判斷）：elementor/ 非唯讀工具的整數 ID 欄位（post_id、operations[].post_id、submission_id、component_ids[]）不是正整數或純數字字串 → invalid_input；12、"12"、"012" 照常；page、index、字串的 element_id 不管；唯讀工具與其他命名空間不檢查',
		static function () use ( $t_ids_schema, $t_json ) {
			$bad = [];
			foreach ( [ '12.0', 12.0, ' 12', '12 ', '+12', '1.2e1', -12, 0, '0' ] as $v ) {
				$e = YSElementorOfficial::id_format_error( 'elementor/manage-elements', 'write', [ 'post_id' => $v ], $t_ids_schema );
				if ( ! is_wp_error( $e ) || 'invalid_input' !== $e->get_error_code() || false === strpos( $e->get_error_message(), 'post_id' ) ) {
					$bad[] = 'post_id=' . $t_json( $v ) . ' 沒擋';
				}
			}
			$must = [
				'nested' => [ 'operations' => [ [ 'post_id' => 5 ], [ 'post_id' => '5.0' ] ] ],
				'sub'    => [ 'operations' => [ [ 'submission_id' => -3 ] ] ],
				'arr'    => [ 'component_ids' => [ 3, '4e0' ] ],
			];
			foreach ( $must as $k => $in ) {
				if ( ! is_wp_error( YSElementorOfficial::id_format_error( 'elementor/manage-site-parts', 'destructive', $in, $t_ids_schema ) ) ) {
					$bad[] = $k . ' 沒擋';
				}
			}
			$fine = [
				'int'    => [ 'elementor/manage-elements', 'write', [ 'post_id' => 12 ] ],
				'str'    => [ 'elementor/manage-elements', 'write', [ 'post_id' => '12' ] ],
				'zero'   => [ 'elementor/manage-elements', 'write', [ 'post_id' => '012' ] ],
				'page'   => [ 'elementor/manage-elements', 'write', [ 'post_id' => 12, 'page' => '2.0' ] ],
				'elem'   => [ 'elementor/manage-elements', 'write', [ 'operations' => [ [ 'element_id' => 'abc', 'index' => null ] ] ] ],
				'null'   => [ 'elementor/manage-elements', 'write', [ 'post_id' => null ] ],
				'read'   => [ 'elementor/get-page-structure', 'read', [ 'post_id' => '12.0' ] ],
				'other'  => [ 'acme/manage-elements', 'write', [ 'post_id' => '12.0' ] ],
				'arr_ok' => [ 'elementor/manage-component', 'destructive', [ 'component_ids' => [ 3, '4' ] ] ],
			];
			foreach ( $fine as $k => $c ) {
				if ( null !== YSElementorOfficial::id_format_error( $c[0], $c[1], $c[2], $t_ids_schema ) ) {
					$bad[] = $k . ' 誤擋';
				}
			}
			return [] === $bad ? true : implode( '、', $bad );
		}
	);
	$t_try(
		'[8][S1] manage-site-parts、manage-form-submissions：Elementor 標 readonly=true 但說明寫會刪除 → 覆寫成破壞性（只限這兩個名稱）、永遠要核准、只限網站管理員；說明寫出覆寫原因',
		static function () use ( $t_json ) {
			$ro  = [ 'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ], 'mcp' => [ 'public' => true ] ];
			$got = [];
			foreach ( [ 'elementor/manage-site-parts', 'elementor/manage-form-submissions' ] as $n ) {
				$got[ $n ] = [
					'risk'   => YSAbilityPolicy::risk_from_meta( $n, $ro ),
					'always' => YSAbilityPolicy::is_always_approval_name( $n ),
					'admin'  => YSApprovalRules::admin_only_ability( $n ),
					'note'   => YSAbilityPolicy::risk_override_note( $n ),
				];
			}
			$other = YSAbilityPolicy::risk_from_meta( 'acme/manage-site-parts', $ro );
			$ok    = 'read' === $other;
			foreach ( $got as $g ) {
				$ok = $ok && 'destructive' === $g['risk'] && $g['always'] && $g['admin'] && false !== strpos( $g['note'], 'readonly' );
			}
			return $ok ? true : $t_json( [ $got, $other ] );
		}
	);
	$t_try(
		'[8][S1] tools/list 的說明：覆寫成破壞性的工具寫出原因（to_tool）',
		static function () use ( $t_json ) {
			$ab   = new \WP_Ability(
				'elementor/manage-site-parts',
				[
					'label'               => 'ysmcp03 120 site parts',
					'description'         => 'ysmcp03 假 manage-site-parts。',
					'category'            => 'ysmcp03-120',
					'execute_callback'    => '__return_null',
					'permission_callback' => '__return_true',
					'meta'                => [ 'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ] ],
				]
			);
			$tool = YSToolCatalog::to_tool( $ab, YSAbilityPolicy::MODE_APPROVAL, YSAbilityPolicy::risk( $ab ) );
			$desc = (string) $tool['description'];
			return false !== strpos( $desc, YSAbilityPolicy::risk_override_note( 'elementor/manage-site-parts' ) ) && '' !== YSAbilityPolicy::risk_override_note( 'elementor/manage-site-parts' )
				&& true === $tool['annotations']['destructiveHint'] ? true : $t_json( [ mb_substr( $desc, -400 ), $tool['annotations'] ] );
		}
	);
	$t_try(
		'[8][S2] reorder-classes 永遠要核准、只限網站管理員；全站區塊判斷套所有帶文章 ID 的 elementor/ 寫入：update-page-settings、manage-site-parts 的 operations[].post_id、manage-component 的 component_id、manage-revisions 的 revision_id（修訂版先對回原文，M7）',
		static function () use ( $t_hdr, $t_hdr_rev, $t_page, $t_json ) {
			$got  = [
				'reorder'     => YSAbilityPolicy::is_always_approval_name( 'elementor/reorder-classes' ) && YSApprovalRules::admin_only_ability( 'elementor/reorder-classes' ),
				'ups_hdr'     => YSAbilityPolicy::known_risk_when( 'elementor/update-page-settings', [ 'post_id' => $t_hdr, 'settings' => [] ] ),
				'ups_page'    => YSAbilityPolicy::known_risk_when( 'elementor/update-page-settings', [ 'post_id' => $t_page, 'settings' => [] ] ),
				'parts'       => YSAbilityPolicy::known_risk_when( 'elementor/manage-site-parts', [ 'operations' => [ [ 'action' => 'update', 'post_id' => $t_page ], [ 'action' => 'delete', 'post_id' => $t_hdr ] ] ] ),
				'component'   => YSAbilityPolicy::known_risk_when( 'elementor/manage-component', [ 'action' => 'update', 'component_id' => $t_hdr ] ),
				'revision'    => YSAbilityPolicy::known_risk_when( 'elementor/manage-revisions', [ 'action' => 'restore', 'post_id' => $t_page, 'revision_id' => $t_hdr_rev ] ),
				'rev_page'    => YSAbilityPolicy::known_risk_when( 'elementor/manage-elements', [ 'post_id' => $t_hdr_rev, 'operations' => [ [ 'action' => 'update', 'element_id' => 'a' ] ] ] ),
				'rev_part'    => YSElementorOfficial::site_part( $t_hdr_rev ),
				'parts_why'   => YSElementorOfficial::destructive_reason( 'elementor/manage-site-parts', [ 'operations' => [ [ 'action' => 'update', 'post_id' => $t_page ], [ 'action' => 'delete', 'post_id' => $t_hdr ] ] ] ),
				'targets_ups' => YSElementorOfficial::targets_posts( [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ], 'settings' => [ 'type' => 'object' ] ] ] ),
				'targets_ops' => YSElementorOfficial::targets_posts( [ 'type' => 'object', 'properties' => [ 'operations' => [ 'type' => 'array', 'items' => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ] ] ] ] ] ),
				'targets_no'  => YSElementorOfficial::targets_posts( [ 'type' => 'object', 'properties' => [ 'moves' => [ 'type' => 'array' ] ] ] ),
			];
			$ok = true === $got['reorder'] && 'destructive' === $got['ups_hdr'] && null === $got['ups_page'] && 'destructive' === $got['parts']
				&& 'destructive' === $got['component'] && 'destructive' === $got['revision'] && 'destructive' === $got['rev_page']
				&& false !== strpos( $got['rev_part'], 'header' ) && false !== strpos( $got['parts_why'], 'operations[1].post_id' )
				&& true === $got['targets_ups'] && true === $got['targets_ops'] && false === $got['targets_no'];
			return $ok ? true : $t_json( $got );
		}
	);
	$t_try(
		'[8][M2] 資源當讀取只限 elementor/：其他命名空間沒寫 annotations 的資源照舊當破壞性',
		static function () use ( $t_json ) {
			$got = [
				'acme' => YSAbilityPolicy::risk_from_meta( 'acme/thing', [ 'mcp' => [ 'type' => 'resource' ] ] ),
				'el'   => YSAbilityPolicy::risk_from_meta( 'elementor/style-best-practices', [ 'annotations' => [ 'readonly' => null, 'destructive' => null ], 'mcp' => [ 'type' => 'resource', 'public' => true ] ] ),
			];
			return [ 'acme' => 'destructive', 'el' => 'read' ] === $got ? true : $t_json( $got );
		}
	);
	$t_try(
		'[8][M3] risk_when：ability 自己宣告了 ys_risk_when、內建規則也適用時取較嚴的（宣告回 write、目標是頁首 → destructive；宣告回 destructive、一般頁面 → destructive；都沒事 → write）；唯讀的不套內建規則',
		static function () use ( $t_hdr, $t_page, $t_json ) {
			$mk  = static function ( $cb, bool $read = false ) {
				$meta = [ 'annotations' => $read ? [ 'readonly' => true ] : [ 'readonly' => false, 'destructive' => false ] ];
				if ( null !== $cb ) {
					$meta['ys_risk_when'] = $cb;
				}
				return new \WP_Ability(
					'elementor/ysmcp03-120-m3',
					[
						'label'               => 'ysmcp03 120 m3',
						'description'         => 'ysmcp03 m3。',
						'category'            => 'ysmcp03-120',
						'execute_callback'    => '__return_null',
						'permission_callback' => '__return_true',
						'input_schema'        => [ 'type' => 'object', 'properties' => [ 'post_id' => [ 'type' => 'integer' ] ] ],
						'meta'                => $meta,
					]
				);
			};
			$w    = YSAbilityPolicy::risk_when( $mk( static fn() => 'write' ) );
			$d    = YSAbilityPolicy::risk_when( $mk( static fn() => 'destructive' ) );
			$none = YSAbilityPolicy::risk_when( $mk( null ) );
			$read = YSAbilityPolicy::risk_when( $mk( null, true ) );
			if ( null === $w || null === $d || null === $none ) {
				return $t_json( [ 'w' => null === $w, 'd' => null === $d, 'none' => null === $none ] );
			}
			$got = [
				'w_hdr'    => $w( [ 'post_id' => $t_hdr ] ),
				'w_page'   => $w( [ 'post_id' => $t_page ] ),
				'd_page'   => $d( [ 'post_id' => $t_page ] ),
				'none_hdr' => $none( [ 'post_id' => $t_hdr ] ),
				'read'     => null === $read,
			];
			$want = [
				'w_hdr'    => 'destructive',
				'w_page'   => 'write',
				'd_page'   => 'destructive',
				'none_hdr' => 'destructive',
				'read'     => true,
			];
			return $want === $got ? true : $t_json( $got );
		}
	);
	$t_try(
		'[8][M4] reported_failure：結果是物件（stdClass、JsonSerializable）而且頂層 status=error 也算失敗、列出失敗項目；物件的 partial_error 不算',
		static function () use ( $t_json ) {
			$obj  = (object) [
				'status'  => 'error',
				'results' => [
					(object) [
						'index'   => 0,
						'action'  => 'delete',
						'status'  => 'error',
						'code'    => 'ysmcp03_nf',
						'message' => 'not found',
					],
				],
			];
			$json = new class() implements \JsonSerializable {
				/** @return array<string, string> */
				public function jsonSerialize(): array {
					return [ 'status' => 'error' ];
				}
			};
			$a    = YSToolCaller::reported_failure( 'elementor/manage-elements', $obj );
			$b    = YSToolCaller::reported_failure( 'elementor/manage-elements', $json );
			$c    = YSToolCaller::reported_failure( 'elementor/manage-elements', (object) [ 'status' => 'partial_error' ] );
			$d    = YSToolCaller::reported_failure( 'acme/thing', (object) [ 'status' => 'error' ] );
			$ok   = $a instanceof \WP_Error && 'tool_reported_error' === $a->get_error_code() && false !== strpos( $a->get_error_message(), 'ysmcp03_nf' )
				&& $b instanceof \WP_Error && null === $c && null === $d;
			return $ok ? true : $t_json( [ $a, $b, $c, $d ] );
		}
	);
	$t_try(
		'[8][M9] prepare_write：待發布內容是別人留下的 → 訊息寫出是誰、請使用者聯絡他到編輯器處理，不叫綁定帳號自己發布或捨棄',
		static function () use ( $t_new_post, $t_json, $wpdb ) {
			$data = '[{"id":"ysmcp03b","elType":"container","settings":[],"elements":[]}]';
			$live = $t_new_post(
				[
					'post_title'  => 'ysmcp03-120 別人的待發布',
					'post_status' => 'publish',
				]
			);
			update_post_meta( $live, '_elementor_edit_mode', 'builder' );
			update_post_meta( $live, '_elementor_data', wp_slash( $data ) );
			$past = gmdate( 'Y-m-d H:i:s', time() - 600 );
			$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => $past, 'post_modified' => get_date_from_gmt( $past ) ], [ 'ID' => $live ] ); // phpcs:ignore WordPress.DB
			clean_post_cache( $live );
			// 留下待發布內容的人：不存在的帳號 ID（不建真的帳號，避免觸發其他外掛的註冊 hook）。
			$other = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" ) + 100000; // phpcs:ignore WordPress.DB
			$t_new_post(
				[
					'post_title'  => 'ysmcp03-120 別人的待發布',
					'post_type'   => 'revision',
					'post_status' => 'inherit',
					'post_parent' => $live,
					'post_name'   => $live . '-autosave-v1',
					'post_author' => $other,
				]
			);
			$r   = YSElementorDocument::prepare_write(
				[
					'post_id'           => $live,
					'expected_hash'     => md5( $data ),
					'expected_modified' => $past,
				],
				false
			);
			$msg = is_wp_error( $r ) ? $r->get_error_message() : '';
			$ok  = is_wp_error( $r ) && 'elementor_pending_draft' === $r->get_error_code() && false !== strpos( $msg, '#' . $other ) && false !== strpos( $msg, '請使用者聯絡' )
				&& false === strpos( $msg, '要保留就用 elementor/publish-document 發布' ) && false === strpos( $msg, '請使用者在 Elementor 編輯器打開這頁捨棄' );
			return $ok ? true : $t_json( [ is_wp_error( $r ) ? $r->get_error_code() : 'ok', $msg ] );
		}
	);
	$t_try(
		'[8][S4] 核准的各個入口用同一個判斷（YSApprovalRules::admin_only_row）：我的核准單（YSConnectAjax）、主控台（YSConsoleAccess::check_approve）、核准列表（approvals.php）',
		static function () use ( $t_read ) {
			$ajax    = $t_read( 'src/Admin/YSConnectAjax.php' );
			$console = $t_read( 'src/Policy/YSConsoleAccess.php' );
			$tpl     = $t_read( 'templates/admin/approvals.php' );
			$miss    = [];
			if ( 2 > substr_count( $ajax, 'YSApprovalRules::admin_only_why( $row )' ) ) {
				$miss[] = 'YSConnectAjax 核准與重試備份';
			}
			if ( false === strpos( $console, 'YSApprovalRules::admin_only_why( $approval )' ) ) {
				$miss[] = 'YSConsoleAccess';
			}
			if ( 2 > substr_count( $tpl, 'YSApprovalRules::admin_only_row( $ys_mcp_row )' ) ) {
				$miss[] = 'approvals.php';
			}
			return [] === $miss ? true : implode( '、', $miss );
		}
	);

	// 呼叫流程（假 elementor/ 工具；站上有真的 Elementor 時略過，交站上實測）。
	if ( $t_real_elementor || ! $t_has( 'elementor/manage-elements' ) || ! $t_has( 'elementor/publish-document' ) || ! $t_has( 'elementor/update-page-settings' ) ) {
		$t_skipped( '[8] 呼叫流程（假 elementor/ 工具）', $t_real_elementor ? '站上有真的 Elementor abilities，交站上實測' : '註冊不了測試用的 ability' );
	} else {
		$t_grants8 = [
			'elementor/manage-elements'      => 'auto',
			'elementor/publish-document'     => 'approval',
			'elementor/update-page-settings' => 'approval',
		];
		$t_try(
			'[8][B1] 呼叫：post_id 是 "N.0"、N.0、" N"、"N "、"+N"、科學記號、-N → invalid_input、不開核准單、不執行（綁定帳號不能編輯那篇時也先擋格式）',
			static function () use ( $t_use, $t_grants8, $t_call, $t_page, $t_json, $t_count_approvals, &$t_agent ) {
				$t_use( $t_grants8 );
				$s      = (string) $t_page;
				$vals   = [ $s . '.0', (float) $t_page, ' ' . $s, $s . ' ', '+' . $s, $s[0] . '.' . substr( $s, 1 ) . 'e' . ( strlen( $s ) - 1 ), -$t_page ];
				$deny   = static function ( $caps, $cap, $uid, $args ) use ( $t_page ) {
					unset( $uid );
					return 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $t_page ? [ 'do_not_allow' ] : $caps;
				};
				$calls  = $GLOBALS['ysmcp03_120_calls'];
				$before = $t_count_approvals( $t_agent );
				$got    = [];
				add_filter( 'map_meta_cap', $deny, 10, 4 );
				try {
					foreach ( $vals as $v ) {
						$a     = $t_call( 'elementor/manage-elements', [ 'post_id' => $v, 'operations' => [ [ 'action' => 'delete', 'element_id' => 'b1' ] ] ] );
						$b     = $t_call( 'elementor/publish-document', [ 'post_id' => $v ] );
						$got[] = $a['code'] . '/' . $b['code'];
					}
				} finally {
					remove_filter( 'map_meta_cap', $deny, 10 );
				}
				$after = $t_count_approvals( $t_agent );
				$ok    = [] === array_diff( $got, [ 'invalid_input/invalid_input' ] ) && $before === $after && $calls === $GLOBALS['ysmcp03_120_calls'];
				return $ok ? true : $t_json( [ $got, $before, $after ] );
			}
		);
		$t_try(
			'[8][S2] update-page-settings（假）：一般頁面 → 開單、指向本人核准的地方（網站管理員＝MCP 主控台）；目標是頁首範本或它的修訂版 → 開單、只限網站管理員、訊息寫出原因',
			static function () use ( $t_use, $t_grants8, $t_call, $t_page, $t_hdr, $t_hdr_rev, $t_json ) {
				$t_use( $t_grants8 );
				$a  = $t_call( 'elementor/update-page-settings', [ 'post_id' => $t_page, 'settings' => [ 'hide_title' => 'yes' ] ] );
				$b  = $t_call( 'elementor/update-page-settings', [ 'post_id' => $t_hdr, 'settings' => [ 'hide_title' => 'yes' ] ] );
				$c  = $t_call( 'elementor/update-page-settings', [ 'post_id' => $t_hdr_rev, 'settings' => [ 'hide_title' => 'yes' ] ] );
				$ok = 'approval_required' === $a['code'] && false !== strpos( $a['text'], \YangSheep\MCP\Admin\YSApprovalRoute::place( get_current_user_id() ) . '核准' )
					&& 'approval_required' === $b['code'] && false !== strpos( $b['text'], '只有網站管理員' ) && false !== strpos( $b['text'], 'header' )
					&& 'approval_required' === $c['code'] && false !== strpos( $c['text'], '只有網站管理員' );
				return $ok ? true : $t_json( [ $a['code'], $a['text'], $b['code'], $b['text'], $c['code'], $c['text'] ] );
			}
		);
		$t_try(
			'[8][S3] publish-document（假）：綁定帳號的自動儲存比正式版舊 → elementor_stale_autosave、不開單；比正式版新 → 照常開單；核准後自動儲存變舊再重送 → 一樣拒絕、核准單不消耗',
			static function () use ( $t_use, $t_grants8, $t_call, $t_new_post, $t_json, $t_count_approvals, $t_admin, $wpdb, &$t_agent ) {
				$t_use( $t_grants8 );
				$pub  = $t_new_post(
					[
						'post_title'  => 'ysmcp03-120 發布測試',
						'post_status' => 'publish',
					]
				);
				$live = gmdate( 'Y-m-d H:i:s', time() - 600 );
				$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => $live, 'post_modified' => get_date_from_gmt( $live ) ], [ 'ID' => $pub ] ); // phpcs:ignore WordPress.DB
				clean_post_cache( $pub );
				$auto = $t_new_post(
					[
						'post_title'  => 'ysmcp03-120 發布測試',
						'post_type'   => 'revision',
						'post_status' => 'inherit',
						'post_parent' => $pub,
						'post_name'   => $pub . '-autosave-v1',
						'post_author' => $t_admin,
					]
				);
				$age  = static function ( int $secs ) use ( $wpdb, $auto ): void {
					$t = gmdate( 'Y-m-d H:i:s', time() - $secs );
					$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => $t, 'post_modified' => get_date_from_gmt( $t ) ], [ 'ID' => $auto ] ); // phpcs:ignore WordPress.DB
					clean_post_cache( $auto );
				};
				$calls  = $GLOBALS['ysmcp03_120_calls'];
				$age( 1200 );
				$before = $t_count_approvals( $t_agent );
				$a      = $t_call( 'elementor/publish-document', [ 'post_id' => $pub ] );
				$mid    = $t_count_approvals( $t_agent );
				$age( 60 );
				$b  = $t_call( 'elementor/publish-document', [ 'post_id' => $pub ] );
				$id = $b['approval_id'];
				// 核准：直接改狀態（不觸發核准後的動作，例：執行前備份）。
				if ( $id > 0 ) {
					$wpdb->update( YSTableMaker::table( 'approvals' ), [ 'status' => 'approved', 'decided_at' => gmdate( 'Y-m-d H:i:s' ), 'decided_by' => $t_admin ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
				}
				$age( 1200 );
				$c      = $t_call( 'elementor/publish-document', [ 'post_id' => $pub, YSToolCatalog::APPROVAL_ARG => $id ] );
				$status = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB
				$ok     = 'elementor_stale_autosave' === $a['code'] && $mid === $before && false !== strpos( $a['text'], '編輯器' )
					&& 'approval_required' === $b['code'] && $id > 0
					&& 'elementor_stale_autosave' === $c['code'] && 'approved' === $status && $calls === $GLOBALS['ysmcp03_120_calls'];
				return $ok ? true : $t_json( [ $a['code'], $a['text'], $before, $mid, $b['code'], $id, $c['code'], $status ] );
			}
		);
		$t_try(
			'[8][S4][M6] 依輸入升級成破壞性的單（manage-elements 有 delete）：訊息寫原因、只限網站管理員；預覽警示列寫原因、列表標「要注意」；網站管理員在我的核准單核准成功（1.4.3；非管理員被拒見 selftest-143）；列表的列也判得出只限管理員',
			static function () use ( $t_use, $t_grants8, $t_call, $t_page, $t_json, $t_admin, $t_ajax_decide ) {
				$t_use( $t_grants8 );
				$r    = $t_call( 'elementor/manage-elements', [ 'post_id' => $t_page, 'operations' => [ [ 'action' => 'update', 'element_id' => 's4a' ], [ 'action' => 'delete', 'element_id' => 's4b' ] ] ] );
				$id   = $r['approval_id'];
				$row  = $id > 0 ? YSApprovalRepository::find( $id ) : null;
				$prev = is_array( $row ) ? YSApprovalPreview::decode( (string) ( $row['human_preview'] ?? '' ) ) : null;
				$warn = implode( "\n", (array) ( $prev['warnings'] ?? [] ) );
				$list = null;
				foreach ( YSApprovalRepository::paginate( YSApprovalRepository::STATUS_PENDING, 1, 100, $t_admin )['rows'] as $lr ) {
					if ( (int) $lr['id'] === $id ) {
						$list = $lr;
					}
				}
				$aj    = $id > 0 ? $t_ajax_decide( $id, 'approve' ) : [];
				$after = $id > 0 ? YSApprovalRepository::find( $id ) : null;
				$ok    = 'approval_required' === $r['code'] && false !== strpos( $r['text'], '只有網站管理員' ) && false !== strpos( $r['text'], 'delete' )
					&& is_array( $row ) && 1 === (int) $row['preview_alert'] && false !== strpos( $warn, 'delete' )
					&& YSApprovalRules::admin_only_row( $row ) && is_array( $list ) && YSApprovalRules::admin_only_row( $list )
					&& true === ( $aj['died'] ?? null ) && true === ( $aj['json']['success'] ?? null )
					&& YSApprovalRepository::STATUS_APPROVED === ( $after['status'] ?? '' );
				return $ok ? true : $t_json( [ $r['code'], $r['text'], $row['preview_alert'] ?? null, $warn, $list['ys_admin_only'] ?? 'no-col', $aj['raw'] ?? '', $after['status'] ?? '' ] );
			}
		);
		$t_try(
			'[8][S4] 對照：沒有升級的單（manage-elements 一般 update，授權設要核准）→ 本人可以在我的核准單核准',
			static function () use ( $t_use, $t_grants8, $t_call, $t_page, $t_json, $t_ajax_decide ) {
				$t_use( [ 'elementor/manage-elements' => 'approval' ] + $t_grants8 );
				$r     = $t_call( 'elementor/manage-elements', [ 'post_id' => $t_page, 'operations' => [ [ 'action' => 'update', 'element_id' => 's4c' ] ] ] );
				$id    = $r['approval_id'];
				$row   = $id > 0 ? YSApprovalRepository::find( $id ) : null;
				$aj    = $id > 0 ? $t_ajax_decide( $id, 'approve' ) : [];
				$after = $id > 0 ? YSApprovalRepository::find( $id ) : null;
				$ok    = 'approval_required' === $r['code'] && is_array( $row ) && ! YSApprovalRules::admin_only_row( $row )
					&& true === ( $aj['json']['success'] ?? null ) && YSApprovalRepository::STATUS_APPROVED === ( $after['status'] ?? '' );
				return $ok ? true : $t_json( [ $r['code'], $r['text'], $aj['raw'] ?? '', $after['status'] ?? '' ] );
			}
		);
		$t_try(
			'[8][S4] 開單時是一般頁面、非管理員核准後目標變成頁首範本：帶單號重送 → approval_invalid、不執行、單不消耗；不帶單號 → 開新的、只限網站管理員的單（不沿用舊單）',
			static function () use ( $t_use, $t_grants8, $t_call, $t_new_post, $t_json, $wpdb ) {
				$t_use( $t_grants8 );
				$p     = $t_new_post( [ 'post_title' => 'ysmcp03-120 之後變頁首' ] );
				$args  = [ 'post_id' => $p, 'settings' => [ 'hide_title' => 'yes' ] ];
				$a     = $t_call( 'elementor/update-page-settings', $args );
				$id    = $a['approval_id'];
				$nobody = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" ) + 100000; // phpcs:ignore WordPress.DB
				if ( $id > 0 ) {
					// 非管理員核准（不存在的帳號 ID）：直接改狀態，不經核准頁。
					$wpdb->update( YSTableMaker::table( 'approvals' ), [ 'status' => 'approved', 'decided_at' => gmdate( 'Y-m-d H:i:s' ), 'decided_by' => $nobody ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
				}
				$wpdb->update( $wpdb->posts, [ 'post_type' => 'elementor_library' ], [ 'ID' => $p ] ); // phpcs:ignore WordPress.DB
				clean_post_cache( $p );
				update_post_meta( $p, '_elementor_template_type', 'header' );
				$calls  = $GLOBALS['ysmcp03_120_calls'];
				$b      = $t_call( 'elementor/update-page-settings', $args + [ YSToolCatalog::APPROVAL_ARG => $id ] );
				$status = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB
				$c      = $t_call( 'elementor/update-page-settings', $args );
				$ok     = 'approval_required' === $a['code'] && $id > 0
					&& 'approval_invalid' === $b['code'] && false !== strpos( $b['text'], '「MCP 主控台 → 核准單」' ) && 'approved' === $status && $calls === $GLOBALS['ysmcp03_120_calls']
					&& 'approval_required' === $c['code'] && $c['approval_id'] > 0 && $c['approval_id'] !== $id && false !== strpos( $c['text'], '只有網站管理員' );
				return $ok ? true : $t_json( [ $a['code'], $id, $b['code'], $b['text'], $status, $c['code'], $c['approval_id'], $c['text'] ] );
			}
		);
	}

	// ═══════════════ V. 文件 ═══════════════
	$t_try(
		'[V] guides／README／CHANGELOG：elementor 指引寫明 V4 用官方、V3 用 YS、publish-document 要核准、read-resource、預覽連結 5 分鐘；README 寫單一入口與官方分組；CHANGELOG 有 1.2.0 段',
		static function () use ( $t_read ) {
			$guide  = $t_read( 'guides/elementor.md' );
			$over   = $t_read( 'guides/site-overview.md' );
			$readme = $t_read( 'README.md' );
			$log    = $t_read( 'CHANGELOG.md' );
			$miss   = [];
			// 第二輪：依輸入升級的單只限網站管理員、覆寫成破壞性的兩支、reorder-classes、拒發較舊的自動儲存、ID 格式。
			foreach ( [ 'publish-document', 'read-resource', '5 分鐘', 'V4', 'V3', '不要混用', 'manage-site-parts', 'manage-form-submissions', 'reorder-classes', 'update-page-settings', 'elementor_stale_autosave', '「我的核准單」不能核准', '正整數' ] as $w ) {
				if ( false === strpos( $guide, $w ) ) {
					$miss[] = 'guide:' . $w;
				}
			}
			if ( false === strpos( $over, 'elementor' ) && false === strpos( $over, 'Elementor' ) ) {
				$miss[] = 'overview:Elementor';
			}
			foreach ( [ 'Elementor 官方能力', '單一入口', 'single_entry', 'ys_mcp_status_error_namespaces', 'ys_risk_when', '盡力', 'elementor_stale_autosave', 'reorder-classes', 'manage-site-parts' ] as $w ) {
				if ( false === strpos( $readme, $w ) ) {
					$miss[] = 'readme:' . $w;
				}
			}
			if ( false === strpos( $readme, "\n- **封鎖 `mcp-adapter/`**" ) ) {
				$miss[] = 'readme:「封鎖 mcp-adapter/」那一項要自己一行';
			}
			if ( false === strpos( "\n" . $log, "\n## 1.2.0（" ) ) {
				$miss[] = 'changelog:1.2.0';
			}
			return [] === $miss ? true : implode( '、', $miss );
		}
	);
} catch ( \Throwable $e ) {
	$t_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	YSRequestContext::clear();
	wp_set_current_user( $t_admin );
	if ( function_exists( 'wp_unregister_ability' ) ) {
		foreach ( $t_reg as $t_n ) {
			if ( $t_exists( $t_n ) ) {
				wp_unregister_ability( $t_n );
			}
		}
	}
	unset( $GLOBALS['ysmcp03_120_calls'], $GLOBALS['ysmcp03_120_ret'] );
	foreach ( [ $t_agent => 'ysmcp03-120-agent', $t_cli => 'ysmcp03-120-cli' ] as $t_id => $t_name ) {
		if ( $t_id <= 0 ) {
			continue;
		}
		$t_ag = YSAgentRepository::find( (int) $t_id );
		if ( is_array( $t_ag ) && $t_name === $t_ag['name'] ) {
			YSAgentRepository::revoke( (int) $t_id );
			YSAgentRepository::delete( (int) $t_id );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => (int) $t_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => (int) $t_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	// 文章：讀回標題（含 ysmcp03-120）再刪（自動儲存修訂版先刪）。
	foreach ( array_reverse( $t_posts ) as $t_pid ) {
		$t_p = get_post( $t_pid );
		if ( $t_p instanceof \WP_Post && false !== strpos( $t_p->post_title, 'ysmcp03-120' ) ) {
			wp_delete_post( $t_pid, true );
		}
	}
	if ( $t_temp_type ) {
		unregister_post_type( 'elementor_library' );
	}
	// single_entry：寫回原值（原本沒有這一列就刪掉）。
	if ( null === $t_se_raw ) {
		$wpdb->delete( $t_settings, [ 'setting_key' => 'single_entry' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	} else {
		$wpdb->update( $t_settings, [ 'setting_value' => (string) $t_se_raw ], [ 'setting_key' => 'single_entry' ], [ '%s' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	YSSettings::flush_cache();
	$t_left_ab    = array_values( array_filter( $t_reg, $t_exists ) );
	$t_opt_after  = (array) $wpdb->get_col( $t_opt_sql ); // phpcs:ignore WordPress.DB
	$t_left_posts = (int) $wpdb->get_var( $t_left_sql ); // phpcs:ignore WordPress.DB
	$t_posts_end  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
	$t_left_agent = 0;
	foreach ( YSAgentRepository::all() as $t_row ) {
		if ( 0 === strpos( (string) $t_row['name'], 'ysmcp03-120' ) ) {
			++$t_left_agent;
		}
	}
	$t_left_audit = 0;
	foreach ( [ $t_agent, $t_cli ] as $t_id ) {
		if ( $t_id > 0 ) {
			$t_left_audit += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $t_id ) ); // phpcs:ignore WordPress.DB
			$t_left_audit += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $t_id ) ); // phpcs:ignore WordPress.DB
		}
	}
	$t_se_after = $wpdb->get_var( $t_se_sql ); // phpcs:ignore WordPress.DB
	$t_check(
		'清理：假 ability、代理（含核准單與稽核）、文章都刪乾淨；single_entry 跟測前一樣；wp_options 名稱跟測前一樣；文章總數跟測前一樣',
		[] === $t_left_ab && 0 === $t_left_agent && 0 === $t_left_audit && 0 === $t_left_posts && $t_posts_end === $t_posts_all
			&& $t_se_after === $t_se_raw && $t_opt_names === $t_opt_after,
		$t_json(
			[
				'ab'      => $t_left_ab,
				'agent'   => $t_left_agent,
				'audit'   => $t_left_audit,
				'posts'   => [ $t_left_posts, $t_posts_all, $t_posts_end ],
				'se'      => [ $t_se_raw, $t_se_after ],
				'options' => [ array_values( array_diff( $t_opt_after, $t_opt_names ) ), array_values( array_diff( $t_opt_names, $t_opt_after ) ) ],
			]
		)
	);
}

echo "\n合計：{$t_pass} 通過，{$t_fail} 失敗，{$t_skip} 略過\n";
exit( $t_fail > 0 ? 1 : 0 );
