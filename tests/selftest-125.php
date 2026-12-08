<?php
/**
 * YS MCP 1.2.5 自我測試：Rank Math 社群分享、麵包屑標題、基石內容、主要分類。
 *
 * 用法（DEV，要裝並啟用 Rank Math）：wp eval-file <外掛目錄>/tests/selftest-125.php --user=<管理員>
 *
 * 涵蓋（編號＝測項分組）：
 * 1 註冊：rankmath-social-get／social-update 有註冊，輸入 schema 收得下文章與分類項目兩種寫法。
 * 2 social（文章）：對象擇一、讀預設（source=default、X 沿用 Facebook）、hash 樂觀鎖、寫 Facebook 標題／描述／圖片（網址與 ID 一起寫）、
 *   X 沒關沿用時改 X 欄位有警告、關掉沿用＋卡片類型、小圖警告、不是圖片的媒體拒絕、空字串拒絕、reset 清掉、讀回值；
 *   權限：沒有 rank_math_onpage_social 不能改、但能讀。
 * 3 social（分類項目）：讀寫 Facebook 標題、卡片類型拒絕、reset。
 * 4 post-seo：breadcrumb_title、pillar_content、primary_terms（已掛／沒掛／不能設的分類法／0 清除）、reset、舊欄位照舊、
 *   網址含 %category% 時換主要分類回 permalink_changed 警告。
 * 5 term-seo：breadcrumb_title 寫入、不用核准、reset。
 * 6 前台：已發布的測試文章輸出的 og:title、og:description、og:image、twitter:card 是剛寫的值。
 *
 * 自建資料一律 ysmcp03- 前綴（文章、分類、圖片），結束時讀回名稱確認後刪除。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\RankMath\YSRankMathSocialTools;
use YangSheep\MCP\Tools\RankMath\YSRankMathTermTools;
use YangSheep\MCP\Tools\RankMath\YSRankMathTools;

$t_pass = 0;
$t_fail = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . $why ) . PHP_EOL;
};
$t_code = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() : ( is_array( $r ) ? 'array' : (string) $r );

if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
if ( ! defined( 'RANK_MATH_VERSION' ) ) {
	echo "FAIL 要先啟用 Rank Math\n";
	exit( 1 );
}

$t_tag   = 'ysmcp03-125t-' . wp_generate_password( 6, false, false );
$t_posts = [];
$t_terms = [];
$t_atts  = [];

// 測試圖片：一張 1200×630、一張 100×100，另一個非圖片附件。
$t_make_image = static function ( int $w, int $h, string $name ) use ( &$t_atts ): int {
	$up   = wp_upload_dir();
	$file = trailingslashit( $up['path'] ) . $name . '.png';
	$im   = imagecreatetruecolor( $w, $h );
	imagefill( $im, 0, 0, imagecolorallocate( $im, 40, 90, 160 ) );
	imagepng( $im, $file );
	imagedestroy( $im );
	$id = wp_insert_attachment(
		[
			'post_title'     => $name,
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
		],
		$file
	);
	require_once ABSPATH . 'wp-admin/includes/image.php';
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
	$t_atts[] = (int) $id;
	return (int) $id;
};
$t_img_big   = $t_make_image( 1200, 630, $t_tag . '-big' );
$t_img_small = $t_make_image( 100, 100, $t_tag . '-small' );
$t_up        = wp_upload_dir();
$t_txt       = trailingslashit( $t_up['path'] ) . $t_tag . '-doc.txt';
file_put_contents( $t_txt, 'ysmcp03' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
$t_doc    = (int) wp_insert_attachment( [ 'post_title' => $t_tag . '-doc', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ], $t_txt );
$t_atts[] = $t_doc;

$t_cat_a = wp_insert_term( $t_tag . '-a', 'category' );
$t_cat_b = wp_insert_term( $t_tag . '-b', 'category' );
$t_cat_c = wp_insert_term( $t_tag . '-c', 'category' );
foreach ( [ $t_cat_a, $t_cat_b, $t_cat_c ] as $t ) {
	$t_terms[] = (int) $t['term_id'];
}
[ $t_a, $t_b, $t_c ] = $t_terms;
$t_post    = (int) wp_insert_post(
	[
		'post_title'    => $t_tag . ' 社群測試',
		'post_content'  => '<p>ysmcp03 測試內容</p>',
		'post_status'   => 'publish',
		'post_type'     => 'post',
		'post_category' => [ $t_a, $t_b ],
	]
);
$t_posts[] = $t_post;

try {
	/* ───── 1 註冊 ───── */
	$abl = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'ys-mcp/rankmath-social-update' ) : null;
	$t_ok( '[1] social-get／social-update 有註冊', function_exists( 'wp_get_ability' ) && null !== wp_get_ability( 'ys-mcp/rankmath-social-get' ) && null !== $abl );
	if ( $abl ) {
		$schema = $abl->get_input_schema();
		$v1     = rest_validate_value_from_schema( [ 'post_id' => 1, 'facebook_title' => 'x', 'twitter_use_facebook' => false, 'expected_hash' => 'h' ], $schema );
		$v2     = rest_validate_value_from_schema( [ 'taxonomy' => 'category', 'term_id' => 1, 'reset' => [ 'facebook_image_id' ], 'expected_hash' => 'h' ], $schema );
		$v3     = rest_validate_value_from_schema( [ 'post_id' => 1, 'twitter_card_type' => 'player', 'expected_hash' => 'h' ], $schema );
		$t_ok( '[1] schema：文章、分類項目寫法都收；不認得的卡片類型擋', true === $v1 && true === $v2 && is_wp_error( $v3 ) );
		$seo = wp_get_ability( 'ys-mcp/rankmath-post-seo-update' );
		$v4  = $seo ? rest_validate_value_from_schema( [ 'post_id' => 1, 'breadcrumb_title' => 'x', 'pillar_content' => true, 'primary_terms' => [ 'category' => 3 ], 'reset' => [ 'breadcrumb_title' ], 'expected_hash' => 'h' ], $seo->get_input_schema() ) : null;
		$t_ok( '[1] post-seo-update schema 收新欄位', true === $v4, is_wp_error( $v4 ) ? $v4->get_error_message() : '' );
	}

	/* ───── 2 social（文章） ───── */
	$pin = [ 'post_id' => $t_post ];
	$t_ok( '[2] 對象只能擇一', 'ys_mcp_rm_social_target' === $t_code( YSRankMathSocialTools::get( [] ) ) && 'ys_mcp_rm_social_target' === $t_code( YSRankMathSocialTools::get( $pin + [ 'taxonomy' => 'category', 'term_id' => $t_a ] ) ) );
	$g = YSRankMathSocialTools::get( $pin );
	$t_ok( '[2] 預設：source=default、X 沿用 Facebook、卡片類型給全站值', is_array( $g ) && 'default' === $g['facebook']['title']['source'] && 'default' === $g['facebook']['image']['source'] && true === $g['twitter']['use_facebook']['value'] && 'default' === $g['twitter']['card_type']['source'] && 32 === strlen( $g['hash'] ) );
	$t_ok( '[2] hash 不對拒絕', 'ys_mcp_rm_content_changed' === $t_code( YSRankMathSocialTools::update( $pin + [ 'expected_hash' => 'x', 'facebook_title' => 'a' ] ) ) );
	$h = $g['hash'];
	$t_ok( '[2] 空字串拒絕', 'ys_mcp_rm_empty' === $t_code( YSRankMathSocialTools::update( $pin + [ 'expected_hash' => $h, 'facebook_title' => '  ' ] ) ) );
	$t_ok( '[2] 不是圖片的媒體拒絕', 'ys_mcp_bad_media' === $t_code( YSRankMathSocialTools::update( $pin + [ 'expected_hash' => $h, 'facebook_image_id' => $t_doc ] ) ) && 'ys_mcp_bad_media' === $t_code( YSRankMathSocialTools::update( $pin + [ 'expected_hash' => $h, 'facebook_image_id' => 999999999 ] ) ) );
	$u = YSRankMathSocialTools::update(
		$pin + [
			'expected_hash'        => $h,
			'facebook_title'       => 'ysmcp03 分享標題 <b>粗</b>',
			'facebook_description' => "ysmcp03 分享描述\n第二行 %sitename%",
			'facebook_image_id'    => $t_img_big,
			'twitter_title'        => 'ysmcp03 X 標題',
		]
	);
	$warn = is_array( $u ) ? implode( "\n", $u['warnings'] ) : '';
	$t_ok( '[2] 寫入 Facebook＋X 標題：成功、X 沿用中有警告', is_array( $u ) && false !== strpos( $warn, 'twitter_use_facebook' ), is_wp_error( $u ) ? $u->get_error_message() : $warn );
	$raw_url = (string) get_post_meta( $t_post, 'rank_math_facebook_image', true );
	$t_ok(
		'[2] 讀回：標籤拿掉、換行收成空白、變數保留、圖片網址與 ID 一起寫',
		'ysmcp03 分享標題 粗' === get_post_meta( $t_post, 'rank_math_facebook_title', true )
		&& 'ysmcp03 分享描述 第二行 %sitename%' === get_post_meta( $t_post, 'rank_math_facebook_description', true )
		&& (string) $t_img_big === get_post_meta( $t_post, 'rank_math_facebook_image_id', true )
		&& wp_get_attachment_url( $t_img_big ) === $raw_url
	);
	$g2 = YSRankMathSocialTools::get( $pin );
	$t_ok( '[2] get 回 source=meta、hash 變了', 'meta' === $g2['facebook']['title']['source'] && $t_img_big === $g2['facebook']['image']['media_id'] && $g2['hash'] === $u['hash'] && $g2['hash'] !== $h );
	$t_ok( '[2] 卡片類型不認得拒絕', 'ys_mcp_rm_social_card' === $t_code( YSRankMathSocialTools::update( $pin + [ 'expected_hash' => $g2['hash'], 'twitter_card_type' => 'player' ] ) ) );
	$u2 = YSRankMathSocialTools::update( $pin + [ 'expected_hash' => $g2['hash'], 'twitter_use_facebook' => false, 'twitter_image_id' => $t_img_small, 'twitter_card_type' => 'summary' ] );
	$w2 = is_array( $u2 ) ? implode( "\n", $u2['warnings'] ) : '';
	$t_ok( '[2] 關掉沿用＋X 小圖＋卡片類型：存 off、有 small_image 警告、沒有沿用警告', is_array( $u2 ) && 'off' === get_post_meta( $t_post, 'rank_math_twitter_use_facebook', true ) && 'summary' === get_post_meta( $t_post, 'rank_math_twitter_card_type', true ) && false !== strpos( $w2, 'small_image' ) && false === strpos( $w2, 'twitter_use_facebook' ), $w2 );

	// 權限：拿掉 rank_math_onpage_social。
	$deny = static function ( $allcaps ) {
		$allcaps['rank_math_onpage_social'] = false;
		return $allcaps;
	};
	add_filter( 'user_has_cap', $deny, PHP_INT_MAX );
	$t_ok( '[2] 沒有 rank_math_onpage_social：能讀不能改', true === YSRankMathSocialTools::can_read( $pin ) && is_wp_error( YSRankMathSocialTools::can_update( $pin ) ) );
	remove_filter( 'user_has_cap', $deny, PHP_INT_MAX );
	$t_ok( '[2] 管理員能改', true === YSRankMathSocialTools::can_update( $pin ) );

	/* ───── 6 前台（趁值還在） ───── */
	$u3 = YSRankMathSocialTools::update( $pin + [ 'expected_hash' => $u2['hash'], 'twitter_use_facebook' => true, 'twitter_card_type' => 'summary_large_image' ] );
	$res = wp_remote_get( add_query_arg( 'ysmcp03', wp_generate_password( 6, false ), get_permalink( $t_post ) ), [ 'timeout' => 20, 'sslverify' => false ] );
	$html = is_wp_error( $res ) ? '' : (string) wp_remote_retrieve_body( $res );
	if ( '' === $html || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
		++$t_skip;
		echo 'SKIP [6] 前台抓不到（' . ( is_wp_error( $res ) ? $res->get_error_message() : wp_remote_retrieve_response_code( $res ) ) . "）\n";
	} else {
		$img_path = (string) wp_parse_url( (string) wp_get_attachment_url( $t_img_big ), PHP_URL_PATH );
		$t_ok( '[6] og:title 是剛寫的分享標題', (bool) preg_match( '/<meta property="og:title" content="ysmcp03 分享標題 粗"/u', $html ) );
		$t_ok( '[6] og:description 變數已展開', (bool) preg_match( '/<meta property="og:description" content="ysmcp03 分享描述 第二行 (?!%sitename%)[^"]+"/u', $html ) );
		$t_ok( '[6] og:image 是指定的大圖', '' !== $img_path && false !== strpos( $html, $img_path ) && (bool) preg_match( '/<meta property="og:image"/', $html ) );
		$t_ok( '[6] twitter:card＝summary_large_image、X 沿用 Facebook 標題', false !== strpos( $html, '<meta name="twitter:card" content="summary_large_image"' ) && (bool) preg_match( '/<meta name="twitter:title" content="ysmcp03 分享標題 粗"/u', $html ) );
	}

	$r = YSRankMathSocialTools::update( $pin + [ 'expected_hash' => $u3['hash'], 'reset' => YSRankMathSocialTools::RESETTABLE ] );
	$left = array_filter( array_keys( get_post_meta( $t_post ) ), static fn( $k ) => 0 === strpos( $k, 'rank_math_facebook' ) || 0 === strpos( $k, 'rank_math_twitter' ) );
	$t_ok( '[2] reset 全部：meta 都清掉、回到預設', is_array( $r ) && [] === array_values( $left ) && 'default' === YSRankMathSocialTools::get( $pin )['facebook']['title']['source'], implode( ',', $left ) );

	/* ───── 3 social（分類項目） ───── */
	$tin = [ 'taxonomy' => 'category', 'term_id' => $t_a ];
	$tg  = YSRankMathSocialTools::get( $tin );
	$t_ok( '[3] 分類項目讀取：沒有卡片類型欄位', is_array( $tg ) && 'term' === $tg['target']['type'] && ! isset( $tg['twitter']['card_type'] ) );
	$t_ok( '[3] 分類項目不能改卡片類型', 'ys_mcp_rm_social_card_term' === $t_code( YSRankMathSocialTools::update( $tin + [ 'expected_hash' => $tg['hash'], 'twitter_card_type' => 'summary' ] ) ) );
	$tu = YSRankMathSocialTools::update( $tin + [ 'expected_hash' => $tg['hash'], 'facebook_title' => 'ysmcp03 分類分享', 'facebook_image_id' => $t_img_big ] );
	$t_ok( '[3] 分類項目寫入 term meta', is_array( $tu ) && 'ysmcp03 分類分享' === get_term_meta( $t_a, 'rank_math_facebook_title', true ) && (string) $t_img_big === get_term_meta( $t_a, 'rank_math_facebook_image_id', true ) );
	$tr = YSRankMathSocialTools::update( $tin + [ 'expected_hash' => $tu['hash'], 'reset' => [ 'facebook_title', 'facebook_image_id' ] ] );
	$t_ok( '[3] 分類項目 reset', is_array( $tr ) && '' === get_term_meta( $t_a, 'rank_math_facebook_title', true ) && '' === get_term_meta( $t_a, 'rank_math_facebook_image', true ) );

	/* ───── 4 post-seo ───── */
	$s = YSRankMathTools::seo_get( $pin );
	$cat_info = [];
	foreach ( $s['primary_terms'] as $row ) {
		if ( 'category' === $row['taxonomy'] ) {
			$cat_info = $row;
		}
	}
	$t_ok( '[4] seo-get：breadcrumb_title 預設、pillar false、category 的主要分類列出這篇掛的兩個', 'default' === $s['breadcrumb_title']['source'] && false === $s['pillar_content'] && 0 === ( $cat_info['term_id'] ?? -1 ) && 2 === count( $cat_info['assigned'] ?? [] ) );
	$sh = $s['hash'];
	$t_ok( '[4] 主要分類：沒掛的項目拒絕', 'ys_mcp_rm_primary_not_assigned' === $t_code( YSRankMathTools::seo_update( $pin + [ 'expected_hash' => $sh, 'primary_terms' => [ 'category' => $t_c ] ] ) ) );
	$t_ok( '[4] 主要分類：不能設的分類法拒絕（post_tag 不是階層式）', 'ys_mcp_rm_primary_taxonomy' === $t_code( YSRankMathTools::seo_update( $pin + [ 'expected_hash' => $sh, 'primary_terms' => [ 'post_tag' => 1 ] ] ) ) );
	$t_ok( '[4] 主要分類：格式不對拒絕', 'ys_mcp_rm_primary_invalid' === $t_code( YSRankMathTools::seo_update( $pin + [ 'expected_hash' => $sh, 'primary_terms' => [ $t_b ] ] ) ) );
	$su = YSRankMathTools::seo_update( $pin + [ 'expected_hash' => $sh, 'breadcrumb_title' => 'ysmcp03 短名', 'pillar_content' => true, 'primary_terms' => [ 'category' => $t_b ], 'title' => 'ysmcp03 SEO 標題' ] );
	$t_ok( '[4] 一次寫麵包屑、基石、主要分類、標題', is_array( $su ) && 'ysmcp03 短名' === get_post_meta( $t_post, 'rank_math_breadcrumb_title', true ) && 'on' === get_post_meta( $t_post, 'rank_math_pillar_content', true ) && (string) $t_b === get_post_meta( $t_post, 'rank_math_primary_category', true ) && 'ysmcp03 SEO 標題' === get_post_meta( $t_post, 'rank_math_title', true ), is_wp_error( $su ) ? $su->get_error_message() : '' );
	$t_ok( '[4] 網址沒有分類時不警告', is_array( $su ) && false === strpos( implode( "\n", $su['warnings'] ), 'permalink_changed' ) );
	$s2 = YSRankMathTools::seo_get( $pin );
	$t_ok( '[4] seo-get 讀回 source=meta、主要分類名稱', 'meta' === $s2['breadcrumb_title']['source'] && true === $s2['pillar_content'] && $s2['hash'] === $su['hash'] );

	// 網址含 %category%：換主要分類要警告（只在這個程序改結構）。
	$pl = static fn() => '/%category%/%postname%/';
	add_filter( 'pre_option_permalink_structure', $pl );
	$GLOBALS['wp_rewrite']->init();
	$su2 = YSRankMathTools::seo_update( $pin + [ 'expected_hash' => $s2['hash'], 'primary_terms' => [ 'category' => $t_a ] ] );
	remove_filter( 'pre_option_permalink_structure', $pl );
	$GLOBALS['wp_rewrite']->init();
	$w4 = is_array( $su2 ) ? implode( "\n", $su2['warnings'] ) : '';
	$t_ok( '[4] 網址含分類時換主要分類：permalink_changed 警告寫出新舊網址', false !== strpos( $w4, 'permalink_changed' ) && false !== strpos( $w4, strtolower( $t_tag ) . '-a/' ) && false !== strpos( $w4, strtolower( $t_tag ) . '-b/' ) && false !== strpos( $w4, '社群測試' ), $w4 );

	$su3 = YSRankMathTools::seo_update( $pin + [ 'expected_hash' => $su2['hash'], 'pillar_content' => false, 'primary_terms' => [ 'category' => 0 ], 'reset' => [ 'breadcrumb_title', 'title' ] ] );
	$t_ok( '[4] pillar false、主要分類 0、reset 麵包屑與標題：meta 都清掉', is_array( $su3 ) && '' === get_post_meta( $t_post, 'rank_math_pillar_content', true ) && '' === get_post_meta( $t_post, 'rank_math_primary_category', true ) && '' === get_post_meta( $t_post, 'rank_math_breadcrumb_title', true ) && '' === get_post_meta( $t_post, 'rank_math_title', true ) );
	$t_ok( '[4] 沒有要改的欄位', 'ys_mcp_rm_nothing' === $t_code( YSRankMathTools::seo_update( $pin + [ 'expected_hash' => $su3['hash'] ] ) ) );
	$t_ok( '[4] 麵包屑空字串拒絕', 'ys_mcp_rm_empty' === $t_code( YSRankMathTools::seo_update( $pin + [ 'expected_hash' => $su3['hash'], 'breadcrumb_title' => ' ' ] ) ) );
	$ix = YSRankMathTools::validate_indexing( $pin + [ 'expected_hash' => $su3['hash'], 'robots' => [ 'index', 'follow' ] ] );
	$t_ok( '[4] indexing 用同一個 hash 照舊通過', true === $ix, is_wp_error( $ix ) ? $ix->get_error_message() : '' );

	/* ───── 5 term-seo ───── */
	$te  = YSRankMathTermTools::get( $tin );
	$t_ok( '[5] term-seo-get 有 breadcrumb_title（預設）', isset( $te['breadcrumb_title'] ) && 'default' === $te['breadcrumb_title']['source'] );
	$tin_b = $tin + [ 'expected_hash' => $te['hash'], 'breadcrumb_title' => 'ysmcp03 分類短名' ];
	$t_ok( '[5] 改麵包屑不用核准', false === YSRankMathTermTools::approval_when( $tin_b ) );
	$tu5 = YSRankMathTermTools::update( $tin_b );
	$t_ok( '[5] term 麵包屑寫入', is_array( $tu5 ) && 'ysmcp03 分類短名' === get_term_meta( $t_a, 'rank_math_breadcrumb_title', true ) );
	$tr5 = YSRankMathTermTools::update( $tin + [ 'expected_hash' => $tu5['hash'], 'reset' => [ 'breadcrumb_title' ] ] );
	$t_ok( '[5] term 麵包屑 reset', is_array( $tr5 ) && '' === get_term_meta( $t_a, 'rank_math_breadcrumb_title', true ) );
} finally {
	/* ───── 清理 ───── */
	$gone = true;
	foreach ( $t_posts as $id ) {
		$p = get_post( $id );
		if ( $p && 0 === strpos( $p->post_title, 'ysmcp03-125t-' ) ) {
			wp_delete_post( $id, true );
		}
		$gone = $gone && null === get_post( $id );
	}
	foreach ( $t_atts as $id ) {
		$p = get_post( $id );
		if ( $p && 0 === strpos( $p->post_title, 'ysmcp03-125t-' ) ) {
			wp_delete_attachment( $id, true );
		}
		$gone = $gone && null === get_post( $id );
	}
	if ( file_exists( $t_txt ) ) {
		wp_delete_file( $t_txt );
	}
	foreach ( $t_terms as $id ) {
		$t = get_term( $id, 'category' );
		if ( $t instanceof WP_Term && 0 === strpos( $t->name, 'ysmcp03-125t-' ) ) {
			wp_delete_term( $id, 'category' );
		}
		$gone = $gone && ! get_term( $id, 'category' ) instanceof WP_Term;
	}
	$t_ok( '[清理] 測試文章、圖片、分類都刪掉', $gone && ! file_exists( $t_txt ) );
	echo "小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
	if ( $t_fail > 0 ) {
		exit( 1 );
	}
}
