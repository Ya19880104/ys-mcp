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
 *    D15 另外掃整個 src、guides、assets、templates 的禁用詞（不確定、無法確認、未知、稍後再試、請聯絡），只放過例外清單上的那幾行；
 *    D17、D18 釘住改寫過的錯誤說明所在的那一行（錯誤碼、HTTP 狀態、回傳的方式不變）。
 * E. 送出之後沒有拿到結果時的說明：照事實寫送出了什麼、讀回時看到什麼，再寫怎麼查；全站頁籤與商品頁籤先讀回再寫結果，
 *    認 YS CART 新舊兩版（3.0.5 起「資料庫沒有正常回覆」與紅字段落；以前的提示框）靠代碼、結構與讀回，不靠核心的中文字句。
 *    G5～G8：全站頁籤送出的回應頁本身讀不到全域表時，那句不算被拒，照重開設定頁的讀回判斷。
 *    G10、G10b：存完再檢查短代碼有接上（替身讓存下的頁籤多一段純文字，看送出之後有沒有從再檢查進短代碼檢查）。
 * F. 被拒時的說明：3.0.5 以前的提示框、3.0.5 起的紅字段落（text-danger／text-danger-emphasis 的 p）都認成失敗；
 *    庫存衝突那幾行、藏起來的、<template> 裡的、每頁都有的紅字不算。商品修改、商品列表動作、後台紀錄（建立、修改、列表動作）、
 *    設定頁被拒時，舊版與 3.0.5 都回 write_refused 並帶 YS CART 的說明，不報成功。
 * H. 存好後導到別的頁（編輯頁或列表），那一頁自己有讀取錯誤：找得到新的那一筆、讀回一致時照成功回、那句放進 warnings；
 *    導頁本身不算成功（有的頁被拒也導頁），事實沒有證明時照舊回 write_refused；沒有導頁時頁上的錯誤就是被拒。
 * J. 導頁後頁上有紅字、一次改多個欄位只存進一部分：照舊回 write_refused。送出後讀回本身失敗：回 uncertain（頁上有沒有紅字都一樣）。
 *    品牌頁「儲存結果尚未確認」：回 uncertain。新增時這次建立的是哪一筆以 YS CART 重畫的表單上的 brand_id 為準；
 *    是 0 才拿最大 ID 當線索、名稱要相符，送出前沒讀到最大 ID 就叫呼叫端先用列表找，下一步避免重複建立、不指到別人建的那一筆。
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
require_once __DIR__ . '/fixtures/i18n-stubs.php';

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
use YangSheep\MCP\Tools\YSCart\YSCartForm;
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
/** 改設定：1.5.0 起要先讀過那個區塊才能改，讀與改各叫一次。 */
$sc_setting = static function ( array $input ) use ( $sc_call ) {
	$got = $sc_call( \YangSheep\MCP\Tools\YSCart\YSCartSettingsTools::class, 'get', [ 'section' => $input['section'] ] );
	return is_array( $got ) ? $sc_call( \YangSheep\MCP\Tools\YSCart\YSCartSettingsTools::class, 'update', $input ) : $got;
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
// E3c：YS CART 在寫入前就停下（資料庫連線不在可以寫入商品的狀態，核心丟同一個例外、訊息是 Catalog operation unavailable）：這次沒有寫入。
YSProduct::$update_throws = new YSCatalogMutationUncertain( 'Catalog operation unavailable; stop this request.' );
$sc_e['save_unavailable'] = $sc_call( YSCartWriteTools::class, 'save', 12, [ 'description' => '<p>新</p>', 'short_description' => '新' ] );
YSProduct::$update_throws = null;

// G：全站頁籤、商品頁籤的整段流程（替身後台＋替身的商品頁籤資料）。讀回跟送出的不同、讀不到時都不能照成功回。
$sc_h          = static fn( string $n, string $v ): string => '<input type="hidden" name="' . htmlspecialchars( $n, ENT_QUOTES ) . '" value="' . htmlspecialchars( $v, ENT_QUOTES ) . '">';
$sc_gt_url     = YSCartAdminSession::BASE . 'admin.php?page=ys-ec-settings&tab=product_tabs';
/**
 * 商店設定「商品頁籤」分頁。$desc＝商品描述開關；$fail＝YS CART 讀不到全域表（表單只剩 read_failed 標記），
 * 那句錯誤是 3.0.5 起的紅字段落（p）或以前的提示框（box）。
 *
 * @param string $top  頁首的提示。
 * @param string $desc 商品描述開關（1／0）。
 * @param string $fail ''（讀得到）｜p｜box。
 */
$sc_gt_page = static function ( string $top, string $desc, string $fail = '' ) use ( $sc_h, $sc_gt_url ): string {
	$msg  = '讀不到全站頁籤設定，這一頁暫時不能編輯。';
	$rows = '' !== $fail
		? ( 'box' === $fail ? YSCartAdminSession::error_html( 'old', $msg ) : '<p class="text-danger mb-0">' . $msg . '</p>' ) . $sc_h( 'ys_ec_global_tabs_read_failed', '1' )
		: $sc_h( 'ys_ec_global_tabs_present', '1' )
			. $sc_h( 'ys_ec_global_tabs[d][id]', '1' ) . $sc_h( 'ys_ec_global_tabs[d][type]', 'description' ) . $sc_h( 'ys_ec_global_tabs[d][active]', $desc )
			. $sc_h( 'ys_ec_global_tabs[p][id]', '2' ) . $sc_h( 'ys_ec_global_tabs[p][type]', 'product' ) . $sc_h( 'ys_ec_global_tabs[p][active]', '1' );
	return '<html><body><div class="wrap">' . $top . '<form id="ys-ec-settings-form" method="post" action="' . $sc_gt_url . '">'
		. $sc_h( '_ys_ec_settings_nonce', 'n-settings' ) . $sc_h( 'ys_ec_tab', 'product_tabs' ) . $rows . $sc_h( 'ys_ec_form_end', 'ysf1.x' )
		. '<button type="submit" name="submit" value="1">儲存</button></form></div></body></html>';
};
$sc_gt_unknown = "<div id='setting-error-ys_ec_global_tabs_store_unknown' class='notice notice-warning settings-error is-dismissible'> \n<p><strong>儲存頁籤設定時資料庫沒有正常回覆。</strong></p></div>";
$sc_gt_saved   = "<div id='setting-error-ys_ec_global_tabs_saved' class='notice notice-success settings-error is-dismissible'> \n<p><strong>設定已儲存。</strong></p></div>";
/**
 * 全站頁籤：開頁 → 送出（關掉商品描述）→ 重開讀回。
 *
 * @param string $answer    送出後的頁首提示。
 * @param string $reload    重開讀回：same＝還是開著（跟送出的不同）、sent＝跟送出的一樣（關掉了）、read_failed＝讀不到。
 * @param string $page_fail 送出的回應頁本身讀不到全域表：''（讀得到）｜p｜box（見 $sc_gt_page）。
 * @param string $tag       有給就把送出之後的過濾器紀錄存進 $sc_rc[$tag]（存完再檢查有沒有跑）。
 */
$sc_rc       = [];
$sc_gt_plain = [
	[
		'id'          => 9,
		'tab_title'   => '保固說明',
		'tab_content' => '一年保固，純文字。',
		'apply_to'    => 'all',
		'is_active'   => 1,
	],
];
$sc_gt_run   = static function ( string $answer, string $reload, string $page_fail = '', string $tag = '' ) use ( $sc_gt_page, $sc_gt_url, $sc_gt_plain, &$sc_rc ) {
	$sent = false;
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( &$sent, $sc_gt_page, $reload ): array {
				unset( $url );
				return [
					'code'     => 200,
					'body'     => $sent && 'read_failed' === $reload ? $sc_gt_page( '', '1', 'p' ) : $sc_gt_page( '', $sent && 'sent' === $reload ? '0' : '1' ),
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ) use ( &$sent, $sc_gt_page, $answer, $page_fail, $sc_gt_plain ): array {
				unset( $url, $pairs );
				$sent = true;
				// 存完資料表裡多一列純文字的全域頁籤（跟送出的不同）：存完再檢查要讀到它、比過（純文字沒有短代碼，檢查回沒事）。
				\YangSheep\Ecommerce\Services\ProductTabs\YSProductTabRepository::$global_rows = $sc_gt_plain;
				\YSTestFilters::reset();
				return [
					'code'     => 200,
					'body'     => $sc_gt_page( $answer, '1', $page_fail ),
					'location' => '',
				];
			},
		]
	);
	$form = YSCartForm::from_html( $sc_gt_page( '', '1' ), $sc_gt_url, YSCartTabTools::GLOBAL_MATCH );
	$hash = null === $form ? '' : YSCartTabTools::global_hash( YSCartTabTools::form_global_rows( $form ) );
	try {
		$r = YSCartTabTools::global_update(
			[
				'expected_hash' => $hash,
				'tabs'          => [
					[
						'key'    => 'd',
						'active' => false,
					],
					[ 'key' => 'p' ],
				],
			]
		);
	} catch ( \Throwable $e ) {
		$r = $e;
	}
	if ( '' !== $tag ) {
		$sc_rc[ $tag ] = \YSTestFilters::$calls;
	}
	\YangSheep\Ecommerce\Services\ProductTabs\YSProductTabRepository::$global_rows = [];
	return $r;
};
$sc_e['g_differ']   = $sc_gt_run( $sc_gt_unknown, 'same', '', 'g_differ' );
$sc_e['g_unknown']  = $sc_gt_run( $sc_gt_unknown, 'read_failed', '', 'g_unknown' );
$sc_e['g_saved']    = $sc_gt_run( $sc_gt_saved, 'read_failed', '', 'g_saved' );
// 送出的回應頁本身讀不到全域表（YS CART 同一個請求先存再畫頁，畫頁時讀不到）：那句錯誤說的是這一頁讀不到，要看重開讀回。
$sc_e['g_p1'] = $sc_gt_run( $sc_gt_saved, 'sent', 'p' );
$sc_e['g_p4'] = $sc_gt_run( $sc_gt_saved, 'sent', 'box' );
$sc_e['g_p5'] = $sc_gt_run( $sc_gt_saved, 'sent', '', 'g_p5' );
$sc_e['g_p2'] = $sc_gt_run( $sc_gt_saved, 'read_failed', 'p', 'g_p2' );
$sc_e['g_p3'] = $sc_gt_run( $sc_gt_unknown, 'sent', 'p' );
$sc_e['g_p6'] = $sc_gt_run( '', 'same', 'p', 'g_p6' );
// 商品頁籤：送出後沒有回到存檔成功頁、讀回是第三種內容（跟送出前、跟要的都不同）。
$sc_pt_url  = YSCartAdminSession::BASE . 'admin.php?page=ys-ec-products&action=edit&id=12';
$sc_pt_page = static function ( string $top ) use ( $sc_h, $sc_pt_url ): string {
	return '<html><body><div class="wrap">' . $top . '<form id="ys-ec-product-form" method="post" action="' . $sc_pt_url . '">'
		. $sc_h( '_ys_ec_product_nonce', 'n-product' ) . $sc_h( 'product_id', '12' ) . $sc_h( 'ys_ec_tabs_present', '1' ) . $sc_h( 'ys_ec_tabs_baseline', 'B0' )
		. $sc_h( 'ys_ec_tabs_description_active', '1' ) . $sc_h( 'ys_ec_form_end', 'ysf1.x' )
		. '<button type="submit" name="save_product" value="1">儲存</button></form></div></body></html>';
};
/**
 * 商品頁籤送出一次（關掉商品描述）：送出後頁面上有 $said 那句 YS CART 的紅字、不回到存檔成功頁，資料表的 baseline 變成 $after。
 *
 * @param string $said  YS CART 的說明（3.0.5 的紅字段落）。
 * @param string $after 送出後資料表裡的 baseline。
 * @param string $tag   有給就把送出之後的過濾器紀錄存進 $sc_rc[$tag]（存完再檢查有沒有跑）。
 */
$sc_pt_run = static function ( string $said, string $after, string $tag = '' ) use ( $sc_pt_page, $sc_call, &$sc_rc ) {
	\YangSheep\Ecommerce\Services\ProductTabs\YSProductTabRepository::$baseline = 'B0';
	YSCartAdminSession::script(
		[
			'id'     => 12,
			'status' => 'publish',
			'title'  => '測試商品',
		],
		[
			'get'  => static fn( string $url ): array => [
				'code'     => 200,
				'body'     => $sc_pt_page( '' ),
				'location' => '',
			],
			'post' => static function ( string $url, array $pairs ) use ( $sc_pt_page, $said, $after ): array {
				unset( $url, $pairs );
				\YangSheep\Ecommerce\Services\ProductTabs\YSProductTabRepository::$baseline = $after;
				// 存完這件商品多一個純文字的自訂頁籤（跟送出的不同）：存完再檢查要讀到它、比過（純文字沒有短代碼，檢查回沒事）。
				\YangSheep\Ecommerce\Services\ProductTabs\YSProductTabRepository::$custom = [
					[
						'title'   => '保固說明',
						'content' => '一年保固，純文字。',
						'active'  => 1,
					],
				];
				\YSTestFilters::reset();
				return [
					'code'     => 200,
					'body'     => $sc_pt_page( YSCartAdminSession::error_html( 'v305', $said ) ),
					'location' => '',
				];
			},
		]
	);
	$r = $sc_call(
		YSCartTabTools::class,
		'product_update',
		[
			'product_id'         => 12,
			'expected_baseline'  => 'B0',
			'description_active' => false,
		]
	);
	if ( '' !== $tag ) {
		$sc_rc[ $tag ] = \YSTestFilters::$calls;
	}
	\YangSheep\Ecommerce\Services\ProductTabs\YSProductTabRepository::$baseline = 'B0';
	\YangSheep\Ecommerce\Services\ProductTabs\YSProductTabRepository::$custom   = [];
	return $r;
};
$sc_pt_saved_but = '商品已儲存，但寫入頁籤時資料庫沒有正常回覆，已停止後面的處理。';
$sc_pt_pending   = '商品資料提交結果待確認，已停止本次處理，請勿重複送出。';
$sc_e['p_third'] = $sc_pt_run( $sc_pt_saved_but, 'B9', 'p_third' );
// 這次要的 baseline（替身後台已經有 #12 這件商品，照 MCP 的算法算）。
$sc_pt_prep = YSCartTabTools::product_plan_input( [ 'product_id' => 12, 'expected_baseline' => 'B0', 'description_active' => false ] );
$sc_pt_want = is_array( $sc_pt_prep ) ? YSCartTabTools::state_baseline( (array) $sc_pt_prep['plan'] ) : 'B0';
// 1.4.0 起「商品已儲存，但…」「提交結果待確認」算停在半路：讀回是送出前的、或已經是要的，都不當成拒絕、也不照成功回。
$sc_e['p_halt_before'] = $sc_pt_run( $sc_pt_saved_but, 'B0', 'p_halt_before' );
$sc_e['p_halt_want']   = $sc_pt_run( $sc_pt_pending, $sc_pt_want, 'p_halt_want' );
// 一般拒絕（不是停在半路）：讀回是送出前的就是沒存；已經是要的照成功回、說明放進 warnings。
$sc_pt_refusal          = '自訂頁籤的標題不能空白，這次沒有儲存。';
$sc_e['p_refused']       = $sc_pt_run( $sc_pt_refusal, 'B0', 'p_refused' );
$sc_e['p_refused_want']  = $sc_pt_run( $sc_pt_refusal, $sc_pt_want, 'p_refused_want' );
// 一般拒絕、讀回跟送出前與這次要的都不同：頁籤可能已經寫了，先再檢查一次再回 uncertain。
$sc_e['p_refused_other'] = $sc_pt_run( $sc_pt_refusal, 'B9', 'p_refused_other' );

/** E 的對外文字（D15 掃禁用詞、E9 核對工具名稱）。 */
$sc_e_outputs = static function () use ( $sc_e, $sc_text_of ): array {
	$out = [];
	foreach ( [ 'admin_get', 'admin_sent', 'admin_die', 'update_get500', 'update_post500', 'rest_error', 'rest_502', 'reread_content', 'reread_price', 'save_uncertain', 'save_unavailable', 'ship_exception', 'ship_raw', 'global_fail', 'global_same', 'global_diff', 'ptab_fail', 'ptab_same', 'ptab_before', 'ptab_other', 'ptab_refuse', 'ptab_noop', 'ptab_quiet', 'g_differ', 'g_unknown', 'g_saved', 'p_third', 'p_halt_before', 'p_halt_want', 'p_refused', 'p_refused_other', 'g_p2', 'g_p6' ] as $k ) {
		$out[] = $sc_text_of( $sc_e[ $k ] );
	}
	$out[] = is_array( $sc_e['rest_call'] ) ? (string) ( $sc_e['rest_call']['message'] ?? '' ) : '';
	return $out;
};

/**
 * 禁用詞的例外清單：[路徑（或資料夾開頭）, 那一行要有的字, 幾行, 為什麼留]。
 * 清單上只剩給店家或管理員看的正常用法與程式註解（OAuth、核准、從網址下載等錯誤說明都已照事實改寫）。
 * 清單上的每一項都要剛好對到那麼多行（多了、少了、對不到都算失敗）；那一行拿掉清單那段字之後不能再有禁用詞，新加的句子不會被放過。
 */
$sc_exceptions = [
	[ 'src/Tools/YSCart/YSCartOrderTools.php', '請聯絡顧客取消後改用預付方式重新下單', 1, '給店家的提醒：請店家去聯絡顧客' ],
	[ 'guides/wordpress-basics.md', '**不確定就問**', 1, '給呼叫端的做法：要求有兩種解讀時先問使用者' ],
	[ 'src/Security/YSSecretMasker.php', '太深無法確認', 1, '程式註解' ],
	[ 'src/Tools/Modules/YSModuleDetector.php', '暫存裡沒有的不列（未知）', 1, '程式註解' ],
	[ 'src/Tools/YSCart/YSCartFormOps.php', "'還不確定'", 1, 'YS CART 後台提示的原文（比對用，要跟 YS CART 印出來的字一樣）' ],
];
/** 要掃的資料夾（測具不掃）。 */
$sc_tree_dirs = [ 'src', 'guides', 'assets', 'templates' ];
/**
 * 整個 src、guides、assets、templates：有這些字的每一行。
 *
 * @param string[] $find 要找的字（預設是禁用詞）。
 */
$sc_tree_hits = static function ( array $find = [ '不確定', '無法確認', '未知', '稍後再試', '請聯絡' ] ) use ( $sc_tree_dirs ): array {
	$root = str_replace( '\\', '/', dirname( __DIR__ ) );
	$hits = [];
	foreach ( $sc_tree_dirs as $dir ) {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$path = str_replace( '\\', '/', $file->getPathname() );
			$rel  = substr( $path, strlen( $root ) + 1 );
			foreach ( (array) file( $path ) as $n => $line ) {
				$words = array_values( array_filter( $find, static fn( string $w ): bool => false !== strpos( (string) $line, $w ) ) );
				if ( [] !== $words ) {
					$hits[] = [ 'path' => $rel, 'line' => $n + 1, 'text' => trim( (string) $line ), 'words' => $words ];
				}
			}
		}
	}
	return $hits;
};
$sc_try( '[D16] 例外清單拿掉的那幾句（OAuth、核准、從網址下載、寫入鎖、翻譯）照事實改寫、接下一步：每一句都在、次數對', static function () use ( $sc_say ): bool {
	$root = dirname( __DIR__ );
	$want = [
		[ 'src/Tools/Core/YSMediaUploader.php', '看不到實際連到的位址，為了安全不從網址下載；請改用 media-upload（base64）上傳。', 1 ],
		[ 'src/Tools/Core/YSMediaUploader.php', '核對不到連到的是不是剛檢查過的公開位址，為了安全不從網址下載；請改用 media-upload（base64）上傳。', 1 ],
		[ 'guides/core.md', '回 `ys_mcp_fetch_unverified` 時（伺服器不是 cURL 或走代理，看不到實際連到的位址），改用 `media-upload`。', 1 ],
		[ 'src/Approvals/YSApprovalRepository.php', '還在等管理員核准，這次沒有執行。管理員核准後，用完全相同的參數加上 _ys_approval_id 再送一次。', 1 ],
		[ 'src/Server/YSToolCaller.php', '核准單寫入資料庫失敗，這次沒有建單、也沒有執行。再送一次同樣的呼叫會重新建立核准單。', 1 ],
		[ 'src/Server/YSToolCaller.php', '沒有這個工具：{$tool_name}。請先用 tools/list 取得這個連線可以用的工具。', 1 ],
		[ 'src/Tools/Content/YSContentTools.php', '沒有寫入。等幾秒再送一次；一直拿不到鎖請網站管理員檢查資料庫。', 1 ],
		[ 'src/Tools/Multilingual/YSMultilingualAi.php', '這一頁的這個語言已經有一個翻譯在執行中，這次沒有開始新的翻譯。等那一個跑完再送一次。', 1 ],
		[ 'src/OAuth/YSAuthorizeEndpoint.php', '授權碼寫入資料庫失敗，這次沒有完成授權。請重新開始授權。', 1 ],
		[ 'src/OAuth/YSRegistrationEndpoint.php', '次（上限），這次沒有註冊。請改用已經註冊好的客戶端，或等一小時後再註冊。', 1 ],
		[ 'src/OAuth/YSRegistrationEndpoint.php', '客戶端資料寫入資料庫失敗，這次沒有註冊。請再送一次註冊。', 1 ],
		[ 'src/OAuth/YSTokenEndpoint.php', '權杖寫入資料庫失敗，這次沒有發出權杖；授權碼已經用掉，請重新授權。', 1 ],
		[ 'src/OAuth/YSTokenEndpoint.php', '換發時寫入資料庫失敗，這次沒有發出新的權杖。請用同一個 refresh token 再換一次；換不到就重新授權。', 4 ],
		[ 'src/OAuth/YSTokenEndpoint.php', '同一個 refresh token 同時有另一個換發請求，這次沒有發出可用的權杖。請用同一個 refresh token 再換一次。', 3 ],
	];
	$bad  = [];
	foreach ( $want as [ $file, $text, $n ] ) {
		$got = substr_count( (string) file_get_contents( $root . '/' . $file ), $text );
		if ( $got !== $n ) {
			$bad[] = $file . ' 要 ' . $n . ' 次、有 ' . $got . ' 次：' . mb_substr( $text, 0, 30 );
		}
	}
	if ( [] !== $bad ) {
		$sc_say( implode( "\n", $bad ) );
	}
	return [] === $bad;
} );
/**
 * 釘住那一行：含 $text 的行剛好 $n 行，每一行（去掉縮排）以 $head 開頭、以 $tail 結尾（錯誤碼、HTTP 狀態、回傳的方式都在這兩段裡）；
 * 有給 $prev 時，上一行（去掉縮排）要剛好是它。
 *
 * @param array<int, array{0:string,1:string,2:int,3:string,4:string,5?:string}> $want [檔案, 那一句裡的字, 幾行, 開頭, 結尾, 上一行]。
 * @return string[] 不符的地方。
 */
