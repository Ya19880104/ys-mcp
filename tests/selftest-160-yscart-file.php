<?php
/**
 * YS MCP 1.6.0 自我測試：YS CART 用檔案大量匯入商品（yscart-products-import-file、yscart-import-job-get、yscart-import-job-cancel）。
 *
 * 用法：
 *   本機：php tests/selftest-160-yscart-file.php（不載入 WordPress；商品放在 SQLite，要 pdo_sqlite、dom、mbstring、zip；--quick 不跑 5,000 件）
 *   測試站：wp eval-file <外掛目錄>/tests/selftest-160-yscart-file.php --user=<管理員>（跑 selftest-160-yscart-file-site.php；要 YS CART 3.0.5 以上，網址主機要 dev- 開頭）
 *
 * 涵蓋：
 * A 一格的內容：匯出時加的單引號、換一種寫法不算修改、試算表改過的貨號（日期、科學記號、前面的 0 不見、長數字）、數字、日期、是否、狀態、類型。
 * B 併成一件：匯出檔照商品 ID、自己的表格照父商品／貨號／名稱、找不到欄位、對應寫錯、行號、清空。
 * C 換成要送的值：金額位數、分類、圖片、長度、日期只收日期。
 * D 整個檔案的比對（跟 SQLite 裡的商品比）：匯出檔原封不動匯回＝全部略過（3.0.6 與 3.0.5.1 的欄位）、改一格只改那一格、庫存、規格、
 *   狀態、別的網站的檔案、垃圾桶、重複、新增、自己的表格、不一件一件查資料庫。
 * E 工具：dry_run、正式執行前的檢查、核准單、核准之後商品被改過、建立工作、權限、風險。
 * F 背景執行：寫入、一件失敗不影響其他件、結果分類、核准後被改過、鎖、取消、代理停用、中斷接回不會多建一件、圖片跨段不重複下載、資料庫壞掉。
 * I 新規格的特價期間、貨號跟別件重複、核准後或中斷後不會加兩次規格、簡短描述的 HTML、會變成 0 元、程式出錯的說法、沒開成本功能、預覽名額、特價期間有寫到幾點、特價填跟售價一樣的。
 *   簡短描述的網址編碼（%xx）、商品表單沒有的狀態（archived、active）、改規格 add 的特價期間與重量與成本。
 * J 沒有 Action Scheduler（只裝 YS CART 的網站）：排隊中的工作不會被當成沒有進展（在另一個程序跑，用 --wp-cron）。
 * X 同樣的內容放在 .xlsx（fixtures/yscart-export.xlsx，openpyxl 產生）：結果跟 CSV 一樣、選工作表與欄名列、空白但本來不是空的格子。
 * G 真的 run_row()：下載圖片就把時間用完時先不寫商品、送出前比對表單上的狀態（在另一個程序跑，用 --real-runner）。
 * H 5,000 件：比對與建立工作的時間和記憶體、切段。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

if ( defined( 'ABSPATH' ) ) {
	require __DIR__ . '/selftest-160-yscart-file-site.php';
	return;
}
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/fixtures/i18n-stubs.php';
if ( in_array( '--real-runner', $argv, true ) ) {
	define( 'YS_YSCART_REAL_RUNNER', true );
}
if ( in_array( '--wp-cron', $argv, true ) ) {
	define( 'YS_LOOP_WP_CRON', true );
}
require __DIR__ . '/fixtures/yscart-file-fakes.php';
$t_src = getenv( 'YS_SRC' ) ?: dirname( __DIR__ ) . '/src';
spl_autoload_register(
	static function ( string $class ) use ( $t_src ): void {
		if ( 0 === strncmp( 'YangSheep\\MCP\\', $class, 14 ) ) {
			$file = $t_src . '/' . str_replace( '\\', '/', substr( $class, 14 ) ) . '.php';
			is_file( $file ) && require_once $file;
		}
	}
);

use YangSheep\Ecommerce\Api\Admin\YSAdminRestAuth;
use YangSheep\Ecommerce\Models\YSProduct;
use YangSheep\Ecommerce\Permission\YSMenuRouter;
use YangSheep\Ecommerce\Services\Cost\YSCostService;
use YangSheep\Ecommerce\Utils\YSPriceHelper;
use YangSheep\MCP\Import\YSImportCell;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Import\YSImportFileLoop;
use YangSheep\MCP\Import\YSImportFileSource;
use YangSheep\MCP\Import\YSImportJobReport;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Import\YSImportLock;
use YangSheep\MCP\Tools\Core\YSMediaUploader;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportCsv;
use YangSheep\MCP\Tools\YSCart\YSCartDescriptionReadback;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartImportCell;
use YangSheep\MCP\Tools\YSCart\YSCartImportColumns;
use YangSheep\MCP\Tools\YSCart\YSCartImportFilePlan;
use YangSheep\MCP\Tools\YSCart\YSCartImportProblem;
use YangSheep\MCP\Tools\YSCart\YSCartImportFileRunner;
use YangSheep\MCP\Tools\YSCart\YSCartImportFileTools;
use YangSheep\MCP\Tools\YSCart\YSCartImportPlanner;
use YangSheep\MCP\Tools\YSCart\YSCartImportRunner;
use YangSheep\MCP\Tools\YSCart\YSCartImportSheet;
use YangSheep\MCP\Tools\YSCart\YSCartImportTools;
use YangSheep\MCP\Tools\YSCart\YSCartImportValue;
use YangSheep\MCP\Tools\YSCart\YSCartPack;
use YangSheep\MCP\Tools\YSCart\YSCartProductForm;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;
use YangSheep\MCP\Tools\YSCart\YSCartShortDescription;
use YangSheep\MCP\Tools\YSCart\YSCartWriteTools;

$t_pass = 0;
$t_fail = 0;
$t_ok   = static function ( string $label, $got, $want = true ) use ( &$t_pass, &$t_fail ): void {
	if ( $got === $want ) {
		++$t_pass;
		return;
	}
	++$t_fail;
	$text = static fn( $v ): string => mb_substr( (string) json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ), 0, 900 );
	echo "FAIL  {$label}\n      得到 {$text( $got )}\n      要的 {$text( $want )}\n";
};
/** 文字裡要有（全部）。 */
$t_has = static function ( string $label, $text, string ...$needles ) use ( $t_ok ): void {
	$text = $text instanceof WP_Error ? $text->get_error_code() . '：' . $text->get_error_message() : ( is_string( $text ) ? $text : (string) json_encode( $text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	$lost = array_values( array_filter( $needles, static fn( string $n ): bool => false === mb_strpos( $text, $n ) ) );
	$t_ok( $label . ( [] === $lost ? '' : '：「' . mb_substr( $text, 0, 700 ) . '」裡沒有' ), $lost, [] );
};
$t_dir = sys_get_temp_dir() . '/ysmcp-160y-' . getmypid();
@mkdir( $t_dir );
register_shutdown_function(
	static function () use ( $t_dir ): void {
		array_map( 'unlink', (array) glob( $t_dir . '/*' ) );
		@rmdir( $t_dir );
	}
);

/* ───────────── 準備 ───────────── */

/** 全部歸零，放進固定的商品。 */
$t_reset = static function ( bool $seed = true ): YSCartFileWpdb {
	$db                              = new YSCartFileWpdb();
	$GLOBALS['wpdb']                 = $db;
	YSLoopWorld::$user               = 7;
	YSLoopWorld::$can                = true;
	YSLoopWorld::$filters            = [ 'ys_mcp_import_time_budget' => 100000 ];
	YSLoopWorld::$agents             = null;
	YSLoopWorld::$queue              = [];
	YSLoopWorld::$approval           = 0;
	YSLoopWorld::$files              = [];
	YSCartFileMedia::$images         = [];
	YSProduct::$update               = null;
	YSCostService::$on               = true;
	YSAdminRestAuth::$locked         = [];
	YSMenuRouter::$ok                = true;
	YSPriceHelper::$decimals         = 0;
	YSMediaUploader::$log            = [];
	YSMediaUploader::$ms             = 0;
	if ( ! defined( 'YS_YSCART_REAL_RUNNER' ) ) {
		YSCartImportRunner::$plans  = [];
		YSCartImportRunner::$during = null;
		YSCartImportRunner::$ms     = 0;
	}
	$held = new ReflectionProperty( YSImportLock::class, 'held' );
	if ( PHP_VERSION_ID < 80100 ) {
		$held->setAccessible( true );
	}
	$held->setValue( null, [] );
	YSImportLock::reset_nesting();
	YSCartImportFilePlan::forget();
	YSLoopTrace::$log = [];
	if ( ! $seed ) {
		return $db;
	}
	foreach ( [ [ 1, 0, '服飾' ], [ 2, 1, '上衣' ], [ 3, 0, '特價' ], [ 4, 3, '上衣' ] ] as [ $id, $up, $name ] ) {
		$db->put( 'categories', [ 'id' => $id, 'parent_id' => $up, 'name' => $name ] );
	}
	$db->put( 'products', [ 'id' => 11, 'title' => '帆布袋', 'slug' => 'canvas-bag', 'sku' => 'BAG-1', 'status' => 'publish', 'price' => '390.00', 'sale_price' => '350.00', 'sale_price_from' => '2026-10-01 00:00:00', 'sale_price_to' => '2026-12-31 23:59:59', 'stock_qty' => 20, 'weight' => '0.30', 'short_description' => '=好用', 'description' => '<p>厚帆布</p>' ] );
	$db->put( 'products', [ 'id' => 12, 'title' => '上衣', 'slug' => 'tee', 'sku' => 'TEE', 'type' => 'variable', 'status' => 'publish', 'price' => '500.00' ] );
	$db->put( 'products', [ 'id' => 13, 'title' => '-1 折扣卡', 'slug' => '10-12', 'sku' => '00123', 'status' => 'draft', 'price' => '100.00', 'stock_qty' => -1 ] );
	$db->put( 'products', [ 'id' => 14, 'title' => '丟掉的', 'slug' => 'gone', 'sku' => 'GONE', 'status' => 'trash', 'price' => '1.00' ] );
	$db->put( 'products', [ 'id' => 15, 'title' => '月訂咖啡', 'slug' => 'coffee', 'sku' => 'SUB', 'type' => 'subscription', 'status' => 'publish', 'price' => '600.00' ] );
	$db->put( 'products', [ 'id' => 16, 'title' => '禮盒', 'slug' => 'box', 'sku' => 'KIT', 'type' => 'kit', 'status' => 'publish', 'price' => '900.00', 'stock_qty' => 5 ] );
	$db->put( 'products', [ 'id' => 17, 'title' => '長貨號', 'slug' => 'long', 'sku' => '4712345678901', 'status' => 'publish', 'price' => '50.00', 'stock_qty' => 0, 'short_description' => "第一行\n第二行" ] );
	foreach ( [ [ 121, '紅', 'M', 'TEE-R-M', '500.00', 5, 1 ], [ 122, '紅', 'L', 'TEE-R-L', '520.00', 0, 1 ], [ 123, '藍', 'M', '', '500.00', -1, 1 ], [ 124, '藍', 'L', 'TEE-B-L', '500.00', 9, 0 ] ] as $i => [ $id, $c, $s, $sku, $price, $qty, $on ] ) {
		$db->put( 'product_variants', [ 'id' => $id, 'product_id' => 12, 'attributes' => json_encode( [ '顏色' => $c, '尺寸' => $s ], JSON_UNESCAPED_UNICODE ), 'label' => "{$c} / {$s}", 'sku' => $sku, 'price' => $price, 'stock_qty' => $qty, 'is_active' => $on, 'sort_order' => $i ] );
	}
	$db->put( 'product_variants', [ 'id' => 151, 'product_id' => 15, 'label' => '每月一包', 'sku' => 'SUB-1', 'price' => '600.00', 'stock_qty' => 30 ] );
	foreach ( [ [ '顏色', [ '紅', '藍' ] ], [ '尺寸', [ 'M', 'L' ] ] ] as [ $name, $values ] ) {
		$db->put( 'product_attributes', [ 'product_id' => 12, 'attribute_name' => $name, 'attribute_values' => json_encode( $values, JSON_UNESCAPED_UNICODE ) ] );
	}
	$db->put( 'product_categories', [ 'product_id' => 11, 'category_id' => 2 ] );
	return $db;
};
/** 後台匯出（跟 YSExportHandler::export_products() 同樣的欄與規則）；$old＝3.0.5.1（沒有「匯出時的庫存」兩欄）。回資料列（欄名 => 內容）。 */
$t_export = static function ( bool $old = false ): array {
	$db   = $GLOBALS['wpdb'];
	$safe = static fn( $v ): string => 1 === preg_match( '/^[\t\r\n]|^\s*[=+\-@]/', (string) $v ) ? "'" . $v : (string) $v;
	$out  = [];
	foreach ( $db->db->query( 'SELECT * FROM wp_ys_ec_products ORDER BY id' )->fetchAll( PDO::FETCH_ASSOC ) as $p ) {
		$list = in_array( $p['type'], [ 'variable', 'subscription' ], true ) ? $db->db->query( "SELECT * FROM wp_ys_ec_product_variants WHERE product_id = {$p['id']} ORDER BY sort_order" )->fetchAll( PDO::FETCH_ASSOC ) : [];
		foreach ( [] === $list ? [ null ] : $list as $v ) {
			$row = [
				'ID' => $p['id'], '商品名稱' => $p['title'], '代碼' => $p['slug'], 'SKU' => $p['sku'], '類型' => $p['type'], '狀態' => $p['status'], '售價' => $p['price'], '特價' => $p['sale_price'],
				'庫存數量' => $p['stock_qty'], '重量' => $p['weight'], '長度' => $p['length'], '寬度' => $p['width'], '高度' => $p['height'], '簡短描述' => $p['short_description'], '建立時間' => $p['created_at'], '更新時間' => $p['updated_at'],
				'規格ID' => $v['id'] ?? '', '規格標籤' => $v['label'] ?? '', '規格SKU' => $v['sku'] ?? '', '規格售價' => $v['price'] ?? '', '規格特價' => $v['sale_price'] ?? '', '規格特價開始' => $v['sale_price_from'] ?? '',
				'規格特價結束' => $v['sale_price_to'] ?? '', '規格庫存' => $v['stock_qty'] ?? '', '規格啟用' => $v['is_active'] ?? '',
			] + ( $old ? [] : [ '匯出時的庫存' => $p['stock_qty'], '匯出時的規格庫存' => $v['stock_qty'] ?? '' ] );
			$out[] = array_map( $safe, $row );
		}
	}
	return $out;
};
/** 資料列 → 媒體庫裡的 CSV，回工具輸入。 */
$t_n    = 0;
$t_file = static function ( array $rows, array $more = [] ) use ( $t_dir, &$t_n ): array {
	$id = 100 + ( ++$t_n );
	$h  = fopen( "{$t_dir}/{$id}.csv", 'w' );
	fwrite( $h, "\xEF\xBB\xBF" );
	fputcsv( $h, array_keys( $rows[0] ), ',', '"', '' );
	foreach ( $rows as $row ) {
		fputcsv( $h, array_values( $row ), ',', '"', '' );
	}
	fclose( $h );
	YSLoopWorld::$files[ $id ] = "{$t_dir}/{$id}.csv";
	return [ 'attachment_id' => $id ] + $more;
};
/** 比對整個檔案：行號 => 一件。 */
$t_plan = static function ( array $rows, array $more = [] ) use ( $t_file ) {
	$plan = YSCartImportFilePlan::make( $t_file( $rows, $more ) );
	return $plan instanceof WP_Error ? $plan : [ 'by' => array_column( $plan['items'], null, 'line' ) ] + $plan;
};
/** 匯出檔裡改幾格：[ 商品 ID 或 規格 ID => [ 欄名 => 內容 ] ]（規格 ID 前面加 v）。 */
$t_edit = static function ( array $rows, array $edits ): array {
	foreach ( $rows as $i => $row ) {
		foreach ( [ $row['ID'] ?? '', 'v' . ( $row['規格ID'] ?? '' ) ] as $key ) {
			$rows[ $i ] = array_replace( $rows[ $i ], $edits[ $key ] ?? [] );
		}
	}
	return $rows;
};
/** 一件的動作與原因（看起來比較短）。 */
$t_why = static fn( ?array $item ): string => null === $item ? '沒有這一件' : $item['action'] . '｜' . implode( '；', array_merge( $item['errors'], [ $item['why'] ], $item['notes'] ) );
/** 送出：開核准單（帶指紋）→ 核准 → 建立工作。$between＝核准之後、執行之前做的事。 */
$t_send = static function ( array $input, ?callable $between = null ) {
	$dry = YSCartImportFileTools::import_file( [ 'dry_run' => true ] + $input );
	if ( $dry instanceof WP_Error ) {
		return $dry;
	}
	$run     = $input + [ 'expected_rows' => $dry['total_rows'], 'file_hash' => $dry['file_hash'] ];
	$preview = YSCartImportFileTools::approval_preview( $run );
	if ( $preview instanceof WP_Error ) {
		return $preview;
	}
	$GLOBALS['wpdb']->approvals[5] = (string) json_encode( YSApprovalPreview::normalize( $preview ) + [ YSApprovalPreview::STATE_KEY => $preview[ YSApprovalPreview::STATE_KEY ] ] ); // 跟真的開單一樣整理過（指紋要留得住）。
	$between && $between();
	YSCartImportFilePlan::forget();
	YSLoopWorld::$approval = 5;
	$out                   = YSCartImportFileTools::import_file( $run );
	YSLoopWorld::$approval = 0;
	return $out;
};
/** 跑到完，回 [ 計數, 行號 => 結果, 工作, 跑了幾段 ]。 */
$t_run = static function ( string $job, int $max = 50 ): array {
	$n = 0;
	while ( ++$n <= $max && YSCartImportFileRunner::run( $job ) ) {
		continue;
	}
	$got = YSImportJobReport::get( [ 'job_id' => $job, 'only' => 'all', 'limit' => 100 ] );
	return [ $got['progress'], array_column( $got['rows'], null, 'row' ), $got, $n ];
};
$t_job = static fn( $sent ): string => is_array( $sent ) ? $sent['job_id'] : ( $sent instanceof WP_Error ? '（' . $sent->get_error_message() . '）' : '' );
/** 全部商品與規格的內容（比有沒有被改）。 */
$t_all = static fn(): string => (string) json_encode( [ $GLOBALS['wpdb']->db->query( 'SELECT * FROM wp_ys_ec_products ORDER BY id' )->fetchAll( PDO::FETCH_ASSOC ), $GLOBALS['wpdb']->db->query( 'SELECT * FROM wp_ys_ec_product_variants ORDER BY id' )->fetchAll( PDO::FETCH_ASSOC ) ], JSON_UNESCAPED_UNICODE );

if ( in_array( '--dump', $argv, true ) ) {
	// 匯出檔印出來，給 fixtures/yscart-export-xlsx.py 轉成 .xlsx。
	$t_reset();
	readfile( YSLoopWorld::$files[ $t_file( $t_export() )['attachment_id'] ] );
	exit;
}

/* ───────────── A 一格的內容 ───────────── */

if ( ! defined( 'YS_YSCART_REAL_RUNNER' ) && ! defined( 'YS_LOOP_WP_CRON' ) ) :

$c = YSCartImportCell::class;
$n = YSImportCell::class; // 數字、日期、是否：跟 WooCommerce 共用的那一份。
$t_ok( 'A1 匯出時加的單引號拿掉', array_map( [ $c, 'text' ], [ "'-1", "'=SUM(A1)", "' +886", "'\t開頭", " 'quoted'", "a\r\nb\rc", "'" ] ), [ '-1', '=SUM(A1)', ' +886', "\t開頭", "'quoted'", "a\nb\nc", "'" ] );
$t_ok( 'A2 換一種寫法不算修改', [ $c::same( 'number', '1,200', '1200.00' ), $c::same( 'number', 'NT$ 390 元', '390.00' ), $c::same( 'int', '5.00', '5' ), $c::same( 'date', '2026/12/31', '2026-12-31 23:59:59' ), $c::same( 'date', '2026-12-31 11:59 PM', '2026-12-31 23:59:59' ), $c::same( 'flag', '是', '1' ), $c::same( 'flag', '0', '' ), $c::same( 'list', '3, 1', '1,3' ), $c::same( 'slug', '帆布袋', rawurlencode( '帆布袋' ) ) ], array_fill( 0, 9, true ) );
$t_ok( 'A3 真的不同就是修改', [ $c::same( 'number', '391', '390.00' ), $c::same( 'date', '2026-12-30', '2026-12-31 23:59:59' ), $c::same( 'date', '2026-12-31 12:00', '2026-12-31 23:59:59' ), $c::same( 'date', '2026-12-31', '' ), $c::same( 'code', 'bag-1', 'BAG-1' ), $c::same( 'flag', '否', '1' ), $c::same( 'text', '', '內容' ) ], array_fill( 0, 7, false ) );
$t_ok( 'A4 試算表把貨號改掉的寫法', [ $c::sheet_form_of( '10月12日', '10-12' ), $c::sheet_form_of( '12-Oct', '10-12' ), $c::sheet_form_of( '2026/10/12', '10/12' ), $c::sheet_form_of( '4.71235E+12', '4712345678901' ), $c::sheet_form_of( '123', '00123' ), $c::sheet_form_of( '4712345678901230000', '4712345678901234567' ), $c::sheet_form_of( 'Mar-26', 'MAR26' ), $c::sheet_form_of( '2026-10-12', '10-12' ) ], array_fill( 0, 8, true ) );
$t_ok( 'A5 不是那個貨號改來的', [ $c::sheet_form_of( '10月13日', '10-12' ), $c::sheet_form_of( '4.71235E+12', '4719999999999' ), $c::sheet_form_of( '124', '00123' ), $c::sheet_form_of( 'BAG-2', 'BAG-1' ), $c::sheet_form_of( '123', '123' ) ], array_fill( 0, 5, false ) );
$t_ok( 'A6 看起來被試算表改成日期', array_map( [ $c, 'sheet_date' ], [ '10月12日', 'Oct-12', '2026-10-12', '2026-10-12 08:30', '4.7E+12', 'BAG-1', '10-12', '2026-10' ] ), [ true, true, true, true, false, false, false, false ] );
$t_ok( 'A6b 看起來被試算表存壞的長數字', array_map( [ $c, 'sheet_number' ], [ '4.7E+12', '4E+15', '4712345678901230000', '4712345678901', '10月12日', 'E12' ] ), [ true, true, true, false, false, false ] );
$t_ok( 'A7 數字', array_map( [ $n, 'number' ], [ '1,200.50', 'NT$1,200', '$30', '300元', '-1', '12,00', 'abc', '', '1e3', '.5' ] ), [ '1200.50', '1200', '30', '300', '-1', null, null, null, null, null ] );
$t_ok( 'A8 整數', array_map( [ $n, 'int' ], [ '5', '5.00', '-1', '1,000', '1.5', '9999999999', '' ] ), [ 5, 5, -1, 1000, null, null, null ] );
$t_ok( 'A9 日期', array_map( [ $n, 'date' ], [ '2026-2-3', '2026/02/03 08:00', '2026年2月3日', '2026-02-30', '12/31/2026', '2026-02-03 亂寫', '' ] ), [ '2026-02-03', '2026-02-03', '2026-02-03', null, null, null, null ] );
$t_ok( 'A10 時間', array_map( [ $n, 'time' ], [ '2026-02-03', '2026-02-03 23:59:59', '2026/2/3 下午 11:59', '2026/2/3 12:05 AM', '2026/2/3 25:00' ] ), [ '', '23:59', '23:59', '00:05', null ] );
$t_ok( 'A11 狀態與類型', [ $c::status( '已發佈' ), $c::status( 'draft' ), $c::status( '上架' ), $c::status( '亂寫' ), $c::type( '多規格' ), $c::type( 'physical' ), $c::label( 'publish' ), $n::flag( '啟用' ), $n::flag( '也許' ) ], [ 'publish', 'draft', 'publish', null, 'variable', 'simple', '已發佈', true, null ] );

/* ───────────── B 併成一件 ───────────── */

/** 表頭與列 → 併好的商品（行號 => 一件）。 */
$t_items = static function ( array $rows, array $input ) {
	$records = [];
	foreach ( $rows as $i => $row ) {
		$records[] = [ 'line' => $i + 2, 'cells' => array_map( 'strval', array_values( $row ) ) ];
	}
	$got = YSCartImportSheet::items( array_map( 'strval', array_keys( $rows[0] ) ), $records, $input );
	return $got instanceof WP_Error ? $got : [ 'by' => array_column( $got['items'], null, 'line' ), 'left' => count( $records ) ] + $got;
};
$b = $t_items( [ [ 'ID' => '12', '商品名稱' => '上衣', 'SKU' => 'TEE', '規格ID' => '121', '規格售價' => '500' ], [ 'ID' => '12', '商品名稱' => '上衣', 'SKU' => 'TEE', '規格ID' => '122', '規格售價' => '520' ], [ 'ID' => '', '商品名稱' => '新的', 'SKU' => 'N1', '規格ID' => '', '規格售價' => '' ], [ 'ID' => '12', '商品名稱' => '上衣二', 'SKU' => 'TEE', '規格ID' => '123', '規格售價' => '' ] ], [] );
$t_ok( 'B1 匯出檔：同一個商品 ID 併成一件，規格一列一個', [ count( $b['items'] ), $b['by'][2]['id'], $b['by'][2]['lines'], array_column( $b['by'][2]['variants'], 'id' ), array_column( $b['by'][2]['variants'], 'line' ), $b['by'][4]['id'], $b['by'][4]['sku'], $b['by'][4]['variants'] ], [ 2, 12, [ 3, 5 ], [ 121, 122, 123 ], [ 2, 3, 5 ], 0, 'N1', [] ] );
$t_ok( 'B2 同一欄在別行填得不一樣另外記下', [ $b['by'][2]['cells']['title'], $b['by'][2]['more']['title'] ], [ '上衣', [ [ 5, '上衣二' ] ] ] );
$t_ok( 'B3 資料列用完就放掉、空白的格子不算', [ $b['left'], isset( $b['by'][2]['variants'][2]['cells']['price'] ), $b['match_by'] ], [ 0, false, 'id' ] );
$t_has( 'B4 不像匯出檔', $t_items( [ [ '名稱' => 'a', '價錢' => '1' ] ], [] ), 'ys_mcp_import_columns', 'format: custom', '名稱、價錢' );
$t_has( 'B5 用 ID 對、檔案卻沒有 ID', $t_items( [ [ '商品名稱' => 'a', 'SKU' => '1' ] ], [] ), 'match_by 是 id', '沒有商品 ID' );
$t_ok( 'B6 商品 ID 看不懂', $t_items( [ [ 'ID' => 'abc', '商品名稱' => 'a' ] ], [] )['by'][2]['errors'], [ '商品 ID「abc」看不懂，要是數字。要新增商品請把 ID 留空白。' ] );
$b = $t_items( [ [ 'ID' => '12', '商品名稱' => 'a', 'SKU' => 'X', '規格ID' => '999' ] ], [ 'match_by' => 'sku' ] );
$t_ok( 'B7 用貨號對時，別的網站的規格 ID 不算數', [ $b['by'][2]['by'], $b['by'][2]['sku'], $b['by'][2]['variants'][0]['id'] ], [ 'sku', 'X', 0 ] );
$m = [ '品名' => 'title', '貨號' => 'sku', '父' => 'parent', '色' => 'attribute.顏色', '價' => 'price', '量' => 'stock_qty', '備註' => 'skip' ];
$x = static fn( ...$v ): array => array_combine( [ '品名', '貨號', '父', '色', '價', '量', '備註' ], $v );
$b = $t_items( [ $x( '', 'T-R', 'T', '紅', '100', '3', 'x' ), $x( '上衣', 'T', '', '', '90', '', '' ), $x( '', 'T-B', 't', '藍', '', '4', '' ) ], [ 'format' => 'custom', 'mapping' => $m ] );
$t_ok( 'B8 自己的表格：有父商品的列併進父商品（寫在前面也可以、不分大小寫）', [ count( $b['items'] ), $b['by'][3]['sku'], $b['by'][3]['cells']['price'], array_column( $b['by'][3]['variants'], 'attrs' ), $b['by'][3]['variants'][0]['cells'], $b['by'][3]['child'] ], [ 1, 'T', '90', [ [ '顏色' => '紅' ], [ '顏色' => '藍' ] ], [ 'price' => '100', 'stock_qty' => '3', 'sku' => 'T-R' ], null ] );
$b = $t_items( [ $x( '上衣', 'T-R', 'T', '紅', '100', '3', '' ), $x( '上衣', 'T-B', 'T', '藍', '100', '3', '' ), $x( '別件', 'Q-B', 'Q', '藍', '1', '', '' ), $x( '別件二', 'Q-C', 'Q', '紅', '1', '', '' ) ], [ 'format' => 'custom', 'mapping' => $m ] );
$t_ok( 'B9 只有規格列、沒有父商品自己的列', [ $b['by'][2]['sku'], $b['by'][2]['child'], $b['by'][4]['child']['mixed'] ], [ 'T', [ 'cells' => [ 'title' => '上衣' ], 'mixed' => [] ], [ 'title' => true ] ] );
$m2 = array_diff_key( $m, [ '父' => 1 ] );
$y  = static fn( ...$v ): array => array_combine( [ '品名', '貨號', '色', '價', '量', '備註' ], $v );
$b  = $t_items( [ $y( '上衣', 'T', '紅', '100', '3', '' ), $y( '上衣', 'T', '藍', '110', '4', '' ), $y( '帽子', '', '黑', '1', '', '' ), $y( '帽子', '', '白', '2', '', '' ), $y( '杯子', 'CUP', '', '5', '6', '' ) ], [ 'format' => 'custom', 'mapping' => $m2 ] );
$t_ok( 'B10 沒有父商品欄：貨號一樣（沒有貨號就名稱）併成一件，售價是規格的', [ count( $b['items'] ), count( $b['by'][2]['variants'] ), isset( $b['by'][2]['cells']['price'] ), $b['by'][2]['variants'][1]['cells'], count( $b['by'][4]['variants'] ), $b['by'][6]['variants'], $b['by'][6]['cells']['price'] ], [ 3, 2, false, [ 'price' => '110', 'stock_qty' => '4' ], 2, [], '5' ] );
$b = $t_items( [ $y( '上衣', 'T-R', '紅', '100', '3', '' ), $y( '上衣', 'T-B', '藍', '110', '4', '' ) ], [ 'format' => 'custom', 'mapping' => $m2 ] );
$t_has( 'B11 同名、每列貨號都不同：請加父商品欄', $b['by'][2]['errors'][0] ?? '', '請加一欄「父商品」', 'parent' );
$t_has( 'B12 mapping 寫錯：檔案沒有的欄名', $t_items( [ $y( '', '', '', '', '', '' ) ], [ 'format' => 'custom', 'mapping' => [ '不存在' => 'title' ] ] ), '找不到：不存在', '品名、貨號' );
$t_has( 'B13 mapping 寫錯：不認得的欄位', $t_items( [ $y( '', '', '', '', '', '' ) ], [ 'format' => 'custom', 'mapping' => [ '品名' => 'titel' ] ] ), '「品名」對到的「titel」不是可以匯入的欄位', 'attribute.屬性名稱' );
$t_has( 'B14 mapping 兩欄對到同一個', $t_items( [ $y( '', '', '', '', '', '' ) ], [ 'format' => 'custom', 'mapping' => [ '品名' => 'title', '備註' => 'title' ] ] ), '有兩欄都對到「title」' );
$t_has( 'B15 custom 沒給 mapping', $t_items( [ $y( '', '', '', '', '', '' ) ], [ 'format' => 'custom' ] ), 'ys_mcp_import_mapping', '要給 mapping' );
$b = $t_items( [ [ 'ID' => '11', '商品名稱' => '', '特價' => '', '規格ID' => '' ], [ 'ID' => '12', '商品名稱' => 'a', '特價' => '', '規格ID' => '' ], [ 'ID' => '12', '商品名稱' => '', '特價' => '5', '規格ID' => '' ] ], [ 'empty_cells' => 'clear' ] );
$t_ok( 'B16 clear：每一行都空白才算清掉', [ $b['by'][2]['cells'], $b['by'][3]['cells'] ], [ [ 'title' => '', 'sale_price' => '' ], [ 'title' => 'a', 'sale_price' => '5' ] ] );
$many = [];
for ( $i = 0; $i < 5001; $i++ ) {
	$many[] = [ 'ID' => (string) ( $i + 1 ), '商品名稱' => 'a' ];
}
$t_has( 'B17 超過 5,000 件', $t_items( $many, [] ), 'ys_mcp_import_too_many_rows', '5001 件', '最多 5000 件' );
unset( $many );

/* ───────────── C 換成要送的值 ───────────── */

$v    = new YSCartImportValue( [ 'decimals' => 0, 'separator' => '|', 'categories' => [ 1 => [ 'name' => '服飾', 'parent' => 0 ], 2 => [ 'name' => '上衣', 'parent' => 1 ], 3 => [ 'name' => '特價', 'parent' => 0 ], 4 => [ 'name' => '上衣', 'parent' => 3 ] ], 'images' => [ '55' => [ 'id' => 55, 'url' => 'https://shop.test/a.jpg' ], 'https://x.test/a.jpg' => [ 'id' => 56, 'url' => 'https://shop.test/b.jpg' ] ] ] );
$make = static function ( string $field, string $cell ) use ( $v ) {
	$s = YSCartImportColumns::PRODUCT[ $field ];
	try {
		return $v->make( $field, $s[0], $cell, $s[1], $s[3] ?? 0 );
	} catch ( YSCartImportProblem $e ) {
		return '！' . $e->text;
	}
};
$t_ok( 'C1 金額', [ $make( 'price', '1,200.00' ), $make( 'sale_price', '0' ), $make( 'sale_price', '' ), $make( 'weight', '0.30' ), $make( 'is_featured', '是' ), $make( 'sort_order', '-3' ) ], [ '1200', null, null, '0.3', true, -3 ] );
$t_has( 'C2 金額看不懂、位數不對、負的', implode( ' ', [ $make( 'price', '一百' ), $make( 'price', '12.5' ), $make( 'price', '-5' ) ] ), '！「售價」是「一百」：請填數字', '「售價」是「12.5」：', '「售價」是「-5」：' );
$t_ok( 'C3 分類：ID、名稱、上層 > 下層', [ $make( 'category_ids', '1|服飾 > 上衣' ), $make( 'category_ids', '特價>上衣' ), $make( 'category_ids', '' ) ], [ [ 1, 2 ], [ 4 ], [] ] );
$t_has( 'C4 分類找不到、同名好幾個', $make( 'category_ids', '鞋子' ) . $make( 'category_ids', '上衣' ), '網站上沒有「鞋子」這個分類', '有 2 個「上衣」分類（ID 2、4）' );
$t_ok( 'C5 圖片：媒體庫 ID、下載過的網址、新的網址', [ $make( 'image', '55' ), $make( 'image', 'https://x.test/a.jpg' ), $make( 'gallery', '55|https://y.test/n.jpg' ) ], [ 55, 56, [ 55, 'https://y.test/n.jpg' ] ] );
$t_has( 'C6 圖片不能用', $make( 'image', '99' ) . $make( 'image', 'C:\\a.jpg' ) . $make( 'gallery', implode( '|', array_fill( 0, 21, '55' ) ) ), '媒體庫沒有 #99', 'https:// 開頭的完整網址', '圖庫最多 20 張' );
$t_has( 'C7 日期只收日期', $make( 'sale_price_from', '2026-10-01 08:00' ) . $make( 'sale_price_to', '12/31/2026' ), '不能指定幾點', '例如 2026-12-31' );
$t_ok( 'C8 日期帶 00:00 或 23:59 可以', [ $make( 'sale_price_from', '2026-10-01 00:00:00' ), $make( 'sale_price_to', '2026/12/31 23:59' ), $make( 'sale_price_from', '2026-10-01 23:59' ) ], [ '2026-10-01', '2026-12-31', '！「特價開始」是「2026-10-01 23:59」：特價期間只能填日期（開始日從 00:00 起、結束日到 23:59 止），不能指定幾點。' ] );
$t_has( 'C9 太長', $make( 'title', str_repeat( '字', 256 ) ), '最多 255 個字，現在是 256 個字' );
$t_ok( 'C10 圖片跟網站上同一張', [ $v->same( 'image', 'https://x.test/a.jpg', 'http://shop.test/b.jpg' ), $v->same( 'images', '55|https://x.test/a.jpg', "https://shop.test/a.jpg\nhttps://shop.test/b.jpg" ), $v->same( 'images', '55', "https://shop.test/a.jpg\nhttps://shop.test/b.jpg" ), $v->same( 'categories', '上衣', '2' ), $v->same( 'categories', '2|1', '1,2' ) ], [ true, true, false, false, true ] );

/* ───────────── D 整個檔案的比對 ───────────── */

$t_reset();
$now = $t_all();
$p   = $t_plan( $t_export() );
$t_ok( 'D1 匯出檔原封不動匯回：全部略過', $p instanceof WP_Error ? $p->get_error_message() : [ $p['total'], $p['csv_rows'], $p['counts'], $p['warnings'], array_values( array_unique( array_column( $p['items'], 'why' ) ) ) ], [ 7, 10, [ 'create' => 0, 'update' => 0, 'skip' => 7, 'error' => 0, 'price' => 0, 'publish' => 0, 'stock' => 0 ], [], [ '沒有要改的。', '這件商品在垃圾桶裡，沒有匯入。要用的話請先到後台還原。' ] ] );
$p = $t_plan( $t_export( true ) );
$t_ok( 'D2 3.0.5.1 的匯出檔（沒有匯出時的庫存）原封不動也全部略過，不用提醒', [ $p['counts']['skip'], $p['warnings'] ], [ 7, [] ] );
$sheet = array_map(
	static function ( array $row ): array {
		// 試算表開過再存：貨號、代碼、價格、日期都換了寫法。
		$change = static fn( string $v ): string => '00123' === $v ? '123' : ( '4712345678901' === $v ? '4.71235E+12' : ( '10-12' === $v ? '10月12日' : ( 1 === preg_match( '/^(\d{4})-(\d\d)-(\d\d) (\d\d:\d\d):\d\d$/', $v, $m ) ? "{$m[1]}/" . (int) $m[2] . '/' . (int) $m[3] . " {$m[4]}" : (string) preg_replace( '/\.00$/', '', $v ) ) ) );
		return array_map( $change, $row );
	},
	$t_export()
);
$p = $t_plan( $sheet );
$t_ok( 'D3 用試算表開過再存：貨號、代碼保留原值，不會寫進去', [ $p['counts']['update'], $p['counts']['error'], $p['counts']['skip'] ], [ 0, 0, 7 ] );
$t_has( 'D3b 說明保留了原本的貨號與代碼', implode( ' ', $p['by'][7]['notes'] ), '「貨號」檔案裡是「123」，是試算表把「00123」改掉的寫法', '「網址代稱」檔案裡是「10月12日」', '保留網站上原本的' );

$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '售價' => '380' ] ] ) );
$t_ok( 'D4 改一格價格：只改那一格', [ $p['counts']['update'], $p['counts']['skip'], $p['counts']['price'], $p['by'][2]['row'], $p['by'][2]['was'], $p['by'][2]['changes'] ], [ 1, 6, 1, [ 'product_id' => 11, 'price' => '380' ], [ 'price' => '390.00' ], [ '售價：390 → 380' ] ] );
$t_ok( 'D4b hash 是商品現在的', $p['by'][2]['hash'], YSCartEnv::product_hash( (object) $GLOBALS['wpdb']->product( 11 ) ) );
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '商品名稱' => '帆布袋（大）', '特價' => '0', '重量' => '0.5', '高度' => '30', '簡短描述' => '新的說明', '特價結束' => '' ] ] ) );
$t_ok( 'D5 改好幾格', $p['by'][2]['row'], [ 'product_id' => 11, 'title' => '帆布袋（大）', 'sale_price' => null, 'weight' => '0.5', 'fields' => [ 'height' => '30' ], 'short_description' => '新的說明' ] );
$t_has( 'D5b 改前 → 改後', implode( "\n", $p['by'][2]['changes'] ), '名稱：帆布袋 → 帆布袋（大）', '特價：350 → （空白）', '重量：0.3 → 0.5', '高度：（空白） → 30' );
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '特價' => '400', 'SKU' => 'BAG-9' ] ] ) );
$t_has( 'D6 特價比售價高', $t_why( $p['by'][2] ), 'error', '特價 400 比售價 390 高' );
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '簡短描述' => '', '特價' => '' ] ] ) );
$t_ok( 'D7 空白的格子不改', $p['counts']['update'], 0 );
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '簡短描述' => '', '特價' => '', '商品名稱' => '', '售價' => '' ] ] ), [ 'empty_cells' => 'clear' ] );
$t_ok( 'D8 empty_cells=clear：能清的清掉，名稱、售價不動', [ $p['by'][2]['row'], $p['counts']['update'], $p['counts']['error'] ], [ [ 'product_id' => 11, 'sale_price' => null, 'short_description' => '' ], 1, 0 ] );

