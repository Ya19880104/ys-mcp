<?php
/**
 * YS MCP 1.3.0 自我測試（線 b）：Rank Math 全站設定與模組。
 *
 * 用法（DEV，要裝並啟用 Rank Math）：wp eval-file <外掛目錄>/tests/selftest-130b.php --user=<管理員>
 *
 * 涵蓋（編號＝測項分組）：
 * 1 註冊：settings-get／settings-update／modules-list／module-toggle 有註冊，風險、永遠核准、驗證與預覽回呼、指引。
 * 2 讀取：分組清單；每一組都讀得到（說明、型別、目前值、hash）；文章類型與分類法依站上的類型展開；post_type／taxonomy／keys 篩選；
 *   模組沒開的組標 writable=false；靜態首頁時 homepage 有提醒。
 * 3 敏感鍵：先在 option 裡放假的 Facebook App Secret、Google Maps 金鑰、Search Console 連線資料，所有讀取輸出都不能出現；
 *   用這些鍵寫入一律拒絕；白名單裡沒有任何排除的鍵。
 * 4 驗證拒絕：每種型別各一條以上（bool、enum、text、robots、adv_robots、image、url、本站網址、url_lines、domain_lines、int、page、id_list、
 *   separator、verify、meta_tags、email、phone、geo、username、digits、slug、address、hours、phones、org_info），
 *   不認得的鍵、別組的鍵、空 settings、太多鍵、hash 過期、值沒變、模組沒開、沒有 WooCommerce、robots.txt 不能寫；robots.txt 內容檢查。
 * 5 權限：拿掉 rank_math_titles／general／sitemap、delete_users（超級管理員）、manage_options 時讀寫被擋。
 * 6 核准路徑（經 YSToolCaller，授權設自動）：settings-update 與 module-toggle 一律開核准單、預覽有「前 → 後」、核准前沒寫、核准後重送才寫、
 *   同一張單不能再用、驗證不過不開單；模組 llms-txt 開啟後 llms_txt 組可以寫、再關掉。
 * 7 寫入讀回：圖片（網址＋ID）與清掉、進階 robots 部分更新、文字照 Rank Math 規則整理、網址結構鍵排程重建網址規則、在地商家（地址、營業時間、
 *   電話、其他資訊、座標）與 KML 更新標記、網站地圖（數字存字串、排除 ID）、驗證碼取 content、其他社群網址存成多行、讀回不一致時還原。
 * 8 前台：首頁設成「最新文章」後改 homepage_title，DEV 首頁的 <title> 真的變；還原後 <title> 不再有測試字。
 * 9 模組：清單標示（內部、不可改、要 Pro）、不可改的模組拒絕、已是該狀態拒絕、要 Pro 的拒絕、不認得拒絕、instant-indexing 與關 sitemap 的預覽警示、
 *   link-counter 關再開（Rank Math 建資料表的流程）。
 *
 * 改過的東西（Rank Math 三個設定 option、模組清單、重建網址標記、KML 標記、首頁顯示方式、rewrite_rules、YS MCP 設定列）結束時全部還原並讀回比對。
 * 自建資料一律 ysmcp03- 前綴（文章、頁面、圖片、代理），結束時讀回名稱確認後刪除。對外 HTTP（本站以外）一律擋掉。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Guides\YSGuideRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\RankMath\YSRankMathModuleTools;
use YangSheep\MCP\Tools\RankMath\YSRankMathPack;
use YangSheep\MCP\Tools\RankMath\YSRankMathSettingsSchema;
use YangSheep\MCP\Tools\RankMath\YSRankMathSettingsTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;

global $wpdb;

$t_pass = 0;
$t_fail = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . mb_substr( $why, 0, 1500 ) ) . PHP_EOL;
};
$t_skipped = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo 'SKIP ' . $label . '（' . $why . "）\n";
};
$t_code = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() : ( is_array( $r ) ? 'array' : ( true === $r ? 'true' : (string) $r ) );
$t_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$t_msg  = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : ( is_array( $r ) ? mb_substr( (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE ), 0, 800 ) : (string) $r );

$t_admin = get_current_user_id();
if ( $t_admin <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
if ( ! defined( 'RANK_MATH_VERSION' ) ) {
	echo "FAIL 要先啟用 Rank Math\n";
	exit( 1 );
}

/* ───── 擋掉對外 HTTP（只放行本站） ───── */
$t_home_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
$t_blocked   = [];
$t_http      = static function ( $pre, $args, $url ) use ( $t_home_host, &$t_blocked ) {
	$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
	if ( '' !== $host && 0 === strcasecmp( $host, $t_home_host ) ) {
		return $pre;
	}
	$t_blocked[] = $host;
	return new WP_Error( 'ysmcp03_http_blocked', '測試擋掉對外請求：' . $host );
};
add_filter( 'pre_http_request', $t_http, 1, 3 );

/* ───── 快照（結束時還原並讀回比對） ───── */
$t_absent  = '__ysmcp03_absent__';
$t_watch   = [
	'rank-math-options-titles',
	'rank-math-options-general',
	'rank-math-options-sitemap',
	'rank_math_modules',
	'rank_math_flush_rewrite',
	'rank_math_local_seo_update',
	'show_on_front',
	'rewrite_rules',
];
$t_read    = static function ( string $name ) use ( $t_absent ) {
	wp_cache_delete( $name, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	return get_option( $name, $t_absent );
};
$t_put  = static function ( string $name, $value ) use ( $t_absent ): void {
	if ( $t_absent === $value ) {
		delete_option( $name );
	} else {
		update_option( $name, $value );
	}
};
$t_snap = [];
foreach ( $t_watch as $name ) {
	$t_snap[ $name ] = $t_read( $name );
}
$t_settings_table = YSTableMaker::table( 'settings' );
$t_ys_rows        = [];
foreach ( [ 'access_policy', 'updraft_pre_backup' ] as $key ) {
	$t_ys_rows[ $key ] = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t_settings_table} WHERE setting_key = %s", $key ), ARRAY_A ); // phpcs:ignore WordPress.DB
}

$t_tag    = 'ysmcp03-130b-' . strtolower( wp_generate_password( 6, false, false ) );
$t_posts  = [];
$t_atts   = [];
$t_agent  = 0;
$t_files  = [];
$t_deny   = [];
$t_capf   = static function ( $allcaps ) use ( &$t_deny ) {
	foreach ( $t_deny as $cap ) {
		$allcaps[ $cap ] = false;
	}
	return $allcaps;
};
add_filter( 'user_has_cap', $t_capf, 999 );

$t_hash = static fn( string $group ): string => (string) ( YSRankMathSettingsTools::get( [ 'group' => $group ] )['hash'] ?? '' );
$t_val  = static fn( string $group, array $settings ) => YSRankMathSettingsTools::validate(
	[
		'group'         => $group,
		'settings'      => $settings,
		'expected_hash' => $t_hash( $group ),
	]
);
$t_upd  = static fn( string $group, array $settings ) => YSRankMathSettingsTools::update(
	[
		'group'         => $group,
		'settings'      => $settings,
		'expected_hash' => $t_hash( $group ),
	]
);
$t_raw  = static fn( string $type ): array => YSRankMathSettingsSchema::raw( $type );