$sc_pin_lines = static function ( array $want ): array {
	$root = dirname( __DIR__ );
	$bad  = [];
	foreach ( $want as $w ) {
		[ $file, $text, $n, $head, $tail ] = $w;
		$lines = explode( "\n", str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/' . $file ) ) );
		$got   = 0;
		foreach ( $lines as $i => $line ) {
			if ( false === strpos( $line, $text ) ) {
				continue;
			}
			++$got;
			$t = trim( $line );
			if ( 0 !== strpos( $t, $head ) || substr( $t, -strlen( $tail ) ) !== $tail ) {
				$bad[] = $file . ':' . ( $i + 1 ) . ' 開頭或結尾不對：' . mb_substr( $t, 0, 90 );
			}
			if ( isset( $w[5] ) && trim( (string) ( $lines[ $i - 1 ] ?? '' ) ) !== $w[5] ) {
				$bad[] = $file . ':' . ( $i + 1 ) . ' 上一行不是「' . $w[5] . '」';
			}
		}
		if ( $got !== $n ) {
			$bad[] = $file . ' 要 ' . $n . ' 行、有 ' . $got . ' 行：' . mb_substr( $text, 0, 30 );
		}
	}
	return $bad;
};
$sc_try( '[D17] 例外清單拿掉的那幾句只改了字：每一句所在的那一行，錯誤碼、HTTP 狀態、回傳的方式都跟改寫前一樣', static function () use ( $sc_pin_lines, $sc_say ): bool {
	$wp_error = "return new \\WP_Error( '";
	$bad      = $sc_pin_lines(
		[
			[ 'src/Tools/Core/YSMediaUploader.php', '看不到實際連到的位址，為了安全不從網址下載', 1, $wp_error . "ys_mcp_fetch_unverified', '", "' );" ],
			[ 'src/Tools/Core/YSMediaUploader.php', '核對不到連到的是不是剛檢查過的公開位址', 1, $wp_error . "ys_mcp_fetch_unverified', '", "' );" ],
			[ 'guides/core.md', '回 `ys_mcp_fetch_unverified` 時（伺服器不是 cURL 或走代理', 1, '| `media-sideload` | 從公開網址下載 |', '改用 `media-upload`。 |' ],
			[ 'src/Approvals/YSApprovalRepository.php', '還在等管理員核准，這次沒有執行。', 1, "return sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s ", "', 'ys-mcp' ), \$id );", 'case self::STATUS_PENDING:' ],
			[ 'src/Server/YSToolCaller.php', '核准單寫入資料庫失敗，這次沒有建單', 1, "return self::fail( \$id, \$name, \$arguments, YSAuditRepository::RESULT_ERROR, 'approval_create_failed', __( '", "', 'ys-mcp' ) );" ],
			[ 'src/Server/YSToolCaller.php', '沒有這個工具：{$tool_name}。', 1, 'return YSProtocol::error( $id, YSProtocol::INVALID_PARAMS, "', '" );' ],
			[ 'src/Tools/Content/YSContentTools.php', '一直拿不到鎖請網站管理員檢查資料庫', 1, $wp_error . "ys_mcp_content_lock_failed', '", "' );" ],
			[ 'src/Tools/Multilingual/YSMultilingualAi.php', '這次沒有開始新的翻譯', 1, $wp_error . "ai_running', '", "' );" ],
			[ 'src/OAuth/YSAuthorizeEndpoint.php', '授權碼寫入資料庫失敗，這次沒有完成授權', 1, "self::redirect_error( \$p, 'server_error', __( '", "', 'ys-mcp' ) );" ],
			[ 'src/OAuth/YSRegistrationEndpoint.php', '這個來源一小時內已經註冊', 1, "return self::error( 'temporarily_unavailable', sprintf( /* translators: %s: 上限 */ __( '", "', 'ys-mcp' ), YSClientRepository::MAX_PER_IP_PER_HOUR ), 429 );" ],
			[ 'src/OAuth/YSRegistrationEndpoint.php', '客戶端資料寫入資料庫失敗，這次沒有註冊', 1, "return self::error( 'server_error', __( '", "', 'ys-mcp' ), 500 );" ],
			[ 'src/OAuth/YSTokenEndpoint.php', '權杖寫入資料庫失敗，這次沒有發出權杖', 1, "return self::error( 'server_error', __( '", "', 'ys-mcp' ), 500 );" ],
			[ 'src/OAuth/YSTokenEndpoint.php', '換發時寫入資料庫失敗，這次沒有發出新的權杖', 4, "return self::error( 'server_error', __( '", "', 'ys-mcp' ), 500 );" ],
			[ 'src/OAuth/YSTokenEndpoint.php', '同一個 refresh token 同時有另一個換發請求', 3, "return self::error( 'temporarily_unavailable', __( '", "', 'ys-mcp' ), 503 );" ],
		]
	);
	if ( [] !== $bad ) {
		$sc_say( implode( "\n", $bad ) );
	}
	return [] === $bad;
} );
$sc_try( '[D18] 管理頁的遮蔽提醒跟核准頁同一句；取消訂單、自訂物流讀回不對時照「先讀再決定」寫下一步、只改字（錯誤碼不變），不再寫「不要重送」', static function () use ( $sc_pin_lines, $sc_say ): bool {
	$root = dirname( __DIR__ );
	$mask = '核准前先確認被遮蔽的是什麼值（例如問這張單綁定帳號的使用者）；確認不了就不要核准。';
	$bad  = $sc_pin_lines(
		[
			[ 'src/Admin/YSAdminMenu.php', $mask, 1, '$out .= \'<p class="ys-mcp-detail__note">\' . YSAdminUi::html( __( \'內容有遮蔽：', '</p>\';' ],
			[ 'templates/admin/approvals.php', $mask, 1, '<p><?php echo YSAdminUi::html( sprintf( /* translators: %s: 核准單號 */ __( \'<strong>注意：', '</p>' ],
			[ 'src/Tools/YSCart/YSCartOrderTools.php', '。請先用 yscart-order-get 重讀：已取消就不用再送；還是待付款再送一次；變成其他狀態就不要再送，把狀態告訴使用者。', 1, "return new \\WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 回報已取消，但讀回訂單狀態是 ' . ", "' );" ],
			[ 'src/Tools/YSCart/YSCartShippingTools.php', ' 請先用 yscart-custom-shipping-list 讀，比對：已經是要的就不用再送；不是的話用新的 hash 再送一次。', 1, "return new \\WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 回報已儲存，但讀回自訂物流失敗：' . ", "' );" ],
		]
	);
	foreach ( [ 'src/Admin/YSAdminMenu.php' => '不確定裡面是什麼就不要核准', 'src/Tools/YSCart/YSCartOrderTools.php' => '不要重送', 'src/Tools/YSCart/YSCartShippingTools.php' => '不要重送' ] as $file => $old ) {
		if ( false !== strpos( (string) file_get_contents( $root . '/' . $file ), $old ) ) {
			$bad[] = $file . ' 還有「' . $old . '」';
		}
	}
	if ( [] !== $bad ) {
		$sc_say( implode( "\n", $bad ) );
	}
	return [] === $bad;
} );
$sc_try( '[D15c] 禁用詞掃描真的走過四個資料夾：src、guides、assets（管理頁的 JS）、templates（管理頁樣板）各找得到一行已知的字', static function () use ( $sc_tree_dirs, $sc_tree_hits, $sc_say ): bool {
	$want  = [
		'src/Tools/YSCart/YSCartAdmin.php' => 'final class YSCartAdmin',
		'guides/yscart.md'                 => '**先讀再決定。**',
		'assets/js/ys-mcp-admin.js'        => 'function showKeyModal(',
		'templates/admin/approvals.php'    => 'aria-label="<?php esc_attr_e( \'核准單狀態\',',
	];
	$found = [];
	foreach ( $sc_tree_hits( array_values( $want ) ) as $hit ) {
		if ( isset( $want[ $hit['path'] ] ) && in_array( $want[ $hit['path'] ], $hit['words'], true ) ) {
			$found[ $hit['path'] ] = true;
		}
	}
	$ok = [ 'src', 'guides', 'assets', 'templates' ] === $sc_tree_dirs && count( $want ) === count( $found );
	if ( ! $ok ) {
		$sc_say( (string) json_encode( array_keys( $found ), JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[D15] 禁用詞（不確定、無法確認、未知、稍後再試、請聯絡）：這次的對外文字與原始碼沒有；整個 src、guides、assets、templates 只剩例外清單上的行，清單每一項都剛好對到', static function () use ( $sc_texts, $sc_e_outputs, $sc_exceptions, $sc_tree_hits, $sc_say ): bool {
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
			// 從這一行拿掉清單那段字（一次）之後，剩下的部分不能再有任何禁用詞（同一個詞多出一次也不放過）。
			$at = strpos( $hit['text'], $ex[1] );
			if ( 0 !== strpos( $hit['path'], $ex[0] ) || false === $at ) {
				continue;
			}
			$rest = substr_replace( $hit['text'], '', $at, strlen( $ex[1] ) );
			if ( [] === array_filter( [ '不確定', '無法確認', '未知', '稍後再試', '請聯絡' ], static fn( string $w ): bool => false !== strpos( $rest, $w ) ) ) {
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
$sc_try( '[E1b] 後台頁回 5xx、已經送出：結果待確認（1.4.8 起跟後台 REST 的 5xx 同一個代碼）、說送出了、回應裡沒有存檔結果，下一步是先讀（yscart-admin-form-get）再決定要不要再送', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$ok = $sc_is_err( $sc_e['admin_sent'], 'ys_mcp_yscart_uncertain' ) && $sc_is_err( $sc_e['admin_die'], 'ys_mcp_yscart_uncertain' )
		&& $sc_has( $sc_e['admin_sent'], [ 'HTTP 502）', '這次送出的內容', '回應裡沒有存檔結果', 'yscart-admin-form-get', '已經是要的值就不用再送' ] )
		&& $sc_has( $sc_e['admin_die'], [ 'HTTP 500：資料庫錯誤）', '這次送出的內容' ] );
	if ( ! $ok ) {
		$sc_say( $sc_text_of( $sc_e['admin_sent'] ) . ' ／ ' . $sc_text_of( $sc_e['admin_die'] ) );
	}
	return $ok;
} );
$sc_try( '[E1c] 整合：開編輯頁就 500 → 沒有送出（0 次）、說頁面沒有打開；送出時 502 → 送了 1 次、說送出了要先讀', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$ok = $sc_is_err( $sc_e['update_get500'], 'ys_mcp_yscart_admin_error' ) && 0 === $sc_e['posts_get500'] && $sc_has( $sc_e['update_get500'], [ '頁面沒有打開' ] )
		&& $sc_is_err( $sc_e['update_post500'], 'ys_mcp_yscart_uncertain' ) && 1 === $sc_e['posts_post500'] && $sc_has( $sc_e['update_post500'], [ 'HTTP 502）', '這次送出的內容', 'yscart-admin-form-get' ] );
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
		&& 1 === substr_count( $sc_src( YSCartAdmin::class, 'open' ), 'self::access_problem( $res )' ) && 1 === substr_count( $sc_src( YSCartAdmin::class, 'load_form' ), 'self::open( $session, $path )' );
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

$sc_try( '[E1e] 送出後 5xx（後台表單、後台 REST、指引）：新增或複製的下一步是先用列表找剛建立的那一筆、找到就不要再送；改既有資料維持先讀再比', static function () use ( $sc_e, $sc_has, $sc_text_of, $sc_say ): bool {
	$root  = dirname( __DIR__ );
	$guide = (string) file_get_contents( $root . '/guides/yscart.md' );
	$row   = '';
	foreach ( explode( "\n", $guide ) as $line ) {
		if ( 0 === strpos( $line, '| 送出了、還沒讀回結果（`uncertain`） |' ) ) {
			$row = $line;
		}
	}
	$create = [ '新增或複製', '列表', '剛建立的那一筆', '找到就不要再送' ];
	$ok     = $sc_has( $sc_e['admin_sent'], array_merge( $create, [ '已經是要的值就不用再送' ] ) )
		&& $sc_has( $sc_e['update_post500'], $create )
		&& $sc_has( $sc_e['rest_error'], array_merge( $create, [ '已經改到就不用再送', '只是讀取的話，直接再讀一次' ] ) )
		&& $sc_has( $sc_e['rest_502'], $create )
		&& $sc_has( $row, array_merge( $create, [ '**先讀再決定。**' ] ) );
	if ( ! $ok ) {
		$sc_say( $sc_text_of( $sc_e['admin_sent'] ) . ' ／ ' . $sc_text_of( $sc_e['rest_502'] ) . ' ／ ' . $row );
	}
	return $ok;
} );
$sc_try( '[E3c] YS CART 在寫入前就停下（資料庫連線不在可以寫入商品的狀態）：照事實說這次沒有寫入、商品沒有被修改，接下一步', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$r  = $sc_e['save_unavailable'];
	$ok = $sc_is_err( $r, 'ys_mcp_yscart_write_refused' )
		&& $sc_has( $r, [ '這次沒有寫入', '商品沒有被修改', '（這次要寫的欄位：description、short_description）', 'yscart-product-get' ] )
		&& false === strpos( $sc_text_of( $r ), '沒有正常回覆' );
	if ( ! $ok ) {
		$sc_say( $sc_text_of( $r ) );
	}
	return $ok;
} );
$sc_try( '[G1] 全站頁籤（整段流程）：YS CART 回「資料庫沒有正常回覆」、重開讀回跟送出的不同 → 回 uncertain、列出不同的地方，不照成功回', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_dump, $sc_say ): bool {
	$r  = $sc_e['g_differ'];
	$ok = $sc_is_err( $r, 'ys_mcp_yscart_uncertain' ) && $sc_has( $r, [ '跟這次送出的不同：商品描述的開關', 'yscart-global-tabs-get' ] );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) );
	}
	return $ok;
} );
$sc_try( '[G2] 全站頁籤（整段流程）：YS CART 回「資料庫沒有正常回覆」、重開設定頁讀不到（read_failed）→ 寫「讀不到」，不寫成讀回不同', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_dump, $sc_say ): bool {
	$r  = $sc_e['g_unknown'];
	$ok = $sc_is_err( $r, 'ys_mcp_yscart_uncertain' ) && $sc_has( $r, [ '送出後重開設定頁也讀不到', 'YS CART 暫時讀不到頁籤設定', 'yscart-global-tabs-get' ] )
		&& false === strpos( $sc_text_of( $r ), '跟這次送出的不同' );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) );
	}
	return $ok;
} );
$sc_try( '[G3] 全站頁籤（整段流程）：送出後重開設定頁讀不到（read_failed）→ 回 uncertain、寫讀不到與下一步（先讀再比），不照成功回、不寫「不要重送」', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_dump, $sc_say ): bool {
	$r  = $sc_e['g_saved'];
	$ok = $sc_is_err( $r, 'ys_mcp_yscart_uncertain' )
		&& $sc_has( $r, [ '送出後重開設定頁讀不到', 'YS CART 暫時讀不到頁籤設定', 'yscart-global-tabs-get', '已經是要的就不用再送' ] )
		&& false === strpos( $sc_text_of( $r ), '不要重送' );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) );
	}
	return $ok;
} );
$sc_try( '[G4] 商品頁籤（整段流程）：沒有回到存檔成功頁、讀回跟送出前與這次要的都不同 → 回 uncertain、帶 YS CART 的說明，不照成功回', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_dump, $sc_say ): bool {
	$r  = $sc_e['p_third'];
	$ok = $sc_is_err( $r, 'ys_mcp_yscart_uncertain' ) && $sc_has( $r, [ '（YS CART：商品已儲存，但寫入頁籤時資料庫沒有正常回覆，已停止後面的處理。）', '跟送出前、跟這次要的都不同', 'yscart-product-tabs-get' ] );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) );
	}
	return $ok;
} );
$sc_try( '[G4b] 商品頁籤（整段流程）：YS CART 停在半路（「商品已儲存，但…」「提交結果待確認」）、讀回是送出前的或已經是要的 → 照 1.4.0 回 uncertain（停在半路、帶 YS CART 的說明與重讀工具），不回被拒、不照成功回', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_dump, $sc_say, $sc_pt_saved_but, $sc_pt_pending, $sc_pt_want ): bool {
	$ok = 'B0' !== $sc_pt_want
		&& $sc_is_err( $sc_e['p_halt_before'], 'ys_mcp_yscart_uncertain' ) && $sc_has( $sc_e['p_halt_before'], [ '（YS CART：' . $sc_pt_saved_but . '）', 'yscart-product-tabs-get', '不要直接再送' ] )
		&& $sc_is_err( $sc_e['p_halt_want'], 'ys_mcp_yscart_uncertain' ) && $sc_has( $sc_e['p_halt_want'], [ '（YS CART：' . $sc_pt_pending . '）', 'yscart-product-tabs-get', '不要直接再送' ] );
	if ( ! $ok ) {
		$sc_say( $sc_pt_want . '｜' . $sc_dump( $sc_e['p_halt_before'] ) . '｜' . $sc_dump( $sc_e['p_halt_want'] ) );
	}
	return $ok;
} );
$sc_try( '[G4c] 商品頁籤（整段流程）：沒有回到存檔成功頁、YS CART 一般拒絕（不是停在半路）→ 讀回是送出前的回 write_refused、帶 YS CART 的說明；讀回已經是要的照成功回、說明放進 warnings', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_dump, $sc_say, $sc_pt_refusal ): bool {
	$r  = $sc_e['p_refused'];
	$w  = $sc_e['p_refused_want'];
	$ws = is_array( $w ) ? implode( ' ', array_map( 'strval', (array) ( $w['warnings'] ?? [] ) ) ) : '';
	$ok = $sc_is_err( $r, 'ys_mcp_yscart_write_refused' ) && $sc_has( $r, [ '（YS CART：' . $sc_pt_refusal . '）', '還是送出前的內容' ] )
		&& is_array( $w ) && true === ( $w['updated'] ?? null ) && false !== strpos( $ws, '已經是這次送出的內容' ) && false !== strpos( $ws, $sc_pt_refusal );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) . '｜' . $sc_dump( $w ) );
	}
	return $ok;
} );
// G10、G10b：存完再檢查（YSShortcodeGuard::recheck_stored）有接上。替身在送出時讓資料表多一段跟送出的不同的純文字，
// 檢查一定會開始（開始時讀一次時間上限過濾器），純文字沒有短代碼所以回沒事、結果不變；過濾器紀錄在送出時歸零，送出前的輸入檢查不算。
$sc_try( '[G10] 全站頁籤：讀不回表單（資料庫沒有正常回覆、存檔成功、回應頁也讀不到）、資料庫沒有正常回覆＋讀回不同、存成功，送出之後都有從 global_recheck() 跑短代碼檢查；回應頁讀不到又讀回不同而回被拒的那條不檢查（對照，證明紀錄有歸零）', static function () use ( $sc_rc, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'g_unknown', 'g_saved', 'g_p2', 'g_differ', 'g_p5' ] as $k ) {
		$n = \YSTestFilters::via( (array) ( $sc_rc[ $k ] ?? [] ), 'global_recheck' );
		if ( $n < 1 ) {
			$ok = false;
			$sc_say( $k . '：送出之後從 global_recheck 進短代碼檢查 ' . $n . ' 次' );
		}
	}
	$n = \YSTestFilters::via( (array) ( $sc_rc['g_p6'] ?? [ [ 'hook' => \YSTestFilters::BUDGET, 'via' => [ 'global_recheck' ] ] ] ), 'global_recheck' );
	if ( 0 !== $n ) {
		$ok = false;
		$sc_say( 'g_p6：送出之後從 global_recheck 進短代碼檢查 ' . $n . ' 次（應該是 0）' );
	}
	return $ok;
} );
$sc_try( '[G10b] 商品頁籤：停在半路（讀回跟兩者都不同、是送出前的、已經是要的）、一般拒絕但讀回不是送出前的、一般拒絕但讀回已經是要的，送出之後都有從 recheck_product_tabs() 跑短代碼檢查；一般拒絕讀回跟兩者都不同回 uncertain；讀回還是送出前的那條不檢查（對照）', static function () use ( $sc_rc, $sc_e, $sc_is_err, $sc_has, $sc_pt_refusal, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'p_third', 'p_halt_before', 'p_halt_want', 'p_refused_other', 'p_refused_want' ] as $k ) {
		$n = \YSTestFilters::via( (array) ( $sc_rc[ $k ] ?? [] ), 'recheck_product_tabs' );
		if ( $n < 1 ) {
			$ok = false;
			$sc_say( $k . '：送出之後從 recheck_product_tabs 進短代碼檢查 ' . $n . ' 次' );
		}
	}
	$n = \YSTestFilters::via( (array) ( $sc_rc['p_refused'] ?? [ [ 'hook' => \YSTestFilters::BUDGET, 'via' => [ 'recheck_product_tabs' ] ] ] ), 'recheck_product_tabs' );
	if ( 0 !== $n ) {
		$ok = false;
		$sc_say( 'p_refused：送出之後從 recheck_product_tabs 進短代碼檢查 ' . $n . ' 次（應該是 0）' );
	}
	$o = $sc_e['p_refused_other'];
	if ( ! $sc_is_err( $o, 'ys_mcp_yscart_uncertain' ) || ! $sc_has( $o, [ '（YS CART：' . $sc_pt_refusal . '）', '跟送出前、跟這次要的都不同' ] ) ) {
		$ok = false;
		$sc_say( 'p_refused_other：' . $sc_dump( $o ) );
	}
	return $ok;
} );
$sc_try( '[G9] 全站頁籤：送出的回應頁上的表單讀不到（YSCartForm 回錯誤，例如多行文字欄位超過解析上限）時 page_unreadable() 回 false、不出錯（照一般流程走）', static function () use ( $sc_gt_page, $sc_dump, $sc_say ): bool {
	$html = str_replace( '</form>', '<textarea name="x">' . str_repeat( 'a', 5000 ) . '</textarea></form>', $sc_gt_page( '', '1', 'p' ) );
	$jit  = ini_get( 'pcre.jit' );
	$lim  = ini_get( 'pcre.backtrack_limit' );
	ini_set( 'pcre.jit', '0' );
	ini_set( 'pcre.backtrack_limit', '10' );
	try {
		$form = YSCartForm::from_html( $html, YSCartAdminSession::BASE . 'admin.php?page=ys-ec-settings&tab=product_tabs', YSCartTabTools::GLOBAL_MATCH );
		$r    = YSCartTabTools::page_unreadable(
			[
				'html'      => $html,
				'final_url' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-settings&tab=product_tabs',
			]
		);
	} catch ( \Throwable $e ) {
		$r = $e;
	} finally {
		ini_set( 'pcre.jit', (string) $jit );
		ini_set( 'pcre.backtrack_limit', (string) $lim );
	}
	$ok = isset( $form ) && $form instanceof \WP_Error && false === $r;
	if ( ! $ok ) {
		$sc_say( ( isset( $form ) ? $sc_dump( $form ) : '' ) . '｜' . ( $r instanceof \Throwable ? get_class( $r ) . '：' . $r->getMessage() : $sc_dump( $r ) ) );
	}
	return $ok;
} );

