<?php
/**
 * YS MCP 1.4.0 自我測試（F 線）：欄位層（YangSheep\MCP\Fields）與 fields-schema／fields-get／fields-update。
 *
 * 用法（DEV，要裝並啟用 ACF；WooCommerce 有裝時多測 props）：
 * wp eval-file <外掛目錄>/tests/selftest-140f.php --user=<管理員>
 *
 * 涵蓋（編號＝測項分組）：
 * 0 準備：暫時外掛 ysmcp03-fields-module（建在 plugins、啟用）與沒有標頭的第二個模組資料夾、ACF 本機欄位群組（不進資料庫）與一個存進資料庫的欄位群組、
 *   已註冊的 meta、測試文章、商品、分類項目、低權限帳號。
 * 1 登錄：提供者順序、filter 加的提供者、去重（模組宣告 > ACF > meta）、撞名前綴、不認得的名稱、只讀欄位、物件解析（交易類型、垃圾桶、類型不符）。
 * 2 meta 提供者：schema、驗證與清理、非單一值、逐鍵權限（auth_callback）、受保護鍵只讀、個資遮蔽。
 * 3 模組宣告：核對（受保護鍵、秘密鍵、交易類型、compute 歸屬、兩個模組宣告同一鍵兩邊都拒收、沒有 compute 的 input）、
 *   compute 收到的值與 ctx、回 meta 與 props、拒絕／例外／沒宣告的鍵／不開放的 props、只讀的計算欄位、unknown_key 不再記。
 * 4 ACF：位置規則（文章類型、分類、存在資料庫的群組、分類項目、使用者）、每種類型的讀寫轉換與驗證、group、必填、只讀類型、密碼遮蔽、
 *   不安全 HTML、PRO 才有的 repeater／flexible／gallery／選項頁（沒有 PRO 時用反射測轉換，實際寫入 SKIP）。
 * 5 prepare／commit：驗證失敗什麼都不寫、寫到一半失敗會還原（含失敗的那個提供者寫了一半）、snapshot／restore、新物件（ID 0）先 prepare 再 commit。
 * 6 工具：權限（低權限帳號、include_pii）、hash 樂觀鎖、遮蔽字串不能寫回、讀回、props 套到商品與失敗還原、預覽前→後、approval_when、risk_when。
 * 7 端到端（YSToolCaller）：草稿直接執行；已發佈開核准單、核准後執行；清空欄位升成破壞性（只限網站管理員）；hash 不對直接回錯不開單。
 *
 * 對外 HTTP 一律擋（pre_http_request）。自建資料一律 ysmcp03- 前綴，結束時讀回後刪除、再讀回確認沒有殘留；暫時外掛停用並刪資料夾。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Fields\YSAcfFieldProvider;
use YangSheep\MCP\Fields\YSFieldAccess;
use YangSheep\MCP\Fields\YSFieldProvider;
use YangSheep\MCP\Fields\YSFieldRegistry;
use YangSheep\MCP\Fields\YSModuleFieldDecl;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Core\YSFieldTools;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleInstalledTokens;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\YSAbilityPolicy;

$t_pass = 0;
$t_fail = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . $why ) . PHP_EOL;
};
$t_skipf = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo 'SKIP ' . $label . ' — ' . $why . PHP_EOL;
};
$t_json = static fn( $v ): string => mb_substr( (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 0, 900 );
$t_msg  = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : mb_substr( (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 0, 900 );
$t_code = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() : ( true === $r ? 'true' : 'array' );
// 一項測試：回 true＝通過，字串＝失敗原因；例外算失敗。
$t_try = static function ( string $label, callable $fn ) use ( $t_ok ): void {
	try {
		$r = $fn();
		$t_ok( $label, true === $r, true === $r ? '' : (string) $r );
	} catch ( \Throwable $e ) {
		$t_ok( $label, false, get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
};
$t_codes = static fn( array $prep ): array => array_values( array_unique( array_map( static fn( $e ) => (string) ( $e['code'] ?? '' ), (array) ( $prep['errors'] ?? [] ) ) ) );

if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
if ( ! function_exists( 'acf_add_local_field_group' ) || ! function_exists( 'acf_import_field_group' ) ) {
	echo "FAIL 要先啟用 ACF（Advanced Custom Fields）\n";
	exit( 1 );
}
if ( ! class_exists( YSFieldRegistry::class ) ) {
	echo "FAIL 這個 YS MCP 沒有欄位層（YangSheep\\MCP\\Fields\\YSFieldRegistry）\n";
	exit( 1 );
}
if ( ! function_exists( 'get_plugins' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

global $wpdb;
$t_admin   = get_current_user_id();
$t_tag     = 'ysmcp03-140f-' . strtolower( wp_generate_password( 6, false, false ) );
$t_has_wc  = function_exists( 'wc_get_product' ) && class_exists( '\WC_Product_Simple' );
$t_has_pro = function_exists( 'acf_get_field_type' ) && (bool) acf_get_field_type( 'repeater' );
$t_mod     = 'ysmcp03-fields-module';
$t_mod2    = 'ysmcp03-fields-module2';
$t_dir     = WP_PLUGIN_DIR . '/' . $t_mod;
$t_dir2    = WP_PLUGIN_DIR . '/' . $t_mod2;
$t_base    = $t_mod . '/' . $t_mod . '.php';
foreach ( [ $t_dir, $t_dir2 ] as $t_d ) {
	if ( file_exists( $t_d ) || is_link( $t_d ) ) {
		echo 'FAIL 暫時資料夾 ' . basename( $t_d ) . " 已存在（上次沒清乾淨？），停止\n小計：PASS 0／FAIL 1／SKIP 0\n";
		exit( 1 );
	}
}

$t_posts      = [];
$t_terms      = [];
$t_users      = [];
$t_attach     = [];
$t_agent      = 0;
$t_db_group   = 0;
$t_local_keys = [];
$t_filters    = [];
$t_activated  = false;
$t_add        = static function ( string $hook, callable $fn, int $prio = 10, int $args = 1 ) use ( &$t_filters ): void {
	add_filter( $hook, $fn, $prio, $args );
	$t_filters[] = [ $hook, $fn, $prio ];
};
// 存進資料庫的 ACF 欄位群組不要順便寫成佈景裡的 acf-json 檔。
$t_add( 'acf/settings/json', '__return_false' );
$t_add(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		unset( $pre, $args );
		return new \WP_Error( 'ysmcp03_blocked', '測具擋掉對外連線：' . wp_parse_url( (string) $url, PHP_URL_HOST ) );
	},
	PHP_INT_MAX,
	3
);

// 重新收集模組註冊（照 selftest-register 的做法）。
$t_reload = static function (): void {
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleOptionGuard::reset();
	YSContentModels::reset();
	YSPostTools::reset_type_cache();
	YSModuleRegistrations::collect();
};

// ─── 暫時外掛與第二個模組的原始碼 ───
$t_src_main = <<<'PHP'
<?php
/**
 * Plugin Name: ysmcp03 fields module
 * Description: YS MCP 1.4.0 欄位層自我測試用的暫時外掛（tests/selftest-140f.php 建立，結束時停用並刪除）。
 * Version: 0.0.1
 */
defined( 'ABSPATH' ) || exit;

/**
 * 代購定價的計算：usd（輸入）或 ysmcp03_pp_usd × 匯率 → 台幣（無條件進位）。
 */
function ysmcp03_fm_compute( array $values, array $ctx ) {
	$GLOBALS['ysmcp03_fm_calls'][] = [ $values, $ctx ];
	$mode = $GLOBALS['ysmcp03_fm_mode'] ?? 'ok';
	if ( 'error' === $mode ) {
		return new \WP_Error( 'ysmcp03_no', 'ysmcp03 計算拒絕：匯率不合理' );
	}
	if ( 'throw' === $mode ) {
		throw new \RuntimeException( 'ysmcp03 計算例外' );
	}
	if ( 'bad_key' === $mode ) {
		return [ 'meta' => [ 'ysmcp03_not_declared' => 1 ] ];
	}
	if ( 'bad_prop' === $mode ) {
		return [ 'props' => [ 'stock_quantity' => 5 ] ];
	}
	if ( 'bad_shape' === $mode ) {
		return [ 'meta' => [], 'extra' => 1 ];
	}
	if ( 'clear' === $mode ) {
		return [ 'meta' => [ 'ysmcp03_pp_twd' => null ] ];
	}
	$usd  = isset( $values['usd'] ) ? (float) $values['usd'] : ( isset( $values['ysmcp03_pp_usd'] ) ? (float) $values['ysmcp03_pp_usd'] : (float) ( $ctx['existing']['ysmcp03_pp_usd'] ?? 0 ) );
	$rate = isset( $values['ysmcp03_pp_rate'] ) ? (float) $values['ysmcp03_pp_rate'] : (float) ( $ctx['existing']['ysmcp03_pp_rate'] ?? 32 );
	$twd  = (int) ceil( $usd * $rate );
	$out  = [ 'meta' => [ 'ysmcp03_pp_usd' => $usd, 'ysmcp03_pp_twd' => $twd ] ];
	if ( 'props' === $mode ) {
		$out['props'] = [ 'regular_price' => (string) $twd ];
	}
	return $out;
}

add_action(
	'ys_mcp_register',
	static function ( $registrar ) {
		$cfg = $GLOBALS['ysmcp03_fm_cfg'] ?? null;
		if ( is_array( $cfg ) ) {
			$GLOBALS['ysmcp03_fm_result'] = $registrar->module( 'ysmcp03-fields-module', $cfg );
		}
	}
);
PHP;
$t_src_mod2 = <<<'PHP'
<?php
/**
 * ysmcp03 欄位層自我測試的第二個模組（tests/selftest-140f.php 建立、結束時刪除；沒有外掛標頭，只 include 進這個程序）。
 */
defined( 'ABSPATH' ) || exit;

add_action(
	'ys_mcp_register',
	static function ( $registrar ) {
		$cfg = $GLOBALS['ysmcp03_fm2_cfg'] ?? null;
		if ( is_array( $cfg ) ) {
			$GLOBALS['ysmcp03_fm2_result'] = $registrar->module( 'ysmcp03-fields-module2', $cfg );
		}
	},
	20
);
PHP;

// 測具自己的 compute（不在模組資料夾裡：拿來測歸屬核對）。
$GLOBALS['ysmcp03_fm_foreign'] = static function ( array $values, array $ctx ): array {
	unset( $ctx );
	return [ 'meta' => $values ];
};

$t_mod_cfg = static function ( string $tag ) {
	return [
		'contract' => 1,
		'name'     => 'ysmcp03 欄位模組',
		'fields'   => [
			'pricing'  => [
				'label'       => '代購定價',
				'object_type' => 'post',
				'subtypes'    => [ 'product', 'post' ],
				'fields'      => [
					'ysmcp03_pp_usd'    => [ 'type' => 'number', 'label' => '美金', 'schema' => [ 'type' => 'number', 'minimum' => 0 ], 'description' => '商品的美金原價' ],
					'ysmcp03_pp_rate'   => [ 'type' => 'number', 'label' => '匯率', 'schema' => [ 'type' => 'number', 'minimum' => 1, 'maximum' => 100 ] ],
					'ysmcp03_pp_twd'    => [ 'type' => 'number', 'label' => '台幣售價', 'writable' => false ],
					'_price'            => [ 'type' => 'number', 'label' => '受保護' ],
					'rank_math_title'   => [ 'type' => 'text', 'label' => 'Rank Math' ],
					'ysmcp03_api_token' => [ 'type' => 'text', 'label' => '秘密' ],
					'ysmcp03_shared'    => [ 'type' => 'text', 'label' => '兩個模組都宣告' ],
				],
				'input'       => [
					'usd' => [ 'type' => 'number', 'label' => '美金（輸入）', 'schema' => [ 'type' => 'number', 'minimum' => 0 ] ],
				],
				'compute'     => 'ysmcp03_fm_compute',
			],
			'note'     => [
				'label'       => '備註',
				'object_type' => 'post',
				'subtypes'    => [ 'post' ],
				'fields'      => [
					'ysmcp03_fm_note'  => [ 'type' => 'text', 'label' => '備註' ],
					'ysmcp03_fm_phone' => [ 'type' => 'text', 'label' => '聯絡電話' ],
					'ysmcp03_fm_req'   => [ 'type' => 'text', 'label' => '必填', 'required' => true ],
					'ysmcp03_fm_level' => [ 'type' => 'select', 'label' => '等級', 'options' => [ 'a' => 'A', 'b' => 'B' ] ],
					'ysmcp03_fm_post'  => [ 'type' => 'post', 'label' => '相關文章' ],
					'ysmcp03_fm_img'   => [ 'type' => 'image', 'label' => '圖片' ],
				],
			],
			'termgrp'  => [
				'object_type'   => 'term',
				'subtypes'      => [ 'category' ],
				'fields'        => [ 'ysmcp03_fm_tcolor' => [ 'type' => 'color', 'label' => '顏色' ] ],
				'self_editable' => true,
			],
			'usergrp'  => [
				'object_type' => 'user',
				'fields'      => [ 'ysmcp03_fm_ulevel' => [ 'type' => 'select', 'options' => [ 'x' => 'X', 'y' => 'Y' ] ] ],
			],
			'userself' => [
				'object_type'   => 'user',
				'fields'        => [ 'ysmcp03_fm_unick' => [ 'type' => 'text', 'label' => '暱稱' ] ],
				'self_editable' => true,
			],
			'orders'   => [
				'object_type' => 'post',
				'subtypes'    => [ 'shop_order' ],
				'fields'      => [ 'ysmcp03_fm_order' => [ 'type' => 'text' ] ],
			],
			'foreign'  => [
				'object_type' => 'post',
				'subtypes'    => [ 'post' ],
				'fields'      => [ 'ysmcp03_fm_foreign' => [ 'type' => 'text' ] ],
				'compute'     => $GLOBALS['ysmcp03_fm_foreign'],
			],
			'noinput'  => [
				'object_type' => 'post',
				'subtypes'    => [ 'page' ],
				'fields'      => [ 'ysmcp03_fm_page' => [ 'type' => 'text' ] ],
				'input'       => [ 'x' => [ 'type' => 'text' ] ],
			],
			'BadName!' => [
				'object_type' => 'post',
				'subtypes'    => [ 'post' ],
				'fields'      => [ 'ysmcp03_fm_bad' => [ 'type' => 'text' ] ],
			],
			'badtype'  => [
				'object_type' => 'post',
				'subtypes'    => [ 'post' ],
				'fields'      => [ 'ysmcp03_fm_badtype' => [ 'type' => 'repeater' ] ],
			],
			'tag'      => [
				'object_type' => 'post',
				'subtypes'    => [ 'post' ],
				'fields'      => [ 'ysmcp03_fm_tag_' . substr( md5( $tag ), 0, 4 ) => [ 'type' => 'text' ] ],
			],
		],
	];
};
$t_mod2_cfg = [
	'contract' => 1,
	'name'     => 'ysmcp03 欄位模組二',
	'fields'   => [
		'dup' => [
			'object_type' => 'post',
			'subtypes'    => [ 'post' ],
			'fields'      => [
				'ysmcp03_shared'  => [ 'type' => 'text' ],
				'ysmcp03_fm2_own' => [ 'type' => 'text' ],
			],
		],
	],
];

// 測具自己的提供者（filter 加的）：撞名前綴、寫到一半失敗。
$t_provider_x = new class() implements YSFieldProvider {
	public function id(): string {
		return 'ysmcp03x';
	}
	public function supports( string $object_type, string $subtype ): bool {
		return 'post' === $object_type && 'post' === $subtype;
	}
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		return [
			[ 'name' => 'ysmcp03_fm_note', 'label' => '撞名', 'type' => 'text', 'writable' => false, 'readonly_reason' => 'ysmcp03', 'storage' => [ 'kind' => 'custom', 'key' => 'x' ] ],
			[ 'name' => 'ysmcp03x_fail', 'label' => '會失敗', 'type' => 'text', 'writable' => true, 'storage' => [ 'kind' => 'meta', 'key' => '_ysmcp03x_fail' ] ],
			[ 'name' => 'ysmcp03x_secret', 'label' => '漏遮', 'type' => 'text', 'writable' => false, 'secret' => true, 'storage' => [ 'kind' => 'custom', 'key' => 'y' ] ],
		];
	}
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		$out = [];
		foreach ( $names as $n ) {
			if ( 'ysmcp03x_fail' === $n ) {
				$out[ $n ] = (int) $object_id > 0 ? get_post_meta( (int) $object_id, '_ysmcp03x_fail', true ) : '';
			} elseif ( 'ysmcp03x_secret' === $n ) {
				$out[ $n ] = 'raw-secret-value'; // 故意不遮：登錄要補遮。
			}
		}
		return $out;
	}
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		return [ 'prepared' => $values, 'errors' => [], 'warnings' => [ 'ysmcp03x 警告' ] ];
	}
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		foreach ( $prepared as $n => $v ) {
			update_post_meta( (int) $object_id, '_ysmcp03x_fail', $v ); // 先寫一半。
		}
		return empty( $GLOBALS['ysmcp03x_fail'] ) ? true : new \WP_Error( 'ysmcp03x_failed', 'ysmcp03x 故意失敗' );
	}
};
$t_provider_y = new class() implements YSFieldProvider {
	public function id(): string {
		return 'ysmcp03y';
	}
	public function supports( string $object_type, string $subtype ): bool {
		return 'post' === $object_type && 'post' === $subtype;
	}
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		return [ [ 'name' => 'ysmcp03_acf_text', 'label' => '排在最前', 'type' => 'text', 'writable' => false, 'storage' => [ 'kind' => 'custom', 'key' => 'z' ] ] ];
	}
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		return [];
	}
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		return [ 'prepared' => [], 'errors' => [], 'warnings' => [] ];
	}
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		return true;
	}
};
$t_with_x = static function ( $list ) use ( $t_provider_x ) {
	$list[] = $t_provider_x;
	return $list;
};
$t_with_y = static function ( $list ) use ( $t_provider_y ) {
	array_unshift( $list, $t_provider_y );
	return $list;
};

