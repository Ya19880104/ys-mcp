<?php
/**
 * YS MCP P3-A 自我測試（greenshift／rankmath／ys-components 的純邏輯）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-p3a.php
 * 不碰資料庫：CSS 解析與驗證、區塊標記驗證、區塊位置解析、Rank Math 輸入驗證、元件文件路徑防護、永遠要核准清單。
 * 任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;
use YangSheep\MCP\Tools\GreenShift\YSGsCssParser;
use YangSheep\MCP\Tools\GreenShift\YSGsCssValidator;
use YangSheep\MCP\Tools\GreenShift\YSGsMarkupValidator;
use YangSheep\MCP\Tools\RankMath\YSRankMathTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSComponents\YSComponentRegistry;

$ys_p3a_fail = 0;
$ys_p3a_pass = 0;
$ys_p3a_check = static function ( string $label, bool $ok ) use ( &$ys_p3a_fail, &$ys_p3a_pass ): void {
	if ( $ok ) {
		++$ys_p3a_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_p3a_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_p3a_codes = static fn( array $items ): array => array_values( array_unique( array_map( static fn( $i ) => (string) $i['code'], $items ) ) );

foreach ( [ YSGsBlockText::class, YSGsCssParser::class, YSGsCssValidator::class, YSGsMarkupValidator::class, YSRankMathTools::class, YSComponentRegistry::class ] as $ys_p3a_class ) {
	if ( ! class_exists( $ys_p3a_class ) ) {
		echo "FAIL  類別不存在：{$ys_p3a_class}\n";
		exit( 1 );
	}
}

// ── CSS 解析 ──────────────────────────────────────────
$ys_p3a_slots = [ '999.98px' => 1, '991.98px' => 1, '767.98px' => 2, '689.98px' => 3, '575.98px' => 3 ];
$ys_p3a_rules = YSGsCssParser::split_rules( '.a{color:red}@media (max-width:999.98px){.a{width:50%}}' );
$ys_p3a_check( 'split_rules 拆出頂層兩段', 2 === count( $ys_p3a_rules ) && '.a' === $ys_p3a_rules[0][0] );
$ys_p3a_built = YSGsCssParser::rebuild_entry( 'ys-x', '.ys-x{display:flex;padding:10px 20px;clip-path:inset(0)}.ys-x:hover{opacity:.8}@media (max-width:999.98px){.ys-x{display:block}}.ys-x li{color:red}', $ys_p3a_slots );
$ys_p3a_sa    = $ys_p3a_built['style_attributes'];
$ys_p3a_check( 'rebuild：display 桌機與平板兩格', [ 'flex', 'block' ] === ( $ys_p3a_sa['display'] ?? null ) );
$ys_p3a_check( 'rebuild：padding 簡寫拆成四邊', [ '20px' ] === ( $ys_p3a_sa['paddingRight'] ?? null ) && [ '10px' ] === ( $ys_p3a_sa['paddingTop'] ?? null ) );
$ys_p3a_check( 'rebuild：hover 用 _hover 後綴', [ '.8' ] === ( $ys_p3a_sa['opacity_hover'] ?? null ) || false !== strpos( (string) ( $ys_p3a_sa['customCSS_Extra'] ?? '' ), ':hover{opacity:.8' ) );
$ys_p3a_check( 'rebuild：非原生屬性 clip-path 進 customCSS_Extra', false !== strpos( (string) ( $ys_p3a_sa['customCSS_Extra'] ?? '' ), '{CURRENT}{clip-path:inset(0)}' ) );
$ys_p3a_check( 'rebuild：子選擇器 li 進 selectors', 1 === count( $ys_p3a_built['selectors'] ) && ' li' === $ys_p3a_built['selectors'][0]['value'] );
$ys_p3a_patched = YSGsCssParser::remove_class_rules( '.pg-a{color:red}.pg-ab{color:blue}.pg-a,.pg-c{margin:0}@media (max-width:999.98px){.pg-a{width:1px}.pg-c{width:2px}}', 'pg-a' );
$ys_p3a_check( 'remove_class_rules：只拿掉 .pg-a（不誤刪 .pg-ab、保留 .pg-c）', false === strpos( $ys_p3a_patched, '.pg-a{' ) && false !== strpos( $ys_p3a_patched, '.pg-ab{color:blue}' ) && false !== strpos( $ys_p3a_patched, '.pg-c{margin:0}' ) && false !== strpos( $ys_p3a_patched, '.pg-c{width:2px}' ) && false === strpos( $ys_p3a_patched, 'width:1px' ) );
$ys_p3a_patched = YSGsCssParser::remove_class_rules( '@media (max-width:999.98px){.pg-a{width:1px}}', 'pg-a' );
$ys_p3a_check( 'remove_class_rules：空的 @media 一起拿掉', '' === trim( $ys_p3a_patched ) );

// ── CSS 驗證 ──────────────────────────────────────────
$ys_p3a_ctx = [
	'global_names' => [ 'ys-h2', 'ys-card' ],
	'palette'      => [ 2 => '#2E5AAC', 9 => '#FFC61A' ],
];
$ys_p3a_v = YSGsCssValidator::validate( '.pg-a{color:red}</style><script>alert(1)</script>', 'pg-a', 'local', $ys_p3a_ctx );
$ys_p3a_check( 'CSS 含 < 拒收', in_array( 'css_forbidden', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsCssValidator::validate( '@import url(x.css);.pg-a{color:red}', 'pg-a', 'local', $ys_p3a_ctx );
$ys_p3a_check( 'CSS 含 @import 拒收', [] !== $ys_p3a_v['errors'] );
$ys_p3a_v = YSGsCssValidator::validate( ':root{--x:1}.pg-a{margin:0}', 'pg-a', 'local', $ys_p3a_ctx );
$ys_p3a_check( '選擇器 :root 拒收', in_array( 'css_selector_scope', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsCssValidator::validate( '.other{margin:0}', 'pg-a', 'local', $ys_p3a_ctx );
$ys_p3a_check( '選擇器不是 .本類別 開頭拒收', in_array( 'css_selector_scope', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsCssValidator::validate( '.pg-ab{margin:0}', 'pg-a', 'local', $ys_p3a_ctx );
$ys_p3a_check( '前綴相同但不是同一類別（.pg-ab）拒收', in_array( 'css_selector_scope', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsCssValidator::validate( 'body .ys-h2:is(h1,h2){margin:0}@media (max-width:999.98px){.ys-h2 li{margin:0}}', 'ys-h2', 'global', $ys_p3a_ctx );
$ys_p3a_check( '全域：body .類別:is() 與 @media 內子選擇器通過', [] === $ys_p3a_v['errors'] );
$ys_p3a_v = YSGsCssValidator::validate( '.pg-a{color:#ff0000;background:rgb(1,2,3)}', 'pg-a', 'local', $ys_p3a_ctx );
$ys_p3a_check( '寫死顏色警告（hex、rgb）', 2 <= count( array_filter( $ys_p3a_v['warnings'], static fn( $w ) => 'hardcoded_color' === $w['code'] ) ) && [] === $ys_p3a_v['errors'] );
$ys_p3a_v = YSGsCssValidator::validate( '.pg-a{color:var(--wp--preset--color--palette-color-2, var(--theme-palette-color-2, #2E5AAC));border-color:var(--theme-palette-color-9, var(--paletteColor9, #FFC61A))}', 'pg-a', 'local', $ys_p3a_ctx );
$ys_p3a_check( '兩種三層 fallback 都不警告', [] === $ys_p3a_v['warnings'] && [] === $ys_p3a_v['errors'] );
$ys_p3a_v = YSGsCssValidator::validate( '.pg-a{color:var(--wp--preset--color--palette-color-2, var(--theme-palette-color-2))}', 'pg-a', 'local', $ys_p3a_ctx );
$ys_p3a_check( '兩層（少 hex 保底）警告', in_array( 'palette_no_fallback', $ys_p3a_codes( $ys_p3a_v['warnings'] ), true ) );
$ys_p3a_v = YSGsCssValidator::validate( '.pg-a{box-shadow:0 2px 4px rgba(0,0,0,.2);background:transparent;color:currentColor}', 'pg-a', 'local', $ys_p3a_ctx );
$ys_p3a_check( '陰影黑白半透明、transparent、currentColor 不警告', [] === $ys_p3a_v['warnings'] );
$ys_p3a_v = YSGsCssValidator::validate( '.ys-card{margin:0}', 'ys-card', 'local', $ys_p3a_ctx );
$ys_p3a_check( 'local 類別名與全域同名警告', in_array( 'local_hits_global', $ys_p3a_codes( $ys_p3a_v['warnings'] ), true ) );
$ys_p3a_v = YSGsCssValidator::validate_extra( '@keyframes pg-fade{from{opacity:0}to{opacity:1}}{CURRENT}{animation:pg-fade 1s}' );
$ys_p3a_check( 'extra_css：@keyframes 與 {CURRENT} 通過', [] === $ys_p3a_v['errors'] );
$ys_p3a_v = YSGsCssValidator::validate_extra( 'body{margin:0}' );
$ys_p3a_check( 'extra_css：body{} 拒收', [] !== $ys_p3a_v['errors'] );

// ── 區塊標記驗證 ──────────────────────────────────────
$ys_p3a_mctx = [
	'mode'           => 'strict',
	'global_names'   => [ 'ys-h2' ],
	'local_names'    => [ 'pg-a' ],
	'unfiltered_html' => true,
];
$ys_p3a_ok = '<!-- wp:greenshift-blocks/element {"id":"gsbp-a1b2c3d","localId":"gsbp-a1b2c3d","tag":"h2","type":"text","textContent":"標題","className":"ys-h2 pg-a"} --><h2 class="ys-h2 pg-a">標題</h2><!-- /wp:greenshift-blocks/element -->';
$ys_p3a_v  = YSGsMarkupValidator::validate( $ys_p3a_ok, $ys_p3a_mctx );
$ys_p3a_check( '乾淨的 element 區塊通過且沒有警告', [] === $ys_p3a_v['errors'] && [] === $ys_p3a_v['warnings'] );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:paragraph --><p style="color:red">x</p><!-- /wp:paragraph -->', $ys_p3a_mctx );
$ys_p3a_check( 'HTML style= 拒收（strict）', in_array( 'inline_style_rejected', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:paragraph --><p style="color:red">x</p><!-- /wp:paragraph -->', [ 'mode' => 'warn' ] + $ys_p3a_mctx );
$ys_p3a_check( 'HTML style= 在 warn 模式只警告', [] === $ys_p3a_v['errors'] && in_array( 'inline_style_rejected', $ys_p3a_codes( $ys_p3a_v['warnings'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:paragraph {"style":{"color":{"text":"#f00"}}} --><p>x</p><!-- /wp:paragraph -->', $ys_p3a_mctx );
$ys_p3a_check( 'core 區塊 JSON style 拒收', in_array( 'inline_style_rejected', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:greenshift-blocks/element {"id":"gsbp-1","styleAttributes":{"color":["red"]}} --><div class="gsbp-1"></div><!-- /wp:greenshift-blocks/element -->', $ys_p3a_mctx );
$ys_p3a_check( '逐區塊 styleAttributes 拒收', in_array( 'inline_style_rejected', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:greenshift-blocks/element {"id":"gsbp-1","customJs":"alert(1)","customJsEnabled":true} --><div class="gsbp-1"></div><!-- /wp:greenshift-blocks/element -->', [ 'mode' => 'warn' ] + $ys_p3a_mctx );
$ys_p3a_check( 'customJs 拒收（warn 模式也拒）', in_array( 'script_rejected', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:html --><script>alert(1)</script><!-- /wp:html -->', [ 'mode' => 'warn' ] + $ys_p3a_mctx );
$ys_p3a_check( '<script 拒收（warn 模式也拒）', in_array( 'script_rejected', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:paragraph --><p><a href="#" onclick="x()">x</a></p><!-- /wp:paragraph -->', $ys_p3a_mctx );
$ys_p3a_check( 'on* 事件屬性拒收', in_array( 'script_rejected', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:paragraph --><p><a href="javascript:alert(1)">x</a></p><!-- /wp:paragraph -->', $ys_p3a_mctx );
$ys_p3a_check( 'javascript: 網址拒收', in_array( 'script_rejected', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( "<!-- wp:paragraph --><p>\u{E001}x</p><!-- /wp:paragraph -->", $ys_p3a_mctx );
$ys_p3a_check( '私用區字元拒收', in_array( 'private_use_char', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:paragraph --><p>x</p>', $ys_p3a_mctx );
$ys_p3a_check( '開關註解不平衡拒收', in_array( 'block_unbalanced', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:paragraph {"a":} --><p>x</p><!-- /wp:paragraph -->', $ys_p3a_mctx );
$ys_p3a_check( '區塊 JSON 解析失敗拒收', in_array( 'block_json_invalid', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:evil/thing /-->', $ys_p3a_mctx );
$ys_p3a_check( '不在白名單的區塊拒收', in_array( 'block_not_allowed', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:greenshift-blocks/element {"id":"gsbp-1","className":"made-up"} --><div class="made-up"></div><!-- /wp:greenshift-blocks/element -->', $ys_p3a_mctx );
$ys_p3a_check( '未定義的類別警告', in_array( 'unknown_class', $ys_p3a_codes( $ys_p3a_v['warnings'] ), true ) && [] === $ys_p3a_v['errors'] );
$ys_p3a_v = YSGsMarkupValidator::validate( '<!-- wp:html --><div>x</div><!-- /wp:html -->', [ 'unfiltered_html' => false ] + $ys_p3a_mctx );
$ys_p3a_check( 'core/html 沒有 unfiltered_html 拒收', in_array( 'block_not_allowed', $ys_p3a_codes( $ys_p3a_v['errors'] ), true ) );

// ── 區塊位置解析 ──────────────────────────────────────
$ys_p3a_doc  = "<!-- wp:greenshift-blocks/element {\"id\":\"gsbp-aaa\",\"type\":\"inner\"} -->\n<div class=\"gsbp-aaa\"><!-- wp:greenshift-blocks/element {\"id\":\"gsbp-bbb\",\"type\":\"text\",\"textContent\":\"A\"} --><p class=\"gsbp-bbb\">A</p><!-- /wp:greenshift-blocks/element --></div>\n<!-- /wp:greenshift-blocks/element -->\n\n<!-- wp:ys-acme/sec {\"kind\":\"faq\"} /-->";
$ys_p3a_tree = YSGsBlockText::tokenize( $ys_p3a_doc );
$ys_p3a_check( 'tokenize 成功、頂層 2 個', is_array( $ys_p3a_tree ) && 2 === count( $ys_p3a_tree ) );
$ys_p3a_node = is_array( $ys_p3a_tree ) ? YSGsBlockText::find( $ys_p3a_tree, 'gsbp-bbb', '' ) : null;
$ys_p3a_check( 'find 以 id 找到子區塊、路徑 0.0', is_array( $ys_p3a_node ) && '0.0' === $ys_p3a_node['path'] );
$ys_p3a_node2 = is_array( $ys_p3a_tree ) ? YSGsBlockText::find( $ys_p3a_tree, '', '1' ) : null;
$ys_p3a_check( 'find 以路徑找到自閉合區塊', is_array( $ys_p3a_node2 ) && 'ys-acme/sec' === $ys_p3a_node2['name'] && $ys_p3a_node2['void'] );
if ( is_array( $ys_p3a_node ) ) {
	$ys_p3a_new = substr( $ys_p3a_doc, 0, $ys_p3a_node['start'] ) . 'X' . substr( $ys_p3a_doc, $ys_p3a_node['end'] );
	$ys_p3a_check( '位置式替換不動其他區塊', false !== strpos( $ys_p3a_new, '<div class="gsbp-aaa">X</div>' ) && false !== strpos( $ys_p3a_new, '<!-- wp:ys-acme/sec {"kind":"faq"} /-->' ) );
}
$ys_p3a_check( 'count 數到 3 個區塊', is_array( $ys_p3a_tree ) && 3 === YSGsBlockText::count( $ys_p3a_tree ) );

// ── Rank Math 輸入驗證 ────────────────────────────────
$ys_p3a_r = YSRankMathTools::normalize_robots( [ 'index', 'noindex' ] );
$ys_p3a_check( 'robots：index 與 noindex 同時給拒收', is_wp_error( $ys_p3a_r ) );
$ys_p3a_r = YSRankMathTools::normalize_robots( [ 'noindex', 'nofollow', 'noarchive' ] );
$ys_p3a_check( 'robots：合法值通過', is_array( $ys_p3a_r ) && in_array( 'noindex', $ys_p3a_r, true ) );
$ys_p3a_r = YSRankMathTools::normalize_robots( [ 'index', 'bogus' ] );
$ys_p3a_check( 'robots：不認得的值拒收', is_wp_error( $ys_p3a_r ) );
$ys_p3a_r = YSRankMathTools::validate_canonical( 'https://evil.example/page/' );
$ys_p3a_check( 'canonical：別站網址拒收', is_wp_error( $ys_p3a_r ) );
$ys_p3a_r = YSRankMathTools::validate_canonical( home_url( '/about/' ) );
$ys_p3a_check( 'canonical：本站網址通過', is_string( $ys_p3a_r ) && '' !== $ys_p3a_r );
$ys_p3a_r = YSRankMathTools::validate_canonical( 'javascript:alert(1)' );
$ys_p3a_check( 'canonical：javascript: 拒收', is_wp_error( $ys_p3a_r ) );

// ── 元件文件路徑防護 ──────────────────────────────────
$ys_p3a_dir = YS_MCP_PLUGIN_DIR;
$ys_p3a_check( '文件路徑：外掛內的 .md 可讀', is_string( YSComponentRegistry::safe_doc_path( $ys_p3a_dir, 'README.md' ) ) );
$ys_p3a_check( '文件路徑：../ 穿越拒絕', is_wp_error( YSComponentRegistry::safe_doc_path( $ys_p3a_dir, '../ys-mcp/README.md' ) ) );
$ys_p3a_check( '文件路徑：.php 拒絕', is_wp_error( YSComponentRegistry::safe_doc_path( $ys_p3a_dir, 'ys-mcp.php' ) ) );
$ys_p3a_check( '文件路徑：檔名含 secret 的 .json 拒絕', is_wp_error( YSComponentRegistry::safe_doc_path( $ys_p3a_dir, 'client-secret.json' ) ) );

// ── 永遠要核准 ────────────────────────────────────────
// 1.4.0：greenshift-class-upsert 不在永遠要核准清單（站主自己維護全站外觀；維持破壞性、預設要核准，可以改自動）。
$ys_p3a_check( 'option-update 在永遠要核准清單', YSAbilityPolicy::is_always_approval_name( 'ys-mcp/option-update' ) );
$ys_p3a_check( '永遠要核准的工具不能被改成自動', YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::sanitize_mode( 'ys-mcp/option-update', YSAbilityPolicy::MODE_AUTO ) );
$ys_p3a_check( 'greenshift-class-upsert 不在永遠要核准清單（1.4.0）', ! YSAbilityPolicy::is_always_approval_name( 'ys-mcp/greenshift-class-upsert' ) );
$ys_p3a_check( 'greenshift-class-upsert 可以設成自動（1.4.0）', YSAbilityPolicy::MODE_AUTO === YSAbilityPolicy::sanitize_mode( 'ys-mcp/greenshift-class-upsert', YSAbilityPolicy::MODE_AUTO ) );

echo "\n結果：PASS {$ys_p3a_pass}　FAIL {$ys_p3a_fail}\n";
if ( $ys_p3a_fail > 0 ) {
	exit( 1 );
}
