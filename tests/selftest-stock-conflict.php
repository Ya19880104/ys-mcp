<?php
/**
 * 商品存檔時「庫存這次沒有套用」的自我測試（不載入 WordPress；用替身模擬 YS CART 後台）
 *
 * 用法：php tests/selftest-stock-conflict.php（PHP 8.1 以上，要有 dom、mbstring）
 *
 * YS CART 3.0.5 起，後台商品存檔改成條件式寫入庫存：開表單之後庫存被訂單或其他人改過，就不蓋掉、其他欄位照存，
 * 轉址帶 ys_ec_stock_conflict，編輯頁出帶 data-ys-ec-stock-conflict 的紅字。這裡用替身後台（tests/fixtures/stock-conflict-fakes.php）
 * 跑 yscart-product-update 的 manage_stock：
 * A. 有衝突：不算失敗、只送一次；回「庫存沒有套用、現在是多少、下一步怎麼做」，讀回不把庫存當成不一致；
 *    其他欄位照讀回的結果講（讀回一致才說已存、不一致列出沒存進去的欄位、只送庫存就不提）。
 * B. 沒有衝突：照常寫入，回傳跟以前一樣（沒有 stock）。
 * C. 舊版（3.0.5 以前，例如 3.0.2.1.x，沒有這個機制）：回傳跟以前一樣；庫存讀回不一致照舊回報。
 * D. 純函式：紅字段落解析（不算提示、不算失敗）、判斷條件、下一步的寫法（不超出工具參數的範圍）、說明的開頭。
 *    D15 另外掃整個 src 與 guides 的禁用詞（不確定、無法確認、未知、稍後再試、請聯絡），只放過例外清單上的那幾行。
 * E. 送出之後沒有拿到結果時的說明：照事實寫送出了什麼、讀回時看到什麼，再寫怎麼查；全站頁籤與商品頁籤先讀回再寫結果，
 *    認 YS CART 新舊兩版（3.0.5 起「資料庫沒有正常回覆」與紅字段落；以前的提示框）靠代碼、結構與讀回，不靠核心的中文字句。
 * 任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( defined( 'ABSPATH' ) ) {
	echo "這支測試不載入 WordPress，請直接用 php 執行：php tests/selftest-stock-conflict.php\n";
	return;
}
define( 'ABSPATH', __DIR__ . '/' );

require __DIR__ . '/fixtures/stock-conflict-fakes.php';

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'YangSheep\\MCP\\';
		if ( 0 !== strncmp( $prefix, $class, strlen( $prefix ) ) ) {
			return;
		}
		$file = dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

use YangSheep\Ecommerce\Models\YSProduct;
use YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\MCP\Tools\YSCart\YSCartAdmin;
use YangSheep\MCP\Tools\YSCart\YSCartAdminSession;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartFormOps;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;
use YangSheep\MCP\Tools\YSCart\YSCartRecordTools;
use YangSheep\MCP\Tools\YSCart\YSCartRest;
use YangSheep\MCP\Tools\YSCart\YSCartShippingTools;
use YangSheep\MCP\Tools\YSCart\YSCartTabTools;
use YangSheep\MCP\Tools\YSCart\YSCartWriteTools;

$sc_fail  = 0;
$sc_pass  = 0;
$sc_check = static function ( string $label, bool $ok ) use ( &$sc_fail, &$sc_pass ): void {
	if ( $ok ) {
		++$sc_pass;
		echo "PASS  {$label}\n";
	} else {
		++$sc_fail;
		echo "FAIL  {$label}\n";
	}
};
$sc_try = static function ( string $label, callable $fn ) use ( $sc_check ): void {
	try {
		$sc_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$sc_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 160 ) . '）', false );
	}
};
$sc_say = static function ( string $text ): void {
	echo '      ' . $text . "\n";
};

/**
 * 跑一次 yscart-product-update：重設替身後台，拿現在的 hash，送出。
 *
 * @param string        $mode    替身模式。
 * @param int           $stock   開始時的庫存。
 * @param array         $input   工具參數（product_id、expected_hash 自動補）。
 * @param callable|null $between 開表單之後、送出之前執行。
 * @return array<string, mixed>|\WP_Error
 */
$sc_run = static function ( string $mode, int $stock, array $input, ?callable $between = null ) {
	YSLogger::$lines = [];
	YSCartAdminSession::reset(
		[
			'id'                  => 12,
			'type'                => 'simple',
			'status'              => 'publish',
			'title'               => '測試商品',
			'slug'                => 'test-product',
			'sku'                 => 'T-12',
			'description'         => '',
			'short_description'   => '',
			'price'               => '100.00',
			'sale_price'          => null,
			'sale_price_from'     => null,
			'sale_price_to'       => null,
			'stock_qty'           => $stock,
			'stock_reserved'      => 0,
			'low_stock_threshold' => null,
			'image_url'           => '',
			'updated_at'          => '2026-12-11 10:00:00',
		],
		$mode,
		$between
	);
	$input += [
		'product_id'    => 12,
		'expected_hash' => YSCartEnv::product_hash( (object) YSCartAdminSession::$row ),
	];
	return YSCartProductTools::update( $input );
};
$sc_order = static function ( int $to ): callable {
	return static function () use ( $to ): void {
		YSCartAdminSession::$row['stock_qty'] = $to;
	};
};
$sc_dump = static fn( $r ): string => is_wp_error( $r ) ? 'WP_Error ' . $r->get_error_code() . '：' . $r->get_error_message() : (string) json_encode( $r, JSON_UNESCAPED_UNICODE );

/** 沒有衝突時的回傳鍵（跟以前一樣）。 */
$sc_keys = static function ( $r ): array {
	return is_array( $r ) ? array_keys( $r ) : [];
};
/** 最後一筆系統日誌的內容（拿掉代理身分）。 */
$sc_log = static function (): array {
	$last = end( YSLogger::$lines );
	return is_array( $last ) ? array_diff_key( $last['context'], [ 'agent_id' => true, 'agent' => true ] ) : [];
};

// ═══════════════ A. 有衝突（YS CART 3.0.5 起） ═══════════════

