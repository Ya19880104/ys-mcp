<?php
/**
 * YS MCP 0.4.0-beta.1 自我測試：四條線合併後的修正（rel040）。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-040b1.php --user=<管理員>
 * 涵蓋（編號＝測項分組）：
 * 1 第三方 ability 宣告 meta.mcp.public=false（照官方 MCP Adapter：明寫的值優先、meta.mcp 不是陣列一律當不公開）：
 *   不列（授權頁分組）、不能授權（組合、快速建立、系統設定的儲存授權）、已存的授權也叫不到（tools/list、tools/call 的訊息講明原因）。
 * 2 「永遠要核准」的工具說明是「一律需要網站管理員核准」（之前分支順序讓這句到不了）；一般工具要核准時說明照舊。
 * 3 initialize 列出網站自建模組（名稱、區塊命名空間 ns/*）與提示「寫內容時優先用這些元件，先用 module-profile／module-block-example 看範例」；
 *   只在有模組工具授權時列；最多 10 個。
 * 4 greenshift-class-upsert：新名稱是模組前台 .css 的類別選擇器時拒收 class_in_module_css（寫出模組與檔案）；markup-validate 的 global_css 同一個錯。
 * 5 「其他」分頁的 VS Code 範例改用 mcpServers（VS Code 官方文件的 Copilot 原生格式），不再用舊的 servers。
 * 6 自訂物流 name、description 不是字串（陣列、null、數字）回 ys_mcp_invalid_input，不會變成 "Array"。
 * 7 MCP 主控台：全部連線的「可用工具 x／y」跟連線詳情一致，只算還在的工具；不在的另外算。
 * 8 多站把帳號移出本站（remove_user_from_blog）時，從本站的 console_access 拿掉這個帳號。
 * 9 OAuth：授權伺服器中繼資料的 scopes_supported 列 offline_access（受保護資源中繼資料不列）；要求 offline_access 時發 mcp offline_access。
 * V 版本與文件（CHANGELOG 1.0.0 段；修正內容的說明在 README）。
 * 自建的東西一律帶 ysmcp03 前綴：只在這個程序註冊的假 ability（ysmcp03-b1x/*）、暫時模組資料夾 wp-content/plugins/ysmcp03-040b1-mod
 * （沒有外掛標頭；區塊 ysmcp03b1/sec 只在這個程序註冊）、代理 ysmcp03-040b1-agent（含稽核）、帳號 ysmcp03-040b1-viewer；
 * console_access 設定測前記原值、結束時寫回原值（原本沒有這一列就刪掉）。
 * 結束時讀回比對：wp_options 名稱跟測前一樣、沒有留下文章、暫時資料夾與快取列都刪乾淨。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（合併後、還沒修）新方法不存在時，該項以例外或不符記 FAIL，不會中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminAjax;
use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Agents\YSQuickCreate;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\OAuth\YSDiscovery;
use YangSheep\MCP\OAuth\YSOAuthUrls;
use YangSheep\MCP\Policy\YSConsoleAccess;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Server\YSMcpServer;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\GreenShift\YSGsReadTools;
use YangSheep\MCP\Tools\GreenShift\YSGsWriteTools;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartShippingTools;
use YangSheep\MCP\Tools\YSPackRegistry;

$b1_fail  = 0;
$b1_pass  = 0;
$b1_skip  = 0;
$b1_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b1_fail, &$b1_pass ): void {
	if ( $ok ) {
		++$b1_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b1_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$b1_skipped = static function ( string $label, string $why ) use ( &$b1_skip ): void {
	++$b1_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b1_try = static function ( string $label, callable $fn ) use ( $b1_check ): void {
	try {
		$r = $fn();
		$b1_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b1_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b1_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$b1_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$b1_put  = static function ( string $path, string $body ): bool {
	return wp_mkdir_p( dirname( $path ) ) && false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};
$b1_call = static function ( string $class, string $method, array $args ) {
	$m = new \ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true ); // 8.1 起不用（8.5 起呼叫會有棄用警告）。
	}
	return $m->invokeArgs( null, $args );
};

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb, $wp_current_filter;
require_once ABSPATH . 'wp-admin/includes/user.php';
// 有沒有註冊（wp_get_ability 查不到會印 _doing_it_wrong 通知，先用 wp_has_ability）。
$b1_exists = static fn( string $n ): bool => function_exists( 'wp_has_ability' ) ? wp_has_ability( $n ) : ( function_exists( 'wp_get_ability' ) && wp_get_ability( $n ) instanceof \WP_Ability );
$b1_admin  = get_current_user_id();
$b1_agent  = 0;
$b1_viewer = 0;
$b1_reg    = [];
$b1_slug   = 'ysmcp03-040b1-mod';
$b1_dir    = WP_PLUGIN_DIR . '/' . $b1_slug;
$b1_file   = $b1_dir . '/' . $b1_slug . '.php';
$b1_name   = 'ysmcp03 040b1 模組';
$b1_block  = 'ysmcp03b1/sec';
$b1_class  = 'ys-ysmcp03b1-sec';
$b1_login  = 'ysmcp03-040b1-viewer';

if ( file_exists( $b1_dir ) || is_link( $b1_dir ) ) {
	echo "FAIL  暫時資料夾已存在（上次沒清乾淨？）：{$b1_dir}，停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( \WP_Block_Type_Registry::get_instance()->is_registered( $b1_block ) ) {
	echo "FAIL  區塊 {$b1_block} 已經註冊（不是這個測試建的），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( get_user_by( 'login', $b1_login ) ) {
	echo "FAIL  帳號 {$b1_login} 已存在（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
foreach ( YSAgentRepository::all() as $b1_row ) {
	if ( 0 === strpos( (string) $b1_row['name'], 'ysmcp03-040b1' ) ) {
		echo "FAIL  已經有名稱 ysmcp03-040b1 開頭的代理（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
		exit( 1 );
	}
}
$b1_left_sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $wpdb->esc_like( 'ysmcp03-040b1' ) . '%' ); // phpcs:ignore WordPress.DB
// 不新增 wp_options 列：測前測後比 option 名稱（非 transient、名稱提到 ys_mcp 或 ysmcp03）。
$b1_opt_sql    = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$b1_opt_names  = (array) $wpdb->get_col( $b1_opt_sql ); // phpcs:ignore WordPress.DB
$b1_posts_all  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
// console_access（設定表的一列）：記原值，結束時寫回。
$b1_settings_table = YSTableMaker::table( 'settings' );
$b1_ca_sql         = $wpdb->prepare( "SELECT setting_value FROM {$b1_settings_table} WHERE setting_key = %s", 'console_access' ); // phpcs:ignore WordPress.DB
$b1_ca_raw         = $wpdb->get_var( $b1_ca_sql ); // phpcs:ignore WordPress.DB

// ─── 暫時模組（沒有外掛標頭；只 include 進這個程序）：一個區塊、一個前台 CSS ───
$b1_source     = "<?php\n/**\n * ysmcp03 自我測試的暫時模組（tests/selftest-040b1.php 建立、結束時刪除；沒有外掛標頭）。\n */\n"
	. "defined( 'ABSPATH' ) || exit;\n\n"
	. "add_action(\n\t'ys_mcp_register',\n\tstatic function ( \$registrar ) {\n"
	. "\t\t\$cfg = \$GLOBALS['ysmcp03_b1_cfg'] ?? null;\n"
	. "\t\tif ( is_array( \$cfg ) ) {\n\t\t\t\$GLOBALS['ysmcp03_b1_result'] = \$registrar->module( 'ysmcp03-040b1-mod', \$cfg );\n\t\t}\n\t}\n);\n";
