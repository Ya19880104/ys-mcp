<?php
/**
 * YS MCP multilingual 工具包自我測試（在 WordPress 內執行）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-multilingual.php
 * 只測不碰資料庫的純邏輯：語言代碼比對、逐篇規則驗證、類型規則 fallback 驗證、AI 字串挑選與 110% 門檻、
 * 供應商回傳驗證、錯誤訊息遮蔽、共用清單登記。任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\Multilingual\YSMultilingualAi;
use YangSheep\MCP\Tools\Multilingual\YSMultilingualEnv;
use YangSheep\MCP\Tools\Multilingual\YSMultilingualPack;
use YangSheep\MCP\Tools\Multilingual\YSMultilingualVisibility;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

$ys_ml_fail = 0;
$ys_ml_pass = 0;

$ys_ml_check = static function ( string $label, bool $ok ) use ( &$ys_ml_fail, &$ys_ml_pass ): void {
	if ( $ok ) {
		++$ys_ml_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_ml_fail;
		echo "FAIL  {$label}\n";
	}
};

foreach ( [ YSMultilingualEnv::class, YSMultilingualPack::class, YSMultilingualVisibility::class, YSMultilingualAi::class ] as $ys_ml_class ) {
	if ( ! class_exists( $ys_ml_class ) ) {
		echo "FAIL  類別不存在：{$ys_ml_class}\n";
		exit( 1 );
	}
}

// ── 共用清單登記 ──────────────────────────────────────
$ys_ml_check( 'DEFAULT_PACKS 含 multilingual 包', in_array( YSMultilingualPack::class, YSPackRegistry::DEFAULT_PACKS, true ) );
$ys_ml_check( 'ai-translate-post 在永遠要核准清單', YSAbilityPolicy::is_always_approval_name( 'ys-mcp/multilingual-ai-translate-post' ) );
$ys_ml_check( 'ai-translate-estimate 不在永遠要核准清單', ! YSAbilityPolicy::is_always_approval_name( 'ys-mcp/multilingual-ai-translate-estimate' ) );
$ys_ml_check( '包代稱為 multilingual', 'multilingual' === ( new YSMultilingualPack() )->slug() );
$ys_ml_check( 'ability 名稱 ys-mcp/multilingual-languages-list', 'ys-mcp/multilingual-languages-list' === ( new YSMultilingualPack() )->ability_name( 'languages-list' ) );

// ── 語言代碼比對（區分大小寫、不過 sanitize_key） ─────
$ys_ml_langs = [ 'zh_TW', 'ja', 'en_US' ];
$ys_ml_check( '語言代碼完全相符 → true', true === YSMultilingualEnv::match_language( 'en_US', $ys_ml_langs ) );
$ys_ml_r = YSMultilingualEnv::match_language( 'en_us', $ys_ml_langs );
$ys_ml_check( '大小寫不同 → 錯誤且提示正確寫法', is_wp_error( $ys_ml_r ) && 'language_not_published' === $ys_ml_r->get_error_code() && false !== strpos( $ys_ml_r->get_error_message(), 'en_US' ) );
$ys_ml_r = YSMultilingualEnv::match_language( 'fr_FR', $ys_ml_langs );
$ys_ml_check( '不在清單 → language_not_published', is_wp_error( $ys_ml_r ) && 'language_not_published' === $ys_ml_r->get_error_code() );
$ys_ml_check( '空字串 → 錯誤', is_wp_error( YSMultilingualEnv::match_language( '', $ys_ml_langs ) ) );

// ── 逐篇語言規則驗證 ──────────────────────────────────
$ys_ml_v = YSMultilingualVisibility::validate_rule( 'exclude', [ 'ja' ], $ys_ml_langs, 'zh_TW' );
$ys_ml_check( 'exclude [ja] 通過、沒有警告', is_array( $ys_ml_v ) && [ 'ja' ] === $ys_ml_v['list'] && [] === $ys_ml_v['warnings'] );
$ys_ml_v = YSMultilingualVisibility::validate_rule( 'include', [ 'ja' ], $ys_ml_langs, 'zh_TW' );
$ys_ml_check( 'include [ja]（隱藏預設語言）通過但有警告', is_array( $ys_ml_v ) && [] !== $ys_ml_v['warnings'] );
$ys_ml_v = YSMultilingualVisibility::validate_rule( 'exclude', [ 'zh_TW', 'ja' ], $ys_ml_langs, 'zh_TW' );
$ys_ml_check( 'exclude 含預設語言 → 通過但有警告', is_array( $ys_ml_v ) && [] !== $ys_ml_v['warnings'] );
$ys_ml_check( 'include 空清單 → 拒絕（全部語言都看不到）', is_wp_error( YSMultilingualVisibility::validate_rule( 'include', [], $ys_ml_langs, 'zh_TW' ) ) );
$ys_ml_check( 'exclude 空清單 → 拒絕（請改用 all）', is_wp_error( YSMultilingualVisibility::validate_rule( 'exclude', [], $ys_ml_langs, 'zh_TW' ) ) );
$ys_ml_check( 'list 有未發佈語言 → 拒絕', is_wp_error( YSMultilingualVisibility::validate_rule( 'exclude', [ 'fr_FR' ], $ys_ml_langs, 'zh_TW' ) ) );
$ys_ml_check( 'list 大小寫不符 → 拒絕', is_wp_error( YSMultilingualVisibility::validate_rule( 'exclude', [ 'EN_US' ], $ys_ml_langs, 'zh_TW' ) ) );
$ys_ml_v = YSMultilingualVisibility::validate_rule( 'exclude', [ 'ja', 'ja', 'en_US' ], $ys_ml_langs, 'zh_TW' );
$ys_ml_check( 'list 重複項目會去重', is_array( $ys_ml_v ) && [ 'ja', 'en_US' ] === $ys_ml_v['list'] );
$ys_ml_v = YSMultilingualVisibility::validate_rule( 'inherit', [ 'ja' ], $ys_ml_langs, 'zh_TW' );
$ys_ml_check( 'inherit 忽略 list（存成空）', is_array( $ys_ml_v ) && [] === $ys_ml_v['list'] );
$ys_ml_v = YSMultilingualVisibility::validate_rule( 'all', [], $ys_ml_langs, 'zh_TW' );
$ys_ml_check( 'all 通過', is_array( $ys_ml_v ) && [] === $ys_ml_v['list'] );
$ys_ml_check( '不認得的 mode → 拒絕', is_wp_error( YSMultilingualVisibility::validate_rule( 'hide', [ 'ja' ], $ys_ml_langs, 'zh_TW' ) ) );
$ys_ml_check( '清單比對不看順序', YSMultilingualVisibility::same_list( [ 'ja', 'en_US' ], [ 'en_US', 'ja' ] ) );
$ys_ml_check( '清單比對看內容', ! YSMultilingualVisibility::same_list( [ 'ja' ], [ 'ja', 'en_US' ] ) );
$ys_ml_check( '清單比對區分大小寫', ! YSMultilingualVisibility::same_list( [ 'en_us' ], [ 'en_US' ] ) );

// ── 類型規則 fallback ─────────────────────────────────
foreach ( [ 'inherit', 'home', 'post_archive', 'cpt_archive' ] as $ys_ml_fb ) {
	$ys_ml_check( "fallback {$ys_ml_fb} 通過", true === YSMultilingualVisibility::validate_fallback( $ys_ml_fb ) );
}
$ys_ml_check( 'fallback page:0 → 拒絕', is_wp_error( YSMultilingualVisibility::validate_fallback( 'page:0' ) ) );
$ys_ml_check( 'fallback page:abc → 拒絕', is_wp_error( YSMultilingualVisibility::validate_fallback( 'page:abc' ) ) );
$ys_ml_check( 'fallback 網址 → 拒絕', is_wp_error( YSMultilingualVisibility::validate_fallback( 'https://evil.example/' ) ) );
$ys_ml_check( 'fallback page:999999999（不存在）→ 拒絕', is_wp_error( YSMultilingualVisibility::validate_fallback( 'page:999999999' ) ) );

// ── AI：挑字串、110% 門檻 ────────────────────────────
$ys_ml_rows = [
	[ 'original_id' => 1, 'original' => '甲', 'status' => 0, 'block_type' => 0, 'shared_by_posts' => 1, 'translated' => '' ],
	[ 'original_id' => 2, 'original' => '乙乙', 'status' => 1, 'block_type' => 0, 'shared_by_posts' => 1, 'translated' => 'B' ],
	[ 'original_id' => 3, 'original' => '丙', 'status' => 2, 'block_type' => 0, 'shared_by_posts' => 1, 'translated' => 'C' ],
	[ 'original_id' => 4, 'original' => '丁', 'status' => 0, 'block_type' => 0, 'shared_by_posts' => 3, 'translated' => '' ],
	[ 'original_id' => 5, 'original' => '戊', 'status' => 0, 'block_type' => 2, 'shared_by_posts' => 1, 'translated' => '' ],
	[ 'original_id' => 6, 'original' => '', 'status' => 0, 'block_type' => 0, 'shared_by_posts' => 1, 'translated' => '' ],
	[ 'original_id' => 7, 'original' => '己', 'status' => 0, 'block_type' => 1, 'shared_by_posts' => 1, 'translated' => '' ],
];
$ys_ml_sel = YSMultilingualAi::select_candidates( $ys_ml_rows, [ 0 ], true, 200 );
$ys_ml_check( '只挑 status 0、略過已棄用區塊與空字串（含共用）', [ 1, 4, 7 ] === array_column( $ys_ml_sel['selected'], 'original_id' ) && 3 === $ys_ml_sel['matching'] );
$ys_ml_sel = YSMultilingualAi::select_candidates( $ys_ml_rows, [ 0 ], false, 200 );
$ys_ml_check( 'include_shared=false 不挑共用字串', [ 1, 7 ] === array_column( $ys_ml_sel['selected'], 'original_id' ) );
$ys_ml_sel = YSMultilingualAi::select_candidates( $ys_ml_rows, [ 0, 1 ], true, 2 );
$ys_ml_check( 'max_strings 截斷、matching 為截斷前', [ 1, 2 ] === array_column( $ys_ml_sel['selected'], 'original_id' ) && 4 === $ys_ml_sel['matching'] );
$ys_ml_sel = YSMultilingualAi::select_candidates( $ys_ml_rows, [ 0, 1, 2 ], true, 200 );
$ys_ml_check( 'status 2（人工審過）永遠不挑', ! in_array( 3, array_column( $ys_ml_sel['selected'], 'original_id' ), true ) );
$ys_ml_check( '字元數以 mb_strlen 計', 4 === YSMultilingualAi::count_chars( [ [ 'original' => '甲' ], [ 'original' => '乙乙' ], [ 'original' => 'A' ] ] ) );
$ys_ml_check( '110%：10 筆核准、11 筆可執行', ! YSMultilingualAi::exceeds_estimate( 11, 10 ) );
$ys_ml_check( '110%：10 筆核准、12 筆要重送核准', YSMultilingualAi::exceeds_estimate( 12, 10 ) );
$ys_ml_check( '110%：1 筆核准、2 筆要重送核准', YSMultilingualAi::exceeds_estimate( 2, 1 ) );
$ys_ml_check( '110%：比核准少可執行', ! YSMultilingualAi::exceeds_estimate( 3, 10 ) );

// ── 供應商回傳驗證 ────────────────────────────────────
$ys_ml_check( '清單回傳筆數相同 → 取得結果', [ 'A', 'B' ] === YSMultilingualAi::validate_batch( [ '甲', '乙' ], [ 'A', 'B' ] ) );
$ys_ml_check( '清單回傳筆數不同 → 整批丟棄', is_wp_error( YSMultilingualAi::validate_batch( [ '甲', '乙' ], [ 'A' ] ) ) );
$ys_ml_check( '回傳不是陣列 → 錯誤', is_wp_error( YSMultilingualAi::validate_batch( [ '甲' ], 'A' ) ) );
$ys_ml_check( '回傳含非字串 → 錯誤', is_wp_error( YSMultilingualAi::validate_batch( [ '甲', '乙' ], [ 'A', [ 'x' ] ] ) ) );
$ys_ml_check( '鍵值回傳（s0、s1）依鍵取回', [ 'A', 'B' ] === YSMultilingualAi::validate_batch( [ '甲', '乙' ], [ 's1' => 'B', 's0' => 'A' ] ) );
$ys_ml_check( '鍵值回傳缺鍵 → 整批丟棄', is_wp_error( YSMultilingualAi::validate_batch( [ '甲', '乙' ], [ 's0' => 'A', 'x' => 'B' ] ) ) );

// ── 錯誤訊息遮蔽（金鑰不出現在輸出） ────────────────
$ys_ml_red = YSMultilingualAi::redact_error( 'Incorrect API key provided: sk-proj-AbCdEf1234567890xyz. See docs.', 'sk-proj-AbCdEf1234567890xyz' );
$ys_ml_check( '錯誤訊息去掉設定的金鑰', false === strpos( $ys_ml_red, 'AbCdEf1234567890' ) );
$ys_ml_red = YSMultilingualAi::redact_error( 'request to https://x.example/v1?key=AIza' . 'SyA1234567890abcdefgh failed', '' );
$ys_ml_check( '錯誤訊息去掉網址裡的 key= 與 AIza 金鑰', false === strpos( $ys_ml_red, 'AIza' . 'SyA1234567890' ) );
$ys_ml_red = YSMultilingualAi::redact_error( str_repeat( '長', 600 ), '' );
$ys_ml_check( '錯誤訊息截到 300 字內', mb_strlen( $ys_ml_red ) <= 301 );

echo "\n合計：{$ys_ml_pass} 通過，{$ys_ml_fail} 失敗\n";
if ( $ys_ml_fail > 0 ) {
	exit( 1 );
}