// 貨號被改成看不出原值的樣子。
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ 'SKU' => '10月13日' ], '17' => [ 'SKU' => '4.79E+12' ] ] ) );
$t_has( 'D9 貨號變成日期、科學記號：不寫進去並說明', $t_why( $p['by'][2] ) . $t_why( $p['by'][11] ), 'error', '「貨號」是「10月13日」，看起來被試算表改過（網站上是「BAG-1」）', '「貨號」是「4.79E+12」', '設成文字格式' );
$t_ok( 'D9b 不合格的不留要寫的內容', [ $p['by'][2]['row'], $p['by'][2]['was'], $p['counts']['error'] ], [ [], [], 2 ] );
$p = $t_plan( $t_edit( $t_export(), [ 'v121' => [ '規格SKU' => '12-Oct' ] ] ) );
$t_has( 'D9c 規格貨號也一樣', $t_why( $p['by'][3] ), 'error', '規格『紅 / M』貨號', '看起來被試算表改過' );

// 庫存。
$rows = $t_edit( $t_export(), [ '11' => [ '庫存數量' => '25' ], 'v121' => [ '規格庫存' => '8' ] ] );
$p    = $t_plan( $rows );
$t_ok( 'D10 庫存有改：帶目前庫存比對', [ $p['by'][2]['row'], $p['by'][3]['row'], $p['counts']['stock'], $p['warnings'] ], [ [ 'product_id' => 11, 'stock' => [ [ 'mode' => 'set', 'quantity' => 25, 'expected_stock' => 20 ] ] ], [ 'product_id' => 12, 'stock' => [ [ 'variant_id' => 121, 'mode' => 'set', 'quantity' => 8, 'expected_stock' => 5 ] ] ], 2, [] ] );
$rows = $t_export();
$GLOBALS['wpdb']->put( 'products', [ 'id' => 11, 'stock_qty' => 17 ] );
$GLOBALS['wpdb']->put( 'product_variants', [ 'id' => 121, 'stock_qty' => 2 ] );
$p = $t_plan( $rows );
$t_ok( 'D11 匯出之後賣掉的不會被蓋回去', [ $p['counts']['update'], $p['counts']['stock'] ], [ 0, 0 ] );
$p = $t_plan( $t_edit( $rows, [ '11' => [ '庫存數量' => '30' ] ] ) );
$t_has( 'D12 庫存有改、現在跟匯出時不同：照檔案改並提醒', $t_why( $p['by'][2] ) . json_encode( $p['by'][2]['row'] ), 'update', '匯出時是 20，現在是 17', '改成檔案裡的 30', '"expected_stock":17' );
$p = $t_plan( array_map( static fn( array $r ): array => array_diff_key( $r, [ '匯出時的庫存' => 1, '匯出時的規格庫存' => 1 ] ), $rows ) );
$t_ok( 'D13 沒有「匯出時的庫存」：分不出是誰改的，不寫，列出哪幾件', [ $p['by'][2]['row'], $p['by'][2]['why'], $p['by'][3]['row'], $p['counts']['skip'], $p['counts']['stock'], $p['marks'] ], [ [], '只有庫存跟網站不同，沒有寫。', [], 7, 0, [ 'stock_kept' => [ 2, 3 ] ] ] );
$old = $t_file( array_map( static fn( array $r ): array => array_diff_key( $r, [ '匯出時的庫存' => 1, '匯出時的規格庫存' => 1 ] ), $rows ) );
$dry = YSCartImportFileTools::import_file( [ 'dry_run' => true ] + $old );
$t_has( 'D13c dry_run 說明怎麼以檔案為準', implode( '', $dry['warnings'] ) . $dry['next'], '庫存跟網站不同，沒有寫 2 件（第 2、3 行）', '分不出是你改的，還是匯出之後賣掉的。要以檔案為準，帶 overwrite_stock: true', '只有庫存跟網站不同' );
$t_has( 'D13d 正式執行也說', YSCartImportFileTools::validate( $old + [ 'expected_rows' => 7, 'file_hash' => $dry['file_hash'] ] ), 'ys_mcp_import_nothing', 'overwrite_stock: true' );
$p = $t_plan( array_map( static fn( array $r ): array => array_diff_key( $r, [ '匯出時的規格庫存' => 1 ] ), $rows ) );
$t_ok( 'D13e 只少了規格那一欄：只有規格的庫存不寫', $p['marks'], [ 'stock_kept' => [ 3 ] ] );
$p = $t_plan( array_map( static fn( array $r ): array => array_diff_key( $r, [ '匯出時的庫存' => 1, '匯出時的規格庫存' => 1 ] ), $rows ), [ 'overwrite_stock' => true ] );
$t_ok( 'D13f overwrite_stock: true：跟網站不同就改成檔案的', [ $p['by'][2]['row']['stock'], $p['by'][3]['row']['stock'], $p['counts']['stock'] ], [ [ [ 'mode' => 'set', 'quantity' => 20, 'expected_stock' => 17 ] ], [ [ 'variant_id' => 121, 'mode' => 'set', 'quantity' => 5, 'expected_stock' => 2 ] ], 2 ] );
$t_has( 'D13b 整個檔案提醒一次', implode( '', $p['warnings'] ), '有 2 件會改庫存', '匯出之後賣掉的也會被蓋掉', '刪掉再試' );
$t_reset();
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '庫存數量' => '-1' ], '13' => [ '庫存數量' => '6' ], '12' => [ '庫存數量' => '7' ], 'v123' => [ '規格庫存' => '3' ], '17' => [ '庫存數量' => '三個' ] ] ) );
$t_ok( 'D14 開始管理、不管理庫存', [ $p['by'][2]['row'], $p['by'][7]['row'] ], [ [ 'product_id' => 11, 'manage_stock' => false ], [ 'product_id' => 13, 'manage_stock' => true, 'initial_stock' => 6 ] ] );
$t_has( 'D14b 規格開始管理庫存、多規格商品層庫存、看不懂的', $t_why( $p['by'][3] ) . $t_why( $p['by'][11] ), '庫存在各規格上', '現在是不管理庫存（-1）', '「庫存」是「三個」：請填 0 以上的整數' );

