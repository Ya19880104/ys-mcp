<?php
/**
 * YS MCP 1.6.0 自我測試（測試站）：YS CART 用檔案大量匯入商品，用真的 YS CART 匯出檔、後台表單與背景工作跑一次。
 *
 * 用法（只在 DEV 跑，主機名稱要 dev- 開頭；YS CART 3.0.5 以上，3.0.5.1 與 3.0.6 各跑一次）：
 *   wp eval-file wp-content/plugins/ys-mcp/tests/selftest-160-yscart-file.php
 * 測具自己建一個 ysmcp03- 開頭的管理員、代理與商品（都是草稿），跑完刪掉；不用帶 --user。沒有 YS CART 時整支 SKIP。
 *
 * 0 環境、帳號、代理、測試商品（一般、多規格、貨號有前面的 0、描述以 = 開頭）。
 * 1 三支工具有註冊：風險、核准條件、輸入結構。
 * 2 整個網站的匯出檔原封不動匯回：只比對，不寫，全部略過。
 * 3 改幾格：dry_run、核准單、核准、背景執行、讀回；沒有改的欄位都沒動；同一個檔案再匯入沒有要改的。
 * 4 核准之後商品被改過：那一件不寫，其他照寫。
 * 5 自己的表格新增：一般、多規格、圖片（媒體庫）、圖片下載失敗只影響那一件；再匯入一次不會多建。
 * 6 程序中斷過的那一件：已經建好的不再新增一次。
 * 7 yscart-products-import 正在執行時等一下再跑；取消；代理停用。
 * 8 同樣的內容放在 .xlsx。
 * 9 清除並讀回。
 * 10 新規格的特價期間（還沒開始、進行中、已結束）：新增多規格、幫既有商品加規格，用 YS CART 自己的算法看現在賣多少。
 * 11 貨號跟別件的規格、別件商品重複，或是全形：不合格。
 * 12 加規格不會加兩次：核准後別人加了、同一份檔案兩個工作、加好之後中斷。
 * 13 簡短描述的 HTML 都還在：檔案匯入，單件改名稱、改規格、改頁籤。
 * 14 會變成 0 元的核准單；特價填跟售價一樣的。
 * 15 匯出檔沒有「匯出時的庫存」：預設不改庫存。
 * 16 沒有售價、封存、特價期間有寫到幾點、貨號改成別件的、同一件兩列庫存不同。
 * 17 排隊中的工作不會被當成沒有進展。
 * 18 簡短描述裡的網址（%E7、%20）：單件、檔案、批次都存得對，讀回與再匯入一次說的跟存的一樣。
 * 19 狀態是 archived、active（商品表單沒有的）：改其他欄位先擋，不會變成已發佈；改售價、改成草稿或已發佈照做。
 * 20 改規格工具的 add 帶特價期間、重量、成本：寫錯的不開核准單，對的列在核准單上。
 * 21 特價期間的日期寫錯、開始比結束晚：改規格、新增商品、改價、批次、檔案都先擋；沒有動到日期的照改。
 *
 * 對外 HTTP 一律擋（pre_http_request），只放行打本站（YS CART 後台表單）。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Handlers\YSExportHandler;
use YangSheep\Ecommerce\Models\YSProduct;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartImportFilePlan;
use YangSheep\MCP\Tools\YSCart\YSCartImportFileRunner;
use YangSheep\MCP\Tools\YSCart\YSCartImportSite;
use YangSheep\MCP\Tools\YSCart\YSCartImportTools;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;
use YangSheep\MCP\Tools\YSCart\YSCartTabTools;

require_once ABSPATH . 'wp-admin/includes/user.php';

$t_pass = 0;
$t_fail = 0;
$t_ok   = static function ( string $label, bool $ok, $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	$why = is_wp_error( $why ) ? $why->get_error_code() . '：' . $why->get_error_message() : ( is_string( $why ) ? $why : (string) wp_json_encode( $why, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . mb_substr( $why, 0, 900 ) ) . PHP_EOL;
};
$t_say = static function ( string $text ): void {
	echo '     ' . mb_substr( $text, 0, 900 ) . PHP_EOL;
};

if ( ! class_exists( YSCartEnv::class ) || ! YSCartEnv::available() ) {
	echo "SKIP 這個網站沒有啟用 YS CART\n";
	return;
}
if ( 0 !== strpos( strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ), 'dev-' ) ) {
	echo "FAIL 這支只在 DEV 跑（主機名稱要 dev- 開頭）\n";
	exit( 1 );
}

global $wpdb;
$t_p      = $wpdb->prefix . 'ys_ec_';
$t_tag    = 'ysmcp03-160y-' . strtolower( wp_generate_password( 5, false, false ) );
$t_like   = $wpdb->esc_like( $t_tag ) . '%';
$t_zero   = '00' . wp_rand( 10000000, 99999999 );
$t_user   = 0;
$t_agent  = 0;
$t_jobs   = [];
$t_atts   = [];
$t_logmax = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$t_p}logs" ); // phpcs:ignore
echo "標記：{$t_tag}；YS CART " . ( defined( 'YS_ECOMMERCE_VERSION' ) ? YS_ECOMMERCE_VERSION : '?' ) . '；PHP ' . PHP_VERSION . '；金額位數 ' . YSCartEnv::money_decimals() . "\n";

$t_http = static function ( $pre, $args, $url ) {
	unset( $args );
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	return '' !== $host && strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) === $host ? $pre : new \WP_Error( 'ysmcp03_blocked', '測具擋掉對外 HTTP：' . $host );
};
add_filter( 'pre_http_request', $t_http, 10, 3 );
add_filter( 'send_password_change_email', '__return_false' );
add_filter( 'send_email_change_email', '__return_false' );

/** 經 YSToolCaller 呼叫（代理身分）。 */
$t_call = static function ( string $tool, array $args ): array {
	YSCartImportFilePlan::forget();
	$r    = YSToolCaller::call( 1, [ 'name' => YSAbilityPolicy::tool_name( 'ys-mcp/yscart-' . $tool ), 'arguments' => $args ] );
	$res  = is_array( $r['result'] ?? null ) ? $r['result'] : [];
	$text = (string) ( $res['content'][0]['text'] ?? ( $r['error']['message'] ?? '' ) );
	$data = $res['structuredContent'] ?? json_decode( $text, true );
	return [
		'error' => ! empty( $res['isError'] ) || isset( $r['error'] ),
		'text'  => $text,
		'data'  => is_array( $data ) ? $data : [],
	];
};
/** 後台匯出的商品檔 → [ 欄名 => 內容 ] 的清單。 */
$t_export = static function (): array {
	$file = YSExportHandler::export_products( [], 'csv' );
	if ( '' === $file || ! is_readable( $file ) ) {
		throw new \RuntimeException( 'YS CART 沒有產生匯出檔：' . $file );
	}
	$h    = fopen( $file, 'r' );
	$head = (array) fgetcsv( $h, 0, ',', '"', '' );
	$head = array_map( 'strval', array_replace( $head, [ 0 => preg_replace( '/^\xEF\xBB\xBF/', '', (string) $head[0] ) ] ) );
	$rows = [];
	while ( false !== ( $row = fgetcsv( $h, 0, ',', '"', '' ) ) ) { // phpcs:ignore
		$rows[] = array_combine( $head, array_map( 'strval', $row ) );
	}
	fclose( $h );
	wp_delete_file( $file );
	return $rows;
};
/** 檔案放進媒體庫。 */
$t_put = static function ( string $name, string $raw ) use ( &$t_atts, $t_tag ): int {
	$path = trailingslashit( wp_upload_dir()['path'] ) . $t_tag . '-' . count( $t_atts ) . '-' . $name;
	file_put_contents( $path, $raw );
	$id       = (int) wp_insert_attachment( [ 'post_title' => $t_tag . ' 檔案', 'post_mime_type' => (string) ( wp_check_filetype( $path )['type'] ?: 'text/csv' ), 'post_status' => 'inherit' ], $path );
	$t_atts[] = $id;
	return $id;
};
$t_csv = static function ( array $rows ) use ( $t_put ): array {
	$h = fopen( 'php://temp', 'w+' );
	fwrite( $h, "\xEF\xBB\xBF" );
	fputcsv( $h, array_keys( $rows[0] ), ',', '"', '' );
	foreach ( $rows as $row ) {
		fputcsv( $h, array_values( $row ), ',', '"', '' );
	}
	rewind( $h );
	return [ 'attachment_id' => $t_put( 'rows.csv', (string) stream_get_contents( $h ) ) ];
};
/** 最簡單的 .xlsx：數量與金額是數字，其他是文字；空白的格子不寫。 */
$t_xlsx = static function ( array $rows ) use ( $t_put ): array {
	$number = [ 'ID', '售價', '特價', '庫存數量', '規格ID', '規格售價', '規格特價', '規格庫存', '匯出時的庫存', '匯出時的規格庫存' ];
	$xml    = '';
	foreach ( array_merge( [ array_combine( array_keys( $rows[0] ), array_keys( $rows[0] ) ) ], $rows ) as $r => $row ) {
		$xml .= '<row r="' . ( $r + 1 ) . '">';
		$col  = 0;
		foreach ( $row as $name => $v ) {
			$ref = ( $col > 25 ? 'A' . chr( 65 + $col - 26 ) : chr( 65 + $col ) ) . ( $r + 1 );
			++$col;
			if ( '' !== $v ) {
				$xml .= $r > 0 && in_array( $name, $number, true ) && is_numeric( $v ) ? "<c r=\"{$ref}\"><v>" . ( $v + 0 ) . '</v></c>' : "<c r=\"{$ref}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . htmlspecialchars( $v, ENT_XML1 | ENT_SUBSTITUTE ) . '</t></is></c>';
			}
		}
		$xml .= '</row>';
	}
	$main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	$rel  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	$file = wp_tempnam( 'ysmcp160y' );
	$zip  = new \ZipArchive();
	$zip->open( $file, \ZipArchive::OVERWRITE );
	$zip->addFromString( '[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>' );
	$zip->addFromString( '_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>' );
	$zip->addFromString( 'xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheets><sheet name="商品" sheetId="1" r:id="r1"/></sheets></workbook>' );
	$zip->addFromString( 'xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="' . $rel . '/worksheet" Target="worksheets/sheet1.xml"/></Relationships>' );
	$zip->addFromString( 'xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="' . $main . '"><sheetData>' . $xml . '</sheetData></worksheet>' );
	$zip->close();
	$raw = (string) file_get_contents( $file );
	wp_delete_file( $file );
	return [ 'attachment_id' => $t_put( 'rows.xlsx', $raw ) ];
};
/**
 * dry_run → 送出開單 → 網站管理員核准 → 帶單號重送。
 *
 * @return array{dry: array, open: array, ticket: int, preview: array|null, sent: array, job: string}
 */
