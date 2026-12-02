<?php
/**
 * YS MCP 第二輪修正（fix2）自我測試（在 WordPress 內執行）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-fix2.php
 * 涵蓋：
 * - F1 文章工具排除交易資料（WooCommerce 訂單／退款／佔位／優惠券／商品／變體／訂閱、YS CART 前綴、filter 補排除），五個工具都擋、資料不變；
 *      terms-list 仍讀得到 product_cat；有 WooCommerce 時用自己建的商品、優惠券、訂單實測。
 * - F2 核准單預覽有遮蔽值 → PREVIEW_MASKED 標記；會寄給顧客的工具有遮蔽值直接拒絕、不開單。
 * - F3 標準化 JSON：{"1":"a","0":"b"} 和 ["b","a"] 雜湊不同。
 * - F4 停用、撤銷代理 → 待核准與已核准的單關閉。
 * - F5 刪除綁定帳號 → 代理停用、金鑰作廢、核准單關閉、寫稽核。
 * - F6 欄位沒建好就不寫資料表版本。
 * - F7 OAuth 回呼主機與動態註冊只有完整權限的管理員能改（含後台 AJAX 實測）。
 * - 登入時重算密碼雜湊（WordPress 6.8+ 用同一個明文呼叫 wp_set_password）不作廢金鑰；真的改密碼才作廢。
 * - 改訂單狀態的預覽列出掛在狀態 hook 上的外掛（只列名稱、不執行），頂端提示可能觸發外部金流或物流動作。
 * 需要資料庫的測項自己建、自己清（使用者、代理、核准單、文章、商品、優惠券、訂單、角色、暫存表、設定列）。
 * 任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminAjax;
use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSPasswordWatcher;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Core\YSTermTools;
use YangSheep\MCP\Tools\WooCommerce\YSWooOrderTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;

$ys_f2_fail  = 0;
$ys_f2_pass  = 0;
$ys_f2_check = static function ( string $label, bool $ok ) use ( &$ys_f2_fail, &$ys_f2_pass ): void {
	if ( $ok ) {
		++$ys_f2_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_f2_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_f2_try = static function ( string $label, callable $fn ) use ( $ys_f2_check ): void {
	try {
		$ys_f2_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_f2_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 160 ) . '）', false );
	}
};
$ys_f2_skip = static function ( string $label ): void {
	echo "SKIP  {$label}\n";
};
$ys_f2_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';

// 規格寫死在測試裡（不引用實作的常數），實作少排除一個就會失敗。
$ys_f2_commerce = [ 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_coupon', 'product', 'product_variation', 'shop_subscription' ];
$ys_f2_has_woo  = class_exists( 'WooCommerce' ) && function_exists( 'wc_create_order' );

// ═══════════════ 純邏輯 ═══════════════

// ── F1. 排除清單 ──
$ys_f2_try( '[F1] 七種交易資料類型都排除（is_excluded_type）', static function () use ( $ys_f2_commerce ): bool {
	foreach ( $ys_f2_commerce as $type ) {
		if ( ! YSPostTools::is_excluded_type( $type ) ) {
			echo "      沒排除：{$type}\n";
			return false;
		}
	}
	return true;
} );
$ys_f2_try( '[F1] YS CART 前綴（ys_ec_／ys-ec-／ys_cart／yscart，大小寫不分）排除；post、page 不排除', static function (): bool {
	foreach ( [ 'ys_ec_order', 'ys-ec-ticket', 'ys_cart_x', 'YS_CART_Y', 'yscart_sub', 'YSCart' ] as $type ) {
		if ( ! YSPostTools::is_excluded_type( $type ) ) {
			echo "      沒排除：{$type}\n";
			return false;
		}
	}
	return ! YSPostTools::is_excluded_type( 'post' ) && ! YSPostTools::is_excluded_type( 'page' );
} );
$ys_f2_try( '[F1] filter ys_mcp_core_excluded_post_types 補排除 page → page 不開放；拿掉 filter 後恢復', static function (): bool {
	$cb = static fn( $types ) => array_merge( (array) $types, [ 'page' ] );
	add_filter( 'ys_mcp_core_excluded_post_types', $cb );
	try {
		$excluded = YSPostTools::is_excluded_type( 'page' ) && ! in_array( 'page', YSPostTools::allowed_post_types(), true );
	} finally {
		remove_filter( 'ys_mcp_core_excluded_post_types', $cb );
	}
	return $excluded && ! YSPostTools::is_excluded_type( 'page' ) && in_array( 'page', YSPostTools::allowed_post_types(), true );
} );
$ys_f2_try( '[F1] filter ys_mcp_core_excluded_post_types 回空陣列也拿不掉內建排除', static function () use ( $ys_f2_commerce ): bool {
	$cb = static fn() => [];
	add_filter( 'ys_mcp_core_excluded_post_types', $cb, 999 );
	try {
		foreach ( $ys_f2_commerce as $type ) {
			if ( ! YSPostTools::is_excluded_type( $type ) ) {
				return false;
			}
		}
		return true;
	} finally {
		remove_filter( 'ys_mcp_core_excluded_post_types', $cb, 999 );
	}
} );

// ── F2. 核准單預覽的遮蔽標記 ──
$ys_f2_try( '[F1b] is_transaction_type：訂單、退款、佔位、優惠券、訂閱、YS CART 前綴為真；product、page、post 為假', static function (): bool {
	$yes = [ 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_coupon', 'shop_subscription', 'ys_ec_order', 'YSCART_X' ];
	foreach ( $yes as $t ) {
		if ( ! \YangSheep\MCP\Tools\Core\YSPostTools::is_transaction_type( $t ) ) {
			return false;
		}
	}
	foreach ( [ 'product', 'page', 'post' ] as $t ) {
		if ( \YangSheep\MCP\Tools\Core\YSPostTools::is_transaction_type( $t ) ) {
			return false;
		}
	}
	return true;
} );
$ys_f2_try( '[F1b] GreenShift／Rank Math／多語系的 resolve 對交易類型回錯誤（用暫時註冊的 shop_coupon 類型文章）', static function (): bool {
	$registered = post_type_exists( 'shop_coupon' );
	if ( ! $registered ) {
		register_post_type( 'shop_coupon', [ 'public' => true, 'show_ui' => true ] );
	}
	$id = wp_insert_post( [ 'post_type' => 'shop_coupon', 'post_title' => 'ysmcptest_f1b_coupon', 'post_status' => 'draft' ] );
	$ok = is_int( $id ) && $id > 0;
	if ( $ok ) {
		if ( class_exists( '\YangSheep\MCP\Tools\GreenShift\YSGsEnvironment' ) ) {
			$ok = $ok && is_wp_error( \YangSheep\MCP\Tools\GreenShift\YSGsEnvironment::resolve_post( [ 'post_id' => $id ] ) );
		}
		if ( class_exists( '\YangSheep\MCP\Tools\Multilingual\YSMultilingualEnv' ) ) {
			$ok = $ok && is_wp_error( \YangSheep\MCP\Tools\Multilingual\YSMultilingualEnv::resolve_post( $id ) );
		}
		wp_delete_post( $id, true );
	}
	if ( ! $registered ) {
		unregister_post_type( 'shop_coupon' );
	}
	return $ok;
} );
$ys_f2_try( '[F2] 一般輸入：沒有遮蔽標記、masked=false', static function (): bool {
	$p = YSToolCaller::approval_preview( [ 'title' => 'hello', 'content' => '<p>world</p>' ] );
	return false === $p['masked'] && true === $p['complete'] && ! YSApprovalRepository::preview_masked( $p['text'] ) && null !== json_decode( $p['text'], true );
} );
$ys_f2_try( '[F2] 秘密欄位（api_token）→ masked=true、開頭有 PREVIEW_MASKED', static function (): bool {
	$p = YSToolCaller::approval_preview( [ 'note' => 'hi', 'api_token' => 'tok_123456' ] );
	return true === $p['masked'] && 0 === strpos( $p['text'], YSApprovalRepository::PREVIEW_MASKED ) && YSApprovalRepository::preview_masked( $p['text'] ) && false === strpos( $p['text'], 'tok_123456' );
} );
$ys_f2_try( '[F2] 字串裡的 JSON 秘密（{"api_token":"x"}）→ masked=true', static function (): bool {
	$p = YSToolCaller::approval_preview( [ 'note' => '{"api_token":"x-secret-value"}' ] );
	return true === $p['masked'] && false === strpos( $p['text'], 'x-secret-value' );
} );
$ys_f2_try( '[F2] 看起來是序列化但解不開的字串 → masked=true', static function (): bool {
	$p = YSToolCaller::approval_preview( [ 'content' => 'a:2:{s:1:"x";' ] );
	return true === $p['masked'];
} );
$ys_f2_try( '[F2] AI 自己送來的遮蔽字串 → masked=true', static function (): bool {
	$p = YSToolCaller::approval_preview( [ 'title' => 'x [ys-mcp-masked: 5 chars] y' ] );
	return true === $p['masked'];
} );
$ys_f2_try( '[F2] 太深（遮蔽器走不完）＋遮蔽：兩個標記都在、strip_markers 剩合法 JSON、前 64 字就判得出', static function (): bool {
	$deep = 'leaf';
	for ( $i = 0; $i < 40; $i++ ) {
		$deep = [ 'n' => $deep ];
	}
	$p    = YSToolCaller::approval_preview( [ 'deep' => $deep ] );
	$text = $p['text'];
	$json = YSApprovalRepository::strip_markers( $text );
	return false === $p['complete'] && true === $p['masked']
		&& 0 === strpos( $text, YSApprovalRepository::PREVIEW_INCOMPLETE )
		&& ! YSApprovalRepository::preview_complete( $text )
		&& YSApprovalRepository::preview_masked( $text )
		&& YSApprovalRepository::preview_masked( substr( $text, 0, 64 ) )
		&& is_array( json_decode( $json, true ) );
} );
$ys_f2_try( '[F2] strip_markers：沒有標記原樣回；只有遮蔽標記也去掉', static function (): bool {
	$plain = "{\n  \"a\": 1\n}";
	return YSApprovalRepository::strip_markers( $plain ) === $plain
		&& YSApprovalRepository::strip_markers( YSApprovalRepository::PREVIEW_MASKED . "\n" . $plain ) === $plain
		&& ! YSApprovalRepository::preview_masked( $plain );
} );
$ys_f2_mk_ability = static function ( bool $customer_facing ): \WP_Ability {
	return new \WP_Ability(
		'ys-mcp-selftest/cf-' . ( $customer_facing ? 'yes' : 'no' ),
		[
			'label'               => 'selftest',
			'description'         => 'selftest',
			'category'            => 'site',
			'execute_callback'    => '__return_true',
			'permission_callback' => '__return_true',
			'meta'                => [ 'ys_customer_facing' => $customer_facing ],
		]
	);
};
$ys_f2_try( '[F2] 會給顧客看的工具＋遮蔽值 → masked_customer_content', static fn() => 'masked_customer_content' === $ys_f2_code( YSToolCaller::customer_content_check( $ys_f2_mk_ability( true ), [ 'order_id' => 1, 'note' => '{"api_token":"x"}' ] ) ) );
$ys_f2_try( '[F2] 會給顧客看的工具＋遮蔽字串 → masked_customer_content', static fn() => 'masked_customer_content' === $ys_f2_code( YSToolCaller::customer_content_check( $ys_f2_mk_ability( true ), [ 'order_id' => 1, 'note' => '[ys-mcp-masked: 9 chars]' ] ) ) );
$ys_f2_try( '[F2] 會給顧客看的工具＋純文字 → 放行', static fn() => true === YSToolCaller::customer_content_check( $ys_f2_mk_ability( true ), [ 'order_id' => 1, 'note' => '您的包裹明天出貨，謝謝！' ] ) );
$ys_f2_try( '[F2] 一般工具＋遮蔽值 → 這裡不擋（走核准單的紅色提示）', static fn() => true === YSToolCaller::customer_content_check( $ys_f2_mk_ability( false ), [ 'note' => '{"api_token":"x"}' ] ) );
$ys_f2_try( '[F2] is_customer_facing：meta 不是 true 都算否', static fn() => YSAbilityPolicy::is_customer_facing( $ys_f2_mk_ability( true ) ) && ! YSAbilityPolicy::is_customer_facing( $ys_f2_mk_ability( false ) ) );
if ( $ys_f2_has_woo && function_exists( 'wp_get_ability' ) && wp_get_ability( 'ys-mcp/woocommerce-order-customer-note-add' ) instanceof \WP_Ability ) {
	$ys_f2_try( '[F2] woocommerce：order-customer-note-add、order-refund-create 標成會給顧客看；order-note-add、order-status-update 不是', static function (): bool {
		return YSAbilityPolicy::is_customer_facing( wp_get_ability( 'ys-mcp/woocommerce-order-customer-note-add' ) )
			&& YSAbilityPolicy::is_customer_facing( wp_get_ability( 'ys-mcp/woocommerce-order-refund-create' ) )
			&& ! YSAbilityPolicy::is_customer_facing( wp_get_ability( 'ys-mcp/woocommerce-order-note-add' ) )
			&& ! YSAbilityPolicy::is_customer_facing( wp_get_ability( 'ys-mcp/woocommerce-order-status-update' ) );
	} );
	$ys_f2_try( '[F2] woocommerce：order-customer-note-add 帶 {"api_token":"x"} → 拒絕', static fn() => 'masked_customer_content' === $ys_f2_code( YSToolCaller::customer_content_check( wp_get_ability( 'ys-mcp/woocommerce-order-customer-note-add' ), [ 'order_id' => 1, 'note' => '{"api_token":"x"}' ] ) ) );
} else {
	$ys_f2_skip( '[F2] woocommerce 工具包沒有註冊（這個站沒有 WooCommerce）' );
}

// ── F3. 標準化 JSON ──
$ys_f2_try( '[F3] {"1":"a","0":"b"} 和 ["b","a"] 雜湊不同', static fn() => YSCanonicalJson::hash( [ 1 => 'a', 0 => 'b' ] ) !== YSCanonicalJson::hash( [ 'b', 'a' ] ) );
$ys_f2_try( '[F3] 非連續鍵編成物件（排序鍵）、清單保持順序', static fn() => '{"0":"b","1":"a"}' === YSCanonicalJson::encode( [ 1 => 'a', 0 => 'b' ] ) && '["b","a"]' === YSCanonicalJson::encode( [ 'b', 'a' ] ) );
$ys_f2_try( '[F3] 巢狀：{"x":{"1":"a","0":"b"}} 和 {"x":["b","a"]} 雜湊不同', static fn() => YSCanonicalJson::hash( [ 'x' => [ 1 => 'a', 0 => 'b' ] ] ) !== YSCanonicalJson::hash( [ 'x' => [ 'b', 'a' ] ] ) );
$ys_f2_try( '[F3] 物件鍵順序不同 → 同一個雜湊（重送不受影響）', static fn() => YSCanonicalJson::hash( [ 'b' => 1, 'a' => [ 'y' => 2, 'x' => 3 ] ] ) === YSCanonicalJson::hash( [ 'a' => [ 'x' => 3, 'y' => 2 ] , 'b' => 1 ] ) );
$ys_f2_try( '[F3] 從 JSON 解出來的 {"1":"a","0":"b"} 與 ["b","a"]（tools/call 的實際路徑）雜湊不同', static fn() => YSCanonicalJson::hash( json_decode( '{"1":"a","0":"b"}', true ) ) !== YSCanonicalJson::hash( json_decode( '["b","a"]', true ) ) );
$ys_f2_try( '[F3] 空陣列照舊編成 []、字串鍵物件的輸出不變', static fn() => '{"a":1,"b":[1,2]}' === YSCanonicalJson::encode( [ 'b' => [ 1, 2 ], 'a' => 1 ] ) && '[]' === YSCanonicalJson::encode( [] ) );

// ── F6. 欄位清單 ──
$ys_f2_try( '[F6] expected_columns 解得出每張表、含核准單的 preview_summary／preview_alert／human_preview', static function (): bool {
	$cols = YSTableMaker::expected_columns();
	foreach ( YSTableMaker::TABLES as $short ) {
		if ( empty( $cols[ $short ] ) ) {
			echo "      解不出：{$short}\n";
			return false;
		}
	}
	return [] === array_diff( [ 'id', 'input_hash', 'input_preview', 'preview_summary', 'preview_alert', 'human_preview' ], $cols['approvals'] )
		&& ! in_array( 'PRIMARY', $cols['approvals'], true ) && ! in_array( 'KEY', $cols['approvals'], true );
} );

// ── 密碼比對（純） ──
$ys_f2_try( '[密碼] is_same_password：同明文 true、不同 false、拿不到舊雜湊或明文不是字串 false', static function (): bool {
	$old = (object) [ 'user_pass' => wp_hash_password( 'pw-same-1' ) ];
	return YSPasswordWatcher::is_same_password( 'pw-same-1', $old )
		&& ! YSPasswordWatcher::is_same_password( 'pw-other-2', $old )
		&& ! YSPasswordWatcher::is_same_password( 'pw-same-1', (object) [ 'user_pass' => '' ] )
		&& ! YSPasswordWatcher::is_same_password( 'pw-same-1', null )
		&& ! YSPasswordWatcher::is_same_password( '', $old )
		&& ! YSPasswordWatcher::is_same_password( null, $old );
} );
$ys_f2_try( '[密碼] is_same_password：舊格式（phpass）雜湊也驗得過', static function (): bool {
	require_once ABSPATH . WPINC . '/class-phpass.php';
	$hasher = new \PasswordHash( 8, true );
	$old    = (object) [ 'user_pass' => $hasher->HashPassword( 'pw-legacy-3' ) ];
	return 0 === strpos( $old->user_pass, '$P$' ) && YSPasswordWatcher::is_same_password( 'pw-legacy-3', $old ) && ! YSPasswordWatcher::is_same_password( 'pw-legacy-x', $old );
} );

// ── 改狀態預覽（純） ──
if ( $ys_f2_has_woo ) {
	$ys_f2_try( '[狀態] callback_source：查不到的函式名回原字串', static fn() => 'ysmcpf2_no_such_function' === YSWooOrderTools::callback_source( 'ysmcpf2_no_such_function' ) );
	$ys_f2_try( '[狀態] callback_source：WordPress 核心函式 → WordPress 核心', static fn() => 'WordPress 核心' === YSWooOrderTools::callback_source( 'wp_cache_flush' ) || 'WordPress 核心' === YSWooOrderTools::callback_source( 'get_option' ) );
}

// ═══════════════ 需要資料庫的測項（自己建、自己清） ═══════════════
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/post.php';
global $wpdb;
$ys_f2_tag       = 'ysmcptest-fix2-' . strtolower( wp_generate_password( 6, false ) );
$ys_f2_users     = [];
$ys_f2_agents    = [];
$ys_f2_posts     = [];
$ys_f2_wc        = [ 'product' => [], 'coupon' => [], 'order' => [] ];
$ys_f2_types     = [];
$ys_f2_role      = 'ysmcpf2_halfadmin';
$ys_f2_tmp_table = YSTableMaker::table( 'selftestcols' );
$ys_f2_settings  = [ 'audit_retention_days', 'approval_ttl_hours', 'allowed_origins', 'purge_on_uninstall', 'oauth_dcr_enabled', 'oauth_redirect_hosts' ];
$ys_f2_set_rows  = null;
$ys_f2_dbver     = YSTableMaker::stored_version();
$ys_f2_audit0    = (int) $wpdb->get_var( 'SELECT COALESCE(MAX(id),0) FROM ' . YSTableMaker::table( 'audit' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$ys_f2_prev_uid  = get_current_user_id();
$ys_f2_mkuser    = static function ( string $suffix, string $role, string $pass = '' ) use ( $ys_f2_tag, &$ys_f2_users ): int {
	$id = wp_insert_user(
		[
			'user_login' => $ys_f2_tag . '-' . $suffix,
			'user_email' => $ys_f2_tag . '-' . $suffix . '@example.invalid',
			'user_pass'  => '' !== $pass ? $pass : wp_generate_password( 24 ),
			'role'       => $role,
		]
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試使用者失敗：' . $id->get_error_message() );
	}
	clean_user_cache( $id );
	$ys_f2_users[] = (int) $id;
	return (int) $id;
};
$ys_f2_mkagent = static function ( string $suffix, int $user_id, int $by ) use ( &$ys_f2_agents ): array {
	$r = YSAgentRepository::create( [ 'name' => 'ysmcptest-fix2-' . $suffix, 'user_id' => $user_id ], $by );
	if ( ! is_array( $r ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . ( is_wp_error( $r ) ? $r->get_error_message() : '?' ) );
	}
	$ys_f2_agents[] = (int) $r[0];
	return [ (int) $r[0], (string) $r[1] ];
};
$ys_f2_mkapprovals = static function ( int $agent_id, int $user_id, int $admin ): array {
	$base = [ 'agent_id' => $agent_id, 'user_id' => $user_id, 'ability' => 'ys-mcp/option-update', 'risk' => 'write', 'input_preview' => '{}' ];
	$p    = YSApprovalRepository::create( array_merge( $base, [ 'input_hash' => hash( 'sha256', 'p' . $agent_id ) ] ), 1 );
	$a    = YSApprovalRepository::create( array_merge( $base, [ 'input_hash' => hash( 'sha256', 'a' . $agent_id ) ] ), 1 );
	YSApprovalRepository::approve( $a, $admin, 1 );
	return [ $p, $a ];
};
$ys_f2_closed = static function ( array $ids, string $note_part ): bool {
	foreach ( $ids as $id ) {
		$row = YSApprovalRepository::find( (int) $id );
		if ( ! $row || 'rejected' !== $row['status'] || false === strpos( (string) $row['note'], $note_part ) ) {
			echo '      核准單 #' . (int) $id . '：' . ( $row ? $row['status'] . '／' . $row['note'] : '找不到' ) . "\n";
			return false;
		}
	}
	return true;
};
// 五個文章工具都拒絕、資料沒變（$extra：額外的「沒變」檢查）。
$ys_f2_blocked = static function ( int $pid, string $type, ?callable $extra = null ): bool {
	$before = get_post( $pid );
	if ( ! $before instanceof \WP_Post ) {
		echo "      找不到測試物件 #{$pid}\n";
		return false;
	}
	$results = [
		'post-get'            => YSPostTools::get_post( [ 'post_id' => $pid ] ),
		'post-update'         => YSPostTools::update_post( [ 'post_id' => $pid, 'title' => 'ysmcpf2-hacked', 'status' => 'publish' ] ),
		'post-trash 驗證'     => YSPostTools::validate_trash( [ 'post_id' => $pid ] ),
		'post-trash'          => YSPostTools::trash_post( [ 'post_id' => $pid ] ),
		'posts-list'          => YSPostTools::list_posts( [ 'post_type' => $type ] ),
		'post-get 權限'       => YSPostTools::can_edit( [ 'post_id' => $pid ] ),
		'posts-list 權限'     => YSPostTools::can_list( [ 'post_type' => $type ] ),
		'post-update 權限'    => YSPostTools::can_update( [ 'post_id' => $pid, 'title' => 'x' ] ),
		'post-trash 權限'     => YSPostTools::can_delete( [ 'post_id' => $pid ] ),
	];
	$ok = true;
	foreach ( $results as $tool => $r ) {
		if ( ! is_wp_error( $r ) ) {
			echo "      {$tool} 沒擋（#{$pid}，{$type}）\n";
			$ok = false;
		}
	}
	clean_post_cache( $pid );
	$after = get_post( $pid );
	if ( ! $after instanceof \WP_Post || $after->post_title !== $before->post_title || $after->post_status !== $before->post_status || $after->post_modified_gmt !== $before->post_modified_gmt ) {
		echo "      #{$pid} 被改了\n";
		$ok = false;
	}
	if ( null !== $extra && true !== $extra() ) {
		echo "      #{$pid} 的額外檢查沒過\n";
		$ok = false;
	}
	return $ok;
};
$ys_f2_create_blocked = static function ( string $type ) use ( $ys_f2_tag, &$ys_f2_posts, $wpdb ): bool {
	$title = $ys_f2_tag . '-create-' . $type;
	$r     = YSPostTools::create_post( [ 'post_type' => $type, 'title' => $title ] );
	if ( is_array( $r ) && ! empty( $r['post']['id'] ) ) {
		$ys_f2_posts[] = (int) $r['post']['id'];
	}
	$made = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = %s", $title ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s", $title ) ) as $leak ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ys_f2_posts[] = (int) $leak;
	}
	$perm = YSPostTools::can_create( [ 'post_type' => $type, 'title' => $title ] );
	return is_wp_error( $r ) && 0 === $made && is_wp_error( $perm );
};

try {
	add_filter( 'send_password_change_email', '__return_false' );
	add_filter( 'send_email_change_email', '__return_false' );
	$ys_f2_adm = $ys_f2_mkuser( 'adm', 'administrator' );
	if ( is_multisite() ) {
		grant_super_admin( $ys_f2_adm );
	}
	$ys_f2_ed = $ys_f2_mkuser( 'ed', 'editor' );
	wp_set_current_user( $ys_f2_adm );

	// ── F1. 暫時註冊的類型（YS CART 前綴、filter 補排除、對照組） ──
	// 0.2.0-beta.3 起不公開（public 與 publicly_queryable 都是 false）的自訂類型預設關閉，這裡三個都註冊成公開，
	// 讓擋下來的原因只剩 YS CART 前綴與 filter（不公開類型另見 selftest-beta3.php）。
	foreach ( [ 'ys_ec_selftest', 'ysmcpf2_extra', 'ysmcpf2_plain' ] as $ys_f2_t ) {
		register_post_type( $ys_f2_t, [ 'label' => $ys_f2_t, 'public' => true, 'rewrite' => false, 'query_var' => false, 'show_ui' => true, 'supports' => [ 'title', 'editor' ] ] );
		$ys_f2_types[] = $ys_f2_t;
	}
	$ys_f2_extra_cb = static fn( $types ) => array_merge( (array) $types, [ 'ysmcpf2_extra' ] );
	add_filter( 'ys_mcp_core_excluded_post_types', $ys_f2_extra_cb );
	// 其他外掛想用 ys_mcp_core_post_types 把交易類型加回來：要被擋。
	$ys_f2_readd_cb = static fn( $types ) => array_merge( (array) $types, [ 'product', 'shop_coupon', 'shop_order', 'ys_ec_selftest', 'ysmcpf2_extra' ] );
	add_filter( 'ys_mcp_core_post_types', $ys_f2_readd_cb );
	$ys_f2_ids = [];
	foreach ( $ys_f2_types as $ys_f2_t ) {
		$ys_f2_ids[ $ys_f2_t ] = (int) wp_insert_post( [ 'post_type' => $ys_f2_t, 'post_status' => 'draft', 'post_title' => $ys_f2_tag . '-' . $ys_f2_t ], false );
		$ys_f2_posts[]         = $ys_f2_ids[ $ys_f2_t ];
	}
	$ys_f2_try( '[F1] allowed_post_types：ys_ec_ 前綴與 filter 補排除的類型不在、對照組在、ys_mcp_core_post_types 加不回來', static function (): bool {
		$allowed = YSPostTools::allowed_post_types();
		return ! in_array( 'ys_ec_selftest', $allowed, true ) && ! in_array( 'ysmcpf2_extra', $allowed, true ) && in_array( 'ysmcpf2_plain', $allowed, true )
			&& [] === array_intersect( [ 'product', 'shop_coupon', 'shop_order' ], $allowed );
	} );
	$ys_f2_try( '[F1] ys_ec_selftest（YS CART 前綴）：讀、改、移垃圾桶、列表、權限全擋，資料不變', static fn() => $ys_f2_blocked( $ys_f2_ids['ys_ec_selftest'], 'ys_ec_selftest' ) );
	$ys_f2_try( '[F1] ys_ec_selftest：post-create 擋、沒建出東西', static fn() => $ys_f2_create_blocked( 'ys_ec_selftest' ) );
	$ys_f2_try( '[F1] filter 補排除的 ysmcpf2_extra：五個工具全擋，資料不變', static fn() => $ys_f2_blocked( $ys_f2_ids['ysmcpf2_extra'], 'ysmcpf2_extra' ) && $ys_f2_create_blocked( 'ysmcpf2_extra' ) );
	$ys_f2_try( '[F1] 對照組 ysmcpf2_plain：post-get 讀得到', static function () use ( $ys_f2_ids ): bool {
		$r = YSPostTools::get_post( [ 'post_id' => $ys_f2_ids['ysmcpf2_plain'] ] );
		return is_array( $r ) && (int) ( $r['post_id'] ?? $r['id'] ?? 0 ) === $ys_f2_ids['ysmcpf2_plain'];
	} );

	// ── F1. WooCommerce：自己建的商品、優惠券、訂單 ──
	if ( $ys_f2_has_woo ) {
		$ys_f2_try( '[F1] WooCommerce 在：allowed_post_types 沒有任何交易類型', static fn() => [] === array_intersect( $ys_f2_commerce, YSPostTools::allowed_post_types() ) );
		$ys_f2_try( '[F1] WooCommerce 在：taxonomy_source_types 保留 product、terms-list 仍開放 product_cat', static fn() => in_array( 'product', YSPostTools::taxonomy_source_types(), true ) && in_array( 'product_cat', YSTermTools::allowed_taxonomies(), true ) );

		$ys_f2_prod = new \WC_Product_Simple();
		$ys_f2_prod->set_name( $ys_f2_tag . '-product' );
		$ys_f2_prod->set_status( 'draft' );
		$ys_f2_prod->set_regular_price( '100' );
		$ys_f2_pid           = (int) $ys_f2_prod->save();
		$ys_f2_wc['product'][] = $ys_f2_pid;

		$ys_f2_cpn = new \WC_Coupon();
		$ys_f2_cpn->set_code( $ys_f2_tag . '-cpn' );
		$ys_f2_cpn->set_amount( 1 );
		if ( method_exists( $ys_f2_cpn, 'set_status' ) ) {
			$ys_f2_cpn->set_status( 'draft' );
		}
		$ys_f2_cid            = (int) $ys_f2_cpn->save();
		$ys_f2_wc['coupon'][] = $ys_f2_cid;

		$ys_f2_order = wc_create_order( [ 'status' => 'pending', 'created_via' => 'ysmcptest-fix2' ] );
		$ys_f2_oid   = is_wp_error( $ys_f2_order ) ? 0 : (int) $ys_f2_order->get_id();
		if ( $ys_f2_oid > 0 ) {
			$ys_f2_wc['order'][] = $ys_f2_oid;
		}

		$ys_f2_try( '[F1] 商品（product）：五個工具全擋、名稱與狀態不變', static fn() => $ys_f2_pid > 0 && $ys_f2_blocked( $ys_f2_pid, 'product', static function () use ( $ys_f2_pid, $ys_f2_tag ): bool {
			$p = wc_get_product( $ys_f2_pid );
			return $p && $ys_f2_tag . '-product' === $p->get_name() && 'draft' === $p->get_status();
		} ) );
		$ys_f2_try( '[F1] 商品：post-create 擋、沒建出商品', static fn() => $ys_f2_create_blocked( 'product' ) );
		$ys_f2_try( '[F1] 優惠券（shop_coupon）：五個工具全擋、代碼不變', static fn() => $ys_f2_cid > 0 && $ys_f2_blocked( $ys_f2_cid, 'shop_coupon', static function () use ( $ys_f2_cid, $ys_f2_tag ): bool {
			$c = new \WC_Coupon( $ys_f2_cid );
			return strtolower( $ys_f2_tag . '-cpn' ) === strtolower( $c->get_code() );
		} ) );
		$ys_f2_try( '[F1] 優惠券：post-create 擋、沒建出優惠券', static fn() => $ys_f2_create_blocked( 'shop_coupon' ) );
		$ys_f2_try( '[F1] 訂單（HPOS 時 wp_posts 是 shop_order_placehold）：讀、改、移垃圾桶全擋、狀態仍是 pending', static function () use ( $ys_f2_oid, $ys_f2_blocked ): bool {
			if ( $ys_f2_oid <= 0 ) {
				return false;
			}
			$post = get_post( $ys_f2_oid );
			$type = $post instanceof \WP_Post ? $post->post_type : 'shop_order';
			echo "      訂單 #{$ys_f2_oid} 在 wp_posts 的類型：{$type}\n";
			return $ys_f2_blocked( $ys_f2_oid, $type, static function () use ( $ys_f2_oid ): bool {
				$o = wc_get_order( $ys_f2_oid );
				return $o && 'pending' === $o->get_status();
			} );
		} );
		$ys_f2_try( '[F1] 訂單：post-create（shop_order、shop_order_placehold）擋', static fn() => $ys_f2_create_blocked( 'shop_order' ) && $ys_f2_create_blocked( 'shop_order_placehold' ) );
		$ys_f2_try( '[F1] posts-list：七種交易類型全擋', static function () use ( $ys_f2_commerce ): bool {
			foreach ( $ys_f2_commerce as $type ) {
				if ( ! is_wp_error( YSPostTools::list_posts( [ 'post_type' => $type ] ) ) ) {
					echo "      posts-list 沒擋：{$type}\n";
					return false;
				}
			}
			return true;
		} );

		// ── 改狀態預覽：列出 hook 來源、不執行、頂端提示 ──
		// 探針一：閉包（被執行就會設旗標）。探針二：本外掛的公開靜態方法（來源應顯示外掛名稱「YS MCP」；
		// wp eval-file 預設用 eval 跑本檔，閉包的檔案位置不在外掛目錄，所以外掛名稱用探針二驗）。
		$ys_f2_ran    = false;
		$ys_f2_probe  = static function () use ( &$ys_f2_ran ): void {
			$ys_f2_ran = true;
		};
		$ys_f2_probe2 = [ YSWooOrderTools::class, 'callback_source' ];
		add_action( 'woocommerce_order_status_completed', $ys_f2_probe, 10, 0 );
		add_action( 'woocommerce_order_status_pending_to_completed', $ys_f2_probe2, 10, 1 );
		try {
			$ys_f2_try( '[狀態] status_hook_sources：列出本外掛（測試掛的回呼）與 WooCommerce，回呼沒被執行', static function () use ( &$ys_f2_ran ): bool {
				$names = array_column( YSWooOrderTools::status_hook_sources( 'pending', 'completed' ), 'source' );
				echo '      來源：' . implode( '、', $names ) . "\n";
				$rows = array_column( YSWooOrderTools::status_hook_sources( 'pending', 'completed' ), null, 'source' );
				return in_array( 'YS MCP', $names, true ) && in_array( 'woocommerce_order_status_pending_to_completed', $rows['YS MCP']['hooks'] ?? [], true )
					&& in_array( 'WooCommerce', $names, true ) && 'WooCommerce' === end( $names ) && false === $ys_f2_ran;
			} );
			$ys_f2_try( '[狀態] preview_status：第一則警示是「改狀態可能觸發外部金流或物流動作」、有「改狀態時會執行的外掛」列、訂單沒被改', static function () use ( $ys_f2_oid, &$ys_f2_ran ): bool {
				$p = YSWooOrderTools::preview_status( [ 'order_id' => $ys_f2_oid, 'new_status' => 'completed', 'expected_status' => 'pending' ] );
				if ( ! is_array( $p ) ) {
					return false;
				}
				$row = null;
				foreach ( $p['rows'] as $r ) {
					if ( '改狀態時會執行的外掛' === $r['label'] ) {
						$row = $r;
					}
				}
				$o = wc_get_order( $ys_f2_oid );
				return 0 === strpos( (string) $p['warnings'][0], '改狀態可能觸發外部金流或物流動作' )
					&& is_array( $row ) && false !== strpos( (string) $row['value'], 'YS MCP（woocommerce_order_status_pending_to_completed）' ) && false !== strpos( (string) $row['value'], 'WooCommerce' )
					&& false === $ys_f2_ran && $o && 'pending' === $o->get_status();
			} );
		} finally {
			remove_action( 'woocommerce_order_status_completed', $ys_f2_probe, 10 );
			remove_action( 'woocommerce_order_status_pending_to_completed', $ys_f2_probe2, 10 );
		}
	} else {
		$ys_f2_skip( '[F1] WooCommerce 實測（這個站沒有 WooCommerce）' );
	}
	remove_filter( 'ys_mcp_core_excluded_post_types', $ys_f2_extra_cb );
	remove_filter( 'ys_mcp_core_post_types', $ys_f2_readd_cb );

	// ── F4. 停用、撤銷代理 → 核准單關閉 ──
	[ $ys_f2_ag4, $ys_f2_key4 ] = $ys_f2_mkagent( 'disable', $ys_f2_ed, $ys_f2_adm );
	$ys_f2_ap4                  = $ys_f2_mkapprovals( $ys_f2_ag4, $ys_f2_ed, $ys_f2_adm );
	$ys_f2_try( '[F4] 停用代理 → 待核准與已核准的單都關閉（代理已停用）', static fn() => true === YSAgentRepository::set_status( $ys_f2_ag4, 'disabled' ) && $ys_f2_closed( $ys_f2_ap4, '停用' ) );
	$ys_f2_try( '[F4] 重新啟用後已核准的單不會復活、consume 失敗', static fn() => true === YSAgentRepository::set_status( $ys_f2_ag4, 'active' ) && 'rejected' === ( YSApprovalRepository::find( $ys_f2_ap4[1] )['status'] ?? '' ) && false === YSApprovalRepository::consume( $ys_f2_ap4[1], $ys_f2_ag4, $ys_f2_ed, 'ys-mcp/option-update', hash( 'sha256', 'a' . $ys_f2_ag4 ) ) );
	[ $ys_f2_ag4r ] = $ys_f2_mkagent( 'revoke', $ys_f2_ed, $ys_f2_adm );
	$ys_f2_ap4r     = $ys_f2_mkapprovals( $ys_f2_ag4r, $ys_f2_ed, $ys_f2_adm );
	$ys_f2_try( '[F4] 撤銷代理 → 待核准與已核准的單都關閉（代理已撤銷）', static fn() => true === YSAgentRepository::revoke( $ys_f2_ag4r ) && $ys_f2_closed( $ys_f2_ap4r, '撤銷' ) );

	// ── F5. 刪除綁定帳號 ──
	$ys_f2_gone                 = $ys_f2_mkuser( 'gone', 'editor' );
	[ $ys_f2_ag5, $ys_f2_key5 ] = $ys_f2_mkagent( 'gone', $ys_f2_gone, $ys_f2_adm );
	[ $ys_f2_ag5r ]             = $ys_f2_mkagent( 'gone-revoked', $ys_f2_gone, $ys_f2_adm );
	YSAgentRepository::revoke( $ys_f2_ag5r );
	$ys_f2_ap5 = $ys_f2_mkapprovals( $ys_f2_ag5, $ys_f2_gone, $ys_f2_adm );
	$ys_f2_try( '[F5] 刪帳號前金鑰有效', static fn() => null !== YSAgentRepository::find_by_key( $ys_f2_key5 ) );
	wp_delete_user( $ys_f2_gone );
	clean_user_cache( $ys_f2_gone );
	$ys_f2_try( '[F5] 刪帳號 → 代理停用、key_hash 清空、金鑰找不到', static function () use ( $ys_f2_ag5, $ys_f2_key5 ): bool {
		$a = YSAgentRepository::find( $ys_f2_ag5 );
		return $a && 'disabled' === $a['status'] && null === $a['key_hash'] && null === YSAgentRepository::find_by_key( $ys_f2_key5 );
	} );
	$ys_f2_try( '[F5] 已撤銷的代理維持撤銷', static fn() => 'revoked' === ( YSAgentRepository::find( $ys_f2_ag5r )['status'] ?? '' ) );
	$ys_f2_try( '[F5] 刪帳號 → 待核准與已核准的單都關閉（綁定的帳號已刪除）', static fn() => $ys_f2_closed( $ys_f2_ap5, '刪除' ) );
	$ys_f2_try( '[F5] 寫了稽核（error_code=user_removed）', static fn() => 1 <= (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE id > %d AND agent_id = %d AND error_code = %s', $ys_f2_audit0, $ys_f2_ag5, 'user_removed' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	$ys_f2_try( '[F5] 停用的代理不能重新產生金鑰（綁定的帳號不在了）', static fn() => is_wp_error( YSAgentRepository::rotate_key( $ys_f2_ag5, $ys_f2_adm ) ) );

	// ── 登入時重算密碼雜湊 ──
	$ys_f2_pw   = 'Ysmcp-fix2-' . wp_generate_password( 16, false );
	$ys_f2_rh   = $ys_f2_mkuser( 'rehash', 'editor', $ys_f2_pw );
	[ $ys_f2_ag6, $ys_f2_key6 ] = $ys_f2_mkagent( 'rehash', $ys_f2_rh, $ys_f2_adm );
	$ys_f2_legacy = static function () use ( $ys_f2_rh, $ys_f2_pw, $wpdb ): string {
		require_once ABSPATH . WPINC . '/class-phpass.php';
		$hash = ( new \PasswordHash( 8, true ) )->HashPassword( $ys_f2_pw );
		$wpdb->update( $wpdb->users, [ 'user_pass' => $hash ], [ 'ID' => $ys_f2_rh ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_user_cache( $ys_f2_rh );
		return $hash;
	};
	$ys_f2_db_pass = static fn() => (string) $wpdb->get_var( $wpdb->prepare( "SELECT user_pass FROM {$wpdb->users} WHERE ID = %d", $ys_f2_rh ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( function_exists( 'wp_password_needs_rehash' ) ) {
		$ys_f2_legacy();
		$ys_f2_try( '[密碼] 前提：舊格式雜湊需要重算（wp_password_needs_rehash）', static fn() => wp_password_needs_rehash( $ys_f2_db_pass(), $ys_f2_rh ) );
		$ys_f2_u = wp_authenticate_username_password( null, $ys_f2_tag . '-rehash', $ys_f2_pw );
		$ys_f2_try( '[密碼] 帳號登入成功且核心重算了雜湊（不再是 $P$）', static fn() => $ys_f2_u instanceof \WP_User && 0 !== strpos( $ys_f2_db_pass(), '$P$' ) );
		$ys_f2_try( '[密碼] 帳號登入重算雜湊 → 金鑰仍有效（不是改密碼）', static fn() => null !== YSAgentRepository::find_by_key( $ys_f2_key6 ) );
		$ys_f2_legacy();
		$ys_f2_u = wp_authenticate_email_password( null, $ys_f2_tag . '-rehash@example.invalid', $ys_f2_pw );
		$ys_f2_try( '[密碼] Email 登入重算雜湊 → 金鑰仍有效', static fn() => $ys_f2_u instanceof \WP_User && 0 !== strpos( $ys_f2_db_pass(), '$P$' ) && null !== YSAgentRepository::find_by_key( $ys_f2_key6 ) );
	} else {
		$ys_f2_skip( '[密碼] 這版 WordPress 沒有登入重算雜湊（wp_password_needs_rehash 不存在）' );
	}
	wp_set_password( $ys_f2_pw, $ys_f2_rh );
	$ys_f2_try( '[密碼] wp_set_password 設回同一個密碼 → 金鑰仍有效', static fn() => null !== YSAgentRepository::find_by_key( $ys_f2_key6 ) );
	wp_set_password( $ys_f2_pw . '-changed', $ys_f2_rh );
	$ys_f2_try( '[密碼] wp_set_password 改成不同密碼 → 金鑰作廢', static fn() => null === YSAgentRepository::find_by_key( $ys_f2_key6 ) );

	// ── F6. 欄位沒建好就不寫版本 ──
	$wpdb->query( "DROP TABLE IF EXISTS `{$ys_f2_tmp_table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "CREATE TABLE `{$ys_f2_tmp_table}` ( id bigint(20) unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY  (id) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$ys_f2_try( '[F6] 正常的資料庫：missing_columns 是空的', static fn() => [] === YSTableMaker::missing_columns() );
	$ys_f2_try( '[F6] missing_columns 抓得到缺的欄位、表不存在時整張都算缺', static function (): bool {
		$m = YSTableMaker::missing_columns( [ 'selftestcols' => [ 'id', 'preview_alert' ], 'selftestnone' => [ 'a', 'b' ] ] );
		return [ 'selftestcols.preview_alert', 'selftestnone.a', 'selftestnone.b' ] === $m;
	} );
	$ys_f2_approvals = YSTableMaker::table( 'approvals' );
	$ys_f2_no_dbdelta = static fn() => [];
	$ys_f2_redirect   = static fn( $q ) => is_string( $q ) ? str_replace( "SHOW COLUMNS FROM `{$ys_f2_approvals}`", "SHOW COLUMNS FROM `{$ys_f2_tmp_table}`", $q ) : $q;
	YSTableMaker::store_version( '2' );
	add_filter( 'dbdelta_queries', $ys_f2_no_dbdelta, 999 );
	add_filter( 'query', $ys_f2_redirect, 999 );
	try {
		$ys_f2_ct = YSTableMaker::create_tables();
	} finally {
		remove_filter( 'dbdelta_queries', $ys_f2_no_dbdelta, 999 );
		remove_filter( 'query', $ys_f2_redirect, 999 );
	}
	$ys_f2_try( '[F6] 升級後核准單表還缺欄位 → create_tables 回 false、版本號沒寫（下次載入再試）', static fn() => false === $ys_f2_ct && '2' === YSTableMaker::stored_version() );
	$ys_f2_try( '[F6] 欄位都在 → create_tables 回 true、版本號寫入', static fn() => true === YSTableMaker::create_tables() && YSTableMaker::DB_VERSION === YSTableMaker::stored_version() );

	// ── F7. OAuth 設定只有完整權限的管理員能改 ──
	add_role( $ys_f2_role, 'ysmcp fix2 half admin', [ 'read' => true, 'manage_options' => true ] );
	$ys_f2_half = $ys_f2_mkuser( 'half', $ys_f2_role );
	$ys_f2_try( '[F7] 完整管理員 can_change_protected=true；只有 manage_options 的帳號 false', static fn() => YSSettings::can_change_protected( $ys_f2_adm ) && ! YSSettings::can_change_protected( $ys_f2_half ) && ! YSSettings::can_change_protected( 0 ) );
	$ys_f2_hosts0 = (string) YSSettings::get( 'oauth_redirect_hosts' );
	$ys_f2_dcr0   = (int) YSSettings::get( 'oauth_dcr_enabled' );
	$ys_f2_try( '[F7] check_protected_change：值沒變或沒送 → 放行；改了 → 只有完整管理員放行', static function () use ( $ys_f2_half, $ys_f2_adm, $ys_f2_hosts0, $ys_f2_dcr0 ): bool {
		$other = 'evil-' . wp_generate_password( 6, false, false ) . '.example';
		return true === YSSettings::check_protected_change( $ys_f2_half, [] )
			&& true === YSSettings::check_protected_change( $ys_f2_half, [ 'oauth_redirect_hosts' => $ys_f2_hosts0, 'oauth_dcr_enabled' => $ys_f2_dcr0 ] )
			&& 'ys_mcp_settings_protected' === ( is_wp_error( $e = YSSettings::check_protected_change( $ys_f2_half, [ 'oauth_redirect_hosts' => $other ] ) ) ? $e->get_error_code() : '' )
			&& is_wp_error( YSSettings::check_protected_change( $ys_f2_half, [ 'oauth_dcr_enabled' => $ys_f2_dcr0 ? 0 : 1 ] ) )
			&& true === YSSettings::check_protected_change( $ys_f2_adm, [ 'oauth_redirect_hosts' => $other, 'oauth_dcr_enabled' => $ys_f2_dcr0 ? 0 : 1 ] );
	} );

	// 後台 AJAX 實測（settings_save）：先存下這幾個設定列，測完原樣還原。
	$ys_f2_stable   = YSTableMaker::table( 'settings' );
	$ys_f2_in       = implode( ',', array_fill( 0, count( $ys_f2_settings ), '%s' ) );
	$ys_f2_set_rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$ys_f2_stable}` WHERE setting_key IN ({$ys_f2_in})", $ys_f2_settings ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
	$ys_f2_ajax = static function ( int $uid, array $post ): array {
		wp_set_current_user( $uid );
		$post['nonce'] = wp_create_nonce( YSAdminMenu::NONCE_ACTION );
		$old_post      = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$old_request   = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$_POST         = $post;
		$_REQUEST      = $post;
		$ajax          = static fn() => true;
		$die           = static fn() => static function () {
			throw new \RuntimeException( 'ysmcpf2-ajax-die' );
		};
		add_filter( 'wp_doing_ajax', $ajax, 999 );
		add_filter( 'wp_die_ajax_handler', $die, 999 );
		ob_start();
		try {
			YSAdminAjax::settings_save();
		} catch ( \RuntimeException $e ) {
			if ( 'ysmcpf2-ajax-die' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			$out = (string) ob_get_clean();
			remove_filter( 'wp_doing_ajax', $ajax, 999 );
			remove_filter( 'wp_die_ajax_handler', $die, 999 );
			$_POST    = $old_post;
			$_REQUEST = $old_request;
			YSSettings::flush_cache();
		}
		$json = json_decode( $out, true );
		return is_array( $json ) ? $json : [ 'raw' => mb_substr( $out, 0, 200 ) ];
	};
	$ys_f2_base_post = [
		'audit_retention_days' => (string) YSSettings::get( 'audit_retention_days' ),
		'approval_ttl_hours'   => (string) YSSettings::get( 'approval_ttl_hours' ),
		'allowed_origins'      => (string) YSSettings::get( 'allowed_origins' ),
		'purge_on_uninstall'   => (string) YSSettings::get( 'purge_on_uninstall' ),
	];
	$ys_f2_ret0 = (int) YSSettings::get( 'audit_retention_days' );
	$ys_f2_ret1 = 77 === $ys_f2_ret0 ? 78 : 77;
	$ys_f2_try( '[F7] AJAX：次級管理員硬送不同的回呼主機 → 403、整次不存（保留天數也沒改）', static function () use ( $ys_f2_ajax, $ys_f2_half, $ys_f2_base_post, $ys_f2_ret0, $ys_f2_ret1, $ys_f2_hosts0, $ys_f2_dcr0 ): bool {
		$r = $ys_f2_ajax( $ys_f2_half, array_merge( $ys_f2_base_post, [ 'audit_retention_days' => (string) $ys_f2_ret1, 'oauth_redirect_hosts' => 'evil.example', 'oauth_dcr_enabled' => (string) $ys_f2_dcr0 ] ) );
		return false === ( $r['success'] ?? null ) && $ys_f2_ret0 === (int) YSSettings::get( 'audit_retention_days' ) && $ys_f2_hosts0 === (string) YSSettings::get( 'oauth_redirect_hosts' );
	} );
	$ys_f2_try( '[F7] AJAX：次級管理員硬把動態註冊切換 → 403、沒改', static function () use ( $ys_f2_ajax, $ys_f2_half, $ys_f2_base_post, $ys_f2_dcr0 ): bool {
		$r = $ys_f2_ajax( $ys_f2_half, array_merge( $ys_f2_base_post, [ 'oauth_dcr_enabled' => $ys_f2_dcr0 ? '0' : '1' ] ) );
		return false === ( $r['success'] ?? null ) && $ys_f2_dcr0 === (int) YSSettings::get( 'oauth_dcr_enabled' );
	} );
	$ys_f2_try( '[F7] AJAX：次級管理員不送保護欄位（設定頁上是唯讀）→ 其他設定照存、保護欄位不變', static function () use ( $ys_f2_ajax, $ys_f2_half, $ys_f2_base_post, $ys_f2_ret1, $ys_f2_hosts0, $ys_f2_dcr0 ): bool {
		$r = $ys_f2_ajax( $ys_f2_half, array_merge( $ys_f2_base_post, [ 'audit_retention_days' => (string) $ys_f2_ret1 ] ) );
		return true === ( $r['success'] ?? null ) && $ys_f2_ret1 === (int) YSSettings::get( 'audit_retention_days' ) && $ys_f2_hosts0 === (string) YSSettings::get( 'oauth_redirect_hosts' ) && $ys_f2_dcr0 === (int) YSSettings::get( 'oauth_dcr_enabled' );
	} );
	$ys_f2_try( '[F7] AJAX：完整管理員可以改回呼主機（claude.ai、chatgpt.com）', static function () use ( $ys_f2_ajax, $ys_f2_adm, $ys_f2_base_post, $ys_f2_dcr0 ): bool {
		$r = $ys_f2_ajax( $ys_f2_adm, array_merge( $ys_f2_base_post, [ 'oauth_redirect_hosts' => "claude.ai\nchatgpt.com", 'oauth_dcr_enabled' => (string) $ys_f2_dcr0 ] ) );
		return true === ( $r['success'] ?? null ) && "claude.ai\nchatgpt.com" === (string) YSSettings::get( 'oauth_redirect_hosts' );
	} );
	wp_set_current_user( $ys_f2_adm );
} catch ( \Throwable $e ) {
	$ys_f2_check( '資料庫測項中斷（' . get_class( $e ) . '：' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// 清理：設定列、版本號、暫存表、代理（含核准單）、文章、WooCommerce 物件、類型、角色、使用者、本次的稽核列。
	wp_set_current_user( $ys_f2_prev_uid );
	if ( is_array( $ys_f2_set_rows ) ) {
		$ys_f2_stable = YSTableMaker::table( 'settings' );
		foreach ( $ys_f2_settings as $ys_f2_k ) {
			$wpdb->delete( $ys_f2_stable, [ 'setting_key' => $ys_f2_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		foreach ( $ys_f2_set_rows as $ys_f2_row ) {
			$wpdb->insert( $ys_f2_stable, $ys_f2_row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		YSSettings::flush_cache();
	}
	if ( '' === $ys_f2_dbver ) {
		$wpdb->delete( YSTableMaker::table( 'settings' ), [ 'setting_key' => YSTableMaker::VERSION_KEY ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	} else {
		YSTableMaker::store_version( $ys_f2_dbver );
	}
	$wpdb->query( "DROP TABLE IF EXISTS `{$ys_f2_tmp_table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( array_filter( array_unique( $ys_f2_agents ) ) as $ys_f2_aid ) {
		YSAgentRepository::revoke( (int) $ys_f2_aid );
		YSAgentRepository::delete( (int) $ys_f2_aid );
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => (int) $ys_f2_aid ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	foreach ( array_unique( array_filter( $ys_f2_posts ) ) as $ys_f2_pid_c ) {
		wp_delete_post( (int) $ys_f2_pid_c, true );
	}
	if ( $ys_f2_has_woo ) {
		foreach ( $ys_f2_wc['order'] as $ys_f2_x ) {
			$ys_f2_o = wc_get_order( (int) $ys_f2_x );
			if ( $ys_f2_o ) {
				$ys_f2_o->delete( true );
			}
		}
		foreach ( $ys_f2_wc['coupon'] as $ys_f2_x ) {
			( new \WC_Coupon( (int) $ys_f2_x ) )->delete( true );
		}
		foreach ( $ys_f2_wc['product'] as $ys_f2_x ) {
			$ys_f2_p = wc_get_product( (int) $ys_f2_x );
			if ( $ys_f2_p ) {
				$ys_f2_p->delete( true );
			}
		}
	}
	foreach ( $ys_f2_types as $ys_f2_t ) {
		unregister_post_type( $ys_f2_t );
	}
	if ( is_multisite() ) {
		require_once ABSPATH . 'wp-admin/includes/ms.php';
	}
	foreach ( $ys_f2_users as $ys_f2_uid ) {
		if ( get_userdata( $ys_f2_uid ) ) {
			if ( is_multisite() ) {
				revoke_super_admin( (int) $ys_f2_uid );
				wpmu_delete_user( (int) $ys_f2_uid );
			} else {
				wp_delete_user( (int) $ys_f2_uid );
			}
		}
	}
	remove_role( $ys_f2_role );
	if ( [] !== $ys_f2_users || [] !== $ys_f2_agents ) {
		$ys_f2_uids = implode( ',', array_map( 'intval', array_merge( $ys_f2_users, [ 0 ] ) ) );
		$ys_f2_aids = implode( ',', array_map( 'intval', array_merge( $ys_f2_agents, [ 0 ] ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . YSTableMaker::table( 'audit' ) . " WHERE id > %d AND ( user_id IN ({$ys_f2_uids}) OR agent_id IN ({$ys_f2_aids}) )", $ys_f2_audit0 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 都是整數
	}
	$ys_f2_left_users = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $ys_f2_tag ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$ys_f2_left_posts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s OR post_name LIKE %s", $wpdb->esc_like( $ys_f2_tag ) . '%', $wpdb->esc_like( $ys_f2_tag ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$ys_f2_left_tmp   = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $ys_f2_tmp_table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$ys_f2_check( '測試資料已清乾淨（使用者 ' . $ys_f2_left_users . '、文章 ' . $ys_f2_left_posts . '、暫存表 ' . ( '' === $ys_f2_left_tmp ? '無' : '有' ) . '、角色 ' . ( get_role( $ys_f2_role ) ? '有' : '無' ) . '）', 0 === $ys_f2_left_users && 0 === $ys_f2_left_posts && '' === $ys_f2_left_tmp && null === get_role( $ys_f2_role ) );
}

echo "\n合計：{$ys_f2_pass} 通過，{$ys_f2_fail} 失敗\n";
if ( $ys_f2_fail > 0 ) {
	exit( 1 );
}