// 規格。
$p = $t_plan( $t_edit( $t_export(), [ 'v121' => [ '規格售價' => '510', '規格特價' => '480', '規格特價開始' => '2026-12-01' ], 'v122' => [ '規格SKU' => 'TEE-R-XL' ] ] ) );
$t_ok( 'D15 規格改價、改貨號併成一件，帶原價比對', $p['by'][3]['row'], [ 'product_id' => 12, 'variant_changes' => [ 'update' => [ [ 'variant_id' => 121, 'price' => '510', 'sale_price' => '480', 'sale_price_from' => '2026-12-01', 'expected_price' => '500.00' ], [ 'variant_id' => 122, 'sku' => 'TEE-R-XL', 'expected_price' => '520.00' ] ] ] ] );
$t_ok( 'D15b was 記到規格的格子', $p['by'][3]['was'], [ 'v121.price' => '500.00', 'v121.sale_price' => '', 'v121.sale_price_from' => '', 'v122.sku' => 'TEE-R-L' ] );
$t_ok( 'D15c 其他行的規格都在同一件', [ $p['by'][3]['lines'], $p['by'][3]['price'], $p['counts']['price'] ], [ [ 4, 5, 6 ], true, 1 ] );
$p = $t_plan( $t_edit( $t_export(), [ 'v121' => [ '規格特價' => '600' ], 'v124' => [ '規格售價' => '1' ], 'v122' => [ '規格標籤' => '紅 / XL' ], 'v123' => [ '規格啟用' => '0' ] ] ) );
$t_has( 'D16 規格特價太高、停用的規格、改標籤、改啟用', $t_why( $p['by'][3] ), 'error', '特價 600 比售價 500 高', '規格『藍 / L』在網站上是停用的', '規格的名稱不能用匯入修改', '規格要不要啟用不能用匯入修改' );
$p = $t_plan( $t_edit( $t_export(), [ '15' => [ '規格庫存' => '40' ] ] ) );
$t_ok( 'D17 訂閱商品只能改規格庫存', $p['by'][9]['row'], [ 'product_id' => 15, 'stock' => [ [ 'variant_id' => 151, 'mode' => 'set', 'quantity' => 40, 'expected_stock' => 30 ] ] ] );
$p = $t_plan( $t_edit( $t_export(), [ '15' => [ '規格售價' => '650' ], '16' => [ '售價' => '950' ], '12' => [ '售價' => '510' ] ] ) );
$t_has( 'D18 訂閱規格不能改價；組合、多規格商品那一層的售價不寫', $t_why( $p['by'][9] ) . $t_why( $p['by'][10] ) . $t_why( $p['by'][3] ), '訂閱商品的規格除了庫存以外不能用匯入修改', 'skip｜沒有要改的。；組合商品賣的是套組價', 'skip｜沒有要改的。；有規格的商品賣的是規格的售價' );
$rows   = $t_export();
$rows[] = $rows[1];
$p      = $t_plan( $rows );
$t_has( 'D19 同一個規格出現兩次', $t_why( $p['by'][3] ), '第 3 行和第 13 行是同一個規格（#121「紅 / M」）' );
$rows                 = $t_export();
$rows[1]['商品名稱'] = '甲上衣';
$rows[2]['商品名稱'] = '乙上衣';
$p                    = $t_plan( $rows );
$t_has( 'D19b 同一件商品兩列的名稱改得不一樣', $t_why( $p['by'][3] ), 'error', '「名稱」第 3 行是「甲上衣」、第 4 行是「乙上衣」，同一件商品要填一樣的' );
$rows[2]['商品名稱'] = $t_export()[2]['商品名稱'];
$p                    = $t_plan( $rows );
$t_ok( 'D19c 只改其中一列＝改成那一列的', $p['by'][3]['row']['title'] ?? '', '甲上衣' );
$rows              = $t_export();
$rows[1]['規格ID'] = '151';
$rows[0]['規格ID'] = '121';
$p = $t_plan( $rows );
$t_has( 'D20 規格 ID 不是這件商品的、一般商品卻有規格', $t_why( $p['by'][3] ) . $t_why( $p['by'][2] ), '商品 #12 沒有規格 #151', '網站上的商品 #11 沒有規格，檔案裡卻有規格' );

// 狀態與類型。
$p = $t_plan( $t_edit( $t_export(), [ '13' => [ '狀態' => '已發佈' ], '11' => [ '狀態' => 'draft' ], '16' => [ '狀態' => 'hidden' ], '17' => [ '類型' => '多規格' ], '15' => [ '狀態' => 'trash' ] ] ) );
$t_ok( 'D21 上架、改成草稿', [ $p['by'][7]['row'], $p['by'][7]['publish'], $p['by'][2]['row'], $p['by'][2]['publish'], $p['counts']['publish'] ], [ [ 'product_id' => 13, 'status' => 'publish' ], true, [ 'product_id' => 11, 'status' => 'draft' ], false, 1 ] );
$t_has( 'D21b 改成隱藏、已刪除、改類型都不收', $t_why( $p['by'][10] ) . $t_why( $p['by'][9] ) . $t_why( $p['by'][11] ), '匯入只能改成「已發佈」或「草稿」', '匯入不會刪除商品', '商品類型不能用匯入修改' );

// 對不上的。
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '商品名稱' => '別的', '代碼' => 'other', 'SKU' => 'ZZZ' ], '17' => [ '商品名稱' => '長貨號二', '代碼' => 'long2' ] ] ) );
$t_has( 'D22 名稱、代碼、貨號都對不上：可能是別的網站的檔', $t_why( $p['by'][2] ), 'error', '可能是別的網站的檔案', 'match_by: sku' );
$t_ok( 'D22b 還有一個對得上就照改', $p['by'][11]['action'], 'update' );
$rows          = array_slice( $t_export(), 0, 1 );
$rows[0]['ID'] = '999';
$rows[]        = [ 'ID' => '' ] + $rows[0];
$rows[1]['ID'] = '';
$p             = $t_plan( $rows );
$t_has( 'D23 商品 ID 找不到；沒有 ID 但貨號已經有人用', $t_why( $p['by'][2] ) . $t_why( $p['by'][3] ), '網站上沒有商品 #999', '貨號「BAG-1」已經是商品 #11「帆布袋」的貨號' );
$p = $t_plan( $t_export(), [ 'match_by' => 'sku' ] );
$t_ok( 'D24 用貨號對也全部略過', [ $p['counts']['skip'], $p['counts']['error'] ], [ 7, 0 ] );
$t_has( 'D24b 垃圾桶裡的貨號不算有', $t_why( $p['by'][8] ), '沒有新增' );
$GLOBALS['wpdb']->put( 'products', [ 'id' => 18, 'title' => '另一個袋子', 'slug' => 'b2', 'sku' => 'bag-1', 'price' => '1.00' ] );
$p = $t_plan( array_slice( $t_export(), 0, 1 ), [ 'match_by' => 'sku' ] );
$t_has( 'D25 貨號對到兩件（不分大小寫）', $t_why( $p['by'][2] ), '在網站上對到 2 件商品（#11、#18）', 'match_by: id' );
$t_reset();
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '售價' => '1' ] ] ), [ 'on_existing' => 'skip' ] );
$t_has( 'D26 on_existing=skip：已經有的都不改', $p['counts']['skip'] . $t_why( $p['by'][2] ), '7', 'on_existing 是 skip，沒有改' );

// 新增。
$new = [ 'ID' => '', '商品名稱' => '馬克杯', '代碼' => '', 'SKU' => 'CUP-1', '類型' => 'simple', '狀態' => 'publish', '售價' => '250', '特價' => '', '庫存數量' => '12', '重量' => '0.4', '簡短描述' => '白色' ];
$p   = $t_plan( [ $new, array_replace( $new, [ 'SKU' => '' ] ), array_replace( $new, [ 'SKU' => '12月3日' ] ), array_replace( $new, [ 'SKU' => 'cup-1' ] ), array_replace( $new, [ 'SKU' => 'V1', '類型' => 'variable' ] ), array_replace( $new, [ 'SKU' => 'G1', '類型' => 'gift' ] ), array_replace( $new, [ 'SKU' => 'H1', '狀態' => '隱藏' ] ), array_replace( $new, [ 'SKU' => 'T1', '狀態' => 'trash' ] ), array_replace( $new, [ 'SKU' => 'N1', '商品名稱' => '' ] ), array_replace( $new, [ 'SKU' => '123' ] ), array_replace( $new, [ 'SKU' => 'P1', '特價' => '300' ] ) ] );
$t_ok( 'D27 新增', [ $p['by'][2]['action'], $p['by'][2]['row'], $p['by'][2]['publish'], $p['counts']['create'] ], [ 'create', [ 'type' => 'simple', 'title' => '馬克杯', 'sku' => 'CUP-1', 'price' => '250', 'stock_qty' => 12, 'weight' => '0.4', 'short_description' => '白色', 'status' => 'publish' ], true, 1 ] );
$t_has( 'D27b 改了什麼', implode( "\n", $p['by'][2]['changes'] ), '新增一般商品，建立後上架', '售價：250', '庫存：12' );
$t_has( 'D28 沒有貨號不能新增', $t_why( $p['by'][3] ), 'error', '沒有貨號，沒辦法新增' );
$t_has( 'D29 新增時貨號像試算表改過的', $t_why( $p['by'][4] ), 'error', '「貨號」是「12月3日」，看起來被試算表改過' );
$t_has( 'D30 同一個新貨號在檔案裡兩次', $t_why( $p['by'][5] ), 'error', '跟第 2 行是同一件商品（貨號「cup-1」）' );
$t_has( 'D31 匯出檔不能新增多規格、贈品、隱藏', $t_why( $p['by'][6] ) . $t_why( $p['by'][7] ) . $t_why( $p['by'][8] ), '多規格商品要有規格', '「類型」是「gift」：匯入只能新增一般商品和多規格商品', '「狀態」是「隱藏」：新增的商品只能是「已發佈」或「草稿」' );
$t_has( 'D32 已刪除的不新增、沒有名稱、特價太高', $t_why( $p['by'][9] ) . $t_why( $p['by'][10] ) . $t_why( $p['by'][12] ), 'skip｜檔案裡這件商品的狀態是已刪除', '新增商品要有名稱', '特價 300 比售價 250 高' );
$t_has( 'D33 新貨號其實是網站上的貨號少了前面的 0', $t_why( $p['by'][11] ), 'error', '沒有貨號「123」，但有「00123」' );
$GLOBALS['wpdb']->put( 'products', [ 'id' => 14, 'sku' => '0777' ] );
$p = $t_plan( [ array_replace( $new, [ 'SKU' => '777' ] ) ] );
$t_ok( 'D33b 少了前面 0 的那個貨號在垃圾桶裡：不算', $p['by'][2]['action'], 'create' );
$GLOBALS['wpdb']->put( 'products', [ 'id' => 14, 'sku' => 'GONE' ] );

// 自己的表格。
$map = [ '品名' => 'title', '貨號' => 'sku', '父' => 'parent', '顏色' => 'attribute.顏色', '尺寸' => 'attribute.尺寸', '價' => 'price', '特價' => 'sale_price', '量' => 'stock_qty', '分類' => 'category_ids', '圖' => 'image' ];
$z   = static fn( array $v ): array => array_replace( array_fill_keys( array_keys( $map ), '' ), $v );
$in  = [ 'format' => 'custom', 'mapping' => $map ];
$p   = $t_plan( [ $z( [ '品名' => '帽子', '貨號' => 'CAP', '分類' => '服飾 > 上衣|特價' ] ), $z( [ '父' => 'CAP', '貨號' => 'CAP-R', '顏色' => '紅', '尺寸' => 'S', '價' => '300', '特價' => '280', '量' => '4' ] ), $z( [ '父' => 'CAP', '顏色' => '藍', '尺寸' => 'S', '價' => '310' ] ) ], $in );
$t_ok( 'D34 自己的表格新增多規格', [ $p['by'][2]['action'], $p['by'][2]['row'] ], [ 'create', [ 'type' => 'variable', 'title' => '帽子', 'sku' => 'CAP', 'category_ids' => [ 2, 3 ], 'attributes' => [ [ 'name' => '顏色', 'values' => [ '紅', '藍' ] ], [ 'name' => '尺寸', 'values' => [ 'S' ] ] ], 'variants' => [ [ 'attributes' => [ '顏色' => '紅', '尺寸' => 'S' ], 'sku' => 'CAP-R', 'price' => '300', 'sale_price' => '280', 'stock_qty' => 4 ], [ 'attributes' => [ '顏色' => '藍', '尺寸' => 'S' ], 'price' => '310' ] ], 'status' => 'draft' ] ] );
$p = $t_plan( [ $z( [ '品名' => '帽子', '貨號' => 'CAP' ] ), $z( [ '父' => 'CAP', '顏色' => '紅', '尺寸' => '' ] ), $z( [ '父' => 'CAP', '顏色' => '藍', '尺寸' => 'S', '價' => '1' ] ), $z( [ '父' => 'CAP', '顏色' => '藍', '尺寸' => 'S', '價' => '1' ] ), $z( [ '父' => 'CAP', '顏色' => '紅', '尺寸' => 'M' ] ), $z( [ '父' => 'CAP', '顏色' => '10月12日', '尺寸' => 'M', '價' => '2' ] ), $z( [ '父' => 'NONE', '顏色' => '紅', '尺寸' => 'M', '價' => '2' ] ) ], $in );
$t_has( 'D35 規格少填屬性、重複、沒有售價、屬性被試算表改過', $t_why( $p['by'][2] ), '第 3 行：少了屬性「尺寸」', '第 4 行和第 5 行是同一個規格「藍 / S」', '第 6 行：沒有售價' );
$t_has( 'D36 找不到父商品', $t_why( $p['by'][8] ), '找不到父商品「NONE」' );
$p = $t_plan( [ $z( [ '品名' => '課程', '貨號' => 'CLS' ] ), $z( [ '父' => 'CLS', '顏色' => '10月12日', '尺寸' => 'M', '價' => '2' ] ), $z( [ '父' => 'CLS', '顏色' => '4.7E+12', '尺寸' => 'M', '價' => '2' ] ) ], $in );
$t_ok( 'D35b 屬性像日期：可能真的是日期，只提醒；科學記號不收', [ $p['by'][2]['errors'], array_values( $p['by'][2]['notes'] ) ], [ [ '第 4 行：「顏色」是「4.7E+12」，看起來被試算表改過。請把那一欄設成文字格式再填一次。' ], [ '第 3 行：「顏色」會寫成「10月12日」。如果原本填的是 10-12 這種寫法，是試算表把它變成日期了，請把那一欄設成文字格式再填一次。' ] ] );
$p = $t_plan( [ $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '價' => '505' ] ), $z( [ '父' => 'TEE', '貨號' => 'TEE-G', '顏色' => '綠', '尺寸' => 'M', '價' => '530', '量' => '2' ] ), $z( [ '父' => 'TEE', '貨號' => 'TEE-R-L', '量' => '3' ] ) ], $in );
$t_ok( 'D37 既有商品：照屬性對到規格改價、加一個規格、照貨號改庫存', $p['by'][2]['row'], [ 'product_id' => 12, 'variant_changes' => [ 'update' => [ [ 'variant_id' => 121, 'price' => '505', 'expected_price' => '500.00' ] ], 'add' => [ [ 'attributes' => [ '顏色' => '綠', '尺寸' => 'M' ], 'sku' => 'TEE-G', 'price' => '530', 'stock_qty' => 2 ] ] ], 'stock' => [ [ 'variant_id' => 122, 'mode' => 'set', 'quantity' => 3, 'expected_stock' => 0 ] ] ] );
$p = $t_plan( [ $z( [ '父' => 'TEE', '貨號' => 'TEE-R-M', '顏色' => '藍', '尺寸' => 'M' ] ), $z( [ '父' => 'TEE', '顏色' => '綠', '價' => '1' ] ), $z( [ '父' => 'TEE', '貨號' => 'NOPE', '價' => '1' ] ) ], $in );
$t_has( 'D38 屬性跟貨號對到不同的規格、屬性沒填齊、對不到', $t_why( $p['by'][2] ), '貨號「TEE-R-M」在網站上是「紅 / M」，跟檔案裡的「藍、M」不同', '要填齊這件商品的每個屬性（顏色、尺寸）', '沒有貨號是「NOPE」的規格' );
$p = $t_plan( [ $z( [ '品名' => '帆布袋', '貨號' => 'bag-1', '價' => '390', '量' => '20', '分類' => '不存在' ] ) ], $in );
$t_has( 'D39 分類找不到', $t_why( $p['by'][2] ), '網站上沒有「不存在」這個分類' );
$GLOBALS['wpdb']->put( 'product_variants', [ 'id' => 122, 'attributes' => json_encode( [ '顏色' => '紅', '尺寸' => '10-12' ] ), 'label' => '紅 / 10-12' ] );
$t_has( 'D38b 既有規格的屬性被試算表改成日期：不當成新規格', $t_why( $t_plan( [ $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => '2026-10-12', '價' => '9' ] ) ], $in )['by'][2] ), 'error', '「尺寸」是「2026-10-12」，是試算表把「10-12」改掉的寫法' );
$t_reset();
$many = [];
$at   = 0;
foreach ( range( 1, 101 ) as $at ) {
	$many[] = $z( [ '父' => 'BIG', '品名' => '很多', '顏色' => "色{$at}", '尺寸' => 'M', '價' => '1' ] );
}
$t_has( 'D40 新增的規格超過 100 個', $t_why( $t_plan( $many, $in )['by'][2] ), '最多 100 個規格，檔案裡有 101 個' );

// 圖片：下載過的不再下載。
YSCartFileMedia::$images = [ 77 => 'https://shop.test/wp-content/uploads/77.jpg' ];
YSLoopWorld::$files[77]  = '77.jpg';
update_post_meta( 77, '_ys_mcp_image_source_hash', \YangSheep\MCP\Import\YSImportImageFetcher::hash( 'https://cdn.test/old.jpg' ) );
$p = $t_plan( [ $z( [ '貨號' => 'BAG-1', '圖' => 'https://cdn.test/old.jpg' ] ), $z( [ '貨號' => 'TEE', '圖' => 'https://cdn.test/new.jpg' ] ) ], $in );
$t_ok( 'D41 下載過的網址直接用媒體庫那一張', [ $p['by'][2]['row']['image'], $p['by'][3]['row']['image'] ], [ 77, 'https://cdn.test/new.jpg' ] );
$GLOBALS['wpdb']->put( 'products', [ 'id' => 11, 'image_url' => 'https://shop.test/wp-content/uploads/77.jpg' ] );
$t_ok( 'D41b 已經是那一張就不用改', $t_plan( [ $z( [ '貨號' => 'BAG-1', '圖' => 'https://cdn.test/old.jpg' ] ) ], $in )['counts']['skip'], 1 );

// 檢查跟 yscart-products-import 同一套。
YSAdminRestAuth::$locked = [ 11 ];
$t_has( 'D42 不能改的商品', $t_why( $t_plan( $t_edit( $t_export(), [ '11' => [ '售價' => '380' ] ] ) )['by'][2] ), 'error', 'YS CART 不允許綁定的帳號修改這個商品（商品 #11）' );
YSAdminRestAuth::$locked = [];
$t_has( 'D43 描述有不收的 HTML', $t_why( $t_plan( $t_edit( $t_export(), [ '11' => [ '簡短描述' => '<script>x</script>' ] ] ) )['by'][2] ), 'error' );
$db         = $t_reset();
$db->seen   = [];
$t_plan( $t_export() );
$t_ok( 'D44 整批查，不是一件一件查', count( array_filter( $db->seen, static fn( string $q ): bool => false !== strpos( $q, 'ys_ec_' ) ) ) <= 8 );
$db->broken = true;
$t_has( 'D45 資料庫壞掉：說清楚、沒有當成空的', $t_plan( [ $new ] ), 'ys_mcp_yscart_import_read_failed', '讀不到 YS CART 的資料' );
$t_reset();
$t_ok( 'D46 比對不會改任何東西', $t_all() === $now );

/* ───────────── E 工具 ───────────── */