$t_send = static function ( array $in, ?callable $between = null ) use ( $t_call, &$t_user, &$t_jobs ): array {
	$dry = $t_call( 'products-import-file', $in + [ 'dry_run' => true ] );
	$in += [ 'expected_rows' => (int) ( $dry['data']['total_rows'] ?? 0 ), 'file_hash' => (string) ( $dry['data']['file_hash'] ?? '' ) ];
	$out = [ 'dry' => $dry, 'open' => $t_call( 'products-import-file', $in ), 'ticket' => 0, 'preview' => null, 'sent' => [], 'job' => '' ];
	if ( 1 !== preg_match( '/核准單 #(\d+)/u', $out['open']['text'], $m ) ) {
		return $out;
	}
	$out['ticket']  = (int) $m[1];
	$out['preview'] = YSApprovalPreview::decode( (string) ( YSApprovalRepository::find( $out['ticket'] )['human_preview'] ?? '' ) );
	YSApprovalRepository::approve( $out['ticket'], $t_user, 1 );
	if ( null !== $between ) {
		$between();
	}
	$out['sent'] = $t_call( 'products-import-file', $in + [ YSToolCatalog::APPROVAL_ARG => $out['ticket'] ] );
	$out['job']  = (string) ( $out['sent']['data']['job_id'] ?? '' );
	if ( '' !== $out['job'] ) {
		$t_jobs[] = $out['job'];
		YSImportJobs::unschedule( $out['job'] ); // 不讓網站的背景排程先跑，這裡自己跑。
	}
	return $out;
};
/** 跑到完（網站的背景排程剛好在跑就等它），回查進度的結果（全部的列，行號 => 結果）。 */
$t_run = static function ( string $job ) use ( $t_call ): array {
	for ( $i = 0; $i < 60 && '' !== $job; $i++ ) {
		YSImportJobs::run_now( $job );
		if ( ! in_array( (string) ( YSImportJobs::get( $job )['status'] ?? '' ), [ YSImportJobs::STATUS_QUEUED, YSImportJobs::STATUS_RUNNING ], true ) ) {
			break;
		}
		sleep( 2 );
	}
	$got        = $t_call( 'import-job-get', [ 'job_id' => $job, 'only' => 'all', 'limit' => 100 ] );
	$got['row'] = array_column( (array) ( $got['data']['rows'] ?? [] ), null, 'row' );
	return $got;
};
$t_product  = static fn( string $sku ): array => (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t_p}products WHERE sku = %s AND status <> 'trash' ORDER BY id LIMIT 1", $sku ), ARRAY_A ); // phpcs:ignore
$t_count    = static fn( string $sku ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_p}products WHERE sku = %s", $sku ) ); // phpcs:ignore
$t_variants = static fn( int $id ): array => (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t_p}product_variants WHERE product_id = %d ORDER BY sort_order, id", $id ), ARRAY_A ); // phpcs:ignore
$t_same_but = static function ( array $before, array $after, array $fields ): array {
	$diff = [];
	foreach ( $before as $k => $v ) {
		if ( ( $after[ $k ] ?? null ) !== $v && ! in_array( $k, array_merge( $fields, [ 'updated_at' ] ), true ) ) {
			$diff[ $k ] = [ $v, $after[ $k ] ?? null ];
		}
	}
	return $diff;
};
$t_same_num = static fn( $a, $b ): bool => null !== $a && abs( (float) $a - (float) $b ) < 0.001;