$sc_a1 = $sc_run( 'v305', 5, [ 'title' => '新名稱', 'manage_stock' => false ], $sc_order( 4 ) );
$sc_try( '[A1] 停止管理庫存、開表單後有人下單（5→4）：不算失敗，只送一次', static function () use ( $sc_a1, $sc_say, $sc_dump ): bool {
	$ok = is_array( $sc_a1 ) && 1 === YSCartAdminSession::$posts;
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_a1 ) . '；送出 ' . YSCartAdminSession::$posts . ' 次' );
	}
	return $ok;
} );
$sc_try( '[A1b] 其他欄位已存、庫存沒被蓋掉（替身後台的資料庫）', static function (): bool {
	return '新名稱' === YSCartAdminSession::$row['title'] && 4 === YSCartAdminSession::$row['stock_qty'];
} );
$sc_try( '[A1c] 回 stock：沒有套用、要設 -1、現在 4', static function () use ( $sc_a1, $sc_say ): bool {
	$s  = is_array( $sc_a1 ) ? ( $sc_a1['stock'] ?? null ) : null;
	$ok = is_array( $s ) && false === $s['applied'] && -1 === $s['requested'] && 4 === $s['current'];
	if ( ! $ok ) {
		$sc_say( (string) json_encode( $s, JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[A1d] message：送了名稱而且讀回一致，才以「其他欄位已存（讀回一致）」開頭，再講庫存與現在的值；next_step 是用最新的值重送停止管理庫存', static function () use ( $sc_a1 ): bool {
	$s = is_array( $sc_a1 ) ? ( $sc_a1['stock'] ?? [] ) : [];
	return 0 === strpos( (string) ( $s['message'] ?? '' ), '其他欄位已存（讀回一致）；庫存沒有套用。' )
		&& false !== strpos( (string) ( $s['message'] ?? '' ), '現在的庫存是 4' )
		&& false !== strpos( (string) ( $s['next_step'] ?? '' ), 'manage_stock=false' )
		&& false !== strpos( (string) ( $s['next_step'] ?? '' ), 'yscart-product-get' );
} );
$sc_try( '[A1e] 附上 YS CART 編輯頁的紅字原句', static function () use ( $sc_a1 ): bool {
	return is_array( $sc_a1 ) && [ '庫存在你編輯期間已變成 4，這次沒有套用你填的庫存，請確認後再存。' ] === ( $sc_a1['stock']['yscart_notes'] ?? null );
} );
$sc_try( '[A1f] 讀回不把庫存當成不一致：verified、differs 空、stored 是現在的庫存', static function () use ( $sc_a1, $sc_say ): bool {
	$rb = is_array( $sc_a1 ) ? ( $sc_a1['readback'] ?? null ) : null;
	$ok = is_array( $rb ) && true === $rb['verified'] && [] === $rb['differs'] && '新名稱' === ( $rb['stored']['title'] ?? null ) && '4' === ( $rb['stored']['stock_qty'] ?? null );
	if ( ! $ok ) {
		$sc_say( (string) json_encode( $rb, JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[A1g] changed 只列存進去的欄位（不含 stock_qty）；warnings 也寫一句', static function () use ( $sc_a1, $sc_say ): bool {
	$ok = is_array( $sc_a1 ) && [ 'title' ] === $sc_a1['changed'] && 1 === count( $sc_a1['warnings'] ) && $sc_a1['warnings'][0] === $sc_a1['stock']['message'];
	if ( ! $ok && is_array( $sc_a1 ) ) {
		$sc_say( (string) json_encode( [ $sc_a1['changed'] ?? null, $sc_a1['warnings'] ?? null ], JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[A1h] 回傳的商品資料是現在的庫存 4', static function () use ( $sc_a1 ): bool {
	return is_array( $sc_a1 ) && 4 === $sc_a1['stock_qty'];
} );
$sc_try( '[A1i] 系統日誌：fields 只有存進去的欄位，另記庫存沒套用（要設 -1、現在 4）', static function () use ( $sc_log, $sc_say ): bool {
	$got = $sc_log();
	$ok  = [
		'product_id'        => 12,
		'fields'            => [ 'title' ],
		'stock_not_applied' => [
			'requested' => -1,
			'current'   => 4,
		],
	] === $got;
	if ( ! $ok ) {
		$sc_say( (string) json_encode( $got, JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );

$sc_a2 = $sc_run( 'v305', -1, [ 'manage_stock' => true, 'initial_stock' => 10 ], $sc_order( 7 ) );
$sc_try( '[A2] 開始管理庫存、開表單後有人先設了 7：不算失敗、現在 7、next_step 用 product-stock-update 以 7 為準重送；只送庫存，message 不提其他欄位', static function () use ( $sc_a2, $sc_say, $sc_dump ): bool {
	$s  = is_array( $sc_a2 ) ? ( $sc_a2['stock'] ?? [] ) : [];
	$m  = (string) ( $s['message'] ?? '' );
	$ok = is_array( $sc_a2 ) && 1 === YSCartAdminSession::$posts && 7 === YSCartAdminSession::$row['stock_qty']
		&& 0 === strpos( $m, '庫存沒有套用。' ) && false === strpos( $m, '其他欄位' ) && [ $m ] === $sc_a2['warnings']
		&& false === ( $s['applied'] ?? null ) && 10 === ( $s['requested'] ?? null ) && 7 === ( $s['current'] ?? null )
		&& false !== strpos( (string) ( $s['next_step'] ?? '' ), 'yscart-product-stock-update' )
		&& false !== strpos( (string) ( $s['next_step'] ?? '' ), 'quantity=10' )
		&& false !== strpos( (string) ( $s['next_step'] ?? '' ), 'expected_stock=7' )
		&& [] === $sc_a2['changed'] && true === $sc_a2['readback']['verified'];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_a2 ) );
	}
	return $ok;
} );

$sc_a3 = $sc_run( 'v305_note', 5, [ 'title' => '新名稱', 'manage_stock' => false ], $sc_order( 4 ) );
$sc_try( '[A3] 轉址網址沒有代碼、只有編輯頁紅字：一樣認得出來', static function () use ( $sc_a3, $sc_say, $sc_dump ): bool {
	$s  = is_array( $sc_a3 ) ? ( $sc_a3['stock'] ?? [] ) : [];
	$ok = is_array( $sc_a3 ) && false === ( $s['applied'] ?? null ) && 4 === ( $s['current'] ?? null )
		&& [ '庫存在你編輯期間已變成 4，這次沒有套用你填的庫存，請確認後再存。' ] === ( $s['yscart_notes'] ?? null )
		&& true === $sc_a3['readback']['verified'];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_a3 ) );
	}
	return $ok;
} );

$sc_a4 = $sc_run( 'v305_code', 5, [ 'title' => '新名稱', 'manage_stock' => false ], $sc_order( 4 ) );
$sc_try( '[A4] 編輯頁沒有紅字、只有轉址代碼：一樣認得出來（yscart_notes 是空的）', static function () use ( $sc_a4, $sc_say, $sc_dump ): bool {
	$s  = is_array( $sc_a4 ) ? ( $sc_a4['stock'] ?? [] ) : [];
	$ok = is_array( $sc_a4 ) && false === ( $s['applied'] ?? null ) && 4 === ( $s['current'] ?? null ) && [] === ( $s['yscart_notes'] ?? null )
		&& true === $sc_a4['readback']['verified'] && [ 'title' ] === $sc_a4['changed'];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_a4 ) );
	}
	return $ok;
} );

$sc_a5 = $sc_run( 'v305_titledrop', 5, [ 'title' => '新名稱', 'manage_stock' => false ], $sc_order( 4 ) );
$sc_try( '[A5] 庫存沒套用、名稱也沒存進去：只送一次、讀回照實回不一致（verified=false、differs 只剩 title）', static function () use ( $sc_a5, $sc_say, $sc_dump ): bool {
	$rb = is_array( $sc_a5 ) ? ( $sc_a5['readback'] ?? null ) : null;
	$ok = is_array( $sc_a5 ) && 1 === YSCartAdminSession::$posts && '測試商品' === YSCartAdminSession::$row['title'] && 4 === YSCartAdminSession::$row['stock_qty']
		&& is_array( $rb ) && false === $rb['verified'] && [ 'title' ] === $rb['differs'] && '測試商品' === ( $rb['stored']['title'] ?? null ) && '4' === ( $rb['stored']['stock_qty'] ?? null )
		&& false === ( $sc_a5['stock']['applied'] ?? null ) && 4 === ( $sc_a5['stock']['current'] ?? null ) && [ 'title' ] === $sc_a5['changed'];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_a5 ) );
	}
	return $ok;
} );
$sc_try( '[A5b] 名稱沒存進去時，message 寫出 title 沒存進去、不說已存；warnings 同一句', static function () use ( $sc_a5, $sc_say ): bool {
	$m  = is_array( $sc_a5 ) ? (string) ( $sc_a5['stock']['message'] ?? '' ) : '';
	$ok = 0 === strpos( $m, '其他欄位有沒存進去的：title（讀回跟送出的不一樣）；庫存沒有套用。' ) && false === strpos( $m, '已存' ) && [ $m ] === $sc_a5['warnings'];
	if ( ! $ok ) {
		$sc_say( $m );
	}
	return $ok;
} );

$sc_a6 = $sc_run( 'v305', 5, [ 'image' => null, 'manage_stock' => false ], $sc_order( 4 ) );
$sc_try( '[A6] 只送圖片（拿掉主圖）加停止管理庫存：changed 是空的，message 說圖片已送出、不說其他欄位已存', static function () use ( $sc_a6, $sc_say, $sc_dump ): bool {
	$m  = is_array( $sc_a6 ) ? (string) ( $sc_a6['stock']['message'] ?? '' ) : '';
	$ok = is_array( $sc_a6 ) && 1 === YSCartAdminSession::$posts && 4 === YSCartAdminSession::$row['stock_qty'] && [] === $sc_a6['changed']
		&& [ 'image' => null ] === $sc_a6['media'] && true === $sc_a6['readback']['verified']
		&& 0 === strpos( $m, '圖片已送出（讀回不比對圖片）；庫存沒有套用。' ) && [ $m ] === $sc_a6['warnings'];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_a6 ) );
	}
	return $ok;
} );

// ═══════════════ B. 沒有衝突 ═══════════════

$sc_b1 = $sc_run( 'v305', 5, [ 'title' => '新名稱', 'manage_stock' => false ] );
$sc_try( '[B1] 停止管理庫存、沒人動：照常寫入 -1，沒有 stock，回傳鍵跟以前一樣', static function () use ( $sc_b1, $sc_say, $sc_dump, $sc_keys ): bool {
	$ok = is_array( $sc_b1 ) && -1 === YSCartAdminSession::$row['stock_qty'] && ! array_key_exists( 'stock', $sc_b1 )
		&& [ 'title', 'stock_qty' ] === $sc_b1['changed'] && true === $sc_b1['readback']['verified'] && [] === $sc_b1['warnings']
		&& array_slice( $sc_keys( $sc_b1 ), -4 ) === [ 'changed', 'readback', 'warnings', 'media' ];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_b1 ) );
	}
	return $ok;
} );
$sc_try( '[B1b] 系統日誌跟以前一樣：fields 是送出的欄位，沒有其他鍵', static function () use ( $sc_log, $sc_say ): bool {
	$got = $sc_log();
	$ok  = [
		'product_id' => 12,
		'fields'     => [ 'title', 'stock_qty' ],
	] === $got;
	if ( ! $ok ) {
		$sc_say( (string) json_encode( $got, JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );

$sc_b2 = $sc_run( 'v305', 5, [ 'title' => '新名稱' ], $sc_order( 4 ) );
$sc_try( '[B2] 只改名稱、存檔期間有人下單：庫存不動（4）、沒有 stock', static function () use ( $sc_b2, $sc_say, $sc_dump ): bool {
	$ok = is_array( $sc_b2 ) && 4 === YSCartAdminSession::$row['stock_qty'] && ! array_key_exists( 'stock', $sc_b2 )
		&& [ 'title' ] === $sc_b2['changed'] && true === $sc_b2['readback']['verified'];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_b2 ) );
	}
	return $ok;
} );

$sc_b3 = $sc_run( 'v305', -1, [ 'manage_stock' => true, 'initial_stock' => 10 ] );
$sc_try( '[B3] 開始管理庫存、沒人動：寫入 10、沒有 stock', static function () use ( $sc_b3, $sc_say, $sc_dump ): bool {
	$ok = is_array( $sc_b3 ) && 10 === YSCartAdminSession::$row['stock_qty'] && ! array_key_exists( 'stock', $sc_b3 )
		&& [ 'stock_qty' ] === $sc_b3['changed'] && true === $sc_b3['readback']['verified'];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_b3 ) );
	}
	return $ok;
} );

// ═══════════════ C. 舊版（沒有條件式寫入） ═══════════════

$sc_c1 = $sc_run( 'legacy', 5, [ 'title' => '新名稱', 'manage_stock' => false ], $sc_order( 4 ) );
$sc_try( '[C1] 舊版、存檔期間有人下單：照舊直接寫 -1，沒有 stock，回傳鍵跟以前一樣', static function () use ( $sc_c1, $sc_say, $sc_dump, $sc_keys ): bool {
	$ok = is_array( $sc_c1 ) && -1 === YSCartAdminSession::$row['stock_qty'] && ! array_key_exists( 'stock', $sc_c1 )
		&& [ 'title', 'stock_qty' ] === $sc_c1['changed'] && true === $sc_c1['readback']['verified'] && [] === $sc_c1['warnings']
		&& array_slice( $sc_keys( $sc_c1 ), -4 ) === [ 'changed', 'readback', 'warnings', 'media' ];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_c1 ) );
	}
	return $ok;
} );
$sc_try( '[C1b] 舊版的系統日誌跟以前一樣', static function () use ( $sc_log ): bool {
	return [
		'product_id' => 12,
		'fields'     => [ 'title', 'stock_qty' ],
	] === $sc_log();
} );