$t_reset();
$rows = $t_edit( $t_export(), [ '11' => [ '售價' => '380' ], '13' => [ '狀態' => 'publish' ], '17' => [ 'SKU' => '4.79E+12' ], 'v121' => [ '規格庫存' => '8' ] ] );
$in   = $t_file( $rows );
$dry  = YSCartImportFileTools::import_file( [ 'dry_run' => true ] + $in );
$t_ok( 'E1 dry_run：總數、各幾件', [ $dry['total_rows'], $dry['csv_rows'], strlen( $dry['file_hash'] ), $dry['match_by'], $dry['on_existing'], $dry['estimate'], $dry['encoding'], $dry['delimiter'] ], [ 7, 10, 64, 'id', 'update', [ 'create' => 0, 'update' => 3, 'skip' => 3, 'error' => 1, 'price_changes' => 1, 'publish' => 1, 'stock_changes' => 1, 'zero_price' => 0 ], 'utf-8', ',' ] );
$t_ok( 'E1b 列出會改的、不合格的、特別略過的', [ array_column( $dry['rows'], 'changes', 'row' ), array_column( $dry['problems'], 'row' ), array_column( $dry['skipped'], 'row' ) ], [ [ 2 => [ '售價：390 → 380' ], 3 => [ '規格『紅 / M』庫存：5 → 8' ], 7 => [ '狀態：草稿 → 已發佈' ] ], [ 11 ], [ 8 ] ] );
$t_has( 'E1c 下一步', $dry['next'], 'expected_rows: 7', 'file_hash', '不合格的 1 件不會寫' );
$t_ok( 'E1d 欄位對應', [ $dry['columns']['used']['SKU'], $dry['columns']['used']['規格售價'], $dry['columns']['used']['匯出時的規格庫存'], $dry['columns']['ignored'] ], [ 'sku', 'variant.price', 'variant.stock_was', [] ] );
$go = $in + [ 'expected_rows' => 7, 'file_hash' => $dry['file_hash'] ];
$t_ok( 'E2 驗證通過', [ YSCartImportFileTools::validate( $go ), YSCartImportFileTools::validate( [ 'dry_run' => true ] + $in ) ], [ true, true ] );
$t_has( 'E3 正式執行要帶件數與雜湊', YSCartImportFileTools::validate( $in ), 'ys_mcp_import_file_confirm', 'dry_run: true' );
$t_has( 'E3b 件數不對', YSCartImportFileTools::validate( [ 'expected_rows' => 6 ] + $go ), 'ys_mcp_import_file_rows', '檔案現在是 7 件' );
$t_has( 'E3c 雜湊不對', YSCartImportFileTools::validate( [ 'file_hash' => str_repeat( 'a', 64 ) ] + $go ), 'ys_mcp_import_file_changed' );
$all = $t_file( $t_export() );
$one = YSCartImportFileTools::import_file( [ 'dry_run' => true ] + $all );
$t_has( 'E4 沒有要改的不送核准', YSCartImportFileTools::validate( $all + [ 'expected_rows' => 7, 'file_hash' => $one['file_hash'] ] ), 'ys_mcp_import_nothing', '7 件沒有要改的、0 件不合格' );
$t_has( 'E4b dry_run 也說不用匯入', $one['next'], '沒有要改的，不用匯入' );
$t_ok( 'E5 核准與風險：dry_run 不用核准，正式執行一律要、只有網站管理員能核准', [ YSCartImportFileTools::approval_when( [ 'dry_run' => true ] ), YSCartImportFileTools::risk_when( [ 'dry_run' => true ] ), YSCartImportFileTools::approval_when( $go ), YSCartImportFileTools::risk_when( $go ), YSCartImportFileTools::approval_when( [ 'dry_run' => 'true' ] ) ], [ false, 'write', true, 'destructive', true ] );
$card = YSCartImportFileTools::approval_preview( $go );
$t_has( 'E6 核准單：檔名、件數、改價、上架、改前 → 改後、不合格', json_encode( [ $card['summary'], $card['rows'], $card['warnings'] ], JSON_UNESCAPED_UNICODE ), basename( YSLoopWorld::$files[ $in['attachment_id'] ] ), '媒體庫 #' . $in['attachment_id'], '7 件商品（CSV 10 列）', '更新 3 件、略過 3 件（沒有要改的）、不合格 1 件（不會寫）', '"label":"會改價格","value":"1 件","tone":"danger"', '"label":"會上架","value":"1 件","tone":"danger"', '更新 #11「帆布袋」', '售價：390 → 380', '第 11 行「長貨號」：「貨號」是「4.79E+12」', '1 件會改價格、1 件會上架' );
$t_ok( 'E6b 每一件的指紋留在伺服器端、摘要不超過 200 字', [ count( $card['ys_state']['fp'] ), mb_strlen( $card['summary'] ) <= 200 ], [ 7, true ] );
$big = [];
for ( $i = 1; $i <= 30; $i++ ) {
	$big[] = array_replace( $new, [ 'SKU' => "N{$i}", '商品名稱' => "新品{$i}" ] );
}
$bin  = $t_file( $big );
$bdry = YSCartImportFileTools::import_file( [ 'dry_run' => true ] + $bin );
$card = YSCartImportFileTools::approval_preview( $bin + [ 'expected_rows' => 30, 'file_hash' => $bdry['file_hash'] ] );
$t_ok( 'E7 前 20 件列出改前 → 改後，其餘說明', [ count( $bdry['rows'] ), $bdry['estimate']['create'], end( $card['rows'] )['value'] ], [ 20, 30, '還有 10 件會寫入，沒有逐件列出。每一件寫入前會再檢查一次，不合格的不寫，記在工作結果裡（yscart-import-job-get）。' ] );

$sent = $t_send( $in );
$job  = $t_job( $sent );
$raw  = YSImportJobs::get( $job );
$t_ok( 'E8 建立工作', [ $sent['status'], $sent['total_rows'], $raw['runner'], $raw['total'], $raw['user_id'], $raw['agent_id'], $raw['format'], YSLoopWorld::$queue[0][0] ], [ 'queued', 7, 'yscart-products', 7, 7, 3, 'yscart', YSImportJobs::HOOK_RUN ] );
$t_ok( 'E8b 存的內容：不合格與略過的不帶要寫的內容', array_map( static fn( array $r ): array => [ $r['action'], [] === $r['row'], isset( $r['changes'] ) ], YSImportJobs::part( $job, 'c0' ) ), [ [ 'update', false, false ], [ 'update', false, false ], [ 'update', false, false ], [ 'skip', true, false ], [ 'skip', true, false ], [ 'skip', true, false ], [ 'error', true, false ] ] );
$t_has( 'E9 核准單沒有記下比對結果', ( static function () use ( $go ) {
	YSCartImportFilePlan::forget();
	$GLOBALS['wpdb']->approvals[6] = '{}';
	YSLoopWorld::$approval         = 6;
	$out                           = YSCartImportFileTools::import_file( $go );
	YSLoopWorld::$approval         = 0;
	return $out;
} )(), 'ys_mcp_import_state_missing' );

// 權限。
$t_ok( 'E10 商品頁看得到才能用', [ YSCartImportFileTools::permission(), YSCartImportFileTools::job_permission( [ 'job_id' => $job ] ) ], [ true, true ] );
YSMenuRouter::$ok = false;
$t_has( 'E10b 商品頁看不到', YSCartImportFileTools::permission(), 'ys_mcp_forbidden' );
$t_has( 'E10c 查工作也一樣', YSCartImportFileTools::job_permission( [ 'job_id' => $job ] ), 'ys_mcp_forbidden' );
YSMenuRouter::$ok = true;
$other = YSImportJobs::create( YSImportJobs::TYPE_FILE, [ 'runner' => 'woocommerce-products', 'total' => 1 ] );
$t_has( 'E11 別種匯入的工作看不到', YSCartImportFileTools::job_permission( [ 'job_id' => $other ] ), 'ys_mcp_import_job_not_found' );
$defs = YSCartImportFileTools::definitions();
$t_ok( 'E12 工具定義', [ array_keys( $defs ), array_column( $defs, 'risk' ), array_unique( array_column( $defs, 'capability' ) ), array_keys( $defs['products-import-file']['input_schema']['properties'] ) ], [ [ 'products-import-file', 'import-job-get', 'import-job-cancel' ], [ 'write', 'read', 'write' ], [ 'manage_options' ], [ 'attachment_id', 'url', 'sheet', 'header_row', 'format', 'mapping', 'list_separator', 'encoding', 'empty_cells', 'match_by', 'on_existing', 'overwrite_stock', 'dry_run', 'expected_rows', 'file_hash' ] ] );
$calls = [];
foreach ( $defs as $name => $def ) {
	foreach ( [ 'execute', 'permission', 'validate', 'preview', 'approval_when', 'risk_when' ] as $key ) {
		if ( isset( $def[ $key ] ) && ! is_callable( $def[ $key ] ) ) {
			$calls[] = "{$name}.{$key}";
		}
	}
}
$t_ok( 'E12b 每個回呼都叫得到', $calls, [] );

/* ───────────── F 背景執行 ───────────── */

[ $n, $by, $got, $runs ] = $t_run( $job );
$t_ok( 'F1 照計畫寫好', [ $n['processed'], $n['updated'], $n['skipped'], $n['failed'], $n['created'], $n['partial'], $n['uncertain'], $got['status'], $runs ], [ 7, 3, 3, 1, 0, 0, 0, 'done', 1 ] );
$db = $GLOBALS['wpdb'];
$t_ok( 'F1b 資料真的改了，其他格子沒動', [ $db->product( 11 )['price'], $db->product( 11 )['sale_price'], $db->product( 11 )['stock_qty'], $db->product( 13 )['status'], $db->product( 13 )['sku'], $db->variant( 121 )['stock_qty'], $db->product( 17 )['sku'] ], [ '380.00', '350.00', '20', 'publish', '00123', '8', '4712345678901' ] );
$t_ok( 'F1c 每件結果', [ $by[2]['action'], $by[2]['product_id'], $by[2]['sku'], $by[4 - 1]['action'], $by[8]['action'], $by[8]['notes'], $by[9]['notes'], $by[11]['action'] ], [ 'updated', 11, 'BAG-1', 'updated', 'skipped', [ '這件商品在垃圾桶裡，沒有匯入。要用的話請先到後台還原。' ], [ '沒有要改的。' ], 'failed' ] );
$t_has( 'F1d 不合格的寫明原因', $by[11]['errors'][0], '「貨號」是「4.79E+12」，看起來被試算表改過' );
$t_ok( 'F1e 只看有問題的：不會把略過的都列出來', array_column( YSImportJobReport::get( [ 'job_id' => $job ] )['rows'], 'row' ), [ 11 ] );
$t_ok( 'F1f 寫入前的計畫沒有錯誤、不用工具的 20 列上限', array_column( YSCartImportRunner::$plans, 'errors' ), [ [], [], [] ] );
YSCartImportFilePlan::forget();
$t_ok( 'F2 寫完再匯入同一個檔案：都略過（改過的也不會再改）', array_intersect_key( YSCartImportFileTools::import_file( [ 'dry_run' => true ] + $in )['estimate'], [ 'update' => 1, 'create' => 1, 'error' => 1 ] ), [ 'create' => 0, 'update' => 0, 'error' => 1 ] );

// 新增與再匯入。
$t_reset();
$cap = [ $z( [ '品名' => '帽子', '貨號' => 'CAP', '分類' => '服飾 > 上衣|特價' ] ), $z( [ '父' => 'CAP', '貨號' => 'CAP-R', '顏色' => '紅', '尺寸' => 'S', '價' => '300', '特價' => '280', '量' => '4' ] ), $z( [ '父' => 'CAP', '顏色' => '藍', '尺寸' => 'S', '價' => '310' ] ), $z( [ '品名' => '杯子', '貨號' => 'CUP', '價' => '99', '量' => '3' ] ) ];
$cin = $t_file( $cap, [ 'format' => 'custom', 'mapping' => $map ] );
[ $n, $by ] = $t_run( $t_job( $t_send( $cin ) ) );
$t_ok( 'F3 新增兩件', [ $n['created'], $by[2]['product_id'] > 17, $GLOBALS['wpdb']->db->query( "SELECT COUNT(*) FROM wp_ys_ec_product_variants WHERE product_id = {$by[2]['product_id']}" )->fetchColumn() ], [ 2, true, '2' ] );
YSCartImportFilePlan::forget();
$again = YSCartImportFileTools::import_file( [ 'dry_run' => true ] + $cin );
$t_ok( 'F3b 同一個檔案再匯入：不會多建，也沒有要改的', [ $again['estimate']['create'], $again['estimate']['update'], $again['estimate']['skip'], $again['problems'] ], [ 0, 0, 2, [] ] );

// 核准之後商品被改過。
$t_reset();
$chg = $t_edit( $t_export(), [ '11' => [ '售價' => '380' ], '13' => [ '售價' => '90' ], '16' => [ '商品名稱' => '大禮盒' ], '17' => [ '商品名稱' => '長貨號（新）' ], 'v121' => [ '規格售價' => '499' ], 'v122' => [ '規格庫存' => '5' ] ] );
$t_reset();
$sent = $t_send(
	$t_file( $chg ),
	static function (): void {
		$GLOBALS['wpdb']->put( 'products', [ 'id' => 11, 'price' => '391.00' ] );            // 核准的就是這一格。
		$GLOBALS['wpdb']->put( 'products', [ 'id' => 17, 'description' => '別人改的描述' ] ); // 改到 hash。
		$GLOBALS['wpdb']->put( 'products', [ 'id' => 13, 'price' => '90.00' ] );             // 已經改成一樣的了。
		$GLOBALS['wpdb']->put( 'products', [ 'id' => 16, 'title' => '別人改的禮盒' ] );        // 名稱不在 hash 裡。
	}
);
[ $n, $by ] = $t_run( $t_job( $sent ) );
$t_ok( 'F4 核准之後、建立工作之前被改過：那一件不寫，其他照寫', [ $by[2]['action'], $by[2]['errors'], $by[11]['action'], $by[10]['action'], $by[3]['action'], $by[7]['action'], $GLOBALS['wpdb']->product( 11 )['price'] ], [ 'failed', [ YSCartImportFileRunner::CHANGED ], 'failed', 'failed', 'updated', 'skipped', '391.00' ] );
$t_reset();
$job = $t_job( $t_send( $t_file( $chg ) ) );
$GLOBALS['wpdb']->put( 'products', [ 'id' => 11, 'price' => '391.00' ] );
$GLOBALS['wpdb']->put( 'products', [ 'id' => 17, 'title' => '長貨號（別人改的）' ] ); // hash 不含名稱：靠 was。
$GLOBALS['wpdb']->put( 'product_variants', [ 'id' => 122, 'stock_qty' => 1 ] );
$GLOBALS['wpdb']->put( 'products', [ 'id' => 16, 'status' => 'trash' ] );
[ $n, $by ] = $t_run( $job );
$t_ok( 'F5 排隊時被改過：寫到那一件時不寫', [ $by[2]['action'], $by[2]['errors'], $by[11]['errors'], $by[7]['action'], $n['updated'] ], [ 'failed', [ YSCartImportFileRunner::CHANGED ], [ YSCartImportFileRunner::CHANGED ], 'updated', 1 ] );
$t_has( 'F5b 庫存變了、被刪掉說得清楚', $by[3]['errors'][0] . $by[10]['errors'][0], '核准之後庫存變了（核准時 0，現在 1，可能有人下單）', '商品 #16 在核准之後被刪除了' );
$t_ok( 'F5c 沒有寫到', [ $GLOBALS['wpdb']->variant( 121 )['price'], $GLOBALS['wpdb']->variant( 122 )['stock_qty'], $GLOBALS['wpdb']->product( 17 )['title'] ], [ '500.00', '1', '長貨號（別人改的）' ] );
$t_reset();
$job = $t_job( $t_send( $cin = $t_file( $cap, [ 'format' => 'custom', 'mapping' => $map ] ) ) );
$GLOBALS['wpdb']->put( 'products', [ 'title' => '別人建的', 'slug' => 'x', 'sku' => 'cup' ] );
[ $n, $by ] = $t_run( $job );
$t_has( 'F6 新增的貨號在核准之後被用掉：不多建一件', $by[5]['action'] . $by[5]['errors'][0], 'failed', '核准之後，貨號「CUP」被商品 #', '用掉了，沒有寫入' );

// 結果分類照 yscart-products-import。
$t_reset();
YSCartImportRunner::$during = static function ( string $when, array $plan ): ?array {
	$do = [ 11 => 'partial', 13 => 'uncertain', 16 => 'throw', 17 => 'failed' ][ $plan['product_id'] ] ?? '';
	if ( 'before' !== $when || '' === $do ) {
		return null;
	}
	if ( 'throw' === $do ) {
		throw new RuntimeException( '連線斷了' );
	}
	return [ 'result' => $do, 'written' => 'partial' === $do ? [ 'update' ] : [], 'failed_step' => 'price', 'error' => "這一步沒有寫好（{$do}）", 'warnings' => [ '提醒' ], 'retry' => 'uncertain' === $do ? '先用 yscart-product-get 核對' : null ];
};
$job        = $t_job( $t_send( $t_file( $chg ) ) );
[ $n, $by ] = $t_run( $job );
$t_ok( 'F7 結果分類與說明跟 20 列版一樣，一件失敗不影響其他件', [ $by[2]['action'], $by[2]['written'], $by[2]['failed_step'], $by[2]['errors'], $by[7]['action'], $by[7]['warnings'], $by[11]['action'], $by[3]['action'], $n['partial'], $n['uncertain'], $n['failed'], $n['updated'] ], [ 'partial', [ 'update' ], 'price', [ '這一步沒有寫好（partial）' ], 'uncertain', [ '提醒', '先用 yscart-product-get 核對' ], 'failed', 'updated', 1, 2, 1, 1 ] );
$t_has( 'F7b 寫到一半丟例外：當成可能寫了，不重試', $by[10]['action'] . $by[10]['errors'][0], 'uncertain', '可能已經寫了一部分', '不要直接再匯入' );
$t_ok( 'F7c 沒寫好的（partial、uncertain、failed）only=errors 都列得出來', array_column( YSImportJobReport::get( [ 'job_id' => $job, 'only' => 'errors' ] )['rows'], 'row' ), [ 2, 7, 10, 11 ] );
$say = static function ( string $want, string $now, ?string $error ): array {
	$one = [ 'line' => 2, 'id' => 11, 'sku' => 'A', 'name' => 'A', 'notes' => [], 'row' => [ 'status' => $want ] ];
	$res = [ 'result' => null === $error ? 'updated' : 'partial', 'product_id' => 11, 'status' => $now, 'error' => $error, 'warnings' => [], 'written' => [ 'update' ], 'failed_step' => 'price' ];
	return ( new \ReflectionMethod( YSCartImportFileRunner::class, 'report' ) )->invoke( ( new \ReflectionClass( YSCartImportFileRunner::class ) )->newInstanceWithoutConstructor(), $one, $res )['warnings'];
};
$t_ok( 'F7d 要上架、中途失敗停在草稿：結果說現在是草稿；本來就要草稿、已經上架、沒有失敗的不說', [ $say( 'publish', 'draft', '改價格失敗' ), $say( 'draft', 'draft', '改價格失敗' ), $say( 'publish', 'publish', '改庫存失敗' ), $say( 'publish', 'publish', null ) ], [ [ '這件商品現在是草稿，還沒有改成「已發佈」。' ], [], [], [] ] );

// 鎖：跟 yscart-products-import 同一把。
$t_reset();
$job  = $t_job( $t_send( $t_file( $chg ) ) );
$lock = YSCartImportTools::lock_name();
$GLOBALS['wpdb']->locks[ $lock ] = 99;
YSLoopWorld::$queue              = [];
$t_ok( 'F8 批次上架正在跑：不做、不算失敗，60 秒後再試', [ YSCartImportFileRunner::run( $job ), count( YSCartImportRunner::$plans ), YSLoopWorld::$queue[0][0], YSLoopWorld::$queue[0][1], (int) round( YSLoopWorld::$queue[0][2] / 10 ) * 10, YSImportJobs::get( $job )['status'] ], [ false, 0, YSImportJobs::HOOK_RUN, [ $job, 0 ], 60, 'queued' ] );
unset( $GLOBALS['wpdb']->locks[ $lock ] );
$held = [];
YSCartImportRunner::$during = static function () use ( &$held, $lock ): ?array {
	$held[] = $GLOBALS['wpdb']->locks[ $lock ] ?? 0;
	return null;
};
$t_run( $job );
$t_ok( 'F8b 寫入時拿著同一把鎖，做完放掉', [ array_unique( $held ), isset( $GLOBALS['wpdb']->locks[ $lock ] ) ], [ [ 1 ], false ] );

// 取消、代理停用。
$t_reset();
$job = $t_job( $t_send( $t_file( $chg ) ) );
YSCartImportRunner::$during = static function ( string $when, array $plan ) use ( $job ): ?array {
	if ( 'after' === $when && 12 === $plan['product_id'] ) {
		YSImportJobReport::cancel( [ 'job_id' => $job ] );
	}
	return null;
};
[ $n, $by, $got ] = $t_run( $job );
$t_ok( 'F9 取消：後面的不寫，已經寫好的留著', [ $got['status'], $n['processed'], $n['updated'], $GLOBALS['wpdb']->product( 11 )['price'], $GLOBALS['wpdb']->product( 17 )['title'], count( YSCartImportRunner::$plans ) ], [ 'cancelled', 2, 2, '380.00', '長貨號', 2 ] );
$t_reset();
$job                 = $t_job( $t_send( $t_file( $chg ) ) );
YSLoopWorld::$agents = [ 3 => [ 'status' => 'revoked', 'user_id' => 7 ] ];
YSCartImportFileRunner::run( $job );
$t_ok( 'F10 代理停用：一件都不寫', [ YSImportJobs::get( $job )['status'], count( YSCartImportRunner::$plans ), $GLOBALS['wpdb']->product( 11 )['price'] ], [ 'cancelled', 0, '390.00' ] );
$t_reset();
$job               = $t_job( $t_send( $t_file( $chg ) ) );
YSMenuRouter::$ok  = false;
[ $n, $by ]        = $t_run( $job );
$t_has( 'F11 帳號看不到商品頁了：不寫', $n['updated'] . $n['failed'] . $by[2]['errors'][0], '05', '從檔案匯入商品' );

// 程序被砍掉：在第幾件、寫之前還是寫好之後。
$t_kill = static function ( array $input, int $line, string $when ) use ( $t_send, $t_job, $t_run ): array {
	$job  = $t_job( $t_send( $input ) );
	$snap = null;
	YSCartImportRunner::$during = static function ( string $at, array $plan ) use ( &$snap, $line, $when ): ?array {
		if ( $at === $when && $line === (int) $plan['index'] && null === $snap ) {
			$snap = [ $GLOBALS['wpdb']->jobs, $GLOBALS['wpdb']->db->query( 'SELECT MAX(id) FROM wp_ys_ec_products' )->fetchColumn() ];
			throw new Error( '程序被砍掉' );
		}
		return null;
	};
	// 替身的例外會被接住；把工作紀錄換回那一刻，等於程序停在那裡。後面的件在那次程序裡沒有做，商品也要是那一刻的樣子。
	$plans = 0;
	YSLoopWorld::$filters['ys_mcp_import_time_budget'] = 0;
	while ( null === $snap && ++$plans < 60 ) {
		YSCartImportFileRunner::run( $job );
	}
	YSLoopWorld::$filters['ys_mcp_import_time_budget'] = 100000;
	$GLOBALS['wpdb']->jobs                             = $snap[0];
	$GLOBALS['wpdb']->locks                            = [];
	YSCartImportRunner::$during                        = null;
	YSCartImportRunner::$plans                         = [];
	return $t_run( $job );
};
$t_reset();
$cin = $t_file( $cap, [ 'format' => 'custom', 'mapping' => $map ] );
[ $n, $by ] = $t_kill( $cin, 5, 'after' );
$t_ok( 'F12 新增到一半程序中斷（其實建好了）：不會多建一件', [ $GLOBALS['wpdb']->db->query( "SELECT COUNT(*) FROM wp_ys_ec_products WHERE sku = 'CUP'" )->fetchColumn(), $by[5]['action'], $by[5]['product_id'] > 17, $n['created'], count( YSCartImportRunner::$plans ) ], [ '1', 'uncertain', true, 1, 0 ] );
$t_has( 'F12b 說明', $by[5]['errors'][0], '程序中斷', '網站上有貨號「CUP」的商品 #', '不要再新增一次' );
$t_reset();
[ $n, $by ] = $t_kill( $t_file( $cap, [ 'format' => 'custom', 'mapping' => $map ] ), 2, 'before' );
$t_ok( 'F13 還沒建好就中斷：不重試，說可以再匯入，後面的照做', [ $by[2]['action'], $by[5]['action'], $GLOBALS['wpdb']->db->query( "SELECT COUNT(*) FROM wp_ys_ec_products WHERE sku = 'CAP'" )->fetchColumn() ], [ 'failed', 'created', '0' ] );
$t_has( 'F13b 說明', $by[2]['errors'][0], '網站上沒有貨號「CAP」的商品，沒有建立', '可以把這一件再匯入一次' );
$t_reset();
[ $n, $by ] = $t_kill( $t_file( $chg ), 2, 'after' );
$t_ok( 'F14 更新到一半中斷（寫好了）：當成可能寫了', [ $by[2]['action'], $by[3]['action'], count( array_filter( YSCartImportRunner::$plans, static fn( array $p ): bool => 11 === $p['product_id'] ) ) ], [ 'uncertain', 'updated', 0 ] );
$t_reset();
[ $n, $by ] = $t_kill( $t_file( $chg ), 2, 'before' );
$t_has( 'F15 更新還沒寫就中斷：說沒有寫入', $by[2]['action'] . $by[2]['errors'][0], 'failed', '網站上的內容還是原本的，沒有寫入' );