/** 這次新加的對外文字（成功時的 warnings 也算）不能有禁用詞。 */
$sc_clean = static function ( string $text ): bool {
	foreach ( [ '不確定', '無法確認', '未知', '稍後再試', '請聯絡' ] as $w ) {
		if ( false !== mb_strpos( $text, $w ) ) {
			return false;
		}
	}
	return true;
};
/** 成功結果裡的 warnings 與 warning 接成一段。 */
$sc_warn = static fn( $r ): string => is_array( $r ) ? implode( ' ', array_map( 'strval', (array) ( $r['warnings'] ?? [] ) ) ) . ' ' . (string) ( $r['warning'] ?? '' ) : '';
$sc_page_note = '送出後的回應頁讀不到頁籤設定';
$sc_try( '[G5] 全站頁籤：存成功、送出的回應頁本身讀不到全域表（3.0.5 紅字段落）、重開讀回＝送出的 → 照成功回（verified），附一句回應頁讀不到；對照：回應頁正常時不附', static function () use ( $sc_e, $sc_warn, $sc_page_note, $sc_clean, $sc_dump, $sc_say ): bool {
	$r  = $sc_e['g_p1'];
	$c  = $sc_e['g_p5'];
	$ok = is_array( $r ) && true === ( $r['updated'] ?? null ) && true === ( $r['verified'] ?? null )
		&& false !== strpos( $sc_warn( $r ), $sc_page_note ) && false !== strpos( $sc_warn( $r ), '讀不到全站頁籤設定，這一頁暫時不能編輯。' ) && $sc_clean( $sc_warn( $r ) )
		&& is_array( $c ) && true === ( $c['updated'] ?? null ) && true === ( $c['verified'] ?? null ) && false === strpos( $sc_warn( $c ), $sc_page_note );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) . ' ／ ' . $sc_dump( $c ) );
	}
	return $ok;
} );
$sc_try( '[G5b] 全站頁籤：同上，回應頁那句是以前的提示框（3.0.5 以前）→ 一樣照成功回', static function () use ( $sc_e, $sc_warn, $sc_page_note, $sc_dump, $sc_say ): bool {
	$r  = $sc_e['g_p4'];
	$ok = is_array( $r ) && true === ( $r['updated'] ?? null ) && true === ( $r['verified'] ?? null ) && false !== strpos( $sc_warn( $r ), $sc_page_note );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) );
	}
	return $ok;
} );
$sc_try( '[G6] 全站頁籤：存成功、回應頁讀不到、重開也讀不到 → 回 uncertain，不回被拒；下一步分改既有的頁籤與新增的頁籤（先看有沒有剛建立的那一個）', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_text_of, $sc_dump, $sc_say ): bool {
	$next = [ 'yscart-global-tabs-get', '改既有的頁籤，已經是要的就不用再送', '這次新增的頁籤（key: "new"），先看清單裡有沒有剛建立的那一個（同名），有就不要再用 new 送一次', '用新的 hash 再送一次' ];
	$r    = $sc_e['g_p2'];
	$ok   = $sc_is_err( $r, 'ys_mcp_yscart_uncertain' ) && $sc_has( $r, array_merge( [ '送出後重開設定頁讀不到', 'YS CART 暫時讀不到頁籤設定' ], $next ) )
		&& false === strpos( $sc_text_of( $r ), '拒絕' ) && false === strpos( $sc_text_of( $r ), '不要重送' )
		&& $sc_has( $sc_e['g_saved'], $next ) && $sc_has( $sc_e['g_unknown'], $next );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) . ' ／ ' . $sc_dump( $sc_e['g_unknown'] ) );
	}
	return $ok;
} );
$sc_try( '[G7] 全站頁籤：YS CART 回「資料庫沒有正常回覆」、回應頁讀不到、重開讀回＝送出的 → 照成功回、附讀回一致與回應頁讀不到兩句', static function () use ( $sc_e, $sc_warn, $sc_page_note, $sc_dump, $sc_say ): bool {
	$r  = $sc_e['g_p3'];
	$ok = is_array( $r ) && true === ( $r['updated'] ?? null ) && true === ( $r['verified'] ?? null )
		&& false !== strpos( $sc_warn( $r ), '跟這次送出的一致' ) && false !== strpos( $sc_warn( $r ), $sc_page_note );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) );
	}
	return $ok;
} );
$sc_try( '[G8] 全站頁籤：回應頁讀不到、沒有存檔成功的提示、重開讀回還是送出前的 → 回 write_refused（讀回不同、帶回應頁那句），不照成功回', static function () use ( $sc_e, $sc_is_err, $sc_has, $sc_dump, $sc_say ): bool {
	$r  = $sc_e['g_p6'];
	$ok = $sc_is_err( $r, 'ys_mcp_yscart_write_refused' ) && $sc_has( $r, [ '沒有儲存這次修改', '讀回的頁籤和送出的不同', '讀不到全站頁籤設定，這一頁暫時不能編輯。', 'yscart-global-tabs-get' ] );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) );
	}
	return $ok;
} );

// ═══════════════ F. 被拒時的說明：3.0.5 以前的提示框、3.0.5 起的紅字段落都認成失敗 ═══════════════

// 核心輸出（YS CART 3.0.5 線）：錯誤改成 YSAdminTextPartial tag=p tone=danger 的段落，一般頁 class 是「text-danger mb-0」、
// 重做頁是「text-danger-emphasis mb-0」，有的另帶 aria-live="assertive"；庫存衝突的那幾行另帶 data-ys-ec-stock-conflict。
// 每一頁都有、但不是這次結果的紅字：重做頁通知面板的錯誤段落（hidden）、商品編輯頁 <template> 裡的確認視窗。
$sc_f_mixed = '<div class="wrap">'
	. '<div class="ysca-notice ysca-notice--warning alert alert-warning mb-0"><span>先提醒一句。</span></div>'
	. '<p class="text-danger mb-0">這個優惠券代碼已經有其他優惠券使用，未儲存任何變更</p>'
	. '<p class="text-danger-emphasis mb-0" aria-live="assertive">購物金設定這次沒有儲存成功。</p>'
	. '<div class="ysca-notice ysca-notice--danger alert alert-danger mb-0"><span>舊版的錯誤提示框。</span></div>'
	. '<div class="notice notice-error settings-error"><p>WordPress 的錯誤提示。</p></div>'
	. '</div>';
$sc_f_only  = '<div class="wrap"><p class="text-danger mb-0">只有紅字段落、頁面上沒有提示框。</p></div>';
$sc_f_noise = '<div class="wrap">' . YSCartAdminSession::PAGE_NOISE
	. '<p class="text-danger mb-0" data-ys-ec-stock-conflict="">庫存在你編輯期間已變成 4，這次沒有套用你填的庫存，請確認後再存。</p>'
	. '<div hidden><p class="text-danger mb-0">藏在 hidden 外層裡。</p></div>'
	. '<div class="d-none"><p class="text-danger mb-0">藏在 d-none 外層裡。</p></div>'
	. '<p class="text-danger d-none mb-0">自己 d-none。</p>'
	. '<p class="text-danger hidden mb-0">自己 hidden 類別。</p>'
	. '<p class="text-danger visually-hidden">讀屏用。</p>'
	. '<p class="text-danger mb-0">   </p>'
	. '<label>名稱<span class="text-danger ms-1" aria-hidden="true">*</span></label>'
	. '<small class="text-danger">錯誤：發票平台回覆格式不對</small>'
	. '<a class="btn-soft text-danger-emphasis" href="#">刪除</a><button type="button" class="btn-soft text-danger-emphasis">刪除</button>'
	. '<span class="ysca-badge--danger bg-danger-subtle text-danger">缺貨</span>'
	. '<dl><dt>折扣</dt><dd class="text-danger-emphasis">-$100</dd></dl>'
	. '<p class="text-dangerous mb-0">不是紅字類別</p>'
	. '<template data-ys-credit-batch-notice="danger"><div class="ysca-notice ysca-notice--danger alert alert-danger mb-0" role="status" data-ys-credit-batch-message=""><span>操作完成</span></div></template>'
	. '<template id="ys-ec-row-template"><div class="modal"><div class="ysca-notice ysca-notice--danger"><span>樣板裡再包一層的提示框。</span></div></div></template>'
	. '</div>';
$sc_f = [
	'mixed'      => $sc_call( YSCartAdmin::class, 'notices', $sc_f_mixed ),
	'only'       => $sc_call( YSCartAdmin::class, 'notices', $sc_f_only ),
	'noise'      => $sc_call( YSCartAdmin::class, 'notices', $sc_f_noise ),
	'noise_line' => $sc_call( YSCartAdmin::class, 'danger_lines', $sc_f_noise . '<p class="text-danger mb-0">這次的中止說明。</p>' ),
];
$sc_try( '[F1] notices()：3.0.5 起的紅字段落（text-danger／text-danger-emphasis 的 p）算 danger，跟提示框照頁面順序一起收；頁面上只有紅字段落也收', static function () use ( $sc_f, $sc_say ): bool {
	$want = [
		[ 'tone' => 'warning', 'text' => '先提醒一句。' ],
		[ 'tone' => 'danger', 'text' => '這個優惠券代碼已經有其他優惠券使用，未儲存任何變更' ],
		[ 'tone' => 'danger', 'text' => '購物金設定這次沒有儲存成功。' ],
		[ 'tone' => 'danger', 'text' => '舊版的錯誤提示框。' ],
		[ 'tone' => 'danger', 'text' => 'WordPress 的錯誤提示。' ],
	];
	$ok   = $want === $sc_f['mixed'] && [ [ 'tone' => 'danger', 'text' => '只有紅字段落、頁面上沒有提示框。' ] ] === $sc_f['only'];
	if ( ! $ok ) {
		$sc_say( (string) json_encode( [ $sc_f['mixed'], $sc_f['only'] ], JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[F2] notices() 不收：庫存衝突那幾行、藏起來的（自己或外層 hidden、d-none，自己 visually-hidden）、<template> 裡的、空的、不是段落的紅字（必填星號、small、按鈕、徽章、dd）、不是紅字類別的', static function () use ( $sc_f, $sc_say ): bool {
	$ok = [] === $sc_f['noise'] && null === YSCartFormOps::failure( is_array( $sc_f['noise'] ) ? $sc_f['noise'] : [ [ 'tone' => 'danger', 'text' => 'x' ] ], '修改商品' );
	if ( ! $ok ) {
		$sc_say( (string) json_encode( $sc_f['noise'] instanceof \Throwable ? get_class( $sc_f['noise'] ) : $sc_f['noise'], JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );
$sc_try( '[F3] failure()：紅字段落與提示框一樣算被拒、帶 YS CART 的說明；danger_lines() 也不收 <template> 與外層藏起來的', static function () use ( $sc_f, $sc_is_err, $sc_has, $sc_text_of, $sc_say ): bool {
	$new = YSCartFormOps::failure( is_array( $sc_f['only'] ) ? $sc_f['only'] : [], '修改優惠券' );
	$old = YSCartFormOps::failure( YSCartAdmin::notices( '<div class="wrap">' . YSCartAdminSession::error_html( 'old', '舊版說明。' ) . '</div>' ), '修改優惠券' );
	$ok  = $sc_is_err( $new, 'ys_mcp_yscart_write_refused' ) && $sc_has( $new, [ '拒絕了這次修改優惠券：只有紅字段落、頁面上沒有提示框。' ] )
		&& $sc_is_err( $old, 'ys_mcp_yscart_write_refused' ) && $sc_has( $old, [ '拒絕了這次修改優惠券：舊版說明。' ] )
		&& [ '這次的中止說明。' ] === $sc_f['noise_line'];
	if ( ! $ok ) {
		$sc_say( $sc_text_of( $new ) . ' ／ ' . $sc_text_of( $old ) . ' ／ ' . (string) json_encode( $sc_f['noise_line'] instanceof \Throwable ? get_class( $sc_f['noise_line'] ) : $sc_f['noise_line'], JSON_UNESCAPED_UNICODE ) );
	}
	return $ok;
} );

/**
 * 被拒的結果要是：錯誤碼 write_refused、帶 YS CART 的說明、不帶每頁都有的紅字、不是成功的回傳。
 *
 * @param mixed  $r    工具回傳。
 * @param string $text YS CART 的說明。
 */
$sc_refused = static function ( $r, string $text ) use ( $sc_is_err, $sc_has, $sc_text_of ): bool {
	return $sc_is_err( $r, 'ys_mcp_yscart_write_refused' ) && $sc_has( $r, [ $text ] )
		&& false === strpos( $sc_text_of( $r ), '重新產生' ) && false === strpos( $sc_text_of( $r ), '通知狀態' );
};

// F4：商品修改（yscart-product-update）。YS CART 不收時同一頁重畫、不轉址。
YSCartAdminSession::$refusal = 'SKU「T-12」已經有其他商品使用，這次沒有儲存。';
$sc_f['update_old']        = $sc_run( 'refuse_old', 5, [ 'title' => '新名稱' ] );
$sc_f['update_old_posts']  = YSCartAdminSession::$posts;
$sc_f['update_v305']       = $sc_run( 'refuse_v305', 5, [ 'title' => '新名稱' ] );
$sc_f['update_v305_posts'] = YSCartAdminSession::$posts;
$sc_try( '[F4a] 商品修改被拒（3.0.5 以前，提示框）：回 write_refused、帶 YS CART 的說明', static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_f['update_old'], 'SKU「T-12」已經有其他商品使用，這次沒有儲存。' ) && 1 === $sc_f['update_old_posts'];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['update_old'] ) );
	}
	return $ok;
} );
$sc_try( '[F4b] 商品修改被拒（3.0.5，紅字段落）：回 write_refused、帶 YS CART 的說明，不拿每頁都有的紅字當說明', static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_f['update_v305'], 'SKU「T-12」已經有其他商品使用，這次沒有儲存。' ) && 1 === $sc_f['update_v305_posts'];
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['update_v305'] ) );
	}
	return $ok;
} );

// F5：商品列表動作（yscart-product-restore）：垃圾桶列表的「還原」連結；YS CART 還原失敗時在這一頁出說明，商品還在垃圾桶。
// 寫入之後的重讀要看資料庫有沒有回錯誤（1.4.8）：先放 $wpdb 替身。
$GLOBALS['wpdb'] = new \YSTestWpdb();
$sc_restore = static function ( string $core ) {
	$row = [
		'id'     => 12,
		'type'   => 'simple',
		'status' => 'trash',
		'title'  => '測試商品',
		'sku'    => 'T-12',
	];
	YSCartAdminSession::script(
		$row,
		[
			'get'  => static function ( string $url ) use ( $core ): array {
				$q = [];
				parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
				if ( 'restore' === ( $q['action'] ?? '' ) ) {
					return [
						'code'     => 200,
						'body'     => '<html><body><div class="wrap">' . ( 'old' === $core ? '' : YSCartAdminSession::PAGE_NOISE ) . YSCartAdminSession::error_html( $core, '還原失敗，資料未變更。' ) . '</div></body></html>',
						'location' => '',
					];
				}
				$link = YSCartAdminSession::BASE . 'admin.php?page=ys-ec-products&amp;status=trash&amp;action=restore&amp;id=12&amp;_wpnonce=n-restore';
				return [
					'code'     => 200,
					'body'     => '<html><body><div class="wrap"><table><tr><td>測試商品</td><td><a href="' . $link . '">還原</a></td></tr></table></div></body></html>',
					'location' => '',
				];
			},
			'post' => static fn( string $url, array $pairs ): array => [
				'code'     => 405,
				'body'     => '',
				'location' => '',
			],
		]
	);
	return YSCartProductTools::restore( [ 'product_id' => 12 ] );
};
$sc_f['restore_old']  = $sc_restore( 'old' );
$sc_f['restore_v305'] = $sc_restore( 'v305' );
$sc_try( '[F5a] 商品列表動作被拒（3.0.5 以前，提示框）：還原失敗回 write_refused、帶 YS CART 的說明', static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_f['restore_old'], '還原失敗，資料未變更。' );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['restore_old'] ) );
	}
	return $ok;
} );
$sc_try( '[F5b] 商品列表動作被拒（3.0.5，紅字段落）：還原失敗回 write_refused、帶 YS CART 的說明', static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_f['restore_v305'], '還原失敗，資料未變更。' );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['restore_v305'] ) );
	}
	return $ok;
} );

// F6～F8：後台紀錄（yscart-record-create／update／delete）。資料表用 $wpdb 替身。
$GLOBALS['wpdb']                          = new \YSTestWpdb();
$GLOBALS['wpdb']->tables['wp_ys_ec_coupons']   = [
	5 => [
		'id'             => 5,
		'code'           => 'OLD5',
		'discount_type'  => 'fixed',
		'discount_value' => '10',
		'is_active'      => 0,
	],
];
$GLOBALS['wpdb']->tables['wp_ys_ec_discounts'] = [
	7 => [
		'id'        => 7,
		'title'     => '滿千折百',
		'is_active' => 1,
	],
];
/**
 * 優惠券表單頁（YS CART 不收時同一頁重畫、值維持原樣）。
 *
 * @param string $code  代碼。
 * @param string $value 折扣值。
 * @param string $err   頁面上的說明。
 */
$sc_coupon_page = static function ( string $code, string $value, string $err = '' ): string {
	return '<html><body><div class="wrap">' . $err . '<form method="post" id="ys-ec-coupon-form" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-coupons">'
		. '<input type="hidden" name="_wpnonce" value="n-coupon">'
		. '<input type="text" name="code" value="' . $code . '">'
		. '<input type="number" name="discount_value" value="' . $value . '">'
		. '<input type="checkbox" name="is_active" value="1">'
		. '<button type="submit" name="save_coupon" value="1">儲存</button></form></div></body></html>';
};
/**
 * 優惠券頁的腳本：開頁回表單；送出回同一頁加上說明。$other＝送出的同時，別人在後台建了另一張優惠券（#6）。
 *
 * @param string $core  old｜v305。
 * @param string $code  表單上的代碼。
 * @param string $value 表單上的折扣值。
 * @param string $text  YS CART 的說明。
 * @param bool   $other 同時有別人建了一張。
 */
$sc_coupon_script = static function ( string $core, string $code, string $value, string $text, bool $other = false ) use ( $sc_coupon_page ): void {
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static fn( string $url ): array => [
				'code'     => 200,
				'body'     => $sc_coupon_page( $code, $value ),
				'location' => '',
			],
			'post' => static function ( string $url, array $pairs ) use ( $sc_coupon_page, $core, $code, $value, $text, $other ): array {
				unset( $url, $pairs );
				if ( $other ) {
					$GLOBALS['wpdb']->tables['wp_ys_ec_coupons'][6] = [
						'id'   => 6,
						'code' => 'OTHER6',
					];
				}
				return [
					'code'     => 200,
					'body'     => $sc_coupon_page( $code, $value, ( 'old' === $core ? '' : YSCartAdminSession::PAGE_NOISE ) . YSCartAdminSession::error_html( $core, $text ) ),
					'location' => '',
				];
			},
		]
	);
};
$sc_dup = '這個優惠券代碼已經有其他優惠券使用，未儲存任何變更';
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	// 被拒的同時別人建了 #6：不能把別人的那張當成這次建立的。
	$sc_coupon_script( $sc_core, '', '', $sc_dup, true );
	$sc_f[ 'create_' . $sc_core ] = $sc_call(
		YSCartRecordTools::class,
		'create',
		[
			'kind'   => 'coupon',
			'fields' => [
				'code'           => 'OLD5',
				'discount_value' => '10',
			],
		]
	);
	unset( $GLOBALS['wpdb']->tables['wp_ys_ec_coupons'][6] );
	$sc_coupon_script( $sc_core, 'OLD5', '10', '折扣值超過上限，未儲存任何變更' );
	$sc_f[ 'rupdate_' . $sc_core ] = $sc_call(
		YSCartRecordTools::class,
		'update',
		[
			'kind'     => 'coupon',
			'id'       => 5,
			'changes'  => [ 'discount_value' => '20' ],
			'expected' => [ 'discount_value' => '10' ],
		]
	);
}
$sc_try( '[F6a] 後台紀錄建立被拒（3.0.5 以前，提示框）：回 write_refused、帶 YS CART 的說明；同時別人建的那一張不算這次建立的',static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say, $sc_dup ): bool {
	$ok = $sc_refused( $sc_f['create_old'], $sc_dup );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['create_old'] ) );
	}
	return $ok;
} );
$sc_try( '[F6b] 後台紀錄建立被拒（3.0.5，紅字段落）：回 write_refused、帶 YS CART 的說明；同時別人建的那一張不算這次建立的',static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say, $sc_dup ): bool {
	$ok = $sc_refused( $sc_f['create_v305'], $sc_dup );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['create_v305'] ) );
	}
	return $ok;
} );
$sc_try( '[F7a] 後台紀錄修改被拒（3.0.5 以前，提示框）：回 write_refused、帶 YS CART 的說明', static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_f['rupdate_old'], '折扣值超過上限，未儲存任何變更' );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['rupdate_old'] ) );
	}
	return $ok;
} );
$sc_try( '[F7b] 後台紀錄修改被拒（3.0.5，紅字段落）：不回 updated、回 write_refused、帶 YS CART 的說明', static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_f['rupdate_v305'], '折扣值超過上限，未儲存任何變更' );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['rupdate_v305'] ) );
	}
	return $ok;
} );

// F8：後台紀錄的列表動作（yscart-record-delete，折扣活動走列表批次表單）：YS CART 刪除失敗時轉回列表、列表出說明。
$sc_discount_list = static function ( string $err = '' ): string {
	return '<html><body><div class="wrap">' . $err . '<form method="post" id="ys-ec-discounts-bulk" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-discounts">'
		. '<input type="hidden" name="_ys_ec_discount_bulk_nonce" value="n-bulk">'
		. '<select name="ys_ec_discount_bulk_action"><option value="">批次動作</option><option value="activate">啟用</option><option value="deactivate">停用</option><option value="delete">刪除</option></select>'
		. '<input type="checkbox" name="discount_ids[]" value="7">'
		. '<button type="submit" name="bulk_apply" value="1">套用</button></form></div></body></html>';
};
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $sc_core, $sc_discount_list ): array {
				$failed = false !== strpos( $url, 'bulk_failed=1' );
				$err    = $failed ? ( 'old' === $sc_core ? '' : YSCartAdminSession::PAGE_NOISE ) . YSCartAdminSession::error_html( $sc_core, '刪除失敗：折扣活動 #7 沒有刪除，資料維持原樣。' ) : '';
				return [
					'code'     => 200,
					'body'     => $sc_discount_list( $err ),
					'location' => '',
				];
			},
			'post' => static fn( string $url, array $pairs ): array => [
				'code'     => 302,
				'body'     => '',
				'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-discounts&bulk_action_status=delete_partial&bulk_count=0&bulk_failed=1',
			],
		]
	);
	$sc_f[ 'rdelete_' . $sc_core ] = $sc_call(
		YSCartRecordTools::class,
		'delete',
		[
			'kind' => 'discount',
			'ids'  => [ 7 ],
		]
	);
}
$sc_try( '[F8a] 後台紀錄列表動作被拒（3.0.5 以前，提示框）：刪除失敗回 write_refused、帶 YS CART 的說明', static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_f['rdelete_old'], '刪除失敗：折扣活動 #7 沒有刪除，資料維持原樣。' );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['rdelete_old'] ) );
	}
	return $ok;
} );
$sc_try( '[F8b] 後台紀錄列表動作被拒（3.0.5，紅字段落）：刪除失敗回 write_refused、帶 YS CART 的說明', static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_f['rdelete_v305'], '刪除失敗：折扣活動 #7 沒有刪除，資料維持原樣。' );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['rdelete_v305'] ) );
	}
	return $ok;
} );

// F9：設定頁（yscart-settings-update，購物金設定）：YS CART 沒存時同一頁重畫、值維持原樣；送的兩欄有一欄本來就是要的值。
$sc_credit_page = static function ( string $err = '' ): string {
	return '<html><body><div class="wrap">' . $err . '<form method="post" id="ys-ec-credit-settings-form" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-settings">'
		. '<input type="hidden" name="_ys_ec_credit_settings_nonce" value="n-credit">'
		. '<input type="number" name="credit_expire_days" value="180">'
		. '<input type="number" name="credit_expiry_reminder_days" value="7">'
		. '<button type="submit" name="save_credit_settings" value="1">儲存設定</button></form></div></body></html>';
};
$sc_credit_text = '購物金設定這次沒有儲存成功。請重新整理頁面看目前存著的設定；跟你要的不一樣，改好再儲存一次。';
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static fn( string $url ): array => [
				'code'     => 200,
				'body'     => $sc_credit_page(),
				'location' => '',
			],
			'post' => static fn( string $url, array $pairs ): array => [
				'code'     => 200,
				'body'     => $sc_credit_page( ( 'old' === $sc_core ? '' : YSCartAdminSession::PAGE_NOISE ) . YSCartAdminSession::error_html( 'old' === $sc_core ? 'old' : 'v305_kh', $sc_credit_text ) ),
				'location' => '',
			],
		]
	);
	$sc_f[ 'settings_' . $sc_core ] = $sc_setting(
		[
			'section'  => 'credit_settings',
			'changes'  => [
				'credit_expire_days'          => '365',
				'credit_expiry_reminder_days' => '7',
			],
			'expected' => [
				'credit_expire_days'          => '180',
				'credit_expiry_reminder_days' => '7',
			],
		]
	);
}
$sc_try( '[F9a] 設定頁沒存（3.0.5 以前，提示框）：回 write_refused、帶 YS CART 的說明', static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say, $sc_credit_text ): bool {
	$ok = $sc_refused( $sc_f['settings_old'], $sc_credit_text );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['settings_old'] ) );
	}
	return $ok;
} );
$sc_try( '[F9b] 設定頁沒存（3.0.5，重做頁的紅字段落）：不回 updated、回 write_refused、帶 YS CART 的說明', static function () use ( $sc_f, $sc_refused, $sc_dump, $sc_say, $sc_credit_text ): bool {
	$ok = $sc_refused( $sc_f['settings_v305'], $sc_credit_text );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_f['settings_v305'] ) );
	}
	return $ok;
} );

