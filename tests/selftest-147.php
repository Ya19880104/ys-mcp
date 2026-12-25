<?php
/**
 * YS MCP 1.4.7 自我測試：別的外掛在文章更新、媒體上傳時順帶寫的設定不再讓整站重新生成；清整站時稽核寫出是哪個設定。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-147.php --user=<管理員>
 * 涵蓋：
 * 1 改內容的工具經 YSToolCaller（掛一個每次存檔都寫 option 的外掛替身，確認它真的寫了）：post-update、post-meta-update、media-upload、
 *   media-update、公開的 post-create＝單頁，稽核寫「單頁 N 個網址」、沒有「整站」與「原因」；草稿不清。
 * 2 直接改設定的工具：option-update（走核准流程）改網站標題、改一般的 option，site-identity-update 改標語＝整站，稽核寫出 option 名稱。
 * 3 改內容的工具連帶動到每一頁都會用到的設定（把設成文章頁的頁面丟進垃圾桶）＝整站。
 * 4 option 怎麼算：YSAbilityPolicy::option_scope()（rest-request 看路徑、cron-event-run 照第三方）；第三方 ability 只改設定＝整站，
 *   改了公開的文章又寫設定＝單頁，只改草稿、只上傳媒體或只寫外掛自己的紀錄類型再寫設定＝整站，改了文章又動到全站設定＝整站，
 *   宣告 ys_changes_options 是 true＝整站、false＝不算；回報失敗時只有順帶寫的設定＝不清，已經改到文章＝照樣清、稽核寫出來，
 *   「結果待確認」又什麼都沒記到＝整站；begin() 沒給參數照舊每個都算。
 * 5 ys_mcp_global_options：加名稱、加開頭（結尾 *）、只放 '*'、清空、混進不是字串的值；暫存與排程照舊不算。
 * 6 清整站的原因：超過 3 個設定寫總數、名稱太長截短、先開始寫的排第一、設定與共用版面同時改到兩個都寫（設定在前）、選單、分類項目、佈景主題、
 *   外觀自訂、外掛啟用停用更新；下一次不會殘留。
 * 7 共用版面加上 wpcode、pys_event＝整站，原因寫出類型。
 * 8 hook 看不到的寫入：on_url()（只收本站的；帶查詢字串的清同一個路徑那一頁）、欄位層的分類／使用者／設定頁、TranslatePress 譯文
 *   （同時是選單上的字＝整站）、Rank Math 分類與作者的社群設定、外掛資料表（on_plugin_table()）、JetEngine 關聯兩邊的頁面、
 *   背景寫入（track()，含匯入的圖片工作）。
 * 9 YS CART 真的工具（站上有 YS CART 時）：新增草稿不清；上架、改價格、丟垃圾桶、品牌＝整站；加減庫存＝那一個商品頁（中文代稱連到
 *   商店頁加 ?product= 的也清得到）；有貨與賣完之間切換＝整站；隱藏的商品只清自己的頁（換網址代稱時舊的也清）；還原成草稿、
 *   永久刪除不清；改訂單補回庫存照庫存的規則清（with_order_stock()）。
 * 10 每一支自己的寫入工具都要歸類怎麼清快取（新增工具沒歸類就 FAIL）；ys_changes_options 只有直接改設定的那幾支有。
 * V 版本 1.4.7 以上、CHANGELOG、README、模組契約、guides/core.md。
 * 自建資料一律 ysmcp03-147（option 用 ysmcp03_147_）前綴，結束時讀回前綴再刪。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Fields\YSFieldProvider;
use YangSheep\MCP\Fields\YSFieldRegistry;
use YangSheep\MCP\Import\YSImportImageFetcher;
use YangSheep\MCP\Import\YSImportImageJob;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\JetEngine\YSJetRelationTools;
use YangSheep\MCP\Tools\Multilingual\YSMultilingualWriter;
use YangSheep\MCP\Tools\RankMath\YSRankMathSocialTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartPageCache;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;
use YangSheep\MCP\Tools\YSCart\YSCartRecordTools;
use YangSheep\MCP\Tools\YSCart\YSCartWriteTools;

global $wpdb, $wp_filter, $wp_current_filter;

$t_fail  = 0;
$t_pass  = 0;
$t_skip  = 0;
$t_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$t_fail, &$t_pass ): void {
	if ( $ok ) {
		++$t_pass;
		echo "PASS  {$label}\n";
	} else {
		++$t_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$t_try = static function ( string $label, callable $fn ) use ( $t_check ): void {
	try {
		$r = $fn();
		$t_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$t_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$t_skipped = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$t_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$t_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

$t_admin = get_current_user_id();
if ( ! user_can( $t_admin, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

$t_tag   = 'ysmcp03-147';
$t_opt   = 'ysmcp03_147_';
$t_posts = [];
$t_terms = [];
$t_menus = [];
$t_agent = 0;
$t_goods = [];
$t_caps  = [];
$t_keep  = [ // 測到的網站設定，結束時照原樣放回去。
	'blogname'        => get_option( 'blogname' ),
	'blogdescription' => get_option( 'blogdescription' ),
	'page_for_posts'  => get_option( 'page_for_posts' ),
];
add_action(
	'ys_mcp_purge_cache',
	static function ( $ids, $site, $urls = [] ) use ( &$t_caps ): void {
		$t_caps[] = [ 'ids' => array_map( 'intval', (array) $ids ), 'site' => (bool) $site, 'urls' => array_values( (array) $urls ) ];
	},
	10,
	3
);
if ( ! function_exists( 'sg_cachepress_purge_cache' ) ) {
	/**
	 * 測試替身（SiteGround Optimizer 的清除函式，只在這個測試行程裡）：站上沒有任何快取外掛時，稽核才有「已清快取」可以看。
	 *
	 * @param string|false $url 網址；不給＝整站。
	 */
	function sg_cachepress_purge_cache( $url = false ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed
		unset( $url );
		return true;
	}
}
$t_ys_cache = class_exists( '\YangSheep\Cache\YSCache' ) && method_exists( '\YangSheep\Cache\YSCache', 'purgePage' );
// YS CACHE 0.2.0-beta.12 起自己會偵測文章、商品與外掛資料表的寫入：背景寫入與 JetEngine 內容類型不重複清。
$t_watch = class_exists( '\YangSheep\Cache\YSCache' ) && defined( 'YS_CACHE_VERSION' ) && version_compare( (string) YS_CACHE_VERSION, '0.2.0-beta.12', '>=' );
echo 'INFO  YS CACHE：' . ( defined( 'YS_CACHE_VERSION' ) ? (string) YS_CACHE_VERSION : '沒有' ) . "\n";

/**
 * 外掛替身：文章、媒體、欄位存檔時順帶寫一個 option（計數、紀錄、快取版本這一類）。$t_side_on 開著才寫，$t_side_n 記寫成功幾次。
 */
$t_side_on   = false;
$t_side_n    = 0;
$t_side_busy = false;
$t_side      = static function () use ( &$t_side_on, &$t_side_n, &$t_side_busy, $t_opt ): void {
	if ( ! $t_side_on || $t_side_busy ) {
		return;
	}
	$t_side_busy = true;
	if ( update_option( $t_opt . 'counter', wp_generate_password( 12, false ), false ) ) {
		++$t_side_n;
	}
	$t_side_busy = false;
};
foreach ( [ 'save_post', 'add_attachment', 'edit_attachment', 'attachment_updated', 'added_post_meta', 'updated_post_meta', 'trashed_post' ] as $t_hook ) {
	add_action( $t_hook, $t_side );
}

/**
 * 在 begin()／end() 之間執行（跟 YSToolCaller 對寫入工具做的一樣）。$scope 是 option 怎麼算：all、global、alone；空字串＝不給參數。
 * 回傳 [工具結果, last(), ys_mcp_purge_cache 收到的參數（沒清就是 null）]。
 */
$t_run = static function ( callable $fn, string $scope = 'global', bool $force_fail = false ) use ( &$t_caps ): array {
	$t_caps = [];
	if ( '' === $scope ) {
		YSCachePurger::begin();
	} else {
		YSCachePurger::begin( $scope );
	}
	$out = null;
	try {
		$out = $fn();
	} finally {
		YSCachePurger::end( ! $force_fail && ! is_wp_error( $out ) );
	}
	return [ $out, YSCachePurger::last(), $t_caps[0] ?? null ];
};
$t_reason = static fn( array $last ): string => (string) ( $last['reason'] ?? '' );

// 經 YSToolCaller 呼叫（代理身分）；audit 是這支工具最近一筆稽核的訊息。
$t_call = static function ( string $ability, array $args = [] ) use ( &$t_agent, &$t_caps, $wpdb ): array {
	$t_caps = [];
	$r      = YSToolCaller::call( 1, [ 'name' => YSAbilityPolicy::tool_name( $ability ), 'arguments' => $args ] );
	$res    = is_array( $r['result'] ?? null ) ? $r['result'] : [];
	$text   = (string) ( $res['content'][0]['text'] ?? ( $r['error']['message'] ?? '' ) );
	return [
		'error'    => ! empty( $res['isError'] ) || isset( $r['error'] ),
		'data'     => is_array( $res['structuredContent'] ?? null ) ? $res['structuredContent'] : [],
		'text'     => $text,
		'approval' => 1 === preg_match( '/核准單 #(\d+)/u', $text, $m ) ? (int) $m[1] : 0,
		'audit'    => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT message FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d AND ability = %s ORDER BY id DESC LIMIT 1', $t_agent, $ability ) ), // phpcs:ignore WordPress.DB
		'cap'      => $t_caps[0] ?? null,
	];
};
// 送出 → 核准 → 用同樣的參數加核准單號再送一次。
$t_approved = static function ( string $ability, array $args ) use ( $t_call, $t_admin ): array {
	$r = $t_call( $ability, $args );
	if ( $r['approval'] <= 0 ) {
		return $r;
	}
	YSApprovalRepository::approve( $r['approval'], $t_admin, 24 );
	return $t_call( $ability, $args + [ '_ys_approval_id' => $r['approval'] ] );
};

$t_types = [];
foreach ( [ 'wpcode', 'pys_event', 'ysmcp03_147_log' ] as $t_type ) {
	if ( ! post_type_exists( $t_type ) ) {
		register_post_type( $t_type, [ 'public' => false, 'label' => 'ysmcp03 147 ' . $t_type ] );
		$t_types[] = $t_type;
	}
}
register_term_meta( 'category', $t_opt . 'tmeta', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true ] );
register_meta( 'user', $t_opt . 'umeta', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true ] );