try {
	/* ═══════ 0. 帳號、代理、測試商品 ═══════ */
	$u = wp_insert_user( [ 'user_login' => $t_tag, 'user_email' => $t_tag . '@example.invalid', 'user_pass' => wp_generate_password( 24, false ), 'role' => 'administrator' ] );
	if ( is_wp_error( $u ) ) {
		throw new \RuntimeException( '建立測試帳號失敗：' . $u->get_error_message() );
	}
	$t_user = (int) $u;
	wp_set_current_user( $t_user );
	$a = YSAgentRepository::create( [ 'name' => $t_tag, 'user_id' => $t_user ], $t_user );
	if ( ! is_array( $a ) ) {
		throw new \RuntimeException( '建立代理失敗' );
	}
	$t_agent = (int) $a[0];
	foreach ( [ 'products-import', 'products-import-file', 'import-job-get', 'import-job-cancel', 'product-variants-update', 'product-price-update' ] as $tool ) {
		YSGrantRepository::set( $t_agent, 'ys-mcp/yscart-' . $tool, 'auto', YSGrantRepository::SET_BY_ADMIN );
	}
	YSGrantRepository::set( $t_agent, 'ys-mcp/yscart-product-create', 'approval', YSGrantRepository::SET_BY_ADMIN ); // 新增商品平常不用核准：這裡設成要核准，看寫錯的會不會開單。
	YSRequestContext::set( (array) YSAgentRepository::find( $t_agent ), '127.0.0.1' );

	$made = $t_call(
		'products-import',
		[
			'rows' => [
				[ 'sku' => $t_tag . '-a', 'title' => $t_tag . ' 帆布袋', 'price' => 390, 'sale_price' => 350, 'stock_qty' => 20, 'weight' => 0.3, 'short_description' => '=好用', 'description' => '<p>說明</p>' ],
				[ 'sku' => $t_tag . '-v', 'type' => 'variable', 'title' => $t_tag . ' 上衣', 'price' => 500, 'attributes' => [ [ 'name' => '顏色', 'values' => [ '紅', '藍' ] ] ], 'variants' => [ [ 'attributes' => [ '顏色' => '紅' ], 'sku' => $t_tag . '-v-r', 'price' => 500, 'stock_qty' => 5 ], [ 'attributes' => [ '顏色' => '藍' ], 'sku' => $t_tag . '-v-b', 'price' => 520, 'stock_qty' => 7 ] ] ],
				[ 'sku' => $t_zero, 'title' => $t_tag . ' 前面有 0', 'price' => 100, 'stock_qty' => 3 ],
				[ 'sku' => $t_tag . '-n', 'title' => $t_tag . ' 不管庫存', 'price' => 60 ],
			],
		]
	);
	$t_ok( '[0] 建好 4 件測試商品（草稿）', ! $made['error'] && 4 === $t_count( $t_tag . '-a' ) + $t_count( $t_tag . '-v' ) + $t_count( $t_zero ) + $t_count( $t_tag . '-n' ), $made['text'] );
	$pa = $t_product( $t_tag . '-a' );
	$pv = $t_product( $t_tag . '-v' );
	$pz = $t_product( $t_zero );
	$pn = $t_product( $t_tag . '-n' );
	if ( [] === $pa || [] === $pv || [] === $pz || [] === $pn ) {
		throw new \RuntimeException( '測試商品沒有建好，後面的測項不跑。' );
	}
	$own  = array_map( 'intval', [ $pa['id'], $pv['id'], $pz['id'], $pn['id'] ] );
	$mine = static fn( array $rows ): array => array_values( array_filter( $rows, static fn( array $r ): bool => in_array( (int) $r['ID'], $own, true ) ) );

	/* ═══════ 1. 註冊 ═══════ */
	$w = wp_get_ability( 'ys-mcp/yscart-products-import-file' );
	$g = wp_get_ability( 'ys-mcp/yscart-import-job-get' );
	$c = wp_get_ability( 'ys-mcp/yscart-import-job-cancel' );
	$t_ok( '[1] 三支工具有註冊', null !== $w && null !== $g && null !== $c );
	if ( null === $w || null === $g || null === $c ) {
		throw new \RuntimeException( '工具沒有註冊，後面的測項不跑。' );
	}
	$t_ok(
		'[1] 風險、核准條件、輸入結構',
		YSAbilityPolicy::RISK_WRITE === $w->get_meta_item( 'ys_risk' ) && YSAbilityPolicy::RISK_READ === $g->get_meta_item( 'ys_risk' ) && YSAbilityPolicy::RISK_WRITE === $c->get_meta_item( 'ys_risk' )
			&& is_callable( $w->get_meta_item( 'ys_approval_when' ) ) && is_callable( $w->get_meta_item( 'ys_risk_when' ) ) && is_callable( $w->get_meta_item( 'ys_preview' ) )
			&& false === ( $w->get_input_schema()['additionalProperties'] ?? null ) && isset( $w->get_input_schema()['properties']['sheet'], $w->get_input_schema()['properties']['header_row'] )
	);

	/* ═══════ 2. 整個網站的匯出檔原封不動匯回 ═══════ */
	$rows  = $t_export();
	$count = count( array_unique( array_column( $rows, 'ID' ) ) );
	if ( $count > 5000 || count( $rows ) > 20000 ) {
		echo "SKIP [2] 整個網站的匯出檔：{$count} 件，超過一個檔案的上限\n";
	} else {
		$in  = $t_csv( $rows );
		$t   = microtime( true );
		$dry = $t_call( 'products-import-file', $in + [ 'dry_run' => true ] );
		$t_ok( "[2] 整個網站的匯出檔（{$count} 件、" . count( $rows ) . ' 列、' . count( $rows[0] ) . ' 欄）原封不動匯回：全部略過', ! $dry['error'] && $count === (int) $dry['data']['total_rows'] && $count === (int) $dry['data']['estimate']['skip'], $dry['error'] ? $dry['text'] : [ $dry['data']['estimate'], array_slice( $dry['data']['rows'], 0, 5 ), array_slice( $dry['data']['problems'], 0, 5 ) ] );
		$t_say( sprintf( '整個網站比對 %.1f 秒、最多用 %d MB 記憶體', microtime( true ) - $t, memory_get_peak_usage() / 1048576 ) );
		$run = $t_call( 'products-import-file', $in + [ 'expected_rows' => $count, 'file_hash' => (string) ( $dry['data']['file_hash'] ?? '' ) ] );
		$t_ok( '[2] 沒有要改的：不開核准單', $run['error'] && false !== strpos( $run['text'], '檔案裡沒有要寫的' ), $run['text'] );
	}

	/* ═══════ 3. 改幾格 ═══════ */
	$base = $mine( $t_export() );
	$edit = $base;
	$vr   = $t_variants( (int) $pv['id'] );
	foreach ( $edit as $i => $r ) {
		if ( $r['ID'] === $pa['id'] ) {
			$edit[ $i ] = array_replace( $r, [ '售價' => '380', '庫存數量' => '25' ] );
		} elseif ( $r['ID'] === $pz['id'] ) {
			$edit[ $i ] = array_replace( $r, [ 'SKU' => ltrim( $t_zero, '0' ), '商品名稱' => $t_tag . ' 改過名稱' ] ); // 試算表把前面的 0 拿掉。
		} elseif ( $r['規格ID'] === $vr[0]['id'] ) {
			$edit[ $i ] = array_replace( $r, [ '規格售價' => '510', '規格庫存' => '9' ] );
		}
	}
	// 3.0.5 的匯出檔沒有「匯出時的庫存」，要改庫存得說以檔案為準。
	$in  = $t_csv( $edit ) + ( isset( $edit[0]['匯出時的庫存'] ) ? [] : [ 'overwrite_stock' => true ] );
	$got = $t_send( $in );
	$t_ok( '[3] dry_run：更新 3 件、略過 1 件、2 件會改價格、2 件會改庫存', ! $got['dry']['error'] && [ 'create' => 0, 'update' => 3, 'skip' => 1, 'error' => 0, 'price_changes' => 2, 'publish' => 0, 'stock_changes' => 2, 'zero_price' => 0 ] === $got['dry']['data']['estimate'], $got['dry']['data'] ?: $got['dry']['text'] );
	$t_ok( '[3] 貨號前面的 0 不見：說明保留原本的', false !== strpos( (string) wp_json_encode( $got['dry']['data']['rows'] ?? [], JSON_UNESCAPED_UNICODE ), "是試算表把「{$t_zero}」改掉的寫法" ), $got['dry']['data']['rows'] ?? [] );
	$card = (string) wp_json_encode( $got['preview'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$t_ok( '[3] 開了核准單：檔名、件數、改前 → 改後', $got['ticket'] > 0 && false !== strpos( $card, 'rows.csv' ) && false !== strpos( $card, '更新 3 件' ) && false !== strpos( $card, '售價：390 → 380' ), $got['open']['text'] . $card );
	$t    = microtime( true );
	$done = $t_run( $got['job'] );
	$t_say( sprintf( '背景寫 3 件花 %.1f 秒', microtime( true ) - $t ) );
	$t_ok( '[3] 背景寫好：3 件更新、1 件略過', 'done' === ( $done['data']['status'] ?? '' ) && 3 === (int) ( $done['data']['progress']['updated'] ?? -1 ) && 1 === (int) ( $done['data']['progress']['skipped'] ?? -1 ), $done['data'] ?: $done['text'] . $got['sent']['text'] );
	$na = $t_product( $t_tag . '-a' );
	$nz = $t_product( $t_zero );
	$nv = $t_variants( (int) $pv['id'] );
	$t_ok( '[3] 一般商品：價格 380、庫存 25，其他欄都沒動', $t_same_num( $na['price'] ?? null, 380 ) && 25 === (int) $na['stock_qty'] && [] === $t_same_but( $pa, $na, [ 'price', 'stock_qty' ] ), [ $na['price'] ?? null, $na['stock_qty'] ?? null, $t_same_but( $pa, $na, [ 'price', 'stock_qty' ] ) ] );
	$t_ok( '[3] 貨號前面的 0 還在、名稱改了，其他欄都沒動', $t_tag . ' 改過名稱' === ( $nz['title'] ?? '' ) && [] === $t_same_but( $pz, $nz, [ 'title' ] ), $t_same_but( $pz, $nz, [ 'title' ] ) );
	$t_ok( '[3] 規格：第一個價格 510、庫存 9，第二個沒動', $t_same_num( $nv[0]['price'] ?? null, 510 ) && 9 === (int) $nv[0]['stock_qty'] && [] === $t_same_but( $vr[0], $nv[0], [ 'price', 'stock_qty' ] ) && [] === $t_same_but( $vr[1], $nv[1], [] ), [ $nv, $t_same_but( $vr[1], $nv[1], [] ) ] );
	$dry = $t_call( 'products-import-file', $in + [ 'dry_run' => true ] );
	$t_ok( '[3] 同一個檔案再匯入：沒有要改的', 4 === (int) ( $dry['data']['estimate']['skip'] ?? -1 ), $dry['data'] ?: $dry['text'] );

	/* ═══════ 4. 核准之後商品被改過 ═══════ */
	$edit = $mine( $t_export() );
	foreach ( $edit as $i => $r ) {
		$edit[ $i ] = $r['ID'] === $pa['id'] ? array_replace( $r, [ '售價' => '370' ] ) : ( $r['ID'] === $pn['id'] ? array_replace( $r, [ '售價' => '65' ] ) : ( $r['ID'] === $pz['id'] ? array_replace( $r, [ '售價' => '110' ] ) : $r ) );
	}
	$got = $t_send(
		$t_csv( $edit ),
		static function () use ( $wpdb, $t_p, $pa ): void {
			$wpdb->update( $t_p . 'products', [ 'price' => '381.00' ], [ 'id' => (int) $pa['id'] ] ); // phpcs:ignore
		}
	);
	$wpdb->update( $t_p . 'products', [ 'price' => '101.00' ], [ 'id' => (int) $pz['id'] ] ); // phpcs:ignore
	$done = $t_run( $got['job'] );
	$text = (string) wp_json_encode( $done['data'], JSON_UNESCAPED_UNICODE );
	$t_ok( '[4] 核准後、排隊時被改過的兩件不寫並說明，另一件照寫', 2 === (int) ( $done['data']['progress']['failed'] ?? -1 ) && 1 === (int) ( $done['data']['progress']['updated'] ?? -1 ) && 2 === substr_count( $text, YSCartImportFileRunner::CHANGED ), $text . $got['sent']['text'] );
	$t_ok( '[4] 讀回', $t_same_num( $t_product( $t_tag . '-a' )['price'], 381 ) && $t_same_num( $t_product( $t_zero )['price'], 101 ) && $t_same_num( $t_product( $t_tag . '-n' )['price'], 65 ) );

	/* ═══════ 5. 自己的表格新增 ═══════ */
	$png  = $t_put( 'pic.png', (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ) ); // phpcs:ignore
	$map  = [ '品名' => 'title', '貨號' => 'sku', '父商品' => 'parent', '顏色' => 'attribute.顏色', '價格' => 'price', '數量' => 'stock_qty', '圖片' => 'image' ];
	$line = static fn( array $v ): array => array_replace( array_fill_keys( array_keys( $map ), '' ), $v );
	$new  = [
		$line( [ '品名' => $t_tag . ' 杯子', '貨號' => $t_tag . '-c1', '價格' => 'NT$1,250', '數量' => '8', '圖片' => (string) $png ] ),
		$line( [ '品名' => $t_tag . ' 帽子', '貨號' => $t_tag . '-c2' ] ),
		$line( [ '父商品' => $t_tag . '-c2', '貨號' => $t_tag . '-c2-r', '顏色' => '紅', '價格' => '300', '數量' => '4' ] ),
		$line( [ '父商品' => $t_tag . '-c2', '貨號' => $t_tag . '-c2-b', '顏色' => '藍', '價格' => '310', '數量' => '6' ] ),
		$line( [ '品名' => $t_tag . ' 圖壞掉', '貨號' => $t_tag . '-c3', '價格' => '10', '圖片' => 'https://img.example.invalid/x.jpg' ] ),
		$line( [ '品名' => $t_tag . ' 沒有貨號', '價格' => '10' ] ),
	];
	$in   = $t_csv( $new ) + [ 'format' => 'custom', 'mapping' => $map ];
	$got  = $t_send( $in );
	$t_ok( '[5] dry_run：新增 3 件，沒有貨號的不合格', 3 === (int) ( $got['dry']['data']['estimate']['create'] ?? -1 ) && 1 === (int) ( $got['dry']['data']['estimate']['error'] ?? -1 ), $got['dry']['data'] ?: $got['dry']['text'] );
	$done = $t_run( $got['job'] );
	$c1   = $t_product( $t_tag . '-c1' );
	$c2   = $t_product( $t_tag . '-c2' );
	$cv   = [] === $c2 ? [] : $t_variants( (int) $c2['id'] );
	$t_ok( '[5] 新增兩件；圖片下載失敗、沒有貨號的兩件標失敗', 2 === (int) ( $done['data']['progress']['created'] ?? -1 ) && 2 === (int) ( $done['data']['progress']['failed'] ?? -1 ) && 0 === $t_count( $t_tag . '-c3' ), $done['data'] ?: $done['text'] . $got['sent']['text'] );
	$t_ok( '[5] 讀回：草稿、價格、庫存、圖片、規格', 'draft' === ( $c1['status'] ?? '' ) && $t_same_num( $c1['price'], 1250 ) && 8 === (int) $c1['stock_qty'] && '' !== (string) $c1['image_url'] && 'variable' === ( $c2['type'] ?? '' ) && 2 === count( $cv ) && $t_same_num( $cv[1]['price'], 310 ) && 6 === (int) $cv[1]['stock_qty'], [ $c1, $c2, $cv ] );
	$dry = $t_call( 'products-import-file', $in + [ 'dry_run' => true ] );
	$t_ok( '[5] 同一個檔案再匯入：建好的兩件沒有要改的，不會多建', 1 === (int) ( $dry['data']['estimate']['create'] ?? -1 ) && 2 === (int) ( $dry['data']['estimate']['skip'] ?? -1 ), $dry['data'] ?: $dry['text'] );

	/* ═══════ 6. 程序中斷過的那一件 ═══════ */
	$two = [ $line( [ '品名' => $t_tag . ' 中斷一', '貨號' => $t_tag . '-k1', '價格' => '10' ] ), $line( [ '品名' => $t_tag . ' 中斷二', '貨號' => $t_tag . '-k2', '價格' => '20' ] ) ];
	$got = $t_send( $t_csv( $two ) + [ 'format' => 'custom', 'mapping' => $map ] );
	// 第一件其實建好了，但程序在記結果之前被砍掉：進行中的紀錄還在。
	$t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_tag . '-k1', 'title' => $t_tag . ' 中斷一', 'price' => 10 ] ] ] );
	YSImportJobs::set_part( $got['job'], 'w', [ 'base' => 0, 'inflight' => 0, 'attempts' => 1, 'done' => [] ] );
	$done = $t_run( $got['job'] );
	$t_ok( '[6] 已經建好的那一件不再新增，標「可能已經寫入」；後面的照做', 1 === $t_count( $t_tag . '-k1' ) && 1 === $t_count( $t_tag . '-k2' ) && 1 === (int) ( $done['data']['progress']['uncertain'] ?? -1 ) && 1 === (int) ( $done['data']['progress']['created'] ?? -1 ), $done['data'] ?: $done['text'] . $got['sent']['text'] );

	/* ═══════ 7. 鎖、取消、代理停用 ═══════ */
	$edit = $mine( $t_export() );
	foreach ( $edit as $i => $r ) {
		$edit[ $i ] = $r['ID'] === $pn['id'] ? array_replace( $r, [ '售價' => '66' ] ) : $r;
	}
	$in  = $t_csv( $edit );
	$got = $t_send( $in );
	$db2 = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$db2->get_var( $db2->prepare( 'SELECT GET_LOCK(%s, 0)', YSCartImportTools::lock_name() ) );
	YSImportJobs::run_now( $got['job'] );
	$job = (array) YSImportJobs::get( $got['job'] );
	$t_ok( '[7] 批次上架正在執行：先不做，不算失敗', in_array( $job['status'] ?? '', [ 'queued', 'running' ], true ) && $t_same_num( $t_product( $t_tag . '-n' )['price'], 65 ), $job );
	$db2->get_var( $db2->prepare( 'SELECT RELEASE_LOCK(%s)', YSCartImportTools::lock_name() ) );
	$db2->close();
	$stop = $t_call( 'import-job-cancel', [ 'job_id' => $got['job'] ] );
	$done = $t_run( $got['job'] );
	$t_ok( '[7] 取消：沒有寫', ! $stop['error'] && 'cancelled' === ( $done['data']['status'] ?? '' ) && $t_same_num( $t_product( $t_tag . '-n' )['price'], 65 ), [ $stop['text'], $done['data'] ] );

	/* ═══════ 8. .xlsx ═══════ */
	if ( class_exists( 'ZipArchive' ) ) {
		$dry = $t_call( 'products-import-file', $t_xlsx( $mine( $t_export() ) ) + [ 'dry_run' => true ] );
		$t_ok( '[8] .xlsx 原封不動：全部略過，寫明用哪張表、哪一列當欄名', 4 === (int) ( $dry['data']['estimate']['skip'] ?? -1 ) && '商品' === ( $dry['data']['sheet'] ?? '' ) && 1 === (int) ( $dry['data']['header_row'] ?? 0 ), $dry['data'] ?: $dry['text'] );
		$got  = $t_send( $t_xlsx( $edit ) );
		$done = $t_run( $got['job'] );
		$t_ok( '[8] .xlsx 改價：核准後寫好', 1 === (int) ( $done['data']['progress']['updated'] ?? -1 ) && $t_same_num( $t_product( $t_tag . '-n' )['price'], 66 ), $done['data'] ?: $done['text'] . $got['sent']['text'] );
	} else {
		echo "SKIP [8] .xlsx：測具要 ZipArchive 才能產生檔案\n";
	}

	/* ═══════ 10. 新規格的特價期間 ═══════ */
	$map2 = $map + [ '特價' => 'sale_price', '起' => 'sale_price_from', '迄' => 'sale_price_to', '尺寸' => 'attribute.尺寸', '重' => 'weight', '成本' => 'cost_price', '狀態' => 'status', '簡述' => 'short_description' ];
	$cell = static fn( array $v ): array => array_replace( array_fill_keys( array_keys( $map2 ), '' ), $v );
	$mine2 = static fn( array $rows, array $more = [] ): array => $t_csv( $rows ) + $more + [ 'format' => 'custom', 'mapping' => $map2 ];
	$dry2  = static fn( array $in ): array => $t_call( 'products-import-file', $in + [ 'dry_run' => true ] );
	$est   = static fn( array $dry, string $key ): int => (int) ( $dry['data']['estimate'][ $key ] ?? -1 );
	$json  = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$cost  = YSCartImportSite::costs();
	$day   = static fn( string $when ): string => wp_date( 'Y-m-d', strtotime( $when ) );
	$when  = [ '未來' => [ '+30 days', '+40 days', 530 ], '進行中' => [ '-5 days', '+5 days', 100 ], '已結束' => [ '-40 days', '-30 days', 530 ] ];
	$rows  = [ $cell( [ '貨號' => $t_tag . '-s', '品名' => $t_tag . ' 特價期間' ] ) ];
	foreach ( [ '-s', '-v' ] as $p ) {
		foreach ( $when as $name => [ $from, $to ] ) {
			$rows[] = $cell( [ '父商品' => $t_tag . $p, '貨號' => $t_tag . $p . '-' . count( $rows ), '顏色' => $name, '價格' => '530', '特價' => '100', '起' => $day( $from ), '迄' => $day( $to ), '數量' => '8', '重' => '0.5' ] + ( $cost ? [ '成本' => '60' ] : [] ) );
		}
	}
	$in   = $mine2( $rows );
	$got  = $t_send( $in );
	$done = $t_run( $got['job'] );
	$t_ok( '[10] 新增一件多規格、幫既有的加 3 個規格，都寫好', 1 === (int) ( $done['data']['progress']['created'] ?? -1 ) && 1 === (int) ( $done['data']['progress']['updated'] ?? -1 ), $done['data'] ?: $done['text'] . $got['open']['text'] );
	foreach ( [ '-s' => '新增的多規格', '-v' => '既有商品加規格' ] as $p => $what ) {
		$pid  = (int) ( $t_product( $t_tag . $p )['id'] ?? 0 );
		$sell = [];
		$rest = [];
		foreach ( 0 === $pid ? [] : $t_variants( $pid ) as $v ) {
			$name = (string) ( json_decode( (string) $v['attributes'], true )['顏色'] ?? '' );
			if ( isset( $when[ $name ] ) ) {
				$sell[ $name ] = (int) YSProduct::get_variant_current_price( (object) $v, YSCartProductTools::fresh_product( $pid ) );
				$rest[]        = $t_same_num( $v['sale_price'], 100 ) && $day( $when[ $name ][0] ) === substr( (string) $v['sale_price_from'], 0, 10 ) && $day( $when[ $name ][1] ) === substr( (string) $v['sale_price_to'], 0, 10 ) && $t_same_num( $v['weight'], 0.5 ) && 8 === (int) $v['stock_qty'];
			}
		}
		$t_ok( "[10] {$what}：YS CART 現在賣的價格，還沒開始與已結束的賣原價、進行中的賣特價", array_map( static fn( array $w ): int => $w[2], $when ) === $sell, $sell );
		$t_ok( "[10] {$what}：特價、期間、重量、庫存都照檔案", [ true, true, true ] === $rest, 0 === $pid ? [] : $t_variants( $pid ) );
	}
	$t_ok( '[10] 同一個檔案再匯入：沒有要改的', 2 === $est( $dry2( $in ), 'skip' ), $dry2( $in )['data'] );

	/* ═══════ 11. 貨號 ═══════ */
	$dry = $dry2(
		$mine2(
			[
				$cell( [ '貨號' => $t_tag . '-v-r', '品名' => $t_tag . ' 其實是規格', '價格' => '1' ] ),
				$cell( [ '父商品' => $t_tag . '-s', '貨號' => $t_tag . '-a', '顏色' => '白', '價格' => '1' ] ),
				$cell( [ '貨號' => mb_convert_kana( $t_tag . '-n', 'AS' ), '品名' => $t_tag . ' 全形', '價格' => '1' ] ),
			]
		)
	);
	$text = $json( $dry['data']['problems'] ?? [] );
	$t_ok( '[11] 規格的貨號、別件商品的貨號、全形的貨號：都不合格，沒有當成新商品', 3 === $est( $dry, 'error' ) && 0 === $est( $dry, 'create' ), $dry['data'] ?: $dry['text'] );
	$t_ok( '[11] 說是哪一件的、怎麼改', false !== strpos( $text, '的貨號，不是新商品' ) && false !== strpos( $text, "已經是商品 #{$pa['id']}" ) && false !== strpos( $text, "全形字，網站上的寫法是「{$t_tag}-n」" ), $text );

	/* ═══════ 12. 加規格不會加兩次 ═══════ */
	$t_call(
		'products-import',
		[
			'rows' => [
				[ 'sku' => $t_tag . '-w', 'type' => 'variable', 'title' => $t_tag . ' 兩種屬性', 'price' => 500, 'attributes' => [ [ 'name' => '顏色', 'values' => [ '紅', '藍' ] ], [ 'name' => '尺寸', 'values' => [ 'M', 'L' ] ] ], 'variants' => [ [ 'attributes' => [ '顏色' => '紅', '尺寸' => 'M' ], 'sku' => $t_tag . '-w-rm', 'price' => 500, 'stock_qty' => 5 ], [ 'attributes' => [ '顏色' => '藍', '尺寸' => 'L' ], 'sku' => $t_tag . '-w-bl', 'price' => 520, 'stock_qty' => 7 ] ] ],
			],
		]
	);
	$wid   = (int) ( $t_product( $t_tag . '-w' )['id'] ?? 0 );
	$black = static fn( string $size ): array => array_values( array_filter( $t_variants( $wid ), static fn( array $v ): bool => [ '顏色' => '黑', '尺寸' => $size ] == array_map( 'trim', (array) json_decode( (string) $v['attributes'], true ) ) ) ); // phpcs:ignore
	$other = static function ( string $size, string $sku, array $attrs ) use ( $wpdb, $t_p, $t_variants, $wid ): void {
		// 別人剛加好的規格：抄一列既有的，改屬性與貨號。
		$row = array_diff_key( (array) $t_variants( $wid )[0], [ 'id' => 1 ] );
		$wpdb->insert( $t_p . 'product_variants', array_replace( $row, [ 'attributes' => wp_json_encode( $attrs, JSON_UNESCAPED_UNICODE ), 'label' => "黑 / {$size}", 'sku' => $sku ] ) ); // phpcs:ignore
		YSCartProductTools::fresh_product( $wid );
	};
	$mix = static fn( string $size, string $price ): array => [ $cell( [ '父商品' => $t_tag . '-w', '顏色' => '紅', '尺寸' => 'M', '價格' => $price ] ), $cell( [ '父商品' => $t_tag . '-w', '貨號' => $t_tag . '-w-k' . strtolower( $size ), '顏色' => '黑', '尺寸' => $size, '價格' => '530', '數量' => '8' ] ) ];
	$got = $t_send( $mine2( $mix( 'M', '505' ) ) );
	$other( 'M', $t_tag . '-w-x', [ '尺寸' => 'M ', '顏色' => '黑' ] );
	$done = $t_run( $got['job'] );
	$t_ok( '[12] 核准之後別人加了同一個規格（屬性順序不同）：不再加，同一件的改價也不寫', 1 === count( $black( 'M' ) ) && 1 === (int) ( $done['data']['progress']['failed'] ?? -1 ) && $t_same_num( $t_variants( $wid )[0]['price'], 500 ) && false !== strpos( $json( $done['row'] ), '核准之後已經有人加了這個規格' ), [ $done['data'] ?: $got['open']['text'], $black( 'M' ) ] );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$t_p}product_variants WHERE product_id = %d AND sku = %s", $wid, $t_tag . '-w-x' ) ); // phpcs:ignore
	YSCartProductTools::fresh_product( $wid );
	$in  = $mine2( $mix( 'M', '505' ) );
	$one = $t_send( $in );
	$two = $t_send( $in );
	$a1  = $t_run( $one['job'] );
	$a2  = $t_run( $two['job'] );
	$t_ok( '[12] 同一份檔案送了兩個工作：規格只加一次，改價有寫', 1 === count( $black( 'M' ) ) && 1 === (int) ( $a1['data']['progress']['updated'] ?? -1 ) && 1 === (int) ( $a2['data']['progress']['failed'] ?? -1 ) && $t_same_num( $t_variants( $wid )[0]['price'], 505 ), [ $a1['data'], $a2['data'], $two['open']['text'] ] );
	$got = $t_send( $mine2( $mix( 'L', '506' ) ) );
	$other( 'L', $t_tag . '-w-kl', [ '顏色' => '黑', '尺寸' => 'L' ] );
	YSImportJobs::set_part( $got['job'], 'w', [ 'base' => 0, 'inflight' => 0, 'attempts' => 1, 'done' => [] ] );
	$done = $t_run( $got['job'] );
	$t_ok( '[12] 規格加好了、還沒記結果就中斷：不再加，標「可能已經寫入」，說是哪個規格', 1 === count( $black( 'L' ) ) && 1 === (int) ( $done['data']['progress']['uncertain'] ?? -1 ) && false !== strpos( $json( $done['row'] ), '黑 / L' ) && false === strpos( $json( $done['row'] ), '沒有寫入' ), $done['data'] ?: $got['open']['text'] );

	/* ═══════ 13. 簡短描述的 HTML ═══════ */
	$html = '<ul><li>有機</li><li>無糖</li></ul><p><a href="https://example.com/a">看更多</a></p>';
	foreach ( [ $pa['id'], $wid ] as $id ) {
		$wpdb->update( $t_p . 'products', [ 'short_description' => $html ], [ 'id' => (int) $id ] ); // phpcs:ignore
		YSCartProductTools::fresh_product( (int) $id );
	}
	$short = static fn( int $id ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT short_description FROM {$t_p}products WHERE id = %d", $id ) ); // phpcs:ignore
	$hash  = static fn( int $id ): string => YSCartEnv::product_hash( YSCartProductTools::fresh_product( $id ) );
	$aid   = (int) $pa['id'];
	$got   = $t_send( $mine2( [ $cell( [ '貨號' => $t_tag . '-a', '品名' => $t_tag . ' 帆布袋二' ] ), $cell( [ '父商品' => $t_tag . '-w', '顏色' => '紅', '尺寸' => 'M', '價格' => '507' ] ) ] ) );
	$done  = $t_run( $got['job'] );
	$t_ok( '[13] 檔案匯入只改名稱、只改規格售價：簡短描述的清單與連結都還在', 2 === (int) ( $done['data']['progress']['updated'] ?? -1 ) && $html === $short( $aid ) && $html === $short( $wid ), [ $done['data'], $short( $aid ), $short( $wid ) ] );
	$r = YSCartProductTools::update( [ 'product_id' => $aid, 'expected_hash' => $hash( $aid ), 'title' => $t_tag . ' 帆布袋三' ] );
	$t_ok( '[13] 單件工具只改名稱：簡短描述還在', ! is_wp_error( $r ) && $t_tag . ' 帆布袋三' === ( $t_product( $t_tag . '-a' )['title'] ?? '' ) && $html === $short( $aid ), is_wp_error( $r ) ? $r : [ $r, $short( $aid ) ] );
	$r = YSCartProductTools::update_variants( [ 'product_id' => $wid, 'expected_hash' => $hash( $wid ), 'update' => [ [ 'variant_id' => (int) $t_variants( $wid )[0]['id'], 'price' => '508' ] ] ] );
	$t_ok( '[13] 單件工具只改規格售價：簡短描述還在', ! is_wp_error( $r ) && $t_same_num( $t_variants( $wid )[0]['price'], 508 ) && $html === $short( $wid ), is_wp_error( $r ) ? $r : [ $r, $short( $wid ) ] );
	$tabs = YSCartTabTools::product_get( [ 'product_id' => $aid ] );
	$r    = is_wp_error( $tabs ) ? $tabs : YSCartTabTools::product_update( [ 'product_id' => $aid, 'expected_baseline' => (string) $tabs['baseline'], 'custom' => [ [ 'title' => '規格表', 'content' => '<p>內容</p>', 'active' => true ] ] ] );
	$t_ok( '[13] 單件工具只改頁籤：簡短描述還在', ! is_wp_error( $r ) && 1 === count( (array) ( YSCartTabTools::product_get( [ 'product_id' => $aid ] )['custom'] ?? [] ) ) && $html === $short( $aid ), is_wp_error( $r ) ? $r : [ $r, $short( $aid ) ] );
	$new  = '<ul><li>新的一項</li><li>第二項</li></ul>';
	$got  = $t_send( $mine2( [ $cell( [ '貨號' => $t_tag . '-a', '簡述' => $new ] ), $cell( [ '貨號' => $t_tag . '-h', '品名' => $t_tag . ' 新的有清單', '價格' => '5', '簡述' => $new ] ) ] ) );
	$done = $t_run( $got['job'] );
	$t_ok( '[13] 要改簡短描述、新商品的簡短描述：照檔案的清單存', $new === $short( $aid ) && $new === (string) ( $t_product( $t_tag . '-h' )['short_description'] ?? '' ), [ $done['data'], $short( $aid ) ] );

	/* ═══════ 14. 會變成 0 元、特價填跟售價一樣的 ═══════ */
	$got  = $t_send( $mine2( [ $cell( [ '貨號' => $t_tag . '-n', '價格' => '0' ] ), $cell( [ '貨號' => $t_tag . '-f', '品名' => $t_tag . ' 0 元', '價格' => '0' ] ), $cell( [ '父商品' => $t_tag . '-w', '顏色' => '藍', '尺寸' => 'L', '價格' => '0' ] ) ] ) );
	$rows = (array) ( $got['preview']['rows'] ?? [] );
	$lab  = array_column( $rows, 'label' );
	$at   = array_search( '會變成 0 元', $lab, true );
	$t_ok( '[14] 核准單寫明會變成 0 元的 3 件在第幾行，紅色，放在「會改價格」前面', false !== $at && 'danger' === ( $rows[ $at ]['tone'] ?? '' ) && 0 === strpos( (string) $rows[ $at ]['value'], '3 件（第 2、3、4 行）' ) && $at < array_search( '會改價格', $lab, true ), $rows ?: $got['open']['text'] );
	$t_ok( '[14] 摘要、dry_run 的 warnings 也有', false !== strpos( (string) ( $got['preview']['summary'] ?? '' ), '會變成 0 元 3 件' ) && 0 === strpos( (string) ( $got['dry']['data']['warnings'][0] ?? '' ), '會變成 0 元 3 件' ), [ $got['preview']['summary'] ?? '', $got['dry']['data'] ] );
	$t_call( 'import-job-cancel', [ 'job_id' => $got['job'] ] );
	$wpdb->update( $t_p . 'products', [ 'price' => '390.00', 'sale_price' => '350.00', 'sale_price_from' => current_time( 'Y-m-d' ) . ' 00:00:00', 'sale_price_to' => $day( '+9 days' ) . ' 23:59:59' ], [ 'id' => $aid ] ); // phpcs:ignore
	$wpdb->update( $t_p . 'product_variants', [ 'price' => '500.00', 'sale_price' => '450.00', 'sale_price_to' => $day( '+9 days' ) . ' 23:59:59' ], [ 'id' => (int) $t_variants( $wid )[0]['id'] ] ); // phpcs:ignore
	YSCartProductTools::fresh_product( $aid );
	YSCartProductTools::fresh_product( $wid );
	$rows = [ $cell( [ '貨號' => $t_tag . '-a', '特價' => '390' ] ), $cell( [ '貨號' => $t_tag . '-e', '品名' => $t_tag . ' 特價等於售價', '價格' => '1,250', '特價' => '1250', '起' => $day( '+1 day' ) ] ), $cell( [ '父商品' => $t_tag . '-w', '顏色' => '紅', '尺寸' => 'M', '價格' => '500', '特價' => '500' ] ) ];
	$got  = $t_send( $mine2( $rows ) );
	$done = $t_run( $got['job'] );
	$sale = static fn( array $r ): array => [ (string) ( $r['sale_price'] ?? '' ), (string) ( $r['sale_price_from'] ?? '' ), (string) ( $r['sale_price_to'] ?? '' ) ];
	$look = [ $sale( $t_product( $t_tag . '-a' ) ), $sale( $t_product( $t_tag . '-e' ) ), $sale( $t_variants( $wid )[0] ) ];
	$t_ok( '[14] 自己的表格特價填跟售價一樣：新增不寫特價；原本有特價的清掉，也沒有留下期間', array_fill( 0, 3, [ '', '', '' ] ) === $look && $t_same_num( $t_product( $t_tag . '-e' )['price'] ?? null, 1250 ) && ! YSProduct::is_on_sale( YSCartProductTools::fresh_product( $aid ) ), [ $look, $done['data'] ?: $got['open']['text'] ] );
	$t_ok( '[14] dry_run 說有幾件這樣處理，再匯入一次沒有要改的', 0 === strpos( (string) ( $got['dry']['data']['warnings'][0] ?? '' ), '特價跟售價一樣，當成沒有特價 3 件' ) && 3 === $est( $dry2( $mine2( $rows ) ), 'skip' ), [ $got['dry']['data']['warnings'] ?? [], $dry2( $mine2( $rows ) )['data'] ] );

	/* ═══════ 15. 匯出檔沒有「匯出時的庫存」 ═══════ */
	$rows  = array_map( static fn( array $r ): array => array_diff_key( $r, [ '匯出時的庫存' => 1, '匯出時的規格庫存' => 1 ] ), $mine( $t_export() ) );
	$stock = (int) $t_product( $t_tag . '-a' )['stock_qty'];
	foreach ( $rows as $i => $r ) {
		$rows[ $i ] = $r['ID'] === $pa['id'] ? array_replace( $r, [ '庫存數量' => (string) ( $stock + 7 ) ] ) : $r;
	}
	$in  = $t_csv( $rows );
	$dry = $dry2( $in );
	$t_ok( '[15] 庫存不同：預設不寫，說明怎麼以檔案為準', 0 === $est( $dry, 'update' ) && 0 === $est( $dry, 'stock_changes' ) && false !== strpos( $json( $dry['data']['warnings'] ?? [] ), 'overwrite_stock: true' ), $dry['data'] ?: $dry['text'] );
	$got  = $t_send( $in + [ 'overwrite_stock' => true ] );
	$done = $t_run( $got['job'] );
	$t_ok( '[15] overwrite_stock: true：改成檔案的', 1 === (int) ( $done['data']['progress']['updated'] ?? -1 ) && $stock + 7 === (int) $t_product( $t_tag . '-a' )['stock_qty'], $done['data'] ?: $got['open']['text'] );

	/* ═══════ 16. 其他 ═══════ */
	$got  = $t_send( $mine2( [ $cell( [ '貨號' => $t_tag . '-u', '品名' => $t_tag . ' 沒有售價', '狀態' => '已發佈' ] ) ] ) );
	$done = $t_run( $got['job'] );
	$row  = $t_product( $t_tag . '-u' );
	$t_ok( '[16] 已發佈但沒有售價：存成草稿，核准單不算會上架', 'draft' === ( $row['status'] ?? '' ) && 0 === (int) ( $got['dry']['data']['estimate']['publish'] ?? -1 ) && false !== strpos( $json( $got['preview'] ), '沒有售價，先存成草稿' ), [ $row['status'] ?? '', $got['dry']['data'] ?: $got['dry']['text'] ] );
	$wpdb->update( $t_p . 'products', [ 'status' => 'archived' ], [ 'id' => (int) $pn['id'] ] ); // phpcs:ignore
	$wpdb->update( $t_p . 'products', [ 'sale_price' => '350.00', 'sale_price_from' => '2026-12-01 10:30:00' ], [ 'id' => $aid ] ); // phpcs:ignore
	YSCartProductTools::fresh_product( (int) $pn['id'] );
	YSCartProductTools::fresh_product( $aid );
	$rows = $mine( $t_export() );
	$dry  = $dry2( $t_csv( $rows ) );
	$t_ok( '[16] 封存的商品、有寫到幾點的特價期間，原封不動匯回：全部略過', 4 === $est( $dry, 'skip' ), $dry['data'] ?: $dry['text'] );
	$edit = array_map( static fn( array $r ): array => $r['ID'] === $pa['id'] ? array_replace( $r, [ '重量' => '0.9' ] ) : ( $r['ID'] === $pz['id'] ? array_replace( $r, [ 'SKU' => $t_tag . '-a' ] ) : $r ), $rows );
	$dry  = $dry2( $t_csv( $edit ) );
	$t_ok( '[16] 特價期間會變成整天、貨號改成別件在用的：都有提醒', 2 === $est( $dry, 'update' ) && false !== strpos( $json( $dry['data']['rows'] ?? [] ), '這件商品的特價期間有設定到幾點，存檔後會變成整天' ) && false !== strpos( $json( $dry['data']['warnings'] ?? [] ), '改成別件已經在用的貨號 1 件' ), $dry['data'] ?: $dry['text'] );
	$twice = array_values( array_filter( $rows, static fn( array $r ): bool => $r['ID'] === $pz['id'] ) );
	$dry   = $dry2( $t_csv( [ $twice[0], array_replace( $twice[0], [ '庫存數量' => '77' ] ) ] ) );
	$t_ok( '[16] 同一件商品兩列、庫存不同：不合格', 1 === $est( $dry, 'error' ) && false !== strpos( $json( $dry['data']['problems'] ?? [] ), '第 3 行是「77」' ), $dry['data'] ?: $dry['text'] );
	$wpdb->update( $t_p . 'products', [ 'status' => 'draft' ], [ 'id' => (int) $pn['id'] ] ); // phpcs:ignore
	$wpdb->update( $t_p . 'products', [ 'sale_price_from' => null ], [ 'id' => $aid ] ); // phpcs:ignore
	YSCartProductTools::fresh_product( (int) $pn['id'] );
	YSCartProductTools::fresh_product( $aid );

	/* ═══════ 17. 排隊中的工作（這個網站用的排程：Action Scheduler 或 WP-Cron） ═══════ */
	$got = $t_send( $t_csv( array_map( static fn( array $r ): array => $r['ID'] === $pz['id'] ? array_replace( $r, [ '重量' => '0.4' ] ) : $r, $mine( $t_export() ) ) ) );
	YSImportJobs::later( YSImportJobs::HOOK_RUN, [ $got['job'], 0 ], 900 ); // 前面的工作還要跑 15 分鐘。
	for ( $i = 0; $i < 30; $i++ ) {
		YSImportJobs::watch( $got['job'] );
	}
	$job  = (array) YSImportJobs::get( $got['job'] );
	$live = YSImportJobs::live_actions( YSImportJobs::HOOK_RUN, $got['job'] );
	$t_ok( '[17] ' . ( YSImportJobs::scheduler_ready() ? 'Action Scheduler' : 'WP-Cron' ) . '：排隊中的工作等看門狗 30 次還是排隊中，沒有多排', 'queued' === ( $job['status'] ?? '' ) && 0 === (int) ( $job['watch_requeues'] ?? 0 ) && 1 === count( $live ), [ $job, $live ] );
	YSImportJobs::unschedule( $got['job'] );
	$gone = YSImportJobs::live_actions( YSImportJobs::HOOK_RUN, $got['job'] );
	YSImportJobs::watch( $got['job'] );
	$job = (array) YSImportJobs::get( $got['job'] );
	$t_ok( '[17] 排著的不見了：看門狗接回去', [] === $gone && 1 === (int) ( $job['watch_requeues'] ?? 0 ), [ $gone, $job ] );
	$done = $t_run( $got['job'] );
	$t_ok( '[17] 輪到的時候照常寫好', 1 === (int) ( $done['data']['progress']['updated'] ?? -1 ) && $t_same_num( $t_product( $t_zero )['weight'] ?? null, 0.4 ), $done['data'] ?: $got['open']['text'] );

	/* ═══════ 18. 簡短描述裡的網址（%xx） ═══════ */
	$url  = '更多：https://example.com/%E7%B4%85%E8%8C%B6/a%20b 看這裡';
	$r    = YSCartProductTools::update( [ 'product_id' => $aid, 'expected_hash' => $hash( $aid ), 'short_description' => $url ] );
	$t_ok( '[18] 單件工具：網址裡的 %E7、%20 都在，讀回說一樣，沒有提醒', ! is_wp_error( $r ) && $url === $short( $aid ) && true === ( $r['readback']['verified'] ?? null ) && [] === $r['warnings'], is_wp_error( $r ) ? $r : [ $short( $aid ), $r['readback'] ?? null, $r['warnings'] ] );
	$rows = [ $cell( [ '貨號' => $t_tag . '-n', '簡述' => $url ] ), $cell( [ '貨號' => $t_tag . '-p', '品名' => $t_tag . ' 新的有網址', '價格' => '5', '簡述' => $url ] ) ];
	$got  = $t_send( $mine2( $rows ) );
	$done = $t_run( $got['job'] );
	$t_ok( '[18] 檔案匯入（改既有的、新增）：網址都在，沒有提醒', [ $url, $url ] === [ $short( (int) $pn['id'] ), (string) ( $t_product( $t_tag . '-p' )['short_description'] ?? '' ) ] && [] === array_merge( ...array_column( $done['row'], 'warnings' ) ), [ $done['row'], $short( (int) $pn['id'] ) ] );
	$wpdb->update( $t_p . 'products', [ 'short_description' => sanitize_textarea_field( $url ) ], [ 'id' => (int) $pn['id'] ] ); // phpcs:ignore
	YSCartProductTools::fresh_product( (int) $pn['id'] );
	$dry = $dry2( $mine2( $rows ) );
	$t_ok( '[18] 再匯入一次：網址完整的略過；以前存壞的那一件要改，不說「沒有要改的」', 1 === $est( $dry, 'skip' ) && 1 === $est( $dry, 'update' ), $dry['data'] ?: $dry['text'] );
	$made = $t_call( 'products-import', [ 'rows' => [ [ 'sku' => $t_tag . '-q', 'title' => $t_tag . ' 批次有網址', 'price' => 5, 'short_description' => $url ] ] ] );
	$t_ok( '[18] 批次工具新增：網址都在', $url === (string) ( $t_product( $t_tag . '-q' )['short_description'] ?? '' ), $made['text'] );

	/* ═══════ 19. 商品表單沒有的狀態（YS CART 匯入商品會存 archived、active） ═══════ */
	$state = static fn(): array => array_map( static fn( int $id ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$t_p}products WHERE id = %d", $id ) ), [ $aid, $wid ] ); // phpcs:ignore
	$set   = static function ( string $a, string $w ) use ( $wpdb, $t_p, $aid, $wid ): void {
		foreach ( [ $aid => $a, $wid => $w ] as $id => $status ) {
			$wpdb->update( $t_p . 'products', [ 'status' => $status ], [ 'id' => $id ] ); // phpcs:ignore
			YSCartProductTools::fresh_product( $id );
		}
	};
	$set( 'archived', 'active' );
	$odd  = [ 'archived', 'active' ];
	$both = static fn( array $rows ): array => array_values( array_filter( $rows, static fn( array $r ): bool => in_array( (int) $r['ID'], [ $aid, $wid ], true ) ) );
	$dry  = $dry2( $t_csv( array_map( static fn( array $r ): array => array_replace( $r, [ '商品名稱' => $r['商品名稱'] . '改' ] ), $both( $t_export() ) ) ) );
	$t_ok( '[19] 匯出檔只改名稱：dry_run 就不合格，說會變成已發佈、要填「狀態」', 2 === $est( $dry, 'error' ) && 0 === $est( $dry, 'update' ) && false !== strpos( $json( $dry['data']['problems'] ?? [] ), '存檔會變成已發佈' ) && false !== strpos( $json( $dry['data']['problems'] ?? [] ), '「狀態」' ), $dry['data'] ?: $dry['text'] );
	$dry  = $dry2( $mine2( [ $cell( [ '貨號' => $t_tag . '-a', '重' => '0.7' ] ), $cell( [ '父商品' => $t_tag . '-w', '顏色' => '紅', '尺寸' => 'M', '價格' => '511' ] ) ] ) );
	$t_ok( '[19] 自己的表格沒有填狀態：一樣不合格', 2 === $est( $dry, 'error' ), $dry['data'] ?: $dry['text'] );
	$tabs = YSCartTabTools::product_get( [ 'product_id' => $aid ] );
	$ask  = [
		'update'          => [ YSCartProductTools::class, [ 'product_id' => $aid, 'expected_hash' => $hash( $aid ), 'title' => $t_tag . ' 不該改到' ], 'validate_update' ],
		'update_variants' => [ YSCartProductTools::class, [ 'product_id' => $wid, 'expected_hash' => $hash( $wid ), 'update' => [ [ 'variant_id' => (int) $t_variants( $wid )[0]['id'], 'price' => '512' ] ] ], 'validate_variants' ],
		'product_update'  => [ YSCartTabTools::class, [ 'product_id' => $aid, 'expected_baseline' => is_wp_error( $tabs ) ? '' : (string) $tabs['baseline'], 'custom' => [ [ 'title' => '不該改到', 'content' => '<p>x</p>', 'active' => true ] ] ], 'validate_product_update' ],
	];
	$code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '沒有擋';
	$said = [];
	foreach ( $ask as $do => [ $class, $input, $check ] ) {
		$said[ $do ] = [ $code( $class::$check( $input ) ), $code( $class::$do( $input ) ) ];
	}
	$t_ok( '[19] 單件改商品、改規格、改頁籤：開核准單之前就擋，直接執行也不送出', array_fill_keys( array_keys( $ask ), [ 'ys_mcp_yscart_status_unknown', 'ys_mcp_yscart_status_unknown' ] ) === $said && $odd === $state() && $t_tag . ' 不該改到' !== $t_product( $t_tag . '-a' )['title'], [ $said, $state() ] );
	$r = $t_call( 'products-import', [ 'on_existing' => 'update', 'rows' => [ [ 'sku' => $t_tag . '-a', 'title' => $t_tag . ' 不該改到', 'expected_hash' => $hash( $aid ) ] ] ] );
	$t_ok( '[19] 批次工具：沒有帶 status 就擋', $r['error'] && false !== strpos( $r['text'], '請在這一列加 status' ) && $odd === $state(), $r['text'] );
	$got  = $t_send( $mine2( [ $cell( [ '貨號' => $t_tag . '-a', '價格' => '389' ] ) ] ) );
	$done = $t_run( $got['job'] );
	$t_ok( '[19] 只改售價（不經過商品表單）：照改，狀態沒動', $t_same_num( $t_product( $t_tag . '-a' )['price'], 389 ) && $odd === $state(), [ $done['row'], $state(), $got['open']['text'] ] );
	$got  = $t_send( $mine2( [ $cell( [ '貨號' => $t_tag . '-a', '品名' => $t_tag . ' 帆布袋四', '價格' => '388', '狀態' => '已發佈' ] ), $cell( [ '貨號' => $t_tag . '-w', '狀態' => '草稿' ] ), $cell( [ '父商品' => $t_tag . '-w', '顏色' => '紅', '尺寸' => 'M', '價格' => '513' ] ) ] ) );
	$done = $t_run( $got['job'] );
	$now  = [ $state(), $t_product( $t_tag . '-a' ), $t_variants( $wid )[0] ];
	$set( 'draft', 'draft' );
	$t_ok( '[19] 檔案把狀態填成已發佈、草稿：兩件都照檔案改', 2 === (int) ( $done['data']['progress']['updated'] ?? -1 ) && [ 'publish', 'draft' ] === $now[0] && $t_tag . ' 帆布袋四' === $now[1]['title'] && $t_same_num( $now[1]['price'], 388 ) && $t_same_num( $now[2]['price'], 513 ) && 1 === (int) ( $got['dry']['data']['estimate']['publish'] ?? -1 ), [ $done['row'], $now[0], $now[1]['title'], $got['dry']['data'] ?: $got['open']['text'] ] );
	$r = YSCartProductTools::update( [ 'product_id' => $aid, 'expected_hash' => $hash( $aid ), 'title' => $t_tag . ' 帆布袋五' ] );
	$t_ok( '[19] 改成草稿之後：單件工具照常改，還是草稿', ! is_wp_error( $r ) && $t_tag . ' 帆布袋五' === $t_product( $t_tag . '-a' )['title'] && 'draft' === $state()[0], is_wp_error( $r ) ? $r : $state() );

	/* ═══════ 20. 改規格工具的 add：特價期間、重量、成本 ═══════ */
	$add  = static fn( array $v ): array => [ 'product_id' => $wid, 'expected_hash' => $hash( $wid ), 'add' => [ $v + [ 'attributes' => [ '顏色' => '綠', '尺寸' => 'M' ], 'price' => 530, 'sku' => $t_tag . '-w-gm', 'stock_qty' => 3 ] ] ];
	$have = count( $t_variants( $wid ) );
	$bad  = array_map( static fn( array $v ): array => $t_call( 'product-variants-update', $add( $v ) ), array_merge( [ [ 'sale_price' => 100, 'sale_price_from' => '2027/02/01' ], [ 'sale_price' => 100, 'sale_price_from' => '2027-02-30' ], [ 'sale_price' => 100, 'sale_price_from' => $day( '+9 days' ), 'sale_price_to' => $day( '+1 day' ) ], [ 'weight' => '半公斤' ] ], $cost ? [] : [ [ 'cost_price' => 60 ] ] ) );
	$t_ok( '[20] 日期、重量寫錯' . ( $cost ? '' : '、沒開成本功能卻帶成本' ) . '：不開核准單，規格沒有多', [] === array_filter( $bad, static fn( array $r ): bool => ! $r['error'] || false === strpos( $r['text'], '規格「' ) ) && $have === count( $t_variants( $wid ) ), array_column( $bad, 'text' ) );
	$t_ok( '[20] 說明日期怎麼寫、不改會怎樣', false !== strpos( $bad[0]['text'], '「2027/02/01」不是 YYYY-MM-DD' ) && false !== strpos( $bad[0]['text'], '特價就會立刻生效' ), $bad[0]['text'] );
	$good = $add( [ 'sale_price' => 100, 'sale_price_from' => $day( '+30 days' ), 'sale_price_to' => $day( '+40 days' ), 'weight' => 1.5 ] + ( $cost ? [ 'cost_price' => 60 ] : [] ) );
	$open = $t_call( 'product-variants-update', $good );
	$card = '';
	if ( 1 === preg_match( '/核准單 #(\d+)/u', $open['text'], $m ) ) {
		$card = $json( YSApprovalPreview::decode( (string) ( YSApprovalRepository::find( (int) $m[1] )['human_preview'] ?? '' ) ) );
		YSApprovalRepository::approve( (int) $m[1], $t_user, 1 );
		$open = $t_call( 'product-variants-update', $good + [ YSToolCatalog::APPROVAL_ARG => (int) $m[1] ] );
	}
	$t_ok( '[20] 核准單列出特價期間、重量' . ( $cost ? '、成本' : '' ), false !== strpos( $card, '特價 100（' . $day( '+30 days' ) . ' ～ ' . $day( '+40 days' ) . '）' ) && false !== strpos( $card, '重量 1.5' . ( $cost ? '、成本 60' : '' ) ), $card ?: $open['text'] );
	$v = (array) ( array_values( array_filter( $t_variants( $wid ), static fn( array $v ): bool => $t_tag . '-w-gm' === $v['sku'] ) )[0] ?? [] );
	$t_ok( '[20] 照核准的寫好：現在還是賣原價', [] !== $v && $t_same_num( $v['sale_price'], 100 ) && $day( '+30 days' ) === substr( (string) $v['sale_price_from'], 0, 10 ) && $day( '+40 days' ) === substr( (string) $v['sale_price_to'], 0, 10 ) && $t_same_num( $v['weight'], 1.5 ) && ( ! $cost || $t_same_num( $v['cost_price'], 60 ) ) && 530 === (int) YSProduct::get_variant_current_price( (object) $v, YSCartProductTools::fresh_product( $wid ) ), $v ?: $open['text'] );

	/* ═══════ 21. 特價期間的日期寫錯：每一個會寫的工具都先擋 ═══════ */
	$tickets = static fn(): int => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) ); // phpcs:ignore
	/** 開核准單、核准、執行。 */
	$approve = static function ( string $tool, array $args ) use ( $t_call, $t_user ): array {
		$got = $t_call( $tool, $args );
		if ( 1 === preg_match( '/核准單 #(\d+)/u', $got['text'], $m ) ) {
			YSApprovalRepository::approve( (int) $m[1], $t_user, 1 );
			$got = $t_call( $tool, $args + [ YSToolCatalog::APPROVAL_ARG => (int) $m[1] ] );
		}
		return $got;
	};
	$red   = static fn(): array => $t_variants( $wid )[0];
	$rid   = (int) $red()['id'];
	$vary  = static fn( array $v ): array => [ 'product_id' => $wid, 'expected_hash' => $hash( $wid ), 'update' => [ [ 'variant_id' => $rid ] + $v ] ];
	$price = static function ( array $v ) use ( $t_product, $t_tag, $aid, $hash ): array {
		$now = $t_product( $t_tag . '-a' );
		return [ 'product_id' => $aid, 'expected_hash' => $hash( $aid ), 'expected_price' => $now['price'], 'expected_sale_price' => $now['sale_price'] ] + $v;
	};
	$slash = [ 'sale_price' => 1, 'sale_price_from' => '2027/02/01' ];
	$late  = [ 'sale_price' => 1, 'sale_price_from' => $day( '+9 days' ), 'sale_price_to' => $day( '+1 day' ) ];
	$new   = [ 'title' => $t_tag . ' 日期寫錯', 'sku' => $t_tag . '-d', 'price' => 500 ];
	$many  = [ 'type' => 'variable', 'attributes' => [ [ 'name' => '顏色', 'values' => [ '紅' ] ] ] ];
	$one   = [ 'attributes' => [ '顏色' => '紅' ], 'price' => 500 ];
	$bad   = [
		'改規格'         => [ 'product-variants-update', $vary( $slash ), "規格 #{$rid}「" ],
		'改規格，先後相反' => [ 'product-variants-update', $vary( $late ), "規格 #{$rid}「" ],
		'新增商品'       => [ 'product-create', $new + $slash, '商品的特價開始' ],
		'新增商品，先後相反' => [ 'product-create', $new + $late, '商品的特價開始' ],
		'新增商品的規格'  => [ 'product-create', $new + $many + [ 'variants' => [ $slash + $one ] ], '規格「顏色：紅」的特價開始' ],
		'改價'          => [ 'product-price-update', $price( $slash ), '商品的特價開始' ],
		'批次新增'       => [ 'products-import', [ 'rows' => [ $new + $slash ] ], '商品的特價開始' ],
		'批次新增的規格'  => [ 'products-import', [ 'rows' => [ $new + $many + [ 'variants' => [ $slash + $one ] ] ] ], '規格「顏色：紅」的特價開始' ],
		'批次改商品'      => [ 'products-import', [ 'on_existing' => 'update', 'rows' => [ [ 'sku' => $t_tag . '-a', 'expected_hash' => $hash( $aid ) ] + $slash ] ], '商品的特價開始' ],
		'批次改規格'      => [ 'products-import', [ 'on_existing' => 'update', 'rows' => [ [ 'sku' => $t_tag . '-w', 'expected_hash' => $hash( $wid ), 'variant_changes' => [ 'update' => [ [ 'variant_id' => $rid ] + $slash ] ] ] ] ], "規格 #{$rid}「" ],
	];
	$was   = [ $tickets(), $red(), $t_product( $t_tag . '-a' ) ];
	$loose = [];
	foreach ( $bad as $what => [ $tool, $args, $need ] ) {
		$r = $t_call( $tool, $args );
		if ( ! $r['error'] || false === strpos( $r['text'], $need ) || false !== strpos( $r['text'], '核准單 #' ) ) {
			$loose[ $what ] = $r['text'];
		}
	}
	$t_ok( '[21] 改規格、新增商品、改價、批次：說是哪一個寫錯', [] === $loose, $loose );
	$t_ok( '[21] 沒有開核准單，商品和規格都沒動，也沒有多建商品', $was === [ $tickets(), $red(), $t_product( $t_tag . '-a' ) ] && 0 === $t_count( $t_tag . '-d' ), [ $was[0], $tickets(), $red(), $t_count( $t_tag . '-d' ) ] );
	$dry = $dry2( $mine2( [ $cell( [ '貨號' => $t_tag . '-d', '品名' => $new['title'], '價格' => '500', '特價' => '100', '起' => $late['sale_price_from'], '迄' => $late['sale_price_to'] ] ), $cell( [ '貨號' => $t_tag . '-a', '特價' => '100', '起' => $late['sale_price_from'], '迄' => $late['sale_price_to'] ] ), $cell( [ '父商品' => $t_tag . '-w', '顏色' => '紅', '尺寸' => 'M', '特價' => '100', '起' => $late['sale_price_from'], '迄' => $late['sale_price_to'] ] ) ] ) );
	$t_ok( '[21] 檔案匯入：開始比結束晚的，dry_run 就標不合格', 3 === $est( $dry, 'error' ), $dry['data'] ?: $dry['text'] );

	// 網站上原本就存著奇怪的日期：沒有動到日期的修改要照做。
	$odd = [ 'sale_price' => 300, 'sale_price_from' => $day( '+9 days' ) . ' 00:00:00', 'sale_price_to' => $day( '+1 day' ) . ' 23:59:59' ];
	$wpdb->update( $t_p . 'product_variants', $odd, [ 'id' => $rid ] ); // phpcs:ignore
	$wpdb->update( $t_p . 'products', $odd, [ 'id' => $aid ] ); // phpcs:ignore
	YSCartProductTools::fresh_product( $aid );
	YSCartProductTools::fresh_product( $wid );
	$r1   = $approve( 'product-variants-update', $vary( [ 'price' => 521 ] ) );
	$r2   = $approve( 'product-price-update', $price( [ 'price' => 381 ] ) );
	$kept = array_intersect_key( $red(), $odd );
	$t_ok( '[21] 原本的日期就先後相反，只改售價：照改，日期沒有動', $t_same_num( $red()['price'], 521 ) && $t_same_num( $t_product( $t_tag . '-a' )['price'], 381 ) && $odd['sale_price_from'] === $kept['sale_price_from'] && $odd['sale_price_to'] === $kept['sale_price_to'], [ $r1['text'], $r2['text'], $kept ] );
	$got  = $t_send( $mine2( [ $cell( [ '貨號' => $t_tag . '-a', '價格' => '382' ] ), $cell( [ '父商品' => $t_tag . '-w', '顏色' => '紅', '尺寸' => 'M', '價格' => '522' ] ) ] ) );
	$done = $t_run( $got['job'] );
	$t_ok( '[21] 檔案只改售價也一樣', $t_same_num( $red()['price'], 522 ) && $t_same_num( $t_product( $t_tag . '-a' )['price'], 382 ), [ $done['row'], $got['open']['text'] ] );

	// 日期對的照寫。
	$soon = [ 'sale_price' => 100, 'sale_price_from' => $day( '+30 days' ), 'sale_price_to' => $day( '+40 days' ) ];
	$ends = static fn( array $r ): array => [ substr( (string) ( $r['sale_price_from'] ?? '' ), 0, 10 ), substr( (string) ( $r['sale_price_to'] ?? '' ), 0, 10 ) ];
	$r    = $approve( 'product-variants-update', $vary( $soon ) );
	$t_ok( '[21] 改規格，日期對的照寫：現在還是賣原價', [ $soon['sale_price_from'], $soon['sale_price_to'] ] === $ends( $red() ) && 522 === (int) YSProduct::get_variant_current_price( (object) $red(), YSCartProductTools::fresh_product( $wid ) ), [ $r['text'], $red() ] );
	$r = $approve( 'product-create', $new + $soon );
	$t_ok( '[21] 新增商品，日期對的照寫', [ $soon['sale_price_from'], $soon['sale_price_to'] ] === $ends( $t_product( $t_tag . '-d' ) ), $r['text'] );

	/* ═══════ 7. 代理停用（放最後，停用之後工具就不能用了） ═══════ */
	$edit = array_map( static fn( array $r ): array => $r['ID'] === $pn['id'] ? array_replace( $r, [ '售價' => '67' ] ) : $r, $mine( $t_export() ) );
	$got = $t_send( $t_csv( $edit ) );
	YSAgentRepository::revoke( $t_agent );
	YSImportJobs::run_now( $got['job'] );
	$job = (array) YSImportJobs::get( $got['job'] );
	$t_ok( '[7] 代理停用：工作停掉，沒有寫', '' !== $got['job'] && 'cancelled' === ( $job['status'] ?? '' ) && $t_same_num( $t_product( $t_tag . '-n' )['price'], class_exists( 'ZipArchive' ) ? 66 : 65 ), $job ?: $got['sent'] );
} catch ( \Throwable $e ) {
	$t_ok( '測具中斷：' . get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine(), false );
} finally {
	/* ═══════ 9. 清除 ═══════ */
	remove_filter( 'pre_http_request', $t_http, 10 );
	wp_set_current_user( $t_user );
	foreach ( $t_jobs as $job ) {
		YSImportJobs::delete( $job );
	}
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, sku, title FROM {$t_p}products WHERE sku LIKE %s OR title LIKE %s", $t_like, $t_like ), ARRAY_A ) as $row ) { // phpcs:ignore
		$pid = (int) $row['id'];
		if ( 0 !== strpos( (string) $row['sku'], $t_tag ) && 0 !== strpos( (string) $row['title'], $t_tag ) ) {
			continue;
		}
		try {
			YSProduct::delete( $pid );
			YSProduct::force_delete( $pid );
		} catch ( \Throwable $e ) {
			$t_say( "刪除測試商品 #{$pid} 時例外：" . $e->getMessage() );
		}
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t_p ) . '%' ) ) as $table ) {
			if ( [] !== (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}` LIKE 'product_id'" ) ) { // phpcs:ignore
				$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE product_id = %d", $pid ) ); // phpcs:ignore
			}
		}
	}
	foreach ( $t_atts as $id ) {
		wp_delete_attachment( $id, true );
	}
	$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_p}products WHERE sku LIKE %s OR title LIKE %s OR sku = %s", $t_like, $t_like, $t_zero ) ) // phpcs:ignore
		+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_title LIKE %s", $t_like ) ) // phpcs:ignore
		+ count( array_filter( $t_jobs, static fn( string $job ): bool => null !== YSImportJobs::get( $job ) ) );
	$t_ok( '[9] 測試商品、檔案、工作都刪掉了', 0 === $left, "剩 {$left}" );
	if ( $t_agent > 0 ) {
		YSAgentRepository::revoke( $t_agent );
		YSAgentRepository::delete( $t_agent );
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore
	}
	wp_set_current_user( 0 );
	if ( $t_user > 0 ) {
		wp_delete_user( $t_user );
	}
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, context, user_id FROM {$t_p}logs WHERE id > %d", $t_logmax ), ARRAY_A ) as $row ) { // phpcs:ignore
		$ctx = 1 === preg_match( '/"user_id":\s*(\d+)/', (string) $row['context'], $m ) ? (int) $m[1] : 0;
		if ( false !== strpos( (string) $row['context'], $t_tag ) || ( $t_user > 0 && in_array( $t_user, [ (int) $row['user_id'], $ctx ], true ) ) ) {
			$wpdb->delete( $t_p . 'logs', [ 'id' => (int) $row['id'] ], [ '%d' ] ); // phpcs:ignore
		}
	}
	$t_ok( '[9] 測試帳號與代理都刪掉了', ( 0 === $t_agent || null === YSAgentRepository::find( $t_agent ) ) && ( 0 === $t_user || false === get_userdata( $t_user ) ) );
}

echo "\n合計：PASS {$t_pass}／FAIL {$t_fail}\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