// ═══════════════ H. 存好後導到別的頁（PRG），那一頁自己有讀取錯誤：不算這次被拒，看事實 ═══════════════
// YS CART 存好會導到編輯頁或列表；導到的那一頁可能自己讀不到資料（例如購物金活動列表「讀不到註冊、生日等活動」）。
// 那句不是這次被拒：找得到新的那一筆、讀回一致時照成功回，那句放進 warnings。有的頁被拒時也導頁（會員生日），
// 所以導頁本身不算成功：事實沒有證明寫進去時照舊回 write_refused。
$sc_landed = 'YS CART 存好後導到的頁面上有錯誤訊息';
$GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'] = [
	3 => [
		'id'            => 3,
		'campaign_name' => '週年慶加碼',
		'campaign_type' => 'multiplier',
		'multiplier'    => '2',
		'is_active'     => 0,
	],
];
$sc_cc_read = '讀不到註冊、生日等活動，請重新整理後再確認。';
/**
 * 購物金活動的新增／編輯表單。
 *
 * @param string $name 活動名稱。
 * @param string $mult 倍率。
 */
$sc_cc_form = static function ( string $name, string $mult ): string {
	return '<html><body><div class="wrap"><form method="post" id="ys-ec-credit-campaign-form" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-campaigns">'
		. '<input type="hidden" name="_ys_ec_credit_campaign_nonce" value="n-cc">'
		. '<input type="text" name="campaign_name" value="' . $name . '">'
		. '<input type="number" name="multiplier" value="' . $mult . '">'
		. '<input type="checkbox" name="is_active" value="1">'
		. '<button type="submit" name="save_campaign" value="1">儲存</button></form></div></body></html>';
};
/**
 * 購物金活動：存檔後導回列表，列表讀不到事件規則（YSCreditCampaignAdmin 列表頁那句）。
 *
 * @param string $core   old｜v305。
 * @param bool   $saves  YS CART 真的存了（建立：新增 #4；修改：#3 的倍率改成送出的值）。
 * @param bool   $create 這次是建立（不是修改）。
 */
$sc_cc_script = static function ( string $core, bool $saves, bool $create ) use ( $sc_cc_form, $sc_cc_read ): void {
	$st = (object) [ 'mult' => '2' ];
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $st, $core, $sc_cc_form, $sc_cc_read ): array {
				if ( false !== strpos( $url, 'action=new' ) ) {
					$body = $sc_cc_form( '', '' );
				} elseif ( false !== strpos( $url, 'action=edit' ) ) {
					$body = $sc_cc_form( '週年慶加碼', $st->mult );
				} else {
					$body = '<html><body><div class="wrap">' . ( 'old' === $core ? '' : YSCartAdminSession::PAGE_NOISE ) . YSCartAdminSession::error_html( $core, $sc_cc_read ) . '<table><tr><td>週年慶加碼</td></tr></table></div></body></html>';
				}
				return [
					'code'     => 200,
					'body'     => $body,
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ) use ( $st, $saves, $create ): array {
				unset( $url );
				if ( $saves ) {
					foreach ( $pairs as [ $n, $v ] ) {
						if ( 'multiplier' === $n ) {
							$st->mult = (string) $v;
						}
					}
					$table = &$GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'];
					if ( $create ) {
						$table[4] = [
							'id'            => 4,
							'campaign_name' => '新會員加碼',
							'campaign_type' => 'multiplier',
							'multiplier'    => $st->mult,
							'is_active'     => 0,
						];
					} else {
						$table[3]['multiplier'] = $st->mult;
					}
				}
				return [
					'code'     => 302,
					'body'     => '',
					'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-campaigns',
				];
			},
		]
	);
};
$sc_land = [];
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	foreach ( [ true, false ] as $sc_saves ) {
		$sc_tag = $sc_core . ( $sc_saves ? '' : '_unsaved' );
		$sc_cc_script( $sc_core, $sc_saves, true );
		$sc_land[ 'cc_create_' . $sc_tag ] = $sc_call(
			YSCartRecordTools::class,
			'create',
			[
				'kind'   => 'credit_campaign',
				'fields' => [
					'campaign_name' => '新會員加碼',
					'multiplier'    => '3',
				],
			]
		);
		unset( $GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'][4] );
		$sc_cc_script( $sc_core, $sc_saves, false );
		$sc_land[ 'cc_update_' . $sc_tag ] = $sc_call(
			YSCartRecordTools::class,
			'update',
			[
				'kind'     => 'credit_campaign',
				'id'       => 3,
				'changes'  => [ 'multiplier' => '3' ],
				'expected' => [ 'multiplier' => '2' ],
			]
		);
		$GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'][3]['multiplier'] = '2';
	}
}

// 設定頁（購物金設定）：存好後導回同一頁（saved=1），那一頁讀不到到期提醒的排程。
$sc_cs_read = '讀不到購物金到期提醒的排程，請重新整理後再確認。';
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	foreach ( [ true, false ] as $sc_saves ) {
		$sc_st = (object) [ 'days' => '180' ];
		YSCartAdminSession::script(
			[ 'id' => 0 ],
			[
				'get'  => static function ( string $url ) use ( $sc_st, $sc_core, $sc_cs_read ): array {
					$err = false !== strpos( $url, 'saved=1' ) ? ( 'old' === $sc_core ? '' : YSCartAdminSession::PAGE_NOISE ) . YSCartAdminSession::error_html( 'old' === $sc_core ? 'old' : 'v305_kh', $sc_cs_read ) : '';
					return [
						'code'     => 200,
						'body'     => '<html><body><div class="wrap">' . $err . '<form method="post" id="ys-ec-credit-settings-form" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-settings">'
							. '<input type="hidden" name="_ys_ec_credit_settings_nonce" value="n-credit">'
							. '<input type="number" name="credit_expire_days" value="' . $sc_st->days . '">'
							. '<input type="number" name="credit_expiry_reminder_days" value="7">'
							. '<button type="submit" name="save_credit_settings" value="1">儲存設定</button></form></div></body></html>',
						'location' => '',
					];
				},
				'post' => static function ( string $url, array $pairs ) use ( $sc_st, $sc_saves ): array {
					unset( $url );
					foreach ( $pairs as [ $n, $v ] ) {
						if ( $sc_saves && 'credit_expire_days' === $n ) {
							$sc_st->days = (string) $v;
						}
					}
					return [
						'code'     => 302,
						'body'     => '',
						'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-settings&saved=1',
					];
				},
			]
		);
		$sc_land[ 'settings_' . $sc_core . ( $sc_saves ? '' : '_unsaved' ) ] = $sc_setting(
			[
				'section'  => 'credit_settings',
				'changes'  => [ 'credit_expire_days' => '365' ],
				'expected' => [ 'credit_expire_days' => '180' ],
			]
		);
	}
}

// 會員生日：YS CART 存好、被拒都導回詳情頁（提示放在導頁參數）。存好時詳情頁自己讀不到購物金紀錄；被拒時詳情頁是拒絕的原因。
$GLOBALS['wpdb']->tables['wp_ys_ec_customers'] = [
	3 => [
		'id'       => 3,
		'birthday' => null,
	],
];
$sc_mb_read = '讀不到這位會員的購物金紀錄，請重新整理後再確認。';
$sc_mb_deny = '生日不能晚於今天，未儲存任何變更。';
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	foreach ( [ true, false ] as $sc_saves ) {
		YSCartAdminSession::script(
			[ 'id' => 0 ],
			[
				'get'  => static function ( string $url ) use ( $sc_core, $sc_saves, $sc_mb_read, $sc_mb_deny ): array {
					$err = false !== strpos( $url, 'ys_ec_notice=' )
						? ( 'old' === $sc_core ? '' : YSCartAdminSession::PAGE_NOISE ) . ( $sc_saves ? '<div class="ysca-notice ysca-notice--success alert alert-success mb-0"><span>生日已更新。</span></div>' : '' )
							. YSCartAdminSession::error_html( $sc_core, $sc_saves ? $sc_mb_read : $sc_mb_deny )
						: '';
					$bday = (string) ( $GLOBALS['wpdb']->tables['wp_ys_ec_customers'][3]['birthday'] ?? '' );
					return [
						'code'     => 200,
						'body'     => '<html><body><div class="wrap">' . $err . '<form method="post" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-members&amp;action=detail&amp;id=3">'
							. '<input type="hidden" name="ys_ec_member_action" value="update_birthday">'
							. '<input type="hidden" name="customer_id" value="3">'
							. '<input type="hidden" name="_wpnonce" value="n-mb">'
							. '<input type="date" name="birthday" value="' . $bday . '">'
							. '<input type="text" name="birthday_reason" value="">'
							. '<button type="submit" name="save_birthday" value="1">儲存生日</button></form></div></body></html>',
						'location' => '',
					];
				},
				'post' => static function ( string $url, array $pairs ) use ( $sc_saves ): array {
					unset( $url );
					foreach ( $pairs as [ $n, $v ] ) {
						if ( $sc_saves && 'birthday' === $n ) {
							$GLOBALS['wpdb']->tables['wp_ys_ec_customers'][3]['birthday'] = (string) $v;
						}
					}
					return [
						'code'     => 302,
						'body'     => '',
						'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-members&action=detail&id=3&ys_ec_notice=k1',
					];
				},
			]
		);
		$sc_land[ 'birthday_' . $sc_core . ( $sc_saves ? '' : '_unsaved' ) ] = $sc_call(
			\YangSheep\MCP\Tools\YSCart\YSCartCustomerTools::class,
			'update_birthday',
			[
				'customer_id' => 3,
				'birthday'    => '1990-05-01',
				'reason'      => '會員來電更正',
			]
		);
		$GLOBALS['wpdb']->tables['wp_ys_ec_customers'][3]['birthday'] = null;
	}
}
/**
 * 導頁後的那一頁有讀取錯誤、事實證明寫進去了：照成功回，那句放進 warnings（不是被拒、沒有禁用詞）。
 *
 * @param mixed  $r    結果。
 * @param string $text 導到的那一頁上的錯誤。
 */
$sc_landed_ok = static function ( $r, string $text ) use ( $sc_warn, $sc_landed, $sc_clean ): bool {
	return is_array( $r ) && false !== strpos( $sc_warn( $r ), $sc_landed ) && false !== strpos( $sc_warn( $r ), $text ) && $sc_clean( $sc_warn( $r ) )
		&& false === strpos( $sc_warn( $r ), '通知狀態未儲存' );
};
/**
 * 購物金活動建立、導回列表（網址沒帶 id）、列表有紅字，比送出前新的 #4 名稱跟這次送的一樣：不回被拒、也不當成這次的那一筆；
 * 回 uncertain，說 #4 可能是這次建立的（也可能是別人同時建的）、叫呼叫端先讀它，不給修改提示，data 只帶 candidate。
 *
 * @param mixed  $r    結果。
 * @param string $text 導到的那一頁上的錯誤。
 */
$sc_landed_maybe = static function ( $r, string $text ) use ( $sc_is_err, $sc_has, $sc_text_of, $sc_clean ): bool {
	$t = $sc_text_of( $r );
	$d = $r instanceof \WP_Error ? (array) $r->get_error_data() : [];
	return $sc_is_err( $r, 'ys_mcp_yscart_uncertain' ) && $sc_clean( $t )
		&& $sc_has( $r, [ '（YS CART：' . $text . '）', '購物金活動 #4「新會員加碼」', '可能是這次建立的（也可能是別人同時建的）', 'yscart-admin-form-get（kind=credit_campaign，id=4）' ] )
		&& false === strpos( $t, 'yscart-promotion-update' ) && false === strpos( $t, '通知狀態' ) && false === strpos( $t, '拒絕' )
		&& 4 === ( $d['candidate'] ?? null ) && ! isset( $d['id'] );
};
$sc_try( '[H1a] 購物金活動建立：存好後導回列表（網址沒帶 id）、列表讀不到事件規則（3.0.5 以前，提示框），比送出前新的那一筆名稱相符 → 不回 write_refused；網址和頁面上都沒有這次的 ID，只說可能是那一筆、叫呼叫端先讀它，回 uncertain', static function () use ( $sc_land, $sc_landed_maybe, $sc_cc_read, $sc_dump, $sc_say ): bool {
	$r  = $sc_land['cc_create_old'];
	$ok = $sc_landed_maybe( $r, $sc_cc_read );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) );
	}
	return $ok;
} );
$sc_try( '[H1b] 購物金活動建立：同上，列表那句是紅字段落（3.0.5）→ 一樣，不拿每頁都有的紅字', static function () use ( $sc_land, $sc_landed_maybe, $sc_cc_read, $sc_dump, $sc_say ): bool {
	$r  = $sc_land['cc_create_v305'];
	$ok = $sc_landed_maybe( $r, $sc_cc_read );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) );
	}
	return $ok;
} );
$sc_try( '[H1c] 購物金活動建立：導回列表、但沒有新的那一筆 → 照舊回 write_refused（導頁本身不算成功）', static function () use ( $sc_land, $sc_refused, $sc_cc_read, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_land['cc_create_old_unsaved'], '拒絕了這次建立購物金活動：' . $sc_cc_read ) && $sc_refused( $sc_land['cc_create_v305_unsaved'], '拒絕了這次建立購物金活動：' . $sc_cc_read );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_land['cc_create_old_unsaved'] ) . ' ／ ' . $sc_dump( $sc_land['cc_create_v305_unsaved'] ) );
	}
	return $ok;
} );
$sc_try( '[H2a] 購物金活動修改：存好後導回列表、列表讀不到事件規則（提示框、紅字段落各一）→ 讀回一致，照修改成功回、那句放進 warnings', static function () use ( $sc_land, $sc_landed_ok, $sc_cc_read, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		$r  = $sc_land[ 'cc_update_' . $core ];
		$ok = $ok && $sc_landed_ok( $r, $sc_cc_read ) && true === ( $r['updated'] ?? null ) && true === ( $r['readback']['verified'] ?? null );
		if ( ! $ok ) {
			$sc_say( $core . '：' . $sc_dump( $r ) );
		}
	}
	return $ok;
} );
$sc_try( '[H2b] 購物金活動修改：導回列表、但讀回還是原本的值 → 照舊回 write_refused', static function () use ( $sc_land, $sc_refused, $sc_cc_read, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_land['cc_update_old_unsaved'], $sc_cc_read ) && $sc_refused( $sc_land['cc_update_v305_unsaved'], $sc_cc_read );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_land['cc_update_old_unsaved'] ) . ' ／ ' . $sc_dump( $sc_land['cc_update_v305_unsaved'] ) );
	}
	return $ok;
} );
$sc_try( '[H3a] 設定頁：存好後導回同一頁（saved=1）、那一頁讀不到排程（提示框、重做頁紅字段落各一）→ 讀回一致，照成功回、那句放進 warnings', static function () use ( $sc_land, $sc_landed_ok, $sc_cs_read, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		$r  = $sc_land[ 'settings_' . $core ];
		$ok = $ok && $sc_landed_ok( $r, $sc_cs_read ) && true === ( $r['updated'] ?? null ) && true === ( $r['readback']['verified'] ?? null );
		if ( ! $ok ) {
			$sc_say( $core . '：' . $sc_dump( $r ) );
		}
	}
	return $ok;
} );
$sc_try( '[H3b] 設定頁：導回同一頁、但讀回還是原本的值 → 照舊回 write_refused', static function () use ( $sc_land, $sc_refused, $sc_cs_read, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_land['settings_old_unsaved'], $sc_cs_read ) && $sc_refused( $sc_land['settings_v305_unsaved'], $sc_cs_read );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_land['settings_old_unsaved'] ) . ' ／ ' . $sc_dump( $sc_land['settings_v305_unsaved'] ) );
	}
	return $ok;
} );
$sc_try( '[H4a] 會員生日：存好後導回詳情頁、詳情頁讀不到購物金紀錄（提示框、紅字段落各一）→ 生日讀回是要的，照成功回、那句放進 warnings', static function () use ( $sc_land, $sc_landed_ok, $sc_mb_read, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		$r  = $sc_land[ 'birthday_' . $core ];
		$ok = $ok && $sc_landed_ok( $r, $sc_mb_read ) && '1990-05-01' === ( $r['birthday'] ?? null );
		if ( ! $ok ) {
			$sc_say( $core . '：' . $sc_dump( $r ) );
		}
	}
	return $ok;
} );
// H5：沒有導頁（同一頁重畫）時頁上的錯誤就是這次被拒：就算要的值本來就是現在的值（讀回會一樣），也照舊回 write_refused。
$sc_same_page = static function ( string $form_html ): void {
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static fn( string $url ): array => [
				'code'     => 200,
				'body'     => $form_html,
				'location' => '',
			],
			'post' => static fn( string $url, array $pairs ): array => [
				'code'     => 200,
				'body'     => str_replace( '<div class="wrap">', '<div class="wrap">' . YSCartAdminSession::PAGE_NOISE . YSCartAdminSession::error_html( 'v305', '這次沒有儲存，未儲存任何變更。' ), $form_html ),
				'location' => '',
			],
		]
	);
};
$sc_same_page( $sc_cc_form( '週年慶加碼', '2' ) );
$sc_land['same_record'] = $sc_call(
	YSCartRecordTools::class,
	'update',
	[
		'kind'     => 'credit_campaign',
		'id'       => 3,
		'changes'  => [ 'multiplier' => '2' ],
		'expected' => [ 'multiplier' => '2' ],
	]
);
$sc_same_page( '<html><body><div class="wrap"><form method="post" id="ys-ec-credit-settings-form" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-settings"><input type="hidden" name="_ys_ec_credit_settings_nonce" value="n-credit"><input type="number" name="credit_expire_days" value="180"><input type="number" name="credit_expiry_reminder_days" value="7"><button type="submit" name="save_credit_settings" value="1">儲存設定</button></form></div></body></html>' );
$sc_land['same_settings'] = $sc_setting(
	[
		'section'  => 'credit_settings',
		'changes'  => [ 'credit_expire_days' => '180' ],
		'expected' => [ 'credit_expire_days' => '180' ],
	]
);
$GLOBALS['wpdb']->tables['wp_ys_ec_customers'][3]['birthday'] = '1990-05-01';
$sc_same_page( '<html><body><div class="wrap"><form method="post" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-members&amp;action=detail&amp;id=3"><input type="hidden" name="customer_id" value="3"><input type="date" name="birthday" value="1990-05-01"><input type="text" name="birthday_reason" value=""><button type="submit" name="save_birthday" value="1">儲存生日</button></form></div></body></html>' );
$sc_land['same_birthday'] = $sc_call(
	\YangSheep\MCP\Tools\YSCart\YSCartCustomerTools::class,
	'update_birthday',
	[
		'customer_id' => 3,
		'birthday'    => '1990-05-01',
		'reason'      => '會員來電更正',
	]
);
$GLOBALS['wpdb']->tables['wp_ys_ec_customers'][3]['birthday'] = null;
$sc_try( '[H5] 沒有導頁（同一頁重畫）時頁上的錯誤就是這次被拒：後台紀錄修改、會員生日就算要的值本來就是現在的值，也照舊回 write_refused；設定頁要的值本來就是現在的值時不送出，說不用改（1.5.0）', static function () use ( $sc_land, $sc_refused, $sc_dump, $sc_say, $sc_is_err, $sc_has ): bool {
	$ok = $sc_is_err( $sc_land['same_settings'], 'ys_mcp_invalid_input' ) && $sc_has( $sc_land['same_settings'], [ '現在就是這個值，不用改' ] );
	if ( ! $ok ) {
		$sc_say( 'same_settings：' . $sc_dump( $sc_land['same_settings'] ) );
	}
	foreach ( [ 'same_record', 'same_birthday' ] as $k ) {
		if ( ! $sc_refused( $sc_land[ $k ], '這次沒有儲存，未儲存任何變更。' ) ) {
			$ok = false;
			$sc_say( $k . '：' . $sc_dump( $sc_land[ $k ] ) );
		}
	}
	return $ok;
} );
$sc_try( '[H4b] 會員生日：YS CART 拒絕時也導回詳情頁（說明在詳情頁）、生日沒變 → 照舊回 write_refused、帶拒絕的原因', static function () use ( $sc_land, $sc_refused, $sc_mb_deny, $sc_dump, $sc_say ): bool {
	$ok = $sc_refused( $sc_land['birthday_old_unsaved'], '拒絕了這次修改生日：' . $sc_mb_deny ) && $sc_refused( $sc_land['birthday_v305_unsaved'], '拒絕了這次修改生日：' . $sc_mb_deny );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $sc_land['birthday_old_unsaved'] ) . ' ／ ' . $sc_dump( $sc_land['birthday_v305_unsaved'] ) );
	}
	return $ok;
} );

