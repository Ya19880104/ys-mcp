<?php
/**
 * YS MCP 1.4.0 自我測試：YS CART 商品批次上架（yscart-products-import／-preview）與商品頁籤整合。
 *
 * 用法（只在 DEV 跑，主機名稱要 dev- 開頭；要 YS CART 3.0.2 以上、有商品頁籤）：
 *   wp eval-file wp-content/plugins/ys-mcp/tests/selftest-140y.php
 * 測具自己建一個 ysmcp03- 開頭的管理員與一個低權限帳號，跑完刪掉；不用帶 --user。
 *
 * 涵蓋（編號＝測項分組）：
 * 0 環境：DEV、YS CART 頁籤、幣別位數；建測試帳號、代理與授權；建一個關閉的 ysmcp03- 全域頁籤（結尾刪掉，讀回全域頁籤表和原值相同）。
 * 1 註冊：兩支工具（風險、權限、核准條件、依輸入升級、驗證、預覽、輸入結構上限）。
 * 2 頁籤新舊欄位（對站上 YS CART）：新增頁與編輯頁的 ys_ec_tabs_present／baseline、頁籤編輯器暫存欄位（ys_ec_tab_editor_scratch，
 *   存檔端不讀，MCP 不送新值）；新增頁的 baseline＝MCP 算的空狀態 baseline；全站頁籤表單的暫存欄位不算進頁籤列。
 * 3 預覽工具：建立列（一般、多規格、上架）判成 create、要核准；錯誤列逐列回報不中斷。
 * 4 批次建立（自動）：一般與多規格商品（價格、特價、庫存、分類、規格、頁籤：自訂、全域隱藏與覆寫、描述開關）；讀回；
 *   頁籤 baseline 與後台表單一致。
 * 5 上架要核准：建立並上架開核准單 → 核准 → 帶單號重送 → 上架；已上架商品的更新也要核准（改回草稿）。
 * 6 SKU upsert：match_by sku＋on_existing update（欄位、頁籤、庫存 set）、on_existing skip（不動）、match_by id。
 * 7 依輸入升級：既有商品改價格、改規格 → 破壞性、只限網站管理員核准；核准後執行、讀回。
 * 8 部分失敗：一列圖片下載失敗不影響其他列；同一列上架那一步失敗 → 標 partial、列出已寫的步驟。
 * 9 驗證拒絕：每條拒絕（hash、baseline、白名單、建立／更新專用欄位、SKU 重複、找不到、HTML、金額位數、頁籤內容數、規格、庫存）；
 *   有不合格的列整批不執行、要核准時不開單；輸入結構（超過 20 列、不認得的欄位）。
 * 10 權限：沒有 manage_options 的帳號、YS CART 逐商品判斷拒絕。
 * 11 清除：商品、全域頁籤、代理、核准單、帳號、本輪日誌；讀回沒有 ysmcp03- 殘留。
 * 18 YS CART 停在半路（沒有 updated=1，1.4.0 複審 D2 L5-7、L5-2、A-3）：http_response 把後台表單送出的回應換成 YS CART 的
 *   停止提示（「商品已儲存，但…還不確定」「提交結果待確認」、子項目沒存好的導回），實際寫入照常發生；存完把描述裡的
 *   YSMCP03MARK 改成 jet_engine 短代碼（測試欄位 ysmcp03_test，沒有秘密值）；query 過濾器模擬還原前被同時改過。
 *   product-update／product-create／規格／單件頁籤／批次上架都當成可能已寫入：先讀回再檢查，再回 ys_mcp_yscart_uncertain，不回拒絕；
 *   批次上架那一列標 uncertain、整批錯誤開頭寫有幾列可能已寫入；沒有換回的說明帶欄位名。
 *   product-create 送出後連線中斷（回應換成連線錯誤）找回這次建立的商品；送出前就斷線回原錯誤。
 *   全站頁籤送出後讀不回表單：再讀得到、跟資料表一致就用寫入前的快照寫回；再讀也讀不到就不寫、回結果不確定。
 *
 * 對外 HTTP 一律擋（pre_http_request），只放行打本站（YS CART 後台表單）。自建資料一律 ysmcp03- 前綴。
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
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartAdmin;
use YangSheep\MCP\Tools\YSCart\YSCartAdminSession;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartFormOps;
use YangSheep\MCP\Tools\YSCart\YSCartImportRunner;
use YangSheep\MCP\Tools\YSCart\YSCartImportTools;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;
use YangSheep\MCP\Tools\YSCart\YSCartTabTools;

require_once ABSPATH . 'wp-admin/includes/user.php';

$t_pass = 0;
$t_fail = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . mb_substr( $why, 0, 600 ) ) . PHP_EOL;
};
$t_skipf = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo 'SKIP ' . $label . ' — ' . $why . PHP_EOL;
};
$t_say = static function ( string $text ): void {
	echo '     ' . mb_substr( $text, 0, 900 ) . PHP_EOL;
};
$t_try = static function ( string $label, callable $fn ) use ( $t_ok ): void {
	try {
		$r = $fn();
		$t_ok( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$t_ok( $label, false, '例外 ' . get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
};
$t_msg = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

global $wpdb;
$t_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
if ( 0 !== strpos( $t_host, 'dev-' ) ) {
	echo "FAIL 這支只在 DEV 跑（主機名稱要 dev- 開頭）\n";
	exit( 1 );
}
if ( ! YSCartEnv::available() || ! YSCartTabTools::available() ) {
	echo "FAIL 要先啟用 YS CART 3.0.2 以上（有商品頁籤）\n";
	exit( 1 );
}

$t_p      = $wpdb->prefix;
$t_tag    = 'ysmcp03-140y-' . strtolower( wp_generate_password( 5, false, false ) );
$t_users  = [];
$t_agent  = 0;
$t_gid    = 0;
$t_gmd5   = static fn(): string => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT * FROM {$t_p}ys_ec_global_tabs ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore
$t_g0     = $t_gmd5();
$t_logmax = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$t_p}ys_ec_logs" ); // phpcs:ignore
$t_dec    = YSCartEnv::money_decimals();
$t_has    = static fn( string $n ): bool => function_exists( 'wp_has_ability' ) && wp_has_ability( $n );
echo "標記：{$t_tag}；YS CART " . ( defined( 'YS_ECOMMERCE_VERSION' ) ? YS_ECOMMERCE_VERSION : '?' ) . "；金額位數 {$t_dec}\n";

// 對外 HTTP 一律擋：本站放行（YS CART 後台表單走本站）。
$t_http = static function ( $pre, $args, $url ) {
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	$mine = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	return '' !== $host && $host === $mine ? $pre : new \WP_Error( 'ysmcp03_blocked', '測具擋掉對外 HTTP：' . $host );
};
add_filter( 'pre_http_request', $t_http, 10, 3 );
add_filter( 'send_password_change_email', '__return_false' );
add_filter( 'send_email_change_email', '__return_false' );

// 經 YSToolCaller 呼叫（代理身分）。
$t_call = static function ( string $tool, array $args ): array {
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
$t_ticket = static fn( array $r ): int => 1 === preg_match( '/核准單 #(\d+)/u', $r['text'], $m ) ? (int) $m[1] : 0;
$t_appr_n = static fn( int $agent ): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $agent ) ); // phpcs:ignore
// 開單 → 讀預覽 → 核准（網站管理員）→ 帶單號重送。
$t_exec = static function ( string $tool, array $args, ?callable $before_run = null ) use ( $t_call, $t_ticket, &$t_users ): array {
	$open = $t_call( $tool, $args );
	$tk   = $t_ticket( $open );
	$row  = $tk > 0 ? YSApprovalRepository::find( $tk ) : null;
	$out  = [
		'open'     => $open,
		'ticket'   => $tk,
		'row'      => $row,
		'preview'  => is_array( $row ) ? YSApprovalPreview::decode( (string) $row['human_preview'] ) : null,
		'approved' => false,
		'result'   => null,
		'status'   => '',
	];
	if ( $tk <= 0 ) {
		return $out;
	}
	$out['approved'] = YSApprovalRepository::approve( $tk, (int) $t_users['adm'], 1 );
	if ( null !== $before_run ) {
		$before_run();
	}
	$out['result'] = $t_call( $tool, $args + [ YSToolCatalog::APPROVAL_ARG => $tk ] );
	$after         = YSApprovalRepository::find( $tk );
	$out['status'] = is_array( $after ) ? (string) $after['status'] : '';
	return $out;
};
$t_prev_text = static function ( ?array $preview ): string {
	$parts = [];
	foreach ( (array) ( $preview['rows'] ?? [] ) as $row ) {
		$parts[] = (string) $row['label'] . '＝' . (string) $row['value'];
	}
	return implode( "\n", $parts );
};
$t_prod     = static fn( int $id ): ?object => YSCartProductTools::fresh_product( $id );
$t_variants = static fn( int $id ): array => (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, price, sale_price, stock_qty, attributes FROM {$t_p}ys_ec_product_variants WHERE product_id = %d AND is_active = 1 ORDER BY id", $id ) ); // phpcs:ignore
$t_by_sku   = static fn( string $sku ): array => array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t_p}ys_ec_products WHERE sku = %s AND status <> 'trash'", $sku ) ) ); // phpcs:ignore
$t_form     = static function ( string $path, array $match ) {
	return YSCartAdminSession::with(
		static function ( YSCartAdminSession $s ) use ( $path, $match ) {
			return YSCartAdmin::load_form( $s, $path, $match );
		}
	);
};
// YSCartEnv::money() 一律回兩位小數的字串（DECIMAL 原樣），新台幣也是 100.00。
$t_money = static fn( $v ): ?string => YSCartEnv::money( $v );
$t_row   = static function ( array $r, int $index ): array {
	foreach ( (array) ( $r['data']['results'] ?? $r['data']['rows'] ?? [] ) as $row ) {
		if ( $index === (int) ( $row['index'] ?? 0 ) ) {
			return $row;
		}
	}
	return [];
};

$t_s1 = $t_tag . '-s1';
$t_s2 = $t_tag . '-s2';
$t_s3 = $t_tag . '-s3';
$t_ids = [];
// [18] 的模擬狀態（清除時一定關掉）。
$t_sim  = [ 'on' => false, 'inject' => false, 'mode' => '', 'text' => '', 'id' => 0, 'hits' => 0, 'rewrote' => 0, 'posted' => false, 'breaks' => 0 ];
$t_race = [ 'mode' => '', 'busy' => false, 'did' => false, 'value' => '', 'id' => 0 ];

try {
	/* ═══════ 0. 測試帳號、代理、授權、暫時的全域頁籤 ═══════ */
	foreach ( [ 'adm' => 'administrator', 'ed' => 'editor' ] as $k => $role ) {
		$u = wp_insert_user(
			[
				'user_login' => $t_tag . '-' . $k,
				'user_email' => $t_tag . '-' . $k . '@example.invalid',
				'user_pass'  => wp_generate_password( 24, false ),
				'role'       => $role,
			]
		);
		if ( is_wp_error( $u ) ) {
			throw new \RuntimeException( '建立測試帳號失敗：' . $u->get_error_message() );
		}
		$t_users[ $k ] = (int) $u;
	}
	wp_set_current_user( $t_users['adm'] );
	$router = '\YangSheep\Ecommerce\Permission\YSMenuRouter';
	if ( ! class_exists( $router ) || true !== $router::current_user_can_access_admin_slug( 'ys-ec-products' ) ) {
		throw new \RuntimeException( '新建的管理員看不到 YS CART 商品頁，停在這裡。' );
	}
	$a = YSAgentRepository::create( [ 'name' => $t_tag, 'user_id' => $t_users['adm'] ], $t_users['adm'] );
	if ( ! is_array( $a ) ) {
		throw new \RuntimeException( '建立代理失敗' );
	}
	$t_agent = (int) $a[0];
	foreach ( [ 'products-import' => 'auto', 'products-import-preview' => 'auto', 'product-tabs-get' => 'auto', 'product-get' => 'auto', 'product-content-update' => 'auto', 'product-update' => 'auto', 'product-tabs-update' => 'auto', 'product-create' => 'auto' ] as $tool => $mode ) {
		YSGrantRepository::set( $t_agent, 'ys-mcp/yscart-' . $tool, $mode, YSGrantRepository::SET_BY_ADMIN );
	}
	YSRequestContext::set( (array) YSAgentRepository::find( $t_agent ), '127.0.0.1' );

	/* ═══════ 1. 註冊 ═══════ */
	$t_reg = class_exists( YSCartImportTools::class ) && $t_has( 'ys-mcp/yscart-products-import' ) && $t_has( 'ys-mcp/yscart-products-import-preview' );
	$t_ok( '[1] yscart-products-import 與 yscart-products-import-preview 有註冊', $t_reg );
	if ( ! $t_reg ) {
		throw new \RuntimeException( '工具沒有註冊，後面的測項不跑。' );
	}
	$t_try(
		'[1] 風險、權限、核准設定：preview 唯讀；import 寫入、不是永遠要核准、有條件核准、依輸入升級、驗證、預覽',
		static function () {
			$p = wp_get_ability( 'ys-mcp/yscart-products-import-preview' );
			$w = wp_get_ability( 'ys-mcp/yscart-products-import' );
			$ok = YSAbilityPolicy::RISK_READ === $p->get_meta_item( 'ys_risk' )
				&& YSAbilityPolicy::RISK_WRITE === $w->get_meta_item( 'ys_risk' )
				&& 'manage_options' === $w->get_meta_item( 'ys_capability' )
				&& false === (bool) $w->get_meta_item( 'ys_always_approval' )
				&& is_callable( $w->get_meta_item( 'ys_approval_when' ) )
				&& is_callable( $w->get_meta_item( 'ys_risk_when' ) )
				&& is_callable( $w->get_meta_item( 'ys_validate' ) )
				&& is_callable( $w->get_meta_item( 'ys_preview' ) )
				&& null !== YSAbilityPolicy::risk_when( $w )
				&& 'yscart' === $w->get_meta_item( 'ys_pack' );
			$ann = (array) $w->get_meta_item( 'annotations' );
			return $ok && false === $ann['readonly'] && false === $ann['destructive'] ? true : 'meta 不對';
		}
	);
	$t_try(
		'[1] 輸入結構：rows 1～20 列、列不收不認得的欄位、match_by（id｜sku）與 on_existing（update｜skip）是列舉',
		static function () {
			$s    = wp_get_ability( 'ys-mcp/yscart-products-import' )->get_input_schema();
			$rows = $s['properties']['rows'] ?? [];
			return 20 === ( $rows['maxItems'] ?? 0 ) && 1 === ( $rows['minItems'] ?? 0 ) && false === ( $rows['items']['additionalProperties'] ?? null )
				&& [ 'sku', 'id' ] === ( $s['properties']['match_by']['enum'] ?? [] ) && [ 'skip', 'update' ] === ( $s['properties']['on_existing']['enum'] ?? [] )
				&& false === ( $s['additionalProperties'] ?? null ) && [ 'draft', 'publish' ] === ( $rows['items']['properties']['status']['enum'] ?? [] )
				&& false === ( $rows['items']['properties']['tabs']['additionalProperties'] ?? null ) ? true : wp_json_encode( $s['properties']['match_by'] ?? null );
		}
	);

	// 暫時的全域頁籤（關閉，前台看不到）：頁籤覆寫與隱藏要有一個全域頁籤 id。
	$g0  = YSCartTabTools::global_get( [] );
	$gk0 = array_map( static fn( $t ) => [ 'key' => (string) $t['key'] ], (array) ( $g0['tabs'] ?? [] ) );
	$gr  = YSCartTabTools::global_update(
		[
			'tabs'          => array_merge( $gk0, [ [ 'key' => 'new', 'title' => $t_tag . ' 全域', 'content' => '<p>' . $t_tag . ' 全域內容</p>', 'apply_to' => 'all', 'active' => false ] ] ),
			'expected_hash' => (string) ( $g0['hash'] ?? '' ),
		]
	);
	$t_gid = is_array( $gr ) ? (int) ( $gr['new_ids'][0] ?? 0 ) : 0;
	$t_ok( '[0] 建一個關閉的測試全域頁籤（結尾刪掉）', $t_gid > 0, $t_msg( $gr ) );

	/* ═══════ 2. 頁籤新舊欄位（對站上 YS CART） ═══════ */
	$t_try(
		'[2] 新增商品頁有頁籤區塊（ys_ec_tabs_present、ys_ec_tabs_description_active、baseline）；baseline＝MCP 算的空狀態 baseline；頁籤編輯器暫存欄位有就不算頁籤、沒有也可以',
		static function () use ( $t_form, $t_say ) {
			$page = $t_form( 'admin.php?page=ys-ec-products&action=new', YSCartProductTools::MATCH );
			if ( is_wp_error( $page ) ) {
				return $page->get_error_message();
			}
			$f   = $page['form'];
			$ctx = YSCartTabTools::new_product_context();
			if ( is_wp_error( $ctx ) ) {
				return $ctx->get_error_message();
			}
			// 暫存欄位（ys_ec_tab_editor_scratch）是頁籤編輯器的工作欄，存檔端不讀；YS CART 拿掉它也不影響 MCP，有就照舊檢查。
			$scratch = $f->has( 'ys_ec_tab_editor_scratch' );
			$t_say( '資訊：這版 YS CART 的新增商品頁' . ( $scratch ? '有' : '沒有' ) . '頁籤編輯器暫存欄位 ys_ec_tab_editor_scratch' );
			$missing = array_values( array_filter( [ 'ys_ec_tabs_present', 'ys_ec_tabs_description_active', 'ys_ec_tabs_baseline' ], static fn( $n ) => ! $f->has( $n ) ) );
			$pairs   = $scratch ? array_column( YSCartTabTools::product_pairs( [ 'custom' => [], 'globals' => [], 'desc' => 1 ] ), 0 ) : [];
			return [] === $missing && hash_equals( (string) $ctx['state']['baseline'], (string) $f->value( 'ys_ec_tabs_baseline' ) )
				&& [] === array_filter( $pairs, static fn( $n ) => false !== strpos( (string) $n, 'scratch' ) )
				? true : '缺欄位 ' . implode( '、', $missing ) . '；表單 baseline ' . (string) $f->value( 'ys_ec_tabs_baseline' ) . '；MCP ' . (string) $ctx['state']['baseline'];
		}
	);
	$t_try(
		'[2] 全站頁籤表單：暫存欄位（ys_ec_gt_editor_scratch）不算進頁籤列、表單檢查通過；單件頁籤送出的欄位不含暫存欄位',
		static function () use ( $t_form, $t_gid ) {
			$page = $t_form( YSCartTabTools::GLOBAL_PATH, YSCartTabTools::GLOBAL_MATCH );
			if ( is_wp_error( $page ) ) {
				return $page->get_error_message();
			}
			$f     = $page['form'];
			$rows  = YSCartTabTools::form_global_rows( $f );
			$names = array_column( YSCartTabTools::product_pairs( [ 'custom' => [ [ 'title' => 'a', 'content' => '<p>b</p>', 'active' => 1 ] ], 'globals' => [ $t_gid => [ 'mode' => 'hide', 'active' => 0 ] ], 'desc' => 1 ] ), 0 );
			$hit   = array_filter( $names, static fn( $n ) => false !== strpos( (string) $n, 'scratch' ) || false !== strpos( (string) $n, 'ys_ec_tab_editor' ) );
			return $f->has( 'ys_ec_gt_editor_scratch' ) && null === YSCartTabTools::global_form_problem( $f ) && [] !== $rows
				&& [] === array_filter( $rows, static fn( $r ) => false !== strpos( (string) $r['key'], 'scratch' ) ) && [] === $hit ? true : '暫存欄位處理不對';
		}
	);

	/* ═══════ 3. 預覽工具 ═══════ */
	$t_cat  = (int) $wpdb->get_var( 'SELECT category_id FROM ' . \YangSheep\Ecommerce\Models\YSProduct::pivot_table() . ' ORDER BY category_id LIMIT 1' ); // phpcs:ignore
	$t_link = '<p>棉 100%，<a href="https://example.invalid/spec">規格表</a></p>';
	$t_r1   = [
		'sku'               => $t_s1,
		'title'             => $t_tag . ' 一般商品',
		'price'             => 100,
		'sale_price'        => 80,
		'stock_qty'         => 5,
		'description'       => '<p>' . $t_tag . ' 描述</p>',
		'tabs'              => [
			'custom'             => [
				[ 'title' => '規格', 'content' => $t_link ],
				[ 'title' => '注意事項', 'content' => '<p>手洗</p>', 'active' => false ],
			],
			'globals'            => [ (string) $t_gid => [ 'mode' => 'hide' ] ],
			'description_active' => false,
		],
	] + ( $t_cat > 0 ? [ 'category_ids' => [ $t_cat ] ] : [] );
	$t_r2   = [
		'sku'        => $t_s2,
		'type'       => 'variable',
		'title'      => $t_tag . ' 多規格',
		'attributes' => [ [ 'name' => '顏色', 'values' => [ '紅', '藍' ] ] ],
		'variants'   => [
			[ 'attributes' => [ '顏色' => '紅' ], 'price' => 200, 'sku' => $t_s2 . '-r', 'stock_qty' => 3 ],
			[ 'attributes' => [ '顏色' => '藍' ], 'price' => 220, 'sale_price' => 210, 'sku' => $t_s2 . '-b', 'stock_qty' => 4 ],
		],
		'tabs'       => [
			'custom'  => [ [ 'title' => '尺寸表', 'content' => '<p>S／M／L</p>' ] ],
			'globals' => [ (string) $t_gid => [ 'mode' => 'override', 'title' => $t_tag . ' 覆寫', 'content' => '<p>覆寫內容</p>', 'active' => true ] ],
		],
	];
	$t_r3   = [
		'sku'       => $t_s3,
		'title'     => $t_tag . ' 上架商品',
		'price'     => 50,
		'stock_qty' => 2,
		'status'    => 'publish',
	];
	$t_try(
		'[3] 預覽：三列都是 create、沒有錯誤；有上架的列 → needs_approval；沒有既有商品要升級 → 不是只限管理員',
		static function () use ( $t_call, $t_r1, $t_r2, $t_r3, $t_say ) {
			$r = $t_call( 'products-import-preview', [ 'rows' => [ $t_r1, $t_r2, $t_r3 ] ] );
			$t_say( mb_substr( $r['text'], 0, 600 ) );
			$acts = array_column( (array) ( $r['data']['rows'] ?? [] ), 'action' );
			$errs = array_sum( array_map( static fn( $x ) => count( (array) ( $x['errors'] ?? [] ) ), (array) ( $r['data']['rows'] ?? [] ) ) );
			return ! $r['error'] && [ 'create', 'create', 'create' ] === $acts && 0 === $errs && true === ( $r['data']['needs_approval'] ?? null )
				&& false === ( $r['data']['admin_only'] ?? null ) ? true : $r['text'];
		}
	);
	$t_try(
		'[3] 預覽：錯誤列逐列回報（SKU 重複、白名單外欄位、建立列帶 expected_hash），其他列照常判斷',
		static function () use ( $t_call, $t_s1, $t_tag ) {
			$r    = $t_call(
				'products-import-preview',
				[
					'rows' => [
						[ 'sku' => $t_s1 . '-x', 'title' => $t_tag . ' x' ],
						[ 'sku' => $t_s1 . '-x', 'title' => $t_tag . ' x2' ],
						[ 'sku' => $t_s1 . '-y', 'title' => $t_tag . ' y', 'fields' => [ 'cost_price' => 1 ] ],
						[ 'sku' => $t_s1 . '-z', 'title' => $t_tag . ' z', 'expected_hash' => str_repeat( 'a', 32 ) ],
					],
				]
			);
			$rows = (array) ( $r['data']['rows'] ?? [] );
			$acts = array_column( $rows, 'action' );
			$e    = static fn( int $i ) => implode( '；', (array) ( $rows[ $i ]['errors'] ?? [] ) );
			return ! $r['error'] && [ 'create', 'error', 'error', 'error' ] === $acts && false !== mb_strpos( $e( 1 ), '第 1 列' )
				&& false !== mb_strpos( $e( 2 ), '白名單' ) && false !== mb_strpos( $e( 3 ), 'expected_hash' ) ? true : $r['text'];
		}
	);

	/* ═══════ 4. 批次建立（自動） ═══════ */
	$t_try(
		'[4] 批次建立一般與多規格商品（自動授權、不用核准）：逐列 created、寫入步驟、頁籤讀回一致',
		static function () use ( $t_call, $t_r1, $t_r2, $t_row, &$t_ids, $t_s1, $t_s2, $t_say ) {
			$r = $t_call( 'products-import', [ 'rows' => [ $t_r1, $t_r2 ] ] );
			$t_say( mb_substr( $r['text'], 0, 700 ) );
			$a = $t_row( $r, 1 );
			$b = $t_row( $r, 2 );
			$t_ids['s1'] = (int) ( $a['product_id'] ?? 0 );
			$t_ids['s2'] = (int) ( $b['product_id'] ?? 0 );
			return ! $r['error'] && 'created' === ( $a['result'] ?? '' ) && 'created' === ( $b['result'] ?? '' ) && $t_ids['s1'] > 0 && $t_ids['s2'] > 0
				&& [ 'create' ] === ( $a['written'] ?? [] ) && true === ( $a['tabs_verified'] ?? null ) && true === ( $b['tabs_verified'] ?? null )
				&& 2 === (int) ( $r['data']['counts']['created'] ?? 0 ) ? true : $r['text'];
		}
	);
	$t_try(
		'[4] 一般商品讀回：草稿、價格、特價、庫存、SKU、分類',
		static function () use ( &$t_ids, $t_prod, $t_money, $t_s1, $t_cat ) {
			$p = $t_prod( (int) ( $t_ids['s1'] ?? 0 ) );
			if ( ! $p ) {
				return '沒有商品';
			}
			$cats = \YangSheep\Ecommerce\Models\YSProduct::get_category_ids( (int) $p->id );
			return 'draft' === (string) $p->status && '100.00' === $t_money( $p->price ) && '80.00' === $t_money( $p->sale_price ) && 5 === (int) $p->stock_qty
				&& $t_s1 === (string) $p->sku && 'simple' === (string) $p->type && ( $t_cat <= 0 || in_array( $t_cat, array_map( 'intval', $cats ), true ) ) ? true : wp_json_encode( $p );
		}
	);
	$t_try(
		'[4] 多規格商品讀回：兩個規格的價格、特價、庫存、SKU',
		static function () use ( &$t_ids, $t_variants, $t_money, $t_s2 ) {
			$v = $t_variants( (int) ( $t_ids['s2'] ?? 0 ) );
			$m = [];
			foreach ( $v as $row ) {
				$m[ (string) $row->sku ] = [ $t_money( $row->price ), $t_money( $row->sale_price ), (int) $row->stock_qty ];
			}
			return 2 === count( $v ) && [ '200.00', null, 3 ] === ( $m[ $t_s2 . '-r' ] ?? null ) && [ '220.00', '210.00', 4 ] === ( $m[ $t_s2 . '-b' ] ?? null ) ? true : wp_json_encode( $m );
		}
	);
	$t_try(
		'[4] 頁籤讀回：自訂頁籤（順序、開關、內容的連結）、全域頁籤隱藏、描述不顯示；多規格那件的覆寫',
		static function () use ( &$t_ids, $t_gid, $t_tag ) {
			$a = YSCartTabTools::product_get( [ 'product_id' => (int) ( $t_ids['s1'] ?? 0 ) ] );
			$b = YSCartTabTools::product_get( [ 'product_id' => (int) ( $t_ids['s2'] ?? 0 ) ] );
			if ( is_wp_error( $a ) || is_wp_error( $b ) ) {
				return '讀不到頁籤';
			}
			$ga = array_column( $a['globals'], null, 'id' )[ $t_gid ] ?? [];
			$gb = array_column( $b['globals'], null, 'id' )[ $t_gid ] ?? [];
			return [ '規格', '注意事項' ] === array_column( $a['custom'], 'title' ) && [ true, false ] === array_column( $a['custom'], 'active' )
				&& false !== strpos( (string) $a['custom'][0]['content'], 'https://example.invalid/spec' ) && 'hide' === ( $ga['mode'] ?? '' )
				&& false === $a['description_active'] && [ '尺寸表' ] === array_column( $b['custom'], 'title' ) && 'override' === ( $gb['mode'] ?? '' )
				&& $t_tag . ' 覆寫' === ( $gb['override']['title'] ?? '' ) && true === $b['description_active'] ? true : wp_json_encode( [ $a, $b ], JSON_UNESCAPED_UNICODE );
		}
	);
	$t_try(
		'[4] 頁籤 baseline：MCP 寫入後算的 baseline＝後台編輯頁表單上的 ys_ec_tabs_baseline',
		static function () use ( &$t_ids, $t_form ) {
			$page = $t_form( YSCartProductTools::edit_path( (int) ( $t_ids['s1'] ?? 0 ) ), YSCartProductTools::MATCH );
			$get  = YSCartTabTools::product_get( [ 'product_id' => (int) ( $t_ids['s1'] ?? 0 ) ] );
			return ! is_wp_error( $page ) && ! is_wp_error( $get ) && hash_equals( (string) $get['baseline'], (string) $page['form']->value( 'ys_ec_tabs_baseline' ) ) ? true : 'baseline 不同';
		}
	);

	/* ═══════ 5. 上架要核准 ═══════ */
	$t_try(
		'[5] 建立並上架：自動授權也開核准單（不是只限管理員）、預覽列出價格 → 核准 → 重送 → 上架',
		static function () use ( $t_exec, $t_r3, $t_row, &$t_ids, $t_prod, $t_prev_text, $t_say ) {
			$x = $t_exec( 'products-import', [ 'rows' => [ $t_r3 ] ] );
			$t_say( '核准單 #' . $x['ticket'] . '：' . mb_substr( $t_prev_text( $x['preview'] ), 0, 500 ) );
			$res = is_array( $x['result'] ) ? $t_row( $x['result'], 1 ) : [];
			$t_ids['s3'] = (int) ( $res['product_id'] ?? 0 );
			$p = $t_prod( $t_ids['s3'] );
			return $x['ticket'] > 0 && $x['approved'] && ! YSApprovalRules::admin_only_row( (array) $x['row'] ) && YSApprovalRepository::STATUS_CONSUMED === $x['status']
				&& false !== mb_strpos( $t_prev_text( $x['preview'] ), '上架' ) && false !== mb_strpos( $t_prev_text( $x['preview'] ), '50' )
				&& 'created' === ( $res['result'] ?? '' ) && [ 'create', 'status' ] === ( $res['written'] ?? [] ) && $p && 'publish' === (string) $p->status ? true : $t_prev_text( $x['preview'] ) . ' ' . ( is_array( $x['result'] ) ? $x['result']['text'] : $x['open']['text'] );
		}
	);

	/* ═══════ 6. SKU upsert ═══════ */
	$t_pv = null;
	$t_try(
		'[6] 預覽 match_by sku＋on_existing update：判成 update，回 product_id、hash、頁籤 baseline、目前狀態',
		static function () use ( $t_call, $t_s1, &$t_ids, &$t_pv ) {
			$r     = $t_call( 'products-import-preview', [ 'match_by' => 'sku', 'on_existing' => 'update', 'rows' => [ [ 'sku' => $t_s1, 'short_description' => '短描述' ] ] ] );
			$t_pv  = $r['data']['rows'][0] ?? [];
			return ! $r['error'] && 'update' === ( $t_pv['action'] ?? '' ) && (int) ( $t_ids['s1'] ?? 0 ) === (int) ( $t_pv['product_id'] ?? 0 )
				&& '' !== (string) ( $t_pv['hash'] ?? '' ) && 0 === strpos( (string) ( $t_pv['tabs_baseline'] ?? '' ), 'ystb1:' ) && 'draft' === ( $t_pv['status'] ?? '' ) ? true : $r['text'];
		}
	);
	$t_try(
		'[6] SKU upsert 更新（草稿不用核准）：名稱、短描述、頁籤（整組取代、描述改回顯示）、庫存 set；讀回',
		static function () use ( $t_call, $t_s1, &$t_ids, &$t_pv, $t_row, $t_prod, $t_tag, $t_gid, $t_say ) {
			$r = $t_call(
				'products-import',
				[
					'match_by'    => 'sku',
					'on_existing' => 'update',
					'rows'        => [
						[
							'sku'               => $t_s1,
							'expected_hash'     => (string) ( $t_pv['hash'] ?? '' ),
							'title'             => $t_tag . ' 一般商品（改）',
							'short_description' => '短描述',
							'stock'             => [ [ 'mode' => 'set', 'quantity' => 9, 'expected_stock' => 5 ] ],
							'tabs'              => [
								'custom'             => [ [ 'title' => '規格', 'content' => '<p>棉 100%</p>' ] ],
								'description_active' => true,
								'expected_baseline'  => (string) ( $t_pv['tabs_baseline'] ?? '' ),
							],
						],
					],
				]
			);
			$t_say( mb_substr( $r['text'], 0, 500 ) );
			$row = $t_row( $r, 1 );
			$p   = $t_prod( (int) ( $t_ids['s1'] ?? 0 ) );
			$tb  = YSCartTabTools::product_get( [ 'product_id' => (int) ( $t_ids['s1'] ?? 0 ) ] );
			$g   = is_array( $tb ) ? ( array_column( $tb['globals'], null, 'id' )[ $t_gid ] ?? [] ) : [];
			return ! $r['error'] && 'updated' === ( $row['result'] ?? '' ) && [ 'update', 'stock' ] === ( $row['written'] ?? [] ) && true === ( $row['tabs_verified'] ?? null )
				&& $p && $t_tag . ' 一般商品（改）' === (string) $p->title && '短描述' === (string) $p->short_description && 9 === (int) $p->stock_qty
				&& is_array( $tb ) && [ '規格' ] === array_column( $tb['custom'], 'title' ) && true === $tb['description_active'] && 'hide' === ( $g['mode'] ?? '' ) ? true : $r['text'];
		}
	);
	$t_try(
		'[6] on_existing skip：既有 SKU 的列略過、商品 hash 不變',
		static function () use ( $t_call, $t_s1, &$t_ids, $t_row, $t_prod ) {
			$h0  = YSCartEnv::product_hash( $t_prod( (int) $t_ids['s1'] ) );
			$r   = $t_call( 'products-import', [ 'on_existing' => 'skip', 'rows' => [ [ 'sku' => $t_s1, 'title' => '不該寫進去' ] ] ] );
			$row = $t_row( $r, 1 );
			return ! $r['error'] && 'skipped' === ( $row['result'] ?? '' ) && [] === ( $row['written'] ?? null ) && $h0 === YSCartEnv::product_hash( $t_prod( (int) $t_ids['s1'] ) ) ? true : $r['text'];
		}
	);
	$t_try(
		'[6] match_by id：用 product_id 更新多規格商品的短描述',
		static function () use ( $t_call, &$t_ids, $t_row, $t_prod ) {
			$id  = (int) $t_ids['s2'];
			$r   = $t_call( 'products-import', [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ [ 'product_id' => $id, 'expected_hash' => YSCartEnv::product_hash( $t_prod( $id ) ), 'short_description' => '多規格短描述' ] ] ] );
			$row = $t_row( $r, 1 );
			return ! $r['error'] && 'updated' === ( $row['result'] ?? '' ) && '多規格短描述' === (string) $t_prod( $id )->short_description ? true : $r['text'];
		}
	);
	$t_try(
		'[5] 已上架商品的更新也要核准：改回草稿開單 → 核准 → 執行 → 讀回草稿',
		static function () use ( $t_exec, &$t_ids, $t_row, $t_prod ) {
			$id  = (int) ( $t_ids['s3'] ?? 0 );
			$x   = $t_exec( 'products-import', [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ [ 'product_id' => $id, 'expected_hash' => YSCartEnv::product_hash( $t_prod( $id ) ), 'status' => 'draft' ] ] ] );
			$res = is_array( $x['result'] ) ? $t_row( $x['result'], 1 ) : [];
			return $x['ticket'] > 0 && 'updated' === ( $res['result'] ?? '' ) && [ 'status' ] === ( $res['written'] ?? [] ) && 'draft' === (string) $t_prod( $id )->status ? true : $x['open']['text'];
		}
	);

	/* ═══════ 7. 依輸入升級成破壞性 ═══════ */
	$t_try(
		'[7] 既有商品改價格：破壞性、只限網站管理員核准（自動授權也開單）；預覽有原價前→後；核准後讀回',
		static function () use ( $t_exec, &$t_ids, $t_row, $t_prod, $t_money, $t_prev_text ) {
			$id  = (int) $t_ids['s1'];
			$x   = $t_exec( 'products-import', [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ [ 'product_id' => $id, 'expected_hash' => YSCartEnv::product_hash( $t_prod( $id ) ), 'price' => 120, 'sale_price' => null ] ] ] );
			$res = is_array( $x['result'] ) ? $t_row( $x['result'], 1 ) : [];
			$p   = $t_prod( $id );
			$txt = $t_prev_text( $x['preview'] );
			return $x['ticket'] > 0 && YSApprovalRules::admin_only_row( (array) $x['row'] ) && '' !== YSApprovalPreview::escalation( (array) $x['row'] )
				&& false !== mb_strpos( $txt, '100.00 → 120.00' ) && 'updated' === ( $res['result'] ?? '' ) && [ 'price' ] === ( $res['written'] ?? [] )
				&& '120.00' === $t_money( $p->price ) && null === $t_money( $p->sale_price ) ? true : $txt . ' ' . $x['open']['text'];
		}
	);
	$t_try(
		'[7] 既有商品改規格（改價格、新增規格）：只限網站管理員核准；核准後讀回',
		static function () use ( $t_exec, &$t_ids, $t_row, $t_prod, $t_variants, $t_money, $t_s2 ) {
			$id  = (int) $t_ids['s2'];
			$red = 0;
			foreach ( $t_variants( $id ) as $v ) {
				$red = $t_s2 . '-r' === (string) $v->sku ? (int) $v->id : $red;
			}
			$x   = $t_exec(
				'products-import',
				[
					'match_by'    => 'id',
					'on_existing' => 'update',
					'rows'        => [
						[
							'product_id'      => $id,
							'expected_hash'   => YSCartEnv::product_hash( $t_prod( $id ) ),
							'variant_changes' => [
								'update' => [ [ 'variant_id' => $red, 'price' => 205 ] ],
								'add'    => [ [ 'attributes' => [ '顏色' => '綠' ], 'price' => 230, 'stock_qty' => 1, 'sku' => $t_s2 . '-g' ] ],
							],
						],
					],
				]
			);
			$res = is_array( $x['result'] ) ? $t_row( $x['result'], 1 ) : [];
			$m   = [];
			foreach ( $t_variants( $id ) as $v ) {
				$m[ (string) $v->sku ] = [ $t_money( $v->price ), (int) $v->stock_qty ];
			}
			return $x['ticket'] > 0 && YSApprovalRules::admin_only_row( (array) $x['row'] ) && 'updated' === ( $res['result'] ?? '' )
				&& [ 'update' ] === ( $res['written'] ?? [] ) && [ '205.00', 3 ] === ( $m[ $t_s2 . '-r' ] ?? null ) && [ '230.00', 1 ] === ( $m[ $t_s2 . '-g' ] ?? null ) ? true : wp_json_encode( $m ) . ' ' . ( is_array( $x['result'] ) ? $x['result']['text'] : $x['open']['text'] );
		}
	);

	/* ═══════ 8. 部分失敗 ═══════ */
	$t_try(
		'[8] 一列圖片下載失敗：那一列 failed、沒有建立；前後兩列照常 created／updated',
		static function () use ( $t_call, $t_tag, &$t_ids, $t_row, $t_prod, $t_by_sku, $t_say ) {
			$id = (int) $t_ids['s2'];
			$r  = $t_call(
				'products-import',
				[
					'match_by'    => 'sku',
					'on_existing' => 'update',
					'rows'        => [
						[ 'sku' => $t_tag . '-p1', 'title' => $t_tag . ' 部分一', 'price' => 10 ],
						[ 'sku' => $t_tag . '-p2', 'title' => $t_tag . ' 部分二', 'price' => 10, 'image' => 'https://img.example.invalid/p.jpg' ],
						[ 'sku' => $t_tag . '-s2', 'expected_hash' => YSCartEnv::product_hash( $t_prod( $id ) ), 'short_description' => '部分失敗後的短描述' ],
					],
				]
			);
			$t_say( mb_substr( $r['text'], 0, 600 ) );
			$a = $t_row( $r, 1 );
			$b = $t_row( $r, 2 );
			$c = $t_row( $r, 3 );
			$t_ids['p1'] = (int) ( $a['product_id'] ?? 0 );
			return ! $r['error'] && 'created' === ( $a['result'] ?? '' ) && 'failed' === ( $b['result'] ?? '' ) && [] === ( $b['written'] ?? null )
				&& '' !== (string) ( $b['error'] ?? '' ) && [] === $t_by_sku( $t_tag . '-p2' ) && 'updated' === ( $c['result'] ?? '' )
				&& '部分失敗後的短描述' === (string) $t_prod( $id )->short_description && 1 === (int) ( $r['data']['counts']['failed'] ?? 0 ) ? true : $r['text'];
		}
	);
	$t_try(
		'[8] 同一列的上架步驟失敗：標 partial、written＝[create]、failed_step＝status，商品留成草稿',
		static function () use ( $t_exec, $t_tag, &$t_ids, $t_row, $t_prod ) {
			$block = static function ( $pre, $args, $url ) {
				$body = is_array( $args['body'] ?? null ) ? http_build_query( $args['body'] ) : (string) ( $args['body'] ?? '' );
				return false !== strpos( (string) $url, 'page=ys-ec-products' ) && 'POST' === strtoupper( (string) ( $args['method'] ?? '' ) ) && false !== strpos( $body, 'ys_ec_product_bulk_action' )
					? new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect（ysmcp03 模擬，沒有送出）' ) : $pre; // 1.4.8：看不懂的錯誤算可能已送出，這裡要的是確定沒送出。
			};
			$x = $t_exec(
				'products-import',
				[ 'rows' => [ [ 'sku' => $t_tag . '-p3', 'title' => $t_tag . ' 部分三', 'price' => 30, 'status' => 'publish' ] ] ],
				static function () use ( $block ) {
					add_filter( 'pre_http_request', $block, 5, 3 );
				}
			);
			remove_filter( 'pre_http_request', $block, 5 );
			$res = is_array( $x['result'] ) ? $t_row( $x['result'], 1 ) : [];
			$t_ids['p3'] = (int) ( $res['product_id'] ?? 0 );
			$p = $t_prod( $t_ids['p3'] );
			return $x['ticket'] > 0 && 'partial' === ( $res['result'] ?? '' ) && [ 'create' ] === ( $res['written'] ?? [] ) && 'status' === ( $res['failed_step'] ?? '' )
				&& $p && 'draft' === (string) $p->status && 1 === (int) ( $x['result']['data']['counts']['partial'] ?? 0 ) ? true : ( is_array( $x['result'] ) ? $x['result']['text'] : $x['open']['text'] );
		}
	);

	/* ═══════ 9. 驗證拒絕 ═══════ */
	$t_v = static function ( array $input ) {
		return YSCartImportTools::validate( $input );
	};
	$t_rej = static function ( string $label, array $input, string $needle ) use ( $t_v, $t_ok, $t_msg ): void {
		$r = $t_v( $input );
		$t_ok( '[9] 拒絕：' . $label, is_wp_error( $r ) && false !== mb_strpos( $r->get_error_message(), $needle ), $t_msg( $r ) );
	};
	$h1  = YSCartEnv::product_hash( $t_prod( (int) $t_ids['s1'] ) );
	$bl1 = (string) ( YSCartTabTools::product_get( [ 'product_id' => (int) $t_ids['s1'] ] )['baseline'] ?? '' );
	$up  = [ 'match_by' => 'sku', 'on_existing' => 'update' ];
	$t_rej( '更新列沒帶 expected_hash', $up + [ 'rows' => [ [ 'sku' => $t_s1, 'title' => 'x' ] ] ], 'expected_hash' );
	$t_rej( 'expected_hash 過期', $up + [ 'rows' => [ [ 'sku' => $t_s1, 'expected_hash' => str_repeat( 'b', strlen( $h1 ) ), 'title' => 'x' ] ] ], '被改過' );
	$t_rej( '既有商品的頁籤沒帶 expected_baseline', $up + [ 'rows' => [ [ 'sku' => $t_s1, 'expected_hash' => $h1, 'tabs' => [ 'description_active' => false ] ] ] ], 'expected_baseline' );
	$t_rej( '頁籤 baseline 過期', $up + [ 'rows' => [ [ 'sku' => $t_s1, 'expected_hash' => $h1, 'tabs' => [ 'description_active' => false, 'expected_baseline' => 'ystb1:' . str_repeat( '0', 64 ) ] ] ] ], 'baseline' );
	$t_rej( 'fields 白名單外的欄位', [ 'rows' => [ [ 'sku' => $t_tag . '-v1', 'title' => 'x', 'fields' => [ 'cost_price' => 1 ] ] ] ], '白名單' );
	$t_rej( '建立列帶更新專用欄位（variant_changes）', [ 'rows' => [ [ 'sku' => $t_tag . '-v2', 'title' => 'x', 'variant_changes' => [ 'delete' => [ 1 ] ] ] ] ], 'variant_changes' );
	$t_rej( '更新列帶建立專用欄位（attributes）', $up + [ 'rows' => [ [ 'sku' => $t_s1, 'expected_hash' => $h1, 'attributes' => [ [ 'name' => '顏色', 'values' => [ '紅' ] ] ] ] ] ], 'attributes' );
	$t_rej( '同一批 SKU 重複', [ 'rows' => [ [ 'sku' => $t_tag . '-v3', 'title' => 'x' ], [ 'sku' => $t_tag . '-v3', 'title' => 'y' ] ] ], '第 1 列' );
	$t_rej( 'match_by id 找不到商品', [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ [ 'product_id' => 999999999, 'expected_hash' => $h1, 'title' => 'x' ] ] ], '找不到' );
	$t_rej( 'match_by sku 卻給 product_id', [ 'rows' => [ [ 'product_id' => (int) $t_ids['s1'], 'sku' => $t_tag . '-v4', 'title' => 'x' ] ] ], 'product_id' );
	$t_rej( '頁籤內容有 script', [ 'rows' => [ [ 'sku' => $t_tag . '-v5', 'title' => 'x', 'tabs' => [ 'custom' => [ [ 'title' => 'a', 'content' => '<p>a</p><script>alert(1)</script>' ] ] ] ] ] ], '第 1 列' );
	$t_rej( '描述有 script', [ 'rows' => [ [ 'sku' => $t_tag . '-v6', 'title' => 'x', 'description' => '<p>a</p><script>alert(1)</script>' ] ] ], '描述' );
	if ( 0 === $t_dec ) {
		$t_rej( '新台幣金額有小數', [ 'rows' => [ [ 'sku' => $t_tag . '-v7', 'title' => 'x', 'price' => '10.5' ] ] ], '原價' );
	} else {
		$t_skipf( '[9] 拒絕：新台幣金額有小數', '這個站的金額位數不是 0' );
	}
	$many = [];
	for ( $i = 1; $i <= 13; $i++ ) {
		$many[] = [ 'sku' => $t_tag . '-m' . $i, 'title' => 'm' . $i, 'tabs' => [ 'custom' => [ [ 'title' => 't', 'content' => '<p>不同內容 ' . $i . '</p>' ] ] ] ];
	}
	$t_rej( '新的頁籤內容超過 ' . YSCartImportTools::MAX_TAB_SOURCES . ' 段', [ 'rows' => $many ], (string) YSCartImportTools::MAX_TAB_SOURCES );
	$t_rej( '多規格建立沒給規格', [ 'rows' => [ [ 'sku' => $t_tag . '-v8', 'title' => 'x', 'type' => 'variable' ] ] ], '規格' );
	$t_rej( '庫存 set 沒帶 expected_stock', $up + [ 'rows' => [ [ 'sku' => $t_s1, 'expected_hash' => $h1, 'stock' => [ [ 'mode' => 'set', 'quantity' => 1 ] ] ] ] ], 'expected_stock' );
	$t_rej( '更新列沒有要改的', $up + [ 'rows' => [ [ 'sku' => $t_s1, 'expected_hash' => $h1 ] ] ], '沒有要改' );
	unset( $bl1 );
	$t_try(
		'[9] 有不合格的列整批不執行；要核准時不開核准單、也沒有建立任何商品',
		static function () use ( $t_call, $t_tag, $t_agent, $t_appr_n, $t_by_sku ) {
			$n0 = $t_appr_n( $t_agent );
			$r  = $t_call(
				'products-import',
				[
					'rows' => [
						[ 'sku' => $t_tag . '-w1', 'title' => $t_tag . ' w1', 'price' => 10, 'status' => 'publish' ],
						[ 'sku' => $t_tag . '-w2', 'title' => $t_tag . ' w2', 'fields' => [ 'cost_price' => 1 ] ],
					],
				]
			);
			return $r['error'] && false !== mb_strpos( $r['text'], '第 2 列' ) && $t_appr_n( $t_agent ) === $n0 && [] === $t_by_sku( $t_tag . '-w1' ) ? true : $r['text'];
		}
	);
	$t_try(
		'[9] 輸入結構：超過 20 列、列裡不認得的欄位 → YSToolCaller 直接拒絕',
		static function () use ( $t_call, $t_tag ) {
			$rows = [];
			for ( $i = 0; $i < 21; $i++ ) {
				$rows[] = [ 'sku' => $t_tag . '-n' . $i, 'title' => 'n' ];
			}
			$a = $t_call( 'products-import', [ 'rows' => $rows ] );
			$b = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_tag . '-n', 'title' => 'n', 'color' => 'red' ] ] ] );
			return $a['error'] && $b['error'] ? true : $a['text'] . ' / ' . $b['text'];
		}
	);

	/* ═══════ 10. 權限 ═══════ */
	$t_try(
		'[10] 沒有 manage_options 的帳號：兩支工具的權限都拒絕',
		static function () use ( &$t_users, $t_tag ) {
			wp_set_current_user( $t_users['ed'] );
			$in = [ 'rows' => [ [ 'sku' => $t_tag . '-q', 'title' => 'q' ] ] ];
			$a  = YSCartImportTools::can_import( $in );
			$b  = YSCartImportTools::can_preview( $in );
			wp_set_current_user( $t_users['adm'] );
			return is_wp_error( $a ) && is_wp_error( $b ) ? true : '沒有擋';
		}
	);
	$t_try(
		'[10] YS CART 逐商品判斷拒絕（ys_ec_ai_can_edit_product）：更新那件商品的列被拒；只建立新商品照常',
		static function () use ( &$t_ids, $t_tag, $t_s1 ) {
			$deny = static fn( $ok, $pid ) => (int) $pid === (int) $t_ids['s1'] ? false : $ok;
			add_filter( 'ys_ec_ai_can_edit_product', $deny, 10, 2 );
			$a = YSCartImportTools::can_import( [ 'match_by' => 'sku', 'on_existing' => 'update', 'rows' => [ [ 'sku' => $t_s1, 'title' => 'x' ] ] ] );
			$b = YSCartImportTools::can_import( [ 'rows' => [ [ 'sku' => $t_tag . '-q', 'title' => 'q' ] ] ] );
			$c = YSCartImportTools::can_import( [ 'on_existing' => 'skip', 'rows' => [ [ 'sku' => $t_s1, 'title' => 'x' ] ] ] );
			remove_filter( 'ys_ec_ai_can_edit_product', $deny, 10 );
			return is_wp_error( $a ) && true === $b && true === $c ? true : 'a=' . ( is_wp_error( $a ) ? 'err' : 'ok' ) . ' b=' . ( is_wp_error( $b ) ? $b->get_error_message() : 'ok' );
		}
	);

	/* ═══════ 12. 鎖、時間預算、重送安全（審查修正） ═══════ */
	$t_try(
		'[12] 時間預算：min(60, PHP 執行上限 − 15)，最少 5 秒；沒有上限時 60；篩選器只能調短',
		static function () {
			$old  = ini_get( 'max_execution_time' );
			$got  = [];
			$long = static fn() => 500;
			try {
				foreach ( [ '50', '200', '20', '0' ] as $v ) {
					ini_set( 'max_execution_time', $v ); // phpcs:ignore WordPress.PHP.IniSet
					$got[ $v ] = YSCartImportRunner::budget();
				}
				add_filter( 'ys_mcp_yscart_import_budget', $long );
				$got['long'] = YSCartImportRunner::budget();
				remove_filter( 'ys_mcp_yscart_import_budget', $long );
			} finally {
				ini_set( 'max_execution_time', (string) $old ); // phpcs:ignore WordPress.PHP.IniSet
			}
			return [ '50' => 35, '200' => 60, '20' => 5, '0' => 60, 'long' => 60 ] === $got ? true : wp_json_encode( $got );
		}
	);
	$t_try(
		'[12] 整批具名鎖：另一條連線拿著鎖時，執行等一下後回「另一批正在執行」、沒有建立商品',
		static function () use ( $t_call, $t_tag, $t_by_sku ) {
			$db2 = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			$got = (string) $db2->get_var( $db2->prepare( 'SELECT GET_LOCK(%s, 0)', YSCartImportTools::lock_name() ) );
			if ( '1' !== $got ) {
				$db2->close();
				return '測具拿不到鎖：' . $got;
			}
			$t0 = microtime( true );
			$r  = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_tag . '-k1', 'title' => $t_tag . ' 鎖' ] ] ] );
			$db2->get_var( $db2->prepare( 'SELECT RELEASE_LOCK(%s)', YSCartImportTools::lock_name() ) );
			$db2->close();
			return $r['error'] && 'ys_mcp_yscart_import_busy' === ( $r['data']['code'] ?? '' ) && microtime( true ) - $t0 >= YSCartImportTools::LOCK_WAIT - 1
				&& [] === $t_by_sku( $t_tag . '-k1' ) ? true : $r['text'] . ' ' . wp_json_encode( $r['data'] );
		}
	);
	$t_att = 0;
	$t_try(
		'[12] 下載圖片前看截止時間：預算用完就不下載、這一列與後面的列不寫入（not_run），已處理的圖片照實列出；全部沒寫入時逐列結果放在錯誤的 details',
		static function () use ( $t_call, $t_tag, $t_by_sku, &$t_att ) {
			$png  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ); // phpcs:ignore
			$up   = wp_upload_bits( $t_tag . '-img.png', null, (string) $png );
			if ( ! empty( $up['error'] ) ) {
				return '建測試圖片失敗：' . $up['error'];
			}
			$t_att = (int) wp_insert_attachment( [ 'post_title' => $t_tag . ' 測試圖片', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], $up['file'] );
			// 預算 1 秒；執行開始（拿預算）之後，第一次取媒體網址時停 2 秒 → 處理完第一張（媒體庫 ID）時預算已經用完，第二張（外部網址）不下載。
			$armed = false;
			$short = static function () use ( &$armed ) {
				$armed = true;
				return 1;
			};
			$slow  = static function ( $url ) use ( &$armed ) {
				if ( $armed ) {
					$armed = false;
					sleep( 2 );
				}
				return $url;
			};
			add_filter( 'ys_mcp_yscart_import_budget', $short );
			add_filter( 'wp_get_attachment_url', $slow );
			$r = $t_call(
				'products-import',
				[
					'rows' => [
						[ 'sku' => $t_tag . '-d1', 'title' => $t_tag . ' 截止一', 'gallery' => [ $t_att, 'https://img.example.invalid/d1.jpg' ] ],
						[ 'sku' => $t_tag . '-d2', 'title' => $t_tag . ' 截止二' ],
					],
				]
			);
			remove_filter( 'ys_mcp_yscart_import_budget', $short );
			remove_filter( 'wp_get_attachment_url', $slow );
			$d = (array) ( $r['data']['details'] ?? [] );
			return $t_att > 0 && $r['error'] && 'ys_mcp_yscart_import_failed' === ( $r['data']['code'] ?? '' ) && 'not_run' === ( $d[0]['result'] ?? '' ) && 'not_run' === ( $d[1]['result'] ?? '' )
				&& (string) $t_att === (string) ( $d[0]['media_ids'] ?? '' ) && false !== mb_strpos( (string) ( $d[0]['error'] ?? '' ), '時間預算' ) && 0 === (int) ( $d[0]['product_id'] ?? -1 )
				&& [] === $t_by_sku( $t_tag . '-d1' ) && [] === $t_by_sku( $t_tag . '-d2' ) ? true : $r['text'] . ' ' . wp_json_encode( $r['data'] );
		}
	);
	$t_try(
		'[12] 全部列都失敗：錯誤裡的 details 逐列列出 result、error（不只回一句錯誤）',
		static function () use ( $t_call, $t_tag ) {
			$r = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_tag . '-f1', 'title' => $t_tag . ' 失敗', 'image' => 'https://img.example.invalid/f1.jpg' ] ] ] );
			$d = (array) ( $r['data']['details'] ?? [] );
			return $r['error'] && 1 === (int) ( $d[0]['index'] ?? 0 ) && 'failed' === ( $d[0]['result'] ?? '' ) && '' !== (string) ( $d[0]['error'] ?? '' ) ? true : $r['text'] . ' ' . wp_json_encode( $r['data'] );
		}
	);
	$t_try(
		'[12] 庫存：結果列出已套用的調整（stock_applied）；第二項寫入失敗時標 partial、第一項照實列出、第二項沒動',
		static function () use ( $t_call, &$t_ids, $t_prod, $t_variants, $t_row, $t_s2, $t_p ) {
			$id   = (int) $t_ids['s2'];
			$vs   = [];
			foreach ( $t_variants( $id ) as $v ) {
				$vs[ (string) $v->sku ] = [ (int) $v->id, (int) $v->stock_qty ];
			}
			[ $red, $red0 ]   = $vs[ $t_s2 . '-r' ] ?? [ 0, 0 ];
			[ $blue, $blue0 ] = $vs[ $t_s2 . '-b' ] ?? [ 0, 0 ];
			// 第二項（藍）的原子更新讓它影響 0 列：YS CART 回「沒有更新庫存」。
			$fail = static function ( $q ) use ( $blue, $t_p ) {
				return false !== stripos( $q, 'UPDATE' ) && false !== strpos( $q, $t_p . 'ys_ec_product_variants' ) && false !== stripos( $q, 'stock_qty' )
					&& 1 === preg_match( '/\bid\s*=\s*\'?' . $blue . '\'?(\D|$)/', $q ) ? "UPDATE {$t_p}ys_ec_product_variants SET stock_qty = stock_qty WHERE 1 = 0" : $q;
			};
			add_filter( 'query', $fail );
			$r = $t_call(
				'products-import',
				[
					'match_by'    => 'id',
					'on_existing' => 'update',
					'rows'        => [ [ 'product_id' => $id, 'expected_hash' => YSCartEnv::product_hash( $t_prod( $id ) ), 'stock' => [ [ 'variant_id' => $red, 'delta' => 1 ], [ 'variant_id' => $blue, 'delta' => 1 ] ] ] ],
				]
			);
			remove_filter( 'query', $fail );
			$row = $t_row( $r, 1 );
			$now = [];
			foreach ( $t_variants( $id ) as $v ) {
				$now[ (int) $v->id ] = (int) $v->stock_qty;
			}
			$app = (array) ( $row['stock_applied'] ?? [] );
			if ( 0 === $red || 0 === $blue ) {
				return '找不到規格';
			}
			return 'partial' === ( $row['result'] ?? '' ) && 'stock' === ( $row['failed_step'] ?? '' ) && 'stock' === ( $row['partially_written'] ?? '' )
				&& 1 === count( $app ) && $red === (int) ( $app[0]['variant_id'] ?? 0 ) && 1 === (int) ( $app[0]['delta'] ?? 0 )
				&& $red0 + 1 === ( $now[ $red ] ?? -9 ) && $blue0 === ( $now[ $blue ] ?? -9 ) ? true : $r['text'];
		}
	);
	$t_try(
		'[12] 新增那一步回錯誤時用 SKU 找回：只認這次送出之後才出現、名稱相同的商品',
		static function () use ( &$t_ids, $t_prod, $t_s1 ) {
			$p    = $t_prod( (int) $t_ids['s1'] );
			$all  = [
				// 這件商品早就存在（id 不大於送出前的最大 id）→ 不認。
				YSCartImportRunner::find_created( $t_s1, (string) $p->title, (int) $p->id, '2000-01-01 00:00:00' ),
				// id 在送出之後、名稱與時間都對 → 認。
				YSCartImportRunner::find_created( $t_s1, (string) $p->title, (int) $p->id - 1, '2000-01-01 00:00:00' ),
				// 名稱不同 → 不認。
				YSCartImportRunner::find_created( $t_s1, (string) $p->title . 'x', (int) $p->id - 1, '2000-01-01 00:00:00' ),
				// 建立時間早於這次開始 → 不認。
				YSCartImportRunner::find_created( $t_s1, (string) $p->title, (int) $p->id - 1, '2999-01-01 00:00:00' ),
			];
			return [ null, (int) $p->id, null, null ] === $all ? true : wp_json_encode( $all );
		}
	);
	$t_try(
		'[12] 沒有 SKU 的新增列：預覽提醒重送不會自動對到、站上已有同名商品就列出；執行結果附 retry 提示',
		static function () use ( $t_call, $t_tag, &$t_ids, $t_prod, $t_row ) {
			$same = (string) $t_prod( (int) $t_ids['s1'] )->title;
			$pv   = $t_call( 'products-import-preview', [ 'rows' => [ [ 'title' => $same ] ] ] );
			$n    = implode( ' ', (array) ( $t_row( $pv, 1 )['notes'] ?? [] ) );
			$x    = $t_call( 'products-import', [ 'rows' => [ [ 'title' => $t_tag . ' 沒有 SKU' ] ] ] );
			$row  = $t_row( $x, 1 );
			return false !== mb_strpos( $n, 'SKU' ) && false !== mb_strpos( $n, '#' . (int) $t_ids['s1'] )
				&& 'created' === ( $row['result'] ?? '' ) && false !== mb_strpos( (string) ( $row['retry'] ?? '' ), 'SKU' ) && '' !== (string) ( $x['data']['retry'] ?? '' ) ? true : $n . ' / ' . $x['text'];
		}
	);

	/* ═══════ 13. 描述原本就有會讀資料的短代碼：照收並警告；新出現的仍拒收 ═══════ */
	$t_je   = '[jet_engine component="meta_field" post_id="1" field="x"]';
	$t_leg  = '既有內容含會讀資料的短代碼';
	$t_jid  = 0;
	$t_jh   = static fn( int $id ): string => YSCartEnv::product_hash( YSCartProductTools::fresh_product( $id ) );
	$t_jd   = static fn( int $id ): string => (string) ( YSCartProductTools::fresh_product( $id )->description ?? '' );
	$t_warn = static fn( array $r ): string => implode( ' ', (array) ( $r['data']['warnings'] ?? [] ) );
	$t_try(
		'[13] 準備：建一件草稿商品，直接用 YS CART 把描述設成含 [jet_engine …]（模擬後台原本就寫了）',
		static function () use ( $t_call, $t_tag, $t_row, $t_je, $t_jd, &$t_jid ) {
			$r     = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_tag . '-j1', 'title' => $t_tag . ' 舊短代碼' ] ] ] );
			$t_jid = (int) ( $t_row( $r, 1 )['product_id'] ?? 0 );
			if ( $t_jid <= 0 ) {
				return $r['text'];
			}
			\YangSheep\Ecommerce\Models\YSProduct::update( $t_jid, [ 'description' => '<p>舊描述</p>' . $t_je ] );
			return false !== strpos( $t_jd( $t_jid ), $t_je ) ? true : $t_jd( $t_jid );
		}
	);
	$t_try(
		'[13] product-content-update 改描述其他文字（保留原本的 jet_engine）：寫入成功、回舊短代碼警告、讀回一致',
		static function () use ( $t_call, $t_je, $t_leg, $t_jh, $t_jd, $t_warn, &$t_jid ) {
			$new = '<p>舊描述（content-update）</p>' . $t_je;
			$r   = $t_call( 'product-content-update', [ 'product_id' => $t_jid, 'expected_hash' => $t_jh( $t_jid ), 'description' => $new ] );
			return ! $r['error'] && false !== mb_strpos( $t_warn( $r ), $t_leg ) && $new === $t_jd( $t_jid ) ? true : $r['text'] . ' 讀回 ' . $t_jd( $t_jid );
		}
	);
	$t_try(
		'[13] product-update 改描述（保留原本的 jet_engine）：寫入成功、回舊短代碼警告、讀回一致',
		static function () use ( $t_call, $t_je, $t_leg, $t_jh, $t_jd, $t_warn, &$t_jid ) {
			$new = '<p>舊描述（product-update）</p>' . $t_je;
			$r   = $t_call( 'product-update', [ 'product_id' => $t_jid, 'expected_hash' => $t_jh( $t_jid ), 'description' => $new ] );
			return ! $r['error'] && false !== mb_strpos( $t_warn( $r ), $t_leg ) && $new === $t_jd( $t_jid ) ? true : $r['text'] . ' 讀回 ' . $t_jd( $t_jid );
		}
	);
	$t_try(
		'[13] products-import 更新列改描述（保留原本的 jet_engine）：沒先預覽、自動執行 updated，執行列 warnings 有舊短代碼警告（一次）、讀回一致；預覽的 notes 也有',
		static function () use ( $t_call, $t_row, $t_je, $t_leg, $t_jh, $t_jd, &$t_jid ) {
			$up  = [ 'match_by' => 'id', 'on_existing' => 'update' ];
			$new = '<p>舊描述（批次）</p>' . $t_je;
			// 先直接執行（這一列之前沒有呼叫過預覽）。
			$x   = $t_call( 'products-import', $up + [ 'rows' => [ [ 'product_id' => $t_jid, 'expected_hash' => $t_jh( $t_jid ), 'description' => $new ] ] ] );
			$res = $t_row( $x, 1 );
			$w   = implode( ' ', (array) ( $res['warnings'] ?? [] ) );
			$ok  = ! $x['error'] && 'updated' === ( $res['result'] ?? '' ) && [ 'update' ] === ( $res['written'] ?? [] ) && 1 === substr_count( $w, $t_leg ) && $new === $t_jd( $t_jid );
			// 再預覽另一次修改：notes 也要有。
			$pv  = $t_call( 'products-import-preview', $up + [ 'rows' => [ [ 'product_id' => $t_jid, 'expected_hash' => $t_jh( $t_jid ), 'description' => '<p>舊描述（批次預覽）</p>' . $t_je ] ] ] );
			$n   = implode( ' ', (array) ( $t_row( $pv, 1 )['notes'] ?? [] ) );
			return $ok && false !== mb_strpos( $n, $t_leg ) ? true : 'warnings ' . $w . ' / notes ' . $n . ' / ' . $x['text'];
		}
	);
	$t_try(
		'[13] 多加一個新的 jet_engine：product-content-update 回 ys_mcp_data_shortcode、products-import 整批不執行，描述都沒變',
		static function () use ( $t_call, $t_je, $t_jh, $t_jd, &$t_jid ) {
			$before = $t_jd( $t_jid );
			$a      = $t_call( 'product-content-update', [ 'product_id' => $t_jid, 'expected_hash' => $t_jh( $t_jid ), 'description' => '<p>多一個</p>' . $t_je . $t_je ] );
			$other  = '[jet_engine component="option" field="y"]';
			$b      = $t_call( 'products-import', [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ [ 'product_id' => $t_jid, 'expected_hash' => $t_jh( $t_jid ), 'description' => '<p>另一個</p>' . $t_je . $other ] ] ] );
			return $a['error'] && 'ys_mcp_data_shortcode' === ( $a['data']['code'] ?? '' ) && $b['error'] && false !== mb_strpos( $b['text'], 'jet_engine' ) && $before === $t_jd( $t_jid )
				? true : $a['text'] . ' / ' . $b['text'];
		}
	);

	/* ═══════ 14. 描述 HTML 經過後台表單往返不能被吃掉；描述讀回看資料庫 ═══════ */
	$t_try(
		'[14] YSCartForm：textarea 照瀏覽器規則當純文字（裡面的 HTML 原樣保留；script、註解裡的字串不影響）',
		static function () {
			$html = '<form id="f"><script>var t = "<textarea>";</script>'
				. '<textarea name="a" id="x"><p>第一段 <strong>粗體</strong></p><p>"引號" &amp; 符號</p>[ys_ec_add_to_cart id="1"]</textarea>'
				. '<!-- <textarea name="c"><p>註解</p></textarea> -->'
				. '<textarea name="b">&lt;p&gt;已轉義&lt;/p&gt;</textarea><input name="d" value="x"></form>';
			$f    = \YangSheep\MCP\Tools\YSCart\YSCartForm::from_html( $html, 'https://example.invalid/wp-admin/admin.php', [ 'has_field' => [ 'a', 'b', 'd' ] ] );
			if ( null === $f ) {
				return '找不到表單';
			}
			$a = (string) $f->value( 'a' );
			$b = (string) $f->value( 'b' );
			return '<p>第一段 <strong>粗體</strong></p><p>"引號" & 符號</p>[ys_ec_add_to_cart id="1"]' === $a && '<p>已轉義</p>' === $b && null === $f->value( 'c' ) && 'x' === (string) $f->value( 'd' )
				? true : (string) wp_json_encode( [ $a, $b, $f->value( 'c' ) ], JSON_UNESCAPED_UNICODE );
		}
	);
	$t_rich = '<p>第一段 <strong>粗體</strong></p><p>第二段 "引號"</p>[ys_ec_add_to_cart id="1"]';
	$t_rid  = 0;
	$t_rbw  = '讀回這些欄位和送出的不同';
	$t_tabs = static function ( int $id ): string {
		$g = YSCartTabTools::product_get( [ 'product_id' => $id ] );
		return is_array( $g ) ? (string) ( $g['baseline'] ?? '' ) : '';
	};
	$t_try(
		'[14] 準備：建一件有頁籤（含 HTML）的草稿商品，描述直接設成含 <p>、<strong>、引號、YS CART 短代碼',
		static function () use ( $t_call, $t_tag, $t_row, $t_rich, $t_jd, &$t_rid ) {
			$r     = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_tag . '-r1', 'title' => $t_tag . ' 段落', 'tabs' => [ 'custom' => [ [ 'title' => '規格', 'content' => '<p>棉 <strong>100%</strong></p>' ] ] ] ] ] ] );
			$t_rid = (int) ( $t_row( $r, 1 )['product_id'] ?? 0 );
			if ( $t_rid <= 0 ) {
				return $r['text'];
			}
			\YangSheep\Ecommerce\Models\YSProduct::update( $t_rid, [ 'description' => $t_rich ] );
			return $t_rich === $t_jd( $t_rid ) ? true : $t_jd( $t_rid );
		}
	);
	$t_try(
		'[14] product-update 只改名稱：描述的 HTML（<p>、<strong>、引號、短代碼）與頁籤都沒被動到',
		static function () use ( $t_call, $t_tag, $t_rich, $t_jh, $t_jd, $t_tabs, &$t_rid ) {
			$tb = $t_tabs( $t_rid );
			$r  = $t_call( 'product-update', [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'title' => $t_tag . ' 段落改名' ] );
			return ! $r['error'] && $t_rich === $t_jd( $t_rid ) && '' !== $tb && $tb === $t_tabs( $t_rid ) ? true : $r['text'] . ' 讀回 ' . $t_jd( $t_rid );
		}
	);
	$t_try(
		'[14] 批次更新列只改短描述：描述 HTML 與頁籤沒被動到、執行列沒有「讀回不同」警告',
		static function () use ( $t_call, $t_row, $t_rich, $t_jh, $t_jd, $t_tabs, $t_rbw, &$t_rid ) {
			$tb  = $t_tabs( $t_rid );
			$x   = $t_call( 'products-import', [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'short_description' => '短描述改過' ] ] ] );
			$res = $t_row( $x, 1 );
			$w   = implode( ' ', (array) ( $res['warnings'] ?? [] ) );
			return ! $x['error'] && 'updated' === ( $res['result'] ?? '' ) && false === mb_strpos( $w, $t_rbw ) && $t_rich === $t_jd( $t_rid ) && $tb === $t_tabs( $t_rid )
				? true : $w . ' / ' . $x['text'] . ' 讀回 ' . $t_jd( $t_rid );
		}
	);
	$t_try(
		'[14] product-update 改描述（<p>、<em>、引號、&amp;、YS CART 短代碼）：readback.verified=true、讀回一致',
		static function () use ( $t_call, $t_jh, $t_jd, &$t_rid ) {
			$new = '<p>改過 <em>斜體</em></p><p>"引號" 與 &amp; 符號</p>[ys_ec_add_to_cart id="1"]';
			$r   = $t_call( 'product-update', [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'description' => $new ] );
			return ! $r['error'] && true === ( $r['data']['readback']['verified'] ?? null ) && $new === $t_jd( $t_rid )
				? true : wp_json_encode( $r['data']['readback'] ?? null, JSON_UNESCAPED_UNICODE ) . ' ' . $r['text'] . ' 讀回 ' . $t_jd( $t_rid );
		}
	);
	$t_try(
		'[14] 批次更新列改描述（<p>、引號、YS CART 短代碼）：執行列沒有「讀回不同」警告、讀回一致',
		static function () use ( $t_call, $t_row, $t_jh, $t_jd, $t_rbw, &$t_rid ) {
			$new = '<p>批次改過</p><p>"引號"</p>[ys_ec_add_to_cart id="1"]';
			$x   = $t_call( 'products-import', [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'description' => $new ] ] ] );
			$w   = implode( ' ', (array) ( $t_row( $x, 1 )['warnings'] ?? [] ) );
			return ! $x['error'] && false === mb_strpos( $w, $t_rbw ) && $new === $t_jd( $t_rid ) ? true : $w . ' / ' . $x['text'] . ' 讀回 ' . $t_jd( $t_rid );
		}
	);
	$t_try(
		'[14] 舊 jet_engine 商品：product-update 改描述 readback.verified=true；批次更新列改描述沒有「讀回不同」警告',
		static function () use ( $t_call, $t_row, $t_je, $t_jh, $t_jd, $t_rbw, &$t_jid ) {
			$a = '<p>舊描述（readback）"引號"</p>' . $t_je;
			$r = $t_call( 'product-update', [ 'product_id' => $t_jid, 'expected_hash' => $t_jh( $t_jid ), 'description' => $a ] );
			$b = '<p>舊描述（批次 readback）</p>' . $t_je;
			$x = $t_call( 'products-import', [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ [ 'product_id' => $t_jid, 'expected_hash' => $t_jh( $t_jid ), 'description' => $b ] ] ] );
			$w = implode( ' ', (array) ( $t_row( $x, 1 )['warnings'] ?? [] ) );
			return ! $r['error'] && true === ( $r['data']['readback']['verified'] ?? null ) && ! $x['error'] && false === mb_strpos( $w, $t_rbw ) && $b === $t_jd( $t_jid )
				? true : wp_json_encode( $r['data']['readback'] ?? null, JSON_UNESCAPED_UNICODE ) . ' / ' . $w . ' / ' . $r['text'];
		}
	);
	$t_try(
		'[14] 真的被 YS CART 改掉（送 kses 會拿掉的自訂標籤）：product-update readback.verified=false 且 differs 有 description；批次執行列有「讀回不同」警告',
		static function () use ( $t_call, $t_row, $t_jh, $t_jd, $t_rbw, &$t_rid ) {
			$r = $t_call( 'product-update', [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'description' => '<p>保留</p><ys-x>自訂標籤</ys-x>' ] );
			$x = $t_call( 'products-import', [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'description' => '<p>保留二</p><ys-x>自訂標籤二</ys-x>' ] ] ] );
			$w = implode( ' ', (array) ( $t_row( $x, 1 )['warnings'] ?? [] ) );
			return ! $r['error'] && false === ( $r['data']['readback']['verified'] ?? null ) && in_array( 'description', (array) ( $r['data']['readback']['differs'] ?? [] ), true )
				&& ! $x['error'] && false !== mb_strpos( $w, $t_rbw ) && false === strpos( $t_jd( $t_rid ), '<ys-x>' )
				? true : wp_json_encode( $r['data']['readback'] ?? null, JSON_UNESCAPED_UNICODE ) . ' / ' . $w . ' / ' . $r['text'] . ' / ' . $x['text'] . ' 讀回 ' . $t_jd( $t_rid );
		}
	);

	/* ═══════ 15. 拆開寫法的短代碼照擋、[[…]] 不再豁免、&#91; 拒收、&#x5B; 照收；舊短描述有 jet_engine 的商品照常修改 ═══════ */
	$t_split = '[jet<x></x>_engine component=meta_field post_id=1 field=x]';
	$t_code  = static fn( array $r ): string => (string) ( $r['data']['code'] ?? '' );
	$t_short = static fn( int $id ): string => (string) ( YSCartProductTools::fresh_product( $id )->short_description ?? '' );
	$t_try(
		'[15] 名稱用標籤拆開的 jet_engine：描述、短描述（product-content-update）、頁籤（product-tabs-update）都回 ys_mcp_data_shortcode，內容沒變',
		static function () use ( $t_call, $t_split, $t_jh, $t_jd, $t_tabs, $t_code, $t_short, &$t_rid ) {
			$d0    = $t_jd( $t_rid );
			$s0    = $t_short( $t_rid );
			$tb    = $t_tabs( $t_rid );
			$a     = $t_call( 'product-content-update', [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'description' => '<p>拆開</p>' . $t_split ] );
			$b     = $t_call( 'product-content-update', [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'short_description' => '拆開 ' . $t_split ] );
			$c     = $t_call( 'product-tabs-update', [ 'product_id' => $t_rid, 'expected_baseline' => $tb, 'custom' => [ [ 'title' => '規格', 'content' => '<p>拆開</p>' . $t_split ] ] ] );
			$codes = [ $t_code( $a ), $t_code( $b ), $t_code( $c ) ];
			return [ 'ys_mcp_data_shortcode', 'ys_mcp_data_shortcode', 'ys_mcp_data_shortcode' ] === $codes && $d0 === $t_jd( $t_rid ) && $s0 === $t_short( $t_rid ) && $tb === $t_tabs( $t_rid )
				? true : implode( ',', $codes ) . ' / ' . $a['text'] . ' / ' . $b['text'] . ' / ' . $c['text'];
		}
	);
	$t_try(
		'[15] 短描述寫 [jet%5F_engine …]（%xx 拆開）：product-content-update 回 ys_mcp_data_shortcode、短描述沒變',
		static function () use ( $t_call, $t_jh, $t_code, $t_short, &$t_rid ) {
			$s0 = $t_short( $t_rid );
			$r  = $t_call( 'product-content-update', [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'short_description' => '編碼 [jet%5F_engine component=meta_field post_id=1 field=x]' ] );
			return 'ys_mcp_data_shortcode' === $t_code( $r ) && $s0 === $t_short( $t_rid ) ? true : $r['text'];
		}
	);
	$t_try(
		'[15] &#91;jet_engine …]（十進位實體，換回括號就是短代碼）：描述回 ys_mcp_data_shortcode、描述沒變',
		static function () use ( $t_call, $t_jh, $t_jd, $t_code, &$t_rid ) {
			$d0 = $t_jd( $t_rid );
			$r  = $t_call( 'product-content-update', [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'description' => '<p>十進位</p>&#91;jet_engine component=meta_field post_id=1 field=x]' ] );
			return 'ys_mcp_data_shortcode' === $t_code( $r ) && $d0 === $t_jd( $t_rid ) ? true : $t_code( $r ) . ' / ' . $r['text'] . ' 讀回 ' . $t_jd( $t_rid );
		}
	);
	$t_try(
		'[15] [[jet_engine …]] 不再豁免：描述回 ys_mcp_data_shortcode；&#x5B;jet_engine …]（十六進位實體）照收（寫入成功、讀回只差寫法、沒有能執行的 [jet_engine）',
		static function () use ( $t_call, $t_jh, $t_jd, $t_code, &$t_rid ) {
			$a   = $t_call( 'product-content-update', [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'description' => '<p>兩層</p>[[jet_engine component="meta_field" post_id="1" field="x"]]' ] );
			$new = '<p>照字面</p>&#x5B;jet_engine component="meta_field" post_id="1" field="x"]';
			$b   = $t_call( 'product-content-update', [ 'product_id' => $t_rid, 'expected_hash' => $t_jh( $t_rid ), 'description' => $new ] );
			$d   = $t_jd( $t_rid );
			return 'ys_mcp_data_shortcode' === $t_code( $a ) && ! $b['error'] && \YangSheep\MCP\Security\YSHtmlEquivalence::same( $new, $d ) && false === stripos( $d, '[jet_engine' )
				? true : $a['text'] . ' / ' . $b['text'] . ' 讀回 ' . $d;
		}
	);
	$t_sid = 0;
	$t_jes = '舊短描述 [jet_engine component="meta_field" post_id="1" field="x"]';
	$t_try(
		'[15] 準備：草稿商品的短描述直接用 YS CART 設成含 jet_engine（模擬原本就有）',
		static function () use ( $t_call, $t_tag, $t_row, $t_jes, $t_short, &$t_sid ) {
			$r     = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_tag . '-s5', 'title' => $t_tag . ' 舊短描述' ] ] ] );
			$t_sid = (int) ( $t_row( $r, 1 )['product_id'] ?? 0 );
			if ( $t_sid <= 0 ) {
				return $r['text'];
			}
			\YangSheep\Ecommerce\Models\YSProduct::update( $t_sid, [ 'short_description' => $t_jes ] );
			return $t_jes === $t_short( $t_sid ) ? true : $t_short( $t_sid );
		}
	);
	$t_try(
		'[15] 舊短描述有 jet_engine：product-update 改名稱（帶短描述原值）寫入成功、回舊短代碼警告、短描述沒變',
		static function () use ( $t_call, $t_tag, $t_jes, $t_jh, $t_leg, $t_warn, $t_short, &$t_sid ) {
			$title = $t_tag . ' 舊短描述改名';
			$r     = $t_call( 'product-update', [ 'product_id' => $t_sid, 'expected_hash' => $t_jh( $t_sid ), 'title' => $title, 'short_description' => $t_jes ] );
			$p     = YSCartProductTools::fresh_product( $t_sid );
			return ! $r['error'] && false !== mb_strpos( $t_warn( $r ), $t_leg ) && $t_jes === $t_short( $t_sid ) && $title === (string) ( $p->title ?? '' )
				? true : $r['text'] . ' 讀回 ' . $t_short( $t_sid );
		}
	);
	$t_try(
		'[15] 舊短描述有 jet_engine：批次上架重匯同樣短描述，預覽 notes 與執行列 warnings 都有舊短代碼警告、updated、短描述沒變',
		static function () use ( $t_call, $t_row, $t_jes, $t_jh, $t_leg, $t_short, &$t_sid ) {
			$up  = [ 'match_by' => 'id', 'on_existing' => 'update' ];
			$pv  = $t_call( 'products-import-preview', $up + [ 'rows' => [ [ 'product_id' => $t_sid, 'expected_hash' => $t_jh( $t_sid ), 'short_description' => $t_jes ] ] ] );
			$n   = implode( ' ', (array) ( $t_row( $pv, 1 )['notes'] ?? [] ) );
			$x   = $t_call( 'products-import', $up + [ 'rows' => [ [ 'product_id' => $t_sid, 'expected_hash' => $t_jh( $t_sid ), 'short_description' => $t_jes ] ] ] );
			$res = $t_row( $x, 1 );
			$w   = implode( ' ', (array) ( $res['warnings'] ?? [] ) );
			return false !== mb_strpos( $n, $t_leg ) && ! $x['error'] && 'updated' === ( $res['result'] ?? '' ) && false !== mb_strpos( $w, $t_leg ) && $t_jes === $t_short( $t_sid )
				? true : $n . ' / ' . $w . ' / ' . $x['text'];
		}
	);

	/* ═══════ 16. 後台表單讀不到就拒收、不送出；修改時帶的舊值和表單欄位名對得上 ═══════ */
	$t_unread = '讀不到';
	$t_form_c = \YangSheep\MCP\Tools\YSCart\YSCartForm::class;
	$t_try(
		'[16] YSCartForm：textarea 前處理的正則跑不完（pcre.backtrack_limit 調小）回 ys_mcp_yscart_form_unreadable，不退回會拆掉 HTML 的解析；上限正常時照讀',
		static function () use ( $t_unread, $t_form_c ) {
			$body = '<p>' . str_repeat( '段', 4000 ) . ' <strong>粗</strong></p>';
			$html = '<form id="f"><textarea name="a">' . $body . '</textarea><input name="d" value="x"></form>';
			$lim  = (string) ini_get( 'pcre.backtrack_limit' );
			$jit  = (string) ini_get( 'pcre.jit' );
			ini_set( 'pcre.backtrack_limit', '100' );
			ini_set( 'pcre.jit', '0' );
			try {
				$f = $t_form_c::from_html( $html, 'https://example.invalid/wp-admin/admin.php', [ 'has_field' => [ 'a', 'd' ] ] );
			} finally {
				ini_set( 'pcre.backtrack_limit', $lim );
				ini_set( 'pcre.jit', $jit );
			}
			$ok = $t_form_c::from_html( $html, 'https://example.invalid/wp-admin/admin.php', [ 'has_field' => [ 'a', 'd' ] ] );
			return is_wp_error( $f ) && 'ys_mcp_yscart_form_unreadable' === $f->get_error_code() && false !== mb_strpos( $f->get_error_message(), $t_unread )
				&& $ok instanceof $t_form_c && $body === (string) $ok->value( 'a' )
				? true : '上限 100：' . ( is_wp_error( $f ) ? $f->get_error_code() : ( is_object( $f ) ? 'textarea 讀成 ' . mb_substr( (string) $f->value( 'a' ), -30 ) : gettype( $f ) ) );
		}
	);
	$t_uid  = 0;
	$t_useo = '[jet_engine component="meta_field" post_id="1" field="x"]';
	$t_uog  = 'OG [jet_engine component="meta_field" post_id="1" field="y"]';
	$t_try(
		'[16] 準備：草稿商品的描述設成含 HTML、SEO 標題與 OG 描述直接設成含 jet_engine（模擬原本就有）',
		static function () use ( $t_call, $t_tag, $t_row, $t_rich, $t_jd, $t_useo, $t_uog, &$t_uid ) {
			$r     = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_tag . '-u1', 'title' => $t_tag . ' 讀不到' ] ] ] );
			$t_uid = (int) ( $t_row( $r, 1 )['product_id'] ?? 0 );
			if ( $t_uid <= 0 ) {
				return $r['text'];
			}
			\YangSheep\Ecommerce\Models\YSProduct::update( $t_uid, [ 'description' => $t_rich, 'seo_title' => $t_useo, 'og_description' => $t_uog ] );
			$p = YSCartProductTools::fresh_product( $t_uid );
			return $t_rich === $t_jd( $t_uid ) && $t_useo === (string) ( $p->seo_title ?? '' ) && $t_uog === (string) ( $p->og_description ?? '' ) ? true : (string) wp_json_encode( $p, JSON_UNESCAPED_UNICODE );
		}
	);
	$t_try(
		'[16] 修改時帶的舊值：短描述、SEO、OG 照同名欄位；category_ids[] 解 JSON、robots_directives[] 拆逗號；白名單與具名參數的每個表單欄位在站上 YS CART 的商品資料列都對得到',
		static function () use ( &$t_uid ) {
			$m = new \ReflectionMethod( YSCartProductTools::class, 'before_values' );
			$m->setAccessible( true );
			$o    = (object) [ 'title' => 'T', 'short_description' => 'S', 'seo_title' => 'ST', 'seo_description' => 'SD', 'og_title' => 'OT', 'og_description' => 'OD', 'og_image_url' => 'https://example.invalid/a.png', 'category_ids' => '[3,5]', 'robots_directives' => 'noindex,nofollow', 'sku' => 'K', 'is_featured' => '1' ];
			$want = [ 'title' => 'T', 'short_description' => 'S', 'seo_title' => 'ST', 'seo_description' => 'SD', 'og_title' => 'OT', 'og_description' => 'OD', 'og_image_url' => 'https://example.invalid/a.png', 'category_ids[]' => [ '3', '5' ], 'robots_directives[]' => [ 'noindex', 'nofollow' ], 'sku' => 'K', 'is_featured' => '1' ];
			$got  = $m->invoke( null, $o, array_keys( $want ) );
			$none = $m->invoke( null, (object) [ 'category_ids' => null, 'robots_directives' => null ], [ 'category_ids[]', 'robots_directives[]' ] );
			// 站上 YS CART 的商品資料列：表單欄位名（去掉 []）都要是資料列的欄位，對不到舊值就變 null。
			$p      = YSCartProductTools::fresh_product( $t_uid );
			$typed  = ( new \ReflectionClassConstant( YSCartProductTools::class, 'TYPED' ) )->getValue();
			$miss   = [];
			foreach ( array_unique( array_merge( YSCartProductTools::UPDATE_FIELDS, array_values( $typed ), [ 'stock_qty' ] ) ) as $field ) {
				if ( ! is_object( $p ) || ! property_exists( $p, preg_replace( '/\[\]$/', '', $field ) ) ) {
					$miss[] = $field;
				}
			}
			return $want === $got && [ 'category_ids[]' => [], 'robots_directives[]' => [] ] === $none && [] === $miss
				? true : (string) wp_json_encode( [ 'got' => $got, 'none' => $none, 'miss' => $miss ], JSON_UNESCAPED_UNICODE );
		}
	);
	$t_try(
		'[16] SEO 標題、OG 描述原本就有 jet_engine：product-update 改名稱（帶原值）寫入成功、回舊短代碼警告、SEO 沒變；SEO 描述新寫 jet_engine 照擋',
		static function () use ( $t_call, $t_tag, $t_jh, $t_leg, $t_warn, $t_code, $t_useo, $t_uog, &$t_uid ) {
			$title = $t_tag . ' 讀不到改名';
			$r     = $t_call( 'product-update', [ 'product_id' => $t_uid, 'expected_hash' => $t_jh( $t_uid ), 'title' => $title, 'seo_title' => $t_useo, 'og_description' => $t_uog ] );
			$p     = YSCartProductTools::fresh_product( $t_uid );
			$n     = $t_call( 'product-update', [ 'product_id' => $t_uid, 'expected_hash' => $t_jh( $t_uid ), 'seo_description' => '新 [jet_engine component="meta_field" post_id="1" field="z"]' ] );
			$q     = YSCartProductTools::fresh_product( $t_uid );
			return ! $r['error'] && false !== mb_strpos( $t_warn( $r ), $t_leg ) && $title === (string) ( $p->title ?? '' ) && $t_useo === (string) ( $p->seo_title ?? '' ) && $t_uog === (string) ( $p->og_description ?? '' )
				&& $n['error'] && 'ys_mcp_data_shortcode' === $t_code( $n ) && '' === (string) ( $q->seo_description ?? '' )
				? true : $r['text'] . ' / ' . $n['text'];
		}
	);
	$t_try(
		'[16] 後台商品頁讀不到（頁面多一個解析上限內跑不完的 textarea）：product-update 與批次更新列都拒收、說讀不到表單、沒有送出，描述 HTML 與名稱都沒變',
		static function () use ( $t_call, $t_tag, $t_row, $t_jh, $t_jd, $t_unread, &$t_uid ) {
			$posts = 0;
			$lim   = (string) ini_get( 'pcre.backtrack_limit' );
			$jit   = (string) ini_get( 'pcre.jit' );
			$pad   = static function ( $response, $args, $url ) {
				if ( is_array( $response ) && 'GET' === strtoupper( (string) ( $args['method'] ?? 'GET' ) ) && false !== strpos( (string) $url, 'page=ys-ec-products' ) ) {
					$response['body'] = (string) $response['body'] . '<textarea name="ysmcp03_pad">' . str_repeat( 'x', 300000 ) . '</textarea>';
					ini_set( 'pcre.backtrack_limit', '100000' );
					ini_set( 'pcre.jit', '0' );
				}
				return $response;
			};
			$count = static function ( $pre, $args, $url ) use ( &$posts ) {
				if ( 'POST' === strtoupper( (string) ( $args['method'] ?? '' ) ) && false !== strpos( (string) $url, '/wp-admin/' ) ) {
					++$posts;
				}
				return $pre;
			};
			$d0 = $t_jd( $t_uid );
			$n0 = (string) ( YSCartProductTools::fresh_product( $t_uid )->title ?? '' );
			add_filter( 'http_response', $pad, 10, 3 );
			add_filter( 'pre_http_request', $count, 5, 3 );
			try {
				$u = $t_call( 'product-update', [ 'product_id' => $t_uid, 'expected_hash' => $t_jh( $t_uid ), 'title' => $t_tag . ' 不該寫入' ] );
				ini_set( 'pcre.backtrack_limit', $lim );
				ini_set( 'pcre.jit', $jit );
				$x = $t_call( 'products-import', [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ [ 'product_id' => $t_uid, 'expected_hash' => $t_jh( $t_uid ), 'title' => $t_tag . ' 不該寫入批次' ] ] ] );
			} finally {
				remove_filter( 'http_response', $pad, 10 );
				remove_filter( 'pre_http_request', $count, 5 );
				ini_set( 'pcre.backtrack_limit', $lim );
				ini_set( 'pcre.jit', $jit );
			}
			$res = $t_row( $x, 1 );
			$xe  = $x['error'] ? $x['text'] : (string) ( $res['error'] ?? '' );
			return $u['error'] && 'ys_mcp_yscart_form_unreadable' === (string) ( $u['data']['code'] ?? '' ) && false !== mb_strpos( $u['text'], $t_unread )
				&& false !== mb_strpos( $xe, $t_unread ) && 'updated' !== ( $res['result'] ?? '' )
				&& 0 === $posts && false !== strpos( $d0, '<strong>' ) && $d0 === $t_jd( $t_uid ) && $n0 === (string) ( YSCartProductTools::fresh_product( $t_uid )->title ?? '' )
				? true : 'POST ' . $posts . ' / ' . $u['text'] . ' / ' . $xe . ' / ' . ( $res['result'] ?? '' ) . ' 讀回 ' . mb_substr( $t_jd( $t_uid ), 0, 60 );
		}
	);

	/* ═══════ 17. 單件與批次頁籤寫入讀回一致（對站上現在這版 YS CART 的後台表單） ═══════ */
	$t_tabchk = static function ( int $id, array $titles, bool $desc, string $gmode ) use ( $t_form, &$t_gid ): string {
		$g    = YSCartTabTools::product_get( [ 'product_id' => $id ] );
		$page = $t_form( YSCartProductTools::edit_path( $id ), YSCartProductTools::MATCH );
		if ( is_wp_error( $g ) || is_wp_error( $page ) ) {
			return '讀不到：' . ( is_wp_error( $g ) ? $g->get_error_message() : $page->get_error_message() );
		}
		$gm = array_column( (array) $g['globals'], null, 'id' )[ $t_gid ] ?? [];
		$ok = $titles === array_column( (array) $g['custom'], 'title' ) && $desc === $g['description_active'] && $gmode === ( $gm['mode'] ?? '' )
			&& hash_equals( (string) $g['baseline'], (string) $page['form']->value( 'ys_ec_tabs_baseline' ) );
		return $ok ? '' : '讀回 ' . wp_json_encode( [ array_column( (array) $g['custom'], 'title' ), $g['description_active'], $gm['mode'] ?? null ], JSON_UNESCAPED_UNICODE ) . '；表單 baseline ' . (string) $page['form']->value( 'ys_ec_tabs_baseline' ) . '；讀回 ' . (string) $g['baseline'];
	};
	$t_try(
		'[17] 單件頁籤寫入（product-tabs-update：兩個自訂頁籤含 HTML、一個關閉；測試全域頁籤隱藏；描述關）：寫入成功、verified=true、讀回照送出、HTML 保留、baseline＝後台編輯頁表單',
		static function () use ( $t_call, $t_tabchk, &$t_uid, &$t_gid ) {
			$g0 = YSCartTabTools::product_get( [ 'product_id' => $t_uid ] );
			if ( is_wp_error( $g0 ) ) {
				return $g0->get_error_message();
			}
			$html = '<p>長 <strong>30</strong> 公分</p>';
			$r    = $t_call(
				'product-tabs-update',
				[
					'product_id'         => $t_uid,
					'expected_baseline'  => (string) $g0['baseline'],
					'custom'             => [ [ 'title' => '尺寸', 'content' => $html ], [ 'title' => '保養', 'content' => '<p>手洗</p>', 'active' => false ] ],
					'globals'            => [ (string) $t_gid => [ 'mode' => 'hide' ] ],
					'description_active' => false,
				]
			);
			$why = $t_tabchk( $t_uid, [ '尺寸', '保養' ], false, 'hide' );
			$g1  = YSCartTabTools::product_get( [ 'product_id' => $t_uid ] );
			$c   = is_array( $g1 ) ? (array) $g1['custom'] : [];
			return ! $r['error'] && true === ( $r['data']['verified'] ?? null ) && '' === $why && (string) ( $r['data']['baseline'] ?? '' ) === (string) ( $g1['baseline'] ?? '-' )
				&& \YangSheep\MCP\Security\YSHtmlEquivalence::same( $html, (string) ( $c[0]['content'] ?? '' ) ) && true === ( $c[0]['active'] ?? null ) && false === ( $c[1]['active'] ?? null )
				? true : $r['text'] . ' / ' . $why;
		}
	);
	$t_try(
		'[17] 批次頁籤寫入（products-import 更新列：自訂頁籤換一組、全域頁籤改回顯示、描述開）：updated、tabs_verified=true、讀回照送出、baseline＝後台編輯頁表單',
		static function () use ( $t_call, $t_row, $t_jh, $t_tabchk, &$t_uid, &$t_gid ) {
			$g0  = YSCartTabTools::product_get( [ 'product_id' => $t_uid ] );
			$x   = $t_call(
				'products-import',
				[
					'match_by'    => 'id',
					'on_existing' => 'update',
					'rows'        => [
						[
							'product_id'    => $t_uid,
							'expected_hash' => $t_jh( $t_uid ),
							'tabs'          => [
								'custom'             => [ [ 'title' => '材質', 'content' => '<p>棉 <em>100%</em></p>' ] ],
								'globals'            => [ (string) $t_gid => [ 'mode' => 'show' ] ],
								'description_active' => true,
								'expected_baseline'  => is_array( $g0 ) ? (string) $g0['baseline'] : '',
							],
						],
					],
				]
			);
			$row = $t_row( $x, 1 );
			$why = $t_tabchk( $t_uid, [ '材質' ], true, 'show' );
			return ! $x['error'] && 'updated' === ( $row['result'] ?? '' ) && true === ( $row['tabs_verified'] ?? null ) && '' === $why
				? true : $x['text'] . ' / ' . $why;
		}
	);

	/* ═══════ 18. YS CART 停在半路（沒有 updated=1）：可能已寫入，先讀回再檢查，不當成拒絕（1.4.0 複審 D2 L5-7、L5-2、A-3） ═══════ */
	$t_MARK   = 'YSMCP03MARK';
	$t_SC     = '[jet_engine component=meta_field post_id=1 field=ysmcp03_test]';
	$t_halt_t = '商品已儲存，但頁籤的寫入結果還不確定，已停止後面的處理。請不要直接再送一次；請從「商品」→「所有商品」重新打開這件商品，核對頁籤後再決定。（ysmcp03 模擬）';
	$t_halt_u = '商品資料提交結果待確認，已停止本次處理，請勿重複送出。（ysmcp03 模擬）';
	$t_halt_v = '商品已儲存，但規格的寫入結果還不確定，已停止後面的處理。請不要直接再送一次。（ysmcp03 模擬）';
	// 存完改寫：只動這一輪的測試商品（SKU 有標記）描述、短描述裡的記號。
	$t_inject = static function () use ( &$t_sim, $wpdb, $t_p, $t_tag, $t_MARK, $t_SC ): void {
		$lk             = '%' . $wpdb->esc_like( $t_MARK ) . '%';
		$t_sim['hits'] += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t_p}ys_ec_products SET description = REPLACE(description, %s, %s), short_description = REPLACE(short_description, %s, %s) WHERE ( description LIKE %s OR short_description LIKE %s ) AND sku LIKE %s", $t_MARK, $t_SC, $t_MARK, $t_SC, $lk, $lk, $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore
		// 商品頁籤內容也一樣（只動這一輪測試商品的頁籤）。
		$t_sim['hits'] += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t_p}ys_ec_product_tabs t INNER JOIN {$t_p}ys_ec_products p ON p.id = t.product_id SET t.tab_content = REPLACE(t.tab_content, %s, %s) WHERE t.tab_content LIKE %s AND p.sku LIKE %s", $t_MARK, $t_SC, $lk, $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore
	};
	add_action(
		'ys_ec_product_saved',
		static function () use ( &$t_sim, $t_inject ): void {
			if ( $t_sim['on'] && $t_sim['inject'] ) {
				$t_inject();
			}
		},
		999,
		0
	);
	// 全站頁籤存完改寫：只動內容或標題含記號的列（只有這一組自己新增的列有）。
	$t_gcols = [];
	foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$t_p}ys_ec_global_tabs`" ) as $c ) { // phpcs:ignore
		if ( 1 === preg_match( '/char|text/i', (string) $c->Type ) ) {
			$t_gcols[] = (string) $c->Field;
		}
	}
	$t_inject_g = static function () use ( &$t_sim, $wpdb, $t_p, $t_gcols, $t_MARK, $t_SC ): void {
		$lk = '%' . $wpdb->esc_like( $t_MARK ) . '%';
		foreach ( $t_gcols as $col ) {
			$t_sim['hits'] += (int) $wpdb->query( $wpdb->prepare( "UPDATE `{$t_p}ys_ec_global_tabs` SET `{$col}` = REPLACE(`{$col}`, %s, %s) WHERE `{$col}` LIKE %s", $t_MARK, $t_SC, $lk ) ); // phpcs:ignore
		}
	};
	$t_own = static fn( string $url ): bool => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) && false === strpos( $url, 'wp-login.php' ) && false === strpos( $url, 'admin-ajax.php' );
	// 送出前就斷線（neterr_pre：請求沒有送到 YS CART）。
	$t_pre = static function ( $pre, $a, $url ) use ( &$t_sim, $t_own ) {
		if ( false !== $pre || ! $t_sim['on'] || 'neterr_pre' !== $t_sim['mode'] || 'POST' !== strtoupper( (string) ( $a['method'] ?? 'GET' ) ) || ! $t_own( (string) $url ) ) {
			return $pre;
		}
		$t_sim['mode'] = 'done';
		++$t_sim['rewrote'];
		return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect（ysmcp03 模擬，沒有送出）' );
	};
	add_filter( 'pre_http_request', $t_pre, 20, 3 );
	// 後台表單送出的回應：halt＝換成 YS CART 的停止提示（HTTP 200、不轉址）；children＝換成子項目沒存好的導回（不帶 updated）；
	// neterr＝送到了、YS CART 也寫了，但回應變成連線錯誤；noread＝送出之後前 breaks 次讀表單（load_form）讀到沒有表單的頁面。
	$t_resp = static function ( $response, $a, $url ) use ( &$t_sim, $t_inject, $t_inject_g, $t_own, $wpdb, $t_p ) {
		if ( ! $t_sim['on'] || ! is_array( $response ) || ! $t_own( (string) $url ) ) {
			return $response;
		}
		$method = strtoupper( (string) ( $a['method'] ?? 'GET' ) );
		if ( 'GET' === $method ) {
			if ( 'noread' === $t_sim['mode'] && $t_sim['posted'] && $t_sim['breaks'] > 0 && in_array( 'load_form', array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ), 'function' ), true ) ) { // phpcs:ignore
				--$t_sim['breaks'];
				++$t_sim['rewrote'];
				$response['body'] = '<!DOCTYPE html><html><head><title>x</title></head><body class="wp-admin"><div class="wrap"><p>ysmcp03 模擬：這次讀不到表單</p></div></body></html>';
			}
			return $response;
		}
		if ( 'POST' !== $method ) {
			return $response;
		}
		if ( $t_sim['inject'] ) {
			$t_inject();
			$t_inject_g();
		}
		$t_sim['posted'] = true;
		if ( 'neterr' === $t_sim['mode'] ) {
			$t_sim['mode'] = 'done';
			++$t_sim['rewrote'];
			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out（ysmcp03 模擬）' );
		}
		if ( 'halt' === $t_sim['mode'] ) {
			$response['response'] = [ 'code' => 200, 'message' => 'OK' ];
			$response['headers']  = [];
			$response['body']     = '<!DOCTYPE html><html><head><title>x</title></head><body class="wp-admin"><div class="wrap"><div class="notice notice-error"><p>' . esc_html( $t_sim['text'] ) . '</p></div></div></body></html>';
		} elseif ( 'children' === $t_sim['mode'] ) {
			// 新增時導回帶的 id：給了 sku 就用 YS CART 這次存下的那件（送出後才出現、比送出前最大 ID 大）。
			$cid = (int) $t_sim['id'];
			if ( $cid <= 0 && '' !== $t_sim['sku'] ) {
				$cid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t_p}ys_ec_products WHERE sku = %s ORDER BY id DESC LIMIT 1", $t_sim['sku'] ) ); // phpcs:ignore
			}
			$t_sim['cid']         = $cid;
			$response['response'] = [ 'code' => 302, 'message' => 'Found' ];
			$response['headers']  = [ 'location' => admin_url( 'admin.php?page=ys-ec-products&action=edit&id=' . $cid . '&ys_ec_children_failed=attributes' ) ];
			$response['body']     = '';
		} else {
			return $response;
		}
		$t_sim['mode'] = 'done';
		++$t_sim['rewrote'];
		return $response;
	};
	add_filter( 'http_response', $t_resp, 10, 3 );
	$t_arm = static function ( bool $inject, string $mode, string $text = '', int $id = 0, int $breaks = 0, string $sku = '' ) use ( &$t_sim ): void {
		$t_sim = [ 'on' => true, 'inject' => $inject, 'mode' => $mode, 'text' => $text, 'id' => $id, 'hits' => 0, 'rewrote' => 0, 'posted' => false, 'breaks' => $breaks, 'sku' => $sku, 'cid' => 0 ];
	};
	$t_disarm = static function () use ( &$t_sim ): array {
		$was         = $t_sim;
		$t_sim['on'] = false;
		return $was;
	};
	// 還原（undo_saved）讀商品那一刻先改資料表：模擬存完之後別人同時改了描述。
	$t_racef = static function ( $sql ) use ( &$t_race, $wpdb, $t_p ) {
		if ( '' === $t_race['mode'] || $t_race['busy'] || $t_race['did'] || $t_race['id'] <= 0 ) {
			return $sql;
		}
		if ( 1 !== preg_match( '/^\s*SELECT \* FROM `?' . preg_quote( $t_p . 'ys_ec_products', '/' ) . '`? WHERE id = ' . (int) $t_race['id'] . '\s*$/i', (string) $sql ) ) {
			return $sql;
		}
		if ( ! in_array( 'undo_saved', array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ), 'function' ), true ) ) { // phpcs:ignore
			return $sql;
		}
		$t_race['busy'] = true;
		$wpdb->query( $wpdb->prepare( "UPDATE {$t_p}ys_ec_products SET description = %s WHERE id = %d", $t_race['value'], $t_race['id'] ) ); // phpcs:ignore
		$t_race['did']  = true;
		$t_race['busy'] = false;
		return $sql;
	};
	add_filter( 'query', $t_racef );
	$t_code = static fn( array $r ): string => (string) ( $r['data']['code'] ?? '' );
	$t_hd   = '<p>原始描述 ysmcp03</p>';
	$t_hid  = 0;
	$t_hset = static function () use ( $t_call, $t_jh, $t_jd, $t_hd, &$t_hid ): bool {
		if ( $t_hd !== $t_jd( $t_hid ) ) {
			$t_call( 'product-content-update', [ 'product_id' => $t_hid, 'expected_hash' => $t_jh( $t_hid ), 'description' => $t_hd ] );
		}
		return $t_hd === $t_jd( $t_hid );
	};
	$t_try(
		'[18] YSCartFormOps::failure：danger 提示說可能已寫入、提交結果待確認 → ys_mcp_yscart_uncertain；明說沒存、狀態待確認（沒處理）→ write_refused；只有 warning → 不算失敗',
		static function () {
			$n     = static fn( string $tone, string $text ): array => [ [ 'tone' => $tone, 'text' => $text ] ];
			$all   = [
				YSCartFormOps::failure( $n( 'danger', '未能確認儲存，可能已寫入。請先檢視活動，勿重複提交。' ), '修改活動' ),
				YSCartFormOps::failure( $n( 'danger', '商品資料提交結果待確認，已停止本次處理，請勿重複送出。' ), '修改商品' ),
				YSCartFormOps::failure( $n( 'danger', '無法確認這張優惠券的狀態，這次沒有儲存。' ), '修改優惠券' ),
				YSCartFormOps::failure( $n( 'danger', '商品資料狀態待確認，已停止本次處理。' ), '修改商品' ),
				YSCartFormOps::failure( $n( 'warning', '無法確認頁籤設定有沒有存好，可能已經寫入。' ), '修改全站頁籤' ),
			];
			$codes = array_map( static fn( $e ) => is_wp_error( $e ) ? $e->get_error_code() : null, $all );
			return [ 'ys_mcp_yscart_uncertain', 'ys_mcp_yscart_uncertain', 'ys_mcp_yscart_write_refused', 'ys_mcp_yscart_write_refused', null ] === $codes
				&& false !== mb_strpos( $all[0]->get_error_message(), '不要直接再送' ) ? true : wp_json_encode( $codes );
		}
	);
	$t_try(
		'[18] YSCartProductTools::form_halt：子項目沒存好、「商品已儲存，但…」→ 主欄位已存（帶哪部分）；「提交結果待確認」→ 不確定；一般拒絕、「狀態待確認」→ 不算',
		static function () {
			$h   = static fn( array $q, string $text ) => YSCartProductTools::form_halt( [ 'query' => $q, 'notices' => '' === $text ? [] : [ [ 'tone' => 'danger', 'text' => $text ] ] ] );
			$all = [
				$h( [ 'ys_ec_children_failed' => 'variants' ], '' ),
				$h( [], '商品已儲存，但頁籤的寫入結果還不確定，已停止後面的處理。' ),
				$h( [], '商品資料提交結果待確認，已停止本次處理，請勿重複送出。' ),
				$h( [], '商品名稱不能空白。' ),
				$h( [], '商品資料狀態待確認，已停止本次處理。' ),
				$h( [], '商品已儲存，但無法載入編輯頁。請先確認該商品，勿重複送出。' ),
			];
			$ok  = is_array( $all[0] ) && true === $all[0]['saved'] && '規格' === $all[0]['part']
				&& is_array( $all[1] ) && true === $all[1]['saved'] && '頁籤' === $all[1]['part']
				&& is_array( $all[2] ) && false === $all[2]['saved']
				&& null === $all[3] && null === $all[4]
				&& is_array( $all[5] ) && true === $all[5]['saved'];
			return $ok ? true : (string) wp_json_encode( $all, JSON_UNESCAPED_UNICODE );
		}
	);
	$t_try(
		'[18] 準備：建一件草稿商品（描述是原值）',
		static function () use ( $t_call, $t_tag, $t_row, $t_jd, $t_hd, &$t_hid, &$t_race ) {
			$r     = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_tag . '-h1', 'title' => $t_tag . ' 停在半路', 'description' => $t_hd ] ] ] );
			$t_hid = (int) ( $t_row( $r, 1 )['product_id'] ?? 0 );
			$t_race['id'] = $t_hid;
			return $t_hid > 0 && $t_hd === $t_jd( $t_hid ) ? true : $r['text'];
		}
	);
	$t_try(
		'[18] L5-7 product-update＋「商品已儲存，但頁籤…還不確定」＋描述存完被改成會讀資料的短代碼：先讀回再檢查、換回；回短代碼錯誤、開頭「已換回寫入前的描述」、讀回是原值',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_jh, $t_jd, $t_code, $t_hd, $t_MARK, $t_halt_t, $t_hset, &$t_hid ) {
			$t_arm( true, 'halt', $t_halt_t );
			$r   = $t_call( 'product-update', [ 'product_id' => $t_hid, 'expected_hash' => $t_jh( $t_hid ), 'description' => '<p>H1 ' . $t_MARK . '</p>' ] );
			$s   = $t_disarm();
			$now = $t_jd( $t_hid );
			$ok  = 1 === $s['rewrote'] && $s['hits'] > 0 && 'ys_mcp_data_shortcode' === $t_code( $r ) && false !== mb_strpos( $r['text'], '已換回寫入前的描述' ) && $t_hd === $now;
			$t_hset();
			return $ok ? true : "改寫回應 {$s['rewrote']}、改寫 {$s['hits']} 列；" . $t_code( $r ) . '：' . $r['text'] . ' / 讀回 ' . $now;
		}
	);
	$t_try(
		'[18] L5-7 product-update＋「商品已儲存，但頁籤…還不確定」（乾淨內容）：回 ys_mcp_yscart_uncertain（不是拒絕），說主欄位已存、頁籤不確定、先 yscart-product-get 重讀不要直接再送；描述讀回是新值',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_jh, $t_jd, $t_code, $t_halt_t, $t_hset, &$t_hid ) {
			$new = '<p>H2 乾淨 ysmcp03</p>';
			$t_arm( false, 'halt', $t_halt_t );
			$r   = $t_call( 'product-update', [ 'product_id' => $t_hid, 'expected_hash' => $t_jh( $t_hid ), 'description' => $new ] );
			$s   = $t_disarm();
			$now = $t_jd( $t_hid );
			$ok  = 1 === $s['rewrote'] && 'ys_mcp_yscart_uncertain' === $t_code( $r ) && $new === $now;
			foreach ( [ '已儲存', '描述', '頁籤', 'yscart-product-get', '不要直接再送' ] as $want ) {
				$ok = $ok && false !== mb_strpos( $r['text'], $want );
			}
			$t_hset();
			return $ok ? true : "改寫回應 {$s['rewrote']}；" . $t_code( $r ) . '：' . $r['text'] . ' / 讀回 ' . $now;
		}
	);
	$t_try(
		'[18] L5-7 product-update＋子項目沒存好（導回帶 ys_ec_children_failed、不帶 updated；乾淨內容）：回 ys_mcp_yscart_uncertain，說屬性沒存好、主欄位已存；描述讀回是新值',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_jh, $t_jd, $t_code, $t_hset, &$t_hid ) {
			$new = '<p>H3 子項目 ysmcp03</p>';
			$t_arm( false, 'children', '', $t_hid );
			$r   = $t_call( 'product-update', [ 'product_id' => $t_hid, 'expected_hash' => $t_jh( $t_hid ), 'description' => $new ] );
			$s   = $t_disarm();
			$now = $t_jd( $t_hid );
			$ok  = 1 === $s['rewrote'] && 'ys_mcp_yscart_uncertain' === $t_code( $r ) && false !== mb_strpos( $r['text'], '屬性' ) && false !== mb_strpos( $r['text'], '已儲存' ) && $new === $now;
			$t_hset();
			return $ok ? true : "改寫回應 {$s['rewrote']}；" . $t_code( $r ) . '：' . $r['text'] . ' / 讀回 ' . $now;
		}
	);
	$t_try(
		'[18] L5-7 product-update＋「提交結果待確認」＋描述被改寫：先讀回再檢查、換回，讀回是原值；乾淨內容回 ys_mcp_yscart_uncertain（可能已經寫入）',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_jh, $t_jd, $t_code, $t_hd, $t_MARK, $t_halt_u, $t_hset, &$t_hid ) {
			$t_arm( true, 'halt', $t_halt_u );
			$a   = $t_call( 'product-update', [ 'product_id' => $t_hid, 'expected_hash' => $t_jh( $t_hid ), 'description' => '<p>H4 ' . $t_MARK . '</p>' ] );
			$s   = $t_disarm();
			$n1  = $t_jd( $t_hid );
			$ok  = 1 === $s['rewrote'] && $s['hits'] > 0 && 'ys_mcp_data_shortcode' === $t_code( $a ) && $t_hd === $n1;
			$t_hset();
			$t_arm( false, 'halt', $t_halt_u );
			$b   = $t_call( 'product-update', [ 'product_id' => $t_hid, 'expected_hash' => $t_jh( $t_hid ), 'description' => '<p>H5 乾淨 ysmcp03</p>' ] );
			$t_disarm();
			$ok  = $ok && 'ys_mcp_yscart_uncertain' === $t_code( $b ) && false !== mb_strpos( $b['text'], '可能已經寫入' ) && false !== mb_strpos( $b['text'], '不要直接再送' );
			$t_hset();
			return $ok ? true : $t_code( $a ) . '：' . mb_substr( $a['text'], 0, 200 ) . ' / 讀回 ' . $n1 . ' / ' . $t_code( $b ) . '：' . $b['text'];
		}
	);
	$t_try(
		'[18] L5-7 product-create＋「提交結果待確認」（乾淨內容）：回 ys_mcp_yscart_uncertain、訊息帶商品 #ID、說重送會再建立一件；站上只有這一件',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_code, $t_tag, $t_halt_u, $t_by_sku ) {
			$sku = $t_tag . '-h2';
			$t_arm( false, 'halt', $t_halt_u );
			$r   = $t_call( 'product-create', [ 'title' => $t_tag . ' 停在半路新增', 'sku' => $sku, 'price' => 10, 'description' => '<p>H 新增乾淨 ysmcp03</p>' ] );
			$s   = $t_disarm();
			$ids = $t_by_sku( $sku );
			return 1 === $s['rewrote'] && 'ys_mcp_yscart_uncertain' === $t_code( $r ) && 1 === count( $ids ) && false !== mb_strpos( $r['text'], '#' . $ids[0] ) && false !== mb_strpos( $r['text'], '再建立一件' )
				? true : "改寫回應 {$s['rewrote']}；站上 " . count( $ids ) . ' 件；' . $t_code( $r ) . '：' . $r['text'];
		}
	);
	// 1.4.0 審查（e430334）：事後用 SKU／名稱找到的商品不一定是這次建立的：再檢查不過時不整筆刪掉，只清空描述、短描述（狀態不動）。
	$t_blanked = static function ( array $r, string $sku, array $s ) use ( $t_code, $t_by_sku ): string {
		$ids = $t_by_sku( $sku );
		$row = 1 === count( $ids ) ? YSCartProductTools::fresh_product( $ids[0] ) : null;
		$ok  = 1 === $s['rewrote'] && $s['hits'] > 0 && 'ys_mcp_data_shortcode' === $t_code( $r ) && $row
			&& '' === (string) ( $row->description ?? 'x' ) && '' === (string) ( $row->short_description ?? 'x' ) && 'draft' === (string) ( $row->status ?? '' )
			&& false !== mb_strpos( $r['text'], '不一定是這次建立的' ) && false !== mb_strpos( $r['text'], '已清空' ) && false === mb_strpos( $r['text'], '已刪除' );
		return $ok ? '' : "改寫回應 {$s['rewrote']}、改寫 {$s['hits']} 列；站上 " . count( $ids ) . ' 件' . ( $row ? '（描述「' . mb_substr( (string) $row->description, 0, 40 ) . '」短描述「' . mb_substr( (string) $row->short_description, 0, 40 ) . '」狀態 ' . $row->status . '）' : '' ) . '；' . $t_code( $r ) . '：' . $r['text'];
	};
	$t_try(
		'[18] L5-7 product-create＋「提交結果待確認」（沒有導回 id）＋描述被改寫：用 SKU 找到的商品讀回再檢查，不整筆刪掉，只清空描述與短描述（草稿不動），回短代碼錯誤、說「不一定是這次建立的」',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_tag, $t_MARK, $t_halt_u, $t_blanked ) {
			$sku = $t_tag . '-h3';
			$t_arm( true, 'halt', $t_halt_u );
			$r   = $t_call( 'product-create', [ 'title' => $t_tag . ' 停在半路新增短代碼', 'sku' => $sku, 'price' => 10, 'description' => '<p>H ' . $t_MARK . '</p>', 'short_description' => 'H 短描述 ysmcp03' ] );
			$why = $t_blanked( $r, $sku, $t_disarm() );
			return '' === $why ? true : $why;
		}
	);
	$t_try(
		'[18] product-create＋子項目沒存好（導回帶這次新建的 id，比送出前最大 ID 大）＋描述被改寫：確定是這次建立的，照舊整筆刪掉（讀回 0 件）、說「已刪除」',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_code, $t_tag, $t_MARK, $t_by_sku ) {
			$sku = $t_tag . '-h7';
			$t_arm( true, 'children', '', 0, 0, $sku );
			$r   = $t_call( 'product-create', [ 'title' => $t_tag . ' 導回新 id 短代碼', 'sku' => $sku, 'price' => 10, 'description' => '<p>H7 ' . $t_MARK . '</p>' ] );
			$s   = $t_disarm();
			$ids = $t_by_sku( $sku );
			return 1 === $s['rewrote'] && $s['hits'] > 0 && $s['cid'] > 0 && 'ys_mcp_data_shortcode' === $t_code( $r ) && [] === $ids && false !== mb_strpos( $r['text'], '已刪除' ) && false === mb_strpos( $r['text'], '不一定是這次建立的' )
				? true : "改寫回應 {$s['rewrote']}、改寫 {$s['hits']} 列、導回 id {$s['cid']}；站上 " . count( $ids ) . ' 件；' . $t_code( $r ) . '：' . $r['text'];
		}
	);
	$t_try(
		'[18] product-create＋子項目沒存好但導回帶的是舊商品 id（不大於送出前最大 ID）＋描述被改寫：改用 SKU 找到新的那件，不刪只清空；導回 id 那件舊商品沒被動',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_jh, $t_jd, $t_hd, $t_tag, $t_MARK, $t_hset, $t_blanked, &$t_hid ) {
			$t_hset();
			$h0  = $t_jh( $t_hid );
			$sku = $t_tag . '-h8';
			$t_arm( true, 'children', '', $t_hid );
			$r   = $t_call( 'product-create', [ 'title' => $t_tag . ' 導回舊 id 短代碼', 'sku' => $sku, 'price' => 10, 'description' => '<p>H8 ' . $t_MARK . '</p>', 'short_description' => 'H8 短描述 ysmcp03' ] );
			$why = $t_blanked( $r, $sku, $t_disarm() );
			$old = $t_hd === $t_jd( $t_hid ) && $h0 === $t_jh( $t_hid );
			return '' === $why && $old ? true : $why . ( $old ? '' : '／舊商品 #' . $t_hid . ' 被動到' );
		}
	);
	if ( (int) ( $t_ids['s2'] ?? 0 ) > 0 ) {
		$t_try(
			'[18] L5-7 規格修改（update_variants）＋「商品已儲存，但規格…還不確定」：回 ys_mcp_yscart_uncertain（不是拒絕）',
			static function () use ( $t_arm, $t_disarm, $t_jh, $t_variants, $t_halt_v, &$t_ids ) {
				$id = (int) $t_ids['s2'];
				$vs = $t_variants( $id );
				if ( [] === $vs ) {
					return '找不到規格';
				}
				$t_arm( false, 'halt', $t_halt_v );
				$r = YSCartProductTools::update_variants( [ 'product_id' => $id, 'expected_hash' => $t_jh( $id ), 'update' => [ [ 'variant_id' => (int) $vs[0]->id, 'weight' => '0.5' ] ] ] );
				$s = $t_disarm();
				return 1 === $s['rewrote'] && is_wp_error( $r ) && 'ys_mcp_yscart_uncertain' === $r->get_error_code() && false !== mb_strpos( $r->get_error_message(), '規格' )
					? true : "改寫回應 {$s['rewrote']}；" . ( is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : '沒有回錯誤' );
			}
		);
	} else {
		$t_skipf( '[18] 規格修改停在半路', '前面沒有建出多規格商品' );
	}
	$t_try(
		'[18] product-tabs-update＋「商品已儲存，但頁籤…還不確定」＋頁籤內容存完被改成會讀資料的短代碼：停在半路也先讀回再檢查、換回；回短代碼錯誤、帶「已換回寫入前的頁籤」、baseline 讀回跟寫入前相同',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_code, $t_MARK, $t_halt_t, &$t_hid ) {
			$g0 = YSCartTabTools::product_get( [ 'product_id' => $t_hid ] );
			if ( is_wp_error( $g0 ) ) {
				return $g0->get_error_message();
			}
			$t_arm( true, 'halt', $t_halt_t );
			$r  = $t_call( 'product-tabs-update', [ 'product_id' => $t_hid, 'expected_baseline' => (string) $g0['baseline'], 'custom' => [ [ 'title' => 'ysmcp03 頁籤停在半路', 'content' => '<p>頁籤 ' . $t_MARK . '</p>' ] ] ] );
			$s  = $t_disarm();
			$g1 = YSCartTabTools::product_get( [ 'product_id' => $t_hid ] );
			$b1 = is_wp_error( $g1 ) ? $g1->get_error_message() : (string) $g1['baseline'];
			$ok = 1 === $s['rewrote'] && $s['hits'] > 0 && 'ys_mcp_data_shortcode' === $t_code( $r ) && false !== mb_strpos( $r['text'], '已換回寫入前的頁籤' ) && (string) $g0['baseline'] === $b1;
			return $ok ? true : "改寫回應 {$s['rewrote']}、改寫 {$s['hits']} 列；" . $t_code( $r ) . '：' . mb_substr( $r['text'], 0, 300 ) . ' / baseline ' . $g0['baseline'] . ' → ' . $b1;
		}
	);
	$t_try(
		'[18] L5-7 product-tabs-update＋「提交結果待確認」（乾淨內容）：回 ys_mcp_yscart_uncertain（不是拒絕）',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_code, $t_halt_u, &$t_hid ) {
			$g0 = YSCartTabTools::product_get( [ 'product_id' => $t_hid ] );
			if ( is_wp_error( $g0 ) ) {
				return $g0->get_error_message();
			}
			$t_arm( false, 'halt', $t_halt_u );
			$r = $t_call( 'product-tabs-update', [ 'product_id' => $t_hid, 'expected_baseline' => (string) $g0['baseline'], 'custom' => [ [ 'title' => 'ysmcp03 停在半路', 'content' => '<p>乾淨</p>' ] ] ] );
			$s = $t_disarm();
			return 1 === $s['rewrote'] && 'ys_mcp_yscart_uncertain' === $t_code( $r ) && false !== mb_strpos( $r['text'], 'yscart-product-tabs-get' ) ? true : "改寫回應 {$s['rewrote']}；" . $t_code( $r ) . '：' . $r['text'];
		}
	);
	$t_try(
		'[18] A-3 product-content-update＋描述被改寫＋還原前被同時改過：回短代碼錯誤、開頭寫「沒有換回描述」、沒有蓋掉別人的值',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_jh, $t_jd, $t_code, $t_MARK, $t_hset, &$t_hid, &$t_race ) {
			$other  = '<p>同時被改 ysmcp03</p>';
			$t_race = [ 'mode' => 'not_restored', 'busy' => false, 'did' => false, 'value' => $other, 'id' => $t_hid ];
			$t_arm( true, '' );
			$r              = $t_call( 'product-content-update', [ 'product_id' => $t_hid, 'expected_hash' => $t_jh( $t_hid ), 'description' => '<p>A3 ' . $t_MARK . '</p>' ] );
			$s              = $t_disarm();
			$did            = $t_race['did'];
			$t_race['mode'] = '';
			$now            = $t_jd( $t_hid );
			$at             = mb_strpos( $r['text'], '沒有換回描述' );
			$why            = mb_strpos( $r['text'], '原因：' );
			$ok             = $did && $s['hits'] > 0 && 'ys_mcp_data_shortcode' === $t_code( $r ) && false !== $at && ( false === $why || $at < $why ) && $other === $now;
			$t_hset();
			return $ok ? true : '模擬' . ( $did ? '有' : '沒有' ) . "發生、改寫 {$s['hits']} 列；" . $t_code( $r ) . '：' . mb_substr( $r['text'], 0, 300 ) . ' / 讀回 ' . $now;
		}
	);
	$t_try(
		'[18] L5-2 products-import 更新列＋「商品已儲存，但頁籤…還不確定」（乾淨內容）：這一列 result=uncertain（不是 failed）；整批錯誤 ys_mcp_yscart_uncertain，開頭「有 1 列可能已寫入（YS CART 停在半路）」，不說「沒有寫入任何商品」',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_jh, $t_jd, $t_code, $t_halt_t, $t_hset, &$t_hid ) {
			$new = '<p>H6 批次 ysmcp03</p>';
			$t_arm( false, 'halt', $t_halt_t );
			$r   = $t_call( 'products-import', [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ [ 'product_id' => $t_hid, 'expected_hash' => $t_jh( $t_hid ), 'description' => $new ] ] ] );
			$s   = $t_disarm();
			$d   = (array) ( $r['data']['details'] ?? [] );
			$at  = mb_strpos( $r['text'], '有 1 列可能已寫入（YS CART 停在半路）' );
			$now = $t_jd( $t_hid );
			$ok  = 1 === $s['rewrote'] && $r['error'] && 'ys_mcp_yscart_uncertain' === $t_code( $r ) && false !== $at && $at <= 10 && false === mb_strpos( $r['text'], '沒有寫入任何商品' )
				&& 'uncertain' === ( $d[0]['result'] ?? '' ) && $new === $now;
			$t_hset();
			return $ok ? true : "改寫回應 {$s['rewrote']}；" . $t_code( $r ) . '：' . mb_substr( $r['text'], 0, 300 ) . ' / details ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) . ' / 讀回 ' . $now;
		}
	);
	$t_try(
		'[18] L5-2 products-import 兩列（第一列更新遇到停在半路、第二列新增正常）：不回錯誤；counts.uncertain=1、created=1；第一列 uncertain、retry 寫先重讀不要直接重送',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_jh, $t_row, $t_tag, $t_halt_t, $t_hset, &$t_hid ) {
			$t_arm( false, 'halt', $t_halt_t );
			$r  = $t_call(
				'products-import',
				[
					'match_by'    => 'sku',
					'on_existing' => 'update',
					'rows'        => [
						[ 'sku' => $t_tag . '-h1', 'expected_hash' => $t_jh( $t_hid ), 'description' => '<p>H7 批次兩列 ysmcp03</p>' ],
						[ 'sku' => $t_tag . '-h4', 'title' => $t_tag . ' 停在半路第二列' ],
					],
				]
			);
			$s  = $t_disarm();
			$r1 = $t_row( $r, 1 );
			$c  = (array) ( $r['data']['counts'] ?? [] );
			$ok = 1 === $s['rewrote'] && ! $r['error'] && 1 === (int) ( $c['uncertain'] ?? -1 ) && 1 === (int) ( $c['created'] ?? -1 ) && 'uncertain' === ( $r1['result'] ?? '' )
				&& false !== mb_strpos( (string) ( $r1['retry'] ?? '' ), '不要直接重送' ) && 'created' === ( $t_row( $r, 2 )['result'] ?? '' );
			$t_hset();
			return $ok ? true : "改寫回應 {$s['rewrote']}；" . mb_substr( $r['text'], 0, 400 );
		}
	);
	$t_try(
		'[18] L5-2 products-import 新增列＋「提交結果待確認」（乾淨內容）：找回剛建立的商品，這一列 uncertain、partially_written=create、帶 product_id；站上只有這一件',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_code, $t_tag, $t_halt_u, $t_by_sku ) {
			$sku = $t_tag . '-h5';
			$t_arm( false, 'halt', $t_halt_u );
			$r   = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $sku, 'title' => $t_tag . ' 停在半路批次新增', 'description' => '<p>H8 乾淨 ysmcp03</p>' ] ] ] );
			$s   = $t_disarm();
			$d   = (array) ( $r['data']['details'] ?? [] );
			$ids = $t_by_sku( $sku );
			return 1 === $s['rewrote'] && 'ys_mcp_yscart_uncertain' === $t_code( $r ) && 'uncertain' === ( $d[0]['result'] ?? '' ) && 1 === count( $ids ) && $ids[0] === (int) ( $d[0]['product_id'] ?? 0 )
				? true : "改寫回應 {$s['rewrote']}；站上 " . count( $ids ) . ' 件；' . $t_code( $r ) . '：' . mb_substr( $r['text'], 0, 300 ) . ' / details ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE );
		}
	);
	$t_try(
		'[18] L5-7 products-import 新增列＋「提交結果待確認」（沒有導回 id）＋描述被改寫：找回的列讀回再檢查，不整筆刪掉，只清空描述與短描述（草稿不動）；這一列 failed、錯誤寫短代碼與「不一定是這次建立的」',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_tag, $t_MARK, $t_halt_u, $t_by_sku ) {
			$sku = $t_tag . '-h6';
			$t_arm( true, 'halt', $t_halt_u );
			$r   = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $sku, 'title' => $t_tag . ' 停在半路批次新增短代碼', 'description' => '<p>H9 ' . $t_MARK . '</p>', 'short_description' => 'H9 短描述 ysmcp03' ] ] ] );
			$s   = $t_disarm();
			$d   = (array) ( $r['data']['details'] ?? [] );
			$ids = $t_by_sku( $sku );
			$row = 1 === count( $ids ) ? YSCartProductTools::fresh_product( $ids[0] ) : null;
			$err = (string) ( $d[0]['error'] ?? '' );
			return 1 === $s['rewrote'] && $s['hits'] > 0 && $row && '' === (string) $row->description && '' === (string) $row->short_description && 'draft' === (string) $row->status
				&& 'failed' === ( $d[0]['result'] ?? '' ) && false !== mb_strpos( $err, '短代碼' ) && false !== mb_strpos( $err, '不一定是這次建立的' ) && false !== mb_strpos( $err, '已清空' )
				? true : "改寫回應 {$s['rewrote']}、改寫 {$s['hits']} 列；站上 " . count( $ids ) . ' 件' . ( $row ? '（描述「' . mb_substr( (string) $row->description, 0, 40 ) . '」狀態 ' . $row->status . '）' : '' ) . '；' . mb_substr( $r['text'], 0, 300 ) . ' / details ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE );
		}
	);
	$t_try(
		'[18] products-import 新增列＋子項目沒存好（導回帶這次新建的 id）＋描述被改寫：確定是這次建立的，照舊整筆刪掉（讀回 0 件），這一列 failed、錯誤寫「已刪除」',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_tag, $t_MARK, $t_by_sku ) {
			$sku = $t_tag . '-h9';
			$t_arm( true, 'children', '', 0, 0, $sku );
			$r   = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $sku, 'title' => $t_tag . ' 批次導回新 id 短代碼', 'description' => '<p>H10 ' . $t_MARK . '</p>' ] ] ] );
			$s   = $t_disarm();
			$d   = (array) ( $r['data']['details'] ?? [] );
			$ids = $t_by_sku( $sku );
			$err = (string) ( $d[0]['error'] ?? '' );
			return 1 === $s['rewrote'] && $s['hits'] > 0 && $s['cid'] > 0 && [] === $ids && 'failed' === ( $d[0]['result'] ?? '' ) && false !== mb_strpos( $err, '已刪除' ) && false === mb_strpos( $err, '不一定是這次建立的' )
				? true : "改寫回應 {$s['rewrote']}、改寫 {$s['hits']} 列、導回 id {$s['cid']}；站上 " . count( $ids ) . ' 件；' . mb_substr( $r['text'], 0, 300 ) . ' / details ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE );
		}
	);
	$t_try(
		'[18] products-import 新增列（帶頁籤）＋「提交結果待確認」＋頁籤內容被改寫（描述乾淨）：找回的列不刪、頁籤也不動（仍是草稿），這一列 failed、錯誤說「不一定是這次建立的」',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_tag, $t_MARK, $t_halt_u, $t_by_sku, $wpdb, $t_p ) {
			$sku = $t_tag . '-h10';
			$t_arm( true, 'halt', $t_halt_u );
			$r   = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $sku, 'title' => $t_tag . ' 批次頁籤短代碼', 'description' => '<p>H11 乾淨 ysmcp03</p>', 'tabs' => [ 'custom' => [ [ 'title' => 'ysmcp03 H11', 'content' => '<p>H11 ' . $t_MARK . '</p>' ] ] ] ] ] ] );
			$s   = $t_disarm();
			$d   = (array) ( $r['data']['details'] ?? [] );
			$ids = $t_by_sku( $sku );
			$row = 1 === count( $ids ) ? YSCartProductTools::fresh_product( $ids[0] ) : null;
			$tab = $row ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT tab_content FROM {$t_p}ys_ec_product_tabs WHERE product_id = %d AND tab_content LIKE %s LIMIT 1", (int) $ids[0], '%jet_engine%' ) ) : ''; // phpcs:ignore
			$err = (string) ( $d[0]['error'] ?? '' );
			return 1 === $s['rewrote'] && $s['hits'] > 0 && $row && 'draft' === (string) $row->status && '' !== $tab && false !== strpos( (string) $row->description, 'H11 乾淨' )
				&& 'failed' === ( $d[0]['result'] ?? '' ) && false !== mb_strpos( $err, '不一定是這次建立的' ) && false !== mb_strpos( $err, '頁籤也沒動' )
				? true : "改寫回應 {$s['rewrote']}、改寫 {$s['hits']} 列；站上 " . count( $ids ) . ' 件；頁籤' . ( '' !== $tab ? '還有' : '沒有' ) . '改寫後的短代碼；' . mb_substr( $r['text'], 0, 300 ) . ' / details ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE );
		}
	);
	$t_try(
		'[18] product-create 送出後連線中斷（YS CART 已建立，回應變成連線錯誤；乾淨內容）：找回這次建立的商品，回 ys_mcp_yscart_uncertain、帶商品 #ID、說重送會再建立一件；站上只有這一件',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_code, $t_tag, $t_by_sku ) {
			$sku = $t_tag . '-n1';
			$t_arm( false, 'neterr' );
			$r   = $t_call( 'product-create', [ 'title' => $t_tag . ' 連線中斷新增', 'sku' => $sku, 'price' => 10, 'description' => '<p>N1 乾淨 ysmcp03</p>' ] );
			$s   = $t_disarm();
			$ids = $t_by_sku( $sku );
			return 1 === $s['rewrote'] && 'ys_mcp_yscart_uncertain' === $t_code( $r ) && 1 === count( $ids ) && false !== mb_strpos( $r['text'], '#' . $ids[0] ) && false !== mb_strpos( $r['text'], '再建立一件' )
				? true : "改寫回應 {$s['rewrote']}；站上 " . count( $ids ) . ' 件；' . $t_code( $r ) . '：' . $r['text'];
		}
	);
	$t_try(
		'[18] product-create 送出後連線中斷＋描述被改寫：用 SKU 找回的商品讀回再檢查，不整筆刪掉，只清空描述與短描述（草稿不動），回短代碼錯誤、說「不一定是這次建立的」',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_tag, $t_MARK, $t_blanked ) {
			$sku = $t_tag . '-n2';
			$t_arm( true, 'neterr' );
			$r   = $t_call( 'product-create', [ 'title' => $t_tag . ' 連線中斷新增短代碼', 'sku' => $sku, 'price' => 10, 'description' => '<p>N2 ' . $t_MARK . '</p>', 'short_description' => 'N2 短描述 ysmcp03' ] );
			$why = $t_blanked( $r, $sku, $t_disarm() );
			return '' === $why ? true : $why;
		}
	);
	$t_try(
		'[18] product-create 送出前就斷線（請求沒有送到 YS CART）：找不到新商品，回原來的錯誤（不是結果不確定），站上 0 件',
		static function () use ( $t_call, $t_arm, $t_disarm, $t_code, $t_tag, $t_by_sku ) {
			$sku = $t_tag . '-n3';
			$t_arm( false, 'neterr_pre' );
			$r   = $t_call( 'product-create', [ 'title' => $t_tag . ' 送出前斷線', 'sku' => $sku, 'price' => 10 ] );
			$s   = $t_disarm();
			$ids = $t_by_sku( $sku );
			return 1 === $s['rewrote'] && $r['error'] && 'ys_mcp_yscart_uncertain' !== $t_code( $r ) && false === mb_strpos( $r['text'], '再建立一件' ) && [] === $ids
				? true : "改寫 {$s['rewrote']}；站上 " . count( $ids ) . ' 件；' . $t_code( $r ) . '：' . $r['text'];
		}
	);
	// 全站頁籤：送出後讀不回表單時的還原（直接呼叫 global_update，不經核准）。
	$t_gstate = static function (): array {
		$g    = YSCartTabTools::global_get( [] );
		$keys = [];
		foreach ( (array) ( $g['tabs'] ?? [] ) as $tab ) {
			$keys[] = [ 'key' => (string) $tab['key'] ];
		}
		return [ (string) ( $g['hash'] ?? '' ), $keys, (array) ( $g['tabs'] ?? [] ) ];
	};
	$t_gnew = static fn( string $title, string $content ): array => [ 'key' => 'new', 'title' => $title, 'content' => $content, 'apply_to' => 'all', 'active' => false ];
	$t_head = static function ( string $m ): string {
		$i = mb_strpos( $m, '原因：' );
		return false === $i ? $m : mb_substr( $m, 0, $i );
	};
	$t_try(
		'[18] 全站頁籤＋新增列內容存完被改成短代碼＋送出後第一次讀表單失敗（再讀得到、跟資料表一致）：用寫入前的快照寫回；回短代碼錯誤、開頭「已換回寫入前的全站頁籤」、hash 讀回跟寫入前相同',
		static function () use ( $t_arm, $t_disarm, $t_gstate, $t_gnew, $t_head, $t_MARK ) {
			[ $gh, $keys ] = $t_gstate();
			$t_arm( true, 'noread', '', 0, 1 );
			$r = YSCartTabTools::global_update( [ 'tabs' => array_merge( $keys, [ $t_gnew( 'ysmcp03 讀不回 G1', '<p>G1 ' . $t_MARK . '</p>' ) ] ), 'expected_hash' => $gh ] );
			$s = $t_disarm();
			$m = is_wp_error( $r ) ? $r->get_error_message() : '';
			return 1 === $s['rewrote'] && $s['hits'] > 0 && is_wp_error( $r ) && 'ys_mcp_data_shortcode' === $r->get_error_code() && false !== mb_strpos( $t_head( $m ), '已換回寫入前的全站頁籤' ) && $t_gstate()[0] === $gh
				? true : "讀表單失敗 {$s['rewrote']} 次、改寫 {$s['hits']} 列；" . ( is_wp_error( $r ) ? $r->get_error_code() . '：' . mb_substr( $m, 0, 300 ) : '沒有回錯誤' ) . '；hash ' . ( $t_gstate()[0] === $gh ? '相同' : '不同' );
		}
	);
	$t_try(
		'[18] 全站頁籤＋新增列內容存完被改成短代碼＋送出後兩次都讀不到表單：不寫回，回 ys_mcp_yscart_uncertain、開頭「沒有換回全站頁籤」並說寫進去的內容可能還在；之後刪掉這一列，hash 讀回跟寫入前相同',
		static function () use ( $t_arm, $t_disarm, $t_gstate, $t_gnew, $t_head, $t_MARK ) {
			[ $gh, $keys ] = $t_gstate();
			$t_arm( true, 'noread', '', 0, 2 );
			$r  = YSCartTabTools::global_update( [ 'tabs' => array_merge( $keys, [ $t_gnew( 'ysmcp03 讀不回 G2', '<p>G2 ' . $t_MARK . '</p>' ) ] ), 'expected_hash' => $gh ] );
			$s  = $t_disarm();
			$m  = is_wp_error( $r ) ? $r->get_error_message() : '';
			$ok = 2 === $s['rewrote'] && $s['hits'] > 0 && is_wp_error( $r ) && 'ys_mcp_yscart_uncertain' === $r->get_error_code() && false !== mb_strpos( $t_head( $m ), '沒有換回全站頁籤' ) && false !== mb_strpos( $t_head( $m ), '可能還在' );
			// 清掉這一列（模擬裡沒有寫回）。
			[ $h2, , $tabs ] = $t_gstate();
			$keep = [];
			$drop = [];
			foreach ( $tabs as $tab ) {
				// global_get 的列名稱在 label（不是 title）。
				if ( 0 === strpos( (string) ( $tab['label'] ?? $tab['title'] ?? '' ), 'ysmcp03 讀不回' ) && (int) ( $tab['id'] ?? 0 ) > 0 ) {
					$drop[] = (int) $tab['id'];
				} else {
					$keep[] = [ 'key' => (string) $tab['key'] ];
				}
			}
			$d = [] === $drop ? true : YSCartTabTools::global_update( [ 'tabs' => $keep, 'delete' => $drop, 'expected_hash' => $h2 ] );
			$same = $t_gstate()[0] === $gh;
			return $ok && ! is_wp_error( $d ) && $same
				? true : "讀表單失敗 {$s['rewrote']} 次、改寫 {$s['hits']} 列；" . ( is_wp_error( $r ) ? $r->get_error_code() . '：' . mb_substr( $m, 0, 300 ) : '沒有回錯誤' ) . '；清除 ' . ( is_wp_error( $d ) ? $d->get_error_message() : 'OK' ) . '；hash ' . ( $same ? '相同' : '不同' );
		}
	);
	remove_filter( 'http_response', $t_resp, 10 );
	remove_filter( 'pre_http_request', $t_pre, 20 );
	remove_filter( 'query', $t_racef );
} catch ( \Throwable $e ) {
	$t_ok( '測具中斷：' . $e->getMessage(), false );
} finally {
	/* ═══════ 11. 清除 ═══════ */
	$t_sim['on']    = false;
	$t_race['mode'] = '';
	remove_filter( 'pre_http_request', $t_http, 10 );
	wp_set_current_user( (int) ( $t_users['adm'] ?? 0 ) );
	$like = $wpdb->esc_like( $t_tag ) . '%';
	$pids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t_p}ys_ec_products WHERE sku LIKE %s OR title LIKE %s", $like, $like ) ) ); // phpcs:ignore
	foreach ( $pids as $pid ) {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT sku, title FROM {$t_p}ys_ec_products WHERE id = %d", $pid ) ); // phpcs:ignore
		if ( ! $row || ( 0 !== strpos( (string) $row->sku, $t_tag ) && 0 !== strpos( (string) $row->title, $t_tag ) ) ) {
			continue;
		}
		try {
			\YangSheep\Ecommerce\Models\YSProduct::delete( $pid );
			\YangSheep\Ecommerce\Models\YSProduct::force_delete( $pid );
		} catch ( \Throwable $e ) {
			$t_say( "刪除測試商品 #{$pid} 時例外：" . $e->getMessage() );
		}
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t_p . 'ys_ec_' ) . '%' ) ) as $table ) {
			if ( [] === (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}` LIKE 'product_id'" ) ) { // phpcs:ignore
				continue;
			}
			$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE product_id = %d", $pid ) ); // phpcs:ignore
			if ( $n > 0 ) {
				$t_say( "清掉 {$table} 裡 product_id={$pid} 的 {$n} 列" );
			}
		}
	}
	$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_p}ys_ec_products WHERE sku LIKE %s OR title LIKE %s", $like, $like ) ); // phpcs:ignore
	$t_ok( '[11] 測試商品已刪除（刪 ' . count( $pids ) . ' 件，剩 ' . $left . '）', 0 === $left );
	// [12] 建的測試圖片：標題有標記才刪。
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_title LIKE %s", $like ) ) as $aid ) { // phpcs:ignore
		wp_delete_attachment( (int) $aid, true );
	}
	$left_a = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_title LIKE %s", $like ) ); // phpcs:ignore
	$t_ok( '[11] 測試圖片已刪除（剩 ' . $left_a . '）', 0 === $left_a );
	if ( $t_gid > 0 ) {
		$g1   = YSCartTabTools::global_get( [] );
		$gk   = [];
		$gdel = [ $t_gid ];
		foreach ( (array) ( $g1['tabs'] ?? [] ) as $tab ) {
			// 第 18 組「讀不回」測項沒換回時留下的列（標題有標記）一起刪，舊版對照跑完也不留。
			$own = 0 === strpos( (string) ( $tab['label'] ?? '' ), 'ysmcp03 讀不回' ) && (int) ( $tab['id'] ?? 0 ) > 0;
			if ( $own ) {
				$gdel[] = (int) $tab['id'];
			} elseif ( 'g' . $t_gid !== (string) ( $tab['key'] ?? '' ) ) {
				$gk[] = [ 'key' => (string) $tab['key'] ];
			}
		}
		$gd = YSCartTabTools::global_update( [ 'tabs' => $gk, 'delete' => array_values( array_unique( $gdel ) ), 'expected_hash' => (string) ( $g1['hash'] ?? '' ) ] );
		$t_ok( '[11] 測試全域頁籤已刪除，全域頁籤表讀回和原值相同', ! is_wp_error( $gd ) && $t_gmd5() === $t_g0, $t_msg( $gd ) );
	}
	if ( $t_agent > 0 ) {
		YSAgentRepository::revoke( $t_agent );
		YSAgentRepository::delete( $t_agent );
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore
		// 測試代理的稽核列也清掉。
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore
		$t_audit_n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $t_agent ) ); // phpcs:ignore
		$t_ok( '[11] 代理、核准單、稽核列已刪除', null === YSAgentRepository::find( $t_agent ) && 0 === $t_appr_n( $t_agent ) && 0 === $t_audit_n );
	}
	$uids = array_values( $t_users );
	wp_set_current_user( 0 );
	foreach ( $uids as $uid ) {
		$u = get_userdata( $uid );
		if ( $u && 0 === strpos( (string) $u->user_login, $t_tag ) ) {
			wp_delete_user( $uid );
		}
	}
	$left_u = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $like ) ); // phpcs:ignore
	$t_ok( '[11] 測試帳號已刪除（剩 ' . $left_u . '）', 0 === $left_u );
	$logs = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, context, user_id FROM {$t_p}ys_ec_logs WHERE id > %d", $t_logmax ), ARRAY_A ); // phpcs:ignore
	$gone = 0;
	foreach ( $logs as $row ) {
		// YS CART 刪帳號時記的「刪除 WP 帳號」把帳號 ID 放在 context 的 user_id。
		$ctx_uid = 1 === preg_match( '/"user_id":\s*(\d+)/', (string) $row['context'], $m ) ? (int) $m[1] : 0;
		if ( false !== strpos( (string) $row['context'], $t_tag ) || in_array( (int) $row['user_id'], $uids, true ) || in_array( $ctx_uid, $uids, true ) ) {
			$gone += (int) $wpdb->delete( $t_p . 'ys_ec_logs', [ 'id' => (int) $row['id'] ], [ '%d' ] ); // phpcs:ignore
		}
	}
	$t_say( "本輪的 YS CART 日誌刪 {$gone} 列" );
	$all = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_p}ys_ec_products WHERE sku LIKE 'ysmcp03-140y-%%' OR title LIKE %s", 'ysmcp03-140y-%' ) ); // phpcs:ignore
	$t_ok( '[11] 站上沒有 ysmcp03-140y 開頭的商品殘留（含以前的輪次）', 0 === $all );
}

echo "\n合計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
