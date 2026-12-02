<?php
/**
 * YS MCP 自我測試：0.3.0-beta.1 SKILLS 通用路徑
 *
 * 用法（DEV）：wp eval-file <外掛或原始碼目錄>/tests/selftest-skills.php
 * - 解析：YAML 前言最小解析器、缺 name、壞 YAML、超過大小、symlink、../、私用區字元、金鑰遮蔽、.json 範例。
 * - 三層覆蓋（站台＞模組＞共用、同層重複、多站子站）、篩選、相關 skills、initialize 長度上限、module-block-example 用的範例挑選。
 * - 工具註冊（core 唯讀、所有預設組合都包含）、後台分頁、版本。
 * - 發布前審查修正（[15]）：skill-get 指定 layer 時用那一層自己的優先序、上層有同名時同層重複照列 duplicate_name、
 *   子站資料夾上層（sites）是符號連結就不讀、safe_path 之後換成連結時 read 讀完再核實際位置。
 * 測試檔案建在系統暫存資料夾的 ysmcp03-skills-selftest-* 底下，跑完整個刪掉；不寫資料庫、不寫 transient。
 * 每項印 PASS／FAIL；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Tools\Skills\YSSkillExamples;
use YangSheep\MCP\Tools\Skills\YSSkillParser;
use YangSheep\MCP\Tools\Skills\YSSkillRepository;
use YangSheep\MCP\Tools\Skills\YSSkillScanner;
use YangSheep\MCP\Tools\Skills\YSSkillTools;
use YangSheep\MCP\Tools\Skills\YSSkillYaml;

$sk_fail  = 0;
$sk_pass  = 0;
$sk_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$sk_fail, &$sk_pass ): void {
	if ( $ok ) {
		++$sk_pass;
		echo "PASS  {$label}\n";
	} else {
		++$sk_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? "  ({$extra})" : '' ) . "\n";
	}
};
$sk_codes = static function ( array $errors, string $source_part = '' ): array {
	$out = [];
	foreach ( $errors as $e ) {
		if ( '' === $source_part || false !== strpos( (string) ( $e['source'] ?? '' ), $source_part ) ) {
			$out[] = (string) $e['code'];
		}
	}
	return $out;
};

if ( ! class_exists( YSSkillRepository::class ) ) {
	$sk_check( '[0] SKILLS 類別存在', false, 'YangSheep\\MCP\\Tools\\Skills\\YSSkillRepository 不存在' );
	echo "\n合計：{$sk_pass} 通過，{$sk_fail} 失敗\n";
	exit( 1 );
}

// ═══════════════ 1. YAML 最小解析器 ═══════════════
$sk_y = YSSkillYaml::parse( "name: a-b   # 註解\ndescription: \"含 # 的說明\"\napplies_to:\n  blocks: [ys-x/hero, 'ys-x/card']\n  packs:\n    - greenshift\n    - blocksy\n  post_types:\n  - page\norder: 10\n" );
$sk_check( '[1] YAML：純量、行尾註解、引號裡的 #', '' === $sk_y['error'] && 'a-b' === $sk_y['data']['name'] && '含 # 的說明' === $sk_y['data']['description'], (string) $sk_y['error'] );
$sk_check( '[1] YAML：流式陣列、區塊陣列（含與鍵同縮排的寫法）', '' === $sk_y['error'] && [ 'ys-x/hero', 'ys-x/card' ] === $sk_y['data']['applies_to']['blocks'] && [ 'greenshift', 'blocksy' ] === $sk_y['data']['applies_to']['packs'] && [ 'page' ] === $sk_y['data']['applies_to']['post_types'] );
$sk_check( '[1] YAML：order 讀成字串（由驗證轉整數）', '10' === ( $sk_y['data']['order'] ?? null ) );
foreach (
	[
		'重複的鍵'             => "name: a\nname: b\n",
		'tab 縮排'            => "applies_to:\n\tblocks: [a/b]\n",
		'值裡有「: 」沒加引號' => "description: 注意: 不要\n",
		'錨點'                => "name: &x a\n",
		'多行字串'             => "description: |\n  第一行\n",
		'超過兩層'             => "applies_to:\n  blocks:\n    deeper:\n      - a\n",
		'沒有冒號'             => "name a\n",
		'引號沒關'             => "description: \"沒有關\n",
		'流式物件'             => "applies_to: {blocks: [a/b]}\n",
	] as $sk_label => $sk_text
) {
	$sk_r = YSSkillYaml::parse( $sk_text );
	$sk_check( "[1] YAML：{$sk_label} → 錯誤", '' !== $sk_r['error'], wp_json_encode( $sk_r['data'] ) );
}
$sk_s = YSSkillYaml::split( "---\nname: x\n---\n\n# 本文\n" );
$sk_check( '[1] 前言切割：有前言、本文去掉開頭空行', $sk_s['has'] && "name: x\n" === $sk_s['yaml'] && "# 本文\n" === $sk_s['body'] && '' === $sk_s['error'] );
$sk_s = YSSkillYaml::split( "---\nname: x\n\n# 沒有結尾\n" );
$sk_check( '[1] 前言切割：沒有結尾的 --- → frontmatter_unclosed', 'frontmatter_unclosed' === $sk_s['error'] );
$sk_s = YSSkillYaml::split( "\xEF\xBB\xBF---\r\nname: x\r\n---\r\nbody\r\n" );
$sk_check( '[1] 前言切割：BOM 與 CRLF', $sk_s['has'] && "name: x\n" === $sk_s['yaml'] && "body\n" === $sk_s['body'] );

// ═══════════════ 2. .md 檔頭驗證 ═══════════════
$sk_md = static fn( string $front, string $body = "本文\n" ): array => YSSkillParser::parse_markdown( "---\n" . $front . "---\n" . $body );
$sk_r  = $sk_md( "name: good-one\ndescription: 好的說明\napplies_to:\n  blocks: [ys-x/hero, ys-x/*]\n  abilities: [ys-x/case-update]\norder: -5\nunknown_key: 忽略\n" );
$sk_check( '[2] 合法檔頭：採用、order 轉整數、未知鍵忽略', null !== $sk_r['skill'] && 'good-one' === $sk_r['skill']['name'] && -5 === $sk_r['skill']['order'] && [] === $sk_r['errors'], wp_json_encode( $sk_r['errors'] ) );
$sk_check( '[2] applies_to 收萬用字元 ys-x/* 與 abilities', null !== $sk_r['skill'] && [ 'ys-x/hero', 'ys-x/*' ] === $sk_r['skill']['applies_to']['blocks'] && [ 'ys-x/case-update' ] === $sk_r['skill']['applies_to']['abilities'] );
foreach (
	[
		'缺 name'                => [ "description: 說明\n", 'missing_name' ],
		'name 大寫'              => [ "name: Bad\ndescription: 說明\n", 'bad_name' ],
		'name 超過 64 字'        => [ 'name: ' . str_repeat( 'a', 65 ) . "\ndescription: 說明\n", 'bad_name' ],
		'缺 description'         => [ "name: x\n", 'missing_description' ],
		'description 超過 300 字' => [ "name: x\ndescription: " . str_repeat( '字', 301 ) . "\n", 'bad_description' ],
		'description 兩行'        => [ "name: x\ndescription: \"a\\nb\"\n", 'bad_description' ],
		'applies_to 不是物件'     => [ "name: x\ndescription: d\napplies_to: [a]\n", 'bad_applies_to' ],
		'blocks 格式錯'          => [ "name: x\ndescription: d\napplies_to:\n  blocks: [NotABlock]\n", 'bad_applies_to' ],
		'order 不是整數'         => [ "name: x\ndescription: d\norder: first\n", 'bad_order' ],
		'壞 YAML'                => [ "name: x\ndescription: \"沒關\n", 'yaml_syntax' ],
	] as $sk_label => [ $sk_front, $sk_code ]
) {
	$sk_r = $sk_md( $sk_front );
	$sk_check( "[2] {$sk_label} → 不採用、錯誤 {$sk_code}", null === $sk_r['skill'] && in_array( $sk_code, array_column( $sk_r['errors'], 'code' ), true ), wp_json_encode( $sk_r['errors'], JSON_UNESCAPED_UNICODE ) );
}
$sk_r = YSSkillParser::parse_markdown( "# 沒有檔頭\n\n內容\n" );
$sk_check( '[2] 沒有前言 → missing_frontmatter、不採用', null === $sk_r['skill'] && in_array( 'missing_frontmatter', array_column( $sk_r['errors'], 'code' ), true ) );
$sk_r = $sk_md( "name: pua-test\ndescription: 說明\u{E001}有私用區\n", "本文\u{F8FF}有私用區\n" );
$sk_check( '[2] 私用區字元：description 與本文都去掉', null !== $sk_r['skill'] && '說明有私用區' === $sk_r['skill']['description'] && false === strpos( $sk_r['body'], "\u{F8FF}" ) );
$sk_secret = 'sk' . '_live_' . str_repeat( 'Ab3', 14 );
$sk_r      = $sk_md( "name: secret-test\ndescription: \"金鑰 api_key={$sk_secret}\"\n", "設定 api_key={$sk_secret}\nBearer abcdefghijklmnop123\n" );
$sk_check( '[2] 金鑰遮蔽：description 與本文', null !== $sk_r['skill'] && false === strpos( $sk_r['skill']['description'], $sk_secret ) && false === strpos( $sk_r['body'], $sk_secret ) && false === strpos( $sk_r['body'], 'abcdefghijklmnop123' ), $sk_r['body'] );
$sk_check( '[2] 第一段：略過標題、表格，取第一段文字', '這是第一段 說明。' === YSSkillParser::first_paragraph( "# 標題\n\n## 小節\n\n| a | b |\n|---|---|\n\n這是第一段\n說明。\n\n第二段\n" ) );

// ═══════════════ 3. .json 區塊範例 ═══════════════
$sk_j = YSSkillParser::parse_examples( wp_json_encode( [ 'title' => '單一', 'description' => 'd', 'block' => 'ys-x/hero', 'kind' => 'photo', 'markup' => '<!-- wp:ys-x/hero {"kind":"photo"} /-->' ] ) );
$sk_check( '[3] .json：單一物件', 1 === count( $sk_j['examples'] ) && 'photo' === $sk_j['examples'][0]['kind'] && [] === $sk_j['errors'] );
$sk_j = YSSkillParser::parse_examples(
	wp_json_encode(
		[
			[ 'title' => 'A', 'description' => 'a', 'block' => 'ys-x/hero', 'markup' => '<!-- wp:ys-x/hero /-->' ],
			[ 'title' => 'B', 'block' => 'ys-x/hero', 'markup' => '<p>不是區塊</p>' ],
			[ 'title' => 'C', 'block' => 'Bad Name', 'markup' => '<!-- wp:ys-x/hero /-->' ],
			'不是物件',
			[ 'title' => 'D', 'description' => 'd', 'block' => 'core/paragraph', 'markup' => "<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->" ],
		]
	)
);
$sk_check( '[3] .json：陣列，壞的逐個列錯、好的照收（core/ 區塊用短名比對）', 2 === count( $sk_j['examples'] ) && 3 === count( $sk_j['errors'] ), wp_json_encode( $sk_j['errors'], JSON_UNESCAPED_UNICODE ) );
$sk_j = YSSkillParser::parse_examples( '{ "title": "壞" ' );
$sk_check( '[3] .json：壞 JSON → json_invalid', [] === $sk_j['examples'] && in_array( 'json_invalid', array_column( $sk_j['errors'], 'code' ), true ) );
$sk_j = YSSkillParser::parse_examples( '"只是字串"' );
$sk_check( '[3] .json：不是物件或陣列 → json_not_example', in_array( 'json_not_example', array_column( $sk_j['errors'], 'code' ), true ) );

// ═══════════════ 4. 檔案：建測試資料夾 ═══════════════
$sk_base = trailingslashit( get_temp_dir() ) . 'ysmcp03-skills-selftest-' . strtolower( wp_generate_password( 8, false ) );
$sk_put  = static function ( string $rel, string $text ) use ( $sk_base ): string {
	$abs = $sk_base . '/' . $rel;
	wp_mkdir_p( dirname( $abs ) );
	file_put_contents( $abs, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	return $abs;
};
$sk_fm   = static fn( string $name, string $desc, string $extra = '', string $body = "本文\n" ): string => "---\nname: {$name}\ndescription: {$desc}\n{$extra}---\n{$body}";
$sk_rmrf = static function ( string $dir ) use ( &$sk_rmrf ): void {
	if ( is_link( $dir ) || is_file( $dir ) ) {
		unlink( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		return;
	}
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( (array) scandir( $dir ) as $item ) {
		if ( '.' !== $item && '..' !== $item ) {
			$sk_rmrf( $dir . '/' . $item );
		}
	}
	rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
};

try {
	// 站台層（根）
	$sk_put( 'site/ysmcp03-override.md', $sk_fm( 'shared-name', '站台版本' ) );
	$sk_put( 'site/ysmcp03-general.md', $sk_fm( 'site-general', '站台的整站通用說明（根）' ) );
	$sk_put( 'site/sites/2/ysmcp03-sub-only.md', $sk_fm( 'sub-only', '只在 sites/2 資料夾，根掃描不讀' ) );
	$sk_put( 'site/nested/ysmcp03-nested.md', $sk_fm( 'nested-one', '一層子資料夾可以' ) );
	$sk_put( 'site/nested/deeper/ysmcp03-deep.md', $sk_fm( 'too-deep', '兩層子資料夾不讀' ) );
	$sk_put( 'site/ysmcp03-nofront.md', "# 沒有檔頭\n" );
	$sk_put( 'site/ysmcp03-badyaml.md', "---\nname: bad-yaml\ndescription: \"沒關\n---\n本文\n" );
	$sk_put( 'site/ysmcp03-big.md', $sk_fm( 'too-big', '太大', '', str_repeat( 'x', 205000 ) ) );
	$sk_put( 'site/ysmcp03-pua.md', $sk_fm( 'pua-file', "說明\u{E123}私用區", '', "本文\u{E123}私用區\n" ) );
	$sk_put( 'site/ysmcp03-masked.md', $sk_fm( 'secret-file', '含金鑰的檔', '', "api_key: {$sk_secret}\n" ) ); // 檔名不能含 secret（會被當成敏感檔名不讀）。
	$sk_put( 'site/ysmcp03-notes.txt', "不收 txt\n" );
	$sk_put( 'site/ysmcp03-api-key.md', $sk_fm( 'looks-secret', '檔名像金鑰' ) );
	$sk_put( 'site/ysmcp03-example.json', wp_json_encode( [ [ 'title' => '照片版', 'description' => 'photo', 'block' => 'ys-test/hero', 'kind' => 'photo', 'markup' => '<!-- wp:ys-test/hero {"kind":"photo"} /-->' ], [ 'title' => '影片版', 'block' => 'ys-test/hero', 'markup' => '<!-- wp:ys-test/hero {"kind":"video"} /-->' ], [ 'title' => '壞的', 'block' => 'ys-test/hero' ] ] ) );
	$sk_put( 'site/ysmcp03-badjson.json', '{ "title": ' );
	$sk_put( 'outside/ysmcp03-outside.md', $sk_fm( 'outside', '資料夾外面的檔案' ) );
	$sk_symlink = function_exists( 'symlink' ) && @symlink( $sk_base . '/outside/ysmcp03-outside.md', $sk_base . '/site/ysmcp03-link.md' ) && @symlink( $sk_base . '/outside', $sk_base . '/site/linkdir' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	// 多站子站資料夾（站台層，排在根前面）
	$sk_put( 'sub2/ysmcp03-general.md', $sk_fm( 'site-general', '子站版本（sites/2）' ) );
	// 模組層
	$sk_put( 'module/ysmcp03-mod.md', $sk_fm( 'shared-name', '模組版本', "applies_to:\n  blocks: [ys-test/hero]\n" ) );
	$sk_put( 'module/ysmcp03-hero.md', $sk_fm( 'hero-guide', '主視覺區塊怎麼用', "applies_to:\n  blocks: [ys-test/hero]\n  packs: [greenshift]\n  post_types: [page]\norder: 5\n" ) );
	$sk_put( 'module/ysmcp03-wild.md', $sk_fm( 'wild-guide', '整個 ys-test 命名空間', "applies_to:\n  blocks: [ys-test/*]\n" ) );
	$sk_put( 'module/ysmcp03-general-mod.md', $sk_fm( 'module-general', '模組的整站通用說明', "order: 1\n" ) );
	// 同一個資料夾同名：路徑排前面的 a 採用；b 寫了 order 9，列表裡排在 a 前面（測 skill-get 指定 layer 時給採用中的版本）。
	$sk_put( 'module/ysmcp03-dup-a.md', $sk_fm( 'mod-dup', '同層同名 A（路徑在前，採用）' ) );
	$sk_put( 'module/ysmcp03-dup-b.md', $sk_fm( 'mod-dup', '同層同名 B（被蓋掉）', "order: 9\n" ) );
	// 共用層（假的指引資料夾）
	$sk_put( 'shared/shared-name.md', "# 共用指引\n\n共用版本第一段。\n" );
	$sk_put( 'shared/plain.md', "# 只有標題\n\n## 小節\n\n第一段文字。\n" );
	$sk_put( 'shared/not-listed.md', "# 沒列在清單\n" );
	// 上限：51 個檔、合計超過 1 MB
	for ( $sk_i = 1; $sk_i <= 51; $sk_i++ ) {
		$sk_put( sprintf( 'many/ysmcp03-%02d.md', $sk_i ), $sk_fm( sprintf( 'many-%02d', $sk_i ), 'x' ) );
	}
	for ( $sk_i = 1; $sk_i <= 6; $sk_i++ ) {
		$sk_put( "total/ysmcp03-t{$sk_i}.md", $sk_fm( "total-{$sk_i}", 'x', '', str_repeat( 'y', 190000 ) ) );
	}

	$sk_roots = [
		[ 'id' => 'site:sites/2', 'layer' => 'site', 'rank' => 0, 'dir' => $sk_base . '/sub2', 'label' => 'wp-content/ys-mcp-skills/sites/2', 'module' => '' ],
		[ 'id' => 'site', 'layer' => 'site', 'rank' => 1, 'dir' => $sk_base . '/site', 'label' => 'wp-content/ys-mcp-skills', 'module' => '', 'reserved' => [ 'sites' ] ],
		[ 'id' => 'plugin:ysmcp03-test', 'layer' => 'module', 'rank' => 2, 'dir' => $sk_base . '/module', 'label' => 'plugins/ysmcp03-test/ys-mcp-skills', 'module' => 'ysmcp03-test' ],
		[ 'id' => 'shared', 'layer' => 'shared', 'rank' => 0, 'dir' => $sk_base . '/shared', 'label' => 'ys-mcp/guides', 'module' => '', 'guides' => [ 'shared-name' => '共用版本的說明（清單）', 'plain' => '' ] ],
	];
	$sk_index = YSSkillRepository::build( $sk_roots );
	$sk_find  = static function ( array $index, string $name, string $layer = '', ?bool $shadowed = null ): array {
		$out = [];
		foreach ( $index['skills'] as $s ) {
			if ( $name === $s['name'] && ( '' === $layer || $layer === $s['layer'] ) && ( null === $shadowed || $shadowed === $s['shadowed'] ) ) {
				$out[] = $s;
			}
		}
		return $out;
	};

	// ═══════════════ 5. 掃描與錯誤 ═══════════════
	$sk_site_codes = $sk_codes( $sk_index['errors'], 'wp-content/ys-mcp-skills/' );
	foreach ( [ 'missing_frontmatter', 'yaml_syntax', 'too_large', 'too_deep', 'unsupported_type', 'sensitive_name', 'json_invalid', 'example_invalid' ] as $sk_code ) {
		$sk_check( "[5] 站台層錯誤列出 {$sk_code}", in_array( $sk_code, $sk_site_codes, true ), implode( ',', $sk_site_codes ) );
	}
	if ( $sk_symlink ) {
		$sk_link_errors = array_filter( $sk_index['errors'], static fn( $e ) => 'symlink' === $e['code'] );
		$sk_check( '[5] symlink 檔與資料夾都不跟隨（列 symlink 錯誤兩筆）', 2 === count( $sk_link_errors ) && [] === $sk_find( $sk_index, 'outside' ), (string) count( $sk_link_errors ) );
	} else {
		$sk_check( '[5] symlink（主機不能建 symlink，略過）', true );
	}
	$sk_check( '[5] sites/ 保留資料夾不當子資料夾讀', [] === $sk_find( $sk_index, 'sub-only' ) );
	$sk_check( '[5] 一層子資料夾可以讀', 1 === count( $sk_find( $sk_index, 'nested-one', 'site' ) ) );
	$sk_check( '[5] 兩層子資料夾不讀', [] === $sk_find( $sk_index, 'too-deep' ) );
	$sk_check( '[5] 超過 200 KB 不讀', [] === $sk_find( $sk_index, 'too-big' ) );
	$sk_check( '[5] 檔名像金鑰的不讀', [] === $sk_find( $sk_index, 'looks-secret' ) );
	$sk_pua = $sk_find( $sk_index, 'pua-file' );
	$sk_check( '[5] 私用區字元：清單的 description 去掉', 1 === count( $sk_pua ) && '說明私用區' === $sk_pua[0]['description'] );
	$sk_check( '[5] 錯誤的 source 是相對路徑（不含主機路徑）', [] === array_filter( $sk_index['errors'], static fn( $e ) => false !== strpos( (string) $e['source'], $sk_base ) ) );

	// ═══════════════ 6. 三層覆蓋 ═══════════════
	$sk_active = $sk_find( $sk_index, 'shared-name', '', false );
	$sk_check( '[6] 同名：站台版本採用', 1 === count( $sk_active ) && 'site' === $sk_active[0]['layer'] && '站台版本' === $sk_active[0]['description'] );
	$sk_mod = $sk_find( $sk_index, 'shared-name', 'module' );
	$sk_check( '[6] 同名：模組版本標 shadowed、指向站台來源', 1 === count( $sk_mod ) && true === $sk_mod[0]['shadowed'] && 'wp-content/ys-mcp-skills/ysmcp03-override.md' === ( $sk_mod[0]['shadowed_by'] ?? '' ) );
	$sk_shared = $sk_find( $sk_index, 'shared-name', 'shared' );
	$sk_check( '[6] 同名：共用版本標 shadowed；共用層用清單說明', 1 === count( $sk_shared ) && true === $sk_shared[0]['shadowed'] && '共用版本的說明（清單）' === $sk_shared[0]['description'] );
	$sk_plain = $sk_find( $sk_index, 'plain', 'shared' );
	$sk_check( '[6] 共用層沒有清單說明 → 用第一段；檔名當 name', 1 === count( $sk_plain ) && '第一段文字。' === $sk_plain[0]['description'] && 'ys-mcp/guides/plain.md' === $sk_plain[0]['source'] );
	$sk_check( '[6] 共用層只收清單上的指引', [] === $sk_find( $sk_index, 'not-listed' ) );
	$sk_gen = $sk_find( $sk_index, 'site-general', 'site', false );
	$sk_check( '[6] 多站子站資料夾（sites/2）蓋過站台根', 1 === count( $sk_gen ) && '子站版本（sites/2）' === $sk_gen[0]['description'] );
	$sk_check( '[6] 同層同名列 duplicate_name', in_array( 'duplicate_name', $sk_codes( $sk_index['errors'] ), true ) );
	$sk_dup_on  = $sk_find( $sk_index, 'mod-dup', 'module', false );
	$sk_dup_off = $sk_find( $sk_index, 'mod-dup', 'module', true );
	$sk_check( '[6] 同一個資料夾同名：路徑排前面的採用，另一個 shadowed_by 指向它', 1 === count( $sk_dup_on ) && 1 === count( $sk_dup_off ) && '同層同名 A（路徑在前，採用）' === $sk_dup_on[0]['description'] && 'plugins/ysmcp03-test/ys-mcp-skills/ysmcp03-dup-a.md' === ( $sk_dup_off[0]['shadowed_by'] ?? '' ) );

	// ═══════════════ 7. 篩選、相關 skills ═══════════════
	$sk_names = static fn( array $list ): array => array_values( array_unique( array_column( $list, 'name' ) ) );
	$sk_f     = YSSkillRepository::filter( $sk_index['skills'], [ 'block' => 'ys-test/hero' ] );
	$sk_check( '[7] 篩 block=ys-test/hero：hero-guide、wild-guide、被蓋掉的模組版 shared-name', [ 'hero-guide', 'shared-name', 'wild-guide' ] === ( static function ( $n ) { sort( $n ); return $n; } )( $sk_names( $sk_f ) ), implode( ',', $sk_names( $sk_f ) ) );
	$sk_f = YSSkillRepository::filter( $sk_index['skills'], [ 'block' => 'ys-test/card' ] );
	$sk_check( '[7] 萬用字元 ys-test/* 對得上 ys-test/card', [ 'wild-guide' ] === $sk_names( $sk_f ) );
	$sk_f = YSSkillRepository::filter( $sk_index['skills'], [ 'pack' => 'greenshift' ] );
	$sk_check( '[7] 篩 pack=greenshift', [ 'hero-guide' ] === $sk_names( $sk_f ) );
	$sk_f = YSSkillRepository::filter( $sk_index['skills'], [ 'post_type' => 'page', 'layer' => 'module' ] );
	$sk_check( '[7] 篩 post_type＋layer（AND）', [ 'hero-guide' ] === $sk_names( $sk_f ) );
	$sk_f = YSSkillRepository::filter( $sk_index['skills'], [ 'layer' => 'shared' ] );
	$sk_check( '[7] 篩 layer=shared', [ 'plain', 'shared-name' ] === ( static function ( $n ) { sort( $n ); return $n; } )( $sk_names( $sk_f ) ) );
	$sk_rel = YSSkillRepository::related( $sk_index, 'greenshift', [] );
	$sk_check( '[7] 相關 skills：pack 對得上', [ 'hero-guide' ] === $sk_rel, implode( ',', $sk_rel ) );
	$sk_rel = YSSkillRepository::related( $sk_index, 'core', [ 'ys-test/hero', 'core/paragraph' ] );
	$sk_check( '[7] 相關 skills：block 對得上（被蓋掉的不算）', [ 'hero-guide', 'wild-guide' ] === $sk_rel, implode( ',', $sk_rel ) );
	$sk_check( '[7] 相關 skills：都對不上回空', [] === YSSkillRepository::related( $sk_index, 'blocksy', [ 'core/image' ] ) );

	// ═══════════════ 8. 工具輸出（skills-list、skill-get） ═══════════════
	$sk_list = YSSkillTools::list_from( $sk_index, [ 'layer' => 'module' ] );
	$sk_row  = $sk_list['skills'][0] ?? [];
	$sk_check( '[8] skills-list：欄位 name、description、layer、source、applies_to、shadowed', isset( $sk_row['name'], $sk_row['description'], $sk_row['layer'], $sk_row['source'], $sk_row['shadowed'] ) && array_key_exists( 'applies_to', $sk_row ), wp_json_encode( $sk_row, JSON_UNESCAPED_UNICODE ) );
	$sk_check( '[8] skills-list：有 errors 與 examples', isset( $sk_list['errors'], $sk_list['examples'] ) );
	$sk_check( '[8] skills-list：同層 order 小的先', 'module-general' === ( $sk_list['skills'][0]['name'] ?? '' ) && 'hero-guide' === ( $sk_list['skills'][1]['name'] ?? '' ), implode( ',', array_column( $sk_list['skills'], 'name' ) ) );
	$sk_get = YSSkillTools::get_from( $sk_index, [ 'name' => 'shared-name' ] );
	$sk_check( '[8] skill-get：預設讀採用的版本（站台）', is_array( $sk_get ) && 'site' === $sk_get['layer'] && false !== strpos( (string) $sk_get['content'], '本文' ) && isset( $sk_get['size'], $sk_get['source'] ), is_wp_error( $sk_get ) ? $sk_get->get_error_message() : '' );
	$sk_get = YSSkillTools::get_from( $sk_index, [ 'name' => 'shared-name', 'layer' => 'module' ] );
	$sk_check( '[8] skill-get：指定 layer 讀被蓋掉的版本', is_array( $sk_get ) && 'module' === $sk_get['layer'] && true === $sk_get['shadowed'] );
	$sk_get = YSSkillTools::get_from( $sk_index, [ 'name' => 'mod-dup', 'layer' => 'module' ] );
	$sk_check( '[8] skill-get：指定 layer、那一層有採用中的版本就給它（同層同名不看列表順序）', is_array( $sk_get ) && false === $sk_get['shadowed'] && '同層同名 A（路徑在前，採用）' === $sk_get['description'], is_wp_error( $sk_get ) ? $sk_get->get_error_message() : (string) ( $sk_get['description'] ?? '' ) );
	$sk_get = YSSkillTools::get_from( $sk_index, [ 'name' => 'site-general', 'layer' => 'site' ] );
	$sk_check( '[8] skill-get：指定 layer＝site 給採用中的子站版本', is_array( $sk_get ) && '子站版本（sites/2）' === $sk_get['description'], is_wp_error( $sk_get ) ? $sk_get->get_error_message() : (string) ( $sk_get['description'] ?? '' ) );
	$sk_get = YSSkillTools::get_from( $sk_index, [ 'name' => 'secret-file' ] );
	$sk_check( '[8] skill-get：本文金鑰遮蔽', is_array( $sk_get ) && false === strpos( (string) $sk_get['content'], $sk_secret ) && false !== strpos( (string) $sk_get['content'], '[遮蔽]' ) );
	$sk_get = YSSkillTools::get_from( $sk_index, [ 'name' => 'pua-file' ] );
	$sk_check( '[8] skill-get：本文去私用區字元', is_array( $sk_get ) && false === strpos( (string) $sk_get['content'], "\u{E123}" ) && false !== strpos( (string) $sk_get['content'], '本文私用區' ) );
	$sk_get = YSSkillTools::get_from( $sk_index, [ 'name' => 'no-such' ] );
	$sk_check( '[8] skill-get：找不到回錯誤', is_wp_error( $sk_get ) );
	$sk_get = YSSkillTools::get_from( $sk_index, [ 'name' => 'hero-guide', 'layer' => 'site' ] );
	$sk_check( '[8] skill-get：那一層沒有回錯誤', is_wp_error( $sk_get ) );

	// ═══════════════ 9. 路徑安全 ═══════════════
	foreach ( [ '../outside/ysmcp03-outside.md', 'nested/../../outside/ysmcp03-outside.md', '/etc/passwd', 'C:/Windows/win.ini', '.hidden.md', "a\0b.md", 'nested/deeper/ysmcp03-deep.md' ] as $sk_bad ) {
		$sk_check( '[9] safe_path 拒收 ' . addcslashes( $sk_bad, "\0" ), is_wp_error( YSSkillScanner::safe_path( $sk_base . '/site', $sk_bad ) ) );
	}
	if ( $sk_symlink ) {
		$sk_check( '[9] safe_path 拒收 symlink 檔', is_wp_error( YSSkillScanner::safe_path( $sk_base . '/site', 'ysmcp03-link.md' ) ) );
		$sk_check( '[9] safe_path 拒收經 symlink 資料夾的路徑', is_wp_error( YSSkillScanner::safe_path( $sk_base . '/site', 'linkdir/ysmcp03-outside.md' ) ) );
	}
	$sk_ok = YSSkillScanner::safe_path( $sk_base . '/site', 'nested/ysmcp03-nested.md' );
	$sk_check( '[9] safe_path 收一層子資料夾的檔', is_string( $sk_ok ) && is_file( $sk_ok ) );

	// ═══════════════ 10. 上限 ═══════════════
	$sk_many = YSSkillRepository::build( [ [ 'id' => 'site', 'layer' => 'site', 'rank' => 0, 'dir' => $sk_base . '/many', 'label' => 'many', 'module' => '' ] ] );
	$sk_check( '[10] 每個資料夾最多 50 檔（第 51 個列 too_many_files）', 50 === count( $sk_many['skills'] ) && in_array( 'too_many_files', $sk_codes( $sk_many['errors'] ), true ), (string) count( $sk_many['skills'] ) );
	$sk_total = YSSkillRepository::build( [ [ 'id' => 'site', 'layer' => 'site', 'rank' => 0, 'dir' => $sk_base . '/total', 'label' => 'total', 'module' => '' ] ] );
	$sk_check( '[10] 每個資料夾合計 1 MB（超過的列 folder_total_exceeded）', 5 === count( $sk_total['skills'] ) && in_array( 'folder_total_exceeded', $sk_codes( $sk_total['errors'] ), true ), (string) count( $sk_total['skills'] ) );

	// ═══════════════ 11. 指紋 ═══════════════
	$sk_fp1 = YSSkillRepository::fingerprint( $sk_roots );
	$sk_put( 'module/ysmcp03-hero.md', $sk_fm( 'hero-guide', '主視覺區塊怎麼用（改過）', "applies_to:\n  blocks: [ys-test/hero]\n" ) );
	clearstatcache();
	$sk_fp2 = YSSkillRepository::fingerprint( $sk_roots );
	$sk_put( 'module/ysmcp03-added.md', $sk_fm( 'added', '新加的檔' ) );
	$sk_fp3 = YSSkillRepository::fingerprint( $sk_roots );
	$sk_check( '[11] 指紋：改檔、加檔都會變', '' !== $sk_fp1 && $sk_fp1 !== $sk_fp2 && $sk_fp2 !== $sk_fp3 );
	$sk_check( '[11] 指紋：沒改就不變', YSSkillRepository::fingerprint( $sk_roots ) === $sk_fp3 );

	// ═══════════════ 12. initialize 說明 ═══════════════
	$sk_general = YSSkillRepository::general_skills( $sk_index );
	$sk_gnames  = array_column( $sk_general, 'name' );
	$sk_check( '[12] 整站通用：只收站台與模組層、沒有 applies_to、沒被蓋掉', in_array( 'site-general', $sk_gnames, true ) && in_array( 'module-general', $sk_gnames, true ) && ! in_array( 'hero-guide', $sk_gnames, true ) && ! in_array( 'plain', $sk_gnames, true ) && 1 === count( array_keys( $sk_gnames, 'site-general', true ) ), implode( ',', $sk_gnames ) );
	$sk_many_general = [];
	for ( $sk_i = 1; $sk_i <= 25; $sk_i++ ) {
		$sk_many_general[] = [ 'name' => sprintf( 'rule-%02d', $sk_i ), 'description' => str_repeat( '說', 300 ), 'layer' => 'site' ];
	}
	$sk_text = YSSkillRepository::format_instructions( $sk_many_general, 3 );
	$sk_check( '[12] initialize：總長度不超過上限', mb_strlen( $sk_text ) <= YSSkillRepository::INSTRUCTIONS_MAX_CHARS, (string) mb_strlen( $sk_text ) );
	$sk_check( '[12] initialize：最多 20 條', substr_count( $sk_text, '- rule-' ) <= 20 && substr_count( $sk_text, '- rule-' ) >= 1 );
	$sk_check( '[12] initialize：寫明站方提供、先用 skill-get 讀全文', false !== strpos( $sk_text, '站方提供的說明' ) && false !== strpos( $sk_text, 'skill-get' ) );
	$sk_short = YSSkillRepository::format_instructions( array_slice( $sk_many_general, 0, 2 ), 0 );
	$sk_check( '[12] initialize：條數少時全列', 2 === substr_count( $sk_short, '- rule-' ) );
	$sk_check( '[12] initialize：沒有通用 skill 回空字串', '' === YSSkillRepository::format_instructions( [], 0 ) );

	// ═══════════════ 13. module-block-example 用的 .json 範例 ═══════════════
	$sk_ex = YSSkillExamples::select( $sk_index['examples'], 'ys-test/hero', 'kind', '', null, null, 3 );
	$sk_check( '[13] 站上沒有實例：兩個 skill 範例都給、source=skill', 2 === count( $sk_ex ) && 'skill' === $sk_ex[0]['source'] && 'wp-content/ys-mcp-skills/ysmcp03-example.json' === $sk_ex[0]['path'] );
	$sk_ex = YSSkillExamples::select( $sk_index['examples'], 'ys-test/hero', 'kind', 'photo', null, null, 3 );
	$sk_check( '[13] 指定版型 photo：只給 photo', 1 === count( $sk_ex ) && '照片版' === $sk_ex[0]['title'] );
	$sk_ex = YSSkillExamples::select( $sk_index['examples'], 'ys-test/hero', 'kind', '', null, [ 'photo' ], 3 );
	$sk_check( '[13] 站上已有 photo：只補站上沒有的 video', 1 === count( $sk_ex ) && '影片版' === $sk_ex[0]['title'] && [ 'video' ] === ( $sk_ex[0]['missing_on_site'] ?? null ) );
	$sk_ex = YSSkillExamples::select( $sk_index['examples'], 'ys-test/hero', 'kind', 'photo', null, [ 'photo' ], 3 );
	$sk_check( '[13] 站上已有指定版型：不給', [] === $sk_ex );
	$sk_ex = YSSkillExamples::select( $sk_index['examples'], 'ys-test/other', '', '', null, null, 3 );
	$sk_check( '[13] 別的區塊：不給', [] === $sk_ex );

	// ═══════════════ 15. 發布前審查修正 ═══════════════
	// 指定 layer、那一層全被上層蓋掉：給那一層自己的優先序（根資料夾順序、路徑），不看列表的 order；那一層自己的重複照列 duplicate_name。
	$sk_put( 'lay-site/ysmcp03-layered.md', $sk_fm( 'layered', '站台版本（整體採用）' ) );
	$sk_put( 'lay-mod1/ysmcp03-layered-a.md', $sk_fm( 'layered', '模組層 A（第一個模組資料夾、路徑在前）' ) );
	$sk_put( 'lay-mod1/ysmcp03-layered-b.md', $sk_fm( 'layered', '模組層 B（同資料夾、路徑在後，order 1）', "order: 1\n" ) );
	$sk_put( 'lay-mod2/ysmcp03-layered.md', $sk_fm( 'layered', '模組層 C（第二個模組資料夾，order -1）', "order: -1\n" ) );
	$sk_lay = YSSkillRepository::build(
		[
			[ 'id' => 'site', 'layer' => 'site', 'rank' => 1, 'dir' => $sk_base . '/lay-site', 'label' => 'wp-content/ys-mcp-skills', 'module' => '' ],
			[ 'id' => 'plugin:ysmcp03-a', 'layer' => 'module', 'rank' => 2, 'dir' => $sk_base . '/lay-mod1', 'label' => 'plugins/ysmcp03-a/ys-mcp-skills', 'module' => 'ysmcp03-a' ],
			[ 'id' => 'plugin:ysmcp03-b', 'layer' => 'module', 'rank' => 3, 'dir' => $sk_base . '/lay-mod2', 'label' => 'plugins/ysmcp03-b/ys-mcp-skills', 'module' => 'ysmcp03-b' ],
		]
	);
	$sk_get = YSSkillTools::get_from( $sk_lay, [ 'name' => 'layered', 'layer' => 'module' ] );
	$sk_check(
		'[15] skill-get 指定 layer、那一層的版本全被上層蓋掉：給那一層自己優先的 A（根資料夾順序、路徑），不是列表裡 order 最小的',
		is_array( $sk_get ) && 'plugins/ysmcp03-a/ys-mcp-skills/ysmcp03-layered-a.md' === $sk_get['source'],
		is_wp_error( $sk_get ) ? $sk_get->get_error_message() : (string) ( $sk_get['source'] ?? '' )
	);
	$sk_get = YSSkillTools::get_from( $sk_lay, [ 'name' => 'layered' ] );
	$sk_check( '[15] skill-get 不給 layer：照樣給整體採用的站台版本', is_array( $sk_get ) && 'site' === $sk_get['layer'] );
	$sk_lay_dups = array_values( array_filter( $sk_lay['errors'], static fn( $e ) => 'duplicate_name' === $e['code'] && 'module' === $e['layer'] ) );
	$sk_check(
		'[15] 上層有同名時，模組層自己的重複照樣列 duplicate_name（B、C 各一筆，都指向 A）',
		2 === count( $sk_lay_dups ) && [] === array_filter( $sk_lay_dups, static fn( $e ) => false === strpos( (string) $e['message'], 'ysmcp03-layered-a.md' ) ),
		wp_json_encode( $sk_lay_dups, JSON_UNESCAPED_UNICODE )
	);

	// 站台層的根資料夾帶 anchor（從 wp-content 往下逐段檢查符號連結）。
	$sk_site_root = null;
	foreach ( YSSkillRepository::roots() as $sk_r ) {
		if ( 'site' === $sk_r['id'] ) {
			$sk_site_root = $sk_r;
		}
	}
	$sk_check(
		'[15] roots()：站台層從 wp-content 起算（anchor），模組層從外掛或主題資料夾起算',
		is_array( $sk_site_root ) && rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' ) === ( $sk_site_root['anchor'] ?? '' ),
		wp_json_encode( $sk_site_root )
	);

	// 多站子站資料夾的上層 sites 是符號連結：整個不讀（每一段資料夾都不准是連結）。
	$sk_put( 'anchor-outside/2/ysmcp03-evil.md', $sk_fm( 'evil-sub', '經 sites 連結讀到的外面檔案' ) );
	wp_mkdir_p( $sk_base . '/anchor/ys-mcp-skills' );
	$sk_link2 = function_exists( 'symlink' ) && @symlink( $sk_base . '/anchor-outside', $sk_base . '/anchor/ys-mcp-skills/sites' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( $sk_link2 ) {
		$sk_sub_root = [ 'id' => 'site:sites/2', 'layer' => 'site', 'rank' => 0, 'dir' => $sk_base . '/anchor/ys-mcp-skills/sites/2', 'anchor' => $sk_base . '/anchor', 'label' => 'wp-content/ys-mcp-skills/sites/2', 'module' => '' ];
		$sk_scan     = YSSkillScanner::scan( $sk_sub_root );
		$sk_check( '[15] 子站資料夾的上層 sites 是符號連結：scan 整個不讀、列 symlink', [] === $sk_scan['files'] && in_array( 'symlink', $sk_codes( $sk_scan['errors'] ), true ), wp_json_encode( $sk_scan, JSON_UNESCAPED_UNICODE ) );
		$sk_sub_idx = YSSkillRepository::build( [ $sk_sub_root ] );
		$sk_check( '[15] 子站資料夾的上層 sites 是符號連結：索引沒有外面的 skill', [] === $sk_find( $sk_sub_idx, 'evil-sub' ) );
		$sk_check( '[15] safe_path：根資料夾的上層有符號連結就拒收', is_wp_error( YSSkillScanner::safe_path( $sk_sub_root['dir'], 'ysmcp03-evil.md', $sk_base . '/anchor' ) ) );
	} else {
		$sk_check( '[15] sites 符號連結（主機不能建 symlink，略過）', true );
	}

	// safe_path 檢查過、讀檔之前資料夾被換成指到外面的連結：read 讀完再核一次實際位置。
	$sk_put( 'race/sub/ysmcp03-race.md', $sk_fm( 'race-in', '資料夾裡的版本' ) );
	$sk_put( 'race-outside/ysmcp03-race.md', $sk_fm( 'race-out', '外面的版本（不能讀到）' ) );
	$sk_ok_path = YSSkillScanner::safe_path( $sk_base . '/site', 'nested/ysmcp03-nested.md' );
	$sk_ok_text = is_string( $sk_ok_path ) ? YSSkillScanner::read( $sk_ok_path, $sk_base . '/site' ) : null;
	$sk_check( '[15] read 帶根資料夾：正常的檔照讀', is_string( $sk_ok_text ) && false !== strpos( $sk_ok_text, 'nested-one' ) );
	$sk_race = YSSkillScanner::safe_path( $sk_base . '/race', 'sub/ysmcp03-race.md' );
	$sk_swap = is_string( $sk_race ) && @rename( $sk_base . '/race/sub', $sk_base . '/race/sub-moved' ) && function_exists( 'symlink' ) && @symlink( $sk_base . '/race-outside', $sk_base . '/race/sub' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( $sk_swap ) {
		$sk_race_text = YSSkillScanner::read( $sk_race, $sk_base . '/race' );
		$sk_check( '[15] safe_path 之後資料夾被換成連結：read 讀完再核 realpath，拒收（不回外面的內容）', null === $sk_race_text || false === strpos( (string) $sk_race_text, 'race-out' ), (string) $sk_race_text );
	} else {
		$sk_check( '[15] 讀檔途中換成連結（主機不能建 symlink，略過）', true );
	}
} finally {
	$sk_rmrf( $sk_base );
}
$sk_check( '[4] 測試資料夾已刪', ! file_exists( $sk_base ) );

// ═══════════════ 14. 工具註冊、組合、後台、版本 ═══════════════
foreach ( [ 'ys-mcp/skills-list', 'ys-mcp/skill-get' ] as $sk_name ) {
	$sk_ab = function_exists( 'wp_get_ability' ) ? wp_get_ability( $sk_name ) : null;
	$sk_check( "[14] {$sk_name} 已註冊、core 包、唯讀、能力 read", $sk_ab instanceof \WP_Ability && 'core' === $sk_ab->get_meta_item( 'ys_pack', '' ) && 'read' === $sk_ab->get_meta_item( 'ys_risk', '' ) && 'read' === $sk_ab->get_meta_item( 'ys_capability', '' ) && true === ( (array) $sk_ab->get_meta_item( 'annotations', [] ) )['readonly'] );
	if ( $sk_ab instanceof \WP_Ability ) {
		foreach ( array_keys( YSToolScope::PRESETS ) as $sk_preset ) {
			$sk_check( "[14] {$sk_name} 在預設組合 {$sk_preset}", YSToolScope::preset_matches( $sk_preset, $sk_ab ) );
		}
	}
}
$sk_check( '[14] 後台「MCP 系統設定」有 SKILLS 分頁', isset( YSAdminMenu::TABS['skills'] ) && is_readable( YS_MCP_PLUGIN_DIR . 'templates/admin/skills.php' ) );
$sk_head = get_file_data( YS_MCP_PLUGIN_FILE, [ 'v' => 'Version' ] );
$sk_log  = is_readable( YS_MCP_PLUGIN_DIR . 'CHANGELOG.md' ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'CHANGELOG.md' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$sk_check( '[14] 版本：常數等於標頭、不早於 0.3.0-beta.1、CHANGELOG 的 1.0.0 段有 SKILLS 小節（打包不含 CHANGELOG 時略過）', YS_MCP_VERSION === $sk_head['v'] && version_compare( YS_MCP_VERSION, '0.3.0-beta.1', '>=' ) && ( '' === $sk_log || ( false !== strpos( $sk_log, '## 1.0.0（2026-12-02）' ) && false !== strpos( $sk_log, '### SKILLS' ) ) ) );

echo "\n合計：{$sk_pass} 通過，{$sk_fail} 失敗\n";
if ( $sk_fail > 0 ) {
	exit( 1 );
}