// ═══════════════ J. 導頁後的紅字與讀回、品牌「儲存結果尚未確認」 ═══════════════
// J1：導頁、頁上有紅字、一次改多個欄位但只存進一部分 → 照讀回回成功（1.4.8）：warnings 寫出沒改到的欄位與那句紅字、verified＝false。
//   以前整個回被拒，但有的欄位真的改了（設定頁會只擋下其中一欄、其他照存）。
// J2、J3：YS CART 的品牌存完讀回對不上時同一頁重畫，印「品牌儲存結果尚未確認，請檢查資料後再重試。」（YSBrandAdmin）：
//   可能已經寫入，回 uncertain、不回被拒；下一步照新增或修改寫，新增時先找這次建立的那一筆（怎麼找見 J6～J8），免得重複建立品牌。
// J4：導頁之後讀回本身失敗（重開表單讀不到、讀資料表失敗）→ uncertain，不回被拒。
$sc_x = [];
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	// J1a：購物金活動修改，名稱與倍率一起改，YS CART 只存了倍率；導回列表，列表有紅字。
	$sc_st = (object) [
		'name' => '週年慶加碼',
		'mult' => '2',
	];
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $sc_st, $sc_core, $sc_cc_form, $sc_cc_read ): array {
				$body = false !== strpos( $url, 'action=edit' )
					? $sc_cc_form( $sc_st->name, $sc_st->mult )
					: '<html><body><div class="wrap">' . ( 'old' === $sc_core ? '' : YSCartAdminSession::PAGE_NOISE ) . YSCartAdminSession::error_html( $sc_core, $sc_cc_read ) . '<table><tr><td>週年慶加碼</td></tr></table></div></body></html>';
				return [
					'code'     => 200,
					'body'     => $body,
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ) use ( $sc_st ): array {
				unset( $url );
				foreach ( $pairs as [ $n, $v ] ) {
					if ( 'multiplier' === $n ) {
						$sc_st->mult = (string) $v;
					}
				}
				return [
					'code'     => 302,
					'body'     => '',
					'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-campaigns',
				];
			},
		]
	);
	$sc_x[ 'j1_record_' . $sc_core ] = $sc_call(
		YSCartRecordTools::class,
		'update',
		[
			'kind'     => 'credit_campaign',
			'id'       => 3,
			'changes'  => [
				'campaign_name' => '週年慶大加碼',
				'multiplier'    => '3',
			],
			'expected' => [
				'campaign_name' => '週年慶加碼',
				'multiplier'    => '2',
			],
		]
	);
	// J1b：設定頁兩個欄位一起改，YS CART 只存了到期天數；導回同一頁（saved=1），那一頁有紅字。
	$sc_st = (object) [
		'days'   => '180',
		'remind' => '7',
	];
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $sc_st, $sc_core, $sc_cs_read ): array {
				$err = false !== strpos( $url, 'saved=1' ) ? ( 'old' === $sc_core ? '' : YSCartAdminSession::PAGE_NOISE ) . YSCartAdminSession::error_html( 'old' === $sc_core ? 'old' : 'v305_kh', $sc_cs_read ) : '';
				return [
					'code'     => 200,
					'body'     => '<html><body><div class="wrap">' . $err . '<form method="post" id="ys-ec-credit-settings-form" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-settings">'
						. '<input type="hidden" name="_ys_ec_credit_settings_nonce" value="n-credit">'
						. '<input type="number" name="credit_expire_days" value="' . $sc_st->days . '">'
						. '<input type="number" name="credit_expiry_reminder_days" value="' . $sc_st->remind . '">'
						. '<button type="submit" name="save_credit_settings" value="1">儲存設定</button></form></div></body></html>',
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ) use ( $sc_st ): array {
				unset( $url );
				foreach ( $pairs as [ $n, $v ] ) {
					if ( 'credit_expire_days' === $n ) {
						$sc_st->days = (string) $v;
					}
				}
				return [
					'code'     => 302,
					'body'     => '',
					'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-settings&saved=1',
				];
			},
		]
	);
	$sc_x[ 'j1_settings_' . $sc_core ] = $sc_setting(
		[
			'section'  => 'credit_settings',
			'changes'  => [
				'credit_expire_days'          => '365',
				'credit_expiry_reminder_days' => '14',
			],
			'expected' => [
				'credit_expire_days'          => '180',
				'credit_expiry_reminder_days' => '7',
			],
		]
	);
}
$sc_try( '[J1] 導頁、頁上有紅字、一次改兩個欄位但只存進一個（後台紀錄修改、設定頁；提示框、紅字段落各一）→ 回 updated、verified＝false，warnings 只有一則：寫出沒改到的欄位與那句紅字（1.4.8）', static function () use ( $sc_x, $sc_cc_read, $sc_cs_read, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		foreach ( [ 'j1_record_' . $core => [ 'campaign_name', $sc_cc_read ], 'j1_settings_' . $core => [ 'credit_expiry_reminder_days', $sc_cs_read ] ] as $k => [ $field, $text ] ) {
			$r = $sc_x[ $k ];
			if ( ! is_array( $r ) || true !== ( $r['updated'] ?? null ) || false !== ( $r['readback']['verified'] ?? null ) || [ $field ] !== ( $r['readback']['differs'] ?? null )
				|| [ "這些欄位沒有改到，讀回還是原來的值：{$field}。（YS CART：{$text}）" ] !== ( $r['warnings'] ?? null ) ) {
				$ok = false;
				$sc_say( $k . '：' . $sc_dump( $r ) );
			}
		}
	}
	return $ok;
} );

// J2、J3：品牌。存完讀回對不上時 YS CART 同一頁重畫（不導頁），新增時表單的 brand_id 帶資料庫給的新 ID。
$GLOBALS['wpdb']->tables['wp_ys_ec_brands'] = [
	5 => [
		'id'         => 5,
		'name'       => '既有品牌',
		'slug'       => 'old-brand',
		'sort_order' => 0,
		'is_active'  => 1,
	],
];
$sc_brand_unconfirmed = '品牌儲存結果尚未確認，請檢查資料後再重試。';
/**
 * 品牌的新增／編輯表單（YSBrandAdmin::render_form）。
 *
 * @param int    $id   brand_id（0＝新增）。
 * @param string $name 品牌名稱。
 */
$sc_brand_form = static function ( int $id, string $name ): string {
	return '<form method="post" id="ys-ec-brand-form" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-brands&amp;action=' . ( $id > 0 ? 'edit&amp;id=' . $id : 'add' ) . '">'
		. '<input type="hidden" name="ys_ec_brand_nonce" value="n-brand">'
		. '<input type="hidden" name="brand_id" value="' . $id . '">'
		. '<input type="text" name="brand_name" value="' . $name . '">'
		. '<input type="text" name="brand_slug" value="">'
		. '<input type="checkbox" name="brand_is_active" value="1" checked>'
		. '<button type="submit" name="save_brand" value="1">儲存品牌</button></form>';
};
/**
 * 品牌送出一次：YS CART 存完讀回對不上，同一頁重畫、印「品牌儲存結果尚未確認」。
 *
 * @param string $core    old｜v305。
 * @param bool   $writes  資料表真的寫進去了（新增：多一筆 #6；修改：#5 的名稱改成送出的）。
 * @param int    $edit_id 0＝新增；其他＝修改這一筆。
 */
$sc_brand_script = static function ( string $core, bool $writes, int $edit_id ) use ( $sc_brand_form, $sc_brand_unconfirmed ): void {
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static fn( string $url ): array => [
				'code'     => 200,
				'body'     => '<html><body><div class="wrap">' . ( 'old' === $core ? '' : YSCartAdminSession::PAGE_NOISE ) . $sc_brand_form( $edit_id, $edit_id > 0 ? '既有品牌' : '' ) . '</div></body></html>',
				'location' => '',
			],
			'post' => static function ( string $url, array $pairs ) use ( $core, $writes, $edit_id, $sc_brand_form, $sc_brand_unconfirmed ): array {
				unset( $url );
				$name = '';
				foreach ( $pairs as [ $n, $v ] ) {
					if ( 'brand_name' === $n ) {
						$name = (string) $v;
					}
				}
				$id = $edit_id;
				if ( $writes && 0 === $edit_id ) {
					$id = 6;
					$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][6] = [
						'id'         => 6,
						'name'       => $name,
						'slug'       => 'new-brand',
						'sort_order' => 0,
						'is_active'  => 1,
					];
				} elseif ( $writes ) {
					$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][ $edit_id ]['name'] = $name;
				}
				return [
					'code'     => 200,
					'body'     => '<html><body><div class="wrap">' . ( 'old' === $core ? '' : YSCartAdminSession::PAGE_NOISE ) . YSCartAdminSession::error_html( $core, $sc_brand_unconfirmed ) . $sc_brand_form( $id, $name ) . '</div></body></html>',
					'location' => '',
				];
			},
		]
	);
};
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	foreach ( [ true, false ] as $sc_writes ) {
		$sc_brand_script( $sc_core, $sc_writes, 0 );
		$sc_x[ 'j2_' . $sc_core . ( $sc_writes ? '' : '_none' ) ] = $sc_call( YSCartRecordTools::class, 'save_brand', [ 'fields' => [ 'brand_name' => '新品牌' ] ] );
		unset( $GLOBALS['wpdb']->tables['wp_ys_ec_brands'][6] );
	}
	$sc_brand_script( $sc_core, true, 5 );
	$sc_x[ 'j3_' . $sc_core ] = $sc_call(
		YSCartRecordTools::class,
		'save_brand',
		[
			'id'       => 5,
			'fields'   => [ 'brand_name' => '新名稱' ],
			'expected' => [ 'brand_name' => '既有品牌' ],
		]
	);
	$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][5]['name'] = '既有品牌';
}
/**
 * 送出了、結果要另外核對：錯誤碼 uncertain、帶這幾段、沒有禁用詞、不說拒絕、不帶每頁都有的紅字。
 *
 * @param mixed    $r     工具回傳。
 * @param string[] $parts 要有的字句。
 */
$sc_unconfirmed = static function ( $r, array $parts ) use ( $sc_is_err, $sc_has, $sc_text_of, $sc_clean ): bool {
	$t = $sc_text_of( $r );
	return $sc_is_err( $r, 'ys_mcp_yscart_uncertain' ) && $sc_has( $r, $parts ) && $sc_clean( $t )
		&& false === strpos( $t, '拒絕' ) && false === strpos( $t, '重新產生' ) && false === strpos( $t, '通知狀態' );
};
$sc_try( '[J2] 品牌新增：YS CART 回「品牌儲存結果尚未確認」（同一頁重畫）→ 回 uncertain、不回被拒；資料表有比送出前新的那一筆時寫出 ID 與名稱、叫呼叫端先讀它、不要再建立一次，沒有時叫呼叫端先用品牌列表找', static function () use ( $sc_x, $sc_unconfirmed, $sc_brand_unconfirmed, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		$r = $sc_x[ 'j2_' . $core ];
		$n = $sc_x[ 'j2_' . $core . '_none' ];
		$d = $r instanceof \WP_Error ? (array) $r->get_error_data() : [];
		if ( ! $sc_unconfirmed( $r, [ '（YS CART：' . $sc_brand_unconfirmed . '）', '品牌 #6「新品牌」', 'yscart-admin-form-get（kind=brand，id=6）', '不要再建立一次' ] ) || 6 !== ( $d['id'] ?? null )
			|| ! $sc_unconfirmed( $n, [ '（YS CART：' . $sc_brand_unconfirmed . '）', '沒有比送出前新的品牌', 'yscart-brands-list（search 帶「新品牌」）', '不要再建立一次' ] ) || false !== strpos( $sc_dump( $n ), '#6' ) ) {
			$ok = false;
			$sc_say( $core . '：' . $sc_dump( $r ) . ' ／ ' . $sc_dump( $n ) );
		}
	}
	return $ok;
} );
$sc_try( '[J3] 品牌修改：YS CART 回「品牌儲存結果尚未確認」→ 回 uncertain、不回被拒，下一步照修改寫（先用 yscart-admin-form-get 讀這一筆比對，已經是要的就不用再送）', static function () use ( $sc_x, $sc_unconfirmed, $sc_brand_unconfirmed, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		if ( ! $sc_unconfirmed( $sc_x[ 'j3_' . $core ], [ '修改品牌 #5', '（YS CART：' . $sc_brand_unconfirmed . '）', 'yscart-admin-form-get（kind=brand，id=5）', '已經是要的就不用再送' ] ) ) {
			$ok = false;
			$sc_say( $core . '：' . $sc_dump( $sc_x[ 'j3_' . $core ] ) );
		}
	}
	return $ok;
} );

// J6～J8：品牌新增「儲存結果尚未確認」時，這次建立的是哪一筆以 YS CART 重畫的表單上的 brand_id 為準
// （YSBrandAdmin 把 create 拿到的 ID 放回表單；create 沒有寫入時是 0）。brand_id 是 0 才拿最大 ID 當線索，而且名稱要跟這次送的一樣；
// 送出前沒讀到最大 ID 時不說「比送出前新的」。確定是這次的那一筆，才叫呼叫端用 yscart-brand-save 改它。
$sc_brand_row = static fn( int $id, string $name ): array => [
	'id'         => $id,
	'name'       => $name,
	'slug'       => 'brand-' . $id,
	'sort_order' => 0,
	'is_active'  => 1,
];
/**
 * 品牌新增送出一次：YS CART 同一頁重畫、印「品牌儲存結果尚未確認」，重畫的表單上 brand_id 是 $on_post 回的 ID。
 * 跑完把品牌表放回只有 #5「既有品牌」、資料庫不再讀失敗。
 *
 * @param string   $core    old｜v305。
 * @param bool     $pre_bad 送出前讀最大 ID 時資料庫沒有正常回覆（開新增頁時恢復）。
 * @param callable $on_post 送出時：function( string $name ): int，可以改品牌表，回重畫表單上的 brand_id。
 * @param array    $fields  這次送出的欄位。
 */
$sc_brand_go = static function ( string $core, bool $pre_bad, callable $on_post, array $fields = [ 'brand_name' => '新品牌' ] ) use ( $sc_brand_form, $sc_brand_unconfirmed, $sc_brand_row, $sc_call ) {
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $core, $sc_brand_form ): array {
				unset( $url );
				$GLOBALS['wpdb']->fail_tables = [];
				return [
					'code'     => 200,
					'body'     => '<html><body><div class="wrap">' . ( 'old' === $core ? '' : YSCartAdminSession::PAGE_NOISE ) . $sc_brand_form( 0, '' ) . '</div></body></html>',
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ) use ( $core, $on_post, $sc_brand_form, $sc_brand_unconfirmed ): array {
				unset( $url );
				$name = '';
				foreach ( $pairs as [ $n, $v ] ) {
					if ( 'brand_name' === $n ) {
						$name = (string) $v;
					}
				}
				$id = (int) $on_post( $name );
				return [
					'code'     => 200,
					'body'     => '<html><body><div class="wrap">' . ( 'old' === $core ? '' : YSCartAdminSession::PAGE_NOISE ) . YSCartAdminSession::error_html( $core, $sc_brand_unconfirmed ) . $sc_brand_form( $id, $name ) . '</div></body></html>',
					'location' => '',
				];
			},
		]
	);
	$GLOBALS['wpdb']->fail_tables = $pre_bad ? [ 'wp_ys_ec_brands' ] : [];
	$r                            = $sc_call( YSCartRecordTools::class, 'save_brand', [ 'fields' => $fields ] );
	$GLOBALS['wpdb']->fail_tables = [];
	$GLOBALS['wpdb']->tables['wp_ys_ec_brands'] = [ 5 => $sc_brand_row( 5, '既有品牌' ) ];
	return $r;
};
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	// J6：送出前讀最大 ID 失敗。這次沒寫進去（表單 brand_id=0、表裡只有舊的 #5）；這次寫進去 #6（表單 brand_id=6）。
	$sc_x[ 'j6_none_' . $sc_core ]  = $sc_brand_go( $sc_core, true, static fn( string $name ): int => 0 );
	$sc_x[ 'j6_wrote_' . $sc_core ] = $sc_brand_go(
		$sc_core,
		true,
		static function ( string $name ) use ( $sc_brand_row ): int {
			$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][6] = $sc_brand_row( 6, $name );
			return 6;
		}
	);
	// J7：這次沒寫進去（brand_id=0），送出期間另一位管理員建了 #6：名稱不同、名稱剛好一樣各一。
	$sc_x[ 'j7_other_' . $sc_core ] = $sc_brand_go(
		$sc_core,
		false,
		static function ( string $name ) use ( $sc_brand_row ): int {
			$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][6] = $sc_brand_row( 6, '別人的品牌' );
			return 0;
		}
	);
	$sc_x[ 'j7_same_' . $sc_core ]  = $sc_brand_go(
		$sc_core,
		false,
		static function ( string $name ) use ( $sc_brand_row ): int {
			$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][6] = $sc_brand_row( 6, $name );
			return 0;
		}
	);
	// 這次沒有送名稱（只送代稱）：沒辦法用名稱比對，照事實說，不說可能是這次的。
	$sc_x[ 'j7_noname_' . $sc_core ] = $sc_brand_go(
		$sc_core,
		false,
		static function ( string $name ) use ( $sc_brand_row ): int {
			$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][6] = $sc_brand_row( 6, '別人的品牌' );
			return 0;
		},
		[ 'brand_slug' => 'no-name' ]
	);
	// J8：這次寫進去是 #6（表單 brand_id=6），別人接著建了 #7。
	$sc_x[ 'j8_' . $sc_core ] = $sc_brand_go(
		$sc_core,
		false,
		static function ( string $name ) use ( $sc_brand_row ): int {
			$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][6] = $sc_brand_row( 6, $name );
			$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][7] = $sc_brand_row( 7, '別人的品牌' );
			return 6;
		}
	);
}
/** 回傳的 data（不是 WP_Error 時空陣列）。 */
$sc_edata = static fn( $r ): array => $r instanceof \WP_Error ? (array) $r->get_error_data() : [];
/**
 * 確定是這次建立的那一筆（#6「新品牌」）：寫出 ID 與名稱、先讀它、不要再建立一次、欄位不對用 yscart-brand-save 改這一筆，data 帶 id；不提 $not。
 *
 * @param mixed    $r   工具回傳。
 * @param string[] $not 不能出現的字句。
 */
$sc_brand_this = static function ( $r, array $not ) use ( $sc_unconfirmed, $sc_brand_unconfirmed, $sc_edata, $sc_text_of ): bool {
	$t = $sc_text_of( $r );
	foreach ( $not as $s ) {
		if ( false !== strpos( $t, $s ) ) {
			return false;
		}
	}
	return $sc_unconfirmed( $r, [ '（YS CART：' . $sc_brand_unconfirmed . '）', '品牌 #6「新品牌」', 'yscart-admin-form-get（kind=brand，id=6）', '不要再建立一次', 'yscart-brand-save（id=6）' ] )
		&& 6 === ( $sc_edata( $r )['id'] ?? null );
};
$sc_try( '[J6] 品牌新增「儲存結果尚未確認」、送出前讀最大 ID 失敗：這次沒寫進去時不說「比送出前新的」、不指到舊的 #5，叫呼叫端先用品牌列表找；這次寫進去時照重畫表單上的 brand_id 寫 #6', static function () use ( $sc_x, $sc_unconfirmed, $sc_brand_unconfirmed, $sc_brand_this, $sc_edata, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		$n = $sc_x[ 'j6_none_' . $core ];
		$w = $sc_x[ 'j6_wrote_' . $core ];
		if ( ! $sc_unconfirmed( $n, [ '（YS CART：' . $sc_brand_unconfirmed . '）', '送出前', '沒辦法判斷', 'yscart-brands-list（search 帶「新品牌」）', '不要再建立一次' ] )
			|| false !== strpos( $sc_dump( $n ), '比送出前新的' ) || false !== strpos( $sc_dump( $n ), '#5' ) || false !== strpos( $sc_dump( $n ), 'yscart-brand-save' ) || isset( $sc_edata( $n )['id'] )
			|| ! $sc_brand_this( $w, [ '#5', '比送出前新的' ] ) ) {
			$ok = false;
			$sc_say( $core . '：' . $sc_dump( $n ) . ' ／ ' . $sc_dump( $w ) );
		}
	}
	return $ok;
} );
$sc_try( '[J7] 品牌新增「儲存結果尚未確認」、這次沒寫進去（brand_id=0）但送出期間別人建了 #6：名稱不同時不說可能是這次的、不叫呼叫端改它、data 不帶 id；名稱剛好一樣時只說可能是（也寫出可能是別人同時建的）、叫呼叫端先讀它，也不叫呼叫端改它；這次沒送名稱時照事實說沒辦法比對', static function () use ( $sc_x, $sc_unconfirmed, $sc_brand_unconfirmed, $sc_edata, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		$o = $sc_x[ 'j7_other_' . $core ];
		$s = $sc_x[ 'j7_same_' . $core ];
		if ( ! $sc_unconfirmed( $o, [ '（YS CART：' . $sc_brand_unconfirmed . '）', '品牌 #6「別人的品牌」', '名稱跟這次送的不同', 'yscart-brands-list（search 帶「新品牌」）' ] )
			|| false !== strpos( $sc_dump( $o ), '可能就是這次建立的' ) || false !== strpos( $sc_dump( $o ), 'yscart-brand-save' ) || isset( $sc_edata( $o )['id'] )
			|| ! $sc_unconfirmed( $s, [ '（YS CART：' . $sc_brand_unconfirmed . '）', '品牌 #6「新品牌」', '名稱跟這次送的一樣', '可能就是這次建立的', '也可能是別人同時建的', 'yscart-admin-form-get（kind=brand，id=6）', '不要再建立一次' ] )
			|| false !== strpos( $sc_dump( $s ), 'yscart-brand-save' ) || isset( $sc_edata( $s )['id'] ) || 6 !== ( $sc_edata( $s )['candidate'] ?? null ) ) {
			$ok = false;
			$sc_say( $core . '：' . $sc_dump( $o ) . ' ／ ' . $sc_dump( $s ) );
		}
		$q = $sc_x[ 'j7_noname_' . $core ];
		if ( ! $sc_unconfirmed( $q, [ '品牌 #6「別人的品牌」', '這次送出的欄位裡沒有名稱，沒辦法比對', 'yscart-brands-list（search 帶這次的名稱）' ] )
			|| false !== strpos( $sc_dump( $q ), '可能就是這次建立的' ) || false !== strpos( $sc_dump( $q ), '名稱跟這次送的不同' ) || false !== strpos( $sc_dump( $q ), 'yscart-brand-save' ) || [] !== $sc_edata( $q ) ) {
			$ok = false;
			$sc_say( $core . ' 沒送名稱：' . $sc_dump( $q ) );
		}
	}
	return $ok;
} );
$sc_try( '[J8] 品牌新增「儲存結果尚未確認」、這次寫進去是 #6（重畫表單上的 brand_id=6）、別人接著建了 #7：照 brand_id 寫 #6，不指到 #7', static function () use ( $sc_x, $sc_brand_this, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		if ( ! $sc_brand_this( $sc_x[ 'j8_' . $core ], [ '#7', '別人的品牌' ] ) ) {
			$ok = false;
			$sc_say( $core . '：' . $sc_dump( $sc_x[ 'j8_' . $core ] ) );
		}
	}
	return $ok;
} );

// J9：後台紀錄新增（所有種類；這裡測品牌、購物金活動、優惠券）送出前讀最大 ID 失敗、YS CART 回的網址也沒帶 id：不拿最大 ID 猜是哪一筆
// （送出期間別人也建了一筆，最大的那筆是別人的）。YS CART 說存好了（導到別的頁面、或同一頁出現成功提示，頁面上都沒有紅字）：
// 照實回「已建立，但這次沒有拿到新紀錄的編號」、下一步用列表找；導到的頁面有紅字、導回的網址帶的 id 是 0、沒有導頁也沒有成功提示：
// 沒辦法確認有沒有建立，回 uncertain。網址帶這次的 id 時照網址的 id（對照）。
$sc_nonum = [
	'brand'           => [
		'table' => 'wp_ys_ec_brands',
		'land'  => 'admin.php?page=ys-ec-brands&saved=1',
		'form'  => $sc_brand_form( 0, '' ),
		'name'  => 'brand_name',
		'title' => 'name',
		'keep'  => [ 5 => $sc_brand_row( 5, '既有品牌' ) ],
		'tool'  => 'yscart-brands-list（search 帶「這次的名稱」）',
		'edit'  => 'yscart-brand-save',
		'tests' => [ 'clean', 'red', 'same', 'url' ],
		'ided'  => static fn( int $id ): string => $sc_brand_form( $id, '這次的名稱' ),
	],
	'credit_campaign' => [
		'table' => 'wp_ys_ec_credit_campaigns',
		'land'  => 'admin.php?page=ys-ec-credit-campaigns',
		'form'  => $sc_cc_form( '', '' ),
		'name'  => 'campaign_name',
		'title' => 'campaign_name',
		'keep'  => $GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'],
		'tool'  => 'yscart-promotions-list（kind=credit_campaign，search 帶「這次的名稱」）',
		'edit'  => 'yscart-promotion-update',
		'tests' => [ 'clean', 'red', 'same', 'url', 'zero' ],
		'ided'  => static fn( int $id ): string => (string) preg_replace( '#^<html><body><div class="wrap">|</div></body></html>$#', '', str_replace( '<input type="hidden" name="_ys_ec_credit_campaign_nonce" value="n-cc">', '<input type="hidden" name="_ys_ec_credit_campaign_nonce" value="n-cc"><input type="hidden" name="campaign_id" value="' . $id . '">', $sc_cc_form( '這次的名稱', '' ) ) ),
	],
	// 優惠券：存好後不導頁，同一頁出現成功提示。
	'coupon'          => [
		'table' => 'wp_ys_ec_coupons',
		'land'  => '',
		'form'  => $sc_coupon_page( '', '' ),
		'name'  => 'code',
		'title' => 'code',
		'keep'  => $GLOBALS['wpdb']->tables['wp_ys_ec_coupons'],
		'tool'  => 'yscart-promotions-list（kind=coupon，search 帶「這次的名稱」）',
		'edit'  => 'yscart-promotion-update',
		'tests' => [ 'clean', 'same' ],
		'ided'  => null,
	],
];
$sc_nonum_red = '讀不到列表的統計資料，請重新整理後再確認。';
/**
 * 新增一筆：送出時這次的那一筆跟別人的一筆一起寫進資料表（別人的 ID 最大；zero 只有別人的那一筆）。
 * $pre_bad：送出前讀最大 ID 失敗（開新增頁時恢復）。跑完把資料表放回原樣、資料庫不再讀失敗。
 *
 * @param string $core    old｜v305。
 * @param string $kind    種類（$sc_nonum 的鍵）。
 * @param string $landing clean＝存好了（導到別的頁面、網址沒帶 id，或沒有 land 時同一頁出現成功提示），沒有紅字｜red＝導到的頁面有紅字｜
 *                        same＝不導頁、同一頁沒有提示｜url＝導回的網址帶這次的 id｜zero＝導回編輯頁、網址帶的 id 是 0（YS CART 沒有拿到新的 ID）｜
 *                        ided＝不導頁、同一頁出現成功提示，重畫的編輯表單上帶這次的 ID｜stale＝同上，但表單上帶的是送出前就有的那一筆的 ID｜
 *                        lost＝跟 clean 一樣說存好了，但這次的那一筆其實沒寫進去（只有別人的那一筆）。
 * @param bool   $pre_bad 送出前讀最大 ID 失敗。
 * @param ?string $other  別人那一筆的名稱（跟這次送的一樣＝名稱相符；null＝送出期間別人沒有建）。
 * @param string $mine    這次送的名稱。
 * @return array{0:mixed, 1:int} 工具回傳、這次的那一筆的 ID（別人的是下一個）。
 */
