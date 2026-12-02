<?php
/**
 * YS MCP 0.4（YS CART 3.0.2）：在 DEV 上實際核准執行三支寫入工具，並開幾張核准單給瀏覽器看預覽（在 WordPress 內執行）。
 *
 * 只在 DEV 跑（主機名稱要 dev- 開頭）：
 *   wp eval-file wp-content/plugins/ys-mcp/tests/selftest-302-dev-exec.php run <狀態資料夾>
 *   （去瀏覽器看核准佇列）
 *   wp eval-file wp-content/plugins/ys-mcp/tests/selftest-302-dev-exec.php cleanup <狀態資料夾>
 *
 * run：
 *   - 建一個管理員測試帳號（登入名 ysmcp302- 開頭，密碼寫進 <狀態資料夾>/login.txt 給瀏覽器登入用）、一個代理與授權。
 *   - [X1] global-tabs-update：記下原值 → 新增一個關閉的測試頁籤、核准執行、讀回 → 刪掉它、核准執行、讀回和原值比對。
 *   - [X2] custom-shipping-update：記下原值 → 新增一筆停用的測試物流、核准執行、讀回 → 刪掉它、核准執行、讀回和原值比對。
 *   - [X3] settings-update（whitelabel 頁尾文字）：白牌欄位的繞過寫法（陣列、tab、引號、控制字元）經工具送出要在開單前就被拒；改成測試文字、核准執行、讀回 → 改回原值、核准執行、讀回。
 *   - [X4] advanced_ui：「誰能切換原生介面」設成 self 時，經工具存要在開單前就被拒；設成 admins 時開單、核准，執行前改成 self，執行要被拒、設定沒變。
 *   - [X5]～[X8] 開四張不執行的核准單給瀏覽器看：新增規格（金額正規化）、單件商品頁籤、全站頁籤（HTML 原文、連結去向、自動載入）、
 *     全站頁籤連結指向 25 個網域（去向列寫「共 25 個網域」、改紅色、只列前 20 個）。
 *   - 每建一樣東西就寫進 <狀態資料夾>/exec-state.json，cleanup 照它清。
 * cleanup：拒絕還沒處理的核准單；刪測試商品（標題有標記才刪）、代理與核准單、測試帳號（登入名有標記才刪）；
 *   刪 run 期間新建的設定列與 option（值要是 run 寫的或原值才刪）；刪本輪的 YS CART 日誌列（context 有標記或是測試帳號寫的）；刪 login.txt。
 *
 * 任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartTabTools;

require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;
$ys_x_mode = (string) ( $args[0] ?? '' );
$ys_x_dir  = rtrim( (string) ( $args[1] ?? '' ), '/' );
if ( ! in_array( $ys_x_mode, [ 'run', 'cleanup' ], true ) || '' === $ys_x_dir || ! is_dir( $ys_x_dir ) ) {
	echo "用法：wp eval-file selftest-302-dev-exec.php run|cleanup <狀態資料夾>\n";
	return;
}
$ys_x_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
if ( 0 !== strpos( $ys_x_host, 'dev-' ) ) {
	echo "這支只在 DEV 跑（主機名稱要 dev- 開頭），這個站是 {$ys_x_host}，不跑。\n";
	return;
}
if ( ! YSCartTabTools::available() || ! class_exists( '\YangSheep\Ecommerce\YSEcommerce' ) ) {
	echo "這個站沒有 YS CART 3.0.2，不跑。\n";
	return;
}

$ys_x_fail  = 0;
$ys_x_pass  = 0;
$ys_x_check = static function ( string $label, bool $ok ) use ( &$ys_x_fail, &$ys_x_pass ): void {
	if ( $ok ) {
		++$ys_x_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_x_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_x_say = static function ( string $text ): void {
	echo '      ' . $text . "\n";
};
$ys_x_try = static function ( string $label, callable $fn ) use ( $ys_x_check ): void {
	try {
		$ys_x_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_x_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 200 ) . '）', false );
	}
};

$ys_x_file  = $ys_x_dir . '/exec-state.json';
$ys_x_login = $ys_x_dir . '/login.txt';
$ys_x_save  = static function ( array $state ) use ( $ys_x_file ): void {
	file_put_contents( $ys_x_file, (string) wp_json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore
	chmod( $ys_x_file, 0600 ); // phpcs:ignore
};
$ys_x_p      = $wpdb->prefix;
// 沒有這列回 null、有這列回字串（空字串也照回）。不用 $wpdb->get_var：它把空字串也回成 null，
// 第一版因此把 YS CART 存白牌頁時建出的空值 option 當成「沒有」，cleanup 沒刪到（DEV 快照比對抓到）。
$ys_x_set    = static function ( string $key ) use ( $wpdb, $ys_x_p ): ?string {
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT setting_value FROM {$ys_x_p}ys_ec_settings WHERE setting_key = %s", $key ), ARRAY_A ); // phpcs:ignore
	return is_array( $row ) ? (string) $row['setting_value'] : null;
};
$ys_x_opt    = static function ( string $name ) use ( $wpdb ): ?string {
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A ); // phpcs:ignore
	return is_array( $row ) ? (string) $row['option_value'] : null;
};
$ys_x_g_md5  = static fn(): string => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT * FROM {$ys_x_p}ys_ec_global_tabs ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore
$ys_x_set_n  = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ys_x_p}ys_ec_settings" ); // phpcs:ignore
$ys_x_appr_n = static fn( int $agent ): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $agent ) ); // phpcs:ignore

$ys_x_call = static function ( string $tool, array $args ): array {
	$r   = YSToolCaller::call( 1, [ 'name' => YSAbilityPolicy::tool_name( 'ys-mcp/yscart-' . $tool ), 'arguments' => $args ] );
	$res = is_array( $r['result'] ?? null ) ? $r['result'] : [];
	$out = [
		'error' => ! empty( $res['isError'] ) || isset( $r['error'] ),
		'text'  => (string) ( $res['content'][0]['text'] ?? ( $r['error']['message'] ?? '' ) ),
		'data'  => is_array( $res['structuredContent'] ?? null ) ? $res['structuredContent'] : null,
	];
	if ( null === $out['data'] && ! $out['error'] ) {
		$decoded     = json_decode( $out['text'], true );
		$out['data'] = is_array( $decoded ) ? $decoded : null;
	}
	return $out;
};
$ys_x_ticket = static fn( array $r ): int => 1 === preg_match( '/核准單 #(\d+)/u', $r['text'], $m ) ? (int) $m[1] : 0;
$ys_x_short  = static fn( array $r ): string => mb_substr( $r['text'], 0, 300 );
$ys_x_field  = static function ( array $r, string $name ) {
	foreach ( (array) ( $r['data']['fields'] ?? [] ) as $f ) {
		if ( $name === ( $f['name'] ?? '' ) ) {
			return $f['value'] ?? null;
		}
	}
	return null;
};
// 預覽列裡 label 含某段文字的第一列。
$ys_x_row = static function ( ?array $preview, string $needle ): ?array {
	foreach ( (array) ( $preview['rows'] ?? [] ) as $i => $row ) {
		if ( false !== mb_strpos( (string) $row['label'], $needle ) ) {
			return $row + [ 'index' => $i ];
		}
	}
	return null;
};

/* ═══════════════════════════ cleanup ═══════════════════════════ */

