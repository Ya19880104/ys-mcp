<?php
/**
 * YS MCP 0.3.0-beta.2 自我測試：核准單號參數、模組註冊的截斷提醒與角括號
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-030b2.php --user=<管理員>
 * 涵蓋：
 * 1 _ys_approval_id：授權存「自動」時，條件核准（post-update、content-update、content-restore）、模組註冊宣告 always、
 *   破壞性（post-trash）的 inputSchema 有這個參數；純唯讀（posts-list）與一般寫入（post-create）沒有。
 *   直接呼叫 YSToolCatalog::input_schema() 與經 tools/list（代理＋授權）兩種都看；嚴格驗參數（rest_validate_value_from_schema，
 *   additionalProperties=false）時帶核准單號可以通過；工具說明講到重送流程。
 * 2 截斷提醒：註冊的字串超過上限照樣截斷，「收件錯誤」記 truncated（列在 NOTICE_CODES、不算錯誤；同一請求不重複）。
 * 3 角括號：<slug>、<post_id>、<script> 在註冊資料、module-profile（直接呼叫與經 YSToolCaller 的回應）、後台「模組註冊」頁
 *   （跳脫成文字）、SKILLS 解析裡原樣保留；後台表格名稱欄不用 ys-mcp-code-wrap（不在字元中間斷）。
 * 自建的東西一律帶 ysmcp03 前綴：wp-content/plugins/ysmcp03-b2-mod（沒有外掛標頭的暫時檔）、資料表 {prefix}ysmcp03_b2_mod_rows、
 * 代理 ysmcp03-b2-agent（與它的核准單、稽核）、快取表裡提到 ysmcp03-b2 的列；文章類型、內容模型與 ability 只存在這個程序。
 * 結束時讀回名稱確認後刪除。沒有寫文章、option 或使用者。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Modules\YSModuleTools;
use YangSheep\MCP\Tools\Skills\YSSkillParser;
use YangSheep\MCP\Tools\YSAbilityPolicy;

$b2_fail  = 0;
$b2_pass  = 0;
$b2_skip  = 0;
$b2_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b2_fail, &$b2_pass ): void {
	if ( $ok ) {
		++$b2_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b2_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 700 ) . ')' : '' ) . "\n";
	}
};
$b2_try = static function ( string $label, callable $fn ) use ( $b2_check ): void {
	try {
		$r = $fn();
		$b2_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b2_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b2_skipped = static function ( string $label, string $why ) use ( &$b2_skip ): void {
	++$b2_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b2_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( ! function_exists( 'wp_get_ability' ) || ! class_exists( YSModuleRegistrations::class ) ) {
	echo "FAIL  這個環境沒有 Abilities API 或模組註冊點\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb;
$b2_admin  = get_current_user_id();
$b2_slug   = 'ysmcp03-b2-mod';
$b2_dir    = WP_PLUGIN_DIR . '/' . $b2_slug;
$b2_file   = $b2_dir . '/' . $b2_slug . '.php';
$b2_bare   = 'ysmcp03_b2_mod_rows';
$b2_table  = $wpdb->prefix . $b2_bare;
$b2_agent  = 0;
$b2_arg    = YSToolCatalog::APPROVAL_ARG;
$b2_exists = static function () use ( $wpdb, $b2_table ): bool {
	$found = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $b2_table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return '' !== $found && 0 === strcasecmp( $found, $b2_table );
};
if ( file_exists( $b2_dir ) || is_link( $b2_dir ) || $b2_exists() ) {
	echo "FAIL  暫時模組資料夾或資料表已存在（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

// ─── 內容模型（在第一次讀 ability 之前加，content 工具包才會在這個程序註冊；只存在這個程序）───
register_post_type( 'ysmcp03_b2_page', [ 'label' => 'ysmcp03 b2 page', 'public' => true, 'show_ui' => true, 'supports' => [ 'title', 'custom-fields' ] ] );
YSPostTools::reset_type_cache();
$b2_models = static function ( $models ) {
	$models                    = is_array( $models ) ? $models : [];
	$models['ysmcp03-b2-json'] = [
		'label'      => 'ysmcp03 b2 測試模型',
		'post_types' => [ 'ysmcp03_b2_page' ],
		'meta_key'   => '_ysmcp03_b2_blocks',
		'format'     => 'json',
		'keys'       => [ 'id' => 'id', 'type' => 'type', 'data' => 'data' ],
		'schema'     => [ 'note' => [ 'label' => 'Note', 'fields' => [ 'text' => 'text' ] ] ],
	];
	return $models;
};
add_filter( YSContentModels::FILTER, $b2_models );
YSContentModels::reset();

// ─── 暫時模組（沒有外掛標頭；只 include 進這個程序）───
$b2_source = <<<'PHP'
<?php
/**
 * ysmcp03 自我測試的暫時模組（tests/selftest-030b2.php 建立、結束時刪除；沒有外掛標頭）。
 */