$sc_nonum_go = static function ( string $core, string $kind, string $landing, bool $pre_bad = true, ?string $other = '別人建的', string $mine = '這次的名稱' ) use ( $sc_nonum, $sc_nonum_red, $sc_call ): array {
	$k     = $sc_nonum[ $kind ];
	$noise = 'old' === $core ? '' : YSCartAdminSession::PAGE_NOISE;
	$new   = max( array_keys( $k['keep'] ) ) + 1;
	$sent  = (object) [ 'yes' => false ];
	$page  = static fn( string $inner ): string => '<html><body><div class="wrap">' . $noise . $inner . '</div></body></html>';
	$form  = (string) preg_replace( '#^<html><body><div class="wrap">|</div></body></html>$#', '', $k['form'] );
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $sent, $page, $form, $landing, $core, $sc_nonum_red ): array {
				unset( $url );
				$GLOBALS['wpdb']->fail_tables = [];
				return [
					'code'     => 200,
					'body'     => $sent->yes ? $page( ( 'red' === $landing ? YSCartAdminSession::error_html( $core, $sc_nonum_red ) : '' ) . ( 'zero' === $landing ? $form : '<table></table>' ) ) : $page( $form ),
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ) use ( $k, $new, $sent, $page, $form, $landing, $other ): array {
				unset( $url );
				$name = '';
				foreach ( $pairs as [ $n, $v ] ) {
					if ( $k['name'] === $n ) {
						$name = (string) $v;
					}
				}
				$sent->yes = true;
				if ( 'zero' !== $landing && 'lost' !== $landing ) {
					// YS CART 存名稱前用 sanitize_text_field() 整理（壓空白、去前後空白、< 轉義）。
					$GLOBALS['wpdb']->tables[ $k['table'] ][ $new ] = [
						'id'        => $new,
						$k['title'] => sanitize_text_field( $name ),
					];
				}
				if ( null !== $other ) {
					$GLOBALS['wpdb']->tables[ $k['table'] ][ $new + 1 ] = [
						'id'        => $new + 1,
						$k['title'] => $other,
					];
				}
				if ( 'ided' === $landing || 'stale' === $landing ) {
					return [
						'code'     => 200,
						'body'     => $page( '<div class="ysca-notice ysca-notice--success"><p>已儲存</p></div>' . ( $k['ided'] )( 'ided' === $landing ? $new : $new - 1 ) ),
						'location' => '',
					];
				}
				if ( 'same' === $landing || '' === $k['land'] ) {
					return [
						'code'     => 200,
						'body'     => $page( ( in_array( $landing, [ 'clean', 'lost' ], true ) ? '<div class="ysca-notice ysca-notice--success"><p>已儲存</p></div>' : '' ) . $form ),
						'location' => '',
					];
				}
				$land = 'zero' === $landing ? (string) preg_replace( '/&.*\z/s', '', $k['land'] ) . '&action=edit&id=0&saved=1' : $k['land'] . ( 'url' === $landing ? '&id=' . $new : '' );
				return [
					'code'     => 302,
					'body'     => '',
					'location' => YSCartAdminSession::BASE . $land,
				];
			},
		]
	);
	$GLOBALS['wpdb']->fail_tables = $pre_bad ? [ $k['table'] ] : [];
	$r                            = $sc_call( YSCartRecordTools::class, 'create', [ 'kind' => $kind, 'fields' => [ $k['name'] => $mine ] ] );
	$GLOBALS['wpdb']->fail_tables = [];
	$GLOBALS['wpdb']->tables[ $k['table'] ] = $k['keep'];
	return [ $r, $new ];
};
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	foreach ( $sc_nonum as $sc_kind => $sc_k ) {
		foreach ( $sc_k['tests'] as $sc_landing ) {
			$sc_x[ 'j9_' . $sc_landing . '_' . $sc_kind . '_' . $sc_core ] = $sc_nonum_go( $sc_core, $sc_kind, $sc_landing );
		}
	}
}
$sc_try( '[J9] 後台紀錄新增（品牌、購物金活動、優惠券；新舊兩版核心）送出前讀最大 ID 失敗、網址沒帶 id：YS CART 說存好了（導到別的頁面或成功提示、沒有紅字）時回「已建立，但這次沒有拿到新紀錄的編號」（id、record 是 null，不指到任何一筆）、下一步用列表找；導到的頁面有紅字、網址帶的 id 是 0、沒有導頁也沒有成功提示時回 uncertain；網址帶 id 時照網址的 id', static function () use ( $sc_x, $sc_nonum, $sc_nonum_red, $sc_unconfirmed, $sc_text_of, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		foreach ( $sc_nonum as $kind => $k ) {
			$bad = [];
			foreach ( $k['tests'] as $landing ) {
				[ $r, $new ] = $sc_x[ 'j9_' . $landing . '_' . $kind . '_' . $core ];
				$t           = $sc_text_of( $r );
				$d           = $sc_dump( $r );
				// 沒有送出前的最大 ID：照實說，不說「比送出前新的」。
				$other       = false === strpos( $d, '#' . ( $new + 1 ) ) && false === strpos( $d, '別人建的' ) && false === strpos( $d, '"id":' . ( $new + 1 ) )
					&& ( 'url' === $landing || ( false !== strpos( $d, '沒有送出前的最大 ID' ) && false === strpos( $d, '比送出前新的' ) ) );
				switch ( $landing ) {
					case 'clean':
						$w    = is_array( $r ) ? implode( ' ', array_map( 'strval', (array) ( $r['warnings'] ?? [] ) ) ) : '';
						$good = is_array( $r ) && true === ( $r['created'] ?? null ) && array_key_exists( 'id', $r ) && null === $r['id'] && array_key_exists( 'record', $r ) && null === $r['record']
							&& false !== strpos( $w, '已建立，但這次沒有拿到新紀錄的編號' ) && false !== strpos( $w, $k['tool'] ) && false !== strpos( $w, '不要再建立一次' )
							&& $other && false === strpos( $d, '#' . $new );
						break;
					case 'red':
						$good = $sc_unconfirmed( $r, [ '（YS CART：' . $sc_nonum_red . '）', '這次沒有拿到新紀錄的編號', '沒辦法確認有沒有建立', $k['tool'] ] ) && $other && false === strpos( $t, '已建立，' );
						break;
					case 'same':
						$good = $sc_unconfirmed( $r, [ '沒有導到別的頁面', '這次沒有拿到新紀錄的編號', '沒辦法確認有沒有建立', $k['tool'] ] ) && $other && false === strpos( $t, 'YS CART：' ) && false === strpos( $t, '已建立，' );
						break;
					case 'zero':
						$good = $sc_unconfirmed( $r, [ '網址上帶的 ID 是 0', '這次沒有拿到新紀錄的編號', '沒辦法確認有沒有建立', $k['tool'] ] ) && $other && false === strpos( $t, '已建立，' );
						break;
					default:
						$good = is_array( $r ) && true === ( $r['created'] ?? null ) && $new === ( $r['id'] ?? null ) && ! isset( $r['warnings'] );
				}
				if ( ! $good ) {
					$bad[] = $landing . '＝' . $d;
				}
			}
			if ( [] !== $bad ) {
				$ok = false;
				$sc_say( $core . ' ' . $kind . '：' . implode( ' ／ ', $bad ) );
			}
		}
	}
	return $ok;
} );

// J12：後台紀錄新增（品牌、購物金活動、優惠券；新舊兩版核心），送出前讀得到最大 ID，送出期間別人也建了一筆（ID 最大）。
// 網址和頁面上都沒有這次的 ID 時，最大的那一筆只當線索：名稱不同（d）不提它、照「已建立，但這次沒有拿到新紀錄的編號」；
// 名稱剛好一樣（s）只說可能是這次建立的（也可能是別人同時建的）、叫呼叫端先讀它，不給修改提示、不帶 id。
// 有紅字、網址帶的 id 是 0、沒有導頁也沒有成功提示時回 uncertain。對照：網址帶這次的 id、重畫的編輯表單上帶這次的 ID 時照它。
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	foreach ( $sc_nonum as $sc_kind => $sc_k ) {
		foreach ( $sc_k['tests'] as $sc_landing ) {
			$sc_x[ 'j12_' . $sc_landing . '_d_' . $sc_kind . '_' . $sc_core ] = $sc_nonum_go( $sc_core, $sc_kind, $sc_landing, false );
			if ( 'url' !== $sc_landing ) {
				$sc_x[ 'j12_' . $sc_landing . '_s_' . $sc_kind . '_' . $sc_core ] = $sc_nonum_go( $sc_core, $sc_kind, $sc_landing, false, '這次的名稱' );
			}
		}
		if ( null !== $sc_k['ided'] ) {
			$sc_x[ 'j12_ided_d_' . $sc_kind . '_' . $sc_core ]  = $sc_nonum_go( $sc_core, $sc_kind, 'ided', false );
			$sc_x[ 'j12_stale_d_' . $sc_kind . '_' . $sc_core ] = $sc_nonum_go( $sc_core, $sc_kind, 'stale', false );
		}
	}
}
$sc_try( '[J12] 後台紀錄新增（品牌、購物金活動、優惠券；新舊兩版核心）送出前讀得到最大 ID、送出期間別人也建了一筆、網址和頁面上都沒有這次的 ID：不把最大的那一筆當成這次的（不帶 id、不給修改提示）；名稱相符只說可能是、叫呼叫端先讀它（candidate），名稱不同不提它；有紅字、id=0、沒導頁沒提示回 uncertain；網址或重畫表單上帶這次的 ID 時照它，表單上是送出前就有的 ID 時不採用', static function () use ( $sc_x, $sc_nonum, $sc_nonum_red, $sc_unconfirmed, $sc_text_of, $sc_edata, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		foreach ( $sc_nonum as $kind => $k ) {
			$bad   = [];
			$cases = [];
			foreach ( $k['tests'] as $landing ) {
				$cases[] = [ $landing, 'd' ];
				if ( 'url' !== $landing ) {
					$cases[] = [ $landing, 's' ];
				}
			}
			if ( null !== $k['ided'] ) {
				$cases[] = [ 'ided', 'd' ];
				$cases[] = [ 'stale', 'd' ];
			}
			foreach ( $cases as [ $landing, $nm ] ) {
				[ $r, $new ] = $sc_x[ 'j12_' . $landing . '_' . $nm . '_' . $kind . '_' . $core ];
				$t           = $sc_text_of( $r );
				$d           = $sc_dump( $r );
				$w           = is_array( $r ) ? implode( ' ', array_map( 'strval', (array) ( $r['warnings'] ?? [] ) ) ) : '';
				$o           = '#' . ( $new + 1 );
				// 名稱相符：說可能是 #別人那筆、叫呼叫端先讀它，不給修改提示；名稱不同：完全不提那一筆。兩種都不提 #這次那筆、不帶 id。
				$maybe = [ $o . '「這次的名稱」', '可能是這次建立的（也可能是別人同時建的）', 'yscart-admin-form-get（kind=' . $kind . '，id=' . ( $new + 1 ) . '）' ];
				$clue  = 's' === $nm
					? false === strpos( $d, $k['edit'] ) && false === strpos( $d, '"id":' . ( $new + 1 ) ) && false === strpos( $d, '#' . $new . '「' )
					: false === strpos( $d, $o ) && false === strpos( $d, '別人建的' ) && false === strpos( $d, '#' . $new ) && false === strpos( $d, 'candidate' );
				switch ( $landing ) {
					case 'clean':
					case 'stale':
						// stale：表單上的 ID 不比送出前的最大 ID 大（送出前就有的那一筆），不當成這次的，跟 clean 一樣走最大 ID 線索。
						$has  = 's' === $nm ? $maybe : [ '名稱跟這次送的不同' ];
						$good = is_array( $r ) && true === ( $r['created'] ?? null ) && array_key_exists( 'id', $r ) && null === $r['id'] && array_key_exists( 'record', $r ) && null === $r['record']
							&& false !== strpos( $w, '已建立，但這次沒有拿到新紀錄的編號' ) && false !== strpos( $w, $k['tool'] ) && false !== strpos( $w, '不要再建立一次' )
							&& [] === array_filter( $has, static fn( string $s ): bool => false === strpos( $w, $s ) ) && $clue
							&& ( 's' === $nm ? $new + 1 === ( $r['candidate'] ?? null ) : true );
						break;
					case 'red':
					case 'same':
					case 'zero':
						$why  = [
							'red'  => '（YS CART：' . $sc_nonum_red . '）',
							'same' => '沒有導到別的頁面',
							'zero' => '網址上帶的 ID 是 0',
						][ $landing ];
						$good = $sc_unconfirmed( $r, array_merge( [ $why, $k['tool'] ], 's' === $nm ? $maybe : [ '這次沒有拿到新紀錄的編號', '沒辦法確認有沒有建立' ] ) ) && $clue
							&& false === strpos( $t, '已建立，' ) && ! isset( $sc_edata( $r )['id'] ) && ( 's' === $nm ? $new + 1 === ( $sc_edata( $r )['candidate'] ?? null ) : [] === $sc_edata( $r ) );
						break;
					default:
						$good = is_array( $r ) && true === ( $r['created'] ?? null ) && $new === ( $r['id'] ?? null ) && '這次的名稱' === ( $r['record'][ $k['title'] ] ?? null ) && ! isset( $r['warnings'] ) && ! isset( $r['candidate'] );
				}
				if ( ! $good ) {
					$bad[] = $landing . '/' . $nm . '＝' . $d;
				}
			}
			if ( [] !== $bad ) {
				$ok = false;
				$sc_say( $core . ' ' . $kind . '：' . implode( ' ／ ', $bad ) );
			}
		}
	}
	return $ok;
} );

// J13：YS CART 說存好了，但這次的那一筆不一定寫進去。回已建立之前要先用這次送的名稱讀資料表：讀不到這個名稱、讀資料表失敗、沒送名稱都不回已建立。
// 會員等級（3.0.2 以前）：存檔不檢查有沒有寫進去，一律在同一頁印「會員等級已儲存」。
// 品牌、優惠券（新舊兩版核心）：說存好了，資料表裡只有別人同時建的那一筆（送出前讀得到、讀不到最大 ID 各一）。
// 購物金活動（3.0.2 以前）：存檔不檢查有沒有寫進去，直接把 insert_id 放進導回網址，寫入失敗時網址上的 ID 是舊的，導到的編輯頁也是那一筆。
// 網址上的 ID 要再讀那一筆，名稱對得上才採用；對不上照沒拿到編號處理。
$sc_tier_table = 'wp_ys_ec_member_tiers';
$sc_tier_form  = '<form method="post" id="ysca-tier-form" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-member-tiers&amp;action=new">'
	. '<input type="hidden" name="_wpnonce" value="n-tier">'
	. '<input type="hidden" name="ys_ec_tier_save" value="1">'
	. '<input type="hidden" name="tier_id" value="0">'
	. '<input type="text" name="name" value="">'
	. '<input type="checkbox" name="is_active" value="1" checked>'
	. '<button type="submit" name="save" value="1">儲存</button></form>';
/**
 * 會員等級新增（3.0.2 以前的核心）：資料表本來只有 #5，送出後同一頁一律印「會員等級已儲存」。
 *
 * @param bool   $restore 開新增頁時資料庫恢復（只有送出前讀最大 ID 失敗）；false＝資料表一直讀寫失敗。
 * @param bool   $insert  送出時真的寫進去（#6）。
 * @param string $name    這次送的名稱（'' 不送）。
 * @return mixed 工具回傳。
 */
$sc_tier_go = static function ( bool $restore, bool $insert, string $name = '這次的等級' ) use ( $sc_tier_table, $sc_tier_form, $sc_call ) {
	$page                                      = static fn( string $inner ): string => '<html><body><div class="wrap">' . $inner . '</div></body></html>';
	$GLOBALS['wpdb']->tables[ $sc_tier_table ] = [
		5 => [
			'id'   => 5,
			'name' => '既有等級',
		],
	];
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $restore, $page, $sc_tier_form ): array {
				unset( $url );
				if ( $restore ) {
					$GLOBALS['wpdb']->fail_tables = [];
				}
				return [
					'code'     => 200,
					'body'     => $page( $sc_tier_form ),
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ) use ( $insert, $page, $sc_tier_form, $sc_tier_table ): array {
				unset( $url );
				$sent = '';
				foreach ( $pairs as [ $n, $v ] ) {
					if ( 'name' === $n ) {
						$sent = (string) $v;
					}
				}
				if ( $insert ) {
					$GLOBALS['wpdb']->tables[ $sc_tier_table ][6] = [
						'id'   => 6,
						'name' => $sent,
					];
				}
				return [
					'code'     => 200,
					'body'     => $page( '<div class="ysca-notice ysca-notice--success"><p>會員等級已儲存</p></div>' . $sc_tier_form ),
					'location' => '',
				];
			},
		]
	);
	$GLOBALS['wpdb']->fail_tables = [ $sc_tier_table ];
	$r                            = $sc_call( YSCartRecordTools::class, 'create', [ 'kind' => 'member_tier', 'fields' => '' !== $name ? [ 'name' => $name ] : [ 'is_active' => false ] ] );
	$GLOBALS['wpdb']->fail_tables = [];
	unset( $GLOBALS['wpdb']->tables[ $sc_tier_table ] );
	return $r;
};
/**
 * 購物金活動新增（3.0.2 以前的核心）：存好、沒存好都導回 action=edit&id=網址上的 ID&saved=1，導到的編輯頁是那一筆（表單上的 campaign_id 是那個 ID）。
 *
 * @param bool        $pre_bad 送出前讀最大 ID 失敗（開新增頁時恢復）。
 * @param int         $url_id  導回網址上的 ID（-1＝這次寫進去的那一筆）。
 * @param string|null $stored  送出時寫進去的那一筆（送出前最大 ID 的下一個）存成的名稱；null＝沒寫進去。
 * @param string      $sent    這次送的名稱（'' 不送）。
 * @return array{0:mixed, 1:int} 工具回傳、這次寫進去的話是哪個 ID。
 */