// 圖片：同步下載、跨段不重複下載。
$t_reset();
$imap = [ '品名' => 'title', '貨號' => 'sku', '價' => 'price', '圖' => 'image', '圖庫' => 'gallery' ];
$pics = [ [ '品名' => '相框', '貨號' => 'PIC', '價' => '10', '圖' => 'https://cdn.test/1.jpg', '圖庫' => 'https://cdn.test/2.jpg|https://cdn.test/3.jpg|https://cdn.test/4.jpg' ], [ '品名' => '壞圖', '貨號' => 'BAD', '價' => '10', '圖' => 'https://cdn.test/missing.jpg', '圖庫' => '' ], [ '品名' => '沒圖', '貨號' => 'NOPIC', '價' => '10', '圖' => '', '圖庫' => '' ] ];
$pin  = $t_file( $pics, [ 'format' => 'custom', 'mapping' => $imap ] );
[ $n, $by ] = $t_run( $t_job( $t_send( $pin ) ) );
$t_ok( 'F16 圖片下載失敗只影響那一件', [ $by[2]['action'], $by[3]['action'], $by[4]['action'], count( YSMediaUploader::$log ) ], [ 'created', 'failed', 'created', 5 ] );
$t_has( 'F16b 說明', $by[3]['errors'][0], '下載失敗' );
YSCartImportFilePlan::forget();
$t_ok( 'F16c 同一個檔案再匯入：下載過的圖片認得，不用改', YSCartImportFileTools::import_file( [ 'dry_run' => true ] + $pin )['estimate'], [ 'create' => 1, 'update' => 0, 'skip' => 2, 'error' => 0, 'price_changes' => 0, 'publish' => 0, 'stock_changes' => 0, 'zero_price' => 0 ] );
$t_reset();
YSMediaUploader::$ms = 1200;
$job = $t_job( $t_send( $t_file( array_slice( $pics, 0, 1 ), [ 'format' => 'custom', 'mapping' => $imap ] ) ) );
YSLoopWorld::$filters['ys_mcp_import_time_budget'] = 0;
$first = YSCartImportFileRunner::run( $job );
$part  = YSImportJobs::part( $job, 'c0' )[0]['row'];
$left  = count( array_filter( array_merge( [ $part['image'] ], $part['gallery'] ), 'is_string' ) );
$t_ok( 'F17 下載圖片把時間用完：這一件留到下一段，下載好的記下來', [ $first, YSImportJobs::part( $job, 's' )['cursor'], is_int( $part['image'] ), $left >= 1 && $left <= 2, count( YSMediaUploader::$log ), YSImportJobs::part( $job, 'w' )['inflight'] ], [ true, 0, true, true, 4 - $left, null ] );
[ $n, $by, $got, $runs ] = $t_run( $job );
$t_ok( 'F17b 接著做：每張只下載一次，商品建好', [ $by[2]['action'], count( YSMediaUploader::$log ), count( array_unique( YSMediaUploader::$log ) ), count( (array) json_decode( (string) $GLOBALS['wpdb']->product( (int) $by[2]['product_id'] )['gallery_urls'], true ) ) ], [ 'created', 4, 4, 3 ] );

// 時間預算：一段做不完就接著做，進度不重不漏。
$t_reset();
YSCartImportRunner::$ms = 30;
$job = $t_job( $t_send( $t_file( $big ) ) );
YSLoopWorld::$filters['ys_mcp_import_time_budget'] = 0.2;
[ $n, $by, $got, $runs ] = $t_run( $job );
$t_ok( 'F18 30 件切成好幾段，每件只寫一次', [ $n['created'], $runs > 3, count( YSCartImportRunner::$plans ), $got['status'] ], [ 30, true, 30, 'done' ] );

// 資料庫寫不進去。
$t_reset();
$job = $t_job( $t_send( $t_file( $chg ) ) );
$GLOBALS['wpdb']->fail_parts = [ 'w' ];
YSCartImportFileRunner::run( $job );
$t_ok( 'F19 進度寫不進資料庫：停下來，不往下寫', [ YSImportJobs::get( $job )['status'], count( YSCartImportRunner::$plans ) ], [ 'failed', 0 ] );
$t_has( 'F19b 說明', YSImportJobs::get( $job )['note'] ?? '', '進度寫不進資料庫', '已經寫好的會略過' );
$t_reset();
$GLOBALS['wpdb']->fail_parts = [ 'c0' ];
$t_has( 'F20 工作建不起來', $t_send( $t_file( $chg ) ), 'ys_mcp_import_job_write', '沒有建立工作' );
$t_reset();
$job = $t_job( $t_send( $t_file( $chg ) ) );
$GLOBALS['wpdb']->broken = true;
YSCartImportFileRunner::run( $job );
$GLOBALS['wpdb']->broken = false;
[ $n, $by ] = $t_run( $job );
$t_has( 'F21 讀不到商品資料：那一件標失敗，沒有寫', $by[2]['action'] . $by[2]['errors'][0], 'failed', '讀不到 YS CART 的資料' );

/* ───────────── I 特價期間、貨號、重複加規格、簡短描述、0 元、庫存 ───────────── */

$db   = $t_reset();
$map  = [ '品名' => 'title', '貨號' => 'sku', '父' => 'parent', '顏色' => 'attribute.顏色', '尺寸' => 'attribute.尺寸', '價' => 'price', '特價' => 'sale_price', '起' => 'sale_price_from', '迄' => 'sale_price_to', '量' => 'stock_qty', '重' => 'weight', '成本' => 'cost_price', '狀態' => 'status', '簡述' => 'short_description' ];
$z    = static fn( array $v ): array => array_replace( array_fill_keys( array_keys( $map ), '' ), $v );
$in   = [ 'format' => 'custom', 'mapping' => $map ];
$bk   = [ '父' => 'TEE', '貨號' => 'TEE-K-M', '顏色' => '黑', '尺寸' => 'M', '價' => '530', '特價' => '100', '起' => '2027-02-01', '迄' => '2027-02-10', '量' => '8', '重' => '0.5', '成本' => '60' ];
$full = [ 'attributes' => [ '顏色' => '黑', '尺寸' => 'M' ], 'sku' => 'TEE-K-M', 'price' => '530', 'sale_price' => '100', 'sale_price_from' => '2027-02-01', 'sale_price_to' => '2027-02-10', 'cost_price' => '60', 'stock_qty' => 8, 'weight' => '0.5' ];
$sort = static function ( array $v ): array {
	ksort( $v );
	return $v;
};

// 新規格的特價期間、重量、成本：跟規格一起送，不留到下一次。
$p = $t_plan( [ $z( $bk ), $z( [ '貨號' => 'CAP', '品名' => '帽子', '價' => '300' ] ), $z( [ '父' => 'CAP', '貨號' => 'CAP-K' ] + $bk ) ], $in );
$t_ok( 'I1 既有商品加規格、新增多規格：期間、重量、成本一起', [ $sort( $p['by'][2]['row']['variant_changes']['add'][0] ), $sort( $p['by'][3]['row']['variants'][0] ) ], [ $sort( $full ), $sort( [ 'sku' => 'CAP-K' ] + $full ) ] );
$t_has( 'I1b 看得到期間、重量、成本，沒有「再匯入一次」的提醒', implode( '', $p['by'][2]['changes'] ) . '｜' . implode( '', $p['by'][2]['notes'] ), '新增規格：黑 / M（售價 530、特價 100（2027-02-01 ～ 2027-02-10）、庫存 8、貨號 TEE-K-M、重量 0.5、成本 60）｜' );
$t_ok( 'I1c 沒有別的提醒', $p['by'][2]['notes'], [] );
$rows = new ReflectionMethod( YSCartProductTools::class, 'new_variant_rows' );
PHP_VERSION_ID < 80100 && $rows->setAccessible( true );
$form = $rows->invoke( null, [ [ 'name' => '顏色', 'values' => [ '黑', '白' ] ], [ 'name' => '尺寸', 'values' => [ 'M' ] ] ], [ $full, [ 'attributes' => [ '顏色' => '白', '尺寸' => 'M' ], 'price' => '9' ] ], [], 3, 0 );
$t_ok( 'I2 送進後台表單的欄位：第一次存檔就帶期間', array_intersect_key( $form['fields'], array_flip( [ 'variants[3][sale_price]', 'variants[3][sale_price_from]', 'variants[3][sale_price_to]', 'variants[3][weight]', 'variants[3][cost_price]' ] ) ), [ 'variants[3][sale_price]' => '100', 'variants[3][sale_price_from]' => '2027-02-01', 'variants[3][sale_price_to]' => '2027-02-10', 'variants[3][weight]' => '0.5', 'variants[3][cost_price]' => '60' ] );
$t_ok( 'I2b 沒有給的不碰（沒開成本功能的後台沒有那一欄）', array_filter( array_keys( $form['fields'] ), static fn( string $k ): bool => 1 === preg_match( '/^variants\[4\]\[(sale_price_from|sale_price_to|weight|cost_price)\]$/', $k ) ), [] );
[ $n, $by ] = $t_run( $t_job( $t_send( $t_file( [ $z( $bk ) ], $in ) ) ) );
$new        = $db->db->query( "SELECT * FROM wp_ys_ec_product_variants WHERE sku = 'TEE-K-M'" )->fetch( PDO::FETCH_ASSOC );
$t_ok( 'I3 寫好，同一個檔案再匯入沒有要改的', [ $n['updated'], $new['sale_price_from'], $new['weight'], $t_plan( [ $z( $bk ) ], $in )['counts']['skip'] ], [ 1, '2027-02-01 00:00:00', '0.5', 1 ] );

// 貨號。
$t_reset();
$p = $t_plan( [ $z( [ '貨號' => 'TEE-R-M', '品名' => '紅M', '價' => '1' ] ), $z( [ '貨號' => 'tee-b-l', '品名' => '藍L', '價' => '1' ] ), $z( [ '貨號' => 'ＢＡＧ－１', '品名' => '全形', '價' => '1' ] ), $z( [ '貨號' => 'GONE', '品名' => '垃圾桶裡的可以用', '價' => '1' ] ), $z( [ '貨號' => 'ｂｏｘ-9', '品名' => '全形但網站上沒有', '價' => '1' ] ) ], $in );
$t_has( 'I4 貨號是別件規格的：不當成新商品，說怎麼改', $t_why( $p['by'][2] ), 'error', '貨號「TEE-R-M」是商品 #12「上衣」的規格「紅 / M」的貨號，不是新商品', '請加一欄「父商品」對到 parent，這一列填 id:12', 'variant_sku' );
$t_has( 'I4b 停用的規格也算（不分大小寫）', $t_why( $p['by'][3] ), 'error', '商品 #12「上衣」的規格「藍 / L」（已停用）的貨號' );
$t_has( 'I4c 全形的貨號：說網站上的寫法', $t_why( $p['by'][4] ), 'error', '貨號「ＢＡＧ－１」是全形字，網站上的寫法是「BAG-1」（商品 #11「帆布袋」）' );
$t_ok( 'I4d 垃圾桶裡的、網站上沒有的可以新增', [ $p['by'][5]['action'], $p['by'][6]['action'] ], [ 'create', 'create' ] );
$t_ok( 'I4e 照說明改（父商品填 id:12）就對得到那個規格', $t_plan( [ $z( [ '父' => 'id:12', '貨號' => 'TEE-R-M', '價' => '501' ] ) ], $in )['by'][2]['row']['variant_changes'], [ 'update' => [ [ 'variant_id' => 121, 'price' => '501', 'expected_price' => '500.00' ] ] ] );
$one = [ 'ID' => '', '商品名稱' => '新的', 'SKU' => 'TEE-R-M', '類型' => 'simple', '狀態' => 'draft', '售價' => '9' ];
$t_has( 'I4f 後台匯出檔的說法：填 ID 與規格 ID', $t_why( $t_plan( [ $one ] )['by'][2] ), '請在「ID」填 12、「規格ID」填 121' );
$p = $t_plan( [ $z( [ '貨號' => 'TEE-R-M' ] + $bk ), $z( [ '父' => 'TEE', '貨號' => 'BAG-1', '顏色' => '白', '尺寸' => 'M', '價' => '1' ] ) ], $in );
$t_ok( 'I5 新規格的貨號是自己另一個規格的：對不起來就不寫', $p['by'][2]['action'], 'error' );
$p = $t_plan( [ $z( [ '貨號' => 'BAG-1' ] + $bk ) ], $in );
$t_has( 'I5b 新規格的貨號是別件商品的', $t_why( $p['by'][2] ), 'error', '規格「黑 / M」的貨號「BAG-1」已經是商品 #11「帆布袋」的貨號，請換一個' );
$p = $t_plan( [ $z( [ '貨號' => 'SUB-1' ] + $bk ) ], $in );
$t_has( 'I5c 新規格的貨號是別件規格的', $t_why( $p['by'][2] ), 'error', '已經是商品 #15「月訂咖啡」的規格「每月一包」的貨號' );
$t_ok( 'I5d 跟自己這件商品的貨號一樣可以', $t_plan( [ $z( [ '貨號' => 'TEE' ] + $bk ) ], $in )['by'][2]['action'], 'update' );
$p = $t_plan( [ $z( [ '貨號' => 'A', '品名' => 'A', '價' => '1' ] ), $z( [ '父' => 'A', '貨號' => 'SAME', '顏色' => '紅', '價' => '1' ] ), $z( [ '貨號' => 'B', '品名' => 'B', '價' => '1' ] ), $z( [ '父' => 'B', '貨號' => 'same', '顏色' => '紅', '價' => '1' ] ), $z( [ '貨號' => 'SAME', '品名' => 'C', '價' => '1' ] ) ], array_replace( $in, [ 'mapping' => array_diff_key( $map, [ '尺寸' => 1 ] ) ] ) );
$t_ok( 'I6 同一個檔案裡新的規格、新的商品貨號一樣：只有第一個算', [ $p['by'][2]['action'], $p['by'][4]['action'], $p['by'][6]['action'] ], [ 'create', 'error', 'error' ] );
$t_has( 'I6b 說跟第幾行一樣', $t_why( $p['by'][4] ) . $t_why( $p['by'][6] ), '規格「紅」的貨號「same」跟第 2 行用一樣的貨號', '貨號「SAME」跟第 2 行用一樣的貨號' );
$two = [ $z( $bk ), $z( [ '貨號' => 'tee-k-m', '尺寸' => 'L' ] + $bk ) ];
$t_has( 'I6c 同一件商品的兩個新規格貨號一樣', $t_why( $t_plan( $two, $in )['by'][2] ), 'error', '同一件商品有兩個規格用一樣的貨號' );
$t_has( 'I6d 同一個新規格寫了兩行', $t_why( $t_plan( [ $z( $bk ), $z( [ '貨號' => 'X' ] + $bk ) ], $in )['by'][2] ), 'error', '新規格「黑 / M」在檔案裡有兩行' );
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ 'SKU' => 'TEE-R-M' ], '17' => [ 'SKU' => 'BAG-9' ], '16' => [ 'SKU' => 'bag-9' ], 'v122' => [ '規格SKU' => 'BAG-1' ] ] ) );
$t_ok( 'I7 改貨號改成別件在用的：照寫、提醒', [ $p['by'][2]['action'], $p['by'][2]['marks'], $p['by'][11]['marks'], $p['marks']['same_sku'] ?? [] ], [ 'update', [ 'same_sku' ], [ 'same_sku' ], [ 2, 3, 11 ] ] );
$t_has( 'I7b 說跟哪一件一樣', implode( '', array_merge( $p['by'][2]['notes'], $p['by'][3]['notes'], $p['by'][11]['notes'] ) ), '貨號改成「TEE-R-M」跟商品 #12「上衣」的規格「紅 / M」的貨號一樣', '規格 #122 的貨號改成「BAG-1」跟商品 #11「帆布袋」的貨號一樣', '貨號改成「BAG-9」跟第 10 行用一樣的貨號' );
$db   = $t_reset();
$many = [];
for ( $i = 1; $i <= 100; $i++ ) {
	$many[] = $z( [ '貨號' => "NEW-{$i}", '品名' => "新{$i}", '價' => '1' ] );
}
$db->seen = [];
$t_plan( $many, $in );
$t_ok( 'I8 規格的貨號一次查完，不是一件一件查', count( array_filter( $db->seen, static fn( string $q ): bool => false !== strpos( $q, 'ys_ec_product_variants' ) && false !== strpos( $q, 'sku IN' ) ) ), 1 );
$job = $t_job( $t_send( $t_file( [ $z( [ '貨號' => 'NEW-1', '品名' => '新', '價' => '1' ] ), $z( [ '貨號' => 'TEE-K-M' ] + $bk ) ], $in ) ) );
$db->put( 'product_variants', [ 'product_id' => 15, 'label' => '兩包', 'sku' => 'new-1', 'price' => '1.00' ] );
$db->put( 'products', [ 'title' => '搶先的', 'slug' => 'first', 'sku' => 'TEE-K-M' ] );
[ $n, $by ] = $t_run( $job );
$t_ok( 'I9 核准之後貨號被用掉：都不寫', [ $n['failed'], count( YSCartImportRunner::$plans ) ], [ 2, 0 ] );
$t_has( 'I9b 說被哪一件用掉', $by[2]['errors'][0] . $by[3]['errors'][0], '核准之後，貨號「NEW-1」被商品 #15「月訂咖啡」的規格「兩包」用掉了，沒有寫入', '核准之後，規格「黑 / M」的貨號「TEE-K-M」被商品', '「搶先的」用掉了' );

// 加規格不會加兩次。
$db    = $t_reset();
$black = static fn(): int => (int) $db->db->query( "SELECT COUNT(*) FROM wp_ys_ec_product_variants WHERE product_id = 12 AND attributes LIKE '%黑%'" )->fetchColumn();
$mix   = [ $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '價' => '505' ] ), $z( $bk ) ];
$job   = $t_job( $t_send( $t_file( $mix, $in ) ) );
$db->put( 'product_variants', [ 'product_id' => 12, 'attributes' => json_encode( [ '尺寸' => 'M ', '顏色' => '黑' ], JSON_UNESCAPED_UNICODE ), 'label' => '別人加的', 'sku' => 'OTHER', 'price' => '1.00' ] );
[ $n, $by ] = $t_run( $job );
$t_ok( 'I10 核准之後別人加了同一個規格（順序、空白不同也認得）：不再加，同一件的改價也不寫', [ $n['failed'], $black(), $db->variant( 121 )['price'] ], [ 1, 1, '500.00' ] );
$t_has( 'I10b 說是哪個規格', $by[2]['errors'][0], '核准之後已經有人加了這個規格：#', '「別人加的」', '沒有寫入' );
$db  = $t_reset();
$job = $t_job( $t_send( $t_file( $mix, $in ) ) );
$two = $t_job( $t_send( $t_file( $mix, $in ) ) );
[ $n ]      = $t_run( $job );
[ $m, $by ] = $t_run( $two );
$t_ok( 'I11 同一份檔案送了兩個工作：規格只加一次', [ $n['updated'], $m['failed'], $black() ], [ 1, 1, 1 ] );
$db  = $t_reset();
$job = $t_job( $t_send( $t_file( $mix, $in ) ) );
$cut = [ 'base' => 0, 'inflight' => 0, 'attempts' => 1, 'done' => [] ]; // 寫第一件的時候程序被砍掉。
$db->put( 'product_variants', [ 'product_id' => 12, 'attributes' => json_encode( [ '顏色' => '黑', '尺寸' => 'M' ], JSON_UNESCAPED_UNICODE ), 'label' => '黑 / M', 'sku' => 'TEE-K-M', 'price' => '530.00' ] );
YSImportJobs::set_part( $job, 'w', $cut );
[ $n, $by ] = $t_run( $job );
$t_ok( 'I12 中斷：規格已經在網站上，不再加', [ $by[2]['action'], $black(), count( YSCartImportRunner::$plans ) ], [ 'uncertain', 1, 0 ] );
$t_has( 'I12b 說是哪個規格、請先確認，不說沒有寫入', $by[2]['errors'][0], '網站上已經有要新增的規格 #', '「黑 / M」', '請先用 yscart-product-get 確認' );
$t_ok( 'I12c 沒有說「沒有寫入」', false === strpos( $by[2]['errors'][0], '沒有寫入' ) );
$db  = $t_reset();
$job = $t_job( $t_send( $t_file( $mix, $in ) ) );
YSImportJobs::set_part( $job, 'w', $cut );
[ $n, $by ] = $t_run( $job );
$t_has( 'I12d 中斷、規格還沒加：沒有寫入，可以再匯入', $by[2]['action'] . $by[2]['errors'][0], 'failed', '沒有寫入。可以把這一件再匯入一次' );

