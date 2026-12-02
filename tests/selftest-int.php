<?php
/**
 * YS MCP 整合收尾自我測試（在 WordPress 內執行）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-int.php
 * 涵蓋：1 開單前驗證（ys_validate、唯讀守門）、2 核准單預覽（filter、清理、跳脫、寫入被擋）、3 低權限管理員（can_manage）、
 * 4 解除安裝清 transient、5 ys-components 的 {}、6 核准列表只讀摘要、7 第三方 ability 的一般權限。
 * 需要資料庫的測項自己建、自己清。任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Database\YSUninstallCleaner;
use YangSheep\MCP\Security\YSReadOnlyGuard;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\GreenShift\YSGsJson;
use YangSheep\MCP\Tools\GreenShift\YSGsWriteTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSComponents\YSComponentTools;

$ys_int_fail = 0;
$ys_int_pass = 0;
$ys_int_check = static function ( string $label, bool $ok ) use ( &$ys_int_fail, &$ys_int_pass ): void {
	if ( $ok ) {
		++$ys_int_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_int_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_int_try = static function ( string $label, callable $fn ) use ( $ys_int_check ): void {
	try {
		$ys_int_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_int_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 160 ) . '）', false );
	}
};

foreach ( [ YSReadOnlyGuard::class, YSApprovalPreview::class, YSUninstallCleaner::class, YSGsJson::class, YSToolCaller::class ] as $ys_int_class ) {
	if ( ! class_exists( $ys_int_class ) ) {
		echo "FAIL  類別不存在：{$ys_int_class}\n";
		exit( 1 );
	}
}

// ═══════════════ 純邏輯 ═══════════════

// ── 1. 唯讀守門的查詢分類 ──
$ys_int_try( '[1] SELECT／SHOW／DESCRIBE／EXPLAIN 算讀', static fn() => YSReadOnlyGuard::is_read_query( 'SELECT 1' ) && YSReadOnlyGuard::is_read_query( "  show tables like 'x'" ) && YSReadOnlyGuard::is_read_query( 'DESCRIBE wp_posts' ) && YSReadOnlyGuard::is_read_query( 'EXPLAIN SELECT 1' ) );
$ys_int_try( '[1] 註解開頭的 SELECT 算讀', static fn() => YSReadOnlyGuard::is_read_query( "/* x */ -- y\nSELECT 1" ) );
$ys_int_try( '[1] INSERT／UPDATE／DELETE／REPLACE／DROP／ALTER／TRUNCATE／CREATE 不算讀', static function (): bool {
	foreach ( [ 'INSERT INTO t VALUES (1)', 'update t set a=1', 'DELETE FROM t', 'REPLACE INTO t VALUES (1)', 'DROP TABLE t', 'ALTER TABLE t ADD c int', 'TRUNCATE t', 'CREATE TABLE t (a int)' ] as $q ) {
		if ( YSReadOnlyGuard::is_read_query( $q ) ) {
			return false;
		}
	}
	return true;
} );
$ys_int_try( '[1] 註解藏在前面的 UPDATE 不算讀', static fn() => ! YSReadOnlyGuard::is_read_query( "/* SELECT */ UPDATE t SET a=1" ) && ! YSReadOnlyGuard::is_read_query( "-- SELECT\nDELETE FROM t" ) );
$ys_int_try( '[1] SELECT … INTO OUTFILE／DUMPFILE 不算讀', static fn() => ! YSReadOnlyGuard::is_read_query( "SELECT 1 INTO OUTFILE '/tmp/x'" ) && ! YSReadOnlyGuard::is_read_query( "select a from t into dumpfile '/tmp/y'" ) );

