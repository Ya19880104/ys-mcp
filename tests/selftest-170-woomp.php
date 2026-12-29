<?php
/**
 * YS MCP 1.7.0 自我測試：匯入可變商品時跟「好用版擴充（WooMP）」的標籤式規格相容（GitHub #5）。
 *
 * 用法（DEV，要有 WooCommerce）：wp eval-file <外掛目錄>/tests/selftest-170-woomp.php --user=<管理員>
 * 把 WooMP 的 admin/class-woomp-product.php 放成 tests/woomp-real.php（不進版控）就用真的 WooMP 驗前台輸出；沒有就用替身類別，前台那幾項略過。
 * 涵蓋：
 * 1 新增：自訂（中文、英文）與全域屬性，用在變體的都補成標籤式；沒有用在變體的不寫；前台輸出標籤式按鈕。
 * 2 更新：店家選過的樣式不動；新增的屬性補上；以前匯入、缺設定的重匯會補；只改價格的列不寫。
 * 3 WooMP 沒打開標籤式預設、關掉前台介面、關掉規格介面：都不寫。簡單商品不寫。
 * 4 一列寫到一半失敗：補的設定一起退回。
 * 5 很長的中文名稱也存得進去、前台讀得到。
 * 自建資料一律 ysmcp03-170w 前綴，結束時刪掉並讀回。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Fields\YSFieldProvider;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportWoomp;

$t_fail  = 0;
$t_pass  = 0;
$t_skip  = 0;
$t_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$t_fail, &$t_pass ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( ! $ok && '' !== $extra ? '  (' . mb_substr( $extra, 0, 1200 ) . ')' : '' ) . "\n";
};
$t_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

if ( ! class_exists( 'WooCommerce' ) ) {
	echo "SKIP  沒有 WooCommerce\n";
	return;
}
if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

/* ── WooMP 的設定只在這個程序裡假裝，不寫資料庫 ── */
$t_set = [
	'wc_woomp_setting_product_variations_ui'                  => 'yes',
	'wc_woomp_setting_product_variations_frontend_ui'         => 'yes',
	'wc_woomp_setting_product_variations_frontend_ui＿default' => 'yes',
];
foreach ( array_keys( $t_set ) as $t_name ) {
	add_filter(
		'pre_option_' . $t_name,
		static function () use ( &$t_set, $t_name ) {
			return $t_set[ $t_name ];
		}
	);
}
$t_real = is_file( __DIR__ . '/woomp-real.php' );
$t_check( '1-0 WooMP 沒啟用時不補', class_exists( 'WooMP_Product', false ) || ! YSWooImportWoomp::wants_tag() );
if ( ! class_exists( 'WooMP_Product', false ) ) {
	if ( $t_real ) {
		require __DIR__ . '/woomp-real.php';
	} else {
		eval( 'class WooMP_Product {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- 測試替身。
	}
}
echo $t_real ? "用真的 WooMP 類別\n" : "用替身類別\n";

/* ── 故意寫入失敗的欄位 ── */
$t_provider = new class() implements YSFieldProvider {
	public function id(): string {
		return 'ysmcp03w';
	}
	public function supports( string $object_type, string $subtype ): bool {
		return 'post' === $object_type && 'product' === $subtype;
	}
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		return [ [ 'name' => 'ysmcp03_170w_boom', 'label' => '測試', 'type' => 'text', 'writable' => true, 'storage' => [ 'kind' => 'meta', 'key' => '_ysmcp03_170w_boom' ] ] ];
	}
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		return [ 'ysmcp03_170w_boom' => '' ];
	}
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		return [ 'prepared' => [ 'ysmcp03_170w_boom' => (string) ( $values['ysmcp03_170w_boom'] ?? '' ) ], 'errors' => [], 'warnings' => [] ];
	}
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		return new \WP_Error( 'ysmcp03_boom', '測試故意寫入失敗' );
	}
};
add_filter(
	'ys_mcp_field_providers',
	static function ( $list ) use ( $t_provider ) {
		$list[] = $t_provider;
		return $list;
	}
);