// 簡短描述：存檔的時候 HTML 不能不見。
$short = YSCartShortDescription::class;
$html  = '<ul><li>有機</li><li>無糖</li></ul><a href="https://shop.test/a">看更多</a>';
$text  = '有機無糖看更多';
$db    = $t_reset();
$t_try = static function ( ?string $before, string $stored, array $sent = [] ) use ( $short ): array {
	$db = $GLOBALS['wpdb'];
	$db->put( 'products', [ 'id' => 11, 'short_description' => $before ] );
	$old = null === $before ? null : (object) $db->product( 11 );
	$db->put( 'products', [ 'id' => 11, 'short_description' => $stored ] );
	return [ $short::keep( 11, $old, $sent ), $db->product( 11 )['short_description'] ];
};
$t_ok( 'I13 沒有要改、HTML 被拿掉：寫回原文', $t_try( $html, $text ), [ '', $html ] );
$t_ok( 'I13b 沒有變：不動', $t_try( $html, $html ), [ '', $html ] );
$t_ok( 'I13c 原文有會被過濾的標籤，也照原文寫回', $t_try( $html . '<input>', $text ), [ '', $html . '<input>' ] );
$other = $t_try( $html, '別人剛改的' );
$t_ok( 'I13d 存檔的時候別人改了內容：不蓋掉', $other[1], '別人剛改的' );
$t_has( 'I13e 但要說', $other[0], '可能有人同時在改', '沒有動', '系統日誌' );
$t_ok( 'I13f 不叫人直接貼回去（會蓋掉別人剛寫的），先確認別人改的還要不要', [ strpos( $other[0], '請到後台把它貼回去' ), false !== strpos( $other[0], '先確認' ) ], [ false, true ] );
$t_ok( 'I14 要改、新內容有 HTML：寫成過濾後的內容', $t_try( null, $text, [ 'short_description' => $html . '<input>' ] ), [ '', $html ] );
$t_ok( 'I14b 要改、新內容是純文字：照表單存的，不動', $t_try( $html, "第一行\n第二行", [ 'short_description' => "第一行\r\n第二行" ] ), [ '', "第一行\n第二行" ] );
$t_ok( 'I14c 要改、存的是別的內容：不動，交給讀回比對說明', $t_try( $html, '完全不同', [ 'short_description' => $html ] ), [ '', '完全不同' ] );
YSProduct::$update = static fn(): bool => false;
$bad               = $t_try( $html, $text );
$t_has( 'I15 寫不回去：要說，不能當成功', $bad[0], '拿掉了簡短描述的格式', '格式沒有寫回去', 'YS CART 拒絕了這次寫入', '系統日誌' );
YSProduct::$update = static fn(): bool => true;
$t_has( 'I15b 說寫好了、讀回卻不是：也要說', $t_try( $html, $text )[0], '讀回的內容跟要寫的不同' );
YSProduct::$update = null;
$t_ok( 'I16 檔案裡的內容過濾後跟網站上一樣：不算修改', [ $short::same( $html . '<input>', $html ), $short::same( "a\r\nb", "a\nb" ), $short::same( $html, $text ), $short::same( 'A & B', 'A & B' ) ], [ true, true, false, true ] );
$db->put( 'products', [ 'id' => 11, 'short_description' => '<table><tr><td>甲</td></tr></table>' ] );
$t_ok( 'I16b 自己的表格每次匯入都一樣的內容：第二次沒有要改的', $t_plan( [ $z( [ '貨號' => 'BAG-1', '簡述' => '<table><tr><td>甲<input></td></tr></table>' ] ) ], $in )['counts']['skip'], 1 );
$back = YSCartDescriptionReadback::apply( [ 'verified' => false, 'differs' => [ 'short_description', 'title' ], 'stored' => [ 'title' => 'x' ] ], 11, [ 'short_description' => '<table><tr><td>甲</td></tr></table>', 'title' => 'y' ] );
$t_ok( 'I16c 讀回比對看資料庫，不看表單顯示的純文字', [ $back['differs'], $back['verified'] ], [ [ 'title' ], false ] );

// 會變成 0 元。
$db   = $t_reset();
$pub  = $z( [ '狀態' => '已發佈' ] );
$free = [
	array_replace( $pub, [ '貨號' => 'BAG-1', '價' => '0', '特價' => '' ] ),                              // 特價 350 還在：不是 0 元。
	array_replace( $pub, [ '貨號' => '4712345678901', '價' => '0' ] ),                                    // 50 → 0。
	array_replace( $pub, [ '貨號' => 'F1', '品名' => '新的 0 元', '價' => '0' ] ),
	array_replace( $pub, [ '貨號' => 'F2', '品名' => '特價 0 等於沒有特價', '價' => '10', '特價' => '0' ] ),
	array_replace( $pub, [ '貨號' => 'F3', '品名' => '沒有售價' ] ),
	array_replace( $pub, [ '貨號' => 'F4', '品名' => '多規格' ] ),
	$z( [ '父' => 'F4', '顏色' => '紅', '尺寸' => 'M', '價' => '0' ] ),
	$z( [ '父' => 'F4', '顏色' => '藍', '尺寸' => 'M', '價' => '5' ] ),
	$z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '價' => '0' ] ),
	$z( [ '父' => 'TEE', '顏色' => '綠', '尺寸' => 'M', '價' => '0' ] ),
	array_replace( $pub, [ '貨號' => '00123', '價' => '90', '特價' => '' ] ),
];
$p = $t_plan( $free, $in );
$t_ok( 'I17 會變成 0 元的是哪幾行（售價 0 但還有特價的不合格：特價比售價高）', [ $p['marks']['free'], $p['by'][2]['action'] ], [ [ 3, 4, 7, 10 ], 'error' ] );
$t_has( 'I17b 逐件說是哪個規格', implode( '｜', array_merge( $p['by'][3]['notes'], $p['by'][7]['notes'], $p['by'][10]['notes'] ) ), '會變成 0 元，顧客不用付錢就能買。', '｜規格「紅 / M」會變成 0 元', '規格「紅 / M」「綠 / M」會變成 0 元' );
$t_ok( 'I17c 已發佈但沒有售價：存成草稿，不算會上架', [ $p['by'][6]['row']['status'], $p['by'][6]['publish'], $p['marks']['unpriced'] ], [ 'draft', false, [ 6 ] ] );
$t_has( 'I17d 提醒、寫出不管理庫存', implode( '', array_merge( $p['by'][6]['notes'], $p['by'][6]['changes'] ) ), '沒有售價，先存成草稿', '庫存：不管理（不限數量）' );
$fin  = $t_file( $free, $in );
$dry  = YSCartImportFileTools::import_file( [ 'dry_run' => true ] + $fin );
$card = YSCartImportFileTools::approval_preview( $fin );
$t_ok( 'I18 dry_run 的 warnings 與件數', [ $dry['estimate']['zero_price'], $dry['warnings'][0] ], [ 4, '會變成 0 元 4 件（第 3、4、7、10 行）。寫完之後顧客不用付錢就能買。' ] );
$at = array_column( $card['rows'], null, 'label' );
$t_ok( 'I18b 核准單：紅色、放在「會改價格」前面', [ $at['會變成 0 元']['value'], $at['會變成 0 元']['tone'], array_search( '會變成 0 元', array_column( $card['rows'], 'label' ), true ) + 1 === array_search( '會改價格', array_column( $card['rows'], 'label' ), true ) ], [ '4 件（第 3、4、7、10 行）。寫完之後顧客不用付錢就能買。', 'danger', true ] );
$t_has( 'I18c 摘要也有；前幾件的提醒跟改前 → 改後放在一起', $card['summary'] . json_encode( $card['rows'], JSON_UNESCAPED_UNICODE ), '會變成 0 元 4 件', '售價：50 → 0\\n※ 會變成 0 元，顧客不用付錢就能買。', '"label":"沒有售價，先存成草稿","value":"1 件（第 6 行）' );
$db->put( 'products', [ 'id' => 17, 'price' => '0.00' ] );
$db->put( 'product_variants', [ 'id' => 121, 'price' => '0.00' ] );
$db->put( 'products', [ 'id' => 11, 'price' => '390.00', 'sale_price' => null ] );
$p = $t_plan( [ $z( [ '貨號' => '4712345678901', '重' => '1' ] ), $z( [ '貨號' => 'BAG-1', '特價' => '0', '重' => '2' ] ), $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '重' => '3' ] ) ], $in );
$t_ok( 'I19 本來就是 0 元、特價填 0：不列', [ $p['counts']['update'], $p['marks'] ], [ 3, [] ] );
$db->put( 'products', [ 'id' => 11, 'sale_price' => '350.00' ] );
$many = [];
for ( $i = 1; $i <= 33; $i++ ) {
	$many[] = $z( [ '貨號' => "Z{$i}", '品名' => "Z{$i}", '價' => '0' ] );
}
$card = YSCartImportFileTools::approval_preview( $t_file( $many, $in ) );
$t_has( 'I20 行號最多 30 個，其餘說等幾件；摘要不會太長', array_column( $card['rows'], null, 'label' )['會變成 0 元']['value'], '33 件（第 2、3、', '、31 行等 33 件）' );
$t_ok( 'I20b 摘要不超過 200 字', mb_strlen( $card['summary'] ) <= 200 );

// 程式出錯：原文只寫進 PHP 錯誤紀錄。
$db  = $t_reset();
$log = $t_dir . '/php.log';
$ini = ini_set( 'error_log', $log );
YSCartImportRunner::$during = static function (): ?array {
	throw new Error( '在 /var/www/secret/x.php 出錯' );
};
[ $n, $by ] = $t_run( $t_job( $t_send( $t_file( $t_edit( $t_export(), [ '11' => [ '售價' => '380' ] ] ) ) ) ) );
ini_set( 'error_log', (string) $ini );
$t_ok( 'I21 寫入時出錯：結果裡沒有主機路徑，PHP 錯誤紀錄裡有', [ $by[2]['action'], false === strpos( json_encode( $by[2], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), '/var/www' ), false !== strpos( (string) file_get_contents( $log ), '/var/www/secret/x.php' ) ], [ 'uncertain', true, true ] );

// 網站沒有開成本功能。
$t_reset();
YSCostService::$on = false;
$p = $t_plan( [ $z( $bk ), $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '價' => '505', '成本' => '9' ] ) ], $in );
$t_ok( 'I22 成本那一欄當成沒有匯入，其他照寫', [ $p['by'][2]['action'], isset( $p['by'][2]['row']['variant_changes']['add'][0]['cost_price'] ), isset( $p['by'][2]['row']['variant_changes']['update'][0]['cost_price'] ), $p['by'][2]['row']['variant_changes']['update'][0]['price'], in_array( '成本', $p['columns']['ignored'], true ), isset( $p['columns']['used']['成本'] ) ], [ 'update', false, false, '505', true, false ] );
$t_has( 'I22b 說明', implode( '', $p['warnings'] ), '網站沒有開成本功能，「成本」這一欄沒有匯入' );

// 預覽名額只算真的會寫的，最多檢查 60 件。
$t_reset();
YSAdminRestAuth::$locked = [ 11, 13 ];
$some = [];
for ( $i = 1; $i <= 25; $i++ ) {
	$some[] = $z( [ '貨號' => "OK{$i}", '品名' => "好{$i}", '價' => '5' ] );
}
$p = $t_plan( array_merge( [ $z( [ '貨號' => 'BAG-1', '價' => '391' ] ), $z( [ '貨號' => '00123', '價' => '9' ] ) ], $some ), $in );
$t_ok( 'I23 前面兩件不合格：還是列出 20 件', [ $p['counts']['error'], count( array_filter( $p['items'], static fn( array $i ): bool => 'create' === $i['action'] && [] !== $i['changes'] ) ) ], [ 2, 20 ] );
YSAdminRestAuth::$locked = range( 100, 300 );
$lock = [];
for ( $i = 100; $i < 180; $i++ ) {
	$db = $GLOBALS['wpdb'];
	$db->put( 'products', [ 'id' => $i, 'title' => "鎖{$i}", 'slug' => "k{$i}", 'sku' => "K{$i}", 'status' => 'publish', 'price' => '1.00' ] );
	$lock[] = $z( [ '貨號' => "K{$i}", '價' => '2' ] );
}
$t_ok( 'I23b 一直不合格：檢查 60 件就停', $t_plan( $lock, $in )['counts']['error'], 60 );
YSAdminRestAuth::$locked = [];

// 原封不動匯回的特殊狀態、特價期間有寫到幾點、同一件商品兩列庫存不同。
$db = $t_reset();
$db->put( 'products', [ 'id' => 11, 'status' => 'archived' ] );
$db->put( 'products', [ 'id' => 17, 'status' => 'active', 'type' => 'gift' ] );
$t_ok( 'I24 YS CART 自己的狀態、類型原封不動匯回：沒有要改的', $t_plan( $t_export() )['counts'], [ 'create' => 0, 'update' => 0, 'skip' => 7, 'error' => 0, 'price' => 0, 'publish' => 0, 'stock' => 0 ] );
$db = $t_reset();
$db->put( 'products', [ 'id' => 11, 'sale_price_from' => '2026-10-01 10:00:00' ] );
$db->put( 'product_variants', [ 'id' => 121, 'sale_price' => '1.00', 'sale_price_to' => '2026-12-31 18:00:00' ] );
$db->put( 'product_variants', [ 'id' => 124, 'sale_price_to' => '2026-12-31 18:00:00' ] );
$p   = $t_plan( $t_edit( $t_export(), [ '11' => [ '重量' => '1' ], '12' => [ '商品名稱' => '上衣二' ], '17' => [ '重量' => '1' ] ] ) );
$has = static fn( array $item ): bool => false !== strpos( implode( '', $item['notes'] ), '這件商品的特價期間有設定到幾點，存檔後會變成整天' );
$t_ok( 'I25 特價期間有寫到幾點：要經過商品表單的才提醒', [ $has( $p['by'][2] ), $has( $p['by'][3] ), $has( $p['by'][11] ), $has( $t_plan( $t_edit( $t_export(), [ '11' => [ '售價' => '391' ] ] ) )['by'][2] ) ], [ true, true, false, false ] );
$db = $t_reset();
$tw = array_values( array_filter( $t_export(), static fn( array $r ): bool => '11' === $r['ID'] ) );
$p  = $t_plan( [ $tw[0], array_replace( $tw[0], [ '庫存數量' => '21' ] ) ] );
$t_has( 'I26 同一件商品兩列、庫存不同：不合格，說兩行各是多少', $t_why( $p['by'][2] ), 'error', '「庫存」第 2 行是「20」、第 3 行是「21」' );
$db->put( 'product_variants', [ 'id' => 122, 'price' => '', 'sale_price' => '90.00' ] );
$t_ok( 'I27 規格沒有售價、清掉特價：YS CART 會用 0 元賣', $t_plan( [ $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'L' ] ) ], $in + [ 'empty_cells' => 'clear' ] )['marks']['free'] ?? [], [ 2 ] );

// 自己的表格：特價填跟售價一樣的，當成沒有特價。
$db   = $t_reset();
$same = [ '起' => '2027-02-01', '迄' => '2027-02-10' ];
$p    = $t_plan(
	[
		$z( [ '貨號' => 'S1', '品名' => '沒有特價', '價' => '1,250', '特價' => 'NT$1250.00' ] + $same ),
		$z( [ '貨號' => 'S2', '品名' => '多規格', '價' => '300', '特價' => '300' ] ),
		$z( [ '父' => 'S2', '貨號' => 'S2-A', '顏色' => '紅', '特價' => '300' ] + $same ), // 沒有自己的售價：跟商品的比。
		$z( [ '父' => 'S2', '貨號' => 'S2-B', '顏色' => '藍', '價' => '310', '特價' => '300' ] + $same ),
		$z( [ '貨號' => 'BAG-1', '價' => '390', '特價' => '390' ] + $same ),
		$z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '價' => '505', '特價' => '505' ] ),
		$z( [ '父' => 'TEE', '貨號' => 'TEE-K-M', '顏色' => '黑', '尺寸' => 'M', '價' => '530', '特價' => '530' ] + $same ),
		$z( [ '貨號' => '4712345678901', '特價' => '50' ] ), // 檔案沒有售價：跟網站上的 50 比；網站上本來就沒有特價。
	],
	array_replace( $in, [ 'mapping' => $map ] )
);
$none = static fn( array $row ): array => array_intersect_key( $row, [ 'price' => 1, 'sale_price' => 1, 'sale_price_from' => 1, 'sale_price_to' => 1 ] );
$t_ok( 'I28 新增：不寫特價，也不寫期間', [ $none( $p['by'][2]['row'] ), $none( $p['by'][3]['row'] ), $none( $p['by'][3]['row']['variants'][0] ), $none( $p['by'][3]['row']['variants'][1] ) ], [ [ 'price' => '1250' ], [ 'price' => '300' ], [], [ 'price' => '310', 'sale_price' => '300', 'sale_price_from' => '2027-02-01', 'sale_price_to' => '2027-02-10' ] ] );
$t_ok( 'I28b 更新：網站上原本的特價清掉，檔案裡的期間不寫', [ $none( $p['by'][6]['row'] ), $p['by'][6]['price'], $p['by'][6]['changes'][0] ], [ [ 'sale_price' => null, 'sale_price_from' => null, 'sale_price_to' => null ], true, '特價：350 → （空白）' ] );
$t_ok( 'I28c 規格：改既有的、加新的都一樣', [ $none( $p['by'][7]['row']['variant_changes']['update'][0] ), $none( $p['by'][7]['row']['variant_changes']['add'][0] ) ], [ [ 'price' => '505' ], [ 'price' => '530' ] ] );
$t_ok( 'I28d 檔案沒有售價：跟網站上的比；網站上本來就沒有特價就沒有要改的', [ $p['by'][9]['action'], $p['marks'] ], [ 'skip', [ 'same_sale' => [ 2, 3, 6, 7, 9 ] ] ] );
$db->put( 'products', [ 'id' => 11, 'sale_price_from' => '2026-10-01 00:00:00', 'sale_price_to' => '2027-01-31 23:59:59' ] );
$db->put( 'product_variants', [ 'id' => 121, 'sale_price' => '450.00', 'sale_price_to' => '2027-01-31 23:59:59' ] );
$old  = [ $z( [ '貨號' => 'BAG-1', '特價' => '390' ] ), $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '特價' => '500' ] ) ];
$fin  = $t_file( $old, $in );
$dry  = YSCartImportFileTools::import_file( [ 'dry_run' => true ] + $fin );
$card = json_encode( YSCartImportFileTools::approval_preview( $fin )['rows'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$t_ok( 'I29 dry_run 說有幾件這樣處理', $dry['warnings'][0], '特價跟售價一樣，當成沒有特價 2 件（第 2、3 行）。網站上原本有特價的會清掉，特價期間也一起清掉。' );
$t_has( 'I29b 核准單看得到特價、期間都會清掉', $card, '特價：350 → （空白）\\n特價開始：2026-10-01 → （空白）\\n特價結束：2027-01-31 → （空白）', '規格『紅 / M』特價：450 → （空白）\\n規格『紅 / M』特價結束：2027-01-31 → （空白）', '"label":"特價跟售價一樣，當成沒有特價"' );
[ $n ] = $t_run( $t_job( $t_send( $fin ) ) );
$bag   = $db->product( 11 );
$red   = $db->variant( 121 );
$t_ok( 'I29c 寫好：沒有特價，也沒有留下期間；再匯入一次沒有要改的', [ $n['updated'], [ $bag['price'], $bag['sale_price'], $bag['sale_price_from'], $bag['sale_price_to'] ], [ $red['price'], $red['sale_price'], $red['sale_price_to'] ], $t_plan( $old, $in )['counts']['skip'] ], [ 2, [ '390.00', null, null, null ], [ '500.00', null, null ], 2 ] );
$db = $t_reset();
$t_ok( 'I30 特價 0 一樣處理：期間也不留下', [ $none( $t_plan( [ $z( [ '貨號' => 'BAG-1', '特價' => '0' ] + $same ) ], $in )['by'][2]['row'] ), $none( $t_plan( [ $z( [ '貨號' => 'S9', '品名' => 'S9', '價' => '5', '特價' => '0' ] + $same ) ], $in )['by'][2]['row'] ) ], [ [ 'sale_price' => null, 'sale_price_from' => null, 'sale_price_to' => null ], [ 'price' => '5' ] ] );
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '特價' => '390' ], 'v121' => [ '規格特價' => '500' ] ] ) );
$t_ok( 'I31 後台匯出檔照檔案寫', [ $p['by'][2]['row']['sale_price'], $p['by'][3]['row']['variant_changes']['update'][0]['sale_price'], $p['marks'] ], [ '390', '500', [] ] );
$t_has( 'I31b 同一件商品兩行的特價不一樣：不合格，寫出檔案裡的兩個數字', $t_why( $t_plan( [ $z( [ '貨號' => 'BAG-1', '價' => '390', '特價' => '390' ] ), $z( [ '貨號' => 'BAG-1', '價' => '390', '特價' => '300' ] ) ], $in )['by'][2] ), 'error', '第 2 行是「390」、第 3 行是「300」' );

/* 簡短描述是純文字、裡面有網址編碼（%xx）。這裡的表單替身跟 YS CART 3.0.5.1 一樣用 sanitize_textarea_field()，會把 %xx 拿掉。 */
$db   = $t_reset();
$url  = '更多：https://shop.test/%E7%B4%85%E8%8C%B6/a%20b 看這裡';
$cut  = sanitize_textarea_field( $url );
$t_ok( 'I32 網址少了 %xx 不算一樣，完整的才算', [ $cut, $short::same( $url, $cut ), $short::same( $url, $url ), $short::same( "a%20b\r\nc", "a%20b\nc" ) ], [ '更多：https://shop.test//ab 看這裡', false, true, true ] );
$t_ok( 'I32b 表單把 %xx 拿掉：寫回完整的網址', $t_try( null, $cut, [ 'short_description' => $url ] ), [ '', $url ] );
$t_ok( 'I32c 表單存對了：不動', $t_try( '原本的', $url, [ 'short_description' => $url ] ), [ '', $url ] );
YSProduct::$update = static fn(): bool => false;
$bad               = $t_try( null, $cut, [ 'short_description' => $url ] )[0];
YSProduct::$update = null;
$t_has( 'I32d 寫不回去：說是網址裡的字不見，不是格式', $bad, '%E7', '網址會打不開', '沒有寫回去', '系統日誌' );
$t_ok( 'I32e 不說拿掉格式', false === strpos( $bad, '粗體' ) );
$back = static fn( string $stored ): array => array_intersect_key( (array) YSCartDescriptionReadback::apply( [ 'verified' => true, 'differs' => [] ], $db->put( 'products', [ 'id' => 11, 'short_description' => $stored ] ), [ 'short_description' => $url ] ), [ 'verified' => 1, 'differs' => 1 ] );
$t_ok( 'I32f 讀回比對：網址壞掉要說不同，存對的不能說不同', [ $back( $cut ), $back( $url ) ], [ [ 'verified' => false, 'differs' => [ 'short_description' ] ], [ 'verified' => true, 'differs' => [] ] ] );
$same = static function ( string $stored ) use ( $db, $t_plan, $z, $in, $url ): string {
	$db->put( 'products', [ 'id' => 11, 'short_description' => $stored ] );
	return $t_plan( [ $z( [ '貨號' => 'BAG-1', '簡述' => $url ] ) ], $in )['by'][2]['action'];
};
$t_ok( 'I32g 再匯入一次：網站上的網址壞掉就是要改的，完整的就沒有要改的', [ $same( $cut ), $same( $url ) ], [ 'update', 'skip' ] );

