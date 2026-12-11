<?php
/**
 * YS MCP 1.4.0 自我測試（W 線審查修正）：WooCommerce 批次上架與匯入的審查 17 項。
 *
 * 用法（DEV，要裝並啟用 WooCommerce；Rank Math、ACF 有啟用時多測）：
 * wp eval-file <外掛目錄>/tests/selftest-140wr.php --user=<管理員>
 *
 * 涵蓋（編號＝審查項）：
 * R1 批次改狀態：上架、私人或動到已上架的商品 → 條件核准＋依輸入算破壞性（只限網站管理員核准）；草稿之間照授權。
 * R2 products-import 會上架或改已上架 → 破壞性；products-import-file 正式執行 → 破壞性（只限網站管理員核准）。
 * R3 核准單記每列比對指紋：核准後商品被改 → 那一列不寫（同步與檔案匯入）。
 * R4 中斷：半成品標記與鎖、同步匯入前清掉、背景進行中那一列第 2 次標失敗、看門狗重排上限。
 * R5 工作紀錄與鎖不放 wp_options（jobs 資料表、GET_LOCK）。
 * R6 分類索引：建、改、刪詞由 hook 更新，不整份重讀。
 * R7 進度：SKU 另存、寫入失敗就停。
 * R8 失敗還原只寫回這一列寫過的鍵（同時間的庫存不被蓋回）。
 * R9 import-job-get 只讀。
 * R10／11 attachment_id 要 read_post；替代文字只補能編輯的附件，失敗還原。
 * R12 compute 合併後再查特價。
 * R13 還原刪詞看 term_relationships。
 * R14 代理撤銷 → 背景工作取消並記原因。
 * R15 CSV meta 欄用 storage 的 meta key 對；ACF 依分類限定的群組逐列再對。
 * R16 Rank Math rich_snippet 與 schema（含 CSV meta 欄）。
 * R17 錯誤行號是實體行號（多行儲存格）。
 * I8 匯入相關程式的 getMessage() 只寫 error_log。
 *
 * 對外 HTTP 一律擋。自建資料一律 ysmcp03-140wr- 前綴，結束時讀回後刪除。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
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
use YangSheep\MCP\Database\YSUninstallCleaner;
use YangSheep\MCP\Fields\YSFieldProvider;
use YangSheep\MCP\Fields\YSFieldRegistry;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Import\YSImportLock;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooBulkStatusTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportCsv;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileRunner;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportPartial;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTerms;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;

$t_pass = 0;
$t_fail = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . mb_substr( $why, 0, 1500 ) ) . PHP_EOL;
};
$t_skipf = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo 'SKIP ' . $label . ' — ' . $why . PHP_EOL;
};
$t_code = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() : ( is_array( $r ) ? 'array' : ( true === $r ? 'true' : (string) $r ) );
$t_msg  = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
if ( ! class_exists( 'WooCommerce' ) || ! class_exists( YSWooImportPartial::class ) ) {
	echo "FAIL 要啟用 WooCommerce，而且外掛要有匯入工具\n";
	exit( 1 );
}

global $wpdb;
$t_admin  = get_current_user_id();
$t_T      = 'ysmcp03-140wr-' . strtolower( wp_generate_password( 5, false, false ) );
$t_rm     = defined( 'RANK_MATH_VERSION' ) || class_exists( '\RankMath\Helper' );
$t_acf    = function_exists( 'acf_add_local_field_group' ) && function_exists( 'acf_get_field_groups' );
$t_jobs0  = YSImportJobs::all_ids();
$t_atts   = [];
$t_users  = [];
$t_agents = [];
$t_acf_g  = '';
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
$t_deny = static function ( array $caps ): callable {
	return static function ( $allcaps ) use ( $caps ) {
		foreach ( $caps as $c ) {
			$allcaps[ $c ] = false;
		}
		return $allcaps;
	};
};

// 對外 HTTP 一律擋（本站自己的不管）。
$t_http = static function ( $pre, $args, $url ) {
	unset( $args );
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	$mine = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	if ( '' !== $host && $host === $mine ) {
		return $pre;
	}
	return new \WP_Error( 'ysmcp03_blocked', '測具擋掉對外連線：' . $host );
};
$t_add( 'pre_http_request', $t_http, PHP_INT_MAX, 3 );

/* ── 小工具 ── */
$t_sku  = static fn( string $s ): string => $t_T . '-' . $s;
$t_pid  = static fn( string $s ): int => (int) wc_get_product_id_by_sku( $t_T . '-' . $s );
$t_prod = static function ( string $s ) use ( $t_T ) {
	$id = (int) wc_get_product_id_by_sku( $t_T . '-' . $s );
	return $id > 0 ? wc_get_product( $id ) : null;
};
$t_imp  = static function ( array $rows, array $opts = [] ) {
	YSWooImportTools::forget();
	return YSWooImportTools::import( [ 'rows' => $rows ] + $opts );
};
$t_prev = static function ( array $rows, array $opts = [] ) {
	YSWooImportTools::forget();
	return YSWooImportTools::preview_tool( [ 'rows' => $rows ] + $opts );
};
$t_errs = static fn( $row ): string => is_array( $row ) ? implode( ' ', (array) ( $row['errors'] ?? [] ) ) : '';
$t_warn = static fn( $row ): string => is_array( $row ) ? implode( ' ', (array) ( $row['warnings'] ?? [] ) ) : '';
$t_csv  = static function ( array $header, array $rows ): string {
	$fh = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	fputcsv( $fh, $header, ',', '"', '' );
	foreach ( $rows as $row ) {
		$line = [];
		foreach ( $header as $h ) {
			$line[] = (string) ( $row[ $h ] ?? '' );
		}
		fputcsv( $fh, $line, ',', '"', '' );
	}
	rewind( $fh );
	$out = (string) stream_get_contents( $fh );
	fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	return $out;
};
$t_attach = static function ( string $name, string $content, string $mime = 'text/csv', array $post = [] ) use ( &$t_atts, $t_T ): int {
	$up   = wp_upload_dir();
	$path = trailingslashit( (string) $up['path'] ) . $t_T . '-' . $name;
	file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$id = (int) wp_insert_attachment(
		$post + [
			'post_title'     => $t_T . '-' . $name,
			'post_mime_type' => $mime,
			'post_status'    => 'inherit',
		],
		$path
	);
	$t_atts[] = $id;
	return $id;
};
// 檔案匯入：dry_run 拿 file_hash 再正式執行（直接呼叫，不經核准）。
$t_file = static function ( array $in ) {
	YSWooImportCsv::forget();
	$d = YSWooImportFileTools::import_file( $in + [ 'dry_run' => true ] );
	if ( ! is_array( $d ) ) {
		return $d;
	}
	YSWooImportCsv::forget();
	return YSWooImportFileTools::import_file(
		$in + [
			'expected_rows' => (int) $d['total_rows'],
			'file_hash'     => (string) $d['file_hash'],
		]
	);
};
$t_finish = static function ( string $job ): ?array {
	for ( $i = 0; $i < 5; $i++ ) {
		$j = YSImportJobs::run_now( $job );
		if ( null === $j || '' !== (string) ( $j['finished'] ?? '' ) ) {
			return $j;
		}
		usleep( 300000 );
	}
	return YSImportJobs::get( $job );
};
$t_rows = static function ( string $job ): array {
	$g = YSWooImportFileTools::job_get(
		[
			'job_id' => $job,
			'only'   => 'all',
		]
	);
	return is_array( $g ) ? (array) ( $g['rows'] ?? [] ) : [];
};
$t_touch = static function ( int $id ) use ( $wpdb ): void {
	// 模擬別的程序改了商品（修改時間換掉；直接寫資料表，不經 hook）。
	$wpdb->update( $wpdb->posts, [ 'post_modified' => '2001-01-01 00:00:00', 'post_modified_gmt' => '2001-01-01 00:00:00' ], [ 'ID' => $id ] ); // phpcs:ignore WordPress.DB
	clean_post_cache( $id );
	if ( class_exists( '\WC_Cache_Helper' ) ) {
		\WC_Cache_Helper::invalidate_cache_group( 'object_' . $id );
	}
};