$sc_cc_url_go = static function ( bool $pre_bad, int $url_id, ?string $stored, string $sent ) use ( $sc_cc_form, $sc_call ): array {
	$table  = 'wp_ys_ec_credit_campaigns';
	$keep   = $GLOBALS['wpdb']->tables[ $table ];
	$new    = max( array_keys( $keep ) ) + 1;
	$url_id = -1 === $url_id ? $new : $url_id;
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $sc_cc_form, $table ): array {
				$GLOBALS['wpdb']->fail_tables = [];
				$q                            = [];
				parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
				$id   = (int) ( $q['id'] ?? 0 );
				$form = $sc_cc_form( (string) ( $GLOBALS['wpdb']->tables[ $table ][ $id ]['campaign_name'] ?? '' ), '2' );
				if ( $id > 0 ) {
					$form = str_replace( 'value="n-cc">', 'value="n-cc"><input type="hidden" name="campaign_id" value="' . $id . '">', $form );
				}
				return [
					'code'     => 200,
					'body'     => $form,
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ) use ( $table, $new, $stored, $url_id ): array {
				unset( $url, $pairs );
				if ( null !== $stored ) {
					$GLOBALS['wpdb']->tables[ $table ][ $new ] = [
						'id'            => $new,
						'campaign_name' => $stored,
					];
				}
				return [
					'code'     => 302,
					'body'     => '',
					'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-campaigns&action=edit&id=' . $url_id . '&saved=1',
				];
			},
		]
	);
	$GLOBALS['wpdb']->fail_tables      = $pre_bad ? [ $table ] : [];
	$r                                 = $sc_call( YSCartRecordTools::class, 'create', [ 'kind' => 'credit_campaign', 'fields' => '' !== $sent ? [ 'campaign_name' => $sent ] : [ 'multiplier' => '3' ] ] );
	$GLOBALS['wpdb']->fail_tables      = [];
	$GLOBALS['wpdb']->tables[ $table ] = $keep;
	return [ $r, $new ];
};
$sc_x['j13_tier_lost']   = $sc_tier_go( true, false );
$sc_x['j13_tier_broken'] = $sc_tier_go( false, false );
$sc_x['j13_tier_noname'] = $sc_tier_go( true, true, '' );
$sc_x['j13_tier_wrote']  = $sc_tier_go( true, true );
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	foreach ( [ 'brand', 'coupon' ] as $sc_kind ) {
		$sc_x[ 'j13_lost_known_' . $sc_kind . '_' . $sc_core ] = $sc_nonum_go( $sc_core, $sc_kind, 'lost', false );
		$sc_x[ 'j13_lost_nomax_' . $sc_kind . '_' . $sc_core ] = $sc_nonum_go( $sc_core, $sc_kind, 'lost' );
	}
	// 送的名稱跟送出前就有的 #5 一樣：只看比送出前新的那幾筆，不拿 #5 當成這次寫進去的。
	$sc_x[ 'j13_lost_dupe_brand_' . $sc_core ] = $sc_nonum_go( $sc_core, 'brand', 'lost', false, '別人建的', '既有品牌' );
}
$sc_cc_old_id                = max( array_keys( $GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'] ) );
$sc_x['j13_cc_gone']         = $sc_cc_url_go( false, $sc_cc_old_id + 7, null, '這次的活動' );
$sc_x['j13_cc_old']          = $sc_cc_url_go( true, $sc_cc_old_id, null, '這次的活動' );
$sc_x['j13_cc_old_noname']   = $sc_cc_url_go( true, $sc_cc_old_id, null, '' );
$sc_x['j13_cc_wrote']        = $sc_cc_url_go( true, -1, '這次的活動', '這次的活動' );
$sc_x['j13_cc_wrote_spaced'] = $sc_cc_url_go( true, -1, '春節 雙倍', '春節  雙倍' );
$sc_try( '[J13] YS CART 說存好了但不一定寫進去：會員等級（3.0.2 以前一律印已儲存）資料表沒寫進去、讀寫一直失敗、沒送名稱都不回已建立，回 uncertain、下一步用列表找；品牌、優惠券資料表裡只有別人的那一筆也一樣；購物金活動（3.0.2 以前）網址上的 ID 讀回名稱對不上就不採用、導到的編輯頁也不看；對照：真的寫進去照舊', static function () use ( $sc_x, $sc_nonum, $sc_cc_old_id, $sc_unconfirmed, $sc_text_of, $sc_edata, $sc_dump, $sc_say ): bool {
	$bad  = [];
	$tier = 'yscart-promotions-list（kind=member_tier，search 帶「這次的等級」）';
	$none = static fn( $r, string $t ): bool => false === strpos( $t, '已建立，' ) && false === strpos( $t, '#' ) && false === strpos( $t, '既有' ) && [] === $sc_edata( $r );
	$r    = $sc_x['j13_tier_lost'];
	if ( ! ( $sc_unconfirmed( $r, [ '回了已儲存的提示', '讀回資料表確認不了這次的會員等級有寫進去', '沒有名稱是「這次的等級」的會員等級', '這次沒有拿到新紀錄的編號', $tier ] ) && $none( $r, $sc_text_of( $r ) ) ) ) {
		$bad[] = '沒寫進去＝' . $sc_dump( $r );
	}
	$r = $sc_x['j13_tier_broken'];
	if ( ! ( $sc_unconfirmed( $r, [ '讀回資料表確認不了這次的會員等級有寫進去', '用這次的名稱讀會員等級的資料表時，資料庫也沒有正常回覆', $tier ] ) && $none( $r, $sc_text_of( $r ) ) ) ) {
		$bad[] = '讀寫一直失敗＝' . $sc_dump( $r );
	}
	$r = $sc_x['j13_tier_noname'];
	if ( ! ( $sc_unconfirmed( $r, [ '讀回資料表確認不了這次的會員等級有寫進去', '這次送出的欄位裡也沒有名稱', 'yscart-promotions-list（kind=member_tier，search 帶這次的名稱）' ] ) && $none( $r, $sc_text_of( $r ) ) ) ) {
		$bad[] = '沒送名稱＝' . $sc_dump( $r );
	}
	$r = $sc_x['j13_tier_wrote'];
	$w = is_array( $r ) ? implode( ' ', (array) ( $r['warnings'] ?? [] ) ) : '';
	if ( ! ( is_array( $r ) && true === ( $r['created'] ?? null ) && array_key_exists( 'id', $r ) && null === $r['id'] && array_key_exists( 'record', $r ) && null === $r['record'] && ! isset( $r['candidate'] )
		&& false !== strpos( $w, '已建立，但這次沒有拿到新紀錄的編號（YS CART 回了已儲存的提示）' ) && false !== strpos( $w, $tier ) && false === strpos( $w, '#' ) ) ) {
		$bad[] = '真的寫進去＝' . $sc_dump( $r );
	}
	foreach ( [ 'old', 'v305' ] as $core ) {
		foreach ( [ 'brand', 'coupon' ] as $kind ) {
			foreach ( [ 'known' => '比送出前新的' . ( 'brand' === $kind ? '品牌' : '優惠券' ) . '沒有一筆名稱是「這次的名稱」', 'nomax' => '也沒有名稱是「這次的名稱」的' . ( 'brand' === $kind ? '品牌' : '優惠券' ) ] as $pre => $says ) {
				[ $r, $new ] = $sc_x[ 'j13_lost_' . $pre . '_' . $kind . '_' . $core ];
				$d           = $sc_dump( $r );
				if ( ! ( $sc_unconfirmed( $r, [ '讀回資料表確認不了這次的', $says, '這次沒有拿到新紀錄的編號', $sc_nonum[ $kind ]['tool'] ] )
					&& false === strpos( $d, '#' . ( $new + 1 ) ) && false === strpos( $d, '別人建的' ) && false === strpos( $d, 'candidate' ) && false === strpos( $sc_text_of( $r ), '已建立，' ) ) ) {
					$bad[] = $core . ' ' . $kind . ' ' . $pre . '＝' . $d;
				}
			}
		}
	}
	foreach ( [ 'old', 'v305' ] as $core ) {
		[ $r, $new ] = $sc_x[ 'j13_lost_dupe_brand_' . $core ];
		$d           = $sc_dump( $r );
		if ( ! ( $sc_unconfirmed( $r, [ '讀回資料表確認不了這次的品牌有寫進去', '比送出前新的品牌沒有一筆名稱是「既有品牌」', 'yscart-brands-list（search 帶「既有品牌」）' ] )
			&& false === strpos( $d, '#5' ) && false === strpos( $d, '#' . ( $new + 1 ) ) && false === strpos( $sc_text_of( $r ), '已建立，' ) ) ) {
			$bad[] = $core . ' 送的名稱跟送出前就有的那一筆一樣＝' . $d;
		}
	}
	[ $r ] = $sc_x['j13_cc_gone'];
	if ( ! ( $r instanceof \WP_Error && 'ys_mcp_yscart_write_refused' === $r->get_error_code() && false !== strpos( $r->get_error_message(), 'YS CART 沒有建立購物金活動' ) ) ) {
		$bad[] = '網址上的 ID 是不存在的那一筆＝' . $sc_dump( $r );
	}
	foreach ( [ 'j13_cc_old' => [ '讀回那一筆，沒有對上這次送的名稱', 'search 帶「這次的活動」' ], 'j13_cc_old_noname' => [ '這次送出的欄位裡沒有名稱，沒辦法核對那一筆', 'search 帶這次的名稱' ] ] as $key => [ $says, $search ] ) {
		[ $r, $new ] = $sc_x[ $key ];
		$t           = $sc_text_of( $r );
		if ( ! ( $sc_unconfirmed( $r, [ 'YS CART 導回的網址上帶的 ID 是 ' . $sc_cc_old_id . '，這版 YS CART 存檔不檢查有沒有寫進去，網址上的 ID 可能是舊的', $says, '不當成這次建立的', 'yscart-promotions-list（kind=credit_campaign，' . $search . '）' ] )
			&& false === strpos( $t, '已建立，' ) && false === strpos( $t, '週年慶加碼' ) && [] === $sc_edata( $r ) ) ) {
			$bad[] = $key . '＝' . $sc_dump( $r );
		}
	}
	// 真的寫進去：網址上的 ID 讀回名稱對得上就採用；送的名稱有連續空白、YS CART 存成整理後的也算對得上（兩邊都用 sanitize_text_field 整理）。
	foreach ( [ 'j13_cc_wrote' => '這次的活動', 'j13_cc_wrote_spaced' => '春節 雙倍' ] as $key => $stored ) {
		[ $r, $new ] = $sc_x[ $key ];
		if ( ! ( is_array( $r ) && true === ( $r['created'] ?? null ) && $new === ( $r['id'] ?? null ) && $stored === ( $r['record']['campaign_name'] ?? null ) && ! isset( $r['warnings'] ) ) ) {
			$bad[] = $key . ' 真的寫進去＝' . $sc_dump( $r );
		}
	}
	if ( [] !== $bad ) {
		$sc_say( implode( ' ／ ', $bad ) );
	}
	return [] === $bad;
} );

// J16：名稱比對都先用 sanitize_text_field() 整理送的名稱（跟 YS CART 存名稱的做法一樣）。核心版本不明（照舊版），品牌新增導回列表、
// 網址和頁面上都沒有 ID、比送出前新的只有這次那一筆：送的名稱前後有空白、中間有連續空白、有 <，YS CART 存整理後的名稱，
// 照名稱相符回已建立＋candidate，列表找的名稱用整理後的；不能因為字面不同就改回待核對。新舊兩版核心各跑一次。
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	foreach ( [ 'trim' => ' 這次的名稱 ', 'gap' => '春節  雙倍', 'lt' => 'A < B' ] as $sc_key => $sc_name ) {
		$sc_x[ 'j16_' . $sc_key . '_' . $sc_core ] = $sc_nonum_go( $sc_core, 'brand', 'clean', false, null, $sc_name );
		// 品牌「儲存結果尚未確認」（重畫表單 brand_id=0）、這次那一筆用整理後的名稱存進去 #6。
		$sc_x[ 'j16_unsure_' . $sc_key . '_' . $sc_core ] = $sc_brand_go(
			$sc_core,
			false,
			static function ( string $name ) use ( $sc_brand_row ): int {
				$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][6] = $sc_brand_row( 6, sanitize_text_field( $name ) );
				return 0;
			},
			[ 'brand_name' => $sc_name ]
		);
	}
}
$sc_try( '[J16] 名稱比對先用 sanitize_text_field() 整理送的名稱：前後空白、連續空白、< 被 YS CART 整理後存進去，照名稱相符回已建立＋candidate，列表找的名稱用整理後的；「儲存結果尚未確認」那條路也一樣（新舊兩版核心）', static function () use ( $sc_x, $sc_unconfirmed, $sc_edata, $sc_dump, $sc_say ): bool {
	$bad = [];
	foreach ( [ 'old', 'v305' ] as $core ) {
		foreach ( [ 'trim' => '這次的名稱', 'gap' => '春節 雙倍', 'lt' => 'A &lt; B' ] as $key => $stored ) {
			[ $r, $new ] = $sc_x[ 'j16_' . $key . '_' . $core ];
			$w           = is_array( $r ) ? implode( ' ', (array) ( $r['warnings'] ?? [] ) ) : '';
			if ( ! ( is_array( $r ) && true === ( $r['created'] ?? null ) && array_key_exists( 'id', $r ) && null === $r['id'] && $new === ( $r['candidate'] ?? null )
				&& false !== strpos( $w, '品牌 #' . $new . '「' . $stored . '」' ) && false !== strpos( $w, 'yscart-brands-list（search 帶「' . $stored . '」）' ) ) ) {
				$bad[] = $core . ' ' . $key . '＝' . $sc_dump( $r );
			}
			$u = $sc_x[ 'j16_unsure_' . $key . '_' . $core ];
			if ( ! ( $sc_unconfirmed( $u, [ '品牌 #6「' . $stored . '」', '名稱跟這次送的一樣', 'yscart-admin-form-get（kind=brand，id=6）' ] ) && 6 === ( $sc_edata( $u )['candidate'] ?? null ) ) ) {
				$bad[] = $core . ' 儲存結果尚未確認 ' . $key . '＝' . $sc_dump( $u );
			}
		}
	}
	if ( [] !== $bad ) {
		$sc_say( implode( ' ／ ', $bad ) );
	}
	return [] === $bad;
} );

// J10：品牌新增，送出前讀得到最大 ID（#5）、送出後讀品牌表失敗。
// 一是 YS CART 回「品牌儲存結果尚未確認」、重畫的表單上 brand_id=0（這次寫進去的 #6 讀不到）；二是存好導回列表、網址沒帶 id。
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	$sc_x[ 'j10_unsure_' . $sc_core ] = $sc_brand_go(
		$sc_core,
		false,
		static function ( string $name ) use ( $sc_brand_row ): int {
			$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][6] = $sc_brand_row( 6, $name );
			$GLOBALS['wpdb']->fail_tables                  = [ 'wp_ys_ec_brands' ];
			return 0;
		}
	);
	$sc_st = (object) [ 'sent' => false ];
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $sc_st, $sc_core, $sc_brand_form ): array {
				unset( $url );
				// 開新增頁時資料庫正常；存好導回列表之後，讀品牌表開始失敗。
				$GLOBALS['wpdb']->fail_tables = $sc_st->sent ? [ 'wp_ys_ec_brands' ] : [];
				return [
					'code'     => 200,
					'body'     => '<html><body><div class="wrap">' . ( 'old' === $sc_core ? '' : YSCartAdminSession::PAGE_NOISE ) . ( $sc_st->sent ? '<table></table>' : $sc_brand_form( 0, '' ) ) . '</div></body></html>',
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ) use ( $sc_st, $sc_brand_row ): array {
				unset( $url, $pairs );
				$sc_st->sent                                   = true;
				$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][6] = $sc_brand_row( 6, '新品牌' );
				return [
					'code'     => 302,
					'body'     => '',
					'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-brands&saved=1',
				];
			},
		]
	);
	$sc_x[ 'j10_landed_' . $sc_core ]             = $sc_call( YSCartRecordTools::class, 'save_brand', [ 'fields' => [ 'brand_name' => '新品牌' ] ] );
	$GLOBALS['wpdb']->fail_tables                 = [];
	$GLOBALS['wpdb']->tables['wp_ys_ec_brands'] = [ 5 => $sc_brand_row( 5, '既有品牌' ) ];
}
$sc_try( '[J10] 品牌新增，送出前讀得到最大 ID、送出後讀品牌表失敗（YS CART 回儲存結果尚未確認、存好導回列表各一；新舊兩版核心）→ 回 uncertain、寫出是送出後讀失敗、下一步用品牌列表找，不指到任何一筆', static function () use ( $sc_x, $sc_unconfirmed, $sc_brand_unconfirmed, $sc_edata, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		$u = $sc_x[ 'j10_unsure_' . $core ];
		$l = $sc_x[ 'j10_landed_' . $core ];
		$n = static fn( $r ): bool => false === strpos( $sc_dump( $r ), '#5' ) && false === strpos( $sc_dump( $r ), '#6' ) && [] === $sc_edata( $r );
		if ( ! $sc_unconfirmed( $u, [ '（YS CART：' . $sc_brand_unconfirmed . '）', '送出後讀品牌的資料表找新的那一筆時，資料庫沒有正常回覆', 'yscart-brands-list（search 帶「新品牌」）', '不要再建立一次' ] ) || ! $n( $u )
			|| ! $sc_unconfirmed( $l, [ '這次建立品牌已經送出', '讀品牌的資料表找新的那一筆時，資料庫沒有正常回覆', 'yscart-brands-list（search 帶「新品牌」）', '不要再建立一次' ] ) || ! $n( $l ) || false !== strpos( $sc_dump( $l ), 'YS CART：' ) ) {
			$ok = false;
			$sc_say( $core . '：' . $sc_dump( $u ) . ' ／ ' . $sc_dump( $l ) );
		}
	}
	return $ok;
} );

// J11：購物金活動新增，YS CART 3.0.2 存檔結果不明：不導頁、同一頁重畫，印 warning 語氣的「未能確認儲存，可能已寫入」，
// 重畫的表單上 campaign_id 是這次拿到的 ID（沒寫進去是 0）。送出期間別人也建了一筆（比送出前新、ID 最大）。
// 對照：存好導回編輯頁（網址帶這次的 id），那一頁有一句不是在說可能已寫入的 warning：照舊回建立成功。
$sc_cc_unsure = '未能確認儲存，可能已寫入。請先檢視活動，勿重複提交。';
$sc_cc_keep   = $GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'];
$sc_cc_new    = max( array_keys( $sc_cc_keep ) ) + 1;
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	foreach ( [ 'wrote', 'none', 'saved' ] as $sc_case ) {
		YSCartAdminSession::script(
			[ 'id' => 0 ],
			[
				'get'  => static function ( string $url ) use ( $sc_core, $sc_cc_form ): array {
					$noise = 'old' === $sc_core ? '' : YSCartAdminSession::PAGE_NOISE;
					$note  = false !== strpos( $url, 'saved=1' ) ? '<div class="ysca-notice ysca-notice--warning alert alert-warning mb-0"><span>這個活動目前沒有套用任何溫層。</span></div>' : '';
					return [
						'code'     => 200,
						'body'     => str_replace( '<div class="wrap">', '<div class="wrap">' . $noise . $note, $sc_cc_form( '', '' ) ),
						'location' => '',
					];
				},
				'post' => static function ( string $url, array $pairs ) use ( $sc_core, $sc_case, $sc_cc_form, $sc_cc_unsure, $sc_cc_new ): array {
					unset( $url );
					$name = '';
					foreach ( $pairs as [ $n, $v ] ) {
						if ( 'campaign_name' === $n ) {
							$name = (string) $v;
						}
					}
					$table = &$GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'];
					if ( 'none' !== $sc_case ) {
						$table[ $sc_cc_new ] = [
							'id'            => $sc_cc_new,
							'campaign_name' => $name,
							'is_active'     => 0,
						];
					}
					if ( 'saved' === $sc_case ) {
						return [
							'code'     => 302,
							'body'     => '',
							'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-campaigns&action=edit&id=' . $sc_cc_new . '&saved=1',
						];
					}
					$table[ $sc_cc_new + 1 ] = [
						'id'            => $sc_cc_new + 1,
						'campaign_name' => '別人建的',
						'is_active'     => 0,
					];
					$noise = 'old' === $sc_core ? '' : YSCartAdminSession::PAGE_NOISE;
					$warn  = '<div class="ysca-notice ysca-notice--warning alert alert-warning mb-0"><span>' . $sc_cc_unsure . '</span></div>';
					$form  = str_replace(
						'<input type="hidden" name="_ys_ec_credit_campaign_nonce" value="n-cc">',
						'<input type="hidden" name="_ys_ec_credit_campaign_nonce" value="n-cc"><input type="hidden" name="campaign_id" value="' . ( 'wrote' === $sc_case ? $sc_cc_new : 0 ) . '">',
						$sc_cc_form( $name, '3' )
					);
					return [
						'code'     => 200,
						'body'     => str_replace( '<div class="wrap">', '<div class="wrap">' . $noise . $warn, $form ),
						'location' => '',
					];
				},
			]
		);
		$sc_x[ 'j11_' . $sc_case . '_' . $sc_core ] = $sc_call(
			YSCartRecordTools::class,
			'create',
			[
				'kind'   => 'credit_campaign',
				'fields' => [
					'campaign_name' => '這次的活動',
					'multiplier'    => '3',
				],
			]
		);
		$GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'] = $sc_cc_keep;
	}
}
$sc_try( '[J11] 購物金活動新增，YS CART 3.0.2 回 warning 語氣的「未能確認儲存，可能已寫入」（同一頁重畫；新舊兩版核心）→ 不回建立成功、回 uncertain；重畫的表單上有這次的 campaign_id 就寫那一筆、叫呼叫端先讀它，不指到別人同時建的那一筆；表單上是 0 時照名稱比對、不說是這次的；存好導回、頁上只有一般的 warning 時照舊回建立成功', static function () use ( $sc_x, $sc_unconfirmed, $sc_cc_unsure, $sc_cc_new, $sc_edata, $sc_dump, $sc_say ): bool {
	$ok = true;
	foreach ( [ 'old', 'v305' ] as $core ) {
		$w = $sc_x[ 'j11_wrote_' . $core ];
		$z = $sc_x[ 'j11_none_' . $core ];
		$o = '#' . ( $sc_cc_new + 1 );
		if ( ! $sc_unconfirmed( $w, [ '（YS CART：' . $sc_cc_unsure . '）', '購物金活動 #' . $sc_cc_new . '「這次的活動」', 'yscart-admin-form-get（kind=credit_campaign，id=' . $sc_cc_new . '）', '不要再建立一次', 'yscart-promotion-update（id=' . $sc_cc_new . '）' ] )
			|| $sc_cc_new !== ( $sc_edata( $w )['id'] ?? null ) || false !== strpos( $sc_dump( $w ), $o ) || false !== strpos( $sc_dump( $w ), '別人建的' )
			|| ! $sc_unconfirmed( $z, [ '（YS CART：' . $sc_cc_unsure . '）', '購物金活動 ' . $o . '「別人建的」', '名稱跟這次送的不同', 'yscart-promotions-list（kind=credit_campaign，search 帶「這次的活動」）', '不要再建立一次' ] )
			|| false !== strpos( $sc_dump( $z ), '可能就是這次建立的' ) || false !== strpos( $sc_dump( $z ), 'yscart-promotion-update' ) || isset( $sc_edata( $z )['id'] ) ) {
			$ok = false;
			$sc_say( $core . '：' . $sc_dump( $w ) . ' ／ ' . $sc_dump( $z ) );
		}
		$s = $sc_x[ 'j11_saved_' . $core ];
		if ( ! is_array( $s ) || true !== ( $s['created'] ?? null ) || $sc_cc_new !== ( $s['id'] ?? null ) || isset( $s['warnings'] ) ) {
			$ok = false;
			$sc_say( $core . ' 存好導回、頁上有一般的 warning：' . $sc_dump( $s ) );
		}
	}
	return $ok;
} );

// J18、J19（1.4.1）：YS CART 3.0.5 正式版把「未能確認儲存，可能已寫入」改寫成紅字段落「寫入時資料庫沒有正常回覆。…」。
// 這句要當成可能已經寫入（先找這次建立的那一筆），不能當成被拒（呼叫端看到被拒會再建立一次）。
$sc_cc_305 = '寫入時資料庫沒有正常回覆。請到活動列表看活動現在的內容：已經是你要的就不用再做；不是的話，改好再儲存或再刪除一次。';
foreach ( [ 'wrote', 'none' ] as $sc_case ) {
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $sc_cc_form ): array {
				unset( $url );
				return [
					'code'     => 200,
					'body'     => str_replace( '<div class="wrap">', '<div class="wrap">' . YSCartAdminSession::PAGE_NOISE, $sc_cc_form( '', '' ) ),
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ) use ( $sc_case, $sc_cc_form, $sc_cc_305, $sc_cc_new ): array {
				unset( $url );
				$name = '';
				foreach ( $pairs as [ $n, $v ] ) {
					if ( 'campaign_name' === $n ) {
						$name = (string) $v;
					}
				}
				$table = &$GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'];
				if ( 'wrote' === $sc_case ) {
					$table[ $sc_cc_new ] = [
						'id'            => $sc_cc_new,
						'campaign_name' => $name,
						'is_active'     => 0,
					];
				}
				$red  = '<p class="text-danger mb-0">' . $sc_cc_305 . '</p>';
				$form = str_replace(
					'<input type="hidden" name="_ys_ec_credit_campaign_nonce" value="n-cc">',
					'<input type="hidden" name="_ys_ec_credit_campaign_nonce" value="n-cc"><input type="hidden" name="campaign_id" value="' . ( 'wrote' === $sc_case ? $sc_cc_new : 0 ) . '">',
					$sc_cc_form( $name, '3' )
				);
				return [
					'code'     => 200,
					'body'     => str_replace( '<div class="wrap">', '<div class="wrap">' . YSCartAdminSession::PAGE_NOISE . $red, $form ),
					'location' => '',
				];
			},
		]
	);
	$sc_x[ 'j16_' . $sc_case ] = $sc_call(
		YSCartRecordTools::class,
		'create',
		[
			'kind'   => 'credit_campaign',
			'fields' => [
				'campaign_name' => '這次的活動',
				'multiplier'    => '3',
			],
		]
	);
	$GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'] = $sc_cc_keep;
}
$sc_try( '[J18] 購物金活動新增，YS CART 3.0.5 回紅字段落「寫入時資料庫沒有正常回覆」→ 回 uncertain、不回被拒；重畫的表單上有這次的 campaign_id 就寫那一筆、叫呼叫端先讀它；這次沒寫進去時不帶 id、不叫呼叫端改哪一筆，都叫呼叫端不要再建立一次', static function () use ( $sc_x, $sc_unconfirmed, $sc_cc_305, $sc_cc_new, $sc_edata, $sc_dump, $sc_say ): bool {
	$w = $sc_x['j16_wrote'];
	$z = $sc_x['j16_none'];
	$ok = $sc_unconfirmed( $w, [ '（YS CART：' . $sc_cc_305 . '）', '購物金活動 #' . $sc_cc_new . '「這次的活動」', 'yscart-admin-form-get（kind=credit_campaign，id=' . $sc_cc_new . '）', '不要再建立一次' ] )
		&& $sc_cc_new === ( $sc_edata( $w )['id'] ?? null )
		&& $sc_unconfirmed( $z, [ '（YS CART：' . $sc_cc_305 . '）', '不要再建立一次' ] )
		&& ! isset( $sc_edata( $z )['id'] ) && false === strpos( $sc_dump( $z ), 'yscart-promotion-update' );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $w ) . ' ／ ' . $sc_dump( $z ) );
	}
	return $ok;
} );
$sc_try( '[J19] 3.0.5 的「資料庫沒有正常回覆」各句（加價購、購物金事件規則、會員等級、折扣活動、分類、商品、優惠券與折扣活動刪除停在半路）都算可能已經寫入；同一句明說這次沒有變更、沒有建立、沒有送出的不算；以前的說法照舊', static function () use ( $sc_say ): bool {
	$yes = [
		'寫入時資料庫沒有正常回覆。請到活動列表看活動現在的內容：已經是你要的就不用再做；不是的話，改好再儲存或再刪除一次。',
		'儲存時資料庫沒有正常回覆。請重新整理頁面看這條規則現在的內容：已經是你要的就不用再存；不是的話，改好再儲存。',
		'儲存等級時資料庫沒有正常回覆。請到等級列表看這個等級：已經是你要的就不用再存；不是的話，打開它改好再儲存。',
		'儲存時資料庫沒有正常回覆。請到折扣活動列表看這個活動與它的規則：已經是你要的就不用再存；不是的話，再改一次。',
		'寫入分類資料時資料庫沒有正常回覆，已停止處理。請到分類列表看這個分類現在的內容；跟你要的不一樣，再操作一次。',
		'寫入商品資料時資料庫沒有正常回覆，已停止處理。',
		'刪除優惠券 #12 時資料庫沒有正常回覆，已停止處理。請重新整理頁面看它還在不在；',
		'刪除下一個活動時資料庫沒有正常回覆，已停止處理。請重新整理頁面看它還在不在；',
		'未能確認儲存，可能已寫入。請先檢視活動，勿重複提交。',
		'品牌儲存結果尚未確認，請檢查資料後再重試。',
	];
	$no  = [
		'取得訂閱處理權時資料庫沒有正常回覆，這次沒有變更。請重新整理頁面再操作。',
		'取得訂閱處理權時資料庫沒有正常回覆，這次沒有建立訂單。請重新整理頁面再操作。',
		'讀取這筆訂單的優惠資料時資料庫沒有正常回覆，這次沒有送出付款。請重新整理頁面，再付款一次。',
		'活動不存在，未建立替代活動。',
		'儲存失敗，請保留草稿並檢查活動。',
	];
	$bad = [];
	foreach ( $yes as $t ) {
		if ( ! YSCartFormOps::is_uncertain_text( $t ) ) {
			$bad[] = '應算：' . $t;
		}
		$f = YSCartFormOps::failure( [ [ 'tone' => 'danger', 'text' => $t ] ], '建立' );
		if ( ! $f instanceof \WP_Error || 'ys_mcp_yscart_uncertain' !== $f->get_error_code() ) {
			$bad[] = 'failure() 沒回 uncertain：' . $t;
		}
	}
	foreach ( $no as $t ) {
		if ( YSCartFormOps::is_uncertain_text( $t ) ) {
			$bad[] = '不應算：' . $t;
		}
	}
	if ( [] !== $bad ) {
		$sc_say( implode( ' ／ ', $bad ) );
	}
	return [] === $bad;
} );