$b1_block_json = [
	'$schema'    => 'https://schemas.wp.org/trunk/block.json',
	'apiVersion' => 3,
	'name'       => $b1_block,
	'title'      => 'ysmcp03 040b1 區段',
	'category'   => 'widgets',
	'attributes' => [ 'title' => [ 'type' => 'string' ] ],
];
$b1_front_css  = "/* .ys-ysmcp03b1-comment { color: red } */\n." . $b1_class . "{margin:0}\n." . $b1_class . " .ys-ysmcp03b1-inner{padding:0}\n";
$b1_reload     = static function (): void {
	$GLOBALS['ysmcp03_b1_cfg']    = [
		'contract' => 1,
		'name'     => 'ysmcp03 040b1 模組',
	];
	$GLOBALS['ysmcp03_b1_result'] = null;
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleRegistrations::collect();
};

$GLOBALS['ysmcp03_b1_calls'] = [];
$b1_cat = function_exists( 'wp_get_ability' ) && $b1_exists( 'ys-mcp/site-overview' ) ? (string) wp_get_ability( 'ys-mcp/site-overview' )->get_category() : '';

try {
	// ═══════════════ 0. 前提 ═══════════════
	$b1_made = $b1_put( $b1_file, $b1_source )
		&& $b1_put( $b1_dir . '/blocks/sec/block.json', (string) wp_json_encode( $b1_block_json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) )
		&& $b1_put( $b1_dir . '/assets/css/front.css', $b1_front_css );
	if ( ! $b1_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	require_once $b1_file;
	$b1_type = register_block_type( $b1_dir . '/blocks/sec' );
	YSModuleRegistry::verify_sources( false );
	$b1_reload();
	$b1_check(
		'[0] 前提：暫時模組收下、區塊 ysmcp03b1/sec 已註冊並歸給這個模組',
		true === ( $GLOBALS['ysmcp03_b1_result'] ?? null ) && $b1_type instanceof \WP_Block_Type && $b1_slug === YSModuleRegistry::module_of_block( $b1_block ),
		$b1_json( [ $GLOBALS['ysmcp03_b1_result'] ?? null, YSModuleRegistry::module_of_block( $b1_block ) ] )
	);

	// 代理（綁目前的管理員）：1、3、7 共用。
	$b1_made_agent = YSAgentRepository::create( [ 'name' => 'ysmcp03-040b1-agent', 'user_id' => $b1_admin ], $b1_admin );
	if ( is_wp_error( $b1_made_agent ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $b1_made_agent->get_error_message() );
	}
	$b1_agent = (int) $b1_made_agent[0];
	$b1_use   = static function ( array $grants ) use ( &$b1_agent ): void {
		YSGrantRepository::replace( $b1_agent, $grants, YSGrantRepository::SET_BY_ADMIN );
		YSRequestContext::set( YSAgentRepository::find( $b1_agent ), '127.0.0.1' );
	};

	// ═══════════════ 1. meta.mcp.public=false ═══════════════
	$b1_defs = [
		'ysmcp03-b1x/private'   => [ 'public' => false, 'type' => 'tool' ],
		'ysmcp03-b1x/zero'      => [ 'public' => 0 ],
		'ysmcp03-b1x/public'    => [ 'public' => true, 'type' => 'tool' ],
		'ysmcp03-b1x/plain'     => null, // 沒寫 meta.mcp：照舊列出（YS MCP 是管理員逐一勾選的白名單）。
		'ysmcp03-b1x/malformed' => 'yes', // meta.mcp 不是陣列：照官方 MCP Adapter 一律當不公開。
	];
	if ( '' !== $b1_cat && function_exists( 'wp_register_ability' ) ) {
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊測試 ability 時模擬 hook 中
		try {
			foreach ( $b1_defs as $b1_n => $b1_mcp ) {
				if ( $b1_exists( $b1_n ) ) {
					continue;
				}
				$b1_meta = [
					'annotations'  => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
					'show_in_rest' => false,
				];
				if ( null !== $b1_mcp ) {
					$b1_meta['mcp'] = $b1_mcp;
				}
				$b1_ab = wp_register_ability(
					$b1_n,
					[
						'label'               => 'ysmcp03 b1 ' . $b1_n,
						'description'         => 'ysmcp03 測試用（只在這個程序註冊；只記呼叫次數、不寫資料）。',
						'category'            => $b1_cat,
						'execute_callback'    => static function ( $input = null ) use ( $b1_n ) {
							unset( $input );
							$GLOBALS['ysmcp03_b1_calls'][ $b1_n ] = (int) ( $GLOBALS['ysmcp03_b1_calls'][ $b1_n ] ?? 0 ) + 1;
							return [ 'ok' => true ];
						},
						'permission_callback' => static fn() => current_user_can( 'manage_options' ),
						'meta'                => $b1_meta,
					]
				);
				if ( $b1_ab instanceof \WP_Ability ) {
					$b1_reg[] = $b1_n;
				}
			}
		} finally {
			array_pop( $wp_current_filter );
		}
	}
	$b1_has_reg = static fn( string $n ): bool => in_array( $n, $b1_reg, true );
	if ( ! $b1_has_reg( 'ysmcp03-b1x/private' ) || ! $b1_has_reg( 'ysmcp03-b1x/public' ) || ! $b1_has_reg( 'ysmcp03-b1x/plain' ) ) {
		$b1_skipped( '[1] meta.mcp.public', '註冊不了測試用的 ability（' . implode( '、', $b1_reg ) . '）' );
	} else {
		$b1_try(
			'[1] is_mcp_private／is_blocked：meta.mcp.public=false、0、meta.mcp 不是陣列＝不公開；public=true、沒寫 meta.mcp、本外掛自己的＝照舊',
			static function () use ( $b1_has_reg, $b1_json ) {
				$got  = [
					'private' => YSAbilityPolicy::is_mcp_private( 'ysmcp03-b1x/private' ),
					'zero'    => $b1_has_reg( 'ysmcp03-b1x/zero' ) ? YSAbilityPolicy::is_mcp_private( 'ysmcp03-b1x/zero' ) : true,
					'bad'     => $b1_has_reg( 'ysmcp03-b1x/malformed' ) ? YSAbilityPolicy::is_mcp_private( 'ysmcp03-b1x/malformed' ) : true,
					'public'  => YSAbilityPolicy::is_mcp_private( 'ysmcp03-b1x/public' ),
					'plain'   => YSAbilityPolicy::is_mcp_private( 'ysmcp03-b1x/plain' ),
					'own'     => YSAbilityPolicy::is_mcp_private( 'ys-mcp/site-overview' ),
					'missing' => YSAbilityPolicy::is_mcp_private( 'ysmcp03-b1x/not-registered' ),
					'blocked' => YSAbilityPolicy::is_blocked( 'ysmcp03-b1x/private' ),
					'open'    => YSAbilityPolicy::is_blocked( 'ysmcp03-b1x/public' ),
				];
				$want = [
					'private' => true,
					'zero'    => true,
					'bad'     => true,
					'public'  => false,
					'plain'   => false,
					'own'     => false,
					'missing' => false,
					'blocked' => true,
					'open'    => false,
				];
				return $want === $got ? true : $b1_json( $got );
			}
		);
		$b1_try(
			'[1] 不列、不能授權：授權頁分組沒有不公開的；「全部」與逐一勾都不含；依賴檢查回 false；快速建立的預設授權不給；公開的照舊都有',
			static function () use ( $b1_json ) {
				$all = [];
				foreach ( YSPackRegistry::abilities_by_category() as $list ) {
					foreach ( $list as $a ) {
						$all[ $a->get_name() ] = true;
					}
				}
				$s      = static fn( array $presets, array $tools = [] ): array => [ 'presets' => $presets, 'tools' => $tools ];
				$quick  = YSQuickCreate::default_grants( [ 'ysmcp03-b1x/private', 'ysmcp03-b1x/public', 'ysmcp03-b1x/plain' ] );
				$got    = [
					'listed_private' => isset( $all['ysmcp03-b1x/private'] ),
					'listed_public'  => isset( $all['ysmcp03-b1x/public'] ),
					'listed_plain'   => isset( $all['ysmcp03-b1x/plain'] ),
					'all_private'    => YSToolScope::covers( $s( [ 'all' ] ), 'ysmcp03-b1x/private' ),
					'pick_private'   => YSToolScope::covers( $s( [], [ 'ysmcp03-b1x/private' ] ), 'ysmcp03-b1x/private' ),
					'all_public'     => YSToolScope::covers( $s( [ 'all' ] ), 'ysmcp03-b1x/public' ),
					'dep_private'    => YSPackRegistry::dependency_ok( 'ysmcp03-b1x/private' ),
					'dep_public'     => YSPackRegistry::dependency_ok( 'ysmcp03-b1x/public' ),
					'quick'          => array_keys( $quick ),
				];
				$want   = [
					'listed_private' => false,
					'listed_public'  => true,
					'listed_plain'   => true,
					'all_private'    => false,
					'pick_private'   => false,
					'all_public'     => true,
					'dep_private'    => false,
					'dep_public'     => true,
					'quick'          => [ 'ysmcp03-b1x/public', 'ysmcp03-b1x/plain' ],
				];
				return $want === $got ? true : $b1_json( $got );
			}
		);
		$b1_try(
			'[1] 系統設定的「儲存授權」：送不公開的 ability 不存（公開的照存）',
			static function () use ( &$b1_agent, $b1_admin, $b1_json ) {
				$die = static function () {
					return static function () {
						throw new \RuntimeException( 'ysmcp03-b1-die' );
					};
				};
				wp_set_current_user( $b1_admin );
				$_POST    = [
					'agent_id' => (string) $b1_agent,
					'grants'   => [ 'ysmcp03-b1x/private' => '1', 'ysmcp03-b1x/public' => '1' ],
					'modes'    => [ 'ysmcp03-b1x/private' => 'auto', 'ysmcp03-b1x/public' => 'auto' ],
					'nonce'    => wp_create_nonce( YSAdminMenu::NONCE_ACTION ),
				];
				$_REQUEST = $_POST;
				add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
				add_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
				ob_start();
				try {
					YSAdminAjax::grants_save();
				} catch ( \RuntimeException $e ) {
					unset( $e );
				} finally {
					$out = (string) ob_get_clean();
					remove_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
					remove_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
					$_POST    = [];
					$_REQUEST = [];
				}
				$res   = json_decode( $out, true );
				$saved = YSGrantRepository::for_agent( $b1_agent );
				$ok    = is_array( $res ) && true === ( $res['success'] ?? null ) && isset( $saved['ysmcp03-b1x/public'] ) && ! isset( $saved['ysmcp03-b1x/private'] );
				return $ok ? true : $b1_json( [ $res, $saved ] );
			}
		);
		$b1_try(
			'[1] 已存的授權（模擬舊資料）也叫不到：tools/list 不列；tools/call 回錯誤，訊息講明是提供者宣告不給 MCP 用（meta.mcp.public），不是叫人去勾授權；沒有執行',
			static function () use ( $b1_use, $b1_json ) {
				$b1_use(
					[
						'ysmcp03-b1x/private' => 'auto',
						'ysmcp03-b1x/public'  => 'auto',
					]
				);
				$names = array_column( YSToolCatalog::list_tools(), 'name' );
				$res   = YSToolCaller::call( 40401, [ 'name' => YSAbilityPolicy::tool_name( 'ysmcp03-b1x/private' ), 'arguments' => [] ] );
				$r     = (array) ( $res['result'] ?? [] );
				$text  = (string) ( $r['content'][0]['text'] ?? '' );
				$ok    = ! in_array( YSAbilityPolicy::tool_name( 'ysmcp03-b1x/private' ), $names, true ) && in_array( YSAbilityPolicy::tool_name( 'ysmcp03-b1x/public' ), $names, true )
					&& true === ( $r['isError'] ?? null ) && false !== strpos( $text, 'meta.mcp.public' ) && false === strpos( $text, '替這個代理勾選授權' )
					&& 0 === (int) ( $GLOBALS['ysmcp03_b1_calls']['ysmcp03-b1x/private'] ?? 0 );
				return $ok ? true : $b1_json( [ $names, $res ] );
			}
		);
	}

	// ═══════════════ 2. 永遠要核准的工具說明 ═══════════════
	$b1_try(
		'[2] 「永遠要核准」的工具（生效模式一律 approval）說明寫「一律需要網站管理員核准」；一般工具要核准時照舊寫「這個工具需要網站管理員核准」',
		static function () use ( $b1_exists, $b1_json ) {
			$always = null;
			foreach ( YSAbilityPolicy::ALWAYS_APPROVAL as $n ) {
				if ( YSAbilityPolicy::is_own( $n ) && $b1_exists( $n ) ) {
					$a = wp_get_ability( $n );
					if ( $a instanceof \WP_Ability && ! YSAbilityPolicy::is_dynamic( $a ) ) {
						$always = $a;
						break;
					}
				}
			}
			$plain = $b1_exists( 'ys-mcp/site-overview' ) ? wp_get_ability( 'ys-mcp/site-overview' ) : null;
			if ( null === $always || null === $plain ) {
				return '找不到測試用的工具';
			}
			$mode = YSAbilityPolicy::effective_mode( YSAbilityPolicy::risk( $always ), YSAbilityPolicy::MODE_AUTO, true );
			$d1   = (string) YSToolCatalog::to_tool( $always, $mode, YSAbilityPolicy::risk( $always ) )['description'];
			$d2   = (string) YSToolCatalog::to_tool( $plain, YSAbilityPolicy::MODE_APPROVAL, YSAbilityPolicy::RISK_READ )['description'];
			$ok   = YSAbilityPolicy::MODE_APPROVAL === $mode && false !== strpos( $d1, '這個工具一律需要網站管理員核准' ) && false === strpos( $d1, '（這個工具需要網站管理員核准' )
				&& false !== strpos( $d2, '（這個工具需要網站管理員核准' ) && false === strpos( $d2, '一律需要' );
			return $ok ? true : $b1_json( [ $always->get_name(), $mode, mb_substr( $d1, -160 ), mb_substr( $d2, -160 ) ] );
		}
	);

	// ═══════════════ 3. initialize 的模組清單 ═══════════════
	$b1_init = static function (): string {
		$res = YSMcpServer::dispatch( [ 'jsonrpc' => '2.0', 'id' => 40403, 'method' => 'initialize', 'params' => [ 'protocolVersion' => '2025-06-18' ] ] );
		return (string) ( $res['result']['instructions'] ?? '' );
	};
	$b1_hint = '寫內容時優先用這些元件，先用 module-profile／module-block-example 看範例';
	$b1_try(
		'[3] 有模組工具授權時，initialize 列出自建模組（名稱、區塊命名空間 ysmcp03b1/*）與提示；摘要裡前 10 個模組都列到',
		static function () use ( $b1_use, $b1_init, $b1_hint, $b1_name, $b1_json ) {
			$b1_use(
				[
					'ys-mcp/site-overview'         => 'auto',
					'ys-mcp/module-profile'        => 'auto',
					'ys-mcp/module-block-example'  => 'auto',
				]
			);
			$text = $b1_init();
			$list = YSModuleRegistry::summaries();
			$miss = [];
			foreach ( array_slice( $list, 0, 10 ) as $m ) {
				if ( false === strpos( $text, (string) $m['name'] ) ) {
					$miss[] = (string) $m['name'];
				}
			}
			$ok = false !== strpos( $text, $b1_hint ) && false !== strpos( $text, $b1_name ) && false !== strpos( $text, 'ysmcp03b1/*' ) && [] === $miss
				&& ( count( $list ) <= 10 || false !== strpos( $text, '另有 ' . ( count( $list ) - 10 ) . ' 個' ) );
			return $ok ? true : $b1_json( [ 'miss' => $miss, 'count' => count( $list ), 'text' => mb_substr( $text, -700 ) ] );
		}
	);
	$b1_try(
		'[3] 沒有模組工具授權時不列名稱與命名空間，只附「有 N 個模組、請管理員補勾自建模組那組」（0.4.0-beta.2）',
		static function () use ( $b1_use, $b1_init, $b1_hint, $b1_name, $b1_json ) {
			$b1_use( [ 'ys-mcp/site-overview' => 'auto' ] );
			$text = $b1_init();
			$n    = count( YSModuleRegistry::summaries() );
			$ok   = '' !== $text && false === strpos( $text, $b1_hint ) && false === strpos( $text, 'ysmcp03b1/*' ) && false === strpos( $text, $b1_name )
				&& false !== strpos( $text, '這個網站有 ' . $n . ' 個自建模組' ) && false !== strpos( $text, '勾「自建模組」那組' );
			return $ok ? true : $b1_json( [ 'n' => $n, 'text' => mb_substr( $text, -500 ) ] );
		}
	);
	$b1_try(
		'[3] missing_grant_hint：0 個回空字串；有模組時只寫數量（0.4.0-beta.2）',
		static function () use ( $b1_json ) {
			$t  = YSModuleRegistry::missing_grant_hint( 3 );
			$ok = '' === YSModuleRegistry::missing_grant_hint( 0 ) && false !== strpos( $t, '有 3 個自建模組' ) && false !== strpos( $t, '我的連線' );
			return $ok ? true : $b1_json( $t );
		}
	);
	$b1_try(
		'[3] summaries 不列沒區塊也沒註冊的子主題（0.4.0-beta.2）；module-list 的模組清單照舊有它',
		static function () use ( $b1_json ) {
			$bad = [];
			$all = YSModuleRegistry::modules();
			foreach ( YSModuleRegistry::summaries() as $m ) {
				$kind = (string) ( $all[ $m['slug'] ]['kind'] ?? '' );
				if ( 'theme' === $kind && [] === $m['namespaces'] && ! $m['registered'] ) {
					$bad[] = $m['slug'];
				}
			}
			return [] === $bad ? true : $b1_json( $bad );
		}
	);
	$b1_try(
		'[3] 最多列 10 個（純函式 module_hint：12 個只列前 10、寫「另有 2 個」；命名空間寫成 ns/*；名稱去掉換行與標籤；沒有模組回空字串）',
		static function () use ( $b1_hint, $b1_json ) {
			$mods = [];
			for ( $i = 1; $i <= 12; $i++ ) {
				$mods[] = [
					'slug'       => 'ysmcp03-fake-' . $i,
					'name'       => 'ysmcp03 假模組 ' . sprintf( '%02d', $i ),
					'namespaces' => [ 'ysmcp03f' . $i ],
				];
			}
			$mods[0]['name'] = "<b>ysmcp03 假模組 01</b>\n第二行";
			$text  = YSModuleRegistry::module_hint( $mods );
			$shown = 0;
			for ( $i = 1; $i <= 12; $i++ ) {
				$shown += false !== strpos( $text, 'ysmcp03f' . $i . '/*' ) ? 1 : 0;
			}
			$ok = 10 === $shown && false !== strpos( $text, 'ysmcp03f10/*' ) && false === strpos( $text, 'ysmcp03f11/*' ) && false !== strpos( $text, '另有 2 個' )
				&& false !== strpos( $text, $b1_hint ) && false === strpos( $text, '<b>' ) && false === strpos( $text, "\n第二行" ) && '' === YSModuleRegistry::module_hint( [] );
			return $ok ? true : $b1_json( $text );
		}
	);

	// ═══════════════ 4. class-upsert 撞模組前台 CSS ═══════════════
	$b1_try(
		'[4] 模組前台 CSS 類別的來源：' . $b1_class . ' 記到模組名稱與檔案 assets/css/front.css；註解裡的不算',
		static function () use ( $b1_class, $b1_name, $b1_slug, $b1_json ) {
			$src = YSModuleRegistrations::front_css_class_sources();
			$hit = $src[ $b1_class ] ?? null;
			$ok  = is_array( $hit ) && $b1_name === ( $hit['module'] ?? '' ) && $b1_slug === ( $hit['slug'] ?? '' ) && 'assets/css/front.css' === ( $hit['file'] ?? '' )
				&& ! isset( $src['ys-ysmcp03b1-comment'] ) && $b1_name === ( YSModuleRegistrations::front_css_classes()[ $b1_class ] ?? '' );
			return $ok ? true : $b1_json( [ $hit, isset( $src['ys-ysmcp03b1-comment'] ) ] );
		}
	);
	$b1_try(
		'[4] greenshift-class-upsert（核准前驗證）：名稱是模組前台 CSS 的類別一律拒收 ys_mcp_gs_class_in_module_css，訊息寫模組與檔案；不在 CSS 裡的不是這個錯',
		static function () use ( $b1_class, $b1_name, $b1_json ) {
			$base = [ 'expected_option_hash' => 'x', 'expected_class_hash' => 'new' ];
			$r1   = YSGsWriteTools::validate_class_upsert( [ 'value' => $b1_class, 'css' => '.' . $b1_class . '{margin:0}' ] + $base );
			$r2   = YSGsWriteTools::validate_class_upsert( [ 'value' => 'ys-ysmcp03b1-free', 'css' => '.ys-ysmcp03b1-free{margin:0}' ] + $base );
			$msg  = is_wp_error( $r1 ) ? $r1->get_error_message() : '';
			$ok   = is_wp_error( $r1 ) && 'ys_mcp_gs_class_in_module_css' === $r1->get_error_code() && 0 === strpos( $msg, 'class_in_module_css：' )
				&& false !== strpos( $msg, $b1_name ) && false !== strpos( $msg, 'assets/css/front.css' )
				&& ( ! is_wp_error( $r2 ) || 'ys_mcp_gs_class_in_module_css' !== $r2->get_error_code() );
			return $ok ? true : $b1_json( [ $b1_json( $r1 ), $b1_json( $r2 ) ] );
		}
	);
	$b1_try(
		'[4] greenshift-markup-validate 的 global_css 用模組前台 CSS 的類別名時回錯誤 class_in_module_css',
		static function () use ( $b1_class, $b1_json ) {
			$r     = YSGsReadTools::markup_validate( [ 'global_css' => [ 'value' => $b1_class, 'css' => '.' . $b1_class . '{margin:0}' ] ] );
			$codes = is_array( $r ) ? array_column( (array) $r['errors'], 'code' ) : [];
			return in_array( 'class_in_module_css', $codes, true ) ? true : $b1_json( $r );
		}
	);

	// ═══════════════ 5. VS Code 範例 ═══════════════
	$b1_try(
		'[5] 「其他」分頁的 VS Code 範例用 mcpServers（type http、url、headers），沒有舊的 servers；說明指向 VS Code 原生設定檔、不再寫 .vscode/mcp.json',
		static function () use ( $b1_read, $b1_json ) {
			$snip  = YSAdminMenu::client_snippets( 'ysmcp03-b1-key' );
			$conf  = json_decode( (string) ( $snip['vscode'] ?? '' ), true );
			$entry = is_array( $conf['mcpServers'] ?? null ) ? reset( $conf['mcpServers'] ) : null;
			$tpl   = $b1_read( 'templates/partials/client-guide.php' );
			$ok    = is_array( $conf ) && ! isset( $conf['servers'] ) && is_array( $entry ) && 'http' === ( $entry['type'] ?? '' )
				&& \YangSheep\MCP\Server\YSMcpController::endpoint_url() === ( $entry['url'] ?? '' ) && 'Bearer ysmcp03-b1-key' === ( $entry['headers']['Authorization'] ?? '' )
				&& false === strpos( $tpl, '.vscode/mcp.json' ) && false !== strpos( $tpl, 'mcp-config.json' );
			return $ok ? true : $b1_json( [ $conf, false !== strpos( $tpl, '.vscode/mcp.json' ) ] );
		}
	);

	// ═══════════════ 6. 自訂物流的文字欄位 ═══════════════
	$b1_try(
		'[6] 自訂物流 name、description 不是字串（陣列、null、數字、布林）回 ys_mcp_invalid_input（不會變成 "Array"）；字串照舊',
		static function () use ( $b1_json ) {
			$cur  = [
				[ 'id' => 'custom_ysmcp03b1a', 'name' => '宅配', 'description' => '', 'base_cost' => '100', 'free_threshold' => '0', 'enabled' => 1 ],
			];
			$bad  = [
				'new name 陣列'        => [ [ 'name' => [ 'a', 'b' ], 'base_cost' => 0 ] ],
				'new name null'      => [ [ 'name' => null, 'base_cost' => 0 ] ],
				'new name 數字'        => [ [ 'name' => 123, 'base_cost' => 0 ] ],
				'new description 陣列' => [ [ 'name' => '店到店', 'description' => [ 'x' ], 'base_cost' => 0 ] ],
				'old name 陣列'        => [ [ 'id' => 'custom_ysmcp03b1a', 'name' => [ 'x' ] ] ],
				'old description 布林' => [ [ 'id' => 'custom_ysmcp03b1a', 'description' => true ] ],
			];
			$got = [];
			foreach ( $bad as $label => $methods ) {
				$r = YSCartShippingTools::plan_custom( 'new name 陣列' === $label || 'new name null' === $label || 'new name 數字' === $label || 'new description 陣列' === $label ? [] : $cur, $methods, null, 0 );
				if ( ! is_wp_error( $r ) || 'ys_mcp_invalid_input' !== $r->get_error_code() ) {
					$got[ $label ] = is_wp_error( $r ) ? $r->get_error_code() : $b1_json( $r['methods'] ?? $r );
				}
			}
			$good = YSCartShippingTools::plan_custom( $cur, [ [ 'id' => 'custom_ysmcp03b1a', 'name' => '宅配到府', 'description' => '兩天到' ] ], null, 0 );
			$ok   = [] === $got && is_array( $good ) && '宅配到府' === ( $good['methods'][0]['name'] ?? '' ) && '兩天到' === ( $good['methods'][0]['description'] ?? '' );
			return $ok ? true : $b1_json( [ $got, is_wp_error( $good ) ? $b1_json( $good ) : $good ] );
		}
	);

	// ═══════════════ 7. 主控台的可用工具數 ═══════════════
	$b1_try(
		'[7] 主控台：全部連線的「可用工具」跟連線詳情一致（只算還在的工具：授權數＝詳情列出的數目、可用數一樣）；不在的另外算（gone）',
		static function () use ( &$b1_agent, $b1_admin, $b1_use, $b1_call, $b1_json ) {
			$b1_use(
				[
					'ys-mcp/site-overview'    => 'auto',
					'ys-mcp/ysmcp03-b1-gone'  => 'auto',
				]
			);
			$list = $b1_call( YSConsolePage::class, 'connections_data', [ [ 'q' => 'ysmcp03-040b1-agent' ] ] );
			$row  = null;
			foreach ( (array) ( $list['rows'] ?? [] ) as $r ) {
				if ( (int) $r['id'] === $b1_agent ) {
					$row = $r;
				}
			}
			$detail = $b1_call( YSConsolePage::class, 'agent_data', [ YSAgentRepository::find( $b1_agent ), $b1_admin ] );
			$got    = [
				'list_grants'     => null === $row ? null : (int) $row['grants'],
				'list_effective'  => null === $row ? null : (int) $row['effective'],
				'list_gone'       => null === $row ? null : ( $row['gone'] ?? null ),
				'detail_granted'  => count( (array) $detail['granted'] ),
				'detail_effective' => (int) $detail['effective'],
				'detail_gone'     => (array) $detail['gone'],
			];
			$ok = null !== $row && 1 === $got['list_grants'] && $got['detail_granted'] === $got['list_grants'] && $got['list_effective'] === $got['detail_effective']
				&& $got['detail_effective'] <= 1 && 1 === $got['list_gone'] && [ 'ys-mcp/ysmcp03-b1-gone' ] === $got['detail_gone'];
			return $ok ? true : $b1_json( $got );
		}
	);
	$b1_try(
		'[7] 全部連線的表格把不在的工具另外標示（「已不存在」），說明文字改成只算還在的工具',
		static function () use ( $b1_read ) {
			$tpl = $b1_read( 'templates/console/connections.php' );
			return false !== strpos( $tpl, "['gone']" ) && false !== strpos( $tpl, '已不存在' ) ? true : '模板沒有 gone 標示';
		}
	);

	// ═══════════════ 8. 移出本站時清 console_access ═══════════════
	$b1_viewer = (int) wp_insert_user(
		[
			'user_login' => $b1_login,
			'user_pass'  => wp_generate_password( 32, true, true ),
			'user_email' => $b1_login . '@example.invalid',
			'role'       => 'editor',
		]
	);
	if ( $b1_viewer <= 0 ) {
		$b1_skipped( '[8] remove_user_from_blog', '建不了測試帳號' );
	} else {
		$b1_try(
			'[8] 帳號被移出本站（remove_user_from_blog）時從本站的 console_access 拿掉；其他人的設定不動',
			static function () use ( &$b1_viewer, $b1_json ) {
				$before = YSConsoleAccess::config();
				$next   = $before;
				$next[ YSConsoleAccess::VIEW ]['users'][] = $b1_viewer;
				YSConsoleAccess::save( $next );
				$saved = YSConsoleAccess::config();
				do_action( 'remove_user_from_blog', $b1_viewer, get_current_blog_id(), 0 );
				YSSettings::flush_cache();
				YSConsoleAccess::flush();
				$after = YSConsoleAccess::config();
				$ok    = in_array( $b1_viewer, $saved[ YSConsoleAccess::VIEW ]['users'], true ) && ! in_array( $b1_viewer, $after[ YSConsoleAccess::VIEW ]['users'], true )
					&& $after === YSConsoleAccess::normalize( $before );
				return $ok ? true : $b1_json( [ $saved, $after ] );
			}
		);
	}

	// ═══════════════ 9. offline_access ═══════════════
	$b1_try(
		'[9] 授權伺服器中繼資料 scopes_supported 有 mcp、offline_access；受保護資源中繼資料只有 mcp（MCP 規格：不放 offline_access）',
		static function () use ( $b1_json ) {
			$as  = (array) ( YSDiscovery::authorization_server_metadata()['scopes_supported'] ?? [] );
			$prm = (array) ( YSDiscovery::protected_resource_metadata()['scopes_supported'] ?? [] );
			return in_array( 'mcp', $as, true ) && in_array( 'offline_access', $as, true ) && [ 'mcp' ] === $prm ? true : $b1_json( [ $as, $prm ] );
		}
	);
	$b1_try(
		'[9] normalize_scope：要求 offline_access 時發 mcp offline_access；其他不認得的照舊拿掉；空的給 mcp',
		static function () use ( $b1_json ) {
			$got  = [
				YSOAuthUrls::normalize_scope( 'mcp offline_access' ),
				YSOAuthUrls::normalize_scope( 'offline_access' ),
				YSOAuthUrls::normalize_scope( 'openid offline_access profile mcp' ),
				YSOAuthUrls::normalize_scope( 'openid mcp profile' ),
				YSOAuthUrls::normalize_scope( '' ),
			];
			$want = [ 'mcp offline_access', 'mcp offline_access', 'mcp offline_access', 'mcp', 'mcp' ];
			return $want === $got ? true : $b1_json( $got );
		}
	);

	// ═══════════════ V. 版本與文件 ═══════════════
	$b1_try(
		'[V] 版本 0.4.0-beta.2 以上（外掛標頭、常數，兩者一致）；CHANGELOG 有 1.0.0 段，寫到 meta.mcp.public、offline_access；README 寫到 meta.mcp.public、class_in_module_css、offline_access',
		static function () use ( $b1_read ) {
			$main = $b1_read( 'ys-mcp.php' );
			$log  = $b1_read( 'CHANGELOG.md' );
			$readme = $b1_read( 'README.md' );
			$from   = strpos( $log, '## 1.0.0（2026-12-02）' );
			$head = 1 === preg_match( '/\*\s*Version:\s*(\S+)\s*$/m', $main, $hm ) ? (string) $hm[1] : '';
			$ok   = defined( 'YS_MCP_VERSION' ) && version_compare( YS_MCP_VERSION, '0.4.0-beta.2', '>=' ) && YS_MCP_VERSION === $head
				&& false !== $from && false !== strpos( $log, 'meta.mcp.public' ) && false !== strpos( $log, 'offline_access' )
				&& false !== strpos( $readme, 'meta.mcp.public' ) && false !== strpos( $readme, 'class_in_module_css' ) && false !== strpos( $readme, 'offline_access' );
			return $ok ? true : 'YS_MCP_VERSION=' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '—' ) . ' 1.0.0 段=' . ( false !== $from ? 'yes' : 'no' );
		}
	);
} catch ( \Throwable $e ) {
	$b1_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	YSRequestContext::clear();
	wp_set_current_user( $b1_admin );
	if ( function_exists( 'wp_unregister_ability' ) ) {
		foreach ( $b1_reg as $b1_n ) {
			if ( $b1_exists( $b1_n ) ) {
				wp_unregister_ability( $b1_n );
			}
		}
	}
	unset( $GLOBALS['ysmcp03_b1_calls'] );
	// 代理（含核准單與稽核）：讀回名稱再刪。
	if ( $b1_agent > 0 ) {
		$b1_ag = YSAgentRepository::find( $b1_agent );
		if ( is_array( $b1_ag ) && 'ysmcp03-040b1-agent' === $b1_ag['name'] ) {
			YSAgentRepository::revoke( $b1_agent );
			YSAgentRepository::delete( $b1_agent );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $b1_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $b1_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	// console_access：寫回原值（原本沒有這一列就刪掉）。
	if ( null === $b1_ca_raw ) {
		$wpdb->delete( $b1_settings_table, [ 'setting_key' => 'console_access' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	} else {
		$wpdb->update( $b1_settings_table, [ 'setting_value' => (string) $b1_ca_raw ], [ 'setting_key' => 'console_access' ], [ '%s' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	YSSettings::flush_cache();
	YSConsoleAccess::flush();
	// 測試帳號：讀回登入名再刪。
	if ( $b1_viewer > 0 ) {
		$b1_u = get_userdata( $b1_viewer );
		if ( $b1_u && $b1_login === $b1_u->user_login ) {
			wp_delete_user( $b1_viewer );
		}
	}
	// 暫時模組：區塊、資料夾（只刪 plugins 底下 ysmcp03-040b1- 開頭、自己建的那一個）。
	if ( \WP_Block_Type_Registry::get_instance()->is_registered( $b1_block ) ) {
		unregister_block_type( $b1_block );
	}
	$b1_rm = static function ( string $dir, string $base ) use ( &$b1_rm ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) || false === strpos( $dir, '/' . $base ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$b1_rm( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	};
	if ( 0 === strpos( basename( $b1_dir ), 'ysmcp03-040b1-' ) && dirname( $b1_dir ) === WP_PLUGIN_DIR ) {
		$b1_rm( $b1_dir, basename( $b1_dir ) );
	}
	unset( $GLOBALS['ysmcp03_b1_cfg'], $GLOBALS['ysmcp03_b1_result'] );
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	// 快取表裡提到這輪模組的列（模組掃描、前台 CSS，會自己重建）：讀回鍵名再刪。
	$b1_cache = YSCacheStore::table();
	$b1_likes = [];
	foreach ( [ 'ysmcp03-040b1', 'ysmcp03_b1', 'ysmcp03b1' ] as $b1_word ) {
		$b1_likes[] = '%' . $wpdb->esc_like( $b1_word ) . '%';
	}
	$b1_where    = implode( ' OR ', array_fill( 0, count( $b1_likes ), 'cache_key LIKE %s OR cache_value LIKE %s' ) );
	$b1_args_sql = [];
	foreach ( $b1_likes as $b1_like ) {
		$b1_args_sql[] = $b1_like;
		$b1_args_sql[] = $b1_like;
	}
	$b1_cache_sql = $wpdb->prepare( "SELECT cache_key FROM {$b1_cache} WHERE {$b1_where}", $b1_args_sql ); // phpcs:ignore WordPress.DB
	foreach ( (array) $wpdb->get_col( $b1_cache_sql ) as $b1_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $b1_cache, [ 'cache_key' => (string) $b1_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$b1_left_cache = count( (array) $wpdb->get_col( $b1_cache_sql ) ); // phpcs:ignore WordPress.DB
	$b1_left_ab    = array_values( array_filter( $b1_reg, $b1_exists ) );
	$b1_opt_after  = (array) $wpdb->get_col( $b1_opt_sql ); // phpcs:ignore WordPress.DB
	$b1_left_posts = (int) $wpdb->get_var( $b1_left_sql ); // phpcs:ignore WordPress.DB
	$b1_posts_end  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
	$b1_left_agent = $b1_agent > 0 && is_array( YSAgentRepository::find( $b1_agent ) ) ? 1 : 0;
	$b1_left_audit = $b1_agent > 0 ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $b1_agent ) ) : 0; // phpcs:ignore WordPress.DB
	$b1_left_user  = get_user_by( 'login', $b1_login ) ? 1 : 0;
	$b1_ca_after   = $wpdb->get_var( $b1_ca_sql ); // phpcs:ignore WordPress.DB
	$b1_check(
		'清理：假 ability、代理（含稽核）、測試帳號、暫時資料夾、快取列都刪乾淨；console_access 跟測前一樣；沒有留下文章；wp_options 名稱跟測前一樣',
		[] === $b1_left_ab && 0 === $b1_left_agent && 0 === $b1_left_audit && 0 === $b1_left_user && ! file_exists( $b1_dir ) && 0 === $b1_left_cache
			&& $b1_ca_after === $b1_ca_raw && 0 === $b1_left_posts && $b1_posts_end === $b1_posts_all && $b1_opt_names === $b1_opt_after,
		$b1_json(
			[
				'ab'      => $b1_left_ab,
				'agent'   => $b1_left_agent,
				'audit'   => $b1_left_audit,
				'user'    => $b1_left_user,
				'dir'     => file_exists( $b1_dir ),
				'cache'   => $b1_left_cache,
				'ca'      => $b1_ca_after === $b1_ca_raw,
				'posts'   => [ $b1_left_posts, $b1_posts_all, $b1_posts_end ],
				'options' => [ array_values( array_diff( $b1_opt_after, $b1_opt_names ) ), array_values( array_diff( $b1_opt_names, $b1_opt_after ) ) ],
			]
		)
	);
}

echo "\n合計：{$b1_pass} 通過，{$b1_fail} 失敗，{$b1_skip} 略過\n";
if ( $b1_fail > 0 ) {
	exit( 1 );
}