// 狀態是 archived、active 的商品：商品表單沒有這兩個選項，存一次就變成已發佈。
$db = $t_reset();
$db->put( 'products', [ 'id' => 11, 'status' => 'archived' ] );
$db->put( 'products', [ 'id' => 12, 'status' => 'active' ] );
$db->put( 'products', [ 'id' => 17, 'status' => 'pending' ] );
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '商品名稱' => '帆布袋二' ], 'v121' => [ '規格售價' => '505' ], '17' => [ '商品名稱' => '長貨號二' ] ] ) );
$t_ok( 'I33 匯出檔只改名稱、只改規格售價：不合格；表單有的狀態照改', [ $p['by'][2]['action'], $p['by'][3]['action'], $p['by'][11]['action'] ], [ 'error', 'error', 'update' ] );
$t_has( 'I33b 說為什麼、怎麼改', $t_why( $p['by'][2] ) . $t_why( $p['by'][3] ), '「archived」', '「active」', '變成已發佈', '「狀態」', '「草稿」', 'yscart-product-status-update' );
$p = $t_plan( [ $z( [ '貨號' => 'BAG-1', '重' => '0.9' ] ), $z( [ '父' => 'TEE', '貨號' => 'TEE-K-M', '顏色' => '黑', '尺寸' => 'M', '價' => '530' ] ) ], $in );
$t_ok( 'I33c 自己的表格沒有填狀態：一樣不合格', [ $p['by'][2]['action'], $p['by'][3]['action'] ], [ 'error', 'error' ] );
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '售價' => '380', '庫存數量' => '5' ], 'v121' => [ '規格庫存' => '9' ] ] ) );
$t_ok( 'I33d 只改售價、庫存：不經過商品表單，照改', [ $p['by'][2]['action'], $p['by'][3]['action'] ], [ 'update', 'update' ] );
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '狀態' => '草稿' ] ] ) );
$t_ok( 'I33e 只改狀態：照改', [ $p['by'][2]['action'], $p['by'][2]['row'] ], [ 'update', [ 'product_id' => 11, 'status' => 'draft' ] ] );
[ $n ] = $t_run( $t_job( $t_send( $t_file( [ $z( [ '貨號' => 'BAG-1', '品名' => '帆布袋二', '價' => '380', '狀態' => '已發佈' ] ), $z( [ '貨號' => 'TEE', '狀態' => '草稿' ] ), $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '價' => '505' ] ) ], $in ) ) ) );
$steps = array_map( static fn( array $x ): array => [ $x['steps'], $x['form']['status'] ?? '', $x['target_status'] ], YSCartImportRunner::$plans );
$t_ok( 'I33f 同一列把狀態改成草稿或已發佈：照做；表單先存成草稿，價格寫好才改成要的狀態', [ $n['updated'], $n['failed'], $steps ], [ 2, 0, [ [ [ 'update', 'price', 'status' ], 'draft', 'publish' ], [ [ 'update', 'status' ], 'draft', 'draft' ] ] ] );
$db = $t_reset();
$db->put( 'products', [ 'id' => 11, 'status' => 'archived' ] );
$db->put( 'products', [ 'id' => 12, 'status' => 'active' ] );
$t_has( 'I33g 狀態填在規格列沒有用：說要填在商品那一列', $t_why( $t_plan( [ $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '價' => '505', '狀態' => '草稿' ] ) ], $in )['by'][2] ), 'error', '自己的表格填在商品那一列' );
$one = static fn( array $row ): array => YSCartImportPlanner::plan( [ 'match_by' => 'id', 'on_existing' => 'update', 'rows' => [ $row + [ 'product_id' => 11 ] ] ], false )['rows'][0];
$t_has( 'I34 批次工具：沒有帶狀態就擋', implode( '', $one( [ 'title' => '帆布袋二' ] )['errors'] ), '商品 #11 的狀態是「archived」', '變成已發佈', 'status' );
$t_ok( 'I34b 只改價格、帶了狀態、表單有的狀態：照做', [ $one( [ 'price' => '380' ] )['errors'], $one( [ 'title' => '帆布袋二', 'status' => 'draft' ] )['errors'], $one( [ 'title' => '上衣二', 'product_id' => 13 ] )['errors'], $one( [ 'title' => '上衣二', 'product_id' => 13 ] )['form'] ], [ [], [], [], [ 'title' => '上衣二' ] ] );
$hash = static fn( int $id ): string => YSCartEnv::product_hash( YSCartProductTools::fresh_product( $id ) );
$add  = static fn( array $v, int $id = 12 ): array => [ 'product_id' => $id, 'expected_hash' => $hash( $id ), 'add' => [ $v + [ 'attributes' => [ '顏色' => '黑', '尺寸' => 'M' ], 'price' => 530 ] ] ];
$t_has( 'I35 單件改商品：開核准單之前就擋', YSCartProductTools::validate_update( [ 'product_id' => 11, 'expected_hash' => $hash( 11 ), 'title' => 'x' ] ), 'ys_mcp_yscart_status_unknown', '商品 #11', 'yscart-product-status-update' );
$t_has( 'I35b 單件改規格：一樣', YSCartProductTools::validate_variants( $add( [] ) ), 'ys_mcp_yscart_status_unknown', '「active」' );
$db->put( 'products', [ 'id' => 11, 'status' => 'hidden' ] );
$db->put( 'products', [ 'id' => 12, 'status' => 'draft' ] );
$t_ok( 'I35c 表單有的狀態：不擋', [ YSCartProductTools::validate_update( [ 'product_id' => 11, 'expected_hash' => $hash( 11 ), 'title' => 'x' ] ), YSCartProductTools::validate_variants( $add( [] ) ) ], [ true, true ] );

// 改規格的 add：特價期間、重量、成本。
$db   = $t_reset();
$full = [ 'sale_price' => 100, 'sale_price_from' => '2027-02-01', 'sale_price_to' => '2027-02-10', 'weight' => 1.5, 'cost_price' => 60, 'sku' => 'TEE-K-M', 'stock_qty' => 3 ];
$card = static fn( array $v ): string => (string) json_encode( YSCartProductTools::preview_variants( $add( $v ) )['rows'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$t_has( 'I36 核准單列出特價期間、重量、成本', $card( $full ), '特價 100（2027-02-01 ～ 2027-02-10）', '庫存 3', '重量 1.5', '成本 60' );
$t_has( 'I36b 只有開始日；沒有特價但有期間也列', $card( [ 'sale_price' => 100, 'sale_price_from' => '2027-02-01' ] ) . $card( [ 'sale_price_to' => '2027-02-10' ] ), '特價 100（2027-02-01 ～ 沒有結束日）', '（現在 ～ 2027-02-10）' );
$many = $one( [ 'product_id' => 12, 'variant_changes' => [ 'add' => [ [ 'attributes' => [ '顏色' => '黑', '尺寸' => 'M' ], 'price' => 530, 'sale_price_from' => '2027-02-01' ] ] ] ] );
$t_has( 'I36c 批次工具：沒有特價但有期間也列', implode( '', $many['changes'] ), '（2027-02-01 ～ 沒有結束日）' );
$wrong = [];
foreach ( [ '2027/02/01', '明年二月', '2027-02-30', '2027-02-01 10:00', 20270201 ] as $day ) {
	$bad     = YSCartProductTools::validate_variants( $add( [ 'sale_price' => 100, 'sale_price_from' => $day ] ) );
	$wrong[] = $bad instanceof WP_Error && false !== strpos( $bad->get_error_message(), "「{$day}」" ) && false !== strpos( $bad->get_error_message(), 'YYYY-MM-DD' );
}
$t_ok( 'I37 日期寫法不對：開核准單之前就擋，說是哪一個、怎麼寫', $wrong, array_fill( 0, 5, true ) );
$t_has( 'I37b 結束日也看', YSCartProductTools::validate_variants( $add( [ 'sale_price_to' => '2027/02/10' ] ) ), '特價結束', '「2027/02/10」' );
$t_has( 'I37c 開始比結束晚', YSCartProductTools::validate_variants( $add( [ 'sale_price' => 100, 'sale_price_from' => '2027-02-10', 'sale_price_to' => '2027-02-01' ] ) ), '2027-02-10', '晚' );
$t_has( 'I37d 重量不是數字', YSCartProductTools::validate_variants( $add( [ 'weight' => '半公斤' ] ) ), '重量', '「半公斤」' );
$t_ok( 'I37e 空白、null、同一天：照收', [ YSCartProductTools::validate_variants( $add( [ 'sale_price_from' => '', 'sale_price_to' => null, 'weight' => '' ] ) ), YSCartProductTools::validate_variants( $add( [ 'sale_price' => 100, 'sale_price_from' => '2027-02-01', 'sale_price_to' => '2027-02-01', 'weight' => '0' ] ) ), YSCartProductTools::validate_variants( $add( $full ) ) ], [ true, true, true ] );
YSCostService::$on = false;
$t_has( 'I37f 沒開成本功能卻帶成本：先擋（商品頁沒有那一欄）', YSCartProductTools::validate_variants( $add( [ 'cost_price' => 60 ] ) ), '成本', '沒有開' );
$t_ok( 'I37g 沒帶成本的不受影響', YSCartProductTools::validate_variants( $add( [ 'cost_price' => '' ] ) ), true );
YSCostService::$on = true;
$make = static fn( array $v ) => YSCartProductTools::plan_create( [ 'title' => '新的', 'type' => 'variable', 'price' => 500, 'attributes' => [ [ 'name' => '顏色', 'values' => [ '黑' ] ] ], 'variants' => [ $v + [ 'attributes' => [ '顏色' => '黑' ] ] ] ] );
$t_has( 'I37h 新增多規格商品：日期一樣先擋', $make( [ 'sale_price' => 100, 'sale_price_from' => '2027/02/01' ] ), '「2027/02/01」', 'YYYY-MM-DD' );
$t_ok( 'I37i 日期對的照寫', $make( [ 'sale_price' => 100, 'sale_price_from' => '2027-02-01' ] )['changes']['variants[0][sale_price_from]'] ?? null, '2027-02-01' );

// 特價期間：每一個會寫的入口用同一個檢查（YSCartSalePeriod）。沒有動到日期的，網站上原本的日期再奇怪都照改。
$db   = $t_reset();
$t_ch = static fn( int $id, array ...$rows ): array => [ 'product_id' => $id, 'expected_hash' => $hash( $id ), 'update' => array_map( static fn( array $r ): array => $r + [ 'variant_id' => 121 ], $rows ) ];
$ask  = static fn( array ...$rows ) => YSCartProductTools::validate_variants( $t_ch( 12, ...$rows ) );
$t_ok( 'I40 改既有規格，日期寫法不對：開核准單之前就擋', array_map( static fn( $day ): string => ( $r = $ask( [ 'sale_price' => 1, 'sale_price_from' => $day ] ) ) instanceof WP_Error ? $r->get_error_code() : '沒有擋', [ '2027/02/01', '明年二月', '2027-02-30', '2027-02-01 10:00', 20270201 ] ), array_fill( 0, 5, 'ys_mcp_yscart_sale_dates' ) );
$t_has( 'I40b 說是哪個規格、哪一格、怎麼寫、不改會怎樣', $ask( [ 'price' => 505 ], [ 'variant_id' => 122, 'sale_price_from' => '2027/02/01' ] ), '規格 #122「紅 / L」的特價開始（sale_price_from）', '「2027/02/01」', 'YYYY-MM-DD', '例如 2027-02-01', '立刻生效' );
$t_has( 'I40c 結束日寫錯：說會一直特價', $ask( [ 'sale_price_to' => '2027/02/10' ] ), '規格 #121「紅 / M」的特價結束（sale_price_to）', '「2027/02/10」', '不會結束' );
$t_has( 'I40d 開始比結束晚', $ask( [ 'sale_price_from' => '2027-02-10', 'sale_price_to' => '2027-02-01' ] ), 'ys_mcp_yscart_sale_dates', '規格 #121「紅 / M」的特價開始 2027-02-10 比特價結束 2027-02-01 晚' );
$db->put( 'product_variants', [ 'id' => 121, 'sale_price' => '450.00', 'sale_price_from' => '2026-10-05 00:00:00', 'sale_price_to' => '2027-01-31 23:59:59' ] );
$t_has( 'I40e 只送一邊：跟網站上的另一邊比，說是網站上原本的', $ask( [ 'sale_price_from' => '2027-02-01' ] ), '特價開始 2027-02-01 比網站上原本的特價結束 2027-01-31 晚', 'null' );
$t_has( 'I40f 只送結束日也一樣', $ask( [ 'sale_price_to' => '2026-10-01' ] ), '網站上原本的特價開始 2026-10-05 比特價結束 2026-10-01 晚' );
$t_ok( 'I40g 同一天、清掉另一邊、兩邊都清掉：照收', [ $ask( [ 'sale_price_from' => '2027-01-31' ] ), $ask( [ 'sale_price_from' => '2027-02-01', 'sale_price_to' => null ] ), $ask( [ 'sale_price_from' => '', 'sale_price_to' => null ] ) ], [ true, true, true ] );
$odd = [ [ '2027-02-10 00:00:00', '2027-02-01 23:59:59' ], [ '0000-00-00 00:00:00', '0000-00-00 00:00:00' ], [ '2026-10-01 10:30:00', '' ] ];
$got = [];
foreach ( $odd as [ $from, $to ] ) {
	$db->put( 'product_variants', [ 'id' => 121, 'sale_price' => '450.00', 'sale_price_from' => $from, 'sale_price_to' => $to ] );
	$got[] = [ $ask( [ 'price' => 505 ] ), $ask( [ 'sku' => 'TEE-R-M2', 'weight' => 1 ] ), $ask( [ 'sale_price' => 440 ] ), $ask( [ 'sale_price' => null ] ) ];
}
$t_ok( 'I41 網站上原本的日期很奇怪，這次沒有動到日期：照改', $got, array_fill( 0, 3, [ true, true, true, true ] ) );
$db->put( 'product_variants', [ 'id' => 121, 'sale_price_from' => null, 'sale_price_to' => '0000-00-00 00:00:00' ] );
$t_ok( 'I41b 網站上的另一邊不是日期：不拿來比', $ask( [ 'sale_price_from' => '2027-02-01' ] ), true );

$new = static fn( array $v ) => YSCartProductTools::validate_create( [ 'title' => '新的', 'price' => 500, 'sale_price' => 100 ] + $v );
$two = static fn( array $v ): array => [ 'type' => 'variable', 'attributes' => [ [ 'name' => '顏色', 'values' => [ '黑' ] ] ], 'variants' => [ $v + [ 'attributes' => [ '顏色' => '黑' ] ] ] ];
$t_has( 'I42 新增商品，商品本身的日期寫錯', $new( [ 'sale_price_from' => '2027/02/01' ] ), 'ys_mcp_yscart_sale_dates', '商品的特價開始（sale_price_from）「2027/02/01」', 'YYYY-MM-DD', '立刻生效' );
$t_has( 'I42b 開始比結束晚', $new( [ 'sale_price_from' => '2027-02-10', 'sale_price_to' => '2027-02-01' ] ), '商品的特價開始 2027-02-10 比特價結束 2027-02-01 晚' );
$t_has( 'I42c 多規格：商品的、規格的都看', $new( [ 'sale_price_to' => '下個月' ] + $two( [] ) ), '商品的特價結束' );
$t_has( 'I42d 規格的日期寫錯', $new( $two( [ 'sale_price' => 90, 'sale_price_from' => '2027/02/01' ] ) ), '規格「顏色：黑」的特價開始' );
$t_ok( 'I42e 日期對的、空的、沒有給：照收', [ $new( [ 'sale_price_from' => '2027-02-01', 'sale_price_to' => '2027-02-01' ] ), $new( [ 'sale_price_from' => '', 'sale_price_to' => null ] ), $new( [] ), $new( $two( [ 'sale_price' => 90, 'sale_price_from' => '2027-02-01' ] ) ) ], [ true, true, true, true ] );
$t_has( 'I42f 不經過驗證直接執行也擋', YSCartProductTools::plan_create( [ 'title' => '新的', 'price' => 500, 'sale_price' => 100, 'sale_price_from' => '2027/02/01' ] ), '商品的特價開始' );
$t_ok( 'I42g 新增商品的工具有接上這個驗證', ( new YSCartPack() )->abilities()['product-create']['validate'] ?? null, [ YSCartProductTools::class, 'validate_create' ] );

$bag   = static fn( array $now ): object => (object) ( $now + [ 'type' => 'simple', 'price' => '390.00', 'sale_price' => '350.00', 'sale_price_from' => null, 'sale_price_to' => null ] );
$price = static fn( array $v, array $now = [] ) => ( $r = YSCartWriteTools::normalize_price_input( $v, $bag( $now ) ) ) instanceof WP_Error ? $r : $r['data'];
$t_has( 'I43 單件改價，說法一樣', $price( [ 'sale_price_from' => '2027/02/01' ] ), 'ys_mcp_yscart_sale_dates', '商品的特價開始（sale_price_from）「2027/02/01」', 'YYYY-MM-DD' );
$t_has( 'I43b 只送一邊：跟網站上的比', $price( [ 'sale_price_from' => '2027-02-01' ], [ 'sale_price_to' => '2027-01-31 23:59:59' ] ), '網站上原本的特價結束 2027-01-31' );
$t_ok( 'I43c 網站上原本就開始比結束晚，這次只改售價：照改', $price( [ 'price' => 380 ], [ 'sale_price_from' => '2027-02-10 00:00:00', 'sale_price_to' => '2027-02-01 23:59:59' ] ), [ 'price' => '380.00' ] );
$t_ok( 'I43d 日期照舊存成當天的開始與結束', $price( [ 'sale_price_from' => '2027-02-01', 'sale_price_to' => '2027-02-10' ] ), [ 'sale_price_from' => '2027-02-01 00:00:00', 'sale_price_to' => '2027-02-10 23:59:59' ] );

$t_has( 'I44 批次新增', implode( '', $one( [ 'product_id' => null, 'title' => '新的', 'price' => 500, 'sale_price' => 100, 'sale_price_from' => '2027/02/01' ] )['errors'] ), '商品的特價開始' );
$t_has( 'I44b 批次改商品', implode( '', $one( [ 'sale_price' => 300, 'sale_price_to' => '2026/12/31' ] )['errors'] ), '商品的特價結束' );
$t_has( 'I44c 批次改規格', implode( '', $one( [ 'product_id' => 12, 'variant_changes' => [ 'update' => [ [ 'variant_id' => 122, 'sale_price' => 1, 'sale_price_from' => '2027/02/01' ] ] ] ] )['errors'] ), '規格 #122「紅 / L」的特價開始' );
$db->put( 'products', [ 'id' => 11, 'sale_price_from' => '2027-02-10 00:00:00', 'sale_price_to' => '2027-02-01 23:59:59' ] );
$t_ok( 'I44d 網站上的日期很奇怪，只改售價、名稱：照改', [ $one( [ 'price' => 380 ] )['errors'], $one( [ 'title' => '帆布袋二', 'price' => 380 ] )['errors'] ], [ [], [] ] );

$db  = $t_reset();
$rev = [ '起' => '2027-02-10', '迄' => '2027-02-01' ];
$p   = $t_plan( [ $z( [ '貨號' => 'N1', '品名' => '新的', '價' => '50', '特價' => '40' ] + $rev ), $z( [ '貨號' => 'N2', '品名' => '新的多規格', '價' => '300' ] ), $z( [ '父' => 'N2', '貨號' => 'N2-A', '顏色' => '紅', '特價' => '200' ] + $rev ), $z( [ '貨號' => 'BAG-1', '特價' => '340', '起' => '2027-02-01' ] ), $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '特價' => '400' ] + $rev ) ], $in );
$t_ok( 'I45 檔案匯入（新增、新規格、改商品、改規格）：dry_run 就標不合格', array_column( $p['items'], 'action' ), array_fill( 0, 4, 'error' ) );
$t_has( 'I45b 說是哪一件的哪一個', implode( "\n", array_merge( ...array_column( $p['items'], 'errors' ) ) ), '商品的特價開始 2027-02-10 比特價結束 2027-02-01 晚', '第 4 行的特價開始', '商品的特價開始 2027-02-01 比網站上原本的特價結束 2026-12-31 晚，特價不會生效。請把兩個日期改好再匯入一次', '規格『紅 / M』的特價開始' );
$t_has( 'I45c 幫既有商品加規格也一樣', $t_why( $t_plan( [ $z( [ '父' => 'TEE', '貨號' => 'TEE-K-M', '顏色' => '黑', '尺寸' => 'M', '價' => '530', '特價' => '400' ] + $rev ) ], $in )['by'][2] ), 'error', '第 2 行的特價開始' );
$db->put( 'products', [ 'id' => 11, 'sale_price_from' => '2027-02-10 00:00:00', 'sale_price_to' => '2027-02-01 23:59:59' ] );
$db->put( 'product_variants', [ 'id' => 121, 'sale_price' => '450.00', 'sale_price_from' => '2027-02-10 00:00:00', 'sale_price_to' => '2027-02-01 23:59:59' ] );
$p = $t_edit( $t_export(), [ '11' => [ '售價' => '380' ], 'v121' => [ '規格售價' => '505' ] ] );
$n = $t_plan( $p )['counts'];
$t_ok( 'I45d 網站上的日期很奇怪，匯出檔只改售價：可以改', [ $n['update'], $n['error'] ], [ 2, 0 ] );
if ( 2 === $n['update'] ) {
	[ $n ] = $t_run( $t_job( $t_send( $t_file( $p ) ) ) );
	$t_ok( 'I45e 照寫', [ $n['updated'], $n['failed'], $db->product( 11 )['price'], $db->variant( 121 )['price'] ], [ 2, 0, '380.00', '505.00' ] );
}

// 說明的字句。
$db  = $t_reset();
$rep = $t_file( [ $z( [ '貨號' => 'TWICE-1', '品名' => '送兩次', '價' => '5' ] ) ], $in );
$a   = $t_job( $t_send( $rep ) );
$b   = $t_job( $t_send( $rep ) );
$db->put( 'products', [ 'title' => '送兩次', 'slug' => 'twice', 'sku' => 'TWICE-1' ] ); // 第一個工作寫好了。
[ , $by ] = $t_run( $b );
$t_has( 'I38 同一份檔案核准兩次：先說同一件不用再匯入，不是叫人換貨號', $by[2]['errors'][0], '如果那就是同一件商品', '不用再匯入', '不是的話請換一個貨號' );
$db->put( 'products', [ 'id' => 11, 'sale_price_from' => '2026-10-01 10:30:00' ] );
$db->put( 'products', [ 'id' => 17, 'sale_price' => '40.00', 'sale_price_from' => '2026-10-01 10:30:00' ] );
$db->put( 'product_variants', [ 'id' => 121, 'sale_price' => '450.00', 'sale_price_to' => '2027-01-31 12:00:00' ] );
$db->put( 'product_variants', [ 'id' => 124, 'is_active' => 1 ] );
$whole = static fn( array $item ): bool => false !== strpos( implode( '', $item['notes'] ), '會變成整天' );
$p     = $t_plan( [ $z( [ '貨號' => 'BAG-1', '品名' => '帆布袋二', '特價' => '390' ] ), $z( [ '貨號' => '4712345678901', '品名' => '長貨號二' ] ), $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '特價' => '500' ] ) ], $in );
$t_ok( 'I39 特價期間這次就清掉的：不提醒會變成整天；沒清掉的照提醒', [ $whole( $p['by'][2] ), $whole( $p['by'][3] ), $whole( $p['by'][4] ) ], [ false, true, false ] );
$p = $t_plan( $t_edit( $t_export(), [ '11' => [ '商品名稱' => '帆布袋二', '特價' => '' ] ] ), [ 'empty_cells' => 'clear' ] );
$t_ok( 'I39a 匯出檔把特價清空（檔案沒有商品的特價期間欄）：一樣不提醒', [ $p['by'][2]['row'], $whole( $p['by'][2] ) ], [ [ 'product_id' => 11, 'title' => '帆布袋二', 'sale_price' => null ], false ] );
$db->put( 'product_variants', [ 'id' => 122, 'sale_price' => '450.00', 'sale_price_from' => '2026-10-01 10:30:00' ] );
$p = $t_plan( [ $z( [ '父' => 'TEE', '顏色' => '紅', '尺寸' => 'M', '特價' => '500' ] ), $z( [ '貨號' => 'BAG-1', '品名' => '帆布袋二', '起' => '2026-10-02' ] ) ], $in );
$t_ok( 'I39b 清掉的是這個規格，別的規格還有寫到幾點：照提醒；只改開始日、結束日是整天的不提醒', [ $whole( $p['by'][2] ), $whole( $p['by'][3] ) ], [ true, false ] );