try {
	/* ───── 測試資料 ───── */
	$t_new = static function ( array $arr ) use ( &$t_posts, $t_tag, $t_admin ): int {
		$id = wp_insert_post( array_merge( [ 'post_title' => $t_tag . ' ' . wp_generate_password( 6, false ), 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => $t_admin ], $arr ), true );
		if ( is_wp_error( $id ) ) {
			throw new \RuntimeException( '建文章失敗：' . $id->get_error_message() );
		}
		$t_posts[] = (int) $id;
		return (int) $id;
	};
	$t_pub   = $t_new( [ 'post_name' => $t_tag . '-pub' ] );
	$t_pub2  = $t_new( [ 'post_name' => $t_tag . '-pub2' ] );
	$t_draft = $t_new( [ 'post_name' => $t_tag . '-draft', 'post_status' => 'draft' ] );
	$t_blog  = $t_new( [ 'post_name' => $t_tag . '-blog', 'post_type' => 'page' ] );
	$t_link  = YSCachePurger::own_url( (string) get_permalink( $t_pub ) );
	$t_link  = is_string( $t_link ) ? $t_link : '';
	$cat     = wp_insert_term( $t_tag . '-cat', 'category', [ 'slug' => $t_tag . '-cat' ] );
	if ( is_wp_error( $cat ) ) {
		throw new \RuntimeException( '建分類失敗：' . $cat->get_error_message() );
	}
	$t_cat     = (int) $cat['term_id'];
	$t_terms[] = $t_cat;

	// 第三方 ability（只在這個程序註冊）：做的事寫在各自的 callback。
	$t_ns       = 'ysmcp03-147/';
	$t_thirds   = [
		'only-option'  => [ [], static fn() => update_option( $t_opt . 'third', wp_generate_password( 8, false ), false ) ],
		'post-option'  => [
			[],
			static function () use ( $t_pub2, $t_opt ): bool {
				wp_update_post( [ 'ID' => $t_pub2, 'post_content' => 'ysmcp03-147 ' . wp_generate_password( 8, false ) ] );
				return update_option( $t_opt . 'third', wp_generate_password( 8, false ), false );
			},
		],
		'draft-option' => [
			[],
			static function () use ( $t_draft, $t_opt ): bool {
				update_post_meta( $t_draft, $t_opt . 'note', wp_generate_password( 8, false ) );
				return update_option( $t_opt . 'third', wp_generate_password( 8, false ), false );
			},
		],
		'log-option'   => [
			[],
			static function () use ( &$t_posts, $t_tag, $t_opt ): bool {
				$id = wp_insert_post( [ 'post_title' => $t_tag . ' 紀錄', 'post_type' => 'ysmcp03_147_log', 'post_status' => 'publish' ] );
				if ( $id > 0 ) {
					$t_posts[] = (int) $id;
				}
				return update_option( $t_opt . 'third', wp_generate_password( 8, false ), false );
			},
		],
		'post-global'  => [
			[],
			static function () use ( $t_pub2 ): bool {
				wp_update_post( [ 'ID' => $t_pub2, 'post_content' => 'ysmcp03-147 ' . wp_generate_password( 8, false ) ] );
				return update_option( 'theme_mods_ysmcp03-147', [ 'v' => wp_generate_password( 8, false ) ], false );
			},
		],
		'declared'     => [
			[ 'ys_changes_options' => true ],
			static function () use ( $t_pub2, $t_opt ): bool {
				wp_update_post( [ 'ID' => $t_pub2, 'post_content' => 'ysmcp03-147 ' . wp_generate_password( 8, false ) ] );
				return update_option( $t_opt . 'third', wp_generate_password( 8, false ), false );
			},
		],
		'declared-no'  => [ [ 'ys_changes_options' => false ], static fn() => update_option( $t_opt . 'third', wp_generate_password( 8, false ), false ) ],
		'media-option' => [ // 上傳圖片再存進設定（例如標誌、橫幅）。
			[],
			static function () use ( &$t_posts, $t_tag, $t_opt ): bool {
				$id = wp_insert_attachment( [ 'post_title' => $t_tag . ' 附件', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ] );
				if ( $id > 0 ) {
					$t_posts[] = (int) $id;
				}
				return update_option( $t_opt . 'third', (string) $id, false );
			},
		],
		'fails'        => [
			[],
			static function () use ( $t_opt ) {
				update_option( $t_opt . 'third', wp_generate_password( 8, false ), false );
				return new \WP_Error( 'ysmcp03_147_fail', 'ysmcp03-147 故意失敗' );
			},
		],
		'fails-post'   => [
			[],
			static function () use ( $t_pub2, $t_opt ) {
				wp_update_post( [ 'ID' => $t_pub2, 'post_content' => 'ysmcp03-147 ' . wp_generate_password( 8, false ) ] );
				update_option( $t_opt . 'third', wp_generate_password( 8, false ), false );
				return new \WP_Error( 'ysmcp03_147_fail', 'ysmcp03-147 故意失敗' );
			},
		],
		'fails-long'   => [
			[],
			static function () use ( $t_pub2 ) {
				update_post_meta( $t_pub2, 'ysmcp03_147_note', wp_generate_password( 8, false ) );
				return new \WP_Error( 'ysmcp03_147_fail', str_repeat( '長', 600 ) );
			},
		],
		'unsure'       => [ [], static fn() => new \WP_Error( 'ysmcp03_147_uncertain', 'ysmcp03-147 結果待確認' ) ],
	];
	$t_category = wp_get_ability( 'ys-mcp/site-overview' ) ? (string) wp_get_ability( 'ys-mcp/site-overview' )->get_category() : '';
	$t_third_ok = [];
	$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊測試 ability 時模擬 hook 中
	try {
		foreach ( $t_thirds as $t_short => [ $t_meta, $t_exec ] ) {
			$t_ab = wp_register_ability(
				$t_ns . $t_short,
				[
					'label'               => 'ysmcp03 147 ' . $t_short,
					'description'         => 'ysmcp03-147 測試用（只在這個程序註冊）。',
					'category'            => $t_category,
					'input_schema'        => [ 'type' => 'object', 'properties' => [ 'n' => [ 'type' => 'integer' ] ], 'additionalProperties' => false ],
					'execute_callback'    => static function ( $input = null ) use ( $t_exec ) {
						unset( $input );
						$r = $t_exec();
						return is_wp_error( $r ) ? $r : [ 'ok' => (bool) $r ];
					},
					'permission_callback' => static fn() => current_user_can( 'manage_options' ),
					'meta'                => [ 'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ], 'show_in_rest' => false ] + $t_meta,
				]
			);
			if ( $t_ab instanceof \WP_Ability ) {
				$t_third_ok[] = $t_short;
			}
		}
	} finally {
		array_pop( $wp_current_filter );
	}

	$t_made = YSAgentRepository::create( [ 'name' => $t_tag . '-agent', 'user_id' => $t_admin ], $t_admin );
	if ( is_wp_error( $t_made ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $t_made->get_error_message() );
	}
	$t_agent = (int) $t_made[0];
	YSGrantRepository::replace(
		$t_agent,
		array_fill_keys(
			array_merge(
				[ 'ys-mcp/post-create', 'ys-mcp/post-update', 'ys-mcp/post-meta-update', 'ys-mcp/media-upload', 'ys-mcp/media-update', 'ys-mcp/option-update', 'ys-mcp/site-identity-update' ],
				array_map( static fn( string $s ): string => $t_ns . $s, array_keys( $t_thirds ) )
			),
			'auto'
		)
	);
	YSRequestContext::set( YSAgentRepository::find( $t_agent ), '127.0.0.1' );

	/* ───── 1 改內容的工具：順帶寫的設定不算 ───── */
	register_post_meta( 'post', $t_opt . 'note', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true, 'auth_callback' => static fn(): bool => current_user_can( 'manage_options' ) ] ); // 只在這個程序註冊
	$t_media    = 0;
	$t_per_page = static function ( string $ability, array $args ) use ( $t_call, $t_json, $t_ys_cache, &$t_side_on, &$t_side_n ) {
		$t_side_n  = 0;
		$t_side_on = true;
		try {
			$r = $t_call( $ability, $args );
		} finally {
			$t_side_on = false;
		}
		$label = $t_ys_cache ? '/已清快取：YS CACHE（單頁 [1-9]\d* 個網址）/u' : '/已清快取：.*（單頁）/u';
		$ok    = ! $r['error'] && $t_side_n > 0 && is_array( $r['cap'] ) && false === $r['cap']['site'] && [] !== $r['cap']['urls']
			&& 1 === preg_match( $label, $r['audit'] ) && false === mb_strpos( $r['audit'], '整站' ) && false === mb_strpos( $r['audit'], '原因' );
		return [ $ok ? true : $t_json( [ 'text' => mb_substr( $r['text'], 0, 200 ), 'audit' => $r['audit'], 'cap' => $r['cap'], 'side' => $t_side_n ] ), $r ];
	};
	$t_try(
		'[1] post-update 改公開的文章，外掛順帶寫 option：單頁、含那篇的網址，稽核沒有「整站」與「原因」',
		static function () use ( $t_per_page, $t_pub, $t_link ) {
			[ $ok, $r ] = $t_per_page( 'ys-mcp/post-update', [ 'post_id' => $t_pub, 'content' => 'ysmcp03-147 內容' ] );
			return true === $ok && ! in_array( $t_link, $r['cap']['urls'], true ) ? '沒有那篇的網址：' . implode( ' ', $r['cap']['urls'] ) : $ok;
		}
	);
	$t_try( '[1] post-meta-update 只改欄位：單頁', static fn() => $t_per_page( 'ys-mcp/post-meta-update', [ 'post_id' => $t_pub, 'meta' => [ $t_opt . 'note' => 'v1' ] ] )[0] );
	$t_try(
		'[1] media-upload 上傳圖片：單頁',
		static function () use ( $t_per_page, $t_tag, &$t_media, &$t_posts ) {
			$png        = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
			[ $ok, $r ] = $t_per_page( 'ys-mcp/media-upload', [ 'filename' => $t_tag . '.png', 'data' => $png, 'title' => $t_tag . ' 圖' ] );
			$t_media    = (int) ( $r['data']['media_id'] ?? ( $r['data']['id'] ?? 0 ) );
			if ( $t_media > 0 ) {
				$t_posts[] = $t_media;
			}
			return true === $ok && $t_media <= 0 ? '沒有回媒體 ID：' . $r['text'] : $ok;
		}
	);
	if ( $t_media > 0 ) {
		$t_try( '[1] media-update 改標題與替代文字：單頁', static fn() => $t_per_page( 'ys-mcp/media-update', [ 'media_id' => $t_media, 'title' => $t_tag . ' 圖二', 'alt' => 'ysmcp03-147 替代文字' ] )[0] );
	} else {
		$t_check( '[1] media-update 改標題與替代文字：單頁', false, '前一步沒有上傳成功' );
	}
	$t_try(
		'[1] post-create 直接公開：單頁；存成草稿：順帶寫了 option 也不清',
		static function () use ( $t_per_page, $t_call, $t_json, $t_tag, &$t_posts, &$t_side_on, &$t_side_n ) {
			[ $ok, $r ] = $t_per_page( 'ys-mcp/post-create', [ 'title' => $t_tag . ' 新文章', 'content' => 'ysmcp03-147', 'status' => 'publish' ] );
			$t_posts[]  = (int) ( $r['data']['post']['id'] ?? 0 );
			$t_side_n   = 0;
			$t_side_on  = true;
			$d          = $t_call( 'ys-mcp/post-create', [ 'title' => $t_tag . ' 新草稿', 'content' => 'ysmcp03-147' ] );
			$t_side_on  = false;
			$t_posts[]  = (int) ( $d['data']['post']['id'] ?? 0 );
			$n          = $t_side_n;
			return true === $ok && ! $d['error'] && $n > 0 && ( null === $d['cap'] || ( false === $d['cap']['site'] && [] === $d['cap']['urls'] ) ) && false === mb_strpos( $d['audit'], '整站' ) ? true : $t_json( [ $ok, $d, $n ] );
		}
	);

	/* ───── 2 直接改設定的工具：照舊清整站，寫出是哪個設定 ───── */
	$t_whole = static function ( array $r, string $why ) use ( $t_json ) {
		return ! $r['error'] && is_array( $r['cap'] ) && true === $r['cap']['site'] && 1 === preg_match( '/（整站）；原因：有全站性的變更（' . preg_quote( $why, '/' ) . '[）；]/u', $r['audit'] ) ? true : $t_json( [ 'text' => mb_substr( $r['text'], 0, 200 ), 'audit' => $r['audit'], 'cap' => $r['cap'] ] );
	};
	$t_try(
		'[2] option-update 改網站標題（送出、核准、執行）：整站，原因寫 blogname',
		static function () use ( $t_approved, $t_whole, $t_keep ) {
			return $t_whole( $t_approved( 'ys-mcp/option-update', [ 'name' => 'blogname', 'value' => (string) $t_keep['blogname'] . ' ysmcp03-147' ] ), '設定 blogname' );
		}
	);
	$t_try(
		'[2] option-update 改不在清單裡的 option：也清整站，原因寫它的名稱',
		static function () use ( $t_approved, $t_whole, $t_opt ) {
			update_option( $t_opt . 'setting', 'v1', false );
			return $t_whole( $t_approved( 'ys-mcp/option-update', [ 'name' => $t_opt . 'setting', 'value' => 'v2' ] ), '設定 ' . $t_opt . 'setting' );
		}
	);
	$t_try(
		'[2] site-identity-update 改標語：整站，原因寫 blogdescription',
		static function () use ( $t_approved, $t_whole ) {
			return $t_whole( $t_approved( 'ys-mcp/site-identity-update', [ 'tagline' => 'ysmcp03-147 標語 ' . wp_generate_password( 6, false ) ] ), '設定 blogdescription' );
		}
	);

	/* ───── 3 改內容的工具連帶動到全站設定 ───── */
	$t_try(
		'[3] 設成文章頁（page_for_posts）的頁面丟進垃圾桶：整站，原因寫 page_for_posts',
		static function () use ( $t_run, $t_blog, $t_json, $t_reason ) {
			update_option( 'page_for_posts', $t_blog );
			[ , $last, $cap ] = $t_run( static fn() => wp_trash_post( $t_blog ) );
			return is_array( $cap ) && true === $cap['site'] && false !== mb_strpos( $t_reason( $last ), '設定 page_for_posts' ) && 0 === (int) get_option( 'page_for_posts' ) ? true : $t_json( [ $last, $cap, get_option( 'page_for_posts' ) ] );
		}
	);

	/* ───── 4 option 怎麼算（第三方 ability） ───── */
	$t_try(
		'[4] option_scope()：直接改設定的＝all；本外掛其他的＝global；cron-event-run 與第三方＝alone；第三方宣告 ys_changes_options true＝all、false＝global',
		static function () use ( $t_ns, $t_json ) {
			$want = [
				'ys-mcp/option-update' => 'all', 'ys-mcp/site-identity-update' => 'all', 'ys-mcp/post-update' => 'global', 'ys-mcp/media-upload' => 'global',
				'ys-mcp/cron-event-run' => 'alone', $t_ns . 'only-option' => 'alone', $t_ns . 'declared' => 'all', $t_ns . 'declared-no' => 'global',
			];
			$got  = [];
			foreach ( array_keys( $want ) as $name ) {
				$a            = wp_get_ability( $name );
				$got[ $name ] = $a ? YSAbilityPolicy::option_scope( $a ) : '沒註冊';
			}
			return $want === $got ? true : $t_json( $got );
		}
	);
	$t_try(
		'[4] option_scope()：rest-request 看路徑，WordPress 的內容路由＝global；設定路由、外掛的路由、沒有路徑＝alone',
		static function () use ( $t_json ) {
			$want = [
				'/wp/v2/media' => 'global', '/wp/v2/posts/12' => 'global', '//WP/v2/pages' => 'global', '/wp/v2/settings-x' => 'global',
				'/wp/v2/settings' => 'alone', '/wp/v2/settings/' => 'alone', '/wc/v3/settings/general' => 'alone', '/wp/v2x/posts' => 'alone', '/batch/v1' => 'alone', '' => 'alone',
			];
			$a    = wp_get_ability( 'ys-mcp/rest-request' );
			$got  = [ 'x' => $a ? YSAbilityPolicy::option_scope( $a ) : '沒註冊' ];
			foreach ( array_keys( $want ) as $path ) {
				$got[ $path ] = $a ? YSAbilityPolicy::option_scope( $a, [ 'path' => $path ] ) : '沒註冊';
			}
			return [ 'x' => 'alone' ] + $want === $got ? true : $t_json( $got );
		}
	);
	$t_third = static function ( string $short ) use ( $t_call, $t_ns ): array {
		return $t_call( $t_ns . $short, [] );
	};
	if ( count( $t_third_ok ) === count( $t_thirds ) ) {
		$t_try( '[4] 第三方 ability 只改設定：整站，原因寫那個設定', static fn() => $t_whole( $t_third( 'only-option' ), '設定 ' . $t_opt . 'third' ) );
		$t_try(
			'[4] 第三方 ability 改公開的文章又寫設定：單頁',
			static function () use ( $t_third, $t_json, $t_pub2 ) {
				$r = $t_third( 'post-option' );
				return ! $r['error'] && true === ( $r['data']['ok'] ?? null ) && is_array( $r['cap'] ) && false === $r['cap']['site'] && in_array( $t_pub2, $r['cap']['ids'], true ) && false === mb_strpos( $r['audit'], '整站' ) ? true : $t_json( $r );
			}
		);
		$t_try( '[4] 第三方 ability 只改草稿的欄位又寫設定：沒有改到公開的內容，整站', static fn() => $t_whole( $t_third( 'draft-option' ), '設定 ' . $t_opt . 'third' ) );
		$t_try( '[4] 第三方 ability 上傳圖片又存進設定：整站', static fn() => $t_whole( $t_third( 'media-option' ), '設定 ' . $t_opt . 'third' ) );
		$t_try(
			'[4] 第三方 ability 宣告 ys_changes_options=false，只寫設定：不清',
			static function () use ( $t_third, $t_json ) {
				$r = $t_third( 'declared-no' );
				return ! $r['error'] && true === ( $r['data']['ok'] ?? null ) && null === $r['cap'] && '' === $r['audit'] ? true : $t_json( $r );
			}
		);
		$t_try( '[4] 第三方 ability 寫自己的紀錄類型（不公開）又寫設定：當成只改設定，整站', static fn() => $t_whole( $t_third( 'log-option' ), '設定 ' . $t_opt . 'third' ) );
		$t_try( '[4] 第三方 ability 改文章又動到每一頁都會用到的設定：整站', static fn() => $t_whole( $t_third( 'post-global' ), '設定 theme_mods_ysmcp03-147' ) );
		$t_try( '[4] 第三方 ability 宣告 ys_changes_options，改文章又寫設定：整站', static fn() => $t_whole( $t_third( 'declared' ), '設定 ' . $t_opt . 'third' ) );
		$t_try(
			'[4] 第三方 ability 寫了設定但回報失敗：不清',
			static function () use ( $t_third, $t_json ) {
				$r = $t_third( 'fails' );
				return $r['error'] && null === $r['cap'] && 'ysmcp03-147 故意失敗' === $r['audit'] ? true : $t_json( $r );
			}
		);
		$t_try(
			'[4] 第三方 ability 改了公開的文章才回報失敗：照樣清那一頁，稽核寫錯誤與清了什麼，回給 AI 的訊息不變',
			static function () use ( $t_third, $t_json, $t_pub2 ) {
				$r = $t_third( 'fails-post' );
				return $r['error'] && is_array( $r['cap'] ) && false === $r['cap']['site'] && in_array( $t_pub2, $r['cap']['ids'], true )
					&& 1 === preg_match( '/^ysmcp03-147 故意失敗（已清快取：.*（單頁.*））$/u', $r['audit'] ) && false === mb_strpos( $r['audit'], '整站' ) && false === mb_strpos( $r['text'], '已清快取' ) ? true : $t_json( $r );
			}
		);
		$t_try(
			'[4] 錯誤訊息太長：截短訊息，清了哪些快取還是寫得完整（稽核最多 500 字）',
			static function () use ( $t_third, $t_json ) {
				$r = $t_third( 'fails-long' );
				return $r['error'] && is_array( $r['cap'] ) && mb_strlen( $r['audit'] ) <= 500 && 1 === preg_match( '/長（已清快取：.*（單頁.*））$/u', $r['audit'] ) ? true : $t_json( [ mb_strlen( $r['audit'] ), mb_substr( $r['audit'], -80 ), $r['cap'] ] );
			}
		);
		$t_try(
			'[4] 回「結果待確認」又什麼都沒記到：不知道寫了什麼，清整站',
			static function () use ( $t_third, $t_json ) {
				$r = $t_third( 'unsure' );
				return $r['error'] && is_array( $r['cap'] ) && true === $r['cap']['site'] && false !== mb_strpos( $r['audit'], '結果待確認的寫入' ) ? true : $t_json( $r );
			}
		);
	} else {
		$t_check( '[4] 第三方 ability 註冊', false, $t_json( $t_third_ok ) );
	}
	$t_try(
		'[4] begin() 沒給參數（舊的呼叫方式）：每個 option 都算',
		static function () use ( $t_run, $t_pub, $t_opt, $t_json, $t_reason ) {
			[ , $last, $cap ] = $t_run(
				static function () use ( $t_pub, $t_opt ): void {
					update_post_meta( $t_pub, $t_opt . 'note', wp_generate_password( 8, false ) );
					update_option( $t_opt . 'third', wp_generate_password( 8, false ), false );
				},
				''
			);
			return is_array( $cap ) && true === $cap['site'] && false !== mb_strpos( $t_reason( $last ), $t_opt . 'third' ) ? true : $t_json( [ $last, $cap ] );
		}
	);

	/* ───── 5 每一頁都會用到的設定（ys_mcp_global_options） ───── */
	$t_with = static function ( callable $filter, string $option ) use ( $t_run, $t_pub, $t_opt ): array {
		add_filter( 'ys_mcp_global_options', $filter );
		try {
			return $t_run(
				static function () use ( $option, $t_pub, $t_opt ): void {
					update_post_meta( $t_pub, $t_opt . 'note', wp_generate_password( 8, false ) );
					update_option( $option, wp_generate_password( 8, false ), false );
				}
			);
		} finally {
			remove_filter( 'ys_mcp_global_options', $filter );
		}
	};
	$t_try(
		'[5] 加名稱、加開頭（結尾 *）、只放 *：都會讓那個 option 清整站；別的名稱、不是字串的值不影響',
		static function () use ( $t_with, $t_opt, $t_json ) {
			$name  = $t_opt . 'five';
			$sites = [
				'沒加'     => $t_with( static fn( $l ) => $l, $name )[2]['site'] ?? null,
				'名稱'     => $t_with( static fn( $l ) => array_merge( $l, [ $name ] ), $name )[2]['site'] ?? null,
				'開頭'     => $t_with( static fn( $l ) => array_merge( $l, [ $t_opt . 'fi*' ] ), $name )[2]['site'] ?? null,
				'星號'     => $t_with( static fn() => [ '*' ], $name )[2]['site'] ?? null,
				'別的名稱' => $t_with( static fn( $l ) => array_merge( $l, [ $t_opt . 'other', $t_opt . 'ot*' ] ), $name )[2]['site'] ?? null,
				'不是字串' => $t_with( static fn( $l ) => array_merge( $l, [ null, 5, [ 'x' ], '' ] ), $name )[2]['site'] ?? null,
				'清空'     => $t_with( static fn() => [], 'theme_mods_ysmcp03-147' )[2]['site'] ?? null,
			];
			return [ false, true, true, true, false, false, false ] === array_values( $sites ) ? true : $t_json( $sites );
		}
	);
	$t_try(
		'[5] 暫存、排程、YS MCP 自己的紀錄：直接改設定的工具也不算',
		static function () use ( $t_run, $t_opt, $t_json ) {
			[ , , $cap ] = $t_run(
				static function () use ( $t_opt ): void {
					set_transient( $t_opt . 'transient', wp_generate_password( 8, false ), 60 );
					update_option( 'ys_mcp_ysmcp03_147', wp_generate_password( 8, false ), false );
				},
				'all'
			);
			delete_transient( $t_opt . 'transient' );
			delete_option( 'ys_mcp_ysmcp03_147' );
			return null === $cap ? true : $t_json( $cap );
		}
	);
	$t_try(
		'[5] 清單裡有網站名稱、首頁、固定網址、佈景主題、小工具、日期格式、YS CART 頁面與商品目錄版本',
		static function () use ( $t_json ) {
			YSCachePurger::begin( 'global' );
			YSCachePurger::end( false ); // 重算清單（不受前面 filter 影響）。
			$miss = [];
			foreach ( [ 'blogname', 'show_on_front', 'page_on_front', 'permalink_structure', 'stylesheet', 'theme_mods_x', 'sidebars_widgets', 'widget_text', 'date_format', 'ys_ec_page_cart', 'woocommerce_cart_page_id', 'ys_ec_product_sitemap_generation' ] as $o ) {
				if ( ! YSCachePurger::is_global_option( $o ) ) {
					$miss[] = $o;
				}
			}
			$extra = array_values( array_filter( [ 'ysmcp03_147_counter', 'elementor_log', 'wpseo_titles', 'action_scheduler_lock_async-request-runner', 'active_plugins', 'theme_mod', 'my_widget_text' ], [ YSCachePurger::class, 'is_global_option' ] ) );
			return [] === $miss && [] === $extra ? true : $t_json( [ '少' => $miss, '多' => $extra ] );
		}
	);

	/* ───── 6 清整站的原因 ───── */
	$t_try(
		'[6] 改了 5 個設定：寫前 3 個與總數；名稱太長截到 64 字',
		static function () use ( $t_run, $t_opt, $t_json, $t_reason ) {
			$names            = array_map( static fn( int $i ): string => $t_opt . 'many' . $i, range( 1, 5 ) );
			[ , $last ]       = $t_run(
				static function () use ( $names ): void {
					foreach ( $names as $n ) {
						update_option( $n, wp_generate_password( 8, false ), false );
					}
				},
				'all'
			);
			$long             = $t_opt . str_repeat( 'x', 90 );
			[ , $last2 ]      = $t_run( static fn() => update_option( $long, wp_generate_password( 8, false ), false ), 'all' );
			delete_option( $long );
			$ok = '有全站性的變更（設定 ' . implode( '、', array_slice( $names, 0, 3 ) ) . ' 等 5 個）' === $t_reason( $last )
				&& '有全站性的變更（設定 ' . mb_substr( $long, 0, 63 ) . '…）' === $t_reason( $last2 );
			return $ok ? true : $t_json( [ $last, $last2 ] );
		}
	);
	$t_try(
		'[6] 改設定時別的外掛跟著改版面文章：設定名稱寫在最前面、版面類型寫在後面；只改版面文章：寫共用版面',
		static function () use ( $t_run, $t_new, $t_opt, $t_json, $t_reason ) {
			$block = $t_new( [ 'post_type' => 'wp_block' ] );
			$touch = static fn() => wp_update_post( [ 'ID' => $block, 'post_content' => 'ysmcp03-147 ' . wp_generate_password( 8, false ) ] );
			$with  = static function () use ( $touch ): void {
				$touch();
			};
			add_action( 'update_option_' . $t_opt . 'title', $with );
			update_option( $t_opt . 'title', 'v1', false );
			[ , $a, $ca ] = $t_run( static fn() => update_option( $t_opt . 'title', 'v2 ' . wp_generate_password( 8, false ), false ), 'all' );
			remove_action( 'update_option_' . $t_opt . 'title', $with );
			[ , $b, $cb ] = $t_run( $touch );
			$ok = is_array( $ca ) && $ca['site'] && '有全站性的變更（設定 ' . $t_opt . 'title；共用版面 wp_block）' === $t_reason( $a )
				&& is_array( $cb ) && $cb['site'] && '改到每一頁都有的共用版面（wp_block）' === $t_reason( $b );
			return $ok ? true : $t_json( [ $a, $b ] );
		}
	);
	$t_try(
		'[6] 別的外掛接在改設定的 hook 裡寫了 4 個自己的設定：真正改的那個排第一，不會被截掉；結束後順序的 hook 也拿掉',
		static function () use ( $t_run, $t_opt, $t_json, $t_reason ) {
			$with = static function () use ( $t_opt ): void {
				foreach ( [ 'a', 'b', 'c', 'd' ] as $n ) {
					update_option( $t_opt . 'extra_' . $n, wp_generate_password( 8, false ), false );
				}
			};
			update_option( $t_opt . 'title', 'v1 ' . wp_generate_password( 8, false ), false );
			add_action( 'update_option_' . $t_opt . 'title', $with );
			[ , $a, $cap ] = $t_run( static fn() => update_option( $t_opt . 'title', 'v2 ' . wp_generate_password( 8, false ), false ), 'all' );
			remove_action( 'update_option_' . $t_opt . 'title', $with );
			$want = '有全站性的變更（設定 ' . $t_opt . 'title、' . $t_opt . 'extra_a、' . $t_opt . 'extra_b 等 5 個）';
			$left = array_filter( [ 'update_option', 'add_option', 'delete_option' ], static fn( string $h ): bool => false !== has_action( $h, [ YSCachePurger::class, 'on_option_start' ] ) );
			return is_array( $cap ) && $cap['site'] && $want === $t_reason( $a ) && [] === $left ? true : $t_json( [ $want, $a, $left ] );
		}
	);
	$t_try(
		'[6] 選單、分類項目：原因寫「選單」「分類項目 category」，選單不寫成分類',
		static function () use ( $t_run, $t_tag, $t_json, $t_reason, &$t_menus, &$t_terms ) {
			[ $menu, $a, $ca ] = $t_run( static fn() => wp_create_nav_menu( $t_tag . ' 選單' ) );
			if ( is_int( $menu ) ) {
				$t_menus[] = $menu;
			}
			[ $term, $b, $cb ] = $t_run( static fn() => wp_insert_term( $t_tag . '-cat2', 'category', [ 'slug' => $t_tag . '-cat2' ] ) );
			if ( is_array( $term ) ) {
				$t_terms[] = (int) $term['term_id'];
			}
			$ok = is_array( $ca ) && $ca['site'] && false !== mb_strpos( $t_reason( $a ), '選單' ) && false === mb_strpos( $t_reason( $a ), '分類項目' )
				&& is_array( $cb ) && $cb['site'] && false !== mb_strpos( $t_reason( $b ), '分類項目 category' );
			return $ok ? true : $t_json( [ $a, $b ] );
		}
	);
	$t_try(
		'[6] 換佈景主題、外觀自訂、外掛啟用／停用／更新：整站，各自寫出原因（只叫我們的 callback，不動站上設定）',
		static function () use ( $t_run, $t_json, $t_reason ) {
			$bad = [];
			foreach ( [ 'switch_theme' => '佈景主題', 'customize_save_after' => '外觀自訂', 'activated_plugin' => '啟用外掛', 'deactivated_plugin' => '停用外掛', 'upgrader_process_complete' => '更新外掛或佈景主題' ] as $hook => $why ) {
				[ $on, $last, $cap ] = $t_run(
					static function () use ( $hook ): bool {
						global $wp_filter;
						$cb = [ YSCachePurger::class, 'on_site_hook' ];
						if ( 99 !== has_action( $hook, $cb ) ) {
							return false;
						}
						$all  = $wp_filter[ $hook ];
						$only = new \WP_Hook();
						$only->add_filter( $hook, $cb, 99, 3 );
						$wp_filter[ $hook ] = $only; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在這一次 do_action 期間，馬上放回去
						try {
							do_action( $hook, 'ysmcp03-147', 'ysmcp03-147', [] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
						} finally {
							$wp_filter[ $hook ] = $all; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
						}
						return true;
					}
				);
				if ( true !== $on || ! is_array( $cap ) || ! $cap['site'] || '有全站性的變更（' . $why . '）' !== $t_reason( $last ) ) {
					$bad[ $hook ] = [ $on, $last, $cap ];
				}
			}
			return [] === $bad ? true : $t_json( $bad );
		}
	);
	$t_try(
		'[6] 結束後 hook 都拿掉；下一次只改文章時是單頁、沒有上一次的原因；沒有在記錄時的整站用概括的說法',
		static function () use ( $t_run, $t_pub, $t_opt, $t_json, $t_reason ) {
			$t_run( static fn() => update_option( $t_opt . 'third', wp_generate_password( 8, false ), false ), 'all' );
			$left = array_filter( [ 'updated_option', 'switch_theme', 'activated_plugin', 'customize_save_after', 'save_post' ], static fn( string $h ): bool => false !== has_action( $h, [ YSCachePurger::class, 'on_site_hook' ] ) || false !== has_action( $h, [ YSCachePurger::class, 'on_option' ] ) || false !== has_action( $h, [ YSCachePurger::class, 'on_post' ] ) );
			[ , $last, $cap ] = $t_run( static fn() => update_post_meta( $t_pub, $t_opt . 'note', wp_generate_password( 8, false ) ) );
			$plain            = YSCachePurger::report( [], true );
			return [] === $left && is_array( $cap ) && false === $cap['site'] && '' === $t_reason( $last ) && '有全站性的變更（設定、選單、分類、主題或版面）' === (string) $plain['reason'] ? true : $t_json( [ $left, $last, $cap, $plain ] );
		}
	);

	/* ───── 7 共用版面：wpcode、pys_event ───── */
	foreach ( [ 'wpcode', 'pys_event' ] as $t_type ) {
		$t_try(
			"[7] {$t_type}：改到就清整站，原因寫出類型",
			static function () use ( $t_type, $t_run, $t_new, $t_json, $t_reason ) {
				$id               = 0;
				[ , $last, $cap ] = $t_run(
					static function () use ( $t_new, $t_type, &$id ): int {
						$id = $t_new( [ 'post_type' => $t_type ] );
						return $id;
					}
				);
				[ , $last2, $cap2 ] = $t_run( static fn() => update_post_meta( $id, 'ysmcp03_147_note', wp_generate_password( 8, false ) ) );
				$why                = '改到每一頁都有的共用版面（' . $t_type . '）';
				return is_array( $cap ) && $cap['site'] && $why === $t_reason( $last ) && is_array( $cap2 ) && $cap2['site'] && $why === $t_reason( $last2 ) ? true : $t_json( [ $last, $cap, $last2, $cap2 ] );
			}
		);
	}

	/* ───── 8 hook 看不到的寫入 ───── */
	$t_try(
		'[8] on_url()：本站網址逐頁清、別站與空字串不收；同時有順帶寫的 option 也還是單頁',
		static function () use ( $t_run, $t_opt, $t_json ) {
			$own         = home_url( '/ysmcp03-147-page/' );
			[ , , $cap ] = $t_run(
				static function () use ( $own, $t_opt ): void {
					YSCachePurger::on_url( $own );
					YSCachePurger::on_url( 'https://example.org/ysmcp03-147/' );
					YSCachePurger::on_url( '' );
					update_option( $t_opt . 'third', wp_generate_password( 8, false ), false );
				},
				'alone'
			);
			return is_array( $cap ) && false === $cap['site'] && in_array( YSCachePurger::own_url( $own ), $cap['urls'], true ) && [] === array_filter( $cap['urls'], static fn( string $u ): bool => false !== strpos( $u, 'example.org' ) ) ? true : $t_json( $cap );
		}
	);
	$t_provider = new class() implements YSFieldProvider {
		/** {@inheritDoc} */
		public function id(): string {
			return 'ysmcp03-147';
		}
		/** {@inheritDoc} */
		public function supports( string $object_type, string $subtype ): bool {
			return 'option' === $object_type && 'ysmcp03-147' === $subtype;
		}
		/** {@inheritDoc} */
		public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
			unset( $object_id );
			return $this->supports( $object_type, $subtype ) ? [ [ 'name' => 'color', 'provider' => 'ysmcp03-147', 'label' => 'color', 'type' => 'text', 'writable' => true, 'storage' => [ 'kind' => 'option', 'key' => 'ysmcp03_147_page' ] ] ] : [];
		}
		/** {@inheritDoc} */
		public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
			unset( $object_type, $subtype, $object_id, $names, $opts );
			return [ 'color' => (string) get_option( 'ysmcp03_147_page', '' ) ];
		}
		/** {@inheritDoc} */
		public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
			unset( $object_type, $subtype, $object_id, $ctx );
			return [ 'prepared' => $values, 'errors' => [], 'warnings' => [], 'after' => $values ];
		}
		/** {@inheritDoc} */
		public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
			unset( $object_type, $subtype, $object_id );
			update_option( 'ysmcp03_147_page', (string) ( $prepared['color'] ?? '' ), false );
			return true;
		}
	};
	$t_fields = static function ( string $type, string $subtype, int $id, array $values ) use ( $t_run ): array {
		$p = YSFieldRegistry::prepare( $type, $subtype, $id, $values );
		return $t_run( static fn() => YSFieldRegistry::commit( $type, $subtype, $id, $p ) );
	};
	$t_try(
		'[8] 欄位層：分類欄位、使用者欄位、設定頁欄位＝整站，原因各自寫出',
		static function () use ( $t_fields, $t_provider, $t_cat, $t_admin, $t_opt, $t_json, $t_reason ) {
			$add = static function ( $list ) use ( $t_provider ) {
				$list[] = $t_provider;
				return $list;
			};
			add_filter( 'ys_mcp_field_providers', $add );
			try {
				$got = [
					'分類欄位'   => $t_fields( 'term', 'category', $t_cat, [ $t_opt . 'tmeta' => 'ysmcp03-147 ' . wp_generate_password( 6, false ) ] ),
					'使用者欄位' => $t_fields( 'user', '', $t_admin, [ $t_opt . 'umeta' => 'ysmcp03-147 ' . wp_generate_password( 6, false ) ] ),
					'設定頁欄位' => $t_fields( 'option', 'ysmcp03-147', 0, [ 'color' => wp_generate_password( 6, false ) ] ),
				];
			} finally {
				remove_filter( 'ys_mcp_field_providers', $add );
			}
			$bad = array_filter( $got, static fn( array $r, string $why ): bool => true !== $r[0] || ! is_array( $r[2] ) || ! $r[2]['site'] || false === mb_strpos( $t_reason( $r[1] ), $why ), ARRAY_FILTER_USE_BOTH );
			return [] === $bad ? true : $t_json( $bad );
		}
	);
	$t_try(
		'[8] TranslatePress 譯文：用到這段文字的文章逐頁清；查不到用在哪篇（選單、頁尾）清整站',
		static function () use ( $t_run, $t_pub, $t_pub2, $t_json, $t_reason ) {
			$mark = new \ReflectionMethod( YSMultilingualWriter::class, 'mark_pages' );
			$mark->setAccessible( true );
			[ , , $cap ]       = $t_run( static fn() => $mark->invoke( null, [ $t_pub, $t_pub2, $t_pub ], 'ysmcp03-147 內文裡的字' ) );
			[ , $last, $cap2 ] = $t_run( static fn() => $mark->invoke( null, [], 'ysmcp03-147 頁尾的字' ) );
			$ids               = is_array( $cap ) ? $cap['ids'] : [];
			sort( $ids );
			$want = [ $t_pub, $t_pub2 ];
			sort( $want );
			return $want === $ids && false === $cap['site'] && is_array( $cap2 ) && $cap2['site'] && false !== mb_strpos( $t_reason( $last ), '譯文' ) ? true : $t_json( [ $cap, $last, $cap2 ] );
		}
	);
	$t_try(
		'[8] TranslatePress 譯文：文章裡用到、同時也是選單上的字（傳統選單、區塊導覽、導覽裡的頁面清單）：整站',
		static function () use ( $t_run, $t_new, $t_pub, $t_tag, $t_json, $t_reason, &$t_menus ) {
			$menu = wp_create_nav_menu( $t_tag . ' 譯文選單' );
			if ( is_wp_error( $menu ) ) {
				return $menu->get_error_message();
			}
			$t_menus[] = (int) $menu;
			wp_update_nav_menu_item( (int) $menu, 0, [ 'menu-item-title' => $t_tag . ' 關於 &amp; 聯絡', 'menu-item-url' => home_url( '/' ), 'menu-item-type' => 'custom', 'menu-item-status' => 'publish' ] );
			$page = $t_tag . ' 頁面清單的字';
			$t_new( [ 'post_type' => 'page', 'post_title' => $page ] );
			$t_new( [ 'post_type' => 'wp_navigation', 'post_content' => wp_slash( '<!-- wp:navigation-link {"label":"' . $t_tag . ' 導覽 \u0026 \u003cstrong\u003e字\u003c/strong\u003e","url":"/"} /--><!-- wp:page-list /-->' ) ] );
			$mark = new \ReflectionMethod( YSMultilingualWriter::class, 'mark_pages' );
			$mark->setAccessible( true );
			$labels = new \ReflectionProperty( YSMultilingualWriter::class, 'menu_labels' );
			$labels->setAccessible( true );
			$labels->setValue( null, null );
			$got = [];
			foreach ( [ $t_tag . ' 關於 &amp; 聯絡', $t_tag . ' 關於 & 聯絡', $t_tag . ' 導覽 &amp; 字', $page, $t_tag . ' 關於' ] as $text ) {
				[ , $last, $cap ] = $t_run( static fn() => $mark->invoke( null, [ $t_pub ], $text ) );
				$got[ $text ]     = is_array( $cap ) ? ( $cap['site'] ? $t_reason( $last ) : '單頁' ) : '沒清';
			}
			$labels->setValue( null, null );
			$site = '有全站性的變更（譯文）';
			return [ $site, $site, $site, $site, '單頁' ] === array_values( $got ) ? true : $t_json( $got );
		}
	);
	$t_try(
		'[8] on_plugin_table()（JetEngine 內容類型）：整站、原因寫出；站上的 YS CACHE 自己會偵測時不清',
		static function () use ( $t_run, $t_watch, $t_json, $t_reason ) {
			[ , $last, $cap ] = $t_run( static fn() => YSCachePurger::on_plugin_table( 'JetEngine 內容類型 ysmcp03' ) );
			$ok               = $t_watch ? null === $cap : is_array( $cap ) && $cap['site'] && '有全站性的變更（JetEngine 內容類型 ysmcp03）' === $t_reason( $last );
			return $ok ? true : $t_json( [ $t_watch, $last, $cap ] );
		}
	);
	$t_try(
		'[8] JetEngine 關聯：文章清它的頁面，分類詞與使用者清彙整頁，兩邊都沒有自己的頁面時清整站',
		static function () use ( $t_run, $t_pub, $t_pub2, $t_cat, $t_admin, $t_json, $t_reason ) {
			$mark = new \ReflectionMethod( YSJetRelationTools::class, 'mark_pages' );
			$mark->setAccessible( true );
			$do = static function ( string $parent, array $parents, string $child, array $children ) use ( $t_run, $mark ): array {
				$relation = new class( $parent, $child ) {
					/** 兩邊的類型。 */
					private array $sides;
					public function __construct( string $parent, string $child ) {
						$this->sides = [ 'parent_object' => $parent, 'child_object' => $child ];
					}
					public function get_args( string $key ): string {
						return $this->sides[ $key ] ?? '';
					}
				};
				return $t_run( static fn() => $mark->invoke( null, $relation, [ 'parents' => $parents, 'children' => $children ] ) );
			};
			[ , , $a ]      = $do( 'posts::post', [ $t_pub ], 'posts::post', [ $t_pub2 ] );
			[ , , $b ]      = $do( 'terms::category', [ $t_cat ], 'posts::post', [ $t_pub ] );
			[ , , $c ]      = $do( 'mix::users', [ $t_admin ], 'cct::ysmcp03', [ 1 ] );
			[ , $why, $d ]  = $do( 'cct::ysmcp03', [ 1 ], 'cct::ysmcp03x', [ 2 ] );
			$term           = YSCachePurger::own_url( (string) get_term_link( $t_cat, 'category' ) );
			$author         = YSCachePurger::own_url( get_author_posts_url( $t_admin ) );
			$ok             = is_array( $a ) && ! $a['site'] && [] === array_diff( [ $t_pub, $t_pub2 ], $a['ids'] )
				&& is_array( $b ) && ! $b['site'] && [ $t_pub ] === $b['ids'] && in_array( $term, $b['urls'], true )
				&& is_array( $c ) && ! $c['site'] && [ $author ] === $c['urls']
				&& is_array( $d ) && $d['site'] && '有全站性的變更（JetEngine 關聯）' === $t_reason( $why );
			return $ok ? true : $t_json( [ $a, $b, $c, $d, $why, $term, $author ] );
		}
	);
	$t_try(
		'[8] track() 背景寫入：改了公開的文章就清那一頁；已經在記錄中只由外層清一次；中途丟例外也清、例外照丟；站上的 YS CACHE 自己會清時不重複清',
		static function () use ( $t_pub, $t_opt, $t_watch, &$t_caps, $t_json ) {
			$touch  = static fn() => update_post_meta( $t_pub, $t_opt . 'note', wp_generate_password( 8, false ) );
			$t_caps = [];
			$out    = YSCachePurger::track(
				static function () use ( $touch ): string {
					$touch();
					return 'ok';
				}
			);
			$a      = $t_caps;
			$t_caps = [];
			YSCachePurger::begin( 'global' );
			YSCachePurger::track( $touch );
			$inner = $t_caps;
			YSCachePurger::end( true );
			$b      = $t_caps;
			$t_caps = [];
			$thrown = '';
			try {
				YSCachePurger::track(
					static function () use ( $touch ): void {
						$touch();
						throw new \RuntimeException( 'ysmcp03-147' );
					}
				);
			} catch ( \RuntimeException $e ) {
				$thrown = $e->getMessage();
			}
			$c   = $t_caps;
			$one = static fn( array $caps ): bool => 1 === count( $caps ) && false === $caps[0]['site'] && [ $t_pub ] === $caps[0]['ids'];
			$ok  = 'ok' === $out && 'ysmcp03-147' === $thrown && [] === $inner && $one( $b ) && ( $t_watch ? [] === $a && [] === $c : $one( $a ) && $one( $c ) );
			return $ok ? true : $t_json( [ $t_watch, $out, $thrown, $a, $inner, $b, $c ] );
		}
	);
	if ( function_exists( 'wc_get_product' ) && class_exists( '\WC_Product_Simple' ) ) {
		$t_try(
			'[8] 匯入商品的圖片工作（背景）掛好圖片：清那個商品頁；站上的 YS CACHE 自己會清時不重複清',
			static function () use ( $t_tag, $t_watch, &$t_posts, &$t_caps, $t_json ) {
				$url       = 'https://example.com/ysmcp03-147/a.png'; // 下載過的（附件記著來源網址），不會真的連出去。
				$image     = (int) wp_insert_attachment( [ 'post_title' => $t_tag . ' 商品圖', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], 'ysmcp03-147.png' );
				$t_posts[] = $image;
				update_post_meta( $image, YSImportImageFetcher::META_HASH, YSImportImageFetcher::hash( $url ) );
				$product = new \WC_Product_Simple();
				$product->set_name( $t_tag . ' WC 商品' );
				$product->set_status( 'publish' );
				$product->set_regular_price( '10' );
				$id        = (int) $product->save();
				$t_posts[] = $id;
				$job       = YSImportJobs::create( YSImportJobs::TYPE_IMAGES, [] );
				update_post_meta( $id, YSImportImageJob::META_PLAN, YSImportImageJob::plan( $job, [ [ 'url' => $url ] ], false ) );
				YSImportJobs::add_image_ids( $job, [ $id ] );
				$t_caps = [];
				$more   = YSImportImageJob::handle( $job, $id, 1 );
				$caps   = $t_caps;
				$plan   = YSImportImageJob::read_plan( $id );
				YSImportJobs::delete( $job );
				$ok = false === $more && 'done' === ( $plan['status'] ?? '' ) && $image === (int) get_post_thumbnail_id( $id )
					&& ( $t_watch ? [] === $caps : 1 === count( $caps ) && false === $caps[0]['site'] && in_array( $id, $caps[0]['ids'], true ) );
				return $ok ? true : $t_json( [ $t_watch, $more, $plan, $caps, $image, get_post_thumbnail_id( $id ) ] );
			}
		);
	} else {
		$t_skipped( '[8] 匯入商品的圖片工作', '站上沒有 WooCommerce' );
	}
	if ( wp_get_ability( 'ys-mcp/rankmath-social-update' ) ) {
		foreach ( [ '分類項目 SEO' => [ 'taxonomy' => 'category', 'term_id' => $t_cat ], '作者頁 SEO' => [ 'user_id' => $t_admin ] ] as $t_why => $t_target ) {
			$t_had = isset( $t_target['user_id'] ) ? get_user_meta( $t_admin, 'rank_math_facebook_title', true ) : '';
			$t_try(
				"[8] Rank Math 社群設定改「{$t_why}」：整站，原因寫出",
				static function () use ( $t_run, $t_target, $t_why, $t_json, $t_reason ) {
					$now = YSRankMathSocialTools::get( $t_target );
					if ( is_wp_error( $now ) ) {
						return $now->get_error_message();
					}
					[ $out, $last, $cap ] = $t_run( static fn() => YSRankMathSocialTools::update( $t_target + [ 'expected_hash' => (string) ( $now['hash'] ?? '' ), 'facebook_title' => 'ysmcp03-147 ' . wp_generate_password( 6, false ) ] ) );
					if ( is_wp_error( $out ) && 0 === strpos( (string) $out->get_error_code(), 'ys_mcp_rm_author' ) ) {
						return true; // 站上關掉作者彙整，工具本來就不讓改。
					}
					return ! is_wp_error( $out ) && is_array( $cap ) && $cap['site'] && false !== mb_strpos( $t_reason( $last ), $t_why ) ? true : $t_json( [ is_wp_error( $out ) ? $out->get_error_message() : $out, $last, $cap ] );
				}
			);
			if ( isset( $t_target['user_id'] ) ) {
				'' === (string) $t_had ? delete_user_meta( $t_admin, 'rank_math_facebook_title' ) : update_user_meta( $t_admin, 'rank_math_facebook_title', wp_slash( $t_had ) );
			}
		}
	} else {
		$t_skipped( '[8] Rank Math 分類與作者的社群設定', '站上沒有 Rank Math' );
	}

	$t_try(
		'[8] settle_option()：這次寫入自己帶出來的設定不再算；別的設定與沒叫它的時候照算',
		static function () use ( $t_run, $t_json, $t_reason ) {
			$gen  = 'ys_ec_product_sitemap_generation';
			$keep = get_option( $gen, null );
			$bump = static fn() => update_option( $gen, 'ysmcp03-147-' . wp_generate_password( 8, false ), false );
			[ , $a, $ca ] = $t_run( $bump );
			[ , $b, $cb ] = $t_run(
				static function () use ( $bump, $gen ): void {
					$bump();
					YSCachePurger::settle_option( $gen );
				}
			);
			[ , $c, $cc ] = $t_run(
				static function () use ( $bump, $gen ): void {
					$bump();
					update_option( 'theme_mods_ysmcp03-147', [ 'v' => wp_generate_password( 8, false ) ], false );
					YSCachePurger::settle_option( $gen );
				}
			);
			null === $keep ? delete_option( $gen ) : update_option( $gen, $keep, false );
			$ok = is_array( $ca ) && $ca['site'] && '有全站性的變更（設定 ' . $gen . '）' === $t_reason( $a ) && null === $cb
				&& is_array( $cc ) && $cc['site'] && '有全站性的變更（設定 theme_mods_ysmcp03-147）' === $t_reason( $c );
			return $ok ? true : $t_json( [ $a, $b, $c ] );
		}
	);
	$t_try(
		'[8] on_url() 帶查詢字串或錨點：清同一個路徑、不帶查詢字串的那一頁',
		static function () use ( $t_run, $t_json ) {
			[ , , $cap ] = $t_run(
				static function (): void {
					YSCachePurger::on_url( home_url( '/ysmcp03-147-a/?product=x' ) );
					YSCachePurger::on_url( home_url( '/ysmcp03-147-b/#c' ) );
				}
			);
			return is_array( $cap ) && ! $cap['site'] && [ home_url( '/ysmcp03-147-a/' ), home_url( '/ysmcp03-147-b/' ) ] === $cap['urls'] ? true : $t_json( $cap );
		}
	);

	/* ───── 9 YS CART 真的工具 ───── */
	if ( ! class_exists( YSCartEnv::class ) || ! YSCartEnv::available() ) {
		$t_skipped( '[9] YS CART 商品與品牌', '站上沒有 YS CART' );
	} else {
		$t_shop = static function ( callable $fn ) use ( $t_run ): array {
			[ $out, $last, $cap ] = $t_run( $fn );
			return [ 'err' => is_wp_error( $out ) ? $out->get_error_code() . '：' . $out->get_error_message() : '', 'out' => $out, 'reason' => (string) ( $last['reason'] ?? '' ), 'cap' => $cap ];
		};
		$t_item = 0;
		$t_url  = '';
		$t_try(
			'[9] product-create（一律草稿）：不清',
			static function () use ( $t_shop, $t_tag, $t_json, &$t_item, &$t_goods ) {
				$r      = $t_shop( static fn() => YSCartProductTools::create( [ 'title' => $t_tag . ' 商品', 'type' => 'simple', 'price' => 100, 'stock_qty' => 5 ] ) );
				$t_item = (int) ( is_array( $r['out'] ) ? ( $r['out']['product_id'] ?? ( $r['out']['id'] ?? 0 ) ) : 0 );
				if ( $t_item > 0 ) {
					$t_goods[] = $t_item;
				}
				return '' === $r['err'] && $t_item > 0 && null === $r['cap'] ? true : $t_json( $r );
			}
		);
		if ( $t_item > 0 ) {
			$t_site = static fn( array $r, string $why ) => '' === $r['err'] && is_array( $r['cap'] ) && true === $r['cap']['site'] && false !== mb_strpos( $r['reason'], $why ) ? true : $t_json( $r );
			$t_try(
				'[9] 草稿加庫存：不清',
				static function () use ( $t_shop, $t_item, $t_json ) {
					$r = $t_shop( static fn() => YSCartProductTools::update_stock( [ 'product_id' => $t_item, 'mode' => 'adjust', 'delta' => 1 ] ) );
					return '' === $r['err'] && true === ( $r['out']['changed'] ?? null ) && null === $r['cap'] ? true : $t_json( $r );
				}
			);
			$t_try(
				'[9] 草稿改價格、改短描述：不清（YS CART 會跟著換商品目錄的版本，不能因此清整站）',
				static function () use ( $t_shop, $t_item, $t_json ) {
					$gen = (string) get_option( 'ys_ec_product_sitemap_generation' );
					$p   = YSCartProductTools::fresh_product( $t_item );
					$a   = $t_shop( static fn() => YSCartWriteTools::update_price( [ 'product_id' => $t_item, 'expected_hash' => YSCartEnv::product_hash( $p ), 'expected_price' => $p->price, 'expected_sale_price' => $p->sale_price, 'price' => 105 ] ) );
					$p   = YSCartProductTools::fresh_product( $t_item );
					$b   = $t_shop( static fn() => YSCartWriteTools::update_content( [ 'product_id' => $t_item, 'expected_hash' => YSCartEnv::product_hash( $p ), 'short_description' => 'ysmcp03-147 草稿短描述' ] ) );
					return '' === $a['err'] . $b['err'] && true === ( $a['out']['changed'] ?? null ) && true === ( $b['out']['changed'] ?? null )
						&& (string) get_option( 'ys_ec_product_sitemap_generation' ) !== $gen && null === $a['cap'] && null === $b['cap'] ? true : $t_json( [ $a, $b, $gen ] );
				}
			);
			$t_try( '[9] product-status-update 上架：整站，原因寫 YS CART 商品', static fn() => $t_site( $t_shop( static fn() => YSCartProductTools::update_status( [ 'product_id' => $t_item, 'status' => 'publish' ] ) ), 'YS CART 商品' ) );
			$t_goods_table = $wpdb->prefix . 'ys_ec_products';
			// 直接改測試商品的一個欄位（讀回名稱前綴才改）：網址代稱、狀態、保留中的數量。
			$t_set = static function ( array $data ) use ( $wpdb, $t_goods_table, $t_item, $t_tag ): void {
				if ( 0 === strpos( (string) $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$t_goods_table} WHERE id = %d", $t_item ) ), $t_tag ) ) { // phpcs:ignore WordPress.DB
					$wpdb->update( $t_goods_table, $data, [ 'id' => $t_item ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
				YSCartProductTools::fresh_product( $t_item );
			};
			// 顯示這個商品的網址，不靠外掛自己的函式算：YS CART 連過去的（拿掉查詢字串）與友善網址。
			$t_pages = static function () use ( $wpdb, $t_goods_table, $t_item ): array {
				$slug = (string) $wpdb->get_var( $wpdb->prepare( "SELECT slug FROM {$t_goods_table} WHERE id = %d", $t_item ) ); // phpcs:ignore WordPress.DB
				$link = (string) \YangSheep\Ecommerce\Services\Setup\YSPageResolver::product_url( $slug );
				return [
					'帶查詢字串' => false !== strpos( $link, '?' ),
					'網址'       => array_values( array_unique( [ YSCachePurger::own_url( (string) strtok( $link, '?' ) ), YSCachePurger::own_url( home_url( '/' . \YangSheep\Ecommerce\Bootstrap\YSShopRoutingBootstrap::route_base() . '/' . sanitize_title( $slug ) . '/' ) ) ] ) ),
				];
			};
			$t_stock = static fn( int $delta ): array => $t_shop( static fn() => YSCartProductTools::update_stock( [ 'product_id' => $t_item, 'mode' => 'adjust', 'delta' => $delta ] ) );
			$t_only  = static function ( array $r ) use ( $t_pages, $t_json ) {
				$want = $t_pages()['網址'];
				return '' === $r['err'] && is_array( $r['cap'] ) && false === $r['cap']['site'] && [] === array_diff( $want, $r['cap']['urls'] ) ? true : $t_json( [ '要有' => $want, '結果' => $r ] );
			};
			$t_try(
				'[9] 上架的商品加庫存、減庫存（中文代稱，YS CART 連到商店頁加 ?product=）：只清商店頁那一頁與友善網址',
				static function () use ( $t_stock, $t_only, $t_pages, $t_json ) {
					$p = $t_pages();
					$a = $t_only( $t_stock( 2 ) );
					$b = $t_only( $t_stock( -1 ) );
					return $p['帶查詢字串'] && 2 === count( $p['網址'] ) && true === $a && true === $b ? true : $t_json( [ $p, $a, $b ] );
				}
			);
			$t_try(
				'[9] 英文代稱：只清那一個商品頁，不清商店頁',
				static function () use ( $t_stock, $t_only, $t_pages, $t_set, $t_json ) {
					$t_set( [ 'slug' => 'ysmcp03-147-ascii' ] );
					$p    = $t_pages();
					$r    = $t_stock( 1 );
					$a    = $t_only( $r );
					$shop = YSCachePurger::own_url( (string) strtok( (string) \YangSheep\Ecommerce\Services\Setup\YSPageResolver::shop_url(), '?' ) );
					return ! $p['帶查詢字串'] && 1 === count( $p['網址'] ) && true === $a && ! in_array( $shop, $r['cap']['urls'], true ) ? true : $t_json( [ $p, $a, $shop, $r ] );
				}
			);
			$t_try(
				'[9] 賣完（減到 0）、又有貨（加回來）、扣掉保留中的數量後沒貨：列表的「已售完」會變，都清整站',
				static function () use ( $t_stock, $t_site, $t_set, $t_item, $t_json ) {
					$now = (int) ( YSCartProductTools::fresh_product( $t_item )->stock_qty ?? 0 );
					$a   = $t_site( $t_stock( -$now ), 'YS CART 商品' );
					$b   = $t_site( $t_stock( 3 ), 'YS CART 商品' );
					$t_set( [ 'stock_reserved' => 2 ] );
					$c = $t_site( $t_stock( -1 ), 'YS CART 商品' );
					$t_set( [ 'stock_reserved' => 0 ] );
					return $now > 0 && true === $a && true === $b && true === $c ? true : $t_json( [ $now, $a, $b, $c ] );
				}
			);
			$t_try(
				'[9] 隱藏的商品（不在列表上、有連結才看得到）：改價格、賣完都只清商品自己的頁；私人的不清',
				static function () use ( $t_shop, $t_stock, $t_only, $t_set, $t_item, $t_json ) {
					$t_set( [ 'status' => 'hidden' ] );
					$p   = YSCartProductTools::fresh_product( $t_item );
					$a   = $t_only( $t_shop( static fn() => YSCartWriteTools::update_price( [ 'product_id' => $t_item, 'expected_hash' => YSCartEnv::product_hash( $p ), 'expected_price' => $p->price, 'expected_sale_price' => $p->sale_price, 'price' => 110 ] ) ) );
					$now = (int) ( YSCartProductTools::fresh_product( $t_item )->stock_qty ?? 0 );
					$b   = $t_only( $t_stock( -$now ) );
					$t_set( [ 'status' => 'private' ] );
					$c = $t_stock( 4 );
					$t_set( [ 'status' => 'publish' ] );
					return true === $a && true === $b && '' === $c['err'] && null === $c['cap'] ? true : $t_json( [ $a, $b, $c ] );
				}
			);
			$t_try(
				'[9] 隱藏的商品換了網址代稱：舊的與新的網址都清；原本上架的改成隱藏：整站',
				static function () use ( $t_shop, $t_site, $t_pages, $t_set, $t_item, $t_json ) {
					$t_set( [ 'status' => 'hidden', 'slug' => 'ysmcp03-147-old' ] );
					$was = YSCartProductTools::fresh_product( $t_item );
					$old = $t_pages()['網址'];
					$t_set( [ 'slug' => 'ysmcp03-147-new' ] );
					$new = $t_pages()['網址'];
					$a   = $t_shop( static fn() => YSCartPageCache::product( $t_item, $was ) );

					$was->status = 'publish';
					$b           = $t_site( $t_shop( static fn() => YSCartPageCache::product( $t_item, $was ) ), 'YS CART 商品' );
					$t_set( [ 'status' => 'publish', 'slug' => 'ysmcp03-147-ascii' ] );
					return [] === array_intersect( $old, $new ) && is_array( $a['cap'] ) && false === $a['cap']['site'] && [] === array_diff( array_merge( $old, $new ), $a['cap']['urls'] ) && true === $b ? true : $t_json( [ $old, $new, $a, $b ] );
				}
			);
			$t_order   = '9147000147'; // 沒有這張訂單，只放一筆明細。
			$t_lines   = $wpdb->prefix . 'ys_ec_order_items';
			$t_restock = static function ( array $data, $out = 'done' ) use ( $t_shop, $t_set, $t_order ): array {
				return $t_shop(
					static fn() => YSCartPageCache::with_order_stock(
						(int) $t_order,
						static function () use ( $t_set, $data, $out ) {
							if ( [] !== $data ) {
								$t_set( $data ); // 直接改資料表，跟 YS CART 在別的程序裡寫一樣，hook 看不到。
							}
							return $out;
						}
					)
				);
			};
			$t_try(
				'[9] 改訂單補回庫存：庫存變多只清商品自己的頁；賣完變有貨清整站；庫存沒變不清；改訂單回錯誤、庫存已經變了也清',
				static function () use ( $t_restock, $t_only, $t_site, $t_set, $t_order, $t_lines, $t_item, $t_tag, $t_json, $wpdb ) {
					if ( 0 !== (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_lines} WHERE order_id = %s", $t_order ) ) ) { // phpcs:ignore WordPress.DB
						return '測試用的訂單編號已經有明細';
					}
					$wpdb->insert( $t_lines, [ 'order_id' => $t_order, 'product_id' => $t_item, 'product_title' => $t_tag . ' 商品', 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100 ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					try {
						$t_set( [ 'stock_qty' => 3 ] );
						$a    = $t_only( $t_restock( [ 'stock_qty' => 5 ] ) );
						$same = $t_restock( [] );
						$t_set( [ 'stock_qty' => 0 ] );
						$b = $t_site( $t_restock( [ 'stock_qty' => 2 ] ), 'YS CART 商品' );
						$t_set( [ 'stock_qty' => 0 ] );
						$c = $t_restock( [ 'stock_qty' => 2 ], new \WP_Error( 'ysmcp03_147_fail', 'ysmcp03-147 故意失敗' ) );
					} finally {
						$wpdb->delete( $t_lines, [ 'order_id' => $t_order, 'product_id' => $t_item ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					}
					return true === $a && 'done' === $same['out'] && null === $same['cap'] && true === $b && '' !== $c['err'] && is_array( $c['cap'] ) && $c['cap']['site'] ? true : $t_json( [ $a, $same, $b, $c ] );
				}
			);
			$t_try(
				'[9] 改訂單後明細看不出庫存有變、但商品目錄的版本換了：整站，原因寫 YS CART 庫存',
				static function () use ( $t_shop, $t_site, $t_order, $wpdb ) {
					$gen  = 'ys_ec_product_sitemap_generation';
					$read = static fn() => $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $gen ) ); // phpcs:ignore WordPress.DB
					$keep = $read();
					if ( null === $keep ) {
						add_option( $gen, 'ysmcp03-147-0', '', false );
					}
					$set = static function ( string $v ) use ( $wpdb, $gen ): void {
						$wpdb->update( $wpdb->options, [ 'option_value' => $v ], [ 'option_name' => $gen ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						wp_cache_delete( $gen, 'options' );
						wp_cache_delete( 'alloptions', 'options' );
					};
					$r = $t_shop( static fn() => YSCartPageCache::with_order_stock( (int) $t_order, static fn() => $set( 'ysmcp03-147-' . wp_generate_password( 8, false ) ) ) );
					null === $keep ? delete_option( $gen ) : $set( (string) $keep );
					return $keep !== $read() ? '商品目錄的版本沒有還原' : $t_site( $r, 'YS CART 庫存' );
				}
			);
			$t_try(
				'[9] 描述存好後檢查不過、換回原本的值而回錯誤：照樣清整站（上架的商品）',
				static function () use ( $t_shop, $t_item, $t_goods_table, $t_json ) {
					$p = YSCartProductTools::fresh_product( $t_item );
					// 只在存完讀回的那幾次查詢，把描述換成會讀資料的短代碼：跟存檔時被別的外掛改掉一樣（YS CART 存檔時自己的查詢不動）。
					$swap = static function ( $q ) use ( $t_goods_table ) {
						if ( ! is_string( $q ) || 1 !== preg_match( '/^\s*SELECT \* FROM `?' . preg_quote( $t_goods_table, '/' ) . '`? WHERE id = \d+/', $q ) ) {
							return $q;
						}
						$stack = implode( ' ', (array) wp_debug_backtrace_summary( null, 0, false ) );
						return false !== strpos( $stack, 'YSCartWriteTools::recheck_saved' ) && false === strpos( $stack, 'YSCartWriteTools::save' )
							? (string) preg_replace( '/SELECT \*/', "SELECT *, REPLACE( description, 'ysmcp03-147-swap', '[acf field=ysmcp03]' ) AS description", $q, 1 ) : $q;
					};
					add_filter( 'query', $swap );
					try {
						$r = $t_shop( static fn() => YSCartWriteTools::update_content( [ 'product_id' => $t_item, 'expected_hash' => YSCartEnv::product_hash( $p ), 'description' => '<p>ysmcp03-147-swap</p>' ] ) );
					} finally {
						remove_filter( 'query', $swap );
					}
					$now = YSCartProductTools::fresh_product( $t_item );
					return 0 === strpos( $r['err'], 'ys_mcp_data_shortcode' ) && false !== mb_strpos( $r['reason'], 'YS CART 商品' ) && (string) $p->description === (string) $now->description ? true : $t_json( [ $r, (string) $now->description ] );
				}
			);
			$t_try(
				'[9] product-price-update 改價格：整站',
				static function () use ( $t_shop, $t_site, $t_item ) {
					$p = YSCartProductTools::fresh_product( $t_item );
					return $t_site( $t_shop( static fn() => YSCartWriteTools::update_price( [ 'product_id' => $t_item, 'expected_hash' => YSCartEnv::product_hash( $p ), 'expected_price' => $p->price, 'expected_sale_price' => $p->sale_price, 'price' => 120 ] ) ), 'YS CART 商品' );
				}
			);
			$t_try(
				'[9] product-content-update 改短描述：整站',
				static function () use ( $t_shop, $t_site, $t_item ) {
					$p = YSCartProductTools::fresh_product( $t_item );
					return $t_site( $t_shop( static fn() => YSCartWriteTools::update_content( [ 'product_id' => $t_item, 'expected_hash' => YSCartEnv::product_hash( $p ), 'short_description' => 'ysmcp03-147 短描述' ] ) ), 'YS CART 商品' );
				}
			);
			$t_try( '[9] product-trash 丟垃圾桶（原本公開）：整站', static fn() => $t_site( $t_shop( static fn() => YSCartProductTools::trash( [ 'product_id' => $t_item ] ) ), 'YS CART 商品' ) );
			$t_try(
				'[9] 隱藏的商品丟垃圾桶：只清商品自己的頁',
				static function () use ( $t_shop, $t_only, $t_set, $t_item, $t_json ) {
					$a = $t_shop( static fn() => YSCartProductTools::restore( [ 'product_id' => $t_item ] ) );
					$t_set( [ 'status' => 'hidden' ] );
					$b = $t_only( $t_shop( static fn() => YSCartProductTools::trash( [ 'product_id' => $t_item ] ) ) );
					return '' === $a['err'] && true === $b ? true : $t_json( [ $a, $b ] );
				}
			);
			$t_try(
				'[9] product-restore 還原成草稿、再丟垃圾桶、product-delete 永久刪除：都不清（顧客本來就看不到）',
				static function () use ( $t_shop, $t_item, $t_json ) {
					$a = $t_shop( static fn() => YSCartProductTools::restore( [ 'product_id' => $t_item ] ) );
					$b = $t_shop( static fn() => YSCartProductTools::trash( [ 'product_id' => $t_item ] ) );
					$c = $t_shop( static fn() => YSCartProductTools::delete( [ 'product_id' => $t_item ] ) );
					return '' === $a['err'] . $b['err'] . $c['err'] && 'draft' === ( $a['out']['status'] ?? '' ) && null === $a['cap'] && null === $b['cap'] && null === $c['cap'] && null === YSCartProductTools::fresh_product( $t_item ) ? true : $t_json( [ $a, $b, $c ] );
				}
			);
			$t_try(
				'[9] brand-save 新增品牌、brand-delete 刪除品牌：整站，原因寫 YS CART 品牌',
				static function () use ( $t_shop, $t_site, $t_tag, $wpdb ) {
					$a  = $t_site( $t_shop( static fn() => YSCartRecordTools::save_brand( [ 'fields' => [ 'brand_name' => $t_tag . ' 品牌' ] ] ) ), 'YS CART 品牌' );
					$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ys_ec_brands WHERE name = %s", $t_tag . ' 品牌' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$b  = $id > 0 ? $t_site( $t_shop( static fn() => YSCartRecordTools::delete_brand( [ 'ids' => [ $id ] ] ) ), 'YS CART 品牌' ) : '資料表裡沒有這個品牌';
					return true === $a && true === $b ? true : wp_json_encode( [ $a, $b ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				}
			);
		}
	}

	/* ───── 10 每一支寫入工具都要歸類 ───── */
	// 直接改設定的工具：每個 option 都算（宣告 changes_options）。
	$t_declared = [ 'option-update', 'site-identity-update', 'site-timezone-update', 'site-date-format-update', 'site-front-page-update', 'site-reading-update', 'site-search-visibility-update', 'jetengine-options-update', 'module-option-patch' ];
	// 寫到 hook 看不到的地方（別的外掛的資料表、別的程序）：工具自己標記，值是標記所在的檔案。
	$t_marked = [
		'fields-update'                 => 'src/Fields/YSFieldRegistry.php',
		'greenshift-class-upsert'       => 'src/Tools/GreenShift/YSGsWriteTools.php',
		'jetengine-relation-update'     => 'src/Tools/JetEngine/YSJetRelationTools.php',
		'jetengine-cct-item-save'       => 'src/Tools/JetEngine/YSJetCctTools.php',
		'jetengine-cct-item-delete'     => 'src/Tools/JetEngine/YSJetCctTools.php',
		'multilingual-translations-update' => 'src/Tools/Multilingual/YSMultilingualWriter.php',
		'multilingual-ai-translate-post' => 'src/Tools/Multilingual/YSMultilingualWriter.php',
		'multilingual-type-rules-set'   => 'src/Tools/Multilingual/YSMultilingualVisibility.php',
		'rankmath-author-seo-update'    => 'src/Tools/RankMath/YSRankMathAuthorTools.php',
		'rankmath-term-seo-update'      => 'src/Tools/RankMath/YSRankMathTermTools.php',
		'rankmath-social-update'        => 'src/Tools/RankMath/YSRankMathSocialTools.php',
		'rankmath-settings-update'      => 'src/Tools/RankMath/YSRankMathSettingsTools.php',
		'rankmath-module-toggle'        => 'src/Tools/RankMath/YSRankMathModuleTools.php',
		'rankmath-redirects-create'     => 'src/Tools/RankMath/YSRankMathRedirectTools.php',
		'rankmath-redirects-update'     => 'src/Tools/RankMath/YSRankMathRedirectTools.php',
		'rankmath-redirects-delete'     => 'src/Tools/RankMath/YSRankMathRedirectTools.php',
		'yscart-addon-write'            => 'src/Tools/YSCart/YSCartAddonTools.php',
		'yscart-settings-update'        => 'src/Tools/YSCart/YSCartSettingsTools.php',
		'yscart-custom-shipping-update' => 'src/Tools/YSCart/YSCartShippingTools.php',
		'yscart-products-import'        => 'src/Tools/YSCart/YSCartImportRunner.php',
		'yscart-products-import-file'   => 'src/Tools/YSCart/YSCartImportRunner.php', // 背景逐件寫入走同一支。
	];
	foreach ( [ 'global-tabs-update', 'product-tabs-update' ] as $t_n ) {
		$t_marked[ 'yscart-' . $t_n ] = 'src/Tools/YSCart/YSCartTabTools.php';
	}
	foreach ( [ 'product-content-update', 'product-price-update' ] as $t_n ) {
		$t_marked[ 'yscart-' . $t_n ] = 'src/Tools/YSCart/YSCartWriteTools.php';
	}
	foreach ( [ 'product-update', 'product-variants-update', 'product-stock-update', 'product-status-update', 'product-trash', 'product-restore' ] as $t_n ) {
		$t_marked[ 'yscart-' . $t_n ] = 'src/Tools/YSCart/YSCartProductTools.php';
	}
	foreach ( [ 'order-status-update', 'order-trash' ] as $t_n ) { // 取消會補回庫存。
		$t_marked[ 'yscart-' . $t_n ] = 'src/Tools/YSCart/YSCartOrderTools.php';
	}
	foreach ( [ 'category-save', 'category-delete', 'brand-save', 'brand-delete', 'promotion-create', 'promotion-update', 'promotion-set-active', 'promotion-delete' ] as $t_n ) {
		$t_marked[ 'yscart-' . $t_n ] = 'src/Tools/YSCart/YSCartRecordTools.php';
	}
	// 經 WordPress 或 WooCommerce 自己的函式寫，YSCachePurger 的 hook 記得到。
	$t_hooked = [
		'post-create', 'post-update', 'post-trash', 'post-restore', 'post-delete', 'post-duplicate', 'post-schedule', 'post-featured-image-set', 'post-meta-update', 'posts-import', 'revision-restore',
		'block-update', 'block-insert', 'block-move', 'block-duplicate', 'block-delete', 'block-pattern-insert', 'content-update', 'content-restore',
		'media-upload', 'media-sideload', 'media-update', 'media-delete', 'comment-moderate', 'comment-reply', 'comment-delete',
		'terms-assign', 'term-create', 'term-update', 'term-delete',
		'menu-create', 'menu-item-add', 'menu-item-update', 'menu-items-reorder', 'menu-item-delete', 'menu-location-set', 'menu-delete', 'navigation-create', 'navigation-update', 'navigation-link-add',
		'plugin-activate', 'plugin-deactivate', 'plugin-update', 'theme-activate', 'theme-update',
		'blocksy-changeset-publish', 'blocksy-restore', 'blocksy-post-options-update',
		'elementor-element-set-content', 'elementor-element-set-style', 'elementor-element-insert', 'elementor-element-move', 'elementor-element-duplicate', 'elementor-element-delete', 'elementor-page-write',
		'greenshift-page-create', 'greenshift-block-update', 'greenshift-local-css-set', 'greenshift-page-write',
		'multilingual-post-visibility-set', 'rankmath-post-seo-update', 'rankmath-post-indexing-update', 'rankmath-post-schema-update', 'rankmath-post-schema-delete',
		'woocommerce-product-update', 'woocommerce-product-stock-update', 'woocommerce-product-price-update', 'woocommerce-products-import', 'woocommerce-products-import-file', 'woocommerce-products-bulk-status',
		'woocommerce-order-status-update', 'woocommerce-order-refund-create',
	];
	// 顧客看得到的頁面不會變（後台資料、草稿、紀錄）。
	$t_none = [
		'updates-check', 'transients-clear', 'permalinks-flush', 'user-create', 'user-role-update', 'user-password-reset-send', 'preview-link-create', 'preview-link-revoke', 'widgets-changeset-draft',
		'blocksy-changeset-draft', 'blocksy-changeset-discard', 'multilingual-post-discover', 'rankmath-404-delete', 'rankmath-indexnow-submit', 'updraftplus-backup-db',
		'woocommerce-order-note-add', 'woocommerce-order-customer-note-add', 'woocommerce-coupon-upsert', 'woocommerce-import-job-cancel',
		'yscart-product-create', 'yscart-product-duplicate', 'yscart-product-delete', 'yscart-order-note-add', 'yscart-order-tracking-update', 'yscart-order-customer-update', 'yscart-order-delete',
		'yscart-order-shipment-create', 'yscart-order-invoice-issue', 'yscart-invoice-refresh', 'yscart-customer-birthday-update', 'yscart-customer-tier-assign',
		'yscache-settings-update', // 1.6.0：YS CACHE 存設定時自己清快取。
		'yscart-import-job-cancel',
	];
	// 本身就是清快取，或不知道會改什麼、照第三方的算法（外掛的 REST 路由、別的外掛的排程）。
	$t_other = [ 'cache-flush', 'cache-purge', 'rest-request', 'cron-event-run' ];

	$t_try(
		'[10] 每一支自己的寫入工具都歸了類；沒有一支重複歸類',
		static function () use ( $t_declared, $t_marked, $t_hooked, $t_none, $t_other, $t_json ) {
			$all  = array_merge( $t_declared, array_keys( $t_marked ), $t_hooked, $t_none, $t_other );
			$dupe = array_keys( array_filter( array_count_values( $all ), static fn( int $n ): bool => $n > 1 ) );
			$miss = [];
			$n    = 0;
			foreach ( wp_get_abilities() as $a ) {
				$name = $a->get_name();
				if ( 0 !== strpos( $name, 'ys-mcp/' ) || YSAbilityPolicy::RISK_READ === YSAbilityPolicy::risk( $a ) ) {
					continue;
				}
				++$n;
				if ( ! in_array( substr( $name, 7 ), $all, true ) ) {
					$miss[] = $name;
				}
			}
			return $n > 60 && [] === $miss && [] === $dupe ? true : $t_json( [ '沒歸類（先想好這支工具寫完要清哪些頁，再加進這張表）' => $miss, '重複' => $dupe, '支數' => $n ] );
		}
	);
	$t_try(
		'[10] 自己標記的工具：檔案裡真的有標記',
		static function () use ( $t_marked, $t_read, $t_json ) {
			$bad = [];
			foreach ( $t_marked as $name => $file ) {
				if ( 1 !== preg_match( '/YSCachePurger::on_(?:site_wide|post|url|plugin_table)\(|YSCartPageCache::(?:product|product_page|site|with_order_stock)\(/', $t_read( $file ) ) ) {
					$bad[ $name ] = $file;
				}
			}
			return [] === $bad ? true : $t_json( $bad );
		}
	);
	$t_try(
		'[10] ys_changes_options 只有直接改設定的那幾支有',
		static function () use ( $t_declared, $t_json ) {
			$bad = [];
			foreach ( wp_get_abilities() as $a ) {
				$name = $a->get_name();
				if ( 0 === strpos( $name, 'ys-mcp/' ) && in_array( substr( $name, 7 ), $t_declared, true ) !== ( true === $a->get_meta_item( 'ys_changes_options', false ) ) ) {
					$bad[] = $name;
				}
			}
			return [] === $bad ? true : $t_json( $bad );
		}
	);

	/* ───── V 版本與文件 ───── */
	$t_check( '[V] 版本 1.4.7 以上', version_compare( YS_MCP_VERSION, '1.4.7', '>=' ), YS_MCP_VERSION );
	$t_check( '[V] CHANGELOG 有 1.4.7，寫到 ys_mcp_global_options 與 wpcode、pys_event', 1 === preg_match( '/^## 1\.4\.7（.+?(?=^## )/msu', $t_read( 'CHANGELOG.md' ), $t_m ) && false !== strpos( $t_m[0], 'ys_mcp_global_options' ) && false !== strpos( $t_m[0], 'wpcode' ) && false !== strpos( $t_m[0], 'pys_event' ) );
	$t_check( '[V] README 寫到 ys_mcp_global_options', false !== strpos( $t_read( 'README.md' ), 'ys_mcp_global_options' ) );
	$t_check( '[V] 模組契約寫到 ys_changes_options', false !== strpos( $t_read( 'docs/module-contract.md' ), 'ys_changes_options' ) );
	$t_check( '[V] guides/core.md 寫到清整站的原因會寫出設定名稱', 1 === preg_match( '/原因[^\n]*設定[^\n]*名稱|設定[^\n]*名稱[^\n]*原因/u', $t_read( 'guides/core.md' ) ) );
} catch ( \Throwable $e ) {
	$t_check( '例外：' . get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine(), false );
} finally {
	$t_side_on = false;
	YSRequestContext::clear();
	foreach ( $t_keep as $t_name => $t_value ) {
		update_option( $t_name, $t_value );
	}
	if ( $t_agent > 0 ) {
		$t_row = YSAgentRepository::find( $t_agent );
		if ( is_array( $t_row ) && $t_tag . '-agent' === $t_row['name'] ) {
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			YSGrantRepository::delete_for_agent( $t_agent );
			YSAgentRepository::revoke( $t_agent );
			YSAgentRepository::delete( $t_agent );
		}
	}
	foreach ( array_reverse( array_unique( array_filter( $t_posts ) ) ) as $t_id ) {
		$t_p = get_post( $t_id );
		if ( $t_p instanceof \WP_Post && 0 === strpos( (string) $t_p->post_title, $t_tag ) ) {
			'attachment' === $t_p->post_type ? wp_delete_attachment( $t_id, true ) : wp_delete_post( $t_id, true );
		}
	}
	foreach ( $t_terms as $t_id ) {
		$t_t = get_term( $t_id, 'category' );
		if ( $t_t instanceof \WP_Term && 0 === strpos( (string) $t_t->slug, $t_tag ) ) {
			wp_delete_term( $t_id, 'category' );
		}
	}
	foreach ( $t_menus as $t_id ) {
		$t_m = wp_get_nav_menu_object( $t_id );
		if ( $t_m instanceof \WP_Term && 0 === strpos( (string) $t_m->name, $t_tag ) ) {
			wp_delete_nav_menu( $t_id );
		}
	}
	// 中途失敗時留下的商品：讀回名稱前綴再丟垃圾桶、永久刪除。
	foreach ( $t_goods as $t_id ) {
		$t_p = YSCartProductTools::fresh_product( $t_id );
		if ( $t_p && 0 === strpos( (string) $t_p->title, $t_tag ) ) {
			if ( 'trash' !== (string) $t_p->status ) {
				YSCartProductTools::trash( [ 'product_id' => $t_id ] );
			}
			YSCartProductTools::delete( [ 'product_id' => $t_id ] );
		}
	}
	delete_user_meta( $t_admin, $t_opt . 'umeta' );
	delete_option( 'theme_mods_ysmcp03-147' );
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $t_opt ) . '%' ) ) as $t_name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_option( (string) $t_name );
	}
	foreach ( $t_types as $t_type ) {
		unregister_post_type( $t_type );
	}
	$t_left = [
		'文章'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		'設定'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( $t_opt ) . '%' ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		'分類'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE name LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		'欄位'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $t_opt ) . '%' ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		'還原'   => array_keys( array_filter( $t_keep, static fn( $v, string $k ): bool => (string) get_option( $k ) !== (string) $v, ARRAY_FILTER_USE_BOTH ) ),
	];
	if ( class_exists( YSCartEnv::class ) && YSCartEnv::available() ) {
		$wpdb->delete( $wpdb->prefix . 'ys_ec_brands', [ 'name' => $t_tag . ' 品牌' ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 品牌刪除是停用保留，測試建的那一列直接刪掉
		$t_left['商品'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ys_ec_products WHERE title LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$t_left['訂單明細'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ys_ec_order_items WHERE product_title LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$t_left['品牌'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ys_ec_brands WHERE name LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	$t_check( '[清] 自建的文章、媒體、設定、分類、選單、商品、訂單明細、品牌都刪了，網站標題、標語、文章頁都放回原樣', [] === array_filter( $t_left ), $t_json( $t_left ) );
}

echo "\n{$t_pass} PASS / {$t_fail} FAIL / {$t_skip} SKIP\n";
exit( $t_fail > 0 ? 1 : 0 );
