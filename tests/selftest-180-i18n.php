<?php
/**
 * YS MCP 1.8.0 三語的自動測試：真的 WordPress 用 wp eval-file 執行。只讀，不寫任何資料；網站語言用過濾器模擬，結束還原。
 *
 * 1 語系對照：中文系列用原文、日文用日文，其他一律英文。
 * 2 換語言：switch_to_locale() 到英文、日文、德文再換回，介面每一句都是那個語言，換回來是原文。
 * 3 中文網站：工具的名稱、說明、輸入規格與給 AI 的文字原樣。
 * 4 日文網站：給 AI 的是英文、給人看的是日文、指引用英文版。
 * 5 全部工具包：名稱、說明、類別、風險說明、參數說明在英文、日文都查得到譯文（沒有就列出來）。
 * 6 翻譯後的輸入規格除了 title、description 以外完全相同。
 * 7 每份指引都有英文版。
 * 8 核准單的警告、說明與原因：中文放得下的內容，英文、日文譯文代入後也不會被截掉；中文的字數上限不變。
 * 9 工具呼叫、核准單與執行前備份的訊息（回給 AI、同時寫進稽核紀錄）都有譯文、不超過稽核欄位的長度、畫面名稱和後台一致，也不會被當成資料庫錯誤換掉。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Guides\YSGuideRepository;
use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Tools\Multilingual\YSMultilingualPack;
use YangSheep\MCP\Security\YSErrorSanitizer;
use YangSheep\MCP\Server\YSMcpServer;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Core\YSRestRoutes;
use YangSheep\MCP\Tools\Core\YSRestRouteTexts;
use YangSheep\MCP\Tools\JetEngine\YSJetPreview;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

$i_pass  = 0;
$i_fail  = 0;
$i_check = static function ( string $label, $ok ) use ( &$i_pass, &$i_fail ): void {
	true === $ok ? ++$i_pass : ++$i_fail;
	echo ( true === $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( true === $ok ? '' : '  (' . mb_substr( is_string( $ok ) ? $ok : (string) wp_json_encode( $ok, JSON_UNESCAPED_UNICODE ), 0, 2000 ) . ')' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 命令列輸出
};
/** 要翻的字：漢字、假名或全形標點。 */
$i_wide  = static fn( $text ): bool => is_string( $text ) && 1 === preg_match( '/[\x{3000}-\x{303f}\x{3400}-\x{9fff}\x{ff00}-\x{ffef}]/u', $text );
/** 產生的翻譯檔內容。 */
$i_file  = static function ( string $name ): array {
	$path = YS_MCP_PLUGIN_DIR . 'languages/' . $name;
	$data = is_readable( $path ) ? include $path : [];
	return (array) ( $data['messages'] ?? $data );
};
/** 沒有照預期翻的（最多列 20 句）。 */
$i_list  = static fn( array $bad ) => [] === $bad ? true : count( $bad ) . ' 句：' . implode( '｜', array_map( static fn( $s ): string => mb_substr( (string) $s, 0, 60 ), array_slice( $bad, 0, 20 ) ) );
/** 輸入規格拿掉 title、description 的文字。 */
$i_strip = static function ( $schema ) use ( &$i_strip ) {
	if ( ! is_array( $schema ) ) {
		return $schema;
	}
	$out = [];
	foreach ( $schema as $key => $value ) {
		if ( is_string( $value ) && ( 'title' === $key || 'description' === $key ) ) {
			$value = '';
		}
		$out[ $key ] = $i_strip( $value );
	}
	return $out;
};
/** 被翻到的資料值（default、enum、const、examples 底下不是說明文字，不可以換）。 */
$i_moved = static function ( $before, $after, bool $data = false ) use ( &$i_moved ): bool {
	if ( ! is_array( $before ) || ! is_array( $after ) ) {
		return $data && $before !== $after;
	}
	foreach ( $before as $key => $value ) {
		$is_data = $data || ( in_array( $key, [ 'default', 'enum', 'const', 'example', 'examples' ], true ) && ! ( is_array( $value ) && isset( $value['type'] ) ) );
		if ( $i_moved( $value, $after[ $key ] ?? null, $is_data ) ) {
			return true;
		}
	}
	return false;
};

