<?php
/**
 * YS MCP 1.2.0（未發布）自我測試：Elementor 官方 abilities 收進 YS MCP 單一入口。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-120.php --user=<管理員>
 * 涵蓋（編號＝測項分組）：
 * 1 REST 通道：路徑有一段是 mcp 或 mcp- 開頭的路由全部方法封鎖（其他 MCP 端點、MCP 代理）；授權頁不能授權；
 *   已存的授權（例：namespace 根）呼叫時也拒絕；/mcpx、/ys-mcp 自己的判斷不變。
 * 2 CLI：wp ys-mcp grant set 遇到封鎖的 ability（mcp-adapter/、filter 加的）拒絕並說明，不寫入；其他照常。
 * 3 elementor/ 的工具回「成功」但頂層 status=error：回 isError、稽核記 error；partial_error 照舊成功；其他命名空間不變（filter 可加）。
 * 4 風險：沒有 annotations、meta.mcp.type=resource 當讀取；Elementor 官方 13 支永遠要核准（只有管理員能核准）；
 *   manage-elements 有 delete、build-composition 用 replace_children、目標是全站區塊（elementor_library 等）→ 破壞性、要核准；
 *   帶 post_id 的寫入先查 edit_post，沒有就拒絕、不開單；授權頁分組「Elementor 官方能力」。
 * 5 授權頁說明只顯示前幾行、可展開全文；tools/list 的說明不截斷。
 * 6 YS 的 elementor 寫入工具遇到比正式版新的待發布內容（自動儲存修訂版）拒絕。
 * 7 單一入口模式（預設關）：開了擋 Elementor／mcp-adapter 的 MCP 端點、MCP 代理、/wp-abilities/…/run；不擋 YS MCP 自己與 Elementor 的 MCP 設定開關。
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
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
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
		'error' => true === ( $r['isError'] ?? null ),
		'code'  => (string) ( $r['structuredContent']['code'] ?? '' ),
		'text'  => (string) ( $r['content'][0]['text'] ?? '' ),
		'raw'   => $res,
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
			'[4] publish-document：一律要核准、只有網站管理員能在核准佇列核准（我的核准單不能核准）',
			static function () use ( $t_use, $t_grants, $t_call, $t_page, $t_json, $t_admin ) {
				$t_use( $t_grants );
				$r  = $t_call( 'elementor/publish-document', [ 'post_id' => $t_page ] );
				$ok = $r['error'] && 'approval_required' === $r['code'] && false !== strpos( $r['text'], '核准佇列' ) && false !== strpos( $r['text'], '只有網站管理員' )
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
		'[4] 資源：沒有 annotations、meta.mcp.type=resource 當讀取；annotations 有寫的照 annotations；沒有 meta.mcp 的照舊當破壞性',
		static function () use ( $t_json ) {
			$null = [ 'readonly' => null, 'destructive' => null, 'idempotent' => null ];
			$got  = [
				'res'      => YSAbilityPolicy::risk_from_meta( 'elementor/global-classes-resource', [ 'annotations' => $null, 'mcp' => [ 'type' => 'resource', 'public' => true ] ] ),
				'res_bare' => YSAbilityPolicy::risk_from_meta( 'acme/thing', [ 'mcp' => [ 'type' => 'resource' ] ] ),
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

	// ═══════════════ V. 文件 ═══════════════
	$t_try(
		'[V] guides／README／CHANGELOG：elementor 指引寫明 V4 用官方、V3 用 YS、publish-document 要核准、read-resource、預覽連結 5 分鐘；README 寫單一入口與官方分組；CHANGELOG 有 1.2.0（未發布）段',
		static function () use ( $t_read ) {
			$guide  = $t_read( 'guides/elementor.md' );
			$over   = $t_read( 'guides/site-overview.md' );
			$readme = $t_read( 'README.md' );
			$log    = $t_read( 'CHANGELOG.md' );
			$miss   = [];
			foreach ( [ 'publish-document', 'read-resource', '5 分鐘', 'V4', 'V3', '不要混用' ] as $w ) {
				if ( false === strpos( $guide, $w ) ) {
					$miss[] = 'guide:' . $w;
				}
			}
			if ( false === strpos( $over, 'elementor' ) && false === strpos( $over, 'Elementor' ) ) {
				$miss[] = 'overview:Elementor';
			}
			foreach ( [ 'Elementor 官方能力', '單一入口', 'single_entry', 'ys_mcp_status_error_namespaces', 'ys_risk_when' ] as $w ) {
				if ( false === strpos( $readme, $w ) ) {
					$miss[] = 'readme:' . $w;
				}
			}
			if ( 0 !== strpos( (string) preg_replace( '/^# Changelog\s*/', '', $log ), '## 1.2.0（未發布）' ) ) {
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
