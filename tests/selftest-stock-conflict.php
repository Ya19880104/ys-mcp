<?php
/**
 * 商品存檔時「庫存這次沒有套用」的自我測試（不載入 WordPress；用替身模擬 YS CART 後台）
 *
 * 用法：php tests/selftest-stock-conflict.php（PHP 8.1 以上，要有 dom、mbstring）
 *
 * YS CART 3.0.5 起，後台商品存檔改成條件式寫入庫存：開表單之後庫存被訂單或其他人改過，就不蓋掉、其他欄位照存，
 * 轉址帶 ys_ec_stock_conflict，編輯頁出帶 data-ys-ec-stock-conflict 的紅字。這裡用替身後台（tests/fixtures/stock-conflict-fakes.php）
 * 跑 yscart-product-update 的 manage_stock：
 * A. 有衝突：不算失敗、只送一次；其他欄位已存，回「庫存沒有套用、現在是多少、下一步怎麼做」，讀回不把庫存當成不一致。
 * B. 沒有衝突：照常寫入，回傳跟以前一樣（沒有 stock）。
 * C. 舊版（3.0.2.1 以前，沒有這個機制）：回傳跟以前一樣；庫存讀回不一致照舊回報。
 * D. 純函式：紅字段落解析（不算提示、不算失敗）、判斷條件、下一步的寫法。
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

use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\MCP\Tools\YSCart\YSCartAdmin;
use YangSheep\MCP\Tools\YSCart\YSCartAdminSession;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartFormOps;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;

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
$sc_try( '[A1d] message 說其他欄位已存、現在的庫存；next_step 是用最新的值重送停止管理庫存', static function () use ( $sc_a1 ): bool {
	$s = is_array( $sc_a1 ) ? ( $sc_a1['stock'] ?? [] ) : [];
	return false !== strpos( (string) ( $s['message'] ?? '' ), '其他欄位已存' )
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
$sc_try( '[A2] 開始管理庫存、開表單後有人先設了 7：不算失敗、現在 7、next_step 用 product-stock-update 以 7 為準重送', static function () use ( $sc_a2, $sc_say, $sc_dump ): bool {
	$s  = is_array( $sc_a2 ) ? ( $sc_a2['stock'] ?? [] ) : [];
	$ok = is_array( $sc_a2 ) && 1 === YSCartAdminSession::$posts && 7 === YSCartAdminSession::$row['stock_qty']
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
$sc_try( '[D7] 只有紅字段落也算訊號', static function () use ( $sc_want, $sc_red ): bool {
	$s = YSCartProductTools::stock_unapplied( $sc_want, [], $sc_red, 4 );
	return is_array( $s ) && 2 === count( $s['yscart_notes'] );
} );
$sc_try( '[D8] 有訊號但現在剛好就是要設的值：不回', static function () use ( $sc_want ): bool {
	return null === YSCartProductTools::stock_unapplied( $sc_want, [ 'ys_ec_stock_conflict' => 'changed' ], '', -1 );
} );
$sc_try( '[D9] 只有規格的代碼：不算商品庫存的訊號', static function () use ( $sc_want ): bool {
	return null === YSCartProductTools::stock_unapplied( $sc_want, [ 'ys_ec_variant_stock_conflict' => '31', 'ys_ec_variant_stock_unapplied' => '31:9' ], '', 4 );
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
$sc_try( '[D12] 讀不到現在的庫存：仍回沒有套用，下一步先重讀', static function () use ( $sc_want ): bool {
	$s = YSCartProductTools::stock_unapplied( $sc_want, [ 'ys_ec_stock_conflict' => 'changed' ], '', null );
	return is_array( $s ) && null === $s['current'] && false !== strpos( $s['message'], '讀不到現在的庫存' )
		&& false !== strpos( $s['next_step'], 'yscart-product-get' ) && false === strpos( $s['next_step'], 'manage_stock' );
} );
echo "\n" . $sc_pass . ' PASS／' . $sc_fail . " FAIL\n";
exit( $sc_fail > 0 ? 1 : 0 );
