<?php
/**
 * YS MCP 1.4.9 自我測試：拿外掛匯出的商品 CSV 直接匯入；網站關掉 YS CACHE「自動清除」時不替它清；YS CART 訂單核准單寫對。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-149.php --user=<管理員>
 * 涵蓋：
 * 1 CSV：狀態寫中文或英文標籤（已發佈、草稿、待審、私人…）認得；數字、價格、日期欄的 null 當空白；從檔案來、比網站上限多的焦點關鍵字照存並警告，
 *   直接送的列擋下並說出幾個；上限照 rank_math/focus_keyword/maxtags（PRO 會放大）。
 * 2 這一列給的價格跟自訂欄位算出的不一樣：on_price_conflict 沒給＝錯誤（一列只寫一句）、row＝照這一列、computed＝照算出的；數值一樣（80 與 80.00）不算；
 *   價格不在 update_fields 時售價完全不動；選項帶進核准單與背景工作。
 * 3 圖片：本站媒體庫的網址直接用那個附件；網址沒有檔名（圖片主機）時檔名用標題，標題不是英數就照網址。
 * 4 網站關掉 YS CACHE 的「自動清除」：寫入後不清，結果與稽核寫明；cache-purge、cache-flush 照清；打開就照舊清。
 * 5 YS CART 訂單：貨到付款還沒收到錢不寫成已付款；已收款的不能直接取消（不開核准單）；每個狀態會寄的信、會做的事照訂單從哪裡來；
 *   垃圾桶寫明不能還原、會先取消；YS CART 會拒絕的不開核准單。
 * 6 後台工作階段寫上是哪一個 AI 代理；YS Admin Menu 操作歷史的來源名稱。
 * V 版本 1.4.9 以上、CHANGELOG、guides。
 * 自建資料一律 ysmcp03-149 前綴（訂單編號 YSMCP03149…），結束時讀回前綴再刪。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSAssistantAccount;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Fields\YSFieldProvider;
use YangSheep\MCP\Import\YSImportImageFetcher;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Core\YSMediaUploader;
use YangSheep\MCP\Tools\Core\YSSiteTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartOrderTools;
use YangSheep\MCP\Tools\YSCart\YSCartReadTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportCsv;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools;

global $wpdb;

$t_fail  = 0;
$t_pass  = 0;
$t_skip  = 0;
$t_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$t_fail, &$t_pass ): void {
	if ( $ok ) {
		++$t_pass;
		echo "PASS  {$label}\n";
	} else {
		++$t_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$t_try = static function ( string $label, callable $fn ) use ( $t_check ): void {
	try {
		$r = $fn();
		$t_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$t_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$t_skipped = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$t_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$t_dump = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : $t_json( $r );
$t_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$t_has  = static function ( string $text, array $parts ): bool {
	foreach ( $parts as $p ) {
		if ( false === mb_strpos( $text, $p ) ) {
			return false;
		}
	}
	return true;
};

$t_admin = get_current_user_id();
if ( ! user_can( $t_admin, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}
$t_T       = 'ysmcp03-149-' . strtolower( wp_generate_password( 5, false, false ) );
$t_woo     = class_exists( 'WooCommerce' ) && class_exists( YSWooImportTools::class );
$t_rm      = defined( 'RANK_MATH_VERSION' ) || class_exists( '\RankMath\Helper' );
$t_shop    = class_exists( YSCartEnv::class ) && YSCartEnv::available();
$t_jobs0   = $t_woo ? YSImportJobs::all_ids() : [];
$t_atts    = [];
$t_orders  = [];
$t_agents  = [];
$t_opts    = [];
$t_session = [];
$t_caps    = [];
add_action(
	'ys_mcp_purge_cache',
	static function ( $ids, $site, $urls = [] ) use ( &$t_caps ): void {
		$t_caps[] = [ 'ids' => array_map( 'intval', (array) $ids ), 'site' => (bool) $site, 'urls' => array_values( (array) $urls ) ];
	},
	10,
	3
);

/* ── 對外 HTTP 一律擋；example.com/ysmcp03-149/ 回測具自己的 PNG（模擬 cURL 與實際連線位址） ── */
$t_png = '';
if ( function_exists( 'imagecreatetruecolor' ) ) {
	$t_im = imagecreatetruecolor( 6, 5 );
	imagefill( $t_im, 0, 0, (int) imagecolorallocate( $t_im, 20, 120, 200 ) );
	ob_start();
	imagepng( $t_im );
	$t_png = (string) ob_get_clean();
}
$t_ip   = '';
$t_seen = YSMediaUploader::validate_url( 'https://example.com/ysmcp03-149/public' );
if ( is_array( $t_seen ) && [] !== $t_seen['ips'] ) {
	$t_ip = (string) $t_seen['ips'][0];
}
$t_net = '' !== $t_ip && '' !== $t_png && function_exists( 'curl_init' );
$t_got = [];
add_filter(
	'pre_http_request',
	static function ( $pre, $a, $url ) use ( $t_png, $t_ip, &$t_got ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		if ( '' !== $host && strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) === $host ) {
			return $pre;
		}
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		if ( 'example.com' !== $host || 0 !== strpos( $path, '/ysmcp03-149/' ) ) {
			return new \WP_Error( 'ysmcp03_blocked', '測具擋掉對外連線：' . $host );
		}
		$t_got[] = $path;
		$handle  = curl_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
		do_action_ref_array( 'http_api_curl', [ &$handle, $a, $url ] );
		$headers = '';
		$info    = [ 'primary_ip' => $t_ip ];
		do_action_ref_array( 'requests-curl.after_request', [ &$headers, &$info ] );
		if ( ! empty( $a['filename'] ) ) {
			file_put_contents( (string) $a['filename'], $t_png ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return [
			'headers'  => [],
			'body'     => empty( $a['filename'] ) ? $t_png : '',
			'response' => [ 'code' => 200, 'message' => 'OK' ],
			'cookies'  => [],
			'filename' => $a['filename'] ?? null,
		];
	},
	PHP_INT_MAX,
	3
);

/* ── 經 YSToolCaller（AI 代理的身分） ── */
$t_mkagent = static function ( array $grants ) use ( &$t_agents, $t_T, $t_admin ): int {
	$made = YSAgentRepository::create( [ 'name' => $t_T . '-' . count( $t_agents ), 'user_id' => $t_admin ], $t_admin );
	if ( is_wp_error( $made ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $made->get_error_message() );
	}
	$t_agents[] = (int) $made[0];
	YSGrantRepository::replace( (int) $made[0], $grants, YSGrantRepository::SET_BY_ADMIN );
	return (int) $made[0];
};
$t_call = static function ( int $agent, string $ability, array $args ): array {
	YSRequestContext::set( YSAgentRepository::find( $agent ), '127.0.0.1' );
	if ( class_exists( YSWooImportTools::class ) ) {
		YSWooImportTools::forget();
		YSWooImportCsv::forget();
	}
	try {
		$res = YSToolCaller::call( 149, [ 'name' => YSAbilityPolicy::tool_name( 'ys-mcp/' . $ability ), 'arguments' => $args ] );
	} finally {
		YSRequestContext::clear();
	}
	$r = (array) ( $res['result'] ?? [] );
	return [
		'error'       => true === ( $r['isError'] ?? null ) || isset( $res['error'] ),
		'code'        => (string) ( $r['structuredContent']['code'] ?? '' ),
		'approval_id' => (int) ( $r['structuredContent']['approval_id'] ?? 0 ),
		'sc'          => (array) ( $r['structuredContent'] ?? [] ),
		'text'        => (string) ( $r['content'][0]['text'] ?? ( $res['error']['message'] ?? '' ) ),
	];
};
$t_audit = static function ( int $agent ) use ( $wpdb ): string {
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT message FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d ORDER BY id DESC LIMIT 1', $agent ) ); // phpcs:ignore WordPress.DB
};
$t_attach = static function ( string $name, string $content, string $mime ) use ( &$t_atts, $t_T ): int {
	$up   = wp_upload_dir();
	$path = trailingslashit( (string) $up['path'] ) . $t_T . '-' . $name;
	file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$id       = (int) wp_insert_attachment( [ 'post_title' => $t_T . '-' . $name, 'post_mime_type' => $mime, 'post_status' => 'inherit' ], $path );
	$t_atts[] = $id;
	return $id;
};
$t_csv = static function ( array $rows ): string {
	$fh = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	foreach ( $rows as $row ) {
		fputcsv( $fh, $row, ',', '"', '' );
	}
	rewind( $fh );
	$out = (string) stream_get_contents( $fh );
	fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	return $out;
};

// 測試用的欄位提供者：ysmcp03_149_cost（成本）→ 算出原價＝成本×2、特價＝成本×2−10；記下核心告訴它的 row_props、price_from。
$t_provider = new class() implements YSFieldProvider {
	/** @var array<string, mixed> */
	public static $ctx = [];
	public function id(): string {
		return 'ysmcp03149';
	}
	public function supports( string $object_type, string $subtype ): bool {
		return 'post' === $object_type && 'product' === $subtype;
	}
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		return [
			[ 'name' => 'ysmcp03_149_cost', 'label' => '測試成本', 'type' => 'text', 'writable' => true, 'storage' => [ 'kind' => 'meta', 'key' => '_ysmcp03_149_cost' ] ],
			[ 'name' => 'ysmcp03_149_num', 'label' => '測試數字', 'type' => 'number', 'writable' => true, 'storage' => [ 'kind' => 'meta', 'key' => '_ysmcp03_149_num' ] ],
		];
	}
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		return [ 'ysmcp03_149_cost' => (string) get_post_meta( (int) $object_id, '_ysmcp03_149_cost', true ), 'ysmcp03_149_num' => (string) get_post_meta( (int) $object_id, '_ysmcp03_149_num', true ) ];
	}
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		self::$ctx = $ctx;
		$v         = (string) ( $values['ysmcp03_149_cost'] ?? '' );
		$out       = [ 'prepared' => $values, 'errors' => [], 'warnings' => [] ];
		if ( is_numeric( $v ) ) {
			$out['props'] = [ 'regular_price' => (string) ( 2 * (float) $v ), 'sale_price' => (string) ( 2 * (float) $v - 10 ) ];
		}
		return $out;
	}
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		foreach ( $prepared as $name => $value ) {
			update_post_meta( (int) $object_id, '_' . $name, (string) $value );
		}
		return true;
	}
};
add_filter(
	'ys_mcp_field_providers',
	static function ( $list ) use ( $t_provider ) {
		$list[] = $t_provider;
		return $list;
	}
);
$t_ctx = static function () use ( $t_provider ): array {
	$cls = get_class( $t_provider );
	return (array) $cls::$ctx;
};