defined( 'ABSPATH' ) || exit;

function ysmcp03_b2_mod_abilities( string $category ): void {
	wp_register_ability(
		'ysmcp03-b2-mod/item-update',
		[
			'label'               => 'ysmcp03 b2 item update',
			'description'         => 'ysmcp03 自我測試用（一般寫入、不是破壞性），程序結束就不在了。',
			'category'            => $category,
			'input_schema'        => [
				'type'                 => 'object',
				'properties'           => [ 'item_id' => [ 'type' => 'integer' ] ],
				'required'             => [ 'item_id' ],
				'additionalProperties' => false,
			],
			'execute_callback'    => static function () {
				return [ 'ok' => true ];
			},
			'permission_callback' => static function () {
				return current_user_can( 'manage_options' );
			},
			'meta'                => [ 'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => true ] ],
		]
	);
}

add_action(
	'ys_mcp_register',
	static function ( $registrar ) {
		$cfg = $GLOBALS['ysmcp03_b2'] ?? null;
		if ( is_array( $cfg ) ) {
			$GLOBALS['ysmcp03_b2_result'] = $registrar->module( 'ysmcp03-b2-mod', $cfg );
		}
	}
);
PHP;

$b2_long = static fn( string $head, int $n ): string => $head . str_repeat( '長', max( 0, $n - mb_strlen( $head ) ) );
$b2_desc = '改 <slug> 的設定；文章用 <post_id>；<script>alert(1)</script> 只是文字。';
$b2_docs = "# ysmcp03 b2\n把 <slug> 換成模組代稱、<post_id> 換成文章 ID。\n<script>alert(1)</script>";
$b2_args = [
	'contract'       => 1,
	'name'           => 'ysmcp03 b2 <slug> 模組',
	'description'    => $b2_desc,
	'options'        => [
		'ysmcp03_b2_mod_settings' => [ 'writable' => false, 'description' => '設定 <slug> 的說明' ],
		'ysmcp03_b2_mod_long'     => [ 'writable' => false, 'description' => $b2_long( 'opt', 600 ) ],
	],
	'tables'         => [ $b2_bare => [ 'description' => $b2_long( '每列對應 <post_id>；', 600 ) ] ],
	'content_models' => [
		'ysmcp03-b2-mod-layout' => [
			'label'      => $b2_long( 'L', 90 ),
			'post_types' => [ 'page' ],
			'meta_key'   => '_ysmcp03_b2_mod_blocks',
			'format'     => 'json',
			'schema'     => [ 'card' => [ 'label' => $b2_long( 'C', 85 ), 'fields' => [ 'title' => 'text' ] ] ],
		],
	],
	'abilities'      => [ 'ysmcp03-b2-mod/item-update' => [ 'approval' => 'always' ] ],
	'summary'        => $b2_long( 'S', 2100 ),
	'docs'           => $b2_docs,
	'examples'       => [
		[
			'title'       => $b2_long( 'T', 230 ),
			'description' => '範例 <slug>',
			'markup'      => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->',
		],
	],
	'operations'     => array_fill( 0, 45, [ 'description' => 'ysmcp03 op' ] ),
];
$b2_reload = static function ( array $args ): void {
	$GLOBALS['ysmcp03_b2']        = $args;
	$GLOBALS['ysmcp03_b2_result'] = null;
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleOptionGuard::reset();
	YSContentModels::reset();
	YSPostTools::reset_type_cache();
	YSModuleRegistrations::collect();
};
$b2_cuts = static function () use ( $b2_slug ): array {
	$out = [];
	foreach ( YSModuleRegistrations::errors() as $row ) {
		if ( $b2_slug === $row['slug'] && 'truncated' === $row['code'] ) {
			$out[] = (string) $row['message'];
		}
	}
	return $out;
};
$b2_cut_has = static fn( array $cuts, string $field ): bool => [] !== array_filter( $cuts, static fn( string $m ): bool => 0 === strpos( $m, $field . ' ' ) );
$b2_has_arg = static function ( array $schema ) use ( $b2_arg ): bool {
	$props = $schema['properties'] ?? null;
	return is_array( $props ) ? array_key_exists( $b2_arg, $props ) : ( is_object( $props ) && property_exists( $props, $b2_arg ) );
};

try {
	$b2_made = wp_mkdir_p( $b2_dir ) && false !== file_put_contents( $b2_file, $b2_source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	if ( ! $b2_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	require_once $b2_file;
	$GLOBALS['ysmcp03_b2'] = $b2_args;

	// 第一次讀 ability：Abilities API 在這裡初始化（content 工具包看得到上面的模型）。
	$b2_cat = wp_get_ability( 'ys-mcp/posts-list' ) ? (string) wp_get_ability( 'ys-mcp/posts-list' )->get_category() : '';
	if ( '' === $b2_cat ) {
		throw new \RuntimeException( '讀不到 ys-mcp/posts-list' );
	}
	global $wp_current_filter;
	$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊測試 ability 時模擬 hook 中
	try {
		ysmcp03_b2_mod_abilities( $b2_cat );
	} finally {
		array_pop( $wp_current_filter );
	}
	$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$b2_table}` ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, note VARCHAR(100) NOT NULL DEFAULT '', PRIMARY KEY (id) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$b2_reload( $b2_args );

	// ═══════════════ 1. _ys_approval_id ═══════════════
	$b2_names = [
		'post-update'    => 'ys-mcp/post-update',
		'content-update' => 'ys-mcp/content-update',
		'content-restore' => 'ys-mcp/content-restore',
		'module-always'  => 'ysmcp03-b2-mod/item-update',
		'post-trash'     => 'ys-mcp/post-trash',
		'posts-list'     => 'ys-mcp/posts-list',
		'post-create'    => 'ys-mcp/post-create',
	];
	$b2_want  = [
		'post-update'     => [ true, '條件核准（已發佈改狀態要核准）' ],
		'content-update'  => [ true, '條件核准（已發佈或有 delete）' ],
		'content-restore' => [ true, '條件核准（一律）' ],
		'module-always'   => [ true, '模組註冊宣告 approval=always' ],
		'post-trash'      => [ true, '破壞性（核准鎖）' ],
		'posts-list'      => [ false, '純唯讀' ],
		'post-create'     => [ false, '一般寫入、沒有條件核准' ],
	];
	$b2_ab = [];
	foreach ( $b2_names as $b2_key => $b2_name ) {
		$b2_ab[ $b2_key ] = wp_get_ability( $b2_name );
	}
	$b2_check(
		'[1] 前提：模組 ability 已註冊、註冊收下、宣告 always 生效（is_always_approval）、不是破壞性',
		$b2_ab['module-always'] instanceof \WP_Ability && true === ( $GLOBALS['ysmcp03_b2_result'] ?? null )
			&& $b2_ab['module-always'] instanceof \WP_Ability && YSAbilityPolicy::is_always_approval( $b2_ab['module-always'] )
			&& YSAbilityPolicy::RISK_WRITE === YSAbilityPolicy::risk( $b2_ab['module-always'] ),
		$b2_json( [ $GLOBALS['ysmcp03_b2_result'] ?? null, YSModuleRegistrations::errors() ] )
	);
	foreach ( $b2_want as $b2_key => [ $b2_expect, $b2_why ] ) {
		$b2_label = '[1] 直接呼叫 input_schema（授權自動）：' . $b2_names[ $b2_key ] . '（' . $b2_why . '）' . ( $b2_expect ? '有 ' : '沒有 ' ) . $b2_arg;
		if ( ! $b2_ab[ $b2_key ] instanceof \WP_Ability ) {
			$b2_skipped( $b2_label, '這個程序裡沒有註冊這個工具' );
			continue;
		}
		$b2_try(
			$b2_label,
			static function () use ( $b2_ab, $b2_key, $b2_expect, $b2_has_arg, $b2_json ) {
				$schema = YSToolCatalog::input_schema( $b2_ab[ $b2_key ], YSAbilityPolicy::MODE_AUTO );
				return $b2_expect === $b2_has_arg( $schema ) ? true : $b2_json( array_keys( (array) ( $schema['properties'] ?? [] ) ) );
			}
		);
	}

	// 經 tools/list：代理綁目前的管理員、全部授權「自動」。
	$b2_made_agent = YSAgentRepository::create( [ 'name' => 'ysmcp03-b2-agent', 'user_id' => $b2_admin ], $b2_admin );
	if ( is_wp_error( $b2_made_agent ) ) {
		$b2_skipped( '[1] 經 tools/list、[3] 經 YSToolCaller', '建立測試代理失敗：' . $b2_made_agent->get_error_message() );
	} else {
		$b2_agent = (int) $b2_made_agent[0];
		YSGrantRepository::replace( $b2_agent, array_fill_keys( array_merge( array_values( $b2_names ), [ 'ys-mcp/module-profile' ] ), 'auto' ) );
		YSRequestContext::set( YSAgentRepository::find( $b2_agent ), '127.0.0.1' );
		$b2_tools = [];
		foreach ( YSToolCatalog::list_tools() as $b2_tool ) {
			$b2_tools[ (string) $b2_tool['name'] ] = $b2_tool;
		}
		$b2_tool_of = static fn( string $name ): ?array => $b2_tools[ YSAbilityPolicy::tool_name( $name ) ] ?? null;
		foreach ( $b2_want as $b2_key => [ $b2_expect, $b2_why ] ) {
			$b2_label = '[1] tools/list（授權自動）：' . $b2_names[ $b2_key ] . '（' . $b2_why . '）的 inputSchema ' . ( $b2_expect ? '有 ' : '沒有 ' ) . $b2_arg;
			$b2_tool  = $b2_tool_of( $b2_names[ $b2_key ] );
			if ( null === $b2_tool ) {
				$b2_skipped( $b2_label, '不在 tools/list（沒註冊、存取政策的權限上限或帳號權限）' );
				continue;
			}
			$b2_schema = json_decode( (string) wp_json_encode( $b2_tool['inputSchema'] ), true );
			$b2_check( $b2_label, $b2_expect === $b2_has_arg( is_array( $b2_schema ) ? $b2_schema : [] ), $b2_json( array_keys( (array) ( $b2_schema['properties'] ?? [] ) ) ) );
		}

		// 嚴格驗參數的客戶端：照 inputSchema（additionalProperties=false）驗重送的參數。
		$b2_strict = static function ( array $tool, array $args ) {
			$schema = json_decode( (string) wp_json_encode( $tool['inputSchema'] ), true );
			return rest_validate_value_from_schema( $args, is_array( $schema ) ? $schema : [], 'arguments' );
		};
		$b2_pu = $b2_tool_of( 'ys-mcp/post-update' );
		if ( null === $b2_pu ) {
			$b2_skipped( '[1] 嚴格驗參數：post-update 重送帶核准單號', 'post-update 不在 tools/list' );
		} else {
			$b2_try(
				'[1] 嚴格驗參數：post-update 的 inputSchema 是 additionalProperties=false（多一個不認得的鍵會被擋）、重送帶核准單號可以通過',
				static function () use ( $b2_pu, $b2_strict, $b2_arg, $b2_json ) {
					$bogus  = $b2_strict( $b2_pu, [ 'post_id' => 1, 'status' => 'draft', '_ysmcp03_bogus' => 1 ] );
					$resend = $b2_strict( $b2_pu, [ 'post_id' => 1, 'status' => 'draft', $b2_arg => 12 ] );
					$first  = $b2_strict( $b2_pu, [ 'post_id' => 1, 'status' => 'draft' ] );
					return is_wp_error( $bogus ) && true === $resend && true === $first ? true : $b2_json( [ $bogus, $resend, $first ] );
				}
			);
		}
		$b2_mt = $b2_tool_of( 'ysmcp03-b2-mod/item-update' );
		if ( null === $b2_mt ) {
			$b2_skipped( '[1] 嚴格驗參數：模組工具重送帶核准單號', '模組工具不在 tools/list' );
		} else {
			$b2_try(
				'[1] 嚴格驗參數：模組 always 工具重送帶核准單號可以通過',
				static function () use ( $b2_mt, $b2_strict, $b2_arg, $b2_json ) {
					$resend = $b2_strict( $b2_mt, [ 'item_id' => 3, $b2_arg => 12 ] );
					return true === $resend ? true : $b2_json( $resend );
				}
			);
		}
		foreach ( [ 'ys-mcp/post-update', 'ys-mcp/post-trash', 'ysmcp03-b2-mod/item-update' ] as $b2_name ) {
			$b2_tool = $b2_tool_of( $b2_name );
			if ( null === $b2_tool ) {
				$b2_skipped( '[1] 說明文字：' . $b2_name, '不在 tools/list' );
				continue;
			}
			$b2_text = (string) $b2_tool['description'];
			$b2_check( '[1] 說明文字：' . $b2_name . ' 講到核准單與重送時加 ' . $b2_arg, false !== strpos( $b2_text, $b2_arg ) && false !== strpos( $b2_text, '核准單' ), mb_substr( $b2_text, -200 ) );
		}
	}

	// ═══════════════ 2. 截斷提醒 ═══════════════
	$b2_mod  = YSModuleRegistrations::module( $b2_slug );
	$b2_cutl = $b2_cuts();
	$b2_check( '[2] 註冊照收（module() 有資料）', is_array( $b2_mod ), $b2_json( YSModuleRegistrations::errors() ) );
	$b2_check( '[2] truncated 列在 NOTICE_CODES（後台「收件錯誤」數字不算）', in_array( 'truncated', YSModuleRegistrations::NOTICE_CODES, true ) );
	$b2_check( '[2] options 的 description 超過 500 字：只收前 500 字、記提醒', is_array( $b2_mod ) && 500 === mb_strlen( (string) ( $b2_mod['options']['ysmcp03_b2_mod_long']['description'] ?? '' ) ) && $b2_cut_has( $b2_cutl, 'options.ysmcp03_b2_mod_long.description' ), $b2_json( $b2_cutl ) );
	$b2_check( '[2] tables 的 description 超過 500 字：只收前 500 字、記提醒', is_array( $b2_mod ) && 500 === mb_strlen( (string) ( $b2_mod['tables'][ $b2_table ]['description'] ?? '' ) ) && $b2_cut_has( $b2_cutl, 'tables.' . $b2_bare . '.description' ), $b2_json( $b2_cutl ) );
	$b2_check( '[2] 內容模型 label（80）與 schema 類型 label（80）超過：記提醒', $b2_cut_has( $b2_cutl, 'content_models.ysmcp03-b2-mod-layout.label' ) && $b2_cut_has( $b2_cutl, 'content_models.ysmcp03-b2-mod-layout.schema.card.label' ), $b2_json( $b2_cutl ) );
	$b2_check( '[2] 說明類：summary 超過 2000 字只收前 2000、examples 第一個 title 超過 200 字、operations 45 個超過 40 個：都記提醒', is_array( $b2_mod ) && 2000 === mb_strlen( (string) ( $b2_mod['extra']['summary'] ?? '' ) ) && 40 === count( (array) ( $b2_mod['extra']['operations'] ?? [] ) )
		&& $b2_cut_has( $b2_cutl, 'summary' ) && $b2_cut_has( $b2_cutl, 'examples.0.title' ) && $b2_cut_has( $b2_cutl, 'operations' ), $b2_json( $b2_cutl ) );
	$b2_check( '[2] 沒超過的不記（options.ysmcp03_b2_mod_settings.description、docs、description、name）', ! $b2_cut_has( $b2_cutl, 'options.ysmcp03_b2_mod_settings.description' ) && ! $b2_cut_has( $b2_cutl, 'docs' ) && ! $b2_cut_has( $b2_cutl, 'description' ) && ! $b2_cut_has( $b2_cutl, 'name' ), $b2_json( $b2_cutl ) );
	YSModuleRegistrations::reset();
	YSModuleRegistrations::module( $b2_slug );
	$b2_cut2 = $b2_cuts();
	$b2_check( '[2] 驗證重跑：同樣的提醒不重複記', count( $b2_cutl ) > 0 && count( $b2_cut2 ) === count( $b2_cutl ) && count( array_unique( $b2_cut2 ) ) === count( $b2_cut2 ), count( $b2_cutl ) . ' → ' . count( $b2_cut2 ) );

	$b2_reload(
		[
			'contract'    => 1,
			'name'        => $b2_long( 'N', 120 ),
			'description' => $b2_long( 'D', 600 ),
		]
	);
	$b2_mod2 = YSModuleRegistrations::module( $b2_slug );
	$b2_cut3 = $b2_cuts();
	$b2_check(
		'[2] name 超過 100 字、description 超過 500 字：只收前段、各記一筆提醒',
		is_array( $b2_mod2 ) && 100 === mb_strlen( (string) $b2_mod2['name'] ) && 500 === mb_strlen( (string) $b2_mod2['description'] ) && $b2_cut_has( $b2_cut3, 'name' ) && $b2_cut_has( $b2_cut3, 'description' ),
		$b2_json( [ is_array( $b2_mod2 ) ? [ mb_strlen( (string) $b2_mod2['name'] ), mb_strlen( (string) $b2_mod2['description'] ) ] : null, $b2_cut3 ] )
	);

	// 舊的呼叫形式：私有核對函式不帶截斷回呼（selftest-register [13-1] 用反射這樣呼叫 check_tables）照樣能用、照樣截斷。
	$b2_try(
		'[2] 舊的呼叫形式（不帶截斷回呼）：check_options 4 個引數、check_tables 4 個、check_models 6 個、check_docs 2 個都能呼叫，照樣截斷',
		static function () use ( $b2_long, $b2_json ) {
			$b2_call = static function ( string $method, array $args ) {
				$m = new \ReflectionMethod( YSModuleRegistrations::class, $method );
				$m->setAccessible( true );
				return $m->invokeArgs( null, $args );
			};
			$b2_none   = static fn( string $name ): string => '';
			$b2_reject = static function ( string $section, string $item, string $reason ): void {};
			$b2_opts   = $b2_call( 'check_options', [ [ 'ysmcp03_b2_old_opt' => [ 'description' => $b2_long( 'O', 520 ) ] ], '', $b2_none, $b2_reject ] );
			$b2_tabs   = $b2_call( 'check_tables', [ [], '', $b2_none, $b2_reject ] );
			$b2_mods   = $b2_call( 'check_models', [ 'ysmcp03-b2-old', 'plugin:ysmcp03-b2-old/ysmcp03-b2-old.php', 'ysmcp03 b2 old', [], $b2_none, $b2_reject ] );
			$b2_docs   = $b2_call( 'check_docs', [ [ 'summary' => $b2_long( 'S', 2100 ) ], $b2_reject ] );
			$ok = 500 === mb_strlen( (string) ( $b2_opts['ysmcp03_b2_old_opt']['description'] ?? '' ) ) && [] === $b2_tabs && [] === $b2_mods && 2000 === mb_strlen( (string) ( $b2_docs['summary'] ?? '' ) );
			return $ok ? true : $b2_json( [ array_keys( (array) $b2_opts ), $b2_tabs, $b2_mods, mb_strlen( (string) ( $b2_docs['summary'] ?? '' ) ) ] );
		}
	);

	// ═══════════════ 3. 角括號 ═══════════════
	$b2_reload( $b2_args );
	$b2_mod = YSModuleRegistrations::module( $b2_slug );
	$b2_check(
		'[3] 註冊資料：name、description、option 的 description 原字保留 <slug>、<post_id>、<script>',
		is_array( $b2_mod ) && 'ysmcp03 b2 <slug> 模組' === $b2_mod['name'] && $b2_desc === $b2_mod['description'] && '設定 <slug> 的說明' === ( $b2_mod['options']['ysmcp03_b2_mod_settings']['description'] ?? '' )
			&& 0 === strpos( (string) ( $b2_mod['tables'][ $b2_table ]['description'] ?? '' ), '每列對應 <post_id>；' ),
		$b2_json( is_array( $b2_mod ) ? [ $b2_mod['name'], $b2_mod['description'], $b2_mod['options']['ysmcp03_b2_mod_settings']['description'] ?? null ] : null )
	);
	$b2_check(
		'[3] 說明類：docs、examples 的 description 原字保留',
		is_array( $b2_mod ) && $b2_docs === ( $b2_mod['extra']['docs'] ?? '' ) && '範例 <slug>' === ( $b2_mod['extra']['examples'][0]['description'] ?? '' ),
		$b2_json( is_array( $b2_mod ) ? [ $b2_mod['extra']['docs'] ?? null ] : null )
	);
	$b2_try(
		'[3] module-profile（直接呼叫）：registration.description 原字',
		static function () use ( $b2_slug, $b2_desc, $b2_json ) {
			$prof = YSModuleTools::profile( [ 'module' => $b2_slug ] );
			return is_array( $prof ) && $b2_desc === ( $prof['registration']['description'] ?? null ) ? true : $b2_json( is_array( $prof ) ? ( $prof['registration'] ?? 'no registration' ) : $prof );
		}
	);
	if ( $b2_agent > 0 ) {
		$b2_try(
			'[3] module-profile 經 YSToolCaller：回應文字（JSON）裡 description 與 docs 是原字（<script> 是字串內容，不是 HTML）',
			static function () use ( $b2_slug, $b2_desc, $b2_docs, $b2_json ) {
				$res  = YSToolCaller::call( 301, [ 'name' => 'ys-mcp__module-profile', 'arguments' => [ 'module' => $b2_slug ] ] );
				$text = (string) ( $res['result']['content'][0]['text'] ?? '' );
				$data = json_decode( $text, true );
				if ( true === ( $res['result']['isError'] ?? null ) || ! is_array( $data ) ) {
					return '呼叫失敗：' . mb_substr( $text, 0, 300 );
				}
				return $b2_desc === ( $data['registration']['description'] ?? null ) && false !== strpos( $text, '<slug>' ) && false !== strpos( $text, '<post_id>' ) && false !== strpos( $text, '<script>alert(1)</script>' )
					&& false !== strpos( (string) wp_json_encode( $data['extra'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), '把 <slug> 換成模組代稱' ) ? true : $b2_json( [ $data['registration'] ?? null, isset( $data['extra'] ) ] );
			}
		);
	} else {
		$b2_skipped( '[3] module-profile 經 YSToolCaller', '沒有測試代理' );
	}
	$b2_try(
		'[3] 後台「模組註冊」頁：<slug>、<script> 跳脫成文字（&lt;…&gt;）、沒有可執行的 <script>alert；資料表名稱欄不用 ys-mcp-code-wrap',
		static function () use ( $b2_table ) {
			ob_start();
			YSAdminMenu::include_template( 'admin/modules.php', YSModuleRegistrations::admin_data() );
			$html = (string) ob_get_clean();
			$esc  = '改 &lt;slug&gt; 的設定；文章用 &lt;post_id&gt;；&lt;script&gt;alert(1)&lt;/script&gt; 只是文字。';
			$ok   = false !== strpos( $html, $esc ) && false === strpos( $html, '<script>alert' ) && false !== strpos( $html, 'ysmcp03 b2 &lt;slug&gt; 模組' )
				&& false !== strpos( $html, '<td><code>' . esc_html( $b2_table ) . '</code></td>' );
			if ( $ok ) {
				return true;
			}
			$at = mb_strpos( $html, 'ysmcp03 b2' );
			return '後台頁片段：' . ( false === $at ? '（找不到模組）' : mb_substr( $html, max( 0, $at - 80 ), 600 ) );
		}
	);
	$b2_try(
		'[3] SKILLS：.md 的 description 與本文、.json 範例的 title 與 description 原字保留角括號',
		static function () use ( $b2_json ) {
			$md = YSSkillParser::parse_markdown( "---\nname: ysmcp03-b2-skill\ndescription: 把 <slug> 換成模組代稱\n---\n# 用法\n<post_id> 換成文章 ID；<script>alert(1)</script> 照原樣\n" );
			$ex = YSSkillParser::parse_examples( (string) wp_json_encode( [ 'title' => '範例 <slug>', 'description' => '<post_id> 的說明', 'block' => 'core/paragraph', 'markup' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return is_array( $md['skill'] ) && '把 <slug> 換成模組代稱' === $md['skill']['description'] && false !== strpos( $md['body'], '<post_id> 換成文章 ID；<script>alert(1)</script>' )
				&& '範例 <slug>' === ( $ex['examples'][0]['title'] ?? '' ) && '<post_id> 的說明' === ( $ex['examples'][0]['description'] ?? '' ) ? true : $b2_json( [ $md, $ex ] );
		}
	);
} catch ( \Throwable $e ) {
	$b2_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	YSRequestContext::clear();
	wp_set_current_user( $b2_admin );
	if ( $b2_agent > 0 ) {
		$b2_row = YSAgentRepository::find( $b2_agent );
		if ( is_array( $b2_row ) && 'ysmcp03-b2-agent' === $b2_row['name'] ) {
			YSAgentRepository::revoke( $b2_agent );
			YSAgentRepository::delete( $b2_agent );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $b2_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $b2_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	if ( $b2_exists() && 0 === strpos( $b2_table, $wpdb->prefix . 'ysmcp03_' ) ) {
		$wpdb->query( "DROP TABLE `{$b2_table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	if ( is_file( $b2_file ) && 'ysmcp03-b2-mod.php' === basename( $b2_file ) ) {
		unlink( $b2_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	}
	if ( is_dir( $b2_dir ) && 'ysmcp03-b2-mod' === basename( $b2_dir ) ) {
		rmdir( $b2_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
	remove_filter( YSContentModels::FILTER, $b2_models );
	unset( $GLOBALS['ysmcp03_b2'], $GLOBALS['ysmcp03_b2_result'] );
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSContentModels::reset();
	// 快取表裡提到這個暫時模組的列（模組掃描、識別字，會自己重建）：讀回鍵名再刪。
	$b2_cache      = YSTableMaker::table( 'cache' );
	$b2_cache_like = '%' . $wpdb->esc_like( 'ysmcp03-b2' ) . '%';
	$b2_cache_lik2 = '%' . $wpdb->esc_like( 'ysmcp03_b2' ) . '%';
	$b2_cache_sql  = "SELECT cache_key FROM {$b2_cache} WHERE cache_key LIKE %s OR cache_value LIKE %s OR cache_key LIKE %s OR cache_value LIKE %s";
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( $b2_cache_sql, $b2_cache_like, $b2_cache_like, $b2_cache_lik2, $b2_cache_lik2 ) ) as $b2_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $b2_cache, [ 'cache_key' => (string) $b2_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$b2_left_cache = count( (array) $wpdb->get_col( $wpdb->prepare( $b2_cache_sql, $b2_cache_like, $b2_cache_like, $b2_cache_lik2, $b2_cache_lik2 ) ) ); // phpcs:ignore WordPress.DB
	$b2_left_agent = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'agents' ) . ' WHERE name = %s', 'ysmcp03-b2-agent' ) ); // phpcs:ignore WordPress.DB
	$b2_left_audit = $b2_agent > 0 ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $b2_agent ) ) : 0; // phpcs:ignore WordPress.DB
	$b2_left_appr  = $b2_agent > 0 ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $b2_agent ) ) : 0; // phpcs:ignore WordPress.DB
	$b2_check(
		'清理：暫時模組資料夾、資料表、代理與它的稽核和核准單、快取表裡提到 ysmcp03-b2 的列都刪乾淨',
		! file_exists( $b2_dir ) && ! $b2_exists() && 0 === $b2_left_agent && 0 === $b2_left_audit && 0 === $b2_left_appr && 0 === $b2_left_cache,
		'dir=' . ( file_exists( $b2_dir ) ? 'yes' : 'no' ) . ' table=' . ( $b2_exists() ? 'yes' : 'no' ) . " agent={$b2_left_agent} audit={$b2_left_audit} approvals={$b2_left_appr} cache={$b2_left_cache}"
	);
}

echo "\n合計：{$b2_pass} 通過，{$b2_fail} 失敗，{$b2_skip} 略過\n";
if ( $b2_fail > 0 ) {
	exit( 1 );
}