$sc_c2 = $sc_run( 'legacy_keep', 5, [ 'title' => '新名稱', 'manage_stock' => false ] );
$sc_try( '[C2] 舊版、庫存沒套用（沒有代碼也沒有紅字）：讀回不一致照舊回報 stock_qty，沒有 stock', static function () use ( $sc_c2, $sc_say, $sc_dump ): bool {
	$ok = is_array( $sc_c2 ) && ! array_key_exists( 'stock', $sc_c2 )
		&& false === $sc_c2['readback']['verified'] && [ 'stock_qty' ] === $sc_c2['readback']['differs']
		&& [ 'title', 'stock_qty' ] === $sc_c2['changed'] && [] === $sc_c2['warnings'];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_c2 ) );
	}
	return $ok;
} );

// ═══════════════ D. 純函式 ═══════════════

$sc_red = '<div class="wrap"><div class="ysca-notice ysca-notice--success"><p>商品已更新成功。</p></div>'
	. '<p class="text-danger mb-0" data-ys-ec-stock-conflict="">庫存在你編輯期間已變成 4，這次沒有套用你填的庫存，請確認後再存。</p>'
	. '<p class="text-danger-emphasis mb-0" data-ys-ec-stock-conflict="">規格「XL」目前庫存是 6，  這次沒有套用你填的 7。請確認庫存後再存一次。</p>'
	. '<p class="text-danger mb-0" data-ys-ec-stock-conflict="">  </p>'
	. '<div class="ysca-notice ysca-notice--danger"><p>別的錯誤</p></div></div>';