/* ───────────── J 沒有 Action Scheduler（另一個程序） ───────────── */

$lines = [];
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --wp-cron 2>&1', $lines, $code );
foreach ( $lines as $line ) {
	if ( 1 === preg_match( '/^(\d+) PASS，(\d+) FAIL$/u', $line, $m ) ) {
		$t_pass += (int) $m[1];
		$t_fail += (int) $m[2];
	} elseif ( '' !== $line ) {
		echo $line . "\n";
	}
}
$t_ok( 'J0 另一個程序跑完', $code, 0 );

/* ───────────── X 同樣的內容放在 .xlsx ───────────── */

$t_reset();
$xls = static function ( array $more = [] ) use ( &$t_n ): array {
	$id                        = 100 + ( ++$t_n );
	YSLoopWorld::$files[ $id ] = __DIR__ . '/fixtures/yscart-export.xlsx';
	return [ 'attachment_id' => $id ] + $more;
};
$xp  = YSCartImportFilePlan::make( $xls() );
$cp  = YSCartImportFilePlan::make( $t_file( $t_export() ) );
$t_ok( 'X1 匯出檔另存成 .xlsx 原封不動匯回：全部略過，每一件跟 CSV 一樣', [ $xp['counts']['skip'], $xp['items'] === $cp['items'], $xp['about'], $xp['warnings'] ], [ 7, true, [ 'sheet' => '商品', 'header_row' => 1 ], [ '這個檔案有 4 張工作表（「商品」、「改過」、「有標題」、「壞格子」），沒有指定 sheet，用的是「商品」。' ] ] );
$chg2 = $t_edit( $t_export(), [ '11' => [ '售價' => '1380' ], 'v121' => [ '規格庫存' => '8', '規格特價' => '480', '規格特價開始' => '2026-12-01 00:00:00' ], '13' => [ '狀態' => 'publish' ], '17' => [ 'SKU' => '2026-10-13' ] ] );
$xp   = YSCartImportFilePlan::make( $xls( [ 'sheet' => '改過' ] ) );
$cp   = YSCartImportFilePlan::make( $t_file( $chg2 ) );
$t_ok( 'X2 改過的也跟 CSV 一樣（金額、庫存、日期、狀態、條碼）', [ $xp['items'] === $cp['items'], $xp['counts'], count( $xp['items'] ) ], [ true, [ 'create' => 0, 'update' => 3, 'skip' => 3, 'error' => 1, 'price' => 2, 'publish' => 1, 'stock' => 1 ], 7 ] );
$x = array_column( $xp['items'], null, 'line' );
$t_ok( 'X2b 內容', [ $x[2]['row'], $x[3]['row'] ], [ [ 'product_id' => 11, 'price' => '1380' ], [ 'product_id' => 12, 'stock' => [ [ 'variant_id' => 121, 'mode' => 'set', 'quantity' => 8, 'expected_stock' => 5 ] ], 'variant_changes' => [ 'update' => [ [ 'variant_id' => 121, 'sale_price' => '480', 'sale_price_from' => '2026-12-01', 'expected_price' => '500.00' ] ] ] ] ] );
$t_has( 'X3 貨號變成日期格子：不寫進去並說明', $t_why( $x[11] ), 'error', '「貨號」是「2026-10-13」，看起來被試算表改過（網站上是「4712345678901」）' );
$xin = $xls( [ 'sheet' => '有標題' ] );
$dry = YSCartImportFileTools::import_file( [ 'dry_run' => true ] + $xin );
$t_ok( 'X4 上面有標題：自己找到欄名，試跑結果寫明用哪張表、哪一列', [ $dry['sheet'], $dry['header_row'], array_key_exists( 'encoding', $dry ), $dry['estimate']['update'], array_column( $dry['rows'], 'row' ) ], [ '有標題', 3, false, 3, [ 4, 5, 9 ] ] );
$t_has( 'X4b 提醒可以改', implode( '', $dry['warnings'] ), '表頭用第 3 列', 'header_row' );
$t_ok( 'X4c 自己指定 header_row 一樣', YSCartImportFileTools::import_file( [ 'dry_run' => true, 'header_row' => 3 ] + $xin )['estimate'], $dry['estimate'] );
$t_has( 'X4d 指定錯了：說清楚', YSCartImportFileTools::import_file( [ 'dry_run' => true, 'header_row' => 1 ] + $xin ), 'ys_mcp_import_columns' );
$sent = $t_send( $xin );
$t_has( 'X5 核准單寫明用哪張表、哪一列當欄名', json_encode( YSCartImportFileTools::approval_preview( $xin )['rows'], JSON_UNESCAPED_UNICODE ), 'yscart-export.xlsx', 'Excel 10 列，工作表「有標題」、第 3 列是欄名' );
$t_has( 'X5b 工作也記得是哪張表', (string) YSImportJobs::get( $t_job( $sent ) )['source'], 'yscart-export.xlsx', '工作表「有標題」' );
[ $n, $by ] = $t_run( $t_job( $sent ) );
$t_ok( 'X6 背景寫好', [ $n['updated'], $n['skipped'], $n['failed'], $GLOBALS['wpdb']->product( 11 )['price'], $GLOBALS['wpdb']->variant( 121 )['sale_price'], $GLOBALS['wpdb']->variant( 121 )['stock_qty'], $GLOBALS['wpdb']->product( 13 )['status'], $GLOBALS['wpdb']->product( 17 )['sku'], $by[4]['row'] ], [ 3, 4, 0, '1380.00', '480.00', '8', 'publish', '4712345678901', 4 ] );
$t_reset();
$t_has( 'X7 空白但本來不是空的格子＋empty_cells: clear：整個檔案不匯入', YSCartImportFilePlan::make( $xls( [ 'sheet' => '壞格子', 'empty_cells' => 'clear' ] ) ), 'ys_mcp_sheet_blank', '「特價」H2', '「簡短描述」N2', 'empty_cells: skip' );
$xp = YSCartImportFilePlan::make( $xls( [ 'sheet' => '壞格子' ] ) );
$t_ok( 'X7b empty_cells: skip 時當空白，不改並提醒', [ $xp['counts']['skip'], count( $xp['warnings'] ) ], [ 1, 2 ] );
$cust = [ 'format' => 'custom', 'empty_cells' => 'clear', 'sheet' => '壞格子', 'mapping' => [ 'SKU' => 'sku', '售價' => 'price', '特價' => 'skip' ] ];
$t_ok( 'X7c 沒有用到的欄不算', YSCartImportFilePlan::make( $xls( $cust ) )['counts']['skip'], 1 );
$t_has( 'X8 工作表名稱不對', YSCartImportFilePlan::make( $xls( [ 'sheet' => '不存在' ] ) ), 'ys_mcp_sheet_name', '「商品」' );
$t_has( 'X8b CSV 給了 sheet', YSCartImportFilePlan::make( $t_file( $t_export(), [ 'sheet' => '商品' ] ) ), 'ys_mcp_sheet_name', '這是 CSV' );
$late = $t_export();
array_unshift( $late, array_combine( array_keys( $late[0] ), array_keys( $late[0] ) ) );
$t_ok( 'X8c CSV 也可以指定欄名在第幾列', YSCartImportFilePlan::make( $t_file( $late, [ 'header_row' => 2 ] ) )['counts']['skip'], 7 );
$long = [];
for ( $i = 1; $i <= 5001; $i++ ) {
	$long[] = [ 'ID' => '12', '商品名稱' => '上衣', '規格ID' => (string) $i ];
}
$t_ok( 'X9 規格一列一個：超過 5,000 列也讀得進來（上限 20,000 列）', ( (array) YSCartImportFilePlan::make( $t_file( $long ) ) )['csv_rows'] ?? '讀不進來', 5001 );
unset( $long, $late, $xp, $cp );

/* ───────────── G 真的 run_row()（另一個程序） ───────────── */

exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --real-runner 2>&1', $lines, $code );
foreach ( $lines as $line ) {
	if ( 1 === preg_match( '/^(\d+) PASS，(\d+) FAIL$/u', $line, $m ) ) {
		$t_pass += (int) $m[1];
		$t_fail += (int) $m[2];
	} elseif ( '' !== $line ) {
		echo $line . "\n";
	}
}
$t_ok( 'G0 另一個程序跑完', $code, 0 );

/* ───────────── H 5,000 件 ───────────── */

if ( ! in_array( '--quick', $argv, true ) ) :

$db = $t_reset( false );
YSLoopTrace::$on = false;
$db->db->beginTransaction();
$text = str_repeat( '商品說明', 250 );
for ( $i = 1; $i <= 5000; $i++ ) {
	$db->put( 'products', [ 'id' => $i, 'title' => "商品 {$i}", 'slug' => "p-{$i}", 'sku' => "SKU-{$i}", 'status' => 'publish', 'price' => '100.00', 'stock_qty' => 10, 'short_description' => mb_substr( $text, 0, 200 ), 'description' => $text ] );
}
$db->db->commit();
$rows = $t_export();
foreach ( $rows as $i => $row ) {
	$rows[ $i ]['售價'] = 0 === $i % 5 ? '120' : $row['售價']; // 1,000 件要改。
}
$in = $t_file( $rows );
unset( $rows, $row );
gc_collect_cycles();
function_exists( 'memory_reset_peak_usage' ) && memory_reset_peak_usage(); // PHP 8.2 起。
$base = memory_get_usage();
$t    = microtime( true );
$plan = YSCartImportFilePlan::make( $in );
$sec  = microtime( true ) - $t;
$mem  = ( memory_get_peak_usage() - $base ) / 1048576;
$t_ok( 'H1 5,000 件比對', [ $plan['total'], $plan['counts']['update'], $plan['counts']['skip'] ], [ 5000, 1000, 4000 ] );
$hash = $plan['hash'];
unset( $plan );
$card = YSCartImportFileTools::approval_preview( $in );
$json = strlen( (string) json_encode( $card['ys_state'] ) );
$t_ok( 'H2 核准單的指紋不超過 100 KB', $json < 100000 );
$t2  = microtime( true );
$job = YSCartImportFileTools::import_file( $in + [ 'expected_rows' => 5000, 'file_hash' => $hash ] )['job_id'];
$mk  = microtime( true ) - $t2;
YSCartImportFilePlan::forget();
gc_collect_cycles();
function_exists( 'memory_reset_peak_usage' ) && memory_reset_peak_usage(); // PHP 8.2 起。
$base = memory_get_usage();
YSLoopWorld::$filters['ys_mcp_import_time_budget'] = 1;
YSCartImportRunner::$ms = 5;
$t3   = microtime( true );
$runs = 0;
$long = 0.0;
do {
	$t4   = microtime( true );
	$more = YSCartImportFileRunner::run( $job );
	$long = max( $long, microtime( true ) - $t4 );
	++$runs;
	YSCartImportRunner::$plans = [];
} while ( $more && $runs < 200 );
$all  = microtime( true ) - $t3;
$rmem = ( memory_get_peak_usage() - $base ) / 1048576;
$got  = YSImportJobReport::get( [ 'job_id' => $job ] );
$t_ok( 'H3 全部做完，切成好幾段', [ $got['progress']['processed'], $got['progress']['updated'], $got['progress']['skipped'], $got['progress']['failed'], $runs > 3 ], [ 5000, 1000, 4000, 0, true ] );
$t_ok( 'H4 每一段都在時間預算附近停下（預算 1 秒，最多 1.5 秒）', $long < 1.5 );
$t_ok( 'H5 記憶體：比對多用不到 128 MB、背景一段多用不到 32 MB', [ $mem < 128, $rmem < 32 ], [ true, true ] );
printf( "      5,000 件：比對 %.1f 秒、多用 %.0f MB；建立工作 %.1f 秒；背景 %d 段（每段最久 %.2f 秒）、多用 %.0f MB；指紋 %.0f KB\n", $sec, $mem, $mk, $runs, $long, $rmem, $json / 1024 );
YSLoopTrace::$on = true;

endif; // --quick

elseif ( defined( 'YS_LOOP_WP_CRON' ) ) :

	/* ───────────── J 的內容：沒有 Action Scheduler，用 WP-Cron 排 ───────────── */

	$t_reset();
	$run_events = static fn( string $job ): array => array_values( array_filter( YSLoopWorld::$queue, static fn( array $e ): bool => YSImportJobs::HOOK_RUN === $e[0] && $e[1][0] === $job ) );
	$one        = $t_job( $t_send( $t_file( $t_edit( $t_export(), [ '11' => [ '售價' => '380' ] ] ) ) ) );
	$two        = $t_job( $t_send( $t_file( $t_edit( $t_export(), [ '17' => [ '售價' => '60' ] ] ) ) ) );
	$t_ok( 'J1 沒有 Action Scheduler', YSImportJobs::scheduler_ready(), false );
	$t_ok( 'J1b 看得到自己排著的事件，看不到別的工作的', YSImportJobs::live_actions( YSImportJobs::HOOK_RUN, $two ), [ [ 'id' => 0, 'status' => 'pending', 'args' => [ $two, 0 ] ] ] );
	for ( $i = 0; $i < 30; $i++ ) {
		YSImportJobs::watch( $two );
	}
	$job = YSImportJobs::get( $two );
	$t_ok( 'J2 前面的工作要跑很久：後面那個等 30 次看門狗還是排隊中、沒有多排', [ $job['status'], $job['watch_requeues'] ?? 0, count( $run_events( $two ) ) ], [ 'queued', 0, 1 ] );
	YSLoopWorld::$queue = array_values( array_filter( YSLoopWorld::$queue, static fn( array $e ): bool => YSImportJobs::HOOK_RUN !== $e[0] ) );
	YSImportJobs::watch( $two );
	$t_ok( 'J3 排著的事件不見了：接回去', [ count( $run_events( $two ) ), count( $run_events( $one ) ), YSImportJobs::get( $two )['watch_requeues'] ], [ 1, 0, 1 ] );
	[ $n, $by ] = $t_run( $two );
	$t_ok( 'J3b 輪到的時候照常跑完', [ YSImportJobs::get( $two )['status'], $n['updated'] ], [ 'done', 1 ] );
	for ( $i = 0; $i < 60 && 'queued' === YSImportJobs::get( $one )['status']; $i++ ) {
		YSLoopWorld::$queue = array_values( array_filter( YSLoopWorld::$queue, static fn( array $e ): bool => YSImportJobs::HOOK_RUN !== $e[0] ) ); // 每次接回去又不見。
		YSImportJobs::watch( $one );
	}
	$t_ok( 'J4 真的一直沒有進展：還是會標失敗', [ YSImportJobs::get( $one )['status'], $i < 60 ], [ 'failed', true ] );
	$t_reset();
	$one = $t_job( $t_send( $t_file( $t_edit( $t_export(), [ '11' => [ '售價' => '380' ] ] ) ) ) );
	$two = $t_job( $t_send( $t_file( $t_edit( $t_export(), [ '17' => [ '售價' => '60' ] ] ) ) ) );
	YSImportJobs::cancel( $two );
	YSImportJobs::unschedule( $two );
	$t_ok( 'J5 取消只拿掉自己的事件', [ count( $run_events( $one ) ), count( $run_events( $two ) ) ], [ 1, 0 ] );

else :

	/* ───────────── G 的內容：真的 YSCartImportRunner ───────────── */

	$t_reset();
	$item = static fn( array $row ): array => [ 'line' => 2, 'id' => 11, 'hash' => YSCartEnv::product_hash( (object) $GLOBALS['wpdb']->product( 11 ) ), 'row' => [ 'product_id' => 11 ] + $row ];
	$plan = YSCartImportFilePlan::check( $item( [ 'image' => 'https://cdn.test/1.jpg', 'gallery' => [ 'https://cdn.test/2.jpg' ] ] ) );
	$t_ok( 'G1 計畫', [ $plan['errors'], $plan['steps'] ], [ [], [ 'update' ] ] );
	$end                    = microtime( true ) + 1.5;
	YSMediaUploader::$until = [ 2 => $end + 0.05 ];
	$out                    = YSCartImportRunner::run_row( $plan, $end, true );
	$t_ok( 'G2 下載完才超過時間（hold）：先不寫商品，圖片帶回來', [ $out['result'], $out['media']['image']['attachment_id'], $out['media']['gallery'][0]['attachment_id'] ?? 0, YangSheep\MCP\Tools\YSCart\YSCartAdminSession::$opened ], [ 'not_run', 901, 902, 0 ] );
	$end                    = microtime( true ) + 1.5;
	YSMediaUploader::$until = [ 4 => $end + 0.05 ];
	$out                    = YSCartImportRunner::run_row( $plan, $end );
	$t_ok( 'G3 20 列版（沒有 hold）：跟以前一樣照寫', [ $out['result'], YangSheep\MCP\Tools\YSCart\YSCartAdminSession::$opened ], [ 'failed', 1 ] );
	$end                    = microtime( true ) + 1.5;
	YSMediaUploader::$until = [ 5 => $end + 0.05 ];
	$out                    = YSCartImportRunner::run_row( $plan, $end, true );
	$t_ok( 'G4 第二張還沒下載就超過：停下，下載好的帶回來', [ $out['result'], $out['media']['image']['attachment_id'] ?? 0, $out['media']['gallery'] ?? [], YangSheep\MCP\Tools\YSCart\YSCartAdminSession::$opened ], [ 'not_run', 905, [], 1 ] );
	$plan = YSCartImportFilePlan::check( $item( [ 'image' => 901, 'gallery' => [ 902 ] ] ) );
	$out  = YSCartImportRunner::run_row( $plan, microtime( true ) - 1, true );
	$t_ok( 'G5 都在媒體庫了：過了時間也照寫，不會一直留到下一段', [ $out['result'], YangSheep\MCP\Tools\YSCart\YSCartAdminSession::$opened ], [ 'failed', 2 ] );
	$plan = YSCartImportFilePlan::check( $item( [ 'title' => '新名稱' ] ) );
	YSCartImportRunner::run_row( $plan, microtime( true ) - 1, true );
	$t_ok( 'G6 沒有圖片的也照寫', YangSheep\MCP\Tools\YSCart\YSCartAdminSession::$opened, 3 );

	// 送出商品表單之前比對狀態：表單的下拉沒有的狀態，送出去會變成第一個（已發佈）。
	$web  = YangSheep\MCP\Tools\YSCart\YSCartAdminSession::class;
	$shop = static function ( string $status, array $sent = [], ?string $shown = null ) use ( $web ): array {
		$GLOBALS['wpdb']->put( 'products', [ 'id' => 11, 'status' => $status ] );
		$shown     = $shown ?? $status;
		$web::$got = [];
		$picked    = 0;
		$web::$form = '<form method="post" action="https://shop.test/wp-admin/admin.php?page=ys-ec-products"><input type="hidden" name="_ys_ec_product_nonce" value="n"><input type="hidden" name="product_id" value="11"><input name="title" value="帆布袋"><select name="status">';
		foreach ( array_diff_key( YSProduct::get_status_labels(), [ 'trash' => 1 ] ) as $key => $label ) {
			$web::$form .= "<option value=\"{$key}\"" . ( $key === $shown ? ' selected' : '' ) . ">{$label}</option>";
		}
		$web::$form .= '</select></form>';
		$out = YSCartProductForm::submit(
			new $web(),
			11,
			$sent,
			static function ( $form ) use ( $sent, &$picked ) {
				++$picked;
				$form->set( 'title', '帆布袋二' );
				return isset( $sent['status'] ) ? $form->set( 'status', $sent['status'] ) : true;
			}
		);
		return [ $out instanceof WP_Error ? $out->get_error_code() : '', $picked, array_column( $web::$got[0] ?? [], 1, 0 )['status'] ?? null, $out instanceof WP_Error ? $out->get_error_message() : '' ];
	};
	$look = static fn( array $r ): array => array_slice( $r, 0, 3 );
	$t_ok( 'G7 表單沒有這個狀態：不送出，也還沒改表單', [ $look( $shop( 'archived' ) ), $look( $shop( 'active' ) ) ], [ [ 'ys_mcp_yscart_status_unknown', 0, null ], [ 'ys_mcp_yscart_status_unknown', 0, null ] ] );
	$t_has( 'G7b 說為什麼、怎麼做', $shop( 'archived' )[3], '商品 #11 的狀態是「archived」', '變成已發佈', '沒有存', 'yscart-product-status-update' );
	$t_ok( 'G8 表單有的狀態：原樣送回', [ $look( $shop( 'publish' ) ), $look( $shop( 'hidden' ) ), $look( $shop( 'draft' ) ), $look( $shop( 'private' ) ) ], array_map( static fn( string $s ): array => [ 'ys_mcp_test_session', 1, $s ], [ 'publish', 'hidden', 'draft', 'private' ] ) );
	$t_ok( 'G9 這次就是要改狀態：照送', [ $look( $shop( 'archived', [ 'status' => 'draft' ] ) ), $look( $shop( 'active', [ 'status' => 'publish' ] ) ) ], [ [ 'ys_mcp_test_session', 1, 'draft' ], [ 'ys_mcp_test_session', 1, 'publish' ] ] );
	$race = $shop( 'draft', [], 'publish' );
	$t_ok( 'G10 開表單之後別人剛改了狀態：不送出（送出去會把別人改的換回來）', $look( $race ), [ 'ys_mcp_yscart_content_changed', 0, null ] );
	$t_has( 'G10b 說現在是什麼、請重讀', $race[3], '「draft」', '重讀' );
	$GLOBALS['wpdb']->put( 'products', [ 'id' => 11, 'status' => 'archived' ] );
	$web::$got = [];
	$plan      = YSCartImportFilePlan::check( $item( [ 'title' => '帆布袋二', 'status' => 'publish' ] ) );
	YSCartImportRunner::run_row( $plan, microtime( true ) + 5 );
	$t_ok( 'G11 檔案匯入帶了要改成的狀態：表單先存成草稿，不會在改價之前就上架', [ $plan['errors'], $plan['steps'], array_column( $web::$got[0] ?? [], 1, 0 )['status'] ?? null ], [ [], [ 'update', 'status' ], 'draft' ] );

endif;

echo "\n{$t_pass} PASS，{$t_fail} FAIL\n";
exit( $t_fail > 0 ? 1 : 0 );
