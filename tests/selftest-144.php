<?php
/**
 * YS MCP 1.4.4 自我測試：yscart-email-logs-list 的 created_at 用網站時區寫出（YS CART 3.0.6 起附 ys_created_ts）。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-144.php --user=<管理員>
 * 涵蓋：
 * 1 有 ys_created_ts：網站時區是台北時，UTC 2026-12-19 16:30:00 的時間戳寫成 2026-12-20 00:30:00（不管 created_at 原字串寫什麼）；
 *   網站時區是 UTC 時寫成 2026-12-19 16:30:00；時間戳是數字字串也收。
 * 2 沒有 ys_created_ts（YS CART 3.0.5 以前）、是 0、負數或不是數字：照舊回 created_at 原字串；兩個都沒有回空字串。
 * 3 真的 YS CART（有寄信紀錄才測）：工具每一列的 created_at＝核心 get_list 同一列換算的結果；輸出欄位不多出 ys_created_ts；
 *   核心沒附 ys_created_ts 時就是原字串。
 * V 版本與 CHANGELOG。
 * 只讀，不建資料；時區用 pre_option 篩選暫改，結束拿掉。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\YSCart\YSCartReportTools;

$t_fail = 0;
$t_pass = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $detail = '' ) use ( &$t_fail, &$t_pass ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : '  (' . $detail . ')' ) . "\n";
	$ok ? $t_pass++ : $t_fail++;
};
$t_sk   = static function ( string $label, string $why ) use ( &$t_skip ) {
	echo 'SKIP  ' . $label . '  (' . $why . ")\n";
	$t_skip++;
};
$t_tz   = static function ( string $tz ): array {
	$a = static function () use ( $tz ) {
		return $tz;
	};
	$b = static function () {
		return 0;
	};
	add_filter( 'pre_option_timezone_string', $a, 999 );
	add_filter( 'pre_option_gmt_offset', $b, 999 );
	return [ $a, $b ];
};
$t_untz = static function ( array $f ): void {
	remove_filter( 'pre_option_timezone_string', $f[0], 999 );
	remove_filter( 'pre_option_gmt_offset', $f[1], 999 );
};

$ts = gmmktime( 16, 30, 0, 12, 19, 2026 );

// ═══════════════ 1. 有時間戳 ═══════════════
$f   = $t_tz( 'Asia/Taipei' );
$tp  = YSCartReportTools::email_log_time( [ 'created_at' => '2026-12-19 16:30:00', 'ys_created_ts' => $ts ] );
$tps = YSCartReportTools::email_log_time( [ 'created_at' => 'x', 'ys_created_ts' => (string) $ts ] );
$t_untz( $f );
$f  = $t_tz( 'UTC' );
$ut = YSCartReportTools::email_log_time( [ 'created_at' => '2026-12-20 00:30:00', 'ys_created_ts' => $ts ] );
$t_untz( $f );
$t_ok( '[1] 網站時區台北：時間戳寫成 2026-12-20 00:30:00（不照 created_at 原字串）', '2026-12-20 00:30:00' === $tp, $tp );
$t_ok( '[1] 時間戳是數字字串也收', '2026-12-20 00:30:00' === $tps, $tps );
$t_ok( '[1] 網站時區 UTC：時間戳寫成 2026-12-19 16:30:00', '2026-12-19 16:30:00' === $ut, $ut );

// ═══════════════ 2. 沒有時間戳 ═══════════════
$raw = '2026-12-19 16:30:00';
$f   = $t_tz( 'Asia/Taipei' );
$got = [
	'none' => YSCartReportTools::email_log_time( [ 'created_at' => $raw ] ),
	'zero' => YSCartReportTools::email_log_time( [ 'created_at' => $raw, 'ys_created_ts' => 0 ] ),
	'neg'  => YSCartReportTools::email_log_time( [ 'created_at' => $raw, 'ys_created_ts' => -5 ] ),
	'str'  => YSCartReportTools::email_log_time( [ 'created_at' => $raw, 'ys_created_ts' => 'abc' ] ),
	'null' => YSCartReportTools::email_log_time( [ 'created_at' => $raw, 'ys_created_ts' => null ] ),
];
$empty = YSCartReportTools::email_log_time( [] );
$t_untz( $f );
$t_ok( '[2] 沒有、0、負數、不是數字、null：照舊回原字串', [ $raw ] === array_values( array_unique( $got ) ), wp_json_encode( $got ) );
$t_ok( '[2] 兩個都沒有：空字串', '' === $empty, $empty );

// ═══════════════ 3. 真的 YS CART ═══════════════
$cls = '\YangSheep\Ecommerce\Email\YSEmailLog';
if ( ! class_exists( $cls ) ) {
	$t_sk( '[3] 真的 YS CART 寄信紀錄', '這個站沒有 YS CART 的 YSEmailLog' );
} else {
	$core = $cls::get_list( [ 'per_page' => 5, 'page' => 1 ] );
	$rows = array_map( static fn( $r ) => (array) $r, (array) ( $core['items'] ?? [] ) );
	if ( ! $rows ) {
		$t_sk( '[3] 真的 YS CART 寄信紀錄', '沒有寄信紀錄' );
	} else {
		$out  = YSCartReportTools::email_logs( [ 'per_page' => 5, 'page' => 1 ] );
		$have = is_array( $out ) ? (array) ( $out['items'] ?? [] ) : [];
		$bad  = [];
		$keys = true;
		$has_ts = false;
		foreach ( $rows as $i => $r ) {
			$o = (array) ( $have[ $i ] ?? [] );
			if ( (int) ( $o['id'] ?? 0 ) !== (int) ( $r['id'] ?? -1 ) || ( $o['created_at'] ?? null ) !== YSCartReportTools::email_log_time( $r ) ) {
				$bad[] = [ $r['id'] ?? null, $o['created_at'] ?? null, $r['created_at'] ?? null ];
			}
			if ( array_key_exists( 'ys_created_ts', $o ) ) {
				$keys = false;
			}
			if ( isset( $r['ys_created_ts'] ) ) {
				$has_ts = true;
			} elseif ( ( $o['created_at'] ?? null ) !== (string) ( $r['created_at'] ?? '' ) ) {
				$bad[] = [ 'raw', $r['id'] ?? null ];
			}
		}
		$t_ok( '[3] 每一列 created_at＝核心同一列換算的結果（核心' . ( $has_ts ? '有' : '沒有' ) . '附 ys_created_ts）', ! $bad && count( $have ) === count( $rows ), wp_json_encode( $bad ) );
		$t_ok( '[3] 輸出欄位沒有多出 ys_created_ts', $keys );
	}
}

// ═══════════════ V. 版本 ═══════════════
$root = dirname( __DIR__ );
$head = (string) file_get_contents( $root . '/ys-mcp.php' );
$cl   = (string) file_get_contents( $root . '/CHANGELOG.md' );
$rd   = (string) file_get_contents( $root . '/README.md' );
preg_match( '/\*\s*Version:\s*([0-9.]+)/', $head, $m1 );
preg_match( '/- 版本：([0-9.]+)/', $rd, $m2 );
$v  = (string) ( $m1[1] ?? '' );
$s  = strpos( $cl, '## 1.4.4' );
$se = false !== $s ? substr( $cl, $s, (int) strpos( $cl, "\n## ", $s + 5 ) - $s ) : '';
$t_ok(
	'[V] 版本不早於 1.4.4（外掛標頭、README 跟常數一致）；CHANGELOG 1.4.4 寫到寄信紀錄與網站時區',
	version_compare( $v, '1.4.4', '>=' ) && YS_MCP_VERSION === $v && ( $m2[1] ?? '' ) === $v
		&& false !== strpos( $se, 'yscart-email-logs-list' ) && false !== strpos( $se, '網站時區' ),
	$v
);

echo "\n小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