// ── 2. 預覽的清理與跳脫 ──
$ys_int_try( '[2] normalize：null／空陣列 → null；格式不對 → 失敗說明', static function (): bool {
	$bad = YSApprovalPreview::normalize( 'x' );
	return null === YSApprovalPreview::normalize( null ) && null === YSApprovalPreview::normalize( [] ) && is_array( $bad ) && '' !== $bad['error'];
} );
$ys_int_try( '[2] normalize：WP_Error → 失敗說明、不丟例外', static function (): bool {
	$p = YSApprovalPreview::normalize( new \WP_Error( 'x', '查不到商品' ) );
	return is_array( $p ) && false !== strpos( $p['error'], '查不到商品' );
} );
$ys_int_try( '[2] normalize：摘要截斷、列數上限、不認得的 tone 變 normal', static function (): bool {
	$rows = [];
	for ( $i = 0; $i < YSApprovalPreview::MAX_ROWS + 15; $i++ ) {
		$rows[] = [ 'label' => 'L' . $i, 'value' => 'V', 'tone' => 'evil' ];
	}
	$p = YSApprovalPreview::normalize( [ 'summary' => str_repeat( '長', 500 ), 'rows' => $rows ] );
	return is_array( $p ) && mb_strlen( $p['summary'] ) <= YSApprovalPreview::MAX_SUMMARY + 1 && count( $p['rows'] ) <= YSApprovalPreview::MAX_ROWS && 'normal' === $p['rows'][0]['tone'];
} );
$ys_int_try( '[2] is_alert：有 danger 列或警告才算', static function (): bool {
	$a = YSApprovalPreview::normalize( [ 'summary' => 's', 'rows' => [ [ 'label' => 'a', 'value' => 'b', 'tone' => 'danger' ] ] ] );
	$b = YSApprovalPreview::normalize( [ 'summary' => 's', 'warnings' => [ '小心' ] ] );
	$c = YSApprovalPreview::normalize( [ 'summary' => 's', 'rows' => [ [ 'label' => 'a', 'value' => 'b', 'tone' => 'warning' ] ] ] );
	return YSApprovalPreview::is_alert( $a ) && YSApprovalPreview::is_alert( $b ) && ! YSApprovalPreview::is_alert( $c );
} );
$ys_int_try( '[2] render_html：全部跳脫（<script>、屬性引號）', static function (): bool {
	$p    = YSApprovalPreview::normalize(
		[
			'summary'  => '<script>alert(1)</script>',
			'rows'     => [ [ 'label' => '"><img src=x onerror=1>', 'value' => '<b>x</b>', 'tone' => 'warning' ] ],
			'warnings' => [ '<i>w</i>' ],
		]
	);
	$html = YSApprovalPreview::render_html( $p );
	return false === strpos( $html, '<script>' ) && false === strpos( $html, '<img' ) && false === strpos( $html, '<b>x' ) && false === strpos( $html, '<i>w' ) && false !== strpos( $html, '&lt;script&gt;' ) && false !== strpos( $html, 'class="is-warning"' );
} );
$ys_int_try( '[2] decode：壞 JSON → null；render_html( null ) 有說明', static fn() => null === YSApprovalPreview::decode( '{bad' ) && null === YSApprovalPreview::decode( null ) && '' !== YSApprovalPreview::render_html( null ) );

