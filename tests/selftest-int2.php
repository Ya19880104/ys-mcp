<?php
/**
 * YS MCP v0.2 整合收尾（int-v02 polish）自我測試（在 WordPress 內執行）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-int2.php
 * 涵蓋：
 * 1 圖片上傳統一走核心媒體上傳（YSMediaUploader）：連線位址鎖定字串、連線後核對實際 IP（DNS rebinding）、
 *   不是 cURL 就不下載、轉址每一跳重驗、YS CART 商品圖改走同一套（內網拒收、非圖片拒收、PNG 收進媒體庫）。
 * 2 YS CART 供應商設定頁：供應商沒在「供應商管理」啟用時，區塊列表標 available=false、settings-get 直接說明原因（不再回 403）。
 * 3 module-option-patch 可改自建模組自己的 ys_* 設定；核心 option-update 照舊封鎖；產品型外掛（YS CART、YS MENU、YS MCP、
 *   Hub Client 內嵌者）的 option 一律封鎖；永遠核准。
 * 4 模組範本 JSON 的 {} 保持物件（範本標記、block.json）。
 * 5 YS CART order-note-add 說明、w2-fixture 清理會先跑 YS CART 延後的會員統計。
 * 6 版本號。
 * 需要資料庫的測項自己建、自己清（附件標題 ysmcptest-int2-）。任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Security\YSOptionGuard;
use YangSheep\MCP\Tools\Core\YSMediaUploader;
use YangSheep\MCP\Tools\Core\YSOptionTools;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleOptionTools;
use YangSheep\MCP\Tools\Modules\YSModuleOptionPatch;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Modules\YSModuleTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartMedia;
use YangSheep\MCP\Tools\YSCart\YSCartPack;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsMap;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsTools;

$ys_i2_fail  = 0;
$ys_i2_pass  = 0;
$ys_i2_check = static function ( string $label, bool $ok ) use ( &$ys_i2_fail, &$ys_i2_pass ): void {
	if ( $ok ) {
		++$ys_i2_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_i2_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_i2_try = static function ( string $label, callable $fn ) use ( $ys_i2_check ): void {
	try {
		$ys_i2_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_i2_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 200 ) . '）', false );
	}
};
$ys_i2_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '（不是錯誤）';

foreach ( [ YSMediaUploader::class, YSCartMedia::class, YSOptionGuard::class, YSModuleOptionGuard::class, YSModuleTools::class ] as $ys_i2_class ) {
	if ( ! class_exists( $ys_i2_class ) ) {
		echo "FAIL  類別不存在：{$ys_i2_class}\n";
		echo "\n合計：{$ys_i2_pass} 通過，" . ( $ys_i2_fail + 1 ) . " 失敗\n";
		exit( 1 );
	}
}

// 管理員身分（上傳、改設定的權限檢查要有目前使用者）。
$ys_i2_admins = get_users(
	[
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	]
);
wp_set_current_user( (int) ( $ys_i2_admins[0] ?? 0 ) );

// 1×1 PNG。
$ys_i2_png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

/**
 * 假的下載：pre_http_request 直接回應，並照參數模擬 cURL（觸發 http_api_curl、回報實際連線位址）。
 *
 * @param array<string, mixed> $plan url => [code, body, location, curl(bool), ip]
 * @return callable 要 remove 的 filter。
 */
