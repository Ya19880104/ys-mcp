<?php
/**
 * YS MCP 自我測試：0.2.0-beta.4 的兩個修正
 *
 * 用法（DEV）：wp eval-file <外掛或原始碼目錄>/tests/selftest-beta4.php
 * - Blocksy：{頁型}_hero_* 不算頁型（純邏輯）。
 * - Rank Math（啟用時才測）：分類範本在 WP-CLI 情境（沒有 wp 動作）也能展開 %term%、%sitename%。
 * 不寫資料庫。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\Blocksy\YSBlocksyTools;
use YangSheep\MCP\Tools\RankMath\YSRankMathTermTools;

$ys_mcp_fail  = 0;
$ys_mcp_pass  = 0;
$ys_mcp_skip  = 0;
$ys_mcp_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$ys_mcp_fail, &$ys_mcp_pass ): void {
	if ( $ok ) {
		++$ys_mcp_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_mcp_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? "  ({$extra})" : '' ) . "\n";
	}
};

// ── Blocksy：子元件前綴 ──────────────────────────
foreach ( [ 'single_blog_post_hero', 'zy_news_single_hero', 'hero', 'single_page_hero_section' ] as $ys_mcp_p ) {
	$ys_mcp_check( "Blocksy：{$ys_mcp_p} 不算頁型", YSBlocksyTools::is_sub_element_prefix( $ys_mcp_p ) );
}
foreach ( [ 'single_blog_post', 'single_page', 'blog', 'categories', 'zy_news_single', 'heroes_archive', 'superhero_single' ] as $ys_mcp_p ) {
	$ys_mcp_check( "Blocksy：{$ys_mcp_p} 是頁型", ! YSBlocksyTools::is_sub_element_prefix( $ys_mcp_p ) );
}

// ── Rank Math：分類範本展開 ──────────────────────
if ( ! class_exists( '\RankMath\Helper' ) || ! function_exists( 'rank_math' ) ) {
	++$ys_mcp_skip;
	echo "SKIP  Rank Math 沒啟用\n";
} else {
	$ys_mcp_check( 'WP-CLI 情境：wp 動作沒跑過（重現條件成立）', 0 === did_action( 'wp' ) );
	$ys_mcp_terms = get_terms( [ 'taxonomy' => 'category', 'number' => 1, 'hide_empty' => false ] );
	$ys_mcp_term  = is_array( $ys_mcp_terms ) && isset( $ys_mcp_terms[0] ) ? $ys_mcp_terms[0] : null;
	if ( ! $ys_mcp_term instanceof \WP_Term ) {
		++$ys_mcp_skip;
		echo "SKIP  沒有分類可測\n";
	} else {
		$ys_mcp_m = new \ReflectionMethod( YSRankMathTermTools::class, 'rendered' );
		$ys_mcp_r = $ys_mcp_m->invoke(
			null,
			[ 'title' => '', 'description' => '' ],
			[ 'title' => '%term% %sep% %sitename%', 'description' => '%term% 的說明' ],
			$ys_mcp_term
		);
		$ys_mcp_title = is_array( $ys_mcp_r ) ? (string) $ys_mcp_r['title'] : '';
		$ys_mcp_check( '範本標題含分類名稱', '' !== $ys_mcp_term->name && false !== strpos( $ys_mcp_title, $ys_mcp_term->name ), $ys_mcp_title );
		$ys_mcp_check( '範本標題含網站名稱', '' === get_bloginfo( 'name' ) || false !== strpos( $ys_mcp_title, get_bloginfo( 'name' ) ), $ys_mcp_title );
		$ys_mcp_check( '範本標題不是空白', '' !== trim( $ys_mcp_title ) );
		$ys_mcp_check( '範本描述展開', is_array( $ys_mcp_r ) && false !== strpos( (string) $ys_mcp_r['description'], $ys_mcp_term->name ), is_array( $ys_mcp_r ) ? (string) $ys_mcp_r['description'] : '' );
		$ys_mcp_r2 = $ys_mcp_m->invoke( null, [ 'title' => '自訂標題', 'description' => '' ], [ 'title' => '%term%', 'description' => '' ], $ys_mcp_term );
		$ys_mcp_check( '自訂值照原樣', is_array( $ys_mcp_r2 ) && '自訂標題' === $ys_mcp_r2['title'] );
	}
}

echo "\n合計：{$ys_mcp_pass} 通過，{$ys_mcp_fail} 失敗，{$ys_mcp_skip} 略過\n";
if ( $ys_mcp_fail > 0 ) {
	exit( 1 );
}