// 測試用的欄位提供者：ysmcp03_140wr_cost（存 meta _ysmcp03_140wr_cost）＝成本，compute 出原價＝成本×2；值是 boom 時先跑 $on_boom 再寫入失敗。
$t_provider = new class() implements YSFieldProvider {
	/** @var callable|null */
	public static $on_boom = null;
	public function id(): string {
		return 'ysmcp03wr';
	}
	public function supports( string $object_type, string $subtype ): bool {
		return 'post' === $object_type && in_array( $subtype, [ 'product', 'product_variation' ], true );
	}
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		return [
			[
				'name'     => 'ysmcp03_140wr_cost',
				'label'    => '測試成本',
				'type'     => 'text',
				'writable' => true,
				'storage'  => [
					'kind' => 'meta',
					'key'  => '_ysmcp03_140wr_cost',
				],
			],
		];
	}
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		return [ 'ysmcp03_140wr_cost' => (string) get_post_meta( (int) $object_id, '_ysmcp03_140wr_cost', true ) ];
	}
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		$v   = (string) ( $values['ysmcp03_140wr_cost'] ?? '' );
		$out = [
			'prepared' => [ 'ysmcp03_140wr_cost' => $v ],
			'errors'   => [],
			'warnings' => [],
		];
		if ( is_numeric( $v ) ) {
			$out['props'] = [ 'regular_price' => (string) ( 2 * (float) $v ) ];
		}
		return $out;
	}
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		if ( 'boom' === ( $prepared['ysmcp03_140wr_cost'] ?? '' ) ) {
			if ( is_callable( self::$on_boom ) ) {
				call_user_func( self::$on_boom, (int) $object_id );
			}
			return new \WP_Error( 'ysmcp03_boom', '測試提供者故意寫入失敗' );
		}
		update_post_meta( (int) $object_id, '_ysmcp03_140wr_cost', (string) ( $prepared['ysmcp03_140wr_cost'] ?? '' ) );
		return true;
	}
};
$t_add(
	'ys_mcp_field_providers',
	static function ( $list ) use ( $t_provider ) {
		$list[] = $t_provider;
		return $list;
	}
);
$t_boom = static function ( ?callable $fn ) use ( $t_provider ): void {
	$cls           = get_class( $t_provider );
	$cls::$on_boom = $fn;
};

// 端到端（YSToolCaller）。
$t_mkagent = static function ( string $suffix ) use ( &$t_agents, $t_T, $t_admin ): int {
	$made = YSAgentRepository::create(
		[
			'name'    => $t_T . '-' . $suffix,
			'user_id' => $t_admin,
		],
		$t_admin
	);
	if ( is_wp_error( $made ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $made->get_error_message() );
	}
	$t_agents[] = (int) $made[0];
	return (int) $made[0];
};
$t_call = static function ( string $action, array $args ): array {
	YSWooImportTools::forget();
	YSWooImportCsv::forget();
	$res = YSToolCaller::call(
		141,
		[
			'name'      => YSAbilityPolicy::tool_name( 'ys-mcp/woocommerce-' . $action ),
			'arguments' => $args,
		]
	);
	$r   = (array) ( $res['result'] ?? [] );
	return [
		'error'       => true === ( $r['isError'] ?? null ),
		'code'        => (string) ( $r['structuredContent']['code'] ?? '' ),
		'approval_id' => (int) ( $r['structuredContent']['approval_id'] ?? 0 ),
		'sc'          => (array) ( $r['structuredContent'] ?? [] ),
		'text'        => (string) ( $r['content'][0]['text'] ?? '' ),
	];
};
$t_admin_only = static function ( int $approval_id ): bool {
	$row = $approval_id > 0 ? YSApprovalRepository::find( $approval_id ) : null;
	return is_array( $row ) && '' !== YSApprovalPreview::escalation( $row );
};