// ── 5. ys-components 的 {} ──
$ys_int_try( '[5] restore_blocks：parse_blocks 後序列化仍保留 {}（含子區塊），[] 照舊', static function (): bool {
	$content = '<!-- wp:group {"metadata":{},"style":{"spacing":{}}} --><div class="wp-block-group"><!-- wp:paragraph {"ysEmpty":{},"list":[]} --><p>y</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
	$plain   = serialize_blocks( parse_blocks( $content ) );
	$fixed   = serialize_blocks( YSGsJson::restore_blocks( parse_blocks( $content ), $content ) );
	return false === strpos( $plain, '"metadata":{}' ) && false !== strpos( $fixed, '"metadata":{}' ) && false !== strpos( $fixed, '"spacing":{}' ) && false !== strpos( $fixed, '"ysEmpty":{}' ) && false !== strpos( $fixed, '"list":[]' );
} );
$ys_int_try( '[5] restore_blocks：區塊不平衡時原樣回傳', static function (): bool {
	$content = '<!-- wp:paragraph {"a":{}} --><p>x</p>';
	$blocks  = parse_blocks( $content );
	return YSGsJson::restore_blocks( $blocks, $content ) === $blocks;
} );
$ys_int_try( '[5] skeleton：type=object 的預設 {} 寫成 {}，其他照舊', static function (): bool {
	$type = new \WP_Block_Type(
		'ysmcptest/skeleton',
		[
			'attributes' => [
				'style' => [ 'type' => 'object', 'default' => [] ],
				'items' => [ 'type' => 'array', 'default' => [] ],
				'n'     => [ 'type' => 'number', 'default' => 1 ],
			],
		]
	);
	$m    = new \ReflectionMethod( YSComponentTools::class, 'skeleton' );
	$out  = (string) $m->invoke( null, $type );
	return false !== strpos( $out, '"style":{}' ) && false !== strpos( $out, '"items":[]' ) && false !== strpos( $out, '"n":1' );
} );
$ys_int_try( '[5] ys-components 工具全部唯讀', static function (): bool {
	if ( ! function_exists( 'wp_get_abilities' ) ) {
		return true;
	}
	foreach ( wp_get_abilities() as $ability ) {
		if ( 0 === strpos( $ability->get_name(), 'ys-mcp/ys-components-' ) && YSAbilityPolicy::RISK_READ !== YSAbilityPolicy::risk( $ability ) ) {
			return false;
		}
	}
	return true;
} );

// ── 6. 列表完整性判斷（只看頭尾） ──
$ys_int_try( '[6] preview_complete_parts：開頭標記／舊版截斷結尾 → 不完整；一般 → 完整', static function (): bool {
	$full = '{"a":1}';
	$bad1 = YSApprovalRepository::PREVIEW_INCOMPLETE . ' {"a":';
	$bad2 = '{"a":"…（太長，已截斷）';
	$cut  = static fn( string $s ): array => [ mb_substr( $s, 0, 64 ), mb_substr( $s, -16 ) ];
	[ $h1, $t1 ] = $cut( $full );
	[ $h2, $t2 ] = $cut( $bad1 );
	[ $h3, $t3 ] = $cut( $bad2 );
	return YSApprovalRepository::preview_complete_parts( $h1, $t1 ) && ! YSApprovalRepository::preview_complete_parts( $h2, $t2 ) && ! YSApprovalRepository::preview_complete_parts( $h3, $t3 )
		&& YSApprovalRepository::preview_complete( $full ) === YSApprovalRepository::preview_complete_parts( $h1, $t1 )
		&& YSApprovalRepository::preview_complete( $bad2 ) === YSApprovalRepository::preview_complete_parts( $h3, $t3 );
} );

// ── 7. 一般權限：第三方只看 meta 宣告的能力，不呼叫 permission_callback ──
$ys_int_try( '[7] 自家 ability 沒宣告 ys_capability 時預設 manage_options', static function (): bool {
	$a = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'ys-mcp/option-update' ) : null;
	return $a instanceof \WP_Ability && 'manage_options' === YSAbilityPolicy::general_capability( $a );
} );

// ═══════════════ 需要資料庫的測項（自己建、自己清） ═══════════════
require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
$ys_int_tag      = 'ysmcptest-int-' . strtolower( wp_generate_password( 6, false ) );
$ys_int_users    = [];
$ys_int_agents   = [];
$ys_int_options  = [ 'ysmcptest_int_guard', 'ysmcptest_int_guard2' ];
$ys_int_prev_uid = get_current_user_id();
$ys_int_mkuser   = static function ( string $suffix, string $role, array $caps = [] ) use ( $ys_int_tag, &$ys_int_users ): int {
	$id = wp_insert_user(
		[
			'user_login' => $ys_int_tag . '-' . $suffix,
			'user_email' => $ys_int_tag . '-' . $suffix . '@example.invalid',
			'user_pass'  => wp_generate_password( 24 ),
			'role'       => $role,
		]
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試使用者失敗：' . $id->get_error_message() );
	}
	$user = new \WP_User( $id );
	foreach ( $caps as $cap ) {
		$user->add_cap( $cap );
	}
	clean_user_cache( $id );
	$ys_int_users[] = (int) $id;
	return (int) $id;
};

