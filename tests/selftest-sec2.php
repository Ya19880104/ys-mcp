<?php
/**
 * YS MCP 安全修正第二輪（sec2）自我測試（在 WordPress 內執行）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-sec2.php
 * 涵蓋（編號對應修正項目）：
 * 1. REST 通道：自家產品 namespace 只准 GET、加寫入封鎖字、url-details 封鎖、敏感前綴改成真的 namespace；
 *    註冊假的 ys-ecommerce-headless/v1 路由，POST 不能授權、GET 可以。
 * 2. 沒付款紀錄的訂單改成處理中／待出貨／已出貨／已完成：沒帶 confirm_unpaid=true 就拒絕；預覽有 danger 列列出實際副作用。
 * 3. debug-log-tail：先遮蔽再搜尋（搜不到被遮掉的秘密）。
 * 4. module-table-query：長文字／JSON／二進位欄位只准 IS NULL／NOT NULL、不准排序；個資表的文字欄位要 show_pii 才能篩選。
 * 5. 商品上架一律核准、預覽列出價格；新增商品仍只能草稿。
 * 6. 已付款或已出貨訂單改帳單收件資料一律核准、預覽列改前改後。
 * 7. 金流物流設定改成白名單；測試模式、環境、回呼網址類欄位一律不准。
 * 8. 高權限能力補 unfiltered_html、edit_theme_options、list_users、manage_network*。
 * 9. users-list 沒帶 show_pii 時 search 不比對 email。
 * 10. 網址主機尾端有點（example.com.）拒絕。
 * 11. 模組作者只認設定清單（預設 YANGSHEEP DESIGN）與自家網域；類別前綴要對得上代稱或 Text Domain。
 * 12. 模組文件：秘密檔名不讀、內容遮蔽秘密；debug.log 路徑遮蔽（ABSPATH、WP_CONTENT_DIR、其他絕對路徑）；
 *     cron-event-run 擋 WordPress 自動更新與 YS CART／add-on 扣款續訂佣金排程。
 * 另：條件核准機制（approval_when → meta ys_approval_when → YSToolCaller::conditional_approval）。
 *
 * 需要資料庫或檔案的測項自己建、自己清（名稱一律 ysmcpsec2 開頭：使用者、角色、暫存資料夾、REST 測試路由只在這次請求）。
 * 任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Core\YSMaintenanceTools;
use YangSheep\MCP\Tools\Core\YSMediaUploader;
use YangSheep\MCP\Tools\Core\YSRestRoutes;
use YangSheep\MCP\Tools\Core\YSUserTools;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleSource;
use YangSheep\MCP\Tools\Modules\YSModuleTableQuery;
use YangSheep\MCP\Tools\YSCart\YSCartOrderTools;
use YangSheep\MCP\Tools\YSCart\YSCartPack;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsTools;
use YangSheep\MCP\Tools\YSComponents\YSComponentRegistry;
use YangSheep\MCP\Tools\YSPackRegistry;
use YangSheep\MCP\Security\YSSecretMasker;

$ys_s2_fail  = 0;
$ys_s2_pass  = 0;
$ys_s2_check = static function ( string $label, bool $ok ) use ( &$ys_s2_fail, &$ys_s2_pass ): void {
	if ( $ok ) {
		++$ys_s2_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_s2_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_s2_try = static function ( string $label, callable $fn ) use ( $ys_s2_check ): void {
	try {
		$ys_s2_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_s2_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 160 ) . '）', false );
	}
};
$ys_s2_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';
$ys_s2_say  = static function ( string $text ): void {
	echo '      ' . $text . "\n";
};

// 清理清單（最後一定跑）。
$ys_s2_cleanup = [];

// ═══════════════ 1. REST 通道 ═══════════════

// 先註冊測試路由（只在這次請求存在）：GET 與 POST 都有。
$ys_s2_route_ns = 'ys-ecommerce-headless/v1';
$ys_s2_route    = '/ysmcpsec2-st';
$ys_s2_register = static function () use ( $ys_s2_route_ns, $ys_s2_route ): void {
	register_rest_route(
		$ys_s2_route_ns,
		$ys_s2_route,
		[
			[
				'methods'             => 'GET',
				'callback'            => static fn() => [ 'ok' => true ],
				'permission_callback' => '__return_true',
			],
			[
				'methods'             => 'POST',
				'callback'            => static fn() => [ 'ok' => true ],
				'permission_callback' => '__return_true',
			],
		]
	);
};
if ( did_action( 'rest_api_init' ) ) {
	$ys_s2_register();
} else {
	add_action( 'rest_api_init', $ys_s2_register );
}
rest_get_server();
YSRestRoutes::reset();

$ys_s2_try( '[1] 自家產品 namespace 的寫入一律封鎖（YS CART 核心／headless／ERP／POS、add-on、YS MENU、Hub、Shopline、大小寫不分）', static function () use ( $ys_s2_say ): bool {
	$paths = [
		'/ys-ecommerce/v1/admin/orders/1',
		'/ys-ecommerce-headless/v1/cart/items',
		'/ys-ecommerce-erp/v1/stock',
		'/ys-ecommerce-pos/v1/sale',
		'/ys-cart-wc-import/v1/run',
		'/ys-audiobooks/v1/tracks',
		'/ys-admin-menu/v1/menu',
		'/ys-hub/v1/sites',
		'/ys-shopline/v1/session',
		'/YS-Ecommerce/v1/admin/settings',
	];
	foreach ( $paths as $path ) {
		foreach ( [ 'POST', 'PUT', 'PATCH', 'DELETE' ] as $method ) {
			if ( '' === YSRestRoutes::blocked( $path, $method ) ) {
				$ys_s2_say( "沒封鎖：{$method} {$path}" );
				return false;
			}
		}
	}
	return true;
} );
$ys_s2_try( '[1] 自家產品 namespace 的 GET 不封鎖', static function () use ( $ys_s2_say ): bool {
	foreach ( [ '/ys-ecommerce/v1/products', '/ys-ecommerce-headless/v1/catalog', '/ys-admin-menu/v1/menu' ] as $path ) {
		$why = YSRestRoutes::blocked( $path, 'GET' );
		if ( '' !== $why ) {
			$ys_s2_say( "GET {$path} 被封鎖：{$why}" );
			return false;
		}
	}
	return true;
} );
$ys_s2_try( '[1] 別人的 namespace（/acme/v1、/wp/v2/posts）寫入不受產品規則影響', static function (): bool {
	return '' === YSRestRoutes::blocked( '/acme/v1/things', 'POST' ) && '' === YSRestRoutes::blocked( '/wp/v2/posts/12', 'POST' );
} );
$ys_s2_try( '[1] 寫入封鎖字：void、invoice、credit、subscri、shipment、refund、capture、charge、payout、commission、point', static function () use ( $ys_s2_say ): bool {
	foreach ( [ 'void', 'invoice', 'credit', 'subscri', 'shipment', 'refund', 'capture', 'charge', 'payout', 'commission', 'point' ] as $word ) {
		$path = '/acme/v1/x-' . $word . 'x';
		if ( '' === YSRestRoutes::blocked( $path, 'POST' ) || '' === YSRestRoutes::blocked( $path, 'DELETE' ) ) {
			$ys_s2_say( "沒封鎖寫入：{$path}" );
			return false;
		}
		if ( '' !== YSRestRoutes::blocked( $path, 'GET' ) ) {
			$ys_s2_say( "GET 不該被封鎖字擋：{$path}" );
			return false;
		}
	}
	return true;
} );
$ys_s2_try( '[1] /wp-block-editor/v1/url-details 連 GET 都封鎖（伺服器代抓任意網址）', static function (): bool {
	return '' !== YSRestRoutes::blocked( '/wp-block-editor/v1/url-details', 'GET' );
} );
$ys_s2_try( '[1] 敏感前綴改成真的 YS CART namespace（ys-ecommerce 四個），不再用不存在的 /ys-cart', static function (): bool {
	$keys = array_keys( YSRestRoutes::SENSITIVE_PREFIXES );
	foreach ( [ '/ys-ecommerce', '/ys-ecommerce-headless', '/ys-ecommerce-erp', '/ys-ecommerce-pos' ] as $need ) {
		if ( ! in_array( $need, $keys, true ) ) {
			return false;
		}
	}
	return ! in_array( '/ys-cart', $keys, true );
} );
$ys_s2_try( '[1] 授權：POST ys-ecommerce-headless/v1 測試路由不能授權（ys_mcp_route_blocked）', static function () use ( $ys_s2_code, $ys_s2_route_ns, $ys_s2_route, $ys_s2_say ): bool {
	$prefix = '/' . $ys_s2_route_ns . $ys_s2_route;
	$r      = YSRestRoutes::grantable( 'POST', $prefix );
	$root   = YSRestRoutes::grantable( 'POST', '/ys-ecommerce-headless' );
	$ys_s2_say( 'POST 路由＝' . ( true === $r ? 'true' : $ys_s2_code( $r ) ) . '；POST namespace 根＝' . ( true === $root ? 'true' : $ys_s2_code( $root ) ) );
	return 'ys_mcp_route_blocked' === $ys_s2_code( $r ) && 'ys_mcp_route_blocked' === $ys_s2_code( $root );
} );
$ys_s2_try( '[1] 授權：GET 同一個測試路由可以授權', static function () use ( $ys_s2_code, $ys_s2_route_ns, $ys_s2_route, $ys_s2_say ): bool {
	$r = YSRestRoutes::grantable( 'GET', '/' . $ys_s2_route_ns . $ys_s2_route );
	$ys_s2_say( 'GET＝' . ( true === $r ? 'true' : $ys_s2_code( $r ) . ' ' . $r->get_error_message() ) );
	return true === $r;
} );

// ═══════════════ 條件核准機制 ═══════════════

$ys_s2_try( '[核准] 工具定義的 approval_when 轉成 meta ys_approval_when', static function (): bool {
	$cb   = static fn( $in ): bool => true;
	$meta = YSPackRegistry::optional_meta( [ 'approval_when' => $cb, 'validate' => $cb, 'preview' => $cb ] );
	return isset( $meta['ys_approval_when'], $meta['ys_validate'], $meta['ys_preview'] ) && $cb === $meta['ys_approval_when'];
} );
$ys_s2_try( '[核准] conditional_approval：回呼 true＝要核准、false＝照授權、拋例外＝要核准（只會更嚴）', static function (): bool {
	$make = static fn( $cb ) => new \WP_Ability(
		'ys-mcp/ysmcpsec2-cond',
		[
			'label'               => 'ysmcpsec2 條件核准測試',
			'description'         => 'ysmcpsec2',
			'category'            => 'site',
			'execute_callback'    => '__return_true',
			'permission_callback' => '__return_true',
			'meta'                => [ 'ys_approval_when' => $cb ],
		]
	);
	$when  = $make( static fn( $in ): bool => ! empty( $in['x'] ) );
	$boom  = $make( static function ( $in ): bool {
		throw new \RuntimeException( 'ysmcpsec2' );
	} );
	$plain = new \WP_Ability(
		'ys-mcp/ysmcpsec2-plain',
		[
			'label'               => 'ysmcpsec2',
			'description'         => 'ysmcpsec2',
			'category'            => 'site',
			'execute_callback'    => '__return_true',
			'permission_callback' => '__return_true',
			'meta'                => [],
		]
	);
	return true === YSToolCaller::conditional_approval( $when, [ 'x' => 1 ] )
		&& false === YSToolCaller::conditional_approval( $when, [ 'x' => 0 ] )
		&& true === YSToolCaller::conditional_approval( $boom, [] )
		&& false === YSToolCaller::conditional_approval( $plain, [] );
} );

// ═══════════════ 2. 沒付款紀錄的訂單 ═══════════════

$ys_s2_order = static fn( array $over = [] ): object => (object) ( $over + [
	'id'              => 9001,
	'order_number'    => 'YSMCPSEC2-9001',
	'status'          => 'pending',
	'paid_at'         => null,
	'total'           => '1200.00',
	'tracking_number' => '',
] );

$ys_s2_try( '[2] 沒付款紀錄 → 處理中／待出貨／已出貨／已完成：沒帶 confirm_unpaid 就拒絕（開單前）', static function () use ( $ys_s2_order, $ys_s2_code, $ys_s2_say ): bool {
	foreach ( [ 'processing', 'awaiting_ship', 'shipped', 'completed' ] as $to ) {
		foreach ( [ 'pending', 'offline_payment', 'failed', 'timeout' ] as $from ) {
			$r = YSCartOrderTools::unpaid_guard( $ys_s2_order( [ 'status' => $from ] ), $to, [] );
			if ( 'ys_mcp_yscart_unpaid_confirm' !== $ys_s2_code( $r ) ) {
				$ys_s2_say( "{$from} → {$to} 沒擋" );
				return false;
			}
		}
	}
	return true;
} );
$ys_s2_try( '[2] confirm_unpaid 只認布林 true（字串 "true"、1 都不算）', static function () use ( $ys_s2_order, $ys_s2_code ): bool {
	$o = $ys_s2_order();
	return true === YSCartOrderTools::unpaid_guard( $o, 'processing', [ 'confirm_unpaid' => true ] )
		&& 'ys_mcp_yscart_unpaid_confirm' === $ys_s2_code( YSCartOrderTools::unpaid_guard( $o, 'processing', [ 'confirm_unpaid' => 'true' ] ) )
		&& 'ys_mcp_yscart_unpaid_confirm' === $ys_s2_code( YSCartOrderTools::unpaid_guard( $o, 'processing', [ 'confirm_unpaid' => 1 ] ) );
} );
$ys_s2_try( '[2] 有付款紀錄（paid_at 或已是付款後狀態）、或改成取消等非付款狀態：不擋', static function () use ( $ys_s2_order ): bool {
	return true === YSCartOrderTools::unpaid_guard( $ys_s2_order( [ 'paid_at' => '2026-11-01 10:00:00' ] ), 'processing', [] )
		&& true === YSCartOrderTools::unpaid_guard( $ys_s2_order( [ 'status' => 'processing' ] ), 'completed', [] )
		&& true === YSCartOrderTools::unpaid_guard( $ys_s2_order( [ 'status' => 'awaiting_ship' ] ), 'shipped', [] )
		&& true === YSCartOrderTools::unpaid_guard( $ys_s2_order(), 'cancelled', [] )
		&& true === YSCartOrderTools::unpaid_guard( $ys_s2_order(), 'offline_payment', [] );
} );
$ys_s2_try( '[2] 副作用清單照原始碼：付款世代（購物金回饋、優惠券、會員等級、推薦、數位內容權限、訂閱）＋分潤佣金＋自動開發票＋自動建物流單', static function () use ( $ys_s2_say ): bool {
	$all = YSCartOrderTools::unpaid_effects_for(
		'pending',
		'processing',
		[
			'affiliate'   => true,
			'content'     => true,
			'invoice'     => [ 'mode' => 'auto', 'auto_issue_trigger' => 'paid' ],
			'auto_label'  => true,
		]
	);
	$text = implode( '、', $all );
	$ys_s2_say( $text );
	foreach ( [ '購物金回饋', '優惠券', '會員等級', '推薦獎勵', '數位內容權限', '訂閱', '分潤佣金', '自動開立電子發票', '自動建立物流單' ] as $need ) {
		if ( false === strpos( $text, $need ) ) {
			$ys_s2_say( "少了：{$need}" );
			return false;
		}
	}
	// 沒裝分潤、發票不是自動、沒開自動出貨：不列。
	$min  = implode( '、', YSCartOrderTools::unpaid_effects_for( 'pending', 'processing', [ 'affiliate' => false, 'content' => false, 'invoice' => [], 'auto_label' => false ] ) );
	// 自動出貨只在改成處理中；發票觸發 paid 時改成待出貨也算付款。
	$ship = implode( '、', YSCartOrderTools::unpaid_effects_for( 'pending', 'awaiting_ship', [ 'affiliate' => false, 'content' => false, 'invoice' => [ 'mode' => 'auto', 'auto_issue_trigger' => 'paid' ], 'auto_label' => true ] ) );
	return false === strpos( $min, '分潤佣金' ) && false === strpos( $min, '自動開立電子發票' ) && false === strpos( $min, '自動建立物流單' )
		&& false === strpos( $ship, '自動建立物流單' ) && false !== strpos( $ship, '自動開立電子發票' );
} );
$ys_s2_try( '[2] 預覽的 danger 列：「這張訂單沒有付款紀錄；改成此狀態會觸發…」', static function () use ( $ys_s2_order, $ys_s2_say ): bool {
	$row = YSCartOrderTools::unpaid_row( $ys_s2_order(), 'processing' );
	$ys_s2_say( is_array( $row ) ? (string) $row['value'] : 'null' );
	return is_array( $row ) && 'danger' === ( $row['tone'] ?? '' ) && 0 === strpos( (string) $row['value'], '這張訂單沒有付款紀錄；改成此狀態會觸發' )
		&& null === YSCartOrderTools::unpaid_row( $ys_s2_order( [ 'paid_at' => '2026-11-01 10:00:00' ] ), 'processing' );
} );
$ys_s2_try( '[2] order-status-update 的輸入格式有 confirm_unpaid（boolean）', static function (): bool {
	$defs = ( new YSCartPack() )->abilities();
	return 'boolean' === ( $defs['order-status-update']['input_schema']['properties']['confirm_unpaid']['type'] ?? '' );
} );

// ═══════════════ 3. debug-log-tail 先遮蔽再搜尋 ═══════════════

$ys_s2_try( '[3] 搜尋只比對遮蔽後的內容：搜秘密值、搜完整 email 都找不到；搜欄位名找得到但值已遮蔽', static function () use ( $ys_s2_say ): bool {
	$lines = [
		'[25-Nov-2026] api_key=ysmcpsec2SECRETvalue123 used',
		'[25-Nov-2026] login ysmcpsec2.person@example.com failed',
		'[25-Nov-2026] normal line',
	];
	$secret = YSMaintenanceTools::filter_log_lines( $lines, 'ysmcpsec2SECRET', 100 );
	$email  = YSMaintenanceTools::filter_log_lines( $lines, 'ysmcpsec2.person@example.com', 100 );
	$name   = YSMaintenanceTools::filter_log_lines( $lines, 'api_key', 100 );
	$ys_s2_say( 'secret=' . count( $secret ) . ' email=' . count( $email ) . ' name=' . count( $name ) . ( [] !== $name ? '：' . $name[0] : '' ) );
	return [] === $secret && [] === $email && 1 === count( $name ) && false === strpos( $name[0], 'ysmcpsec2SECRET' );
} );

// ═══════════════ 4. module-table-query 推論 ═══════════════

$ys_s2_cols = [
	'id'     => [ 'type' => 'bigint(20) unsigned', 'kind' => '' ],
	'title'  => [ 'type' => 'varchar(191)', 'kind' => '' ],
	'body'   => [ 'type' => 'longtext', 'kind' => '' ],
	'notes'  => [ 'type' => 'text', 'kind' => '' ],
	'meta'   => [ 'type' => 'json', 'kind' => '' ],
	'blob_c' => [ 'type' => 'mediumblob', 'kind' => '' ],
];
$ys_s2_pii_cols = [
	'id'     => [ 'type' => 'bigint(20) unsigned', 'kind' => '' ],
	'email'  => [ 'type' => 'varchar(191)', 'kind' => 'pii' ],
	'note'   => [ 'type' => 'varchar(255)', 'kind' => '' ],
	'status' => [ 'type' => "enum('a','b')", 'kind' => '' ],
];
$ys_s2_try( '[4] 長文字／JSON／二進位欄位：LIKE、等於、範圍、IN 都拒絕；只准 is_null／not_null', static function () use ( $ys_s2_cols, $ys_s2_say ): bool {
	foreach ( [ 'body', 'notes', 'meta', 'blob_c' ] as $col ) {
		foreach ( [ [ 'op' => 'contains', 'value' => 'a' ], [ 'op' => 'starts_with', 'value' => 'a' ], [ 'op' => 'eq', 'value' => 'a' ], [ 'op' => 'gt', 'value' => 'a' ], [ 'op' => 'between', 'values' => [ 'a', 'b' ] ], [ 'op' => 'in', 'values' => [ 'a' ] ] ] as $cond ) {
			$r = YSModuleTableQuery::build( 'wp_ysmcpsec2_t', $ys_s2_cols, [ 'where' => [ [ 'column' => $col ] + $cond ] ], false );
			if ( ! is_wp_error( $r ) ) {
				$ys_s2_say( "沒擋：{$col} {$cond['op']}" );
				return false;
			}
		}
		foreach ( [ 'is_null', 'not_null' ] as $op ) {
			if ( is_wp_error( YSModuleTableQuery::build( 'wp_ysmcpsec2_t', $ys_s2_cols, [ 'where' => [ [ 'column' => $col, 'op' => $op ] ] ], false ) ) ) {
				$ys_s2_say( "不該擋：{$col} {$op}" );
				return false;
			}
		}
	}
	return true;
} );
$ys_s2_try( '[4] 長文字欄位不能排序；一般 varchar 照常可篩選、排序', static function () use ( $ys_s2_cols ): bool {
	return is_wp_error( YSModuleTableQuery::build( 'wp_ysmcpsec2_t', $ys_s2_cols, [ 'order_by' => [ [ 'column' => 'body' ] ] ], false ) )
		&& is_wp_error( YSModuleTableQuery::build( 'wp_ysmcpsec2_t', $ys_s2_cols, [ 'order_by' => [ 'meta' ] ], false ) )
		&& ! is_wp_error( YSModuleTableQuery::build( 'wp_ysmcpsec2_t', $ys_s2_cols, [ 'where' => [ [ 'column' => 'title', 'op' => 'contains', 'value' => 'x' ] ], 'order_by' => [ 'title' ] ], false ) );
} );
$ys_s2_try( '[4] 個資表的文字欄位：沒有 show_pii 不能篩選或排序；有 show_pii 可以；整數與 enum 欄位不受影響', static function () use ( $ys_s2_pii_cols ): bool {
	$t = 'wp_ysmcpsec2_p';
	return is_wp_error( YSModuleTableQuery::build( $t, $ys_s2_pii_cols, [ 'where' => [ [ 'column' => 'note', 'op' => 'eq', 'value' => 'x' ] ] ], false ) )
		&& is_wp_error( YSModuleTableQuery::build( $t, $ys_s2_pii_cols, [ 'order_by' => [ 'note' ] ], false ) )
		&& ! is_wp_error( YSModuleTableQuery::build( $t, $ys_s2_pii_cols, [ 'where' => [ [ 'column' => 'note', 'op' => 'eq', 'value' => 'x' ] ] ], true ) )
		&& ! is_wp_error( YSModuleTableQuery::build( $t, $ys_s2_pii_cols, [ 'where' => [ [ 'column' => 'id', 'op' => 'gt', 'value' => 1 ], [ 'column' => 'status', 'op' => 'eq', 'value' => 'a' ] ] ], false ) );
} );

// ═══════════════ 5. 商品上架 ═══════════════

$ys_s2_try( '[5] product-status-update：改 publish 一律核准（approval_when=true）、改 draft 照授權；有預覽', static function (): bool {
	$def = ( new YSCartPack() )->abilities()['product-status-update'] ?? [];
	$cb  = $def['approval_when'] ?? null;
	return is_callable( $cb ) && true === $cb( [ 'product_id' => 1, 'status' => 'publish' ] ) && false === $cb( [ 'product_id' => 1, 'status' => 'draft' ] )
		&& is_callable( $def['preview'] ?? null ) && is_callable( $def['validate'] ?? null );
} );
$ys_s2_try( '[5] 上架預覽列出價格、特價（多規格列出每個規格的價格）', static function () use ( $ys_s2_say ): bool {
	$p    = (object) [ 'id' => 77, 'title' => 'ysmcpsec2 商品', 'type' => 'simple', 'status' => 'draft', 'price' => '1990', 'sale_price' => '1', 'sale_price_from' => null, 'sale_price_to' => null ];
	$rows = YSCartProductTools::publish_preview_rows( $p, [] );
	$text = implode( ' | ', array_map( static fn( $r ) => $r['label'] . '：' . $r['value'], $rows ) );
	$var  = YSCartProductTools::publish_preview_rows( (object) ( [ 'type' => 'variable' ] + (array) $p ), [ (object) [ 'id' => 5, 'label' => '紅', 'price' => '300', 'sale_price' => '' ] ] );
	$vtxt = implode( ' | ', array_map( static fn( $r ) => $r['label'] . '：' . $r['value'], $var ) );
	$ys_s2_say( $text );
	$ys_s2_say( $vtxt );
	return false !== strpos( $text, '1990' ) && false !== strpos( $text, '特價' ) && false !== strpos( $vtxt, '300' );
} );
$ys_s2_try( '[5] product-create 仍只能草稿：fields 帶 status／publish_at／unpublish_at／save_draft 都拒絕', static function () use ( $ys_s2_code ): bool {
	$m = new \ReflectionMethod( YSCartProductTools::class, 'plan_common' );
	$m->setAccessible( true );
	foreach ( [ 'status', 'publish_at', 'unpublish_at', 'save_draft' ] as $field ) {
		$r = $m->invoke( null, [ 'title' => 'ysmcpsec2', 'fields' => [ $field => 'publish' ] ], false );
		if ( 'ys_mcp_yscart_field_not_allowed' !== $ys_s2_code( $r ) ) {
			return false;
		}
	}
	$schema = ( new YSCartPack() )->abilities()['product-create']['input_schema']['properties'] ?? [];
	return ! isset( $schema['status'] );
} );

// ═══════════════ 6. 帳單收件資料 ═══════════════

$ys_s2_try( '[6] 已付款或已出貨（paid_at、付款後狀態、有追蹤號）改帳單收件：一律核准；未付款照授權；找不到訂單＝核准（保守）', static function () use ( $ys_s2_order ): bool {
	return true === YSCartOrderTools::customer_update_needs_approval( $ys_s2_order( [ 'paid_at' => '2026-11-01 10:00:00' ] ) )
		&& true === YSCartOrderTools::customer_update_needs_approval( $ys_s2_order( [ 'status' => 'processing' ] ) )
		&& true === YSCartOrderTools::customer_update_needs_approval( $ys_s2_order( [ 'status' => 'shipped' ] ) )
		&& true === YSCartOrderTools::customer_update_needs_approval( $ys_s2_order( [ 'status' => 'completed' ] ) )
		&& true === YSCartOrderTools::customer_update_needs_approval( $ys_s2_order( [ 'tracking_number' => 'T123' ] ) )
		&& true === YSCartOrderTools::customer_update_needs_approval( null )
		&& false === YSCartOrderTools::customer_update_needs_approval( $ys_s2_order() );
} );
$ys_s2_try( '[6] order-customer-update 有 approval_when、validate、preview；預覽列出改前改後', static function () use ( $ys_s2_order, $ys_s2_say ): bool {
	$def  = ( new YSCartPack() )->abilities()['order-customer-update'] ?? [];
	$o    = $ys_s2_order( [ 'paid_at' => '2026-11-01 10:00:00', 'shipping_address' => '舊地址一段1號' ] );
	$rows = YSCartOrderTools::customer_preview_rows( $o, [ 'shipping_address' => '新地址二段2號' ] );
	$text = implode( ' | ', array_map( static fn( $r ) => $r['label'] . '：' . $r['value'], $rows ) );
	$ys_s2_say( $text );
	return is_callable( $def['approval_when'] ?? null ) && is_callable( $def['validate'] ?? null ) && is_callable( $def['preview'] ?? null )
		&& false !== strpos( $text, '舊地址一段1號' ) && false !== strpos( $text, '新地址二段2號' );
} );

// ═══════════════ 7. 金流物流設定白名單 ═══════════════

$ys_s2_try( '[7] 白名單內的欄位可寫（啟用付款方式、運費、免運門檻、各家「啟用某付款方式」開關）', static function () use ( $ys_s2_say ): bool {
	$ok = [
		[ 'payment_setup', 'gateway_enabled[]' ],
		[ 'shipping_enabled', 'shipping_enabled[]' ],
		[ 'shipping_enabled', 'shipping_base_fee[ys_cvs_711]' ],
		[ 'shipping_enabled', 'shipping_free_threshold[home]' ],
		[ 'shipping_cod', 'cod_methods[]' ],
		[ 'payuni', 'payuni_credit_enabled' ],
		[ 'payuni', 'payuni_atm_expire_days' ],
		[ 'shopline', 'shopline_linepay_enabled' ],
		[ 'ecpay', 'ys_ec_ecpay_credit_enabled' ],
		[ 'newebpay', 'ys_ec_newebpay_cvs_enabled' ],
		[ 'jkopay', 'ys_ec_jkopay_qr_valid_time' ],
		[ 'shipping_date', 'ys_cart_shipping_date_settings[min_days]' ],
		[ 'mt_policy', 'policy_enabled' ],
	];
	foreach ( $ok as [ $sec, $name ] ) {
		$e = YSCartSettingsTools::field_write_error( $sec, $name );
		if ( null !== $e ) {
			$ys_s2_say( "{$sec} {$name} 被擋：{$e}" );
			return false;
		}
	}
	return true;
} );
$ys_s2_try( '[7] 測試模式、環境、回呼網址、總開關、自動建物流單、沒列在白名單的欄位一律不可寫', static function () use ( $ys_s2_say ): bool {
	$deny = [
		[ 'payuni', 'payuni_test_mode' ],
		[ 'payuni', 'payuni_credit_mode' ],
		[ 'payuni', 'payuni_notify_url' ],
		[ 'payuni', 'payuni_something_new' ],
		[ 'shopline', 'shopline_test_mode' ],
		[ 'shopline', 'shopline_apple_verify_env' ],
		[ 'shopline', 'shopline_enabled' ],
		[ 'ecpay', 'ys_ec_ecpay_enabled' ],
		[ 'ecpay', 'ys_ec_ecpay_return_store_id' ],
		[ 'newebpay', 'ys_ec_newebpay_test_mode' ],
		[ 'jkopay', 'ys_ec_jkopay_payment_type' ],
		[ 'paynow', 'paynow_credit_enabled' ],
		[ 'hct', 'shipping_capability' ],
		[ 'shipping_enabled', 'shipping_auto_create_label' ],
		[ 'shipping_enabled', 'shipping_webhook_url' ],
		[ 'shipping_date', 'ys_cart_shipping_date_settings[description_html]' ],
		[ 'payment_setup', 'gateway_callback_domain' ],
		[ 'payment_setup', 'gateway_order' ],
		[ 'shipping_enabled', 'shipping_order' ],
	];
	foreach ( $deny as [ $sec, $name ] ) {
		if ( null === YSCartSettingsTools::field_write_error( $sec, $name ) ) {
			$ys_s2_say( "沒擋：{$sec} {$name}" );
			return false;
		}
	}
	return true;
} );

// ═══════════════ 8. 高權限能力 ═══════════════

$ys_s2_try( '[8] HIGH_CAPS 有 unfiltered_html、edit_theme_options、list_users、edit_plugins、edit_files；manage_network* 一律算高權限', static function (): bool {
	foreach ( [ 'unfiltered_html', 'edit_theme_options', 'list_users', 'edit_plugins', 'edit_files' ] as $cap ) {
		if ( ! in_array( $cap, YSUserTools::HIGH_CAPS, true ) ) {
			return false;
		}
	}
	return [ 'manage_network_ysmcpsec2' ] === YSUserTools::high_caps_in( [ 'read', 'manage_network_ysmcpsec2' ] )
		&& [] === YSUserTools::high_caps_in( [ 'read', 'edit_posts' ] );
} );
$ys_s2_admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
$ys_s2_admin  = (int) ( $ys_s2_admins[0] ?? 0 );
$ys_s2_role   = 'ysmcpsec2_role';
if ( $ys_s2_admin > 0 ) {
	wp_set_current_user( $ys_s2_admin );
	add_role( $ys_s2_role, 'ysmcpsec2 測試角色', [ 'read' => true, 'list_users' => true ] );
	$ys_s2_cleanup[] = static function () use ( $ys_s2_role ): void {
		if ( get_role( $ys_s2_role ) ) {
			remove_role( $ys_s2_role );
		}
	};
	$ys_s2_try( '[8] 有 list_users 的角色不能經 YS MCP 指派（ys_mcp_role_too_high）', static function () use ( $ys_s2_role, $ys_s2_code ): bool {
		return 'ys_mcp_role_too_high' === $ys_s2_code( YSUserTools::can_assign_role( $ys_s2_role ) );
	} );
} else {
	$ys_s2_check( '[8] 找不到管理員帳號，無法跑角色實測', false );
}

// ═══════════════ 9. users-list 搜尋不比對 email ═══════════════

$ys_s2_try( '[9] search_columns：沒帶 show_pii 不含 user_email', static function (): bool {
	$cols = YSUserTools::search_columns( false );
	return ! in_array( 'user_email', $cols, true ) && in_array( 'user_login', $cols, true );
} );
if ( $ys_s2_admin > 0 ) {
	$ys_s2_uid = wp_insert_user(
		[
			'user_login'   => 'ysmcpsec2_user1',
			'user_pass'    => wp_generate_password( 32 ),
			'user_email'   => 'qxhiddenmail7ysmcpsec2@example.invalid',
			'display_name' => 'ysmcpsec2 user',
			'role'         => 'subscriber',
		]
	);
	if ( ! is_wp_error( $ys_s2_uid ) ) {
		$ys_s2_cleanup[] = static function () use ( $ys_s2_uid ): void {
			$u = get_userdata( (int) $ys_s2_uid );
			if ( $u && 'ysmcpsec2_user1' === $u->user_login ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( (int) $ys_s2_uid );
			}
		};
		$ys_s2_try( '[9] 實測：用 email 片段搜尋找不到人；用帳號搜尋找得到', static function () use ( $ys_s2_say ): bool {
			$by_mail  = YSUserTools::list_users( [ 'search' => 'qxhiddenmail7' ] );
			$by_login = YSUserTools::list_users( [ 'search' => 'ysmcpsec2_user1' ] );
			$ys_s2_say( 'email 搜尋 total=' . $by_mail['total'] . '；帳號搜尋 total=' . $by_login['total'] );
			return 0 === (int) $by_mail['total'] && 1 === (int) $by_login['total'];
		} );
	} else {
		$ys_s2_check( '[9] 建測試使用者失敗：' . $ys_s2_uid->get_error_message(), false );
	}
}

// ═══════════════ 10. 主機尾端有點 ═══════════════

$ys_s2_try( '[10] https://example.com./a.png、https://.example.com/a.png 都拒絕（ys_mcp_bad_url）', static function () use ( $ys_s2_code, $ys_s2_say ): bool {
	$a = YSMediaUploader::validate_url( 'https://example.com./a.png' );
	$b = YSMediaUploader::validate_url( 'https://.example.com/a.png' );
	$ys_s2_say( 'trailing=' . ( is_wp_error( $a ) ? $ys_s2_code( $a ) : 'allowed' ) . ' leading=' . ( is_wp_error( $b ) ? $ys_s2_code( $b ) : 'allowed' ) );
	return 'ys_mcp_bad_url' === $ys_s2_code( $a ) && 'ys_mcp_bad_url' === $ys_s2_code( $b );
} );

// ═══════════════ 11. 模組偵測 ═══════════════

$ys_s2_try( '[11] 作者：只認設定清單（預設 YANGSHEEP DESIGN）完全相同，或作者網址是自家網域；不再模糊比對 yangsheep', static function (): bool {
	$own = YSModuleDetector::OWN_HOSTS;
	return true === YSModuleDetector::author_matches( 'YANGSHEEP DESIGN', '', [], $own )
		&& true === YSModuleDetector::author_matches( 'yangsheep design', '', [], $own )
		&& true === YSModuleDetector::author_matches( 'Someone', 'https://www.yangsheep.com.tw/', [], $own )
		&& true === YSModuleDetector::author_matches( 'Acme Studio', '', [ 'Acme Studio' ], $own )
		&& false === YSModuleDetector::author_matches( 'Not YangSheep Fan Club', '', [], $own )
		&& false === YSModuleDetector::author_matches( 'Evil', 'https://evil.example/yangsheep', [], $own )
		&& false === YSModuleDetector::author_matches( 'Acme Studio X', '', [ 'Acme Studio' ], $own );
} );
$ys_s2_try( '[11] 類別前綴：要對得上代稱或 Text Domain（內含的第三方函式庫類別前綴不收）', static function () use ( $ys_s2_say ): bool {
	$src    = "<?php\nclass Stripe_Client {}\nclass Stripe_Charge {}\nclass Acme_Main {}\nclass Acme_Admin {}\nclass AcmeForms_Util {}\nclass AcmeForms_Db {}\n";
	$tokens = YSModuleSource::tokens( [ 'slug' => 'acme-forms', 'text_domain' => 'acme-forms', 'name' => 'Acme Forms' ], $src );
	$ys_s2_say( implode( ',', $tokens ) );
	return ! in_array( 'stripe', $tokens, true ) && in_array( 'acme', $tokens, true ) && in_array( 'acmeforms', $tokens, true );
} );

// ═══════════════ 12. 文件、路徑、cron ═══════════════

$ys_s2_dir = trailingslashit( get_temp_dir() ) . 'ysmcpsec2-docs-' . wp_generate_password( 8, false );
$ys_s2_ok  = wp_mkdir_p( $ys_s2_dir . '/docs' );
if ( $ys_s2_ok ) {
	$ys_s2_files = [
		'README.md'          => "# ysmcpsec2\n\nAPI_KEY=sk_" . "live_ysmcpsec2abcdef1234567890\nAuthorization: Bearer ysmcpsec2tokenvalue12345\n\n-----BEGIN " . "PRIVATE KEY-----\nMIIEvysmcpsec2QIBADANBgkqhkiG9w0BAQEFAASC\n-----END " . "PRIVATE KEY-----\n\npassword: ysmcpsec2pw!\n一般說明文字。\n",
		'secrets.md'         => "x\n",
		'credentials.txt'    => "x\n",
		'docs/api-keys.md'   => "x\n",
		'docs/passwords.txt' => "x\n",
		'docs/token.txt'     => "x\n",
		'docs/usage.md'      => "usage\n",
	];
	foreach ( $ys_s2_files as $rel => $body ) {
		file_put_contents( $ys_s2_dir . '/' . $rel, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}
	$ys_s2_cleanup[] = static function () use ( $ys_s2_dir, $ys_s2_files ): void {
		if ( false === strpos( $ys_s2_dir, 'ysmcpsec2-docs-' ) ) {
			return;
		}
		foreach ( array_keys( $ys_s2_files ) as $rel ) {
			if ( is_file( $ys_s2_dir . '/' . $rel ) ) {
				unlink( $ys_s2_dir . '/' . $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		if ( is_dir( $ys_s2_dir . '/docs' ) ) {
			rmdir( $ys_s2_dir . '/docs' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		if ( is_dir( $ys_s2_dir ) ) {
			rmdir( $ys_s2_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	};
	$ys_s2_try( '[12] .md／.txt 檔名像秘密（secrets、credentials、api-keys、passwords、token）不讀；一般文件照讀', static function () use ( $ys_s2_dir, $ys_s2_code, $ys_s2_say ): bool {
		foreach ( [ 'secrets.md', 'credentials.txt', 'docs/api-keys.md', 'docs/passwords.txt', 'docs/token.txt' ] as $rel ) {
			$r = YSComponentRegistry::safe_doc_path( $ys_s2_dir, $rel );
			if ( 'ys_mcp_comp_sensitive' !== $ys_s2_code( $r ) ) {
				$ys_s2_say( "沒擋：{$rel}" );
				return false;
			}
		}
		return is_string( YSComponentRegistry::safe_doc_path( $ys_s2_dir, 'README.md' ) ) && is_string( YSComponentRegistry::safe_doc_path( $ys_s2_dir, 'docs/usage.md' ) );
	} );
	$ys_s2_try( '[12] 文件內容遮蔽秘密（API 金鑰、Bearer、私鑰區塊、password:）', static function () use ( $ys_s2_dir, $ys_s2_say ): bool {
		$text = YSComponentRegistry::read_doc( $ys_s2_dir . '/README.md' );
		foreach ( [ 'sk_' . 'live_ysmcpsec2', 'ysmcpsec2tokenvalue', 'MIIEvysmcpsec2', 'ysmcpsec2pw' ] as $leak ) {
			if ( false !== strpos( $text, $leak ) ) {
				$ys_s2_say( "還看得到：{$leak}" );
				return false;
			}
		}
		return false !== strpos( $text, '一般說明文字' );
	} );
} else {
	$ys_s2_check( '[12] 建暫存資料夾失敗', false );
}
$ys_s2_try( '[12] YSSecretMasker::mask_text 遮蔽常見秘密樣式', static function (): bool {
	$t = YSSecretMasker::mask_text( "client_secret=ysmcpsec2abcdefgh\nBearer ysmcpsec2bearertoken99" );
	return false === strpos( $t, 'ysmcpsec2abcdefgh' ) && false === strpos( $t, 'ysmcpsec2bearertoken99' );
} );
$ys_s2_try( '[12] debug.log 路徑：WP_CONTENT_DIR → {WP_CONTENT_DIR}、ABSPATH → {ABSPATH}、其他絕對路徑只留檔名；網址不動', static function () use ( $ys_s2_say ): bool {
	$content = rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' );
	$abs     = rtrim( str_replace( '\\', '/', ABSPATH ), '/' );
	$a       = YSMaintenanceTools::mask_log_line( 'PHP Warning in ' . $content . '/plugins/foo/bar.php on line 3' );
	$b       = YSMaintenanceTools::mask_log_line( 'PHP Warning in ' . $abs . '/wp-includes/x.php on line 3' );
	$c       = YSMaintenanceTools::mask_log_line( 'include(/customer-ysmcpsec2/site/app/secret-dir/thing.php): failed' );
	$d       = YSMaintenanceTools::mask_log_line( 'json {"file":"\\/nas\\/ysmcpsec2host\\/x.php"}' );
	$e       = YSMaintenanceTools::mask_log_line( 'fetch https://example.com/a/b/c.png failed' );
	$ys_s2_say( $a );
	$ys_s2_say( $b );
	$ys_s2_say( $c );
	$ys_s2_say( $d );
	$ys_s2_say( $e );
	return false !== strpos( $a, '{WP_CONTENT_DIR}/plugins/foo/bar.php' )
		&& false !== strpos( $b, '{ABSPATH}/wp-includes/x.php' )
		&& false === strpos( $c, 'customer-ysmcpsec2' ) && false === strpos( $c, 'secret-dir' ) && false !== strpos( $c, 'thing.php' )
		&& false === strpos( $d, 'ysmcpsec2host' )
		&& false !== strpos( $e, 'https://example.com/a/b/c.png' );
} );
$ys_s2_try( '[12] cron-event-run 擋 WordPress 自動更新、YS CART 扣款續訂、add-on 佣金與權限排程；一般排程照常', static function () use ( $ys_s2_say ): bool {
	foreach ( [ 'wp_maybe_auto_update', 'wp_version_check', 'wp_update_plugins', 'wp_update_themes', 'ys_ec_cron_hourly', 'ys_ec_process_subscription_renewal', 'ys_ec_cron_payment_settlement', 'ys_ec_cron_payment_notice_drain', 'ys_aff_daily_cron', 'ys_aff_retry_cancel_clawback', 'ys_ca_expire_grants', 'ys_quickbuy_delayed_push' ] as $hook ) {
		if ( ! YSMaintenanceTools::cron_blocked( $hook ) ) {
			$ys_s2_say( "沒擋：{$hook}" );
			return false;
		}
	}
	foreach ( [ 'wp_scheduled_delete', 'delete_expired_transients', 'wp_privacy_delete_old_export_files' ] as $hook ) {
		if ( YSMaintenanceTools::cron_blocked( $hook ) ) {
			$ys_s2_say( "不該擋：{$hook}" );
			return false;
		}
	}
	return true;
} );

// ═══════════════ 清理 ═══════════════

foreach ( array_reverse( $ys_s2_cleanup ) as $ys_s2_fn ) {
	try {
		$ys_s2_fn();
	} catch ( \Throwable $e ) {
		echo 'WARN  清理失敗：' . $e->getMessage() . "\n";
	}
}
$ys_s2_check( '[清理] 測試使用者與角色已刪', false === get_user_by( 'login', 'ysmcpsec2_user1' ) && null === get_role( $ys_s2_role ) );

echo "\n合計：PASS {$ys_s2_pass}，FAIL {$ys_s2_fail}\n";
if ( $ys_s2_fail > 0 ) {
	exit( 1 );
}
