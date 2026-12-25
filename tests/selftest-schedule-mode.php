<?php
/**
 * YS MCP 自我測試：促銷記錄給了起訖日期時自動選「指定期間」（0.2.0-beta.2）
 *
 * 用法（DEV）：wp eval-file <外掛或原始碼目錄>/tests/selftest-schedule-mode.php
 *
 * YS CART 的優惠券、折扣等表單有「排程模式」單選（永久／指定期間…），預設是「永久」，
 * 送出時 parse_schedule_input 會把起訖清空。工具只填 valid_from／valid_to 的話日期會無聲消失，
 * 所以 YSCartRecordTools::with_schedule_mode 會在沒指定模式時自動選 scheduled。
 * 這裡只用 HTML 字串建表單、用 Reflection 呼叫，不寫資料庫。每項印 PASS／FAIL；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\YSCart\YSCartForm;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionForm;
use YangSheep\MCP\Tools\YSCart\YSCartRecordTools;

$ys_mcp_fail  = 0;
$ys_mcp_pass  = 0;
$ys_mcp_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$ys_mcp_fail, &$ys_mcp_pass ): void {
	if ( $ok ) {
		++$ys_mcp_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_mcp_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? "  ({$extra})" : '' ) . "\n";
	}
};

$ys_mcp_form = static function ( bool $with_radio, bool $with_scheduled = true ): ?YSCartForm {
	$radio = '';
	if ( $with_radio ) {
		$radio .= '<input type="radio" name="schedule_ui_mode" value="always" checked>';
		if ( $with_scheduled ) {
			$radio .= '<input type="radio" name="schedule_ui_mode" value="scheduled">';
		}
	}
	$html = '<html><body><form id="ys-ec-coupon-form" method="post" action="admin.php?page=ys-ec-coupons">'
		. '<input type="text" name="code" value="X">'
		. '<input type="datetime-local" name="valid_from" value="">'
		. '<input type="datetime-local" name="valid_to" value="">'
		. $radio
		. '<input type="submit" name="submit" value="save"></form></body></html>';
	return YSCartForm::from_html( $html, 'https://example.invalid/wp-admin/admin.php?page=ys-ec-coupons', [ 'id' => 'ys-ec-coupon-form' ] );
};

$ys_mcp_m = new \ReflectionMethod( YSCartRecordTools::class, 'with_schedule_mode' );
$ys_mcp_m->setAccessible( true );
// 1.6.0：改成看表單的欄位說明（核准前的檢查沒有開後台，只有記下來的說明）。
$ys_mcp_call = static fn( YSCartForm $f, array $c ): array => $ys_mcp_m->invoke( null, YSCartPromotionForm::parts( $f, 'coupon' )['meta'], $c );

$ys_mcp_f = $ys_mcp_form( true );
$ys_mcp_check( '表單解析成功', $ys_mcp_f instanceof YSCartForm );
if ( $ys_mcp_f instanceof YSCartForm ) {
	$r = $ys_mcp_call( $ys_mcp_f, [ 'valid_from' => '2026-12-01T00:00', 'valid_to' => '2026-12-31T23:59' ] );
	$ys_mcp_check( '給起訖、沒指定模式 → 自動選 scheduled', 'scheduled' === ( $r['schedule_ui_mode'] ?? null ) );

	$r = $ys_mcp_call( $ys_mcp_f, [ 'valid_to' => '2026-12-31T23:59' ] );
	$ys_mcp_check( '只給迄日 → 也選 scheduled', 'scheduled' === ( $r['schedule_ui_mode'] ?? null ) );

	$r = $ys_mcp_call( $ys_mcp_f, [ 'valid_from' => '2026-12-01T00:00', 'schedule_ui_mode' => 'always' ] );
	$ys_mcp_check( '呼叫端自己指定模式 → 不覆蓋', 'always' === ( $r['schedule_ui_mode'] ?? null ) );

	$r = $ys_mcp_call( $ys_mcp_f, [ 'valid_from' => '', 'valid_to' => '' ] );
	$ys_mcp_check( '起訖都空（清成永久）→ 不加模式', ! array_key_exists( 'schedule_ui_mode', $r ) );

	$r = $ys_mcp_call( $ys_mcp_f, [ 'code' => 'Y' ] );
	$ys_mcp_check( '沒動日期 → 不加模式', ! array_key_exists( 'schedule_ui_mode', $r ) );
}

$ys_mcp_f2 = $ys_mcp_form( false );
if ( $ys_mcp_f2 instanceof YSCartForm ) {
	$r = $ys_mcp_call( $ys_mcp_f2, [ 'valid_from' => '2026-12-01T00:00' ] );
	$ys_mcp_check( '表單沒有排程模式單選 → 不加（避免送出不存在的欄位）', ! array_key_exists( 'schedule_ui_mode', $r ) );
} else {
	$ys_mcp_check( '表單解析成功（無單選）', false );
}

$ys_mcp_f3 = $ys_mcp_form( true, false );
if ( $ys_mcp_f3 instanceof YSCartForm ) {
	$r = $ys_mcp_call( $ys_mcp_f3, [ 'valid_from' => '2026-12-01T00:00' ] );
	$ys_mcp_check( '單選沒有 scheduled 選項 → 不加', ! array_key_exists( 'schedule_ui_mode', $r ) );
} else {
	$ys_mcp_check( '表單解析成功（無 scheduled）', false );
}

echo "\n{$ys_mcp_pass} passed, {$ys_mcp_fail} failed\n";
if ( $ys_mcp_fail > 0 ) {
	exit( 1 );
}
