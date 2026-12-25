<?php
/**
 * YS MCP 0.4（YS CART 3.0.2）在 DEV 的整段實測：經 YSToolCaller 走真的授權、核准、預覽、執行流程（在 WordPress 內執行）
 *
 * 用法（DEV，YS CART 3.0.2 以上）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-302-dev.php
 *
 * 自己建、自己清（標記 ysmcp302- 加亂數）：一個管理員測試帳號、一個代理與授權、一件草稿測試商品（含它的頁籤）。
 * 不寫網站設定：全站頁籤、自訂物流、設定修改只開核准單、看預覽，然後拒絕核准單，再確認拿被拒的單號重送會被擋、資料沒變。
 * 商品頁籤只改自己建的測試商品。結束時刪商品（垃圾桶＋永久刪除）、刪代理與核准單、刪測試帳號，並讀回確認。
 *
 * 任何一項失敗：印出 FAIL 並以非 0 結束。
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
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartAdmin;
use YangSheep\MCP\Tools\YSCart\YSCartAdminSession;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;
use YangSheep\MCP\Tools\YSCart\YSCartTabTools;

require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;
$ys_d_fail  = 0;
$ys_d_pass  = 0;
$ys_d_check = static function ( string $label, bool $ok ) use ( &$ys_d_fail, &$ys_d_pass ): void {
	if ( $ok ) {
		++$ys_d_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_d_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_d_say = static function ( string $text ): void {
	echo '      ' . $text . "\n";
};
$ys_d_try = static function ( string $label, callable $fn ) use ( $ys_d_check ): void {
	try {
		$ys_d_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_d_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 200 ) . '）', false );
	}
};

// 經 tools/call 的完整流程呼叫一支 yscart 工具。
$ys_d_call = static function ( string $tool, array $args ): array {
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
$ys_d_ticket = static fn( array $r ): int => 1 === preg_match( '/核准單 #(\d+)/u', $r['text'], $m ) ? (int) $m[1] : 0;
$ys_d_short  = static fn( array $r ): string => mb_substr( $r['text'], 0, 240 );

// ── 前提 ──
if ( ! YSCartTabTools::available() ) {
	echo "這個站沒有 YS CART 3.0.2 的商品頁籤，不跑。\n";
	return;
}

$ys_d_tag     = 'ysmcp302-' . strtolower( wp_generate_password( 6, false ) );
$ys_d_prev    = get_current_user_id();
$ys_d_user    = 0;
$ys_d_agent   = 0;
$ys_d_product = 0;
$ys_d_p       = $wpdb->prefix;
$ys_d_log_max = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$ys_d_p}ys_ec_logs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$ys_d_g_md5   = static fn(): string => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT * FROM {$ys_d_p}ys_ec_global_tabs ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore
$ys_d_s_crc   = static fn(): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT CRC32(setting_value) FROM {$ys_d_p}ys_ec_settings WHERE setting_key = %s", 'ys_ec_custom_shipping_methods' ) ); // phpcs:ignore
$ys_d_appr_n  = static fn( int $agent ): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $agent ) ); // phpcs:ignore
echo "標記：{$ys_d_tag}；YS CART " . ( defined( 'YS_ECOMMERCE_VERSION' ) ? YS_ECOMMERCE_VERSION : '?' ) . "\n";

try {
	add_filter( 'send_password_change_email', '__return_false' );
	add_filter( 'send_email_change_email', '__return_false' );
	$ys_d_user = wp_insert_user(
		[
			'user_login' => $ys_d_tag . '-adm',
			'user_email' => $ys_d_tag . '-adm@example.invalid',
			'user_pass'  => wp_generate_password( 24 ),
			'role'       => 'administrator',
		]
	);
	if ( is_wp_error( $ys_d_user ) ) {
		throw new \RuntimeException( '建立測試帳號失敗：' . $ys_d_user->get_error_message() );
	}
	$ys_d_user = (int) $ys_d_user;
	wp_set_current_user( $ys_d_user );

	// YS CART／YS MENU 的後台頁可見性：新管理員看不到的話，寫入測項跑不了（不改 YS MENU 設定）。
	$ys_d_router = '\YangSheep\Ecommerce\Permission\YSMenuRouter';
	$ys_d_pages  = [];
	foreach ( [ 'ys-ec-products', 'ys-ec-settings', 'ys-ec-shipping' ] as $ys_d_slug ) {
		$ys_d_pages[ $ys_d_slug ] = class_exists( $ys_d_router ) && true === $ys_d_router::current_user_can_access_admin_slug( $ys_d_slug );
	}
	$ys_d_say( '測試帳號看得到的後台頁：' . wp_json_encode( $ys_d_pages ) );
	if ( in_array( false, $ys_d_pages, true ) ) {
		throw new \RuntimeException( '新建的管理員看不到 YS CART 後台頁（可能是 YS MENU 的外掛使用權限），不改站上設定，停在這裡。' );
	}

	$ys_d_r = YSAgentRepository::create( [ 'name' => $ys_d_tag, 'user_id' => $ys_d_user ], $ys_d_user );
	if ( ! is_array( $ys_d_r ) ) {
		throw new \RuntimeException( '建立代理失敗：' . ( is_wp_error( $ys_d_r ) ? $ys_d_r->get_error_message() : '?' ) );
	}
	$ys_d_agent = (int) $ys_d_r[0];
	foreach (
		[
			'status'                 => 'auto',
			'global-tabs-get'        => 'auto',
			'global-tabs-update'     => 'approval',
			'product-tabs-get'       => 'auto',
			'product-tabs-update'    => 'auto',
			'custom-shipping-list'   => 'auto',
			'custom-shipping-update' => 'approval',
			'settings-get'           => 'auto',
			'settings-update'        => 'approval',
			'product-create'         => 'auto',
			'api-keys-list'          => 'auto',
		] as $ys_d_tool => $ys_d_mode
	) {
		YSGrantRepository::set( $ys_d_agent, 'ys-mcp/yscart-' . $ys_d_tool, $ys_d_mode, YSGrantRepository::SET_BY_ADMIN );
	}
	YSRequestContext::set( (array) YSAgentRepository::find( $ys_d_agent ), '127.0.0.1' );

	// ═══════ 1. 註冊與狀態 ═══════
	$ys_d_try( '[1] 3.0.2 註冊頁籤 4 支、自訂物流 2 支；API 金鑰工具跟著 YS CART 有沒有金鑰類別', static function () use ( $ys_d_say ): bool {
		$have = [];
		foreach ( [ 'global-tabs-get', 'global-tabs-update', 'product-tabs-get', 'product-tabs-update', 'custom-shipping-list', 'custom-shipping-update', 'api-keys-list' ] as $t ) {
			$have[ $t ] = wp_get_ability( 'ys-mcp/yscart-' . $t ) instanceof \WP_Ability;
		}
		$keys_class = class_exists( '\YangSheep\Ecommerce\Security\Api\YSApiKeyService' );
		$ys_d_say( '註冊：' . wp_json_encode( $have ) . '；YS CART 有 API 金鑰類別：' . ( $keys_class ? '是' : '否' ) );
		unset( $have['api-keys-list'] );
		return ! in_array( false, $have, true ) && ( wp_get_ability( 'ys-mcp/yscart-api-keys-list' ) instanceof \WP_Ability ) === $keys_class;
	} );
	$ys_d_try( '[1] yscart-status：幣別、金額位數、3.0.2 功能', static function () use ( $ys_d_call, $ys_d_say ): bool {
		$r = $ys_d_call( 'status', [] );
		$d = (array) $r['data'];
		$ys_d_say( '幣別 ' . ( $d['currency'] ?? '?' ) . '、位數 ' . ( $d['money_decimals'] ?? '?' ) . '、功能 ' . wp_json_encode( $d['features'] ?? null ) );
		return ! $r['error'] && 1 === preg_match( '/^[A-Z]{3}$/', (string) ( $d['currency'] ?? '' ) ) && true === ( $d['features']['product_tabs'] ?? null ) && true === ( $d['features']['custom_shipping'] ?? null );
	} );

	$ys_d_try( '[1] yscart-api-keys-list（有註冊時）：只回白名單中繼資料，或照實回報 YS CART 還沒就緒', static function () use ( $ys_d_call, $ys_d_say, $ys_d_short ): bool {
		if ( ! wp_get_ability( 'ys-mcp/yscart-api-keys-list' ) instanceof \WP_Ability ) {
			$ys_d_say( '沒有註冊，略過（算 PASS）' );
			return true;
		}
		$r    = $ys_d_call( 'api-keys-list', [] );
		$text = $r['text'];
		$ys_d_say( $ys_d_short( $r ) );
		$bad = 1 === preg_match( '/"(secret|salt|fingerprint|secret_hash|source_rules|last_used_ip)"\s*:/', $text );
		if ( $r['error'] ) {
			return ! $bad && false !== strpos( $text, '還沒就緒' );
		}
		$d = (array) $r['data'];
		return ! $bad && is_array( $d['keys'] ?? null ) && array_key_exists( 'site_lock', $d ) && array_key_exists( 'master', $d );
	} );

	// ═══════ 2. 全站頁籤：讀、雜湊和後台表單一致、核准單、拒絕、資料不變 ═══════
	$ys_d_g0  = $ys_d_g_md5();
	$ys_d_get = $ys_d_call( 'global-tabs-get', [] );
	$ys_d_try( '[2] global-tabs-get：有 d、p 與 hash', static function () use ( $ys_d_get, $ys_d_say ): bool {
		$keys = array_column( (array) ( $ys_d_get['data']['tabs'] ?? [] ), 'key' );
		$ys_d_say( '頁籤列：' . implode( '、', $keys ) );
		return ! $ys_d_get['error'] && in_array( 'd', $keys, true ) && in_array( 'p', $keys, true ) && 32 === strlen( (string) ( $ys_d_get['data']['hash'] ?? '' ) );
	} );
	$ys_d_try( '[2] 資料表算的 hash＝後台設定表單算的 hash（驗證、預覽只讀資料表，執行時讀表單，兩邊要對得上）', static function () use ( $ys_d_get, $ys_d_say ): bool {
		$form_hash = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) {
				$page = YSCartAdmin::load_form( $s, YSCartTabTools::GLOBAL_PATH, YSCartTabTools::GLOBAL_MATCH );
				if ( is_wp_error( $page ) ) {
					return $page;
				}
				$rows = YSCartTabTools::form_global_rows( $page['form'] );
				return is_wp_error( $rows ) ? $rows : YSCartTabTools::global_hash( $rows );
			}
		);
		if ( is_wp_error( $form_hash ) ) {
			$ys_d_say( '讀表單失敗：' . $form_hash->get_error_message() );
			return false;
		}
		$ys_d_say( '資料表 ' . $ys_d_get['data']['hash'] . '／表單 ' . $form_hash );
		return $form_hash === $ys_d_get['data']['hash'];
	} );
	$ys_d_gtabs = array_map( static fn( $t ) => [ 'key' => (string) $t['key'] ], (array) ( $ys_d_get['data']['tabs'] ?? [] ) );
	$ys_d_gargs = [
		'tabs'          => array_merge( $ys_d_gtabs, [ [ 'key' => 'new', 'title' => $ys_d_tag . ' 預覽用（不會存）', 'content' => '<p>ysmcp302</p>', 'apply_to' => 'all', 'active' => false ] ] ),
		'expected_hash' => (string) ( $ys_d_get['data']['hash'] ?? '' ),
	];
	$ys_d_try( '[2] 過期的 expected_hash：開單前就拒絕（沒有新核准單）', static function () use ( $ys_d_call, $ys_d_gargs, $ys_d_appr_n, $ys_d_agent, $ys_d_short, $ys_d_say ): bool {
		$n0 = $ys_d_appr_n( $ys_d_agent );
		$r  = $ys_d_call( 'global-tabs-update', [ 'expected_hash' => str_repeat( '0', 32 ) ] + $ys_d_gargs );
		$ys_d_say( $ys_d_short( $r ) );
		return $r['error'] && false !== strpos( $r['text'], '被改過' ) && $n0 === $ys_d_appr_n( $ys_d_agent );
	} );
	$ys_d_gtk = 0;
	$ys_d_try( '[2] 新增一列（不執行）：開核准單，預覽有順序與新列、預覽沒有寫入', static function () use ( $ys_d_call, $ys_d_gargs, $ys_d_ticket, &$ys_d_gtk, $ys_d_say, $ys_d_short ): bool {
		$r          = $ys_d_call( 'global-tabs-update', $ys_d_gargs );
		$ys_d_gtk   = $ys_d_ticket( $r );
		$row        = $ys_d_gtk > 0 ? YSApprovalRepository::find( $ys_d_gtk ) : null;
		$p          = is_array( $row ) ? YSApprovalPreview::decode( (string) $row['human_preview'] ) : null;
		$ys_d_say( '核准單 #' . $ys_d_gtk . '：' . ( is_array( $row ) ? (string) $row['preview_summary'] : $ys_d_short( $r ) ) );
		if ( is_array( $p ) && ( '' !== (string) ( $p['error'] ?? '' ) || [] !== (array) ( $p['notes'] ?? [] ) ) ) {
			$ys_d_say( '預覽錯誤或註記：' . wp_json_encode( [ $p['error'] ?? '', $p['notes'] ?? [] ], JSON_UNESCAPED_UNICODE ) );
		}
		return $r['error'] && $ys_d_gtk > 0 && is_array( $p ) && '' === (string) ( $p['error'] ?? '' ) && [] === (array) ( $p['notes'] ?? [] ) && '' !== (string) $row['preview_summary'];
	} );
	$ys_d_try( '[2] 拒絕核准單後拿這個單號重送：擋下，全站頁籤資料表沒變', static function () use ( $ys_d_call, $ys_d_gargs, &$ys_d_gtk, $ys_d_user, $ys_d_g_md5, $ys_d_g0, $ys_d_tag ): bool {
		$rej = $ys_d_gtk > 0 && YSApprovalRepository::reject( $ys_d_gtk, $ys_d_user, $ys_d_tag . ' 測試：不執行' );
		$r   = $ys_d_call( 'global-tabs-update', $ys_d_gargs + [ YSToolCatalog::APPROVAL_ARG => $ys_d_gtk ] );
		return $rej && $r['error'] && $ys_d_g0 === $ys_d_g_md5();
	} );

	// ═══════ 3. 自訂物流：讀、位數、核准單、拒絕、資料不變 ═══════
	$ys_d_s0   = $ys_d_s_crc();
	$ys_d_list = $ys_d_call( 'custom-shipping-list', [] );
	$ys_d_try( '[3] custom-shipping-list：有 hash', static function () use ( $ys_d_list, $ys_d_say ): bool {
		$ys_d_say( '自訂物流 ' . count( (array) ( $ys_d_list['data']['methods'] ?? [] ) ) . ' 筆' );
		return ! $ys_d_list['error'] && 32 === strlen( (string) ( $ys_d_list['data']['hash'] ?? '' ) );
	} );
	$ys_d_sm   = array_map( static fn( $m ) => [ 'id' => (string) $m['id'] ], (array) ( $ys_d_list['data']['methods'] ?? [] ) );
	$ys_d_sarg = static fn( $cost ) => [
		'methods'       => array_merge( $ys_d_sm, [ [ 'name' => $ys_d_tag . ' 預覽用（不會存）', 'base_cost' => $cost, 'free_threshold' => 0, 'enabled' => false ] ] ),
		'expected_hash' => (string) ( $ys_d_list['data']['hash'] ?? '' ),
	];
	$ys_d_try( '[3] 金額位數超過商店幣別：開單前就拒絕', static function () use ( $ys_d_call, $ys_d_sarg, $ys_d_appr_n, $ys_d_agent, $ys_d_short, $ys_d_say ): bool {
		$dec = \YangSheep\MCP\Tools\YSCart\YSCartEnv::money_decimals();
		$n0  = $ys_d_appr_n( $ys_d_agent );
		$r   = $ys_d_call( 'custom-shipping-update', $ys_d_sarg( 0 === $dec ? '12.5' : '12.345' ) );
		$ys_d_say( $ys_d_short( $r ) );
		return $r['error'] && 0 === preg_match( '/核准單 #/u', $r['text'] ) && $n0 === $ys_d_appr_n( $ys_d_agent );
	} );
	$ys_d_try( '[3] 新增一筆（不執行）：開核准單、預覽沒有寫入；拒絕後重送擋下，自訂物流沒變', static function () use ( $ys_d_call, $ys_d_sarg, $ys_d_ticket, $ys_d_user, $ys_d_tag, $ys_d_s_crc, $ys_d_s0, $ys_d_say, $ys_d_short ): bool {
		$r   = $ys_d_call( 'custom-shipping-update', $ys_d_sarg( 60 ) );
		$tk  = $ys_d_ticket( $r );
		$row = $tk > 0 ? YSApprovalRepository::find( $tk ) : null;
		$p   = is_array( $row ) ? YSApprovalPreview::decode( (string) $row['human_preview'] ) : null;
		$ys_d_say( '核准單 #' . $tk . '：' . ( is_array( $row ) ? (string) $row['preview_summary'] : $ys_d_short( $r ) ) );
		$rej = $tk > 0 && YSApprovalRepository::reject( $tk, $ys_d_user, $ys_d_tag . ' 測試：不執行' );
		$re  = $ys_d_call( 'custom-shipping-update', $ys_d_sarg( 60 ) + [ YSToolCatalog::APPROVAL_ARG => $tk ] );
		return $tk > 0 && is_array( $p ) && '' === (string) ( $p['error'] ?? '' ) && [] === (array) ( $p['notes'] ?? [] ) && $rej && $re['error'] && $ys_d_s0 === $ys_d_s_crc();
	} );

	// ═══════ 4. 設定（1.5.0 起後台每一個設定頁都能改；不認得的在開單前就擋） ═══════
	$ys_d_try( '[4] 不明的欄位、沒有開放的設定頁（權限設置）：開單前就拒絕', static function () use ( $ys_d_call, $ys_d_appr_n, $ys_d_agent, $ys_d_say, $ys_d_short ): bool {
		$n0 = $ys_d_appr_n( $ys_d_agent );
		$a  = $ys_d_call( 'settings-update', [ 'section' => 'store_security', 'changes' => [ 'ysmcp302_x' => '1' ], 'expected' => [ 'ysmcp302_x' => '' ] ] );
		$b  = $ys_d_call( 'settings-update', [ 'section' => 'permissions', 'changes' => [ 'ysmcp302_x' => '1' ], 'expected' => [ 'ysmcp302_x' => '' ] ] );
		$c  = $ys_d_call( 'settings-update', [ 'section' => 'discount_settings', 'changes' => [ 'ysmcp302_unknown' => '1' ], 'expected' => [ 'ysmcp302_unknown' => '' ] ] );
		foreach ( [ $a, $b, $c ] as $x ) {
			$ys_d_say( $ys_d_short( $x ) );
		}
		return $a['error'] && $b['error'] && $c['error'] && $n0 === $ys_d_appr_n( $ys_d_agent );
	} );
	$ys_d_try( '[4] settings-get：安全分頁讀得到、有可以改的欄位；結帳分頁的訪客免 Email 可以改，YS CART 鎖住時寫原因', static function () use ( $ys_d_call, $ys_d_say ): bool {
		$sec = $ys_d_call( 'settings-get', [ 'section' => 'store_security' ] );
		$chk = $ys_d_call( 'settings-get', [ 'section' => 'store_checkout' ] );
		$sw  = array_filter( (array) ( $sec['data']['fields'] ?? [] ), static fn( $f ) => ! empty( $f['writable'] ) );
		$gue = null;
		foreach ( (array) ( $chk['data']['fields'] ?? [] ) as $f ) {
			if ( 'ys_ec_guest_email_optional' === ( $f['name'] ?? '' ) ) {
				$gue = ! empty( $f['writable'] ) || '' !== (string) ( $f['why_not'] ?? '' );
			}
		}
		$ys_d_say( '安全分頁 ' . count( (array) ( $sec['data']['fields'] ?? [] ) ) . ' 欄、可寫 ' . count( $sw ) . '；訪客免 Email 可以改或有原因：' . var_export( $gue, true ) );
		return ! $sec['error'] && ! $chk['error'] && [] !== $sw && ( null === $gue || true === $gue );
	} );

	// ═══════ 5. 商品頁籤：只改自己建的測試商品 ═══════
	$ys_d_try( '[5] product-create：新台幣商店帶小數價格直接拒絕、不建商品', static function () use ( $ys_d_call, $ys_d_tag, $wpdb, $ys_d_p, $ys_d_say, $ys_d_short ): bool {
		if ( 0 !== \YangSheep\MCP\Tools\YSCart\YSCartEnv::money_decimals() ) {
			$ys_d_say( '這個站的幣別有小數位，略過（算 PASS）' );
			return true;
		}
		$r = $ys_d_call( 'product-create', [ 'title' => $ys_d_tag . ' 小數價格', 'price' => '12.5' ] );
		$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ys_d_p}ys_ec_products WHERE title LIKE %s", $wpdb->esc_like( $ys_d_tag ) . '%' ) ); // phpcs:ignore
		$ys_d_say( $ys_d_short( $r ) );
		return $r['error'] && 0 === $n;
	} );
	$ys_d_new = $ys_d_call( 'product-create', [ 'title' => $ys_d_tag . ' 頁籤測試', 'price' => 100 ] );
	$ys_d_product = (int) ( $ys_d_new['data']['id'] ?? $ys_d_new['data']['product']['id'] ?? 0 );
	if ( $ys_d_product <= 0 ) {
		// 工具回失敗但 YS CART 其實建好了（例：導回參數不認得）：找出這次建的商品，讓收尾刪得到。
		$ys_d_product = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$ys_d_p}ys_ec_products WHERE title = %s ORDER BY id DESC LIMIT 1", $ys_d_tag . ' 頁籤測試' ) ); // phpcs:ignore
		if ( $ys_d_product > 0 ) {
			$ys_d_check( '[5] product-create 回失敗，但商品 #' . $ys_d_product . ' 其實建好了', false );
			$ys_d_say( $ys_d_short( $ys_d_new ) );
		}
	}
	$ys_d_title   =$ys_d_product > 0 ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$ys_d_p}ys_ec_products WHERE id = %d", $ys_d_product ) ) : ''; // phpcs:ignore
	$ys_d_check( '[5] 建立草稿測試商品 #' . $ys_d_product . '（讀回標題有標記）', $ys_d_product > 0 && 0 === strpos( $ys_d_title, $ys_d_tag ) );
	if ( $ys_d_product <= 0 || 0 !== strpos( $ys_d_title, $ys_d_tag ) ) {
		$ys_d_say( $ys_d_short( $ys_d_new ) );
		throw new \RuntimeException( '沒有建出測試商品，商品頁籤測項不跑。' );
	}
	$ys_d_pg0 = $ys_d_call( 'product-tabs-get', [ 'product_id' => $ys_d_product ] );
	$ys_d_b0  = (string) ( $ys_d_pg0['data']['baseline'] ?? '' );
	$ys_d_try( '[5] product-tabs-get：baseline 格式對、和商品編輯表單的 ys_ec_tabs_baseline 一樣', static function () use ( $ys_d_pg0, $ys_d_b0, $ys_d_product, $ys_d_say ): bool {
		$form_b = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $ys_d_product ) {
				$page = YSCartAdmin::load_form( $s, YSCartProductTools::edit_path( $ys_d_product ), YSCartProductTools::MATCH );
				return is_wp_error( $page ) ? $page : (string) $page['form']->value( 'ys_ec_tabs_baseline' );
			}
		);
		$ys_d_say( '資料表 ' . $ys_d_b0 . '／表單 ' . ( is_wp_error( $form_b ) ? $form_b->get_error_message() : $form_b ) . '；全域頁籤 ' . count( (array) ( $ys_d_pg0['data']['globals'] ?? [] ) ) . ' 個' );
		return ! $ys_d_pg0['error'] && 1 === preg_match( '/^ystb1:[0-9a-f]{64}$/', $ys_d_b0 ) && ! is_wp_error( $form_b ) && $form_b === $ys_d_b0;
	} );
	$ys_d_up1 = $ys_d_call( 'product-tabs-update', [ 'product_id' => $ys_d_product, 'custom' => [ [ 'title' => 'ysmcp302 尺寸', 'content' => '<p>S、M</p>' ] ], 'expected_baseline' => $ys_d_b0 ] );
	$ys_d_pg1 = $ys_d_call( 'product-tabs-get', [ 'product_id' => $ys_d_product ] );
	$ys_d_b1  = (string) ( $ys_d_pg1['data']['baseline'] ?? '' );
	$ys_d_try( '[5] 加一個自訂頁籤：存進去、讀回一致、baseline 變了', static function () use ( $ys_d_up1, $ys_d_pg1, $ys_d_b0, $ys_d_b1, $ys_d_say, $ys_d_short ): bool {
		$ys_d_say( $ys_d_short( $ys_d_up1 ) );
		$c = (array) ( $ys_d_pg1['data']['custom'] ?? [] );
		return ! $ys_d_up1['error'] && true === ( $ys_d_up1['data']['verified'] ?? null ) && 1 === count( $c ) && 'ysmcp302 尺寸' === ( $c[0]['title'] ?? '' ) && $ys_d_b1 !== $ys_d_b0;
	} );
	$ys_d_try( '[5] 拿舊的 baseline 再改：回「被改過」，沒寫入', static function () use ( $ys_d_call, $ys_d_product, $ys_d_b0, $ys_d_b1 ): bool {
		$r   = $ys_d_call( 'product-tabs-update', [ 'product_id' => $ys_d_product, 'custom' => [], 'expected_baseline' => $ys_d_b0 ] );
		$now = (string) ( $ys_d_call( 'product-tabs-get', [ 'product_id' => $ys_d_product ] )['data']['baseline'] ?? '' );
		return $r['error'] && false !== strpos( $r['text'], '被改過' ) && $now === $ys_d_b1;
	} );
	$ys_d_try( '[5] 內容有 script：拒絕', static function () use ( $ys_d_call, $ys_d_product, $ys_d_b1 ): bool {
		$r = $ys_d_call( 'product-tabs-update', [ 'product_id' => $ys_d_product, 'custom' => [ [ 'title' => 'ysmcp302 x', 'content' => '<script>alert(1)</script>' ] ], 'expected_baseline' => $ys_d_b1 ] );
		return $r['error'];
	} );
	$ys_d_gids = array_map( static fn( $g ) => (int) $g['id'], (array) ( $ys_d_pg1['data']['globals'] ?? [] ) );
	$ys_d_try( '[5] 全域頁籤在這件商品：隱藏、再改覆寫；關掉商品描述；全站頁籤資料表沒變', static function () use ( $ys_d_call, $ys_d_product, $ys_d_b1, $ys_d_gids, $ys_d_g_md5, $ys_d_g0, $ys_d_say, $ys_d_short ): bool {
		if ( [] === $ys_d_gids ) {
			$r = $ys_d_call( 'product-tabs-update', [ 'product_id' => $ys_d_product, 'description_active' => false, 'expected_baseline' => $ys_d_b1 ] );
			$g = $ys_d_call( 'product-tabs-get', [ 'product_id' => $ys_d_product ] );
			$ys_d_say( '這個站沒有全域頁籤，只測商品描述開關：' . $ys_d_short( $r ) );
			return ! $r['error'] && false === ( $g['data']['description_active'] ?? null ) && $ys_d_g0 === $ys_d_g_md5();
		}
		$gid = $ys_d_gids[0];
		$h   = $ys_d_call( 'product-tabs-update', [ 'product_id' => $ys_d_product, 'globals' => [ (string) $gid => [ 'mode' => 'hide' ] ], 'expected_baseline' => $ys_d_b1 ] );
		$g1  = $ys_d_call( 'product-tabs-get', [ 'product_id' => $ys_d_product ] );
		$m1  = '';
		foreach ( (array) ( $g1['data']['globals'] ?? [] ) as $row ) {
			$m1 = (int) $row['id'] === $gid ? (string) $row['mode'] : $m1;
		}
		$o   = $ys_d_call( 'product-tabs-update', [ 'product_id' => $ys_d_product, 'globals' => [ (string) $gid => [ 'mode' => 'override', 'title' => 'ysmcp302 覆寫', 'content' => '<p>這件的說明</p>' ] ], 'description_active' => false, 'expected_baseline' => (string) ( $g1['data']['baseline'] ?? '' ) ] );
		$g2  = $ys_d_call( 'product-tabs-get', [ 'product_id' => $ys_d_product ] );
		$m2  = null;
		foreach ( (array) ( $g2['data']['globals'] ?? [] ) as $row ) {
			$m2 = (int) $row['id'] === $gid ? $row : $m2;
		}
		$ys_d_say( '隱藏：' . $ys_d_short( $h ) . '；覆寫：' . $ys_d_short( $o ) );
		return ! $h['error'] && 'hide' === $m1 && ! $o['error'] && is_array( $m2 ) && 'override' === $m2['mode'] && 'ysmcp302 覆寫' === ( $m2['override']['title'] ?? '' )
			&& false === ( $g2['data']['description_active'] ?? null ) && 1 === count( (array) ( $g2['data']['custom'] ?? [] ) ) && $ys_d_g0 === $ys_d_g_md5();
	} );
} catch ( \Throwable $e ) {
	$ys_d_check( '測項中斷（' . get_class( $e ) . '：' . $e->getMessage() . '）', false );
} finally {
	YSRequestContext::clear();
	wp_set_current_user( $ys_d_prev );

	// 測試商品：讀回確認是這次建的（標題有標記）才刪；刪完確認商品與頁籤列都沒了。
	if ( $ys_d_product > 0 ) {
		$ys_d_t = (string) $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$ys_d_p}ys_ec_products WHERE id = %d", $ys_d_product ) ); // phpcs:ignore
		if ( 0 === strpos( $ys_d_t, $ys_d_tag ) ) {
			try {
				\YangSheep\Ecommerce\Models\YSProduct::delete( $ys_d_product );
				\YangSheep\Ecommerce\Models\YSProduct::force_delete( $ys_d_product );
			} catch ( \Throwable $e ) {
				$ys_d_check( '刪除測試商品時例外（' . $e->getMessage() . '）', false );
			}
			$ys_d_left_p = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ys_d_p}ys_ec_products WHERE id = %d", $ys_d_product ) ); // phpcs:ignore
			$ys_d_left_t = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ys_d_p}ys_ec_product_tabs WHERE product_id = %d", $ys_d_product ) ); // phpcs:ignore
			$ys_d_check( "測試商品 #{$ys_d_product} 已刪除（剩商品 {$ys_d_left_p}、頁籤列 {$ys_d_left_t}）", 0 === $ys_d_left_p && 0 === $ys_d_left_t );
			// 其他還留著這個商品 id 的 YS CART 資料表（只列出、不刪，交給呼叫端判斷）。
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $ys_d_p . 'ys_ec_' ) . '%' ) ) as $ys_d_table ) {
				$ys_d_cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$ys_d_table}` LIKE 'product_id'" ); // phpcs:ignore
				if ( [] === $ys_d_cols ) {
					continue;
				}
				$ys_d_n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$ys_d_table}` WHERE product_id = %d", $ys_d_product ) ); // phpcs:ignore
				if ( $ys_d_n > 0 ) {
					$ys_d_say( "留下的列：{$ys_d_table} 有 {$ys_d_n} 列 product_id={$ys_d_product}" );
				}
			}
		} else {
			$ys_d_check( "商品 #{$ys_d_product} 的標題不是這次的標記（{$ys_d_t}），不刪", false );
		}
	}
	// 代理、授權、核准單。
	if ( $ys_d_agent > 0 ) {
		YSAgentRepository::revoke( $ys_d_agent );
		YSAgentRepository::delete( $ys_d_agent );
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $ys_d_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	// 測試帳號（讀回登入名有標記才刪）。
	if ( $ys_d_user > 0 ) {
		$ys_d_u = get_userdata( $ys_d_user );
		if ( $ys_d_u && 0 === strpos( (string) $ys_d_u->user_login, $ys_d_tag ) ) {
			wp_delete_user( $ys_d_user );
		}
	}
	$ys_d_left_u = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $ys_d_tag ) . '%' ) ); // phpcs:ignore
	$ys_d_check( '測試帳號已刪除（剩 ' . $ys_d_left_u . '）', 0 === $ys_d_left_u );
	// 這次跑出來的 YS CART 日誌（只列出 id，交給呼叫端讀回後清）。
	$ys_d_logs = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, channel, LEFT(message, 80) AS m FROM {$ys_d_p}ys_ec_logs WHERE id > %d ORDER BY id", $ys_d_log_max ), ARRAY_A ); // phpcs:ignore
	$ys_d_say( '這次之後新增的 YS CART 日誌 ' . count( $ys_d_logs ) . ' 筆（起點 id ' . $ys_d_log_max . '）：' . wp_json_encode( $ys_d_logs, JSON_UNESCAPED_UNICODE ) );
}

echo "\n通過 {$ys_d_pass}、失敗 {$ys_d_fail}\n";
if ( $ys_d_fail > 0 ) {
	exit( 1 );
}