try {
	/* ───── 0 準備 ───── */
	$made = wp_mkdir_p( $t_dir ) && false !== file_put_contents( $t_dir . '/' . $t_mod . '.php', $t_src_main ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		&& wp_mkdir_p( $t_dir2 ) && false !== file_put_contents( $t_dir2 . '/' . $t_mod2 . '.php', $t_src_mod2 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	if ( ! $made ) {
		throw new \RuntimeException( '建不了暫時外掛資料夾' );
	}
	wp_clean_plugins_cache( false );
	$act = activate_plugin( $t_base, '', false, true );
	$t_activated = ! is_wp_error( $act );
	$t_ok( '[0] 暫時外掛 ysmcp03-fields-module 啟用', $t_activated && is_plugin_active( $t_base ), $t_msg( $act ) );
	require_once $t_dir2 . '/' . $t_mod2 . '.php';

	// 已註冊的 meta（只在這個程序裡）。
	register_post_meta( 'post', 'ysmcp03_meta_num', [ 'type' => 'number', 'single' => true, 'show_in_rest' => true, 'description' => 'ysmcp03 數字' ] );
	register_post_meta( 'post', 'ysmcp03_meta_tags', [ 'type' => 'string', 'single' => false, 'show_in_rest' => true ] );
	register_post_meta( 'post', 'ysmcp03_meta_auth', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true, 'auth_callback' => static fn() => current_user_can( 'manage_options' ) ] );
	register_post_meta( 'post', 'ysmcp03_meta_phone', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true ] );
	register_post_meta( 'post', 'ysmcp03_dup_meta_acf', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true ] );
	register_post_meta( 'post', '_wp_ysmcp03_prot', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true, 'auth_callback' => '__return_true' ] );
	register_post_meta( 'product', 'ysmcp03_pp_rate', [ 'type' => 'number', 'single' => true, 'show_in_rest' => true ] );
	register_term_meta( 'category', 'ysmcp03_tmeta', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true ] );
	register_meta( 'user', 'ysmcp03_umeta', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true ] );

	// 測試資料。
	$cat = wp_insert_term( $t_tag . '-cat', 'category', [ 'slug' => $t_tag . '-cat' ] );
	if ( is_wp_error( $cat ) ) {
		throw new \RuntimeException( '建分類失敗：' . $cat->get_error_message() );
	}
	$t_terms[]  = (int) $cat['term_id'];
	$t_cat      = (int) $cat['term_id'];
	// 標籤兩個（save_terms 的 taxonomy 欄位用）。
	$t_tags = [];
	foreach ( [ 'tag-a', 'tag-b' ] as $suffix ) {
		$tg = wp_insert_term( $t_tag . '-' . $suffix, 'post_tag', [ 'slug' => $t_tag . '-' . $suffix ] );
		if ( is_wp_error( $tg ) ) {
			throw new \RuntimeException( '建標籤失敗：' . $tg->get_error_message() );
		}
		$t_terms[] = (int) $tg['term_id'];
		$t_tags[]  = (int) $tg['term_id'];
	}
	$author     = wp_insert_user( [ 'user_login' => $t_tag . '-author', 'user_pass' => wp_generate_password( 24 ), 'user_email' => $t_tag . '-author@example.com', 'role' => 'author', 'display_name' => $t_tag . '-author' ] );
	if ( is_wp_error( $author ) ) {
		throw new \RuntimeException( '建帳號失敗：' . $author->get_error_message() );
	}
	$t_users[]  = (int) $author;
	$t_author   = (int) $author;
	$mk_post    = static function ( string $suffix, string $status, string $type = 'post', int $author_id = 0, array $cats = [] ) use ( $t_tag, &$t_posts, $t_admin ): int {
		$id = wp_insert_post(
			[
				'post_title'    => $t_tag . '-' . $suffix,
				'post_status'   => $status,
				'post_type'     => $type,
				'post_author'   => $author_id > 0 ? $author_id : $t_admin,
				'post_category' => $cats,
			],
			true
		);
		if ( is_wp_error( $id ) ) {
			throw new \RuntimeException( '建文章失敗：' . $id->get_error_message() );
		}
		$t_posts[] = (int) $id;
		return (int) $id;
	};
	$t_draft   = $mk_post( 'draft', 'draft', 'post', 0, [ $t_cat ] );
	$t_pub     = $mk_post( 'pub', 'publish' );
	$t_plain   = $mk_post( 'plain', 'draft' );
	$t_mine    = $mk_post( 'author-own', 'draft', 'post', $t_author );
	$t_mine2   = $mk_post( 'author-own2', 'draft', 'post', $t_author );
	$t_page    = $mk_post( 'page', 'draft', 'page' );
	$t_trash   = $mk_post( 'trash', 'draft' );
	wp_trash_post( $t_trash );
	// 附件（圖片與一般檔案；只建資料列，不上傳檔案）。
	// 附件要有 _wp_attached_file（wp_attachment_is_image 會看）；檔案本身不存在也沒關係（只比 MIME 與副檔名）。
	$mk_attach = static function ( string $suffix, string $mime, int $parent = 0 ) use ( $t_tag, &$t_attach ): int {
		$file = $t_tag . '-' . $suffix . ( 'image/png' === $mime ? '.png' : '.pdf' );
		$id   = wp_insert_attachment( [ 'post_title' => $t_tag . '-' . $suffix, 'post_mime_type' => $mime, 'post_status' => 'inherit', 'guid' => 'https://example.com/' . $file ], $file, $parent, true );
		if ( is_wp_error( $id ) ) {
			throw new \RuntimeException( '建附件失敗：' . $id->get_error_message() );
		}
		$t_attach[] = (int) $id;
		return (int) $id;
	};
	$t_img  = $mk_attach( 'img', 'image/png' );
	$t_pdf  = $mk_attach( 'pdf', 'application/pdf' );
	// 管理員的私密文章與附在上面的圖片（作者讀不到：read_post 擋）。
	$t_priv     = $mk_post( 'private', 'private' );
	$t_img_priv = $mk_attach( 'img-priv', 'image/png', $t_priv );
	// 一直不附加到文章的圖片（ACF 的圖片欄位寫入時會把沒附加的附件附到那篇文章，之後就跟著文章的狀態）。
	$t_img_free = $mk_attach( 'img-free', 'image/png' );
	$t_prod = 0;
	if ( $t_has_wc ) {
		$p = new \WC_Product_Simple();
		$p->set_name( $t_tag . '-product' );
		$p->set_status( 'draft' );
		$p->set_regular_price( '100' );
		$t_prod    = (int) $p->save();
		$t_posts[] = $t_prod;
	}

	// ACF 本機欄位群組（不進資料庫）。
	$f  = static fn( string $name, string $type, array $extra = [] ): array => [ 'key' => 'field_ysmcp03_' . $name, 'name' => 'ysmcp03_acf_' . $name, 'label' => 'ysmcp03 ' . $name, 'type' => $type ] + $extra;
	$groups = [
		[
			'key'      => 'group_ysmcp03_post',
			'title'    => 'ysmcp03 文章欄位',
			'fields'   => [
				$f( 'text', 'text', [ 'maxlength' => 50 ] ),
				$f( 'req', 'text', [ 'required' => 1 ] ),
				$f( 'num', 'number', [ 'min' => 0, 'max' => 100 ] ),
				$f( 'bool', 'true_false' ),
				$f( 'sel', 'select', [ 'choices' => [ 'a' => 'A', 'b' => 'B', 'c' => 'C' ] ] ),
				$f( 'msel', 'select', [ 'choices' => [ 'a' => 'A', 'b' => 'B' ], 'multiple' => 1 ] ),
				$f( 'chk', 'checkbox', [ 'choices' => [ 'x' => 'X', 'y' => 'Y' ] ] ),
				$f( 'radio', 'radio', [ 'choices' => [ 'r1' => 'R1', 'r2' => 'R2' ] ] ),
				$f( 'date', 'date_picker' ),
				$f( 'dt', 'date_time_picker' ),
				$f( 'time', 'time_picker' ),
				$f( 'img', 'image' ),
				$f( 'file', 'file' ),
				$f( 'post', 'post_object', [ 'post_type' => [ 'page' ] ] ),
				$f( 'rel', 'relationship', [ 'post_type' => [ 'post', 'page' ], 'max' => 2 ] ),
				$f( 'tax', 'taxonomy', [ 'taxonomy' => 'category', 'field_type' => 'checkbox', 'save_terms' => 0, 'load_terms' => 0 ] ),
				$f( 'user', 'user' ),
				$f( 'link', 'link' ),
				$f( 'email', 'email' ),
				$f( 'url', 'url' ),
				$f( 'pass', 'password' ),
				$f( 'html', 'wysiwyg' ),
				$f( 'icon', 'icon_picker' ),
				$f( 'msg', 'message', [ 'message' => 'ysmcp03' ] ),
				$f(
					'group',
					'group',
					[
						'sub_fields' => [
							[ 'key' => 'field_ysmcp03_g_text', 'name' => 'g_text', 'label' => 'g text', 'type' => 'text' ],
							[ 'key' => 'field_ysmcp03_g_date', 'name' => 'g_date', 'label' => 'g date', 'type' => 'date_picker' ],
							[ 'key' => 'field_ysmcp03_g_phone', 'name' => 'g_phone', 'label' => 'g phone', 'type' => 'text' ],
						],
					]
				),
				[ 'key' => 'field_ysmcp03_dupmeta', 'name' => 'ysmcp03_dup_meta_acf', 'label' => 'ysmcp03 dup', 'type' => 'text' ],
				$f( 'taxst', 'taxonomy', [ 'taxonomy' => 'post_tag', 'field_type' => 'checkbox', 'save_terms' => 1, 'load_terms' => 0 ] ),
				$f( 'reqbool', 'true_false', [ 'required' => 1 ] ),
			],
			'location' => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ] ] ],
		],
		[
			'key'      => 'group_ysmcp03_cat',
			'title'    => 'ysmcp03 只給某分類',
			'fields'   => [ $f( 'catonly', 'text' ) ],
			'location' => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ], [ 'param' => 'post_category', 'operator' => '==', 'value' => 'category:' . $t_tag . '-cat' ] ] ],
		],
		[
			'key'      => 'group_ysmcp03_product',
			'title'    => 'ysmcp03 商品欄位',
			'fields'   => [
				[ 'key' => 'field_ysmcp03_ppusd', 'name' => 'ysmcp03_pp_usd', 'label' => 'ACF 美金', 'type' => 'number' ],
				$f( 'prod', 'text' ),
			],
			'location' => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'product' ] ] ],
		],
		[
			'key'      => 'group_ysmcp03_term',
			'title'    => 'ysmcp03 分類欄位',
			'fields'   => [ $f( 'tnote', 'text' ), $f( 'tflag', 'true_false' ) ],
			'location' => [ [ [ 'param' => 'taxonomy', 'operator' => '==', 'value' => 'category' ] ] ],
		],
		[
			'key'      => 'group_ysmcp03_user',
			'title'    => 'ysmcp03 使用者欄位',
			'fields'   => [ $f( 'u_phone', 'text' ), $f( 'unote', 'text' ) ],
			'location' => [ [ [ 'param' => 'user_form', 'operator' => '==', 'value' => 'all' ] ] ],
		],
		[
			// ACF 雙向關聯：文章的 birel 選了別的文章，ACF 也把這篇寫進對方的 birel（對方欄位就是自己）。
			'key'      => 'group_ysmcp03_bidi',
			'title'    => 'ysmcp03 雙向關聯',
			'fields'   => [
				$f( 'birel', 'relationship', [ 'post_type' => [ 'post' ], 'bidirectional' => 1, 'bidirectional_target' => [ 'field_ysmcp03_birel' ] ] ),
				$f( 'bigrp', 'group', [ 'sub_fields' => [ [ 'key' => 'field_ysmcp03_bg_rel', 'name' => 'bg_rel', 'label' => 'bg rel', 'type' => 'relationship', 'post_type' => [ 'post' ], 'bidirectional' => 1, 'bidirectional_target' => [ 'field_ysmcp03_birel' ] ] ] ] ),
			],
			'location' => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ] ] ],
		],
	];
	foreach ( $groups as $g ) {
		acf_add_local_field_group( $g );
		$t_local_keys[] = $g['key'];
	}
	// 存進資料庫的欄位群組（頁面用）：讀得到、結尾刪掉。
	$imported   = acf_import_field_group(
		[
			'key'      => 'group_ysmcp03_db_' . substr( md5( $t_tag ), 0, 6 ),
			'title'    => $t_tag . '-db-group',
			'fields'   => [ [ 'key' => 'field_ysmcp03_db_' . substr( md5( $t_tag ), 0, 6 ), 'name' => 'ysmcp03_acf_dbtext', 'label' => 'ysmcp03 db text', 'type' => 'text' ] ],
			'location' => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ] ] ],
		]
	);
	$t_db_group = is_array( $imported ) ? (int) ( $imported['ID'] ?? 0 ) : 0;
	$t_ok( '[0] ACF 存進資料庫的欄位群組建立', $t_db_group > 0 && 'acf-field-group' === get_post_type( $t_db_group ), $t_json( $imported ) );

	$GLOBALS['ysmcp03_fm_cfg']  = $t_mod_cfg( $t_tag );
	$GLOBALS['ysmcp03_fm2_cfg'] = $t_mod2_cfg;
	$t_reload();

	/* ───── 3a 模組宣告的核對 ───── */
	$mod  = YSModuleRegistrations::module( $t_mod );
	$mod2 = YSModuleRegistrations::module( $t_mod2 );
	$rej  = static function ( ?array $m, string $item ): string {
		foreach ( (array) ( $m['rejected'] ?? [] ) as $row ) {
			if ( 'fields' === $row['section'] && $item === $row['item'] ) {
				return (string) $row['reason'];
			}
		}
		return '';
	};
	$t_ok( '[3] 模組註冊收下、在模組清單裡', is_array( $mod ) && YSModuleRegistrations::is_active( $t_mod ) && is_array( $mod2 ) && YSModuleRegistrations::is_active( $t_mod2 ), $t_json( [ $mod['status'] ?? null, $mod2['status'] ?? null, YSModuleRegistrations::errors() ] ) );
	$unknown = array_filter( YSModuleRegistrations::errors(), static fn( $e ) => in_array( $e['slug'] ?? '', [ 'ysmcp03-fields-module', 'ysmcp03-fields-module2' ], true ) && 'unknown_key' === ( $e['code'] ?? '' ) );
	$t_ok( '[3] fields 是認得的鍵（不記 unknown_key）', [] === $unknown, $t_json( $unknown ) );
	$acc = (array) ( $mod['fields'] ?? [] );
	$t_ok( '[3] 採用的群組：pricing、note、termgrp、usergrp、userself、noinput、tag（orders、foreign、BadName!、badtype 整組不收）', [ 'pricing', 'note', 'termgrp', 'usergrp', 'userself', 'noinput', 'tag' ] === array_keys( $acc ), $t_json( [ array_keys( $acc ), $mod['rejected'] ?? null ] ) );
	$t_ok( '[3] self_editable：只收 user 群組的 true（termgrp 的拒收這一項、群組照收；usergrp 沒宣告＝false）', true === ( $acc['userself']['self_editable'] ?? null ) && false === ( $acc['usergrp']['self_editable'] ?? null ) && false === ( $acc['termgrp']['self_editable'] ?? null ) && false !== strpos( $rej( $mod, 'termgrp.self_editable' ), 'user' ), $t_json( [ $acc['userself'] ?? null, $rej( $mod, 'termgrp.self_editable' ) ] ) );
	$t_ok( '[3] 受保護鍵 _price 拒收（WooCommerce 內部）', false !== strpos( $rej( $mod, 'pricing._price' ), 'WooCommerce' ), $rej( $mod, 'pricing._price' ) );
	$t_ok( '[3] rank_math_* 拒收（Rank Math 工具管）', false !== strpos( $rej( $mod, 'pricing.rank_math_title' ), 'Rank Math' ), $rej( $mod, 'pricing.rank_math_title' ) );
	$t_ok( '[3] 看起來是秘密的鍵拒收', false !== strpos( $rej( $mod, 'pricing.ysmcp03_api_token' ), '秘密' ), $rej( $mod, 'pricing.ysmcp03_api_token' ) );
	$t_ok( '[3] 兩個模組宣告同一個鍵：兩邊都拒收', '' !== $rej( $mod, 'pricing.ysmcp03_shared' ) && '' !== $rej( $mod2, 'dup.ysmcp03_shared' ) && isset( $mod2['fields']['dup']['fields']['ysmcp03_fm2_own'] ) && ! isset( $acc['pricing']['fields']['ysmcp03_shared'] ), $t_json( [ $rej( $mod, 'pricing.ysmcp03_shared' ), $rej( $mod2, 'dup.ysmcp03_shared' ) ] ) );
	$t_ok( '[3] 交易類型（shop_order）當 subtypes 拒收', post_type_exists( 'shop_order' ) ? false !== strpos( $rej( $mod, 'orders.subtypes' ), '交易' ) : '' !== $rej( $mod, 'orders.subtypes' ), $rej( $mod, 'orders.subtypes' ) );
	$t_ok( '[3] compute 不在模組資料夾裡：整組拒收', false !== strpos( $rej( $mod, 'foreign.compute' ), '資料夾' ), $rej( $mod, 'foreign.compute' ) );
	$t_ok( '[3] 沒有 compute 的 input 拒收、欄位照收', false !== strpos( $rej( $mod, 'noinput.input.x' ), 'compute' ) && isset( $acc['noinput']['fields']['ysmcp03_fm_page'] ) && [] === ( $acc['noinput']['input'] ?? null ), $t_json( [ $rej( $mod, 'noinput.input.x' ), $acc['noinput'] ?? null ] ) );
	$t_ok( '[3] 群組的 compute 與 input 收下（pricing）、必填與 options 保留（note）', is_callable( $acc['pricing']['compute'] ?? null ) && isset( $acc['pricing']['input']['usd'] ) && true === ( $acc['note']['fields']['ysmcp03_fm_req']['required'] ?? null ) && [ 'a' => 'A', 'b' => 'B' ] === ( $acc['note']['fields']['ysmcp03_fm_level']['options'] ?? null ) && false === ( $acc['pricing']['fields']['ysmcp03_pp_twd']['writable'] ?? null ) );
	$t_ok( '[3] 群組代稱格式不對、不支援的型別（repeater）拒收', '' !== $rej( $mod, 'BadName!' ) && '' !== $rej( $mod, 'badtype.ysmcp03_fm_badtype' ), $t_json( [ $rej( $mod, 'BadName!' ), $rej( $mod, 'badtype.ysmcp03_fm_badtype' ) ] ) );
	$t_ok( '[3] key_problem：_wp_、_edit_、ys_mcp_、_ys_mcp_、_elementor_、total_sales 都是受保護鍵', '' !== YSModuleFieldDecl::key_problem( '_wp_x' ) && '' !== YSModuleFieldDecl::key_problem( '_edit_lock' ) && '' !== YSModuleFieldDecl::key_problem( 'ys_mcp_x' ) && '' !== YSModuleFieldDecl::key_problem( '_ys_mcp_x' ) && '' !== YSModuleFieldDecl::key_problem( '_elementor_data' ) && '' !== YSModuleFieldDecl::key_problem( 'total_sales' ) && '' === YSModuleFieldDecl::key_problem( 'pp_usd_amount' ) );
}  catch ( \Throwable $e ) {
	$t_ok( '[準備] 例外 ' . get_class( $e ), false, $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
	$t_prepare_failed = true;
}

if ( empty( $t_prepare_failed ) ) {
	try {
		/* ───── 1 登錄 ───── */
		$ids = array_keys( YSFieldRegistry::providers() );
		$t_ok( '[1] 提供者順序：meta → module:<代稱> → acf', 'meta' === ( $ids[0] ?? '' ) && in_array( 'module:' . $t_mod, $ids, true ) && in_array( 'acf', $ids, true ) && array_search( 'module:' . $t_mod, $ids, true ) < array_search( 'acf', $ids, true ), $t_json( $ids ) );
		$t_add( 'ys_mcp_field_providers', $t_with_x );
		$ids2 = array_keys( YSFieldRegistry::providers() );
		$t_ok( '[1] filter ys_mcp_field_providers 加的提供者排在最後', 'ysmcp03x' === end( $ids2 ), $t_json( $ids2 ) );
		$schema = array_column( YSFieldRegistry::schema( 'post', 'post', $t_draft ), null, 'name' );
		$t_ok( '[1] 同一個 meta 鍵：ACF 蓋過 meta（ysmcp03_dup_meta_acf 只列一次、提供者 acf）', 'acf' === ( $schema['ysmcp03_dup_meta_acf']['provider'] ?? '' ) && 1 === count( array_filter( array_keys( $schema ), static fn( $n ) => false !== strpos( $n, 'ysmcp03_dup_meta_acf' ) ) ), $t_json( $schema['ysmcp03_dup_meta_acf'] ?? null ) );
		$t_ok( '[1] 撞名（儲存位置不同）：先來的留原名、後來的加 <提供者>: 前綴', 'module:' . $t_mod === ( $schema['ysmcp03_fm_note']['provider'] ?? '' ) && 'ysmcp03x' === ( $schema['ysmcp03x:ysmcp03_fm_note']['provider'] ?? '' ), $t_json( array_values( array_filter( array_keys( $schema ), static fn( $n ) => false !== strpos( $n, 'fm_note' ) ) ) ) );
		$vals = YSFieldRegistry::get( 'post', 'post', $t_draft, [ 'ysmcp03x_secret' ] );
		$t_ok( '[1] 提供者漏遮的秘密欄位，登錄補遮', isset( $vals['ysmcp03x_secret'] ) && 0 === strpos( (string) $vals['ysmcp03x_secret'], '[ys-mcp-masked' ), $t_json( $vals ) );
		$keys = [ 'name', 'provider', 'label', 'type', 'required', 'options', 'schema', 'writable', 'readonly_reason', 'pii', 'secret', 'storage', 'description' ];
		$t_ok( '[1] 每個欄位定義都有 §2 的鍵、type 在清單裡', [] === array_filter( $schema, static fn( $d ) => array_keys( $d ) !== $keys || ! in_array( $d['type'], YSFieldRegistry::TYPES, true ) ), $t_json( array_keys( reset( $schema ) ) ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_nope' => 1, 'ysmcp03_acf_icon' => 'x', 'ysmcp03x:ysmcp03_fm_note' => 'y' ] );
		$t_ok( '[1] 不認得的名稱、只讀欄位（ACF icon_picker、提供者宣告只讀）回錯', [ 'ys_mcp_fields_unknown', 'ys_mcp_fields_readonly' ] === $t_codes( $p ) && 3 === count( $p['errors'] ) && [] === $p['prepared'], $t_json( $p['errors'] ) );
		$t_remove = static function ( string $hook, callable $fn ) use ( &$t_filters ): void {
			remove_filter( $hook, $fn, 10 );
			foreach ( $t_filters as $i => $row ) {
				if ( $row[0] === $hook && $row[1] === $fn ) {
					unset( $t_filters[ $i ] );
				}
			}
		};
		$t_add( 'ys_mcp_field_providers', $t_with_y );
		$schema_y = array_column( YSFieldRegistry::schema( 'post', 'post', $t_draft ), null, 'name' );
		$t_ok( '[1] 排在 ACF 前面的提供者佔了名稱：ACF 的欄位改名 acf:ysmcp03_acf_text', 'acf' === ( $schema_y['acf:ysmcp03_acf_text']['provider'] ?? '' ) && 'ysmcp03y' === ( $schema_y['ysmcp03_acf_text']['provider'] ?? '' ), $t_json( array_values( array_filter( array_keys( $schema_y ), static fn( $n ) => false !== strpos( $n, 'acf_text' ) ) ) ) );
		$py = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'acf:ysmcp03_acf_text' => 'ysmcp03 前綴' ] );
		$t_ok( '[1] 用加了前綴的名稱寫：交給 ACF、用 ACF 自己的名稱', [] === $py['errors'] && 'field_ysmcp03_text' === ( $py['prepared']['acf']['ysmcp03_acf_text']['key'] ?? '' ) && 'ysmcp03 前綴' === ( $py['after']['acf:ysmcp03_acf_text'] ?? '' ), $t_json( $py ) );
		$t_remove( 'ys_mcp_field_providers', $t_with_y );
		$t_ok( '[1] 交易類型、不存在的類型、垃圾桶、類型不符、user 帶 subtype 都回錯', is_wp_error( YSFieldAccess::resolve( 'post', 'shop_order', 0 ) ) && is_wp_error( YSFieldAccess::resolve( 'post', 'ysmcp03_none', 0 ) ) && 'ys_mcp_post_trashed' === $t_code( YSFieldTools::get( [ 'object_type' => 'post', 'object_id' => $t_trash ] ) ) && is_wp_error( YSFieldAccess::resolve( 'post', 'page', $t_draft ) ) && is_wp_error( YSFieldAccess::resolve( 'user', 'x', 1 ) ) && [] === YSFieldRegistry::schema( 'post', 'shop_order', 0 ) );
		$t_ok( '[1] subtype 空字串時從物件推出來', 'post' === ( YSFieldAccess::resolve( 'post', '', $t_draft )['subtype'] ?? '' ) && 'category' === ( YSFieldAccess::resolve( 'term', '', $t_cat )['subtype'] ?? '' ) );
		$t_ok( '[1] 商品變體開放給欄位層（商品有開放時）', ! $t_has_wc || in_array( 'product_variation', YSFieldAccess::post_types(), true ), $t_json( YSFieldAccess::post_types() ) );

		/* ───── 2 meta 提供者 ───── */
		$m = array_column( YSFieldRegistry::schema( 'post', 'post', $t_draft ), null, 'name' );
		$t_ok( '[2] 已註冊 meta：number→number、非單一值→陣列 schema', 'number' === ( $m['ysmcp03_meta_num']['type'] ?? '' ) && 'array' === ( $m['ysmcp03_meta_tags']['schema']['type'] ?? '' ) && 'meta' === ( $m['ysmcp03_meta_num']['provider'] ?? '' ) && 'ysmcp03 數字' === ( $m['ysmcp03_meta_num']['description'] ?? '' ) );
		$t_ok( '[2] 受保護鍵（_wp_*）只讀、寫明原因', false === ( $m['_wp_ysmcp03_prot']['writable'] ?? true ) && '' !== ( $m['_wp_ysmcp03_prot']['readonly_reason'] ?? '' ) );
		$t_ok( '[2] 個資鍵（phone）標 pii', true === ( $m['ysmcp03_meta_phone']['pii'] ?? false ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_meta_num' => '12.5', 'ysmcp03_meta_tags' => [ 'a', 'b' ] ] );
		$t_ok( '[2] 照 schema 清理（字串 12.5 → 數字）', [] === $p['errors'] && 12.5 === ( $p['prepared']['meta']['ysmcp03_meta_num'] ?? null ) && 12.5 === ( $p['after']['ysmcp03_meta_num'] ?? null ), $t_json( $p ) );
		$c = YSFieldRegistry::commit( 'post', 'post', $t_draft, $p );
		$t_ok( '[2] commit：單一值與非單一值都寫進去、讀得回來', true === $c && '12.5' === (string) get_post_meta( $t_draft, 'ysmcp03_meta_num', true ) && [ 'a', 'b' ] === get_post_meta( $t_draft, 'ysmcp03_meta_tags' ) && [ 'a', 'b' ] === ( YSFieldRegistry::get( 'post', 'post', $t_draft, [ 'ysmcp03_meta_tags' ] )['ysmcp03_meta_tags'] ?? null ), $t_msg( $c ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_meta_num' => 'abc' ] );
		$t_ok( '[2] 型別不對回錯', [ 'ys_mcp_fields_invalid' ] === $t_codes( $p ), $t_json( $p['errors'] ) );
		update_post_meta( $t_draft, 'ysmcp03_meta_phone', '0912345678' );
		$g1 = YSFieldRegistry::get( 'post', 'post', $t_draft, [ 'ysmcp03_meta_phone' ] );
		$g2 = YSFieldRegistry::get( 'post', 'post', $t_draft, [ 'ysmcp03_meta_phone' ], [ 'include_pii' => true ] );
		$t_ok( '[2] 個資沒有 include_pii 時遮蔽、有就顯示', 0 === strpos( (string) ( $g1['ysmcp03_meta_phone'] ?? '' ), '[ys-mcp-masked' ) && '0912345678' === ( $g2['ysmcp03_meta_phone'] ?? '' ), $t_json( [ $g1, $g2 ] ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_meta_phone' => $g1['ysmcp03_meta_phone'] ] );
		$t_ok( '[2] 遮蔽字串不能寫回', [ 'ys_mcp_masked_value' ] === $t_codes( $p ), $t_json( $p['errors'] ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_meta_num' => null ] );
		$t_ok( '[2] null＝刪除', [] === $p['errors'] && array_key_exists( 'ysmcp03_meta_num', $p['prepared']['meta'] ) && null === $p['prepared']['meta']['ysmcp03_meta_num'] && true === YSFieldRegistry::commit( 'post', 'post', $t_draft, $p ) && ! metadata_exists( 'post', $t_draft, 'ysmcp03_meta_num' ) );
		$ts = array_column( YSFieldRegistry::schema( 'term', 'category', $t_cat ), null, 'name' );
		$us = array_column( YSFieldRegistry::schema( 'user', '', $t_author ), null, 'name' );
		$t_ok( '[2] 分類項目與使用者的已註冊 meta 也列', 'meta' === ( $ts['ysmcp03_tmeta']['provider'] ?? '' ) && 'meta' === ( $us['ysmcp03_umeta']['provider'] ?? '' ) );
		$pt = YSFieldRegistry::prepare( 'term', 'category', $t_cat, [ 'ysmcp03_tmeta' => 'ysmcp03 分類 meta' ] );
		$t_ok( '[2] 分類項目 meta 寫入', [] === $pt['errors'] && true === YSFieldRegistry::commit( 'term', 'category', $t_cat, $pt ) && 'ysmcp03 分類 meta' === get_term_meta( $t_cat, 'ysmcp03_tmeta', true ) );

		/* ───── 3b 模組欄位與 compute ───── */
		$ms = array_column( YSFieldRegistry::schema( 'post', 'post', $t_draft ), null, 'name' );
		$t_ok( '[3] 模組欄位列在 schema：storage meta、輸入欄位 storage input、計算欄位只讀', 'meta' === ( $ms['ysmcp03_pp_usd']['storage']['kind'] ?? '' ) && 'input' === ( $ms['usd']['storage']['kind'] ?? '' ) && false === ( $ms['ysmcp03_pp_twd']['writable'] ?? true ) && 'module:' . $t_mod === ( $ms['ysmcp03_pp_usd']['provider'] ?? '' ), $t_json( [ $ms['usd'] ?? null, $ms['ysmcp03_pp_twd'] ?? null ] ) );
		$t_ok( '[3] 模組的 select 照 options 產生 enum、電話標 pii', [ 'a', 'b' ] === ( $ms['ysmcp03_fm_level']['schema']['enum'] ?? null ) && true === ( $ms['ysmcp03_fm_phone']['pii'] ?? false ) );
		$t_ok( '[3] 模組宣告的鍵蓋過已註冊 meta 與 ACF（商品的 ysmcp03_pp_rate、ysmcp03_pp_usd）', ! $t_has_wc || ( ( static function () use ( $t_mod ) {
			$s = array_column( YSFieldRegistry::schema( 'post', 'product', 0 ), null, 'name' );
			return 'module:' . $t_mod === ( $s['ysmcp03_pp_rate']['provider'] ?? '' ) && 'module:' . $t_mod === ( $s['ysmcp03_pp_usd']['provider'] ?? '' ) && ! isset( $s['acf:ysmcp03_pp_usd'] ) && 'acf' === ( $s['ysmcp03_acf_prod']['provider'] ?? '' );
		} )() ) );
		update_post_meta( $t_draft, 'ysmcp03_pp_rate', 30 );
		$GLOBALS['ysmcp03_fm_calls'] = [];
		$GLOBALS['ysmcp03_fm_mode']  = 'ok';
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'usd' => 10 ] );
		$call = $GLOBALS['ysmcp03_fm_calls'][0] ?? null;
		$t_ok( '[3] compute 收到這組送來的值（照 schema 清理過）與 ctx（object_id、object_type、subtype、group、existing）', is_array( $call ) && [ 'usd' ] === array_keys( $call[0] ) && 10.0 === (float) $call[0]['usd'] && $t_draft === ( $call[1]['object_id'] ?? 0 ) && 'post' === ( $call[1]['object_type'] ?? '' ) && 'post' === ( $call[1]['subtype'] ?? '' ) && 'pricing' === ( $call[1]['group'] ?? '' ) && 30 === (int) ( $call[1]['existing']['ysmcp03_pp_rate'] ?? 0 ) && array_key_exists( 'ysmcp03_pp_twd', (array) ( $call[1]['existing'] ?? [] ) ), $t_json( $call ) );
		$t_ok( '[3] compute 回的 meta 進 prepared 與 after（輸入欄位不在 after）', [] === $p['errors'] && 300 === (int) ( $p['prepared']['module:' . $t_mod]['ysmcp03_pp_twd'] ?? 0 ) && 300 === (int) ( $p['after']['ysmcp03_pp_twd'] ?? 0 ) && ! array_key_exists( 'usd', $p['after'] ), $t_json( $p ) );
		$t_ok( '[3] commit 寫進模組的鍵', true === YSFieldRegistry::commit( 'post', 'post', $t_draft, $p ) && '300' === (string) get_post_meta( $t_draft, 'ysmcp03_pp_twd', true ) && '10' === (string) get_post_meta( $t_draft, 'ysmcp03_pp_usd', true ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_pp_twd' => 1 ] );
		$t_ok( '[3] 計算欄位不能直接寫', [ 'ys_mcp_fields_readonly' ] === $t_codes( $p ), $t_json( $p['errors'] ) );
		foreach ( [ 'error' => '拒絕', 'throw' => '出錯', 'bad_key' => '沒宣告的鍵', 'bad_shape' => '格式不對' ] as $mode => $word ) {
			$GLOBALS['ysmcp03_fm_mode'] = $mode;
			$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'usd' => 11 ] );
			$t_ok( '[3] compute ' . $mode . '：回錯（' . $word . '）、prepared 是空的', [ 'ys_mcp_fields_compute' ] === $t_codes( $p ) && [] === ( $p['prepared']['module:' . $t_mod] ?? [] ) && false !== strpos( YSFieldRegistry::errors_text( $p['errors'] ), $word ), $t_json( $p['errors'] ) );
			if ( 'throw' === $mode ) {
				$t_ok( '[3] compute 拋例外：例外原文不回給 AI（只寫進伺服器的 error_log）', false === strpos( YSFieldRegistry::errors_text( $p['errors'] ), 'ysmcp03 計算例外' ), $t_json( $p['errors'] ) );
			}
		}
		// 欄位層自己的檔案：出現 getMessage() 的行都要是寫 error_log（例外原文不回給 AI）。
		$t_ok(
			'[3] 欄位層的檔案沒有把例外原文回給 AI（getMessage() 只出現在 error_log 那行）',
			( static function (): bool {
				$bad = [];
				foreach ( [ YSAcfFieldProvider::class, YSFieldRegistry::class, YSFieldAccess::class, YSModuleFieldDecl::class, YSFieldTools::class, \YangSheep\MCP\Fields\YSModuleFieldProvider::class, \YangSheep\MCP\Fields\YSMetaFieldProvider::class ] as $class ) {
					foreach ( (array) file( (string) ( new \ReflectionClass( $class ) )->getFileName() ) as $n => $line ) {
						if ( false !== strpos( (string) $line, 'getMessage(' ) && false === strpos( (string) $line, 'error_log(' ) ) {
							$bad[] = $class . ':' . ( $n + 1 );
						}
					}
				}
				return [] === $bad;
			} )()
		);
		$GLOBALS['ysmcp03_fm_mode'] = 'bad_prop';
		if ( $t_has_wc && $t_prod > 0 ) {
			$p = YSFieldRegistry::prepare( 'post', 'product', $t_prod, [ 'usd' => 11 ] );
			$t_ok( '[3] compute 回不開放的 props（stock_quantity）回錯', [ 'ys_mcp_fields_props' ] === $t_codes( $p ) && false !== strpos( YSFieldRegistry::errors_text( $p['errors'] ), 'stock_quantity' ), $t_json( $p['errors'] ) );
		} else {
			$t_skipf( '[3] compute 回不開放的 props', '沒有 WooCommerce' );
		}
		$GLOBALS['ysmcp03_fm_mode'] = 'props';
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'usd' => 11 ] );
		$t_ok( '[3] props 只能用在商品（文章上回錯）', [ 'ys_mcp_fields_props' ] === $t_codes( $p ), $t_json( $p['errors'] ) );
		$GLOBALS['ysmcp03_fm_mode'] = 'ok';
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_fm_req' => null, 'ysmcp03_fm_level' => 'z' ] );
		$t_ok( '[3] 必填不能清空、select 只收 options', [ 'ys_mcp_fields_required', 'ys_mcp_fields_invalid' ] === $t_codes( $p ), $t_json( $p['errors'] ) );
		$p = YSFieldRegistry::prepare( 'term', 'category', $t_cat, [ 'ysmcp03_fm_tcolor' => '#112233' ] );
		$u = YSFieldRegistry::prepare( 'user', '', $t_author, [ 'ysmcp03_fm_ulevel' => 'y' ] );
		$t_ok( '[3] 模組欄位用在分類項目與使用者', [] === $p['errors'] && true === YSFieldRegistry::commit( 'term', 'category', $t_cat, $p ) && '#112233' === get_term_meta( $t_cat, 'ysmcp03_fm_tcolor', true ) && [] === $u['errors'] && true === YSFieldRegistry::commit( 'user', '', $t_author, $u ) && 'y' === get_user_meta( $t_author, 'ysmcp03_fm_ulevel', true ), $t_json( [ $p['errors'], $u['errors'] ] ) );
		$t_ok( '[3] 模組沒宣告這個物件類型時不出現（頁面只有 noinput 群組的欄位）', ( static function () use ( $t_page ) {
			$s = array_column( YSFieldRegistry::schema( 'post', 'page', $t_page ), null, 'name' );
			return isset( $s['ysmcp03_fm_page'] ) && ! isset( $s['ysmcp03_pp_usd'] ) && ! isset( $s['x'] );
		} )() );

		/* ───── 4 ACF ───── */
		$a = array_column( YSFieldRegistry::schema( 'post', 'post', $t_draft ), null, 'name' );
		$b = array_column( YSFieldRegistry::schema( 'post', 'post', $t_plain ), null, 'name' );
		$t_ok( '[4] 位置規則：分類限定的群組只出現在那個分類的文章', isset( $a['ysmcp03_acf_catonly'] ) && ! isset( $b['ysmcp03_acf_catonly'] ) );
		$pg = array_column( YSFieldRegistry::schema( 'post', 'page', $t_page ), null, 'name' );
		$t_ok( '[4] 存在資料庫的欄位群組讀得到（頁面）、文章不會有', 'acf' === ( $pg['ysmcp03_acf_dbtext']['provider'] ?? '' ) && ! isset( $a['ysmcp03_acf_dbtext'] ) );
		$t_ok( '[4] message 這類沒有值的不列；icon_picker 只讀；password 是秘密', ! isset( $a['ysmcp03_acf_msg'] ) && false === ( $a['ysmcp03_acf_icon']['writable'] ?? true ) && true === ( $a['ysmcp03_acf_pass']['secret'] ?? false ) );
		$t_ok( '[4] 型別對應：select→select、多選→multiselect、checkbox、radio、date、datetime、time、image、file、post、posts、terms、user、group', 'select' === $a['ysmcp03_acf_sel']['type'] && 'multiselect' === $a['ysmcp03_acf_msel']['type'] && 'checkbox' === $a['ysmcp03_acf_chk']['type'] && 'radio' === $a['ysmcp03_acf_radio']['type'] && 'date' === $a['ysmcp03_acf_date']['type'] && 'datetime' === $a['ysmcp03_acf_dt']['type'] && 'time' === $a['ysmcp03_acf_time']['type'] && 'image' === $a['ysmcp03_acf_img']['type'] && 'file' === $a['ysmcp03_acf_file']['type'] && 'post' === $a['ysmcp03_acf_post']['type'] && 'posts' === $a['ysmcp03_acf_rel']['type'] && 'terms' === $a['ysmcp03_acf_tax']['type'] && 'user' === $a['ysmcp03_acf_user']['type'] && 'group' === $a['ysmcp03_acf_group']['type'] && [ 'a' => 'A', 'b' => 'B', 'c' => 'C' ] === $a['ysmcp03_acf_sel']['options'] && 'field_ysmcp03_text' === ( $a['ysmcp03_acf_text']['storage']['key'] ?? '' ) && 'ysmcp03_acf_text' === ( $a['ysmcp03_acf_text']['storage']['meta_key'] ?? '' ) );
		$good = [
			'ysmcp03_acf_text'  => 'ysmcp03 文字',
			'ysmcp03_acf_req'   => '必填有值',
			'ysmcp03_acf_num'   => 42,
			'ysmcp03_acf_bool'  => true,
			'ysmcp03_acf_sel'   => 'b',
			'ysmcp03_acf_msel'  => [ 'a', 'b' ],
			'ysmcp03_acf_chk'   => [ 'y' ],
			'ysmcp03_acf_radio' => 'r2',
			'ysmcp03_acf_date'  => '2026-12-10',
			'ysmcp03_acf_dt'    => '2026-12-10 08:30',
			'ysmcp03_acf_time'  => '08:30',
			'ysmcp03_acf_img'   => $t_img,
			'ysmcp03_acf_file'  => $t_pdf,
			'ysmcp03_acf_post'  => $t_page,
			'ysmcp03_acf_rel'   => [ $t_pub, $t_page ],
			'ysmcp03_acf_tax'   => [ $t_cat ],
			'ysmcp03_acf_user'  => $t_author,
			'ysmcp03_acf_link'  => [ 'url' => 'https://example.com/ysmcp03', 'title' => '連結', 'target' => '_blank' ],
			'ysmcp03_acf_email' => 'ysmcp03@example.com',
			'ysmcp03_acf_url'   => 'https://example.com/ysmcp03-url',
			'ysmcp03_acf_pass'  => 'ysmcp03-pass-value',
			'ysmcp03_acf_html'  => '<p><strong>ysmcp03</strong></p>',
			'ysmcp03_acf_group' => [ 'g_text' => '群組文字', 'g_date' => '2026-01-02' ],
		];
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, $good );
		$t_ok( '[4] 每種類型的合法值都驗證通過', [] === $p['errors'], $t_json( $p['errors'] ) );
		$t_ok( '[4] 轉成 ACF 格式：日期 Ymd、是非 1、日期時間補秒、group 用子欄位 key', '20261210' === ( $p['prepared']['acf']['ysmcp03_acf_date']['value'] ?? '' ) && 1 === ( $p['prepared']['acf']['ysmcp03_acf_bool']['value'] ?? null ) && '2026-12-10 08:30:00' === ( $p['prepared']['acf']['ysmcp03_acf_dt']['value'] ?? '' ) && [ 'field_ysmcp03_g_text' => '群組文字', 'field_ysmcp03_g_date' => '20260102' ] === ( $p['prepared']['acf']['ysmcp03_acf_group']['value'] ?? null ), $t_json( $p['prepared']['acf'] ?? null ) );
		$c = YSFieldRegistry::commit( 'post', 'post', $t_draft, $p );
		$r = YSFieldRegistry::get( 'post', 'post', $t_draft, array_keys( $good ), [ 'include_pii' => true ] );
		$t_ok( '[4] commit 之後存的是 ACF 格式（meta 與 _名稱 參照）', true === $c && '20261210' === get_post_meta( $t_draft, 'ysmcp03_acf_date', true ) && 'field_ysmcp03_date' === get_post_meta( $t_draft, '_ysmcp03_acf_date', true ) && '群組文字' === get_post_meta( $t_draft, 'ysmcp03_acf_group_g_text', true ), $t_msg( $c ) );
		$expect = $good;
		$expect['ysmcp03_acf_dt']    = '2026-12-10 08:30:00';
		$expect['ysmcp03_acf_time']  = '08:30:00';
		$expect['ysmcp03_acf_group'] = [ 'g_text' => '群組文字', 'g_date' => '2026-01-02', 'g_phone' => null ];
		$diff = [];
		foreach ( $expect as $k => $v ) {
			if ( 'ysmcp03_acf_pass' === $k ) {
				continue;
			}
			if ( ( $r[ $k ] ?? '__missing__' ) != $v ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 數字與字串都算
				$diff[ $k ] = [ $v, $r[ $k ] ?? '__missing__' ];
			}
		}
		$t_ok( '[4] 讀回給 AI 的格式跟寫進去的一樣（日期 YYYY-MM-DD、ID 是整數、group 用子欄位名稱）', [] === $diff, $t_json( $diff ) );
		$t_ok( '[4] 密碼一律遮蔽（include_pii 也一樣）', 0 === strpos( (string) ( $r['ysmcp03_acf_pass'] ?? '' ), '[ys-mcp-masked' ), $t_json( $r['ysmcp03_acf_pass'] ?? null ) );
		$bad = [
			'ysmcp03_acf_text'  => str_repeat( '長', 51 ),
			'ysmcp03_acf_num'   => 101,
			'ysmcp03_acf_bool'  => 'yes',
			'ysmcp03_acf_sel'   => 'z',
			'ysmcp03_acf_msel'  => 'a',
			'ysmcp03_acf_chk'   => [ 'q' ],
			'ysmcp03_acf_radio' => 'r9',
			'ysmcp03_acf_date'  => '2026-13-01',
			'ysmcp03_acf_dt'    => '2026-12-10',
			'ysmcp03_acf_time'  => '25:00',
			'ysmcp03_acf_img'   => $t_pdf,
			'ysmcp03_acf_file'  => 999999999,
			'ysmcp03_acf_post'  => $t_draft,
			'ysmcp03_acf_rel'   => [ $t_pub, $t_page, $t_draft ],
			'ysmcp03_acf_tax'   => [ 999999999 ],
			'ysmcp03_acf_user'  => 999999999,
			'ysmcp03_acf_link'  => [ 'url' => 'javascript:alert(1)' ],
			'ysmcp03_acf_email' => 'not-an-email',
			'ysmcp03_acf_url'   => 'ftp://x',
			'ysmcp03_acf_group' => [ 'nope' => 1 ],
			'ysmcp03_acf_req'   => '',
		];
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, $bad );
		$errs = array_column( $p['errors'], 'code', 'name' );
		$t_ok( '[4] 每種類型的不合法值都回錯（' . count( $bad ) . ' 個欄位各一筆，不重複報）、什麼都不寫', count( $bad ) === count( $p['errors'] ) && [] === array_diff( array_keys( $bad ), array_keys( $errs ) ) && [] === ( $p['prepared']['acf'] ?? [] ), $t_json( [ count( $p['errors'] ), array_diff( array_keys( $bad ), array_keys( $errs ) ), array_diff_key( $errs, $bad ), array_filter( $p['errors'], static fn( $e ) => '' === $e['name'] ) ] ) );
		$t_ok( '[4] 文章欄位限定類型、分類欄位限定分類法、附件要是圖片的錯誤訊息寫明', false !== strpos( YSFieldRegistry::errors_text( $p['errors'] ), '只收 page' ) && false !== strpos( YSFieldRegistry::errors_text( $p['errors'] ), '不是圖片' ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_html' => '<p>ok</p><script>alert(1)</script>' ] );
		$t_ok( '[4] 不安全 HTML（新加的 script）拒收', [] !== $p['errors'], $t_json( $p['errors'] ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_fm_note' => '<a href="javascript:alert(1)">x</a>' ] );
		$t_ok( '[4] 不安全 HTML 也檢查模組欄位（javascript: 連結拒收、commit 不寫）', [] !== $p['errors'] && 'ys_mcp_fields_has_errors' === $t_code( YSFieldRegistry::commit( 'post', 'post', $t_draft, $p ) ) && ! metadata_exists( 'post', $t_draft, 'ysmcp03_fm_note' ), $t_json( $p['errors'] ) );
		// ACF 自己的驗證（acf_validate_value）：站上加的 acf/validate_value filter、ACF 的必填規則。
		$acf_rule = static function ( $valid, $value ) {
			return is_string( $value ) && false !== strpos( $value, 'ysmcp03-bad' ) ? '站上規則：不能含 ysmcp03-bad' : $valid;
		};
		$t_add( 'acf/validate_value/name=ysmcp03_acf_text', $acf_rule, 10, 2 );
		$acf_errs0 = acf_get_validation_errors();
		$p         = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_text' => 'ysmcp03-bad-1', 'ysmcp03_fm_note' => '不該寫' ] );
		$cv        = YSFieldRegistry::commit( 'post', 'post', $t_draft, $p );
		$t_ok( '[4] ACF 驗證：站上 acf/validate_value filter 回的錯進 errors、整批不寫、ACF 的錯誤清單不留下', [ 'ys_mcp_fields_invalid' ] === $t_codes( $p ) && false !== strpos( YSFieldRegistry::errors_text( $p['errors'] ), '站上規則' ) && 'ys_mcp_fields_has_errors' === $t_code( $cv ) && 'ysmcp03 文字' === get_post_meta( $t_draft, 'ysmcp03_acf_text', true ) && ! metadata_exists( 'post', $t_draft, 'ysmcp03_fm_note' ) && $acf_errs0 === acf_get_validation_errors(), $t_json( [ $p['errors'], acf_get_validation_errors() ] ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_text' => 'ysmcp03 好的' ] );
		$t_ok( '[4] ACF 驗證：filter 放行的值照常通過', [] === $p['errors'], $t_json( $p['errors'] ) );
		$u_bad = YSFieldTools::update( [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_acf_text' => 'ysmcp03-bad-2' ], 'expected_hash' => YSFieldRegistry::hash( 'post', 'post', $t_draft ) ] );
		$t_ok( '[4] ACF 驗證：fields-update 也擋（data.errors 有站上規則）', 'ys_mcp_fields_invalid' === $t_code( $u_bad ) && false !== strpos( $t_json( is_wp_error( $u_bad ) ? $u_bad->get_error_data() : null ), '站上規則' ) && 'ysmcp03 文字' === get_post_meta( $t_draft, 'ysmcp03_acf_text', true ), $t_msg( $u_bad ) );
		$t_remove( 'acf/validate_value/name=ysmcp03_acf_text', $acf_rule );
		$acf_throw = static function () {
			throw new \RuntimeException( 'ysmcp03 ACF 驗證例外' );
		};
		$t_add( 'acf/validate_value/name=ysmcp03_acf_text', $acf_throw, 10, 2 );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_text' => 'ysmcp03 例外' ] );
		$t_remove( 'acf/validate_value/name=ysmcp03_acf_text', $acf_throw );
		$t_ok( '[4] ACF 驗證拋例外：回錯、例外原文不回給 AI（只寫進伺服器的 error_log）', [ 'ys_mcp_fields_invalid' ] === $t_codes( $p ) && false !== strpos( YSFieldRegistry::errors_text( $p['errors'] ), '驗證時出錯' ) && false === strpos( YSFieldRegistry::errors_text( $p['errors'] ), 'ysmcp03 ACF 驗證例外' ), $t_json( $p['errors'] ) );
		$p  = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_reqbool' => false ] );
		$p2 = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_reqbool' => true ] );
		$t_ok( '[4] ACF 驗證：必填照 ACF 規則（必填的是非欄位送 false 不收、true 收）', [ 'ys_mcp_fields_invalid' ] === $t_codes( $p ) && [] === $p2['errors'], $t_json( [ $p['errors'], $p2['errors'] ] ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_plain, [ 'ysmcp03_acf_catonly' => 'x' ] );
		$t_ok( '[4] 位置規則對不上的 ACF 欄位不能寫（不在這篇的欄位裡）', [ 'ys_mcp_fields_unknown' ] === $t_codes( $p ), $t_json( $p['errors'] ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_group' => [ 'g_phone' => '0900000000' ] ] );
		$t_ok( '[4] group 只寫有送的子欄位（其他子欄位不動）', [] === $p['errors'] && true === YSFieldRegistry::commit( 'post', 'post', $t_draft, $p ) && '群組文字' === get_post_meta( $t_draft, 'ysmcp03_acf_group_g_text', true ) && '0900000000' === get_post_meta( $t_draft, 'ysmcp03_acf_group_g_phone', true ) );
		$gm = YSFieldRegistry::get( 'post', 'post', $t_draft, [ 'ysmcp03_acf_group' ] );
		$t_ok( '[4] group 裡的個資子欄位沒有 include_pii 時遮蔽', 0 === strpos( (string) ( $gm['ysmcp03_acf_group']['g_phone'] ?? '' ), '[ys-mcp-masked' ) && '群組文字' === ( $gm['ysmcp03_acf_group']['g_text'] ?? '' ), $t_json( $gm ) );
		$pt = YSFieldRegistry::prepare( 'term', 'category', $t_cat, [ 'ysmcp03_acf_tnote' => '分類 ACF', 'ysmcp03_acf_tflag' => true ] );
		$t_ok( '[4] 分類項目的 ACF（term_<ID>）', [] === $pt['errors'] && true === YSFieldRegistry::commit( 'term', 'category', $t_cat, $pt ) && '分類 ACF' === get_term_meta( $t_cat, 'ysmcp03_acf_tnote', true ) && true === ( YSFieldRegistry::get( 'term', 'category', $t_cat, [ 'ysmcp03_acf_tflag' ] )['ysmcp03_acf_tflag'] ?? null ), $t_json( $pt['errors'] ) );
		$pu = YSFieldRegistry::prepare( 'user', '', $t_author, [ 'ysmcp03_acf_u_phone' => '0911222333', 'ysmcp03_acf_unote' => '使用者 ACF' ] );
		$ur = true === YSFieldRegistry::commit( 'user', '', $t_author, $pu ) ? YSFieldRegistry::get( 'user', '', $t_author, [ 'ysmcp03_acf_u_phone', 'ysmcp03_acf_unote' ] ) : [];
		$t_ok( '[4] 使用者的 ACF（user_<ID>）；電話是個資、預設遮蔽', [] === $pu['errors'] && '使用者 ACF' === get_user_meta( $t_author, 'ysmcp03_acf_unote', true ) && 0 === strpos( (string) ( $ur['ysmcp03_acf_u_phone'] ?? '' ), '[ys-mcp-masked' ) && '使用者 ACF' === ( $ur['ysmcp03_acf_unote'] ?? '' ), $t_json( [ $pu['errors'], $ur ] ) );
		// PRO 才有的類型：沒有 PRO 時用反射測轉換（實際寫入 SKIP）。
		$acf   = new YSAcfFieldProvider();
		$to    = new \ReflectionMethod( $acf, 'to_acf' );
		$toai  = new \ReflectionMethod( $acf, 'to_ai' );
		$sub   = [ [ 'key' => 'field_ysmcp03_r_t', 'name' => 'rt', 'type' => 'text' ], [ 'key' => 'field_ysmcp03_r_d', 'name' => 'rd', 'type' => 'date_picker' ] ];
		$rep   = [ 'key' => 'field_ysmcp03_rep', 'name' => 'ysmcp03_rep', 'type' => 'repeater', 'sub_fields' => $sub, 'min' => 0, 'max' => 2 ];
		$flex  = [ 'key' => 'field_ysmcp03_flex', 'name' => 'ysmcp03_flex', 'type' => 'flexible_content', 'layouts' => [ [ 'name' => 'hero', 'sub_fields' => $sub ] ] ];
		$gal   = [ 'key' => 'field_ysmcp03_gal', 'name' => 'ysmcp03_gal', 'type' => 'gallery', 'max' => 3 ];
		$rows  = $to->invoke( $acf, $rep, [ [ 'rt' => 'a', 'rd' => '2026-02-03' ], [ 'rt' => 'b' ] ], 'ysmcp03_rep', 0 );
		$t_ok( '[4] repeater 轉換：每列用子欄位 key、日期轉 Ymd、沒送的子欄位不放（ACF 寫入時跳過＝保留同一列原本的值）', [ [ 'field_ysmcp03_r_t' => 'a', 'field_ysmcp03_r_d' => '20260203' ], [ 'field_ysmcp03_r_t' => 'b' ] ] === $rows, $t_msg( $rows ) );
		$repq = [ 'sub_fields' => array_merge( $sub, [ [ 'key' => 'field_ysmcp03_r_q', 'name' => 'rq', 'type' => 'text', 'required' => 1 ] ] ) ] + $rep;
		$t_ok( '[4] repeater 每列都要送必填的子欄位（沒送回 ys_mcp_fields_required）、送了就收', 'ys_mcp_fields_required' === $t_code( $to->invoke( $acf, $repq, [ [ 'rt' => 'a' ] ], 'r', 0 ) ) && [ [ 'field_ysmcp03_r_t' => 'a', 'field_ysmcp03_r_q' => 'q' ] ] === $to->invoke( $acf, $repq, [ [ 'rt' => 'a', 'rq' => 'q' ] ], 'r', 0 ) );
		$t_ok( '[4] repeater 超過 max、列不是物件、沒有的子欄位都回錯', is_wp_error( $to->invoke( $acf, $rep, [ [], [], [] ], 'r', 0 ) ) && is_wp_error( $to->invoke( $acf, $rep, [ 'x' ], 'r', 0 ) ) && is_wp_error( $to->invoke( $acf, $rep, [ [ 'nope' => 1 ] ], 'r', 0 ) ) );
		$back = $toai->invoke( $acf, $rep, [ [ 'field_ysmcp03_r_t' => 'a', 'field_ysmcp03_r_d' => '20260203' ] ], false, 0 );
		$t_ok( '[4] repeater 讀回：子欄位名稱、日期 YYYY-MM-DD', [ [ 'rt' => 'a', 'rd' => '2026-02-03' ] ] === $back, $t_json( $back ) );
		$fx = $to->invoke( $acf, $flex, [ [ 'acf_fc_layout' => 'hero', 'rt' => 'h' ] ], 'f', 0 );
		$t_ok( '[4] flexible 轉換：保留 acf_fc_layout、沒送的子欄位不放、不認得的版型回錯', [ [ 'acf_fc_layout' => 'hero', 'field_ysmcp03_r_t' => 'h' ] ] === $fx && is_wp_error( $to->invoke( $acf, $flex, [ [ 'acf_fc_layout' => 'nope' ] ], 'f', 0 ) ), $t_msg( $fx ) );
		$gl = $to->invoke( $acf, $gal, [ $t_img ], 'g', 0 );
		$t_ok( '[4] gallery 轉換：只收圖片附件 ID、超過 max 回錯', [ $t_img ] === $gl && is_wp_error( $to->invoke( $acf, $gal, [ $t_pdf ], 'g', 0 ) ) && is_wp_error( $to->invoke( $acf, $gal, [ $t_img, $t_img, $t_img, $t_img ], 'g', 0 ) ) );
		// 破壞性判斷（YSFieldTools::loses）：repeater／flexible 的列與 group 只比送了的子欄位（沒送的保留原值）；整個換掉的物件（ACF 連結、物件型 meta）少送有值的鍵算丟掉。
		$ls  = new \ReflectionMethod( YSFieldTools::class, 'loses' );
		$dsc = new \ReflectionMethod( $acf, 'describe' );
		$flx = [ 'key' => 'field_ysmcp03_flx', 'name' => 'ysmcp03_flx', 'type' => 'flexible_content', 'layouts' => [ [ 'name' => 'hero', 'sub_fields' => $sub ], [ 'name' => 'txt', 'sub_fields' => [ [ 'key' => 'field_ysmcp03_x_b', 'name' => 'body', 'type' => 'text' ] ] ] ] ];
		$rs  = $dsc->invoke( $acf, $rep, 0 )['schema'];
		$fs  = $dsc->invoke( $acf, $flx, 0 )['schema'];
		$lks = $dsc->invoke( $acf, [ 'key' => 'field_ysmcp03_lk', 'name' => 'lk', 'type' => 'link' ], 0 )['schema'];
		$gs  = $dsc->invoke( $acf, [ 'key' => 'field_ysmcp03_gp', 'name' => 'gp', 'type' => 'group', 'sub_fields' => $sub ], 0 )['schema'];
		$lv  = [
			'repeater 沒送的子欄位（保留）'    => [ false, $ls->invoke( null, $rs, [ [ 'rt' => 'a' ] ], [ [ 'rt' => 'a', 'rd' => '2026-01-01' ] ], 0 ) ],
			'repeater 子欄位送 null'      => [ true, $ls->invoke( null, $rs, [ [ 'rt' => 'a', 'rd' => null ] ], [ [ 'rt' => 'a', 'rd' => '2026-01-01' ] ], 0 ) ],
			'repeater 子欄位送空字串'       => [ true, $ls->invoke( null, $rs, [ [ 'rt' => '' ] ], [ [ 'rt' => 'a' ] ], 0 ) ],
			'repeater 列變多'           => [ false, $ls->invoke( null, $rs, [ [ 'rt' => 'a' ], [ 'rt' => 'b' ] ], [ [ 'rt' => 'a' ] ], 0 ) ],
			'repeater 列變少'           => [ true, $ls->invoke( null, $rs, [ [ 'rt' => 'a' ] ], [ [ 'rt' => 'a' ], [ 'rt' => 'b' ] ], 0 ) ],
			'flexible 換版型（原本有值）'     => [ true, $ls->invoke( null, $fs, [ [ 'acf_fc_layout' => 'txt', 'body' => 'x' ] ], [ [ 'acf_fc_layout' => 'hero', 'rt' => 'a', 'rd' => null ] ], 0 ) ],
			'flexible 換版型（原本是空的）'    => [ false, $ls->invoke( null, $fs, [ [ 'acf_fc_layout' => 'txt', 'body' => 'x' ] ], [ [ 'acf_fc_layout' => 'hero', 'rt' => null, 'rd' => null ] ], 0 ) ],
			'flexible 同版型沒送的子欄位'     => [ false, $ls->invoke( null, $fs, [ [ 'acf_fc_layout' => 'hero', 'rt' => 'b' ] ], [ [ 'acf_fc_layout' => 'hero', 'rt' => 'a', 'rd' => '2026-01-01' ] ], 0 ) ],
			'flexible 同版型子欄位清空'      => [ true, $ls->invoke( null, $fs, [ [ 'acf_fc_layout' => 'hero', 'rd' => '' ] ], [ [ 'acf_fc_layout' => 'hero', 'rt' => 'a', 'rd' => '2026-01-01' ] ], 0 ) ],
			'連結少送有值的 title'         => [ true, $ls->invoke( null, $lks, [ 'url' => 'https://example.com/a' ], [ 'url' => 'https://example.com/a', 'title' => 'T' ], 0 ) ],
			'連結每個鍵都送'              => [ false, $ls->invoke( null, $lks, [ 'url' => 'https://example.com/b', 'title' => 'T2' ], [ 'url' => 'https://example.com/a', 'title' => 'T' ], 0 ) ],
			'group 沒送的子欄位（保留）'      => [ false, $ls->invoke( null, $gs, [ 'rt' => 'x' ], [ 'rt' => 'a', 'rd' => '2026-01-01' ], 0 ) ],
			'物件型 meta 少送有值的鍵'       => [ true, $ls->invoke( null, [ 'type' => 'object' ], [ 'a' => 1 ], [ 'a' => 1, 'b' => 2 ], 0 ) ],
		];
		$lbad = array_keys( array_filter( $lv, static fn( array $pair ): bool => $pair[0] !== $pair[1] ) );
		$t_ok( '[4] 破壞性判斷：repeater／flexible 的列與 group 沒送的子欄位保留不算；子欄位清空、列變少、flexible 換掉有值的版型、整個換掉的物件少送有值的鍵都算', [] === $lbad && true === ( $rs['items'][ YSAcfFieldProvider::PARTIAL ] ?? null ) && ! isset( $lks[ YSAcfFieldProvider::PARTIAL ] ), $t_json( $lbad ) );
		// 存放位置照 acf_decode_post_id（選項頁的 post_id 是數字、user_X、term_X 時存在那個物件的 meta；block 這類不支援）。
		$tgt = [
			YSAcfFieldProvider::target( 'post', 'post', $t_draft ),
			YSAcfFieldProvider::target( 'user', '', $t_author ),
			YSAcfFieldProvider::target( 'term', 'category', $t_cat ),
			YSAcfFieldProvider::target( 'option', '123', 0 ),
			YSAcfFieldProvider::target( 'option', 'user_5', 0 ),
			YSAcfFieldProvider::target( 'option', 'term_7', 0 ),
			YSAcfFieldProvider::target( 'option', 'options', 0 ),
			YSAcfFieldProvider::target( 'option', 'block_ysmcp03', 0 ),
		];
		$te = [
			[ 'kind' => 'meta', 'type' => 'post', 'id' => $t_draft ],
			[ 'kind' => 'meta', 'type' => 'user', 'id' => $t_author ],
			[ 'kind' => 'meta', 'type' => 'term', 'id' => $t_cat ],
			[ 'kind' => 'meta', 'type' => 'post', 'id' => 123 ],
			[ 'kind' => 'meta', 'type' => 'user', 'id' => 5 ],
			[ 'kind' => 'meta', 'type' => 'term', 'id' => 7 ],
			[ 'kind' => 'option', 'type' => 'option', 'id' => 'options' ],
			null,
		];
		$t_ok( '[4] ACF 存放位置：文章、使用者、分類項目，選項頁 post_id 是數字／user_X／term_X 存在那個物件的 meta、options 是 option、block 不支援', $te === $tgt, $t_json( $tgt ) );
		$sk = new \ReflectionMethod( YSAcfFieldProvider::class, 'store_keys' );
		$t_ok( '[4] 存放鍵：option 是 <post_id>_<鍵> 與 _<post_id>_<鍵>，meta 是 <鍵> 與 _<鍵>', [ '_options_f', '_options_f_0_x', 'options_f', 'options_f_0_x' ] === $sk->invoke( null, [ 'kind' => 'option', 'type' => 'option', 'id' => 'options' ], [ 'f', 'f_0_x' ] ) && [ '_f', 'f' ] === $sk->invoke( null, [ 'kind' => 'meta', 'type' => 'post', 'id' => 1 ], [ 'f' ] ) );
		$bs    = new \ReflectionMethod( $acf, 'bases' );
		$srt   = static function ( array $a ): array {
			sort( $a );
			return $a;
		};
		$old3  = static fn( string $b ) => 'ysmcp03_rep' === $b ? 3 : null;
		$kb    = $bs->invoke( $acf, $rep, 'ysmcp03_rep', [ [ 'field_ysmcp03_r_t' => 'a', 'field_ysmcp03_r_d' => '' ] ], $old3, 0 );
		$flex2 = [ 'key' => 'field_ysmcp03_flex2', 'name' => 'ysmcp03_flex', 'type' => 'flexible_content', 'layouts' => [ [ 'name' => 'hero', 'sub_fields' => $sub ], [ 'name' => 'txt', 'sub_fields' => [ [ 'key' => 'field_ysmcp03_x_b', 'name' => 'body', 'type' => 'text' ] ] ] ] ];
		$oldf  = static fn( string $b ) => 'ysmcp03_flex' === $b ? [ 'hero', 'txt' ] : null;
		$kf    = $bs->invoke( $acf, $flex2, 'ysmcp03_flex', [ [ 'acf_fc_layout' => 'txt', 'field_ysmcp03_x_b' => 'b' ] ], $oldf, 0 );
		$grp   = [ 'key' => 'k0', 'name' => 'grp', 'type' => 'group', 'sub_fields' => [ [ 'key' => 'k1', 'name' => 'a', 'type' => 'text' ], [ 'key' => 'k2', 'name' => 'inner', 'type' => 'group', 'sub_fields' => [ [ 'key' => 'k3', 'name' => 'b', 'type' => 'text' ] ] ], [ 'key' => 'k4', 'name' => 'm', 'type' => 'message' ] ] ];
		$kg    = $bs->invoke( $acf, $grp, 'grp', null, static fn( string $b ) => null, 0 );
		$t_ok( '[4] 快照的鍵：repeater 取新舊列數大的每一列、flexible 每列新舊兩個版型的子欄位、group 往下（沒有值的 message 不算）', $srt( [ 'ysmcp03_rep', 'ysmcp03_rep_0_rt', 'ysmcp03_rep_0_rd', 'ysmcp03_rep_1_rt', 'ysmcp03_rep_1_rd', 'ysmcp03_rep_2_rt', 'ysmcp03_rep_2_rd' ] ) === $srt( $kb ) && $srt( [ 'ysmcp03_flex', 'ysmcp03_flex_0_body', 'ysmcp03_flex_0_rt', 'ysmcp03_flex_0_rd', 'ysmcp03_flex_1_body' ] ) === $srt( $kf ) && $srt( [ 'grp', 'grp_a', 'grp_inner', 'grp_inner_b' ] ) === $srt( $kg ), $t_json( [ $kb, $kf, $kg ] ) );
		update_post_meta( $t_draft, 'ysmcp03_acf_text_extra', 'ysmcp03 別人的鍵' );
		$snapx = $acf->snapshot( 'post', 'post', $t_draft, [ 'ysmcp03_acf_text' => [ 'key' => 'field_ysmcp03_text', 'value' => 'x' ], 'ysmcp03_acf_group' => [ 'key' => 'field_ysmcp03_group', 'value' => [ 'field_ysmcp03_g_text' => 'x' ] ] ] );
		$t_ok( '[4] ACF 快照只拍這次會寫到的鍵（名稱前綴相同的別人的鍵不拍）', [ '_ysmcp03_acf_group', '_ysmcp03_acf_group_g_date', '_ysmcp03_acf_group_g_phone', '_ysmcp03_acf_group_g_text', '_ysmcp03_acf_text', 'ysmcp03_acf_group', 'ysmcp03_acf_group_g_date', 'ysmcp03_acf_group_g_phone', 'ysmcp03_acf_group_g_text', 'ysmcp03_acf_text' ] === ( $snapx['keys'] ?? null ) && ! isset( $snapx['rows']['ysmcp03_acf_text_extra'] ) && isset( $snapx['rows']['ysmcp03_acf_text'] ), $t_json( $snapx ) );
		if ( $t_has_pro ) {
			$t_skipf( '[4] ACF PRO 的 repeater／flexible／gallery 實際寫入、選項頁', '這台有 ACF PRO，但這版測具還沒寫 PRO 的實際寫入測項' );
		} else {
			$t_skipf( '[4] ACF PRO 的 repeater／flexible／gallery 實際寫入、選項頁（object_type option）', '測試站是 ACF 免費版，沒有這些欄位類型與選項頁（轉換已用反射測過）' );
		}
		$t_ok( '[4] 沒有 PRO 時 option 物件不支援、fields-schema 列空的選項頁清單', $t_has_pro || ( [] === YSAcfFieldProvider::option_pages() && [] === ( YSFieldTools::schema( [ 'object_type' => 'option' ] )['option_pages'] ?? null ) && is_wp_error( YSFieldTools::get( [ 'object_type' => 'option', 'subtype' => 'options' ] ) ) ) );

		/* ───── 5 prepare／commit ───── */
		$h0 = YSFieldRegistry::hash( 'post', 'post', $t_draft );
		$p  = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_text' => '不該寫進去', 'ysmcp03_meta_num' => 'abc', 'ysmcp03_fm_note' => '也不該' ] );
		$c  = YSFieldRegistry::commit( 'post', 'post', $t_draft, $p );
		$t_ok( '[5] 有一個欄位驗證失敗：commit 拒寫、什麼都沒變（hash 一樣）', 'ys_mcp_fields_has_errors' === $t_code( $c ) && $h0 === YSFieldRegistry::hash( 'post', 'post', $t_draft ), $t_msg( $c ) );
		update_post_meta( $t_draft, '_ysmcp03x_fail', 'x-before' );
		$h1 = YSFieldRegistry::hash( 'post', 'post', $t_draft );
		$b1 = YSFieldRegistry::get( 'post', 'post', $t_draft, [ 'ysmcp03_meta_tags', 'ysmcp03_fm_note', 'ysmcp03_acf_text', 'ysmcp03_acf_group', 'ysmcp03x_fail' ], [ 'include_pii' => true ] );
		$GLOBALS['ysmcp03x_fail'] = true;
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_meta_tags' => [ 'z' ], 'ysmcp03_fm_note' => '改了', 'ysmcp03_acf_text' => '改了', 'ysmcp03_acf_group' => [ 'g_text' => '改了' ], 'ysmcp03x_fail' => 'x-after' ] );
		$c = YSFieldRegistry::commit( 'post', 'post', $t_draft, $p );
		$GLOBALS['ysmcp03x_fail'] = false;
		$a1 = YSFieldRegistry::get( 'post', 'post', $t_draft, array_keys( $b1 ), [ 'include_pii' => true ] );
		$data = is_wp_error( $c ) ? (array) $c->get_error_data() : [];
		$t_ok( '[5] 最後一個提供者寫失敗：meta、模組、ACF（含 group）與失敗那個寫了一半的都還原', 'ys_mcp_fields_write_failed' === $t_code( $c ) && $b1 === $a1 && $h1 === YSFieldRegistry::hash( 'post', 'post', $t_draft ) && [] === ( $data['not_restored'] ?? [ 'x' ] ) && in_array( 'acf', (array) ( $data['restored'] ?? [] ), true ), $t_json( [ $t_msg( $c ), $b1, $a1 ] ) );
		$t_ok( '[5] prepare 回 warnings（提供者的）與 names', in_array( 'ysmcp03x 警告', $p['warnings'], true ) && [ 'ysmcp03x_fail' ] === ( $p['names']['ysmcp03x'] ?? null ), $t_json( [ $p['warnings'], $p['names'] ] ) );
		// save_terms 的 taxonomy 欄位：ACF 寫入時也改文章的標籤；後面的提供者失敗時，標籤要回到原本的。
		wp_set_object_terms( $t_draft, [ $t_tags[0] ], 'post_tag', false );
		$tag_ids = static fn(): array => array_map( 'intval', (array) wp_get_object_terms( $t_draft, 'post_tag', [ 'fields' => 'ids' ] ) );
		$GLOBALS['ysmcp03x_fail'] = true;
		$p  = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_taxst' => [ $t_tags[1] ], 'ysmcp03x_fail' => 'x-terms' ] );
		$c  = YSFieldRegistry::commit( 'post', 'post', $t_draft, $p );
		$GLOBALS['ysmcp03x_fail'] = false;
		$data = is_wp_error( $c ) ? (array) $c->get_error_data() : [];
		$t_ok( '[5] save_terms 的 taxonomy 欄位：後面的提供者寫失敗，文章的標籤也還原、欄位沒留值', [] === $p['errors'] && 'ys_mcp_fields_write_failed' === $t_code( $c ) && [ $t_tags[0] ] === $tag_ids() && ! metadata_exists( 'post', $t_draft, 'ysmcp03_acf_taxst' ) && [] === ( $data['not_restored'] ?? [ 'x' ] ), $t_json( [ $t_msg( $c ), $tag_ids(), $p['errors'] ] ) );
		$p = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_taxst' => [ $t_tags[1] ] ] );
		$c = YSFieldRegistry::commit( 'post', 'post', $t_draft, $p );
		$t_ok( '[5] save_terms 的 taxonomy 欄位：成功寫入時標籤換成欄位的值（證明上一項真的有改到再還原）', true === $c && [ $t_tags[1] ] === $tag_ids(), $t_json( [ $t_msg( $c ), $tag_ids() ] ) );
		$snap = YSFieldRegistry::snapshot( 'post', 'post', $t_draft, YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_taxst' => [ $t_tags[0], $t_tags[1] ] ] ) );
		YSFieldRegistry::commit( 'post', 'post', $t_draft, YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_taxst' => [ $t_tags[0], $t_tags[1] ] ] ) );
		$mid_tags = $tag_ids();
		sort( $mid_tags );
		$back = YSFieldRegistry::restore( 'post', 'post', $t_draft, $snap );
		$t_ok( '[5] save_terms：snapshot／restore 也把標籤放回去', [ min( $t_tags ), max( $t_tags ) ] === $mid_tags && true === $back && [ $t_tags[1] ] === $tag_ids(), $t_json( [ $mid_tags, $t_msg( $back ), $tag_ids() ] ) );
		// ACF 雙向關聯：寫入時 ACF 也改對方的反向欄位；寫入期間開 acf_saving_submitted_values、寫完還原；失敗時對方也還原。
		$birel = static fn( int $id ): array => array_map( 'intval', array_filter( (array) get_post_meta( $id, 'ysmcp03_acf_birel', true ) ) );
		$sb    = array_column( YSFieldRegistry::schema( 'post', 'post', $t_draft ), null, 'name' );
		$pg    = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_bigrp' => [ 'bg_rel' => [ $t_pub ] ] ] );
		$t_ok( '[5] 雙向關聯：本身可寫、描述寫明；group 子欄位裡有雙向關聯的整個只讀（寫原因）', true === ( $sb['ysmcp03_acf_birel']['writable'] ?? null ) && false !== strpos( (string) ( $sb['ysmcp03_acf_birel']['description'] ?? '' ), '雙向關聯' ) && false === ( $sb['ysmcp03_acf_bigrp']['writable'] ?? null ) && false !== strpos( (string) ( $sb['ysmcp03_acf_bigrp']['readonly_reason'] ?? '' ), '雙向關聯' ) && [ 'ys_mcp_fields_readonly' ] === $t_codes( $pg ), $t_json( [ $sb['ysmcp03_acf_birel'] ?? null, $sb['ysmcp03_acf_bigrp'] ?? null, $pg['errors'] ] ) );
		$seen    = [];
		$spy     = static function ( $can, $target_id ) use ( &$seen ) {
			$seen[] = [ (string) $target_id, function_exists( 'acf_get_data' ) ? acf_get_data( 'acf_saving_submitted_values' ) : null ];
			return $can;
		};
		$t_add( 'acf/bidirectional/can_update_target', $spy, 10, 2 );
		$flag0 = acf_get_data( 'acf_saving_submitted_values' );
		$pb    = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_birel' => [ $t_pub ] ] );
		$cb    = YSFieldRegistry::commit( 'post', 'post', $t_draft, $pb );
		$t_ok( '[5] 雙向關聯：寫入時對方的反向欄位也寫了；寫入期間 acf_saving_submitted_values 是 true、寫完還原', [] === $pb['errors'] && true === $cb && [ $t_pub ] === $birel( $t_draft ) && [ $t_draft ] === $birel( $t_pub ) && [] !== $seen && [] === array_filter( $seen, static fn( array $s ): bool => true !== $s[1] ) && $flag0 === acf_get_data( 'acf_saving_submitted_values' ), $t_json( [ $pb['errors'], $t_msg( $cb ), $birel( $t_draft ), $birel( $t_pub ), $seen ] ) );
		$t_remove( 'acf/bidirectional/can_update_target', $spy );
		$GLOBALS['ysmcp03x_fail'] = true;
		$pb = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_birel' => [ $t_plain ], 'ysmcp03x_fail' => 'x-bidi' ] );
		$cb = YSFieldRegistry::commit( 'post', 'post', $t_draft, $pb );
		$GLOBALS['ysmcp03x_fail'] = false;
		$data = is_wp_error( $cb ) ? (array) $cb->get_error_data() : [];
		$t_ok( '[5] 雙向關聯：後面的提供者寫失敗，自己與對方（被移除的、被加入的）的反向欄位都還原', [] === $pb['errors'] && 'ys_mcp_fields_write_failed' === $t_code( $cb ) && [ $t_pub ] === $birel( $t_draft ) && [ $t_draft ] === $birel( $t_pub ) && ! metadata_exists( 'post', $t_plain, 'ysmcp03_acf_birel' ) && ! metadata_exists( 'post', $t_plain, '_ysmcp03_acf_birel' ) && [] === ( $data['not_restored'] ?? [ 'x' ] ), $t_json( [ $t_msg( $cb ), $birel( $t_draft ), $birel( $t_pub ), get_post_meta( $t_plain, 'ysmcp03_acf_birel' ) ] ) );
		$pb = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_birel' => null ] );
		$cb = YSFieldRegistry::commit( 'post', 'post', $t_draft, $pb );
		$t_ok( '[5] 雙向關聯清空：對方的反向參照也拿掉', [] === $pb['errors'] && true === $cb && [] === $birel( $t_draft ) && [] === $birel( $t_pub ), $t_json( [ $pb['errors'], $t_msg( $cb ), $birel( $t_draft ), $birel( $t_pub ) ] ) );
		$p    = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_fm_note' => '快照', 'ysmcp03_acf_text' => '快照' ] );
		$snap = YSFieldRegistry::snapshot( 'post', 'post', $t_draft, $p );
		$h2   = YSFieldRegistry::hash( 'post', 'post', $t_draft );
		YSFieldRegistry::commit( 'post', 'post', $t_draft, $p );
		$mid  = YSFieldRegistry::hash( 'post', 'post', $t_draft );
		$back = YSFieldRegistry::restore( 'post', 'post', $t_draft, $snap );
		$t_ok( '[5] snapshot／restore：commit 之後整個退回', $mid !== $h2 && true === $back && $h2 === YSFieldRegistry::hash( 'post', 'post', $t_draft ), $t_msg( $back ) );
		// 秘密欄位進 hash 用真值（HMAC）：改成同樣長度的另一個值，遮蔽後一樣，但 hash 要變；輸出不含真值。
		$hs1 = YSFieldRegistry::hash( 'post', 'post', $t_draft );
		$ms1 = YSFieldRegistry::get( 'post', 'post', $t_draft, [ 'ysmcp03_acf_pass' ], [ 'include_pii' => true ] );
		$p   = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_pass' => 'ysmcp03-pass-VALUE' ] );
		$c   = YSFieldRegistry::commit( 'post', 'post', $t_draft, $p );
		$hs2 = YSFieldRegistry::hash( 'post', 'post', $t_draft );
		$ms2 = YSFieldRegistry::get( 'post', 'post', $t_draft, [ 'ysmcp03_acf_pass' ], [ 'include_pii' => true ] );
		$t_ok( '[5] 秘密改成同樣長度的另一個值：遮蔽後的值一樣，hash 變了', true === $c && 'ysmcp03-pass-VALUE' === get_post_meta( $t_draft, 'ysmcp03_acf_pass', true ) && $ms1 === $ms2 && 0 === strpos( (string) ( $ms2['ysmcp03_acf_pass'] ?? '' ), '[ys-mcp-masked' ) && 64 === strlen( $hs2 ) && $hs1 !== $hs2, $t_json( [ $t_msg( $c ), $ms1, $ms2, $hs1, $hs2 ] ) );
		$gs  = YSFieldTools::get( [ 'object_type' => 'post', 'object_id' => $t_draft, 'include_pii' => true ] );
		$gsj = $t_json( $gs );
		$t_ok( '[5] fields-get（含 include_pii）的輸出不含秘密的真值、hash 就是 HMAC 那個', is_array( $gs ) && false === strpos( $gsj, 'ysmcp03-pass-VALUE' ) && false === strpos( $gsj, 'raw-secret-value' ) && $hs2 === ( $gs['hash'] ?? '' ) && $hs2 !== hash( 'sha256', \YangSheep\MCP\Security\YSCanonicalJson::encode( [ 'object' => [ 'post', 'post', (string) $t_draft ], 'values' => (array) ( $gs['values'] ?? [] ) ] ) ), $gsj );
		$p0  = YSFieldRegistry::prepare( 'post', 'post', 0, [ 'ysmcp03_meta_num' => 7, 'ysmcp03_acf_text' => '新文章', 'ysmcp03_fm_note' => '新文章' ] );
		$c0  = YSFieldRegistry::commit( 'post', 'post', 0, $p0 );
		$new = $mk_post( 'new', 'draft' );
		$c1  = YSFieldRegistry::commit( 'post', 'post', $new, $p0 );
		$t_ok( '[5] 新物件：object_id 0 先 prepare、建好之後用新 ID commit（ID 0 不能 commit）', [] === $p0['errors'] && [] === array_filter( $p0['before'], static fn( $v ) => null !== $v && '' !== $v && [] !== $v ) &&'ys_mcp_fields_object_id' === $t_code( $c0 ) && true === $c1 && '7' === (string) get_post_meta( $new, 'ysmcp03_meta_num', true ) && '新文章' === get_post_meta( $new, 'ysmcp03_acf_text', true ) && '新文章' === get_post_meta( $new, 'ysmcp03_fm_note', true ), $t_json( [ $p0['errors'], $t_msg( $c0 ), $t_msg( $c1 ) ] ) );

		/* ───── 6 工具 ───── */
		$t_ok( '[6] 三支工具註冊在 core（content 家族）、風險：讀、讀、寫', function_exists( 'wp_has_ability' ) && wp_has_ability( 'ys-mcp/fields-schema' ) && wp_has_ability( 'ys-mcp/fields-get' ) && wp_has_ability( 'ys-mcp/fields-update' ) && YSAbilityPolicy::RISK_READ === YSAbilityPolicy::risk( wp_get_ability( 'ys-mcp/fields-schema' ) ) && YSAbilityPolicy::RISK_READ === YSAbilityPolicy::risk( wp_get_ability( 'ys-mcp/fields-get' ) ) && YSAbilityPolicy::RISK_WRITE === YSAbilityPolicy::risk( wp_get_ability( 'ys-mcp/fields-update' ) ) && 'core' === wp_get_ability( 'ys-mcp/fields-update' )->get_meta_item( 'ys_pack', '' ) && [ 'content', 'content', 'content' ] === array_map( static fn( $n ) => \YangSheep\MCP\Policy\YSToolScope::family( wp_get_ability( 'ys-mcp/' . $n ) ), [ 'fields-schema', 'fields-get', 'fields-update' ] ) );
		$upd = wp_get_ability( 'ys-mcp/fields-update' );
		$t_ok( '[6] fields-update 有 validate、preview、approval_when、risk_when', $upd instanceof \WP_Ability && is_callable( $upd->get_meta_item( 'ys_validate', null ) ) && is_callable( $upd->get_meta_item( 'ys_preview', null ) ) && is_callable( $upd->get_meta_item( 'ys_approval_when', null ) ) && is_callable( YSAbilityPolicy::risk_when( $upd ) ) );
		$s = YSFieldTools::schema( [ 'object_type' => 'post', 'object_id' => $t_draft ] );
		$t_ok( '[6] fields-schema：物件與欄位清單', is_array( $s ) && 'post' === $s['subtype'] && $s['count'] === count( $s['fields'] ) && $s['count'] > 20, $t_msg( $s ) );
		$g = YSFieldTools::get( [ 'object_type' => 'post', 'object_id' => $t_draft, 'names' => [ 'ysmcp03_acf_text', 'ysmcp03_meta_phone', 'ysmcp03_nope' ] ] );
		$t_ok( '[6] fields-get：values、hash、unknown、masked', is_array( $g ) && 64 === strlen( (string) $g['hash'] ) && [ 'ysmcp03_nope' ] === $g['unknown'] && [ 'ysmcp03_meta_phone' ] === $g['masked'], $t_msg( $g ) );
		$t_ok( '[6] fields-get 的 hash 跟讀哪些名稱無關', $g['hash'] === YSFieldTools::get( [ 'object_type' => 'post', 'object_id' => $t_draft ] )['hash'] );
		$u1 = YSFieldTools::update( [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_acf_text' => '工具寫入', 'ysmcp03_meta_num' => 5 ], 'expected_hash' => $g['hash'] ] );
		$t_ok( '[6] fields-update：寫入、回 before／after（讀回）／新 hash', is_array( $u1 ) && '工具寫入' === ( ( (array) $u1['after'] )['ysmcp03_acf_text'] ?? '' ) && $u1['hash'] !== $g['hash'] && $u1['hash'] === YSFieldRegistry::hash( 'post', 'post', $t_draft ), $t_msg( $u1 ) );
		$u2 = YSFieldTools::update( [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_acf_text' => '舊 hash' ], 'expected_hash' => $g['hash'] ] );
		$t_ok( '[6] 樂觀鎖：舊 hash 回 content_changed、沒寫', 'ys_mcp_fields_content_changed' === $t_code( $u2 ) && '工具寫入' === get_post_meta( $t_draft, 'ysmcp03_acf_text', true ), $t_msg( $u2 ) );
		$h  = YSFieldRegistry::hash( 'post', 'post', $t_draft );
		$u3 = YSFieldTools::update( [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_acf_text' => '不該寫', 'ysmcp03_acf_num' => 999 ], 'expected_hash' => $h ] );
		$t_ok( '[6] 有一個不合法：整批不寫、錯誤列在 data.errors', 'ys_mcp_fields_invalid' === $t_code( $u3 ) && '工具寫入' === get_post_meta( $t_draft, 'ysmcp03_acf_text', true ) && 1 === count( (array) ( $u3->get_error_data()['errors'] ?? [] ) ), $t_msg( $u3 ) );
		$pv = YSFieldTools::preview_update( [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_acf_text' => '預覽後', 'ysmcp03_meta_num' => null ], 'expected_hash' => $h ] );
		$rowtxt = $t_json( $pv['rows'] ?? [] );
		$t_ok( '[6] 預覽：每個欄位 前 → 後、清空的列紅色、警示寫清空', false !== strpos( $rowtxt, '工具寫入 → 預覽後' ) && false !== strpos( $rowtxt, '5 → （空）' ) && false !== strpos( $rowtxt, 'danger' ) && false !== strpos( $t_json( $pv['warnings'] ?? [] ), 'ysmcp03_meta_num' ), $t_json( $pv ) );
		$t_ok( '[6] risk_when：清空有值的欄位→破壞性；一般修改→不升級', YSAbilityPolicy::RISK_DESTRUCTIVE === YSFieldTools::risk_when_update( [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_meta_num' => null ], 'expected_hash' => $h ] ) && null === YSFieldTools::risk_when_update( [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_meta_num' => 6 ], 'expected_hash' => $h ] ) );
		$gq = static fn( array $group ): array => [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_acf_group' => $group ], 'expected_hash' => $h ];
		$t_ok( '[6] risk_when：group 子欄位清空（null、空字串、遮蔽中的個資子欄位）→破壞性；只改子欄位→不升級', YSAbilityPolicy::RISK_DESTRUCTIVE === YSFieldTools::risk_when_update( $gq( [ 'g_text' => null ] ) ) && YSAbilityPolicy::RISK_DESTRUCTIVE === YSFieldTools::risk_when_update( $gq( [ 'g_text' => '' ] ) ) && YSAbilityPolicy::RISK_DESTRUCTIVE === YSFieldTools::risk_when_update( $gq( [ 'g_phone' => null ] ) ) && null === YSFieldTools::risk_when_update( $gq( [ 'g_text' => '群組新文字' ] ) ) && '群組文字' === get_post_meta( $t_draft, 'ysmcp03_acf_group_g_text', true ) );
		$gpv = YSFieldTools::preview_update( $gq( [ 'g_text' => null ] ) );
		$gpr = array_values( array_filter( (array) ( $gpv['rows'] ?? [] ), static fn( $r ) => false !== strpos( $t_json( $r ), 'ysmcp03_acf_group' ) ) );
		$t_ok( '[6] 預覽：group 子欄位清空的列紅色、警示寫清空', 1 === count( $gpr ) && 'danger' === ( $gpr[0]['tone'] ?? '' ) && false !== strpos( $t_json( $gpv['warnings'] ?? [] ), 'ysmcp03_acf_group' ), $t_json( $gpv ) );
		$cp  = new \ReflectionMethod( YSFieldTools::class, 'clears_part' );
		$sch = [
			'type'       => 'object',
			'properties' => [
				'inner' => [ 'type' => 'object', 'properties' => [ 'x' => [ 'type' => 'string' ] ] ],
				'rows'  => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
				'ids'   => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ],
			],
		];
		$t_ok( '[6] group 巢狀：內層子欄位清空、子欄位裡的列變少、ID 清單變短都算；改值、原本就空、清單變長不算', true === $cp->invoke( null, $sch, [ 'inner' => [ 'x' => null ] ], [ 'inner' => [ 'x' => 'v', 'y' => 'w' ] ], 0 ) && true === $cp->invoke( null, $sch, [ 'rows' => [ [ 'a' => 1 ] ] ], [ 'rows' => [ [ 'a' => 1 ], [ 'a' => 2 ] ] ], 0 ) && false === $cp->invoke( null, $sch, [ 'inner' => [ 'x' => 'new' ] ], [ 'inner' => [ 'x' => 'v' ] ], 0 ) && false === $cp->invoke( null, $sch, [ 'inner' => [ 'x' => null ] ], [ 'inner' => [ 'x' => '' ] ], 0 ) && true === $cp->invoke( null, $sch, [ 'ids' => [ 1 ] ], [ 'ids' => [ 1, 2 ] ], 0 ) && false === $cp->invoke( null, $sch, [ 'ids' => [ 1, 2, 3 ] ], [ 'ids' => [ 1, 2 ] ], 0 ) );
		// 清單類（相簿、關聯、多選、checkbox、陣列型 meta）項目變少：比照 repeater 算破壞性；項目一樣多（換順序、換一項）不算。
		$lq = static fn( array $values ): array => [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => $values, 'expected_hash' => $h ];
		$lr = [
			'rel'      => YSFieldTools::risk_when_update( $lq( [ 'ysmcp03_acf_rel' => [ $t_pub ] ] ) ),
			'msel'     => YSFieldTools::risk_when_update( $lq( [ 'ysmcp03_acf_msel' => [ 'a' ] ] ) ),
			'tags'     => YSFieldTools::risk_when_update( $lq( [ 'ysmcp03_meta_tags' => [ 'a' ] ] ) ),
			'reorder'  => YSFieldTools::risk_when_update( $lq( [ 'ysmcp03_acf_msel' => [ 'b', 'a' ] ] ) ),
			'grow'     => YSFieldTools::risk_when_update( $lq( [ 'ysmcp03_acf_rel' => [ $t_pub, $t_page ], 'ysmcp03_meta_tags' => [ 'a', 'b', 'c' ] ] ) ),
		];
		$t_ok( '[6] risk_when：關聯、多選、陣列型 meta 項目變少→破壞性；換順序、變多→不升級', [ 'rel' => YSAbilityPolicy::RISK_DESTRUCTIVE, 'msel' => YSAbilityPolicy::RISK_DESTRUCTIVE, 'tags' => YSAbilityPolicy::RISK_DESTRUCTIVE, 'reorder' => null, 'grow' => null ] === $lr, $t_json( [ $lr, YSFieldRegistry::get( 'post', 'post', $t_draft, [ 'ysmcp03_acf_rel', 'ysmcp03_acf_msel', 'ysmcp03_meta_tags' ] ) ] ) );
		$lk0 = YSFieldRegistry::get( 'post', 'post', $t_draft, [ 'ysmcp03_acf_link' ] )['ysmcp03_acf_link'] ?? null;
		$t_ok( '[6] risk_when：ACF 連結（整個換掉）少送原本有值的 title、target → 破壞性；每個鍵都送 → 不升級', is_array( $lk0 ) && '' !== (string) ( $lk0['title'] ?? '' ) && YSAbilityPolicy::RISK_DESTRUCTIVE === YSFieldTools::risk_when_update( $lq( [ 'ysmcp03_acf_link' => [ 'url' => (string) $lk0['url'] ] ] ) ) && null === YSFieldTools::risk_when_update( $lq( [ 'ysmcp03_acf_link' => [ 'url' => 'https://example.com/ysmcp03-new', 'title' => '新連結', 'target' => '_blank' ] ] ) ), $t_json( $lk0 ) );		$t_ok( '[6] 清單類的常數：相簿、多篇文章／分類／使用者、多選、checkbox、repeater、flexible', [] === array_diff( [ 'gallery', 'posts', 'terms', 'users', 'multiselect', 'checkbox', 'repeater', 'flexible' ], ( new \ReflectionClassConstant( YSFieldTools::class, 'LIST_TYPES' ) )->getValue() ) );
		// 預覽與說明文字：個資前後值遮蔽並寫明；核准規則照實際寫（不是一律網站管理員核准）。
		$ppv = YSFieldTools::preview_update( $lq( [ 'ysmcp03_meta_phone' => '0900111222' ] ) );
		$udesc = (string) ( YSFieldTools::definitions()['fields-update']['description'] ?? '' );
		$t_ok( '[6] 預覽：個資欄位前後值遮蔽、警示寫明遮蔽；工具說明寫核准規則（本人核准、破壞性只限網站管理員），不寫一律網站管理員核准', false === strpos( $t_json( $ppv ), '0900111222' ) && false === strpos( $t_json( $ppv['rows'] ?? [] ), '0912345678' ) && false !== strpos( $t_json( $ppv['warnings'] ?? [] ), '遮蔽' ) && false === strpos( $udesc, '一律要網站管理員核准' ) && false !== strpos( $udesc, '核准規則' ) && false !== strpos( $udesc, '只有網站管理員能核准' ), $t_json( [ $ppv, $udesc ] ) );
		$t_ok( '[6] approval_when：已發佈要核准、草稿不用、分類項目與使用者要', true === YSFieldTools::approval_when_update( [ 'object_type' => 'post', 'object_id' => $t_pub ] ) && false === YSFieldTools::approval_when_update( [ 'object_type' => 'post', 'object_id' => $t_draft ] ) && true === YSFieldTools::approval_when_update( [ 'object_type' => 'term', 'object_id' => $t_cat ] ) && true === YSFieldTools::approval_when_update( [ 'object_type' => 'user', 'object_id' => $t_author ] ) );
		$u4 = YSFieldTools::update( [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_meta_phone' => YSFieldRegistry::get( 'post', 'post', $t_draft, [ 'ysmcp03_meta_phone' ] )['ysmcp03_meta_phone'] ], 'expected_hash' => YSFieldRegistry::hash( 'post', 'post', $t_draft ) ] );
		$t_ok( '[6] 遮蔽字串不能寫回（工具層）', 'ys_mcp_fields_invalid' === $t_code( $u4 ) && false !== strpos( $u4->get_error_message(), '遮蔽' ), $t_msg( $u4 ) );
		if ( $t_has_wc && $t_prod > 0 ) {
			$GLOBALS['ysmcp03_fm_mode'] = 'props';
			$hp = YSFieldRegistry::hash( 'post', 'product', $t_prod );
			$pp = YSFieldTools::preview_update( [ 'object_type' => 'post', 'object_id' => $t_prod, 'values' => [ 'usd' => 10, 'ysmcp03_pp_rate' => 31.5 ], 'expected_hash' => $hp ] );
			$t_ok( '[6] props 的預覽：商品 regular_price 100 → 315', false !== strpos( $t_json( $pp['rows'] ?? [] ), '100 → 315' ), $t_json( $pp ) );
			$up = YSFieldTools::update( [ 'object_type' => 'post', 'object_id' => $t_prod, 'values' => [ 'usd' => 10, 'ysmcp03_pp_rate' => 31.5 ], 'expected_hash' => $hp ] );
			$wp = wc_get_product( $t_prod );
			$t_ok( '[6] compute 的 props 套到商品：regular_price 315、meta 也寫了', is_array( $up ) && $wp instanceof \WC_Product && '315' === $wp->get_regular_price( 'edit' ) && '315' === (string) get_post_meta( $t_prod, 'ysmcp03_pp_twd', true ) && '315' === ( ( (array) $up['props'] )['regular_price']['after'] ?? '' ), $t_msg( $up ) );
			$throw = static function () {
				throw new \RuntimeException( 'ysmcp03 商品存檔失敗' );
			};
			add_action( 'woocommerce_before_product_object_save', $throw );
			$hp2 = YSFieldRegistry::hash( 'post', 'product', $t_prod );
			$uf  = YSFieldTools::update( [ 'object_type' => 'post', 'object_id' => $t_prod, 'values' => [ 'usd' => 20 ], 'expected_hash' => $hp2 ] );
			remove_action( 'woocommerce_before_product_object_save', $throw );
			$wp = wc_get_product( $t_prod );
			$t_ok( '[6] 商品存檔失敗：欄位也還原（hash 不變、價格不變）', 'ys_mcp_fields_props_failed' === $t_code( $uf ) && $hp2 === YSFieldRegistry::hash( 'post', 'product', $t_prod ) && '315' === $wp->get_regular_price( 'edit' ) && false !== strpos( $uf->get_error_message(), '已還原' ) && false === strpos( $uf->get_error_message(), 'ysmcp03 商品存檔失敗' ), $t_msg( $uf ) );
			$GLOBALS['ysmcp03_fm_mode'] = 'ok';
			// 商品屬性（compute 會改的價格、特價…）的改前值也在 hash 裡：讀取之後有人改了特價，用舊 hash 更新要回 content_changed。
			$hq = YSFieldRegistry::hash( 'post', 'product', $t_prod );
			$wq = wc_get_product( $t_prod );
			$wq->set_sale_price( '199' );
			$wq->save();
			$hq2 = YSFieldRegistry::hash( 'post', 'product', $t_prod );
			$uq  = YSFieldTools::update( [ 'object_type' => 'post', 'object_id' => $t_prod, 'values' => [ 'ysmcp03_pp_rate' => 30 ], 'expected_hash' => $hq ] );
			$wq  = wc_get_product( $t_prod );
			$wq->set_sale_price( '' );
			$wq->save();
			$t_ok( '[6] 商品特價在讀取之後被改：hash 不同、用舊 hash 更新回 content_changed、沒寫', $hq !== $hq2 && 'ys_mcp_fields_content_changed' === $t_code( $uq ) && '30' !== (string) get_post_meta( $t_prod, 'ysmcp03_pp_rate', true ) && $hq === YSFieldRegistry::hash( 'post', 'product', $t_prod ), $t_json( [ $hq, $hq2, $t_msg( $uq ) ] ) );
		} else {
			$t_skipf( '[6] props 套到商品與失敗還原', '沒有 WooCommerce' );
		}
		// 權限：低權限帳號。
		wp_set_current_user( $t_author );
		$t_ok( '[6] 作者：別人的文章 fields-get／fields-update 沒權限', 'ys_mcp_forbidden' === $t_code( YSFieldTools::can_get( [ 'object_type' => 'post', 'object_id' => $t_draft ] ) ) && 'ys_mcp_forbidden' === $t_code( YSFieldTools::can_update( [ 'object_type' => 'post', 'object_id' => $t_pub ] ) ) );
		$t_ok( '[6] 作者：自己的草稿可以、include_pii 要 manage_options、分類項目沒權限', true === YSFieldTools::can_get( [ 'object_type' => 'post', 'object_id' => $t_mine ] ) && 'ys_mcp_forbidden' === $t_code( YSFieldTools::can_get( [ 'object_type' => 'post', 'object_id' => $t_mine, 'include_pii' => true ] ) ) && 'ys_mcp_forbidden' === $t_code( YSFieldTools::can_update( [ 'object_type' => 'term', 'object_id' => $t_cat ] ) ) );
		$ma = array_column( YSFieldRegistry::schema( 'post', 'post', $t_mine ), null, 'name' );
		$pa = YSFieldRegistry::prepare( 'post', 'post', $t_mine, [ 'ysmcp03_meta_auth' => 'x' ] );
		$t_ok( '[6] 逐鍵權限：auth_callback 不放行的 meta 對作者只讀、寫入回 forbidden', false === ( $ma['ysmcp03_meta_auth']['writable'] ?? true ) && in_array( 'ys_mcp_fields_readonly', $t_codes( $pa ), true ), $t_json( [ $ma['ysmcp03_meta_auth'] ?? null, $pa['errors'] ] ) );
		$pa2 = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_text' => 'x' ] );
		$t_ok( '[6] 登錄層也再檢查物件權限（作者 prepare 別人的文章回 forbidden）', [ 'ys_mcp_forbidden' ] === $t_codes( $pa2 ) && 'ys_mcp_forbidden' === $t_code( YSFieldRegistry::commit( 'post', 'post', $t_draft, [ 'meta' => [ 'ysmcp03_meta_num' => 1 ] ] ) ) );
		$pm = YSFieldRegistry::prepare( 'post', 'post', 0, [ 'ysmcp03_meta_auth' => 'x' ] );
		$t_ok( '[6] 新物件（ID 0）的逐鍵權限照 map_meta_cap 模擬（作者沒權限）', in_array( 'ys_mcp_fields_readonly', $t_codes( $pm ), true ), $t_json( $pm['errors'] ) );
		// 使用者的模組欄位：本人（作者）改自己的，預設不行（要 edit_users），self_editable 的群組可以。
		$su = array_column( YSFieldRegistry::schema( 'user', '', $t_author ), null, 'name' );
		$t_ok( '[6] 作者看自己的使用者欄位：沒宣告 self_editable 的模組欄位只讀（原因寫 edit_users）、self_editable 的可寫', false === ( $su['ysmcp03_fm_ulevel']['writable'] ?? true ) && false !== strpos( (string) ( $su['ysmcp03_fm_ulevel']['readonly_reason'] ?? '' ), 'edit_users' ) && true === ( $su['ysmcp03_fm_unick']['writable'] ?? false ), $t_json( [ $su['ysmcp03_fm_ulevel'] ?? null, $su['ysmcp03_fm_unick'] ?? null ] ) );
		$pl = YSFieldRegistry::prepare( 'user', '', $t_author, [ 'ysmcp03_fm_ulevel' => 'x' ] );
		$cl = YSFieldRegistry::commit( 'user', '', $t_author, [ 'module:' . $t_mod => [ 'ysmcp03_fm_ulevel' => 'x' ] ] );
		$t_ok( '[6] 作者改自己的會員等級（模組欄位）：prepare 回 readonly、繞過 prepare 直接 commit 也擋、值沒變', [ 'ys_mcp_fields_readonly' ] === $t_codes( $pl ) && is_wp_error( $cl ) && 'y' === get_user_meta( $t_author, 'ysmcp03_fm_ulevel', true ), $t_json( [ $pl['errors'], $t_msg( $cl ) ] ) );
		$pn = YSFieldRegistry::prepare( 'user', '', $t_author, [ 'ysmcp03_fm_unick' => 'ysmcp03 暱稱' ] );
		$t_ok( '[6] 作者改自己的 self_editable 欄位：可以', [] === $pn['errors'] && true === YSFieldRegistry::commit( 'user', '', $t_author, $pn ) && 'ysmcp03 暱稱' === get_user_meta( $t_author, 'ysmcp03_fm_unick', true ), $t_json( $pn['errors'] ) );
		$t_ok( '[6] 作者改別人（管理員）的使用者欄位：物件層就擋', [ 'ys_mcp_forbidden' ] === $t_codes( YSFieldRegistry::prepare( 'user', '', $t_admin, [ 'ysmcp03_fm_unick' => 'x' ] ) ) );
		// 文章、附件類欄位要讀得到（read_post）：管理員的私密文章、附在上面的圖片、管理員的草稿頁面，作者都不能連。
		$pr = YSFieldRegistry::prepare( 'post', 'post', $t_mine, [ 'ysmcp03_acf_post' => $t_page, 'ysmcp03_acf_rel' => [ $t_priv ], 'ysmcp03_acf_img' => $t_img_priv, 'ysmcp03_fm_post' => $t_priv, 'ysmcp03_fm_img' => $t_img_priv ] );
		$pre = array_column( $pr['errors'], 'code', 'name' );
		$t_ok( '[6] 作者：ACF 文章、關聯、圖片與模組的文章、圖片欄位，連到讀不到的（私密、別人的草稿）都回錯，訊息不分找不到或沒權限', 5 === count( $pre ) && [ 'ys_mcp_fields_invalid' ] === array_values( array_unique( $pre ) ) && false !== strpos( YSFieldRegistry::errors_text( $pr['errors'] ), '不存在或你沒有權限讀' ), $t_json( $pr['errors'] ) );
		$pr2 = YSFieldRegistry::prepare( 'post', 'post', $t_mine, [ 'ysmcp03_acf_rel' => [ $t_pub ], 'ysmcp03_acf_img' => $t_img_free, 'ysmcp03_fm_post' => $t_pub, 'ysmcp03_fm_img' => $t_img_free ] );
		$t_ok( '[6] 作者：連到讀得到的（已發佈文章、沒附加到文章的圖片）照常通過', [] === $pr2['errors'], $t_json( $pr2['errors'] ) );
		wp_set_current_user( $t_admin );
		$pa3 = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_acf_rel' => [ $t_priv ], 'ysmcp03_acf_img' => $t_img_priv, 'ysmcp03_fm_post' => $t_priv, 'ysmcp03_fm_img' => $t_img_priv ] );
		$t_ok( '[6] 管理員：同樣的私密文章與圖片讀得到、可以連', [] === $pa3['errors'], $t_json( $pa3['errors'] ) );
		$pm4 = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_fm_post' => 999999999 ] );
		$pm5 = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_fm_img' => $t_pdf ] );
		$pm6 = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_fm_img' => $t_pub ] );
		$pm7 = YSFieldRegistry::prepare( 'post', 'post', $t_draft, [ 'ysmcp03_fm_post' => $t_img ] );
		$t_ok( '[6] 模組的文章、圖片欄位：不存在的文章、不是圖片的附件、不是附件的文章、拿附件當文章都回錯', [ 'ys_mcp_fields_invalid' ] === $t_codes( $pm4 ) && false !== strpos( YSFieldRegistry::errors_text( $pm5['errors'] ), '不是圖片' ) && [ 'ys_mcp_fields_invalid' ] === $t_codes( $pm6 ) && [ 'ys_mcp_fields_invalid' ] === $t_codes( $pm7 ), $t_json( [ $pm4['errors'], $pm5['errors'], $pm6['errors'], $pm7['errors'] ] ) );
		// ACF 雙向關聯的權限：加入、移除的對方都要能編輯（作者讀得到管理員已發佈的文章，但不能改它的反向欄位）。
		wp_set_current_user( $t_author );
		$pba = YSFieldRegistry::prepare( 'post', 'post', $t_mine, [ 'ysmcp03_acf_birel' => [ $t_pub ] ] );
		$cba = YSFieldRegistry::commit( 'post', 'post', $t_mine, [ 'acf' => [ 'ysmcp03_acf_birel' => [ 'key' => 'field_ysmcp03_birel', 'value' => [ (string) $t_pub ] ] ] ] );
		$t_ok( '[6] 作者：雙向關聯加入管理員已發佈的文章（讀得到、不能編輯）→ prepare 回錯；繞過 prepare 直接 commit 也擋；兩邊都沒被改', [ 'ys_mcp_fields_invalid' ] === $t_codes( $pba ) && false !== strpos( YSFieldRegistry::errors_text( $pba['errors'] ), '編輯權限' ) && is_wp_error( $cba ) && [] === $birel( $t_pub ) && [] === $birel( $t_mine ), $t_json( [ $pba['errors'], $t_msg( $cba ), $birel( $t_pub ), $birel( $t_mine ) ] ) );
		$pbb = YSFieldRegistry::prepare( 'post', 'post', $t_mine, [ 'ysmcp03_acf_birel' => [ $t_mine2 ] ] );
		$cbb = YSFieldRegistry::commit( 'post', 'post', $t_mine, $pbb );
		$t_ok( '[6] 作者：雙向關聯加入自己的另一篇草稿可以，對方也寫了反向參照', [] === $pbb['errors'] && true === $cbb && [ $t_mine2 ] === $birel( $t_mine ) && [ $t_mine ] === $birel( $t_mine2 ), $t_json( [ $pbb['errors'], $t_msg( $cbb ), $birel( $t_mine ), $birel( $t_mine2 ) ] ) );
		wp_set_current_user( $t_admin );
		$cbc = YSFieldRegistry::commit( 'post', 'post', $t_mine, YSFieldRegistry::prepare( 'post', 'post', $t_mine, [ 'ysmcp03_acf_birel' => [ $t_mine2, $t_pub ] ] ) );
		wp_set_current_user( $t_author );
		$pbd = YSFieldRegistry::prepare( 'post', 'post', $t_mine, [ 'ysmcp03_acf_birel' => [ $t_mine2 ] ] );
		$t_ok( '[6] 作者：雙向關聯移除管理員的文章（要改它的反向欄位）也要能編輯它 → 回錯', true === $cbc && [ $t_mine ] === $birel( $t_pub ) && [ 'ys_mcp_fields_invalid' ] === $t_codes( $pbd ), $t_json( [ $t_msg( $cbc ), $birel( $t_pub ), $pbd['errors'] ] ) );
		wp_set_current_user( $t_admin );
		$t_ok( '[6] 管理員：同一個 meta 可以寫', true === ( array_column( YSFieldRegistry::schema( 'post', 'post', $t_mine ), null, 'name' )['ysmcp03_meta_auth']['writable'] ?? false ) );

		/* ───── 7 端到端（YSToolCaller） ───── */
		$made = YSAgentRepository::create( [ 'name' => 'ysmcp03-140f-agent', 'user_id' => $t_admin ], $t_admin );
		if ( is_wp_error( $made ) ) {
			throw new \RuntimeException( '建立測試代理失敗：' . $made->get_error_message() );
		}
		$t_agent = (int) $made[0];
		YSGrantRepository::replace( $t_agent, [ 'ys-mcp/fields-schema' => 'auto', 'ys-mcp/fields-get' => 'auto', 'ys-mcp/fields-update' => 'auto' ], YSGrantRepository::SET_BY_ADMIN );
		YSRequestContext::set( YSAgentRepository::find( $t_agent ), '127.0.0.1' );
		$t_call = static function ( string $tool, array $args ): array {
			$res = YSToolCaller::call( 140, [ 'name' => 'ys-mcp__' . $tool, 'arguments' => $args ] );
			$r   = (array) ( $res['result'] ?? [] );
			return [
				'error'       => true === ( $r['isError'] ?? null ),
				'code'        => (string) ( $r['structuredContent']['code'] ?? '' ),
				'approval_id' => (int) ( $r['structuredContent']['approval_id'] ?? 0 ),
				'sc'          => (array) ( $r['structuredContent'] ?? [] ),
				'text'        => (string) ( $r['content'][0]['text'] ?? '' ),
			];
		};
		$names = array_column( YSToolCatalog::list_tools(), 'name' );
		$t_ok( '[7] tools/list 有三支欄位工具', [] === array_diff( [ 'ys-mcp__fields-schema', 'ys-mcp__fields-get', 'ys-mcp__fields-update' ], $names ) );
		$hd = $t_call( 'fields-get', [ 'object_type' => 'post', 'object_id' => $t_draft ] )['sc']['hash'] ?? '';
		$e1 = $t_call( 'fields-update', [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_fm_note' => '端到端草稿' ], 'expected_hash' => $hd ] );
		$t_ok( '[7] 草稿：授權自動就直接執行', false === $e1['error'] && 0 === $e1['approval_id'] && '端到端草稿' === get_post_meta( $t_draft, 'ysmcp03_fm_note', true ), $e1['code'] . ' ' . $e1['text'] );
		$hp = $t_call( 'fields-get', [ 'object_type' => 'post', 'object_id' => $t_pub ] )['sc']['hash'] ?? '';
		$pub_args = [ 'object_type' => 'post', 'object_id' => $t_pub, 'values' => [ 'ysmcp03_acf_text' => '已發佈的改動' ], 'expected_hash' => $hp ];
		$e2 = $t_call( 'fields-update', $pub_args );
		$t_ok( '[7] 已發佈：開核准單、沒有執行', 'approval_required' === $e2['code'] && $e2['approval_id'] > 0 && '' === (string) get_post_meta( $t_pub, 'ysmcp03_acf_text', true ), $e2['code'] . ' ' . $e2['text'] );
		$row  = $e2['approval_id'] > 0 ? YSApprovalRepository::find( $e2['approval_id'] ) : null;
		$hpv  = is_array( $row ) ? $t_json( json_decode( (string) ( $row['human_preview'] ?? '' ), true ) ) : '';
		$t_ok( '[7] 核准單的預覽有 前 → 後', false !== strpos( $hpv, '（空） → 已發佈的改動' ), $hpv );
		if ( $e2['approval_id'] > 0 ) {
			YSApprovalRepository::approve( $e2['approval_id'], $t_admin, 24 );
			$e3 = $t_call( 'fields-update', $pub_args + [ YSToolCatalog::APPROVAL_ARG => $e2['approval_id'] ] );
			$t_ok( '[7] 核准後帶單號再呼叫：執行', false === $e3['error'] && '已發佈的改動' === get_post_meta( $t_pub, 'ysmcp03_acf_text', true ), $e3['code'] . ' ' . $e3['text'] );
		}
		$hd2 = YSFieldRegistry::hash( 'post', 'post', $t_draft );
		$e4  = $t_call( 'fields-update', [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_fm_note' => null ], 'expected_hash' => $hd2 ] );
		$row4 = $e4['approval_id'] > 0 ? YSApprovalRepository::find( $e4['approval_id'] ) : null;
		$t_ok( '[7] 草稿清空欄位：升成破壞性、開只限網站管理員核准的單、沒有執行', 'approval_required' === $e4['code'] && $e4['approval_id'] > 0 && false !== strpos( (string) ( $row4['human_preview'] ?? '' ), '"ys_admin_only":true' ) && '端到端草稿' === get_post_meta( $t_draft, 'ysmcp03_fm_note', true ), $e4['code'] . ' ' . $e4['text'] );
		$e7   = $t_call( 'fields-update', [ 'object_type' => 'post', 'object_id' => $t_draft, 'values' => [ 'ysmcp03_acf_group' => [ 'g_text' => null ] ], 'expected_hash' => $hd2 ] );
		$row7 = $e7['approval_id'] > 0 ? YSApprovalRepository::find( $e7['approval_id'] ) : null;
		$t_ok( '[7] 草稿清空 group 的子欄位：也升成破壞性、開只限網站管理員核准的單、沒有執行', 'approval_required' === $e7['code'] && $e7['approval_id'] > 0 && false !== strpos( (string) ( $row7['human_preview'] ?? '' ), '"ys_admin_only":true' ) && '群組文字' === get_post_meta( $t_draft, 'ysmcp03_acf_group_g_text', true ), $e7['code'] . ' ' . $e7['text'] );
		$before_n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $t_agent ) ); // phpcs:ignore WordPress.DB
		$e5 = $t_call( 'fields-update', [ 'object_type' => 'post', 'object_id' => $t_pub, 'values' => [ 'ysmcp03_acf_text' => '舊 hash' ], 'expected_hash' => $hp ] );
		$after_n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $t_agent ) ); // phpcs:ignore WordPress.DB
		$t_ok( '[7] hash 不對：直接回錯、不開核准單', true === $e5['error'] && 'ys_mcp_fields_content_changed' === $e5['code'] && $before_n === $after_n, $e5['code'] . ' ' . $e5['text'] );
		$e6 = $t_call( 'fields-get', [ 'object_type' => 'post', 'object_id' => $t_draft, 'include_pii' => true ] );
		$e6v = (array) ( $e6['sc']['values'] ?? [] );
		$t_ok( '[7] 綁定管理員：include_pii 顯示個資', false === $e6['error'] && '0912345678' === ( $e6v['ysmcp03_meta_phone'] ?? '' ), $e6['code'] . ' ' . $e6['text'] );
		$t_ok( '[7] fields-get 回給 AI 的內容（文字與 structuredContent）不含秘密的真值', false === strpos( $e6['text'] . $t_json( $e6['sc'] ), 'ysmcp03-pass-VALUE' ) && 0 === strpos( (string) ( $e6v['ysmcp03_acf_pass'] ?? '' ), '[ys-mcp-masked' ), (string) ( $e6v['ysmcp03_acf_pass'] ?? '' ) );
		YSRequestContext::clear();
	} catch ( \Throwable $e ) {
		$t_ok( '[例外] ' . get_class( $e ), false, $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
}

/* ───── 清理 ───── */
try {
	if ( class_exists( YSRequestContext::class ) ) {
		YSRequestContext::clear();
	}
	wp_set_current_user( $t_admin );
	// ACF：資料庫的欄位群組刪掉（還關著 acf-json 時刪）；本機群組移除（只在這個程序）。
	if ( $t_db_group > 0 && 'acf-field-group' === get_post_type( $t_db_group ) && 0 === strpos( (string) get_the_title( $t_db_group ), 'ysmcp03-140f-' ) ) {
		acf_delete_field_group( $t_db_group );
	}
	foreach ( $t_local_keys as $key ) {
		acf_remove_local_field_group( $key );
	}
	$left_acf = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('acf-field-group','acf-field') AND ( post_title LIKE %s OR post_excerpt LIKE %s OR post_name LIKE %s )", $wpdb->esc_like( $t_tag ) . '%', 'ysmcp03_acf_dbtext', $wpdb->esc_like( 'field_ysmcp03_db_' ) . '%' ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] ACF 存在資料庫的欄位群組與欄位刪掉', 0 === $left_acf, 'left=' . $left_acf );
	foreach ( $t_filters as $row ) {
		remove_filter( $row[0], $row[1], $row[2] );
	}
	unset( $GLOBALS['ysmcp03_fm_cfg'], $GLOBALS['ysmcp03_fm2_cfg'], $GLOBALS['ysmcp03_fm_mode'], $GLOBALS['ysmcp03_fm_calls'], $GLOBALS['ysmcp03x_fail'] );
	// 文章、商品、附件。
	$gone = true;
	foreach ( array_merge( $t_posts, $t_attach ) as $id ) {
		$p = get_post( $id );
		if ( $p && 0 === strpos( $p->post_title, 'ysmcp03-140f-' ) ) {
			if ( 'product' === $p->post_type && function_exists( 'wc_get_product' ) && wc_get_product( $id ) ) {
				wc_get_product( $id )->delete( true );
			} else {
				wp_delete_post( $id, true );
			}
		}
		$gone = $gone && null === get_post( $id );
	}
	$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] 測試文章、商品、附件刪掉（讀回沒有殘留）', $gone && 0 === $left, 'left=' . $left );
	// 分類、帳號。
	foreach ( $t_terms as $id ) {
		$term = get_term( $id );
		if ( $term instanceof \WP_Term && 0 === strpos( $term->slug, 'ysmcp03-140f-' ) ) {
			wp_delete_term( $id, $term->taxonomy );
		}
	}
	if ( ! function_exists( 'wp_delete_user' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
	}
	foreach ( $t_users as $id ) {
		$u = get_userdata( $id );
		if ( $u && 0 === strpos( $u->user_login, 'ysmcp03-140f-' ) ) {
			wp_delete_user( $id );
		}
	}
	$left_t = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE slug LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	$left_u = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	$left_m = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->termmeta} WHERE term_id = %d", $t_terms[0] ?? 0 ) ) + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d", $t_users[0] ?? 0 ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] 測試分類、帳號與它們的 meta 刪掉', 0 === $left_t && 0 === $left_u && 0 === $left_m, "terms={$left_t} users={$left_u} meta={$left_m}" );
	// 代理、核准單、稽核。
	if ( $t_agent > 0 ) {
		$ag = YSAgentRepository::find( $t_agent );
		if ( is_array( $ag ) && 'ysmcp03-140f-agent' === $ag['name'] ) {
			YSAgentRepository::revoke( $t_agent );
			YSAgentRepository::delete( $t_agent );
		}
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$left_a = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $t_agent ) ) // phpcs:ignore WordPress.DB
			+ (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $t_agent ) ); // phpcs:ignore WordPress.DB
		$t_ok( '[清理] 測試代理、核准單、稽核紀錄刪掉', null === YSAgentRepository::find( $t_agent ) && 0 === $left_a );
	}
	// 暫時外掛：停用、刪資料夾、讀回。
	if ( is_plugin_active( $t_base ) ) {
		deactivate_plugins( $t_base, true );
	}
	foreach ( [ $t_dir . '/' . $t_mod . '.php', $t_dir2 . '/' . $t_mod2 . '.php' ] as $file ) {
		if ( is_file( $file ) && 0 === strpos( basename( dirname( $file ) ), 'ysmcp03-fields-module' ) ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}
	foreach ( [ $t_dir, $t_dir2 ] as $dir ) {
		if ( is_dir( $dir ) && 0 === strpos( basename( $dir ), 'ysmcp03-fields-module' ) && [ '.', '..' ] === array_values( (array) scandir( $dir ) ) ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
	wp_clean_plugins_cache( false );
	if ( class_exists( YSModuleInstalledTokens::class ) ) {
		YSModuleInstalledTokens::reset();
		YSModuleInstalledTokens::all(); // 快取表的識別字重算一次（不留暫時外掛那份）。
	}
	$t_reload();
	$active = (array) get_option( 'active_plugins', [] );
	$t_ok( '[清理] 暫時外掛停用、資料夾刪掉、模組清單沒有它', ! in_array( $t_base, $active, true ) && ! file_exists( $t_dir ) && ! file_exists( $t_dir2 ) && ! YSModuleRegistrations::is_registered( $t_mod ) && ! array_key_exists( $t_base, (array) get_plugins() ), $t_json( [ file_exists( $t_dir ), file_exists( $t_dir2 ) ] ) );
	$left_opt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_value LIKE %s", '%' . $wpdb->esc_like( $t_tag ) . '%', '%' . $wpdb->esc_like( 'ysmcp03-fields-module' ) . '%' ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] options 裡沒有測具名稱的殘留', 0 === $left_opt, 'left=' . $left_opt );
} catch ( \Throwable $e ) {
	$t_ok( '[清理] 例外 ' . get_class( $e ), false, $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
}
echo "小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