try {
	add_filter( 'send_password_change_email', '__return_false' );
	add_filter( 'send_email_change_email', '__return_false' );
	$ys_int_adm = $ys_int_mkuser( 'adm', 'administrator' );
	$ys_int_au  = $ys_int_mkuser( 'au', 'author' );
	// 次級管理員：作者＋manage_options／edit_users／list_users（沒有 unfiltered_html、delete_users…）。
	$ys_int_op = $ys_int_mkuser( 'op', 'author', [ 'manage_options', 'edit_users', 'list_users' ] );

	// ── 1. 唯讀守門真的擋寫入 ──
	wp_set_current_user( $ys_int_adm );
	$ys_int_try( '[1] 守門內 update_option 沒寫進資料庫、守門外照常', static function (): bool {
		$run = YSReadOnlyGuard::run( static fn() => update_option( 'ysmcptest_int_guard', 'inside', false ) );
		wp_cache_delete( 'ysmcptest_int_guard', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$inside_missing = false === get_option( 'ysmcptest_int_guard' );
		$after          = update_option( 'ysmcptest_int_guard2', 'outside', false );
		return false === $run['result'] && $run['blocked'] >= 1 && $inside_missing && true === $after && ! YSReadOnlyGuard::active();
	} );
	$ys_int_try( '[1] 守門內丟例外：守門照樣拿掉', static function (): bool {
		try {
			YSReadOnlyGuard::run(
				static function (): void {
					throw new \RuntimeException( 'boom' );
				}
			);
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		return ! YSReadOnlyGuard::active() && false === has_filter( 'query', [ YSReadOnlyGuard::class, 'filter_query' ] );
	} );

	// ── 1. pre_validate：option-update 的檢查在開單前跑 ──
	$ys_int_opt = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'ys-mcp/option-update' ) : null;
	$ys_int_try( '[1] option-update 宣告 ys_validate', static fn() => $ys_int_opt instanceof \WP_Ability && is_callable( $ys_int_opt->get_meta_item( 'ys_validate' ) ) );
	$ys_int_try( '[1] pre_validate：封鎖清單的 option → 錯誤（不開單）', static function () use ( $ys_int_opt ): bool {
		$r = YSToolCaller::pre_validate( $ys_int_opt, [ 'name' => 'siteurl', 'value' => 'https://evil.example' ] );
		return is_wp_error( $r ) && 'ys_mcp_option_blocked' === $r->get_error_code() && false === strpos( $r->get_error_message(), '核准單' );
	} );
	$ys_int_try( '[1] pre_validate：值有遮蔽字串 → 錯誤', static function () use ( $ys_int_opt ): bool {
		$r = YSToolCaller::pre_validate( $ys_int_opt, [ 'name' => 'ysmcptest_int_guard', 'value' => '[ys-mcp-masked: 9 chars]' ] );
		return is_wp_error( $r ) && 'ys_mcp_masked_value' === $r->get_error_code();
	} );
	$ys_int_try( '[1] pre_validate：一般 option → 通過', static fn() => true === YSToolCaller::pre_validate( $ys_int_opt, [ 'name' => 'ysmcptest_int_guard', 'value' => 'ok' ] ) );
	$ys_int_try( '[1] option-update 的一般權限只看 manage_options（權限檢查不再帶輸入驗證）', static function () use ( $ys_int_opt ): bool {
		return true === $ys_int_opt->check_permissions( [ 'name' => 'siteurl', 'value' => 'x' ] );
	} );
	$ys_int_trash = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'ys-mcp/post-trash' ) : null;
	$ys_int_try( '[1] post-trash：不存在的文章 → 開單前就錯', static function () use ( $ys_int_trash ): bool {
		return $ys_int_trash instanceof \WP_Ability && is_wp_error( YSToolCaller::pre_validate( $ys_int_trash, [ 'post_id' => 999999999 ] ) );
	} );
	$ys_int_try( '[1] greenshift class-upsert 驗證：名稱不合規 → 錯誤', static function (): bool {
		$r = YSGsWriteTools::validate_class_upsert( [ 'value' => 'Bad Name', 'css' => '.x{}', 'expected_class_hash' => 'new', 'expected_option_hash' => 'x' ] );
		return is_wp_error( $r ) && 'ys_mcp_gs_class_name' === $r->get_error_code();
	} );
	$ys_int_try( '[1][2] 各包驗證／預覽函式都存在', static function (): bool {
		$need = [
			'YangSheep\\MCP\\Tools\\Elementor\\YSElementorWriteTools'   => [ 'validate_delete', 'preview_delete', 'validate_page_write', 'preview_page_write' ],
			'YangSheep\\MCP\\Tools\\GreenShift\\YSGsWriteTools'         => [ 'validate_page_write', 'preview_page_write', 'validate_class_upsert', 'preview_class_upsert' ],
			'YangSheep\\MCP\\Tools\\WooCommerce\\YSWooProductTools'     => [ 'validate_price', 'preview_price' ],
			'YangSheep\\MCP\\Tools\\WooCommerce\\YSWooOrderTools'       => [ 'validate_status', 'preview_status', 'validate_refund', 'preview_refund', 'validate_customer_note' ],
			'YangSheep\\MCP\\Tools\\WooCommerce\\YSWooCouponTools'      => [ 'validate_upsert' ],
			'YangSheep\\MCP\\Tools\\YSCart\\YSCartWriteTools'           => [ 'validate_price', 'preview_price' ],
			'YangSheep\\MCP\\Tools\\Core\\YSPostTools'                  => [ 'validate_trash' ],
			'YangSheep\\MCP\\Tools\\RankMath\\YSRankMathTools'          => [ 'validate_indexing' ],
			'YangSheep\\MCP\\Tools\\Multilingual\\YSMultilingualAi'     => [ 'validate_translate' ],
			'YangSheep\\MCP\\Tools\\Multilingual\\YSMultilingualVisibility' => [ 'validate_type_rules' ],
		];
		foreach ( $need as $class => $methods ) {
			foreach ( $methods as $method ) {
				if ( ! method_exists( $class, $method ) ) {
					echo "      缺 {$class}::{$method}\n";
					return false;
				}
			}
		}
		return true;
	} );
	$ys_int_try( '[1][2] 已註冊的破壞性工具：驗證與預覽 meta 都是 callable', static function (): bool {
		$expect = [
			'ys-mcp/greenshift-page-write'      => [ 'ys_validate', 'ys_preview' ],
			'ys-mcp/greenshift-class-upsert'    => [ 'ys_validate', 'ys_preview' ],
			'ys-mcp/elementor-element-delete'   => [ 'ys_validate', 'ys_preview' ],
			'ys-mcp/elementor-page-write'       => [ 'ys_validate', 'ys_preview' ],
			'ys-mcp/woocommerce-product-price-update' => [ 'ys_validate', 'ys_preview' ],
			'ys-mcp/woocommerce-order-status-update'  => [ 'ys_validate', 'ys_preview' ],
			'ys-mcp/woocommerce-order-refund-create'  => [ 'ys_validate', 'ys_preview' ],
			'ys-mcp/yscart-product-price-update' => [ 'ys_validate', 'ys_preview' ],
			'ys-mcp/rankmath-post-indexing-update' => [ 'ys_validate' ],
		];
		$seen = 0;
		foreach ( $expect as $name => $keys ) {
			$a = wp_get_ability( $name );
			if ( ! $a instanceof \WP_Ability ) {
				continue; // 依賴外掛沒裝的站不會註冊。
			}
			++$seen;
			foreach ( $keys as $key ) {
				if ( ! is_callable( $a->get_meta_item( $key ) ) ) {
					echo "      {$name} 缺 {$key}\n";
					return false;
				}
			}
		}
		echo "      （這個站註冊了其中 {$seen} 個）\n";
		return true;
	} );

	// ── 2. build：filter 寫入被擋、例外不擋開單 ──
	$ys_int_try( '[2] build：預覽 filter 想寫入 → 被擋下並註記，摘要照樣回', static function () use ( $ys_int_opt ): bool {
		$cb = static function ( $preview, $name ) {
			if ( 'ys-mcp/option-update' !== $name ) {
				return $preview;
			}
			update_option( 'ysmcptest_int_guard', 'from-preview', false );
			return [ 'summary' => '改 ysmcptest_int_guard', 'rows' => [ [ 'label' => '值', 'value' => 'ok', 'tone' => 'danger' ] ] ];
		};
		add_filter( YSApprovalPreview::FILTER, $cb, 50, 2 );
		try {
			$b = YSApprovalPreview::build( $ys_int_opt, [ 'name' => 'ysmcptest_int_guard', 'value' => 'ok' ] );
		} finally {
			remove_filter( YSApprovalPreview::FILTER, $cb, 50 );
		}
		wp_cache_delete( 'ysmcptest_int_guard', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$p = YSApprovalPreview::decode( $b['json'] );
		return '改 ysmcptest_int_guard' === $b['summary'] && true === $b['alert'] && is_array( $p ) && [] !== $p['notes'] && false === get_option( 'ysmcptest_int_guard' );
	} );
	$ys_int_try( '[2] build：預覽 filter 丟例外 → 回失敗說明，不丟出', static function () use ( $ys_int_opt ): bool {
		$cb = static function () {
			throw new \RuntimeException( 'preview boom' );
		};
		add_filter( YSApprovalPreview::FILTER, $cb, 50, 0 );
		try {
			$b = YSApprovalPreview::build( $ys_int_opt, [ 'name' => 'x', 'value' => 'y' ] );
		} finally {
			remove_filter( YSApprovalPreview::FILTER, $cb, 50 );
		}
		$p = YSApprovalPreview::decode( $b['json'] );
		return is_array( $p ) && '' !== $p['error'] && ! YSReadOnlyGuard::active();
	} );
	$ys_int_try( '[2] build：沒有預覽 → 空摘要、不是 alert', static function () use ( $ys_int_opt ): bool {
		$b = YSApprovalPreview::build( $ys_int_opt, [ 'name' => 'x', 'value' => 'y' ] );
		return '' === $b['summary'] && false === $b['alert'] && '' === $b['json'];
	} );

	// ── 3. 低權限管理員 ──
	$ys_int_try( '[3] can_manage：次級管理員不能管綁管理員的', static function () use ( $ys_int_op, $ys_int_adm ): bool {
		$r = YSAgentRepository::can_manage( $ys_int_op, $ys_int_adm );
		return is_wp_error( $r ) && 'ys_mcp_agent_manage_denied' === $r->get_error_code();
	} );
	$ys_int_try( '[3] can_manage：次級管理員可以管能力是子集的作者、管理員可以管作者', static fn() => true === YSAgentRepository::can_manage( $ys_int_op, $ys_int_au ) && true === YSAgentRepository::can_manage( $ys_int_adm, $ys_int_au ) );
	$ys_int_try( '[3] can_manage：綁定帳號已不存在 → 放行；can_bind 同情況 → 拒絕', static fn() => true === YSAgentRepository::can_manage( $ys_int_op, 999999999 ) && is_wp_error( YSAgentRepository::can_bind( $ys_int_op, 999999999 ) ) );
	$ys_int_try( '[3] can_bind 訊息沿用「不能把代理綁給他」', static function () use ( $ys_int_op, $ys_int_adm ): bool {
		$r = YSAgentRepository::can_bind( $ys_int_op, $ys_int_adm );
		return is_wp_error( $r ) && 'ys_mcp_agent_bind_denied' === $r->get_error_code() && false !== strpos( $r->get_error_message(), '綁給他' );
	} );
	$ys_int_r      = YSAgentRepository::create( [ 'name' => $ys_int_tag . '-adm', 'user_id' => $ys_int_adm ], $ys_int_adm );
	$ys_int_ag_adm = is_array( $ys_int_r ) ? (int) $ys_int_r[0] : 0;
	$ys_int_agents[] = $ys_int_ag_adm;
	$ys_int_try( '[3] update：次級管理員改綁管理員的代理名稱 → 拒絕、沒改到', static function () use ( $ys_int_ag_adm, $ys_int_op, $ys_int_tag ): bool {
		$r = YSAgentRepository::update( $ys_int_ag_adm, [ 'name' => 'hijacked' ], $ys_int_op );
		$a = YSAgentRepository::find( $ys_int_ag_adm );
		return is_wp_error( $r ) && $a && $a['name'] === $ys_int_tag . '-adm';
	} );
	$ys_int_try( '[3] update：管理員自己改 → 成功', static fn() => true === YSAgentRepository::update( $ys_int_ag_adm, [ 'name' => $ys_int_tag . '-adm2' ], $ys_int_adm ) );
	$ys_int_try( '[3] can_manage_agent：次級管理員 → 拒絕；管理員 → 通過；不存在的代理 → 放行', static fn() => is_wp_error( YSAgentRepository::can_manage_agent( $ys_int_op, $ys_int_ag_adm ) ) && true === YSAgentRepository::can_manage_agent( $ys_int_adm, $ys_int_ag_adm ) && true === YSAgentRepository::can_manage_agent( $ys_int_op, 999999999 ) );

	// ── 6. 核准列表只讀摘要；展開內容跳脫 ──
	$ys_int_big  = wp_json_encode( [ 'name' => 'ysmcptest_int_guard', 'value' => str_repeat( 'x', 20000 ) . '<script>alert(1)</script>' ] );
	$ys_int_human = (string) wp_json_encode( YSApprovalPreview::normalize( [ 'summary' => '摘要 <b>粗</b>', 'warnings' => [ '要注意' ] ] ) );
	$ys_int_ap   = YSApprovalRepository::create(
		[
			'agent_id'        => $ys_int_ag_adm,
			'user_id'         => $ys_int_adm,
			'ability'         => 'ys-mcp/option-update',
			'risk'            => 'write',
			'input_hash'      => str_repeat( 'd', 64 ),
			'input_preview'   => (string) $ys_int_big,
			'preview_summary' => '摘要 <b>粗</b>',
			'preview_alert'   => true,
			'human_preview'   => $ys_int_human,
		],
		1
	);
	$ys_int_try( '[6] create 存進摘要、alert、human_preview', static function () use ( $ys_int_ap ): bool {
		$row = YSApprovalRepository::find( $ys_int_ap );
		return $ys_int_ap > 0 && $row && '摘要 <b>粗</b>' === $row['preview_summary'] && 1 === (int) $row['preview_alert'] && is_array( YSApprovalPreview::decode( (string) $row['human_preview'] ) );
	} );
	$ys_int_try( '[6] paginate：沒有 input_preview／human_preview 全文，有大小與頭尾', static function () use ( $ys_int_ap, $ys_int_big ): bool {
		$hit = null;
		foreach ( YSApprovalRepository::paginate( '', 1, 50 )['rows'] as $row ) {
			if ( (int) $row['id'] === $ys_int_ap ) {
				$hit = $row;
			}
		}
		return is_array( $hit ) && ! array_key_exists( 'input_preview', $hit ) && ! array_key_exists( 'human_preview', $hit )
			&& (int) $hit['preview_bytes'] === strlen( (string) $ys_int_big ) && strlen( (string) $hit['preview_head'] ) <= 64 * 4 && '' !== (string) $hit['preview_tail']
			&& YSApprovalRepository::preview_complete_parts( (string) $hit['preview_head'], (string) $hit['preview_tail'] );
	} );
	$ys_int_try( '[6] approval_detail_html：預覽與完整參數都跳脫', static function () use ( $ys_int_ap ): bool {
		$html = YSAdminMenu::approval_detail_html( (array) YSApprovalRepository::find( $ys_int_ap ) );
		return false === strpos( $html, '<script>' ) && false === strpos( $html, '<b>粗' ) && false !== strpos( $html, '&lt;script&gt;' ) && false !== strpos( $html, '要注意' );
	} );

	// ── 7. 第三方 ability：一般權限不呼叫 permission_callback ──
	$ys_int_try( '[7] 第三方 ability 沒宣告能力 → 一般權限放行（逐筆權限留給 tools/call 用真實輸入檢查）', static function () use ( $ys_int_au ): bool {
		$third = null;
		foreach ( wp_get_abilities() as $ability ) {
			if ( 0 !== strpos( $ability->get_name(), 'ys-mcp/' ) && '' === YSAbilityPolicy::general_capability( $ability ) ) {
				$third = $ability;
				break;
			}
		}
		if ( null === $third ) {
			echo "      （這個站沒有第三方 ability，略過）\n";
			return true;
		}
		wp_set_current_user( $ys_int_au );
		$ok = YSAbilityPolicy::user_can_list( $third );
		wp_set_current_user( 0 );
		return true === $ok;
	} );

	// ── 4. 解除安裝清 transient（用較窄的前綴，不碰真的資料） ──
	if ( wp_using_ext_object_cache() ) {
		echo "SKIP  [4] 有外部物件快取，transient 不在資料表\n";
	} else {
		$ys_int_try( '[4] purge_site：清掉前綴的 option、transient、site transient；底線照字面比對', static function (): bool {
			global $wpdb;
			$p = 'ys_mcp_selftestu_';
			set_transient( $p . 'comp_a', [ 'x' ], 300 );
			set_site_transient( $p . 'b', 1, 300 );
			add_option( $p . 'lock', '1', '', false );
			add_option( 'ys_mcp_selftestuXkeep', '1', '', false );
			$deleted = YSUninstallCleaner::purge_site( $p );
			$left    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( $p ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$keep    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", 'ys_mcp_selftestuXkeep' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			delete_option( 'ys_mcp_selftestuXkeep' );
			return $deleted >= 5 && 0 === $left && 1 === $keep;
		} );
	}
	$ys_int_try( '[4] uninstall.php 有呼叫清理', static function (): bool {
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return false !== strpos( $src, 'YSUninstallCleaner::purge_site()' ) && false !== strpos( $src, 'YSUninstallCleaner::purge_network()' );
	} );
} catch ( \Throwable $e ) {
	$ys_int_check( '資料庫測項中斷（' . get_class( $e ) . '：' . $e->getMessage() . '）', false );
} finally {
	wp_set_current_user( $ys_int_prev_uid );
	foreach ( array_filter( array_unique( $ys_int_agents ) ) as $ys_int_aid ) {
		YSAgentRepository::revoke( (int) $ys_int_aid );
		YSAgentRepository::delete( (int) $ys_int_aid );
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => (int) $ys_int_aid ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	foreach ( $ys_int_options as $ys_int_opt_name ) {
		delete_option( $ys_int_opt_name );
	}
	foreach ( $ys_int_users as $ys_int_uid ) {
		wp_delete_user( (int) $ys_int_uid );
	}
	$ys_int_left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $ys_int_tag ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$ys_int_check( '測試資料已清乾淨（剩下的測試使用者：' . $ys_int_left . '）', 0 === $ys_int_left );
}

echo "\n合計：{$ys_int_pass} 通過，{$ys_int_fail} 失敗\n";
if ( $ys_int_fail > 0 ) {
	exit( 1 );
}