$sc_try( '[D1] 紅字段落：收 data-ys-ec-stock-conflict 的文字（兩種版面、空白收成一格、空的不收），不收提示框', static function () use ( $sc_red, $sc_say ): bool {
	$got = YSCartAdmin::stock_notes( $sc_red );
	$ok  = [ '庫存在你編輯期間已變成 4，這次沒有套用你填的庫存，請確認後再存。', '規格「XL」目前庫存是 6， 這次沒有套用你填的 7。請確認庫存後再存一次。' ] === $got
		&& [] === YSCartAdmin::stock_notes( '<div class="ysca-notice ysca-notice--danger"><p>庫存</p></div>' )
		&& [] === YSCartAdmin::stock_notes( '' );
	if ( ! $ok ) {
		$sc_say( (string) json_encode( $got, JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[D1b] 紅字段落最多收 12 段、每段最多 400 字', static function (): bool {
	$html = '<div>' . str_repeat( '<p data-ys-ec-stock-conflict="">' . str_repeat( '庫', 450 ) . '</p>', 15 ) . '</div>';
	$got  = YSCartAdmin::stock_notes( $html );
	return 12 === count( $got ) && 400 === mb_strlen( $got[0] );
} );
$sc_try( '[D2] 紅字段落不是提示：notices() 不收、failure() 不算失敗', static function (): bool {
	$html = '<div class="wrap"><div class="ysca-notice ysca-notice--success"><p>商品已更新成功。</p></div><p class="text-danger mb-0" data-ys-ec-stock-conflict="">庫存在你編輯期間已變成 4，這次沒有套用你填的庫存，請確認後再存。</p></div>';
	$n    = YSCartAdmin::notices( $html );
	return 1 === count( $n ) && 'success' === $n[0]['tone'] && null === YSCartFormOps::failure( $n, '修改商品' );
} );

$sc_want = [ 'stock_qty' => -1 ];
$sc_try( '[D3] 沒有要設庫存：就算有代碼也不回', static function (): bool {
	return null === YSCartProductTools::stock_unapplied( [ 'title' => 'x' ], [ 'ys_ec_stock_conflict' => 'changed' ], '', 4 );
} );
$sc_try( '[D4] 沒有任何訊號（舊版）：就算現在的庫存不是要設的值也不回', static function () use ( $sc_want ): bool {
	return null === YSCartProductTools::stock_unapplied( $sc_want, [ 'updated' => '1' ], '<p class="text-danger">別的紅字</p>', 4 );
} );
$sc_try( '[D5] ys_ec_stock_conflict：現在 4 不是 -1 → 回結果', static function () use ( $sc_want ): bool {
	$s = YSCartProductTools::stock_unapplied( $sc_want, [ 'ys_ec_stock_conflict' => 'changed' ], '', 4 );
	return is_array( $s ) && false === $s['applied'] && -1 === $s['requested'] && 4 === $s['current'] && [] === $s['yscart_notes'];
} );
$sc_try( '[D6] ys_ec_stock_unapplied（表單沒有載入值）：現在不是要設的值才回，相等不回', static function () use ( $sc_want ): bool {
	return is_array( YSCartProductTools::stock_unapplied( $sc_want, [ 'ys_ec_stock_unapplied' => '-1' ], '', 4 ) )
		&& null === YSCartProductTools::stock_unapplied( $sc_want, [ 'ys_ec_stock_unapplied' => '-1' ], '', -1 );
} );
$sc_try( '[D6b] ys_ec_stock_unapplied=0（開始管理庫存、初始 0、表單沒有載入值）：0 也算訊號', static function (): bool {
	$s = YSCartProductTools::stock_unapplied( [ 'stock_qty' => 0 ], [ 'ys_ec_stock_unapplied' => '0' ], '', -1 );
	return is_array( $s ) && 0 === $s['requested'] && -1 === $s['current'] && false !== strpos( $s['next_step'], 'initial_stock=0' );
} );
$sc_try( '[D7] 只有紅字段落也算訊號', static function () use ( $sc_want, $sc_red ): bool {
	$s = YSCartProductTools::stock_unapplied( $sc_want, [], $sc_red, 4 );
	return is_array( $s ) && 2 === count( $s['yscart_notes'] );
} );
$sc_try( '[D8] 有訊號但現在剛好就是要設的值：不回', static function () use ( $sc_want ): bool {
	return null === YSCartProductTools::stock_unapplied( $sc_want, [ 'ys_ec_stock_conflict' => 'changed' ], '', -1 );
} );
// YS CART 規格衝突時，轉址帶規格代碼、編輯頁同時出規格紅字；規格紅字跟商品紅字用同一個 data-ys-ec-stock-conflict。
$sc_variant_q   = [ 'ys_ec_variant_stock_conflict' => '31', 'ys_ec_variant_stock_unapplied' => '32:9' ];
$sc_variant_red = '<div class="wrap"><div class="ysca-notice ysca-notice--success"><p>商品已更新成功。</p></div>'
	. '<p class="text-danger mb-0" data-ys-ec-stock-conflict="">規格「XL」的庫存在你編輯期間已變成 6，這次沒有套用你填的庫存，請確認後再存。</p>'
	. '<p class="text-danger mb-0" data-ys-ec-stock-conflict="">規格「L」目前庫存是 3，這次沒有套用你填的 9。請確認庫存後再存一次。</p></div>';
$sc_try( '[D9] 規格：轉址的規格代碼本身不算訊號；規格紅字跟商品紅字同一個屬性，會收進來也算訊號（現在的商品庫存剛好是要設的值就不回）', static function () use ( $sc_want, $sc_variant_q, $sc_variant_red, $sc_say ): bool {
	$s  = YSCartProductTools::stock_unapplied( $sc_want, $sc_variant_q, $sc_variant_red, 4 );
	$ok = null === YSCartProductTools::stock_unapplied( $sc_want, $sc_variant_q, '', 4 )
		&& is_array( $s ) && [ '規格「XL」的庫存在你編輯期間已變成 6，這次沒有套用你填的庫存，請確認後再存。', '規格「L」目前庫存是 3，這次沒有套用你填的 9。請確認庫存後再存一次。' ] === $s['yscart_notes']
		&& null === YSCartProductTools::stock_unapplied( $sc_want, $sc_variant_q, $sc_variant_red, -1 );
	if ( ! $ok ) {
		$sc_say( (string) json_encode( $s, JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[D10] 下一步：開始管理庫存但現在沒在管理 → product-update（manage_stock=true、initial_stock）', static function (): bool {
	$s = YSCartProductTools::stock_unapplied( [ 'stock_qty' => 10 ], [ 'ys_ec_stock_conflict' => 'changed' ], '', -1 );
	return is_array( $s ) && false !== strpos( $s['next_step'], 'manage_stock=true' ) && false !== strpos( $s['next_step'], 'initial_stock=10' ) && false === strpos( $s['next_step'], 'yscart-product-stock-update' );
} );
$sc_try( '[D11] 下一步：設數量而且現在在管理 → product-stock-update，expected_stock 用現在的值', static function (): bool {
	$s = YSCartProductTools::stock_unapplied( [ 'stock_qty' => 10 ], [ 'ys_ec_stock_conflict' => 'changed' ], '', 3 );
	return is_array( $s ) && false !== strpos( $s['next_step'], 'mode=set' ) && false !== strpos( $s['next_step'], 'quantity=10' ) && false !== strpos( $s['next_step'], 'expected_stock=3' );
} );
$sc_try( '[D11b] 下一步：設數量但現在是負數（-3）→ product-stock-update 用 mode=adjust、delta＝要設的值減現在的值', static function (): bool {
	$s = YSCartProductTools::stock_unapplied( [ 'stock_qty' => 10 ], [ 'ys_ec_stock_conflict' => 'changed' ], '', -3 );
	return is_array( $s ) && false !== strpos( $s['next_step'], 'mode=adjust' ) && false !== strpos( $s['next_step'], 'delta=13' ) && false === strpos( $s['next_step'], 'expected_stock=-3' );
} );
$sc_try( '[D11c] 負數的邊界：現在 -2 也走 mode=adjust（delta=12），不建議 quantity／expected_stock', static function (): bool {
	$s = YSCartProductTools::stock_unapplied( [ 'stock_qty' => 10 ], [ 'ys_ec_stock_conflict' => 'changed' ], '', -2 );
	return is_array( $s ) && false !== strpos( $s['next_step'], 'mode=adjust、delta=12）' ) && false === strpos( $s['next_step'], 'quantity=' ) && false === strpos( $s['next_step'], 'expected_stock=' );
} );
$sc_try( '[D11d] 下一步不超出工具範圍：quantity 剛好 10000000 照常建議 mode=set；10000001 不建議任何 mode，請到 YS CART 後台改', static function () use ( $sc_say ): bool {
	$at  = YSCartProductTools::stock_unapplied( [ 'stock_qty' => 10000000 ], [ 'ys_ec_stock_conflict' => 'changed' ], '', 3 );
	$big = YSCartProductTools::stock_unapplied( [ 'stock_qty' => 10000001 ], [ 'ys_ec_stock_conflict' => 'changed' ], '', 3 );
	$ok  = is_array( $at ) && false !== strpos( $at['next_step'], 'mode=set、quantity=10000000、expected_stock=3' )
		&& is_array( $big ) && false === strpos( $big['next_step'], 'mode=' ) && false === strpos( $big['next_step'], 'quantity=' )
		&& false !== strpos( $big['next_step'], '10000000' ) && false !== strpos( $big['next_step'], 'YS CART 後台' );
	if ( ! $ok ) {
		$sc_say( (string) json_encode( [ $at['next_step'] ?? null, $big['next_step'] ?? null ], JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[D11e] 下一步不超出工具範圍：現在負數、delta 剛好 100000 照常建議 mode=adjust；100001 不建議任何 mode，請到 YS CART 後台改', static function () use ( $sc_say ): bool {
	$at  = YSCartProductTools::stock_unapplied( [ 'stock_qty' => 99997 ], [ 'ys_ec_stock_conflict' => 'changed' ], '', -3 );
	$big = YSCartProductTools::stock_unapplied( [ 'stock_qty' => 99998 ], [ 'ys_ec_stock_conflict' => 'changed' ], '', -3 );
	$ok  = is_array( $at ) && false !== strpos( $at['next_step'], 'mode=adjust、delta=100000）' )
		&& is_array( $big ) && false === strpos( $big['next_step'], 'mode=' ) && false === strpos( $big['next_step'], 'delta=' )
		&& false !== strpos( $big['next_step'], '100001' ) && false !== strpos( $big['next_step'], '100000' ) && false !== strpos( $big['next_step'], 'YS CART 後台' );
	if ( ! $ok ) {
		$sc_say( (string) json_encode( [ $at['next_step'] ?? null, $big['next_step'] ?? null ], JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[D12] 讀不到現在的庫存：仍回沒有套用，下一步先重讀', static function () use ( $sc_want ): bool {
	$s = YSCartProductTools::stock_unapplied( $sc_want, [ 'ys_ec_stock_conflict' => 'changed' ], '', null );
	return is_array( $s ) && null === $s['current'] && false !== strpos( $s['message'], '讀不到現在的庫存' )
		&& false !== strpos( $s['next_step'], 'yscart-product-get' ) && false === strpos( $s['next_step'], 'manage_stock' );
} );
$sc_try( '[D12b] stock_unapplied 的 message 只講庫存：以「庫存沒有套用。」開頭，不提其他欄位', static function () use ( $sc_want ): bool {
	$s = YSCartProductTools::stock_unapplied( $sc_want, [ 'ys_ec_stock_conflict' => 'changed' ], '', 4 );
	return is_array( $s ) && '庫存沒有套用。YS CART 為了不蓋掉存檔期間被訂單或其他人改過的庫存，保留了現在的值：現在的庫存是 4（這次要設的是 -1）。' === $s['message'];
} );

// 說明的開頭：照「扣掉庫存之後還送了什麼」與讀回結果組句。
$sc_text = '庫存沒有套用。（庫存那一句）';
$sc_rb   = static fn( array $differs, bool $verified ): array => [
	'verified' => $verified,
	'stored'   => [],
	'differs'  => $differs,
];
$sc_try( '[D13] 只送庫存（沒有其他欄位、沒有圖片）：不提其他欄位；讀回失敗也一樣', static function () use ( $sc_text, $sc_rb ): bool {
	return $sc_text === YSCartProductTools::stock_message( $sc_text, [], [], $sc_rb( [], true ) )
		&& $sc_text === YSCartProductTools::stock_message( $sc_text, [], [], $sc_rb( [ '讀回失敗：逾時' ], false ) );
} );
$sc_try( '[D13b] 送了其他欄位、讀回一致：「其他欄位已存（讀回一致）；」', static function () use ( $sc_text, $sc_rb ): bool {
	return '其他欄位已存（讀回一致）；' . $sc_text === YSCartProductTools::stock_message( $sc_text, [ 'title' ], [], $sc_rb( [], true ) );
} );
$sc_try( '[D13c] 只送圖片：讀回不比對圖片，只說已送出、不說已存', static function () use ( $sc_text, $sc_rb ): bool {
	return '圖片已送出（讀回不比對圖片）；' . $sc_text === YSCartProductTools::stock_message( $sc_text, [], [ 'image' ], $sc_rb( [], true ) );
} );
$sc_try( '[D13d] 其他欄位加圖片、讀回一致：兩件事都寫', static function () use ( $sc_text, $sc_rb ): bool {
	return '其他欄位已存（讀回一致），圖片已送出（讀回不比對圖片）；' . $sc_text === YSCartProductTools::stock_message( $sc_text, [ 'title' ], [ 'gallery' ], $sc_rb( [], true ) );
} );
$sc_try( '[D13e] 其他欄位讀回不一致：照順序列出沒存進去的欄位，不說已存', static function () use ( $sc_text, $sc_rb ): bool {
	return '其他欄位有沒存進去的：seo_title、category_ids[]（讀回跟送出的不一樣）；' . $sc_text === YSCartProductTools::stock_message( $sc_text, [ 'seo_title', 'title', 'category_ids[]' ], [ 'image' ], $sc_rb( [ 'seo_title', 'category_ids[]' ], false ) );
} );
$sc_next = '請用 yscart-admin-form-get（kind=product、id＝這次的 product_id）讀一次這個商品的後台表單，比對要改的欄位。';
$sc_try( '[D13f] 讀回失敗：照事實說讀不到、其他欄位還沒讀回，接下一步；不把讀回失敗的原文放進說明（原因留在 readback.differs）', static function () use ( $sc_text, $sc_rb, $sc_next, $sc_say ): bool {
	$got = YSCartProductTools::stock_message( $sc_text, [ 'title' ], [], $sc_rb( [ '讀回失敗：結果不確定' ], false ) );
	$ok  = '這次存檔後讀不到商品編輯頁，其他欄位的結果還沒讀回（原因在 readback.differs）。' . $sc_next . $sc_text === $got;
	if ( ! $ok ) {
		$sc_say( $got );
	}
	return $ok;
} );
$sc_try( '[D13g] 沒有不一致、但讀回沒有確認（verified 不是 true）：照事實說沒有讀回結果、接下一步，不說已存', static function () use ( $sc_text, $sc_rb, $sc_next ): bool {
	return '其他欄位已送出，這次沒有讀回結果。' . $sc_next . $sc_text === YSCartProductTools::stock_message( $sc_text, [ 'title' ], [], $sc_rb( [], false ) )
		&& '其他欄位已送出，這次沒有讀回結果。' . $sc_next . $sc_text === YSCartProductTools::stock_message( $sc_text, [ 'title' ], [], [] );
} );

/**
 * 這次新增的對外文字：各種情況的說明與下一步、整合格的回傳、相關函式的原始碼（含註解）、指引段落與 manage_stock 欄位說明。
 *
 * @return array{outputs:string[], sources:string[]}
 */
$sc_texts = static function () use ( $sc_text, $sc_rb, $sc_a1, $sc_a2, $sc_a3, $sc_a4, $sc_a5, $sc_a6 ): array {
	$outputs = [];
	foreach ( [ -1, 0, 10, 99997, 99998, 10000000, 10000001 ] as $req ) {
		foreach ( [ null, -3, -2, -1, 0, 4, 7 ] as $cur ) {
			foreach ( [ [ 'ys_ec_stock_conflict' => 'changed' ], [ 'ys_ec_stock_unapplied' => (string) $req ] ] as $q ) {
				$s = YSCartProductTools::stock_unapplied( [ 'stock_qty' => $req ], $q, '', $cur );
				if ( is_array( $s ) ) {
					$outputs[] = $s['message'];
					$outputs[] = $s['next_step'];
				}
			}
		}
	}
	foreach ( [ [ [], [] ], [ [ 'title' ], [] ], [ [], [ 'image' ] ], [ [ 'title' ], [ 'gallery' ] ] ] as $pair ) {
		foreach ( [ $sc_rb( [], true ), $sc_rb( [], false ), $sc_rb( [ 'title' ], false ), $sc_rb( [ '讀回失敗：結果不確定' ], false ) ] as $rb ) {
			$outputs[] = YSCartProductTools::stock_message( $sc_text, $pair[0], $pair[1], $rb );
		}
	}
	foreach ( [ $sc_a1, $sc_a2, $sc_a3, $sc_a4, $sc_a5, $sc_a6 ] as $r ) {
		$outputs[] = is_array( $r ) ? (string) json_encode( [ $r['warnings'] ?? null, $r['stock'] ?? null ], JSON_UNESCAPED_UNICODE ) : '';
	}
	$sources = [];
	foreach ( [ [ YSCartProductTools::class, 'update' ], [ YSCartProductTools::class, 'stock_unapplied' ], [ YSCartProductTools::class, 'stock_message' ], [ YSCartProductTools::class, 'stock_next_step' ], [ YSCartProductTools::class, 'readback_without_stock' ], [ YSCartAdmin::class, 'stock_notes' ] ] as $pair ) {
		$m         = new \ReflectionMethod( $pair[0], $pair[1] );
		$lines     = (array) file( (string) $m->getFileName() );
		$sources[] = (string) $m->getDocComment() . implode( '', array_slice( $lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1 ) );
	}
	$root = dirname( __DIR__ );
	foreach ( [ [ 'guides/yscart.md', '用 `manage_stock` 開始或停止管理庫存時' ], [ 'src/Tools/YSCart/YSCartPack.php', "'manage_stock'  => [" ] ] as $pair ) {
		$hit = '';
		foreach ( (array) file( $root . '/' . $pair[0] ) as $line ) {
			if ( false !== strpos( (string) $line, $pair[1] ) ) {
				$hit = (string) $line;
			}
		}
		$sources[] = $hit;
	}
	return [
		'outputs' => $outputs,
		'sources' => $sources,
	];
};
// ═══════════════ E. 送出之後沒有拿到結果時的說明（先算好，D15 也要掃） ═══════════════

// 例外只寫進伺服器的錯誤紀錄：測試時導到暫存檔，最後核對、刪掉。
$sc_errlog = sys_get_temp_dir() . '/ysmcp-selftest-errlog-' . getmypid() . '.log';
ini_set( 'error_log', $sc_errlog );

/** 叫一支（可能是私有、可能還不存在的）靜態函式；丟出來的例外原樣回傳，紅燈時才不會整支測試停掉。 */
$sc_call = static function ( string $class, string $method, ...$args ) {
	try {
		return ( new \ReflectionMethod( $class, $method ) )->invoke( null, ...$args );
	} catch ( \Throwable $e ) {
		return $e;
	}
};
/** WP_Error → 代碼｜訊息；字串 → 原樣；其他 → 空字串。 */
$sc_text_of = static fn( $r ): string => $r instanceof \WP_Error ? $r->get_error_message() : ( is_string( $r ) ? $r : '' );
$sc_is_err  = static fn( $r, string $code ): bool => $r instanceof \WP_Error && $code === $r->get_error_code();
$sc_has     = static function ( $r, array $parts ) use ( $sc_text_of ): bool {
	$text = $sc_text_of( $r );
	foreach ( $parts as $part ) {
		if ( false === strpos( $text, $part ) ) {
			return false;
		}
	}
	return '' !== $text;
};

$sc_e = [];
// E1：後台頁回 5xx。沒送出（開頁）與送出之後分開寫。
$sc_e['admin_get']      = $sc_call( YSCartAdmin::class, 'access_problem', [ 'code' => 500, 'body' => '', 'location' => '' ] );
$sc_e['admin_sent']     = $sc_call( YSCartAdmin::class, 'access_problem', [ 'code' => 502, 'body' => '', 'location' => '' ], true );
$sc_e['admin_die']      = $sc_call( YSCartAdmin::class, 'access_problem', [ 'code' => 500, 'body' => '<html><body id="error-page"><div class="wp-die-message">資料庫錯誤</div></body></html>', 'location' => '' ], true );
$sc_e['update_get500']  = $sc_run( 'get500', 5, [ 'title' => '新名稱' ] );
$sc_e['posts_get500']   = YSCartAdminSession::$posts;
$sc_e['update_post500'] = $sc_run( 'post500', 5, [ 'title' => '新名稱' ] );
$sc_e['posts_post500']  = YSCartAdminSession::$posts;
// E2：YS CART 後台 REST（rest_do_request 替身一律丟例外）。
$sc_e['rest_call']  = YSCartRest::call( 'POST', '/admin/orders/7/cancel', [ 'reason' => 'x' ] );
$sc_e['rest_error'] = YSCartRest::error( $sc_e['rest_call'], '取消訂單' );
$sc_e['rest_502']   = YSCartRest::error( [ 'status' => 502, 'ok' => false, 'data' => null, 'message' => 'Bad Gateway', 'code' => 'http_502' ], '讀取會員列表' );
// E3：商品描述、價格：寫完讀不回；寫入時資料庫沒有正常回覆。
$sc_e['reread_content'] = $sc_call( YSCartWriteTools::class, 'reread_failed', [ 'description', 'short_description' ], 'yscart-product-content-update' );
$sc_e['reread_price']   = $sc_call( YSCartWriteTools::class, 'reread_failed', [ 'price', 'sale_price' ], 'yscart-product-price-update' );
YSProduct::$update_throws = new YSCatalogMutationUncertain( 'Catalog commit could not be proved; stop this request.' );
$sc_e['save_uncertain']   = $sc_call( YSCartWriteTools::class, 'save', 12, [ 'description' => '<p>新</p>', 'short_description' => '新' ] );
YSProduct::$update_throws = null;
// E4：自訂物流。
$sc_e['ship_exception'] = $sc_call( YSCartShippingTools::class, 'read_exception', new \RuntimeException( 'SELECT setting_value FROM wp_ys_ec_settings' ) );
$sc_e['ship_raw']       = $sc_call( YSCartShippingTools::class, 'raw_read_failed' );
// E5：全站頁籤：「資料庫沒有正常回覆」（store_unknown）認代碼；以前的句子與 3.0.5 的句子也都認。
$sc_unknown_html = "<div class=\"wrap\"><div id='setting-error-ys_ec_global_tabs_store_unknown' class='notice notice-warning settings-error is-dismissible'> \n<p><strong>（任何字句）</strong></p></div></div>";
$sc_e['tabs_has']    = [
	'id'    => $sc_call( YSCartTabTools::class, 'has_unconfirmed', $sc_unknown_html, [] ),
	'old'   => $sc_call( YSCartTabTools::class, 'has_unconfirmed', '', [ [ 'tone' => 'warning', 'text' => '無法確認頁籤設定有沒有存好，可能已經寫入。這一頁顯示的是目前存著的設定，請先核對，不要直接再送一次。' ] ] ),
	'new'   => $sc_call( YSCartTabTools::class, 'has_unconfirmed', '', [ [ 'tone' => 'warning', 'text' => '儲存頁籤設定時資料庫沒有正常回覆。這一頁顯示的是剛重新讀到、目前存著的設定，請核對；跟你要的不一樣，在這一頁改好再儲存一次。' ] ] ),
	'other' => $sc_call( YSCartTabTools::class, 'has_unconfirmed', "<div id='setting-error-ys_ec_global_tabs_store_failed' class='notice notice-error settings-error'><p>這次沒有儲存：存取資料庫時發生錯誤</p></div>", [ [ 'tone' => 'danger', 'text' => '這次沒有儲存：存取資料庫時發生錯誤，頁籤設定都維持原樣。' ] ] ),
	'none'  => $sc_call( YSCartTabTools::class, 'has_unconfirmed', '', [] ),
];
$sc_rows             = [ [ 'type' => 'description', 'id' => 0, 'active' => 1 ] ];
$sc_e['global_fail'] = $sc_call( YSCartTabTools::class, 'global_unconfirmed', new \WP_Error( 'ys_mcp_yscart_form_missing', '後台頁面上找不到要送出的表單。' ), null );
$sc_e['global_same'] = $sc_call( YSCartTabTools::class, 'global_unconfirmed', $sc_rows, [ 'verified' => true, 'structural' => false, 'differs' => [], 'new_ids' => [] ] );
$sc_e['global_diff'] = $sc_call( YSCartTabTools::class, 'global_unconfirmed', $sc_rows, [ 'verified' => false, 'structural' => true, 'differs' => [ '讀回 3 列、送出 4 列' ], 'new_ids' => [] ] );
// E6：商品頁籤沒有回到存檔成功頁：先讀回再寫結果。3.0.5 起中止處理的說明是紅字段落（不在提示框裡）。
$sc_lines_html = '<div class="wrap"><p class="text-danger mb-0">商品已儲存，但寫入頁籤時資料庫沒有正常回覆，已停止後面的處理。</p>'
	. '<p class="text-danger-emphasis mb-0">第二句。</p>'
	. '<p class="text-danger mb-0" data-ys-ec-stock-conflict="">庫存在你編輯期間已變成 4。</p>'
	. '<p class="text-danger-emphasis" role="alert" data-ys-notice-error hidden>通知狀態未儲存。</p>'
	. '<p class="text-danger d-none mb-0">藏起來的。</p>'
	. '<span class="text-danger">*</span><p class="text-muted mb-0">說明</p><p class="text-dangerous">不是紅字類別</p></div>';
$sc_halt             = [ '商品已儲存，但寫入頁籤時資料庫沒有正常回覆，已停止後面的處理。' ];
$sc_e['lines']       = $sc_call( YSCartAdmin::class, 'danger_lines', $sc_lines_html );
$sc_e['ptab_fail']   = $sc_call( YSCartTabTools::class, 'product_unsaved', [], $sc_halt, 'B0', 'B1', new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個商品。' ) );
$sc_e['ptab_same']   = $sc_call( YSCartTabTools::class, 'product_unsaved', [], $sc_halt, 'B0', 'B1', [ 'state' => [ 'baseline' => 'B1' ] ] );
$sc_e['ptab_before'] = $sc_call( YSCartTabTools::class, 'product_unsaved', [], $sc_halt, 'B0', 'B1', [ 'state' => [ 'baseline' => 'B0' ] ] );
$sc_e['ptab_other']  = $sc_call( YSCartTabTools::class, 'product_unsaved', [], $sc_halt, 'B0', 'B1', [ 'state' => [ 'baseline' => 'B9' ] ] );
$sc_e['ptab_refuse'] = $sc_call( YSCartTabTools::class, 'product_unsaved', [ [ 'tone' => 'danger', 'text' => '頁籤名稱不能空白。' ] ], [ '另一句紅字。' ], 'B0', 'B1', [ 'state' => [ 'baseline' => 'B0' ] ] );
$sc_e['ptab_noop']   = $sc_call( YSCartTabTools::class, 'product_unsaved', [], $sc_halt, 'B0', 'B0', [ 'state' => [ 'baseline' => 'B0' ] ] );
$sc_e['ptab_quiet']  = $sc_call( YSCartTabTools::class, 'product_unsaved', [], [], 'B0', 'B1', [ 'state' => [ 'baseline' => 'B0' ] ] );
// 3.0.5 以前的中止提示在提示框裡（原句照 YS CART 轉述；不放進 D15 的輸出，因為那是 YS CART 自己的字）。
$sc_e['ptab_old']    = $sc_call( YSCartTabTools::class, 'product_unsaved', [ [ 'tone' => 'danger', 'text' => '商品已儲存，但頁籤的寫入結果還不確定，已停止後面的處理。' ] ], [], 'B0', 'B1', [ 'state' => [ 'baseline' => 'B1' ] ] );

/** E 的對外文字（D15 掃禁用詞、E9 核對工具名稱）。 */
$sc_e_outputs = static function () use ( $sc_e, $sc_text_of ): array {
	$out = [];
	foreach ( [ 'admin_get', 'admin_sent', 'admin_die', 'update_get500', 'update_post500', 'rest_error', 'rest_502', 'reread_content', 'reread_price', 'save_uncertain', 'ship_exception', 'ship_raw', 'global_fail', 'global_same', 'global_diff', 'ptab_fail', 'ptab_same', 'ptab_before', 'ptab_other', 'ptab_refuse', 'ptab_noop', 'ptab_quiet' ] as $k ) {
		$out[] = $sc_text_of( $sc_e[ $k ] );
	}
	$out[] = is_array( $sc_e['rest_call'] ) ? (string) ( $sc_e['rest_call']['message'] ?? '' ) : '';
	return $out;
};

/**
 * 禁用詞的例外清單：[路徑（或資料夾開頭）, 那一行要有的字, 幾行, 為什麼留]。
 * 這次要清的都清了；清單上是給店家或管理員看的正常用法、程式註解，以及這次範圍外、另外處理的句子。
 * 清單上的每一項都要剛好對到那麼多行（多了、少了、對不到都算失敗），那一行的禁用詞也都要在清單那段字裡，新加的句子不會被放過。
 */
$sc_exceptions = [
	[ 'src/Tools/YSCart/YSCartOrderTools.php', '請聯絡顧客取消後改用預付方式重新下單', 1, '給店家的提醒：請店家去聯絡顧客' ],
	[ 'src/Admin/YSAdminMenu.php', '不確定裡面是什麼就不要核准', 1, '給核准的管理員：看不到原文就不要核准' ],
	[ 'guides/wordpress-basics.md', '**不確定就問**', 1, '給呼叫端的做法：要求有兩種解讀時先問使用者' ],
	[ 'src/Security/YSSecretMasker.php', '太深無法確認', 1, '程式註解' ],
	[ 'src/Tools/Modules/YSModuleDetector.php', '暫存裡沒有的不列（未知）', 1, '程式註解' ],
	[ 'src/Tools/Core/YSMediaUploader.php', '無法確認實際連到哪個位址', 1, '範圍外，另外處理：從網址下載時的安全拒絕' ],
	[ 'src/Tools/Core/YSMediaUploader.php', '無法確認連到的是不是剛檢查過的公開位址', 1, '範圍外，另外處理：從網址下載時的安全拒絕' ],
	[ 'guides/core.md', '回「無法確認實際連到哪個位址」時', 1, '範圍外，另外處理：指引引用上面那句，要一起改' ],
	[ 'src/Approvals/YSApprovalRepository.php', '還在等管理員核准，請稍後再試', 1, '範圍外，另外處理' ],
	[ 'src/Server/YSToolCaller.php', '核准單建立失敗，請稍後再試', 1, '範圍外，另外處理' ],
	[ 'src/Server/YSToolCaller.php', '未知的工具：', 1, '範圍外，另外處理' ],
	[ 'src/Tools/Content/YSContentTools.php', '請稍後再試，持續發生請通知網站管理員', 1, '範圍外，另外處理' ],
	[ 'src/Tools/Multilingual/', '翻譯在執行中，請稍後再試', 1, '範圍外，另外處理' ],
	[ 'src/OAuth/YSAuthorizeEndpoint.php', '授權碼無法建立，請稍後再試', 1, '範圍外，另外處理：OAuth 錯誤說明' ],
	[ 'src/OAuth/YSRegistrationEndpoint.php', '這個來源註冊太多次，請稍後再試', 1, '範圍外，另外處理：OAuth 錯誤說明' ],
	[ 'src/OAuth/YSRegistrationEndpoint.php', '客戶端註冊失敗，請稍後再試', 1, '範圍外，另外處理：OAuth 錯誤說明' ],
	[ 'src/OAuth/YSTokenEndpoint.php', '權杖無法建立，請稍後再試', 1, '範圍外，另外處理：OAuth 錯誤說明' ],
	[ 'src/OAuth/YSTokenEndpoint.php', '換發失敗，請稍後再試', 4, '範圍外，另外處理：OAuth 錯誤說明' ],
	[ 'src/OAuth/YSTokenEndpoint.php', '正在換發，請稍後再試', 3, '範圍外，另外處理：OAuth 錯誤說明' ],
];
/** 整個 src 與 guides（測具不掃）：有禁用詞的每一行。 */
$sc_tree_hits = static function (): array {
	$root = str_replace( '\\', '/', dirname( __DIR__ ) );
	$hits = [];
	foreach ( [ 'src', 'guides' ] as $dir ) {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$path = str_replace( '\\', '/', $file->getPathname() );
			$rel  = substr( $path, strlen( $root ) + 1 );
			foreach ( (array) file( $path ) as $n => $line ) {
				$words = array_values( array_filter( [ '不確定', '無法確認', '未知', '稍後再試', '請聯絡' ], static fn( string $w ): bool => false !== strpos( (string) $line, $w ) ) );
				if ( [] !== $words ) {
					$hits[] = [ 'path' => $rel, 'line' => $n + 1, 'text' => trim( (string) $line ), 'words' => $words ];
				}
			}
		}
	}
	return $hits;
};
$sc_try( '[D15] 禁用詞（不確定、無法確認、未知、稍後再試、請聯絡）：這次的對外文字與原始碼沒有；整個 src 與 guides 只剩例外清單上的行，清單每一項都剛好對到', static function () use ( $sc_texts, $sc_e_outputs, $sc_exceptions, $sc_tree_hits, $sc_say ): bool {
	$all  = $sc_texts();
	$bad  = [];
	$list = array_merge( $all['outputs'], $all['sources'], $sc_e_outputs() );
	foreach ( $list as $i => $text ) {
		foreach ( [ '不確定', '無法確認', '未知', '稍後再試', '請聯絡' ] as $word ) {
			if ( false !== mb_strpos( $text, $word ) ) {
				$bad[] = $word . ' @' . $i . '：' . mb_substr( $text, max( 0, (int) mb_strpos( $text, $word ) - 30 ), 80 );
			}
		}
	}
	$used = array_fill( 0, count( $sc_exceptions ), 0 );
	$tree = [];
	foreach ( $sc_tree_hits() as $hit ) {
		$match = null;
		foreach ( $sc_exceptions as $k => $ex ) {
			// 同一行多出清單那段以外的禁用詞，就不算這一項放過的。
			$covered = [] === array_filter( $hit['words'], static fn( string $w ): bool => false === strpos( $ex[1], $w ) );
			if ( 0 === strpos( $hit['path'], $ex[0] ) && false !== strpos( $hit['text'], $ex[1] ) && $covered ) {
				$match = $k;
				break;
			}
		}
		if ( null === $match ) {
			$tree[] = $hit['path'] . ':' . $hit['line'] . ' ' . implode( '、', $hit['words'] ) . '：' . mb_substr( $hit['text'], 0, 90 );
		} else {
			++$used[ $match ];
		}
	}
	$stale = [];
	foreach ( $sc_exceptions as $k => $ex ) {
		if ( $used[ $k ] !== $ex[2] ) {
			$stale[] = $ex[0] . '「' . $ex[1] . '」要 ' . $ex[2] . ' 行、對到 ' . $used[ $k ] . ' 行';
		}
	}
	$e_out = $sc_e_outputs();
	$ok    = [] === $bad && [] === $tree && [] === $stale && count( $all['outputs'] ) > 100 && ! in_array( '', $all['sources'], true ) && ! in_array( '', $e_out, true );
	if ( ! $ok ) {
		$sc_say( (string) json_encode( [ 'bad' => $bad, 'tree' => $tree, 'stale' => $stale, 'empty_e' => array_keys( $e_out, '', true ) ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
	}
	return $ok;
} );
/**
 * 文字裡提到的工具：整段取出（不分大小寫、含數字與底線），要全小寫、去掉 yscart- 之後剛好是 YSCartPack 的工具名；
 * $bare 列的工具名每次出現，前面都要剛好是小寫的 yscart-（不能少前綴、不能大寫）。
 *
 * @param string[] $texts 文字。
 * @param string[] $bare  要核對前綴的工具名。
 * @return array{names:string[], problems:string[]}
 */
$sc_tool_names = static function ( array $texts, array $bare ): array {
	$pack     = (string) file_get_contents( dirname( __DIR__ ) . '/src/Tools/YSCart/YSCartPack.php' );
	$names    = [];
	$problems = [];
	foreach ( $texts as $text ) {
		if ( preg_match_all( '/yscart-[A-Za-z0-9_-]+/i', $text, $m ) ) {
			foreach ( $m[0] as $token ) {
				if ( strtolower( $token ) !== $token || 0 !== strpos( $token, 'yscart-' ) ) {
					$problems[] = '不是全小寫：' . $token;
					continue;
				}
				$name = substr( $token, 7 );
				if ( 1 !== preg_match( "/(\\\$[a-z]+\\['" . preg_quote( $name, '/' ) . "'\\]\\s*=|'" . preg_quote( $name, '/' ) . "'\\s*=>\\s*\\[)/", $pack ) ) {
					$problems[] = 'Pack 沒有這支：' . $token;
					continue;
				}
				$names[] = $name;
			}
		}
		foreach ( $bare as $tool ) {
			if ( preg_match_all( '/([A-Za-z0-9_-]*)' . preg_quote( $tool, '/' ) . '(?![A-Za-z0-9_])/i', $text, $mm ) ) {
				foreach ( $mm[1] as $prefix ) {
					if ( 'yscart-' !== $prefix ) {
						$problems[] = $tool . ' 前面是「' . $prefix . '」';
					}
				}
			}
		}
	}
	$names = array_values( array_unique( $names ) );
	sort( $names );
	return [
		'names'    => $names,
		'problems' => array_values( array_unique( $problems ) ),
	];
};
$sc_try( '[D15b] 說明與下一步裡提到的工具：整段取名、全小寫、剛好是 YSCartPack 的工具名，四支都用到、前面都有 yscart-', static function () use ( $sc_texts, $sc_tool_names, $sc_say ): bool {
	$four = [ 'admin-form-get', 'product-get', 'product-stock-update', 'product-update' ];
	$r    = $sc_tool_names( $sc_texts()['outputs'], $four );
	$ok   = [] === $r['problems'] && $four === $r['names'];
	if ( ! $ok ) {
		$sc_say( (string) json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[D14] 下一步用的範圍跟 product-stock-update 的參數範圍是同一組常數（delta ±100000、quantity 0～10000000）', static function (): bool {
	$pack = (string) file_get_contents( dirname( __DIR__ ) . '/src/Tools/YSCart/YSCartPack.php' );
	return 100000 === YSCartProductTools::STOCK_DELTA_MAX && 10000000 === YSCartProductTools::STOCK_QUANTITY_MAX
		&& 1 === preg_match( "/'delta'\s*=>\s*\[\s*'type'\s*=>\s*'integer',\s*'minimum'\s*=>\s*-YSCartProductTools::STOCK_DELTA_MAX,\s*'maximum'\s*=>\s*YSCartProductTools::STOCK_DELTA_MAX\s*\]/", $pack )
		&& 1 === preg_match( "/'quantity'\s*=>\s*\[\s*'type'\s*=>\s*'integer',\s*'minimum'\s*=>\s*0,\s*'maximum'\s*=>\s*YSCartProductTools::STOCK_QUANTITY_MAX\s*\]/", $pack );
} );

// ═══════════════ E. 送出之後沒有拿到結果時的說明 ═══════════════

/** 一支函式的原始碼（含說明註解）。 */
$sc_src = static function ( string $class, string $method ): string {
	$m     = new \ReflectionMethod( $class, $method );
	$lines = (array) file( (string) $m->getFileName() );
	return implode( '', array_slice( $lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1 ) );
};

$sc_try( '[E1] 後台頁回 5xx、沒有送出（開頁）：照事實說頁面沒有打開，不提送出的內容', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$r  = $sc_e['admin_get'];
	$ok = $sc_is_err( $r, 'ys_mcp_yscart_admin_error' ) && $sc_has( $r, [ 'HTTP 500', '頁面沒有打開', '伺服器的錯誤紀錄' ] ) && false === strpos( $sc_text_of( $r ), '送出' );
	if ( ! $ok ) {
		$sc_say( $sc_text_of( $r ) );
	}
	return $ok;
} );
$sc_try( '[E1b] 後台頁回 5xx、已經送出：說送出了、回應裡沒有存檔結果，下一步是先讀（yscart-admin-form-get）再決定要不要再送', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$ok = $sc_is_err( $sc_e['admin_sent'], 'ys_mcp_yscart_admin_error' )
		&& $sc_has( $sc_e['admin_sent'], [ 'HTTP 502）', '這次送出的內容', '回應裡沒有存檔結果', 'yscart-admin-form-get', '已經是要的值就不用再送' ] )
		&& $sc_has( $sc_e['admin_die'], [ 'HTTP 500：資料庫錯誤）', '這次送出的內容' ] );
	if ( ! $ok ) {
		$sc_say( $sc_text_of( $sc_e['admin_sent'] ) . ' ／ ' . $sc_text_of( $sc_e['admin_die'] ) );
	}
	return $ok;
} );
$sc_try( '[E1c] 整合：開編輯頁就 500 → 沒有送出（0 次）、說頁面沒有打開；送出時 502 → 送了 1 次、說送出了要先讀', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$ok = $sc_is_err( $sc_e['update_get500'], 'ys_mcp_yscart_admin_error' ) && 0 === $sc_e['posts_get500'] && $sc_has( $sc_e['update_get500'], [ '頁面沒有打開' ] )
		&& $sc_is_err( $sc_e['update_post500'], 'ys_mcp_yscart_admin_error' ) && 1 === $sc_e['posts_post500'] && $sc_has( $sc_e['update_post500'], [ 'HTTP 502）', '這次送出的內容', 'yscart-admin-form-get' ] );
	if ( ! $ok ) {
		$sc_say( $sc_text_of( $sc_e['update_get500'] ) . ' ／ ' . $sc_text_of( $sc_e['update_post500'] ) );
	}
	return $ok;
} );
$sc_try( '[E1d] 列表上的動作連結（商品、後台紀錄）：開列表頁沿用「沒送出」，按下連結之後的回應用「已送出」', static function () use ( $sc_src ): bool {
	$a = $sc_src( YSCartProductTools::class, 'follow_link' );
	$b = $sc_src( YSCartRecordTools::class, 'link_action' );
	foreach ( [ $a, $b ] as $s ) {
		if ( 1 !== substr_count( $s, 'YSCartAdmin::access_problem( $res )' ) || 1 !== substr_count( $s, 'YSCartAdmin::access_problem( $next, true )' ) ) {
			return false;
		}
	}
	return 1 === substr_count( $sc_src( YSCartAdmin::class, 'submit' ), 'self::access_problem( $res, true )' )
		&& 1 === substr_count( $sc_src( YSCartAdmin::class, 'load_form' ), 'self::access_problem( $res )' );
} );
$sc_try( '[E2] YS CART 後台 REST 丟出例外：不回例外原文（表名、SQL），說回應裡沒有處理結果；修改先讀再決定、讀取直接再讀', static function () use ( $sc_e, $sc_errlog, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$c   = $sc_e['rest_call'];
	$log = is_file( $sc_errlog ) ? (string) file_get_contents( $sc_errlog ) : '';
	$ok  = is_array( $c ) && false === $c['ok'] && 500 === $c['status'] && 'rest_exception' === $c['code'] && false !== strpos( (string) $c['message'], '丟出例外' )
		&& false === strpos( (string) $c['message'], 'SELECT' ) && false !== strpos( $log, 'wp_ys_ec_orders' )
		&& $sc_is_err( $sc_e['rest_error'], 'ys_mcp_yscart_uncertain' )
		&& 0 === strpos( $sc_text_of( $sc_e['rest_error'] ), 'YS CART 取消訂單時回了錯誤（HTTP 500：' )
		&& $sc_has( $sc_e['rest_error'], [ '回應裡沒有處理結果', '已經改到就不用再送', '只是讀取的話，直接再讀一次' ] )
		&& false === strpos( $sc_text_of( $sc_e['rest_error'] ), 'SELECT' )
		&& $sc_has( $sc_e['rest_502'], [ 'YS CART 讀取會員列表時回了錯誤（HTTP 502：Bad Gateway）' ] );
	if ( ! $ok ) {
		$sc_say( (string) json_encode( [ $c, $sc_text_of( $sc_e['rest_error'] ), $sc_text_of( $sc_e['rest_502'] ) ], JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[E3] 商品描述、價格寫完讀不回：寫出送了哪些欄位、讀不到，下一步用 yscart-product-get 比對、要再送用哪一支', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say, $sc_src ): bool {
	$ok = $sc_is_err( $sc_e['reread_content'], 'ys_mcp_yscart_uncertain' )
		&& $sc_has( $sc_e['reread_content'], [ 'description、short_description', '讀不到', 'yscart-product-get', '已經是這次送的值就不用再送', 'yscart-product-content-update' ] )
		&& $sc_is_err( $sc_e['reread_price'], 'ys_mcp_yscart_uncertain' )
		&& $sc_has( $sc_e['reread_price'], [ 'price、sale_price', 'yscart-product-price-update' ] )
		&& 1 === substr_count( $sc_src( YSCartWriteTools::class, 'update_content' ), "return self::reread_failed( array_keys( \$data ), 'yscart-product-content-update' );" )
		&& 1 === substr_count( $sc_src( YSCartWriteTools::class, 'update_price' ), "return self::reread_failed( array_keys( \$data ), 'yscart-product-price-update' );" );
	if ( ! $ok ) {
		$sc_say( $sc_text_of( $sc_e['reread_content'] ) . ' ／ ' . $sc_text_of( $sc_e['reread_price'] ) );
	}
	return $ok;
} );
$sc_try( '[E3b] 寫入商品資料時 YS CART 回報資料庫沒有正常回覆：寫出送了哪些欄位、已停止處理，下一步用 yscart-product-get 比對', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$ok = $sc_is_err( $sc_e['save_uncertain'], 'ys_mcp_yscart_uncertain' )
		&& $sc_has( $sc_e['save_uncertain'], [ '資料庫沒有正常回覆', '已停止處理', '（這次送出的欄位：description、short_description）', 'yscart-product-get', '已經是這次送的值就不用再送' ] );
	if ( ! $ok ) {
		$sc_say( $sc_text_of( $sc_e['save_uncertain'] ) );
	}
	return $ok;
} );
$sc_try( '[E4] 自訂物流：讀取丟出例外不回原文、說沒讀到與下一步；設定表原始資料讀不到時說看不到哪些列、不送出修改', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say, $sc_src ): bool {
	$ok = $sc_is_err( $sc_e['ship_exception'], 'ys_mcp_yscart_uncertain' )
		&& $sc_has( $sc_e['ship_exception'], [ '丟出例外', '這次沒有讀到自訂物流', 'yscart-custom-shipping-list' ] )
		&& false === strpos( $sc_text_of( $sc_e['ship_exception'] ), 'SELECT' )
		&& $sc_is_err( $sc_e['ship_raw'], 'ys_mcp_yscart_uncertain' )
		&& $sc_has( $sc_e['ship_raw'], [ '原始資料', '看不到後台列表以外的列', '讀不到時不送出修改', 'yscart-custom-shipping-list' ] )
		&& 1 === substr_count( $sc_src( YSCartShippingTools::class, 'current' ), 'return self::raw_read_failed();' );
	if ( ! $ok ) {
		$sc_say( $sc_text_of( $sc_e['ship_exception'] ) . ' ／ ' . $sc_text_of( $sc_e['ship_raw'] ) );
	}
	return $ok;
} );
$sc_try( '[E5] 全站頁籤「資料庫沒有正常回覆」：認 YS CART 的提示代碼（setting-error-ys_ec_global_tabs_store_unknown），舊句、新句也認；別的提示不算', static function () use ( $sc_e, $sc_say ): bool {
	$h  = $sc_e['tabs_has'];
	$ok = true === $h['id'] && true === $h['old'] && true === $h['new'] && false === $h['other'] && false === $h['none'];
	if ( ! $ok ) {
		$sc_say( (string) json_encode( array_map( static fn( $v ) => $v instanceof \Throwable ? get_class( $v ) : $v, $h ), JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[E5b] 全站頁籤先讀回再寫結果：讀回一致 → 照成功回、附一句說明；讀回不同 → 列出差異與下一步；重開讀不到 → 說讀不到與下一步', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$ok = is_string( $sc_e['global_same'] ) && $sc_has( $sc_e['global_same'], [ '資料庫沒有正常回覆', '跟這次送出的一致' ] )
		&& $sc_is_err( $sc_e['global_diff'], 'ys_mcp_yscart_uncertain' ) && $sc_has( $sc_e['global_diff'], [ '資料庫沒有正常回覆', '跟這次送出的不同：讀回 3 列、送出 4 列', 'yscart-global-tabs-get' ] )
		&& $sc_is_err( $sc_e['global_fail'], 'ys_mcp_yscart_uncertain' ) && $sc_has( $sc_e['global_fail'], [ '也讀不到：後台頁面上找不到要送出的表單。', 'yscart-global-tabs-get', '已經是要的就不用再送' ] );
	if ( ! $ok ) {
		$sc_say( $sc_text_of( $sc_e['global_same'] ) . ' ／ ' . $sc_text_of( $sc_e['global_diff'] ) . ' ／ ' . $sc_text_of( $sc_e['global_fail'] ) );
	}
	return $ok;
} );
$sc_try( '[E5c] global_update 用頁面 HTML 與新提示判斷、先比讀回再決定，讀回一致時把說明加進 warnings', static function () use ( $sc_src ): bool {
	$s = $sc_src( YSCartTabTools::class, 'global_update' );
	return 1 === substr_count( $s, "self::has_unconfirmed( (string) ( \$result['html'] ?? '' ), \$result['notices'] )" )
		&& 2 === substr_count( $s, 'self::global_unconfirmed(' )
		&& 1 === substr_count( $s, "\$out['warnings'][] = \$same;" )
		&& strpos( $s, '$check   = self::verify_global(' ) < strpos( $s, 'self::global_unconfirmed( $result[\'after\'], $check )' );
} );
$sc_try( '[E6] 3.0.5 起的紅字段落（中止處理）：收一般紅字段落，不收庫存那幾行、藏起來的、不是段落的、不是紅字類別的', static function () use ( $sc_e, $sc_say ): bool {
	$ok = [ '商品已儲存，但寫入頁籤時資料庫沒有正常回覆，已停止後面的處理。', '第二句。' ] === $sc_e['lines'];
	if ( ! $ok ) {
		$sc_say( (string) json_encode( $sc_e['lines'] instanceof \Throwable ? get_class( $sc_e['lines'] ) : $sc_e['lines'], JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[E6b] 商品頁籤沒有回到存檔成功頁：讀回已經是要的 → 照成功回、附 YS CART 的說明；還是送出前的 → 沒存進去；都不同、讀不到 → 照事實與下一步', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$halt = '（YS CART：商品已儲存，但寫入頁籤時資料庫沒有正常回覆，已停止後面的處理。）';
	$ok   = is_string( $sc_e['ptab_same'] ) && $sc_has( $sc_e['ptab_same'], [ $halt, '已經是這次送出的內容' ] )
		&& $sc_is_err( $sc_e['ptab_before'], 'ys_mcp_yscart_write_refused' ) && $sc_has( $sc_e['ptab_before'], [ $halt, '還是送出前的內容', 'yscart-product-tabs-get' ] )
		&& $sc_is_err( $sc_e['ptab_other'], 'ys_mcp_yscart_uncertain' ) && $sc_has( $sc_e['ptab_other'], [ $halt, '跟送出前、跟這次要的都不同', 'yscart-product-tabs-get' ] )
		&& $sc_is_err( $sc_e['ptab_fail'], 'ys_mcp_yscart_uncertain' ) && $sc_has( $sc_e['ptab_fail'], [ $halt, '讀不到：找不到這個商品。', 'yscart-product-tabs-get', '已經是要的就不用再送' ] );
	if ( ! $ok ) {
		$sc_say( implode( ' ／ ', array_map( $sc_text_of, [ $sc_e['ptab_same'], $sc_e['ptab_before'], $sc_e['ptab_other'], $sc_e['ptab_fail'] ] ) ) );
	}
	return $ok;
} );
$sc_try( '[E6c] 說明的來源：提示框優先（以前的版本、一般拒絕），沒有才用紅字段落；都沒有就不加括號；這次沒要改（要的＝送出前）讀回一樣算沒存進去', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$ok = $sc_is_err( $sc_e['ptab_refuse'], 'ys_mcp_yscart_write_refused' ) && $sc_has( $sc_e['ptab_refuse'], [ '（YS CART：頁籤名稱不能空白。）', '還是送出前的內容' ] )
		&& false === strpos( $sc_text_of( $sc_e['ptab_refuse'] ), '另一句紅字' )
		&& $sc_is_err( $sc_e['ptab_quiet'], 'ys_mcp_yscart_write_refused' ) && false === strpos( $sc_text_of( $sc_e['ptab_quiet'] ), '（YS CART：' )
		&& $sc_is_err( $sc_e['ptab_noop'], 'ys_mcp_yscart_write_refused' )
		&& is_string( $sc_e['ptab_old'] ) && $sc_has( $sc_e['ptab_old'], [ '（YS CART：商品已儲存，但頁籤的寫入結果', '已經是這次送出的內容' ] );
	if ( ! $ok ) {
		$sc_say( implode( ' ／ ', array_map( $sc_text_of, [ $sc_e['ptab_refuse'], $sc_e['ptab_quiet'], $sc_e['ptab_noop'], $sc_e['ptab_old'] ] ) ) );
	}
	return $ok;
} );
$sc_try( '[E6d] product_update 沒有回到存檔成功頁時先讀回（紅字段落一起給），讀回已經是要的就照成功回並附說明；不再比對核心的中文字句', static function () use ( $sc_src ): bool {
	$s = $sc_src( YSCartTabTools::class, 'product_update' );
	return 1 === substr_count( $s, "YSCartAdmin::danger_lines( (string) ( \$result['html'] ?? '' ) )" )
		&& 1 === substr_count( $s, 'self::product_unsaved(' )
		&& 1 === substr_count( $s, "\$out['warnings'][] = \$same;" )
		&& false === strpos( $s, '還不確定' );
} );
$sc_try( '[E7] 指引與工具說明：uncertain 那列與 product-content-update 的說明照事實寫、給下一步', static function (): bool {
	$root  = dirname( __DIR__ );
	$guide = (string) file_get_contents( $root . '/guides/yscart.md' );
	$pack  = (string) file_get_contents( $root . '/src/Tools/YSCart/YSCartPack.php' );
	return 1 === substr_count( $guide, '| 送出了、還沒讀回結果（`uncertain`） |' ) && false !== strpos( $guide, '**先讀再決定。**' )
		&& 1 === preg_match( "/\\\$tools\\['product-content-update'\\][^;]*回 ys_mcp_yscart_uncertain（送出了、還沒讀回結果）時先用 yscart-product-get 重讀/su", $pack );
} );
$sc_try( '[E8] 說明裡提到的工具：整段取名、全小寫、剛好是 YSCartPack 的工具名，七支都用到、前面都有 yscart-', static function () use ( $sc_e_outputs, $sc_tool_names, $sc_say ): bool {
	$seven = [ 'admin-form-get', 'custom-shipping-list', 'global-tabs-get', 'product-content-update', 'product-get', 'product-price-update', 'product-tabs-get' ];
	$r     = $sc_tool_names( $sc_e_outputs(), $seven );
	$ok    = [] === $r['problems'] && $seven === $r['names'];
	if ( ! $ok ) {
		$sc_say( (string) json_encode( $r, JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );

if ( is_file( $sc_errlog ) ) {
	unlink( $sc_errlog );
}
echo "\n" . $sc_pass . ' PASS／' . $sc_fail . " FAIL\n";
exit( $sc_fail > 0 ? 1 : 0 );
