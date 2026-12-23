<?php
/**
 * YS MCP 1.3.0 自我測試（物件層）：Rank Math 分類項目、主要分類、作者彙整頁、結構化資料、SEO 分數。
 *
 * 用法（DEV，要裝並啟用 Rank Math，Schema 模組開著）：wp eval-file <外掛目錄>/tests/selftest-130a.php --user=<管理員>
 *
 * 涵蓋（編號＝測項分組）：
 * 1 註冊：author-seo-get／author-seo-update／post-schema-delete 有註冊；term-seo-update 收 advanced_robots；social 收 user_id；
 *   post-schema-update 收新類型、不收 HowTo；post-schema-delete 是破壞性、永遠要核准、有驗證與預覽。
 * 2 分類法照 Rank Math：自訂文章類型上的自訂分類法（後台看不到）在 Rank Math 開了 SEO 欄位時收、沒開或被 rank_math/excluded_taxonomies
 *   拿掉時拒絕；站方 ys_mcp_core_taxonomies 拿掉的不收；舊清單（post_tag）照收並標 rank_math_metabox=false；社群分享同步放寬。
 * 3 主要分類：非 public 但 Rank Math 列出的階層式分類法可設；設定指定的非階層式分類法可設；used_by_rank_math 照
 *   pt_{類型}_primary_taxonomy；自訂文章類型 primary_terms 不是空的、能寫。
 * 4 分類項目 advanced_robots：格式驗證、空物件與重複 reset 拒絕、要核准、預覽前 → 後、沒有 rank_math_onpage_advanced 不能改、
 *   寫入讀回、樂觀鎖、Rank Math 實際算出的 robots 有 max-snippet、reset。
 * 5 作者彙整頁：讀取（不回 Email）、每種驗證拒絕、要核准的欄位、預覽、權限（拿掉 Rank Math 權限、別的使用者沒有 edit_user）、
 *   寫入讀回、Rank Math 實際算出的 robots 與 canonical、彙整關掉或 SEO 欄位關掉時拒寫、讀回不一致會還原、reset。
 * 6 社群分享 user_id：對象擇一、讀寫 user meta、卡片類型拒絕、權限、彙整關掉拒寫、X 沿用的說明、reset。
 * 7 結構化資料：內容裡的 FAQ／HowTo 區塊列出來、HowTo 不收成 meta、新類型（metadata.title 照 Rank Math 模板）、缺必要欄位警告、
 *   刪除（樂觀鎖、別篇或不存在的 meta_id、預覽、權限、只刪那一筆、shortcut 刪掉、rank_math_rich_snippet=off、刪除失敗會還原、
 *   刪光的 no_schema 警告與 note）；指引裡的 FAQ 區塊寫法 block-insert 收得下、schema-get 認得。
 * 8 SEO 分數：沒有回 null、有回整數、不影響 hash。
 * 9 前台：作者頁的 title 與 og:title、文章頁的 ld+json 有新類型（SoftwareApplication）、FAQPage、HowTo。
 *   robots 與 canonical 在 DEV（blog_public=0）前台一律 noindex、不輸出 canonical，改在程序內模擬前台查詢、讓 Rank Math 自己算（[4]、[5]）。
 *
 * 不改 Rank Math 設定：要換設定的測項只在這個程序用 option_rank-math-options-titles filter 蓋掉，結束時比對 option 原樣。
 * 擋掉所有對外 HTTP（只放行本站前台）與寄信。自建資料一律 ysmcp03- 前綴（文章、分類、使用者），結束時讀回名稱確認後刪除。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\Core\YSTermTools;
use YangSheep\MCP\Tools\RankMath\YSRankMathAuthorTools;
use YangSheep\MCP\Tools\RankMath\YSRankMathSocialTools;
use YangSheep\MCP\Tools\RankMath\YSRankMathTermTools;
use YangSheep\MCP\Tools\RankMath\YSRankMathTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;

$t_pass = 0;
$t_fail = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . $why ) . PHP_EOL;
};
$t_skip_it = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo 'SKIP ' . $label . '（' . $why . "）\n";
};
$t_code = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() : ( is_array( $r ) ? 'array' : var_export( $r, true ) );
$t_msg  = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : ( is_array( $r ) ? substr( (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE ), 0, 400 ) : var_export( $r, true ) );

if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
if ( ! defined( 'RANK_MATH_VERSION' ) ) {
	echo "FAIL 要先啟用 Rank Math\n";
	exit( 1 );
}
if ( ! class_exists( YSRankMathAuthorTools::class ) ) {
	echo "FAIL 沒有 YSRankMathAuthorTools（還沒實作）\n";
	exit( 1 );
}

$t_admin   = get_current_user_id();
$t_tag     = 'ysmcp03-130a-' . strtolower( wp_generate_password( 6, false, false ) );
$t_posts   = [];
$t_terms   = []; // [ term_id, taxonomy ]
$t_users   = [];
$t_opt_md5 = md5( (string) maybe_serialize( get_option( 'rank-math-options-titles' ) ) );
$t_mod_md5 = md5( (string) maybe_serialize( get_option( 'rank_math_modules' ) ) );

// 擋對外 HTTP（只放行本站前台）與寄信。
$t_home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
$t_blocked   = 0;
$t_http      = static function ( $pre, $args, $url ) use ( $t_home_host, &$t_blocked ) {
	unset( $args );
	if ( strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) ) === $t_home_host ) {
		return $pre;
	}
	++$t_blocked;
	return new WP_Error( 'ysmcp03_blocked', 'ysmcp03 測具擋掉對外請求' );
};
$t_mail      = static fn() => false;
add_filter( 'pre_http_request', $t_http, PHP_INT_MAX, 3 );
add_filter( 'pre_wp_mail', $t_mail, PHP_INT_MAX );

// Rank Math 設定只在這個程序蓋掉（不寫進資料庫）：鍵 => 值，null＝當成沒有這個鍵。
$t_rm_over   = [];
$t_rm_filter = static function ( $value ) use ( &$t_rm_over ) {
	$value = is_array( $value ) ? $value : [];
	foreach ( $t_rm_over as $k => $v ) {
		if ( null === $v ) {
			unset( $value[ $k ] );
		} else {
			$value[ $k ] = $v;
		}
	}
	return $value;
};
add_filter( 'option_rank-math-options-titles', $t_rm_filter, PHP_INT_MAX );

// 拿掉某個能力（只在測項內）。
$t_without = static function ( string $cap, callable $fn ) {
	$deny = static function ( $allcaps ) use ( $cap ) {
		$allcaps[ $cap ] = false;
		return $allcaps;
	};
	add_filter( 'user_has_cap', $deny, PHP_INT_MAX );
	try {
		return $fn();
	} finally {
		remove_filter( 'user_has_cap', $deny, PHP_INT_MAX );
	}
};

// Rank Math 實際算出的 robots 與 canonical：在這個程序模擬前台查詢（DEV 的 blog_public=0 會讓前台一律 noindex、不輸出 canonical，
// 這裡只在程序內把 blog_public 當成 1，不寫資料庫）。
$t_paper = static function ( array $query ): ?array {
	if ( ! class_exists( '\RankMath\Paper\Paper' ) || ! class_exists( '\RankMath\Metadata' ) || ! property_exists( '\RankMath\Metadata', 'objects' ) ) {
		return null;
	}
	$pub    = static fn() => '1';
	$old_q  = $GLOBALS['wp_query'] ?? null;
	$old_tq = $GLOBALS['wp_the_query'] ?? null;
	add_filter( 'pre_option_blog_public', $pub );
	try {
		( new ReflectionProperty( '\RankMath\Metadata', 'objects' ) )->setValue( null, [] );
		$q                       = new WP_Query( $query + [ 'posts_per_page' => 1, 'no_found_rows' => true ] );
		$GLOBALS['wp_query']     = $q;
		$GLOBALS['wp_the_query'] = $q;
		$paper                   = \RankMath\Paper\Paper::reset();
		$robots                  = $paper->get_robots();
		return [
			'robots'    => is_array( $robots ) ? implode( ', ', array_values( $robots ) ) : '',
			'canonical' => (string) $paper->get_canonical(),
			'title'     => (string) $paper->get_title(),
		];
	} catch ( \Throwable $e ) {
		return [ 'robots' => 'ERR ' . $e->getMessage(), 'canonical' => '', 'title' => '' ];
	} finally {
		remove_filter( 'pre_option_blog_public', $pub );
		$GLOBALS['wp_query']     = $old_q;
		$GLOBALS['wp_the_query'] = $old_tq;
		\RankMath\Paper\Paper::reset();
	}
};

// $logged_in：用目前的使用者（跑測具的管理員）登入狀態抓（給對訪客擋作者彙整的站用）；臨時的登入 session 抓完立刻銷毀。
$t_fetch = static function ( string $url, bool $logged_in = false ): array {
	$args     = [ 'timeout' => 20, 'sslverify' => false ];
	$uid      = get_current_user_id();
	$sessions = null;
	$token    = '';
	if ( $logged_in && $uid > 0 && class_exists( 'WP_Session_Tokens' ) && defined( 'LOGGED_IN_COOKIE' ) ) {
		$expire          = time() + 300;
		$sessions        = WP_Session_Tokens::get_instance( $uid );
		$token           = $sessions->create( $expire );
		$args['cookies'] = [ LOGGED_IN_COOKIE => wp_generate_auth_cookie( $uid, $expire, 'logged_in', $token ) ];
	}
	try {
		$res = wp_remote_get( add_query_arg( 'ysmcp03', wp_generate_password( 6, false ), $url ), $args );
	} finally {
		if ( null !== $sessions && '' !== $token ) {
			$sessions->destroy( $token );
		}
	}
	$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
	return [ $code, is_wp_error( $res ) ? $res->get_error_message() : (string) wp_remote_retrieve_body( $res ) ];
};

// ───── 測試資料 ─────
// 自訂文章類型（後台看不到）＋自訂分類法：只在這個程序註冊。
register_post_type( 'ysmcp03_cpt', [ 'label' => 'ysmcp03 CPT', 'public' => true, 'show_ui' => false, 'rewrite' => false ] );
register_taxonomy( 'ysmcp03_tax', [ 'ysmcp03_cpt' ], [ 'label' => 'ysmcp03 tax', 'public' => true, 'publicly_queryable' => true, 'show_ui' => false, 'hierarchical' => true, 'rewrite' => false ] );
register_taxonomy( 'ysmcp03_ptax', [ 'ysmcp03_cpt', 'post' ], [ 'label' => 'ysmcp03 ptax', 'public' => false, 'publicly_queryable' => true, 'show_ui' => false, 'hierarchical' => true, 'rewrite' => false ] );
register_taxonomy( 'ysmcp03_ntax', [ 'post' ], [ 'label' => 'ysmcp03 ntax', 'public' => true, 'show_ui' => false, 'hierarchical' => false, 'rewrite' => false ] );

$t_term = static function ( string $name, string $tax ) use ( &$t_terms ): int {
	$r = wp_insert_term( $name, $tax );
	if ( is_wp_error( $r ) ) {
		echo 'FAIL 建分類項目失敗：' . $r->get_error_message() . "\n";
		return 0;
	}
	$t_terms[] = [ (int) $r['term_id'], $tax ];
	return (int) $r['term_id'];
};
$t_ct  = $t_term( $t_tag . '-ct', 'ysmcp03_tax' );
$t_pt1 = $t_term( $t_tag . '-p1', 'ysmcp03_ptax' );
$t_pt2 = $t_term( $t_tag . '-p2', 'ysmcp03_ptax' );
$t_nt  = $t_term( $t_tag . '-n1', 'ysmcp03_ntax' );
$t_cat = $t_term( $t_tag . '-cat', 'category' );
$t_tg  = $t_term( $t_tag . '-tag', 'post_tag' );

$t_user = static function ( string $suffix, string $role ) use ( $t_tag, &$t_users ): int {
	$id = wp_insert_user(
		[
			'user_login'   => $t_tag . '-' . $suffix,
			'user_pass'    => wp_generate_password( 24 ),
			'user_email'   => $t_tag . '-' . $suffix . '@example.invalid',
			'display_name' => $t_tag . ' ' . $suffix,
			'role'         => $role,
		]
	);
	if ( is_wp_error( $id ) ) {
		echo 'FAIL 建使用者失敗：' . $id->get_error_message() . "\n";
		return 0;
	}
	$t_users[] = (int) $id;
	return (int) $id;
};
$t_author = $t_user( 'au', 'author' );
$t_other  = $t_user( 'ot', 'author' );

$t_post_of = static function ( array $args ) use ( &$t_posts ): int {
	$id = wp_insert_post( $args + [ 'post_status' => 'publish' ], true );
	if ( is_wp_error( $id ) ) {
		echo 'FAIL 建文章失敗：' . $id->get_error_message() . "\n";
		return 0;
	}
	$t_posts[] = (int) $id;
	return (int) $id;
};
$t_post = $t_post_of(
	[
		'post_title'   => $t_tag . ' 物件層測試',
		'post_content' => '<p>ysmcp03 測試內容</p>',
		'post_type'    => 'post',
		'post_author'  => $t_author,
	]
);
wp_set_object_terms( $t_post, [ $t_cat ], 'category' );
wp_set_object_terms( $t_post, [ $t_pt1 ], 'ysmcp03_ptax' );
wp_set_object_terms( $t_post, [ $t_nt ], 'ysmcp03_ntax' );
wp_set_object_terms( $t_post, [ $t_tg ], 'post_tag' );
$t_cpt_post = $t_post_of(
	[
		'post_title'   => $t_tag . ' 自訂類型',
		'post_content' => '<p>ysmcp03 自訂類型內容</p>',
		'post_type'    => 'ysmcp03_cpt',
	]
);
wp_set_object_terms( $t_cpt_post, [ $t_ct ], 'ysmcp03_tax' );
wp_set_object_terms( $t_cpt_post, [ $t_pt1, $t_pt2 ], 'ysmcp03_ptax' );

// 內容裡有 Rank Math 的 FAQ 區塊（最上層）與 HowTo 區塊（包在 core/group 裡，Rank Math 也會掃到）。
$t_faq_attrs   = [
	'questions' => [
		[ 'id' => 'faq-q-1', 'title' => 'ysmcp03 問題一', 'content' => 'ysmcp03 回答一', 'visible' => true ],
		[ 'id' => 'faq-q-2', 'title' => 'ysmcp03 問題二', 'content' => 'ysmcp03 回答二', 'visible' => true ],
	],
];
$t_howto_attrs = [
	'description' => 'ysmcp03 步驟說明',
	'steps'       => [
		[ 'id' => 'howto-step-1', 'title' => 'ysmcp03 步驟一', 'content' => '先做這個', 'visible' => true ],
		[ 'id' => 'howto-step-2', 'title' => 'ysmcp03 步驟二', 'content' => '再做那個', 'visible' => true ],
	],
];
$t_sp_content  = serialize_block(
	[
		'blockName'    => 'rank-math/faq-block',
		'attrs'        => $t_faq_attrs,
		'innerBlocks'  => [],
		'innerHTML'    => '<div class="wp-block-rank-math-faq-block"><div class="rank-math-faq-item"><h3 class="rank-math-question">ysmcp03 問題一</h3><div class="rank-math-answer">ysmcp03 回答一</div></div><div class="rank-math-faq-item"><h3 class="rank-math-question">ysmcp03 問題二</h3><div class="rank-math-answer">ysmcp03 回答二</div></div></div>',
		'innerContent' => [ '<div class="wp-block-rank-math-faq-block"><div class="rank-math-faq-item"><h3 class="rank-math-question">ysmcp03 問題一</h3><div class="rank-math-answer">ysmcp03 回答一</div></div><div class="rank-math-faq-item"><h3 class="rank-math-question">ysmcp03 問題二</h3><div class="rank-math-answer">ysmcp03 回答二</div></div></div>' ],
	]
) . "\n\n<!-- wp:group -->\n<div class=\"wp-block-group\">" . serialize_block(
	[
		'blockName'    => 'rank-math/howto-block',
		'attrs'        => $t_howto_attrs,
		'innerBlocks'  => [],
		'innerHTML'    => '<div class="wp-block-rank-math-howto-block"><div class="rank-math-howto-step"><h3 class="rank-math-howto-title">ysmcp03 步驟一</h3><div class="rank-math-howto-content">先做這個</div></div><div class="rank-math-howto-step"><h3 class="rank-math-howto-title">ysmcp03 步驟二</h3><div class="rank-math-howto-content">再做那個</div></div></div>',
		'innerContent' => [ '<div class="wp-block-rank-math-howto-block"><div class="rank-math-howto-step"><h3 class="rank-math-howto-title">ysmcp03 步驟一</h3><div class="rank-math-howto-content">先做這個</div></div><div class="rank-math-howto-step"><h3 class="rank-math-howto-title">ysmcp03 步驟二</h3><div class="rank-math-howto-content">再做那個</div></div></div>' ],
	]
) . "</div>\n<!-- /wp:group -->";
$t_sp          = $t_post_of(
	[
		'post_title'   => $t_tag . ' 結構化資料',
		'post_content' => $t_sp_content,
		'post_type'    => 'post',
	]
);

try {
	/* ───── 1 註冊 ───── */
	$has = static fn( string $n ): bool => function_exists( 'wp_get_ability' ) && null !== wp_get_ability( 'ys-mcp/rankmath-' . $n );
	$t_ok( '[1] author-seo-get／author-seo-update 有註冊', $has( 'author-seo-get' ) && $has( 'author-seo-update' ) );
	$rich = in_array( 'rich-snippet', (array) get_option( 'rank_math_modules' ), true );
	if ( $rich ) {
		$t_ok( '[1] post-schema-delete 有註冊（Schema 模組開著）', $has( 'post-schema-delete' ) );
	} else {
		$t_skip_it( '[1] post-schema-delete', 'Schema 模組沒開' );
	}
	if ( $has( 'author-seo-update' ) ) {
		$a  = wp_get_ability( 'ys-mcp/rankmath-author-seo-update' );
		$sc = $a->get_input_schema();
		$v1 = rest_validate_value_from_schema( [ 'user_id' => 1, 'title' => 'x', 'robots' => [ 'index' ], 'advanced_robots' => [ 'max-snippet' => 10 ], 'reset' => [ 'canonical_url' ], 'expected_hash' => 'h' ], $sc );
		$v2 = rest_validate_value_from_schema( [ 'user_id' => 1, 'expected_hash' => 'h', 'nope' => 1 ], $sc );
		$t_ok( '[1] author-seo-update schema：收欄位、擋不認得的欄位', true === $v1 && is_wp_error( $v2 ), $t_msg( $v1 ) );
		$t_ok( '[1] author-seo-update：寫入、有驗證／預覽／條件核准', YSAbilityPolicy::RISK_WRITE === $a->get_meta_item( 'ys_risk' ) && is_callable( $a->get_meta_item( 'ys_validate' ) ) && is_callable( $a->get_meta_item( 'ys_preview' ) ) && is_callable( $a->get_meta_item( 'ys_approval_when' ) ) );
		$ag = wp_get_ability( 'ys-mcp/rankmath-author-seo-get' );
		$t_ok( '[1] author-seo-get：唯讀', YSAbilityPolicy::RISK_READ === $ag->get_meta_item( 'ys_risk' ) );
	}
	$tu_ab = wp_get_ability( 'ys-mcp/rankmath-term-seo-update' );
	$v3    = $tu_ab ? rest_validate_value_from_schema( [ 'taxonomy' => 'category', 'term_id' => 1, 'advanced_robots' => [ 'max-snippet' => 5, 'max-image-preview' => 'large' ], 'reset' => [ 'advanced_robots', 'title', 'description', 'focus_keywords', 'robots', 'canonical_url', 'breadcrumb_title' ], 'expected_hash' => 'h' ], $tu_ab->get_input_schema() ) : null;
	$t_ok( '[1] term-seo-update schema 收 advanced_robots、reset 收 7 個欄位', true === $v3, $t_msg( $v3 ) );
	$sg_ab = wp_get_ability( 'ys-mcp/rankmath-social-get' );
	$su_ab = wp_get_ability( 'ys-mcp/rankmath-social-update' );
	$v4    = $sg_ab ? rest_validate_value_from_schema( [ 'user_id' => 1 ], $sg_ab->get_input_schema() ) : null;
	$v5    = $su_ab ? rest_validate_value_from_schema( [ 'user_id' => 1, 'facebook_title' => 'x', 'expected_hash' => 'h' ], $su_ab->get_input_schema() ) : null;
	$t_ok( '[1] social-get／social-update schema 收 user_id', true === $v4 && true === $v5, $t_msg( $v4 ) . ' ' . $t_msg( $v5 ) );
	if ( $rich ) {
		$sup = wp_get_ability( 'ys-mcp/rankmath-post-schema-update' );
		$ok  = (bool) $sup;
		foreach ( [ 'Recipe', 'JobPosting', 'MusicEvent', 'Book', 'SoftwareApplication', 'VideoObject', 'Person', 'Course', 'Restaurant', 'MusicGroup', 'BlogPosting', 'Article', 'FAQPage', 'LocalBusiness' ] as $type ) {
			$ok = $ok && true === rest_validate_value_from_schema( [ 'post_id' => 1, 'type' => $type, 'data' => [ 'name' => 'x' ], 'expected_hash' => 'h' ], $sup->get_input_schema() );
		}
		$t_ok( '[1] post-schema-update schema 收 Rank Math 免費版全部類型（含舊的 6 個）', $ok );
		$t_ok( '[1] post-schema-update schema 不收 HowTo（免費版是區塊）', $sup && is_wp_error( rest_validate_value_from_schema( [ 'post_id' => 1, 'type' => 'HowTo', 'data' => [ 'name' => 'x' ], 'expected_hash' => 'h' ], $sup->get_input_schema() ) ) );
		$del = wp_get_ability( 'ys-mcp/rankmath-post-schema-delete' );
		if ( $del ) {
			$t_ok( '[1] post-schema-delete：破壞性、永遠要核准、有驗證與預覽', YSAbilityPolicy::RISK_DESTRUCTIVE === $del->get_meta_item( 'ys_risk' ) && YSAbilityPolicy::is_always_approval( $del ) && is_callable( $del->get_meta_item( 'ys_validate' ) ) && is_callable( $del->get_meta_item( 'ys_preview' ) ) );
			$t_ok( '[1] post-schema-delete schema 要 post_id、meta_id、expected_hash', is_wp_error( rest_validate_value_from_schema( [ 'post_id' => 1, 'expected_hash' => 'h' ], $del->get_input_schema() ) ) && true === rest_validate_value_from_schema( [ 'post_id' => 1, 'meta_id' => 2, 'expected_hash' => 'h' ], $del->get_input_schema() ) );
		}
	}

	/* ───── 2 分類法照 Rank Math ───── */
	$cin = [ 'taxonomy' => 'ysmcp03_tax', 'term_id' => $t_ct ];
	$t_ok( '[2] 前提：ysmcp03_tax 不在 YSTermTools::allowed_taxonomies()（掛在後台看不到的類型上）', ! in_array( 'ysmcp03_tax', YSTermTools::allowed_taxonomies(), true ) );
	$t_rm_over['tax_ysmcp03_tax_add_meta_box'] = null;
	$t_ok( '[2] Rank Math 設定沒有這個分類法（等於沒開 SEO 欄位）：拒絕', 'ys_mcp_rm_taxonomy_not_allowed' === $t_code( YSRankMathTermTools::get( $cin ) ) );
	$t_rm_over['tax_ysmcp03_tax_add_meta_box'] = 'off';
	$t_ok( '[2] Rank Math 關掉 SEO 欄位：拒絕', 'ys_mcp_rm_taxonomy_not_allowed' === $t_code( YSRankMathTermTools::get( $cin ) ) );
	$t_rm_over['tax_ysmcp03_tax_add_meta_box'] = 'on';
	$g2 = YSRankMathTermTools::get( $cin );
	$t_ok( '[2] Rank Math 開了：自訂文章類型的自訂分類法讀得到、rank_math_metabox=true', is_array( $g2 ) && true === ( $g2['rank_math_metabox'] ?? null ), $t_msg( $g2 ) );
	$t_ok( '[2] 權限：管理員能讀、能改', true === YSRankMathTermTools::can_read( $cin ) && true === YSRankMathTermTools::can_update( $cin + [ 'title' => 'x' ] ) );
	if ( is_array( $g2 ) ) {
		$u2 = YSRankMathTermTools::update( $cin + [ 'expected_hash' => $g2['hash'], 'title' => 'ysmcp03 自訂分類 SEO' ] );
		$t_ok( '[2] 自訂分類法寫入標題、讀回', is_array( $u2 ) && 'ysmcp03 自訂分類 SEO' === get_term_meta( $t_ct, 'rank_math_title', true ), $t_msg( $u2 ) );
	}
	$s2 = YSRankMathSocialTools::get( $cin );
	$t_ok( '[2] 社群分享（分類項目）同步放寬', is_array( $s2 ) && 'term' === $s2['target']['type'], $t_msg( $s2 ) );
	$ex = static function ( $taxes ) {
		unset( $taxes['ysmcp03_tax'] );
		return $taxes;
	};
	add_filter( 'rank_math/excluded_taxonomies', $ex );
	$t_ok( '[2] rank_math/excluded_taxonomies 拿掉的：拒絕', 'ys_mcp_rm_taxonomy_not_allowed' === $t_code( YSRankMathTermTools::get( $cin ) ) );
	remove_filter( 'rank_math/excluded_taxonomies', $ex );
	$core = static fn( $list ) => array_values( array_diff( (array) $list, [ 'ysmcp03_tax' ] ) );
	add_filter( 'ys_mcp_core_taxonomies', $core );
	$t_ok( '[2] 站方用 ys_mcp_core_taxonomies 拿掉的：拒絕', 'ys_mcp_rm_taxonomy_not_allowed' === $t_code( YSRankMathTermTools::get( $cin ) ) );
	remove_filter( 'ys_mcp_core_taxonomies', $core );
	$t_rm_over['tax_post_tag_add_meta_box'] = 'off';
	$pg = YSRankMathTermTools::get( [ 'taxonomy' => 'post_tag', 'term_id' => $t_tg ] );
	$t_ok( '[2] post_tag（Rank Math 欄位關著、在舊清單）照收、rank_math_metabox=false 並說明', is_array( $pg ) && false === ( $pg['rank_math_metabox'] ?? null ) && [] !== ( $pg['notes'] ?? [] ), $t_msg( $pg ) );
	unset( $t_rm_over['tax_post_tag_add_meta_box'] );
	$t_ok( '[2] nav_menu 照舊拒絕', 'ys_mcp_rm_taxonomy_not_allowed' === $t_code( YSRankMathTermTools::get( [ 'taxonomy' => 'nav_menu', 'term_id' => 1 ] ) ) );

	/* ───── 3 主要分類 ───── */
	$pin  = [ 'post_id' => $t_post ];
	$rows = static function ( $s ): array {
		$out = [];
		foreach ( is_array( $s ) ? $s['primary_terms'] : [] as $row ) {
			$out[ $row['taxonomy'] ] = $row;
		}
		return $out;
	};
	$s3 = YSRankMathTools::seo_get( $pin );
	$r3 = $rows( $s3 );
	$t_ok( '[3] 文章：非 public 但 Rank Math 列出的階層式分類法（ysmcp03_ptax）可設；沒被指定的非階層式（ysmcp03_ntax）不列', isset( $r3['category'], $r3['ysmcp03_ptax'] ) && ! isset( $r3['ysmcp03_ntax'] ), implode( ',', array_keys( $r3 ) ) );
	$main = (string) ( get_option( 'rank-math-options-titles' )['pt_post_primary_taxonomy'] ?? '' );
	$t_ok( '[3] used_by_rank_math 照 pt_post_primary_taxonomy（' . $main . '）', isset( $r3['ysmcp03_ptax'] ) && false === $r3['ysmcp03_ptax']['used_by_rank_math'] && ( ! isset( $r3[ $main ] ) || true === $r3[ $main ]['used_by_rank_math'] ) );
	$cpin = [ 'post_id' => $t_cpt_post ];
	$c3   = YSRankMathTools::seo_get( $cpin );
	$rc   = $rows( $c3 );
	$t_ok( '[3] 自訂文章類型：primary_terms 不是空的、列出掛的項目', isset( $rc['ysmcp03_tax'], $rc['ysmcp03_ptax'] ) && 2 === count( $rc['ysmcp03_ptax']['assigned'] ) && false === $rc['ysmcp03_ptax']['used_by_rank_math'], $t_msg( $c3 ) );
	$t_rm_over['pt_ysmcp03_cpt_primary_taxonomy'] = 'ysmcp03_ptax';
	$c4 = YSRankMathTools::seo_get( $cpin );
	$rc = $rows( $c4 );
	$t_ok( '[3] 設定指定 ysmcp03_ptax：used_by_rank_math 換過去', isset( $rc['ysmcp03_ptax'] ) && true === $rc['ysmcp03_ptax']['used_by_rank_math'] && false === $rc['ysmcp03_tax']['used_by_rank_math'] );
	if ( is_array( $c4 ) ) {
		$cu = YSRankMathTools::seo_update( $cpin + [ 'expected_hash' => $c4['hash'], 'primary_terms' => [ 'ysmcp03_ptax' => $t_pt2 ] ] );
		$t_ok( '[3] 自訂文章類型寫主要分類、讀回', is_array( $cu ) && (string) $t_pt2 === get_post_meta( $t_cpt_post, 'rank_math_primary_ysmcp03_ptax', true ), $t_msg( $cu ) );
		$c5 = YSRankMathTools::seo_get( $cpin );
		$t_ok( '[3] seo-get 讀回主要項目與名稱', $t_pt2 === ( $rows( $c5 )['ysmcp03_ptax']['term_id'] ?? 0 ) && $t_tag . '-p2' === ( $rows( $c5 )['ysmcp03_ptax']['name'] ?? '' ) );
	}
	unset( $t_rm_over['pt_ysmcp03_cpt_primary_taxonomy'] );
	$t_rm_over['pt_post_primary_taxonomy'] = 'ysmcp03_ntax';
	$s4 = YSRankMathTools::seo_get( $pin );
	$r4 = $rows( $s4 );
	$t_ok( '[3] 設定指定非階層式 ysmcp03_ntax：可設、used_by_rank_math=true、category 變 false', isset( $r4['ysmcp03_ntax'] ) && true === $r4['ysmcp03_ntax']['used_by_rank_math'] && isset( $r4['category'] ) && false === $r4['category']['used_by_rank_math'] );
	if ( is_array( $s4 ) ) {
		$nu = YSRankMathTools::seo_update( $pin + [ 'expected_hash' => $s4['hash'], 'primary_terms' => [ 'ysmcp03_ntax' => $t_nt ] ] );
		$t_ok( '[3] 非階層式寫主要分類', is_array( $nu ) && (string) $t_nt === get_post_meta( $t_post, 'rank_math_primary_ysmcp03_ntax', true ), $t_msg( $nu ) );
	}
	$t_rm_over['pt_post_primary_taxonomy'] = 'off';
	$r5 = $rows( YSRankMathTools::seo_get( $pin ) );
	$t_ok( '[3] 設定 off：沒有分類法標 used_by_rank_math、ysmcp03_ntax 不列', ! isset( $r5['ysmcp03_ntax'] ) && [] === array_filter( $r5, static fn( $r ) => $r['used_by_rank_math'] ) );
	unset( $t_rm_over['pt_post_primary_taxonomy'] );
	$t_ok( '[3] post_tag 照舊不能設主要分類', 'ys_mcp_rm_primary_taxonomy' === $t_code( YSRankMathTools::seo_update( $pin + [ 'expected_hash' => YSRankMathTools::seo_get( $pin )['hash'], 'primary_terms' => [ 'post_tag' => $t_tg ] ] ) ) );

	/* ───── 4 分類項目 advanced_robots ───── */
	$kin = [ 'taxonomy' => 'category', 'term_id' => $t_cat ];
	$k   = YSRankMathTermTools::get( $kin );
	$kh  = is_array( $k ) ? $k['hash'] : '';
	$t_ok( '[4] 讀取：advanced_robots 預設', is_array( $k ) && 'default' === $k['advanced_robots']['source'] );
	$kbad = static fn( $adv ): string => $t_code( YSRankMathTermTools::update( $kin + [ 'expected_hash' => $kh, 'advanced_robots' => $adv ] ) );
	$t_ok( '[4] 不認得的鍵拒絕', 'ys_mcp_rm_advanced_invalid' === $kbad( [ 'max-foo' => 1 ] ) );
	$t_ok( '[4] max-snippet 小於 -1 拒絕', 'ys_mcp_rm_advanced_invalid' === $kbad( [ 'max-snippet' => -2 ] ) );
	$t_ok( '[4] max-video-preview 不是數字拒絕', 'ys_mcp_rm_advanced_invalid' === $kbad( [ 'max-video-preview' => 'abc' ] ) );
	$t_ok( '[4] max-image-preview 不認得拒絕', 'ys_mcp_rm_advanced_invalid' === $kbad( [ 'max-image-preview' => 'huge' ] ) );
	$t_ok( '[4] 不是物件拒絕', 'ys_mcp_rm_advanced_invalid' === $kbad( 'max-snippet:1' ) );
	$t_ok( '[4] 空物件拒絕（要清掉用 reset）', 'ys_mcp_rm_empty' === $kbad( [] ) );
	$t_ok( '[4] 同時給值又 reset 拒絕', 'ys_mcp_rm_bad_reset' === $t_code( YSRankMathTermTools::update( $kin + [ 'expected_hash' => $kh, 'advanced_robots' => [ 'max-snippet' => 1 ], 'reset' => [ 'advanced_robots' ] ] ) ) );
	$in4 = $kin + [
		'expected_hash'   => $kh,
		'advanced_robots' => [ 'max-snippet' => 50, 'max-video-preview' => -1, 'max-image-preview' => 'standard' ],
		'robots'          => [ 'index', 'follow' ],
	];
	$t_ok( '[4] 改或 reset advanced_robots 要核准', true === YSRankMathTermTools::approval_when( $kin + [ 'advanced_robots' => [ 'max-snippet' => 1 ] ] ) && true === YSRankMathTermTools::approval_when( $kin + [ 'reset' => [ 'advanced_robots' ] ] ) && false === YSRankMathTermTools::approval_when( $kin + [ 'title' => 'x' ] ) );
	$pv4 = YSRankMathTermTools::preview( $in4 );
	$adv_row = [];
	foreach ( $pv4['rows'] as $row ) {
		if ( 'advanced_robots' === $row['label'] ) {
			$adv_row = $row;
		}
	}
	$t_ok( '[4] 預覽列出 advanced_robots 前 → 後（warning）', false !== strpos( (string) ( $adv_row['value'] ?? '' ), ' → ' ) && false !== strpos( (string) ( $adv_row['value'] ?? '' ), 'max-snippet: 50' ) && 'warning' === ( $adv_row['tone'] ?? '' ), $t_msg( $pv4 ) );
	$t_ok(
		'[4] 沒有 rank_math_onpage_advanced：不能改 advanced_robots，但能改標題',
		$t_without( 'rank_math_onpage_advanced', static fn() => is_wp_error( YSRankMathTermTools::can_update( $kin + [ 'advanced_robots' => [ 'max-snippet' => 1 ] ] ) ) && true === YSRankMathTermTools::can_update( $kin + [ 'title' => 'x' ] ) )
	);
	$plan_n = YSRankMathTermTools::plan( $kin + [ 'expected_hash' => $kh, 'robots' => [ 'noindex' ], 'advanced_robots' => [ 'max-snippet' => 5 ] ] );
	$t_ok( '[4] noindex 時另給 advanced_robots：警告不會輸出', is_array( $plan_n ) && false !== strpos( implode( "\n", $plan_n['warn'] ), 'advanced_robots' ), $t_msg( $plan_n ) );
	$w4 = YSRankMathTermTools::update( $in4 );
	$t_ok( '[4] 寫入：term meta 是關聯陣列、值是字串', is_array( $w4 ) && [ 'max-snippet' => '50', 'max-video-preview' => '-1', 'max-image-preview' => 'standard' ] === get_term_meta( $t_cat, 'rank_math_advanced_robots', true ), $t_msg( $w4 ) );
	$k2 = YSRankMathTermTools::get( $kin );
	$t_ok( '[4] get 讀回 source=meta、hash 對上', is_array( $k2 ) && is_array( $w4 ) && 'meta' === $k2['advanced_robots']['source'] && $k2['hash'] === $w4['hash'] );
	$t_ok( '[4] 舊 hash 拒絕', 'ys_mcp_rm_content_changed' === $t_code( YSRankMathTermTools::update( $kin + [ 'expected_hash' => $kh, 'advanced_robots' => [ 'max-snippet' => 1 ] ] ) ) );
	$pp = $t_paper( [ 'cat' => $t_cat ] );
	if ( null === $pp ) {
		$t_skip_it( '[4] Rank Math 實際算出的 robots', '這版 Rank Math 沒有 Paper 類別' );
	} else {
		$t_ok( '[4] Rank Math 實際算出的分類彙整頁 robots 有 max-snippet:50、max-image-preview:standard', false !== strpos( $pp['robots'], 'max-snippet:50' ) && false !== strpos( $pp['robots'], 'max-image-preview:standard' ) && false === strpos( $pp['robots'], 'noindex' ), $pp['robots'] );
	}
	if ( is_array( $k2 ) ) {
		$r4x = YSRankMathTermTools::update( $kin + [ 'expected_hash' => $k2['hash'], 'reset' => [ 'advanced_robots', 'robots' ] ] );
		$t_ok( '[4] reset advanced_robots：meta 刪掉、回到預設', is_array( $r4x ) && '' === get_term_meta( $t_cat, 'rank_math_advanced_robots', true ) && 'default' === YSRankMathTermTools::get( $kin )['advanced_robots']['source'], $t_msg( $r4x ) );
	}

	/* ───── 5 作者彙整頁 ───── */
	$ain = [ 'user_id' => $t_author ];
	$a5  = YSRankMathAuthorTools::get( $ain );
	$ah  = is_array( $a5 ) ? $a5['hash'] : '';
	$t_ok(
		'[5] 讀取：使用者資訊（不回 Email）、彙整開著、來源標示、hash',
		is_array( $a5 ) && $t_author === $a5['user']['id'] && ! isset( $a5['user']['email'] ) && false === strpos( (string) wp_json_encode( $a5 ), '@example.invalid' )
			&& true === $a5['author_archive']['enabled'] && 'template' === $a5['title']['source'] && 'template' === $a5['description']['source']
			&& in_array( $a5['robots']['source'], [ 'template', 'default' ], true ) && 'default' === $a5['canonical_url']['source'] && 32 === strlen( $ah ) && 1 === $a5['user']['post_count'],
		$t_msg( $a5 )
	);
	$t_ok( '[5] 不存在的使用者', 'ys_mcp_rm_user_not_found' === $t_code( YSRankMathAuthorTools::get( [ 'user_id' => 999999999 ] ) ) );
	$o5 = YSRankMathAuthorTools::get( [ 'user_id' => $t_other ] );
	$t_ok( '[5] 沒有文章的作者：post_count=0、說明彙整頁會 404', is_array( $o5 ) && 0 === $o5['user']['post_count'] && false !== strpos( implode( "\n", $o5['notes'] ?? [] ), '404' ), $t_msg( $o5 ) );
	$abad = static fn( array $more ): string => $t_code( YSRankMathAuthorTools::update( $ain + [ 'expected_hash' => $ah ] + $more ) );
	$t_ok( '[5] hash 不對拒絕', 'ys_mcp_rm_content_changed' === $t_code( YSRankMathAuthorTools::update( $ain + [ 'expected_hash' => 'x', 'title' => 'a' ] ) ) );
	$t_ok( '[5] 空標題拒絕', 'ys_mcp_rm_empty' === $abad( [ 'title' => '  ' ] ) );
	$t_ok( '[5] 標題太長拒絕', 'ys_mcp_rm_too_long' === $abad( [ 'title' => str_repeat( '長', 121 ) ] ) );
	$t_ok( '[5] 描述太長拒絕', 'ys_mcp_rm_too_long' === $abad( [ 'description' => str_repeat( '長', 321 ) ] ) );
	$t_ok( '[5] 焦點關鍵字超過 5 個拒絕', 'ys_mcp_rm_too_many_keywords' === $abad( [ 'focus_keywords' => [ 'a', 'b', 'c', 'd', 'e', 'f' ] ] ) );
	$t_ok( '[5] 焦點關鍵字空的拒絕', 'ys_mcp_rm_empty' === $abad( [ 'focus_keywords' => [ ' ', '' ] ] ) );
	$t_ok( '[5] 麵包屑空的拒絕', 'ys_mcp_rm_empty' === $abad( [ 'breadcrumb_title' => ' ' ] ) );
	$t_ok( '[5] robots 不認得拒絕', 'ys_mcp_rm_robots_invalid' === $abad( [ 'robots' => [ 'bogus' ] ] ) );
	$t_ok( '[5] robots 矛盾拒絕', 'ys_mcp_rm_robots_conflict' === $abad( [ 'robots' => [ 'index', 'noindex' ] ] ) );
	$t_ok( '[5] robots 空的拒絕（要用 reset）', 'ys_mcp_rm_empty' === $abad( [ 'robots' => [] ] ) );
	$t_ok( '[5] canonical 指到別站拒絕', 'ys_mcp_rm_canonical_offsite' === $abad( [ 'canonical_url' => 'https://example.com/x' ] ) );
	$t_ok( '[5] canonical 不是網址拒絕', 'ys_mcp_rm_canonical_invalid' === $abad( [ 'canonical_url' => 'javascript:alert(1)' ] ) );
	$t_ok( '[5] advanced_robots 格式不對拒絕', 'ys_mcp_rm_advanced_invalid' === $abad( [ 'advanced_robots' => [ 'max-snippet' => 'abc' ] ] ) );
	$t_ok( '[5] reset 不認得的欄位拒絕', 'ys_mcp_rm_bad_reset' === $abad( [ 'reset' => [ 'bogus' ] ] ) );
	$t_ok( '[5] 同時給值又 reset 拒絕', 'ys_mcp_rm_bad_reset' === $abad( [ 'title' => 'x', 'reset' => [ 'title' ] ] ) );
	$t_ok( '[5] 沒有要改的欄位', 'ys_mcp_rm_nothing' === $abad( [] ) );
	$t_ok( '[5] validate 與執行同一套檢查', 'ys_mcp_rm_empty' === $t_code( YSRankMathAuthorTools::validate( $ain + [ 'expected_hash' => $ah, 'title' => ' ' ] ) ) && true === YSRankMathAuthorTools::validate( $ain + [ 'expected_hash' => $ah, 'title' => 'ysmcp03' ] ) );
	$t_ok(
		'[5] 要核准：robots、advanced_robots、canonical_url（含 reset）；標題、麵包屑不用',
		YSRankMathAuthorTools::approval_when( $ain + [ 'robots' => [ 'index' ] ] ) && YSRankMathAuthorTools::approval_when( $ain + [ 'canonical_url' => home_url( '/' ) ] )
			&& YSRankMathAuthorTools::approval_when( $ain + [ 'advanced_robots' => [ 'max-snippet' => 1 ] ] ) && YSRankMathAuthorTools::approval_when( $ain + [ 'reset' => [ 'canonical_url' ] ] )
			&& ! YSRankMathAuthorTools::approval_when( $ain + [ 'title' => 'x', 'breadcrumb_title' => 'y' ] )
	);
	$pv5   = YSRankMathAuthorTools::preview( $ain + [ 'expected_hash' => $ah, 'title' => 'ysmcp03 作者 SEO', 'robots' => [ 'index', 'follow' ] ] );
	$prow  = [];
	foreach ( $pv5['rows'] ?? [] as $row ) {
		$prow[ $row['label'] ] = $row;
	}
	$t_ok( '[5] 預覽：每個欄位前 → 後、robots 標 warning', isset( $prow['title'], $prow['robots'] ) && false !== strpos( $prow['title']['value'], ' → ysmcp03 作者 SEO' ) && 'warning' === ( $prow['robots']['tone'] ?? '' ) && false !== strpos( (string) $pv5['summary'], $t_tag ), $t_msg( $pv5 ) );
	$pv5b = YSRankMathAuthorTools::preview( $ain + [ 'expected_hash' => 'x', 'title' => 'a' ] );
	$t_ok( '[5] 預覽：輸入有誤時說明會被拒絕', [] !== ( $pv5b['warnings'] ?? [] ) );
	$t_ok( '[5] 沒有 rank_math_onpage_general：能讀、不能改標題', $t_without( 'rank_math_onpage_general', static fn() => true === YSRankMathAuthorTools::can_read( $ain ) && is_wp_error( YSRankMathAuthorTools::can_update( $ain + [ 'title' => 'x' ] ) ) ) );
	$t_ok( '[5] 沒有 rank_math_onpage_advanced：能改標題、不能改 robots／canonical', $t_without( 'rank_math_onpage_advanced', static fn() => true === YSRankMathAuthorTools::can_update( $ain + [ 'title' => 'x' ] ) && is_wp_error( YSRankMathAuthorTools::can_update( $ain + [ 'robots' => [ 'index' ] ] ) ) && is_wp_error( YSRankMathAuthorTools::can_update( $ain + [ 'canonical_url' => home_url( '/' ) ] ) ) ) );
	wp_set_current_user( $t_other );
	$deny_read = YSRankMathAuthorTools::can_read( $ain );
	$deny_upd  = YSRankMathAuthorTools::can_update( $ain + [ 'title' => 'x' ] );
	wp_set_current_user( $t_admin );
	$t_ok( '[5] 別的使用者（沒有 edit_user）：不能讀也不能改', 'ys_mcp_forbidden' === $t_code( $deny_read ) && 'ys_mcp_forbidden' === $t_code( $deny_upd ) );
	$t_ok( '[5] 管理員能讀能改', true === YSRankMathAuthorTools::can_read( $ain ) && true === YSRankMathAuthorTools::can_update( $ain + [ 'robots' => [ 'index' ] ] ) );

	$t_rm_over['disable_author_archives'] = 'on';
	$ad = YSRankMathAuthorTools::get( $ain );
	$t_ok( '[5] 彙整關掉：照樣能讀、enabled=false、有說明', is_array( $ad ) && false === $ad['author_archive']['enabled'] && '' !== (string) ( $ad['author_archive']['note'] ?? '' ) );
	$t_ok( '[5] 彙整關掉：寫入拒絕（validate 也擋）', 'ys_mcp_rm_author_archive_disabled' === $abad( [ 'title' => 'x' ] ) && 'ys_mcp_rm_author_archive_disabled' === $t_code( YSRankMathAuthorTools::validate( $ain + [ 'expected_hash' => $ah, 'title' => 'x' ] ) ) );
	unset( $t_rm_over['disable_author_archives'] );
	$t_rm_over['author_add_meta_box'] = 'off';
	$am = YSRankMathAuthorTools::get( $ain );
	$t_ok( '[5] Rank Math 作者 SEO 欄位關掉：能讀、metabox=false、寫入拒絕', is_array( $am ) && false === $am['author_archive']['metabox'] && 'ys_mcp_rm_author_metabox_off' === $abad( [ 'title' => 'x' ] ) );
	unset( $t_rm_over['author_add_meta_box'] );

	$canon = add_query_arg( 'ysmcp03c', '1', get_author_posts_url( $t_author ) );
	$in5   = $ain + [
		'expected_hash'    => $ah,
		'title'            => 'ysmcp03 作者標題 %sep% %sitename%',
		'description'      => "ysmcp03 作者描述\n第二行 <b>粗</b>",
		'focus_keywords'   => [ '作者', 'ysmcp03' ],
		'breadcrumb_title' => 'ysmcp03 作者短名',
		'robots'           => [ 'index', 'follow' ],
		'advanced_robots'  => [ 'max-snippet' => 30, 'max-image-preview' => 'large' ],
		'canonical_url'    => $canon,
	];
	$w5    = YSRankMathAuthorTools::update( $in5 );
	$um    = static fn( string $k ) => get_user_meta( $t_author, $k, true );
	$t_ok(
		'[5] 寫入：user meta 讀回（標籤拿掉、換行收空白、變數保留、robots 陣列、advanced 關聯陣列）',
		is_array( $w5 ) && 'ysmcp03 作者標題 %sep% %sitename%' === $um( 'rank_math_title' ) && 'ysmcp03 作者描述 第二行 粗' === $um( 'rank_math_description' )
			&& '作者,ysmcp03' === $um( 'rank_math_focus_keyword' ) && 'ysmcp03 作者短名' === $um( 'rank_math_breadcrumb_title' ) && [ 'index', 'follow' ] === $um( 'rank_math_robots' )
			&& [ 'max-snippet' => '30', 'max-image-preview' => 'large' ] === $um( 'rank_math_advanced_robots' ) && $canon === $um( 'rank_math_canonical_url' ),
		$t_msg( $w5 )
	);
	$w5w = is_array( $w5 ) ? implode( "\n", $w5['warnings'] ) : '';
	$t_ok( '[5] canonical 指向別頁有警告、清了網站地圖快取', false !== strpos( $w5w, 'canonical' ) && true === ( $w5['sitemap_cleared'] ?? null ), $w5w );
	$a6 = YSRankMathAuthorTools::get( $ain );
	$t_ok( '[5] get 讀回 source=meta、hash 對上', is_array( $a6 ) && is_array( $w5 ) && 'meta' === $a6['title']['source'] && 'meta' === $a6['robots']['source'] && 'meta' === $a6['advanced_robots']['source'] && 'meta' === $a6['canonical_url']['source'] && 'meta' === $a6['breadcrumb_title']['source'] && $a6['hash'] === $w5['hash'] );
	$t_ok( '[5] 舊 hash 拒絕', 'ys_mcp_rm_content_changed' === $t_code( YSRankMathAuthorTools::update( $ain + [ 'expected_hash' => $ah, 'title' => 'x' ] ) ) );
	$pa = $t_paper( [ 'author' => $t_author ] );
	if ( null === $pa ) {
		$t_skip_it( '[5] Rank Math 實際算出的作者頁 robots／canonical', '這版 Rank Math 沒有 Paper 類別' );
	} else {
		$t_ok( '[5] Rank Math 實際算出的作者頁 robots 是 index 並帶 max-snippet:30', false !== strpos( $pa['robots'], 'max-snippet:30' ) && false === strpos( $pa['robots'], 'noindex' ), $pa['robots'] );
		$t_ok( '[5] Rank Math 實際算出的作者頁 canonical 是自訂值', $canon === $pa['canonical'], $pa['canonical'] );
		$t_ok( '[5] Rank Math 實際算出的作者頁標題是自訂值（變數已展開）', 0 === strpos( $pa['title'], 'ysmcp03 作者標題 ' ) && false === strpos( $pa['title'], '%' ), $pa['title'] );
	}
	// 讀回不一致：寫入後讀到的描述被別的外掛改掉 → 還原原值。
	$armed = false;
	$arm   = static function ( $mid, $oid ) use ( &$armed, $t_author ) {
		unset( $mid );
		if ( (int) $oid === $t_author ) {
			$armed = true;
		}
	};
	$fake  = static function ( $value, $oid, $key ) use ( &$armed, $t_author ) {
		return ( $armed && (int) $oid === $t_author && 'rank_math_description' === $key ) ? [ 'ysmcp03 被別的外掛改寫' ] : $value;
	};
	add_action( 'updated_user_meta', $arm, 10, 2 );
	add_action( 'added_user_meta', $arm, 10, 2 );
	add_filter( 'get_user_metadata', $fake, 10, 3 );
	$rf = is_array( $a6 ) ? YSRankMathAuthorTools::update( $ain + [ 'expected_hash' => $a6['hash'], 'description' => 'ysmcp03 會被還原' ] ) : null;
	remove_filter( 'get_user_metadata', $fake, 10 );
	remove_action( 'updated_user_meta', $arm, 10 );
	remove_action( 'added_user_meta', $arm, 10 );
	wp_cache_delete( $t_author, 'user_meta' );
	$t_ok( '[5] 讀回不一致：回 readback_failed、已還原原值', 'ys_mcp_rm_readback_failed' === $t_code( $rf ) && 'ysmcp03 作者描述 第二行 粗' === $um( 'rank_math_description' ), $t_msg( $rf ) );

	/* ───── 6 社群分享 user_id ───── */
	$uin = [ 'user_id' => $t_author ];
	$t_ok( '[6] 對象只能擇一（user_id 加 post_id 或分類項目）', 'ys_mcp_rm_social_target' === $t_code( YSRankMathSocialTools::get( $uin + [ 'post_id' => $t_post ] ) ) && 'ys_mcp_rm_social_target' === $t_code( YSRankMathSocialTools::get( $uin + [ 'taxonomy' => 'category', 'term_id' => $t_cat ] ) ) );
	$t_ok( '[6] 不存在的使用者', 'ys_mcp_rm_user_not_found' === $t_code( YSRankMathSocialTools::get( [ 'user_id' => 999999999 ] ) ) );
	$ug = YSRankMathSocialTools::get( $uin );
	$t_ok( '[6] 使用者讀取：target=user、沒有卡片類型、預設、不回 Email', is_array( $ug ) && 'user' === $ug['target']['type'] && $t_author === $ug['target']['id'] && ! isset( $ug['twitter']['card_type'] ) && 'default' === $ug['facebook']['title']['source'] && false === strpos( (string) wp_json_encode( $ug ), '@example.invalid' ), $t_msg( $ug ) );
	$uh = is_array( $ug ) ? $ug['hash'] : '';
	$t_ok( '[6] 使用者不能改卡片類型', 'ys_mcp_rm_social_card_user' === $t_code( YSRankMathSocialTools::update( $uin + [ 'expected_hash' => $uh, 'twitter_card_type' => 'summary' ] ) ) );
	$t_ok( '[6] 沒有 rank_math_onpage_social：能讀不能改', $t_without( 'rank_math_onpage_social', static fn() => true === YSRankMathSocialTools::can_read( $uin ) && is_wp_error( YSRankMathSocialTools::can_update( $uin ) ) ) );
	wp_set_current_user( $t_other );
	$deny6 = YSRankMathSocialTools::can_read( $uin );
	wp_set_current_user( $t_admin );
	$t_ok( '[6] 別的使用者（沒有 edit_user）不能讀', 'ys_mcp_forbidden' === $t_code( $deny6 ) );
	$t_rm_over['disable_author_archives'] = 'on';
	$t_ok( '[6] 彙整關掉：寫入拒絕', 'ys_mcp_rm_author_archive_disabled' === $t_code( YSRankMathSocialTools::update( $uin + [ 'expected_hash' => $uh, 'facebook_title' => 'x' ] ) ) );
	unset( $t_rm_over['disable_author_archives'] );
	$uu = YSRankMathSocialTools::update( $uin + [ 'expected_hash' => $uh, 'facebook_title' => 'ysmcp03 作者分享', 'facebook_description' => 'ysmcp03 作者分享描述' ] );
	$t_ok( '[6] 寫入 user meta', is_array( $uu ) && 'ysmcp03 作者分享' === get_user_meta( $t_author, 'rank_math_facebook_title', true ) && 'ysmcp03 作者分享描述' === get_user_meta( $t_author, 'rank_math_facebook_description', true ), $t_msg( $uu ) );
	$ug2 = YSRankMathSocialTools::get( $uin );
	$t_ok( '[6] get 讀回 source=meta、hash 對上', is_array( $ug2 ) && is_array( $uu ) && 'meta' === $ug2['facebook']['title']['source'] && $ug2['hash'] === $uu['hash'] );
	$uw = is_array( $ug2 ) ? YSRankMathSocialTools::update( $uin + [ 'expected_hash' => $ug2['hash'], 'twitter_use_facebook' => false ] ) : null;
	$t_ok( '[6] 使用者改 X 沿用：有作者頁的說明警告', is_array( $uw ) && false !== strpos( implode( "\n", $uw['warnings'] ), 'author_page' ), $t_msg( $uw ) );

	/* ───── 9 前台：作者頁（趁值還在） ───── */
	[ $code9, $html9 ] = $t_fetch( get_author_posts_url( $t_author ) );
	$how9 = '訪客';
	if ( 404 === $code9 ) {
		// 有的站對訪客擋作者彙整（防使用者名稱外洩，回 404）；改用跑測具的管理員登入狀態再抓一次。
		[ $code9, $html9 ] = $t_fetch( get_author_posts_url( $t_author ), true );
		$how9 = '管理員登入（訪客 404）';
	}
	if ( 200 !== $code9 ) {
		$t_skip_it( '[9] 作者頁前台', '抓不到：' . $code9 . ' ' . substr( $html9, 0, 80 ) );
	} else {
		$t_ok( '[9] 作者頁 <title> 是剛寫的作者標題（變數已展開；' . $how9 . '）', (bool) preg_match( '/<title>ysmcp03 作者標題 (?!%sep%)[^<]+<\/title>/u', $html9 ) );
		$t_ok( '[9] 作者頁 og:title 是剛寫的分享標題（' . $how9 . '）', (bool) preg_match( '/<meta property="og:title" content="ysmcp03 作者分享"/u', $html9 ) );
	}

	if ( is_array( $uw ) ) {
		$ur = YSRankMathSocialTools::update( $uin + [ 'expected_hash' => $uw['hash'], 'reset' => [ 'facebook_title', 'facebook_description', 'twitter_use_facebook' ] ] );
		$t_ok( '[6] reset：user meta 清掉', is_array( $ur ) && '' === get_user_meta( $t_author, 'rank_math_facebook_title', true ) && '' === get_user_meta( $t_author, 'rank_math_twitter_use_facebook', true ) );
	}
	$a7 = YSRankMathAuthorTools::get( $ain );
	if ( is_array( $a7 ) ) {
		$r5 = YSRankMathAuthorTools::update( $ain + [ 'expected_hash' => $a7['hash'], 'reset' => [ 'title', 'description', 'focus_keywords', 'breadcrumb_title', 'robots', 'advanced_robots', 'canonical_url' ] ] );
		$left = array_filter( [ 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword', 'rank_math_breadcrumb_title', 'rank_math_robots', 'rank_math_advanced_robots', 'rank_math_canonical_url' ], static fn( $k ) => metadata_exists( 'user', $t_author, $k ) );
		$t_ok( '[5] reset 全部：user meta 都刪掉、回到模板', is_array( $r5 ) && [] === array_values( $left ) && 'template' === YSRankMathAuthorTools::get( $ain )['title']['source'], implode( ',', $left ) . ' ' . $t_msg( $r5 ) );
	}

	/* ───── 7 結構化資料 ───── */
	if ( ! $rich ) {
		$t_skip_it( '[7] 結構化資料', 'Schema 模組沒開' );
	} else {
		$sin = [ 'post_id' => $t_sp ];
		$g7  = YSRankMathTools::schema_get( $sin );
		$bl  = [];
		foreach ( is_array( $g7 ) ? ( $g7['blocks'] ?? [] ) : [] as $b ) {
			$bl[ $b['block'] ] = $b;
		}
		$t_ok( '[7] schema-get 列出內容裡的 FAQ、HowTo 區塊（含 core/group 裡的）', isset( $bl['rank-math/faq-block'], $bl['rank-math/howto-block'] ) && 2 === $bl['rank-math/faq-block']['items'] && 2 === $bl['rank-math/howto-block']['items'], $t_msg( $g7 ) );
		$h7 = is_array( $g7 ) ? $g7['hash'] : '';
		$t_ok( '[7] HowTo 不收成 meta：回區塊用法', 'ys_mcp_rm_schema_block_type' === $t_code( YSRankMathTools::schema_update( $sin + [ 'expected_hash' => $h7, 'type' => 'HowTo', 'data' => [ 'name' => 'x' ] ] ) ) );
		$t_ok( '[7] 不認得的類型拒絕', 'ys_mcp_rm_schema_type' === $t_code( YSRankMathTools::schema_update( $sin + [ 'expected_hash' => $h7, 'type' => 'Foo', 'data' => [ 'name' => 'x' ] ] ) ) );
		$add = static function ( string $type, array $data, string $hash ) use ( $sin ) {
			return YSRankMathTools::schema_update( $sin + [ 'expected_hash' => $hash, 'type' => $type, 'data' => $data ] );
		};
		$row_of = static function ( $res ): array {
			$m = is_array( $res ) ? get_metadata_by_mid( 'post', (int) $res['meta_id'] ) : false;
			return $m ? [ (string) $m->meta_key, maybe_unserialize( $m->meta_value ) ] : [ '', [] ];
		};
		$b7 = $add( 'Book', [ 'name' => 'ysmcp03 書名' ], $h7 );
		[ $bk, $bv ] = $row_of( $b7 );
		$t_ok( '[7] 新增 Book：rank_math_schema_Book、metadata.title=Book、主要、shortcut 指到這筆', 'rank_math_schema_Book' === $bk && 'Book' === ( $bv['metadata']['title'] ?? '' ) && ! empty( $bv['metadata']['isPrimary'] ) && (string) $b7['meta_id'] === (string) get_post_meta( $t_sp, 'rank_math_shortcode_schema_' . ( $bv['metadata']['shortcode'] ?? '' ), true ), $t_msg( $b7 ) );
		$t_ok( '[7] 新增 Book 缺 url：missing_fields 警告', is_array( $b7 ) && false !== strpos( implode( "\n", $b7['warnings'] ), 'missing_fields' ) && false !== strpos( implode( "\n", $b7['warnings'] ), 'url' ), $t_msg( $b7 ) );
		$j7 = is_array( $b7 ) ? $add( 'JobPosting', [ 'title' => 'ysmcp03 職缺', 'datePosted' => '2026-12-01' ], $b7['hash'] ) : null;
		[ $jk, $jv ] = $row_of( $j7 );
		$t_ok( '[7] 新增 JobPosting：metadata.title=Job Posting、非主要、必要欄位齊全沒有 missing_fields', 'rank_math_schema_JobPosting' === $jk && 'Job Posting' === ( $jv['metadata']['title'] ?? '' ) && empty( $jv['metadata']['isPrimary'] ) && false === strpos( implode( "\n", $j7['warnings'] ?? [] ), 'missing_fields' ), $t_msg( $j7 ) );
		$e7 = is_array( $j7 ) ? $add( 'MusicEvent', [ 'name' => 'ysmcp03 音樂會' ], $j7['hash'] ) : null;
		[ $ek, $ev ] = $row_of( $e7 );
		$t_ok( '[7] 新增 MusicEvent（Event 子類型）：key 照 @type、metadata.title=Event、缺 startDate 警告', 'rank_math_schema_MusicEvent' === $ek && 'Event' === ( $ev['metadata']['title'] ?? '' ) && false !== strpos( implode( "\n", $e7['warnings'] ?? [] ), 'startDate' ), $t_msg( $e7 ) );
		$v7 = is_array( $e7 ) ? $add( 'SoftwareApplication', [ 'name' => 'ysmcp03 App' ], $e7['hash'] ) : null;
		[ , $vv ] = $row_of( $v7 );
		$t_ok( '[7] 新增 SoftwareApplication：metadata.title=Software', 'Software' === ( $vv['metadata']['title'] ?? '' ), $t_msg( $v7 ) );
		$r7 = is_array( $v7 ) ? $add( 'Article', [ 'headline' => 'ysmcp03' ], $v7['hash'] ) : null;
		[ , $rv ] = $row_of( $r7 );
		$t_ok( '[7] 舊類型 Article 照舊：metadata.title=Article', 'Article' === ( $rv['metadata']['title'] ?? '' ), $t_msg( $r7 ) );

		// 刪除。
		$g8 = YSRankMathTools::schema_get( $sin );
		$hd = is_array( $g8 ) ? $g8['hash'] : '';
		$jm = is_array( $j7 ) ? (int) $j7['meta_id'] : 0;
		$jsc = (string) ( $jv['metadata']['shortcode'] ?? '' );
		$din = $sin + [ 'meta_id' => $jm, 'expected_hash' => $hd ];
		$t_ok( '[7] 刪除：hash 不對拒絕', 'ys_mcp_rm_content_changed' === $t_code( YSRankMathTools::schema_delete( $sin + [ 'meta_id' => $jm, 'expected_hash' => 'x' ] ) ) );
		$other_hash = YSRankMathTools::schema_get( [ 'post_id' => $t_post ] )['hash'] ?? '';
		$t_ok( '[7] 刪除：別篇的 meta_id 拒絕', 'ys_mcp_rm_schema_not_found' === $t_code( YSRankMathTools::schema_delete( [ 'post_id' => $t_post, 'meta_id' => $jm, 'expected_hash' => $other_hash ] ) ) );
		$t_ok( '[7] 刪除：不存在的 meta_id 拒絕', 'ys_mcp_rm_schema_not_found' === $t_code( YSRankMathTools::schema_delete( $sin + [ 'meta_id' => 999999999, 'expected_hash' => $hd ] ) ) );
		$t_ok( '[7] 刪除：validate 通過（與執行共用檢查）', true === YSRankMathTools::validate_schema_delete( $din ) && 'ys_mcp_rm_content_changed' === $t_code( YSRankMathTools::validate_schema_delete( $sin + [ 'meta_id' => $jm, 'expected_hash' => 'x' ] ) ) );
		$pv7 = YSRankMathTools::preview_schema_delete( $din );
		$pv7j = (string) wp_json_encode( $pv7, JSON_UNESCAPED_UNICODE );
		$t_ok( '[7] 刪除預覽：寫出類型、標題、meta_id，標 danger', false !== strpos( $pv7j, 'JobPosting' ) && false !== strpos( $pv7j, 'Job Posting' ) && false !== strpos( $pv7j, (string) $jm ) && false !== strpos( $pv7j, '"danger"' ), $pv7j );
		$t_ok( '[7] 沒有 rank_math_onpage_snippet：不能刪', $t_without( 'rank_math_onpage_snippet', static fn() => is_wp_error( YSRankMathTools::can_update_schema( $din ) ) ) );
		// 刪除失敗（被別的外掛擋下）：shortcut 與 rank_math_rich_snippet 還原。
		$block_del = static fn( $check, $mid ) => (int) $mid === $jm ? false : $check;
		add_filter( 'delete_post_metadata_by_mid', $block_del, 10, 2 );
		$df = YSRankMathTools::schema_delete( $din );
		remove_filter( 'delete_post_metadata_by_mid', $block_del, 10 );
		$t_ok( '[7] 刪除失敗：回錯誤、那一筆還在、shortcut 與 rich_snippet 還原', is_wp_error( $df ) && false !== get_metadata_by_mid( 'post', $jm ) && (string) $jm === (string) get_post_meta( $t_sp, 'rank_math_shortcode_schema_' . $jsc, true ) && ! metadata_exists( 'post', $t_sp, 'rank_math_rich_snippet' ), $t_msg( $df ) );
		$before_n = is_array( $g8 ) ? $g8['count'] : 0;
		$d7 = YSRankMathTools::schema_delete( $din );
		$g9 = YSRankMathTools::schema_get( $sin );
		$t_ok(
			'[7] 刪除執行：只刪那一筆、shortcut 刪掉、rank_math_rich_snippet=off、回新 hash',
			is_array( $d7 ) && false === get_metadata_by_mid( 'post', $jm ) && is_array( $g9 ) && $before_n - 1 === $g9['count'] && '' === get_post_meta( $t_sp, 'rank_math_shortcode_schema_' . $jsc, true )
				&& 'off' === get_post_meta( $t_sp, 'rank_math_rich_snippet', true ) && $d7['hash'] === $g9['hash'] && 'JobPosting' === ( $d7['deleted']['type'] ?? '' ),
			$t_msg( $d7 )
		);
		$t_ok( '[7] 刪過的再刪：hash 已變拒絕', 'ys_mcp_rm_content_changed' === $t_code( YSRankMathTools::schema_delete( $din ) ) );
		$bm  = is_array( $b7 ) ? (int) $b7['meta_id'] : 0;
		$dp  = is_array( $g9 ) ? YSRankMathTools::schema_delete( $sin + [ 'meta_id' => $bm, 'expected_hash' => $g9['hash'] ] ) : null;
		$t_ok( '[7] 刪掉主要的那筆：警告沒有主要結構化資料', is_array( $dp ) && false !== strpos( implode( "\n", $dp['warnings'] ), 'isPrimary' ), $t_msg( $dp ) );
		// 前台（Book 已刪，改看 Event 子類型）。
		[ $code7, $html7 ] = $t_fetch( (string) get_permalink( $t_sp ) );
		if ( 200 !== $code7 ) {
			$t_skip_it( '[9] 結構化資料前台', '抓不到：' . $code7 );
		} else {
			$t_ok( '[9] 文章頁 ld+json 有 SoftwareApplication（新類型）、FAQPage（區塊）、HowTo（group 裡的區塊）', false !== strpos( $html7, '"@type":"SoftwareApplication"' ) && false !== strpos( $html7, '"FAQPage"' ) && false !== strpos( $html7, '"@type":"HowTo"' ) );
		}
		// 把剩下的逐筆刪光：最後一筆回 no_schema 警告，之後 schema-get 的 note 說明 rich_snippet=off。
		$last = null;
		for ( $i = 0; $i < 10; $i++ ) {
			$gl = YSRankMathTools::schema_get( $sin );
			if ( ! is_array( $gl ) || [] === $gl['items'] ) {
				break;
			}
			$last = YSRankMathTools::schema_delete( $sin + [ 'meta_id' => (int) $gl['items'][0]['meta_id'], 'expected_hash' => $gl['hash'] ] );
			if ( ! is_array( $last ) ) {
				break;
			}
		}
		$t_ok( '[7] 刪掉最後一筆：警告 no_schema', is_array( $last ) && false !== strpos( implode( "\n", $last['warnings'] ), 'no_schema' ), $t_msg( $last ) );
		$g10 = YSRankMathTools::schema_get( $sin );
		$t_ok( '[7] 刪光後 rich_snippet=off：schema-get 的 note 說明', is_array( $g10 ) && 0 === $g10['count'] && false !== strpos( (string) $g10['note'], 'rank_math_rich_snippet' ), $t_msg( $g10 ) );
		// 指引裡的 FAQ 區塊寫法：block-insert 收得下、schema-get 認得。
		$bg = YSBlockTools::get_blocks( $sin );
		$fm = '<!-- wp:rank-math/faq-block {"questions":[{"id":"faq-q-ysmcp03","title":"ysmcp03 指引問題","content":"ysmcp03 指引回答","visible":true}]} -->'
			. '<div class="wp-block-rank-math-faq-block"><div class="rank-math-faq-item"><h3 class="rank-math-question">ysmcp03 指引問題</h3><div class="rank-math-answer">ysmcp03 指引回答</div></div></div>'
			. '<!-- /wp:rank-math/faq-block -->';
		$bi = is_array( $bg ) ? YSBlockTools::insert( $sin + [ 'expected_hash' => $bg['content_hash'], 'markup' => $fm ] ) : $bg;
		$g11 = YSRankMathTools::schema_get( $sin );
		$faqs = array_values( array_filter( is_array( $g11 ) ? $g11['blocks'] : [], static fn( $b ) => 'rank-math/faq-block' === $b['block'] ) );
		$t_ok( '[7] 指引的 FAQ 區塊寫法：block-insert 收下、schema-get 多一個 1 題的 FAQ 區塊', is_array( $bi ) && 2 === count( $faqs ) && 1 === $faqs[1]['items'], $t_msg( $bi ) );
	}

	/* ───── 8 SEO 分數 ───── */
	$s8 = YSRankMathTools::seo_get( $pin );
	$t_ok( '[8] 沒有分數：seo_score=null', is_array( $s8 ) && array_key_exists( 'seo_score', $s8 ) && null === $s8['seo_score'] );
	update_post_meta( $t_post, 'rank_math_seo_score', '72' );
	$s9 = YSRankMathTools::seo_get( $pin );
	$t_ok( '[8] 有分數：整數 72、hash 不變', is_array( $s9 ) && 72 === $s9['seo_score'] && is_array( $s8 ) && $s9['hash'] === $s8['hash'] );
} finally {
	/* ───── 清理 ───── */
	wp_set_current_user( $t_admin );
	$gone = true;
	foreach ( $t_posts as $id ) {
		$p = get_post( $id );
		if ( $p && 0 === strpos( $p->post_title, 'ysmcp03-130a-' ) ) {
			wp_delete_post( $id, true );
		}
		$gone = $gone && null === get_post( $id );
	}
	foreach ( $t_terms as [ $id, $tax ] ) {
		$t = get_term( $id, $tax );
		if ( $t instanceof WP_Term && 0 === strpos( $t->name, 'ysmcp03-130a-' ) ) {
			wp_delete_term( $id, $tax );
		}
		$gone = $gone && ! get_term( $id, $tax ) instanceof WP_Term;
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $t_users as $id ) {
		$u = get_userdata( $id );
		if ( $u && 0 === strpos( $u->user_login, 'ysmcp03-130a-' ) ) {
			wp_delete_user( $id );
		}
		clean_user_cache( $id );
		$gone = $gone && false === get_userdata( $id );
	}
	unregister_taxonomy( 'ysmcp03_tax' );
	unregister_taxonomy( 'ysmcp03_ptax' );
	unregister_taxonomy( 'ysmcp03_ntax' );
	foreach ( [ 'ysmcp03_tax', 'ysmcp03_ptax', 'ysmcp03_ntax' ] as $t_tax ) {
		delete_option( $t_tax . '_children' ); // 有階層的分類法，WordPress 會存一筆階層快取。
	}
	unregister_post_type( 'ysmcp03_cpt' );
	remove_filter( 'option_rank-math-options-titles', $t_rm_filter, PHP_INT_MAX );
	$t_ok( '[清理] 測試文章、分類項目、使用者都刪掉', $gone );
	$t_ok( '[清理] Rank Math 設定與模組清單沒有被改', md5( (string) maybe_serialize( get_option( 'rank-math-options-titles' ) ) ) === $t_opt_md5 && md5( (string) maybe_serialize( get_option( 'rank_math_modules' ) ) ) === $t_mod_md5 );
	remove_filter( 'pre_http_request', $t_http, PHP_INT_MAX );
	remove_filter( 'pre_wp_mail', $t_mail, PHP_INT_MAX );
	echo 'INFO 擋掉的對外請求：' . $t_blocked . " 筆\n";
	echo "小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
	if ( $t_fail > 0 ) {
		exit( 1 );
	}
}