$t_T    = 'ysmcp03-170w-' . strtolower( wp_generate_password( 5, false, false ) );
$t_ids  = [];
$t_tax  = 0;
$t_send = static function ( array $row, array $opts = [] ) use ( &$t_ids, $t_T, $t_json ): array {
	YSWooImportTools::forget();
	$row += [ 'name' => $t_T, 'status' => 'draft' ];
	$r    = YSWooImportTools::import( [ 'rows' => [ $row ] ] + $opts );
	$one  = is_array( $r ) ? (array) ( $r['rows'][0] ?? [] ) : [];
	$id   = (int) ( $one['product_id'] ?? 0 );
	if ( $id > 0 ) {
		$t_ids[ $id ] = true;
	}
	return [ $id, $t_json( $r ), (string) ( $one['action'] ?? '' ) ];
};
$t_attr = static fn( string $name, array $options, array $more = [] ): array => [ 'name' => $name, 'options' => $options ] + $more + [ 'variation' => true ];
$t_type = static function ( int $id, string $name ): string {
	wp_cache_delete( $id, 'post_meta' );
	return (string) get_post_meta( $id, 'attribute_' . strtolower( sanitize_title( $name ) ) . '_type', true );
};
$t_all  = static function ( int $id ): array {
	global $wpdb;
	return $wpdb->get_col( $wpdb->prepare( "SELECT CONCAT(meta_key,'=',meta_value) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_key", $id, $wpdb->esc_like( 'attribute_' ) . '%' . $wpdb->esc_like( '_type' ) ) ); // phpcs:ignore WordPress.DB
};
$t_html = static function ( int $id, string $attribute ): string {
	$p = wc_get_product( $id );
	ob_start();
	wc_dropdown_variation_attribute_options( [ 'options' => $p->get_variation_attributes()[ $attribute ] ?? [], 'attribute' => $attribute, 'product' => $p ] );
	return (string) ob_get_clean();
};