try {
	if ( ! $t_woo ) {
		$t_skipped( '[1]～[3] 商品匯入', '站上沒有 WooCommerce' );
	} else {
		$t_sku  = static fn( string $s ): string => $t_T . '-' . $s;
		$t_prod = static function ( string $s ) use ( $t_T ) {
			$id = (int) wc_get_product_id_by_sku( $t_T . '-' . $s );
			clean_post_cache( $id );
			return $id > 0 ? wc_get_product( $id ) : null;
		};
		$t_imp  = static function ( array $rows, array $opts = [], bool $preview = false ) {
			YSWooImportTools::forget();
			return $preview ? YSWooImportTools::preview_tool( [ 'rows' => $rows ] + $opts ) : YSWooImportTools::import( [ 'rows' => $rows ] + $opts );
		};
		$t_row1 = static fn( $r ): array => is_array( $r ) ? (array) ( $r['rows'][0] ?? $r['results'][0] ?? [] ) : [];
		$t_load = static function ( array $rows, array $in = [] ) use ( $t_attach, $t_csv ) {
			YSWooImportCsv::forget();
			return YSWooImportCsv::load( $in + [ 'attachment_id' => $t_attach( wp_generate_password( 4, false, false ) . '.csv', $t_csv( $rows ), 'text/csv' ), 'format' => 'webtoffee' ] );
		};

		/* ───── 1 CSV ───── */
		$t_try(
			'[1] 狀態寫中文或英文標籤認得（已發佈、草稿、待審、私人、Published、Pending Review）；代碼照舊；不認得的原樣留著讓後面擋',
			static function () use ( $t_load, $t_sku, $t_json, $t_dump ) {
				$want = [ '已發佈' => 'publish', '草稿' => 'draft', '待審' => 'pending', '私人' => 'private', 'Published' => 'publish', 'Pending Review' => 'pending', 'draft' => 'draft', 'publish' => 'publish', 'ysmcp03' => 'ysmcp03' ];
				$rows = [ [ 'post_title', 'sku', 'post_status' ] ];
				foreach ( array_keys( $want ) as $i => $label ) {
					$rows[] = [ 'ysmcp03-149 ' . $i, $t_sku( 's' . $i ), $label ];
				}
				$l = $t_load( $rows );
				if ( is_wp_error( $l ) ) {
					return $t_dump( $l );
				}
				$got = array_map( static fn( array $it ): string => (string) ( $it['row']['status'] ?? '' ), $l['items'] );
				return array_values( $want ) === $got ? true : $t_json( $got );
			}
		);
		$t_try(
			'[1] 庫存、價格、日期欄寫 null 當空白（不改），不是錯誤；名稱寫 null 照字面',
			static function () use ( $t_load, $t_sku, $t_json, $t_dump ) {
				$l = $t_load( [ [ 'post_title', 'sku', 'stock', 'regular_price', 'sale_price', 'sale_price_dates_from', 'manage_stock' ], [ 'null', $t_sku( 'n1' ), 'null', '120', 'NULL', 'null', 'no' ] ] );
				if ( is_wp_error( $l ) ) {
					return $t_dump( $l );
				}
				$row = $l['items'][0]['row'];
				return 'null' === ( $row['name'] ?? '' ) && '120' === (string) ( $row['regular_price'] ?? '' ) && ! isset( $row['stock_quantity'] ) && ! isset( $row['sale_price'] ) && ! isset( $row['sale_from'] ) && '' === (string) $l['items'][0]['error'] ? true : $t_json( $l['items'][0] );
			}
		);
		$t_try(
			'[1] 自訂欄位的數字欄寫 null 當空白（不改；empty_cells: clear 時清空），文字欄照字面',
			static function () use ( $t_load, $t_sku, $t_json, $t_dump ) {
				$rows = [ [ 'post_title', 'sku', 'meta:_ysmcp03_149_num', 'meta:_ysmcp03_149_cost' ], [ 'ysmcp03-149', $t_sku( 'n2' ), 'Null', 'null' ], [ 'ysmcp03-149', $t_sku( 'n3' ), '12', '' ] ];
				$l    = $t_load( $rows );
				$c    = $t_load( $rows, [ 'empty_cells' => 'clear' ] );
				$cus  = $t_load( [ [ 'A', 'B', 'C' ], [ $t_sku( 'n4' ), 'NULL', 'null' ] ], [ 'format' => 'custom', 'mapping' => [ 'A' => 'sku', 'B' => 'fields.ysmcp03_149_num', 'C' => 'fields.ysmcp03_149_cost' ] ] );
				if ( is_wp_error( $l ) || is_wp_error( $c ) || is_wp_error( $cus ) ) {
					return $t_dump( $l ) . $t_dump( $c ) . $t_dump( $cus );
				}
				$got = [ $l['items'][0]['row']['fields'] ?? [], $l['items'][1]['row']['fields'] ?? [], $c['items'][0]['row']['fields'] ?? [], $cus['items'][0]['row']['fields'] ?? [] ];
				return [ [ 'ysmcp03_149_cost' => 'null' ], [ 'ysmcp03_149_num' => '12' ], [ 'ysmcp03_149_num' => '', 'ysmcp03_149_cost' => 'null' ], [ 'ysmcp03_149_cost' => 'null' ] ] === $got ? true : $t_json( $got );
			}
		);
		if ( ! $t_rm ) {
			$t_skipped( '[1] 焦點關鍵字超過網站上限', '站上沒有 Rank Math' );
		} else {
			$t_kw  = implode( ',', array_map( static fn( int $i ): string => 'ysmcp03 關鍵字 ' . $i, range( 1, 9 ) ) );
			$t_max = static fn( int $n ): callable => static fn() => $n;
			$t_try(
				'[1] 9 個焦點關鍵字、網站上限 5：從檔案來的照存並警告；直接送的列擋下、說出 9 個；上限放大到 100（PRO）兩邊都收、不警告',
				static function () use ( $t_load, $t_sku, $t_kw, $t_max, $t_imp, $t_row1, $t_json, $t_dump, $t_has, $t_attach, $t_csv ) {
					$five = $t_max( 5 );
					add_filter( 'rank_math/focus_keyword/maxtags', $five, PHP_INT_MAX );
					$in   = [ 'attachment_id' => $t_attach( 'kw.csv', $t_csv( [ [ 'post_title', 'sku', 'post_status', 'meta:rank_math_focus_keyword' ], [ 'ysmcp03-149 KW', $t_sku( 'kw' ), '草稿', $t_kw ] ] ), 'text/csv' ), 'format' => 'webtoffee', 'match_by' => 'sku' ];
					YSWooImportCsv::forget();
					$file = YSWooImportFileTools::import_file( $in + [ 'dry_run' => true ] );
					$json = $t_row1( $t_imp( [ [ 'sku' => $t_sku( 'kwj' ), 'name' => 'ysmcp03-149 KWJ', 'rank_math' => [ 'focus_keywords' => explode( ',', $t_kw ) ] ] ], [], true ) );
					remove_filter( 'rank_math/focus_keyword/maxtags', $five, PHP_INT_MAX );
					$many = $t_max( 100 );
					add_filter( 'rank_math/focus_keyword/maxtags', $many, PHP_INT_MAX );
					YSWooImportCsv::forget();
					$file2 = YSWooImportFileTools::import_file( $in + [ 'dry_run' => true ] );
					$json2 = $t_row1( $t_imp( [ [ 'sku' => $t_sku( 'kwj' ), 'name' => 'ysmcp03-149 KWJ', 'rank_math' => [ 'focus_keywords' => explode( ',', $t_kw ) ] ] ], [], true ) );
					remove_filter( 'rank_math/focus_keyword/maxtags', $many, PHP_INT_MAX );
					if ( ! is_array( $file ) || ! is_array( $file2 ) ) {
						return $t_dump( $file ) . $t_dump( $file2 );
					}
					$f  = (array) $file['rows'][0];
					$f2 = (array) $file2['rows'][0];
					$ok = [] === (array) ( $f['errors'] ?? [] ) && $t_has( implode( '', (array) ( $f['warnings'] ?? [] ) ), [ '9', '5' ] )
						&& $t_has( implode( '', (array) ( $json['errors'] ?? [] ) ), [ '9', '5' ] )
						&& [] === (array) ( $f2['errors'] ?? [] ) && false === mb_strpos( implode( '', (array) ( $f2['warnings'] ?? [] ) ), '關鍵字' ) && [] === (array) ( $json2['errors'] ?? [] );
					return $ok ? true : $t_json( [ $f['errors'] ?? 0, $f['warnings'] ?? 0, $json, $f2['warnings'] ?? 0, $json2 ] );
				}
			);
		}

		/* ───── 2 價格照哪一邊 ───── */
		$t_base = static fn( string $s, array $more = [] ): array => $more + [ 'sku' => $t_sku( $s ), 'name' => 'ysmcp03-149 ' . $s, 'fields' => [ 'ysmcp03_149_cost' => '40' ] ];
		$t_try(
			'[2] 沒說照哪一邊：不一樣就擋，一列只寫一句，兩個價格都列、兩個選項都寫；一樣的數值（80 與 80.00）不算不一樣',
			static function () use ( $t_imp, $t_row1, $t_base, $t_json, $t_has ) {
				$r  = $t_row1( $t_imp( [ $t_base( 'p1', [ 'regular_price' => '100', 'sale_price' => '90' ] ) ], [], true ) );
				$ok = $t_row1( $t_imp( [ $t_base( 'p1', [ 'regular_price' => '80.00', 'sale_price' => '70.0' ] ) ], [], true ) );
				$e  = (array) ( $r['errors'] ?? [] );
				return 1 === count( $e ) && $t_has( (string) $e[0], [ '100／80', '90／70', 'on_price_conflict: "row"', 'on_price_conflict: "computed"' ] ) && [] === (array) ( $ok['errors'] ?? [] ) ? true : $t_json( [ $e, $ok ] );
			}
		);
		$t_try(
			'[2] row＝照這一列給的（自訂欄位照存、提供者知道這一列給了價格）；computed＝照算出的並附註；列裡沒給價格時照算出的',
			static function () use ( $t_imp, $t_prod, $t_base, $t_ctx, $t_json, $t_dump ) {
				$r   = $t_imp( [ $t_base( 'p2', [ 'regular_price' => '100', 'sale_price' => '90' ] ) ], [ 'on_price_conflict' => 'row' ] );
				$ctx = $t_ctx();
				$c   = $t_imp( [ $t_base( 'p3', [ 'regular_price' => '100', 'sale_price' => '90' ] ) ], [ 'on_price_conflict' => 'computed' ] );
				$n   = $t_imp( [ $t_base( 'p4' ) ], [ 'on_price_conflict' => 'row' ] );
				$p2  = $t_prod( 'p2' );
				$p3  = $t_prod( 'p3' );
				$p4  = $t_prod( 'p4' );
				if ( ! $p2 || ! $p3 || ! $p4 ) {
					return $t_dump( $r ) . $t_dump( $c ) . $t_dump( $n );
				}
				$got = [ $p2->get_regular_price(), $p2->get_sale_price(), $p2->get_meta( '_ysmcp03_149_cost' ), $p3->get_regular_price(), $p3->get_sale_price(), $p4->get_regular_price(), $p4->get_sale_price() ];
				return [ '100', '90', '40', '80', '70', '80', '70' ] === $got && '100' === (string) ( $ctx['row_props']['regular_price'] ?? '' ) && 'row' === ( $ctx['price_from'] ?? '' ) && 1 === (int) ( $c['summary']['price_conflicts'] ?? 0 )
					? true : $t_json( [ $got, $ctx, $c['summary'] ?? 0 ] );
			}
		);
		$t_try(
			'[2] 只更新自訂欄位（update_fields: fields）又選 row：售價完全不動，附註說明；沒選 row 時照算出的改',
			static function () use ( $t_imp, $t_row1, $t_prod, $t_base, $t_json, $t_has ) {
				$opt = [ 'match_by' => 'sku', 'update_fields' => [ 'fields' ] ];
				$row = $t_base( 'p2', [ 'regular_price' => '100', 'sale_price' => '90' ] );
				$row['fields']['ysmcp03_149_cost'] = '55';
				$r   = $t_imp( [ $row ], $opt + [ 'on_price_conflict' => 'row' ] );
				$a   = $t_prod( 'p2' );
				if ( ! $a ) {
					return $t_json( $r );
				}
				$one = [ $a->get_regular_price(), $a->get_sale_price(), $a->get_meta( '_ysmcp03_149_cost' ) ];
				$t_imp( [ $row ], $opt );
				$b   = $t_prod( 'p2' );
				$two = [ $b->get_regular_price(), $b->get_sale_price() ];
				return [ '100', '90', '55' ] === $one && [ '110', '100' ] === $two && $t_has( $t_json( $t_row1( $r ) ), [ '售價不動' ] ) ? true : $t_json( [ $one, $two, $r ] );
			}
		);
		$t_try(
			'[2] 選 row、列裡的原價與特價是空白：等於沒給，照算出的寫，不算不一樣；只有特價空白、原價有值時照這一列',
			static function () use ( $t_imp, $t_row1, $t_prod, $t_base, $t_json ) {
				$opt = [ 'on_price_conflict' => 'row' ];
				$a   = $t_imp( [ $t_base( 'p5', [ 'regular_price' => '', 'sale_price' => '' ] ), $t_base( 'p6', [ 'sale_price' => '' ] ), $t_base( 'p7', [ 'regular_price' => '100', 'sale_price' => '' ] ) ], $opt );
				$got = [];
				foreach ( [ 'p5', 'p6', 'p7' ] as $s ) {
					$p     = $t_prod( $s );
					$got[] = $p ? $p->get_regular_price() . '/' . $p->get_sale_price() : '沒有';
				}
				return [ '80/70', '80/70', '100/' ] === $got && 1 === (int) ( $a['summary']['price_conflicts'] ?? 0 ) ? true : $t_json( [ $got, $a ] );
			}
		);
		$t_try(
			'[2] 只更新自訂欄位又選 row、列裡沒有價格（或空白）：售價一樣不動',
			static function () use ( $t_imp, $t_prod, $t_base, $t_json ) {
				$opt = [ 'match_by' => 'sku', 'update_fields' => [ 'fields' ], 'on_price_conflict' => 'row' ];
				$one = $t_base( 'p5' );
				$two = $t_base( 'p6', [ 'regular_price' => '', 'sale_price' => '' ] );
				$one['fields']['ysmcp03_149_cost'] = '55';
				$two['fields']['ysmcp03_149_cost'] = '56';
				$r   = $t_imp( [ $one, $two ], $opt );
				$p5  = $t_prod( 'p5' );
				$p6  = $t_prod( 'p6' );
				$got = $p5 && $p6 ? [ $p5->get_regular_price(), $p5->get_sale_price(), $p5->get_meta( '_ysmcp03_149_cost' ), $p6->get_regular_price(), $p6->get_sale_price(), $p6->get_meta( '_ysmcp03_149_cost' ) ] : [];
				return [ '80', '70', '55', '80', '70', '56' ] === $got ? true : $t_json( [ $got, $r ] );
			}
		);
		$t_try(
			'[2] 檔案匯入：試算算出幾列價格不一樣；核准單第一眼就寫照哪一邊；背景工作照選的那一邊寫',
			static function () use ( $t_attach, $t_csv, $t_sku, $t_mkagent, $t_call, $t_admin, $t_prod, $t_json, $t_has ) {
				$ag = $t_mkagent( [ 'ys-mcp/woocommerce-products-import-file' => 'auto', 'ys-mcp/woocommerce-import-job-get' => 'auto' ] );
				$in = [
					'attachment_id' => $t_attach( 'price.csv', $t_csv( [ [ 'post_title', 'sku', 'post_status', 'regular_price', 'sale_price', 'meta:_ysmcp03_149_cost' ], [ 'ysmcp03-149 F1', $t_sku( 'f1' ), '草稿', '300', '250', '40' ], [ 'ysmcp03-149 F2', $t_sku( 'f2' ), '草稿', '80', '70', '40' ] ] ), 'text/csv' ),
					'format'        => 'webtoffee',
					'match_by'      => 'sku',
				];
				$none = $t_call( $ag, 'woocommerce-products-import-file', $in + [ 'dry_run' => true ] );
				$in  += [ 'on_price_conflict' => 'row' ];
				$dry  = $t_call( $ag, 'woocommerce-products-import-file', $in + [ 'dry_run' => true ] );
				$go   = $in + [ 'expected_rows' => 2, 'file_hash' => (string) ( $dry['sc']['file_hash'] ?? '' ) ];
				$ask  = $t_call( $ag, 'woocommerce-products-import-file', $go );
				if ( $ask['approval_id'] <= 0 ) {
					return $t_json( [ $none, $dry, $ask ] );
				}
				$card = (string) ( YSApprovalRepository::find( $ask['approval_id'] )['human_preview'] ?? '' );
				YSApprovalRepository::approve( $ask['approval_id'], $t_admin, 24 );
				$run = $t_call( $ag, 'woocommerce-products-import-file', $go + [ '_ys_approval_id' => $ask['approval_id'] ] );
				$job = (string) ( $run['sc']['job_id'] ?? '' );
				for ( $i = 0; '' !== $job && $i < 5; $i++ ) {
					$j = YSImportJobs::run_now( $job );
					if ( null === $j || '' !== (string) ( $j['finished'] ?? '' ) ) {
						break;
					}
					usleep( 200000 );
				}
				$f1  = $t_prod( 'f1' );
				$f2  = $t_prod( 'f2' );
				$got = [ $f1 ? $f1->get_regular_price() : '', $f1 ? $f1->get_sale_price() : '', $f1 ? $f1->get_meta( '_ysmcp03_149_cost' ) : '', $f2 ? $f2->get_regular_price() : '' ];
				return 1 === (int) ( $none['sc']['estimate']['price_conflicts_in_preview'] ?? 0 ) && $t_has( wp_json_encode( json_decode( $card, true ), JSON_UNESCAPED_UNICODE ), [ '價格跟自訂欄位算出的不一樣時', '照匯入資料給的原價、特價寫' ] )
					&& [ '300', '250', '40', '80' ] === $got ? true : $t_json( [ $none['sc']['estimate'] ?? 0, mb_substr( $card, 0, 500 ), $run['text'], $got ] );
			}
		);

		/* ───── 3 圖片 ───── */
		$t_try(
			'[3] 本站媒體庫的網址直接用那個附件（http、https 都算），不重抓；縮圖、別的網站的網址不算',
			static function () use ( $t_attach, $t_png, $t_imp, $t_prod, $t_sku, $t_json, &$t_got ) {
				if ( '' === $t_png ) {
					return '產生不了測試圖';
				}
				$id    = $t_attach( 'own.png', $t_png, 'image/png' );
				$url   = (string) wp_get_attachment_url( $id );
				$other = 0 === strpos( $url, 'https://' ) ? 'http://' . substr( $url, 8 ) : 'https://' . substr( $url, 7 );
				$t_got = [];
				$t_imp( [ [ 'sku' => $t_sku( 'img' ), 'name' => 'ysmcp03-149 圖', 'images' => [ [ 'url' => $url ] ] ] ] );
				$p   = $t_prod( 'img' );
				$got = [ YSImportImageFetcher::find_existing( $url ), YSImportImageFetcher::find_existing( $other ), YSImportImageFetcher::find_existing( str_replace( '.png', '-150x150.png', $url ) ), YSImportImageFetcher::find_existing( 'https://example.com/ysmcp03-149/none.png' ), $p ? (int) $p->get_image_id() : 0 ];
				return [ $id, $id, 0, 0, $id ] === $got && [] === $t_got ? true : $t_json( [ $id, $got, $t_got ] );
			}
		);
		if ( ! $t_net ) {
			$t_skipped( '[3] 圖片主機的網址（沒有檔名）', '這台主機查不到 example.com 的位址，或沒有 cURL、GD' );
		} else {
			$t_try(
				'[3] 網址沒有檔名：英數標題當檔名；中文標題照網址；有檔名的網址照網址',
				static function () use ( &$t_atts, $t_T, $t_json, $t_dump ) {
					$file = static function ( string $url, string $title ) use ( &$t_atts, $t_dump ): string {
						$id = YSImportImageFetcher::fetch( $url, 0, '', $title );
						if ( is_wp_error( $id ) ) {
							return $t_dump( $id );
						}
						$t_atts[] = $id;
						return (string) preg_replace( '/-\d+(?=\.png$)/', '', basename( (string) get_attached_file( $id ) ) );
					};
					$got  = [
						$file( 'https://example.com/ysmcp03-149/' . $t_T . '-a/public', 'YSMCP03149A' ),
						$file( 'https://example.com/ysmcp03-149/' . $t_T . '-b/public', '測試圖片' ),
						$file( 'https://example.com/ysmcp03-149/' . $t_T . '-c/ysmcp03149c.png', 'YSMCP03149X' ),
					];
					return [ 'YSMCP03149A.png', 'public.png', 'ysmcp03149c.png' ] === $got ? true : $t_json( $got );
				}
			);
		}
	}

	/* ───── 3b 同一刻上傳同名的檔案 ───── */
	$t_try(
		'[3] 挑好檔名的同一刻被別的請求用掉：再挑一個，兩邊的檔案都是自己的內容；上傳失敗不留空檔',
		static function () use ( &$t_atts, $t_T, $t_json, $t_dump ) {
			$name  = $t_T . '-claim.csv';
			$had   = has_filter( 'wp_unique_filename' ); // 別的外掛也可能掛著。
			$other = '';
			$race  = static function ( $n, $ext, $dir ) use ( &$other ) {
				if ( '' === $other ) {
					$other = $dir . '/' . $n;
					file_put_contents( $other, 'OTHER' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				}
				return $n;
			};
			add_filter( 'wp_unique_filename', $race, 1, 3 );
			$r = YSMediaUploader::from_base64( base64_encode( "a,b\n1,2\n" ), $name, [ 'title' => $t_T . ' claim' ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			remove_filter( 'wp_unique_filename', $race, 1 );
			if ( is_wp_error( $r ) ) {
				return $t_dump( $r );
			}
			$t_atts[] = (int) $r['id'];
			$mine     = (string) get_attached_file( (int) $r['id'] );
			$got      = [ '' !== $other && is_file( $other ) ? file_get_contents( $other ) : '', $mine !== $other, is_file( $mine ) ? file_get_contents( $mine ) : '' ]; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			// 檔案沒搬成：佔住的空檔要刪掉。
			$new  = '';
			$skip = static function ( $move, $file, $path ) use ( &$new ) {
				$new = (string) $path;
				return true;
			};
			$fail = static fn( $up ) => [ 'error' => 'ysmcp03 失敗' ];
			add_filter( 'pre_move_uploaded_file', $skip, 10, 3 );
			add_filter( 'wp_handle_upload', $fail );
			$e = YSMediaUploader::from_base64( base64_encode( "a,b\n1,2\n" ), $name, [] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			remove_filter( 'pre_move_uploaded_file', $skip );
			remove_filter( 'wp_handle_upload', $fail );
			wp_delete_file( $other );
			$left = '' !== $new && file_exists( $new );
			return [ 'OTHER', true, "a,b\n1,2\n" ] === $got && is_wp_error( $e ) && '' !== $new && ! $left && $had === has_filter( 'wp_unique_filename' ) ? true : $t_json( [ $got, $mine, $other, is_wp_error( $e ) ? $e->get_error_message() : $e, $new, $left, has_filter( 'wp_unique_filename' ) ] );
		}
	);

	/* ───── 4 YS CACHE 的自動清除 ───── */
	$t_real = class_exists( '\YangSheep\Cache\YSCache' );
	if ( ! $t_real ) {
		require_once __DIR__ . '/fixtures/ys-cache-auto-stub.php';
	}
	$t_repo = '\YangSheep\Cache\Database\YSCacheSettingsRepo';
	$t_auto = static function ( bool $on ) use ( $t_real, $t_repo ): bool {
		if ( ! $t_real ) {
			\YangSheep\Cache\YSCache::$auto = $on;
			return true;
		}
		$repo = $t_repo;
		return $repo::save( [ 'auto_purge' => $on, 'enabled' => true ] + $repo::get( true ) ) && (bool) ( \YangSheep\Cache\YSCache::settings( true )['auto_purge'] ?? ! $on ) === $on;
	};
	$t_can  = is_callable( [ '\YangSheep\Cache\YSCache', 'settings' ] ) && ( ! $t_real || ( is_callable( [ $t_repo, 'save' ] ) && is_callable( [ $t_repo, 'get' ] ) ) );
	if ( ! $t_can ) {
		$t_skipped( '[4] YS CACHE 的自動清除', '站上的 YS CACHE 沒有設定介面' );
	} else {
		$t_was = $t_real ? $t_repo::get( true ) : null;
		$t_ys  = static fn( array $rows ): array => array_values( array_filter( $rows, static fn( $r ): bool => 'YS CACHE' === ( $r['cache'] ?? '' ) ) );
		try {
			$t_opts[] = 'ysmcp03_149_opt';
			$t_write  = static function () use ( $t_ys ): array {
				YSCachePurger::begin();
				update_option( 'ysmcp03_149_opt', (string) microtime( true ), false );
				$names = YSCachePurger::end( true );
				return [ $names, $t_ys( (array) ( YSCachePurger::last()['results'] ?? [] ) ), YSCachePurger::held() ];
			};
			$t_try(
				'[4] 關掉自動清除：寫入後 YS CACHE 一列 skipped、說明怎麼清，清了的名單沒有 YS CACHE；打開就照舊清',
				static function () use ( $t_auto, $t_write, $t_json, $t_has ) {
					if ( ! $t_auto( false ) ) {
						return '關不掉測試站的自動清除';
					}
					[ $names, $rows, $held ] = $t_write();
					if ( ! $t_auto( true ) ) {
						return '打不開測試站的自動清除';
					}
					[ $names2, $rows2, $held2 ] = $t_write();
					$in = static fn( array $list ): bool => [] !== array_filter( $list, static fn( string $n ): bool => 0 === strpos( $n, 'YS CACHE' ) );
					return 1 === count( $rows ) && 'skipped' === $rows[0]['status'] && $t_has( $rows[0]['message'], [ '自動清除', 'cache-purge' ] ) && ! $in( $names ) && '' !== $held
						&& [] !== $rows2 && 'skipped' !== $rows2[0]['status'] && $in( $names2 ) && '' === $held2 ? true : $t_json( [ $names, $rows, $held, $names2, $rows2, $held2 ] );
				}
			);
			$t_try(
				'[4] 關掉自動清除：使用者叫 AI 清的（cache-purge 單頁與整站、cache-flush）照樣清',
				static function () use ( $t_auto, $t_ys, $t_json ) {
					if ( ! $t_auto( false ) ) {
						return '關不掉測試站的自動清除';
					}
					$a  = $t_ys( (array) YSCachePurger::manual( 'site', [], [] )['results'] );
					$b  = $t_ys( (array) YSCachePurger::manual( 'page', [ home_url( '/ysmcp03-149/' ) ], [] )['results'] );
					$c  = YSSiteTools::flush_cache();
					$ok = [] !== $a && 'ok' === $a[0]['status'] && [] !== $b && 'ok' === $b[0]['status'] && is_array( $c ) && false !== mb_strpos( $t_json( $c ), 'YS CACHE' );
					return $ok ? true : $t_json( [ $a, $b, $c ] );
				}
			);
			$t_try(
				'[4] 關掉自動清除：經 YSToolCaller 的寫入，稽核寫「沒有清快取」與原因',
				static function () use ( $t_auto, $t_mkagent, $t_call, $t_audit, $t_T, $t_json, $t_has, &$t_atts ) {
					if ( ! $t_auto( false ) ) {
						return '關不掉測試站的自動清除';
					}
					$ag = $t_mkagent( [ 'ys-mcp/post-create' => 'auto', 'ys-mcp/post-update' => 'auto' ] );
					$id = (int) wp_insert_post( [ 'post_title' => $t_T . ' 文章', 'post_status' => 'publish', 'post_type' => 'post' ] );
					$t_atts[] = $id;
					$r   = $t_call( $ag, 'post-update', [ 'post_id' => $id, 'title' => $t_T . ' 文章改' ] );
					$a   = $t_audit( $ag );
					// 已發佈的文章可能要核准：看得到就好，沒寫入不測稽核。
					if ( 'approval_required' === $r['code'] ) {
						return true;
					}
					$others = false !== mb_strpos( $a, '已清快取' ); // 站上另有別的快取外掛時，稽核寫的是清了哪些。
					return ! $r['error'] && ( $others || $t_has( $a, [ '沒有清快取', '自動清除' ] ) ) ? true : $t_json( [ $r, $a ] );
				}
			);
		} finally {
			if ( $t_real && is_array( $t_was ) ) {
				$t_check( '[4] 測試站的 YS CACHE 設定還原', $t_repo::save( $t_was ) && $t_repo::get( true ) == $t_was ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
			}
		}
	}

	/* ───── 5 YS CART 訂單 ───── */
	if ( ! $t_shop ) {
		$t_skipped( '[5] YS CART 訂單', '站上沒有 YS CART' );
	} else {
		$t_o = static fn( array $x = [] ): object => (object) ( $x + [
			'id'               => 0,
			'order_number'     => 'YSMCP03149',
			'status'           => 'processing',
			'payment_method'   => 'ys_ec_payuni_credit',
			'gateway_id'       => 'ys_ec_payuni_credit',
			'gateway_trade_no' => 'T149',
			'paid_at'          => '2026-12-01 10:00:00',
			'payment_detail'   => '',
			'total'            => '1000.00',
			'refunded_amount'  => '0.00',
			'currency'         => 'TWD',
			'tracking_number'  => '',
		] );
		$t_cod = static fn( array $x = [] ): object => $t_o( $x + [ 'payment_method' => 'ys_ec_cod', 'gateway_id' => 'ys_ec_cod', 'gateway_trade_no' => '' ] );
		$t_mgr = '\YangSheep\Ecommerce\Email\YSEmailManager';
		$t_try(
			'[5] 貨到付款、門市自取付款還沒完成：字樣是「貨到付款，取貨時付款」、有付款時間的說明；完成與刷卡的照原來',
			static function () use ( $t_o, $t_cod, $t_json ) {
				$self = $t_o( [ 'payment_method' => 'ys_ec_pickup_onsite', 'gateway_id' => 'ys_ec_pickup_onsite' ] );
				$got  = [
					YSCartEnv::order_status_label( $t_cod() ), YSCartEnv::order_status_label( $self ), YSCartEnv::payment_display( $t_cod( [ 'status' => 'shipped' ] ) ), '' !== YSCartEnv::payment_note( $t_cod() ),
					YSCartEnv::payment_note( $t_cod( [ 'status' => 'completed' ] ) ), YSCartEnv::order_status_label( $t_o() ) === YSCartEnv::status_label( 'processing' ), YSCartEnv::payment_note( $t_o() ),
					YSCartEnv::order_status_label( $t_cod( [ 'status' => 'shipped' ] ) ) === YSCartEnv::status_label( 'shipped' ),
				];
				$l = YSCartEnv::AWAITING_LABEL;
				return [ $l, $l, $l, true, '', true, '', true ] === $got ? true : $t_json( $got );
			}
		);
		$t_try(
			'[5] 有沒有收到錢：刷卡已付＝有；貨到付款處理中、已出貨＝沒有，完成＝有；待付款、0 元、已全額退款＝沒有',
			static function () use ( $t_o, $t_cod, $t_json ) {
				$got = array_map(
					[ YSCartOrderTools::class, 'money_collected' ],
					[ $t_o(), $t_o( [ 'status' => 'completed' ] ), $t_cod(), $t_cod( [ 'status' => 'shipped' ] ), $t_cod( [ 'status' => 'completed' ] ), $t_o( [ 'status' => 'pending', 'paid_at' => null, 'gateway_trade_no' => '' ] ), $t_o( [ 'total' => '0.00' ] ), $t_o( [ 'status' => 'refunded', 'refunded_amount' => '1000.00' ] ) ]
				);
				return [ true, true, false, false, true, false, false, false ] === $got ? true : $t_json( $got );
			}
		);
		$t_try(
			'[5] 會寄的信：刷卡處理中＝付款完成；貨到付款處理中＝貨到付款訂單成立、不是付款完成，改回待付款不寄顧客信',
			static function () use ( $t_o, $t_cod, $t_mgr, $t_json ) {
				$keys = static fn( string $to, object $o ): array => array_column( YSCartOrderTools::emails_for( $to, $o ), 'key' );
				$card = $keys( 'processing', $t_o( [ 'status' => 'pending' ] ) );
				$cod  = $keys( 'processing', $t_cod( [ 'status' => 'pending' ] ) );
				$back = $keys( 'pending', $t_cod() );
				$new  = method_exists( $t_mgr, 'deferred_payment_method' );
				$ok   = in_array( 'order_paid', $card, true ) && ( $new ? in_array( 'order_cod_placed', $cod, true ) && ! in_array( 'order_paid', $cod, true ) && ! in_array( 'order_pending', $back, true ) : in_array( 'order_paid', $cod, true ) );
				return $ok ? true : $t_json( [ $card, $cod, $back, $new ] );
			}
		);
		$t_try(
			'[5] 會做的事照訂單從哪裡來：已出貨改取消不補庫存；待出貨改取消補庫存；異常改取消照 YS CART 版本（3.0.6 起補庫存）、其他照退；推薦獎勵只有取消才收回；待付款改處理中才有付款完成那一套；已出貨沒有新竹物流那一句；付款失敗改取消只收回獎勵',
			static function () use ( $t_o, $t_cod, $t_json, $t_has ) {
				$act = static fn( string $to, object $o ): string => implode( '｜', YSCartOrderTools::actions_for( $to, $o ) );
				$a   = $act( 'cancelled', $t_cod( [ 'status' => 'shipped' ] ) );
				$b   = $act( 'cancelled', $t_cod( [ 'status' => 'awaiting_ship' ] ) );
				$c   = $act( 'cancelled', $t_o( [ 'status' => 'abnormal' ] ) );
				$d   = $act( 'timeout', $t_o( [ 'status' => 'pending', 'paid_at' => null ] ) );
				$e   = $act( 'processing', $t_o( [ 'status' => 'pending', 'paid_at' => null ] ) );
				$f   = $act( 'processing', $t_o( [ 'status' => 'awaiting_ship' ] ) );
				$g   = $act( 'shipped', $t_o() );
				$h   = $act( 'completed', $t_cod( [ 'status' => 'shipped' ] ) );
				$i   = $act( 'cancelled', $t_o( [ 'status' => 'failed', 'paid_at' => null ] ) );
				$odd = is_callable( [ '\YangSheep\Ecommerce\Services\Order\YSOrderCancelService', 'view' ] ) ? [ '補回這張訂單扣掉的庫存' ] : [ '庫存不會補回', '待付款' ];
				$ok  = $t_has( $a, [ '庫存不會自動補回', '推薦獎勵' ] ) && $t_has( $b, [ '補回這張訂單扣掉的庫存' ] ) && false === mb_strpos( $b, '不會自動補回' )
					&& $t_has( $c, array_merge( $odd, [ '退回這張訂單折抵的購物金', '推薦獎勵' ] ) ) && $t_has( $d, [ '補回這張訂單扣掉的庫存', '優惠券' ] ) && false === mb_strpos( $d, '推薦獎勵' )
					&& $t_has( $e, [ '寫入付款時間', '購物金回饋', '會員等級' ] ) && false === mb_strpos( $f, '購物金回饋' ) && false === mb_strpos( $g, '新竹' ) && $t_has( $h, [ '數位內容權限' ] )
					&& $t_has( $i, [ '推薦獎勵' ] ) && false === mb_strpos( $i, '購物金' ) && false === mb_strpos( $i, '庫存' );
				return $ok ? true : $t_json( [ $a, $b, $c, $d, $e, $f, $g, $h, $i ] );
			}
		);
		$t_try(
			'[5] 照 YS CART 自己的判斷：異常、已取消改成付款後狀態算一次付款時列出那一套；舊狀態 paid 改取消會不會補庫存；發票設成完成才開時，處理中與已出貨不寫會開',
			static function () use ( $t_o, $t_cod, $t_json ) {
				$act  = static fn( string $to, object $o ): string => implode( '｜', YSCartOrderTools::actions_for( $to, $o ) );
				$ns   = '\YangSheep\Ecommerce\Services\\';
				$plan = $ns . 'Order\YSOrderStatusEventPhasePlan';
				$st   = $ns . 'Checkout\YSStockRestoreService';
				$gen  = is_callable( [ $plan, 'is_paid_generation' ] );
				$bad  = [];
				foreach ( [ [ 'abnormal', 'processing' ], [ 'cancelled', 'completed' ], [ 'failed', 'shipped' ], [ 'awaiting_ship', 'shipped' ] ] as [ $from, $to ] ) {
					$want = $gen ? (bool) $plan::is_paid_generation( $from, $to ) : in_array( $from, YSCartOrderTools::NON_PAID_STATUSES, true );
					$text = $act( $to, $t_o( [ 'status' => $from ] ) );
					if ( $want !== ( false !== mb_strpos( $text, '購物金回饋' ) ) ) {
						$bad[] = [ $from, $to, $want, $text ];
					}
				}
				foreach ( [ 'paid', 'shipping', 'shipped', 'completed', 'awaiting_ship' ] as $from ) {
					$o    = $t_o( [ 'status' => $from, 'total' => '0.00' ] );
					$want = is_callable( [ $st, 'restores_on_status_transition' ] ) ? (bool) $st::restores_on_status_transition( $from, 'cancelled' ) : 'awaiting_ship' === $from;
					$text = $act( 'cancelled', $o );
					if ( $want !== ( false !== mb_strpos( $text, '補回這張訂單扣掉的庫存' ) ) ) {
						$bad[] = [ $from, 'cancelled', $want, $text ];
					}
				}
				$inv = static fn( string $from, string $to, string $when ): bool => false !== mb_strpos( implode( '｜', YSCartOrderTools::unpaid_effects_for( $from, $to, [ 'invoice' => [ 'mode' => 'auto', 'auto_issue_trigger' => $when ] ] ) ), '自動開立電子發票' );
				$got = [ $inv( 'pending', 'processing', 'completed' ), $inv( 'pending', 'shipped', 'completed' ), $inv( 'shipped', 'completed', 'completed' ), $inv( 'pending', 'processing', 'processing' ), $inv( 'pending', 'shipped', 'processing' ), $inv( 'pending', 'shipped', 'paid' ) ];
				if ( [ false, false, true, true, false, true ] !== $got ) {
					$bad[] = $got;
				}
				return [] === $bad ? true : $t_json( $bad );
			}
		);
		$t_try(
			'[5] 貨到付款改成處理中、待出貨、已出貨不用確認收款，改成已完成要；一般訂單沒有付款紀錄照舊要',
			static function () use ( $t_o, $t_cod, $t_json ) {
				$need = static fn( object $o, string $to ): bool => is_wp_error( YSCartOrderTools::unpaid_guard( $o, $to, [] ) );
				$x    = [ 'status' => 'pending', 'paid_at' => null ];
				$got  = [ $need( $t_cod( $x ), 'processing' ), $need( $t_cod( $x ), 'shipped' ), $need( $t_cod( $x ), 'completed' ), $need( $t_o( $x ), 'processing' ) ];
				return [ false, false, true, true ] === $got ? true : $t_json( $got );
			}
		);

		// 真的訂單（資料表）。
		$t_new = static function ( array $x ) use ( $wpdb, $t_admin, &$t_orders ): int {
			$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'ys_ec_orders',
				$x + [
					'order_number'   => 'YSMCP03149' . wp_rand( 100000, 999999 ),
					'customer_id'    => 0,
					'user_id'        => $t_admin,
					'status'         => 'processing',
					'subtotal'       => 100,
					'total'          => 100,
					'payment_method' => 'ys_ec_cod',
					'gateway_id'     => 'ys_ec_cod',
					'paid_at'        => current_time( 'mysql' ),
					'billing_name'   => 'ysmcp03-149 帳單',
					'billing_phone'  => '0900000000',
					'billing_email'  => 'ysmcp03-149@example.com',
					'shipping_name'  => 'ysmcp03-149 收件',
					'shipping_phone' => '0900000000',
					'created_at'     => current_time( 'mysql' ),
					'status_event_queue' => '[]', // YS CART 建的訂單都是這個值；空值時它不肯改狀態。
				]
			);
			if ( ! $ok ) {
				throw new \RuntimeException( '建測試訂單失敗：' . $wpdb->last_error );
			}
			$t_orders[] = (int) $wpdb->insert_id;
			return (int) $wpdb->insert_id;
		};
		$t_paid = [ 'payment_method' => 'ys_ec_payuni_credit', 'gateway_id' => 'ys_ec_payuni_credit', 'gateway_trade_no' => 'YSMCP03149T' ];
		$t_text = static fn( $card ): string => is_array( $card ) ? (string) ( $card['summary'] ?? '' ) . '｜' . implode( '｜', array_map( static fn( array $r ): string => $r['label'] . '：' . $r['value'], (array) ( $card['rows'] ?? [] ) ) ) . '｜' . implode( '｜', (array) ( $card['warnings'] ?? [] ) ) : '';
		$t_try(
			'[5] 刷卡已付的訂單改取消、付款失敗、逾時：不開核准單，說明要到後台按「取消訂單…」；改成已出貨照常開',
			static function () use ( $t_new, $t_paid, $t_dump, $t_has ) {
				$id = $t_new( $t_paid );
				foreach ( [ 'cancelled', 'failed', 'timeout' ] as $to ) {
					$r = YSCartOrderTools::validate_status( [ 'order_id' => $id, 'status' => $to, 'expected_status' => 'processing' ] );
					if ( ! is_wp_error( $r ) || 'ys_mcp_yscart_paid_order' !== $r->get_error_code() || ! $t_has( $r->get_error_message(), [ '已經收款', '取消訂單…', '訂單沒有動' ] ) ) {
						return $to . ' ' . $t_dump( $r );
					}
				}
				$s = YSCartOrderTools::validate_status( [ 'order_id' => $id, 'status' => 'shipped', 'expected_status' => 'processing' ] );
				return true === $s ? true : $t_dump( $s );
			}
		);
		$t_try(
			'[5] 貨到付款還沒收錢：可以直接取消，核准單寫「還沒收到錢，不用退款」，狀態不寫成已付款；真的取消成功',
			static function () use ( $t_new, $t_text, $t_dump, $t_has ) {
				$id   = $t_new( [] );
				$in   = [ 'order_id' => $id, 'status' => 'cancelled', 'expected_status' => 'processing' ];
				$ok   = YSCartOrderTools::validate_status( $in );
				$text = $t_text( YSCartOrderTools::preview_status( $in ) );
				if ( true !== $ok || ! $t_has( $text, [ '貨到付款，取貨時付款 → ', '付款：取貨時才付款，還沒收到錢，不用退款', '補回這張訂單扣掉的庫存', '寄信：顧客：訂單取消' ] ) || false !== mb_strpos( $text, '已付款' ) ) {
					return $t_dump( $ok ) . $text;
				}
				$r = YSCartOrderTools::update_status( $in );
				return is_array( $r ) && 'cancelled' === $r['status'] ? true : $t_dump( $r );
			}
		);
		$t_try(
			'[5] 貨到付款改成已完成：核准單提醒這就是當成收到錢',
			static function () use ( $t_new, $t_text, $t_has ) {
				$id   = $t_new( [ 'status' => 'shipped' ] );
				$text = $t_text( YSCartOrderTools::preview_status( [ 'order_id' => $id, 'status' => 'completed', 'expected_status' => 'shipped' ] ) );
				return $t_has( $text, [ '當成已經收到錢' ] ) ? true : $text;
			}
		);
		$t_try(
			'[5] 訂單異常、有付款時間的改成取消：核准單提醒先核對是不是收過錢',
			static function () use ( $t_new, $t_paid, $t_text, $t_dump, $t_has ) {
				$id   = $t_new( $t_paid + [ 'status' => 'abnormal' ] );
				$in   = [ 'order_id' => $id, 'status' => 'cancelled', 'expected_status' => 'abnormal' ];
				$ok   = YSCartOrderTools::validate_status( $in );
				$text = $t_text( YSCartOrderTools::preview_status( $in ) );
				return true === $ok ? ( $t_has( $text, [ '付款：這張訂單有付款紀錄', '核對是不是收過錢', is_callable( [ '\YangSheep\Ecommerce\Services\Order\YSOrderCancelService', 'view' ] ) ? '補回這張訂單扣掉的庫存' : '庫存不會補回' ] ) ? true : $text ) : ( is_wp_error( $ok ) && 'ys_mcp_yscart_paid_order' === $ok->get_error_code() ? true : $t_dump( $ok ) );
			}
		);
		$t_try(
			'[5] 已取消、庫存已歸還的訂單改回處理中：YS CART 不讓改的，不開核准單、帶它的原因；沒有庫存紀錄的舊單照開並提醒不會重新扣庫存',
			static function () use ( $t_new, $wpdb, $t_text, $t_json, $t_dump, $t_has ) {
				if ( ! is_callable( [ '\YangSheep\Ecommerce\Services\Checkout\YSStockRestoreService', 'admin_revival_blocked' ] ) ) {
					return true; // 舊版 YS CART 沒有這個判斷。
				}
				$out = [];
				foreach ( [ [ 'stock_line_reserved' => true, 'stock_line_held' => false ], [] ] as $meta ) {
					$id = $t_new( [ 'status' => 'cancelled' ] );
					$wpdb->insert( $wpdb->prefix . 'ys_ec_order_items', [ 'order_id' => $id, 'product_id' => 0, 'product_title' => 'ysmcp03-149', 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100, 'meta' => wp_json_encode( (object) $meta ) ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$in    = [ 'order_id' => $id, 'status' => 'processing', 'expected_status' => 'cancelled' ];
					$out[] = [ YSCartOrderTools::validate_status( $in ), $t_text( YSCartOrderTools::preview_status( $in ) ) ];
				}
				[ $a, $b ] = $out;
				return is_wp_error( $a[0] ) && 'ys_mcp_yscart_stock_returned' === $a[0]->get_error_code() && $t_has( $a[0]->get_error_message(), [ '庫存已歸還', '訂單沒有動' ] ) && true === $b[0] && $t_has( $b[1], [ '不會重新扣庫存' ] ) ? true : $t_dump( $a[0] ) . $t_dump( $b[0] ) . $b[1];
			}
		);
		$t_new_plan = is_callable( [ '\YangSheep\Ecommerce\Services\Order\YSOrderTrashPlan', 'for_order' ] );
		$t_plan     = $t_new_plan || is_callable( [ '\YangSheep\Ecommerce\Services\Order\YSOrderTrashService', 'admin_trash_plan' ] );
		$t_try(
			'[5] 垃圾桶：核准單寫明不能還原；會先取消的寫出取消會做的事；YS CART 會拒絕的（已收款）不開核准單、帶它的原因',
			static function () use ( $t_new, $t_paid, $t_text, $t_plan, $t_dump, $t_has ) {
				$cod  = $t_new( [] );
				$paid = $t_new( $t_paid );
				$text = $t_text( YSCartOrderTools::preview_trash( [ 'order_id' => $cod ] ) );
				$a    = YSCartOrderTools::validate_trash( [ 'order_id' => $cod ] );
				$b    = YSCartOrderTools::validate_trash( [ 'order_id' => $paid ] );
				if ( true !== $a || ! $t_has( $text, [ '不能還原' ] ) || false !== mb_strpos( $text, '可以在後台還原' ) ) {
					return $t_dump( $a ) . $text;
				}
				if ( ! $t_plan ) {
					return true === $b ? true : $t_dump( $b ); // YS CART 3.0.2.1.5 以前沒有這個判斷。
				}
				return $t_has( $text, [ '先把這張訂單改成「已取消」', '補回這張訂單扣掉的庫存' ] ) && is_wp_error( $b ) && 'ys_mcp_yscart_trash_refused' === $b->get_error_code() && mb_strlen( $b->get_error_message() ) > 30 ? true : $text . $t_dump( $b );
			}
		);
		$t_try(
			'[5] 垃圾桶：取消後的付款監控還沒結束的，YS CART 擋的就不開核准單；訂單異常照 YS CART 的版本（不收，或先改回再取消、補回庫存）；取消那一步不寄信的版本不寫會寄信',
			static function () use ( $t_new, $t_text, $t_plan, $t_new_plan, $t_dump, $t_has ) {
				if ( ! $t_plan ) {
					return true;
				}
				$code  = [ 'payment_method' => 'ys_ec_payuni_atm', 'gateway_id' => 'ys_ec_payuni_atm', 'paid_at' => null ];
				$watch = $t_new( $code + [ 'status' => 'cancelled', 'payment_detail' => wp_json_encode( [ '_ys_payment_settlement' => [ 'post_cancel_watch' => [ 'schema' => 1, 'state' => 'watching', 'stop_at' => time() + 3600 ] ] ] ) ] );
				$a     = YSCartOrderTools::validate_trash( [ 'order_id' => $watch ] );
				$odd   = $t_new( [ 'status' => 'abnormal', 'paid_at' => null, 'payment_method' => 'ys_ec_bank_transfer', 'gateway_id' => 'ys_ec_bank_transfer' ] );
				$b     = YSCartOrderTools::validate_trash( [ 'order_id' => $odd ] );
				$text  = $t_text( YSCartOrderTools::preview_trash( [ 'order_id' => $odd ] ) );
				$mail  = $t_text( YSCartOrderTools::preview_trash( [ 'order_id' => $t_new( [] ) ] ) );
				$quiet = defined( 'YangSheep\Ecommerce\Services\Order\YSOrderStatusSets::ADMIN_TRASH_EVENT_SOURCE' );
				$ok    = $t_new_plan
					? true === $a && true === $b && $t_has( $text, [ '先把這張訂單改成「已取消」', '補回這張訂單扣掉的庫存' ] )
					: is_wp_error( $a ) && $t_has( $a->get_error_message(), [ '監控' ] ) && is_wp_error( $b ) && $t_has( $b->get_error_message(), [ '訂單異常' ] );
				return $ok && $quiet === $t_has( $mail, [ '移到垃圾桶不寄取消通知' ] ) && $quiet !== $t_has( $mail, [ '寄信：顧客：訂單取消' ] ) ? true : $t_dump( $a ) . $t_dump( $b ) . $text . '／' . $mail;
			}
		);
		$t_try(
			'[5] 垃圾桶：貨到付款、已完成的訂單，YS CART 收的話核准單寫明已經收到錢、移入不會退款；還沒收錢的不寫',
			static function () use ( $t_new, $t_text, $t_dump, $t_has ) {
				$id   = $t_new( [ 'status' => 'completed' ] );
				$a    = YSCartOrderTools::validate_trash( [ 'order_id' => $id ] );
				$text = $t_text( YSCartOrderTools::preview_trash( [ 'order_id' => $id ] ) );
				$cod  = $t_text( YSCartOrderTools::preview_trash( [ 'order_id' => $t_new( [] ) ] ) );
				$ok   = is_wp_error( $a ) ? 'ys_mcp_yscart_trash_refused' === $a->get_error_code() : $t_has( $text, [ '已經收到錢', '不會退款' ] );
				return $ok && ! $t_has( $cod, [ '已經收到錢' ] ) ? true : $t_dump( $a ) . $text . '／' . $cod;
			}
		);
		$t_try(
			'[5] 永久刪除：不在垃圾桶裡的不開核准單',
			static function () use ( $t_new, $t_dump ) {
				$a = YSCartOrderTools::validate_delete( [ 'order_id' => $t_new( [ 'status' => 'cancelled' ] ) ] );
				$b = YSCartOrderTools::validate_delete( [ 'order_id' => $t_new( [ 'status' => 'trash' ] ) ] );
				return is_wp_error( $a ) && 'ys_mcp_yscart_not_in_trash' === $a->get_error_code() && true === $b ? true : $t_dump( $a ) . $t_dump( $b );
			}
		);
		$t_try(
			'[5] 查詢：貨到付款的訂單不寫已付款，付款時間附說明；刷卡的說明是空字串',
			static function () use ( $t_new, $t_paid, $t_json ) {
				$a = YSCartReadTools::get_order( [ 'order_id' => $t_new( [] ) ] );
				$b = YSCartReadTools::get_order( [ 'order_id' => $t_new( $t_paid ) ] );
				return is_array( $a ) && YSCartEnv::AWAITING_LABEL === $a['status_label'] && YSCartEnv::AWAITING_LABEL === $a['payment_display'] && false !== mb_strpos( $a['payment']['note'], '還沒收到錢' ) && is_array( $b ) && '' === $b['payment']['note'] && YSCartEnv::AWAITING_LABEL !== $b['status_label']
					? true : $t_json( [ $a, $b ] );
			}
		);
	}

	/* ───── 6 是哪一個 AI 代理 ───── */
	$t_try(
		'[6] 後台工作階段帶代理編號與名稱；沒有代理的不帶；操作歷史的來源名稱：MCP 請求與後台表單都填得出來，別人填過的、不是 AI 的不動',
		static function () use ( $t_mkagent, $t_admin, $t_T, &$t_session, $t_json ) {
			$ag    = $t_mkagent( [] );
			$agent = YSAgentRepository::find( $ag );
			$mgr   = \WP_Session_Tokens::get_instance( $t_admin );
			$ask   = static fn( array $o ): array => (array) apply_filters( 'ys_admin_menu_history_origin', $o, [] );
			YSRequestContext::set( $agent, '127.0.0.1' );
			$tok         = YSAssistantAccount::create_loopback_session( $t_admin, time() + 60 );
			$t_session[] = $tok;
			$mcp         = $ask( [ 'type' => 'ai', 'label' => '' ] );
			YSRequestContext::clear();
			$bare        = YSAssistantAccount::create_loopback_session( $t_admin, time() + 60 );
			$t_session[] = $bare;
			$with        = (array) $mgr->get( $tok );
			$none        = (array) $mgr->get( $bare );
			$old         = $_COOKIE[ LOGGED_IN_COOKIE ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $t_admin, time() + 60, 'logged_in', $tok );
			$form        = $ask( [ 'type' => 'ai', 'label' => '' ] );
			$kept        = [ $ask( [ 'type' => 'ai', 'label' => 'x' ] ), $ask( [ 'type' => 'admin', 'label' => '' ] ) ];
			if ( null === $old ) {
				unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
			} else {
				$_COOKIE[ LOGGED_IN_COOKIE ] = $old;
			}
			$name = (string) $agent['name'];
			return $ag === ( $with['ys_mcp_agent_id'] ?? 0 ) && $name === ( $with['ys_mcp_agent_name'] ?? '' ) && 1 === ( $with['ys_mcp_loopback'] ?? 0 ) && ! isset( $none['ys_mcp_agent_id'] ) && 1 === ( $none['ys_mcp_loopback'] ?? 0 )
				&& $name === $mcp['label'] && $name === $form['label'] && 'x' === $kept[0]['label'] && '' === $kept[1]['label'] && 0 === strpos( $name, $t_T ) ? true : $t_json( [ $with, $none, $mcp, $form, $kept ] );
		}
	);
} finally {
	YSRequestContext::clear();
	wp_set_current_user( $t_admin );
	foreach ( $t_session as $t_tok ) {
		\WP_Session_Tokens::get_instance( $t_admin )->destroy( $t_tok );
	}
	foreach ( $t_opts as $t_name ) {
		delete_option( $t_name );
	}
	if ( $t_woo ) {
		foreach ( array_diff( YSImportJobs::all_ids(), $t_jobs0 ) as $t_id ) {
			YSImportJobs::unschedule( $t_id );
			YSImportJobs::delete( $t_id );
		}
		$t_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s", $wpdb->esc_like( $t_T ) . '%' ) ) ); // phpcs:ignore WordPress.DB
		foreach ( $t_ids as $t_id ) {
			wp_delete_post( $t_id, true );
		}
	}
	foreach ( array_unique( array_filter( $t_atts ) ) as $t_id ) {
		'attachment' === get_post_type( $t_id ) ? wp_delete_attachment( $t_id, true ) : wp_delete_post( $t_id, true );
	}
	$t_like = $wpdb->esc_like( 'YSMCP03149' ) . '%';
	if ( [] !== $t_orders ) {
		foreach ( $t_orders as $t_id ) {
			if ( 0 === strpos( (string) $wpdb->get_var( $wpdb->prepare( "SELECT order_number FROM {$wpdb->prefix}ys_ec_orders WHERE id = %d", $t_id ) ), 'YSMCP03149' ) ) { // phpcs:ignore WordPress.DB
				foreach ( [ 'ys_ec_order_items', 'ys_ec_order_logs' ] as $t_tab ) {
					if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $t_tab ) ) ) ) { // phpcs:ignore WordPress.DB
						$wpdb->delete( $wpdb->prefix . $t_tab, [ 'order_id' => $t_id ] ); // phpcs:ignore WordPress.DB
					}
				}
				$wpdb->delete( $wpdb->prefix . 'ys_ec_orders', [ 'id' => $t_id ] ); // phpcs:ignore WordPress.DB
			}
		}
	}
	foreach ( $t_agents as $t_id ) {
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $t_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $t_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		YSAgentRepository::revoke( $t_id ); // 啟用中的代理不能直接刪。
		YSAgentRepository::delete( $t_id );
	}
	$t_left = [
		'商品與附件' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s AND post_type IN ('product','attachment','post')", $wpdb->esc_like( $t_T ) . '%' ) ), // phpcs:ignore WordPress.DB
		'訂單'       => $t_shop ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ys_ec_orders WHERE order_number LIKE %s", $t_like ) ) : 0, // phpcs:ignore WordPress.DB
		'代理'       => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'agents' ) . ' WHERE name LIKE %s', $wpdb->esc_like( $t_T ) . '%' ) ), // phpcs:ignore WordPress.DB
		'工作'       => $t_woo ? count( array_diff( YSImportJobs::all_ids(), $t_jobs0 ) ) : 0,
	];
	$t_check( '[清理] 自建資料都刪掉', 0 === array_sum( $t_left ), $t_json( $t_left ) );
}

/* ───── V 文件與版本 ───── */
$t_try(
	'[V] 版本 1.4.9 以上；CHANGELOG、guides 寫了新的選項與規則',
	static function () use ( $t_read, $t_has ) {
		$log = $t_read( 'CHANGELOG.md' );
		return version_compare( YS_MCP_VERSION, '1.4.9', '>=' ) && $t_has( $log, [ '## 1.4.9', 'on_price_conflict', '自動清除', '貨到付款' ] ) && $t_has( $t_read( 'guides/woocommerce-import.md' ), [ 'on_price_conflict', '已發佈', 'null' ] )
			&& $t_has( $t_read( 'guides/core.md' ), [ '自動清除' ] ) && $t_has( $t_read( 'guides/yscart.md' ), [ '不能還原', '貨到付款' ] ) && false === mb_strpos( $t_read( 'guides/yscart.md' ) . $t_read( 'src/Tools/YSCart/YSCartPack.php' ), '可以在後台還原）' ) ? true : '版本或文件沒寫';
	}
);
echo "\n{$t_pass} PASS，{$t_fail} FAIL，{$t_skip} SKIP\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
