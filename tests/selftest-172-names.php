<?php
/**
 * YS MCP 1.7.2 自我測試：GreenShift 全域類別的命名由 AI 決定。
 *
 * 用法（測試站）：wp eval-file <外掛目錄>/tests/selftest-172-names.php --user=<管理員>
 * 暫時改 gspb_global_settings、greenshift_global_classes 與設定 gs_class_names，結束時還原並讀回。
 *
 * @package YangSheep\MCP
 */

use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Tools\GreenShift\YSGsClassNames;
use YangSheep\MCP\Tools\GreenShift\YSGsEnvironment;
use YangSheep\MCP\Tools\GreenShift\YSGsReadTools;
use YangSheep\MCP\Tools\GreenShift\YSGsWriteTools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

$n_pass  = 0;
$n_fail  = 0;
$n_check = static function ( string $label, $ok ) use ( &$n_pass, &$n_fail ): void {
	true === $ok ? ++$n_pass : ++$n_fail;
	echo ( true === $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( true === $ok ? '' : '  (' . mb_substr( is_string( $ok ) ? $ok : (string) wp_json_encode( $ok, JSON_UNESCAPED_UNICODE ), 0, 500 ) . ')' ) . "\n";
};
$n_raw   = static function ( string $name ): ?string {
	global $wpdb;
	$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB
	return null === $v ? null : (string) $v;
};
$n_write = static function ( string $name, ?string $raw ) use ( $n_raw ): bool {
	global $wpdb;
	if ( null === $raw ) {
		$wpdb->delete( $wpdb->options, [ 'option_name' => $name ] ); // phpcs:ignore WordPress.DB
	} elseif ( null === $n_raw( $name ) ) {
		$wpdb->insert( $wpdb->options, [ 'option_name' => $name, 'option_value' => $raw, 'autoload' => 'auto' ] ); // phpcs:ignore WordPress.DB
	} else {
		$wpdb->update( $wpdb->options, [ 'option_value' => $raw ], [ 'option_name' => $name ] ); // phpcs:ignore WordPress.DB
	}
	wp_cache_delete( $name, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	return $n_raw( $name ) === $raw;
};
$n_code  = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : 'ok';
$n_put   = static function ( string $value, string $hash, string $css = '' ) {
	return YSGsWriteTools::class_upsert(
		[
			'value'                => $value,
			'css'                  => '' !== $css ? $css : '.' . $value . '{margin:0}',
			'expected_class_hash'  => $hash,
			'expected_option_hash' => YSGsEnvironment::classes_hash( YSGsEnvironment::settings() ),
		]
	);
};
$n_row   = static function ( string $value ): array {
	foreach ( (array) ( YSGsReadTools::classes_list( [ 'search' => $value, 'per_page' => 100 ] )['items'] ?? [] ) as $item ) {
		if ( $value === ( $item['value'] ?? null ) ) {
			return $item;
		}
	}
	return [];
};

$n_opt      = YSGsEnvironment::raw_option();
$n_copy     = $n_raw( 'greenshift_global_classes' );
$n_stored   = YSSettings::has_stored( YSGsClassNames::SETTING );
$n_names    = (array) YSSettings::get( YSGsClassNames::SETTING );
$n_required = static fn(): array => [ 'ysmcp03q-' ];

try {
	$n_check( '[1] 沒有掛 filter：不限制開頭，site-info 的 upsert_prefixes 是空陣列、class_naming 有命名法則', [] === YSGsClassNames::required_prefixes() && [] === YSGsReadTools::site_info()['upsert_prefixes'] && false !== strpos( (string) YSGsReadTools::site_info()['class_naming'], '站台前綴-元件-部位' ) );
	foreach ( [ 'lumo-card', 'lumo-card-title', 'lumo-card--dark', 'ys-card', 'ab-h2' ] as $n_name ) {
		$n_check( "[1] 收 {$n_name}", '' === YSGsClassNames::problem( $n_name ) ? true : YSGsClassNames::problem( $n_name ) );
	}
	foreach ( [ '', 'card', 'card-title', 'btn-primary', 'page-hero', 'wp-card', 'is-dark', 'ct-box', 'gs-card', 'gsbp-1234567', 'wc-price', 'elementor-x', 'Lumo-card', 'lumo_card', 'lumo-', '-lumo-card', 'a-card', '1a-card', 'lumo-卡片', 'lumo-' . str_repeat( 'a', 60 ), "lumo-card\n" ] as $n_name ) {
		$n_check( '[1] 不收 ' . wp_json_encode( $n_name, JSON_UNESCAPED_UNICODE ), '' !== YSGsClassNames::problem( $n_name ) );
	}
	$n_check( '[1] 設定值清理：丟掉不合格的、去重', [ 'lumo-card', 'ab-x' ] === YSGsClassNames::normalize( [ 'lumo-card', 'Bad', 5, [ 'x' ], 'lumo-card', 'ab-x' ] ) && [] === YSGsClassNames::normalize( 'x' ) );

	// 站上原本就有的：一個有名稱、一個只有 CSS。
	$n_set                   = YSGsEnvironment::settings( $n_opt );
	$n_set['global_classes'] = [
		[ 'value' => 'ysmcp03h-own', 'type' => 'global', 'label' => 'ysmcp03h-own', 'css' => '.ysmcp03h-own{color:red}', 'selectors' => [] ],
		[ 'type' => 'global', 'label' => 'x', 'css' => '.ysmcp03h-cssonly{color:red}', 'selectors' => [] ],
		[ 'value' => 'ys-ysmcp03-old', 'type' => 'global', 'label' => 'ys-ysmcp03-old', 'css' => '.ys-ysmcp03-old{margin:0}', 'selectors' => [] ],
	];
	$n_check( '[2] 前提：暫時寫入三個類別', $n_write( YSGsEnvironment::OPTION, serialize( $n_set ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

	$n_r = $n_put( 'ysmcp03n-card', 'new' );
	$n_check( '[2] 新增自取名稱的類別成功', is_array( $n_r ) && true === $n_r['created'] ? true : $n_code( $n_r ) );
	$n_check( '[2] 列成 source=global（可以改），名稱有記下來', 'global' === ( $n_row( 'ysmcp03n-card' )['source'] ?? '' ) && in_array( 'ysmcp03n-card', (array) YSSettings::get( YSGsClassNames::SETTING ), true ) );
	$n_hash = (string) ( YSGsReadTools::class_get( [ 'value' => 'ysmcp03n-card', 'with_usage' => false ] )['hash'] ?? '' );
	$n_r    = $n_put( 'ysmcp03n-card', $n_hash, '.ysmcp03n-card{margin:0;padding:4px}' );
	$n_check( '[2] 之後改得動', is_array( $n_r ) && false === $n_r['created'] && false !== strpos( (string) YSGsEnvironment::global_map()['ysmcp03n-card']['css'], 'padding' ) ? true : $n_code( $n_r ) );
	$n_r = $n_put( 'ysmcp03n-hero', 'new' );
	$n_check( '[2] 再新增一個，前一個照樣記著', is_array( $n_r ) && YSGsClassNames::is_managed( 'ysmcp03n-card' ) && YSGsClassNames::is_managed( 'ysmcp03n-hero' ) ? true : $n_code( $n_r ) );
	$n_check( '[2] 太通用的名稱拒收 ys_mcp_gs_class_name', 'ys_mcp_gs_class_name' === $n_code( $n_put( 'card-ysmcp03', 'new' ) ) );

	$n_before = YSGsEnvironment::raw_option();
	$n_hash   = YSGsEnvironment::entry_hash( YSGsEnvironment::global_map()['ysmcp03h-own'] );
	$n_check( '[3] 站上原本就有的：列成 global_legacy、唯讀', 'global_legacy' === ( $n_row( 'ysmcp03h-own' )['source'] ?? '' ) );
	$n_check( '[3] 拿正確的 hash 也不能改', 'ys_mcp_gs_class_readonly' === $n_code( $n_put( 'ysmcp03h-own', $n_hash ) ) );
	$n_check( '[3] 不能用同名新增', 'ys_mcp_gs_class_readonly' === $n_code( $n_put( 'ysmcp03h-own', 'new' ) ) );
	$n_check( '[3] 只有 CSS 的條目用到的名稱也不能新增', 'ys_mcp_gs_class_readonly' === $n_code( $n_put( 'ysmcp03h-cssonly', 'new' ) ) );
	$n_copy_now = $n_raw( 'greenshift_global_classes' );
	$n_list     = null === $n_copy_now ? [] : (array) maybe_unserialize( $n_copy_now );
	$n_list[]   = [ 'value' => 'ysmcp03h-copyonly', 'type' => 'global', 'css' => '.ysmcp03h-copyonly{margin:0}' ];
	$n_write( 'greenshift_global_classes', serialize( $n_list ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$n_check( '[3] 只在 GreenShift 另一份清單裡的名稱也不能新增', 'ys_mcp_gs_class_readonly' === $n_code( $n_put( 'ysmcp03h-copyonly', 'new' ) ) );
	$n_write( 'greenshift_global_classes', $n_copy_now );
	$n_val0 = YSGsReadTools::markup_validate( [ 'global_css' => [ 'value' => 'ysmcp03h-own', 'css' => '.ysmcp03h-own{margin:0}' ] ] );
	$n_check( '[3] markup-validate 先說不能改（class_readonly）', in_array( 'class_readonly', array_column( (array) ( $n_val0['errors'] ?? [] ), 'code' ), true ) ? true : $n_val0 );
	$n_check( '[3] 核准前驗證也擋', 'ys_mcp_gs_class_readonly' === $n_code( YSGsWriteTools::validate_class_upsert( [ 'value' => 'ysmcp03h-own', 'css' => '.ysmcp03h-own{margin:0}', 'expected_class_hash' => $n_hash, 'expected_option_hash' => YSGsEnvironment::classes_hash( YSGsEnvironment::settings() ) ] ) ) );
	$n_check( '[3] 被拒的都沒有寫入、也沒有記名稱', YSGsEnvironment::raw_option() === $n_before && ! YSGsClassNames::is_managed( 'ysmcp03h-own' ) );

	$n_hash = YSGsEnvironment::entry_hash( YSGsEnvironment::global_map()['ys-ysmcp03-old'] );
	$n_r    = $n_put( 'ys-ysmcp03-old', $n_hash, '.ys-ysmcp03-old{margin:1px}' );
	$n_check( '[4] 以前的 ys- 類別照舊改得動', is_array( $n_r ) ? true : $n_code( $n_r ) );
	$n_check( '[4] ys- 開頭的不用記名稱', ! in_array( 'ys-ysmcp03-old', (array) YSSettings::get( YSGsClassNames::SETTING ), true ) );

	$n_val = YSGsReadTools::markup_validate( [ 'global_css' => [ 'value' => 'card-ysmcp03', 'css' => '.card-ysmcp03{margin:0}' ] ] );
	$n_check( '[5] markup-validate 先說名稱不合（class_name）', in_array( 'class_name', array_column( (array) ( $n_val['errors'] ?? [] ), 'code' ), true ) ? true : $n_val );
	$n_val = YSGsReadTools::markup_validate( [ 'global_css' => [ 'value' => 'ysmcp03n-new', 'css' => '.ysmcp03n-new{margin:0}' ] ] );
	$n_check( '[5] 合格的名稱沒有錯誤', [] === (array) ( $n_val['errors'] ?? [ 1 ] ) ? true : $n_val );

	add_filter( 'ys_mcp_greenshift_class_prefixes', $n_required );
	$n_check( '[6] 站上指定前綴：別的開頭拒收、指定的可以新增', 'ys_mcp_gs_class_name' === $n_code( $n_put( 'ysmcp03n-other', 'new' ) ) && is_array( $n_put( 'ysmcp03q-card', 'new' ) ) );
	$n_check( '[6] site-info 的 upsert_prefixes 列出指定的', [ 'ysmcp03q-' ] === YSGsReadTools::site_info()['upsert_prefixes'] );
	$n_check( '[6] 之前記下的名稱照舊改得動', YSGsClassNames::is_managed( 'ysmcp03n-card' ) );
} catch ( Throwable $e ) {
	$n_check( '沒有例外', get_class( $e ) . '：' . $e->getMessage() . ' @' . $e->getLine() );
} finally {
	remove_filter( 'ys_mcp_greenshift_class_prefixes', $n_required );
	$n_check( '[Z] 還原 GreenShift 兩份設定', $n_write( YSGsEnvironment::OPTION, $n_opt ) && $n_write( 'greenshift_global_classes', $n_copy ) );
	if ( $n_stored ) {
		YSSettings::set( YSGsClassNames::SETTING, $n_names );
	} else {
		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'ys_mcp_settings', [ 'setting_key' => YSGsClassNames::SETTING ] ); // phpcs:ignore WordPress.DB
	}
	YSSettings::flush_cache();
	$n_check( '[Z] 還原 gs_class_names', $n_names === (array) YSSettings::get( YSGsClassNames::SETTING ) && $n_stored === YSSettings::has_stored( YSGsClassNames::SETTING ) );
}

echo "\n合計：{$n_pass} 通過，{$n_fail} 失敗\n";
exit( $n_fail > 0 ? 1 : 0 );