try {
	// 測試用的圖片、非圖片附件、頁面、文章。
	$t_up  = wp_upload_dir();
	$t_png = trailingslashit( $t_up['path'] ) . $t_tag . '-og.png';
	$im    = imagecreatetruecolor( 1200, 630 );
	imagefill( $im, 0, 0, imagecolorallocate( $im, 40, 90, 160 ) );
	imagepng( $im, $t_png );
	imagedestroy( $im );
	$t_files[] = $t_png;
	$t_img     = (int) wp_insert_attachment( [ 'post_title' => $t_tag . '-og', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], $t_png );
	require_once ABSPATH . 'wp-admin/includes/image.php';
	wp_update_attachment_metadata( $t_img, wp_generate_attachment_metadata( $t_img, $t_png ) );
	$t_atts[]  = $t_img;
	$t_txt     = trailingslashit( $t_up['path'] ) . $t_tag . '-doc.txt';
	file_put_contents( $t_txt, 'ysmcp03' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	$t_files[] = $t_txt;
	$t_doc     = (int) wp_insert_attachment( [ 'post_title' => $t_tag . '-doc', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ], $t_txt );
	$t_atts[]  = $t_doc;
	$t_page    = (int) wp_insert_post( [ 'post_title' => $t_tag . ' 關於我們', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => 'ysmcp03' ] );
	$t_posts[] = $t_page;
	$t_draft   = (int) wp_insert_post( [ 'post_title' => $t_tag . ' 草稿頁', 'post_status' => 'draft', 'post_type' => 'page', 'post_content' => 'ysmcp03' ] );
	$t_posts[] = $t_draft;
	$t_post    = (int) wp_insert_post( [ 'post_title' => $t_tag . ' 文章', 'post_status' => 'publish', 'post_type' => 'post', 'post_content' => 'ysmcp03' ] );
	$t_posts[] = $t_post;

	/* ───── 1 註冊 ───── */
	$t_names = [
		'settings-get'    => YSAbilityPolicy::RISK_READ,
		'settings-update' => YSAbilityPolicy::RISK_DESTRUCTIVE,
		'modules-list'    => YSAbilityPolicy::RISK_READ,
		'module-toggle'   => YSAbilityPolicy::RISK_DESTRUCTIVE,
	];
	foreach ( $t_names as $action => $risk ) {
		$ab = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'ys-mcp/rankmath-' . $action ) : null;
		$t_ok( '[1] ys-mcp/rankmath-' . $action . ' 有註冊、風險 ' . $risk, $ab instanceof WP_Ability && $risk === $ab->get_meta_item( 'ys_risk' ) );
		if ( $ab instanceof WP_Ability && YSAbilityPolicy::RISK_DESTRUCTIVE === $risk ) {
			$t_ok( '[1] ' . $action . '：永遠核准、有驗證與預覽回呼', true === $ab->get_meta_item( 'ys_always_approval' ) && YSAbilityPolicy::is_always_approval( $ab ) && is_callable( $ab->get_meta_item( 'ys_validate' ) ) && is_callable( $ab->get_meta_item( 'ys_preview' ) ) );
		}
	}
	$ab_list = wp_get_ability( 'ys-mcp/rankmath-modules-list' );
	$t_ok( '[1] 模組工具列出權限是 manage_options', $ab_list instanceof WP_Ability && 'manage_options' === $ab_list->get_meta_item( 'ys_capability' ) );
	$ab_upd = wp_get_ability( 'ys-mcp/rankmath-settings-update' );
	$ab_tog = wp_get_ability( 'ys-mcp/rankmath-module-toggle' );
	if ( $ab_upd instanceof WP_Ability && $ab_tog instanceof WP_Ability ) {
		$s1 = rest_validate_value_from_schema( [ 'group' => 'homepage', 'settings' => [ 'homepage_title' => 'x', 'homepage_robots' => [ 'index' ] ], 'expected_hash' => 'h' ], $ab_upd->get_input_schema() );
		$s2 = rest_validate_value_from_schema( [ 'group' => 'nope', 'settings' => [ 'a' => 1 ], 'expected_hash' => 'h' ], $ab_upd->get_input_schema() );
		$s3 = rest_validate_value_from_schema( [ 'group' => 'homepage', 'settings' => [], 'expected_hash' => 'h' ], $ab_upd->get_input_schema() );
		$s4 = rest_validate_value_from_schema( [ 'module' => 'llms-txt', 'enabled' => true, 'expected_hash' => 'h' ], $ab_tog->get_input_schema() );
		$s5 = rest_validate_value_from_schema( [ 'module' => 'Bad Slug', 'enabled' => 'yes', 'expected_hash' => 'h' ], $ab_tog->get_input_schema() );
		$t_ok( '[1] schema：合法輸入收、不認得的分組與空 settings 擋、模組代稱格式與 enabled 型別擋', true === $s1 && is_wp_error( $s2 ) && is_wp_error( $s3 ) && true === $s4 && is_wp_error( $s5 ), $t_json( [ $s1, $s4 ] ) );
	}
	$t_ok( '[1] 指引 rankmath-settings 有列出、讀得到', isset( YSGuideRepository::available()['rankmath-settings'] ) && false !== strpos( (string) YSGuideRepository::get( 'rankmath-settings' ), 'rankmath-settings-update' ) );
	$t_ok( '[1] 原有工具還在（post-seo-get、social-update）', null !== wp_get_ability( 'ys-mcp/rankmath-post-seo-get' ) && null !== wp_get_ability( 'ys-mcp/rankmath-social-update' ) );

	/* ───── 2 讀取 ───── */
	$idx    = YSRankMathSettingsTools::get( [] );
	$groups = array_keys( YSRankMathSettingsSchema::groups() );
	$t_ok( '[2] 不給 group：回全部 ' . count( $groups ) . ' 組，管理員每組都能讀', is_array( $idx ) && array_keys( $idx['groups'] ) === $groups && [] === array_filter( $idx['groups'], static fn( $g ) => true !== $g['readable'] ), $t_msg( $idx ) );
	$t_outputs = [ $t_json( $idx ) ];
	foreach ( $groups as $g ) {
		$r  = YSRankMathSettingsTools::get( [ 'group' => $g ] );
		$ok = is_array( $r ) && [] !== $r['settings'] && 1 === preg_match( '/^[a-f0-9]{32}$/', (string) $r['hash'] );
		if ( $ok ) {
			foreach ( $r['settings'] as $key => $info ) {
				if ( ! isset( $info['label'], $info['type'] ) || ! array_key_exists( 'value', $info ) || ! isset( YSRankMathSettingsTools::TYPE_HELP[ $info['type'] ], $r['types'][ $info['type'] ] ) ) {
					$ok = false;
				}
			}
		}
		$t_ok( '[2] group=' . $g . ' 讀得到（' . ( is_array( $r ) ? count( $r['settings'] ) : 0 ) . ' 個鍵，每個有說明、型別、值，hash 32 碼）', $ok, $t_msg( $r ) );
		$t_outputs[] = $t_json( $r );
	}
	$pt = YSRankMathSettingsTools::get( [ 'group' => 'post_types' ] );
	$missing = [];
	foreach ( array_keys( YSRankMathSettingsSchema::post_types() ) as $type ) {
		if ( ! isset( $pt['settings'][ 'pt_' . $type . '_title' ], $pt['settings'][ 'pt_' . $type . '_robots' ] ) ) {
			$missing[] = $type;
		}
	}
	$t_ok( '[2] post_types 依站上的文章類型展開（' . implode( '、', array_keys( YSRankMathSettingsSchema::post_types() ) ) . '）', [] === $missing && isset( $pt['settings']['pt_post_title'], $pt['settings']['pt_page_title'] ), implode( ',', $missing ) );
	$tx = YSRankMathSettingsTools::get( [ 'group' => 'taxonomies' ] );
	$t_ok( '[2] taxonomies 依站上的分類法展開（含 remove_category_snippet_data）', isset( $tx['settings']['tax_category_title'], $tx['settings']['tax_post_tag_robots'], $tx['settings']['remove_category_snippet_data'] ) );
	$only = YSRankMathSettingsTools::get( [ 'group' => 'post_types', 'post_type' => 'page' ] );
	$t_ok( '[2] post_type=page 只回 pt_page_ 開頭的鍵、hash 跟整組一樣', is_array( $only ) && [] === array_filter( array_keys( $only['settings'] ), static fn( $k ) => 0 !== strpos( $k, 'pt_page_' ) ) && $only['hash'] === $pt['hash'] );
	$t_ok( '[2] 不認得的文章類型拒絕', 'ys_mcp_rm_set_unknown_type' === $t_code( YSRankMathSettingsTools::get( [ 'group' => 'post_types', 'post_type' => 'ysmcp03-no-type' ] ) ) );
	$kf = YSRankMathSettingsTools::get( [ 'group' => 'general_meta', 'keys' => [ 'title_separator', 'nope' ] ] );
	$t_ok( '[2] keys 篩選只回要的鍵', is_array( $kf ) && [ 'title_separator' ] === array_keys( $kf['settings'] ) );
	$t_ok( '[2] 不認得的分組拒絕', 'ys_mcp_rm_set_unknown_group' === $t_code( YSRankMathSettingsTools::get( [ 'group' => 'nope' ] ) ) );
	$titles_raw = $t_raw( 'titles' );
	$gm         = YSRankMathSettingsTools::get( [ 'group' => 'general_meta' ] );
	$t_ok( '[2] 值跟 option 一致（title_separator）', isset( $titles_raw['title_separator'] ) ? $gm['settings']['title_separator']['value'] === (string) $titles_raw['title_separator'] : null === $gm['settings']['title_separator']['value'] || '-' === $gm['settings']['title_separator']['value'] );
	if ( YSRankMathPack::module_active( 'llms-txt' ) ) {
		$t_skipped( '[2] 模組沒開的組（llms_txt）標 writable=false', 'llms-txt 模組在這個站已經開著' );
	} else {
		$ll = YSRankMathSettingsTools::get( [ 'group' => 'llms_txt' ] );
		$t_ok( '[2] 模組沒開的組（llms_txt）讀得到但 writable=false、有 module_off 提醒', is_array( $ll ) && false === $ll['writable'] && false === $ll['module']['active'] && false !== strpos( implode( "\n", $ll['warnings'] ), 'module_off' ) );
	}
	if ( 'page' === get_option( 'show_on_front' ) ) {
		$hp = YSRankMathSettingsTools::get( [ 'group' => 'homepage' ] );
		$t_ok( '[2] 靜態首頁：homepage 組有 static_front_page 提醒', false !== strpos( implode( "\n", $hp['warnings'] ), 'static_front_page' ) );
	} else {
		$t_skipped( '[2] 靜態首頁提醒', '這個站的首頁是最新文章' );
	}

	/* ───── 3 敏感鍵 ───── */
	$t_secret_titles = $t_raw( 'titles' );
	$t_secret_titles['facebook_secret'] = 'ysmcp03-secret-fb-7Q2';
	$t_secret_titles['maps_api_key']    = 'ysmcp03-secret-maps-7Q2';
	update_option( 'rank-math-options-titles', $t_secret_titles );
	$t_secret_general                  = $t_raw( 'general' );
	$t_secret_general['searchConsole'] = [ 'token' => 'ysmcp03-secret-console-7Q2' ];
	$t_secret_general['console_profile'] = 'ysmcp03-secret-profile-7Q2';
	update_option( 'rank-math-options-general', $t_secret_general );
	$dump = [ $t_json( YSRankMathSettingsTools::get( [] ) ) ];
	foreach ( $groups as $g ) {
		$dump[] = $t_json( YSRankMathSettingsTools::get( [ 'group' => $g ] ) );
	}
	$dump[] = $t_json( YSRankMathModuleTools::list_modules() );
	$all    = implode( "\n", array_merge( $dump, $t_outputs ) );
	$t_ok( '[3] 放進 option 的假金鑰（Facebook App Secret、Maps 金鑰、Search Console）不出現在任何讀取輸出', false === strpos( $all, 'ysmcp03-secret' ) );
	$t_ok( '[3] 讀取輸出沒有 facebook_secret、maps_api_key、searchConsole、console_profile 這些鍵', 1 !== preg_match( '/"(facebook_secret|maps_api_key|searchConsole|console_profile|indexnow_api_key|usage_tracking)"/', $all ) );
	$ii  = get_option( 'rank-math-options-instant-indexing' );
	$key = is_array( $ii ) && is_string( $ii['indexnow_api_key'] ?? null ) ? $ii['indexnow_api_key'] : '';
	if ( '' !== $key ) {
		$t_ok( '[3] 站上真的 IndexNow 金鑰不出現在輸出', false === strpos( $all, $key ) );
	} else {
		$t_skipped( '[3] 站上真的 IndexNow 金鑰不出現', '這個站沒有 IndexNow 金鑰' );
	}
	$leak = [];
	foreach ( $groups as $g ) {
		foreach ( array_keys( YSRankMathSettingsSchema::keys( $g ) ) as $k ) {
			if ( '' !== YSRankMathSettingsSchema::excluded_reason( $k ) ) {
				$leak[] = $k;
			}
		}
	}
	$t_ok( '[3] 白名單裡沒有任何排除的鍵', [] === $leak, implode( ',', $leak ) );
	$t_ok( '[3] 寫 facebook_secret 拒絕', 'ys_mcp_rm_set_excluded_key' === $t_code( $t_val( 'social', [ 'facebook_secret' => 'x' ] ) ) );
	$t_ok( '[3] 寫 maps_api_key 拒絕', 'ys_mcp_rm_set_excluded_key' === $t_code( $t_val( 'local_seo', [ 'maps_api_key' => 'x' ] ) ) || 'ys_mcp_rm_set_not_writable' === $t_code( $t_val( 'local_seo', [ 'maps_api_key' => 'x' ] ) ) );
	$t_ok( '[3] 寫 usage_tracking、content_ai_country、htaccess_content 拒絕', 'ys_mcp_rm_set_excluded_key' === $t_code( $t_val( 'others', [ 'usage_tracking' => true ] ) ) && 'ys_mcp_rm_set_excluded_key' === $t_code( $t_val( 'others', [ 'content_ai_country' => 'all' ] ) ) && 'ys_mcp_rm_set_excluded_key' === $t_code( $t_val( 'others', [ 'htaccess_content' => 'x' ] ) ) );
	// 拿掉假金鑰（結束時另外整個還原）。
	$t_put( 'rank-math-options-titles', $t_snap['rank-math-options-titles'] );
	$t_put( 'rank-math-options-general', $t_snap['rank-math-options-general'] );
	$t_ok( '[3] 假金鑰已拿掉（titles、general 回到測前）', $t_read( 'rank-math-options-titles' ) === $t_snap['rank-math-options-titles'] && $t_read( 'rank-math-options-general' ) === $t_snap['rank-math-options-general'] );

	/* ───── 4 驗證拒絕 ───── */
	$bad = [
		[ 'general_meta', [ 'capitalize_titles' => 'yes' ], 'ys_mcp_rm_set_bad_value', 'bool 給字串' ],
		[ 'general_meta', [ 'twitter_card_type' => 'big' ], 'ys_mcp_rm_set_bad_value', 'enum 不在選項' ],
		[ 'general_meta', [ 'robots_global' => [ 'index', 'noindex' ] ], 'ys_mcp_rm_set_bad_value', 'robots 同時 index、noindex' ],
		[ 'general_meta', [ 'robots_global' => [ 'nofollowx' ] ], 'ys_mcp_rm_set_bad_value', 'robots 不認得的值' ],
		[ 'general_meta', [ 'robots_global' => 'index' ], 'ys_mcp_rm_set_bad_value', 'robots 給字串' ],
		[ 'general_meta', [ 'advanced_robots_global' => [ 'max-snippet' => 'abc' ] ], 'ys_mcp_rm_set_bad_value', 'adv_robots 數字給字串' ],
		[ 'general_meta', [ 'advanced_robots_global' => [ 'foo' => 1 ] ], 'ys_mcp_rm_set_bad_value', 'adv_robots 不認得的子鍵' ],
		[ 'general_meta', [ 'advanced_robots_global' => [ 'max-image-preview' => 'huge' ] ], 'ys_mcp_rm_set_bad_value', 'adv_robots 圖片大小不在選項' ],
		[ 'general_meta', [ 'open_graph_image' => $t_doc ], 'ys_mcp_rm_set_bad_media', 'image 給非圖片附件' ],
		[ 'general_meta', [ 'open_graph_image' => 999999999 ], 'ys_mcp_rm_set_bad_media', 'image 不存在的 ID' ],
		[ 'general_meta', [ 'open_graph_image' => 'https://example.com/a.png' ], 'ys_mcp_rm_set_bad_value', 'image 給網址' ],
		[ 'general_meta', [ 'title_separator' => '%%' ], 'ys_mcp_rm_set_bad_value', 'separator 有 %' ],
		[ 'general_meta', [ 'title_separator' => 'abcd' ], 'ys_mcp_rm_set_bad_value', 'separator 太長' ],
		[ 'homepage', [ 'homepage_title' => 123 ], 'ys_mcp_rm_set_bad_value', 'text 給數字' ],
		[ 'homepage', [ 'homepage_title' => str_repeat( '字', 121 ) ], 'ys_mcp_rm_set_bad_value', 'text 超過上限' ],
		[ 'homepage', [ 'homepage_description' => "a\x01b" ], 'ys_mcp_rm_set_bad_value', 'text 有控制字元' ],
		[ 'archives', [ 'url_author_base' => 'a b/c' ], 'ys_mcp_rm_set_bad_value', 'slug 有空白與斜線' ],
		[ 'archives', [ 'url_author_base' => '' ], 'ys_mcp_rm_set_bad_value', 'slug 空的' ],
		[ 'knowledge_graph', [ 'url' => 'ftp://example.com/' ], 'ys_mcp_rm_set_bad_url', 'url 不是 http(s)' ],
		[ 'knowledge_graph', [ 'url' => 'not a url' ], 'ys_mcp_rm_set_bad_url', 'url 不是網址' ],
		[ 'social', [ 'social_url_facebook' => 'https://www.facebook.com/a%20b' ], 'ys_mcp_rm_set_bad_value', 'url 有 %20（Rank Math 存檔會吃掉）' ],
		[ 'breadcrumbs', [ 'breadcrumbs_home_link' => 'https://example.com/' ], 'ys_mcp_rm_set_offsite', '本站網址給外站' ],
		[ 'links', [ 'attachment_redirect_default' => 'https://example.com/x' ], 'ys_mcp_rm_set_offsite', '附件轉址給外站' ],
		[ 'links', [ 'nofollow_domains' => [ 'not a domain!' ] ], 'ys_mcp_rm_set_bad_value', 'domain_lines 不是網域' ],
		[ 'social', [ 'social_additional_profiles' => [ 'notaurl' ] ], 'ys_mcp_rm_set_bad_url', 'url_lines 不是網址' ],
		[ 'social', [ 'facebook_app_id' => 'abc' ], 'ys_mcp_rm_set_bad_value', 'digits 不是數字' ],
		[ 'social', [ 'twitter_author_names' => 'https://x.com/foo' ], 'ys_mcp_rm_set_bad_value', 'username 給網址' ],
		[ 'webmaster', [ 'google_verify' => '<meta name="google-site-verification">' ], 'ys_mcp_rm_set_bad_value', 'verify 的 <meta> 沒有 content' ],
		[ 'webmaster', [ 'google_verify' => 'abc def!' ], 'ys_mcp_rm_set_bad_value', 'verify 有空白與符號' ],
		[ 'webmaster', [ 'custom_webmaster_tags' => '<script>alert(1)</script>' ], 'ys_mcp_rm_set_bad_value', 'meta_tags 不是 <meta>' ],
		[ 'sitemap', [ 'items_per_page' => 0 ], 'ys_mcp_rm_set_bad_value', 'int 低於下限' ],
		[ 'sitemap', [ 'items_per_page' => 60000 ], 'ys_mcp_rm_set_bad_value', 'int 超過上限' ],
		[ 'sitemap', [ 'items_per_page' => '200' ], 'ys_mcp_rm_set_bad_value', 'int 給字串' ],
		[ 'sitemap', [ 'exclude_posts' => [ -1 ] ], 'ys_mcp_rm_set_bad_value', 'id_list 負數' ],
		[ 'sitemap', [ 'exclude_posts' => [ 999999999 ] ], 'ys_mcp_rm_set_bad_value', 'id_list 不存在的文章' ],
		[ 'sitemap', [ 'exclude_roles' => [ 'ysmcp03-no-role' ] ], 'ys_mcp_rm_set_bad_value', 'list 不在選項' ],
		[ 'sitemap', [ 'html_sitemap_page' => $t_draft ], 'ys_mcp_rm_set_bad_value', 'page 給草稿頁' ],
		[ 'sitemap', [ 'html_sitemap_sort' => 'random' ], 'ys_mcp_rm_set_bad_value', 'enum 排序不在選項' ],
	];
	if ( YSRankMathPack::module_active( 'local-seo' ) ) {
		$bad = array_merge(
			$bad,
			[
				[ 'local_seo', [ 'email' => 'x@' ], 'ys_mcp_rm_set_bad_value', 'email 不是 Email' ],
				[ 'local_seo', [ 'phone' => 'abc' ], 'ys_mcp_rm_set_bad_value', 'phone 不是電話' ],
				[ 'local_seo', [ 'geo' => '200, 10' ], 'ys_mcp_rm_set_bad_value', 'geo 緯度超出範圍' ],
				[ 'local_seo', [ 'local_address' => [ 'a' ] ], 'ys_mcp_rm_set_bad_value', 'address 給陣列' ],
				[ 'local_seo', [ 'local_address' => [ 'foo' => 'x' ] ], 'ys_mcp_rm_set_bad_value', 'address 不認得的欄位' ],
				[ 'local_seo', [ 'opening_hours' => [ [ 'day' => 'Funday', 'time' => '09:00-17:00' ] ] ], 'ys_mcp_rm_set_bad_value', 'hours 不認得的星期' ],
				[ 'local_seo', [ 'opening_hours' => [ [ 'day' => 'Monday', 'time' => '9-5' ] ] ], 'ys_mcp_rm_set_bad_value', 'hours 時間格式' ],
				[ 'local_seo', [ 'phone_numbers' => [ [ 'type' => 'ysmcp03', 'number' => '0212345678' ] ] ], 'ys_mcp_rm_set_bad_value', 'phones 不認得的類型' ],
				[ 'local_seo', [ 'additional_info' => [ [ 'type' => 'legalName', 'value' => '' ] ] ], 'ys_mcp_rm_set_bad_value', 'org_info 值是空的' ],
				[ 'local_seo', [ 'local_seo_about_page' => 999999999 ], 'ys_mcp_rm_set_bad_value', 'page 不存在' ],
				[ 'local_seo', [ 'local_business_type' => 'ysmcp03NotAType' ], 'ys_mcp_rm_set_bad_value', 'enum 商家類型不在選項' ],
			]
		);
	} else {
		$t_skipped( '[4] local_seo 各型別拒絕', 'local-seo 模組沒開' );
	}
	foreach ( $bad as [ $group, $settings, $want, $label ] ) {
		$block = YSRankMathSettingsTools::write_block( $group );
		if ( '' !== $block ) {
			$t_skipped( '[4] ' . $label . '（' . $group . '）', mb_substr( $block, 0, 40 ) );
			continue;
		}
		$r = $t_val( $group, $settings );
		$t_ok( '[4] ' . $label . '（' . $group . '.' . (string) array_key_first( $settings ) . '）→ ' . $want, $want === $t_code( $r ), $t_msg( $r ) );
	}
	$t_ok( '[4] 合法的值驗證通過（bool、robots、adv_robots、image、enum）', true === $t_val( 'general_meta', [ 'capitalize_titles' => ! YSRankMathSettingsSchema::to_bool( $titles_raw['capitalize_titles'] ?? false ), 'robots_global' => [ 'index' ], 'advanced_robots_global' => [ 'max-snippet' => 120 ], 'open_graph_image' => $t_img, 'twitter_card_type' => 'summary_card' ] ), $t_msg( $t_val( 'general_meta', [ 'open_graph_image' => $t_img ] ) ) );
	$t_ok( '[4] 不認得的鍵拒絕', 'ys_mcp_rm_set_unknown_key' === $t_code( $t_val( 'general_meta', [ 'ysmcp03_nope' => 1 ] ) ) );
	$wg = $t_val( 'general_meta', [ 'homepage_title' => 'x' ] );
	$t_ok( '[4] 別組的鍵拒絕並說在哪一組', 'ys_mcp_rm_set_wrong_group' === $t_code( $wg ) && false !== strpos( $wg->get_error_message(), 'homepage' ) );
	$t_ok( '[4] 空的 settings 拒絕', 'ys_mcp_rm_set_nothing' === $t_code( $t_val( 'general_meta', [] ) ) );
	$t_ok( '[4] 超過 40 個鍵拒絕', 'ys_mcp_rm_set_too_many' === $t_code( $t_val( 'general_meta', array_fill_keys( array_map( static fn( $i ) => 'k' . $i, range( 1, 41 ) ), true ) ) ) );
	$t_ok( '[4] hash 過期拒絕', 'ys_mcp_rm_content_changed' === $t_code( YSRankMathSettingsTools::validate( [ 'group' => 'general_meta', 'settings' => [ 'capitalize_titles' => true ], 'expected_hash' => str_repeat( '0', 32 ) ] ) ) );
	$cur_sep = (string) ( $gm['settings']['title_separator']['value'] ?? '-' );
	if ( array_key_exists( 'title_separator', $titles_raw ) ) {
		$t_ok( '[4] 值跟目前一樣拒絕（nothing）', 'ys_mcp_rm_set_nothing' === $t_code( $t_val( 'general_meta', [ 'title_separator' => $cur_sep ] ) ) );
	} else {
		$t_skipped( '[4] 值跟目前一樣拒絕', 'title_separator 沒存過' );
	}
	$t_ok( '[4] 不認得的分組拒絕', 'ys_mcp_rm_set_unknown_group' === $t_code( YSRankMathSettingsTools::validate( [ 'group' => 'nope', 'settings' => [ 'a' => 1 ], 'expected_hash' => 'x' ] ) ) );
	if ( ! YSRankMathPack::module_active( 'llms-txt' ) ) {
		$t_ok( '[4] 模組沒開的組（llms_txt）寫入拒絕', 'ys_mcp_rm_set_not_writable' === $t_code( $t_val( 'llms_txt', [ 'llms_limit' => 10 ] ) ) );
	}
	if ( ! class_exists( 'WooCommerce' ) ) {
		$t_ok( '[4] 沒有 WooCommerce 時 woocommerce 組寫入拒絕', 'ys_mcp_rm_set_not_writable' === $t_code( $t_val( 'woocommerce', [ 'wc_remove_generator' => true ] ) ) );
	}
	$rb = YSRankMathSettingsTools::write_block( 'robots_txt' );
	if ( '' !== $rb ) {
		$rr = $t_val( 'robots_txt', [ 'robots_txt_content' => "User-agent: *\nDisallow: /ysmcp03/" ] );
		$t_ok( '[4] robots.txt 這個站不能寫（' . mb_substr( $rb, 0, 30 ) . '…）→ not_writable，get 也標 writable=false', 'ys_mcp_rm_set_not_writable' === $t_code( $rr ) && false === YSRankMathSettingsTools::get( [ 'group' => 'robots_txt' ] )['writable'] );
	} else {
		$t_ok( '[4] robots.txt 內容格式錯拒絕', 'ys_mcp_rm_set_bad_value' === $t_code( $t_val( 'robots_txt', [ 'robots_txt_content' => 'garbage line' ] ) ) );
	}
	$v = YSRankMathSettingsTools::validate_robots_txt( "# ok\nUser-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n\nSitemap: " . home_url( '/sitemap_index.xml' ) );
	$t_ok( '[4] robots.txt 檢查：正常內容沒有錯誤、沒有警告', [] === $v['errors'] && [] === $v['warnings'], $t_json( $v ) );
	$cases = [
		'garbage line'                         => '格式不對',
		"User-agent: *\nSitemap: /sitemap.xml" => 'Sitemap',
		"User-agent: *\n<script>x</script>"    => 'HTML',
		"User-agent: *\nCrawl-delay: soon"     => 'Crawl-delay',
		"User-agent: *\nDisallow: /\x01"       => '控制字元',
		str_repeat( 'a', 20001 )               => '位元組',
	];
	foreach ( $cases as $text => $want ) {
		$v = YSRankMathSettingsTools::validate_robots_txt( $text );
		$t_ok( '[4] robots.txt 檢查拒絕：' . $want, false !== strpos( implode( '；', $v['errors'] ), $want ), $t_json( $v ) );
	}
	$v = YSRankMathSettingsTools::validate_robots_txt( "User-agent: *\nDisallow: /" );
	$t_ok( '[4] robots.txt 檢查：User-agent: * 加 Disallow: / 有 block_all 警告', [] === $v['errors'] && false !== strpos( implode( "\n", $v['warnings'] ), 'block_all' ) );
	foreach ( [ '/*', '*', '/ # 全部' ] as $t_blk ) {
		$v = YSRankMathSettingsTools::validate_robots_txt( "User-agent: *\nDisallow: " . $t_blk );
		$t_ok( '[4] robots.txt 檢查：Disallow: ' . $t_blk . ' 也有 block_all 警告', false !== strpos( implode( "\n", $v['warnings'] ), 'block_all' ) );
	}
	$v = YSRankMathSettingsTools::validate_robots_txt( "User-agent: *\nDisallow: /wp-admin/" );
	$t_ok( '[4] robots.txt 檢查：只擋 /wp-admin/ 沒有 block_all', false === strpos( implode( "\n", $v['warnings'] ), 'block_all' ) );	$v = YSRankMathSettingsTools::validate_robots_txt( "Disallow: /x/\nFoo-bar: 1" );
	$t_ok( '[4] robots.txt 檢查：沒有 User-agent、不認得的欄位有警告', [] === $v['errors'] && false !== strpos( implode( "\n", $v['warnings'] ), 'robots_no_agent' ) && false !== strpos( implode( "\n", $v['warnings'] ), 'robots_unknown_field' ) );

	/* ───── 5 權限 ───── */
	$t_deny = [ 'rank_math_titles' ];
	$t_ok( '[5] 沒有 rank_math_titles：讀、改 titles 組被擋', 'ys_mcp_forbidden' === $t_code( YSRankMathSettingsTools::can_read( [ 'group' => 'homepage' ] ) ) && 'ys_mcp_forbidden' === $t_code( YSRankMathSettingsTools::can_update( [ 'group' => 'post_types' ] ) ) );
	$t_ok( '[5] 沒有 rank_math_titles：general、sitemap 組照常', true === YSRankMathSettingsTools::can_read( [ 'group' => 'breadcrumbs' ] ) && true === YSRankMathSettingsTools::can_update( [ 'group' => 'sitemap' ] ) );
	$t_deny = [ 'rank_math_general' ];
	$t_ok( '[5] 沒有 rank_math_general：breadcrumbs、robots_txt 被擋', 'ys_mcp_forbidden' === $t_code( YSRankMathSettingsTools::can_update( [ 'group' => 'breadcrumbs' ] ) ) && 'ys_mcp_forbidden' === $t_code( YSRankMathSettingsTools::can_read( [ 'group' => 'robots_txt' ] ) ) );
	$t_deny = [ 'rank_math_sitemap' ];
	$t_ok( '[5] 沒有 rank_math_sitemap：sitemap 組被擋', 'ys_mcp_forbidden' === $t_code( YSRankMathSettingsTools::can_update( [ 'group' => 'sitemap' ] ) ) );
	$t_deny = [ 'rank_math_titles', 'rank_math_general', 'rank_math_sitemap' ];
	$t_ok( '[5] 三個都沒有：分組清單也被擋', 'ys_mcp_forbidden' === $t_code( YSRankMathSettingsTools::can_read( [] ) ) );
	if ( is_multisite() ) {
		$t_skipped( '[5] robots.txt 要超級管理員', '多站台另外判斷' );
	} else {
		$t_deny = [ 'delete_users' ];
		$t_ok( '[5] 不是超級管理員：robots_txt 讀寫被擋，breadcrumbs 照常', 'ys_mcp_forbidden' === $t_code( YSRankMathSettingsTools::can_read( [ 'group' => 'robots_txt' ] ) ) && true === YSRankMathSettingsTools::can_read( [ 'group' => 'breadcrumbs' ] ) );
	}
	$t_deny = [ 'manage_options' ];
	$t_ok( '[5] 沒有 manage_options：模組清單與開關被擋', 'ys_mcp_forbidden' === $t_code( YSRankMathModuleTools::can_manage() ) );
	$t_deny = [];
	$t_ok( '[5] 權限還原後讀得到', true === YSRankMathSettingsTools::can_read( [ 'group' => 'homepage' ] ) && true === YSRankMathModuleTools::can_manage() );

	/* ───── 6 核准路徑（YSToolCaller） ───── */
	$tools = [ 'ys-mcp/rankmath-settings-get', 'ys-mcp/rankmath-settings-update', 'ys-mcp/rankmath-modules-list', 'ys-mcp/rankmath-module-toggle' ];
	YSSettings::set( 'updraft_pre_backup', 0 );
	YSSettings::flush_cache();
	foreach ( $tools as $tool ) {
		if ( ! YSAccessPolicy::covers( $t_admin, $tool ) ) {
			YSAccessPolicy::save( array_merge_recursive( YSAccessPolicy::policy(), [ 'users' => [ $t_admin => [ 'presets' => [ 'all' ], 'tools' => [] ] ] ] ) );
			break;
		}
	}
	$made = YSAgentRepository::create( [ 'name' => 'ysmcp03-130b-agent', 'user_id' => $t_admin ], $t_admin );
	if ( is_wp_error( $made ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $made->get_error_message() );
	}
	$t_agent = (int) $made[0];
	YSGrantRepository::replace( $t_agent, array_fill_keys( $tools, 'auto' ) );
	YSRequestContext::set( YSAgentRepository::find( $t_agent ), '127.0.0.1' );
	$t_call = static function ( int $rpc, string $tool, array $args ): array {
		$res  = YSToolCaller::call( $rpc, [ 'name' => 'ys-mcp__rankmath-' . $tool, 'arguments' => $args ] );
		$r    = (array) ( $res['result'] ?? [] );
		$data = is_array( $r['structuredContent'] ?? null ) ? $r['structuredContent'] : null;
		return [
			'error' => true === ( $r['isError'] ?? null ) || isset( $res['error'] ),
			'text'  => (string) ( $r['content'][0]['text'] ?? ( $res['error']['message'] ?? '' ) ),
			'code'  => is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '',
			'data'  => $data,
		];
	};
	$count_appr = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $t_agent ) ); // phpcs:ignore WordPress.DB

	$g1 = $t_call( 6001, 'settings-get', [ 'group' => 'general_meta' ] );
	$t_ok( '[6] settings-get 經 MCP 呼叫讀得到（授權自動、不用核准）', ! $g1['error'] && isset( $g1['data']['hash'], $g1['data']['settings']['capitalize_titles'] ), $g1['text'] );
	$before_cap = $t_raw( 'titles' )['capitalize_titles'] ?? null;
	$want_cap   = ! YSRankMathSettingsSchema::to_bool( $before_cap ?? false );
	$args       = [
		'group'         => 'general_meta',
		'settings'      => [ 'capitalize_titles' => $want_cap ],
		'expected_hash' => (string) ( $g1['data']['hash'] ?? '' ),
	];
	$n0 = $count_appr();
	$bh = $t_call( 6002, 'settings-update', [ 'expected_hash' => str_repeat( 'a', 32 ) ] + $args );
	$t_ok( '[6] hash 不對：驗證不過、直接回錯、不開核准單', $bh['error'] && 'ys_mcp_rm_content_changed' === $bh['code'] && $n0 === $count_appr(), $bh['text'] );
	$u1  = $t_call( 6003, 'settings-update', $args );
	$aid = (int) ( $u1['data']['approval_id'] ?? 0 );
	$row = $aid > 0 ? YSApprovalRepository::find( $aid ) : null;
	$t_ok( '[6] settings-update 授權自動也開核准單（approval_required）', $u1['error'] && 'approval_required' === $u1['code'] && is_array( $row ) && YSApprovalRepository::STATUS_PENDING === $row['status'], $u1['text'] );
	$hp   = is_array( $row ) ? (string) ( $row['human_preview'] ?? '' ) : '';
	$hpv  = json_decode( $hp, true );
	$hrow = [];
	foreach ( (array) ( $hpv['rows'] ?? [] ) as $x ) {
		if ( is_array( $x ) ) {
			$hrow[ (string) ( $x['label'] ?? '' ) ] = (string) ( $x['value'] ?? '' );
		}
	}
	$t_ok( '[6] 核准單預覽列出 capitalize_titles 的「前 → 後」', ( $want_cap ? '關 → 開' : '開 → 關' ) === ( $hrow['capitalize_titles'] ?? null ), mb_substr( $hp, 0, 600 ) );
	$t_ok( '[6] 核准前 option 沒變', ( $t_raw( 'titles' )['capitalize_titles'] ?? null ) === $before_cap );
	$t_ok( '[6] 核准', $aid > 0 && YSApprovalRepository::approve( $aid, $t_admin, 24 ) );
	$u2 = $t_call( 6004, 'settings-update', $args + [ '_ys_approval_id' => $aid ] );
	$t_ok( '[6] 核准後重送：寫入、讀回 on/off', ! $u2['error'] && ( $want_cap ? 'on' : 'off' ) === ( $t_raw( 'titles' )['capitalize_titles'] ?? null ) && $want_cap === ( $u2['data']['after']['capitalize_titles'] ?? null ), $u2['text'] );
	$u3 = $t_call( 6005, 'settings-update', $args + [ '_ys_approval_id' => $aid ] );
	$t_ok( '[6] 同一張核准單不能再用', $u3['error'], $u3['text'] );
	// 改回去（直接呼叫執行函式；最後還會整個 option 還原）。
	$back = $t_upd( 'general_meta', [ 'capitalize_titles' => ! $want_cap ] );
	$t_ok( '[6] capitalize_titles 改回原來的值', is_array( $back ) && ( ! $want_cap ? 'on' : 'off' ) === ( $t_raw( 'titles' )['capitalize_titles'] ?? null ), $t_msg( $back ) );

	// 模組：llms-txt 開（經核准）→ 寫 llms_txt 組 → 關。
	if ( YSRankMathPack::module_active( 'llms-txt' ) ) {
		$t_skipped( '[6] module-toggle 開 llms-txt', 'llms-txt 在這個站已經開著' );
	} else {
		$ml  = $t_call( 6010, 'modules-list', [] );
		$t_ok( '[6] modules-list 經 MCP 呼叫讀得到', ! $ml['error'] && isset( $ml['data']['hash'] ) && is_array( $ml['data']['modules'] ?? null ), $ml['text'] );
		$targs = [
			'module'        => 'llms-txt',
			'enabled'       => true,
			'expected_hash' => (string) ( $ml['data']['hash'] ?? '' ),
		];
		$m1   = $t_call( 6011, 'module-toggle', $targs );
		$maid = (int) ( $m1['data']['approval_id'] ?? 0 );
		$mrow = $maid > 0 ? YSApprovalRepository::find( $maid ) : null;
		$mpv  = json_decode( (string) ( $mrow['human_preview'] ?? '' ), true );
		$t_ok( '[6] module-toggle 一律開核准單、預覽有「關 → 開」', $m1['error'] && 'approval_required' === $m1['code'] && in_array( '關 → 開', array_column( (array) ( $mpv['rows'] ?? [] ), 'value' ), true ), $m1['text'] . ' ' . mb_substr( (string) ( $mrow['human_preview'] ?? '' ), 0, 400 ) );
		$t_ok( '[6] 核准前模組還是關的', ! YSRankMathPack::module_active( 'llms-txt' ) );
		YSApprovalRepository::approve( $maid, $t_admin, 24 );
		$m2 = $t_call( 6012, 'module-toggle', $targs + [ '_ys_approval_id' => $maid ] );
		$t_ok( '[6] 核准後重送：llms-txt 開了、網址規則清掉重建', ! $m2['error'] && YSRankMathPack::module_active( 'llms-txt' ) && true === ( $m2['data']['rewrite_rebuilt'] ?? null ) && false === get_option( 'rewrite_rules' ), $m2['text'] );
		$lw = YSRankMathSettingsTools::get( [ 'group' => 'llms_txt' ] );
		$t_ok( '[6] 模組開了之後 llms_txt 組可以寫', is_array( $lw ) && true === $lw['writable'] );
		$t_ok( '[6] llms_limit 0 拒絕、llms_post_types 不能收 attachment、額外內容超過上限拒絕', 'ys_mcp_rm_set_bad_value' === $t_code( $t_val( 'llms_txt', [ 'llms_limit' => 0 ] ) ) && 'ys_mcp_rm_set_bad_value' === $t_code( $t_val( 'llms_txt', [ 'llms_post_types' => [ 'attachment' ] ] ) ) && 'ys_mcp_rm_set_bad_value' === $t_code( $t_val( 'llms_txt', [ 'llms_extra_content' => str_repeat( 'a', 20001 ) ] ) ) );
		$lu = $t_upd(
			'llms_txt',
			[
				'llms_limit'         => 7,
				'llms_post_types'    => [ 'post' ],
				'llms_summary'       => 'ysmcp03 摘要 %sitename%',
				'llms_extra_content' => "## ysmcp03\n額外內容",
			]
		);
		$gr = $t_raw( 'general' );
		$t_ok( '[6] llms_txt 寫入讀回（數字存字串、清單、摘要保留變數）', is_array( $lu ) && '7' === ( $gr['llms_limit'] ?? null ) && [ 'post' ] === ( $gr['llms_post_types'] ?? null ) && 'ysmcp03 摘要 %sitename%' === ( $gr['llms_summary'] ?? null ) && "## ysmcp03\n額外內容" === ( $gr['llms_extra_content'] ?? null ), $t_msg( $lu ) );
		$off = YSRankMathModuleTools::toggle(
			[
				'module'        => 'llms-txt',
				'enabled'       => false,
				'expected_hash' => (string) YSRankMathModuleTools::list_modules()['hash'],
			]
		);
		$t_ok( '[6] llms-txt 關回去', is_array( $off ) && ! YSRankMathPack::module_active( 'llms-txt' ), $t_msg( $off ) );
	}

	/* ───── 7 寫入讀回 ───── */
	$w = $t_upd( 'general_meta', [ 'open_graph_image' => $t_img ] );
	$tr = $t_raw( 'titles' );
	$t_ok( '[7] 預設分享圖：存網址與 _id（同 Rank Math 設定頁）', is_array( $w ) && wp_get_attachment_url( $t_img ) === ( $tr['open_graph_image'] ?? null ) && (string) $t_img === ( $tr['open_graph_image_id'] ?? null ) && $t_img === ( $w['after']['open_graph_image']['media_id'] ?? null ), $t_msg( $w ) );
	$t_ok( '[7] 回傳的 hash 等於重新讀取的 hash', is_array( $w ) && $w['hash'] === $t_hash( 'general_meta' ) );
	$w = $t_upd( 'general_meta', [ 'open_graph_image' => 0 ] );
	$tr = $t_raw( 'titles' );
	$t_ok( '[7] 預設分享圖 0＝清掉（網址與 _id 都清）', is_array( $w ) && '' === ( $tr['open_graph_image'] ?? null ) && '' === ( $tr['open_graph_image_id'] ?? null ), $t_msg( $w ) );
	$adv0 = YSRankMathSettingsSchema::display( 'advanced_robots_global', YSRankMathSettingsSchema::keys( 'general_meta' )['advanced_robots_global'], $t_raw( 'titles' ) );
	$w    = $t_upd( 'general_meta', [ 'advanced_robots_global' => [ 'max-snippet' => 77 ] ] );
	$adv1 = $t_raw( 'titles' )['advanced_robots_global'] ?? null;
	$t_ok( '[7] 進階 robots 只改 max-snippet，其他子鍵保留', is_array( $w ) && is_array( $adv1 ) && 77 === $adv1['max-snippet'] && ( $adv0['max-video-preview'] ?? null ) === ( $adv1['max-video-preview'] ?? false ) && ( $adv0['max-image-preview'] ?? null ) === ( $adv1['max-image-preview'] ?? false ), $t_msg( $w ) . ' ' . $t_json( $adv1 ) );
	// Rank Math 安裝時標籤預設就是自訂 robots＋noindex，所以這裡多加 noarchive 確保真的有改。
	$w = $t_upd( 'taxonomies', [ 'tax_post_tag_custom_robots' => true, 'tax_post_tag_robots' => [ 'noindex', 'noarchive', 'follow' ] ] );
	$tr = $t_raw( 'titles' );
	$t_ok( '[7] robots noindex：存 ["noindex","noarchive"]（follow 略過並提醒）、danger 提醒', is_array( $w ) && [ 'noindex', 'noarchive' ] === ( $tr['tax_post_tag_robots'] ?? null ) && 'on' === ( $tr['tax_post_tag_custom_robots'] ?? null ) && false !== strpos( implode( "\n", $w['warnings'] ), 'noindex' ) && false !== strpos( implode( "\n", $w['warnings'] ), 'follow' ), $t_msg( $w ) );
	$pv = YSRankMathSettingsTools::preview( [ 'group' => 'taxonomies', 'settings' => [ 'tax_post_tag_robots' => [ 'noindex', 'nofollow' ] ], 'expected_hash' => $t_hash( 'taxonomies' ) ] );
	$tones = array_column( $pv['rows'], 'tone', 'label' );
	$vals  = array_column( $pv['rows'], 'value', 'label' );
	$t_ok( '[7] 預覽：noindex 那列是 danger、值是「前 → 後」', 'danger' === ( $tones['tax_post_tag_robots'] ?? '' ) && '["noindex","noarchive"] → ["noindex","nofollow"]' === ( $vals['tax_post_tag_robots'] ?? '' ), $t_json( $pv ) );
	$w = $t_upd( 'homepage', [ 'homepage_description' => "<b>ysmcp03</b>  描述\n第二行 %sitename%" ] );
	$t_ok( '[7] 文字照 Rank Math 規則整理（拿掉標籤、合併空白、保留變數）並提醒', is_array( $w ) && 'ysmcp03 描述 第二行 %sitename%' === ( $t_raw( 'titles' )['homepage_description'] ?? null ) && false !== strpos( implode( "\n", $w['warnings'] ), 'cleaned' ), $t_msg( $w ) );
	$t_ok( '[7] 值沒變再送拒絕', 'ys_mcp_rm_set_nothing' === $t_code( $t_val( 'homepage', [ 'homepage_description' => 'ysmcp03 描述 第二行 %sitename%' ] ) ) );

	$gen0 = $t_raw( 'general' );
	$scb  = YSRankMathSettingsSchema::to_bool( $gen0['strip_category_base'] ?? false );
	delete_option( 'rank_math_flush_rewrite' );
	$w = $t_upd( 'links', [ 'strip_category_base' => ! $scb ] );
	$t_ok( '[7] 改 strip_category_base：照 Rank Math 排程重建網址規則（rank_math_flush_rewrite=1）、url_change 提醒', is_array( $w ) && true === $w['flush_scheduled'] && 1 === (int) get_option( 'rank_math_flush_rewrite' ) && false !== strpos( implode( "\n", $w['warnings'] ), 'url_change' ), $t_msg( $w ) );
	delete_option( 'rank_math_flush_rewrite' );
	$w = $t_upd( 'breadcrumbs', [ 'breadcrumbs_home_label' => 'ysmcp03 首頁' ] );
	$t_ok( '[7] 不影響網址的鍵不排程重建', is_array( $w ) && false === $w['flush_scheduled'] && false === get_option( 'rank_math_flush_rewrite' ), $t_msg( $w ) );
	$w = $t_upd( 'links', [ 'nofollow_domains' => [ 'example.com', 'https://www.example.org/' ], 'attachment_redirect_default' => home_url( '/ysmcp03/' ) ] );
	$t_ok( '[7] 網域清單存成多行、附件轉址收本站網址', is_array( $w ) && "example.com\nhttps://www.example.org/" === ( $t_raw( 'general' )['nofollow_domains'] ?? null ) && home_url( '/ysmcp03/' ) === ( $t_raw( 'general' )['attachment_redirect_default'] ?? null ), $t_msg( $w ) );

	$w = $t_upd(
		'webmaster',
		[
			'google_verify'         => '<meta name="google-site-verification" content="ysmcp03Abc-123_x" />',
			'bing_verify'           => '<META name="msvalidate.01" content="YSMCP03UPPER" />',
			'custom_webmaster_tags' => '<meta name="ysmcp03-verify" content="abc123">',
		]
	);
	$gr = $t_raw( 'general' );
	$t_ok( '[7] 驗證碼貼整段 <meta>（含大寫 <META）只存 content、自訂 meta 照存', is_array( $w ) && 'ysmcp03Abc-123_x' === ( $gr['google_verify'] ?? null ) && 'YSMCP03UPPER' === ( $gr['bing_verify'] ?? null ) && '<meta name="ysmcp03-verify" content="abc123">' === ( $gr['custom_webmaster_tags'] ?? null ), $t_msg( $w ) . ' ' . $t_json( array_intersect_key( $gr, array_flip( [ 'google_verify', 'bing_verify', 'custom_webmaster_tags' ] ) ) ) );
	$w = $t_upd( 'social', [ 'social_additional_profiles' => [ 'https://www.instagram.com/ysmcp03', 'https://www.youtube.com/@ysmcp03' ], 'facebook_app_id' => '1234567890', 'twitter_author_names' => '@ysmcp03' ] );
	$t_ok( '[7] 其他社群網址存成一行一個（PHP_EOL）、App ID、X 帳號', is_array( $w ) && 'https://www.instagram.com/ysmcp03' . PHP_EOL . 'https://www.youtube.com/@ysmcp03' === ( $t_raw( 'titles' )['social_additional_profiles'] ?? null ) && '1234567890' === ( $t_raw( 'titles' )['facebook_app_id'] ?? null ), $t_msg( $w ) );

	if ( YSRankMathPack::module_active( 'local-seo' ) ) {
		$kml0 = $t_read( 'rank_math_local_seo_update' );
		$loc  = [
			'local_address'        => [ 'streetAddress' => 'ysmcp03 路 1 號', 'addressLocality' => '台北市', 'postalCode' => '100', 'addressCountry' => 'TW' ],
			'opening_hours'        => [ [ 'day' => 'Monday', 'time' => '09:00-18:00' ], [ 'day' => 'Saturday', 'time' => '10:00-14:00' ] ],
			'phone_numbers'        => [ [ 'type' => 'customer support', 'number' => '+886 2 1234 5678' ] ],
			'additional_info'      => [ [ 'type' => 'taxID', 'value' => '12345678' ] ],
			'geo'                  => '25.0330 ,121.5654',
			'price_range'          => '$$',
			'email'                => 'ysmcp03@example.com',
			'local_seo_about_page' => $t_page,
		];
		$w  = $t_upd( 'local_seo', $loc );
		$tr = $t_raw( 'titles' );
		$ok = is_array( $w )
			&& [ 'streetAddress' => 'ysmcp03 路 1 號', 'addressLocality' => '台北市', 'addressRegion' => '', 'postalCode' => '100', 'addressCountry' => 'TW' ] === ( $tr['local_address'] ?? null )
			&& $loc['opening_hours'] === ( $tr['opening_hours'] ?? null )
			&& $loc['phone_numbers'] === ( $tr['phone_numbers'] ?? null )
			&& $loc['additional_info'] === ( $tr['additional_info'] ?? null )
			&& '25.0330, 121.5654' === ( $tr['geo'] ?? null )
			&& (string) $t_page === ( $tr['local_seo_about_page'] ?? null );
		$t_ok( '[7] 在地商家：地址（缺的欄位補空）、營業時間、電話、其他資訊、座標正規化、關於頁讀回', $ok, $t_msg( $w ) . ' ' . $t_json( array_intersect_key( $tr, $loc ) ) );
		$t_ok( '[7] 在地商家欄位改了：照 Rank Math 更新 KML 標記', is_array( $w ) && true === $w['kml_updated'] && $t_read( 'rank_math_local_seo_update' ) !== $kml0 );
		$w = $t_upd( 'local_seo', [ 'opening_hours' => [] ] );
		$t_ok( '[7] 營業時間 []＝清掉', is_array( $w ) && [] === ( $t_raw( 'titles' )['opening_hours'] ?? null ), $t_msg( $w ) );
	} else {
		$t_skipped( '[7] 在地商家寫入', 'local-seo 模組沒開' );
	}

	if ( YSRankMathPack::module_active( 'sitemap' ) ) {
		$w  = $t_upd( 'sitemap', [ 'items_per_page' => 150, 'exclude_posts' => [ $t_post, (string) $t_post ], 'include_featured_image' => true, 'html_sitemap_page' => $t_page ] );
		$sm = $t_raw( 'sitemap' );
		$t_ok( '[7] 網站地圖：數字存字串、排除 ID 去重存逗號字串、清快取', is_array( $w ) && '150' === ( $sm['items_per_page'] ?? null ) && (string) $t_post === ( $sm['exclude_posts'] ?? null ) && 'on' === ( $sm['include_featured_image'] ?? null ) && true === $w['sitemap_cleared'], $t_msg( $w ) );
		$w = $t_upd( 'sitemap', [ 'items_per_page' => 5000 ] );
		$t_ok( '[7] 網站地圖每頁超過 1000 筆有提醒', is_array( $w ) && false !== strpos( implode( "\n", $w['warnings'] ), 'large_sitemap' ), $t_msg( $w ) );
	} else {
		$t_skipped( '[7] 網站地圖寫入', 'sitemap 模組沒開' );
	}

	// 讀回不一致：第一次寫入被別的外掛改掉 → 還原整個 option、回錯誤。
	$tamper_n = 0;
	$tamper   = static function ( $value ) use ( &$tamper_n ) {
		++$tamper_n;
		if ( 1 === $tamper_n && is_array( $value ) ) {
			$value['breadcrumbs_prefix'] = 'ysmcp03-tampered';
		}
		return $value;
	};
	$gen_before = $t_raw( 'general' );
	add_filter( 'pre_update_option_rank-math-options-general', $tamper );
	$w = $t_upd( 'breadcrumbs', [ 'breadcrumbs_prefix' => 'ysmcp03 前綴' ] );
	remove_filter( 'pre_update_option_rank-math-options-general', $tamper );
	$t_ok( '[7] 讀回不一致：回 readback_failed、整個 option 還原成寫入前', 'ys_mcp_rm_set_readback_failed' === $t_code( $w ) && $t_raw( 'general' ) === $gen_before, $t_msg( $w ) );

	/* ───── 8 前台：首頁 <title> ───── */
	$fetch_title = static function (): ?string {
		$res = wp_remote_get( add_query_arg( 'ysmcp03', wp_generate_password( 8, false ), home_url( '/' ) ), [ 'timeout' => 25, 'sslverify' => false, 'redirection' => 3 ] );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		return preg_match( '#<title[^>]*>(.*?)</title>#is', (string) wp_remote_retrieve_body( $res ), $m ) ? html_entity_decode( trim( $m[1] ), ENT_QUOTES, 'UTF-8' ) : '';
	};
	if ( 'page' === get_option( 'show_on_front' ) ) {
		$hw = YSRankMathSettingsTools::preview( [ 'group' => 'homepage', 'settings' => [ 'homepage_title' => 'x' ], 'expected_hash' => $t_hash( 'homepage' ) ] );
		$t_ok( '[8] 靜態首頁時改 homepage_title 的預覽有 static_front_page 提醒', false !== strpos( implode( "\n", $hw['warnings'] ), 'static_front_page' ), $t_json( $hw ) );
		update_option( 'show_on_front', 'posts' );
	}
	$marker = 'ysmcp03 首頁標題 ' . $t_tag;
	$w      = $t_upd( 'homepage', [ 'homepage_title' => $marker . ' %sep% %sitename%' ] );
	$t_ok( '[8] homepage_title 寫入讀回（保留變數）', is_array( $w ) && $marker . ' %sep% %sitename%' === ( $t_raw( 'titles' )['homepage_title'] ?? null ), $t_msg( $w ) );
	$title = $fetch_title();
	if ( null === $title ) {
		$t_skipped( '[8] 前台首頁 <title>', '前台抓不到（' . implode( ',', $t_blocked ) . '）' );
	} else {
		$t_ok( '[8] DEV 首頁 <title> 變成新的首頁標題、變數已展開', false !== strpos( $title, $marker ) && false === strpos( $title, '%sep%' ) && false !== strpos( $title, html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ), $title );
	}
	$w = $t_upd( 'homepage', [ 'homepage_title' => is_string( $t_snap['rank-math-options-titles']['homepage_title'] ?? null ) ? $t_snap['rank-math-options-titles']['homepage_title'] : '%sitename% %page% %sep% %sitedesc%' ] );
	$t_put( 'show_on_front', $t_snap['show_on_front'] );
	$title = $fetch_title();
	if ( null !== $title ) {
		$t_ok( '[8] 還原後首頁 <title> 不再有測試字', false === strpos( $title, $marker ), $title );
	}

	/* ───── 9 模組 ───── */
	$ml   = YSRankMathModuleTools::list_modules();
	$mods = is_array( $ml ) ? array_column( $ml['modules'], null, 'slug' ) : [];
	$t_ok( '[9] modules-list：sitemap 開著、可由 MCP 開關、對應 sitemap 分組', true === ( $mods['sitemap']['enabled'] ?? null ) && true === ( $mods['sitemap']['mcp_toggleable'] ?? null ) && 'sitemap' === ( $mods['sitemap']['settings_group'] ?? null ), $t_json( $mods['sitemap'] ?? null ) );
	$t_ok( '[9] role-manager、analytics、content-ai、database-tools 列出但不可改、附原因', ! empty( $mods['role-manager'] ) && false === $mods['role-manager']['mcp_toggleable'] && '' !== ( $mods['role-manager']['mcp_note'] ?? '' ) && false === ( $mods['analytics']['mcp_toggleable'] ?? true ) && false === ( $mods['content-ai']['mcp_toggleable'] ?? true ) && false === ( $mods['database-tools']['mcp_toggleable'] ?? true ) );
	$t_ok( '[9] robots-txt 是內部模組（一直開、不可改）', 'internal' === ( $mods['robots-txt']['kind'] ?? '' ) && true === ( $mods['robots-txt']['enabled'] ?? null ) && false === ( $mods['robots-txt']['mcp_toggleable'] ?? true ) );
	$t_ok( '[9] link-genius 要 Pro：available=false、有原因', false === ( $mods['link-genius']['available'] ?? true ) && '' !== ( $mods['link-genius']['unavailable_reason'] ?? '' ) );
	if ( ! class_exists( 'WooCommerce' ) && isset( $mods['woocommerce'] ) ) {
		$t_ok( '[9] 沒有 WooCommerce：woocommerce 模組 available=false、enabled=false', false === $mods['woocommerce']['available'] && false === $mods['woocommerce']['enabled'] );
	}
	$mh  = (string) ( $ml['hash'] ?? '' );
	$tog = static fn( string $m, bool $on, string $h = '' ) => YSRankMathModuleTools::validate( [ 'module' => $m, 'enabled' => $on, 'expected_hash' => '' !== $h ? $h : $mh ] );
	foreach ( [ 'role-manager', 'analytics', 'content-ai', 'ai-visibility', 'seo-analysis', 'database-tools', 'robots-txt' ] as $m ) {
		if ( isset( $mods[ $m ] ) ) {
			$t_ok( '[9] ' . $m . ' 開關拒絕（module_blocked）', 'ys_mcp_rm_module_blocked' === $t_code( $tog( $m, ! ( $mods[ $m ]['stored_on'] ?? false ) ) ) );
		}
	}
	$t_ok( '[9] sitemap 已經開著再開拒絕', 'ys_mcp_rm_module_same' === $t_code( $tog( 'sitemap', true ) ) );
	$t_ok( '[9] link-genius（要 Pro）開啟拒絕', 'ys_mcp_rm_module_unavailable' === $t_code( $tog( 'link-genius', true ) ) );
	$t_ok( '[9] 不認得的模組拒絕', 'ys_mcp_rm_module_unknown' === $t_code( $tog( 'ysmcp03-nope', true ) ) );
	$t_ok( '[9] hash 過期拒絕', 'ys_mcp_rm_content_changed' === $t_code( $tog( 'image-seo', ! YSRankMathPack::module_active( 'image-seo' ), str_repeat( '0', 32 ) ) ) );
	if ( isset( $mods['instant-indexing'] ) && ! YSRankMathPack::module_active( 'instant-indexing' ) ) {
		$pi = YSRankMathModuleTools::preview( [ 'module' => 'instant-indexing', 'enabled' => true, 'expected_hash' => $mh ] );
		$t_ok( '[9] 開 instant-indexing 的預覽：danger、說明會通知外部搜尋引擎（只預覽不執行）', 'danger' === ( $pi['rows'][1]['tone'] ?? '' ) && false !== strpos( implode( "\n", $pi['warnings'] ), 'external_ping' ) && ! YSRankMathPack::module_active( 'instant-indexing' ), $t_json( $pi ) );
	}
	$ps = YSRankMathModuleTools::preview( [ 'module' => 'sitemap', 'enabled' => false, 'expected_hash' => $mh ] );
	$t_ok( '[9] 關 sitemap 的預覽：danger、說明網站地圖會消失（只預覽不執行）', 'danger' === ( $ps['rows'][1]['tone'] ?? '' ) && false !== strpos( implode( "\n", $ps['warnings'] ), 'sitemap_off' ) && YSRankMathPack::module_active( 'sitemap' ), $t_json( $ps ) );
	if ( YSRankMathPack::module_active( 'link-counter' ) ) {
		$o1 = YSRankMathModuleTools::toggle( [ 'module' => 'link-counter', 'enabled' => false, 'expected_hash' => $mh ] );
		$t_ok( '[9] link-counter 關', is_array( $o1 ) && ! YSRankMathPack::module_active( 'link-counter' ), $t_msg( $o1 ) );
		$o2 = YSRankMathModuleTools::toggle( [ 'module' => 'link-counter', 'enabled' => true, 'expected_hash' => is_array( $o1 ) ? $o1['hash'] : '' ] );
		$t_ok( '[9] link-counter 再開：走 Rank Math 的安裝流程，資料表都在', is_array( $o2 ) && YSRankMathPack::module_active( 'link-counter' ) && [ 'rank_math_internal_links' => true, 'rank_math_internal_meta' => true ] === $o2['tables'], $t_msg( $o2 ) );
	} else {
		$t_skipped( '[9] link-counter 關再開', 'link-counter 模組沒開' );
	}
} catch ( \Throwable $e ) {
	$t_ok( '[例外] ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine(), false );
} finally {
	/* ───── 清理與還原 ───── */
	$t_deny = [];
	remove_filter( 'user_has_cap', $t_capf, 999 );
	YSRequestContext::clear();
	foreach ( $t_snap as $name => $value ) {
		$t_put( $name, $value );
	}
	if ( function_exists( 'rank_math' ) && isset( rank_math()->settings ) ) {
		rank_math()->settings->reset();
	}
	foreach ( $t_ys_rows as $key => $row ) {
		if ( is_array( $row ) ) {
			$wpdb->replace( $t_settings_table, $row ); // phpcs:ignore WordPress.DB
		} else {
			$wpdb->delete( $t_settings_table, [ 'setting_key' => $key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		}
	}
	YSSettings::flush_cache();
	YSAccessPolicy::flush();
	if ( $t_agent > 0 ) {
		$ag = YSAgentRepository::find( $t_agent );
		if ( is_array( $ag ) && 'ysmcp03-130b-agent' === $ag['name'] ) {
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			YSAgentRepository::revoke( $t_agent );
			YSAgentRepository::delete( $t_agent );
		}
	}
	$gone = true;
	foreach ( $t_posts as $id ) {
		$p = get_post( $id );
		if ( $p && 0 === strpos( $p->post_title, 'ysmcp03-130b-' ) ) {
			wp_delete_post( $id, true );
		}
		$gone = $gone && null === get_post( $id );
	}
	foreach ( $t_atts as $id ) {
		$p = get_post( $id );
		if ( $p && 0 === strpos( $p->post_title, 'ysmcp03-130b-' ) ) {
			wp_delete_attachment( $id, true );
		}
		$gone = $gone && null === get_post( $id );
	}
	foreach ( $t_files as $f ) {
		if ( file_exists( $f ) && 0 === strpos( basename( $f ), 'ysmcp03-130b-' ) ) {
			wp_delete_file( $f );
		}
		$gone = $gone && ! file_exists( $f );
	}
	$t_ok( '[清理] 測試文章、頁面、圖片、檔案都刪掉', $gone );
	// 讀回：每個改過的 option 跟測前一模一樣。
	$diff = [];
	foreach ( $t_snap as $name => $value ) {
		if ( $t_read( $name ) !== $value ) {
			$diff[] = $name;
		}
	}
	$t_ok( '[清理] Rank Math 設定、模組清單、重建網址標記、KML 標記、首頁顯示方式、rewrite_rules 都還原（讀回比對）', [] === $diff, implode( ',', $diff ) );
	$ys_diff = [];
	foreach ( $t_ys_rows as $key => $row ) {
		$now = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t_settings_table} WHERE setting_key = %s", $key ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( $now !== $row ) {
			$ys_diff[] = $key;
		}
	}
	$left_agent = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'agents' ) . ' WHERE name = %s', 'ysmcp03-130b-agent' ) ); // phpcs:ignore WordPress.DB
	$left_appr  = $t_agent > 0 ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $t_agent ) ) : 0; // phpcs:ignore WordPress.DB
	$t_ok( '[清理] YS MCP 設定列（存取政策、執行前備份）還原；測試代理與核准單刪掉', [] === $ys_diff && 0 === $left_agent && 0 === $left_appr, 'diff=' . implode( ',', $ys_diff ) . " agents={$left_agent} approvals={$left_appr}" );
	remove_filter( 'pre_http_request', $t_http, 1 );
	echo '資訊 擋掉的對外請求：' . ( [] === $t_blocked ? '沒有' : implode( '、', array_unique( $t_blocked ) ) ) . "\n";
	echo "小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
	if ( $t_fail > 0 ) {
		exit( 1 );
	}
}