$ys_i2_fake = static function ( array $plan ): callable {
	$filter = static function ( $pre, $args, $url ) use ( $plan ) {
		$step = $plan[ $url ] ?? null;
		if ( null === $step ) {
			return new \WP_Error( 'ysmcptest_unexpected', '沒預期的網址：' . $url );
		}
		if ( ! empty( $step['curl'] ) && function_exists( 'curl_init' ) ) {
			$handle = curl_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
			do_action_ref_array( 'http_api_curl', [ &$handle, $args, $url ] );
			$headers = '';
			$info    = [ 'primary_ip' => (string) ( $step['ip'] ?? '' ) ];
			do_action_ref_array( 'requests-curl.after_request', [ &$headers, &$info ] );
		}
		if ( ! empty( $args['filename'] ) ) {
			file_put_contents( (string) $args['filename'], (string) ( $step['body'] ?? '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return [
			'headers'  => isset( $step['location'] ) ? [ 'location' => $step['location'] ] : [],
			'body'     => '',
			'response' => [
				'code'    => (int) ( $step['code'] ?? 200 ),
				'message' => 'OK',
			],
			'cookies'  => [],
			'filename' => $args['filename'] ?? null,
		];
	};
	add_filter( 'pre_http_request', $filter, 10, 3 );
	return $filter;
};

// 測試用的公開主機與它解析出來的位址。
$ys_i2_host  = 'example.com';
$ys_i2_check_host = YSMediaUploader::validate_url( 'https://' . $ys_i2_host . '/a.png' );
$ys_i2_ips   = is_array( $ys_i2_check_host ) ? $ys_i2_check_host['ips'] : [];
$ys_i2_good  = (string) ( $ys_i2_ips[0] ?? '' );

// ═══════════════ 1. 圖片上傳統一＋DNS rebinding ═══════════════
$ys_i2_try( '[1] 鎖定位址字串：IPv4 主機:埠:位址、IPv6 加方括號', static fn() => 'example.com:443:93.184.215.14' === YSMediaUploader::pin_entry( 'example.com', 443, '93.184.215.14' ) && 'example.com:80:[2606:2800:21f:cb07:6820:80da:af6b:8b2c]' === YSMediaUploader::pin_entry( 'example.com', 80, '2606:2800:21f:cb07:6820:80da:af6b:8b2c' ) );
$ys_i2_try(
	'[1] 實際連線位址核對：要在檢查過的位址裡、不能是內網；IPv6 寫法不同也認得',
	static fn() => YSMediaUploader::connected_ip_ok( '93.184.215.14', [ '93.184.215.14' ] )
		&& ! YSMediaUploader::connected_ip_ok( '93.184.215.15', [ '93.184.215.14' ] )
		&& ! YSMediaUploader::connected_ip_ok( '127.0.0.1', [ '127.0.0.1' ] )
		&& ! YSMediaUploader::connected_ip_ok( '', [ '93.184.215.14' ] )
		&& ! YSMediaUploader::connected_ip_ok( 'not-an-ip', [ 'not-an-ip' ] )
		&& YSMediaUploader::connected_ip_ok( '2606:2800:021f:cb07:6820:80da:af6b:8b2c', [ '2606:2800:21F:CB07:6820:80DA:AF6B:8B2C' ] )
);
$ys_i2_check( '[1] 測試主機 ' . $ys_i2_host . ' 解析得到公開位址（' . $ys_i2_good . '）', '' !== $ys_i2_good );

if ( '' !== $ys_i2_good ) {
	$ys_i2_url = 'https://' . $ys_i2_host . '/ysmcptest-int2.png';
	$ys_i2_try(
		'[1] DNS rebinding：cURL 回報實際連到 127.0.0.1 → 拒收、暫存檔刪掉',
		static function () use ( $ys_i2_fake, $ys_i2_url, $ys_i2_png, $ys_i2_code ): bool {
			$seen   = [];
			$track  = static function ( $handle, $args ) use ( &$seen ) {
				$seen[] = (string) ( $args['filename'] ?? '' );
			};
			add_action( 'http_api_curl', $track, 1, 2 );
			$filter = $ys_i2_fake( [ $ys_i2_url => [ 'curl' => true, 'ip' => '127.0.0.1', 'body' => $ys_i2_png ] ] );
			$r      = YSMediaUploader::fetch( $ys_i2_url );
			remove_filter( 'pre_http_request', $filter, 10 );
			remove_action( 'http_api_curl', $track, 1 );
			$left = array_filter( $seen, static fn( $f ) => '' !== $f && file_exists( $f ) );
			return 'ys_mcp_fetch_ip_mismatch' === $ys_i2_code( $r ) && [] === $left;
		}
	);
	$ys_i2_try(
		'[1] DNS rebinding：cURL 回報的位址不在檢查過的位址裡（另一個公開位址）→ 拒收',
		static function () use ( $ys_i2_fake, $ys_i2_url, $ys_i2_png, $ys_i2_code, $ys_i2_ips ): bool {
			$other  = in_array( '1.1.1.1', $ys_i2_ips, true ) ? '8.8.8.8' : '1.1.1.1';
			$filter = $ys_i2_fake( [ $ys_i2_url => [ 'curl' => true, 'ip' => $other, 'body' => $ys_i2_png ] ] );
			$r      = YSMediaUploader::fetch( $ys_i2_url );
			remove_filter( 'pre_http_request', $filter, 10 );
			return 'ys_mcp_fetch_ip_mismatch' === $ys_i2_code( $r );
		}
	);
	$ys_i2_try(
		'[1] 實際連線位址＝檢查過的位址 → 下載成功（暫存檔有內容）',
		static function () use ( $ys_i2_fake, $ys_i2_url, $ys_i2_png, $ys_i2_good ): bool {
			$filter = $ys_i2_fake( [ $ys_i2_url => [ 'curl' => true, 'ip' => $ys_i2_good, 'body' => $ys_i2_png ] ] );
			$r      = YSMediaUploader::fetch( $ys_i2_url );
			remove_filter( 'pre_http_request', $filter, 10 );
			$ok = is_array( $r ) && is_file( $r['path'] ) && filesize( $r['path'] ) === strlen( $ys_i2_png );
			if ( is_array( $r ) ) {
				wp_delete_file( $r['path'] );
			}
			return $ok;
		}
	);
	$ys_i2_try(
		'[1] 連線不是走 cURL（鎖不了位址、也看不到實際位址）→ 不下載',
		static function () use ( $ys_i2_fake, $ys_i2_url, $ys_i2_png, $ys_i2_code ): bool {
			$filter = $ys_i2_fake( [ $ys_i2_url => [ 'curl' => false, 'body' => $ys_i2_png ] ] );
			$r      = YSMediaUploader::fetch( $ys_i2_url );
			remove_filter( 'pre_http_request', $filter, 10 );
			return 'ys_mcp_fetch_unverified' === $ys_i2_code( $r );
		}
	);
	$ys_i2_try(
		'[1] 轉址每一跳重驗：轉到 127.0.0.1 → 拒收',
		static function () use ( $ys_i2_fake, $ys_i2_url, $ys_i2_good, $ys_i2_code ): bool {
			$filter = $ys_i2_fake( [ $ys_i2_url => [ 'curl' => true, 'ip' => $ys_i2_good, 'code' => 302, 'location' => 'http://127.0.0.1/x.png' ] ] );
			$r      = YSMediaUploader::fetch( $ys_i2_url );
			remove_filter( 'pre_http_request', $filter, 10 );
			return 'ys_mcp_address_not_permitted' === $ys_i2_code( $r );
		}
	);
	$ys_i2_try(
		'[1] 轉址每一跳重驗：第二跳實際連線位址不符也拒收',
		static function () use ( $ys_i2_fake, $ys_i2_url, $ys_i2_good, $ys_i2_png, $ys_i2_code, $ys_i2_host ): bool {
			$next   = 'https://' . $ys_i2_host . '/ysmcptest-int2-next.png';
			$filter = $ys_i2_fake(
				[
					$ys_i2_url => [ 'curl' => true, 'ip' => $ys_i2_good, 'code' => 301, 'location' => '/ysmcptest-int2-next.png' ],
					$next      => [ 'curl' => true, 'ip' => '10.0.0.5', 'body' => $ys_i2_png ],
				]
			);
			$r = YSMediaUploader::fetch( $ys_i2_url );
			remove_filter( 'pre_http_request', $filter, 10 );
			return 'ys_mcp_fetch_ip_mismatch' === $ys_i2_code( $r );
		}
	);
	$ys_i2_try(
		'[1] 商品圖（YSCartMedia）走核心：內網網址以核心的錯誤碼拒收',
		static fn() => 'ys_mcp_address_not_permitted' === $ys_i2_code( YSCartMedia::resolve( [ 'url' => 'http://127.0.0.1/a.png' ], '主圖' ) )
			&& 'ys_mcp_address_not_permitted' === $ys_i2_code( YSCartMedia::resolve( 'http://169.254.169.254/latest/meta-data/', '主圖' ) )
			&& 'ys_mcp_bad_port' === $ys_i2_code( YSCartMedia::resolve( 'https://example.com:8443/a.png', '主圖' ) )
	);
	$ys_i2_try(
		'[1] 商品圖：DNS rebinding 也擋（實際連到 192.168.1.1）',
		static function () use ( $ys_i2_fake, $ys_i2_url, $ys_i2_png, $ys_i2_code ): bool {
			$filter = $ys_i2_fake( [ $ys_i2_url => [ 'curl' => true, 'ip' => '192.168.1.1', 'body' => $ys_i2_png ] ] );
			$r      = YSCartMedia::resolve( $ys_i2_url, '主圖' );
			remove_filter( 'pre_http_request', $filter, 10 );
			return 'ys_mcp_fetch_ip_mismatch' === $ys_i2_code( $r ) && false !== strpos( $r->get_error_message(), '主圖' );
		}
	);
	$ys_i2_try(
		'[1] 商品圖：不是圖片（文字檔）→ 拒收、不建媒體',
		static function () use ( $ys_i2_fake, $ys_i2_host, $ys_i2_good, $ys_i2_code ): bool {
			global $wpdb;
			$before = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$url    = 'https://' . $ys_i2_host . '/ysmcptest-int2.txt';
			$filter = $ys_i2_fake( [ $url => [ 'curl' => true, 'ip' => $ys_i2_good, 'body' => "hello\n" ] ] );
			$r      = YSCartMedia::resolve( $url, '主圖' );
			remove_filter( 'pre_http_request', $filter, 10 );
			$after = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return is_wp_error( $r ) && in_array( $ys_i2_code( $r ), [ 'ys_mcp_not_image', 'ys_mcp_type_not_allowed' ], true ) && $after === $before;
		}
	);
	$ys_i2_try(
		'[1] 商品圖：PNG（網址沒有副檔名也行）→ 收進媒體庫、回本站網址',
		static function () use ( $ys_i2_fake, $ys_i2_host, $ys_i2_good, $ys_i2_png ): bool {
			$url    = 'https://' . $ys_i2_host . '/ysmcptest-int2-image';
			$filter = $ys_i2_fake( [ $url => [ 'curl' => true, 'ip' => $ys_i2_good, 'body' => $ys_i2_png ] ] );
			$r      = YSCartMedia::resolve( [ 'url' => $url ], '主圖' );
			remove_filter( 'pre_http_request', $filter, 10 );
			if ( ! is_array( $r ) ) {
				echo '      ' . ( is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : '?' ) . "\n";
				return false;
			}
			$id = (int) $r['attachment_id'];
			$ok = $id > 0 && true === $r['sideloaded'] && wp_attachment_is_image( $id ) && 0 === strpos( $r['url'], home_url() ) && 'image/png' === get_post_mime_type( $id );
			wp_delete_attachment( $id, true );
			return $ok;
		}
	);
}
$ys_i2_try(
	'[1] YSCartMedia 不再自己做 SSRF 與下載（沒有 public_ip、host_is_public、check_url、sniff；原始碼不呼叫 wp_safe_remote_get）',
	static function (): bool {
		foreach ( [ 'public_ip', 'host_is_public', 'check_url', 'sniff' ] as $m ) {
			if ( method_exists( YSCartMedia::class, $m ) ) {
				return false;
			}
		}
		$src = (string) file_get_contents( ( new \ReflectionClass( YSCartMedia::class ) )->getFileName() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return false === strpos( $src, 'wp_safe_remote_get' ) && false !== strpos( $src, 'YSMediaUploader' );
	}
);

// ═══════════════ 2. YS CART 供應商設定頁 ═══════════════
$ys_i2_lifecycle = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleRegistry';
if ( class_exists( $ys_i2_lifecycle ) ) {
	$ys_i2_try(
		'[2] 供應商頁 slug 找得到供應商（ys-provider-jkopay → ys_jkopay；不是供應商頁 → null）',
		static function (): bool {
			$p = YSCartEnv::provider_for_page( 'ys-provider-jkopay' );
			$n = YSCartEnv::provider_for_page( 'ys-ec-settings' );
			return ( null === $p || ( 'ys_jkopay' === $p['id'] && is_bool( $p['enabled'] ) ) ) && null === $n;
		}
	);
	$ys_i2_rows = (array) ( YSCartSettingsTools::sections()['sections'] ?? [] );
	$ys_i2_try(
		'[2] 區塊列表：供應商區塊都標 available，值和 YS CART 的啟用狀態一致',
		static function () use ( $ys_i2_rows ): bool {
			$seen = 0;
			foreach ( $ys_i2_rows as $row ) {
				$state = YSCartEnv::provider_for_page( (string) ( ( (array) YSCartSettingsMap::rule( (string) $row['section'] ) )['page'] ?? '' ) );
				if ( null === $state ) {
					continue;
				}
				++$seen;
				if ( ! array_key_exists( 'available', $row ) || $row['available'] !== $state['enabled'] ) {
					echo '      不一致：' . wp_json_encode( $row ) . "\n";
					return false;
				}
				// 1.5.0 起供應商總開關可以直接改：金物流在 section=providers，電子發票在 section=invoice_providers。
				if ( false === $row['available'] && false === strpos( (string) ( $row['note'] ?? '' ), 'invoice' === $row['group'] ? 'section=invoice_providers' : 'section=providers' ) ) {
					echo '      說明沒指到啟用位置：' . wp_json_encode( $row ) . "\n";
					return false;
				}
			}
			return $seen > 0;
		}
	);
	$ys_i2_disabled = '';
	foreach ( $ys_i2_rows as $ys_i2_row ) {
		if ( false === ( $ys_i2_row['available'] ?? null ) ) {
			$ys_i2_disabled = (string) $ys_i2_row['section'];
			break;
		}
	}
	if ( '' !== $ys_i2_disabled ) {
		$ys_i2_try(
			"[2] 未啟用的供應商（{$ys_i2_disabled}）：settings-get 直接說明要先打開哪一個供應商開關，不開後台頁、不回 403",
			static function () use ( $ys_i2_disabled, $ys_i2_code ): bool {
				$sent = 0;
				$cnt  = static function ( $pre ) use ( &$sent ) {
					++$sent;
					return $pre;
				};
				add_filter( 'pre_http_request', $cnt, 1 );
				$r = YSCartSettingsTools::get( [ 'section' => $ys_i2_disabled ] );
				remove_filter( 'pre_http_request', $cnt, 1 );
				return 'ys_mcp_yscart_provider_disabled' === $ys_i2_code( $r ) && 1 === preg_match( '/section=(invoice_)?providers/', $r->get_error_message() ) && 0 === $sent;
			}
		);
		$ys_i2_try( "[2] 未啟用的供應商（{$ys_i2_disabled}）：settings-update 驗證也擋", static fn() => 'ys_mcp_yscart_provider_disabled' === $ys_i2_code( YSCartSettingsTools::validate_update( [ 'section' => $ys_i2_disabled, 'changes' => [ 'x' => '1' ], 'expected' => [ 'x' => '0' ] ] ) ) );
	} else {
		echo "SKIP  [2] 這個站沒有未啟用的供應商（只驗列表）\n";
	}
} else {
	echo "SKIP  [2] 這個站沒有 YS CART 供應商生命週期\n";
}

// ═══════════════ 3. 自建模組的 ys_* 設定 ═══════════════
$ys_i2_try( '[3] 核心保護清單照舊：ys_ 開頭一律封鎖（option-update 用的判斷）', static fn() => YSOptionGuard::is_write_blocked( 'ys_acmecorp_settings' ) && YSOptionGuard::is_write_blocked( 'ys_ac_company' ) && YSOptionGuard::is_write_blocked( 'ys_anything' ) );
$ys_i2_try(
	'[3] 模組模式：只放行裸 ys_ 前綴；ys_mcp_、ys_hub_、ys_ec_、ys_cart_、ys_admin_menu_、ys_provider_ 與核心、金流、暫存照擋',
	static function (): bool {
		if ( YSOptionGuard::is_write_blocked( 'ys_acmecorp_settings', true ) || YSOptionGuard::is_write_blocked( 'ys_ac_company', true ) ) {
			return false;
		}
		foreach ( [ 'ys_mcp_settings', 'ys_hub_client_x', 'ys_ec_settings', 'ys_cart_x', 'ys_admin_menu_config', 'ys_provider_ys_jkopay_enabled', 'ys_capability_x', 'ys_methods_payment_state', 'siteurl', 'active_plugins', '_transient_x', 'woocommerce_x', 'paynow_x', 'widget_text', 'theme_mods_x' ] as $name ) {
			if ( ! YSOptionGuard::is_write_blocked( $name, true ) ) {
				echo "      模組模式沒擋：{$name}\n";
				return false;
			}
		}
		return true;
	}
);
$ys_i2_try(
	'[3] 模組判斷（純函式）：自建模組自己的 ys_ 設定放行；產品型模組、或名稱屬於產品型外掛的識別字 → 封鎖',
	static fn() => '' === YSModuleOptionGuard::classify( 'ys_acmecorp_settings', false, [ 'ys_cart_multi_temperature', 'ys_admin_menu' ] )
		&& '' !== YSModuleOptionGuard::classify( 'ys_acmecorp_settings', true, [] )
		&& '' !== YSModuleOptionGuard::classify( 'ys_mt_layer', false, [ 'ys_mt' ] )
		&& '' !== YSModuleOptionGuard::classify( 'ys_admin_menu_footer_text', false, [] )
		&& '' !== YSModuleOptionGuard::classify( 'ys_ec_settings', false, [] )
		&& '' !== YSModuleOptionGuard::classify( 'siteurl', false, [] )
);
$ys_i2_try(
	'[3] 產品型外掛的識別字：已安裝的 YS CART、YS MENU、YS MCP（含停用的）都算',
	static function (): bool {
		$tokens = YSModuleOptionGuard::product_tokens();
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		$want    = [ 'ys_mcp' ];
		foreach ( array_keys( (array) $plugins ) as $base ) {
			$slug = strtolower( (string) strtok( (string) $base, '/' ) );
			if ( 'ys-admin-menu' === $slug ) {
				$want[] = 'ys_admin_menu';
			}
			if ( 'ys-cart-multi-temperature' === $slug ) {
				$want[] = 'ys_mt';
			}
			if ( 'ys-cart-content-access' === $slug ) {
				$want[] = 'ys_cart_content_access';
			}
		}
		foreach ( $want as $t ) {
			if ( ! in_array( $t, $tokens, true ) ) {
				echo "      少了：{$t}（有：" . implode( ',', array_slice( $tokens, 0, 40 ) ) . "）\n";
				return false;
			}
		}
		return true;
	}
);
$ys_i2_try(
	'[3] 核心 option-update 仍拒收 ys_ 設定（不因模組放行而改變）',
	static fn() => 'ys_mcp_option_blocked' === $ys_i2_code( YSOptionTools::can_update( [ 'name' => 'ys_ac_company', 'value' => [ 'x' => 1 ] ] ) )
		&& 'ys_mcp_option_blocked' === $ys_i2_code( YSOptionTools::can_update( [ 'name' => 'ys_acmecorp_ysmcptest', 'value' => 'x' ] ) )
);
$ys_i2_try( '[3] module-option-patch 在永遠核准清單（名稱清單＋定義雙保險）', static fn() => YSAbilityPolicy::is_always_approval_name( 'ys-mcp/module-option-patch' ) && ( ! function_exists( 'wp_get_ability' ) || null === wp_get_ability( 'ys-mcp/module-option-patch' ) || YSAbilityPolicy::is_always_approval( wp_get_ability( 'ys-mcp/module-option-patch' ) ) ) );

// 站上有含 ys_ 陣列設定的自建模組時，實際走一次 validate／preview（不寫入）。
$ys_i2_module = '';
$ys_i2_option = '';
foreach ( YSModuleRegistry::modules() as $ys_i2_slug => $ys_i2_info ) {
	foreach ( YSModuleRegistry::options_of( (string) $ys_i2_slug ) as $ys_i2_name => $ys_i2_meta ) {
		if ( 0 === strpos( (string) $ys_i2_name, 'ys_' ) && is_array( get_option( (string) $ys_i2_name ) ) ) {
			foreach ( (array) get_option( (string) $ys_i2_name ) as $ys_i2_k => $ys_i2_v ) {
				if ( is_string( $ys_i2_k ) && is_string( $ys_i2_v ) ) {
					$ys_i2_module = (string) $ys_i2_slug;
					$ys_i2_option = (string) $ys_i2_name;
					break 3;
				}
			}
		}
	}
}
if ( '' !== $ys_i2_module ) {
	$ys_i2_try(
		"[3] 實際模組 {$ys_i2_module}：{$ys_i2_option} 標成可寫、validate 通過、預覽列前後值（不寫入）",
		static function () use ( $ys_i2_module, $ys_i2_option ): bool {
			$value = get_option( $ys_i2_option );
			$key   = '';
			foreach ( $value as $k => $v ) {
				if ( is_string( $k ) && is_string( $v ) ) {
					$key = $k;
					break;
				}
			}
			$got   = YSModuleOptionTools::get( [ 'module' => $ys_i2_module, 'option' => $ys_i2_option ] );
			$input = [
				'module'        => $ys_i2_module,
				'option'        => $ys_i2_option,
				'expected_hash' => YSModuleOptionPatch::value_hash( $value ),
				'changes'       => [ [ 'path' => [ $key ], 'value' => 'ysmcptest-int2' ] ],
			];
			$pre   = YSModuleOptionTools::preview( $input );
			$after = get_option( $ys_i2_option );
			return is_array( $got ) && true === ( $got['option']['writable'] ?? null ) && true === YSModuleOptionTools::validate( $input ) && is_array( $pre ) && false !== strpos( wp_json_encode( $pre, JSON_UNESCAPED_UNICODE ), 'ysmcptest-int2' ) && $after === $value;
		}
	);
	$ys_i2_try(
		"[3] 實際模組 {$ys_i2_module}：遮蔽值不准寫回",
		static function () use ( $ys_i2_module, $ys_i2_option, $ys_i2_code ): bool {
			$value = get_option( $ys_i2_option );
			$key   = (string) array_key_first( array_filter( $value, static fn( $v, $k ) => is_string( $k ) && is_string( $v ), ARRAY_FILTER_USE_BOTH ) );
			return 'ys_mcp_patch_masked' === $ys_i2_code(
				YSModuleOptionTools::validate(
					[
						'module'        => $ys_i2_module,
						'option'        => $ys_i2_option,
						'expected_hash' => YSModuleOptionPatch::value_hash( $value ),
						'changes'       => [ [ 'path' => [ $key ], 'value' => '[ys-mcp-masked: 8 chars]' ] ],
					]
				)
			);
		}
	);
	$ys_i2_try(
		"[3] 實際模組 {$ys_i2_module}：不屬於它的 ys_admin_menu_／ys_ec_ 設定改不了",
		static function () use ( $ys_i2_module, $ys_i2_code ): bool {
			foreach ( [ 'ys_admin_menu_footer_text', 'ys_ec_settings' ] as $name ) {
				$r = YSModuleOptionTools::validate( [ 'module' => $ys_i2_module, 'option' => $name, 'expected_hash' => 'x', 'changes' => [ [ 'path' => [ 'a' ], 'value' => 'b' ] ] ] );
				if ( ! in_array( $ys_i2_code( $r ), [ 'ys_mcp_module_option_not_owned', 'ys_mcp_option_blocked' ], true ) ) {
					return false;
				}
			}
			return true;
		}
	);
} else {
	echo "SKIP  [3] 這個站沒有含 ys_ 陣列設定的自建模組（實際模組的測項要在有這種模組的站跑）\n";
}
$ys_i2_try(
	'[3] 產品型外掛不會因白名單變成可改設定的模組（YS CART、YS MENU 偵測時排除；白名單蓋過也不放行設定）',
	static fn() => YSModuleDetector::is_product( 'ys-cart' ) && YSModuleDetector::is_product( 'ys-cart-multi-temperature' ) && YSModuleDetector::is_product( 'ys-admin-menu' ) && YSModuleDetector::is_product( 'ys-admin-cache' )
		&& '' !== YSModuleOptionGuard::blocked_reason( 'ys_cart_anything', 'ys-cart' ) && '' !== YSModuleOptionGuard::blocked_reason( 'ys_admin_menu_x', 'ys-admin-menu' )
);

// ═══════════════ 4. 模組範本 JSON 的 {} ═══════════════
$ys_i2_try(
	'[4] 範本 JSON：{} 保持物件、[] 保持陣列（範本標記與外層包裝）',
	static function (): bool {
		$raw   = '{"pages":[{"title":"首頁","blocks":[["ys-x/wrap",{"style":{},"gap":"m"},[["ys-x/card",{"meta":{},"items":[],"link":{"url":"#"}}],["ys-x/card",{}]]]]}]}';
		$json  = YSModuleTools::decode_json_keep_objects( $raw );
		$tuple = $json['pages'][0]['blocks'][0] ?? null;
		if ( ! is_array( $tuple ) ) {
			return false;
		}
		$markup = YSModuleTools::tuple_markup( $tuple );
		return false !== strpos( $markup, '"style":{}' ) && false !== strpos( $markup, '"meta":{}' ) && false !== strpos( $markup, '"items":[]' )
			&& false === strpos( $markup, '"style":[]' ) && false === strpos( $markup, '"meta":[]' )
			&& false !== strpos( $markup, '<!-- wp:ys-x/card /-->' );
	}
);
$ys_i2_try(
	'[4] block.json：attributes 的 default {} 保持物件',
	static function (): bool {
		$json = YSModuleTools::decode_json_keep_objects( '{"name":"ys-x/a","attributes":{"style":{"type":"object","default":{}},"list":{"type":"array","default":[]}}}' );
		$out  = (string) wp_json_encode( $json );
		return is_array( $json ) && 'ys-x/a' === $json['name'] && false !== strpos( $out, '"default":{}' ) && false !== strpos( $out, '"default":[]' );
	}
);
$ys_i2_try( '[4] 解不開的 JSON 回 null', static fn() => null === YSModuleTools::decode_json_keep_objects( '{bad' ) && null === YSModuleTools::decode_json_keep_objects( '"x"' ) );

// ═══════════════ 5. W2 範圍外發現 ═══════════════
if ( class_exists( YSCartPack::class ) ) {
	$ys_i2_try(
		'[5] yscart-order-note-add 說明寫明 YS CART 3.0.1～3.0.3 的備註缺陷',
		static function (): bool {
			$defs = ( new YSCartPack() )->abilities();
			$desc = (string) ( $defs['order-note-add']['description'] ?? '' );
			return false !== strpos( $desc, '3.0.1～3.0.3' ) && false !== strpos( $desc, '讀回失敗' );
		}
	);
}
$ys_i2_try(
	'[5] w2-fixture 清理：刪日誌前先跑 YS CART 延後的會員統計（skipped_ids），收尾再掃一次',
	static function (): bool {
		$src = (string) file_get_contents( __DIR__ . '/w2-fixture.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return false !== strpos( $src, 'YSCustomerOrderStatsService' ) && false !== strpos( $src, "'flush'" ) && false !== strpos( $src, 'late_skipped_logs' );
	}
);

// ═══════════════ 6. 版本 ═══════════════
$ys_i2_try(
	'[6] 版本：常數與外掛標頭一致、不早於 0.2.0-beta.1（確切版本由當版的 selftest 檢查，0.2.0-beta.3 起）',
	static function (): bool {
		$head = get_file_data( YS_MCP_PLUGIN_FILE, [ 'v' => 'Version' ] );
		return YS_MCP_VERSION === $head['v'] && version_compare( YS_MCP_VERSION, '0.2.0-beta.1', '>=' );
	}
);

echo "\n合計：{$ys_i2_pass} 通過，{$ys_i2_fail} 失敗\n";
if ( $ys_i2_fail > 0 ) {
	exit( 1 );
}