// J4：導頁之後讀回本身失敗。
foreach ( [ 'red', 'plain' ] as $sc_page ) {
	// J4a：購物金活動修改，存好導回列表；重開編輯頁讀不到表單。
	$sc_st = (object) [ 'edit_gets' => 0 ];
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $sc_st, $sc_page, $sc_cc_form, $sc_cc_read ): array {
				if ( false !== strpos( $url, 'action=edit' ) ) {
					++$sc_st->edit_gets;
					$body = 1 === $sc_st->edit_gets ? $sc_cc_form( '週年慶加碼', '2' ) : '<html><body><div class="wrap"><p>頁面暫時打不開。</p></div></body></html>';
				} else {
					$body = '<html><body><div class="wrap">' . ( 'red' === $sc_page ? YSCartAdminSession::PAGE_NOISE . YSCartAdminSession::error_html( 'v305', $sc_cc_read ) : '' ) . '<table><tr><td>週年慶加碼</td></tr></table></div></body></html>';
				}
				return [
					'code'     => 200,
					'body'     => $body,
					'location' => '',
				];
			},
			'post' => static fn( string $url, array $pairs ): array => [
				'code'     => 302,
				'body'     => '',
				'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-campaigns',
			],
		]
	);
	$sc_x[ 'j4_record_' . $sc_page ] = $sc_call(
		YSCartRecordTools::class,
		'update',
		[
			'kind'     => 'credit_campaign',
			'id'       => 3,
			'changes'  => [ 'multiplier' => '3' ],
			'expected' => [ 'multiplier' => '2' ],
		]
	);
	// J4b：設定頁存好導回 saved=1；重開設定頁讀不到表單。
	$sc_st = (object) [ 'posted' => false ];
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $sc_st, $sc_page, $sc_cs_read ): array {
				$form = '<form method="post" id="ys-ec-credit-settings-form" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-settings"><input type="hidden" name="_ys_ec_credit_settings_nonce" value="n-credit"><input type="number" name="credit_expire_days" value="180"><input type="number" name="credit_expiry_reminder_days" value="7"><button type="submit" name="save_credit_settings" value="1">儲存設定</button></form>';
				if ( false !== strpos( $url, 'saved=1' ) ) {
					$body = ( 'red' === $sc_page ? YSCartAdminSession::PAGE_NOISE . YSCartAdminSession::error_html( 'v305_kh', $sc_cs_read ) : '' ) . $form;
				} else {
					$body = $sc_st->posted ? '<p>頁面暫時打不開。</p>' : $form;
				}
				return [
					'code'     => 200,
					'body'     => '<html><body><div class="wrap">' . $body . '</div></body></html>',
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ) use ( $sc_st ): array {
				unset( $url, $pairs );
				$sc_st->posted = true;
				return [
					'code'     => 302,
					'body'     => '',
					'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-settings&saved=1',
				];
			},
		]
	);
	$sc_x[ 'j4_settings_' . $sc_page ] = $sc_setting(
		[
			'section'  => 'credit_settings',
			'changes'  => [ 'credit_expire_days' => '365' ],
			'expected' => [ 'credit_expire_days' => '180' ],
		]
	);
	// J4c：會員生日存好導回詳情頁；讀會員資料表失敗。
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $sc_page, $sc_mb_read ): array {
				$err = false !== strpos( $url, 'ys_ec_notice=' ) && 'red' === $sc_page ? YSCartAdminSession::PAGE_NOISE . YSCartAdminSession::error_html( 'v305', $sc_mb_read ) : '';
				return [
					'code'     => 200,
					'body'     => '<html><body><div class="wrap">' . $err . '<form method="post" action="' . YSCartAdminSession::BASE . 'admin.php?page=ys-ec-members&amp;action=detail&amp;id=3">'
						. '<input type="hidden" name="customer_id" value="3"><input type="hidden" name="_wpnonce" value="n-mb">'
						. '<input type="date" name="birthday" value=""><input type="text" name="birthday_reason" value="">'
						. '<button type="submit" name="save_birthday" value="1">儲存生日</button></form></div></body></html>',
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ): array {
				unset( $url, $pairs );
				$GLOBALS['wpdb']->fail_tables = [ 'wp_ys_ec_customers' ];
				return [
					'code'     => 302,
					'body'     => '',
					'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-members&action=detail&id=3&ys_ec_notice=k1',
				];
			},
		]
	);
	$sc_x[ 'j4_birthday_' . $sc_page ] = $sc_call(
		\YangSheep\MCP\Tools\YSCart\YSCartCustomerTools::class,
		'update_birthday',
		[
			'customer_id' => 3,
			'birthday'    => '1990-05-01',
			'reason'      => '會員來電更正',
		]
	);
	$GLOBALS['wpdb']->fail_tables = [];
	// J4d：購物金活動建立，存好導回列表（網址沒有 id）；讀活動資料表找新的那一筆時失敗。
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static function ( string $url ) use ( $sc_page, $sc_cc_form, $sc_cc_read ): array {
				$body = false !== strpos( $url, 'action=new' )
					? $sc_cc_form( '', '' )
					: '<html><body><div class="wrap">' . ( 'red' === $sc_page ? YSCartAdminSession::PAGE_NOISE . YSCartAdminSession::error_html( 'v305', $sc_cc_read ) : '' ) . '<table><tr><td>週年慶加碼</td></tr></table></div></body></html>';
				return [
					'code'     => 200,
					'body'     => $body,
					'location' => '',
				];
			},
			'post' => static function ( string $url, array $pairs ): array {
				unset( $url, $pairs );
				$GLOBALS['wpdb']->fail_tables = [ 'wp_ys_ec_credit_campaigns' ];
				return [
					'code'     => 302,
					'body'     => '',
					'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-credit-campaigns',
				];
			},
		]
	);
	$sc_x[ 'j4_create_' . $sc_page ] = $sc_call(
		YSCartRecordTools::class,
		'create',
		[
			'kind'   => 'credit_campaign',
			'fields' => [
				'campaign_name' => '新會員加碼',
				'multiplier'    => '3',
			],
		]
	);
	$GLOBALS['wpdb']->fail_tables = [];
}
$sc_try( '[J4] 導頁之後讀回本身失敗（重開表單讀不到、讀資料表失敗；導到的頁面有紅字、沒有紅字各一）→ 回 uncertain、不回被拒；有紅字就一起給，下一步照各工具的讀取工具寫', static function () use ( $sc_x, $sc_unconfirmed, $sc_cc_read, $sc_cs_read, $sc_mb_read, $sc_dump, $sc_say ): bool {
	$want = [
		'j4_record_'   => [ $sc_cc_read, [ '修改購物金活動 #3', '讀回失敗', 'yscart-admin-form-get（kind=credit_campaign，id=3）', '已經是要的就不用再送' ] ],
		'j4_settings_' => [ $sc_cs_read, [ '讀回失敗', 'yscart-settings-get（section=credit_settings）', '已經是要的就不用再送' ] ],
		'j4_birthday_' => [ $sc_mb_read, [ '修改會員 #3 的生日', '讀回失敗', 'yscart-customer-get（customer_id=3）', '已經是要的就不用再送' ] ],
		'j4_create_'   => [ $sc_cc_read, [ '建立購物金活動', '讀回失敗', 'yscart-promotions-list（kind=credit_campaign，search 帶「新會員加碼」）', '不要再建立一次' ] ],
	];
	$ok = true;
	foreach ( $want as $k => [ $red, $parts ] ) {
		$r = $sc_x[ $k . 'red' ];
		$p = $sc_x[ $k . 'plain' ];
		if ( ! $sc_unconfirmed( $r, array_merge( $parts, [ '（YS CART：' . $red . '）' ] ) ) || ! $sc_unconfirmed( $p, $parts ) || false !== strpos( $sc_dump( $p ), 'YS CART：' ) ) {
			$ok = false;
			$sc_say( $k . '：' . $sc_dump( $r ) . ' ／ ' . $sc_dump( $p ) );
		}
	}
	return $ok;
} );
// J5：空表（還沒有任何品牌）時 MAX(id) 是 NULL、資料庫沒有回錯誤：照 0 算，不當成讀資料表失敗。
foreach ( [ true, false ] as $sc_writes ) {
	$GLOBALS['wpdb']->tables['wp_ys_ec_brands'] = [];
	YSCartAdminSession::script(
		[ 'id' => 0 ],
		[
			'get'  => static fn( string $url ): array => [
				'code'     => 200,
				'body'     => '<html><body><div class="wrap">' . ( false !== strpos( $url, 'action=add' ) ? $sc_brand_form( 0, '' ) : '<table></table>' ) . '</div></body></html>',
				'location' => '',
			],
			'post' => static function ( string $url, array $pairs ) use ( $sc_writes ): array {
				unset( $url, $pairs );
				if ( $sc_writes ) {
					$GLOBALS['wpdb']->tables['wp_ys_ec_brands'][1] = [
						'id'         => 1,
						'name'       => '第一個品牌',
						'slug'       => 'first-brand',
						'sort_order' => 0,
						'is_active'  => 1,
					];
				}
				return [
					'code'     => 302,
					'body'     => '',
					'location' => YSCartAdminSession::BASE . 'admin.php?page=ys-ec-brands' . ( $sc_writes ? '&saved=1' : '' ),
				];
			},
		]
	);
	$sc_x[ 'j5_' . ( $sc_writes ? 'saved' : 'none' ) ] = $sc_call( YSCartRecordTools::class, 'save_brand', [ 'fields' => [ 'brand_name' => '第一個品牌' ] ] );
}
$sc_try( '[J5] 空表時建立品牌（MAX(id) 是 NULL、資料庫沒有回錯誤）：照 0 算，不當成讀資料表失敗。建好了（導回列表、網址沒帶 id）回已建立、沒拿到編號，#1 名稱相符只當可能是這次的（candidate，不帶 id）；沒建回 write_refused', static function () use ( $sc_x, $sc_is_err, $sc_dump, $sc_say ): bool {
	$r  = $sc_x['j5_saved'];
	$n  = $sc_x['j5_none'];
	$w  = is_array( $r ) ? implode( ' ', array_map( 'strval', (array) ( $r['warnings'] ?? [] ) ) ) : '';
	$ok = is_array( $r ) && true === ( $r['created'] ?? null ) && array_key_exists( 'id', $r ) && null === $r['id'] && 1 === ( $r['candidate'] ?? null )
		&& false !== strpos( $w, '可能是這次建立的' ) && false !== strpos( $w, 'yscart-admin-form-get（kind=brand，id=1）' ) && false === strpos( $w, 'yscart-brand-save' )
		&& $sc_is_err( $n, 'ys_mcp_yscart_write_refused' );
	if ( ! $ok ) {
		$sc_say( $sc_dump( $r ) . ' ／ ' . $sc_dump( $n ) );
	}
	return $ok;
} );

// J14：核心 3.0.2 起購物金活動存檔會檢查有沒有寫進去，導回網址上的 ID 就是這次的那一筆，不再讀回核對名稱
// （YS CART 存名稱時會整理空白，跟送的不一定一字不差；送出後別人馬上改了名稱也一樣）。定義核心版本之後收不回來，這一格要放在最後。
define( 'YS_ECOMMERCE_VERSION', '3.0.2' );
$GLOBALS['wpdb']->tables['wp_ys_ec_credit_campaigns'] = $sc_cc_keep;
$sc_x['j14_cc_wrote_spaced'] = $sc_cc_url_go( true, -1, '春節 雙倍', '春節  雙倍' );
$sc_x['j14_cc_renamed']      = $sc_cc_url_go( true, -1, '別人改過的名稱', '這次的活動' );
$sc_try( '[J14] 核心 3.0.2 的購物金活動新增：導回網址上帶這次的 ID、存成的名稱空白跟送的不同、或讀回時已經被別人改名 → 照網址的 ID 回建立成功，不讀回核對名稱、不加名稱的警告', static function () use ( $sc_x, $sc_dump, $sc_say ): bool {
	$bad = [];
	foreach ( [ 'j14_cc_wrote_spaced' => '春節 雙倍', 'j14_cc_renamed' => '別人改過的名稱' ] as $key => $stored ) {
		[ $r, $new ] = $sc_x[ $key ];
		if ( ! ( is_array( $r ) && true === ( $r['created'] ?? null ) && $new === ( $r['id'] ?? null ) && $stored === ( $r['record']['campaign_name'] ?? null ) && ! isset( $r['warnings'] ) ) ) {
			$bad[] = $key . '＝' . $sc_dump( $r );
		}
	}
	if ( [] !== $bad ) {
		$sc_say( implode( ' ／ ', $bad ) );
	}
	return [] === $bad;
} );
// J15（接在 J14 後面，核心版本是 3.0.2）：核心 3.0.2 起存好才導回 saved=1。導回網址是 saved=1（不帶 id）、送出前讀得到最大 ID、
// 比送出前新的剛好一筆時，那一筆只能是這次的，照它回建立成功、帶 id，不比名稱（YS CART 存名稱前會整理）；存的名稱跟送的整理後還是不同時 warnings 寫出存的名稱。
// 任一條件不成立照舊：新的兩筆以上（別人也建了，名稱不同、相同各一）、送出前讀最大 ID 失敗、沒導頁（優惠券同一頁成功提示）、
// 導回網址沒有 saved=1（購物金活動列表）、網址帶 id=0。saved=1 是 YS CART 確認寫進去，不再用名稱讀資料表擋已建立（送出前讀最大 ID 失敗那格）。
// 送的名稱有連續空白、前後空白、< 時，YS CART 存整理後的名稱。新舊兩版核心各跑一次。
foreach ( [ 'old', 'v305' ] as $sc_core ) {
	foreach ( $sc_nonum as $sc_kind => $sc_k ) {
		$GLOBALS['wpdb']->tables[ $sc_k['table'] ] = $sc_k['keep'];
	}
	$sc_x[ 'j15_one_' . $sc_core ]     = $sc_nonum_go( $sc_core, 'brand', 'clean', false, null );
	$sc_x[ 'j15_two_d_' . $sc_core ]   = $sc_nonum_go( $sc_core, 'brand', 'clean', false );
	$sc_x[ 'j15_two_s_' . $sc_core ]   = $sc_nonum_go( $sc_core, 'brand', 'clean', false, '這次的名稱' );
	$sc_x[ 'j15_nomax_' . $sc_core ]   = $sc_nonum_go( $sc_core, 'brand', 'clean', true, null );
	$sc_x[ 'j15_coupon_' . $sc_core ]  = $sc_nonum_go( $sc_core, 'coupon', 'clean', false, null );
	$sc_x[ 'j15_cc_list_' . $sc_core ] = $sc_nonum_go( $sc_core, 'credit_campaign', 'clean', false, null );
	$sc_x[ 'j15_cc_zero_' . $sc_core ] = $sc_nonum_go( $sc_core, 'credit_campaign', 'zero', false, '這次的名稱' );
	$sc_x[ 'j15_lost_' . $sc_core ]       = $sc_nonum_go( $sc_core, 'brand', 'lost', false );
	$sc_x[ 'j15_lost_nomax_' . $sc_core ] = $sc_nonum_go( $sc_core, 'brand', 'lost', true );
	$sc_x[ 'j15_gap_' . $sc_core ]         = $sc_nonum_go( $sc_core, 'brand', 'clean', false, null, '春節  雙倍' );
	$sc_x[ 'j15_gap_nomax_' . $sc_core ]   = $sc_nonum_go( $sc_core, 'brand', 'clean', true, null, '春節  雙倍' );
	$sc_x[ 'j15_lt_' . $sc_core ]         = $sc_nonum_go( $sc_core, 'brand', 'clean', false, null, 'A < B' );
	$sc_x[ 'j15_trim_' . $sc_core ]       = $sc_nonum_go( $sc_core, 'brand', 'clean', false, null, ' 這次的名稱 ' );
}
$sc_try( '[J15] 核心 3.0.2 的新增：導回 saved=1、送出前讀得到最大 ID、比送出前新的剛好一筆 → 那一筆就是這次的，回建立成功帶 id，不比名稱、存的名稱跟送的整理後還是不同時才寫出來；新的兩筆以上、送出前讀最大 ID 失敗、沒導頁、沒有 saved=1、網址 id=0 時照舊不帶 id，saved=1 時不因讀不到名稱改回待核對（新舊兩版核心）', static function () use ( $sc_x, $sc_text_of, $sc_dump, $sc_say ): bool {
	$bad     = [];
	$no_id   = static fn( $r ): bool => is_array( $r ) && true === ( $r['created'] ?? null ) && array_key_exists( 'id', $r ) && null === $r['id'] && array_key_exists( 'record', $r ) && null === $r['record'];
	foreach ( [ 'old', 'v305' ] as $core ) {
		[ $r, $new ] = $sc_x[ 'j15_one_' . $core ];
		if ( ! ( is_array( $r ) && true === ( $r['created'] ?? null ) && $new === ( $r['id'] ?? null ) && '這次的名稱' === ( $r['record']['name'] ?? null ) && ! isset( $r['warnings'] ) && ! isset( $r['candidate'] ) ) ) {
			$bad[] = $core . ' 剛好一筆＝' . $sc_dump( $r );
		}
		[ $r, $new ] = $sc_x[ 'j15_two_d_' . $core ];
		if ( ! ( $no_id( $r ) && ! isset( $r['candidate'] ) ) ) {
			$bad[] = $core . ' 兩筆、名稱不同＝' . $sc_dump( $r );
		}
		[ $r, $new ] = $sc_x[ 'j15_two_s_' . $core ];
		if ( ! ( $no_id( $r ) && $new + 1 === ( $r['candidate'] ?? null ) ) ) {
			$bad[] = $core . ' 兩筆、名稱相同＝' . $sc_dump( $r );
		}
		[ $r, $new ] = $sc_x[ 'j15_nomax_' . $core ];
		if ( ! ( $no_id( $r ) && ! isset( $r['candidate'] ) && false === strpos( $sc_dump( $r ), '#' . $new ) ) ) {
			$bad[] = $core . ' 送出前讀最大 ID 失敗＝' . $sc_dump( $r );
		}
		foreach ( [ 'coupon' => '沒導頁', 'cc_list' => '沒有 saved=1' ] as $key => $what ) {
			[ $r, $new ] = $sc_x[ 'j15_' . $key . '_' . $core ];
			if ( ! ( $no_id( $r ) && $new === ( $r['candidate'] ?? null ) ) ) {
				$bad[] = $core . ' ' . $what . '＝' . $sc_dump( $r );
			}
		}
		[ $r, $new ] = $sc_x[ 'j15_cc_zero_' . $core ];
		if ( ! ( $r instanceof \WP_Error && 'ys_mcp_yscart_uncertain' === $r->get_error_code() && false !== strpos( $sc_text_of( $r ), '網址上帶的 ID 是 0' ) && ! isset( ( (array) $r->get_error_data() )['id'] ) ) ) {
			$bad[] = $core . ' 網址 id=0＝' . $sc_dump( $r );
		}
		// 剛好一筆、存的名稱跟送的字面不同：照那一筆帶 id。整理後還是不同（別人那一筆）warnings 只有一行，寫出存的名稱；
		// 整理後就相同（連續空白、< 轉義、前後空白）不寫。
		foreach ( [ 'lost' => [ 1, '別人建的' ], 'gap' => [ 0, '春節 雙倍' ], 'lt' => [ 0, 'A &lt; B' ], 'trim' => [ 0, '這次的名稱' ] ] as $key => [ $plus, $stored ] ) {
			[ $r, $new ] = $sc_x[ 'j15_' . $key . '_' . $core ];
			$says        = is_array( $r ) && ( 'lost' === $key ? [ 'YS CART 存的名稱是『' . $stored . '』' ] === ( $r['warnings'] ?? null ) : ! isset( $r['warnings'] ) );
			if ( ! ( is_array( $r ) && true === ( $r['created'] ?? null ) && $new + $plus === ( $r['id'] ?? null ) && $stored === ( $r['record']['name'] ?? null ) && ! isset( $r['candidate'] ) && $says ) ) {
				$bad[] = $core . ' 剛好一筆、名稱 ' . $key . '＝' . $sc_dump( $r );
			}
		}
		// saved=1、送出前讀最大 ID 失敗：照「已建立，但沒拿到編號」，讀不到這次的名稱也不改回待核對；列表找的名稱用整理後的。
		foreach ( [ 'lost_nomax' => 'search 帶「這次的名稱」', 'gap_nomax' => 'search 帶「春節 雙倍」' ] as $key => $search ) {
			[ $r, $new ] = $sc_x[ 'j15_' . $key . '_' . $core ];
			$w           = is_array( $r ) ? implode( ' ', (array) ( $r['warnings'] ?? [] ) ) : '';
			if ( ! ( $no_id( $r ) && ! isset( $r['candidate'] ) && false !== strpos( $w, '已建立，但這次沒有拿到新紀錄的編號' ) && false !== strpos( $w, 'yscart-brands-list（' . $search . '）' ) && false === strpos( $w, '再送一次' ) ) ) {
				$bad[] = $core . ' ' . $key . '＝' . $sc_dump( $r );
			}
		}
	}
	if ( [] !== $bad ) {
		$sc_say( implode( ' ／ ', $bad ) );
	}
	return [] === $bad;
} );
unset( $GLOBALS['wpdb'] );

if ( is_file( $sc_errlog ) ) {
	unlink( $sc_errlog );
}

echo "\n" . $sc_pass . ' PASS／' . $sc_fail . " FAIL\n";
exit( $sc_fail > 0 ? 1 : 0 );