if ( 'cleanup' === $ys_x_mode ) {
	$st = json_decode( (string) @file_get_contents( $ys_x_file ), true ); // phpcs:ignore
	if ( ! is_array( $st ) || 0 !== strpos( (string) ( $st['tag'] ?? '' ), 'ysmcp302-' ) ) {
		echo "讀不到狀態檔或標記不對，不清。\n";
		return;
	}
	$tag  = (string) $st['tag'];
	$user = (int) ( $st['user'] ?? 0 );
	echo "標記：{$tag}\n";
	foreach ( (array) ( $st['pending'] ?? [] ) as $tk ) {
		$row = YSApprovalRepository::find( (int) $tk );
		if ( is_array( $row ) && in_array( (string) $row['status'], [ YSApprovalRepository::STATUS_PENDING, YSApprovalRepository::STATUS_APPROVED ], true ) ) {
			YSApprovalRepository::reject( (int) $tk, max( 1, $user ), $tag . ' 測試：不執行' );
		}
		$row = YSApprovalRepository::find( (int) $tk );
		$ys_x_say( "核准單 #{$tk}：" . ( is_array( $row ) ? (string) $row['status'] : '（沒有）' ) );
	}
	foreach ( (array) ( $st['products'] ?? [] ) as $pid ) {
		$pid   = (int) $pid;
		$title = (string) $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$ys_x_p}ys_ec_products WHERE id = %d", $pid ) ); // phpcs:ignore
		if ( '' === $title ) {
			$ys_x_say( "商品 #{$pid} 已經不在" );
			continue;
		}
		if ( 0 !== strpos( $title, $tag ) ) {
			$ys_x_check( "商品 #{$pid} 的標題不是這次的標記（{$title}），不刪", false );
			continue;
		}
		try {
			\YangSheep\Ecommerce\Models\YSProduct::delete( $pid );
			\YangSheep\Ecommerce\Models\YSProduct::force_delete( $pid );
		} catch ( \Throwable $e ) {
			$ys_x_check( "刪除測試商品 #{$pid} 時例外（" . $e->getMessage() . '）', false );
		}
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ys_x_p}ys_ec_products WHERE id = %d", $pid ) ); // phpcs:ignore
		$ys_x_check( "測試商品 #{$pid} 已刪除（剩 {$left}）", 0 === $left );
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $ys_x_p . 'ys_ec_' ) . '%' ) ) as $table ) {
			if ( [] === (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}` LIKE 'product_id'" ) ) { // phpcs:ignore
				continue;
			}
			$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE product_id = %d", $pid ) ); // phpcs:ignore
			if ( $n > 0 ) {
				$ys_x_say( "留下的列：{$table} 有 {$n} 列 product_id={$pid}（交給 cleanup-orphans 讀回後清）" );
			}
		}
	}
	$agent = (int) ( $st['agent'] ?? 0 );
	if ( $agent > 0 ) {
		$a = YSAgentRepository::find( $agent );
		if ( is_array( $a ) && 0 === strpos( (string) $a['name'], $tag ) ) {
			YSAgentRepository::revoke( $agent );
			YSAgentRepository::delete( $agent );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $agent ], [ '%d' ] ); // phpcs:ignore
		}
		$ys_x_check( '代理與核准單已刪除', null === YSAgentRepository::find( $agent ) && 0 === $ys_x_appr_n( $agent ) );
	}
	if ( $user > 0 ) {
		$u = get_userdata( $user );
		if ( $u && 0 === strpos( (string) $u->user_login, $tag ) ) {
			wp_delete_user( $user );
		}
	}
	$left_u = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $tag ) . '%' ) ); // phpcs:ignore
	$ys_x_check( '測試帳號已刪除（剩 ' . $left_u . '）', 0 === $left_u );
	// run 期間新建的設定列：值要是 run 寫進去的（或原值）才刪。
	foreach ( (array) ( $st['created_settings'] ?? [] ) as $key => $allowed ) {
		$now = $ys_x_set( (string) $key );
		if ( null === $now ) {
			$ys_x_say( "設定列 {$key} 已經不在" );
			continue;
		}
		if ( ! in_array( $now, (array) $allowed, true ) ) {
			$ys_x_check( "設定列 {$key} 的值（" . mb_substr( $now, 0, 60 ) . '）不是本輪寫的，不刪', false );
			continue;
		}
		$wpdb->delete( $ys_x_p . 'ys_ec_settings', [ 'setting_key' => (string) $key, 'setting_value' => $now ], [ '%s', '%s' ] ); // phpcs:ignore
		$ys_x_check( "刪掉本輪新建的設定列 {$key}（讀回：" . ( null === $ys_x_set( (string) $key ) ? '已不在' : '還在' ) . '）', null === $ys_x_set( (string) $key ) );
	}
	foreach ( (array) ( $st['created_options'] ?? [] ) as $name => $allowed ) {
		$now = $ys_x_opt( (string) $name );
		if ( null === $now ) {
			$ys_x_say( "option {$name} 已經不在" );
			continue;
		}
		if ( ! in_array( $now, (array) $allowed, true ) ) {
			$ys_x_check( "option {$name} 的值（" . mb_substr( $now, 0, 60 ) . '）不是本輪寫的，不刪', false );
			continue;
		}
		delete_option( (string) $name );
		$ys_x_check( "刪掉本輪新建的 option {$name}（讀回：" . ( null === $ys_x_opt( (string) $name ) ? '已不在' : '還在' ) . '）', null === $ys_x_opt( (string) $name ) );
	}
	// 本輪的 YS CART 日誌：起點之後、context 含標記，或是測試帳號寫的（帳號已刪）。
	$log_max = (int) ( $st['log_max'] ?? 0 );
	if ( $log_max > 0 ) {
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, channel, LEFT(message, 60) AS m, context, user_id FROM {$ys_x_p}ys_ec_logs WHERE id > %d ORDER BY id", $log_max ), ARRAY_A ); // phpcs:ignore
		foreach ( $rows as $row ) {
			$ctx  = json_decode( (string) $row['context'], true );
			$ctx  = is_array( $ctx ) ? $ctx : [];
			$ours = false !== strpos( (string) $row['context'], $tag )
				|| ( $user > 0 && (int) ( $row['user_id'] ?? 0 ) === $user && false === get_userdata( $user ) )
				|| ( $user > 0 && (int) ( $ctx['user_id'] ?? 0 ) === $user && false === get_userdata( $user ) );
			$ys_x_say( '日誌 #' . $row['id'] . ' ' . $row['channel'] . ' ' . $row['m'] . '：' . ( $ours ? '本輪的，刪' : '不是本輪的，不刪' ) );
			if ( $ours ) {
				$wpdb->delete( $ys_x_p . 'ys_ec_logs', [ 'id' => (int) $row['id'] ], [ '%d' ] ); // phpcs:ignore
			}
		}
		$ys_x_say( '起點 ' . $log_max . ' 之後還剩 ' . (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ys_x_p}ys_ec_logs WHERE id > %d", $log_max ) ) . ' 列' ); // phpcs:ignore
	}
	if ( is_file( $ys_x_login ) ) {
		unlink( $ys_x_login ); // phpcs:ignore
	}
	$ys_x_check( 'login.txt 已刪除', ! is_file( $ys_x_login ) );
	echo "\n通過 {$ys_x_pass}、失敗 {$ys_x_fail}\n";
	if ( $ys_x_fail > 0 ) {
		exit( 1 );
	}
	return;
}

/* ═══════════════════════════ run ═══════════════════════════ */

if ( is_file( $ys_x_file ) ) {
	echo "狀態檔已經存在（上一輪還沒清）：先跑 cleanup。\n";
	return;
}
$ys_x_tag = 'ysmcp302-' . strtolower( wp_generate_password( 6, false ) );
$ys_x_st  = [
	'tag'              => $ys_x_tag,
	'user'             => 0,
	'agent'            => 0,
	'products'         => [],
	'pending'          => [],
	'log_max'          => (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$ys_x_p}ys_ec_logs" ), // phpcs:ignore
	'created_settings' => [],
	'created_options'  => [],
];
$ys_x_save( $ys_x_st );
$ys_x_prev = get_current_user_id();
echo "標記：{$ys_x_tag}；站 {$ys_x_host}；YS CART " . ( defined( 'YS_ECOMMERCE_VERSION' ) ? YS_ECOMMERCE_VERSION : '?' ) . "\n";

try {
	add_filter( 'send_password_change_email', '__return_false' );
	add_filter( 'send_email_change_email', '__return_false' );
	$ys_x_pw   = wp_generate_password( 24, false );
	$ys_x_user = wp_insert_user(
		[
			'user_login' => $ys_x_tag . '-adm',
			'user_email' => $ys_x_tag . '-adm@example.invalid',
			'user_pass'  => $ys_x_pw,
			'role'       => 'administrator',
		]
	);
	if ( is_wp_error( $ys_x_user ) ) {
		throw new \RuntimeException( '建立測試帳號失敗：' . $ys_x_user->get_error_message() );
	}
	$ys_x_user        = (int) $ys_x_user;
	$ys_x_st['user']  = $ys_x_user;
	$ys_x_save( $ys_x_st );
	file_put_contents( $ys_x_login, $ys_x_tag . "-adm\n" . $ys_x_pw . "\n" ); // phpcs:ignore
	chmod( $ys_x_login, 0600 ); // phpcs:ignore
	wp_set_current_user( $ys_x_user );

	$ys_x_router = '\YangSheep\Ecommerce\Permission\YSMenuRouter';
	$ys_x_pages  = [];
	foreach ( [ 'ys-ec-products', 'ys-ec-settings', 'ys-ec-shipping', 'ys-cart-whitelabel', 'ys-cart-platform-advanced-ui' ] as $ys_x_slug ) {
		$ys_x_pages[ $ys_x_slug ] = class_exists( $ys_x_router ) && true === $ys_x_router::current_user_can_access_admin_slug( $ys_x_slug );
	}
	$ys_x_say( '測試帳號看得到的後台頁：' . wp_json_encode( $ys_x_pages ) );
	if ( in_array( false, $ys_x_pages, true ) ) {
		throw new \RuntimeException( '新建的管理員看不到 YS CART 後台頁，不改站上設定，停在這裡。' );
	}

	$ys_x_r = YSAgentRepository::create( [ 'name' => $ys_x_tag, 'user_id' => $ys_x_user ], $ys_x_user );
	if ( ! is_array( $ys_x_r ) ) {
		throw new \RuntimeException( '建立代理失敗：' . ( is_wp_error( $ys_x_r ) ? $ys_x_r->get_error_message() : '?' ) );
	}
	$ys_x_agent       = (int) $ys_x_r[0];
	$ys_x_st['agent'] = $ys_x_agent;
	$ys_x_save( $ys_x_st );
	foreach (
		[
			'status'                  => 'auto',
			'global-tabs-get'         => 'auto',
			'global-tabs-update'      => 'approval',
			'product-tabs-get'        => 'auto',
			'product-tabs-update'     => 'approval',
			'custom-shipping-list'    => 'auto',
			'custom-shipping-update'  => 'approval',
			'settings-get'            => 'auto',
			'settings-update'         => 'approval',
			'product-create'          => 'auto',
			'product-get'             => 'auto',
			'product-variants-update' => 'approval',
		] as $ys_x_tool => $ys_x_m
	) {
		YSGrantRepository::set( $ys_x_agent, 'ys-mcp/yscart-' . $ys_x_tool, $ys_x_m, YSGrantRepository::SET_BY_ADMIN );
	}
	YSRequestContext::set( (array) YSAgentRepository::find( $ys_x_agent ), '127.0.0.1' );

	// 開單 → 讀預覽 → 核准 → 帶單號重送（執行）。
	$ys_x_exec = static function ( string $tool, array $args ) use ( $ys_x_call, $ys_x_ticket, $ys_x_user ): array {
		$open = $ys_x_call( $tool, $args );
		$tk   = $ys_x_ticket( $open );
		$row  = $tk > 0 ? YSApprovalRepository::find( $tk ) : null;
		$out  = [
			'open'     => $open,
			'ticket'   => $tk,
			'row'      => $row,
			'preview'  => is_array( $row ) ? YSApprovalPreview::decode( (string) $row['human_preview'] ) : null,
			'approved' => false,
			'result'   => null,
		];
		if ( $tk <= 0 ) {
			return $out;
		}
		$out['approved'] = YSApprovalRepository::approve( $tk, $ys_x_user, 1 );
		$out['result']   = $ys_x_call( $tool, $args + [ YSToolCatalog::APPROVAL_ARG => $tk ] );
		$after           = YSApprovalRepository::find( $tk );
		$out['status']   = is_array( $after ) ? (string) $after['status'] : '';
		return $out;
	};

	// ═══════ X1. 全站頁籤：新增 → 讀回 → 刪掉 → 讀回和原值比對 ═══════
	$ys_x_g0   = $ys_x_call( 'global-tabs-get', [] );
	$ys_x_gm0  = $ys_x_g_md5();
	$ys_x_gk0  = array_map( static fn( $t ) => [ 'key' => (string) $t['key'] ], (array) ( $ys_x_g0['data']['tabs'] ?? [] ) );
	$ys_x_gt   = $ys_x_tag . ' 核准執行';
	$ys_x_gnew = 0;
	$ys_x_say( '全站頁籤原值：' . implode( '、', array_column( $ys_x_gk0, 'key' ) ) . '；hash ' . (string) ( $ys_x_g0['data']['hash'] ?? '' ) . '；資料表 md5 ' . $ys_x_gm0 );
	$ys_x_try( '[X1] global-tabs-update 核准執行：新增一個關閉的測試頁籤，預覽最前面是 HTML 原文、連結去向（反斜線認成外站）、自動載入；執行後讀回有這一列', static function () use ( $ys_x_exec, $ys_x_call, $ys_x_g0, $ys_x_gk0, $ys_x_gt, &$ys_x_gnew, $ys_x_row, $ys_x_say, $ys_x_short ): bool {
		$content = '<p>ysmcp302 <a href="https://example.invalid/ysmcp302">外站連結</a> <a href="/\\example.invalid/back">反斜線連結</a> <img src="https://img.example.invalid/p.gif" alt=""></p>';
		$x       = $ys_x_exec(
			'global-tabs-update',
			[
				'tabs'          => array_merge( $ys_x_gk0, [ [ 'key' => 'new', 'title' => $ys_x_gt, 'content' => $content, 'apply_to' => 'all', 'active' => false ] ] ),
				'expected_hash' => (string) ( $ys_x_g0['data']['hash'] ?? '' ),
			]
		);
		$p    = $x['preview'];
		$src  = $ys_x_row( $p, 'HTML 原文' );
		$link = $ys_x_row( $p, '連結與表單指向' );
		$auto = $ys_x_row( $p, '會自動載入' );
		$html = is_array( $x['row'] ) ? YSAdminMenu::approval_detail_html( $x['row'] ) : '';
		$ys_x_say( '核准單 #' . $x['ticket'] . '；預覽前三列：' . wp_json_encode( array_slice( (array) ( $p['rows'] ?? [] ), 0, 3 ), JSON_UNESCAPED_UNICODE ) );
		$ys_x_say( '執行：' . ( is_array( $x['result'] ) ? $ys_x_short( $x['result'] ) : '（沒有執行）' ) );
		$data = is_array( $x['result'] ) ? (array) $x['result']['data'] : [];
		$ys_x_gnew = (int) ( $data['new_ids'][0] ?? 0 );
		$g1    = $ys_x_call( 'global-tabs-get', [] );
		$found = null;
		foreach ( (array) ( $g1['data']['tabs'] ?? [] ) as $t ) {
			// global-tabs-get 回的名稱欄位是 label（送出時用 title）。
			$found = $ys_x_gt === ( $t['label'] ?? '' ) ? $t : $found;
		}
		$ys_x_say( '讀回：' . wp_json_encode( $found, JSON_UNESCAPED_UNICODE ) );
		return $x['ticket'] > 0 && $x['approved'] && YSApprovalRepository::STATUS_CONSUMED === ( $x['status'] ?? '' )
			&& is_array( $src ) && 0 === $src['index'] && false !== strpos( (string) $src['value'], 'https://example.invalid/ysmcp302' )
			&& is_array( $link ) && 1 === $link['index'] && '共 1 個網域：example.invalid' === (string) $link['value']
			&& is_array( $auto ) && 2 === $auto['index'] && false !== strpos( (string) $auto['value'], 'img.example.invalid' )
			&& false !== strpos( $html, 'HTML 原文' ) && false !== strpos( $html, 'img.example.invalid' ) && false !== strpos( $html, '&lt;a href=' )
			&& ! $x['result']['error'] && true === ( $data['verified'] ?? null ) && $ys_x_gnew > 0
			&& is_array( $found ) && false === (bool) ( $found['active'] ?? true );
	} );
	$ys_x_try( '[X1] 寫回原值：刪掉測試頁籤（核准執行），讀回 hash、資料表 md5 和原值相同', static function () use ( $ys_x_exec, $ys_x_call, $ys_x_g0, $ys_x_gk0, &$ys_x_gnew, $ys_x_g_md5, $ys_x_gm0, $ys_x_say, $ys_x_short ): bool {
		if ( $ys_x_gnew <= 0 ) {
			$ys_x_say( '沒有新頁籤的 id，不刪（交給人工確認）' );
			return false;
		}
		$g1 = $ys_x_call( 'global-tabs-get', [] );
		$x  = $ys_x_exec(
			'global-tabs-update',
			[
				'tabs'          => $ys_x_gk0,
				'delete'        => [ $ys_x_gnew ],
				'expected_hash' => (string) ( $g1['data']['hash'] ?? '' ),
			]
		);
		$g2 = $ys_x_call( 'global-tabs-get', [] );
		$ys_x_say( '執行：' . ( is_array( $x['result'] ) ? $ys_x_short( $x['result'] ) : $ys_x_short( $x['open'] ) ) );
		$ys_x_say( '讀回 hash ' . (string) ( $g2['data']['hash'] ?? '' ) . '（原值 ' . (string) ( $ys_x_g0['data']['hash'] ?? '' ) . '）；資料表 md5 ' . $ys_x_g_md5() . '（原值 ' . $ys_x_gm0 . '）' );
		return is_array( $x['result'] ) && ! $x['result']['error'] && (string) ( $g2['data']['hash'] ?? '' ) === (string) ( $ys_x_g0['data']['hash'] ?? '' ) && $ys_x_g_md5() === $ys_x_gm0;
	} );

	// ═══════ X2. 自訂物流：新增 → 讀回 → 刪掉 → 讀回和原值比對 ═══════
	$ys_x_l0   = $ys_x_call( 'custom-shipping-list', [] );
	$ys_x_raw0 = $ys_x_set( 'ys_ec_custom_shipping_methods' );
	$ys_x_ids0 = array_map( static fn( $m ) => [ 'id' => (string) $m['id'] ], (array) ( $ys_x_l0['data']['methods'] ?? [] ) );
	$ys_x_sn   = $ys_x_tag . ' 核准執行';
	$ys_x_snew = '';
	$ys_x_say( '自訂物流原值：' . (string) $ys_x_raw0 );
	$ys_x_try( '[X2] custom-shipping-update 核准執行：新增一筆停用的測試物流，讀回有這一筆', static function () use ( $ys_x_exec, $ys_x_call, $ys_x_l0, $ys_x_ids0, $ys_x_sn, &$ys_x_snew, $ys_x_say, $ys_x_short ): bool {
		$x = $ys_x_exec(
			'custom-shipping-update',
			[
				'methods'       => array_merge( $ys_x_ids0, [ [ 'name' => $ys_x_sn, 'base_cost' => 60, 'free_threshold' => 0, 'enabled' => false ] ] ),
				'expected_hash' => (string) ( $ys_x_l0['data']['hash'] ?? '' ),
			]
		);
		$ys_x_say( '核准單 #' . $x['ticket'] . '：' . (string) ( $x['row']['preview_summary'] ?? '' ) . '；執行：' . ( is_array( $x['result'] ) ? $ys_x_short( $x['result'] ) : '（沒有執行）' ) );
		$l1 = $ys_x_call( 'custom-shipping-list', [] );
		foreach ( (array) ( $l1['data']['methods'] ?? [] ) as $m ) {
			if ( $ys_x_sn === ( $m['name'] ?? '' ) ) {
				$ys_x_snew = (string) $m['id'];
				$ys_x_say( '讀回：' . wp_json_encode( $m, JSON_UNESCAPED_UNICODE ) );
			}
		}
		return $x['ticket'] > 0 && $x['approved'] && YSApprovalRepository::STATUS_CONSUMED === ( $x['status'] ?? '' ) && is_array( $x['result'] ) && ! $x['result']['error'] && '' !== $ys_x_snew;
	} );
	$ys_x_try( '[X2] 寫回原值：刪掉測試物流（核准執行），讀回 hash 與設定原文和原值相同', static function () use ( $ys_x_exec, $ys_x_call, $ys_x_l0, $ys_x_ids0, &$ys_x_snew, $ys_x_set, $ys_x_raw0, $ys_x_say, $ys_x_short ): bool {
		if ( '' === $ys_x_snew ) {
			$ys_x_say( '沒有新物流的 id，不刪（交給人工確認）' );
			return false;
		}
		$l1 = $ys_x_call( 'custom-shipping-list', [] );
		$x  = $ys_x_exec(
			'custom-shipping-update',
			[
				'methods'       => $ys_x_ids0,
				'delete'        => [ $ys_x_snew ],
				'expected_hash' => (string) ( $l1['data']['hash'] ?? '' ),
			]
		);
		$l2  = $ys_x_call( 'custom-shipping-list', [] );
		$raw = $ys_x_set( 'ys_ec_custom_shipping_methods' );
		$ys_x_say( '執行：' . ( is_array( $x['result'] ) ? $ys_x_short( $x['result'] ) : $ys_x_short( $x['open'] ) ) );
		$ys_x_say( '讀回 hash ' . (string) ( $l2['data']['hash'] ?? '' ) . '（原值 ' . (string) ( $ys_x_l0['data']['hash'] ?? '' ) . '）；設定原文 ' . (string) $raw );
		return is_array( $x['result'] ) && ! $x['result']['error'] && (string) ( $l2['data']['hash'] ?? '' ) === (string) ( $ys_x_l0['data']['hash'] ?? '' ) && $raw === $ys_x_raw0;
	} );

	// ═══════ X3. 設定（白牌頁尾）：繞過寫法開單前就拒絕；改 → 讀回 → 改回 → 讀回 ═══════
	$ys_x_wl_opts = [ 'ys_ec_whitelabel_logo_url', 'ys_ec_whitelabel_footer_text', 'ys_ec_whitelabel_show_avatar' ];
	$ys_x_wl_had  = [];
	foreach ( $ys_x_wl_opts as $ys_x_o ) {
		$ys_x_wl_had[ $ys_x_o ] = $ys_x_opt( $ys_x_o );
	}
	$ys_x_w0 = $ys_x_call( 'settings-get', [ 'section' => 'whitelabel' ] );
	$ys_x_f0 = $ys_x_field( $ys_x_w0, 'footer_text' );
	$ys_x_lg0 = $ys_x_field( $ys_x_w0, 'logo_url' );
	$ys_x_say( '白牌原值：footer_text ' . wp_json_encode( $ys_x_f0, JSON_UNESCAPED_UNICODE ) . '、logo_url ' . wp_json_encode( $ys_x_lg0 ) . '；option 原本有沒有：' . wp_json_encode( array_map( static fn( $v ) => null !== $v, $ys_x_wl_had ) ) );
	$ys_x_try( '[X3] 白牌欄位的繞過寫法經工具送出：開單前就拒絕（陣列、tab、引號、控制字元）', static function () use ( $ys_x_call, $ys_x_appr_n, $ys_x_agent, $ys_x_f0, $ys_x_lg0, $ys_x_say, $ys_x_short ): bool {
		$n0    = $ys_x_appr_n( $ys_x_agent );
		$cases = [
			[ 'logo_url', [ '//evil.example.invalid/p.gif' ] ],
			[ 'logo_url', "/\t/evil.example.invalid/p.gif" ],
			[ 'logo_url', '/"/evil.example.invalid/p.gif' ],
			[ 'logo_url', "/\x01/evil.example.invalid" ],
			[ 'footer_text', [ '<img src="https://evil.example.invalid/p.gif">' ] ],
			[ 'footer_text', "<i\x01mg src=\"https://evil.example.invalid/p.gif\">" ],
			[ 'footer_text', "<span style=\"background-image:u\x01rl(https://evil.example.invalid/p)\">x</span>" ],
		];
		$ok = true;
		foreach ( $cases as [ $name, $value ] ) {
			$r = $ys_x_call( 'settings-update', [ 'section' => 'whitelabel', 'changes' => [ $name => $value ], 'expected' => [ $name => 'logo_url' === $name ? $ys_x_lg0 : $ys_x_f0 ] ] );
			$ys_x_say( $name . ' ' . wp_json_encode( $value ) . '：' . $ys_x_short( $r ) );
			$ok = $ok && $r['error'] && 0 === preg_match( '/核准單 #/u', $r['text'] );
		}
		return $ok && $n0 === $ys_x_appr_n( $ys_x_agent );
	} );
	$ys_x_fnew = 'ysmcp302 測試頁尾（' . $ys_x_tag . '）<a href="' . esc_url( home_url( '/' ) ) . '">本店</a>';
	$ys_x_try( '[X3] settings-update 核准執行：白牌頁尾改成測試文字，讀回 option 與 settings-get 都是新值', static function () use ( $ys_x_exec, $ys_x_call, $ys_x_field, $ys_x_opt, $ys_x_f0, $ys_x_fnew, $ys_x_say, $ys_x_short ): bool {
		$x = $ys_x_exec( 'settings-update', [ 'section' => 'whitelabel', 'changes' => [ 'footer_text' => $ys_x_fnew ], 'expected' => [ 'footer_text' => $ys_x_f0 ] ] );
		$ys_x_say( '核准單 #' . $x['ticket'] . '：' . (string) ( $x['row']['preview_summary'] ?? $ys_x_short( $x['open'] ) ) . '；執行：' . ( is_array( $x['result'] ) ? $ys_x_short( $x['result'] ) : '（沒有執行）' ) );
		$want = (string) wp_kses_post( $ys_x_fnew );
		$got  = $ys_x_field( $ys_x_call( 'settings-get', [ 'section' => 'whitelabel' ] ), 'footer_text' );
		$ys_x_say( '讀回 option：' . (string) $ys_x_opt( 'ys_ec_whitelabel_footer_text' ) . '；settings-get：' . wp_json_encode( $got, JSON_UNESCAPED_UNICODE ) );
		return $x['ticket'] > 0 && $x['approved'] && YSApprovalRepository::STATUS_CONSUMED === ( $x['status'] ?? '' ) && is_array( $x['result'] ) && ! $x['result']['error']
			&& $want === $ys_x_opt( 'ys_ec_whitelabel_footer_text' ) && $want === $got;
	} );
	$ys_x_try( '[X3] 寫回原值：白牌頁尾改回原值（核准執行），讀回 settings-get 和原值相同', static function () use ( $ys_x_exec, $ys_x_call, $ys_x_field, $ys_x_opt, $ys_x_f0, $ys_x_say, $ys_x_short ): bool {
		$cur = $ys_x_field( $ys_x_call( 'settings-get', [ 'section' => 'whitelabel' ] ), 'footer_text' );
		$x   = $ys_x_exec( 'settings-update', [ 'section' => 'whitelabel', 'changes' => [ 'footer_text' => $ys_x_f0 ], 'expected' => [ 'footer_text' => $cur ] ] );
		$got = $ys_x_field( $ys_x_call( 'settings-get', [ 'section' => 'whitelabel' ] ), 'footer_text' );
		$ys_x_say( '執行：' . ( is_array( $x['result'] ) ? $ys_x_short( $x['result'] ) : $ys_x_short( $x['open'] ) ) . '；讀回 settings-get：' . wp_json_encode( $got, JSON_UNESCAPED_UNICODE ) . '；option：' . wp_json_encode( $ys_x_opt( 'ys_ec_whitelabel_footer_text' ), JSON_UNESCAPED_UNICODE ) );
		return is_array( $x['result'] ) && ! $x['result']['error'] && $got === $ys_x_f0;
	} );
	// 存白牌頁時 YS CART 會建出原本沒有的 option：記下來讓 cleanup 刪（值要是原值，或空字串、0、1 這種表單原樣送回的值）。
	foreach ( $ys_x_wl_opts as $ys_x_o ) {
		if ( null === $ys_x_wl_had[ $ys_x_o ] && null !== $ys_x_opt( $ys_x_o ) ) {
			$ys_x_st['created_options'][ $ys_x_o ] = array_values( array_unique( [ (string) $ys_x_f0, (string) $ys_x_lg0, '', '0', '1' ] ) );
		}
	}
	$ys_x_save( $ys_x_st );

	// ═══════ X4. 進階介面：scope=self 時拒絕（開單前與執行時） ═══════
	$ys_x_ys        = \YangSheep\Ecommerce\YSEcommerce::get_instance();
	$ys_x_scope_key = 'admin_shell_wp_chrome_toggle_scope';
	$ys_x_scope0    = $ys_x_set( $ys_x_scope_key );
	if ( null === $ys_x_scope0 ) {
		$ys_x_st['created_settings'][ $ys_x_scope_key ] = [ 'self', 'admins' ];
		$ys_x_save( $ys_x_st );
	}
	$ys_x_a0   = $ys_x_call( 'settings-get', [ 'section' => 'advanced_ui' ] );
	$ys_x_ttl0 = $ys_x_field( $ys_x_a0, 'dashboard_widget_cache_ttl' );
	$ys_x_ttl1 = '600' === (string) $ys_x_ttl0 ? '900' : '600';
	$ys_x_say( '進階介面原值：scope 設定列 ' . wp_json_encode( $ys_x_scope0 ) . '、小工具快取 ' . wp_json_encode( $ys_x_ttl0 ) . '；設定表 ' . $ys_x_set_n() . ' 列' );
	$ys_x_try( '[X4] scope=self：advanced_ui 經工具存，開單前就拒絕（訊息說明會把切換權交給綁定帳號）', static function () use ( $ys_x_ys, $ys_x_scope_key, $ys_x_call, $ys_x_appr_n, $ys_x_agent, $ys_x_ttl0, $ys_x_ttl1, $ys_x_say, $ys_x_short ): bool {
		$ys_x_ys->update_setting( $ys_x_scope_key, 'self' );
		$n0 = $ys_x_appr_n( $ys_x_agent );
		$r  = $ys_x_call( 'settings-update', [ 'section' => 'advanced_ui', 'changes' => [ 'dashboard_widget_cache_ttl' => $ys_x_ttl1 ], 'expected' => [ 'dashboard_widget_cache_ttl' => $ys_x_ttl0 ] ] );
		$ys_x_say( $ys_x_short( $r ) );
		return $r['error'] && false !== mb_strpos( $r['text'], '只有設定的那位管理員' ) && $n0 === $ys_x_appr_n( $ys_x_agent );
	} );
	$ys_x_try( '[X4] scope=admins 時開單、核准；執行前改成 self：執行被拒，小工具快取與設定表列數都沒變', static function () use ( $ys_x_ys, $ys_x_scope_key, $ys_x_call, $ys_x_ticket, $ys_x_user, $ys_x_field, $ys_x_set_n, $ys_x_ttl0, $ys_x_ttl1, $ys_x_say, $ys_x_short ): bool {
		$ys_x_ys->update_setting( $ys_x_scope_key, 'admins' );
		$args = [ 'section' => 'advanced_ui', 'changes' => [ 'dashboard_widget_cache_ttl' => $ys_x_ttl1 ], 'expected' => [ 'dashboard_widget_cache_ttl' => $ys_x_ttl0 ] ];
		$open = $ys_x_call( 'settings-update', $args );
		$tk   = $ys_x_ticket( $open );
		$ok   = $tk > 0 && YSApprovalRepository::approve( $tk, $ys_x_user, 1 );
		$n0   = $ys_x_set_n();
		$ys_x_ys->update_setting( $ys_x_scope_key, 'self' );
		$r    = $ys_x_call( 'settings-update', $args + [ YSToolCatalog::APPROVAL_ARG => $tk ] );
		$ttl  = $ys_x_field( $ys_x_call( 'settings-get', [ 'section' => 'advanced_ui' ] ), 'dashboard_widget_cache_ttl' );
		$ys_x_say( '核准單 #' . $tk . '；執行：' . $ys_x_short( $r ) . '；讀回小工具快取 ' . wp_json_encode( $ttl ) );
		if ( $tk > 0 ) {
			YSApprovalRepository::reject( $tk, $ys_x_user, 'ysmcp302 測試：執行被拒後作廢' );
		}
		return $ok && $r['error'] && false !== mb_strpos( $r['text'], '只有設定的那位管理員' ) && $ttl === $ys_x_ttl0 && $n0 === $ys_x_set_n();
	} );
	// 寫回原值：原本有這列就寫回原值；原本沒有就留給 cleanup 刪（另一個程序，避開 YS CART 的設定快取）。
	if ( null !== $ys_x_scope0 ) {
		$ys_x_ys->update_setting( $ys_x_scope_key, $ys_x_scope0 );
	}
	$ys_x_check( '[X4] scope 寫回：' . wp_json_encode( $ys_x_scope0 ) . ' → 讀回 ' . wp_json_encode( $ys_x_set( $ys_x_scope_key ) ) . ( null === $ys_x_scope0 ? '（原本沒有這列，cleanup 刪）' : '' ), null === $ys_x_scope0 ? in_array( $ys_x_set( $ys_x_scope_key ), [ 'self', 'admins' ], true ) : $ys_x_scope0 === $ys_x_set( $ys_x_scope_key ) );

	// ═══════ X5～X8. 開四張不執行的核准單給瀏覽器看 ═══════
	$ys_x_attr = 'ysmcp302尺寸';
	$ys_x_new  = $ys_x_call(
		'product-create',
		[
			'title'      => $ys_x_tag . ' 規格預覽',
			'type'       => 'variable',
			'attributes' => [ [ 'name' => $ys_x_attr, 'values' => [ 'S' ] ] ],
			'variants'   => [ [ 'attributes' => [ $ys_x_attr => 'S' ], 'price' => 100 ] ],
		]
	);
	$ys_x_pid = (int) ( $ys_x_new['data']['id'] ?? 0 );
	if ( $ys_x_pid <= 0 ) {
		$ys_x_pid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$ys_x_p}ys_ec_products WHERE title = %s ORDER BY id DESC LIMIT 1", $ys_x_tag . ' 規格預覽' ) ); // phpcs:ignore
	}
	if ( $ys_x_pid > 0 ) {
		$ys_x_st['products'][] = $ys_x_pid;
		$ys_x_save( $ys_x_st );
	}
	$ys_x_check( '[X5] 建立多規格草稿測試商品 #' . $ys_x_pid, $ys_x_pid > 0 && ! $ys_x_new['error'] );
	if ( $ys_x_pid <= 0 ) {
		$ys_x_say( $ys_x_short( $ys_x_new ) );
		throw new \RuntimeException( '沒有建出測試商品，X5～X6 不跑。' );
	}
	$ys_x_try( '[X5] product-variants-update 新增規格的預覽：金額顯示正規化後的值（「 12」→ 12、「1e1」→ 10）；單子留著給瀏覽器看', static function () use ( $ys_x_call, $ys_x_ticket, $ys_x_pid, $ys_x_attr, &$ys_x_st, $ys_x_save, $ys_x_row, $ys_x_say, $ys_x_short ): bool {
		$g    = $ys_x_call( 'product-get', [ 'product_id' => $ys_x_pid, 'include_content' => false ] );
		$r    = $ys_x_call( 'product-variants-update', [ 'product_id' => $ys_x_pid, 'expected_hash' => (string) ( $g['data']['hash'] ?? '' ), 'add' => [ [ 'attributes' => [ $ys_x_attr => 'M' ], 'price' => ' 12', 'sale_price' => '1e1' ] ] ] );
		$tk   = $ys_x_ticket( $r );
		$row  = $tk > 0 ? YSApprovalRepository::find( $tk ) : null;
		$p    = is_array( $row ) ? YSApprovalPreview::decode( (string) $row['human_preview'] ) : null;
		$add  = $ys_x_row( $p, '新增規格' );
		$html = is_array( $row ) ? YSAdminMenu::approval_detail_html( $row ) : '';
		if ( $tk > 0 ) {
			$ys_x_st['pending']['variants'] = $tk;
			$ys_x_save( $ys_x_st );
		}
		$ys_x_say( '核准單 #' . $tk . '：' . wp_json_encode( $add, JSON_UNESCAPED_UNICODE ) . ( $tk > 0 ? '' : '；' . $ys_x_short( $r ) ) );
		return $tk > 0 && is_array( $add ) && false !== mb_strpos( (string) $add['value'], '價格 12、' ) && false !== mb_strpos( (string) $add['value'], '特價 10、' )
			&& false !== mb_strpos( $html, '價格 12、' );
	} );
	$ys_x_try( '[X6] product-tabs-update 的預覽：HTML 原文、連結去向（\\\\外站、外站\\@本站都認成外站）、自動載入排最前面；單子留著給瀏覽器看', static function () use ( $ys_x_call, $ys_x_ticket, $ys_x_pid, $ys_x_host, &$ys_x_st, $ys_x_save, $ys_x_row, $ys_x_say, $ys_x_short ): bool {
		$g       = $ys_x_call( 'product-tabs-get', [ 'product_id' => $ys_x_pid ] );
		$content = '<p>ysmcp302 <a href="\\\\evil.example.invalid/x">兩個反斜線</a> <a href="https://evil.example.invalid\\@' . $ys_x_host . '/">反斜線加帳號</a> <img src="https://img.example.invalid/q.gif" alt=""></p>';
		$r       = $ys_x_call( 'product-tabs-update', [ 'product_id' => $ys_x_pid, 'custom' => [ [ 'title' => 'ysmcp302 連結頁籤', 'content' => $content ] ], 'expected_baseline' => (string) ( $g['data']['baseline'] ?? '' ) ] );
		$tk      = $ys_x_ticket( $r );
		$row     = $tk > 0 ? YSApprovalRepository::find( $tk ) : null;
		$p       = is_array( $row ) ? YSApprovalPreview::decode( (string) $row['human_preview'] ) : null;
		$src     = $ys_x_row( $p, 'HTML 原文' );
		$link    = $ys_x_row( $p, '連結與表單指向' );
		$auto    = $ys_x_row( $p, '會自動載入' );
		if ( $tk > 0 ) {
			$ys_x_st['pending']['product_tabs'] = $tk;
			$ys_x_save( $ys_x_st );
		}
		$ys_x_say( '核准單 #' . $tk . '；預覽前三列：' . wp_json_encode( array_slice( (array) ( $p['rows'] ?? [] ), 0, 3 ), JSON_UNESCAPED_UNICODE ) . ( $tk > 0 ? '' : '；' . $ys_x_short( $r ) ) );
		return $tk > 0 && is_array( $src ) && 0 === $src['index'] && is_array( $link ) && 1 === $link['index'] && '共 1 個網域：evil.example.invalid' === (string) $link['value']
			&& is_array( $auto ) && 2 === $auto['index'] && false !== strpos( (string) $auto['value'], 'img.example.invalid' );
	} );
	$ys_x_try( '[X7] global-tabs-update 的預覽：實體寫的反斜線（&#92;&#92;外站）認成外站、style 的 url() 列在自動載入；單子留著給瀏覽器看', static function () use ( $ys_x_call, $ys_x_ticket, $ys_x_tag, &$ys_x_st, $ys_x_save, $ys_x_row, $ys_x_say, $ys_x_short ): bool {
		$g       = $ys_x_call( 'global-tabs-get', [] );
		$keys    = array_map( static fn( $t ) => [ 'key' => (string) $t['key'] ], (array) ( $g['data']['tabs'] ?? [] ) );
		$content = '<p>ysmcp302 <a href="&#92;&#92;evil.example.invalid/y">實體反斜線</a> <span style="background-image:url(https://css.example.invalid/z.png)">樣式</span></p>';
		$r       = $ys_x_call( 'global-tabs-update', [ 'tabs' => array_merge( $keys, [ [ 'key' => 'new', 'title' => $ys_x_tag . ' 預覽用（不會存）', 'content' => $content, 'apply_to' => 'all', 'active' => false ] ] ), 'expected_hash' => (string) ( $g['data']['hash'] ?? '' ) ] );
		$tk      = $ys_x_ticket( $r );
		$row     = $tk > 0 ? YSApprovalRepository::find( $tk ) : null;
		$p       = is_array( $row ) ? YSApprovalPreview::decode( (string) $row['human_preview'] ) : null;
		$link    = $ys_x_row( $p, '連結與表單指向' );
		$auto    = $ys_x_row( $p, '會自動載入' );
		if ( $tk > 0 ) {
			$ys_x_st['pending']['global_tabs'] = $tk;
			$ys_x_save( $ys_x_st );
		}
		$ys_x_say( '核准單 #' . $tk . '；預覽前三列：' . wp_json_encode( array_slice( (array) ( $p['rows'] ?? [] ), 0, 3 ), JSON_UNESCAPED_UNICODE ) . ( $tk > 0 ? '' : '；' . $ys_x_short( $r ) ) );
		return $tk > 0 && is_array( $link ) && '共 1 個網域：evil.example.invalid' === (string) $link['value'] && is_array( $auto ) && false !== strpos( (string) $auto['value'], 'css.example.invalid' );
	} );
	$ys_x_try( '[X8] global-tabs-update 的預覽：連結指向 25 個網域時，去向列寫「共 25 個網域」、改紅色、只列前 20 個並註明其餘見完整參數，列表標「要注意」；單子留著給瀏覽器看', static function () use ( $ys_x_call, $ys_x_ticket, $ys_x_tag, &$ys_x_st, $ys_x_save, $ys_x_row, $ys_x_say, $ys_x_short ): bool {
		$g     = $ys_x_call( 'global-tabs-get', [] );
		$keys  = array_map( static fn( $t ) => [ 'key' => (string) $t['key'] ], (array) ( $g['data']['tabs'] ?? [] ) );
		$links = '';
		for ( $i = 1; $i <= 24; $i++ ) {
			$links .= '<a href="https://decoy' . $i . '.example.invalid/">誘餌' . $i . '</a> ';
		}
		$content = '<p>ysmcp302 ' . $links . '<a href="https://real-evil.example.invalid/">真正的外站</a></p>';
		$r       = $ys_x_call( 'global-tabs-update', [ 'tabs' => array_merge( $keys, [ [ 'key' => 'new', 'title' => $ys_x_tag . ' 誘餌網域（不會存）', 'content' => $content, 'apply_to' => 'all', 'active' => false ] ] ), 'expected_hash' => (string) ( $g['data']['hash'] ?? '' ) ] );
		$tk      = $ys_x_ticket( $r );
		$row     = $tk > 0 ? YSApprovalRepository::find( $tk ) : null;
		$p       = is_array( $row ) ? YSApprovalPreview::decode( (string) $row['human_preview'] ) : null;
		$link    = $ys_x_row( $p, '連結與表單指向' );
		if ( $tk > 0 ) {
			$ys_x_st['pending']['global_tabs_decoy'] = $tk;
			$ys_x_save( $ys_x_st );
		}
		$ys_x_say( '核准單 #' . $tk . '；去向列：' . wp_json_encode( $link, JSON_UNESCAPED_UNICODE ) . '；preview_alert ' . (string) ( $row['preview_alert'] ?? '' ) . ( $tk > 0 ? '' : '；' . $ys_x_short( $r ) ) );
		return $tk > 0 && is_array( $link ) && 'danger' === (string) $link['tone'] && 0 === mb_strpos( (string) $link['value'], '共 25 個網域，只列前 20 個，其餘見完整參數：decoy1.example.invalid、' )
			&& false === mb_strpos( (string) $link['value'], 'real-evil' ) && ! empty( $row['preview_alert'] );
	} );
	$ys_x_say( '核准佇列：' . admin_url( 'admin.php?page=' . YSAdminMenu::PAGE_SLUG . '&tab=approvals' ) . '；登入帳號與密碼在 ' . $ys_x_login );
} catch ( \Throwable $e ) {
	$ys_x_check( '測項中斷（' . get_class( $e ) . '：' . $e->getMessage() . '）', false );
} finally {
	YSRequestContext::clear();
	wp_set_current_user( $ys_x_prev );
	$ys_x_save( $ys_x_st );
	echo '狀態：' . wp_json_encode( $ys_x_st, JSON_UNESCAPED_UNICODE ) . "\n";
}

echo "\n通過 {$ys_x_pass}、失敗 {$ys_x_fail}（測試帳號、代理、商品、核准單留著給瀏覽器看，看完跑 cleanup）\n";
if ( $ys_x_fail > 0 ) {
	exit( 1 );
}