// 網站語言用過濾器換，不動 WPLANG。這個網站沒裝的語言包也要換得過去，所以換語言的物件用自己的一份。
$i_site   = 'zh_TW';
$i_locale = static function () use ( &$i_site ): string {
	return $i_site;
};
// switch_to_locale() 期間照換過去的語言。
$i_now    = static fn( $locale ): string => is_locale_switched() ? (string) $locale : $i_locale();
$i_langs  = static fn( $langs ): array => array_values( array_unique( array_merge( (array) $langs, [ 'zh_TW', 'ja', 'de_DE' ] ) ) );
$i_old    = $GLOBALS['wp_locale_switcher'] ?? null;
// TranslatePress 用 99999 改 locale 與 determine_locale，要排在它後面；自己的換語言物件掛在更後面。
add_filter( 'locale', $i_locale, PHP_INT_MAX - 1 );
add_filter( 'determine_locale', $i_now, PHP_INT_MAX - 1 );
add_filter( 'get_available_languages', $i_langs );
$i_switch                       = new WP_Locale_Switcher();
$GLOBALS['wp_locale_switcher'] = $i_switch; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 結束還原
$i_switch->init();
$i_reload = static function (): void {
	unload_textdomain( YSI18n::DOMAIN, true );
	unload_textdomain( 'ys-plugin-hub-client', true );
	YSI18n::load();
};
$i_reload();

