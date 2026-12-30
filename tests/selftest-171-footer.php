<?php
/**
 * YS MCP 1.7.1 自我測試：內附外掛中心用戶端的後台頁尾署名（GitHub #6）。
 *
 * 用法：php tests/selftest-171-footer.php（本機），或 wp eval-file <外掛目錄>/tests/selftest-171-footer.php。
 * 只讀，不寫任何資料。同時裝了別的 YS 外掛時，生效的可能是別人內附的那一份；測的一律是這個外掛夾裡的檔案。
 *
 * @package YangSheep\MCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	if ( 'cli' !== PHP_SAPI ) {
		exit;
	}
	define( 'ABSPATH', __DIR__ . '/' );
	foreach ( [ 'esc_url', 'esc_html' ] as $t_name ) {
		eval( "function {$t_name}( \$text ) { return \$text; }" ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- 本機替身。
	}
	function esc_html__( $text, $domain = '' ) { // phpcs:ignore
		return $text;
	}
}

$t_fail  = 0;
$t_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$t_fail ): void {
	$t_fail += $ok ? 0 : 1;
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok ? '' : '  (' . $extra . ')' ) . "\n";
};

$t_path = dirname( __DIR__ ) . '/vendor/yangsheep/ys-plugin-hub-client/src/YSPluginHubClient.php';
$t_code = (string) file_get_contents( $t_path );
if ( 1 !== preg_match( '/^namespace\s+([^;]+);/m', $t_code, $t_ns ) ) {
	echo "FAIL  讀不到外掛中心用戶端\n";
	exit( 1 );
}
// 換一個類別名稱載入，不受已經載入的那一份影響。
$t_code = preg_replace( '/\bclass\s+YSPluginHubClient\b/', 'class YSMcpFooterProbe', $t_code, 1 );
eval( '?>' . $t_code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- 內容是這個外掛自己的檔案。
$t_class  = $t_ns[1] . '\YSMcpFooterProbe';
$t_client = ( new ReflectionClass( $t_class ) )->newInstanceWithoutConstructor();
$t_credit = $t_class::developer_credit_html( 'footer' );

foreach ( [ 'null（只印出、沒有回傳）' => null, '空字串' => '', 'false' => false, '陣列' => [ 'x' ] ] as $t_label => $t_text ) {
	try {
		$t_got = $t_client->admin_footer_text( $t_text );
	} catch ( Throwable $e ) {
		$t_got = get_class( $e ) . '：' . $e->getMessage();
	}
	$t_check( "收到 {$t_label}：不出錯，只有署名、沒有分隔符號", $t_got === $t_credit, $t_got );
}
$t_got = $t_client->admin_footer_text( '<b>謝謝</b>' );
$t_check( '收到正常 HTML：原文字在前、署名一次', '<b>謝謝</b> | ' . $t_credit === $t_got && 1 === substr_count( $t_got, 'YANGSHEEP CLOUD' ), $t_got );

echo "\n合計：" . ( 5 - $t_fail ) . " 通過，{$t_fail} 失敗\n";
exit( $t_fail > 0 ? 1 : 0 );
