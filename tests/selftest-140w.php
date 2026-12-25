<?php
/**
 * YS MCP 1.4.0 自我測試（W 線）：WooCommerce 批次上架與匯入。
 *
 * 用法（DEV，要裝並啟用 WooCommerce；Rank Math 有啟用時多測 SEO 欄位）：
 * wp eval-file <外掛目錄>/tests/selftest-140w.php --user=<管理員>
 *
 * 涵蓋（編號＝測項分組）：
 * 1 註冊：6 支工具（風險、能力、條件核准回呼、schema 上限）、woocommerce 包 22 支、指引 woocommerce-import。
 * 2 預覽與驗證：建立／更新判斷、要新增的分類、核准判斷；每條拒絕（分類找不到、特價、庫存、HTML、類型、重複 SKU、全域屬性、變體缺屬性、SSRF 圖片網址）。
 * 3 建立：簡單（分類路徑、標籤、品牌、庫存、尺寸、匯入鍵、延後的追加銷售）、可變（全域＋自訂屬性、變體、預設屬性、停用變體）、外部、組合（延後的子商品）。
 * 4 更新：update_fields、on_existing／on_missing skip、match_by import_key／id、變體更新與新增（其他不動）、樂觀鎖過期、不能改類型。
 * 5 Rank Math：寫入與讀回、清除、拒絕（沒啟用時只警告）。
 * 6 欄位層：已註冊的 meta、compute 算出的價格套到商品與變體、衝突、未知欄位。
 * 7 失敗還原：新增時變體寫到一半出錯（商品、變體、新分類都刪掉）、更新時出錯（名稱、變體價格、修改時間回到原樣）、欄位層寫入失敗。
 * 8 圖片：背景下載（測具假的 PNG 回應）、重用、下載失敗回報、已上架商品換圖等新圖下載完、attachment_id 直接用。
 * 9 CSV（WooCommerce 格式）：dry_run 解析（跳脫逗號、\n、公式前置單引號、meta 欄去向）、確認參數、Action Scheduler 執行、結果。
 * 10 CSV（WebToffee 格式）：tax:、meta:、attribute:、變體列、圖片欄；match_by=id＋on_existing=skip。
 * 11 CSV（自訂對應）：mapping、清單分隔、Big5、網址來源、每條拒絕。
 * 12 背景工作：分段（時間預算）、錯誤游標分頁、取消。
 * 13 端到端（YSToolCaller）：草稿直接執行、上架開核准單→核准→重送、要核准時有不合格的列不開單、授權設成要核准、更新已上架商品、檔案 dry_run 與正式執行、批次改狀態。
 * 14 權限：shop_manager 可以、沒有 publish_products 不能上架、沒有 edit_product 不能改那個商品、不能新增分類、投稿者不能用、看不到別人的工作。
 * 15 批次改狀態：驗證、預覽、上架、垃圾桶、還原。
 * 16 解除安裝：清空工作資料表與排程（站上原本就有匯入工作時不跑）。
 *
 * 對外 HTTP 一律擋（pre_http_request），只有 example.com/ysmcp03-140w/ 回測具自己的 PNG 與 CSV（模擬 cURL 與實際連線位址）。
 * 自建資料一律 ysmcp03-140w- 前綴，結束時讀回後刪除。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Fields\YSFieldProvider;
use YangSheep\MCP\Import\YSImportImageFetcher;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Import\YSImportUninstall;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Core\YSMediaUploader;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooBulkStatusTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportCsv;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileRunner;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools;
use YangSheep\MCP\Tools\WooCommerce\YSWooCommercePack;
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
$t_has  = static fn( string $n ): bool => function_exists( 'wp_has_ability' ) ? wp_has_ability( $n ) : false;

if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
if ( ! class_exists( 'WooCommerce' ) || ! class_exists( YSWooImportTools::class ) ) {
	echo "FAIL 要啟用 WooCommerce，而且外掛要有匯入工具\n";
	exit( 1 );
}

global $wpdb;
$t_admin   = get_current_user_id();
$t_T       = 'ysmcp03-140w-' . strtolower( wp_generate_password( 5, false, false ) );
$t_rm      = defined( 'RANK_MATH_VERSION' ) || class_exists( '\RankMath\Helper' );
$t_brand   = taxonomy_exists( 'product_brand' );
$t_jobs0   = YSImportJobs::all_ids();
$t_atts    = [];
$t_users   = [];
$t_agent   = 0;
$t_attr_id = 0;
$t_attr_tx = '';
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

/* ── 假的 HTTP：example.com/ysmcp03-140w/ 回測具的 PNG／CSV（模擬 cURL 與實際連線位址），其他一律擋 ── */
$t_png = '';
if ( function_exists( 'imagecreatetruecolor' ) ) {
	$img = imagecreatetruecolor( 4, 3 );
	imagefill( $img, 0, 0, (int) imagecolorallocate( $img, 200, 30, 30 ) );
	ob_start();
	imagepng( $img );
	$t_png = (string) ob_get_clean();
}
if ( '' === $t_png ) {
	$t_png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
}
$t_host_ip = '';
$t_check   = YSMediaUploader::validate_url( 'https://example.com/ysmcp03-140w/probe.png' );
if ( is_array( $t_check ) && [] !== $t_check['ips'] ) {
	$t_host_ip = (string) $t_check['ips'][0];
}
$t_net      = '' !== $t_host_ip && function_exists( 'curl_init' );
$t_csv_body = [];
$t_http_log = [];
$t_http     = static function ( $pre, $args, $url ) use ( &$t_png, &$t_host_ip, &$t_csv_body, &$t_http_log ) {
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
	$mine = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	if ( '' !== $host && $host === $mine ) {
		return $pre;
	}
	if ( 'example.com' !== $host || 0 !== strpos( $path, '/ysmcp03-140w/' ) ) {
		return new \WP_Error( 'ysmcp03_blocked', '測具擋掉對外連線：' . $host );
	}
	$t_http_log[] = $path;
	$code         = 200;
	$body         = $t_png;
	if ( false !== strpos( $path, 'fail404' ) ) {
		$code = 404;
		$body = 'nope';
	} elseif ( '.csv' === substr( $path, -4 ) ) {
		$body = (string) ( $t_csv_body[ $path ] ?? '' );
		$code = '' === $body ? 404 : 200;
	}
	if ( function_exists( 'curl_init' ) ) {
		$handle = curl_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
		do_action_ref_array( 'http_api_curl', [ &$handle, $args, $url ] );
		$headers = '';
		$info    = [ 'primary_ip' => $t_host_ip ];
		do_action_ref_array( 'requests-curl.after_request', [ &$headers, &$info ] );
	}
	if ( ! empty( $args['filename'] ) ) {
		file_put_contents( (string) $args['filename'], $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}
	return [
		'headers'  => [],
		'body'     => empty( $args['filename'] ) ? $body : '',
		'response' => [
			'code'    => $code,
			'message' => 200 === $code ? 'OK' : 'ERR',
		],
		'cookies'  => [],
		'filename' => $args['filename'] ?? null,
	];
};
$t_add( 'pre_http_request', $t_http, PHP_INT_MAX, 3 );
$t_img = static fn( string $name ): string => 'https://example.com/ysmcp03-140w/' . $name;

/* ── 小工具 ── */
$t_sku  = static fn( string $s ): string => $t_T . '-' . $s;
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
$t_sorted = static function ( array $ids ): array {
	$ids = array_map( 'intval', $ids );
	sort( $ids );
	return $ids;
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
$t_attach = static function ( string $name, string $content, string $mime = 'text/csv' ) use ( &$t_atts, $t_T ): int {
	$up   = wp_upload_dir();
	$path = trailingslashit( (string) $up['path'] ) . $t_T . '-' . $name;
	file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$id = (int) wp_insert_attachment(
		[
			'post_title'     => $t_T . '-' . $name,
			'post_mime_type' => $mime,
			'post_status'    => 'inherit',
		],
		$path
	);
	$t_atts[] = $id;
	return $id;
};
// 跑完一個工作：先用 Action Scheduler 處理這個工作排著的動作，再用 run_now 收尾（別的程序搶先跑也沒關係）。
$t_as_ran = 0;
$t_finish = static function ( string $job, bool $via_as = false ) use ( &$t_as_ran ): ?array {
	if ( $via_as && class_exists( '\ActionScheduler_QueueRunner' ) && function_exists( 'as_get_scheduled_actions' ) ) {
		for ( $round = 0; $round < 8; $round++ ) {
			$ids = [];
			foreach ( [ YSImportJobs::HOOK_RUN, YSImportJobs::HOOK_IMAGES ] as $hook ) {
				foreach ( YSImportJobs::live_actions( $hook, $job ) as $a ) {
					if ( 'pending' === $a['status'] ) {
						$ids[] = (int) $a['id'];
					}
				}
			}
			if ( [] === $ids ) {
				break;
			}
			foreach ( $ids as $aid ) {
				try {
					\ActionScheduler_QueueRunner::instance()->process_action( $aid, 'ysmcp03-140w' );
					++$t_as_ran;
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
		}
	}
	for ( $i = 0; $i < 5; $i++ ) {
		$j = YSImportJobs::run_now( $job );
		if ( null === $j || '' !== (string) ( $j['finished'] ?? '' ) ) {
			return $j;
		}
		usleep( 300000 );
	}
	return YSImportJobs::get( $job );
};

// 測試用的欄位提供者：ysmcp03_140w_cost（存 meta）＝成本，compute 出原價＝成本×2；值是 boom 時寫入失敗。
$t_provider = new class() implements YSFieldProvider {
	public function id(): string {
		return 'ysmcp03test';
	}
	public function supports( string $object_type, string $subtype ): bool {
		return 'post' === $object_type && in_array( $subtype, [ 'product', 'product_variation' ], true );
	}
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		return [
			[
				'name'     => 'ysmcp03_140w_cost',
				'label'    => '測試成本',
				'type'     => 'text',
				'writable' => true,
				'storage'  => [
					'kind' => 'meta',
					'key'  => '_ysmcp03_140w_cost',
				],
			],
		];
	}
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		return [ 'ysmcp03_140w_cost' => (string) get_post_meta( (int) $object_id, '_ysmcp03_140w_cost', true ) ];
	}
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		$v   = (string) ( $values['ysmcp03_140w_cost'] ?? '' );
		$out = [
			'prepared' => [ 'ysmcp03_140w_cost' => $v ],
			'errors'   => [],
			'warnings' => [],
		];
		if ( is_numeric( $v ) ) {
			$out['props'] = [ 'regular_price' => (string) ( 2 * (float) $v ) ];
		}
		return $out;
	}
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		if ( 'boom' === ( $prepared['ysmcp03_140w_cost'] ?? '' ) ) {
			return new \WP_Error( 'ysmcp03_boom', '測試提供者故意寫入失敗' );
		}
		update_post_meta( (int) $object_id, '_ysmcp03_140w_cost', (string) ( $prepared['ysmcp03_140w_cost'] ?? '' ) );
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
register_post_meta(
	'product',
	'ysmcp03_140w_note',
	[
		'type'          => 'string',
		'single'        => true,
		'show_in_rest'  => true,
		'auth_callback' => static fn(): bool => current_user_can( 'edit_products' ),
	]
);

try {
	/* ───── 1 註冊 ───── */
	$t_expect = [
		'products-import-preview' => [ 'read', false ],
		'products-import'         => [ 'write', true ],
		'products-import-file'    => [ 'write', true ],
		'import-job-get'          => [ 'read', false ],
		'import-job-cancel'       => [ 'write', false ],
		'products-bulk-status'    => [ 'destructive', true ],
	];
	$t_bad    = [];
	foreach ( $t_expect as $action => [ $risk, $when ] ) {
		$name = 'ys-mcp/woocommerce-' . $action;
		if ( ! $t_has( $name ) ) {
			$t_bad[] = $name . ' 沒註冊';
			continue;
		}
		$a = wp_get_ability( $name );
		if ( $risk !== $a->get_meta_item( 'ys_risk' ) || 'edit_products' !== $a->get_meta_item( 'ys_capability' ) || $when !== is_callable( $a->get_meta_item( 'ys_approval_when' ) ) ) {
			$t_bad[] = $name . '：' . $a->get_meta_item( 'ys_risk' ) . '／' . $a->get_meta_item( 'ys_capability' );
		}
	}
	$t_ok( '[1] 6 支工具已註冊；風險、能力、條件核准回呼都對', [] === $t_bad, implode( '；', $t_bad ) );
	$t_defs = ( new YSWooCommercePack() )->abilities();
	$t_ok( '[1] woocommerce 包 22 支工具；指引 woocommerce-import 有登錄、有檔案', 22 === count( $t_defs ) && in_array( 'woocommerce-import', ( new YSWooCommercePack() )->guides(), true ) && is_readable( YS_MCP_PLUGIN_DIR . 'guides/woocommerce-import.md' ) );
	$t_guide = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'guides/woocommerce-import.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$t_miss  = array_filter( [ 'expected_rows', 'file_hash', 'update_fields', 'WebToffee', 'WP All Import', 'import-job-get', 'on_missing', 'create_missing_terms' ], static fn( string $w ): bool => false === strpos( $t_guide, $w ) );
	$t_ok( '[1] 指引寫到流程、確認參數、update_fields、WebToffee／WP All Import 對照', [] === $t_miss, implode( ',', $t_miss ) );
	$t_imp_def = $t_defs['products-import'];
	$t_ok( '[1] products-import、bulk-status、import-file 都有 validate 與 preview', is_callable( $t_imp_def['validate'] ) && is_callable( $t_imp_def['preview'] ) && is_callable( $t_defs['products-bulk-status']['validate'] ) && is_callable( $t_defs['products-bulk-status']['preview'] ) && is_callable( $t_defs['products-import-file']['preview'] ) );
	$t_row = [ 'sku' => 'x' ];
	$t_s   = $t_imp_def['input_schema'];
	$t_v1  = rest_validate_value_from_schema( [ 'rows' => array_fill( 0, 50, $t_row ) ], $t_s );
	$t_v2  = rest_validate_value_from_schema( [ 'rows' => array_fill( 0, 51, $t_row ) ], $t_s );
	$t_v3  = rest_validate_value_from_schema( [ 'rows' => [ [ 'sku' => 'x', 'nope' => 1 ] ] ], $t_s );
	$t_v4  = rest_validate_value_from_schema( [ 'rows' => array_fill( 0, 100, $t_row ) ], $t_defs['products-import-preview']['input_schema'] );
	$t_v5  = rest_validate_value_from_schema( [ 'rows' => [ [ 'regular_price' => 12 ] ] ], $t_s );
	$t_v6  = rest_validate_value_from_schema( [ 'product_ids' => range( 1, 201 ), 'status' => 'draft' ], $t_defs['products-bulk-status']['input_schema'] );
	$t_v7  = rest_validate_value_from_schema( [ 'product_ids' => [ 1 ], 'status' => 'future' ], $t_defs['products-bulk-status']['input_schema'] );
	$t_v8  = rest_validate_value_from_schema( [ 'rows' => [ [ 'sku' => 'x', 'variations' => [ [ 'attributes' => [ 'a' => 'b' ], 'regular_price' => '1', 'bogus' => 1 ] ] ] ] ], $t_s );
	$t_ok( '[1] schema：50 列收、51 列擋、多的鍵擋、預覽 100 列收、金額要字串、批次改狀態 201 個擋、狀態 enum、變體多的鍵擋', true === $t_v1 && is_wp_error( $t_v2 ) && is_wp_error( $t_v3 ) && true === $t_v4 && is_wp_error( $t_v5 ) && is_wp_error( $t_v6 ) && is_wp_error( $t_v7 ) && is_wp_error( $t_v8 ) );
	$t_ok( '[1] products-import-file 的條件核准：dry_run 不用、正式執行要', false === YSWooImportFileTools::approval_when( [ 'dry_run' => true ] ) && true === YSWooImportFileTools::approval_when( [ 'attachment_id' => 1 ] ) );

	/* ───── 全域屬性（測具建的，結束時刪） ───── */
	$t_attr_slug = 'ysmcp03' . substr( md5( $t_T ), 0, 10 ); // 屬性代稱最多 28 字，只放得下前綴＋10 碼。
	$t_attr_id   = (int) wc_create_attribute(
		[
			'name' => $t_T . '-色',
			'slug' => $t_attr_slug,
			'type' => 'select',
		]
	);
	$t_attr_tx   = wc_attribute_taxonomy_name( $t_attr_slug );
	if ( $t_attr_id > 0 && ! taxonomy_exists( $t_attr_tx ) ) {
		register_taxonomy(
			$t_attr_tx,
			[ 'product' ],
			[
				'hierarchical' => false,
				'show_ui'      => false,
				'query_var'    => false,
				'rewrite'      => false,
			]
		);
	}
	$t_ok( '[0] 測具建立全域屬性 ' . $t_attr_tx, $t_attr_id > 0 && taxonomy_exists( $t_attr_tx ) );

	/* ───── 2 預覽與驗證 ───── */
	$t_cat_path = $t_T . '-cat > ' . $t_T . '-sub';
	$r          = $t_prev(
		[
			[
				'sku'           => $t_sku( 'p1' ),
				'name'          => $t_T . ' P1',
				'regular_price' => '100',
				'categories'    => [ $t_cat_path ],
			],
		],
		[ 'create_missing_terms' => true ]
	);
	$p0 = $r['rows'][0] ?? [];
	$t_ok(
		'[2] 預覽：建立、草稿、不用核准、要新增的分類路徑（父 > 子）、列出前 → 後',
		'create' === ( $p0['action'] ?? '' ) && 'draft' === ( $p0['status'] ?? '' ) && false === $p0['needs_approval'] && 1 === count( (array) ( $p0['will_create_terms'] ?? [] ) )
			&& false !== strpos( (string) wp_json_encode( $p0['will_create_terms'] ?? [], JSON_UNESCAPED_UNICODE ), $t_T . '-sub' ) && ! empty( $p0['changes'] ) && false === $r['summary']['needs_approval'],
		$t_msg( $r )
	);
	$r = $t_prev( [ [ 'sku' => $t_sku( 'p1' ), 'name' => $t_T . ' P1', 'status' => 'publish' ] ] );
	$t_ok( '[2] 預覽：status=publish 要核准', true === ( $r['rows'][0]['needs_approval'] ?? null ) && true === $r['summary']['needs_approval'] );
	$t_cases = [
		'分類找不到（沒開 create_missing_terms）' => [ [ 'sku' => $t_sku( 'e1' ), 'categories' => [ $t_T . '-nope' ] ], '找不到' ],
		'特價不低於原價'                        => [ [ 'sku' => $t_sku( 'e2' ), 'regular_price' => '100', 'sale_price' => '100' ], 'sale_price' ],
		'庫存數量沒開管理庫存'                  => [ [ 'sku' => $t_sku( 'e3' ), 'stock_quantity' => 5 ], 'manage_stock' ],
		'描述有 script'                         => [ [ 'sku' => $t_sku( 'e4' ), 'description' => '<p>x</p><script>alert(1)</script>' ], 'description' ],
		'不認得的類型'                          => [ [ 'sku' => $t_sku( 'e5' ), 'type' => 'bundle' ], 'type' ],
		'站上沒有的全域屬性'                    => [ [ 'sku' => $t_sku( 'e6' ), 'type' => 'variable', 'attributes' => [ [ 'name' => 'pa_ysmcp03nope', 'options' => [ 'a' ] ] ] ], 'attributes' ],
		'新變體沒有屬性'                        => [ [ 'sku' => $t_sku( 'e7' ), 'type' => 'variable', 'attributes' => [ [ 'name' => '尺寸', 'options' => [ 'S' ], 'variation' => true ] ], 'variations' => [ [ 'regular_price' => '1' ] ] ], 'attributes' ],
		'圖片網址是內網位址'                    => [ [ 'sku' => $t_sku( 'e8' ), 'images' => [ [ 'url' => 'http://127.0.0.1/x.png' ] ] ], '' ],
		'變體屬性值不是選項'                    => [ [ 'sku' => $t_sku( 'e9' ), 'type' => 'variable', 'attributes' => [ [ 'name' => '尺寸', 'options' => [ 'S' ], 'variation' => true ] ], 'variations' => [ [ 'attributes' => [ '尺寸' => 'XL' ] ] ] ], 'XL' ],
	];
	foreach ( $t_cases as $label => [ $row, $needle ] ) {
		$r  = $t_prev( [ $row ] );
		$pr = $r['rows'][0] ?? [];
		$t_ok( '[2] 拒絕：' . $label, 'error' === ( $pr['action'] ?? '' ) && ( '' === $needle || false !== strpos( $t_errs( $pr ), $needle ) ), $t_msg( $pr ) );
	}
	$r = $t_prev( [ [ 'sku' => $t_sku( 'd1' ) ], [ 'sku' => $t_sku( 'd1' ) ] ] );
	$t_ok( '[2] 拒絕：同一批 SKU 重複（後面那列）', 'error' === ( $r['rows'][1]['action'] ?? '' ), $t_msg( $r['rows'] ?? [] ) );
	$r = $t_prev( [ [ 'name' => $t_T . ' 沒比對值' ] ] );
	$t_ok( '[2] 沒有比對值：一律新增並警告', 'create' === ( $r['rows'][0]['action'] ?? '' ) && false !== strpos( $t_warn( $r['rows'][0] ), '一律新增' ), $t_msg( $r['rows'][0] ?? [] ) );

	/* ───── 3 建立 ───── */
	$t_brand_rows = $t_brand ? [ 'brands' => [ $t_T . '-brand' ] ] : [];
	$r            = $t_imp(
		[
			[
				'sku'                => $t_sku( 'a' ),
				'name'               => $t_T . ' A',
				'regular_price'      => '100',
				'sale_price'         => '80',
				'sale_from'          => '2030-01-01',
				'sale_to'            => '2030-01-31',
				'categories'         => [ $t_cat_path ],
				'tags'               => [ $t_T . '-tag' ],
				'manage_stock'       => true,
				'stock_quantity'     => 5,
				'weight'             => '1.5',
				'dimensions'         => [
					'length' => '10',
					'width'  => '20',
					'height' => '30',
				],
				'short_description'  => '<p>短描述</p>',
				'description'        => '<p>描述 <strong>粗體</strong></p>',
				'import_key'         => 'https://example.com/ysmcp03-140w/' . $t_T . '/a',
				'menu_order'         => 3,
				'reviews_allowed'    => false,
				'purchase_note'      => '謝謝',
				'catalog_visibility' => 'catalog',
				'featured'           => true,
				'upsell_skus'        => [ $t_sku( 'b' ) ],
			] + $t_brand_rows,
			[
				'sku'           => $t_sku( 'b' ),
				'name'          => $t_T . ' B',
				'regular_price' => '50',
			],
			[
				'sku'                => $t_sku( 'c' ),
				'name'               => $t_T . ' C',
				'type'               => 'variable',
				'attributes'         => [
					[
						'name'      => $t_attr_tx,
						'options'   => [ $t_T . '紅', $t_T . '藍' ],
						'variation' => true,
					],
					[
						'name'    => '尺寸',
						'options' => [ 'S', 'M' ],
					],
				],
				'default_attributes' => [ '尺寸' => 'M' ],
				'variations'         => [
					[
						'sku'            => $t_sku( 'c-rs' ),
						'attributes'     => [
							$t_attr_tx => $t_T . '紅',
							'尺寸'     => 'S',
						],
						'regular_price'  => '200',
						'manage_stock'   => true,
						'stock_quantity' => 2,
					],
					[
						'sku'           => $t_sku( 'c-rm' ),
						'attributes'    => [
							$t_attr_tx => $t_T . '紅',
							'尺寸'     => 'M',
						],
						'regular_price' => '200',
					],
					[
						'sku'           => $t_sku( 'c-bs' ),
						'attributes'    => [
							$t_attr_tx => $t_T . '藍',
							'尺寸'     => 'S',
						],
						'regular_price' => '220',
						'enabled'       => false,
					],
				],
			],
			[
				'sku'           => $t_sku( 'd' ),
				'name'          => $t_T . ' D',
				'type'          => 'external',
				'external_url'  => 'https://example.com/ysmcp03-140w/ext',
				'button_text'   => '去買',
				'regular_price' => '30',
			],
			[
				'sku'          => $t_sku( 'e' ),
				'name'         => $t_T . ' E',
				'type'         => 'grouped',
				'grouped_skus' => [ $t_sku( 'a' ), $t_sku( 'b' ) ],
			],
		],
		[ 'create_missing_terms' => true ]
	);
	$t_ok( '[3] 建立 5 個商品（簡單、簡單、可變、外部、組合），都成功', is_array( $r ) && 5 === $r['summary']['created'] && 0 === $r['summary']['failed'], $t_msg( $r ) );
	$pa = $t_prod( 'a' );
	$pb = $t_prod( 'b' );
	$pc = $t_prod( 'c' );
	$pd = $t_prod( 'd' );
	$pe = $t_prod( 'e' );
	if ( ! $pa || ! $pb || ! $pc || ! $pd || ! $pe ) {
		throw new \RuntimeException( '建立失敗，後面無法測：' . $t_msg( $r ) );
	}
	$t_cat_parent = get_term_by( 'name', $t_T . '-cat', 'product_cat' );
	$t_cat_child  = get_term_by( 'name', $t_T . '-sub', 'product_cat' );
	$t_ok(
		'[3] 簡單商品 A 讀回：草稿、價格與特價期間、分類「父 > 子」、標籤、庫存、尺寸、精選、目錄可見度、評論、購買備註、排序、匯入鍵',
		'draft' === $pa->get_status() && '100' === $pa->get_regular_price() && '80' === $pa->get_sale_price()
			&& $pa->get_date_on_sale_from() && '2030-01-01 00:00:00' === $pa->get_date_on_sale_from()->date_i18n( 'Y-m-d H:i:s' ) && $pa->get_date_on_sale_to() && '2030-01-31 23:59:59' === $pa->get_date_on_sale_to()->date_i18n( 'Y-m-d H:i:s' )
			&& $t_cat_child && $t_cat_parent && (int) $t_cat_child->parent === (int) $t_cat_parent->term_id && [ (int) $t_cat_child->term_id ] === array_map( 'intval', $pa->get_category_ids() )
			&& 1 === count( $pa->get_tag_ids() ) && true === $pa->get_manage_stock() && 5 === (int) $pa->get_stock_quantity() && '1.5' === $pa->get_weight() && '20' === $pa->get_width()
			&& $pa->get_featured() && 'catalog' === $pa->get_catalog_visibility() && false === $pa->get_reviews_allowed() && '謝謝' === $pa->get_purchase_note() && 3 === $pa->get_menu_order()
			&& 'https://example.com/ysmcp03-140w/' . $t_T . '/a' === $pa->get_meta( '_ys_mcp_import_key' ) && false !== strpos( $pa->get_description(), '<strong>' ),
		$t_msg( $r['rows'][0] )
	);
	$t_ok( '[3] 追加銷售指到同一批後面才建的 B（延後補上）', [ $pb->get_id() ] === array_map( 'intval', $pa->get_upsell_ids() ) );
	if ( $t_brand ) {
		$t_ok( '[3] 品牌新增並設定', 1 === count( wp_get_object_terms( $pa->get_id(), 'product_brand', [ 'fields' => 'ids' ] ) ) );
	} else {
		$t_skipf( '[3] 品牌', '站上沒有 product_brand 分類法' );
	}
	$kids = array_map( 'intval', $pc->get_children() );
	$vrs  = wc_get_product( (int) wc_get_product_id_by_sku( $t_sku( 'c-rs' ) ) );
	$vbs  = wc_get_product( (int) wc_get_product_id_by_sku( $t_sku( 'c-bs' ) ) );
	$red  = get_term_by( 'name', $t_T . '紅', $t_attr_tx );
	$attr = $pc->get_attributes();
	$t_ok(
		'[3] 可變商品 C：3 個變體、全域屬性選項新增並掛到商品、變體屬性存代稱',
		3 === count( $kids ) && $vrs instanceof \WC_Product_Variation && $red && $red->slug === ( $vrs->get_attributes()[ $t_attr_tx ] ?? '' ) && has_term( (int) $red->term_id, $t_attr_tx, $pc->get_id() ),
		$t_msg( $vrs ? $vrs->get_attributes() : null )
	);
	$t_ok(
		'[3] 可變商品 C 細節：自訂屬性 尺寸 自動用於變體、預設 M、c-bs 停用、c-rs 管理庫存 2、價格 200',
		isset( $attr[ sanitize_title( '尺寸' ) ] ) && $attr[ sanitize_title( '尺寸' ) ]->get_variation() && 'M' === ( $pc->get_default_attributes()[ sanitize_title( '尺寸' ) ] ?? '' )
			&& $vbs && 'private' === $vbs->get_status() && $vrs && 2 === (int) $vrs->get_stock_quantity() && '200' === (string) wc_get_product( $pc->get_id() )->get_price(),
		$t_msg(
			[
				'attrs'   => array_keys( $attr ),
				'default' => $pc->get_default_attributes(),
				'bs'      => $vbs ? $vbs->get_status() : null,
				'price'   => wc_get_product( $pc->get_id() )->get_price(),
			]
		)
	);
	$t_ok( '[3] 外部商品 D：網址、按鈕文字', $pd->is_type( 'external' ) && 'https://example.com/ysmcp03-140w/ext' === $pd->get_product_url() && '去買' === $pd->get_button_text() );
	$t_ok( '[3] 組合商品 E：子商品 A、B（延後補上）', $pe->is_type( 'grouped' ) && $t_sorted( [ $pa->get_id(), $pb->get_id() ] ) === $t_sorted( $pe->get_children() ), $t_msg( $pe->get_children() ) );

	/* ───── 4 更新 ───── */
	$r  = $t_imp( [ [ 'sku' => $t_sku( 'a' ), 'name' => $t_T . ' A 改名', 'regular_price' => '120' ] ], [ 'update_fields' => [ 'price' ] ] );
	$pa = $t_prod( 'a' );
	$t_ok( '[4] update_fields=price：只改價格、名稱不動並警告', 1 === $r['summary']['updated'] && '120' === $pa->get_regular_price() && $t_T . ' A' === $pa->get_name() && false !== strpos( $t_warn( $r['rows'][0] ), 'name' ), $t_msg( $r ) );
	$r = $t_imp( [ [ 'sku' => $t_sku( 'a' ), 'name' => 'x' ] ], [ 'on_existing' => 'skip' ] );
	$t_ok( '[4] on_existing=skip：略過', 1 === $r['summary']['skipped'] && $t_T . ' A' === $t_prod( 'a' )->get_name() );
	$r = $t_imp( [ [ 'sku' => $t_sku( 'nothere' ), 'name' => 'x' ] ], [ 'on_missing' => 'skip' ] );
	$t_ok( '[4] on_missing=skip：站上沒有的略過、不建立', 1 === $r['summary']['skipped'] && null === $t_prod( 'nothere' ) );
	$r = $t_imp( [ [ 'import_key' => 'https://example.com/ysmcp03-140w/' . $t_T . '/a', 'name' => $t_T . ' A 鍵' ] ], [ 'match_by' => 'import_key' ] );
	$t_ok( '[4] match_by=import_key：對到 A 並更新', 1 === $r['summary']['updated'] && $pa->get_id() === (int) $r['rows'][0]['product_id'] && $t_T . ' A 鍵' === $t_prod( 'a' )->get_name(), $t_msg( $r ) );
	$r = $t_imp( [ [ 'id' => $pb->get_id(), 'regular_price' => '55' ] ], [ 'match_by' => 'id' ] );
	$t_ok( '[4] match_by=id：對到 B 並更新價格', 1 === $r['summary']['updated'] && '55' === $t_prod( 'b' )->get_regular_price(), $t_msg( $r ) );
	$r   = $t_imp(
		[
			[
				'sku'        => $t_sku( 'c' ),
				'variations' => [
					[
						'sku'           => $t_sku( 'c-rs' ),
						'regular_price' => '210',
					],
					[
						'sku'           => $t_sku( 'c-bm' ),
						'attributes'    => [
							$t_attr_tx => $t_T . '藍',
							'尺寸'     => 'M',
						],
						'regular_price' => '230',
					],
				],
			],
		]
	);
	$pc  = $t_prod( 'c' );
	$vrm = wc_get_product( (int) wc_get_product_id_by_sku( $t_sku( 'c-rm' ) ) );
	$t_ok( '[4] 變體：用 SKU 改價、新增一個組合、沒列到的不動', 1 === $r['summary']['updated'] && 4 === count( $pc->get_children() ) && '210' === wc_get_product( (int) wc_get_product_id_by_sku( $t_sku( 'c-rs' ) ) )->get_regular_price() && $vrm && '200' === $vrm->get_regular_price(), $t_msg( $r ) );
	$r = $t_prev( [ [ 'sku' => $t_sku( 'a' ), 'name' => 'x', 'expected_modified' => '2000-01-01T00:00:00' ] ] );
	$t_ok( '[4] 樂觀鎖過期：這一列不合格', 'error' === ( $r['rows'][0]['action'] ?? '' ), $t_msg( $r['rows'][0] ?? [] ) );
	$r = $t_prev( [ [ 'sku' => $t_sku( 'a' ), 'type' => 'variable' ] ] );
	$t_ok( '[4] 不能改既有商品的類型', 'error' === ( $r['rows'][0]['action'] ?? '' ) && false !== strpos( $t_errs( $r['rows'][0] ), 'simple' ), $t_msg( $r['rows'][0] ?? [] ) );
	$r = $t_prev(
		[
			[
				'sku'  => $t_sku( 'b' ),
				'name' => 'x',
			],
			[
				'sku'        => $t_sku( 'zz' ),
				'name'       => 'y',
				'categories' => [ $t_T . '-sub' ],
			],
		]
	);
	$t_ok( '[4] 預覽：更新與新增並列；分類可以只寫子分類名稱', 'update' === ( $r['rows'][0]['action'] ?? '' ) && 'create' === ( $r['rows'][1]['action'] ?? '' ), $t_msg( $r ) );

	/* ───── 5 Rank Math ───── */
	if ( $t_rm ) {
		$r  = $t_imp(
			[
				[
					'sku'       => $t_sku( 'a' ),
					'rank_math' => [
						'title'            => $t_T . ' SEO 標題',
						'description'      => 'SEO 描述',
						'focus_keywords'   => [ 'kw1', 'kw2' ],
						'robots'           => [ 'noindex', 'nofollow' ],
						'primary_category' => (int) $t_cat_child->term_id,
						'canonical_url'    => home_url( '/ysmcp03-140w-canonical/' ),
					],
				],
			]
		);
		$id = $pa->get_id();
		wp_cache_delete( $id, 'post_meta' );
		$robots = get_post_meta( $id, 'rank_math_robots', true );
		$t_ok(
			'[5] Rank Math：標題、描述、焦點關鍵字、robots、主要分類、canonical 寫入讀回',
			1 === $r['summary']['updated'] && $t_T . ' SEO 標題' === get_post_meta( $id, 'rank_math_title', true ) && 'SEO 描述' === get_post_meta( $id, 'rank_math_description', true )
				&& 'kw1,kw2' === get_post_meta( $id, 'rank_math_focus_keyword', true ) && is_array( $robots ) && in_array( 'noindex', $robots, true )
				&& (int) $t_cat_child->term_id === (int) get_post_meta( $id, 'rank_math_primary_product_cat', true ) && home_url( '/ysmcp03-140w-canonical/' ) === get_post_meta( $id, 'rank_math_canonical_url', true ),
			$t_msg( $r )
		);
		$r = $t_imp( [ [ 'sku' => $t_sku( 'a' ), 'rank_math' => [ 'title' => '' ] ] ] );
		wp_cache_delete( $id, 'post_meta' );
		$t_ok( '[5] Rank Math：空字串＝清掉', 1 === $r['summary']['updated'] && ! metadata_exists( 'post', $id, 'rank_math_title' ), $t_msg( $r ) );
		$r = $t_prev( [ [ 'sku' => $t_sku( 'a' ), 'rank_math' => [ 'canonical_url' => 'https://example.org/x' ] ] ] );
		$t_ok( '[5] Rank Math：canonical 指到外站拒絕', 'error' === ( $r['rows'][0]['action'] ?? '' ), $t_msg( $r['rows'][0] ?? [] ) );
		$r = $t_prev( [ [ 'sku' => $t_sku( 'b' ), 'rank_math' => [ 'primary_category' => (int) $t_cat_child->term_id ] ] ] );
		$t_ok( '[5] Rank Math：主要分類不是這個商品的分類拒絕', 'error' === ( $r['rows'][0]['action'] ?? '' ), $t_msg( $r['rows'][0] ?? [] ) );
		$t_skipf( '[5] Rank Math 沒啟用時只警告', '站上有 Rank Math，測具不停用外掛（YSWooImportRankMath::active() 看類別是否存在）' );
	} else {
		$t_skipf( '[5] Rank Math 寫入', 'Rank Math 沒有啟用' );
		$r = $t_prev( [ [ 'sku' => $t_sku( 'a' ), 'rank_math' => [ 'title' => 'x' ] ] ] );
		$t_ok( '[5] Rank Math 沒啟用：rank_math 只警告、不擋', 'update' === ( $r['rows'][0]['action'] ?? '' ) && false !== strpos( $t_warn( $r['rows'][0] ), 'Rank Math' ), $t_msg( $r['rows'][0] ?? [] ) );
	}

	/* ───── 6 欄位層 ───── */
	$r = $t_imp( [ [ 'sku' => $t_sku( 'b' ), 'fields' => [ 'ysmcp03_140w_note' => '筆記一' ] ] ] );
	$t_ok( '[6] 已註冊的 meta 欄位寫入讀回', 1 === $r['summary']['updated'] && '筆記一' === get_post_meta( $pb->get_id(), 'ysmcp03_140w_note', true ), $t_msg( $r ) );
	$r = $t_imp( [ [ 'sku' => $t_sku( 'b' ), 'fields' => [ 'ysmcp03_140w_cost' => '40' ] ] ] );
	$t_ok( '[6] compute 算出的原價（成本×2）套到商品、欄位本身寫入', 1 === $r['summary']['updated'] && '80' === $t_prod( 'b' )->get_regular_price() && '40' === get_post_meta( $pb->get_id(), '_ysmcp03_140w_cost', true ), $t_msg( $r ) );
	$r = $t_prev( [ [ 'sku' => $t_sku( 'b' ), 'regular_price' => '99', 'fields' => [ 'ysmcp03_140w_cost' => '40' ] ] ] );
	$t_ok( '[6] 這一列的價格跟 compute 衝突：拒絕', 'error' === ( $r['rows'][0]['action'] ?? '' ) && false !== strpos( $t_errs( $r['rows'][0] ), 'compute' ), $t_msg( $r['rows'][0] ?? [] ) );
	$r = $t_prev( [ [ 'sku' => $t_sku( 'b' ), 'fields' => [ 'ysmcp03_140w_nope' => '1' ] ] ] );
	$t_ok( '[6] 不認得的欄位：拒絕', 'error' === ( $r['rows'][0]['action'] ?? '' ), $t_msg( $r['rows'][0] ?? [] ) );
	$r = $t_imp( [ [ 'sku' => $t_sku( 'c' ), 'variations' => [ [ 'sku' => $t_sku( 'c-rm' ), 'fields' => [ 'ysmcp03_140w_cost' => '60' ] ] ] ] ] );
	$t_ok( '[6] 變體的 compute：c-rm 原價變 120', 1 === $r['summary']['updated'] && '120' === wc_get_product( (int) wc_get_product_id_by_sku( $t_sku( 'c-rm' ) ) )->get_regular_price(), $t_msg( $r ) );
	$r = $t_prev( [ [ 'sku' => $t_sku( 'c' ), 'fields' => [ 'ysmcp03_140w_cost' => '60' ] ] ] );
	$t_ok( '[6] 可變商品父層不能收 compute 的價格', 'error' === ( $r['rows'][0]['action'] ?? '' ), $t_msg( $r['rows'][0] ?? [] ) );

	/* ───── 7 失敗還原 ───── */
	// 新增：第二個變體存檔時丟例外 → 商品、已建的變體、新分類都刪掉。
	$t_boom = static function ( $id ) use ( $t_T ) {
		$v = wc_get_product( (int) $id );
		if ( $v && $t_T . '-f-2' === $v->get_sku( 'edit' ) ) {
			throw new \RuntimeException( 'ysmcp03 測試例外' );
		}
	};
	$t_add( 'woocommerce_new_product_variation', $t_boom, 10, 1 );
	$r = $t_imp(
		[
			[
				'sku'        => $t_sku( 'f' ),
				'name'       => $t_T . ' F',
				'type'       => 'variable',
				'categories' => [ $t_T . '-rb' ],
				'attributes' => [
					[
						'name'    => '尺寸',
						'options' => [ 'S', 'M' ],
					],
				],
				'variations' => [
					[
						'sku'           => $t_sku( 'f-1' ),
						'attributes'    => [ '尺寸' => 'S' ],
						'regular_price' => '1',
					],
					[
						'sku'           => $t_sku( 'f-2' ),
						'attributes'    => [ '尺寸' => 'M' ],
						'regular_price' => '1',
					],
				],
			],
		],
		[ 'create_missing_terms' => true ]
	);
	$t_remove( 'woocommerce_new_product_variation', $t_boom, 10 );
	$t_ok(
		'[7] 新增時變體寫到一半出錯：這一列失敗、商品與已建的變體刪掉、新分類刪掉',
		1 === $r['summary']['failed'] && null === $t_prod( 'f' ) && 0 === (int) wc_get_product_id_by_sku( $t_sku( 'f-1' ) ) && 0 === (int) wc_get_product_id_by_sku( $t_sku( 'f-2' ) )
			&& false === get_term_by( 'name', $t_T . '-rb', 'product_cat' ) && false !== strpos( $t_errs( $r['rows'][0] ), '退回' ),
		$t_msg( $r )
	);
	// 更新：第二個變體存檔時丟例外（只丟一次）→ 名稱、第一個變體價格、修改時間都回到原樣。
	$pc       = $t_prod( 'c' );
	$c_name   = $pc->get_name();
	$c_mod    = (string) get_post_field( 'post_modified_gmt', $pc->get_id() );
	$vrm_id   = (int) wc_get_product_id_by_sku( $t_sku( 'c-rm' ) );
	$t_boom_n = 0;
	$t_boom2  = static function ( $id ) use ( $vrm_id, &$t_boom_n ) {
		if ( (int) $id === $vrm_id && 0 === $t_boom_n++ ) {
			throw new \RuntimeException( 'ysmcp03 測試例外' );
		}
	};
	$t_add( 'woocommerce_update_product_variation', $t_boom2, 10, 1 );
	$r = $t_imp(
		[
			[
				'sku'        => $t_sku( 'c' ),
				'name'       => $t_T . ' C 改壞',
				'variations' => [
					[
						'sku'           => $t_sku( 'c-rs' ),
						'regular_price' => '999',
					],
					[
						'sku'           => $t_sku( 'c-rm' ),
						'regular_price' => '888',
					],
				],
			],
		]
	);
	$t_remove( 'woocommerce_update_product_variation', $t_boom2, 10 );
	clean_post_cache( $pc->get_id() );
	$t_ok(
		'[7] 更新時出錯：名稱、已存的變體價格、出錯的變體價格、修改時間都回到原樣',
		1 === $r['summary']['failed'] && $c_name === $t_prod( 'c' )->get_name() && '210' === wc_get_product( (int) wc_get_product_id_by_sku( $t_sku( 'c-rs' ) ) )->get_regular_price()
			&& '120' === wc_get_product( $vrm_id )->get_regular_price() && $c_mod === (string) get_post_field( 'post_modified_gmt', $pc->get_id() ),
		$t_msg( $r ) . ' name=' . $t_prod( 'c' )->get_name()
	);
	// 欄位層寫入失敗 → 整列退回。
	$b_name = $t_prod( 'b' )->get_name();
	$r      = $t_imp(
		[
			[
				'sku'    => $t_sku( 'b' ),
				'name'   => $t_T . ' B 改壞',
				'fields' => [ 'ysmcp03_140w_cost' => 'boom' ],
			],
		]
	);
	$t_ok( '[7] 欄位層寫入失敗：整列退回（名稱、價格、欄位不變）', 1 === $r['summary']['failed'] && $b_name === $t_prod( 'b' )->get_name() && '80' === $t_prod( 'b' )->get_regular_price() && '40' === get_post_meta( $pb->get_id(), '_ysmcp03_140w_cost', true ), $t_msg( $r ) );
	// 同一批：失敗的列不影響其他列。
	$r = $t_imp(
		[
			[
				'sku'  => $t_sku( 'g0' ),
				'name' => $t_T . ' G0',
			],
			[
				'sku'           => $t_sku( 'g1' ),
				'regular_price' => '5',
				'sale_price'    => '9',
			],
		]
	);
	$t_ok( '[7] 不用核准時：不合格的列回錯誤、其他列照寫', 1 === $r['summary']['created'] && 1 === $r['summary']['failed'] && null !== $t_prod( 'g0' ) && null === $t_prod( 'g1' ), $t_msg( $r ) );

	/* ───── 8 圖片 ───── */
	if ( ! $t_net ) {
		$t_skipf( '[8] 圖片背景下載', 'DEV 解析不到 example.com 或沒有 cURL（YSMediaUploader 要核對實際連線位址）' );
	} else {
		$r   = $t_imp(
			[
				[
					'sku'    => $t_sku( 'img' ),
					'name'   => $t_T . ' IMG',
					'images' => [
						[
							'url' => $t_img( $t_T . '-g1.png' ),
							'alt' => '主圖說明',
						],
						[ 'url' => $t_img( $t_T . '-g2.png' ) ],
					],
				],
			]
		);
		$job = (string) ( $r['image_job_id'] ?? '' );
		$pi  = $t_prod( 'img' );
		$t_ok( '[8] 有圖片網址：回 image_job_id、寫入當下還沒有圖', '' !== $job && $pi && 0 === (int) $pi->get_image_id(), $t_msg( $r ) );
		$j  = '' !== $job ? $t_finish( $job ) : null;
		$pi = $t_prod( 'img' );
		$a1 = $pi ? (int) $pi->get_image_id() : 0;
		$t_ok(
			'[8] 背景下載完：主圖、圖庫 1 張、alt、來源網址記錄、工作 done',
			is_array( $j ) && YSImportJobs::STATUS_DONE === $j['status'] && $a1 > 0 && 1 === count( $pi->get_gallery_image_ids() ) && '主圖說明' === get_post_meta( $a1, '_wp_attachment_image_alt', true )
				&& YSImportImageFetcher::normalize( $t_img( $t_T . '-g1.png' ) ) === get_post_meta( $a1, YSImportImageFetcher::META_URL, true ),
			$t_msg( $j ) . ' ' . ( '' !== $job ? $t_msg( YSWooImportFileTools::job_get( [ 'job_id' => $job ] ) ) : '' )
		);
		$jg = '' !== $job ? YSWooImportFileTools::job_get( [ 'job_id' => $job ] ) : null;
		$t_ok( '[8] job-get：圖片 2 張下載完、沒有失敗', is_array( $jg ) && 2 === (int) $jg['images']['downloaded'] && 0 === (int) $jg['images']['failed'], $t_msg( $jg ) );
		$r = $t_imp( [ [ 'sku' => $t_sku( 'img2' ), 'name' => $t_T . ' IMG2', 'images' => [ [ 'url' => $t_img( $t_T . '-g1.png' ) ] ] ] ] );
		$t_ok( '[8] 同一個網址下載過：直接重用附件、不排背景工作', null === $r['image_job_id'] && $a1 > 0 && $a1 === (int) $t_prod( 'img2' )->get_image_id(), $t_msg( $r ) );
		$r   = $t_imp( [ [ 'sku' => $t_sku( 'img3' ), 'name' => $t_T . ' IMG3', 'images' => [ [ 'url' => $t_img( $t_T . '-fail404.png' ) ] ] ] ] );
		$job = (string) ( $r['image_job_id'] ?? '' );
		$j   = '' !== $job ? $t_finish( $job ) : null;
		$jg  = '' !== $job ? YSWooImportFileTools::job_get( [ 'job_id' => $job ] ) : null;
		$t_ok( '[8] 下載失敗：工作結束、回報失敗與原因、商品沒有圖', is_array( $jg ) && null !== $jg['finished'] && 1 === (int) $jg['images']['failed'] && ! empty( $jg['images']['failures'] ) && 0 === (int) $t_prod( 'img3' )->get_image_id(), $t_msg( $jg ) );
		// 已上架的商品換圖：新圖下載完才換。
		$t_imp( [ [ 'sku' => $t_sku( 'img' ), 'status' => 'publish' ] ] );
		$r   = $t_imp( [ [ 'sku' => $t_sku( 'img' ), 'images' => [ [ 'url' => $t_img( $t_T . '-g3.png' ) ] ] ] ] );
		$job = (string) ( $r['image_job_id'] ?? '' );
		$mid = (int) $t_prod( 'img' )->get_image_id();
		$j   = '' !== $job ? $t_finish( $job ) : null;
		$a3  = (int) $t_prod( 'img' )->get_image_id();
		$t_ok( '[8] 已上架商品換圖：下載前舊圖還在、下載後換新圖（圖庫清空）、舊附件留在媒體庫', $a1 === $mid && $a3 > 0 && $a3 !== $a1 && [] === $t_prod( 'img' )->get_gallery_image_ids() && null !== get_post( $a1 ), "mid={$mid} a3={$a3} a1={$a1} " . $t_msg( $r ) );
		$r = $t_imp( [ [ 'sku' => $t_sku( 'img4' ), 'name' => $t_T . ' IMG4', 'images' => [ [ 'attachment_id' => $a1 ] ] ] ] );
		$t_ok( '[8] attachment_id 直接用', null === $r['image_job_id'] && $a1 === (int) $t_prod( 'img4' )->get_image_id(), $t_msg( $r ) );
	}

	/* ───── 9 CSV：WooCommerce 格式 ───── */
	$wc_header = [ 'ID', 'Type', 'SKU', 'Name', 'Published', 'Is featured?', 'Visibility in catalog', 'Short description', 'Description', 'Regular price', 'Sale price', 'Categories', 'Tags', 'Stock', 'In stock?', 'Weight (kg)', 'Purchase note', 'Parent', 'Attribute 1 name', 'Attribute 1 value(s)', 'Attribute 1 visible', 'Attribute 1 global', 'Attribute 1 default', 'Meta: rank_math_title', 'Meta: ysmcp03_140w_note', 'Meta: ysmcp03_unknown', 'Download 1 name' ];
	$wc_rows   = [
		[
			'Type'                    => 'simple, virtual',
			'SKU'                     => $t_sku( 'w1' ),
			'Name'                    => $t_T . ' W1',
			'Published'               => '0',
			'Is featured?'            => '1',
			'Visibility in catalog'   => 'visible',
			'Short description'       => '第一行\n第二行',
			'Description'             => '<p>描述</p>',
			'Regular price'           => '100',
			'Categories'              => $t_T . '-csv\, 逗號 > ' . $t_T . '-csvsub, ' . $t_T . '-csv2',
			'Tags'                    => $t_T . '-t1, ' . $t_T . '-t2',
			'Stock'                   => '7',
			'In stock?'               => '1',
			'Weight (kg)'             => '2',
			'Purchase note'           => "'=SUM(1)",
			'Meta: rank_math_title'   => 'SEO W1',
			'Meta: ysmcp03_140w_note' => 'csv 筆記',
			'Meta: ysmcp03_unknown'   => 'x',
			'Download 1 name'         => 'x',
		],
		[
			'Type'                 => 'variable',
			'SKU'                  => $t_sku( 'w2' ),
			'Name'                 => $t_T . ' W2',
			'Published'            => '0',
			'Attribute 1 name'     => '顏色',
			'Attribute 1 value(s)' => '紅, 藍',
			'Attribute 1 visible'  => '1',
			'Attribute 1 global'   => '0',
			'Attribute 1 default'  => '紅',
		],
		[
			'Type'                 => 'variation',
			'SKU'                  => $t_sku( 'w2-r' ),
			'Name'                 => $t_T . ' W2 - 紅',
			'Published'            => '1',
			'Regular price'        => '300',
			'Parent'               => $t_sku( 'w2' ),
			'Attribute 1 name'     => '顏色',
			'Attribute 1 value(s)' => '紅',
		],
		[
			'Type'                 => 'variation',
			'SKU'                  => $t_sku( 'w2-b' ),
			'Name'                 => $t_T . ' W2 - 藍',
			'Published'            => '-1',
			'Regular price'        => '310',
			'Parent'               => $t_sku( 'w2' ),
			'Attribute 1 name'     => '顏色',
			'Attribute 1 value(s)' => '藍',
		],
	];
	$wc_att    = $t_attach( 'wc.csv', $t_csv( $wc_header, $wc_rows ) );
	$wc_in     = [
		'attachment_id'        => $wc_att,
		'format'               => 'woocommerce',
		'create_missing_terms' => true,
	];
	YSWooImportCsv::forget();
	$d   = YSWooImportFileTools::import_file( $wc_in + [ 'dry_run' => true ] );
	$pr0 = is_array( $d ) ? ( $d['rows'][0]['parsed'] ?? [] ) : [];
	$t_ok(
		'[9] dry_run：2 個商品（CSV 4 列）、file_hash、不認得的 meta 略過並警告、可下載欄警告',
		is_array( $d ) && 2 === $d['total_rows'] && 4 === $d['csv_rows'] && 64 === strlen( (string) $d['file_hash'] ) && in_array( 'meta:ysmcp03_unknown', $d['columns']['ignored'], true )
			&& false !== strpos( implode( ' ', $d['warnings'] ), 'ysmcp03_unknown' ) && false !== strpos( implode( ' ', $d['warnings'] ), 'Download' ) && 2 === $d['estimate']['create'],
		$t_msg( $d )
	);
	$t_ok(
		'[9] dry_run 解析：跳脫逗號的分類名稱、\n 換行、公式前置單引號拿掉、virtual、庫存、meta 轉 rank_math 與 fields',
		[ $t_T . '-csv, 逗號 > ' . $t_T . '-csvsub', $t_T . '-csv2' ] === ( $pr0['categories'] ?? null ) && "第一行\n第二行" === ( $pr0['short_description'] ?? '' ) && '=SUM(1)' === ( $pr0['purchase_note'] ?? '' )
			&& true === ( $pr0['virtual'] ?? null ) && true === ( $pr0['manage_stock'] ?? null ) && 7 === ( $pr0['stock_quantity'] ?? null ) && 'SEO W1' === ( $pr0['rank_math']['title'] ?? '' ) && 'csv 筆記' === ( $pr0['fields']['ysmcp03_140w_note'] ?? '' ),
		$t_msg( $pr0 )
	);
	$t_ok( '[9] dry_run：變體併進父商品（第 4、5 行）、預覽沒有錯誤', is_array( $d ) && [ 4, 5 ] === ( $d['rows'][1]['variation_lines'] ?? null ) && 2 === ( $d['rows'][1]['variations']['create'] ?? 0 ) && 'create' === $d['rows'][0]['action'] && 'create' === $d['rows'][1]['action'], $t_msg( $d['rows'] ?? [] ) );
	$hash = is_array( $d ) ? (string) $d['file_hash'] : '';
	$t_ok( '[9] 正式執行沒帶 expected_rows／file_hash：拒絕', 'ys_mcp_import_file_confirm' === $t_code( YSWooImportFileTools::validate( $wc_in ) ) );
	$t_ok(
		'[9] expected_rows 不對：拒絕',
		'ys_mcp_import_file_rows' === $t_code(
			YSWooImportFileTools::validate(
				$wc_in + [
					'expected_rows' => 3,
					'file_hash'     => $hash,
				]
			)
		)
	);
	$t_ok(
		'[9] file_hash 不對：拒絕',
		'ys_mcp_import_file_changed' === $t_code(
			YSWooImportFileTools::validate(
				$wc_in + [
					'expected_rows' => 2,
					'file_hash'     => str_repeat( 'a', 64 ),
				]
			)
		)
	);
	$wc_go = $wc_in + [
		'expected_rows' => 2,
		'file_hash'     => $hash,
	];
	$pv    = YSWooImportFileTools::approval_preview( $wc_go );
	$t_ok( '[9] 核准單：檔案、整個檔案的比對結果、每列前 → 後', is_array( $pv ) && false !== strpos( $pv['summary'], '建立 2' ) && count( $pv['rows'] ) >= 5 && false !== strpos( (string) wp_json_encode( $pv['rows'], JSON_UNESCAPED_UNICODE ), $t_sku( 'w1' ) ), $t_msg( $pv ) );
	$x       = YSWooImportFileTools::import_file( $wc_go );
	$job     = is_array( $x ) ? (string) $x['job_id'] : '';
	$pending = '' !== $job ? YSImportJobs::live_actions( YSImportJobs::HOOK_RUN, $job ) : [];
	$st0     = '' !== $job ? (array) YSImportJobs::part( $job, 's' ) : [];
	$t_ok( '[9] 正式執行：建立工作、排進 Action Scheduler（群組 ys-mcp-import）', '' !== $job && ( [] !== $pending || (int) ( $st0['cursor'] ?? 0 ) > 0 ) && 2 === $x['total_rows'], $t_msg( $x ) );
	$t_as_ran = 0;
	$j        = '' !== $job ? $t_finish( $job, true ) : null;
	$t_ok( '[9] 用 Action Scheduler 處理排著的動作' . ( YSImportJobs::scheduler_ready() ? '' : '（沒有 Action Scheduler：WP-Cron 退路）' ), ! YSImportJobs::scheduler_ready() || $t_as_ran > 0 || (int) ( $st0['cursor'] ?? 0 ) > 0, 'ran=' . $t_as_ran );
	$w1 = $t_prod( 'w1' );
	$w2 = $t_prod( 'w2' );
	$wr = wc_get_product( (int) wc_get_product_id_by_sku( $t_sku( 'w2-r' ) ) );
	$wb = wc_get_product( (int) wc_get_product_id_by_sku( $t_sku( 'w2-b' ) ) );
	$cn = $w1 ? array_map( static fn( $id ): string => (string) get_term( (int) $id )->name, $w1->get_category_ids() ) : [];
	sort( $cn );
	$t_ok(
		'[9] 工作完成：W1 草稿、虛擬、精選、分類（逗號名稱下的子分類、另一個分類）、標籤、庫存 7、購買備註、欄位、SEO',
		is_array( $j ) && YSImportJobs::STATUS_DONE === $j['status'] && $w1 && 'draft' === $w1->get_status() && $w1->get_virtual() && $w1->get_featured() && [ $t_T . '-csv2', $t_T . '-csvsub' ] === $cn
			&& 2 === count( $w1->get_tag_ids() ) && 7 === (int) $w1->get_stock_quantity() && '=SUM(1)' === $w1->get_purchase_note() && 'csv 筆記' === get_post_meta( $w1->get_id(), 'ysmcp03_140w_note', true )
			&& ( ! $t_rm || 'SEO W1' === get_post_meta( $w1->get_id(), 'rank_math_title', true ) ),
		$t_msg( $j ) . ' cats=' . implode( ',', $cn ) . ' ' . ( '' !== $job ? $t_msg( YSWooImportFileTools::job_get( [ 'job_id' => $job, 'only' => 'all' ] ) ) : '' )
	);
	$t_ok(
		'[9] W2 可變：自訂屬性、2 個變體（藍停用）、預設紅、價格',
		$w2 && $w2->is_type( 'variable' ) && 2 === count( $w2->get_children() ) && $wr && '300' === $wr->get_regular_price() && 'publish' === $wr->get_status() && $wb && 'private' === $wb->get_status()
			&& '紅' === ( $w2->get_default_attributes()[ sanitize_title( '顏色' ) ] ?? '' ),
		$t_msg( $w2 ? $w2->get_default_attributes() : [] )
	);
	$jg = '' !== $job ? YSWooImportFileTools::job_get( [ 'job_id' => $job, 'only' => 'all' ] ) : null;
	$t_ok( '[9] job-get：進度 2／2、建立 2、每列結果有行號與商品', is_array( $jg ) && 2 === $jg['progress']['processed'] && 2 === $jg['progress']['created'] && 2 === count( $jg['rows'] ) && 2 === $jg['rows'][0]['row'] && null === $jg['next_cursor'], $t_msg( $jg ) );
	$ex = $t_imp( [ [ 'sku' => $t_sku( 'w1' ), 'name' => 'x' ] ], [ 'on_existing' => 'skip' ] );
	$t_ok( '[9] 檔案建的商品之後可以用列匯入比對到', 1 === $ex['summary']['skipped'] );

	/* ───── 10 CSV：WebToffee 格式 ───── */
	$wt_header = [ 'ID', 'post_title', 'post_name', 'post_status', 'post_content', 'post_excerpt', 'post_date', 'sku', 'parent_sku', 'regular_price', 'sale_price', 'stock', 'manage_stock', 'stock_status', 'backorders', 'sold_individually', 'downloadable', 'virtual', 'tax_status', 'comment_status', 'tax:product_type', 'tax:product_cat', 'tax:product_tag', 'tax:product_visibility', 'attribute:size', 'attribute_data:size', 'attribute_default:size', 'meta:attribute_size', 'meta:rank_math_focus_keyword', 'meta:rank_math_description', 'images' ];
	$wt_rows   = [
		[
			'post_title'                   => $t_T . ' T1',
			'post_status'                  => 'draft',
			'post_content'                 => '<p>T1 內容</p>',
			'post_excerpt'                 => 'T1 摘要',
			'post_date'                    => '2020-01-01 00:00:00',
			'sku'                          => $t_sku( 't1' ),
			'regular_price'                => '90',
			'sale_price'                   => '70',
			'stock'                        => '3',
			'manage_stock'                 => 'yes',
			'backorders'                   => 'notify',
			'sold_individually'            => 'yes',
			'downloadable'                 => 'no',
			'virtual'                      => 'yes',
			'tax_status'                   => 'none',
			'comment_status'               => 'closed',
			'tax:product_type'             => 'simple',
			'tax:product_cat'              => $t_T . '-wt > ' . $t_T . '-wtsub|' . $t_T . '-wt2',
			'tax:product_tag'              => $t_T . '-wtag',
			'tax:product_visibility'       => 'featured|exclude-from-search',
			'meta:rank_math_focus_keyword' => 'wt1',
			'meta:rank_math_description'   => 'WT 描述',
			'images'                       => $t_net ? $t_img( $t_T . '-wt.png' ) . ' ! alt : WT 圖 ! title : WT 標題' : '',
		],
		[
			'post_title'             => $t_T . ' T2',
			'post_status'            => 'draft',
			'sku'                    => $t_sku( 't2' ),
			'tax:product_type'       => 'variable',
			'attribute:size'         => 'S|M',
			'attribute_data:size'    => '0|1|1',
			'attribute_default:size' => 'S',
		],
		[
			'post_status'         => 'publish',
			'sku'                 => $t_sku( 't2-s' ),
			'parent_sku'          => $t_sku( 't2' ),
			'regular_price'       => '40',
			'tax:product_type'    => 'variation',
			'meta:attribute_size' => 'S',
		],
		[
			'post_status'         => 'private',
			'sku'                 => $t_sku( 't2-m' ),
			'parent_sku'          => $t_sku( 't2' ),
			'regular_price'       => '45',
			'tax:product_type'    => 'variation',
			'meta:attribute_size' => 'M',
		],
	];
	$wt_in     = [
		'attachment_id'        => $t_attach( 'wt.csv', $t_csv( $wt_header, $wt_rows ) ),
		'format'               => 'webtoffee',
		'create_missing_terms' => true,
	];
	YSWooImportCsv::forget();
	$d = YSWooImportFileTools::import_file( $wt_in + [ 'dry_run' => true ] );
	$t_ok( '[10] WebToffee dry_run：2 個商品、預覽沒有錯誤', is_array( $d ) && 2 === $d['total_rows'] && 'create' === $d['rows'][0]['action'] && 'create' === $d['rows'][1]['action'], $t_msg( $d ) );
	$x   = is_array( $d ) ? YSWooImportFileTools::import_file(
		$wt_in + [
			'expected_rows' => 2,
			'file_hash'     => $d['file_hash'],
		]
	) : null;
	$job = is_array( $x ) ? (string) $x['job_id'] : '';
	$j   = '' !== $job ? $t_finish( $job ) : null;
	$t1  = $t_prod( 't1' );
	$t2  = $t_prod( 't2' );
	$ts  = wc_get_product( (int) wc_get_product_id_by_sku( $t_sku( 't2-s' ) ) );
	$tm  = wc_get_product( (int) wc_get_product_id_by_sku( $t_sku( 't2-m' ) ) );
	$t_ok(
		'[10] T1：價格、管理庫存 3、缺貨下單 notify、限購一件、虛擬、不課稅、關評論、精選、只在目錄可見、分類 2 個、標籤、摘要',
		is_array( $j ) && YSImportJobs::STATUS_DONE === $j['status'] && $t1 && '90' === $t1->get_regular_price() && '70' === $t1->get_sale_price() && 3 === (int) $t1->get_stock_quantity() && 'notify' === $t1->get_backorders()
			&& $t1->get_sold_individually() && $t1->get_virtual() && 'none' === $t1->get_tax_status() && false === $t1->get_reviews_allowed() && $t1->get_featured() && 'catalog' === $t1->get_catalog_visibility()
			&& 2 === count( $t1->get_category_ids() ) && 1 === count( $t1->get_tag_ids() ) && 'T1 摘要' === $t1->get_short_description(),
		$t_msg( $j ) . ' ' . ( '' !== $job ? $t_msg( YSWooImportFileTools::job_get( [ 'job_id' => $job, 'only' => 'all' ] ) ) : '' )
	);
	$t_ok( '[10] T1 的 Rank Math（meta:rank_math_*）', ! $t_rm || ( $t1 && 'wt1' === get_post_meta( $t1->get_id(), 'rank_math_focus_keyword', true ) && 'WT 描述' === get_post_meta( $t1->get_id(), 'rank_math_description', true ) ) );
	if ( $t_net ) {
		$im = $t1 ? (int) $t1->get_image_id() : 0;
		$t_ok( '[10] T1 的圖片（images 欄的 alt、title）背景下載完', $im > 0 && 'WT 圖' === get_post_meta( $im, '_wp_attachment_image_alt', true ) && 'WT 標題' === get_the_title( $im ), 'img=' . $im . ' title=' . ( $im > 0 ? get_the_title( $im ) : '' ) );
	} else {
		$t_skipf( '[10] T1 的圖片', 'DEV 解析不到 example.com 或沒有 cURL' );
	}
	$sa = $t2 ? ( $t2->get_attributes()['size'] ?? null ) : null;
	$t_ok(
		'[10] T2 可變：attribute:size（選項 S、M、用於變體）、預設 S、兩個變體（M 停用）',
		$t2 && $t2->is_type( 'variable' ) && $sa && [ 'S', 'M' ] === $sa->get_options() && $sa->get_variation() && 'S' === ( $t2->get_default_attributes()['size'] ?? '' )
			&& $ts && 'S' === ( $ts->get_attributes()['size'] ?? '' ) && '40' === $ts->get_regular_price() && $tm && 'private' === $tm->get_status(),
		$t_msg( $t2 ? [ array_keys( $t2->get_attributes() ), $t2->get_default_attributes(), $t2->get_children(), $ts ? $ts->get_attributes() : null ] : null )
	);
	// match_by=id＋on_existing=skip（既有的 ID 略過、找不到的 ID 新增並警告）。
	$wt2_rows = [
		[
			'ID'               => (string) $pb->get_id(),
			'post_title'       => $t_T . ' 不該改',
			'sku'              => $t_sku( 'b' ),
			'tax:product_type' => 'simple',
		],
		[
			'ID'               => '987654321',
			'post_title'       => $t_T . ' T3',
			'post_status'      => 'draft',
			'sku'              => $t_sku( 't3' ),
			'tax:product_type' => 'simple',
		],
	];
	$wt2_in   = [
		'attachment_id' => $t_attach( 'wt2.csv', $t_csv( $wt_header, $wt2_rows ) ),
		'format'        => 'webtoffee',
		'match_by'      => 'id',
		'on_existing'   => 'skip',
	];
	YSWooImportCsv::forget();
	$d   = YSWooImportFileTools::import_file( $wt2_in + [ 'dry_run' => true ] );
	$x   = is_array( $d ) ? YSWooImportFileTools::import_file(
		$wt2_in + [
			'expected_rows' => 2,
			'file_hash'     => $d['file_hash'],
		]
	) : null;
	$job = is_array( $x ) ? (string) $x['job_id'] : '';
	$j   = '' !== $job ? $t_finish( $job ) : null;
	$st  = '' !== $job ? (array) YSImportJobs::part( $job, 's' ) : [];
	$t_ok( '[10] match_by=id＋on_existing=skip：既有的略過、找不到的 ID 新增', is_array( $d ) && 1 === $d['estimate']['skip'] && 1 === (int) ( $st['counts']['skipped'] ?? 0 ) && 1 === (int) ( $st['counts']['created'] ?? 0 ) && $t_T . ' 不該改' !== $t_prod( 'b' )->get_name() && null !== $t_prod( 't3' ), $t_msg( [ $d['estimate'] ?? null, $st['counts'] ?? null ] ) );

	/* ───── 11 CSV：自訂對應 ───── */
	$cu_header = [ '編號', '品名', '價格', '分類', '備註', 'SEO', '顏色', '父', '忽略' ];
	$cu_rows   = [
		[
			'編號' => $t_sku( 'u1' ),
			'品名' => $t_T . ' U1',
			'分類' => $t_T . '-u > ' . $t_T . '-usub|' . $t_T . '-u2',
			'備註' => 'u 筆記',
			'SEO'  => 'U1 SEO',
			'顏色' => '紅|藍',
			'忽略' => 'zzz',
		],
		[
			'編號' => $t_sku( 'u1-r' ),
			'價格' => '11',
			'顏色' => '紅',
			'父'   => $t_sku( 'u1' ),
		],
		[
			'編號' => $t_sku( 'u2' ),
			'品名' => $t_T . ' U2',
			'價格' => '22',
		],
	];
	$cu_map    = [
		'編號' => 'sku',
		'品名' => 'name',
		'價格' => 'regular_price',
		'分類' => 'categories',
		'備註' => 'fields.ysmcp03_140w_note',
		'SEO'  => 'rank_math.title',
		'顏色' => 'attribute.顏色',
		'父'   => 'parent',
		'忽略' => 'skip',
	];
	$cu_text   = $t_csv( $cu_header, $cu_rows );
	$cu_in     = [
		'attachment_id'        => $t_attach( 'cu.csv', $cu_text ),
		'format'               => 'custom',
		'mapping'              => $cu_map,
		'create_missing_terms' => true,
	];
	YSWooImportCsv::forget();
	$d = YSWooImportFileTools::import_file( $cu_in + [ 'dry_run' => true ] );
	$t_ok( '[11] 自訂對應 dry_run：CSV 3 列、2 個商品（U1 帶 1 個變體）', is_array( $d ) && 2 === $d['total_rows'] && 3 === $d['csv_rows'] && [ 3 ] === ( $d['rows'][0]['variation_lines'] ?? null ), $t_msg( $d ) );
	$cu_rows[0]['型別'] = 'variable';
	$cu_in2             = [
		'attachment_id'        => $t_attach( 'cu2.csv', $t_csv( array_merge( $cu_header, [ '型別' ] ), $cu_rows ) ),
		'format'               => 'custom',
		'mapping'              => $cu_map + [ '型別' => 'type' ],
		'create_missing_terms' => true,
	];
	YSWooImportCsv::forget();
	$d   = YSWooImportFileTools::import_file( $cu_in2 + [ 'dry_run' => true ] );
	$x   = is_array( $d ) ? YSWooImportFileTools::import_file(
		$cu_in2 + [
			'expected_rows' => 2,
			'file_hash'     => $d['file_hash'],
		]
	) : null;
	$job = is_array( $x ) ? (string) $x['job_id'] : '';
	$j   = '' !== $job ? $t_finish( $job ) : null;
	$u1  = $t_prod( 'u1' );
	$ur  = wc_get_product( (int) wc_get_product_id_by_sku( $t_sku( 'u1-r' ) ) );
	$t_ok(
		'[11] 自訂對應執行完：U1 可變（分類 2 個、欄位、SEO、屬性 紅|藍）、變體 u1-r 11 元、U2 簡單 22 元',
		is_array( $j ) && YSImportJobs::STATUS_DONE === $j['status'] && $u1 && $u1->is_type( 'variable' ) && 2 === count( $u1->get_category_ids() ) && 'u 筆記' === get_post_meta( $u1->get_id(), 'ysmcp03_140w_note', true )
			&& ( ! $t_rm || 'U1 SEO' === get_post_meta( $u1->get_id(), 'rank_math_title', true ) ) && $ur && '11' === $ur->get_regular_price() && $t_prod( 'u2' ) && '22' === $t_prod( 'u2' )->get_regular_price(),
		$t_msg( $j ) . ' ' . ( '' !== $job ? $t_msg( YSWooImportFileTools::job_get( [ 'job_id' => $job, 'only' => 'all' ] ) ) : $t_msg( $d ) )
	);
	// Big5。
	$big5 = mb_convert_encoding( $cu_text, 'CP950', 'UTF-8' );
	YSWooImportCsv::forget();
	$d = YSWooImportFileTools::import_file(
		[
			'attachment_id' => $t_attach( 'big5.csv', (string) $big5 ),
			'format'        => 'custom',
			'mapping'       => $cu_map,
			'dry_run'       => true,
		]
	);
	$t_ok( '[11] Big5 檔：自動判斷、中文欄名與內容正確', is_array( $d ) && 'big5' === $d['encoding'] && $t_T . ' U1' === ( $d['rows'][0]['parsed']['name'] ?? '' ), $t_msg( $d ) );
	// 網址來源。
	if ( $t_net ) {
		$t_csv_body[ '/ysmcp03-140w/' . $t_T . '.csv' ] = $cu_text;
		YSWooImportCsv::forget();
		$d = YSWooImportFileTools::import_file(
			[
				'url'     => $t_img( $t_T . '.csv' ),
				'format'  => 'custom',
				'mapping' => $cu_map,
				'dry_run' => true,
			]
		);
		$t_ok( '[11] 網址來源（安全下載）：dry_run 解析', is_array( $d ) && 2 === $d['total_rows'], $t_msg( $d ) );
	} else {
		$t_skipf( '[11] 網址來源', 'DEV 解析不到 example.com 或沒有 cURL' );
	}
	$t_rej = [
		'custom 沒有 mapping'            => [
			[
				'attachment_id' => $cu_in['attachment_id'],
				'format'        => 'custom',
			],
			'ys_mcp_import_mapping',
		],
		'mapping 的欄名不在表頭'         => [
			[
				'attachment_id' => $cu_in['attachment_id'],
				'format'        => 'custom',
				'mapping'       => [ '不存在' => 'sku' ],
			],
			'ys_mcp_import_mapping',
		],
		'mapping 對到不能匯入的欄位'     => [
			[
				'attachment_id' => $cu_in['attachment_id'],
				'format'        => 'custom',
				'mapping'       => [ '編號' => 'post_author' ],
			],
			'ys_mcp_import_mapping',
		],
		'格式選錯（一個認得的欄都沒有）' => [
			[
				'attachment_id' => $t_attach( 'foo.csv', "ysmcp03foo,ysmcp03bar\n1,2\n" ),
				'format'        => 'woocommerce',
			],
			'ys_mcp_import_columns',
		],
		'附件不是 CSV'                   => [
			[
				'attachment_id' => $t_attach( 'x.png', $t_png, 'image/png' ),
				'format'        => 'woocommerce',
			],
			'ys_mcp_import_source',
		],
		'同時給附件與網址'               => [
			[
				'attachment_id' => $cu_in['attachment_id'],
				'url'           => 'https://example.com/a.csv',
			],
			'ys_mcp_import_source',
		],
		'二進位內容'                     => [
			[
				'attachment_id' => $t_attach( 'bin.csv', "a,b\n\0\0\0,1\n" ),
				'format'        => 'woocommerce',
			],
			'ys_mcp_import_not_text',
		],
		'只有表頭'                       => [
			[
				'attachment_id' => $t_attach( 'head.csv', "SKU,Name\n" ),
				'format'        => 'woocommerce',
			],
			'ys_mcp_import_empty',
		],
	];
	foreach ( $t_rej as $label => [ $in, $code ] ) {
		YSWooImportCsv::forget();
		$res = YSWooImportFileTools::validate( $in + [ 'dry_run' => true ] );
		$t_ok( '[11] 拒絕：' . $label, $code === $t_code( $res ), $t_msg( $res ) );
	}

	/* ───── 12 背景工作：分段、錯誤分頁、取消 ───── */
	$bg_rows = [];
	$bad_at  = [ 3, 7, 12, 26, 29 ];
	for ( $i = 1; $i <= 30; $i++ ) {
		$bg_rows[] = [
			'編號' => $t_sku( 'bg' . $i ),
			'品名' => $t_T . ' BG' . $i,
			'價格' => in_array( $i, $bad_at, true ) ? '5' : '10',
			'特價' => in_array( $i, $bad_at, true ) ? '9' : '',
		];
	}
	$bg_map = [
		'編號' => 'sku',
		'品名' => 'name',
		'價格' => 'regular_price',
		'特價' => 'sale_price',
	];
	$bg_in  = [
		'attachment_id' => $t_attach( 'bg.csv', $t_csv( [ '編號', '品名', '價格', '特價' ], $bg_rows ) ),
		'format'        => 'custom',
		'mapping'       => $bg_map,
	];
	$t_zero = static fn(): float => 0.0;
	$t_add( 'ys_mcp_import_time_budget', $t_zero );
	YSWooImportCsv::forget();
	$d   = YSWooImportFileTools::import_file( $bg_in + [ 'dry_run' => true ] );
	$x   = is_array( $d ) ? YSWooImportFileTools::import_file(
		$bg_in + [
			'expected_rows' => 30,
			'file_hash'     => $d['file_hash'],
		]
	) : null;
	$job = is_array( $x ) ? (string) $x['job_id'] : '';
	if ( '' !== $job ) {
		YSImportJobs::unschedule( $job ); // 這個工作由測具自己跑。
	}
	$j  = '' !== $job ? $t_finish( $job ) : null;
	$st = '' !== $job ? (array) YSImportJobs::part( $job, 's' ) : [];
	$t_ok( '[12] 30 列、時間預算 0：每次至少一列，分 30 次跑完、結果分 2 段；建立 25、失敗 5', is_array( $j ) && YSImportJobs::STATUS_DONE === $j['status'] && (int) ( $st['runs'] ?? 0 ) >= 30 && 25 === (int) ( $st['counts']['created'] ?? 0 ) && 5 === (int) ( $st['counts']['failed'] ?? 0 ) && is_array( YSImportJobs::part( $job, 'r1' ) ), $t_msg( $st['counts'] ?? [] ) . ' runs=' . ( $st['runs'] ?? '' ) );
	$lines  = [];
	$cursor = 0;
	$pages  = 0;
	do {
		$pg = YSWooImportFileTools::job_get(
			[
				'job_id' => $job,
				'only'   => 'errors',
				'limit'  => 2,
				'cursor' => $cursor,
			]
		);
		++$pages;
		foreach ( (array) ( is_array( $pg ) ? ( $pg['rows'] ?? [] ) : [] ) as $row ) {
			$lines[] = (int) $row['row'];
		}
		$cursor = is_array( $pg ) ? ( $pg['next_cursor'] ?? null ) : null;
	} while ( null !== $cursor && $pages < 10 );
	$t_ok( '[12] 錯誤用游標分頁（每頁 2）：3 頁、行號是第 4、8、13、27、30 行', [ 4, 8, 13, 27, 30 ] === $lines && 3 === $pages, implode( ',', $lines ) . ' pages=' . $pages );
	$all = YSWooImportFileTools::job_get(
		[
			'job_id' => $job,
			'only'   => 'all',
			'limit'  => 100,
		]
	);
	$t_ok( '[12] only=all：30 列、next_cursor null', is_array( $all ) && 30 === count( $all['rows'] ?? [] ) && null === $all['next_cursor'] );
	// 取消。
	$cn_rows = [];
	for ( $i = 0; $i < 5; $i++ ) {
		$cn_rows[] = [
			'編號' => $t_sku( 'cn' . $i ),
			'品名' => $t_T . ' CN' . $i,
			'價格' => '10',
		];
	}
	$cn_in = [
		'attachment_id' => $t_attach( 'cn.csv', $t_csv( [ '編號', '品名', '價格', '特價' ], $cn_rows ) ),
		'format'        => 'custom',
		'mapping'       => $bg_map,
	];
	YSWooImportCsv::forget();
	$d   = YSWooImportFileTools::import_file( $cn_in + [ 'dry_run' => true ] );
	$x   = is_array( $d ) ? YSWooImportFileTools::import_file(
		$cn_in + [
			'expected_rows' => 5,
			'file_hash'     => $d['file_hash'],
		]
	) : null;
	$job = is_array( $x ) ? (string) $x['job_id'] : '';
	if ( '' !== $job ) {
		YSImportJobs::unschedule( $job );
		YSWooImportFileRunner::run( $job );
	}
	$c1 = YSWooImportFileTools::job_cancel( [ 'job_id' => $job ] );
	$j  = '' !== $job ? YSImportJobs::run_now( $job ) : null;
	$st = '' !== $job ? (array) YSImportJobs::part( $job, 's' ) : [];
	$c2 = YSWooImportFileTools::job_cancel( [ 'job_id' => $job ] );
	$t_ok( '[12] 取消：跑了 1 列後取消，之後不再跑；狀態 cancelled；再取消回已結束', is_array( $c1 ) && true === $c1['cancelled'] && is_array( $j ) && YSImportJobs::STATUS_CANCELLED === $j['status'] && 1 === (int) ( $st['cursor'] ?? 0 ) && null !== $t_prod( 'cn0' ) && null === $t_prod( 'cn1' ) && is_array( $c2 ) && false === $c2['cancelled'], $t_msg( [ $c1, $st, $c2 ] ) );
	$t_remove( 'ys_mcp_import_time_budget', $t_zero );

	/* ───── 13 端到端（YSToolCaller） ───── */
	$made = YSAgentRepository::create(
		[
			'name'    => $t_T . '-agent',
			'user_id' => $t_admin,
		],
		$t_admin
	);
	if ( is_wp_error( $made ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $made->get_error_message() );
	}
	$t_agent  = (int) $made[0];
	$t_grants = [
		'ys-mcp/woocommerce-products-import-preview' => 'auto',
		'ys-mcp/woocommerce-products-import'         => 'auto',
		'ys-mcp/woocommerce-products-import-file'    => 'auto',
		'ys-mcp/woocommerce-import-job-get'          => 'auto',
		'ys-mcp/woocommerce-import-job-cancel'       => 'auto',
		'ys-mcp/woocommerce-products-bulk-status'    => YSAbilityPolicy::default_mode_for( wp_get_ability( 'ys-mcp/woocommerce-products-bulk-status' ) ),
	];
	$t_ok( '[13] 批次改狀態是破壞性：授權的預設模式是要核准', 'approval' === $t_grants['ys-mcp/woocommerce-products-bulk-status'] );
	YSGrantRepository::replace( $t_agent, $t_grants, YSGrantRepository::SET_BY_ADMIN );
	YSRequestContext::set( YSAgentRepository::find( $t_agent ), '127.0.0.1' );
	$t_call = static function ( string $action, array $args ): array {
		YSWooImportTools::forget();
		YSWooImportCsv::forget();
		$res = YSToolCaller::call(
			140,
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
	$e = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_sku( 'x1' ), 'name' => $t_T . ' X1', 'regular_price' => '10' ] ] ] );
	$t_ok( '[13] 授權自動：只建草稿直接執行', false === $e['error'] && null !== $t_prod( 'x1' ) && 'draft' === $t_prod( 'x1' )->get_status(), $e['code'] . ' ' . $e['text'] );
	$args = [
		'rows' => [
			[
				'sku'           => $t_sku( 'x2' ),
				'name'          => $t_T . ' X2',
				'regular_price' => '10',
				'status'        => 'publish',
			],
		],
	];
	$e    = $t_call( 'products-import', $args );
	$ap   = $e['approval_id'] > 0 ? YSApprovalRepository::find( $e['approval_id'] ) : null;
	$t_ok( '[13] 上架：開核准單、沒有建立；核准單預覽列出這一列', 'approval_required' === $e['code'] && $e['approval_id'] > 0 && null === $t_prod( 'x2' ) && is_array( $ap ) && false !== strpos( (string) ( $ap['human_preview'] ?? '' ), $t_sku( 'x2' ) ), $e['code'] . ' ' . $e['text'] );
	if ( $e['approval_id'] > 0 ) {
		YSApprovalRepository::approve( $e['approval_id'], $t_admin, 24 );
		$e2 = $t_call( 'products-import', $args + [ '_ys_approval_id' => $e['approval_id'] ] );
		$t_ok( '[13] 核准後帶 _ys_approval_id 重送：建立並上架', false === $e2['error'] && $t_prod( 'x2' ) && 'publish' === $t_prod( 'x2' )->get_status(), $e2['code'] . ' ' . $e2['text'] );
	}
	$e = $t_call(
		'products-import',
		[
			'rows' => [
				[
					'sku'    => $t_sku( 'x3' ),
					'name'   => 'ok',
					'status' => 'publish',
				],
				[
					'sku'           => $t_sku( 'x4' ),
					'regular_price' => '1',
					'sale_price'    => '2',
				],
			],
		]
	);
	$t_ok( '[13] 要核准時有不合格的列：不開單、回每列錯誤、沒有建立', true === $e['error'] && 'ys_mcp_import_invalid_rows' === $e['code'] && 0 === $e['approval_id'] && null === $t_prod( 'x3' ), $e['code'] . ' ' . $e['text'] );
	$e = $t_call(
		'products-import',
		[
			'rows' => [
				[
					'sku'  => $t_sku( 'x5' ),
					'name' => 'ok',
				],
				[
					'sku'           => $t_sku( 'x6' ),
					'regular_price' => '1',
					'sale_price'    => '2',
				],
			],
		]
	);
	$t_ok( '[13] 不用核准時有不合格的列：照寫合格的、回報失敗的', false === $e['error'] && null !== $t_prod( 'x5' ) && null === $t_prod( 'x6' ) && 1 === (int) ( $e['sc']['summary']['failed'] ?? 0 ), $e['code'] . ' ' . $e['text'] );
	$e = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_sku( 'x2' ), 'name' => $t_T . ' X2 改' ] ] ] );
	$t_ok( '[13] 更新已上架的商品（沒給 status）：開核准單', 'approval_required' === $e['code'] && null !== $t_prod( 'x2' ) && $t_T . ' X2' === $t_prod( 'x2' )->get_name(), $e['code'] . ' ' . $e['text'] );
	YSGrantRepository::replace( $t_agent, [ 'ys-mcp/woocommerce-products-import' => 'approval' ] + $t_grants, YSGrantRepository::SET_BY_ADMIN );
	YSRequestContext::set( YSAgentRepository::find( $t_agent ), '127.0.0.1' );
	$e = $t_call(
		'products-import',
		[
			'rows' => [
				[
					'sku'  => $t_sku( 'x7' ),
					'name' => 'ok',
				],
				[
					'sku'           => $t_sku( 'x8' ),
					'regular_price' => '1',
					'sale_price'    => '2',
				],
			],
		]
	);
	$t_ok( '[13] 授權設成要核准：草稿列也一樣，有不合格的列就不開單', 'ys_mcp_import_invalid_rows' === $e['code'] && 0 === $e['approval_id'], $e['code'] . ' ' . $e['text'] );
	$e = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_sku( 'x7' ), 'name' => 'ok' ] ] ] );
	$t_ok( '[13] 授權設成要核准：草稿列開核准單', 'approval_required' === $e['code'] && null === $t_prod( 'x7' ), $e['code'] . ' ' . $e['text'] );
	YSGrantRepository::replace( $t_agent, $t_grants, YSGrantRepository::SET_BY_ADMIN );
	YSRequestContext::set( YSAgentRepository::find( $t_agent ), '127.0.0.1' );
	$e = $t_call( 'products-import-preview', [ 'rows' => [ [ 'sku' => $t_sku( 'x9' ), 'name' => 'ok' ] ] ] );
	$t_ok( '[13] 預覽工具經 YSToolCaller：不寫', false === $e['error'] && 'create' === ( $e['sc']['rows'][0]['action'] ?? '' ) && null === $t_prod( 'x9' ), $e['code'] . ' ' . $e['text'] );
	$fx = [
		'attachment_id' => $cu_in['attachment_id'],
		'format'        => 'custom',
		'mapping'       => $cu_map,
	];
	$e  = $t_call( 'products-import-file', $fx + [ 'dry_run' => true ] );
	$t_ok( '[13] 檔案 dry_run：授權自動直接執行、不用核准', false === $e['error'] && 2 === (int) ( $e['sc']['total_rows'] ?? 0 ), $e['code'] . ' ' . $e['text'] );
	$fx2 = $fx + [
		'expected_rows' => 2,
		'file_hash'     => (string) ( $e['sc']['file_hash'] ?? '' ),
		'on_existing'   => 'skip',
	];
	$e   = $t_call( 'products-import-file', $fx2 );
	$t_ok( '[13] 檔案正式執行、每一件都略過：不開核准單，直接說原因', 'ys_mcp_import_nothing' === $e['code'] && 0 === $e['approval_id'] && false !== strpos( $e['text'], '略過 2 個' ), $e['code'] . ' ' . $e['text'] );
	$fx2['on_existing'] = 'update';
	$e                  = $t_call( 'products-import-file', $fx2 );
	$t_ok( '[13] 檔案正式執行：一律開核准單', 'approval_required' === $e['code'] && $e['approval_id'] > 0, $e['code'] . ' ' . $e['text'] );
	if ( $e['approval_id'] > 0 ) {
		YSApprovalRepository::approve( $e['approval_id'], $t_admin, 24 );
		$e2  = $t_call( 'products-import-file', $fx2 + [ '_ys_approval_id' => $e['approval_id'] ] );
		$job = (string) ( $e2['sc']['job_id'] ?? '' );
		$j   = '' !== $job ? $t_finish( $job ) : null;
		$e3  = '' !== $job ? $t_call(
			'import-job-get',
			[
				'job_id' => $job,
				'only'   => 'all',
			]
		) : [
			'error' => true,
			'text'  => '',
			'sc'    => [],
		];
		$t_ok( '[13] 核准後重送：建立背景工作、跑完；import-job-get 讀得到（既有的都更新）', '' !== $job && is_array( $j ) && YSImportJobs::STATUS_DONE === $j['status'] && false === $e3['error'] && 2 === (int) ( $e3['sc']['progress']['updated'] ?? 0 ), $e2['code'] . ' ' . $e2['text'] . ' / ' . $e3['text'] );
	}
	$x1 = $t_prod( 'x1' );
	if ( $x1 ) {
		$bs = [
			'product_ids' => [ $x1->get_id() ],
			'status'      => 'pending',
		];
		$e  = $t_call( 'products-bulk-status', $bs );
		$t_ok( '[13] 批次改狀態（預設授權模式）：開核准單、狀態沒變','approval_required' === $e['code'] && 'draft' === $t_prod( 'x1' )->get_status(), $e['code'] . ' ' . $e['text'] );
		if ( $e['approval_id'] > 0 ) {
			YSApprovalRepository::approve( $e['approval_id'], $t_admin, 24 );
			$e2 = $t_call( 'products-bulk-status', $bs + [ '_ys_approval_id' => $e['approval_id'] ] );
			$t_ok( '[13] 批次改狀態核准後執行', false === $e2['error'] && 'pending' === $t_prod( 'x1' )->get_status(), $e2['code'] . ' ' . $e2['text'] );
		}
	}
	YSRequestContext::clear();

	/* ───── 14 權限 ───── */
	$t_mk = static function ( string $role ) use ( &$t_users, $t_T ): int {
		$login = $t_T . '-' . $role;
		$id    = wp_insert_user(
			[
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => $login . '@example.com',
				'role'       => $role,
			]
		);
		if ( is_wp_error( $id ) ) {
			return 0;
		}
		$t_users[] = (int) $id;
		return (int) $id;
	};
	$u_sm = $t_mk( 'shop_manager' );
	$u_ct = $t_mk( 'contributor' );
	$t_ok( '[14] 測具建立 shop_manager 與投稿者', $u_sm > 0 && $u_ct > 0 );
	wp_set_current_user( $u_sm );
	$r = $t_imp( [ [ 'sku' => $t_sku( 's1' ), 'name' => $t_T . ' S1', 'status' => 'publish' ] ] );
	$t_ok( '[14] shop_manager：可以建立並上架', 1 === $r['summary']['created'] && 'publish' === $t_prod( 's1' )->get_status(), $t_msg( $r ) );
	$f = $t_deny( [ 'publish_products' ] );
	$t_add( 'user_has_cap', $f, 10, 1 );
	$r = $t_prev(
		[
			[
				'sku'    => $t_sku( 's2' ),
				'name'   => 'x',
				'status' => 'publish',
			],
			[
				'sku'  => $t_sku( 's3' ),
				'name' => 'y',
			],
		]
	);
	$t_ok( '[14] 沒有 publish_products：上架的列不合格、草稿的列可以', 'error' === ( $r['rows'][0]['action'] ?? '' ) && 'create' === ( $r['rows'][1]['action'] ?? '' ), $t_msg( $r ) );
	$t_remove( 'user_has_cap', $f, 10 );
	$a_id = $pa->get_id();
	$mm   = static function ( $caps, $cap, $uid, $args ) use ( $a_id ) {
		if ( 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $a_id ) {
			return [ 'do_not_allow' ];
		}
		return $caps;
	};
	$t_add( 'map_meta_cap', $mm, 10, 4 );
	$r = $t_prev( [ [ 'sku' => $t_sku( 'a' ), 'name' => 'x' ] ] );
	$t_ok( '[14] 沒有這個商品的 edit_product：那一列不合格', 'error' === ( $r['rows'][0]['action'] ?? '' ) && false !== strpos( $t_errs( $r['rows'][0] ), '#' . $a_id ), $t_msg( $r ) );
	$t_remove( 'map_meta_cap', $mm, 10 );
	$f = $t_deny( [ 'manage_product_terms', 'edit_product_terms' ] );
	$t_add( 'user_has_cap', $f, 10, 1 );
	$r = $t_prev( [ [ 'sku' => $t_sku( 's4' ), 'categories' => [ $t_T . '-newcat' ] ] ], [ 'create_missing_terms' => true ] );
	$t_ok( '[14] 不能新增分類的帳號：要新增分類的列不合格', 'error' === ( $r['rows'][0]['action'] ?? '' ), $t_msg( $r ) );
	$t_remove( 'user_has_cap', $f, 10 );
	$f  = $t_deny( [ 'delete_products', 'delete_published_products', 'delete_others_products' ] );
	$s1 = $t_prod( 's1' );
	$t_add( 'user_has_cap', $f, 10, 1 );
	$t_ok(
		'[14] 批次改狀態：不能刪除商品的帳號不能移到垃圾桶',
		$s1 && 'ys_mcp_forbidden' === $t_code(
			YSWooBulkStatusTools::permission(
				[
					'product_ids' => [ $s1->get_id() ],
					'status'      => 'trash',
				]
			)
		)
	);
	$t_remove( 'user_has_cap', $f, 10 );
	wp_set_current_user( $u_ct );
	$t_ok(
		'[14] 投稿者：匯入、批次改狀態的權限都不過',
		is_wp_error( YSWooImportTools::permission( [] ) ) && is_wp_error(
			YSWooBulkStatusTools::permission(
				[
					'product_ids' => [ $pa->get_id() ],
					'status'      => 'draft',
				]
			)
		)
	);
	$g = static function ( $allcaps ) {
		$allcaps['edit_products'] = true;
		return $allcaps;
	};
	$t_add( 'user_has_cap', $g, 10, 1 );
	$t_ok( '[14] 看不到別人建立的工作（不透露存不存在）', 'ys_mcp_import_job_not_found' === $t_code( YSWooImportFileTools::job_permission( [ 'job_id' => $job ] ) ) && 'ys_mcp_import_job_not_found' === $t_code( YSWooImportFileTools::job_permission( [ 'job_id' => 'imp_zzzzzzzzzzzz' ] ) ) );
	$t_remove( 'user_has_cap', $g, 10 );
	wp_set_current_user( $t_admin );
	$t_ok( '[14] 建立者（管理員）看得到自己的工作', true === YSWooImportFileTools::job_permission( [ 'job_id' => $job ] ), 'job=' . $job );

	/* ───── 15 批次改狀態 ───── */
	$ids = [ $pa->get_id(), $pb->get_id() ];
	$t_ok(
		'[15] 已經是目標狀態：不用改',
		'ys_mcp_bulk_status_nothing' === $t_code(
			YSWooBulkStatusTools::validate(
				[
					'product_ids' => $ids,
					'status'      => 'draft',
				]
			)
		)
	);
	$t_ok(
		'[15] 找不到的 ID：拒絕',
		'ys_mcp_not_found' === $t_code(
			YSWooBulkStatusTools::validate(
				[
					'product_ids' => [ 987654321 ],
					'status'      => 'draft',
				]
			)
		)
	);
	$t_ok(
		'[15] 變體：拒絕',
		'ys_mcp_invalid_input' === $t_code(
			YSWooBulkStatusTools::validate(
				[
					'product_ids' => [ (int) wc_get_product_id_by_sku( $t_sku( 'c-rs' ) ) ],
					'status'      => 'draft',
				]
			)
		)
	);
	$to_pub = [
		'product_ids' => $ids,
		'status'      => 'publish',
	];
	$pv     = YSWooBulkStatusTools::preview( $to_pub );
	$t_ok( '[15] 預覽：每個商品 草稿 → 上架', is_array( $pv ) && 2 === count( $pv['rows'] ) && false !== strpos( $pv['rows'][0]['value'], '草稿 → 上架' ), $t_msg( $pv ) );
	$x = YSWooBulkStatusTools::execute( $to_pub );
	$t_ok( '[15] 上架 2 個並讀回', is_array( $x ) && 2 === $x['summary']['changed'] && 'publish' === get_post_status( $ids[0] ) && 'publish' === get_post_status( $ids[1] ), $t_msg( $x ) );
	$x = YSWooBulkStatusTools::execute(
		[
			'product_ids' => [ $ids[1] ],
			'status'      => 'trash',
		]
	);
	$t_ok( '[15] 移到垃圾桶', is_array( $x ) && 1 === $x['summary']['changed'] && 'trash' === get_post_status( $ids[1] ), $t_msg( $x ) );
	$x = YSWooBulkStatusTools::execute(
		[
			'product_ids' => [ $ids[1] ],
			'status'      => 'draft',
		]
	);
	$t_ok( '[15] 從垃圾桶還原成草稿', is_array( $x ) && 1 === $x['summary']['changed'] && 'draft' === get_post_status( $ids[1] ), $t_msg( $x ) );

	/* ───── 16 解除安裝 ───── */
	if ( [] !== $t_jobs0 ) {
		$t_skipf( '[16] 解除安裝的清理', '站上有測具之前就存在的匯入工作，clear_runtime() 會一併清掉，所以不跑' );
	} else {
		$dummy = YSImportJobs::create( YSImportJobs::TYPE_IMAGES, [ 'source' => $t_T ] );
		YSImportJobs::later( YSImportJobs::HOOK_WATCH, [ $dummy ], 3600 );
		YSImportUninstall::clear_runtime();
		$left_opt = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . YSImportJobs::table() ); // phpcs:ignore WordPress.DB
		$left_as  = function_exists( 'as_get_scheduled_actions' ) ? count(
			(array) as_get_scheduled_actions(
				[
					'group'    => YSImportJobs::GROUP,
					'status'   => 'pending',
					'per_page' => 5,
				],
				'ids'
			)
		) : 0;
		$t_ok( '[16] 解除安裝的清理：工作資料表清空、排程都清掉', 0 === $left_opt && 0 === $left_as && false === wp_next_scheduled( YSImportJobs::HOOK_WATCH, [ $dummy ] ), "opt={$left_opt} as={$left_as}" );
	}
} catch ( \Throwable $e ) {
	$t_ok( '[例外] ' . get_class( $e ), false, $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	/* ───── 清理 ───── */
	if ( class_exists( YSRequestContext::class ) ) {
		YSRequestContext::clear();
	}
	wp_set_current_user( $t_admin );
	foreach ( $t_filters as $f ) {
		if ( 'pre_http_request' !== $f[0] ) {
			remove_filter( $f[0], $f[1], $f[2] );
		}
	}
	unregister_post_meta( 'product', 'ysmcp03_140w_note' );
	// 工作（這次測具建的）。
	foreach ( array_diff( YSImportJobs::all_ids(), $t_jobs0 ) as $jid ) {
		YSImportJobs::delete( $jid );
	}
	$t_ok( '[清理] 測具建的匯入工作都刪掉', [] === array_diff( YSImportJobs::all_ids(), $t_jobs0 ) );
	// 商品與變體：名稱或 SKU 有測具前綴的。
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
	$t_ok( '[清理] 測具建的商品與變體都刪掉', 0 === $left_p, 'left=' . $left_p );
	// 附件：測具上傳的 CSV、下載的圖片。
	$aids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", YSImportImageFetcher::META_URL, $like ) ); // phpcs:ignore WordPress.DB
	foreach ( array_unique( array_merge( $t_atts, array_map( 'intval', (array) $aids ) ) ) as $aid ) {
		if ( $aid > 0 && 'attachment' === get_post_type( $aid ) ) {
			wp_delete_attachment( (int) $aid, true );
		}
	}
	$left_a = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ( post_title LIKE %s OR guid LIKE %s )", $like, $like ) ) // phpcs:ignore WordPress.DB
		+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", YSImportImageFetcher::META_URL, $like ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] 測具的附件（CSV、下載的圖片）都刪掉', 0 === $left_a, 'left=' . $left_a );
	// 分類、標籤、品牌、屬性選項。
	$taxes = array_filter( [ 'product_cat', 'product_tag', 'product_brand', $t_attr_tx ], static fn( string $t ): bool => '' !== $t && taxonomy_exists( $t ) );
	foreach ( $taxes as $tx ) {
		$terms = get_terms(
			[
				'taxonomy'   => $tx,
				'hide_empty' => false,
				'search'     => $t_T,
				'fields'     => 'ids',
			]
		);
		foreach ( is_array( $terms ) ? $terms : [] as $tid ) {
			$term = get_term( (int) $tid, $tx );
			if ( $term && ! is_wp_error( $term ) && false !== strpos( $term->name, $t_T ) ) {
				wp_delete_term( (int) $tid, $tx );
			}
		}
	}
	$left_t = 0;
	foreach ( $taxes as $tx ) {
		$left_t += count(
			(array) get_terms(
				[
					'taxonomy'   => $tx,
					'hide_empty' => false,
					'search'     => $t_T,
					'fields'     => 'ids',
				]
			)
		);
	}
	if ( $t_attr_id > 0 ) {
		wc_delete_attribute( $t_attr_id );
	}
	// 測具的屬性分類法是自己建的：若 WordPress 留下 <taxonomy>_children 也一起刪（非階層式時本來就不會有）。
	if ( '' !== $t_attr_tx ) {
		delete_option( $t_attr_tx . '_children' );
	}
	$t_ok( '[清理] 測具建的分類、標籤、品牌、屬性選項與全域屬性都刪掉', 0 === $left_t && ( 0 === $t_attr_id || ! wc_get_attribute( $t_attr_id ) ) && ( '' === $t_attr_tx || false === get_option( $t_attr_tx . '_children' ) ), 'terms=' . $left_t );
	// 使用者。
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $t_users as $uid ) {
		$u = get_userdata( $uid );
		if ( $u && 0 === strpos( $u->user_login, 'ysmcp03-140w-' ) ) {
			wp_delete_user( $uid );
		}
	}
	$t_ok( '[清理] 測試使用者刪掉', [] === array_filter( $t_users, static fn( int $uid ): bool => false !== get_userdata( $uid ) ) );
	// 代理、核准單、稽核。
	if ( $t_agent > 0 ) {
		$ag = YSAgentRepository::find( $t_agent );
		if ( is_array( $ag ) && $t_T . '-agent' === $ag['name'] ) {
			YSAgentRepository::revoke( $t_agent );
			YSAgentRepository::delete( $t_agent );
		}
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$left_g = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $t_agent ) ) // phpcs:ignore WordPress.DB
			+ (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $t_agent ) ); // phpcs:ignore WordPress.DB
		$t_ok( '[清理] 測試代理、核准單、稽核紀錄刪掉', null === YSAgentRepository::find( $t_agent ) && 0 === $left_g );
	}
	remove_filter( 'pre_http_request', $t_http, PHP_INT_MAX );
	echo "小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
	if ( $t_fail > 0 ) {
		exit( 1 );
	}
}