try {
	/* ───── R1 批次改狀態 ───── */
	$r = $t_imp(
		[
			[ 'sku' => $t_sku( 'b1' ), 'name' => $t_T . ' B1' ],
			[ 'sku' => $t_sku( 'b2' ), 'name' => $t_T . ' B2' ],
		]
	);
	$b1 = $t_pid( 'b1' );
	$b2 = $t_pid( 'b2' );
	$t_ok( '[R0] 建 2 個草稿', 2 === (int) ( $r['summary']['created'] ?? 0 ) && $b1 > 0 && $b2 > 0, $t_msg( $r ) );
	$in_pending = [ 'product_ids' => [ $b1, $b2 ], 'status' => 'pending' ];
	$in_publish = [ 'product_ids' => [ $b1 ], 'status' => 'publish' ];
	$t_ok(
		'[R1] 草稿 → 待審：不強制核准、風險 write；草稿 → 上架：強制核准、破壞性',
		false === YSWooBulkStatusTools::touches_live( $in_pending ) && YSAbilityPolicy::RISK_WRITE === YSWooBulkStatusTools::risk_when( $in_pending )
			&& true === YSWooBulkStatusTools::touches_live( $in_publish ) && YSAbilityPolicy::RISK_DESTRUCTIVE === YSWooBulkStatusTools::risk_when( $in_publish )
			&& true === YSWooBulkStatusTools::touches_live( [ 'product_ids' => [ $b1 ], 'status' => 'private' ] )
	);
	$pb2 = wc_get_product( $b2 );
	$pb2->set_status( 'publish' );
	$pb2->save();
	$t_ok( '[R1] 有一個原本已上架：改成草稿也強制核准、破壞性', true === YSWooBulkStatusTools::touches_live( [ 'product_ids' => [ $b1, $b2 ], 'status' => 'draft' ] ) && YSAbilityPolicy::RISK_DESTRUCTIVE === YSWooBulkStatusTools::risk_when( [ 'product_ids' => [ $b1, $b2 ], 'status' => 'draft' ] ) );
	$t_ok( '[R1] 工具定義有 approval_when 與 risk_when', is_callable( wp_get_ability( 'ys-mcp/woocommerce-products-bulk-status' )->get_meta_item( 'ys_approval_when' ) ) && is_callable( wp_get_ability( 'ys-mcp/woocommerce-products-bulk-status' )->get_meta_item( 'ys_risk_when' ) ) );

	$ag = $t_mkagent( 'agent' );
	YSGrantRepository::replace(
		$ag,
		[
			'ys-mcp/woocommerce-products-import'      => 'auto',
			'ys-mcp/woocommerce-products-import-file' => 'auto',
			'ys-mcp/woocommerce-import-job-get'       => 'auto',
			'ys-mcp/woocommerce-products-bulk-status' => 'auto',
		],
		YSGrantRepository::SET_BY_ADMIN
	);
	YSRequestContext::set( YSAgentRepository::find( $ag ), '127.0.0.1' );
	$e = $t_call( 'products-bulk-status', [ 'product_ids' => [ $b1 ], 'status' => 'pending' ] );
	$t_ok( '[R1] 授權自動、草稿 → 待審：直接執行', false === $e['error'] && 'pending' === get_post_status( $b1 ), $e['code'] . ' ' . $e['text'] );
	$e = $t_call( 'products-bulk-status', [ 'product_ids' => [ $b1 ], 'status' => 'publish' ] );
	$t_ok( '[R1] 授權自動（管理員設的）、改成上架：還是開核准單、只限網站管理員核准、狀態沒變（擋「先建草稿再批次上架」）', 'approval_required' === $e['code'] && $t_admin_only( $e['approval_id'] ) && 'pending' === get_post_status( $b1 ), $e['code'] . ' ' . $e['text'] );
	$e = $t_call( 'products-bulk-status', [ 'product_ids' => [ $b2 ], 'status' => 'draft' ] );
	$t_ok( '[R1] 已上架的改成草稿：開核准單、只限網站管理員', 'approval_required' === $e['code'] && $t_admin_only( $e['approval_id'] ) && 'publish' === get_post_status( $b2 ), $e['code'] . ' ' . $e['text'] );

	/* ───── R2 products-import／import-file 的破壞性 ───── */
	$t_ok(
		'[R2] products-import：上架的列 → 破壞性；草稿 → write',
		YSAbilityPolicy::RISK_DESTRUCTIVE === YSWooImportTools::risk_when( [ 'rows' => [ [ 'sku' => $t_sku( 'z1' ), 'name' => 'z', 'status' => 'publish' ] ] ] )
			&& YSAbilityPolicy::RISK_WRITE === YSWooImportTools::risk_when( [ 'rows' => [ [ 'sku' => $t_sku( 'z1' ), 'name' => 'z' ] ] ] )
			&& YSAbilityPolicy::RISK_DESTRUCTIVE === YSWooImportTools::risk_when( [ 'rows' => [ [ 'sku' => $t_sku( 'b2' ), 'name' => 'z' ] ] ] )
	);
	$t_ok( '[R2] products-import-file：dry_run → write；正式執行 → 破壞性', YSAbilityPolicy::RISK_WRITE === YSWooImportFileTools::risk_when( [ 'dry_run' => true ] ) && YSAbilityPolicy::RISK_DESTRUCTIVE === YSWooImportFileTools::risk_when( [ 'attachment_id' => 1 ] ) );
	$e = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_sku( 'p1' ), 'name' => $t_T . ' P1', 'status' => 'publish' ] ] ] );
	$t_ok( '[R2] 上架的列經 YSToolCaller：開核准單、只限網站管理員核准', 'approval_required' === $e['code'] && $t_admin_only( $e['approval_id'] ) && 0 === $t_pid( 'p1' ), $e['code'] . ' ' . $e['text'] );
	$cu_map = [
		'sku'   => 'sku',
		'name'  => 'name',
		'price' => 'regular_price',
	];
	$cu_att = $t_attach( 'r2.csv', $t_csv( [ 'sku', 'name', 'price' ], [ [ 'sku' => $t_sku( 'f9' ), 'name' => $t_T . ' F9', 'price' => '9' ] ] ) );
	$fx     = [
		'attachment_id' => $cu_att,
		'format'        => 'custom',
		'mapping'       => $cu_map,
	];
	$d      = $t_call( 'products-import-file', $fx + [ 'dry_run' => true ] );
	$e      = $t_call( 'products-import-file', $fx + [ 'expected_rows' => 1, 'file_hash' => (string) ( $d['sc']['file_hash'] ?? '' ) ] );
	$t_ok( '[R2] 檔案正式執行：開核准單、只限網站管理員核准', 'approval_required' === $e['code'] && $t_admin_only( $e['approval_id'] ), $e['code'] . ' ' . $e['text'] );
	$guide = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'guides/woocommerce-import.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$t_ok( '[R2] 指引寫明只有網站管理員能核准、批次改狀態上架要核准、核准綁比對結果', false !== strpos( $guide, '只有網站管理員能核准' ) && false !== strpos( $guide, '先建草稿、再批次上架' ) && false !== strpos( $guide, '核准之後這一列比對到的商品變了' ) );

	/* ───── R3 核准綁比對結果 ───── */
	$r  = $t_imp( [ [ 'sku' => $t_sku( 'f1' ), 'name' => $t_T . ' F1' ] ] );
	$f1 = $t_pid( 'f1' );
	$a1 = [ 'rows' => [ [ 'sku' => $t_sku( 'f1' ), 'name' => $t_T . ' F1 上架', 'status' => 'publish' ] ] ];
	$e  = $t_call( 'products-import', $a1 );
	$ap = $e['approval_id'] > 0 ? YSApprovalRepository::find( $e['approval_id'] ) : null;
	$st = is_array( $ap ) ? YSApprovalPreview::tool_state( (string) ( $ap['human_preview'] ?? '' ) ) : null;
	$t_ok( '[R3] 核准單記下每列指紋（更新 #F1 與修改時間）', 'approval_required' === $e['code'] && is_array( $st ) && 0 === strpos( (string) ( $st['fp'][0] ?? '' ), 'u' . $f1 . '@' ), $t_msg( $st ) );
	$t_touch( $f1 );
	if ( $e['approval_id'] > 0 ) {
		YSApprovalRepository::approve( $e['approval_id'], $t_admin, 24 );
		$e2 = $t_call( 'products-import', $a1 + [ '_ys_approval_id' => $e['approval_id'] ] );
		$t_ok( '[R3] 核准後商品被改過：那一列不寫、提示重新預覽', 'draft' === get_post_status( $f1 ) && false !== strpos( (string) wp_json_encode( $e2['sc'], JSON_UNESCAPED_UNICODE ) . $e2['text'], '核准之後' ), $e2['code'] . ' ' . $e2['text'] );
	}
	$e = $t_call( 'products-import', $a1 );
	if ( $e['approval_id'] > 0 ) {
		YSApprovalRepository::approve( $e['approval_id'], $t_admin, 24 );
		$e2 = $t_call( 'products-import', $a1 + [ '_ys_approval_id' => $e['approval_id'] ] );
		$t_ok( '[R3] 重新送核准、沒有變動：照寫（上架）', 'publish' === get_post_status( $f1 ), $e2['code'] . ' ' . $e2['text'] );
	} else {
		$t_ok( '[R3] 重新送核准', false, $e['code'] . ' ' . $e['text'] );
	}
	// 檔案：核准後商品被改 → 背景那一列標失敗。
	$f1_price = (string) wc_get_product( $f1 )->get_regular_price();
	$fatt     = $t_attach( 'r3.csv', $t_csv( [ 'sku', 'name', 'price' ], [ [ 'sku' => $t_sku( 'f1' ), 'name' => $t_T . ' F1', 'price' => '33' ] ] ) );
	$fx3      = [
		'attachment_id' => $fatt,
		'format'        => 'custom',
		'mapping'       => $cu_map,
	];
	$d        = $t_call( 'products-import-file', $fx3 + [ 'dry_run' => true ] );
	$go       = $fx3 + [ 'expected_rows' => 1, 'file_hash' => (string) ( $d['sc']['file_hash'] ?? '' ) ];
	$e        = $t_call( 'products-import-file', $go );
	if ( $e['approval_id'] > 0 ) {
		$t_touch( $f1 );
		YSApprovalRepository::approve( $e['approval_id'], $t_admin, 24 );
		$e2  = $t_call( 'products-import-file', $go + [ '_ys_approval_id' => $e['approval_id'] ] );
		$job = (string) ( $e2['sc']['job_id'] ?? '' );
		$j   = '' !== $job ? $t_finish( $job ) : null;
		$rr  = '' !== $job ? $t_rows( $job ) : [];
		$t_ok( '[R3] 檔案：核准後商品被改過 → 背景那一列標失敗、價格沒變', is_array( $j ) && 'failed' === ( $rr[0]['action'] ?? '' ) && false !== strpos( $t_errs( $rr[0] ?? [] ), '核准之後' ) && $f1_price === (string) wc_get_product( $f1 )->get_regular_price(), $t_msg( $rr ) . ' ' . $e2['text'] );
	} else {
		$t_ok( '[R3] 檔案正式執行開核准單', false, $e['code'] . ' ' . $e['text'] );
	}
	YSRequestContext::clear();

	/* ───── R4 中斷 ───── */
	// 照寫入流程做半成品：簽過的標記（stamp）→ 存檔 → 工作認領（claim）（W1）。
	$half = static function ( string $sku, string $tag ) use ( $t_T ): int {
		$p = new \WC_Product_Simple();
		$p->set_name( $t_T . ' 半成品' );
		$p->set_sku( $sku );
		$p->set_status( 'draft' );
		YSWooImportPartial::stamp( $p, $tag );
		$id = (int) $p->save();
		YSWooImportPartial::claim( $tag, [ $id ] );
		return $id;
	};
	$r4job = YSImportJobs::create( YSImportJobs::TYPE_SYNC, [ 'source' => $t_T ] );
	$tag   = YSWooImportPartial::job_tag( $r4job, 0 );
	$h1    = $half( $t_sku( 'h1' ), $tag );
	$tok   = YSWooImportPartial::begin( $tag );
	YSWooImportPartial::clean();
	$kept = 'draft' === get_post_status( $h1 );
	YSWooImportPartial::end( $tag, $tok );
	$t_ok( '[R4] 正在寫（標記的鎖有人拿）的商品不清', '' !== $tok && $kept );
	$pv = $t_prev( [ [ 'sku' => $t_sku( 'h1' ), 'name' => $t_T . ' H1' ] ] );
	$t_ok( '[R4] 預覽：帶標記的半成品當成不存在（新增、警告、SKU 不算重複）', 'create' === ( $pv['rows'][0]['action'] ?? '' ) && false !== strpos( $t_warn( $pv['rows'][0] ?? [] ), '寫到一半' ), $t_msg( $pv['rows'] ?? [] ) );
	$r = $t_imp( [ [ 'sku' => $t_sku( 'h1' ), 'name' => $t_T . ' H1' ] ] );
	$t_ok( '[R4] 同步匯入開始前把半成品移到垃圾桶，這一列新增成功', 'trash' === get_post_status( $h1 ) && 1 === (int) ( $r['summary']['created'] ?? 0 ) && $t_pid( 'h1' ) > 0 && ! YSWooImportPartial::marked( $t_pid( 'h1' ) ), $t_msg( $r ) );
	$t_ok( '[R4] 寫成功的商品沒有標記', ! metadata_exists( 'post', $t_pid( 'h1' ), YSWooImportPartial::META ) );

	// 背景：進行中那一列（第 2 次）標失敗、半成品清掉、往下跑。
	$ratt = $t_attach(
		'r4.csv',
		$t_csv(
			[ 'sku', 'name', 'price' ],
			[
				[ 'sku' => $t_sku( 'r4a' ), 'name' => $t_T . ' R4A', 'price' => '1' ],
				[ 'sku' => $t_sku( 'r4b' ), 'name' => $t_T . ' R4B', 'price' => '2' ],
			]
		)
	);
	$x   = $t_file( [ 'attachment_id' => $ratt, 'format' => 'custom', 'mapping' => $cu_map ] );
	$job = is_array( $x ) ? (string) $x['job_id'] : '';
	if ( '' !== $job ) {
		$c0   = (array) YSImportJobs::part( $job, 'c0' );
		$line = (int) ( $c0[0]['line'] ?? 0 );
		$h2   = $half( $t_sku( 'r4a' ), YSWooImportPartial::job_tag( $job, $line ) );
		YSImportJobs::set_part(
			$job,
			'w',
			[
				'base'     => 0,
				'inflight' => 0,
				'attempts' => 1,
				'done'     => [],
			]
		);
		$j  = $t_finish( $job );
		$rr = $t_rows( $job );
		$t_ok(
			'[R4] 背景：上次中斷的那一列不重試、標失敗；半成品移到垃圾桶；下一列照寫',
			is_array( $j ) && 'failed' === ( $rr[0]['action'] ?? '' ) && false !== strpos( $t_errs( $rr[0] ?? [] ), '程序中斷' ) && 'trash' === get_post_status( $h2 ) && 0 === $t_pid( 'r4a' ) && 'created' === ( $rr[1]['action'] ?? '' ) && $t_pid( 'r4b' ) > 0,
			$t_msg( $rr )
		);
	} else {
		$t_ok( '[R4] 建立背景工作', false, $t_msg( $x ) );
	}
	// 看門狗重排上限。
	$watt = $t_attach( 'r4w.csv', $t_csv( [ 'sku', 'name', 'price' ], [ [ 'sku' => $t_sku( 'r4w' ), 'name' => $t_T . ' R4W', 'price' => '1' ] ] ) );
	$x    = $t_file( [ 'attachment_id' => $watt, 'format' => 'custom', 'mapping' => $cu_map ] );
	$wjob = is_array( $x ) ? (string) $x['job_id'] : '';
	if ( '' !== $wjob ) {
		YSImportJobs::unschedule( $wjob );
		YSImportJobs::update( $wjob, [ 'watch_progress' => '0|0', 'watch_requeues' => YSImportJobs::MAX_REQUEUES ] );
		YSImportJobs::watch( $wjob );
		$wj = YSImportJobs::get( $wjob );
		YSImportJobs::unschedule( $wjob );
		$t_ok( '[R4] 看門狗連續 ' . YSImportJobs::MAX_REQUEUES . ' 次沒進展：工作標失敗並記原因', is_array( $wj ) && YSImportJobs::STATUS_FAILED === $wj['status'] && false !== strpos( (string) ( $wj['note'] ?? '' ), '看門狗' ), $t_msg( $wj ) );
	} else {
		$t_ok( '[R4] 建立看門狗測試工作', false, $t_msg( $x ) );
	}

	/* ───── R5 工作紀錄與鎖不放 wp_options ───── */
	$opt_like = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%ys\\_mcp\\_imp%' OR option_name LIKE '%ys\\_mcp\\_import%'" ); // phpcs:ignore WordPress.DB
	$o0       = $opt_like();
	$jid      = YSImportJobs::create( YSImportJobs::TYPE_IMAGES, [ 'source' => $t_T ] );
	YSImportJobs::set_part( $jid, 'x', [ 'a' => 1 ] );
	$lk   = YSImportLock::acquire( 'ysmcp03-' . $t_T );
	$held = YSImportLock::held( 'ysmcp03-' . $t_T );
	YSImportLock::release( 'ysmcp03-' . $t_T, $lk );
	$in_table = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSImportJobs::table() . ' WHERE job_id = %s', $jid ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[R5] 工作存在 jobs 資料表（' . YSImportJobs::table() . '）、wp_options 沒有多任何一列', '' !== $jid && 2 === $in_table && $o0 === $opt_like(), "rows={$in_table} opt {$o0}→" . $opt_like() );
	$t_ok( '[R5] 鎖用資料庫具名鎖：拿到時 held、放掉後不 held', '' !== $lk && $held && ! YSImportLock::held( 'ysmcp03-' . $t_T ) );
	$t_ok( '[R5] 資料表版本 ≥ 10、jobs 在建表與解除安裝清單', (int) YSTableMaker::DB_VERSION >= 10 && in_array( 'jobs', YSTableMaker::TABLES, true ) && in_array( 'jobs', YSUninstallCleaner::TABLES, true ) && ! in_array( 'jobs', YSTableMaker::missing_tables(), true ) );
	YSImportJobs::delete( $jid );

	/* ───── R6 分類索引 ───── */
	YSWooImportTerms::forget();
	$n1 = $t_T . ' 索引甲';
	$n2 = $t_T . ' 索引乙';
	$p0 = YSWooImportTerms::plan( 'product_cat', [ $n1 ], false );
	$ti = wp_insert_term( $n1, 'product_cat' );
	$tid = is_array( $ti ) ? (int) $ti['term_id'] : 0;
	$p1 = YSWooImportTerms::plan( 'product_cat', [ $n1 ], false );
	wp_update_term( $tid, 'product_cat', [ 'name' => $n2 ] );
	$p2 = YSWooImportTerms::plan( 'product_cat', [ $n2 ], false );
	$p3 = YSWooImportTerms::plan( 'product_cat', [ $n1 ], false );
	wp_delete_term( $tid, 'product_cat' );
	$p4 = YSWooImportTerms::plan( 'product_cat', [ $n2 ], false );
	$t_ok(
		'[R6] 索引讀一次後，新增、改名、刪除的詞由 hook 更新（不用重讀）',
		[] !== $p0['errors'] && YSWooImportTerms::loaded( 'product_cat' ) && [ $tid ] === array_map( 'intval', $p1['ids'] ) && [ $tid ] === array_map( 'intval', $p2['ids'] ) && [] !== $p3['errors'] && [] !== $p4['errors'],
		$t_msg( [ $p0, $p1, $p2, $p3, $p4 ] )
	);

	/* ───── R7 進度 ───── */
	if ( '' !== $job ) {
		$k = YSImportJobs::part( $job, 'k' );
		$s = YSImportJobs::part( $job, 's' );
		$t_ok( '[R7] SKU 表另存（k），進度（s）不帶 SKU', is_array( $k ) && isset( $k[ $t_sku( 'r4b' ) ] ) && is_array( $s ) && ! isset( $s['skus'] ) );
	}
	$table    = YSImportJobs::table();
	$sabotage = static function ( $q ) use ( $table ) {
		return ( is_string( $q ) && 0 === stripos( ltrim( $q ), 'INSERT INTO ' . $table ) ) ? '' : $q;
	};
	$t_add( 'query', $sabotage );
	$x = $t_file( [ 'attachment_id' => $ratt, 'format' => 'custom', 'mapping' => $cu_map ] );
	$t_remove( 'query', $sabotage );
	$t_ok( '[R7] 工作資料寫不進資料庫：不建工作、回錯誤', 'ys_mcp_import_job_write' === $t_code( $x ), $t_msg( $x ) );
	$x7   = $t_file( [ 'attachment_id' => $watt, 'format' => 'custom', 'mapping' => $cu_map, 'on_existing' => 'update' ] );
	$job7 = is_array( $x7 ) ? (string) $x7['job_id'] : '';
	if ( '' !== $job7 ) {
		$jr        = $job7;
		$sab_w     = static function ( $q ) use ( $table, $jr ) {
			return ( is_string( $q ) && 0 === stripos( ltrim( $q ), 'INSERT INTO ' . $table ) && false !== strpos( $q, "'" . $jr . "', 'w'" ) ) ? '' : $q;
		};
		$name_before = (string) get_the_title( $t_pid( 'r4w' ) );
		$t_add( 'query', $sab_w );
		YSImportJobs::run_now( $job7 );
		$t_remove( 'query', $sab_w );
		$j7 = YSImportJobs::get( $job7 );
		$t_ok( '[R7] 背景進度寫不進去：停下來、工作標失敗、沒有寫商品', is_array( $j7 ) && YSImportJobs::STATUS_FAILED === $j7['status'] && 0 === (int) ( ( YSImportJobs::part( $job7, 's' ) )['cursor'] ?? 0 ), $t_msg( $j7 ) . ' ' . $name_before );
	}

	/* ───── R8 失敗還原不蓋同時間的庫存 ───── */
	$r  = $t_imp( [ [ 'sku' => $t_sku( 'st' ), 'name' => $t_T . ' ST', 'regular_price' => '100', 'manage_stock' => true, 'stock_quantity' => 10 ] ] );
	$st = $t_pid( 'st' );
	$t_boom(
		static function ( int $oid ) use ( $wpdb, $st ): void {
			if ( $oid === $st ) {
				// 別的程序（不經 hook）同時改了庫存。
				$wpdb->update( $wpdb->postmeta, [ 'meta_value' => '7' ], [ 'post_id' => $st, 'meta_key' => '_stock' ] ); // phpcs:ignore WordPress.DB
			}
		}
	);
	$r = $t_imp( [ [ 'sku' => $t_sku( 'st' ), 'name' => $t_T . ' ST 改', 'fields' => [ 'ysmcp03_140wr_cost' => 'boom' ] ] ] );
	$t_boom( null );
	wp_cache_delete( $st, 'post_meta' );
	clean_post_cache( $st );
	$stock = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock'", $st ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[R8] 失敗還原：名稱回原樣、同時間被改的庫存（7）不被蓋回', 1 === (int) ( $r['summary']['failed'] ?? 0 ) && $t_T . ' ST' === get_the_title( $st ) && 7 === (int) $stock, $t_msg( $r ) . ' stock=' . $stock );

	/* ───── R9 job-get 只讀 ───── */
	$x9   = $t_file( [ 'attachment_id' => $watt, 'format' => 'custom', 'mapping' => $cu_map, 'on_existing' => 'skip' ] );
	$job9 = is_array( $x9 ) ? (string) $x9['job_id'] : '';
	if ( '' !== $job9 ) {
		YSImportJobs::unschedule( $job9 );
		$s9              = (array) YSImportJobs::part( $job9, 's' );
		$s9['cursor']    = 1;
		$s9['rows_done'] = true;
		YSImportJobs::set_part( $job9, 's', $s9 );
		$g  = YSWooImportFileTools::job_get( [ 'job_id' => $job9 ] );
		$j9 = YSImportJobs::get( $job9 );
		$t_ok( '[R9] job-get：做完但還沒標記 → 回「收尾中」、不改工作紀錄', is_array( $g ) && false !== strpos( (string) $g['next'], '收尾中' ) && '' === (string) $j9['finished'], $t_msg( $g ) );
		YSImportJobs::maybe_finish( $job9 );
		$t_ok( '[R9] 背景程序（maybe_finish）才標成 done', YSImportJobs::STATUS_DONE === ( YSImportJobs::get( $job9 )['status'] ?? '' ) );
	}

	/* ───── R10／11 attachment_id ───── */
	require_once ABSPATH . 'wp-admin/includes/user.php';
	$uid = wp_insert_user(
		[
			'user_login' => $t_T . '-u',
			'user_pass'  => wp_generate_password( 20 ),
			'user_email' => $t_T . '-u@example.invalid',
			'role'       => 'author',
		]
	);
	$uid = is_wp_error( $uid ) ? 0 : (int) $uid;
	if ( $uid > 0 ) {
		$t_users[] = $uid;
	}
	$png  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	$priv = $t_attach( 'priv.png', $png, 'image/png', [ 'post_status' => 'private', 'post_author' => $uid ] );
	$pub  = $t_attach( 'pub.png', $png, 'image/png', [ 'post_author' => $uid ] );
	$pub2 = $t_attach( 'pub2.png', $png, 'image/png', [ 'post_author' => $uid ] );
	$deny = $t_deny( [ 'read_private_posts', 'edit_others_posts' ] );
	$t_add( 'user_has_cap', $deny );
	$pv  = $t_prev( [ [ 'sku' => $t_sku( 'i1' ), 'name' => $t_T . ' I1', 'images' => [ [ 'attachment_id' => $priv ] ] ] ] );
	$r   = $t_imp( [ [ 'sku' => $t_sku( 'i2' ), 'name' => $t_T . ' I2', 'images' => [ [ 'attachment_id' => $pub, 'alt' => '不該寫' ] ] ] ] );
	$t_remove( 'user_has_cap', $deny );
	$t_ok( '[R10] 讀不到的私人附件（read_post）：那一列不合格', 'error' === ( $pv['rows'][0]['action'] ?? '' ) && false !== strpos( $t_errs( $pv['rows'][0] ?? [] ), (string) $priv ), $t_msg( $pv['rows'] ?? [] ) );
	$t_ok( '[R11] 不能編輯別人的附件：照用，但不補替代文字', 1 === (int) ( $r['summary']['created'] ?? 0 ) && $pub === (int) $t_prod( 'i2' )->get_image_id() && '' === (string) get_post_meta( $pub, '_wp_attachment_image_alt', true ), $t_msg( $r ) );
	$r = $t_imp( [ [ 'sku' => $t_sku( 'i3' ), 'name' => $t_T . ' I3', 'images' => [ [ 'attachment_id' => $pub, 'alt' => '補上的' ] ] ] ] );
	$t_ok( '[R11] 能編輯：空的替代文字補上', 1 === (int) ( $r['summary']['created'] ?? 0 ) && '補上的' === (string) get_post_meta( $pub, '_wp_attachment_image_alt', true ), $t_msg( $r ) );
	$r = $t_imp( [ [ 'sku' => $t_sku( 'i4' ), 'name' => $t_T . ' I4', 'images' => [ [ 'attachment_id' => $pub2, 'alt' => '會退回' ] ], 'fields' => [ 'ysmcp03_140wr_cost' => 'boom' ] ] ] );
	$t_ok( '[R11] 那一列失敗：補上的替代文字拿掉', 1 === (int) ( $r['summary']['failed'] ?? 0 ) && '' === (string) get_post_meta( $pub2, '_wp_attachment_image_alt', true ), $t_msg( $r ) );

	/* ───── R12 compute 合併後再查 ───── */
	$r  = $t_imp( [ [ 'sku' => $t_sku( 'c1' ), 'name' => $t_T . ' C1', 'regular_price' => '100' ] ] );
	$pv = $t_prev( [ [ 'sku' => $t_sku( 'c1' ), 'sale_price' => '30', 'fields' => [ 'ysmcp03_140wr_cost' => '10' ] ] ] );
	$t_ok( '[R12] compute 算出原價 20、這一列特價 30：合併後查出特價不低於原價', 'error' === ( $pv['rows'][0]['action'] ?? '' ) && false !== strpos( $t_errs( $pv['rows'][0] ?? [] ), 'sale_price（30）要低於 regular_price（20）' ), $t_msg( $pv['rows'] ?? [] ) );

	/* ───── R13 還原刪詞看 term_relationships ───── */
	$other = $t_pid( 'c1' );
	$cat_a = $t_T . ' 還原甲';
	$t_boom(
		static function ( int $oid ) use ( $wpdb, $cat_a, $other ): void {
			unset( $oid );
			$term = get_term_by( 'name', $cat_a, 'product_cat' );
			if ( $term ) {
				// 別的程序同時把這個新分類掛到別的商品（直接寫，不更新 count）。
				$wpdb->insert( $wpdb->term_relationships, [ 'object_id' => $other, 'term_taxonomy_id' => (int) $term->term_taxonomy_id, 'term_order' => 0 ] ); // phpcs:ignore WordPress.DB
			}
		}
	);
	$r = $t_imp( [ [ 'sku' => $t_sku( 'k1' ), 'name' => $t_T . ' K1', 'categories' => [ $cat_a ], 'fields' => [ 'ysmcp03_140wr_cost' => 'boom' ] ] ], [ 'create_missing_terms' => true ] );
	$t_boom( null );
	$ka = get_term_by( 'name', $cat_a, 'product_cat' );
	$t_ok( '[R13] 這一列建的分類被別的商品掛上：還原時不刪', 1 === (int) ( $r['summary']['failed'] ?? 0 ) && $ka instanceof \WP_Term, $t_msg( $r ) );
	$cat_b = $t_T . ' 還原乙';
	$r     = $t_imp( [ [ 'sku' => $t_sku( 'k2' ), 'name' => $t_T . ' K2', 'categories' => [ $cat_b ], 'fields' => [ 'ysmcp03_140wr_cost' => 'boom' ] ] ], [ 'create_missing_terms' => true ] );
	$t_ok( '[R13] 沒有任何物件掛著：還原時刪掉', 1 === (int) ( $r['summary']['failed'] ?? 0 ) && false === get_term_by( 'name', $cat_b, 'product_cat' ), $t_msg( $r ) );
	if ( $ka instanceof \WP_Term ) {
		$wpdb->delete( $wpdb->term_relationships, [ 'object_id' => $other, 'term_taxonomy_id' => (int) $ka->term_taxonomy_id ] ); // phpcs:ignore WordPress.DB
	}

	/* ───── R14 代理撤銷 ───── */
	$ag2 = $t_mkagent( 'agent2' );
	YSRequestContext::set( YSAgentRepository::find( $ag2 ), '127.0.0.1' );
	$att14 = $t_attach( 'r14.csv', $t_csv( [ 'sku', 'name', 'price' ], [ [ 'sku' => $t_sku( 'r14' ), 'name' => $t_T . ' R14', 'price' => '1' ] ] ) );
	$x14   = $t_file( [ 'attachment_id' => $att14, 'format' => 'custom', 'mapping' => $cu_map ] );
	YSRequestContext::clear();
	$job14 = is_array( $x14 ) ? (string) $x14['job_id'] : '';
	if ( '' !== $job14 ) {
		$rec = YSImportJobs::get( $job14 );
		YSAgentRepository::revoke( $ag2 );
		$j14 = $t_finish( $job14 );
		$t_ok( '[R14] 工作記下代理；代理撤銷後背景工作取消、記原因、沒有寫商品', $ag2 === (int) ( $rec['agent_id'] ?? 0 ) && is_array( $j14 ) && YSImportJobs::STATUS_CANCELLED === $j14['status'] && false !== strpos( (string) ( $j14['note'] ?? '' ), '撤銷' ) && 0 === $t_pid( 'r14' ), $t_msg( $j14 ) );
	} else {
		$t_ok( '[R14] 建立工作', false, $t_msg( $x14 ) );
	}

	/* ───── R15 CSV meta 欄用 storage 的 meta key ───── */
	$wc15 = $t_attach(
		'r15.csv',
		$t_csv(
			[ 'Type', 'SKU', 'Name', 'Meta: _ysmcp03_140wr_cost', 'Meta: ysmcp03_140wr_cost' ],
			[
				[
					'Type'                       => 'simple',
					'SKU'                        => $t_sku( 'm1' ),
					'Name'                       => $t_T . ' M1',
					'Meta: _ysmcp03_140wr_cost'  => '15',
					'Meta: ysmcp03_140wr_cost'   => '99',
				],
			]
		)
	);
	YSWooImportCsv::forget();
	$d   = YSWooImportFileTools::import_file( [ 'attachment_id' => $wc15, 'format' => 'woocommerce', 'dry_run' => true ] );
	$pr0 = is_array( $d ) ? (array) ( $d['rows'][0]['parsed'] ?? [] ) : [];
	$t_ok(
		'[R15] meta 欄用實際存的 meta key 對（_ysmcp03_140wr_cost → 欄位 ysmcp03_140wr_cost）；只跟欄位名稱一樣的欄不算',
		is_array( $d ) && 'fields.ysmcp03_140wr_cost' === ( $d['columns']['used']['meta:_ysmcp03_140wr_cost'] ?? '' ) && [ 'ysmcp03_140wr_cost' => '15' ] === ( $pr0['fields'] ?? null ) && in_array( 'meta:ysmcp03_140wr_cost', $d['columns']['ignored'], true ),
		$t_msg( $d )
	);
	if ( $t_acf ) {
		$cat15 = wp_insert_term( $t_T . ' ACF分類', 'product_cat' );
		$cslug = is_array( $cat15 ) ? (string) get_term( (int) $cat15['term_id'], 'product_cat' )->slug : '';
		$t_acf_g = 'group_ysmcp03_140wr';
		acf_add_local_field_group(
			[
				'key'      => $t_acf_g,
				'title'    => $t_T . ' 群組',
				'fields'   => [
					[
						'key'   => 'field_ysmcp03_140wr_acf',
						'label' => '測試 ACF',
						'name'  => 'ysmcp03_140wr_acf',
						'type'  => 'text',
					],
				],
				'location' => [
					[
						[
							'param'    => 'post_taxonomy',
							'operator' => '==',
							'value'    => 'product_cat:' . $cslug,
						],
					],
				],
			]
		);
		$names0 = array_column( YSFieldRegistry::schema( 'post', 'product', 0 ), 'name' );
		$t_ok( '[R15] 前提：依分類限定的 ACF 群組，新商品（ID 0）看不到', ! in_array( 'ysmcp03_140wr_acf', $names0, true ) );
		$r = $t_imp( [ [ 'sku' => $t_sku( 'a1' ), 'name' => $t_T . ' A1', 'categories' => [ $t_T . ' ACF分類' ], 'fields' => [ 'ysmcp03_140wr_acf' => '列匯入' ] ] ] );
		$t_ok( '[R15] 列匯入：新商品照預計的分類判斷 ACF 群組，寫入', 1 === (int) ( $r['summary']['created'] ?? 0 ) && '列匯入' === (string) get_post_meta( $t_pid( 'a1' ), 'ysmcp03_140wr_acf', true ), $t_msg( $r ) );
		$acf_csv = $t_attach(
			'r15acf.csv',
			$t_csv(
				[ 'Type', 'SKU', 'Name', 'Categories', 'Meta: ysmcp03_140wr_acf' ],
				[
					[
						'Type'                    => 'simple',
						'SKU'                     => $t_sku( 'a2' ),
						'Name'                    => $t_T . ' A2',
						'Categories'              => $t_T . ' ACF分類',
						'Meta: ysmcp03_140wr_acf' => '檔案匯入',
					],
				]
			)
		);
		$x = $t_file( [ 'attachment_id' => $acf_csv, 'format' => 'woocommerce' ] );
		$j = is_array( $x ) ? $t_finish( (string) $x['job_id'] ) : null;
		$t_ok( '[R15] 檔案匯入：meta 欄逐列照預計的分類再對到 ACF 欄位、寫入', is_array( $j ) && '檔案匯入' === (string) get_post_meta( $t_pid( 'a2' ), 'ysmcp03_140wr_acf', true ), $t_msg( $x ) . ' ' . $t_msg( is_array( $j ) ? $t_rows( (string) $x['job_id'] ) : [] ) );
	} else {
		$t_skipf( '[R15] ACF 依分類限定的群組', 'ACF 沒有啟用' );
	}

	/* ───── R16 Rank Math schema ───── */
	if ( ! $t_rm ) {
		$t_skipf( '[R16] Rank Math schema', 'Rank Math 沒有啟用' );
	} elseif ( ! current_user_can( 'rank_math_onpage_snippet' ) ) {
		$t_skipf( '[R16] Rank Math schema', '管理員沒有 rank_math_onpage_snippet' );
	} else {
		$short  = 's-ysmcp03' . substr( md5( $t_T ), 0, 8 );
		$schema = static fn( string $name ): array => [
			'@type'       => 'WooCommerceProduct',
			'metadata'    => [
				'title'     => 'WooCommerce Product',
				'type'      => 'template',
				'shortcode' => $short,
				'isPrimary' => true,
			],
			'name'        => $name,
			'description' => '<script>x</script>%seo_description%',
		];
		$pv = $t_prev( [ [ 'sku' => $t_sku( 's1' ), 'name' => $t_T . ' S1', 'rank_math' => [ 'rich_snippet' => 'product', 'schema' => [ 'WooCommerceProduct' => $schema( 'v1' ) ] ] ] ] );
		$t_ok( '[R16] 預覽標出 rank_math_schema_WooCommerceProduct 與 rich_snippet', 'create' === ( $pv['rows'][0]['action'] ?? '' ) && false !== strpos( (string) wp_json_encode( $pv['rows'][0], JSON_UNESCAPED_UNICODE ), 'rank_math_schema_WooCommerceProduct' ) && false !== strpos( (string) wp_json_encode( $pv['rows'][0], JSON_UNESCAPED_UNICODE ), 'rank_math_rich_snippet' ), $t_msg( $pv['rows'] ?? [] ) );
		$r   = $t_imp( [ [ 'sku' => $t_sku( 's1' ), 'name' => $t_T . ' S1', 'rank_math' => [ 'rich_snippet' => 'product', 'schema' => [ 'WooCommerceProduct' => $schema( 'v1' ) ] ] ] ] );
		$s1  = $t_pid( 's1' );
		$sm  = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = 'rank_math_schema_WooCommerceProduct'", $s1 ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$val = isset( $sm[0] ) ? maybe_unserialize( $sm[0]['meta_value'] ) : null;
		$t_ok(
			'[R16] 寫入：rich_snippet、schema 照 Rank Math 的格式（@type、metadata、清掉標籤）、捷徑 meta 指到 meta id',
			1 === (int) ( $r['summary']['created'] ?? 0 ) && 'product' === get_post_meta( $s1, 'rank_math_rich_snippet', true ) && 1 === count( (array) $sm ) && is_array( $val ) && 'WooCommerceProduct' === ( $val['@type'] ?? '' ) && 'v1' === ( $val['name'] ?? '' )
				&& false === strpos( (string) ( $val['description'] ?? '' ), '<script' ) && (string) ( $sm[0]['meta_id'] ?? '' ) === (string) get_post_meta( $s1, 'rank_math_shortcode_schema_' . $short, true ),
			$t_msg( $r ) . ' ' . $t_msg( $sm )
		);
		$r  = $t_imp( [ [ 'sku' => $t_sku( 's1' ), 'rank_math' => [ 'schema' => [ 'WooCommerceProduct' => $schema( 'v2' ) ] ] ] ] );
		$sm = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = 'rank_math_schema_WooCommerceProduct'", $s1 ) ); // phpcs:ignore WordPress.DB
		$t_ok( '[R16] 同類型再匯入：整個換掉（還是 1 個）', 1 === (int) ( $r['summary']['updated'] ?? 0 ) && 1 === count( (array) $sm ) && 'v2' === ( maybe_unserialize( $sm[0] )['name'] ?? '' ), $t_msg( $r ) );
		$r  = $t_imp( [ [ 'sku' => $t_sku( 's1' ), 'rank_math' => [ 'schema' => [ 'WooCommerceProduct' => $schema( 'v3' ) ] ], 'fields' => [ 'ysmcp03_140wr_cost' => 'boom' ] ] ] );
		$sm = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = 'rank_math_schema_WooCommerceProduct'", $s1 ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$t_ok( '[R16] 那一列失敗：schema 與捷徑還原', 1 === (int) ( $r['summary']['failed'] ?? 0 ) && 1 === count( (array) $sm ) && 'v2' === ( maybe_unserialize( $sm[0]['meta_value'] )['name'] ?? '' ) && (string) $sm[0]['meta_id'] === (string) get_post_meta( $s1, 'rank_math_shortcode_schema_' . $short, true ), $t_msg( $r ) . ' ' . $t_msg( $sm ) );
		$bad = [
			'沒有 metadata'      => [ 'WooCommerceProduct' => [ '@type' => 'WooCommerceProduct' ] ],
			'@type 跟鍵對不上'   => [ 'WooCommerceProduct' => [ '@type' => 'Article', 'metadata' => [] ] ],
			'不是物件'           => 'abc',
		];
		$bad_ok = true;
		foreach ( $bad as $label => $v ) {
			$pv     = $t_prev( [ [ 'sku' => $t_sku( 's1' ), 'rank_math' => [ 'schema' => $v ] ] ] );
			$bad_ok = $bad_ok && 'error' === ( $pv['rows'][0]['action'] ?? '' );
		}
		$pv     = $t_prev( [ [ 'sku' => $t_sku( 's1' ), 'rank_math' => [ 'rich_snippet' => 'bogus' ] ] ] );
		$bad_ok = $bad_ok && 'error' === ( $pv['rows'][0]['action'] ?? '' );
		$t_ok( '[R16] 拒絕：沒有 metadata、@type 對不上、不是物件、rich_snippet 不在選項', $bad_ok );
		$r = $t_imp( [ [ 'sku' => $t_sku( 's1' ), 'rank_math' => [ 'schema' => null ] ] ] );
		$t_ok( '[R16] schema: null 刪掉全部 schema 與捷徑', 1 === (int) ( $r['summary']['updated'] ?? 0 ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE 'rank\\_math\\_schema\\_%%'", $s1 ) ) && ! metadata_exists( 'post', $s1, 'rank_math_shortcode_schema_' . $short ), $t_msg( $r ) ); // phpcs:ignore WordPress.DB
		// CSV：Meta: rank_math_schema_WooCommerceProduct（PHP 序列化）、Meta: rank_math_rich_snippet。
		$rm_csv = $t_attach(
			'r16.csv',
			$t_csv(
				[ 'Type', 'SKU', 'Name', 'Meta: rank_math_rich_snippet', 'Meta: rank_math_schema_WooCommerceProduct' ],
				[
					[
						'Type'                                     => 'simple',
						'SKU'                                      => $t_sku( 's2' ),
						'Name'                                     => $t_T . ' S2',
						'Meta: rank_math_rich_snippet'             => 'product',
						'Meta: rank_math_schema_WooCommerceProduct' => serialize( $schema( 'csv' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
					],
				]
			)
		);
		YSWooImportCsv::forget();
		$d = YSWooImportFileTools::import_file( [ 'attachment_id' => $rm_csv, 'format' => 'woocommerce', 'dry_run' => true ] );
		$x = $t_file( [ 'attachment_id' => $rm_csv, 'format' => 'woocommerce' ] );
		$j = is_array( $x ) ? $t_finish( (string) $x['job_id'] ) : null;
		$s2 = $t_pid( 's2' );
		$v2 = $s2 > 0 ? get_post_meta( $s2, 'rank_math_schema_WooCommerceProduct', true ) : null;
		$t_ok( '[R16] CSV 的 meta 欄：rich_snippet 與 schema（序列化）匯入，不再略過', is_array( $d ) && ! in_array( 'meta:rank_math_schema_WooCommerceProduct', $d['columns']['ignored'], true ) && is_array( $j ) && 'product' === get_post_meta( $s2, 'rank_math_rich_snippet', true ) && is_array( $v2 ) && 'csv' === ( $v2['name'] ?? '' ), $t_msg( $d ) . ' ' . $t_msg( is_array( $x ) ? $t_rows( (string) $x['job_id'] ) : $x ) );
	}

	/* ───── R17 實體行號 ───── */
	$rec = YSWooImportCsv::records( "a,b\n\"x\ny\nz\",1\nq,2\n" );
	$t_ok( '[R17] 多行儲存格：第二筆資料在實體第 5 行', is_array( $rec ) && 2 === (int) $rec['records'][0]['line'] && 5 === (int) $rec['records'][1]['line'], $t_msg( $rec ) );
	$att17 = $t_attach(
		'r17.csv',
		$t_csv(
			[ 'sku', 'name', 'price' ],
			[
				[ 'sku' => $t_sku( 'l1' ), 'name' => $t_T . " L1\n第二行\n第三行", 'price' => '1' ],
				[ 'sku' => $t_sku( 'l2' ), 'name' => $t_T . ' L2', 'price' => '-5' ],
			]
		)
	);
	YSWooImportCsv::forget();
	$d = YSWooImportFileTools::import_file( [ 'attachment_id' => $att17, 'format' => 'custom', 'mapping' => $cu_map, 'dry_run' => true ] );
	$t_ok( '[R17] dry_run 的錯誤列帶實體行號（第 5 行）', is_array( $d ) && 5 === (int) ( $d['rows'][1]['row'] ?? 0 ) && 'error' === ( $d['rows'][1]['action'] ?? '' ), $t_msg( $d['rows'] ?? $d ) );

	/* ───── I8 getMessage ───── */
	$bad = [];
	foreach ( [ 'src/Import', 'src/Tools/WooCommerce/Import' ] as $dir ) {
		foreach ( (array) glob( YS_MCP_PLUGIN_DIR . $dir . '/*.php' ) as $file ) {
			foreach ( (array) file( (string) $file ) as $n => $line ) {
				if ( false !== strpos( (string) $line, 'getMessage()' ) && false === strpos( (string) $line, 'error_log' ) ) {
					$bad[] = basename( (string) $file ) . ':' . ( $n + 1 );
				}
			}
		}
	}
	$t_ok( '[I8] 匯入程式的 getMessage() 只寫 error_log', [] === $bad, implode( '、', $bad ) );
} catch ( \Throwable $e ) {
	$t_ok( '[例外] ' . get_class( $e ), false, $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	/* ───── 清理 ───── */
	if ( class_exists( YSRequestContext::class ) ) {
		YSRequestContext::clear();
	}
	wp_set_current_user( $t_admin );
	$t_boom( null );
	foreach ( $t_filters as $f ) {
		if ( 'pre_http_request' !== $f[0] ) {
			remove_filter( $f[0], $f[1], $f[2] );
		}
	}
	if ( '' !== $t_acf_g && function_exists( 'acf_remove_local_field_group' ) ) {
		acf_remove_local_field_group( $t_acf_g );
	}
	foreach ( array_diff( YSImportJobs::all_ids(), $t_jobs0 ) as $jid ) {
		YSImportJobs::unschedule( $jid );
		YSImportJobs::delete( $jid );
	}
	$t_ok( '[清理] 測具建的匯入工作都刪掉', [] === array_diff( YSImportJobs::all_ids(), $t_jobs0 ) );
	$like = '%' . $wpdb->esc_like( $t_T ) . '%';
	$pids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_title LIKE %s UNION SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s", $like, $like ) ); // phpcs:ignore WordPress.DB
	foreach ( array_map( 'intval', (array) $pids ) as $pid ) {
		$post = get_post( $pid );
		if ( ! $post || ! in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
			continue;
		}
		$prod = wc_get_product( $pid );
		if ( $prod && ( false !== strpos( (string) $prod->get_name( 'edit' ), $t_T ) || false !== strpos( (string) $prod->get_sku( 'edit' ), $t_T ) ) ) {
			if ( $prod->is_type( 'variable' ) ) {
				foreach ( $prod->get_children() as $cid ) {
					wp_delete_post( (int) $cid, true );
				}
			}
			$prod->delete( true );
		}
		if ( get_post( $pid ) && ( false !== strpos( (string) $post->post_title, $t_T ) || false !== strpos( (string) get_post_meta( $pid, '_sku', true ), $t_T ) ) ) {
			wp_delete_post( $pid, true );
		}
	}
	$left_p = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_title LIKE %s", $like ) ) // phpcs:ignore WordPress.DB
		+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s", $like ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] 測具建的商品都刪掉', 0 === $left_p, 'left=' . $left_p );
	foreach ( array_unique( $t_atts ) as $aid ) {
		if ( $aid > 0 && 'attachment' === get_post_type( $aid ) ) {
			wp_delete_attachment( (int) $aid, true );
		}
	}
	$left_a = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ( post_title LIKE %s OR guid LIKE %s )", $like, $like ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] 測具的附件都刪掉', 0 === $left_a, 'left=' . $left_a );
	$terms = get_terms(
		[
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'search'     => $t_T,
			'fields'     => 'ids',
		]
	);
	foreach ( is_array( $terms ) ? $terms : [] as $tid ) {
		$term = get_term( (int) $tid, 'product_cat' );
		if ( $term && ! is_wp_error( $term ) && false !== strpos( $term->name, $t_T ) ) {
			wp_delete_term( (int) $tid, 'product_cat' );
		}
	}
	$left_t = count(
		(array) get_terms(
			[
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'search'     => $t_T,
				'fields'     => 'ids',
			]
		)
	);
	$t_ok( '[清理] 測具建的分類都刪掉', 0 === $left_t, 'terms=' . $left_t );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $t_users as $uid ) {
		$u = get_userdata( $uid );
		if ( $u && 0 === strpos( $u->user_login, 'ysmcp03-140wr-' ) ) {
			wp_delete_user( $uid );
		}
	}
	$t_ok( '[清理] 測試使用者刪掉', [] === array_filter( $t_users, static fn( int $uid ): bool => false !== get_userdata( $uid ) ) );
	foreach ( $t_agents as $aid ) {
		$ag = YSAgentRepository::find( $aid );
		if ( is_array( $ag ) && 0 === strpos( (string) $ag['name'], $t_T ) ) {
			YSAgentRepository::revoke( $aid );
			YSAgentRepository::delete( $aid );
		}
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $aid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $aid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	$left_g = 0;
	foreach ( $t_agents as $aid ) {
		$left_g += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $aid ) ) // phpcs:ignore WordPress.DB
			+ (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $aid ) ) // phpcs:ignore WordPress.DB
			+ ( null !== YSAgentRepository::find( $aid ) ? 1 : 0 );
	}
	$t_ok( '[清理] 測試代理、核准單、稽核紀錄刪掉', 0 === $left_g, 'left=' . $left_g );
	remove_filter( 'pre_http_request', $t_http, PHP_INT_MAX );
	echo "小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
	if ( $t_fail > 0 ) {
		exit( 1 );
	}
}