try {
	// 1 語系對照。
	$i_want = [
		'zh_TW' => 'zh',
		'zh_CN' => 'zh',
		'zh_HK' => 'zh',
		'ja'    => 'ja',
		'en_US' => 'en',
		'de_DE' => 'en',
		''      => 'en',
	];
	$i_got  = array_combine( array_keys( $i_want ), array_map( [ YSI18n::class, 'language' ], array_map( 'strval', array_keys( $i_want ) ) ) );
	$i_check( '[1] language()：zh_TW、zh_CN、zh_HK 用中文，ja 用日文，en_US、de_DE 與空白用英文', $i_got === $i_want ? true : $i_got );

	// 2 換語言。
	$i_ui = [
		'en' => $i_file( 'ys-mcp-en_US.l10n.php' ),
		'ja' => $i_file( 'ys-mcp-ja.l10n.php' ),
	];
	$i_hub = [
		'en' => $i_file( 'ys-plugin-hub-client-en_US.l10n.php' ),
		'ja' => $i_file( 'ys-plugin-hub-client-ja.l10n.php' ),
	];
	$i_check( '[2] 介面的英文、日文翻譯檔都有內容，句子一樣多', count( $i_ui['en'] ) > 1000 && array_keys( $i_ui['en'] ) === array_keys( $i_ui['ja'] ) ? true : [ count( $i_ui['en'] ), count( $i_ui['ja'] ) ] );
	$i_check( '[2] 工具箱選單（內附的外掛中心）的英文、日文翻譯檔都有內容', count( $i_hub['en'] ) > 10 && array_keys( $i_hub['en'] ) === array_keys( $i_hub['ja'] ) );
	/** 目前語言下，每一句都是 $want 的內容。 */
	$i_all  = static function ( array $want, string $domain ): array {
		$bad = [];
		foreach ( $want as $text => $expect ) {
			if ( __( $text, $domain ) !== $expect ) { // phpcs:ignore WordPress.WP.I18n -- 逐句核對
				$bad[] = $text;
			}
		}
		return $bad;
	};
	$i_orig = static fn( array $table ): array => array_combine( array_keys( $table ), array_map( 'strval', array_keys( $table ) ) );
	$i_check( '[2] 中文網站：每一句都是原文', $i_list( array_merge( $i_all( $i_orig( $i_ui['en'] ), 'ys-mcp' ), $i_all( $i_orig( $i_hub['en'] ), 'ys-plugin-hub-client' ) ) ) );
	foreach ( [ 'en_US' => 'en', 'ja' => 'ja', 'de_DE' => 'en' ] as $i_to => $i_lang ) {
		$i_ok = switch_to_locale( $i_to );
		$i_check( "[2] switch_to_locale( {$i_to} )：current() 是 {$i_lang}", $i_ok && YSI18n::current() === $i_lang ? true : [ $i_ok, YSI18n::current() ] );
		$i_check( "[2] {$i_to}：介面每一句都是譯文", $i_list( $i_all( $i_ui[ $i_lang ], 'ys-mcp' ) ) );
		$i_check( "[2] {$i_to}：工具箱選單每一句都是譯文", $i_list( $i_all( $i_hub[ $i_lang ], 'ys-plugin-hub-client' ) ) );
		$i_check( "[2] {$i_to}：冒號用" . ( 'en' === $i_lang ? '半形加空白' : '全形' ), YSI18n::colon() === ( 'en' === $i_lang ? ': ' : '：' ) );
		restore_previous_locale();
		$i_check( "[2] 從 {$i_to} 換回來：又是原文", 'zh' === YSI18n::current() ? $i_list( $i_all( $i_orig( $i_ui['en'] ), 'ys-mcp' ) ) : YSI18n::current() );
	}

	// 全部工具包的文字與規格（沒有依賴的也看；中文網站下取得，是原文）。
	$i_defs = [];
	$i_text = [ 'label' => [], 'human' => [], 'schema' => [] ];
	$i_walk = static function ( $schema ) use ( &$i_walk, &$i_text, $i_wide ): void {
		foreach ( is_array( $schema ) ? $schema : [] as $key => $value ) {
			if ( ( 'description' === $key || 'title' === $key ) && $i_wide( $value ) ) {
				$i_text['schema'][ $value ] = true;
			}
			$i_walk( $value );
		}
	};
	$i_broken = [];
	foreach ( YSPackRegistry::packs() as $i_slug => $i_pack ) {
		try {
			$i_text['label'][ $i_pack->label() ]       = true;
			$i_text['human'][ $i_pack->description() ] = true;
			foreach ( $i_pack->categories() as $i_one ) {
				$i_text['label'][ (string) $i_one ] = true;
			}
			foreach ( $i_pack->guide_meta() as $i_meta ) {
				foreach ( (array) $i_meta as $i_one ) {
					$i_text['human'][ (string) $i_one ] = true;
				}
			}
			foreach ( $i_pack->abilities() as $i_name => $i_def ) {
				$i_defs[ $i_slug . '/' . $i_name ]        = (array) ( $i_def['input_schema'] ?? [] );
				$i_text['label'][ $i_def['label'] ]       = true;
				$i_text['human'][ $i_def['description'] ] = true;
				if ( isset( $i_def['risk_reason'] ) ) {
					$i_text['human'][ trim( (string) $i_def['risk_reason'] ) ] = true;
				}
				$i_walk( $i_def['input_schema'] ?? [] );
			}
		} catch ( Throwable $e ) {
			$i_broken[] = $i_slug . '：' . $e->getMessage();
		}
	}
	foreach ( array_merge( YSAbilityPolicy::KNOWN_APPROVAL_NOTES, YSAbilityPolicy::KNOWN_RISK_NOTES, array_column( YSAbilityPolicy::RISK_OVERRIDES, 'why' ), [ YSAbilityPolicy::ELEMENTOR_SITE_PART_NOTE ] ) as $i_one ) {
		$i_text['schema'][ $i_one ] = true;
	}
	foreach ( $i_text as $i_kind => $i_rows ) {
		$i_text[ $i_kind ] = array_values( array_filter( array_map( 'strval', array_keys( $i_rows ) ), $i_wide ) );
	}
	echo 'INFO  工具包 ' . count( YSPackRegistry::packs() ) . '、工具 ' . count( $i_defs ) . '、名稱 ' . count( $i_text['label'] ) . '、說明 ' . count( $i_text['human'] ) . '、參數說明 ' . count( $i_text['schema'] ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	if ( [] !== $i_broken ) {
		echo 'SKIP  這個網站讀不出來的工具包：' . implode( '；', $i_broken ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	// 3 中文網站：原樣。
	$i_every = array_merge( $i_text['label'], $i_text['human'], $i_text['schema'] );
	$i_bad   = array_filter( $i_every, static fn( string $s ): bool => YSI18n::ai( $s ) !== $s || YSI18n::label( $s ) !== $s || YSI18n::describe( $s ) !== $s );
	$i_check( '[3] 中文網站：工具的名稱與說明原樣', [] !== $i_every ? $i_list( $i_bad ) : '沒有讀到工具' );
	$i_bad = array_keys( array_filter( $i_defs, static fn( array $s ): bool => YSI18n::schema( $s ) !== $s ) );
	$i_check( '[3] 中文網站：輸入規格原樣', $i_list( $i_bad ) );
	$i_hint = '工具執行時的訊息可能是繁體中文，請一律用使用者的語言回覆。';
	$i_init = static fn(): string => (string) ( ( new ReflectionMethod( YSMcpServer::class, 'initialize' ) )->invoke( null, [] )['instructions'] ?? '' );
	$i_zh   = $i_init();
	$i_check( '[3] 中文網站：連線說明是中文，沒有多那一句語言提醒', $i_wide( $i_zh ) && false === strpos( $i_zh, '一律用使用者的語言' ) ? true : $i_zh );
	$i_check( '[3] 中文網站：指引用 guides', 'guides' === YSI18n::guides_dir() );

	// 4 日文網站。
	$i_tools = [
		'en' => $i_file( 'tools-en.php' ),
		'ja' => $i_file( 'tools-ja.php' ),
	];
	$i_site = 'ja';
	$i_reload();
	$i_one = $i_text['label'][0] ?? '';
	$i_check( '[4] 日文網站：給 AI 的是英文、給人看的是日文', '' !== $i_one && YSI18n::ai( $i_one ) === ( $i_tools['en'][ $i_one ] ?? null ) && YSI18n::label( $i_one ) === ( $i_tools['ja'][ $i_one ] ?? null ) ? true : [ $i_one, YSI18n::ai( $i_one ), YSI18n::label( $i_one ) ] );
	$i_check( '[4] 日文網站：介面是日文', $i_list( $i_all( $i_ui['ja'], 'ys-mcp' ) ) );
	$i_ja = $i_init();
	$i_en = $i_tools['en'][ $i_hint ] ?? '';
	// 提醒那一句之後是模組與技能（網站自己寫的內容，可能是中文），只看前面。
	$i_part = '' === $i_en ? false : strstr( $i_ja, $i_en, true );
	$i_part = false === $i_part ? '' : str_replace( [ (string) get_bloginfo( 'name' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ], '', $i_part );
	$i_check( '[4] 日文網站：連線說明是英文，有「一律用使用者的語言回覆」那一句', '' !== $i_part && ! $i_wide( $i_part ) ? true : $i_ja );
	$i_check( '[4] 日文網站：指引用 guides-en', 'guides-en' === YSI18n::guides_dir() );
	$i_check( '[4] 日文網站：後台腳本的對照表是日文', YSI18n::script_strings() === $i_file( 'js-ja.php' ) && [] !== YSI18n::script_strings() );

	// 5 都有譯文。
	$i_none = static fn( array $texts, string $lang ): array => array_filter( $texts, static fn( string $s ): bool => '' === (string) ( $i_tools[ $lang ][ $s ] ?? '' ) );
	$i_check( '[5] 工具與工具包的名稱、類別：英文都有', $i_list( $i_none( $i_text['label'], 'en' ) ) );
	$i_check( '[5] 工具與工具包的名稱、類別：日文都有', $i_list( $i_none( $i_text['label'], 'ja' ) ) );
	$i_check( '[5] 說明：英文都有', $i_list( $i_none( $i_text['human'], 'en' ) ) );
	$i_check( '[5] 說明：日文都有', $i_list( $i_none( $i_text['human'], 'ja' ) ) );
	// 多語工具的目標語言說明帶了網站自己的語言代碼，查的是代入前的格式；整句另外看。
	$i_target = [ YSMultilingualPack::TARGET_TEXT, YSMultilingualPack::NO_TARGET_TEXT ];
	$i_schema_text = array_merge( array_filter( $i_text['schema'], static fn( string $s ): bool => ! str_starts_with( $s, '目標語言代碼（大小寫要完全一致）' ) ), $i_target );
	$i_check( '[5] 參數說明與給 AI 的附註：英文都有（日文網站給英文）', $i_list( $i_none( $i_schema_text, 'en' ) ) );
	$i_lang_text = [];
	$i_multi     = ( new YSMultilingualPack() )->abilities();
	array_walk_recursive(
		$i_multi,
		static function ( $value, $key ) use ( &$i_lang_text ): void {
			if ( 'description' === $key && is_string( $value ) && ( str_contains( $value, '目標語言代碼' ) || str_starts_with( $value, 'Target language code' ) ) ) {
				$i_lang_text[] = $value;
			}
		}
	);
	$i_check( '[5] 多語工具的目標語言說明（代入語言代碼後）是英文', [] !== $i_lang_text && [] === array_filter( $i_lang_text, $i_wide ) ? true : $i_lang_text );

	// REST 路由封鎖原因的原文在 YSRestRoutes 的常數，譯文表在 YSRestRouteTexts：常數改字時兩邊要一起改。
	$i_rest = [ YSRestRoutes::MCP_SEGMENT_REASON ];
	foreach ( [ YSRestRoutes::BLOCKED_PREFIXES, YSRestRoutes::BLOCKED_PATTERNS, YSRestRoutes::PRODUCT_READ_ONLY_NAMESPACES, YSRestRoutes::BLOCKED_SEGMENTS, YSRestRoutes::READ_ONLY_PREFIXES, YSRestRoutes::WRITE_BLOCKED_WORDS, YSRestRoutes::SENSITIVE_PREFIXES ] as $i_rows ) {
		$i_rest = array_merge( $i_rest, array_values( $i_rows ) );
	}
	$i_check( '[5] REST 路由的封鎖原因與提醒都在譯文表上', $i_list( array_diff( array_filter( $i_rest, $i_wide ), array_keys( YSRestRouteTexts::all() ) ) ) );
	$i_builtin = [];
	foreach ( ( new ReflectionClass( YSGuideRepository::class ) )->getConstant( 'BUILTIN' ) as $i_meta ) {
		$i_builtin = array_merge( $i_builtin, array_values( array_filter( (array) $i_meta, $i_wide ) ) );
	}
	$i_check( '[5] 內建指引的標題與說明：英文、日文都有', $i_list( array_merge( $i_none( $i_builtin, 'en' ), $i_none( $i_builtin, 'ja' ) ) ) );

	// 6 規格只換說明文字。
	$i_diff = [];
	$i_left = [];
	foreach ( $i_defs as $i_name => $i_schema ) {
		$i_new = YSI18n::schema( $i_schema );
		if ( $i_strip( $i_new ) !== $i_strip( $i_schema ) || $i_moved( $i_schema, $i_new ) ) {
			$i_diff[] = $i_name;
		}
		$i_seen         = static function ( $schema ) use ( &$i_seen, &$i_left, $i_wide, $i_tools ): void {
			foreach ( is_array( $schema ) ? $schema : [] as $key => $value ) {
				if ( ( 'description' === $key || 'title' === $key ) && $i_wide( $value ) && isset( $i_tools['en'][ $value ] ) ) {
					$i_left[] = $value;
				}
				$i_seen( $value );
			}
		};
		$i_seen( $i_new );
	}
	$i_check( '[6] 翻譯後的輸入規格：除了 title、description 以外完全相同，預設值與選項沒有被換掉', $i_list( $i_diff ) );
	$i_check( '[6] 每一層的說明都換了，沒有留下有譯文卻沒換的', $i_list( $i_left ) );

	// 7 指引。
	$i_names = static fn( string $dir ): array => array_map( 'basename', (array) glob( YS_MCP_PLUGIN_DIR . $dir . '/*.md' ) );
	$i_check( '[7] 每份指引都有英文版，英文版也沒有多出來的', [] !== $i_names( 'guides' ) && $i_names( 'guides' ) === $i_names( 'guides-en' ) ? true : [ array_values( array_diff( $i_names( 'guides' ), $i_names( 'guides-en' ) ) ), array_values( array_diff( $i_names( 'guides-en' ), $i_names( 'guides' ) ) ) ] );
	$i_bad = array_filter( $i_names( 'guides' ), static fn( string $f ): bool => YSI18n::guide_file( substr( $f, 0, -3 ) ) !== YS_MCP_PLUGIN_DIR . 'guides-en/' . $f || filesize( YS_MCP_PLUGIN_DIR . 'guides-en/' . $f ) < 200 );
	$i_check( '[7] 日文網站：每份都讀得到英文版', $i_list( $i_bad ) );

	// 8 核准單的字數上限。只看「中文放得下、換語言就被截」：每一句都用同樣的值填到中文剛好 500 字。
	/** 佔位符換成值：第一個填 $fill，其他填空。 */
	$i_fill  = static function ( string $text, string $fill ): string {
		$text = (string) preg_replace_callback(
			'/%(?:(\d+)\$)?[sd]/',
			static function ( array $m ) use ( &$fill ): string {
				$one  = '' === ( $m[1] ?? '' ) || '1' === $m[1] ? $fill : '';
				$fill = '' === ( $m[1] ?? '' ) ? '' : $fill;
				return $one;
			},
			$text
		);
		return str_replace( '%%', '%', $text );
	};
	$i_warn  = static fn( string $text ): string => (string) ( YSApprovalPreview::normalize( [ 'warnings' => [ $text ] ] )['warnings'][0] ?? '' );
	$i_long  = str_repeat( '字', 500 );
	$i_site  = 'zh_TW';
	$i_reload();
	$i_check( '[8] 中文：警告 500 字原樣、501 字截成 500 字', $i_warn( $i_long ) === $i_long && 500 === mb_strlen( $i_warn( $i_long . '字' ) ) && '…' === mb_substr( $i_warn( $i_long . '字' ), -1 ) );
	$i_check( '[8] 中文：原因 300 字、摘要 200 字、JetEngine 的警告 300 字，上限和以前一樣', 300 === mb_strlen( YSApprovalPreview::with_escalation( null, $i_long )[ YSApprovalPreview::REASON_KEY ] ) && 200 === mb_strlen( YSApprovalPreview::normalize( [ 'summary' => $i_long ] )['summary'] ) && 300 === mb_strlen( YSJetPreview::build( '', [], [ $i_long ] )['warnings'][0] ) );
	$i_stored = '';
	foreach ( [ 'en_US' => 'en', 'ja' => 'ja' ] as $i_to => $i_lang ) {
		$i_site = $i_to;
		$i_reload();
		$i_bad  = [];
		$i_many = [];
		foreach ( $i_ui[ $i_lang ] as $i_zh => $i_tr ) {
			$i_zh   = (string) $i_zh;
			$i_room = 500 - mb_strlen( $i_fill( $i_zh, '' ) );
			$i_one  = $i_fill( $i_tr, str_repeat( 'x', max( 0, $i_room ) ) );
			if ( $i_warn( $i_one ) !== $i_one && '' !== trim( $i_one ) ) {
				$i_bad[] = $i_zh;
			}
			// 好幾句接成一則時也放得下：整句重複到中文 500 字。
			if ( 1 === preg_match( '/[。！？]$/u', $i_zh ) && $i_room >= 0 ) {
				$i_times = intdiv( 500, max( 1, mb_strlen( $i_fill( $i_zh, '' ) ) ) );
				$i_one   = implode( ' ', array_fill( 0, $i_times, $i_fill( $i_tr, '' ) ) );
				if ( $i_warn( $i_one ) !== $i_one ) {
					$i_many[] = $i_zh;
				}
			}
		}
		$i_check( "[8] {$i_lang}：" . count( $i_ui[ $i_lang ] ) . ' 句譯文代入值之後（中文剛好 500 字）當警告都不會被截', $i_list( $i_bad ) );
		$i_check( "[8] {$i_lang}：好幾句接成一則警告也不會被截", $i_list( $i_many ) );
		$i_one = str_repeat( 'Reason text. ', 100 ) . 'end';
		$i_row = YSApprovalPreview::with_escalation( null, $i_one );
		$i_check( "[8] {$i_lang}：只限網站管理員核准的原因（1303 字）整段都在，讀回也一樣", $i_one === $i_row[ YSApprovalPreview::REASON_KEY ] && false !== strpos( $i_row['warnings'][0], $i_one ) && $i_one === YSApprovalPreview::escalation( [ 'human_preview' => wp_json_encode( $i_row ) ] ) );
		$i_check( "[8] {$i_lang}：JetEngine 的警告（1303 字）不會先被工具自己截掉", $i_one === YSJetPreview::build( '', [], [ $i_one ] )['warnings'][0] );
		$i_check( "[8] {$i_lang}：預覽裡的摘要整段都在，列表用的摘要不超過欄位的 255 字", $i_one === YSApprovalPreview::normalize( [ 'summary' => $i_one ] )['summary'] && 255 === mb_strlen( YSApprovalPreview::list_summary( $i_one ) ) );
		$i_check( "[8] {$i_lang}：工具的錯誤當預覽錯誤顯示時（1303 字）不會被截", $i_one === YSApprovalPreview::normalize( new WP_Error( 'x', $i_one ) )['error'] );
		$i_stored = (string) wp_json_encode( YSApprovalPreview::normalize( [ 'summary' => $i_one, 'warnings' => [ $i_one ], 'notes' => [ $i_one ] ] ) );
	}
	$i_site = 'zh_TW';
	$i_reload();
	$i_row = YSApprovalPreview::decode( $i_stored );
	$i_check( '[8] 英文、日文開的單在中文後台打開，也是整段', [ $i_one, [ $i_one ], [ $i_one ] ] === [ $i_row['summary'], $i_row['warnings'], $i_row['notes'] ] );
	$i_bad = array_filter( array_merge( (array) glob( YS_MCP_PLUGIN_DIR . 'src/Tools/RankMath/*.php' ), (array) glob( YS_MCP_PLUGIN_DIR . 'src/Tools/JetEngine/*.php' ) ), static fn( string $f ): bool => 1 === preg_match( '/mb_substr\( \$(?:w|plan->get_error_message\(\)), 0, \d+ \)/', (string) file_get_contents( $f ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	$i_check( '[8] Rank Math、JetEngine 的預覽沒有另外用固定字數截警告', $i_list( array_map( 'basename', $i_bad ) ) );

	// 9 工具呼叫、核准單與執行前備份的訊息。留著沒包的只有：給程式比對的常數，和三句 JSON-RPC 的錯誤（請求本身不對、沒有這個工具；不寫進稽核紀錄）。
	$i_said = [];
	$i_want = [
		'src/Server/YSToolCaller.php'            => [ "'工具出錯，看不出這次會改到什麼'", "'tools/call 缺少工具名稱（name）。'", "'tools/call 的 arguments 必須是物件。'", '沒有這個工具：', '。請先用 tools/list 取得這個連線可以用的工具。' ],
		'src/Approvals/YSApprovalRepository.php' => [ "'…（太長，已截斷）'" ],
		'src/Approvals/YSPreBackup.php'          => [ "'核准後會先備份資料庫（UpdraftPlus），完成後才執行。'", "'建議核准前先備份資料庫。'", "'依核准規則不用核准：系統已代為核准，先備份資料庫（UpdraftPlus），完成後才執行。'", "'資料庫備份'" ],
	];
	foreach ( $i_want as $i_path => $i_keep ) {
		$i_bare = [];
		$i_prev = [ '', '' ];
		$i_log  = 0;
		$i_deep = 0;
		foreach ( token_get_all( (string) file_get_contents( YS_MCP_PLUGIN_DIR . $i_path ) ) as $i_tok ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			$i_kind = is_array( $i_tok ) ? $i_tok[0] : 0;
			$i_word = is_array( $i_tok ) ? $i_tok[1] : $i_tok;
			if ( in_array( $i_kind, [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) {
				continue;
			}
			if ( '(' === $i_word ) {
				++$i_deep;
				$i_log = 0 === $i_log && 'error_log' === $i_prev[1] ? $i_deep : $i_log;
			} elseif ( ')' === $i_word ) {
				$i_log = $i_log === $i_deep ? 0 : $i_log;
				--$i_deep;
			} elseif ( in_array( $i_kind, [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ], true ) && $i_wide( $i_word ) && 0 === $i_log ) {
				if ( [ '__', '(' ] === $i_prev ) {
					$i_said[] = stripslashes( substr( $i_word, 1, -1 ) );
				} else {
					$i_bare[] = $i_word;
				}
			}
			$i_prev = [ $i_prev[1], $i_word ];
		}
		$i_check( '[9] ' . basename( $i_path, '.php' ) . '：回給 AI、寫進稽核的訊息都包了翻譯', $i_bare === $i_keep ? true : array_values( array_diff( $i_bare, $i_keep ) ) );
	}
	$i_said = array_values( array_unique( $i_said ) );
	$i_check( '[9] 讀到的訊息超過 60 句', count( $i_said ) > 60 ? true : count( $i_said ) );
	// 備份失敗的原因存在核准單的 backup_note（varchar(255)），再接進回給 AI 的訊息。
	$i_notes = [];
	foreach ( [ 'src/Approvals/YSPreBackup.php' => '/self::write\([^\n]+/', 'src/Tools/UpdraftPlus/YSUpdraftJobs.php' => '/(?:STATE_FAILED|[?:] sprintf|new \\\\WP_Error)[^\n]+/' ] as $i_path => $i_find ) {
		preg_match_all( $i_find, (string) file_get_contents( YS_MCP_PLUGIN_DIR . $i_path ), $i_m ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		foreach ( $i_m[0] as $i_row ) {
			preg_match_all( "/__\( '([^']+)', 'ys-mcp' \)/u", $i_row, $i_k );
			foreach ( $i_k[1] as $i_zh ) {
				if ( '失敗' !== $i_zh ) {
					$i_notes[ $i_zh ] = false !== strpos( $i_path, 'YSUpdraftJobs' );
				}
			}
		}
	}
	foreach ( [ 'en', 'ja' ] as $i_lang ) {
		$i_none_ui = array_filter( $i_said, static fn( string $s ): bool => '' === (string) ( $i_ui[ $i_lang ][ $s ] ?? '' ) );
		$i_check( "[9] {$i_lang}：這些訊息都有譯文", $i_list( $i_none_ui ) );
		$i_bad = [];
		foreach ( array_diff( $i_said, $i_none_ui ) as $i_zh ) {
			$i_one = trim( (string) preg_replace( '/%(?:\d+\$)?s/', str_repeat( 'x', 40 ), $i_ui[ $i_lang ][ $i_zh ] ) );
			if ( mb_strlen( $i_zh ) > 3 && YSErrorSanitizer::clean( $i_one ) !== $i_one ) {
				$i_bad[] = mb_strlen( $i_one ) . ' ' . $i_zh;
			}
		}
		$i_check( "[9] {$i_lang}：每個值 40 字時，寫進稽核（上限 500 字）不會被截或換掉", $i_list( $i_bad ) );
		$i_bad  = [];
		$i_wrap = $i_ui[ $i_lang ]['資料庫備份失敗（UpdraftPlus 工作 %1$s）：%2$s'] ?? '';
		foreach ( $i_notes as $i_zh => $i_why ) {
			$i_one = (string) preg_replace( '/%(?:\d+\$)?s/', str_repeat( 'x', 19 ), $i_ui[ $i_lang ][ $i_zh ] ?? '' ); // 工作編號 19 字（ud- 加 16 字）。
			$i_one = $i_why ? strtr( $i_wrap, [ '%1$s' => str_repeat( 'x', 19 ), '%2$s' => $i_one ] ) : $i_one;
			if ( '' === $i_one || mb_strlen( $i_one ) > 255 ) {
				$i_bad[] = mb_strlen( $i_one ) . ' ' . $i_zh;
			}
		}
		$i_check( "[9] {$i_lang}：" . count( $i_notes ) . ' 種備份說明存得進 backup_note（255 字），不會被截', count( $i_notes ) > 10 ? $i_list( $i_bad ) : count( $i_notes ) );
		$i_one = strtr( $i_ui[ $i_lang ]['核准單 #%1$s 執行前的資料庫備份失敗，所以沒有執行：%2$s 請告訴使用者：到核准單按「重試備份」，備份完成後再用完全相同的參數（含 _ys_approval_id）重送。'] ?? '', [ '%1$s' => '123456', '%2$s' => str_repeat( 'x', 255 ) ] );
		$i_check( "[9] {$i_lang}：備份失敗的訊息帶 255 字的原因也不超過 500 字，按鈕名稱和畫面一樣", '' !== $i_one && mb_strlen( $i_one ) <= 500 && false !== strpos( $i_one, $i_ui[ $i_lang ]['重試備份'] ) ? true : mb_strlen( $i_one ) );
		$i_bad = [];
		foreach ( $i_ui[ $i_lang ] as $i_zh => $i_tr ) {
			preg_match_all( '/「([^「」]+ → [^「」]+)」/u', (string) $i_zh, $i_m );
			foreach ( $i_m[1] as $i_path ) {
				$i_parts = explode( ' → ', $i_path );
				if ( in_array( $i_zh, $i_said, true ) && false === strpos( $i_tr, implode( ' → ', array_map( static fn( string $s ): string => $i_ui[ $i_lang ][ $s ] ?? '？' . $s, $i_parts ) ) ) ) {
					$i_bad[] = $i_path . '｜' . $i_tr;
				}
			}
		}
		$i_check( "[9] {$i_lang}：訊息裡的選單與頁面名稱和後台畫面的譯名一樣", $i_list( $i_bad ) );
		$i_check( "[9] {$i_lang}：沒有一句譯文會被當成資料庫錯誤換掉", $i_list( array_keys( array_filter( $i_ui[ $i_lang ], static fn( string $s ): bool => YSErrorSanitizer::DB_MESSAGE === YSErrorSanitizer::clean( $s ) ) ) ) );
	}
	$i_fail_of = static fn(): string => (string) YSToolCaller::reported_failure( 'elementor/x', [ 'status' => 'error', 'results' => array_merge( [ [ 'status' => 'error', 'index' => 1, 'action' => 'delete', 'code' => 'c1', 'message' => 'm1' ], [ 'status' => 'error', 'message' => 'm2' ] ], array_fill( 0, 5, [ 'status' => 'error', 'index' => 6, 'message' => 'm' ] ) ) ] )->get_error_message();
	$i_check( '[9] 中文：工具回報失敗的訊息一字不差', '工具回報這次的操作失敗（status: error），沒有成功套用任何變更。第 2 項（delete）：[c1] m1；一項：m2；第 7 項：m；第 7 項：m；第 7 項：m；還有 2 項。請照錯誤修正參數後再試；不要當成已經成功。' === $i_fail_of() ? true : $i_fail_of() );
	foreach ( [ 'en_US', 'ja' ] as $i_site ) {
		$i_reload();
		$i_one = $i_fail_of();
		$i_check( "[9] {$i_site}：工具回報失敗的訊息是那個語言", 'ja' === $i_site ? 1 === preg_match( '/[\x{3040}-\x{30ff}]/u', $i_one ) && false === strpos( $i_one, '還有' ) : ! $i_wide( $i_one ) );
	}
} catch ( Throwable $e ) {
	$i_check( '沒有例外', get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	restore_current_locale();
	remove_filter( 'locale', [ $i_switch, 'filter_locale' ] );
	remove_filter( 'determine_locale', [ $i_switch, 'filter_locale' ] );
	remove_filter( 'locale', $i_locale, PHP_INT_MAX - 1 );
	remove_filter( 'determine_locale', $i_now, PHP_INT_MAX - 1 );
	remove_filter( 'get_available_languages', $i_langs );
	$GLOBALS['wp_locale_switcher'] = $i_old; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$i_reload();
}

echo "\n合計：{$i_pass} 通過，{$i_fail} 失敗\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
exit( $i_fail > 0 ? 1 : 0 );