try {
	/* ───── 1 新增 ───── */
	$t_slug = 'y3w' . strtolower( wp_generate_password( 4, false, false ) );
	$t_made = wc_create_attribute( [ 'name' => $t_T, 'slug' => $t_slug ] );
	if ( is_wp_error( $t_made ) ) {
		throw new \RuntimeException( '建立測試屬性失敗：' . $t_made->get_error_message() );
	}
	$t_tax    = (int) $t_made;
	$t_global = wc_attribute_taxonomy_name( $t_slug );
	register_taxonomy( $t_global, [ 'product' ] );

	$t_vars = [ [ 'attributes' => [ '尺寸' => 'S', 'Color' => 'Red', $t_global => 'g1' ], 'regular_price' => '100' ] ];
	$t_base = [ $t_attr( '尺寸', [ 'S', 'M' ] ), $t_attr( 'Color', [ 'Red', 'Blue' ] ), $t_attr( $t_global, [ 'g1', 'g2' ] ), $t_attr( '材質', [ '棉' ], [ 'variation' => false ] ) ];
	[ $t_a, $t_raw ] = $t_send( [ 'sku' => $t_T . '-a', 'type' => 'variable', 'attributes' => $t_base, 'variations' => $t_vars ], [ 'create_missing_terms' => true ] );
	$t_check( '1-1 新增：中文、英文、全域屬性都補成標籤式', $t_a > 0 && 'tag' === $t_type( $t_a, '尺寸' ) && 'tag' === $t_type( $t_a, 'Color' ) && 'tag' === $t_type( $t_a, $t_global ), $t_raw . $t_json( $t_a > 0 ? $t_all( $t_a ) : [] ) );
	$t_check( '1-2 沒有用在變體的屬性不寫', $t_a > 0 && 3 === count( $t_all( $t_a ) ), $t_json( $t_all( $t_a ) ) );
	if ( $t_real && $t_a > 0 ) {
		foreach ( [ '尺寸' => 'S', 'Color' => 'Red', $t_global => 'g1' ] as $t_n => $t_v ) {
			$t_h = $t_html( $t_a, (string) $t_n );
			$t_check( "1-3 前台輸出標籤式按鈕：{$t_n}", false !== strpos( $t_h, 'variation-radios tag' ) && false !== strpos( $t_h, 'value="' . $t_v . '"' ), $t_h );
		}
		delete_post_meta( $t_a, 'attribute_color_type' );
		$t_check( '1-4 對照：沒有這筆設定時前台是下拉選單', false === strpos( $t_html( $t_a, 'Color' ), 'variation-radios' ) );
		update_post_meta( $t_a, 'attribute_color_type', 'tag' );
	} else {
		$t_skip += 2;
		echo "SKIP  1-3、1-4 前台輸出（沒有放真的 WooMP 類別）\n";
	}

	/* ───── 2 更新 ───── */
	update_post_meta( $t_a, 'attribute_color_type', 'radio-one' );
	update_post_meta( $t_a, 'attribute_' . strtolower( sanitize_title( '尺寸' ) ) . '_type', 'select' );
	delete_post_meta( $t_a, 'attribute_' . $t_global . '_type' );
	$t_send( [ 'sku' => $t_T . '-a', 'description' => '只改描述' ] );
	$t_check( '2-1 只改內容的列不寫樣式', 2 === count( $t_all( $t_a ) ), $t_json( $t_all( $t_a ) ) );
	[ , $t_raw, $t_act ] = $t_send( [ 'sku' => $t_T . '-a', 'type' => 'variable', 'attributes' => array_merge( $t_base, [ $t_attr( '口味', [ '甜' ] ) ] ) ], [ 'create_missing_terms' => true ] );
	$t_check( '2-2 店家選過的樣式不動', 'updated' === $t_act && 'radio-one' === $t_type( $t_a, 'Color' ) && 'select' === $t_type( $t_a, '尺寸' ), $t_raw . $t_json( $t_all( $t_a ) ) );
	$t_check( '2-3 新增的屬性、以前缺設定的屬性補上', 'tag' === $t_type( $t_a, '口味' ) && 'tag' === $t_type( $t_a, $t_global ), $t_json( $t_all( $t_a ) ) );

	/* ───── 3 不該寫的 ───── */
	$t_n = 0;
	foreach ( [ [ 'wc_woomp_setting_product_variations_frontend_ui＿default', 'no', '預設不是標籤式' ], [ 'wc_woomp_setting_product_variations_frontend_ui', 'no', '前台介面關閉' ], [ 'wc_woomp_setting_product_variations_ui', 'no', '規格介面關閉' ] ] as [ $t_key, $t_val, $t_why ] ) {
		$t_set[ $t_key ] = $t_val;
		[ $t_b, $t_raw ] = $t_send( [ 'sku' => $t_T . '-b' . ( ++$t_n ), 'type' => 'variable', 'attributes' => [ $t_attr( 'Color', [ 'Red' ] ) ] ] );
		$t_set[ $t_key ] = 'yes';
		$t_check( "3-{$t_n} {$t_why}：不寫", $t_b > 0 && [] === $t_all( $t_b ), $t_raw );
	}
	[ $t_b, $t_raw ] = $t_send( [ 'sku' => $t_T . '-s', 'type' => 'simple', 'attributes' => [ $t_attr( 'Color', [ 'Red' ], [ 'variation' => false ] ) ] ] );
	$t_check( '3-4 簡單商品：不寫', $t_b > 0 && [] === $t_all( $t_b ), $t_raw );

	/* ───── 4 失敗退回 ───── */
	$t_set['wc_woomp_setting_product_variations_frontend_ui＿default'] = 'no';
	[ $t_c ] = $t_send( [ 'sku' => $t_T . '-c', 'type' => 'variable', 'attributes' => [ $t_attr( 'Color', [ 'Red' ] ) ] ] );
	$t_set['wc_woomp_setting_product_variations_frontend_ui＿default'] = 'yes';
	$t_seen = 0;
	$t_look = static function ( $mid, $oid, $key ) use ( &$t_seen, $t_c ): void {
		$t_seen += (int) $oid === $t_c && 'attribute_color_type' === $key ? 1 : 0;
	};
	add_action( 'added_post_meta', $t_look, 10, 3 );
	[ , $t_raw, $t_act ] = $t_send( [ 'sku' => $t_T . '-c', 'type' => 'variable', 'attributes' => [ $t_attr( 'Color', [ 'Red', 'Blue' ] ) ], 'fields' => [ 'ysmcp03_170w_boom' => 'x' ] ] );
	remove_action( 'added_post_meta', $t_look, 10 );
	$t_check( '4-1 一列失敗：補的設定一起退回', $t_c > 0 && 'failed' === $t_act && 1 === $t_seen && [] === $t_all( $t_c ), "寫過 {$t_seen} 次；" . $t_raw );

	/* ───── 5 名稱太長 ───── */
	$t_long = str_repeat( '長', 60 );
	[ $t_d, $t_raw ] = $t_send( [ 'sku' => $t_T . '-d', 'type' => 'variable', 'attributes' => [ $t_attr( $t_long, [ 'x' ] ) ] ] );
	$t_check( '5-1 很長的中文名稱也補上', $t_d > 0 && 'tag' === $t_type( $t_d, $t_long ), $t_raw . $t_json( $t_all( $t_d ) ) );
} catch ( \Throwable $e ) {
	$t_check( '例外 ' . get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine(), false );
} finally {
	foreach ( array_keys( $t_ids ) as $t_id ) {
		$t_p = wc_get_product( $t_id );
		if ( $t_p && 0 === strpos( (string) $t_p->get_sku( 'edit' ), $t_T ) ) {
			foreach ( $t_p->get_children() as $t_kid ) {
				wp_delete_post( (int) $t_kid, true );
			}
			$t_p->delete( true );
		}
	}
	if ( $t_tax > 0 ) {
		foreach ( (array) get_terms( [ 'taxonomy' => $t_global, 'hide_empty' => false, 'fields' => 'ids' ] ) as $t_term ) {
			wp_delete_term( (int) $t_term, $t_global );
		}
		wc_delete_attribute( $t_tax );
	}
	global $wpdb;
	$t_left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s", $wpdb->esc_like( $t_T ) . '%' ) ); // phpcs:ignore WordPress.DB
	$t_check( '9 測試資料清乾淨', 0 === $t_left );
}
echo "\n{$t_pass} 過、{$t_fail} 失敗、{$t_skip} 略過\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
