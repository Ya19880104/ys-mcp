<?php
/**
 * YS MCP 1.4.0 自我測試：站主自己維護全站外觀，與核准規則「不用核准（直接執行）」。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-140ap.php --user=<管理員>
 * 測具自己建 ysmcp03- 開頭的帳號（管理員＋訂閱者兩個角色、作者＋編輯兩個角色）與代理，跑完刪掉。
 * 涵蓋（編號＝測項分組）：
 * 1 永遠要核准清單：拿掉 blocksy-changeset-publish、greenshift-class-upsert；blocksy-restore 與其他項目不變；filter 照樣只能加。
 * 2 Blocksy 發布：寫入風險、不是永遠要核准、新授權預設自動、可以改要核准；說明不再寫「一定要核准」；
 *   站主（管理員、核准規則自己核准、不是多站超級管理員）的發布單本人就能核准（admin_only_why 是空的）。
 * 3 GreenShift 全域類別：沒有可靠的寫前快照與還原工具，所以維持破壞性、預設要核准；可以改自動，本人能核准。
 * 4 核准規則「不用核准（直接執行）」：常數與選項文字、清理（舊值照讀、不認得的當只有管理員）、預設不變、多角色取最寬（不用核准＞自己核准＞只有管理員）。
 * 5 儲存核准規則（AJAX）：不認得的值整批拒收、規則不變；none 存得進去。
 * 6 不用核准時的呼叫（測試用 ability，只在這個程序註冊、只記呼叫次數）：授權設要核准的、破壞性的（含原本會被核准鎖住的自動授權）、
 *   條件核准的都直接執行、不開單，稽核寫一筆成功並標「依核准規則不用核准」；永遠要核准（名稱清單、filter、meta）與依輸入算破壞性的照樣開單、
 *   只限網站管理員；tools/list 的說明；規則改回自己核准或只有管理員後照樣要核准（含核准鎖）。
 * 7 執行前備份：決策（純函式）；站上沒有 UpdraftPlus 時，實際「系統代為核准、先備份」的流程記 SKIP。
 *   系統代為核准的單：標成系統代核（含代核既有的待核准單）；核准規則改掉後帶單號重送或不帶單號重送都失效（拒絕、不執行、照現在的規則開新單）；
 *   這一路開單失敗、備份失敗的稽核標「依核准規則不用核准」。
 *   第四次審查 C：綁定帳號是網站管理員、規則不用核准，系統代核單重送時這次的輸入升級成破壞性（ys_risk_when 或條件判斷出錯）
 *   → 拒絕、單沒有消耗、沒有執行；不帶單號重送 → 開只限網站管理員的新單。
 *   第五次審查：代核時核准失敗（模擬）→ 記號拿掉、單留待核准，管理員親自核准後升級的呼叫照樣能用；新開的代核單核准失敗也一樣；
 *   記號寫不進去（模擬）→ 不核准、不開新單、沒有執行。
 * 6 另：條件核准的判斷出錯（回呼拋例外）fail closed：開單、只限網站管理員核准，不用核准與自己核准的帳號都一樣。
 * 5b 另：核准規則頁某角色是「不用核准」時，那一列提醒多個角色取最寬（其他列收起來；ys-mcp-admin.js 依選單切換）。
 * 9 升級遷移（資料表版本 10）：版本 9 存下的授權列（直接寫入模擬）→ Blocksy 發布由「要核准」改「自動」；已是自動的不動；
 *   greenshift-class-upsert 與其他工具不動；冪等（記號在就不再跑、稽核只一筆）；只在從 <10 升上來時跑。
 *   經 create_tables() 的整段升級只在站上沒有別人的連線把發布設成要核准時跑（會改到全站的授權列），否則記 SKIP。
 *   中斷：改授權時程序中斷（模擬例外），記號沒有寫，下次升級照樣跑完。
 *   記號寫不進去（模擬）：照樣寫回版本 10、稽核一筆數字照實；之後管理員改回要核准，再跑升級不會又改掉、稽核不重複。
 * 8 清理：帳號、代理、核准單、稽核；設定（approval_rules、access_policy、updraft_pre_backup、_db_version、遷移記號）照原始列還原；讀回沒有 ysmcp03- 殘留。
 * 對外 HTTP 一律擋（pre_http_request）。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminAjax;
use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Approvals\YSPreBackup;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\YSAbilityPolicy;

require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb, $wp_current_filter;

$ap_pass = 0;
$ap_fail = 0;
$ap_skip = 0;
$ap_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$ap_pass, &$ap_fail ): void {
	$ok ? ++$ap_pass : ++$ap_fail;
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $why ? '' : '  (' . mb_substr( $why, 0, 900 ) . ')' ) . "\n";
};
$ap_skipped = static function ( string $label, string $why ) use ( &$ap_skip ): void {
	++$ap_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$ap_try = static function ( string $label, callable $fn ) use ( $ap_ok ): void {
	try {
		$r = $fn();
		$ap_ok( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$ap_ok( $label, false, '例外 ' . get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
};
$ap_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$ap_has  = static fn( string $n ): bool => function_exists( 'wp_has_ability' ) ? wp_has_ability( $n ) : ( function_exists( 'wp_get_ability' ) && wp_get_ability( $n ) instanceof \WP_Ability );

$ap_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
if ( 0 !== strpos( $ap_host, 'dev-' ) ) {
	echo "FAIL  這支只在 DEV 跑（主機名稱要 dev- 開頭）\n";
	exit( 1 );
}
$ap_runner = get_current_user_id();
if ( ! user_can( $ap_runner, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

// 對外 HTTP 一律擋。
$ap_http = static fn( $pre, $args, $url ) => new \WP_Error( 'ysmcp03_blocked', '測具擋掉對外 HTTP：' . (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
add_filter( 'pre_http_request', $ap_http, 10, 3 );
add_filter( 'send_password_change_email', '__return_false' );
add_filter( 'send_email_change_email', '__return_false' );

// 設定表：測前原始列（結尾逐列還原、讀回）。
$ap_settings = YSTableMaker::table( 'settings' );
$ap_row      = static fn( string $key ): ?array => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$ap_settings} WHERE setting_key = %s", $key ), ARRAY_A ); // phpcs:ignore WordPress.DB
$ap_mig_done = '_blocksy_publish_auto_done'; // YSBlocksyPublishMigration::DONE_KEY（base 沒有這個類別，寫字面值）。
$ap_keys     = [ 'approval_rules', 'access_policy', 'updraft_pre_backup', YSTableMaker::VERSION_KEY, $ap_mig_done ];
$ap_mig_mark = (int) $wpdb->get_var( 'SELECT COALESCE(MAX(id), 0) FROM ' . YSTableMaker::table( 'audit' ) ); // phpcs:ignore WordPress.DB
$ap_orig     = [];
foreach ( $ap_keys as $ap_k ) {
	$ap_orig[ $ap_k ] = $ap_row( $ap_k );
}
$ap_rules0 = YSApprovalRules::rules();

$ap_tag    = 'ysmcp03-140ap-' . strtolower( wp_generate_password( 5, false, false ) );
$ap_users  = [];
$ap_agents = [];
$ap_reg    = [];
$ap_ns     = 'ysmcp03-ap/';
// 執行計數（測試用 ability 只記次數、不寫資料）。
$GLOBALS['ysmcp03_ap_calls'] = [];
$ap_calls = static fn( string $short ): int => (int) ( $GLOBALS['ysmcp03_ap_calls'][ $short ] ?? 0 );
// 「永遠要核准」filter（測完拿掉）。
$ap_always_filter = static function ( $list ) use ( $ap_ns ) {
	$list   = (array) $list;
	$list[] = $ap_ns . 'listed';
	return $list;
};

// 經 YSToolCaller 呼叫（代理身分）。
$ap_call = static function ( string $ability, array $args = [] ): array {
	$r    = YSToolCaller::call( 1, [ 'name' => YSAbilityPolicy::tool_name( $ability ), 'arguments' => $args ] );
	$res  = is_array( $r['result'] ?? null ) ? $r['result'] : [];
	$data = is_array( $res['structuredContent'] ?? null ) ? $res['structuredContent'] : [];
	$text = (string) ( $res['content'][0]['text'] ?? ( $r['error']['message'] ?? '' ) );
	return [
		'error'    => ! empty( $res['isError'] ) || isset( $r['error'] ),
		'code'     => (string) ( $data['code'] ?? '' ),
		'text'     => $text,
		'approval' => 1 === preg_match( '/核准單 #(\d+)/u', $text, $m ) ? (int) $m[1] : 0,
	];
};
$ap_appr_n = static fn( int $agent ): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $agent ) ); // phpcs:ignore WordPress.DB
$ap_audit  = static fn( int $agent ): array => (array) $wpdb->get_row( $wpdb->prepare( 'SELECT result, error_code, message, approval_id, ability FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d ORDER BY id DESC LIMIT 1', $agent ), ARRAY_A ); // phpcs:ignore WordPress.DB
// 暫時的核准規則：在測前的規則上覆寫幾個角色（結尾照原始列還原）。
$ap_rules = static function ( array $over ) use ( $ap_rules0 ): void {
	YSSettings::set( 'approval_rules', array_merge( $ap_rules0, $over ) );
	YSSettings::flush_cache();
};
// 管理後台 AJAX（攔下 wp_die、收回 JSON）。
$ap_die  = static fn() => static function () {
	throw new \RuntimeException( 'ysmcp03-ap-die' );
};
$ap_ajax = static function ( string $method, array $post, int $as ) use ( $ap_die ): array {
	wp_set_current_user( $as );
	$_POST    = $post + [ 'nonce' => wp_create_nonce( YSAdminMenu::NONCE_ACTION ) ];
	$_REQUEST = $_POST;
	add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
	add_filter( 'wp_die_ajax_handler', $ap_die, PHP_INT_MAX );
	ob_start();
	try {
		YSAdminAjax::$method();
	} catch ( \RuntimeException $e ) {
		unset( $e );
	} finally {
		$out = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
		remove_filter( 'wp_die_ajax_handler', $ap_die, PHP_INT_MAX );
		$_POST    = [];
		$_REQUEST = [];
	}
	$json = json_decode( $out, true );
	return is_array( $json ) ? $json : [ 'success' => null, 'raw' => $out ];
};

// fe387ca 的「永遠要核准」清單（拿掉兩項後其他都要一樣）。
$ap_base_always = [
	'ys-mcp/users-delete', 'ys-mcp/user-delete', 'ys-mcp/users-set-role', 'ys-mcp/user-role-update', 'ys-mcp/site-url-update',
	'ys-mcp/posts-bulk-delete', 'ys-mcp/posts-bulk-trash', 'ys-mcp/terms-bulk-delete', 'ys-mcp/media-bulk-delete', 'ys-mcp/comments-bulk-delete',
	'ys-mcp/blocksy-changeset-publish', 'ys-mcp/blocksy-restore', 'ys-mcp/greenshift-class-upsert', 'ys-mcp/multilingual-ai-translate-post',
	'ys-mcp/option-update', 'ys-mcp/woocommerce-order-refund-create', 'ys-mcp/woocommerce-order-status-update', 'ys-mcp/user-create',
	'ys-mcp/user-password-reset-send', 'ys-mcp/plugin-activate', 'ys-mcp/plugin-deactivate', 'ys-mcp/plugin-update', 'ys-mcp/theme-activate',
	'ys-mcp/theme-update', 'ys-mcp/cron-event-run', 'ys-mcp/yscart-order-status-update', 'ys-mcp/yscart-product-delete', 'ys-mcp/yscart-settings-update',
	'ys-mcp/yscart-addon-write', 'ys-mcp/yscart-promotion-set-active', 'ys-mcp/yscart-global-tabs-update', 'ys-mcp/yscart-custom-shipping-update',
	'ys-mcp/module-option-patch', 'woocommerce/order-update-status', 'elementor/manage-classes', 'elementor/manage-global-variable',
	'elementor/manage-default-styles', 'elementor/manage-component', 'elementor/manage-experiments', 'elementor/clear-cache', 'elementor/publish-document',
	'elementor/manage-revisions', 'elementor/upload-media', 'elementor/request-media-upload', 'elementor/enable-agent-ready', 'elementor/create-preview-link',
	'elementor/get-system-info', 'elementor/reorder-classes', 'elementor/manage-site-parts', 'elementor/manage-form-submissions',
];
$ap_publish = 'ys-mcp/blocksy-changeset-publish';
$ap_restore = 'ys-mcp/blocksy-restore';
$ap_gs      = 'ys-mcp/greenshift-class-upsert';

try {
	/* ═══════ 0. 測試帳號 ═══════ */
	foreach ( [ 'adm' => [ 'administrator', 'subscriber' ], 'multi' => [ 'author', 'editor' ] ] as $ap_k => $ap_roles ) {
		$ap_u = wp_insert_user(
			[
				'user_login' => $ap_tag . '-' . $ap_k,
				'user_email' => $ap_tag . '-' . $ap_k . '@example.invalid',
				'user_pass'  => wp_generate_password( 24, false ),
				'role'       => $ap_roles[0],
			]
		);
		if ( is_wp_error( $ap_u ) ) {
			throw new \RuntimeException( '建立測試帳號失敗：' . $ap_u->get_error_message() );
		}
		$ap_users[ $ap_k ] = (int) $ap_u;
		$ap_obj            = new \WP_User( (int) $ap_u );
		$ap_obj->add_role( $ap_roles[1] );
	}
	$ap_adm = $ap_users['adm'];
	clean_user_cache( $ap_adm );
	clean_user_cache( $ap_users['multi'] );
	$ap_ok( '[0] 測試帳號：管理員＋訂閱者、作者＋編輯', [ 'administrator', 'subscriber' ] === array_values( (array) get_userdata( $ap_adm )->roles ) && [ 'author', 'editor' ] === array_values( (array) get_userdata( $ap_users['multi'] )->roles ), $ap_json( [ get_userdata( $ap_adm )->roles, get_userdata( $ap_users['multi'] )->roles ] ) );

	/* ═══════ 1. 永遠要核准清單 ═══════ */
	$ap_try(
		'[1] 永遠要核准清單拿掉 blocksy-changeset-publish、greenshift-class-upsert；blocksy-restore 還在',
		static function () use ( $ap_publish, $ap_gs, $ap_restore ) {
			$list = YSAbilityPolicy::ALWAYS_APPROVAL;
			$bad  = [];
			foreach ( [ $ap_publish, $ap_gs ] as $n ) {
				if ( in_array( $n, $list, true ) || YSAbilityPolicy::is_always_approval_name( $n ) ) {
					$bad[] = $n . ' 還在';
				}
			}
			if ( ! in_array( $ap_restore, $list, true ) || ! YSAbilityPolicy::is_always_approval_name( $ap_restore ) ) {
				$bad[] = 'blocksy-restore 不在了';
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);
	$ap_try(
		'[1] 其他「永遠要核准」項目都不變（跟 fe387ca 的清單只差這兩項）',
		static function () use ( $ap_base_always, $ap_publish, $ap_gs ) {
			$want = array_values( array_diff( $ap_base_always, [ $ap_publish, $ap_gs ] ) );
			$have = array_values( YSAbilityPolicy::ALWAYS_APPROVAL );
			return $want === $have ? true : '多：' . implode( '、', array_diff( $have, $want ) ) . '；少：' . implode( '、', array_diff( $want, $have ) );
		}
	);
	$ap_try(
		'[1] filter ys_mcp_always_approval_abilities 照樣只能加：加 publish 就變永遠要核准，回空陣列拿不掉 blocksy-restore',
		static function () use ( $ap_publish, $ap_restore ) {
			$add   = static fn( $l ) => array_merge( (array) $l, [ $ap_publish ] );
			$empty = static fn() => [];
			add_filter( 'ys_mcp_always_approval_abilities', $add );
			$added = YSAbilityPolicy::is_always_approval_name( $ap_publish );
			remove_filter( 'ys_mcp_always_approval_abilities', $add );
			add_filter( 'ys_mcp_always_approval_abilities', $empty, PHP_INT_MAX );
			$kept = YSAbilityPolicy::is_always_approval_name( $ap_restore );
			remove_filter( 'ys_mcp_always_approval_abilities', $empty, PHP_INT_MAX );
			return $added && $kept && ! YSAbilityPolicy::is_always_approval_name( $ap_publish ) ? true : "added={$added} kept={$kept}";
		}
	);

	/* ═══════ 2. Blocksy 發布 ═══════ */
	if ( ! $ap_has( $ap_publish ) || ! $ap_has( $ap_restore ) ) {
		$ap_skipped( '[2] Blocksy 發布與還原的註冊', '這個站沒有啟用 Blocksy（工具沒註冊）' );
	} else {
		$ap_try(
			'[2] blocksy-changeset-publish：寫入風險、不是永遠要核准、能力 edit_theme_options、新授權預設自動、存自動就是自動',
			static function () use ( $ap_publish ) {
				$a = wp_get_ability( $ap_publish );
				$got = [
					'risk'     => YSAbilityPolicy::risk( $a ),
					'meta'     => $a->get_meta_item( 'ys_always_approval' ),
					'always'   => YSAbilityPolicy::is_always_approval( $a ),
					'cap'      => $a->get_meta_item( 'ys_capability' ),
					'default'  => YSAbilityPolicy::default_mode_for( $a ),
					'sanitize' => YSAbilityPolicy::sanitize_mode( $ap_publish, 'auto' ),
					'approval' => YSAbilityPolicy::sanitize_mode( $ap_publish, 'approval' ),
				];
				$ok = YSAbilityPolicy::RISK_WRITE === $got['risk'] && true !== $got['meta'] && false === $got['always'] && 'edit_theme_options' === $got['cap']
					&& YSAbilityPolicy::MODE_AUTO === $got['default'] && YSAbilityPolicy::MODE_AUTO === $got['sanitize'] && YSAbilityPolicy::MODE_APPROVAL === $got['approval'];
				return $ok ? true : wp_json_encode( $got );
			}
		);
		$ap_try(
			'[2] blocksy-restore：照舊破壞性、永遠要核准、預設要核准、存自動也變要核准',
			static function () use ( $ap_restore ) {
				$a = wp_get_ability( $ap_restore );
				return YSAbilityPolicy::RISK_DESTRUCTIVE === YSAbilityPolicy::risk( $a ) && YSAbilityPolicy::is_always_approval( $a )
					&& YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::default_mode_for( $a ) && YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::sanitize_mode( $ap_restore, 'auto' ) ? true : '還原的設定變了';
			}
		);
		$ap_try(
			'[2] 說明文字：發布、小工具草稿、REST 小工具路由、自訂器提示都不再寫「一定要核准」或「核准後發布」',
			static function () use ( $ap_publish ) {
				$texts = [
					'publish'        => (string) wp_get_ability( $ap_publish )->get_description(),
					'widgets-draft'  => wp_get_ability( 'ys-mcp/widgets-changeset-draft' ) instanceof \WP_Ability ? (string) wp_get_ability( 'ys-mcp/widgets-changeset-draft' )->get_description() : '',
					'blocksy-draft'  => (string) wp_get_ability( 'ys-mcp/blocksy-changeset-draft' )->get_description(),
					'rest-widgets'   => (string) ( \YangSheep\MCP\Tools\Core\YSRestRoutes::READ_ONLY_PREFIXES['/wp/v2/widgets'] ?? '' ),
					'rest-sidebars'  => (string) ( \YangSheep\MCP\Tools\Core\YSRestRoutes::READ_ONLY_PREFIXES['/wp/v2/sidebars'] ?? '' ),
					'customizer'     => \YangSheep\MCP\Tools\Customizer\YSCustomizerGuard::NOTICE,
				];
				$bad = [];
				foreach ( $texts as $k => $t ) {
					foreach ( [ '一定要核准', '核准後發布', '待核准草稿', 'MCP 核准發布' ] as $word ) {
						if ( false !== mb_strpos( $t, $word ) ) {
							$bad[] = $k . '：' . $word;
						}
					}
				}
				if ( false === mb_strpos( $texts['publish'], 'blocksy-restore' ) ) {
					$bad[] = 'publish 的說明沒提 blocksy-restore 還原';
				}
				return [] === $bad ? true : implode( '；', $bad );
			}
		);
	}
	$ap_try(
		'[2] 站主的發布單（管理員、核准規則自己核准、不是多站超級管理員）：admin_only_why 是空的、本人能核准；還原單照舊只限網站管理員',
		static function () use ( $ap_rules, $ap_adm, $ap_publish, $ap_restore, $ap_gs ) {
			$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'admin' ] );
			$row = static fn( string $n ): array => [ 'id' => 0, 'ability' => $n, 'human_preview' => '' ];
			$got = [
				'multisite_super' => is_multisite() && is_super_admin( $ap_adm ),
				'publish_why'     => YSApprovalRules::admin_only_why( $row( $ap_publish ) ),
				'gs_why'          => YSApprovalRules::admin_only_why( $row( $ap_gs ) ),
				'restore_why'     => YSApprovalRules::admin_only_why( $row( $ap_restore ) ),
				'self_publish'    => YSApprovalRules::can_self_approve_ability( $ap_adm, $ap_publish ),
				'self_gs'         => YSApprovalRules::can_self_approve_ability( $ap_adm, $ap_gs ),
				'self_restore'    => YSApprovalRules::can_self_approve_ability( $ap_adm, $ap_restore ),
			];
			return false === $got['multisite_super'] && '' === $got['publish_why'] && '' === $got['gs_why'] && '' !== $got['restore_why']
				&& $got['self_publish'] && $got['self_gs'] && ! $got['self_restore'] ? true : wp_json_encode( $got, JSON_UNESCAPED_UNICODE );
		}
	);

	/* ═══════ 3. GreenShift 全域類別 ═══════ */
	if ( ! $ap_has( $ap_gs ) ) {
		$ap_skipped( '[3] greenshift-class-upsert', '這個站沒有啟用 GreenShift（工具沒註冊）' );
	} else {
		$ap_try(
			'[3] greenshift-class-upsert：維持破壞性、不是永遠要核准、新授權預設要核准、管理員可以改自動',
			static function () use ( $ap_gs ) {
				$a   = wp_get_ability( $ap_gs );
				$got = [
					'risk'     => YSAbilityPolicy::risk( $a ),
					'meta'     => $a->get_meta_item( 'ys_always_approval' ),
					'always'   => YSAbilityPolicy::is_always_approval( $a ),
					'default'  => YSAbilityPolicy::default_mode_for( $a ),
					'sanitize' => YSAbilityPolicy::sanitize_mode( $ap_gs, 'auto' ),
				];
				return YSAbilityPolicy::RISK_DESTRUCTIVE === $got['risk'] && true !== $got['meta'] && false === $got['always']
					&& YSAbilityPolicy::MODE_APPROVAL === $got['default'] && YSAbilityPolicy::MODE_AUTO === $got['sanitize'] ? true : wp_json_encode( $got );
			}
		);
	}

	/* ═══════ 4. 核准規則「不用核准」 ═══════ */
	$ap_try(
		'[4] 常數 NONE＝none、選項文字「不用核准（直接執行）」；SELF、ADMIN 與預設規則不變',
		static function () {
			$none = defined( YSApprovalRules::class . '::NONE' ) ? constant( YSApprovalRules::class . '::NONE' ) : null;
			return 'none' === $none && '不用核准（直接執行）' === ( YSApprovalRules::LABELS['none'] ?? '' )
				&& 'self' === YSApprovalRules::SELF && 'admin' === YSApprovalRules::ADMIN
				&& [ 'administrator' => 'self' ] === YSApprovalRules::DEFAULT_RULES
				&& '本人可以核准自己的 AI 送來的單' === ( YSApprovalRules::LABELS['self'] ?? '' ) && '只有管理員能核准' === ( YSApprovalRules::LABELS['admin'] ?? '' ) ? true : wp_json_encode( [ $none, YSApprovalRules::LABELS, YSApprovalRules::DEFAULT_RULES ], JSON_UNESCAPED_UNICODE );
		}
	);
	$ap_try(
		'[4] 清理：舊值（self、admin）照讀、none 保留、不認得的值與非字串一律當只有管理員',
		static function () {
			$in  = [ 'editor' => 'self', 'author' => 'admin', 'contributor' => 'none', 'shop_manager' => 'whatever', 'subscriber' => [ 'none' ], 'Bad Role' => 'none' ];
			$out = YSApprovalRules::normalize( $in );
			$want = [ 'author' => 'admin', 'contributor' => 'none', 'editor' => 'self', 'shop_manager' => 'admin', 'subscriber' => 'admin' ];
			return $want === $out ? true : wp_json_encode( $out );
		}
	);
	$ap_try(
		'[4] 多個角色取最寬：不用核准＞自己核准＞只有管理員；沒列的角色＝只有管理員',
		static function () use ( $ap_rules, $ap_users ) {
			$u   = $ap_users['multi'];
			$got = [];
			foreach (
				[
					'none+admin' => [ [ 'author' => 'none', 'editor' => 'admin' ], 'none' ],
					'self+none'  => [ [ 'author' => 'self', 'editor' => 'none' ], 'none' ],
					'self+admin' => [ [ 'author' => 'self', 'editor' => 'admin' ], 'self' ],
					'admin+admin' => [ [ 'author' => 'admin', 'editor' => 'admin' ], 'admin' ],
				] as $k => [ $over, $want ]
			) {
				$ap_rules( $over );
				$rule      = YSApprovalRules::rule_for_user( $u );
				$got[ $k ] = [ $rule, YSApprovalRules::can_self_approve( $u ), YSApprovalRules::skips_approval( $u ) ];
				if ( $want !== $rule || ( 'admin' !== $want ) !== YSApprovalRules::can_self_approve( $u ) || ( 'none' === $want ) !== YSApprovalRules::skips_approval( $u ) ) {
					return wp_json_encode( $got );
				}
			}
			return 'admin' === YSApprovalRules::rule_for_user( 0 ) && ! YSApprovalRules::skips_approval( 0 ) ? true : '沒有帳號不是只有管理員';
		}
	);

	/* ═══════ 5. 儲存核准規則（AJAX） ═══════ */
	$ap_try(
		'[5] 儲存核准規則：有不認得的值整批拒收、規則不變；none 存得進去、讀回是 none',
		static function () use ( $ap_ajax, $ap_adm, $ap_rules ) {
			$ap_rules( [ 'subscriber' => 'admin' ] );
			$before = YSApprovalRules::rules();
			$bad    = $ap_ajax( 'rules_save', [ 'rules' => [ 'administrator' => 'self', 'subscriber' => 'whatever' ] ], $ap_adm );
			YSSettings::flush_cache();
			$after_bad = YSApprovalRules::rules();
			if ( false !== ( $bad['success'] ?? null ) || $before !== $after_bad ) {
				return '不認得的值沒有拒收：' . wp_json_encode( [ $bad, $before, $after_bad ], JSON_UNESCAPED_UNICODE );
			}
			$good = $ap_ajax( 'rules_save', [ 'rules' => array_merge( array_map( 'strval', $before ), [ 'administrator' => 'self', 'subscriber' => 'none' ] ) ], $ap_adm );
			YSSettings::flush_cache();
			return true === ( $good['success'] ?? null ) && 'none' === YSApprovalRules::rule_for_role( 'subscriber' ) ? true : wp_json_encode( [ $good, YSApprovalRules::rules() ], JSON_UNESCAPED_UNICODE );
		}
	);

	/* ═══════ 5b. 畫面文字（只渲染模板，不寫資料） ═══════ */
	$ap_render = static function ( string $tpl, array $data ): string {
		ob_start();
		try {
			YSAdminMenu::include_template( $tpl, $data );
		} finally {
			$out = (string) ob_get_clean();
		}
		return $out;
	};
	$ap_try(
		'[5] 畫面：核准規則頁有「不用核准（直接執行）」選項而且選中、寫明例外；授權表、主控台帳號列寫「依核准規則：不用核准（直接執行）」；其他規則不寫',
		static function () use ( $ap_render ) {
			$label = '不用核准（直接執行）';
			$rules = $ap_render( 'admin/rules.php', [ 'roles' => [ 'subscriber' => 'ysmcp03 訂閱者' ], 'policy' => YSAccessPolicy::policy() ] );
			$opt   = 1 === preg_match( '/<option value="none"\s+selected=[\'"]selected[\'"]\s*>' . preg_quote( $label, '/' ) . '<\/option>/u', $rules );
			$why   = false !== mb_strpos( $rules, '可能動到金額或清掉資料' ) && false !== mb_strpos( $rules, '取最寬的' );
			$g_n   = $ap_render( 'partials/grants-table.php', [ 'ctx' => 'connect', 'grant_groups' => [], 'lock' => false, 'embed' => true, 'approval_rule' => 'none' ] );
			$g_s   = $ap_render( 'partials/grants-table.php', [ 'ctx' => 'connect', 'grant_groups' => [], 'lock' => false, 'embed' => true, 'approval_rule' => 'self' ] );
			$row   = [ 'user_id' => 1, 'label' => 'ysmcp03', 'exists' => true, 'roles' => [], 'active' => 1, 'total' => 1, 'allowed' => true, 'ceiling' => '', 'sources' => [], 'self_approve' => true, 'approval_rule' => 'none', 'last_used' => '', 'console' => '' ];
			$acc   = $ap_render( 'console/accounts.php', [ 'rows' => [ $row ], 'total' => 1, 'page' => 1, 'per_page' => 30 ] );
			$ok    = $opt && $why
				&& false !== mb_strpos( $g_n, '依核准規則：' . $label ) && false === mb_strpos( $g_s, '依核准規則：' )
				&& false !== mb_strpos( $acc, $label ) && false === mb_strpos( $acc, '可以核准自己的單' );
			return $ok ? true : wp_json_encode( [ 'opt' => $opt, 'why' => $why, 'grants_none' => mb_substr( wp_strip_all_tags( $g_n ), 0, 300 ), 'acc' => false !== mb_strpos( $acc, $label ) ], JSON_UNESCAPED_UNICODE );
		}
	);
	$ap_try(
		'[5] 畫面：核准規則頁某角色是「不用核准」時那一列提醒「多個角色取最寬」，其他列收起來；切換選單時腳本跟著顯示或收起',
		static function () use ( $ap_render ) {
			$html  = $ap_render( 'admin/rules.php', [ 'roles' => [ 'subscriber' => 'ysmcp03 訂閱者', 'editor' => 'ysmcp03 編輯' ], 'policy' => YSAccessPolicy::policy() ] );
			$text  = '帳號有多個角色時取最寬：這個角色的帳號其他角色的權限也一併不用核准';
			$shown = preg_match_all( '/<p class="ysca-field__hint" data-ys-mcp-rule-none-hint>([^<]*)<\/p>/u', $html, $m1 );
			$hide  = preg_match_all( '/<p class="ysca-field__hint" data-ys-mcp-rule-none-hint hidden>/u', $html );
			$js    = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'assets/js/ys-mcp-admin.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$ok    = 'none' === YSApprovalRules::rule_for_role( 'subscriber' ) && 'none' !== YSApprovalRules::rule_for_role( 'editor' )
				&& 1 === $shown && false !== mb_strpos( (string) ( $m1[1][0] ?? '' ), $text ) && 1 === $hide
				&& false !== strpos( $js, 'data-ys-mcp-rule-none-hint' ) && false !== strpos( $js, 'data-ys-mcp-rule-select' );
			return $ok ? true : wp_json_encode( [ 'shown' => $shown, 'hidden' => $hide, 'rules' => YSApprovalRules::rules(), 'js' => false !== strpos( $js, 'data-ys-mcp-rule-none-hint' ) ], JSON_UNESCAPED_UNICODE );
		}
	);

	/* ═══════ 6. 不用核准時的呼叫 ═══════ */
	// 測試用 ability（第三方命名空間，只在這個程序註冊；只記呼叫次數）。
	$ap_cat = $ap_has( 'ys-mcp/site-overview' ) ? (string) wp_get_ability( 'ys-mcp/site-overview' )->get_category() : '';
	$ap_defs = [
		'write'        => [ 'ann' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ], 'meta' => [] ],
		'destroy'      => [ 'ann' => [ 'readonly' => false, 'destructive' => true, 'idempotent' => false ], 'meta' => [] ],
		'destroy-auto' => [ 'ann' => [ 'readonly' => false, 'destructive' => true, 'idempotent' => false ], 'meta' => [] ],
		'always'       => [ 'ann' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ], 'meta' => [ 'ys_always_approval' => true ] ],
		'listed'       => [ 'ann' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ], 'meta' => [] ],
		'escalate'     => [ 'ann' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ], 'meta' => [ 'ys_risk_when' => static fn( $input ) => is_array( $input ) && ! empty( $input['danger'] ) ? 'destructive' : 'write' ] ],
		'cond'         => [ 'ann' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ], 'meta' => [ 'ys_approval_when' => static fn( $input ) => true ] ],
		// 核准條件判斷出錯（回呼拋例外）：授權自動、授權要核准各一支。
		'cond-boom'    => [ 'ann' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ], 'meta' => [ 'ys_approval_when' => static function ( $input ) { throw new \RuntimeException( 'ysmcp03 條件判斷出錯' ); } ] ],
		'cond-boom2'   => [ 'ann' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ], 'meta' => [ 'ys_approval_when' => static function ( $input ) { throw new \RuntimeException( 'ysmcp03 條件判斷出錯' ); } ] ],
		// 第四次審查 C：同樣的輸入，開單後才變成破壞性（模擬「開單後目標變成全站區塊」）：測具設 $GLOBALS['ysmcp03_ap_flag'] 時升級或判斷出錯。
		'esc-flag'     => [ 'ann' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ], 'meta' => [ 'ys_risk_when' => static fn( $input ) => ! empty( $GLOBALS['ysmcp03_ap_flag'] ) ? 'destructive' : 'write' ] ],
		'cond-flag'    => [
			'ann'  => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ],
			'meta' => [
				'ys_approval_when' => static function ( $input ) {
					if ( ! empty( $GLOBALS['ysmcp03_ap_flag'] ) ) {
						throw new \RuntimeException( 'ysmcp03 條件判斷出錯' );
					}
					return false;
				},
			],
		],
	];
	if ( '' !== $ap_cat && function_exists( 'wp_register_ability' ) ) {
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊測試 ability 時模擬 hook 中
		try {
			foreach ( $ap_defs as $ap_short => $ap_def ) {
				$ap_name = $ap_ns . $ap_short;
				if ( $ap_has( $ap_name ) ) {
					continue;
				}
				$ap_ab = wp_register_ability(
					$ap_name,
					[
						'label'               => 'ysmcp03 ap ' . $ap_short,
						'description'         => 'ysmcp03 測試用（只在這個程序註冊；只記呼叫次數、不寫資料）。',
						'category'            => $ap_cat,
						'input_schema'        => [
							'type'                 => 'object',
							'properties'           => [
								'danger' => [ 'type' => 'boolean' ],
								'n'      => [ 'type' => 'integer' ],
							],
							'additionalProperties' => false,
						],
						'execute_callback'    => static function ( $input = null ) use ( $ap_short ) {
							unset( $input );
							$GLOBALS['ysmcp03_ap_calls'][ $ap_short ] = (int) ( $GLOBALS['ysmcp03_ap_calls'][ $ap_short ] ?? 0 ) + 1;
							return [ 'ok' => true ];
						},
						'permission_callback' => static fn() => current_user_can( 'manage_options' ),
						'meta'                => [ 'annotations' => $ap_def['ann'], 'show_in_rest' => false ] + $ap_def['meta'],
					]
				);
				if ( $ap_ab instanceof \WP_Ability ) {
					$ap_reg[] = $ap_name;
				}
			}
		} finally {
			array_pop( $wp_current_filter );
		}
	}
	if ( count( $ap_reg ) !== count( $ap_defs ) ) {
		$ap_skipped( '[6] 不用核准時的呼叫', '註冊不了測試用的 ability（' . implode( '、', $ap_reg ) . '）' );
	} else {
		add_filter( 'ys_mcp_always_approval_abilities', $ap_always_filter );
		// 存取政策：測試帳號（以使用者 ID 列）全部工具。
		$ap_policy = YSAccessPolicy::policy();
		$ap_policy['users'][ $ap_adm ] = [ 'presets' => [ 'all' ], 'tools' => [] ];
		YSAccessPolicy::save( $ap_policy );
		YSAccessPolicy::flush();
		// 執行前備份關掉（決策另外用純函式測；站上有 UpdraftPlus 時才不會真的備份）。
		YSSettings::set( 'updraft_pre_backup', 0 );
		$ap_made = YSAgentRepository::create( [ 'name' => $ap_tag . '-agent', 'user_id' => $ap_adm ], $ap_adm );
		if ( is_wp_error( $ap_made ) ) {
			throw new \RuntimeException( '建立測試代理失敗：' . $ap_made->get_error_message() );
		}
		$ap_agent    = (int) $ap_made[0];
		$ap_agents[] = $ap_agent;
		YSGrantRepository::replace(
			$ap_agent,
			[
				$ap_ns . 'write'        => 'approval',
				$ap_ns . 'destroy'      => 'approval',
				$ap_ns . 'destroy-auto' => 'auto',
				$ap_ns . 'always'       => 'auto',
				$ap_ns . 'listed'       => 'auto',
				$ap_ns . 'escalate'     => 'auto',
				$ap_ns . 'cond'         => 'auto',
				$ap_ns . 'cond-boom'    => 'auto',
				$ap_ns . 'cond-boom2'   => 'approval',
				$ap_ns . 'esc-flag'     => 'approval',
				$ap_ns . 'cond-flag'    => 'approval',
			],
			YSGrantRepository::SET_BY_SELF
		);
		$ap_ctx = static function () use ( $ap_agent, $ap_adm ): void {
			wp_set_current_user( $ap_adm );
			YSAccessPolicy::flush();
			YSRequestContext::set( (array) YSAgentRepository::find( $ap_agent ), '127.0.0.1' );
		};
		$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
		$ap_ctx();

		$ap_try(
			'[6] 前提：測試帳號的核准規則是不用核准（訂閱者角色 none、管理員 self → 取最寬）',
			static fn() => 'none' === YSApprovalRules::rule_for_user( $ap_adm ) && YSApprovalRules::skips_approval( $ap_adm ) && YSApprovalRules::can_self_approve( $ap_adm ) ? true : wp_json_encode( YSApprovalRules::rules() )
		);
		// 直接執行：沒有開單、執行了一次、稽核一筆成功。$by_rule＝true：本來要核准、是核准規則讓它直接執行，稽核要標「依核准規則不用核准」；
		// false：授權本來就是自動（規則沒有改變什麼），稽核不能標這句。
		$ap_direct = static function ( string $short, array $args = [], bool $by_rule = true ) use ( $ap_call, $ap_calls, $ap_appr_n, $ap_audit, $ap_agent, $ap_ns ) {
			$n0 = $ap_calls( $short );
			$a0 = $ap_appr_n( $ap_agent );
			$r  = $ap_call( $ap_ns . $short, $args );
			$au = $ap_audit( $ap_agent );
			$ok = ! $r['error'] && $n0 + 1 === $ap_calls( $short ) && $a0 === $ap_appr_n( $ap_agent )
				&& 'success' === ( $au['result'] ?? '' ) && $ap_ns . $short === ( $au['ability'] ?? '' )
				&& $by_rule === ( false !== mb_strpos( (string) ( $au['message'] ?? '' ), '依核准規則不用核准' ) ) && 0 === (int) ( $au['approval_id'] ?? -1 );
			return $ok ? true : wp_json_encode( [ $r, 'calls' => $ap_calls( $short ) - $n0, 'tickets' => $ap_appr_n( $ap_agent ) - $a0, 'audit' => $au ], JSON_UNESCAPED_UNICODE );
		};
		// 照樣開單：沒有執行、回 approval_required、有核准單；只限網站管理員（$admin_only）。
		$ap_ticket = static function ( string $short, array $args, bool $admin_only ) use ( $ap_call, $ap_calls, $ap_ns ) {
			$n0  = $ap_calls( $short );
			$r   = $ap_call( $ap_ns . $short, $args );
			$row = $r['approval'] > 0 ? YSApprovalRepository::find( $r['approval'] ) : null;
			$why = is_array( $row ) ? YSApprovalRules::admin_only_why( $row ) : '(沒有單)';
			$ok  = $r['error'] && 'approval_required' === $r['code'] && is_array( $row ) && $n0 === $ap_calls( $short ) && ( '' !== $why ) === $admin_only;
			return $ok ? true : wp_json_encode( [ $r, 'calls' => $ap_calls( $short ) - $n0, 'why' => $why ], JSON_UNESCAPED_UNICODE );
		};
		$ap_try( '[6] 授權設要核准的寫入工具：直接執行、不開單，稽核標「依核准規則不用核准」', static fn() => $ap_direct( 'write', [ 'n' => 1 ] ) );
		$ap_try( '[6] 授權設要核准的破壞性工具：直接執行、不開單', static fn() => $ap_direct( 'destroy', [ 'n' => 1 ] ) );
		$ap_try(
			'[6] 破壞性工具的自動授權（不是管理員設的）：核准鎖不鎖、直接執行（授權本來就是自動，稽核不標核准規則）',
			static function () use ( $ap_direct, $ap_ns ) {
				if ( YSToolCaller::approval_locked( $ap_ns . 'destroy-auto', YSAbilityPolicy::RISK_DESTRUCTIVE ) ) {
					return '核准鎖還是鎖住';
				}
				return $ap_direct( 'destroy-auto', [ 'n' => 1 ], false );
			}
		);
		$ap_try( '[6] 條件核准（ys_approval_when 回 true）：直接執行', static fn() => $ap_direct( 'cond', [ 'n' => 1 ] ) );
		$ap_try(
			'[6] 條件核准的判斷出錯（回呼拋例外）：conditional_check 回 error；不用核准、授權自動也 fail closed：開單、只限網站管理員、沒有執行',
			static function () use ( $ap_ticket, $ap_ns ) {
				if ( ! method_exists( YSToolCaller::class, 'conditional_check' ) || 'error' !== YSToolCaller::conditional_check( wp_get_ability( $ap_ns . 'cond-boom' ), [ 'n' => 1 ] ) ) {
					return '沒有 conditional_check 或沒有回 error';
				}
				return $ap_ticket( 'cond-boom', [ 'n' => 1 ], true );
			}
		);
		$ap_try( '[6] 條件核准的判斷出錯、授權設要核准（不用核准）：照樣開單、只限網站管理員、沒有執行', static fn() => $ap_ticket( 'cond-boom2', [ 'n' => 1 ], true ) );
		$ap_try( '[6] 依輸入升級的工具、這次輸入不算破壞性：直接執行（授權本來就是自動，稽核不標核准規則）', static fn() => $ap_direct( 'escalate', [ 'danger' => false ], false ) );
		$ap_try( '[6] 依輸入算破壞性（ys_risk_when）：照樣開單、只限網站管理員、沒有執行', static fn() => $ap_ticket( 'escalate', [ 'danger' => true ], true ) );
		$ap_try( '[6] 永遠要核准（meta ys_always_approval）：照樣開單、只限網站管理員、沒有執行', static fn() => $ap_ticket( 'always', [ 'n' => 1 ], true ) );
		$ap_try( '[6] 永遠要核准（filter 加的）：照樣開單、只限網站管理員、沒有執行', static fn() => $ap_ticket( 'listed', [ 'n' => 1 ], true ) );
		$ap_try(
			'[6] tools/list 說明：設要核准的寫依核准規則直接執行、不叫 AI 等核准；永遠要核准的照舊；依輸入升級的寫明算破壞性時要網站管理員核准',
			static function () use ( $ap_ns ) {
				$desc = [];
				foreach ( YSToolCatalog::list_tools() as $t ) {
					$desc[ (string) $t['name'] ] = (string) $t['description'];
				}
				$w = $desc[ YSAbilityPolicy::tool_name( $ap_ns . 'write' ) ] ?? '';
				$d = $desc[ YSAbilityPolicy::tool_name( $ap_ns . 'destroy' ) ] ?? '';
				$a = $desc[ YSAbilityPolicy::tool_name( $ap_ns . 'always' ) ] ?? '';
				$e = $desc[ YSAbilityPolicy::tool_name( $ap_ns . 'escalate' ) ] ?? '';
				$ok = false !== mb_strpos( $w, '依網站的核准規則' ) && false !== mb_strpos( $w, '直接執行' ) && false === mb_strpos( $w, '需要網站管理員核准：第一次呼叫' )
					&& false !== mb_strpos( $d, '執行前請先向使用者確認' ) && false !== mb_strpos( $d, '直接執行' )
					&& false !== mb_strpos( $a, '一律需要網站管理員核准' )
					&& false !== mb_strpos( $e, '直接執行' ) && false !== mb_strpos( $e, '網站管理員' );
				return $ok ? true : wp_json_encode( [ $w, $d, $a, $e ], JSON_UNESCAPED_UNICODE );
			}
		);
		// 規則改回：自己核准 → 要核准的照樣開單（本人能核准）；只有管理員 → 破壞性自動授權被核准鎖鎖住。
		$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'admin' ] );
		$ap_ctx();
		$ap_try( '[6] 規則改回自己核准：授權設要核准的照樣開單（本人能核准）、沒有執行', static fn() => $ap_ticket( 'write', [ 'n' => 2 ], false ) );
		$ap_try( '[6] 規則是自己核准：條件核准的判斷出錯（授權自動）一樣只限網站管理員核准、沒有執行', static fn() => $ap_ticket( 'cond-boom', [ 'n' => 3 ], true ) );
		$ap_rules( [ 'administrator' => 'admin', 'subscriber' => 'admin' ] );
		$ap_ctx();
		$ap_try(
			'[6] 規則是只有管理員：破壞性的自動授權被核准鎖鎖住、開單、沒有執行',
			static fn() => YSToolCaller::approval_locked( $ap_ns . 'destroy-auto', YSAbilityPolicy::RISK_DESTRUCTIVE ) ? $ap_ticket( 'destroy-auto', [ 'n' => 2 ], false ) : '核准鎖沒鎖'
		);
		// 系統代為核准的單（要先備份時用）：直接呼叫 YSToolCaller::rule_ticket（私有，反射），看單的狀態、核准者、預覽與沿用。
		// updraft_pre_backup 已關：核准觸發的 on_approved 只會把備份狀態寫成「設定已關閉」（skipped），不會真的備份。
		$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
		$ap_ctx();
		$ap_try(
			'[7] 系統代為核准的單（rule_ticket）：開單即核准、核准者是本人、要備份、預覽寫「依核准規則不用核准」；同一個請求再叫沿用同一張',
			static function () use ( $ap_ns, $ap_agent, $ap_adm ) {
				if ( ! method_exists( YSToolCaller::class, 'rule_ticket' ) ) {
					return '沒有 rule_ticket';
				}
				$m = new \ReflectionMethod( YSToolCaller::class, 'rule_ticket' );
				$m->setAccessible( true );
				$ab    = wp_get_ability( $ap_ns . 'destroy' );
				$input = [ 'n' => 7 ];
				$hash  = \YangSheep\MCP\Security\YSCanonicalJson::hash( $input );
				$id1   = $m->invoke( null, $ab, YSAbilityPolicy::RISK_DESTRUCTIVE, $input, $hash, $ap_agent, $ap_adm );
				$id2   = $m->invoke( null, $ab, YSAbilityPolicy::RISK_DESTRUCTIVE, $input, $hash, $ap_agent, $ap_adm );
				$row   = is_int( $id1 ) ? YSApprovalRepository::find( $id1 ) : null;
				$ok    = is_int( $id1 ) && $id1 > 0 && $id1 === $id2 && is_array( $row )
					&& YSApprovalRepository::STATUS_APPROVED === (string) $row['status'] && $ap_adm === (int) $row['decided_by']
					&& YSApprovalRepository::BACKUP_REQUIRED !== (string) $row['backup_state'] && '' !== (string) $row['backup_state']
					&& false !== mb_strpos( (string) $row['human_preview'], '依核准規則不用核准' )
					&& '' === YSApprovalRules::admin_only_why( $row );
				return $ok ? true : wp_json_encode( [ $id1, $id2, is_array( $row ) ? array_intersect_key( $row, array_flip( [ 'status', 'decided_by', 'backup_state', 'ability' ] ) ) : $row ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_rt = static function ( int $n ) use ( $ap_ns, $ap_agent, $ap_adm ) {
			$m = new \ReflectionMethod( YSToolCaller::class, 'rule_ticket' );
			$m->setAccessible( true );
			$input = [ 'n' => $n ];
			return $m->invoke( null, wp_get_ability( $ap_ns . 'destroy' ), YSAbilityPolicy::RISK_DESTRUCTIVE, $input, \YangSheep\MCP\Security\YSCanonicalJson::hash( $input ), $ap_agent, $ap_adm );
		};
		$ap_by_rule = static fn( int $id ): bool => method_exists( \YangSheep\MCP\Approvals\YSApprovalPreview::class, 'by_rule' ) && is_array( YSApprovalRepository::find( $id ) ) && \YangSheep\MCP\Approvals\YSApprovalPreview::by_rule( YSApprovalRepository::find( $id ) );
		$ap_status  = static fn( int $id ): string => (string) ( YSApprovalRepository::find( $id )['status'] ?? '' );
		$ap_try(
			'[7] 系統代為核准的單：標成系統代核；核准規則改回自己核准後帶單號重送 → 這張單失效（拒絕）、沒有執行',
			static function () use ( $ap_rt, $ap_by_rule, $ap_status, $ap_rules, $ap_ctx, $ap_call, $ap_calls, $ap_ns ) {
				$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
				$ap_ctx();
				$tid = $ap_rt( 21 );
				if ( ! is_int( $tid ) || $tid <= 0 || ! $ap_by_rule( $tid ) || YSApprovalRepository::STATUS_APPROVED !== $ap_status( $tid ) ) {
					return '代核單沒有標記：' . wp_json_encode( [ $tid, is_int( $tid ) ? $ap_status( $tid ) : '' ] );
				}
				$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'admin' ] );
				$ap_ctx();
				$n0 = $ap_calls( 'destroy' );
				$r  = $ap_call( $ap_ns . 'destroy', [ 'n' => 21, YSToolCatalog::APPROVAL_ARG => $tid ] );
				$ok = $r['error'] && 'approval_invalid' === $r['code'] && $n0 === $ap_calls( 'destroy' ) && YSApprovalRepository::STATUS_REJECTED === $ap_status( $tid );
				return $ok ? true : wp_json_encode( [ $r, 'status' => $ap_status( $tid ), 'calls' => $ap_calls( 'destroy' ) - $n0 ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_try(
			'[7] 系統代為核准的單：核准規則改掉後不帶單號重送 → 不沿用、舊單拒絕、照現在的規則開新單、沒有執行',
			static function () use ( $ap_rt, $ap_status, $ap_rules, $ap_ctx, $ap_call, $ap_calls, $ap_ns ) {
				$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
				$ap_ctx();
				$tid = $ap_rt( 22 );
				$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'admin' ] );
				$ap_ctx();
				$n0 = $ap_calls( 'destroy' );
				$r  = $ap_call( $ap_ns . 'destroy', [ 'n' => 22 ] );
				$ok = is_int( $tid ) && $r['error'] && 'approval_required' === $r['code'] && $r['approval'] > 0 && $r['approval'] !== $tid
					&& YSApprovalRepository::STATUS_REJECTED === $ap_status( $tid ) && YSApprovalRepository::STATUS_PENDING === $ap_status( $r['approval'] ) && $n0 === $ap_calls( 'destroy' );
				return $ok ? true : wp_json_encode( [ $tid, $r, 'old' => is_int( $tid ) ? $ap_status( $tid ) : '' ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_try(
			'[7] 規則仍是不用核准：系統代為核准的單照樣有效（不算失效）',
			static function () use ( $ap_rt, $ap_status, $ap_rules, $ap_ctx, $ap_agent, $ap_adm ) {
				$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
				$ap_ctx();
				$tid = $ap_rt( 23 );
				if ( ! method_exists( YSToolCaller::class, 'rule_ticket_stale' ) ) {
					return '沒有 rule_ticket_stale';
				}
				$m = new \ReflectionMethod( YSToolCaller::class, 'rule_ticket_stale' );
				$m->setAccessible( true );
				$why = $m->invoke( null, (int) $tid, $ap_agent, $ap_adm );
				return '' === $why && YSApprovalRepository::STATUS_APPROVED === $ap_status( (int) $tid ) ? true : wp_json_encode( [ $why, $ap_status( (int) $tid ) ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_try(
			'[7] 待核准、要備份的單（規則改成不用核准之前開的）被系統代為核准：沿用同一張、標成系統代核',
			static function () use ( $ap_rt, $ap_by_rule, $ap_status, $ap_rules, $ap_ctx, $ap_agent, $ap_adm, $ap_ns ) {
				$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
				$ap_ctx();
				$input = [ 'n' => 24 ];
				$pid   = YSApprovalRepository::create(
					[
						'agent_id'      => $ap_agent,
						'user_id'       => $ap_adm,
						'ability'       => $ap_ns . 'destroy',
						'risk'          => YSAbilityPolicy::RISK_DESTRUCTIVE,
						'input_hash'    => \YangSheep\MCP\Security\YSCanonicalJson::hash( $input ),
						'input_preview' => '{"n":24}',
						'backup_state'  => YSApprovalRepository::BACKUP_REQUIRED,
					],
					24
				);
				$tid = $ap_rt( 24 );
				return $pid > 0 && $tid === $pid && $ap_by_rule( $pid ) && YSApprovalRepository::STATUS_APPROVED === $ap_status( $pid ) ? true : wp_json_encode( [ $pid, $tid, $ap_status( $pid ), $ap_by_rule( $pid ) ] );
			}
		);
		$ap_try(
			'[7] 系統代為核准這一路備份失敗：回 approval_backup_failed、沒有執行，稽核標「依核准規則不用核准」',
			static function () use ( $ap_rt, $ap_rules, $ap_ctx, $ap_calls, $ap_audit, $ap_agent, $ap_ns ) {
				$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
				$ap_ctx();
				$tid = $ap_rt( 25 );
				if ( ! is_int( $tid ) || $tid <= 0 ) {
					return '沒有代核單';
				}
				// 備份狀態改成失敗、暫時打開執行前備份（失敗的單 gate() 直接回錯，不會派備份）。
				YSApprovalRepository::set_backup( $tid, YSApprovalRepository::BACKUP_FAILED, '', 'ysmcp03 模擬備份失敗' );
				YSSettings::set( 'updraft_pre_backup', 1 );
				try {
					$m = new \ReflectionMethod( YSToolCaller::class, 'approval_gate' );
					$m->setAccessible( true );
					$n0 = $ap_calls( 'destroy' );
					$g  = $m->invoke( null, 1, wp_get_ability( $ap_ns . 'destroy' ), YSAbilityPolicy::RISK_DESTRUCTIVE, [ 'n' => 25 ], [ 'n' => 25, YSToolCatalog::APPROVAL_ARG => $tid ], '', true );
				} finally {
					YSSettings::set( 'updraft_pre_backup', 0 );
				}
				$au = $ap_audit( $ap_agent );
				$ok = is_array( $g ) && $n0 === $ap_calls( 'destroy' ) && 'approval_backup_failed' === ( $au['error_code'] ?? '' ) && 0 === mb_strpos( (string) ( $au['message'] ?? '' ), '依核准規則不用核准' );
				return $ok ? true : wp_json_encode( [ is_array( $g ) ? 'array' : $g, $au ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_try(
			'[7] 系統代為核准這一路開單失敗（核准單寫不進去）：回 approval_create_failed、沒有執行，稽核標「依核准規則不用核准」',
			static function () use ( $ap_rules, $ap_ctx, $ap_calls, $ap_audit, $ap_agent, $ap_ns ) {
				$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
				$ap_ctx();
				$tbl  = YSTableMaker::table( 'approvals' );
				$drop = static fn( $q ) => is_string( $q ) && 0 === strpos( ltrim( $q ), 'INSERT INTO `' . $tbl . '`' ) ? '' : $q;
				add_filter( 'query', $drop );
				try {
					$m = new \ReflectionMethod( YSToolCaller::class, 'approval_gate' );
					$m->setAccessible( true );
					$n0 = $ap_calls( 'destroy' );
					$g  = $m->invoke( null, 1, wp_get_ability( $ap_ns . 'destroy' ), YSAbilityPolicy::RISK_DESTRUCTIVE, [ 'n' => 26 ], [ 'n' => 26 ], '', true );
				} finally {
					remove_filter( 'query', $drop );
				}
				$au = $ap_audit( $ap_agent );
				$ok = is_array( $g ) && $n0 === $ap_calls( 'destroy' ) && 'approval_create_failed' === ( $au['error_code'] ?? '' ) && 0 === mb_strpos( (string) ( $au['message'] ?? '' ), '依核准規則不用核准' );
				return $ok ? true : wp_json_encode( [ is_array( $g ) ? 'array' : $g, $au ], JSON_UNESCAPED_UNICODE );
			}
		);
		// 第四次審查 C：綁定帳號是網站管理員（代核單的核准者記成本人）、規則不用核准、要先備份的破壞性呼叫開了代核單；
		// 重送時同樣的輸入升級成破壞性 → 代核單不能當成網站管理員親自核准的：拒絕、不消耗、不執行；不帶單號重送開只限網站管理員的新單。
		$ap_c = static function ( string $short, int $n ) use ( $ap_rules, $ap_ctx, $ap_call, $ap_calls, $ap_ticket, $ap_status, $ap_agent, $ap_adm, $ap_ns ) {
			$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
			$ap_ctx();
			if ( ! user_can( $ap_adm, 'manage_options' ) ) {
				return '前提：綁定帳號不是網站管理員';
			}
			$input = [ 'n' => $n ];
			$m     = new \ReflectionMethod( YSToolCaller::class, 'rule_ticket' );
			$m->setAccessible( true );
			$tid = $m->invoke( null, wp_get_ability( $ap_ns . $short ), YSAbilityPolicy::RISK_DESTRUCTIVE, $input, \YangSheep\MCP\Security\YSCanonicalJson::hash( $input ), $ap_agent, $ap_adm );
			$row = is_int( $tid ) ? YSApprovalRepository::find( $tid ) : null;
			if ( ! is_array( $row ) || YSApprovalRepository::STATUS_APPROVED !== (string) $row['status'] || $ap_adm !== (int) $row['decided_by'] ) {
				return '前提：代核單沒有開成（核准者是本人）：' . wp_json_encode( [ $tid, is_array( $row ) ? [ $row['status'], $row['decided_by'] ] : null ] );
			}
			$GLOBALS['ysmcp03_ap_flag'] = true;
			try {
				$n0  = $ap_calls( $short );
				$r   = $ap_call( $ap_ns . $short, $input + [ YSToolCatalog::APPROVAL_ARG => $tid ] );
				$mid = $r['error'] && 'approval_invalid' === $r['code'] && $n0 === $ap_calls( $short ) && YSApprovalRepository::STATUS_APPROVED === $ap_status( $tid )
					&& false !== mb_strpos( $r['text'], '代為核准' ) && false !== mb_strpos( $r['text'], '要網站管理員親自核准' );
				if ( ! $mid ) {
					return '帶代核單重送：' . wp_json_encode( [ $r, 'calls' => $ap_calls( $short ) - $n0, 'status' => $ap_status( $tid ) ], JSON_UNESCAPED_UNICODE );
				}
				$a0  = $ap_calls( $short );
				$new = $ap_ticket( $short, $input, true );
				$r2  = $ap_call( $ap_ns . $short, $input );
				$ok  = true === $new && $r2['approval'] > 0 && $r2['approval'] !== $tid && YSApprovalRepository::STATUS_APPROVED === $ap_status( $tid ) && $a0 === $ap_calls( $short );
				return $ok ? true : '不帶單號重送：' . wp_json_encode( [ $new, $r2, 'old' => $ap_status( $tid ) ], JSON_UNESCAPED_UNICODE );
			} finally {
				unset( $GLOBALS['ysmcp03_ap_flag'] );
			}
		};
		$ap_try( '[7] 審查 C：管理員＋不用核准的代核單，重送時依輸入升級成破壞性（ys_risk_when）→ 拒絕、單沒消耗、沒有執行；不帶單號重送開只限網站管理員的新單', static fn() => $ap_c( 'esc-flag', 41 ) );
		$ap_try( '[7] 審查 C：管理員＋不用核准的代核單，重送時條件核准的判斷出錯 → 拒絕、單沒消耗、沒有執行；不帶單號重送開只限網站管理員的新單', static fn() => $ap_c( 'cond-flag', 42 ) );
		// 第五次審查：rule_ticket 先標記再核准。模擬核准或標記的 UPDATE 寫不進去（query filter 回空字串＝這句不送出）。
		$ap_atbl    = YSTableMaker::table( 'approvals' );
		$ap_block   = static function ( string $prefix ) use ( $ap_atbl ) {
			return static fn( $q ) => is_string( $q ) && 0 === strpos( ltrim( $q ), 'UPDATE ' . $ap_atbl . ' SET ' . $prefix ) ? '' : $q;
		};
		$ap_pending = static function ( string $short, int $n ) use ( $ap_agent, $ap_adm, $ap_ns ): int {
			$input = [ 'n' => $n ];
			return YSApprovalRepository::create(
				[
					'agent_id'      => $ap_agent,
					'user_id'       => $ap_adm,
					'ability'       => $ap_ns . $short,
					'risk'          => YSAbilityPolicy::RISK_DESTRUCTIVE,
					'input_hash'    => \YangSheep\MCP\Security\YSCanonicalJson::hash( $input ),
					'input_preview' => (string) wp_json_encode( $input ),
					'backup_state'  => YSApprovalRepository::BACKUP_REQUIRED,
				],
				24
			);
		};
		$ap_rt_any  = static function ( string $short, int $n ) use ( $ap_agent, $ap_adm, $ap_ns ) {
			$m = new \ReflectionMethod( YSToolCaller::class, 'rule_ticket' );
			$m->setAccessible( true );
			$input = [ 'n' => $n ];
			return $m->invoke( null, wp_get_ability( $ap_ns . $short ), YSAbilityPolicy::RISK_DESTRUCTIVE, $input, \YangSheep\MCP\Security\YSCanonicalJson::hash( $input ), $ap_agent, $ap_adm );
		};
		$ap_try(
			'[7] 第五次審查：代核既有的待核准單時核准失敗（模擬）→ 回錯、記號拿掉、單留待核准；管理員親自核准後，升級成破壞性的重送照樣執行',
			static function () use ( $ap_rules, $ap_ctx, $ap_block, $ap_pending, $ap_rt_any, $ap_by_rule, $ap_status, $ap_call, $ap_calls, $ap_adm, $ap_ns ) {
				$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
				$ap_ctx();
				$pid = $ap_pending( 'esc-flag', 51 );
				if ( $pid <= 0 ) {
					return '前提：待核准單開不出來';
				}
				$f = $ap_block( "status = 'approved'" );
				add_filter( 'query', $f );
				try {
					$t = $ap_rt_any( 'esc-flag', 51 );
				} finally {
					remove_filter( 'query', $f );
				}
				$mid = [ is_wp_error( $t ), $ap_status( $pid ), $ap_by_rule( $pid ) ];
				if ( [ true, YSApprovalRepository::STATUS_PENDING, false ] !== $mid ) {
					return '核准失敗後（回錯、狀態、記號）：' . wp_json_encode( [ $mid, is_wp_error( $t ) ? $t->get_error_message() : $t ], JSON_UNESCAPED_UNICODE );
				}
				if ( ! YSApprovalRepository::approve( $pid, $ap_adm, 24 ) ) {
					return '管理員核准失敗';
				}
				$GLOBALS['ysmcp03_ap_flag'] = true;
				try {
					$n0 = $ap_calls( 'esc-flag' );
					$r  = $ap_call( $ap_ns . 'esc-flag', [ 'n' => 51, YSToolCatalog::APPROVAL_ARG => $pid ] );
				} finally {
					unset( $GLOBALS['ysmcp03_ap_flag'] );
				}
				$ok = ! $r['error'] && $n0 + 1 === $ap_calls( 'esc-flag' ) && YSApprovalRepository::STATUS_CONSUMED === $ap_status( $pid );
				return $ok ? true : '管理員親核後重送：' . wp_json_encode( [ $r, 'calls' => $ap_calls( 'esc-flag' ) - $n0, 'status' => $ap_status( $pid ) ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_try(
			'[7] 第五次審查：新開的代核單核准失敗（模擬）→ 回錯、記號拿掉、預覽的代核說明改回一般說明、單留待核准',
			static function () use ( $ap_rules, $ap_ctx, $ap_block, $ap_rt_any, $ap_by_rule, $ap_status, $ap_agent, $wpdb, $ap_atbl ) {
				$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
				$ap_ctx();
				$last = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(id), 0) FROM {$ap_atbl} WHERE agent_id = %d", $ap_agent ) ); // phpcs:ignore WordPress.DB
				$f    = $ap_block( "status = 'approved'" );
				add_filter( 'query', $f );
				try {
					$t = $ap_rt_any( 'destroy', 53 );
				} finally {
					remove_filter( 'query', $f );
				}
				$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$ap_atbl} WHERE agent_id = %d AND id > %d", $ap_agent, $last ) ) ); // phpcs:ignore WordPress.DB
				$row = 1 === count( $ids ) ? YSApprovalRepository::find( $ids[0] ) : null;
				$hp  = is_array( $row ) ? (string) $row['human_preview'] : '';
				$ok  = is_wp_error( $t ) && is_array( $row ) && YSApprovalRepository::STATUS_PENDING === $ap_status( $ids[0] ) && ! $ap_by_rule( $ids[0] )
					&& false === mb_strpos( $hp, '系統已代為核准' ) && false !== mb_strpos( $hp, '核准後會先備份資料庫' );
				return $ok ? true : wp_json_encode( [ is_wp_error( $t ) ? $t->get_error_code() : $t, $ids, is_array( $row ) ? $row['status'] : null, mb_substr( $hp, 0, 300 ) ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_try(
			'[7] 第五次審查：代核既有的待核准單時記號寫不進去（模擬）→ 不核准、不開新單、沒有執行，稽核標「依核准規則不用核准」',
			static function () use ( $ap_rules, $ap_ctx, $ap_block, $ap_pending, $ap_by_rule, $ap_status, $ap_calls, $ap_audit, $ap_agent, $ap_ns, $wpdb, $ap_atbl ) {
				$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'none' ] );
				$ap_ctx();
				$pid = $ap_pending( 'destroy', 52 );
				if ( $pid <= 0 ) {
					return '前提：待核准單開不出來';
				}
				$f = $ap_block( 'human_preview' );
				add_filter( 'query', $f );
				try {
					$m = new \ReflectionMethod( YSToolCaller::class, 'approval_gate' );
					$m->setAccessible( true );
					$n0 = $ap_calls( 'destroy' );
					$g  = $m->invoke( null, 1, wp_get_ability( $ap_ns . 'destroy' ), YSAbilityPolicy::RISK_DESTRUCTIVE, [ 'n' => 52 ], [ 'n' => 52 ], '', true );
				} finally {
					remove_filter( 'query', $f );
				}
				$more = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ap_atbl} WHERE agent_id = %d AND id > %d", $ap_agent, $pid ) ); // phpcs:ignore WordPress.DB
				$au   = $ap_audit( $ap_agent );
				$ok   = is_array( $g ) && $n0 === $ap_calls( 'destroy' ) && 0 === $more && YSApprovalRepository::STATUS_PENDING === $ap_status( $pid ) && ! $ap_by_rule( $pid )
					&& 'approval_create_failed' === ( $au['error_code'] ?? '' ) && 0 === mb_strpos( (string) ( $au['message'] ?? '' ), '依核准規則不用核准' );
				return $ok ? true : wp_json_encode( [ is_array( $g ) ? 'array' : $g, 'new' => $more, 'status' => $ap_status( $pid ), 'audit' => $au ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_rules( [ 'administrator' => 'self', 'subscriber' => 'admin' ] );
	}

	/* ═══════ 7. 執行前備份 ═══════ */
	$ap_try(
		'[7] 決策（純函式）：不用核准時，永遠要核准、依輸入算破壞性、寫入原始 HTML 照樣要核准；要先備份的改成系統代為核准；其他直接執行',
		static function () {
			$f    = [ YSApprovalRules::class, 'rule_outcome' ];
			$cases = [
				[ [ false, false, false, false, false ], 'approval' ],
				[ [ true, false, false, false, false ], 'direct' ],
				[ [ true, true, false, false, false ], 'approval' ],
				[ [ true, false, true, false, false ], 'approval' ],
				[ [ true, false, false, true, false ], 'approval' ],
				[ [ true, false, false, false, true ], 'backup' ],
				[ [ true, true, false, false, true ], 'approval' ],
				[ [ false, false, false, false, true ], 'approval' ],
			];
			foreach ( $cases as [ $args, $want ] ) {
				$got = call_user_func_array( $f, $args );
				if ( $want !== $got ) {
					return wp_json_encode( [ $args, $want, $got ] );
				}
			}
			return defined( YSPreBackup::class . '::NOTE_BY_RULE' ) && false !== mb_strpos( (string) constant( YSPreBackup::class . '::NOTE_BY_RULE' ), '依核准規則不用核准' ) ? true : '沒有 NOTE_BY_RULE';
		}
	);
	if ( ! class_exists( 'UpdraftPlus' ) || empty( $GLOBALS['updraftplus'] ) ) {
		$ap_skipped( '[7] 不用核准＋要先備份：系統代為核准、備份完成才執行', '站上沒有啟用 UpdraftPlus（110b 的備份流程同樣略過）' );
	} else {
		$ap_skipped( '[7] 不用核准＋要先備份：系統代為核准、備份完成才執行', '真的備份資料庫由 110b 的流程測；這裡只測決策' );
	}

	/* ═══════ 9. 升級遷移（資料表版本 10） ═══════ */
	$ap_mig   = '\YangSheep\MCP\Policy\YSBlocksyPublishMigration';
	$ap_pub   = 'ys-mcp/blocksy-changeset-publish';
	$ap_gs    = 'ys-mcp/greenshift-class-upsert';
	$ap_oth   = 'ys-mcp/posts-update';
	$ap_old   = '2000-01-01 00:00:00';
	$ap_gtbl  = YSTableMaker::table( 'grants' );
	$ap_mk    = static function ( string $suffix ) use ( $ap_tag, $ap_adm, &$ap_agents ): int {
		$made = YSAgentRepository::create( [ 'name' => $ap_tag . '-' . $suffix, 'user_id' => $ap_adm ], $ap_adm );
		if ( is_wp_error( $made ) ) {
			throw new \RuntimeException( '建立測試代理失敗：' . $made->get_error_message() );
		}
		$ap_agents[] = (int) $made[0];
		return (int) $made[0];
	};
	// 直接寫授權列（模擬版本 9 存下的資料：舊版發布一律被存成要核准）；updated_at 放舊時間，看得出有沒有被改。
	$ap_put  = static function ( int $agent, string $ability, string $mode ) use ( $wpdb, $ap_gtbl, $ap_old ): void {
		$wpdb->delete( $ap_gtbl, [ 'agent_id' => $agent, 'ability' => $ability ], [ '%d', '%s' ] ); // phpcs:ignore WordPress.DB
		$wpdb->insert( $ap_gtbl, [ 'agent_id' => $agent, 'resource_type' => 'ability', 'ability' => $ability, 'mode' => $mode, 'set_by' => 'self', 'created_at' => $ap_old, 'updated_at' => $ap_old ], [ '%d', '%s', '%s', '%s', '%s', '%s', '%s' ] ); // phpcs:ignore WordPress.DB
	};
	$ap_g    = static fn( int $agent, string $ability ): array => (array) $wpdb->get_row( $wpdb->prepare( "SELECT mode, set_by, updated_at FROM {$ap_gtbl} WHERE agent_id = %d AND ability = %s AND resource_type = 'ability'", $agent, $ability ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$ap_m1   = $ap_mk( 'mig1' );
	$ap_m2   = $ap_mk( 'mig2' );
	$ap_seed = static function () use ( $ap_put, $ap_m1, $ap_m2, $ap_pub, $ap_gs, $ap_oth ): void {
		$ap_put( $ap_m1, $ap_pub, 'approval' );
		$ap_put( $ap_m1, $ap_gs, 'approval' );
		$ap_put( $ap_m1, $ap_oth, 'approval' );
		$ap_put( $ap_m2, $ap_pub, 'auto' );
		$ap_put( $ap_m2, $ap_gs, 'approval' );
	};
	// 遷移後應有的樣子：m1 的發布變自動（updated_at 更新、set_by 不動）；m2 的發布本來就自動、整列不動；greenshift 與其他工具都不動。
	$ap_after = static function () use ( $ap_g, $ap_m1, $ap_m2, $ap_pub, $ap_gs, $ap_oth, $ap_old ) {
		$now = [
			'm1_pub' => $ap_g( $ap_m1, $ap_pub ),
			'm1_gs'  => $ap_g( $ap_m1, $ap_gs ),
			'm1_oth' => $ap_g( $ap_m1, $ap_oth ),
			'm2_pub' => $ap_g( $ap_m2, $ap_pub ),
			'm2_gs'  => $ap_g( $ap_m2, $ap_gs ),
		];
		$ok = 'auto' === ( $now['m1_pub']['mode'] ?? '' ) && 'self' === ( $now['m1_pub']['set_by'] ?? '' ) && $ap_old !== ( $now['m1_pub']['updated_at'] ?? $ap_old )
			&& [ 'mode' => 'auto', 'set_by' => 'self', 'updated_at' => $ap_old ] === $now['m2_pub']
			&& [ 'mode' => 'approval', 'set_by' => 'self', 'updated_at' => $ap_old ] === $now['m1_gs']
			&& [ 'mode' => 'approval', 'set_by' => 'self', 'updated_at' => $ap_old ] === $now['m1_oth']
			&& [ 'mode' => 'approval', 'set_by' => 'self', 'updated_at' => $ap_old ] === $now['m2_gs'];
		return $ok ? true : wp_json_encode( $now, JSON_UNESCAPED_UNICODE );
	};
	$ap_mig_audit = static fn(): array => (array) $wpdb->get_col( $wpdb->prepare( 'SELECT message FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE id > %d AND error_code = %s AND agent_id = 0', $ap_mig_mark, 'system_publish_default_auto' ) ); // phpcs:ignore WordPress.DB
	$ap_try(
		'[9] 遷移類別：只改 blocksy-changeset-publish、從資料表版本 10 以前升上來才跑（9、1 跑；10、11、空字串、非數字不跑）',
		static function () use ( $ap_mig, $ap_pub, $ap_mig_done ) {
			if ( ! class_exists( $ap_mig ) ) {
				return '沒有 YSBlocksyPublishMigration';
			}
			$ok = $ap_pub === $ap_mig::ABILITY && 10 === $ap_mig::SINCE && $ap_mig_done === $ap_mig::DONE_KEY && 'system_publish_default_auto' === $ap_mig::EVENT
				&& $ap_mig::applies( '9' ) && $ap_mig::applies( '1' ) && ! $ap_mig::applies( '10' ) && ! $ap_mig::applies( '11' ) && ! $ap_mig::applies( '' ) && ! $ap_mig::applies( 'x9' ) && ! $ap_mig::applies( '0' );
			return $ok ? true : '常數或 applies() 不對';
		}
	);
	$ap_seed();
	$ap_try(
		'[9] 版本 9 的授權列 → 遷移：要核准的發布變自動；已是自動的不動；greenshift-class-upsert 與其他工具不動',
		static function () use ( $ap_mig, $ap_m1, $ap_m2, $ap_after ) {
			$n = $ap_mig::convert( [ $ap_m1, $ap_m2 ] );
			if ( 1 !== $n ) {
				return '改了 ' . wp_json_encode( $n ) . ' 列（應該 1）';
			}
			return $ap_after();
		}
	);
	$ap_try(
		'[9] 冪等：再跑一次一列都不改，結果一樣',
		static function () use ( $ap_mig, $ap_m1, $ap_m2, $ap_after ) {
			$n = $ap_mig::convert( [ $ap_m1, $ap_m2 ] );
			return 0 === $n ? $ap_after() : '第二次改了 ' . wp_json_encode( $n ) . ' 列';
		}
	);
	// 整段升級（create_tables）：會改全站的發布授權列，站上有別人的連線把發布設成要核准就不跑。
	$ap_others = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ap_gtbl} WHERE resource_type = 'ability' AND ability = %s AND mode = 'approval' AND agent_id NOT IN (%d, %d)", $ap_pub, $ap_m1, $ap_m2 ) ); // phpcs:ignore WordPress.DB
	if ( $ap_others > 0 ) {
		$ap_skipped( '[9] 從版本 9 升級（create_tables）', "站上有 {$ap_others} 個別人的連線把發布設成要核准，整段升級會改到他們的授權" );
	} else {
		$ap_seed();
		$wpdb->delete( $ap_settings, [ 'setting_key' => $ap_mig_done ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		$ap_try(
			'[9] 從版本 9 升級（create_tables）：寫回版本 10、發布變自動、其他不動、記號寫入、稽核一筆系統紀錄「1.4.0：Blocksy 發布改為預設自動（依使用者要求）」',
			static function () use ( $ap_after, $ap_mig_audit, $ap_row, $ap_mig_done ) {
				if ( ! YSTableMaker::store_version( '9' ) ) {
					return '版本 9 寫不進去';
				}
				$ct = YSTableMaker::create_tables();
				if ( true !== $ct || YSTableMaker::DB_VERSION !== YSTableMaker::stored_version() ) {
					return 'create_tables=' . wp_json_encode( $ct ) . ' 版本=' . YSTableMaker::stored_version();
				}
				$state = $ap_after();
				if ( true !== $state ) {
					return $state;
				}
				$audit = $ap_mig_audit();
				if ( 1 !== count( $audit ) || false === mb_strpos( (string) $audit[0], '1.4.0：Blocksy 發布改為預設自動（依使用者要求）' ) || false === mb_strpos( (string) $audit[0], '1 個連線' ) ) {
					return '稽核：' . wp_json_encode( $audit, JSON_UNESCAPED_UNICODE );
				}
				return is_array( $ap_row( $ap_mig_done ) ) ? true : '沒有記號';
			}
		);
		$ap_try(
			'[9] 已跑過：記號在時再從版本 9 升一次不再改（之後有人改回要核准的保留）、稽核不重複；從 10 升或新裝都不跑',
			static function () use ( $ap_mig, $ap_put, $ap_g, $ap_m1, $ap_pub, $ap_mig_audit ) {
				$ap_put( $ap_m1, $ap_pub, 'approval' );
				YSTableMaker::store_version( '9' );
				$ct = YSTableMaker::create_tables();
				$r1 = $ap_mig::migrate( '10' );
				$r2 = $ap_mig::migrate( '' );
				$g  = $ap_g( $ap_m1, $ap_pub );
				$ok = true === $ct && true === $r1 && true === $r2 && 'approval' === ( $g['mode'] ?? '' ) && 1 === count( $ap_mig_audit() ) && YSTableMaker::DB_VERSION === YSTableMaker::stored_version();
				return $ok ? true : wp_json_encode( [ $ct, $r1, $r2, $g, count( $ap_mig_audit() ), YSTableMaker::stored_version() ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_try(
			'[9] 沒有記號、從版本 10 升（例：重新啟用）：不改授權，要核准的發布保留，並補寫記號（1.4.0 最後一審 M1）',
			static function () use ( $ap_mig, $ap_g, $ap_m1, $ap_pub, $ap_mig_done, $ap_settings, $wpdb ) {
				$wpdb->delete( $ap_settings, [ 'setting_key' => $ap_mig_done ], [ '%s' ] ); // phpcs:ignore WordPress.DB
				$ct = YSTableMaker::create_tables();
				$g  = $ap_g( $ap_m1, $ap_pub );
				return true === $ct && 'approval' === ( $g['mode'] ?? '' ) && $ap_mig::done() ? true : wp_json_encode( [ $ct, $g, $ap_mig::done() ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_try(
			'[9] 新裝 1.4.0 → 管理員改回要核准 → 降回 1.3.0（版本寫回 9）→ 再升：授權不被改回自動、不另寫稽核（1.4.0 最後一審 M1）',
			static function () use ( $ap_mig, $ap_put, $ap_g, $ap_m1, $ap_pub, $ap_mig_done, $ap_settings, $ap_mig_audit, $wpdb ) {
				$wpdb->delete( $ap_settings, [ 'setting_key' => $ap_mig_done ], [ '%s' ] ); // phpcs:ignore WordPress.DB
				$r0 = $ap_mig::migrate( '' );
				$d0 = $ap_mig::done();
				$ap_put( $ap_m1, $ap_pub, 'approval' );
				$before = count( $ap_mig_audit() );
				YSTableMaker::store_version( '9' );
				$ct = YSTableMaker::create_tables();
				$g  = $ap_g( $ap_m1, $ap_pub );
				$ok = true === $r0 && $d0 && true === $ct && 'approval' === ( $g['mode'] ?? '' ) && count( $ap_mig_audit() ) === $before && YSTableMaker::DB_VERSION === YSTableMaker::stored_version();
				return $ok ? true : wp_json_encode( [ $r0, $d0, $ct, $g, count( $ap_mig_audit() ) - $before, YSTableMaker::stored_version() ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_try(
			'[9] 中斷：改授權時程序中斷（模擬例外）→ 記號沒有寫、授權沒改；下次從版本 9 升照樣跑完、寫記號、稽核一筆',
			static function () use ( $ap_mig, $ap_put, $ap_g, $ap_m1, $ap_pub, $ap_mig_done, $ap_settings, $ap_mig_audit, $wpdb ) {
				$wpdb->delete( $ap_settings, [ 'setting_key' => $ap_mig_done ], [ '%s' ] ); // phpcs:ignore WordPress.DB
				$ap_put( $ap_m1, $ap_pub, 'approval' );
				$before = count( $ap_mig_audit() );
				$boom   = static function ( $q ) {
					if ( is_string( $q ) && 0 === strpos( ltrim( $q ), 'UPDATE' ) && false !== strpos( $q, 'ys-mcp/blocksy-changeset-publish' ) && false !== strpos( $q, "mode = 'approval'" ) ) {
						throw new \RuntimeException( 'ysmcp03 模擬中斷' );
					}
					return $q;
				};
				add_filter( 'query', $boom );
				$threw = false;
				try {
					$ap_mig::migrate( '9' );
				} catch ( \RuntimeException $e ) {
					$threw = true;
				} finally {
					remove_filter( 'query', $boom );
					$wpdb->suppress_errors( false );
				}
				$mid = [ $threw, $ap_mig::done(), (string) ( $ap_g( $ap_m1, $ap_pub )['mode'] ?? '' ) ];
				if ( [ true, false, 'approval' ] !== $mid ) {
					return '中斷後（拋出、記號、授權）：' . wp_json_encode( $mid );
				}
				$again = $ap_mig::migrate( '9' );
				$ok    = true === $again && $ap_mig::done() && 'auto' === ( $ap_g( $ap_m1, $ap_pub )['mode'] ?? '' ) && $before + 1 === count( $ap_mig_audit() );
				return $ok ? true : wp_json_encode( [ $again, $ap_mig::done(), $ap_g( $ap_m1, $ap_pub ), count( $ap_mig_audit() ) - $before ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_try(
			'[9] 記號寫不進去（模擬）：授權改好了照樣寫回版本 10、稽核一筆數字照實；之後管理員改回要核准，再跑升級（create_tables）不會又改掉、稽核不重複',
			static function () use ( $ap_mig, $ap_put, $ap_g, $ap_m1, $ap_pub, $ap_mig_done, $ap_settings, $ap_mig_audit, $wpdb ) {
				$wpdb->delete( $ap_settings, [ 'setting_key' => $ap_mig_done ], [ '%s' ] ); // phpcs:ignore WordPress.DB
				$ap_put( $ap_m1, $ap_pub, 'approval' );
				$before = count( $ap_mig_audit() );
				if ( ! YSTableMaker::store_version( '9' ) ) {
					return '版本 9 寫不進去';
				}
				// 只擋「已跑過」記號那一列的寫入（REPLACE INTO 設定表、鍵是記號）；版本號照常寫。
				$drop = static fn( $q ) => is_string( $q ) && 0 === strpos( ltrim( $q ), 'REPLACE INTO `' . $ap_settings . '`' ) && false !== strpos( $q, $ap_mig_done ) ? '' : $q;
				add_filter( 'query', $drop );
				try {
					$ct = YSTableMaker::create_tables();
				} finally {
					remove_filter( 'query', $drop );
				}
				$audit = $ap_mig_audit();
				$first = [ $ct, YSTableMaker::stored_version(), $ap_mig::done(), (string) ( $ap_g( $ap_m1, $ap_pub )['mode'] ?? '' ), count( $audit ) - $before ];
				if ( [ true, YSTableMaker::DB_VERSION, false, 'auto', 1 ] !== $first || false === mb_strpos( (string) end( $audit ), '1 個連線' ) ) {
					return '記號寫不進去那次（create_tables、版本、記號、授權、新稽核）：' . wp_json_encode( [ $first, end( $audit ) ], JSON_UNESCAPED_UNICODE );
				}
				$ap_put( $ap_m1, $ap_pub, 'approval' );
				$ct2 = YSTableMaker::create_tables();
				$ok  = true === $ct2 && 'approval' === ( $ap_g( $ap_m1, $ap_pub )['mode'] ?? '' ) && $before + 1 === count( $ap_mig_audit() );
				return $ok ? true : '之後再升級：' . wp_json_encode( [ $ct2, $ap_g( $ap_m1, $ap_pub ), count( $ap_mig_audit() ) - $before ], JSON_UNESCAPED_UNICODE );
			}
		);
		$ap_try(
			'[9] 稽核數字照實：這次一列都沒改、記號又寫不進去時不寫「沒有改任何授權」；這次沒改但第一次完成（記號寫成）時寫一筆',
			static function () use ( $ap_mig, $ap_put, $ap_m1, $ap_pub, $ap_mig_done, $ap_settings, $ap_mig_audit, $wpdb ) {
				$wpdb->delete( $ap_settings, [ 'setting_key' => $ap_mig_done ], [ '%s' ] ); // phpcs:ignore WordPress.DB
				$ap_put( $ap_m1, $ap_pub, 'auto' );
				$before = count( $ap_mig_audit() );
				$drop   = static fn( $q ) => is_string( $q ) && 0 === strpos( ltrim( $q ), 'REPLACE INTO `' . $ap_settings . '`' ) && false !== strpos( $q, $ap_mig_done ) ? '' : $q;
				add_filter( 'query', $drop );
				try {
					$r1 = $ap_mig::migrate( '9' );
				} finally {
					remove_filter( 'query', $drop );
				}
				$n1 = count( $ap_mig_audit() ) - $before;
				$r2 = $ap_mig::migrate( '9' );
				$a  = $ap_mig_audit();
				$ok = true === $r1 && 0 === $n1 && true === $r2 && $ap_mig::done() && $before + 1 === count( $a ) && false !== mb_strpos( (string) end( $a ), '沒有改任何授權' );
				return $ok ? true : wp_json_encode( [ $r1, $n1, $r2, $ap_mig::done(), count( $a ) - $before, end( $a ) ], JSON_UNESCAPED_UNICODE );
			}
		);
	}
} catch ( \Throwable $e ) {
	$ap_ok( '測具中斷：' . get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine(), false );
} finally {
	/* ═══════ 8. 清理 ═══════ */
	YSRequestContext::clear();
	wp_set_current_user( $ap_runner );
	remove_filter( 'ys_mcp_always_approval_abilities', $ap_always_filter );
	foreach ( $ap_agents as $ap_id ) {
		$ap_a = YSAgentRepository::find( (int) $ap_id );
		if ( is_array( $ap_a ) && 0 === strpos( (string) $ap_a['name'], $ap_tag ) ) {
			YSAgentRepository::revoke( (int) $ap_id );
			YSAgentRepository::delete( (int) $ap_id );
		}
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => (int) $ap_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => (int) $ap_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	foreach ( $ap_users as $ap_uid ) {
		$ap_u = get_userdata( (int) $ap_uid );
		if ( $ap_u && 0 === strpos( (string) $ap_u->user_login, $ap_tag ) ) {
			wp_delete_user( (int) $ap_uid );
		}
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'user_id' => (int) $ap_uid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	if ( function_exists( 'wp_unregister_ability' ) ) {
		foreach ( $ap_reg as $ap_n ) {
			if ( $ap_has( $ap_n ) ) {
				wp_unregister_ability( $ap_n );
			}
		}
	}
	unset( $GLOBALS['ysmcp03_ap_calls'], $GLOBALS['ysmcp03_ap_flag'] );
	// 遷移測項的系統稽核（agent_id 0，本輪新增、事件代碼對得上才刪）。
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE id > %d AND agent_id = 0 AND error_code = %s', $ap_mig_mark, 'system_publish_default_auto' ) ); // phpcs:ignore WordPress.DB
	// 設定：照原始列還原（逐列）。
	foreach ( $ap_orig as $ap_k => $ap_r ) {
		if ( is_array( $ap_r ) ) {
			$wpdb->replace( $ap_settings, $ap_r ); // phpcs:ignore WordPress.DB
		} else {
			$wpdb->delete( $ap_settings, [ 'setting_key' => $ap_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		}
	}
	YSSettings::flush_cache();
	YSAccessPolicy::flush();
	$ap_back = [];
	foreach ( $ap_keys as $ap_k ) {
		if ( $ap_row( $ap_k ) !== $ap_orig[ $ap_k ] ) {
			$ap_back[] = $ap_k;
		}
	}
	$ap_left_users  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $ap_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	$ap_left_agents = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'agents' ) . ' WHERE name LIKE %s', $wpdb->esc_like( 'ysmcp03-140ap' ) . '%' ) ); // phpcs:ignore WordPress.DB
	$ap_ids         = [] === $ap_agents ? [ 0 ] : array_map( 'intval', $ap_agents );
	$ap_in          = implode( ',', $ap_ids );
	$ap_left_appr   = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . " WHERE agent_id IN ({$ap_in})" ); // phpcs:ignore WordPress.DB
	$ap_left_audit  = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . " WHERE agent_id IN ({$ap_in})" ); // phpcs:ignore WordPress.DB
	$ap_left_grants = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'grants' ) . " WHERE agent_id IN ({$ap_in}) OR ability LIKE 'ysmcp03-ap/%'" ); // phpcs:ignore WordPress.DB
	$ap_left_audit += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE id > %d AND agent_id = 0 AND error_code = %s', $ap_mig_mark, 'system_publish_default_auto' ) ); // phpcs:ignore WordPress.DB
	$ap_left_reg    = array_values( array_filter( $ap_reg, $ap_has ) );
	$ap_ok(
		'[8] 清理：帳號、代理、授權、核准單、稽核（含遷移的系統紀錄）都刪掉，測試用 ability 取消註冊，設定照原始列還原（approval_rules、access_policy、updraft_pre_backup、_db_version、遷移記號）',
		0 === $ap_left_users && 0 === $ap_left_agents && 0 === $ap_left_appr && 0 === $ap_left_audit && 0 === $ap_left_grants && [] === $ap_left_reg && [] === $ap_back,
		$ap_json( [ 'users' => $ap_left_users, 'agents' => $ap_left_agents, 'approvals' => $ap_left_appr, 'audit' => $ap_left_audit, 'grants' => $ap_left_grants, 'abilities' => $ap_left_reg, 'settings' => $ap_back ] )
	);
	remove_filter( 'pre_http_request', $ap_http, 10 );
}

echo "\n合計：PASS {$ap_pass}、FAIL {$ap_fail}、SKIP {$ap_skip}\n";
exit( $ap_fail > 0 ? 1 : 0 );
