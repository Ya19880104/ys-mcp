<?php
/**
 * YS MCP 1.4.0 自我測試（E 線）：Elementor 動態標籤受控開放（ACF、JetEngine），JetEngine listing 範本。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-140e.php --user=<管理員>
 * 需要 Elementor、Elementor Pro（文章、ACF 標籤）、ACF、JetEngine；少了哪個，那幾項記 SKIP。
 * 涵蓋（編號＝測項分組）：
 * 1 註冊：elementor 工具包 13 支、dynamic-tags-list 是讀取、set-content 的 dynamic 參數嚴格、有驗證與預覽、指引 elementor-dynamic。
 * 2 開放政策（單元）：拒絕清單與原因、名稱規則、群組、filter 只能加；組字串用 Elementor 自己的解析器讀得回來；控制項動態分類。
 * 3 elementor-dynamic-tags-list：清單、拒絕清單、群組篩選、標籤明細（ACF、JetEngine 可選欄位只列合用的、使用者欄位不列、拒絕的設定）。
 * 4 element-set-content 綁 ACF、JetEngine、文章標籤：存進去的 __dynamic__ 讀回、用 Elementor 前台渲染出欄位值。
 * 5 重送不變（標籤 ID 沿用）、element-get 的 dynamic、widget-schema 的 dynamic。
 * 6 每一種拒絕（代碼）都沒有寫入：原始 __dynamic__、不存在的標籤、拒絕的標籤與群組、控制項不支援、分類不合、設定不存在或不開放、
 *   選項不開放、不支援的設定型別、ACF／JetEngine／meta 欄位不存在或是私有、秘密、個資、HTML 規則、長度、衝突、移除沒綁的、格式、上限、原子元件。
 * 7 移除（null）、綁著標籤時改固定值會提醒、舊鎖拒絕。
 * 8 存檔被其他外掛改掉（讀回對不上）→ 還原成改之前、回 verify_failed（set-content、insert、page-write）。
 * 9 核准流程：授權設「要核准」時開單、預覽列出動態標籤、核准後重送寫入。
 * 10 權限：沒登入不能列標籤；投稿者不能改別人的頁。
 * 11 element-insert、page-write 元素上的 dynamic 鍵；page-write 保留原本的 __dynamic__；page-write 預覽列出動態標籤。
 * 12 JetEngine listing 範本（jet-engine 文章類型）：模擬不公開時 elementor 工具包可以編、文章工具照舊不開放；Jet 元件與 Listing Grid 可以放；範本渲染出目前物件的欄位。
 * 自建的東西一律帶 ysmcp03-140e／ysmcp03_140e 前綴：頁面、listing 範本、附件、投稿者帳號、代理（含核准單與稽核）、
 * 只在這個程序註冊的 ACF 本機欄位群組與 JetEngine meta box 欄位（不寫資料庫；結尾拿掉）。外部 HTTP 一律擋。
 * 結束時讀回比對：文章總數、使用者總數、wp_options 名稱跟測前一樣，沒有留下 ysmcp03-140e 的文章、帳號、代理、meta。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（還沒實作）新類別不存在時，該項以例外記 FAIL，不會中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Elementor\YSElementorDynamic;
use YangSheep\MCP\Tools\Elementor\YSElementorDynamicFields;
use YangSheep\MCP\Tools\Elementor\YSElementorPack;
use YangSheep\MCP\Tools\Elementor\YSElementorPermission;
use YangSheep\MCP\Tools\Elementor\YSElementorRules;
use YangSheep\MCP\Tools\Elementor\YSElementorTree;
use YangSheep\MCP\Tools\Elementor\YSElementorWriteTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;

$e_fail  = 0;
$e_pass  = 0;
$e_skip  = 0;
$e_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$e_fail, &$e_pass ): void {
	if ( $ok ) {
		++$e_pass;
		echo "PASS  {$label}\n";
	} else {
		++$e_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1200 ) . ')' : '' ) . "\n";
	}
};
$e_skipped = static function ( string $label, string $why ) use ( &$e_skip ): void {
	++$e_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$e_try = static function ( string $label, callable $fn ) use ( $e_check, $e_skipped ): void {
	try {
		$r = $fn();
		if ( is_array( $r ) && isset( $r['skip'] ) ) {
			$e_skipped( $label, (string) $r['skip'] );
			return;
		}
		$e_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$e_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$e_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb;
$e_admin = get_current_user_id();
$e_agent = 0;
$e_posts = [];
$e_users = [];
$e_page  = 0;
$e_list  = 0;
$e_att   = 0;

// 測前：上次沒清乾淨就停。
foreach ( YSAgentRepository::all() as $e_row ) {
	if ( 0 === strpos( (string) $e_row['name'], 'ysmcp03-140e' ) ) {
		echo "FAIL  已經有名稱 ysmcp03-140e 開頭的代理（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
		exit( 1 );
	}
}
$e_left_sql  = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $wpdb->esc_like( 'ysmcp03-140e' ) . '%' ); // phpcs:ignore WordPress.DB
$e_meta_sql  = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $wpdb->esc_like( 'ysmcp03_140e' ) . '%', $wpdb->esc_like( '_ysmcp03_140e' ) . '%' ); // phpcs:ignore WordPress.DB
$e_user_sql  = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( 'ysmcp03-140e' ) . '%' ); // phpcs:ignore WordPress.DB
if ( (int) $wpdb->get_var( $e_left_sql ) > 0 || (int) $wpdb->get_var( $e_meta_sql ) > 0 || (int) $wpdb->get_var( $e_user_sql ) > 0 ) { // phpcs:ignore WordPress.DB
	echo "FAIL  已經有 ysmcp03-140e 的文章、meta 或帳號（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
$e_opt_sql     = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$e_opt_names   = (array) $wpdb->get_col( $e_opt_sql ); // phpcs:ignore WordPress.DB
$e_posts_all   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
$e_users_all   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ); // phpcs:ignore WordPress.DB
$e_block_http  = static fn() => new \WP_Error( 'ysmcp03_140e_no_http', '測具不打外網' );
add_filter( 'pre_http_request', $e_block_http, PHP_INT_MAX );

// 環境。
$e_has_el   = class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->dynamic_tags );
$e_has_tag  = static fn( string $name ): bool => class_exists( YSElementorDynamic::class ) && null !== YSElementorDynamic::tag( $name );
$e_has_acf  = function_exists( 'acf_add_local_field_group' ) && function_exists( 'acf_get_field' );
$e_has_jet  = function_exists( 'jet_engine' ) && isset( jet_engine()->meta_boxes ) && is_object( jet_engine()->meta_boxes );
$e_jet_keep = null;

// ACF 本機欄位群組、JetEngine meta box 欄位：在任何標籤的控制項初始化之前註冊（標籤的選項在第一次讀控制項時算好）。只在這個程序、不寫資料庫。
if ( $e_has_acf ) {
	acf_add_local_field_group(
		[
			'key'      => 'group_ysmcp03_140e',
			'title'    => 'ysmcp03-140e 群組',
			'fields'   => [
				[
					'key'   => 'field_ysmcp03_140e_text',
					'label' => 'ysmcp03 文字',
					'name'  => 'ysmcp03_140e_text',
					'type'  => 'text',
				],
				[
					'key'           => 'field_ysmcp03_140e_img',
					'label'         => 'ysmcp03 圖片',
					'name'          => 'ysmcp03_140e_img',
					'type'          => 'image',
					'return_format' => 'id',
				],
			],
			'location' => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ] ] ],
		]
	);
}
if ( $e_has_jet ) {
	$e_mb       = jet_engine()->meta_boxes;
	$e_ctx_prop = new \ReflectionProperty( get_class( $e_mb ), '_fields_by_context' );
	$e_ctx_prop->setAccessible( true );
	$e_jet_keep = [ $e_mb->meta_fields, $e_ctx_prop->getValue( $e_mb ) ];
	$e_mb->store_fields(
		'page',
		[
			[
				'name'        => 'ysmcp03_140e_jet',
				'title'       => 'ysmcp03 Jet 文字',
				'type'        => 'text',
				'object_type' => 'field',
			],
			[
				'name'        => 'ysmcp03_140e_jimg',
				'title'       => 'ysmcp03 Jet 圖片',
				'type'        => 'media',
				'object_type' => 'field',
			],
		],
		'post_type'
	);
}

$e_call = static function ( string $action, array $args ): array {
	$res  = YSToolCaller::call( 140, [ 'name' => YSAbilityPolicy::tool_name( 'ys-mcp/elementor-' . $action ), 'arguments' => $args ] );
	$r    = (array) ( $res['result'] ?? [] );
	$text = (string) ( $r['content'][0]['text'] ?? '' );
	$data = json_decode( $text, true );
	return [
		'error'       => true === ( $r['isError'] ?? null ),
		'code'        => (string) ( $r['structuredContent']['code'] ?? '' ),
		'text'        => $text,
		'approval_id' => (int) ( $r['structuredContent']['approval_id'] ?? 0 ),
		'data'        => is_array( $data ) ? $data : [],
	];
};
$e_tree = static function ( int $id ): array {
	wp_cache_delete( $id, 'post_meta' );
	$tree = json_decode( (string) get_post_meta( $id, '_elementor_data', true ), true );
	return is_array( $tree ) ? $tree : [];
};
$e_raw  = static function ( int $id ): string {
	wp_cache_delete( $id, 'post_meta' );
	return (string) get_post_meta( $id, '_elementor_data', true );
};
$e_lock = static function ( int $id ) use ( $e_raw ): array {
	clean_post_cache( $id );
	$p = get_post( $id );
	return [
		'expected_hash'     => md5( $e_raw( $id ) ),
		'expected_modified' => $p instanceof \WP_Post ? (string) $p->post_modified_gmt : '',
	];
};
$e_node = static function ( int $id, string $eid ) use ( $e_tree ): array {
	$tree = $e_tree( $id );
	$path = YSElementorTree::resolve_one( $tree, $eid );
	return is_array( $path ) ? (array) YSElementorTree::node_at( $tree, $path ) : [];
};
$e_dyn  = static fn( int $id, string $eid ): array => (array) ( $e_node( $id, $eid )['settings']['__dynamic__'] ?? [] );
// 把一頁用 Elementor 前台渲染（模擬瀏覽這一頁：主查詢、全域 $post、JetEngine 目前物件）。
$e_render = static function ( int $id, ?\WP_Post $current = null ): string {
	global $wp_query, $wp_the_query, $post;
	$keep = [ $wp_query, $wp_the_query, $post ];
	$p    = get_post( $id );
	$obj  = $current ?? $p;
	$q    = new \WP_Query();
	// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- 測試渲染時模擬主查詢，結束還原
	$q->queried_object    = $obj;
	$q->queried_object_id = (int) $obj->ID;
	$q->is_page           = 'page' === $obj->post_type;
	$q->is_single         = ! $q->is_page;
	$q->is_singular       = true;
	$q->posts             = [ $obj ];
	$q->post              = $obj;
	$q->post_count        = 1;
	$q->found_posts       = 1;
	$wp_query             = $q;
	$wp_the_query         = $q;
	$post                 = $obj;
	setup_postdata( $obj );
	$jet = function_exists( 'jet_engine' ) && isset( jet_engine()->listings ) && isset( jet_engine()->listings->data ) ? jet_engine()->listings->data : null;
	if ( $jet ) {
		$jet->reset_current_object();
		$jet->set_current_object( $obj );
	}
	try {
		$html = (string) \Elementor\Plugin::$instance->frontend->get_builder_content( $id, false );
	} finally {
		if ( $jet ) {
			$jet->reset_current_object();
		}
		[ $wp_query, $wp_the_query, $post ] = $keep;
		if ( $post instanceof \WP_Post ) {
			setup_postdata( $post );
		}
	}
	// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
	return $html;
};
$e_new_post = static function ( array $args ) use ( &$e_posts ): int {
	$id = wp_insert_post( $args + [ 'post_status' => 'draft', 'post_type' => 'page' ], true );
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試文章失敗：' . $id->get_error_message() );
	}
	$e_posts[] = (int) $id;
	return (int) $id;
};
$e_count_approvals = static function ( int $agent ) use ( $wpdb ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $agent ) ); // phpcs:ignore WordPress.DB
};
// 核准：直接改狀態（不觸發核准後的動作，例：執行前備份），跟 selftest-120 一樣。
$e_approve = static function ( int $id ) use ( $wpdb, $e_admin ): void {
	$wpdb->update( YSTableMaker::table( 'approvals' ), [ 'status' => 'approved', 'decided_at' => gmdate( 'Y-m-d H:i:s' ), 'decided_by' => $e_admin, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
};
$e_tools = [ 'dynamic-tags-list', 'page-read', 'element-get', 'widget-schema', 'element-set-content', 'element-insert', 'page-write' ];
$e_use   = static function ( array $levels ) use ( &$e_agent ): void {
	YSGrantRepository::replace( $e_agent, $levels, YSGrantRepository::SET_BY_ADMIN );
	YSRequestContext::set( YSAgentRepository::find( $e_agent ), '127.0.0.1' );
};
$e_all   = static function ( string $level ) use ( $e_tools ): array {
	$out = [];
	foreach ( $e_tools as $tool ) {
		$out[ 'ys-mcp/elementor-' . $tool ] = $level;
	}
	return $out;
};
$e_has = static fn( array $tags ): bool => [] === array_filter( $tags, static fn( string $t ): bool => ! YSElementorDynamic::tag( $t ) );

$e_acf_text = 'field_ysmcp03_140e_text:ysmcp03_140e_text';
$e_acf_img  = 'field_ysmcp03_140e_img:ysmcp03_140e_img';

try {
	if ( ! $e_has_el ) {
		throw new \RuntimeException( '站上沒有 Elementor，這個測具要在有 Elementor 的站跑' );
	}
	$e_made = YSAgentRepository::create( [ 'name' => 'ysmcp03-140e-agent', 'user_id' => $e_admin ], $e_admin );
	if ( is_wp_error( $e_made ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $e_made->get_error_message() );
	}
	$e_agent = (int) $e_made[0];
	$e_use( $e_all( 'auto' ) );

	// 測試頁：container（沒有 container 就用 section > column）裡放標題、按鈕、圖片、內文，另一個標題帶「原本就有的」動態標籤。
	$e_att  = (int) wp_insert_attachment(
		[
			'post_title'     => 'ysmcp03-140e 圖',
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
			'guid'           => home_url( '/wp-content/uploads/ysmcp03-140e.png' ),
		],
		false,
		0,
		true
	);
	if ( $e_att <= 0 ) {
		throw new \RuntimeException( '建立測試附件失敗' );
	}
	$e_posts[] = $e_att;
	$e_page    = $e_new_post( [ 'post_title' => 'ysmcp03-140e 動態頁' ] );
	$e_old_tag = '[elementor-tag id="a1b2c3d" name="post-title" settings="%7B%7D"]';
	$e_widgets = [
		[ 'id' => 'e140h1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 靜態一' ], 'elements' => [] ],
		[ 'id' => 'e140h2', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 靜態二' ], 'elements' => [] ],
		[ 'id' => 'e140h3', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 靜態三' ], 'elements' => [] ],
		[ 'id' => 'e140b1', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [ 'text' => 'ysmcp03 按鈕', 'link' => [ 'url' => 'https://example.com/', 'is_external' => '', 'nofollow' => '' ] ], 'elements' => [] ],
		[ 'id' => 'e140i1', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => [], 'elements' => [] ],
		[ 'id' => 'e140t1', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '<p>ysmcp03 內文</p>' ], 'elements' => [] ],
		[ 'id' => 'e140h4', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 既有', '__dynamic__' => [ 'title' => $e_old_tag ] ], 'elements' => [] ],
	];
	$e_container = YSElementorRules::element_type( 'container' ) ? 'container' : 'section';
	$e_data      = 'container' === $e_container
		? [ [ 'id' => 'e140c1', 'elType' => 'container', 'settings' => [], 'elements' => $e_widgets ] ]
		: [ [ 'id' => 'e140c1', 'elType' => 'section', 'settings' => [], 'elements' => [ [ 'id' => 'e140k1', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => $e_widgets ] ] ] ];
	update_post_meta( $e_page, '_elementor_edit_mode', 'builder' );
	update_post_meta( $e_page, '_elementor_template_type', 'wp-page' );
	update_post_meta( $e_page, '_elementor_data', wp_slash( (string) wp_json_encode( $e_data ) ) );
	update_post_meta( $e_page, 'ysmcp03_140e_text', 'ysmcp03 ACF 值' );
	update_post_meta( $e_page, '_ysmcp03_140e_text', 'field_ysmcp03_140e_text' );
	update_post_meta( $e_page, 'ysmcp03_140e_img', (string) $e_att );
	update_post_meta( $e_page, '_ysmcp03_140e_img', 'field_ysmcp03_140e_img' );
	update_post_meta( $e_page, 'ysmcp03_140e_jet', 'ysmcp03 Jet 值' );
	update_post_meta( $e_page, 'ysmcp03_140e_plain', 'ysmcp03 一般 meta' );
	clean_post_cache( $e_page );

	// ═══════════════ 1. 註冊 ═══════════════
	$e_try(
		'[1] elementor 工具包 13 支；dynamic-tags-list 是讀取（edit_posts、嚴格 schema）；set-content 只有 element_id 必填、dynamic 參數嚴格（tag 樣式、null 可移除、最多 20 個、只收 tag 與 settings）、有驗證與預覽',
		static function () use ( $e_json ) {
			$defs = ( new YSElementorPack() )->abilities();
			$list = $defs['dynamic-tags-list'] ?? [];
			$set  = $defs['element-set-content'] ?? [];
			$dyn  = $set['input_schema']['properties']['dynamic'] ?? [];
			$bind = $dyn['additionalProperties'] ?? [];
			$ok   = 13 === count( $defs )
				&& YSAbilityPolicy::RISK_READ === ( $list['risk'] ?? '' ) && 'edit_posts' === ( $list['capability'] ?? '' )
				&& false === ( $list['input_schema']['additionalProperties'] ?? null ) && is_callable( $list['execute'] ?? null )
				&& [ 'post_id', 'element_id', 'expected_hash', 'expected_modified' ] === ( $set['input_schema']['required'] ?? [] )
				&& 'object' === ( $dyn['type'] ?? '' ) && YSElementorDynamic::MAX_BINDINGS === ( $dyn['maxProperties'] ?? 0 ) && 1 === ( $dyn['minProperties'] ?? 0 )
				&& [ 'object', 'null' ] === ( $bind['type'] ?? [] ) && false === ( $bind['additionalProperties'] ?? null ) && [ 'tag' ] === ( $bind['required'] ?? [] )
				&& '^[A-Za-z0-9_-]+$' === ( $bind['properties']['tag']['pattern'] ?? '' )
				&& is_callable( $set['validate'] ?? null ) && is_callable( $set['preview'] ?? null );
			return $ok ? true : $e_json( [ count( $defs ), $list['risk'] ?? null, $set['input_schema']['required'] ?? null, $dyn, isset( $set['validate'], $set['preview'] ) ] );
		}
	);
	$e_try(
		'[1] 指引 elementor-dynamic 已列入（有標題說明）、檔案存在且寫到工具、dynamic 寫法、JetEngine listing、拒絕原因與錯誤代碼；elementor 指引有新工具與 dynamic_tag_rejected 的處理',
		static function () {
			$pack  = new YSElementorPack();
			$file  = YS_MCP_PLUGIN_DIR . 'guides/elementor-dynamic.md';
			$text  = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$main  = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'guides/elementor.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$miss  = [];
			foreach ( [ 'ys-mcp__elementor-dynamic-tags-list', 'element-set-content', '"dynamic"', 'null', 'field_key:欄位名稱', 'meta_field', 'jet-engine', 'lisitng_id', 'shortcode', 'request-arg', 'dynamic_tag_denied', 'dynamic_field_not_found', 'dynamic_category_mismatch', 'verify_failed', '__dynamic__' ] as $w ) {
				if ( false === strpos( $text, $w ) ) {
					$miss[] = 'dynamic:' . $w;
				}
			}
			foreach ( [ 'ys-mcp__elementor-dynamic-tags-list', 'dynamic_tag_rejected', 'elementor-dynamic' ] as $w ) {
				if ( false === strpos( $main, $w ) ) {
					$miss[] = 'elementor:' . $w;
				}
			}
			$meta = $pack->guide_meta()['elementor-dynamic'] ?? [];
			$ok   = in_array( 'elementor-dynamic', $pack->guides(), true ) && in_array( 'elementor', $pack->guides(), true ) && 2 === count( (array) $meta ) && [] === $miss;
			return $ok ? true : implode( '、', $miss ) . ' meta=' . wp_json_encode( $meta );
		}
	);
	$e_try(
		'[1] ability ys-mcp/elementor-dynamic-tags-list 已註冊',
		static function () {
			if ( ! function_exists( 'wp_get_ability' ) ) {
				return [ 'skip' => '沒有 Abilities API' ];
			}
			return wp_get_ability( 'ys-mcp/elementor-dynamic-tags-list' ) instanceof \WP_Ability ? true : '沒有註冊（elementor 工具包沒啟用？）';
		}
	);

	// ═══════════════ 2. 開放政策（單元） ═══════════════
	$e_try(
		'[2] 拒絕清單與原因：短碼、網址參數、登入者與作者個資、JetEngine 函式與巨集、使用者欄位；文章、ACF、JetEngine 文章欄位開放；名稱規則擋沒列到的危險名稱；群組只開放清單裡的',
		static function () use ( $e_json ) {
			$got = [
				'shortcode'      => YSElementorDynamic::denied_reason( 'shortcode', 'site' ),
				'request-arg'    => YSElementorDynamic::denied_reason( 'request-arg', 'site' ),
				'user-info'      => YSElementorDynamic::denied_reason( 'user-info', 'site' ),
				'author-info'    => YSElementorDynamic::denied_reason( 'author-info', 'author' ),
				'jet-macros'     => YSElementorDynamic::denied_reason( 'jet-macros', 'jet_engine' ),
				'jet-dyn-fn'     => YSElementorDynamic::denied_reason( 'jet-dynamic-function', 'jet_engine' ),
				'jet-user'       => YSElementorDynamic::denied_reason( 'jet-user-custom-field', 'jet_engine' ),
				'name-php'       => YSElementorDynamic::denied_reason( 'ysmcp03-run-php', 'post' ),
				'name-session'   => YSElementorDynamic::denied_reason( 'ysmcp03-session-value', 'site' ),
				'name-menu'      => YSElementorDynamic::denied_reason( 'ysmcp03-nav-menu', 'site' ),
				'group-comments' => YSElementorDynamic::denied_reason( 'comments-number', 'comments' ),
				'group-other'    => YSElementorDynamic::denied_reason( 'ysmcp03-plain', 'ysmcp03_group' ),
			];
			$open = [
				'post-title'            => YSElementorDynamic::denied_reason( 'post-title', 'post' ),
				'acf-text'              => YSElementorDynamic::denied_reason( 'acf-text', 'acf' ),
				'jet-post-custom-field' => YSElementorDynamic::denied_reason( 'jet-post-custom-field', 'jet_engine' ),
				'site-title'            => YSElementorDynamic::denied_reason( 'site-title', 'site' ),
				'woocommerce'           => YSElementorDynamic::denied_reason( 'woocommerce-product-price-tag', 'woocommerce' ),
			];
			$ok = [] === array_filter( $got, static fn( string $why ): bool => '' === $why ) && [] === array_filter( $open, static fn( string $why ): bool => '' !== $why )
				&& false !== strpos( $got['shortcode'], '短碼' ) && false !== strpos( $got['group-comments'], 'comments' ) && false !== strpos( $got['name-php'], 'php' );
			return $ok ? true : $e_json( [ $got, $open ] );
		}
	);
	$e_try(
		'[2] filter ys_mcp_elementor_dynamic_denied_tags 只能加不能減：加 post-title 就擋、原因照給；回空陣列也拿不掉內建的 shortcode',
		static function () use ( $e_json ) {
			$add = static fn() => [ 'post-title' => 'ysmcp03 測試擋' ];
			$del = static fn() => [];
			add_filter( 'ys_mcp_elementor_dynamic_denied_tags', $add );
			$a = YSElementorDynamic::denied_reason( 'post-title', 'post' );
			remove_filter( 'ys_mcp_elementor_dynamic_denied_tags', $add );
			add_filter( 'ys_mcp_elementor_dynamic_denied_tags', $del );
			$b = YSElementorDynamic::denied_reason( 'shortcode', 'site' );
			remove_filter( 'ys_mcp_elementor_dynamic_denied_tags', $del );
			$c = YSElementorDynamic::denied_reason( 'post-title', 'post' );
			return 'ysmcp03 測試擋' === $a && '' !== $b && '' === $c ? true : $e_json( [ $a, $b, $c ] );
		}
	);
	$e_try(
		'[2] 組字串：設定裡的引號、右中括號、空白、中文、+、% 都編碼；Elementor 自己的解析器（tag_text_to_tag_data）與前台的標籤比對規則都讀得回一樣的值',
		static function () use ( $e_json ) {
			$settings = [
				'before'   => 'ysmcp03 "引號"] 與 + 號 %20 ',
				'after'    => '中文',
				'fallback' => '',
			];
			$text  = YSElementorDynamic::to_text( 'abc1234', 'post-title', $settings );
			$back  = YSElementorDynamic::parse( $text );
			$inner = substr( $text, 0, -1 );
			preg_match_all( '/\[elementor-tag.+?(?=\])\]/', $text, $m ); // Elementor 前台 parse_tags_text 的比對規則。
			$ok = is_array( $back ) && 'post-title' === $back['name'] && 'abc1234' === $back['id'] && $settings === $back['settings']
				&& false === strpos( $inner, ']' ) && 1 === substr_count( $text, '"]' ) && [ $text ] === ( $m[0] ?? [] )
				&& YSElementorDynamic::same_settings( [], [] ) && null === YSElementorDynamic::parse( 'ysmcp03 不是標籤' );
			return $ok ? true : $e_json( [ $text, $back, $m ] );
		}
	);
	$e_try(
		'[2] 控制項的動態分類：heading 的 title 收 text、header_size 不支援；button 的 link 收 url；image 的 image 收 image；repeater 一律不支援',
		static function () use ( $e_json ) {
			$h   = YSElementorRules::controls( YSElementorRules::widget_type( 'heading' ) );
			$b   = YSElementorRules::controls( YSElementorRules::widget_type( 'button' ) );
			$i   = YSElementorRules::controls( YSElementorRules::widget_type( 'image' ) );
			$got = [
				'title'       => YSElementorDynamic::control_categories( $h['title'] ?? [] ),
				'header_size' => YSElementorDynamic::control_categories( $h['header_size'] ?? [] ),
				'link'        => YSElementorDynamic::control_categories( $b['link'] ?? [] ),
				'image'       => YSElementorDynamic::control_categories( $i['image'] ?? [] ),
				'repeater'    => YSElementorDynamic::control_categories( [ 'type' => 'repeater', 'dynamic' => [ 'active' => true, 'categories' => [ 'text' ] ] ] ),
			];
			$ok = in_array( 'text', $got['title'], true ) && [] === $got['header_size'] && in_array( 'url', $got['link'], true ) && in_array( 'image', $got['image'], true ) && [] === $got['repeater'];
			return $ok ? true : $e_json( $got );
		}
	);
	$e_try(
		'[2] 原子元件、超過 20 個綁定、格式不對（多了 tag／settings 以外的鍵、settings 不是物件、tag 不是字串）→ dynamic_not_supported／dynamic_invalid',
		static function () use ( $e_json ) {
			$heading  = [ 'id' => 'x1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [], 'elements' => [] ];
			$controls = YSElementorWriteTools::content_keys( YSElementorRules::widget_type( 'heading' ) );
			$many     = [];
			for ( $i = 0; $i < 21; $i++ ) {
				$many[ 'c' . $i ] = [ 'tag' => 'post-title' ];
			}
			$got = [
				'many'  => YSElementorDynamic::apply( $heading, $many, $controls ),
				'extra' => YSElementorDynamic::apply( $heading, [ 'title' => [ 'tag' => 'post-title', 'ysmcp03' => 1 ] ], $controls ),
				'nset'  => YSElementorDynamic::apply( $heading, [ 'title' => [ 'tag' => 'post-title', 'settings' => 'x' ] ], $controls ),
				'ntag'  => YSElementorDynamic::apply( $heading, [ 'title' => [ 'tag' => 5 ] ], $controls ),
				'empty' => YSElementorDynamic::apply( $heading, [], $controls ),
			];
			$codes = array_map( static fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : 'ok', $got );
			$want  = [
				'many'  => 'dynamic_invalid',
				'extra' => 'dynamic_invalid',
				'nset'  => 'dynamic_setting_invalid',
				'ntag'  => 'dynamic_invalid',
				'empty' => 'dynamic_invalid',
			];
			if ( ! YSElementorDynamic::tag( 'post-title' ) ) {
				unset( $want['extra'], $want['nset'], $codes['extra'], $codes['nset'] );
			}
			$atomic = null;
			foreach ( [ 'e-heading', 'e-paragraph', 'e-button' ] as $w ) {
				$type = YSElementorRules::widget_type( $w );
				if ( $type && YSElementorRules::is_atomic( $type ) ) {
					$atomic = YSElementorDynamic::apply( [ 'id' => 'x2', 'elType' => 'widget', 'widgetType' => $w, 'settings' => [], 'elements' => [] ], [ 'title' => [ 'tag' => 'post-title' ] ], YSElementorWriteTools::content_keys( $type ) );
					break;
				}
			}
			$ok = $want === $codes && ( null === $atomic || ( is_wp_error( $atomic ) && 'dynamic_not_supported' === $atomic->get_error_code() ) );
			return $ok ? true : $e_json( [ $codes, $atomic ] );
		}
	);

	// ═══════════════ 3. 列標籤 ═══════════════
	$e_try(
		'[3] dynamic-tags-list：items 都是開放的（沒有拒絕清單裡的）、denied 列出站上被擋的標籤與原因（有 shortcode 就在裡面）、groups 標開放與否、附用法',
		static function () use ( $e_call, $e_json ) {
			$r      = $e_call( 'dynamic-tags-list', [ 'per_page' => 100 ] );
			$d      = $r['data'];
			$names  = array_column( (array) ( $d['items'] ?? [] ), 'name' );
			$denied = array_column( (array) ( $d['denied'] ?? [] ), 'reason', 'name' );
			$bad    = array_values( array_intersect( $names, array_keys( YSElementorDynamic::DENIED_TAGS ) ) );
			$closed = array_values( array_filter( (array) ( $d['items'] ?? [] ), static fn( $i ): bool => true !== ( $i['allowed'] ?? null ) ) );
			$ok     = ! $r['error'] && [] !== $names && [] === $bad && [] === $closed && [] !== (array) ( $d['groups'] ?? [] )
				&& ( ! YSElementorDynamic::tag( 'shortcode' ) || ( isset( $denied['shortcode'] ) && '' !== $denied['shortcode'] ) )
				&& false !== strpos( (string) ( $d['usage'] ?? '' ), 'element-set-content' );
			return $ok ? true : $e_json( [ $r['code'], $r['text'] ] );
		}
	);
	$e_try(
		'[3] dynamic-tags-list 篩選：group=acf 只回 ACF 群組；search 比對名稱；include_denied 把拒絕的放進 items（allowed=false 附原因）',
		static function () use ( $e_call, $e_json ) {
			$a  = $e_call( 'dynamic-tags-list', [ 'group' => 'acf' ] );
			$s  = $e_call( 'dynamic-tags-list', [ 'search' => 'title' ] );
			$i  = $e_call( 'dynamic-tags-list', [ 'include_denied' => true, 'per_page' => 100 ] );
			$ag = array_unique( array_column( (array) ( $a['data']['items'] ?? [] ), 'group' ) );
			$sn = array_values( array_filter( (array) ( $s['data']['items'] ?? [] ), static fn( $x ): bool => false === stripos( (string) ( $x['name'] ?? '' ) . ' ' . (string) ( $x['title'] ?? '' ), 'title' ) ) );
			$in = [];
			foreach ( (array) ( $i['data']['items'] ?? [] ) as $item ) {
				$in[ $item['name'] ] = $item;
			}
			$sh = YSElementorDynamic::tag( 'shortcode' ) ? ( $in['shortcode'] ?? [] ) : [ 'allowed' => false, 'reason' => 'x' ];
			$ok = ! $a['error'] && ( [] === $ag || [ 'acf' ] === array_values( $ag ) )
				&& ! $s['error'] && [] !== (array) ( $s['data']['items'] ?? [] ) && [] === $sn
				&& ! $i['error'] && false === ( $sh['allowed'] ?? null ) && '' !== (string) ( $sh['reason'] ?? '' );
			return $ok ? true : $e_json( [ $ag, $sn, $sh, $a['code'], $s['code'], $i['code'] ] );
		}
	);
	$e_try(
		'[3] 標籤明細 acf-text：key 是欄位設定（必填），choices 有 field_key:欄位名稱的文字欄位、沒有圖片欄位；acf-image 相反',
		static function () use ( $e_call, $e_json, $e_has_acf, $e_acf_text, $e_acf_img ) {
			if ( ! $e_has_acf || ! YSElementorDynamic::tag( 'acf-text' ) || ! YSElementorDynamic::tag( 'acf-image' ) ) {
				return [ 'skip' => '沒有 ACF 或 Elementor Pro 的 ACF 標籤' ];
			}
			$t    = $e_call( 'dynamic-tags-list', [ 'tag' => 'acf-text' ] );
			$m    = $e_call( 'dynamic-tags-list', [ 'tag' => 'acf-image' ] );
			$key  = static function ( array $d ): array {
				foreach ( (array) ( $d['settings'] ?? [] ) as $s ) {
					if ( 'key' === ( $s['name'] ?? '' ) ) {
						return $s;
					}
				}
				return [];
			};
			$tk   = $key( $t['data'] );
			$mk   = $key( $m['data'] );
			$tv   = array_column( (array) ( $tk['choices'] ?? [] ), 'value' );
			$mv   = array_column( (array) ( $mk['choices'] ?? [] ), 'value' );
			$ok   = ! $t['error'] && 'acf' === ( $tk['field'] ?? '' ) && true === ( $tk['required'] ?? null ) && in_array( $e_acf_text, $tv, true ) && ! in_array( $e_acf_img, $tv, true )
				&& ! $m['error'] && in_array( $e_acf_img, $mv, true ) && ! in_array( $e_acf_text, $mv, true ) && true === ( $t['data']['allowed'] ?? null );
			return $ok ? true : $e_json( [ $tk, $mk ] );
		}
	);
	$e_try(
		'[3] 標籤明細 jet-post-custom-field：meta_field 的 choices 有 JetEngine 文章欄位、沒有使用者欄位（first_name）；jet-post-custom-image 的 img_field 只列媒體欄位與精選圖片',
		static function () use ( $e_call, $e_json, $e_has_jet ) {
			if ( ! $e_has_jet || ! YSElementorDynamic::tag( 'jet-post-custom-field' ) ) {
				return [ 'skip' => '沒有 JetEngine 的文章欄位標籤' ];
			}
			$f   = $e_call( 'dynamic-tags-list', [ 'tag' => 'jet-post-custom-field' ] );
			$i   = $e_call( 'dynamic-tags-list', [ 'tag' => 'jet-post-custom-image' ] );
			$get = static function ( array $d, string $name ): array {
				foreach ( (array) ( $d['settings'] ?? [] ) as $s ) {
					if ( $name === ( $s['name'] ?? '' ) ) {
						return array_column( (array) ( $s['choices'] ?? [] ), 'value' );
					}
				}
				return [ 'ysmcp03-not-found' ];
			};
			$fv  = $get( $f['data'], 'meta_field' );
			$iv  = $i['error'] ? [] : $get( $i['data'], 'img_field' );
			$ok  = ! $f['error'] && in_array( 'ysmcp03_140e_jet', $fv, true ) && ! in_array( 'first_name', $fv, true ) && ! in_array( 'description', $fv, true )
				&& ( $i['error'] || ( in_array( 'ysmcp03_140e_jimg', $iv, true ) && ! in_array( 'ysmcp03_140e_jet', $iv, true ) ) );
			return $ok ? true : $e_json( [ $fv, $iv, $f['code'] ] );
		}
	);
	$e_try(
		'[3] 標籤明細：post-custom-field 的 custom_key、jet-object-property 的 custom_object_prop 標 denied；jet-object-property 的 object_prop 只列文章與分類欄位；shortcode 明細 allowed=false；不存在的標籤 dynamic_tag_unknown',
		static function () use ( $e_call, $e_json ) {
			$find = static function ( array $d, string $name ): array {
				foreach ( (array) ( $d['settings'] ?? [] ) as $s ) {
					if ( $name === ( $s['name'] ?? '' ) ) {
						return $s;
					}
				}
				return [];
			};
			$out = [];
			$ok  = true;
			if ( YSElementorDynamic::tag( 'post-custom-field' ) ) {
				$p          = $e_call( 'dynamic-tags-list', [ 'tag' => 'post-custom-field' ] );
				$out['pcf'] = $find( $p['data'], 'custom_key' );
				$ok         = $ok && '' !== (string) ( $out['pcf']['denied'] ?? '' );
			}
			if ( YSElementorDynamic::tag( 'jet-object-property' ) ) {
				$j          = $e_call( 'dynamic-tags-list', [ 'tag' => 'jet-object-property' ] );
				$out['jop'] = [ $find( $j['data'], 'custom_object_prop' ), array_keys( (array) ( $find( $j['data'], 'object_prop' )['options'] ?? [] ) ) ];
				$ok         = $ok && '' !== (string) ( $out['jop'][0]['denied'] ?? '' ) && [] === array_diff( $out['jop'][1], [ 'post_id', 'post_title', 'post_name', 'post_type', 'post_date', 'post_modified', 'post_content', 'post_excerpt', 'post_status', 'term_id', 'name', 'slug', 'description', 'count', 'parent' ] );
			}
			if ( YSElementorDynamic::tag( 'shortcode' ) ) {
				$s         = $e_call( 'dynamic-tags-list', [ 'tag' => 'shortcode' ] );
				$out['sc'] = [ $s['data']['allowed'] ?? null, $s['data']['reason'] ?? '' ];
				$ok        = $ok && false === $out['sc'][0] && '' !== $out['sc'][1];
			}
			$u          = $e_call( 'dynamic-tags-list', [ 'tag' => 'ysmcp03-nope' ] );
			$out['unk'] = $u['code'];
			$ok         = $ok && $u['error'] && 'dynamic_tag_unknown' === $u['code'];
			return $ok ? true : $e_json( $out );
		}
	);

	// ═══════════════ 4. set-content 綁定、讀回、渲染 ═══════════════
	$e_pro = $e_has( [ 'post-title', 'post-url', 'post-custom-field' ] );
	$e_try(
		'[4] set-content 綁 ACF 文字（acf-text）到標題：成功、回傳 dynamic 摘要；存進去的 __dynamic__ 是一個 acf-text 標籤、key 照送的',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_has_acf, $e_acf_text ) {
			if ( ! $e_has_acf || ! YSElementorDynamic::tag( 'acf-text' ) ) {
				return [ 'skip' => '沒有 ACF 或 Elementor Pro 的 ACF 標籤' ];
			}
			$r    = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h1', 'dynamic' => [ 'title' => [ 'tag' => 'acf-text', 'settings' => [ 'key' => $e_acf_text ] ] ] ] + $e_lock( $e_page ) );
			$dyn  = $e_dyn( $e_page, 'e140h1' );
			$back = YSElementorDynamic::parse( $dyn['title'] ?? null );
			$ok   = ! $r['error'] && 'acf-text' === ( $r['data']['dynamic']['title']['tag'] ?? '' ) && is_array( $back ) && 'acf-text' === $back['name'] && [ 'key' => $e_acf_text ] === $back['settings']
				&& [ 'title' ] === array_keys( $dyn );
			return $ok ? true : $e_json( [ $r['code'], $r['text'], $dyn ] );
		}
	);
	$e_try(
		'[4] set-content 綁 JetEngine 文章欄位（jet-post-custom-field）到標題：存進去讀得回',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_has_jet ) {
			if ( ! $e_has_jet || ! YSElementorDynamic::tag( 'jet-post-custom-field' ) ) {
				return [ 'skip' => '沒有 JetEngine 的文章欄位標籤' ];
			}
			$r    = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h2', 'dynamic' => [ 'title' => [ 'tag' => 'jet-post-custom-field', 'settings' => [ 'meta_field' => 'ysmcp03_140e_jet' ] ] ] ] + $e_lock( $e_page ) );
			$back = YSElementorDynamic::parse( $e_dyn( $e_page, 'e140h2' )['title'] ?? null );
			$ok   = ! $r['error'] && is_array( $back ) && 'jet-post-custom-field' === $back['name'] && [ 'meta_field' => 'ysmcp03_140e_jet' ] === $back['settings'];
			return $ok ? true : $e_json( [ $r['code'], $r['text'], $back ] );
		}
	);
	$e_try(
		'[4] set-content 綁文章標題（post-title，before 前綴）、按鈕連結（post-url）與按鈕文字（post-custom-field 的 key）一次兩個；圖片綁 acf-image（fallback 給媒體庫附件，伺服器補網址）',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_pro, $e_att, $e_has_acf, $e_acf_img ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$a  = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'dynamic' => [ 'title' => [ 'tag' => 'post-title', 'settings' => [ 'before' => 'ysmcp03前:' ] ] ] ] + $e_lock( $e_page ) );
			$b  = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140b1', 'dynamic' => [ 'link' => [ 'tag' => 'post-url' ], 'text' => [ 'tag' => 'post-custom-field', 'settings' => [ 'key' => 'ysmcp03_140e_plain' ] ] ] ] + $e_lock( $e_page ) );
			$c  = $e_has_acf && YSElementorDynamic::tag( 'acf-image' ) ? $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140i1', 'dynamic' => [ 'image' => [ 'tag' => 'acf-image', 'settings' => [ 'key' => $e_acf_img, 'fallback' => [ 'id' => $e_att ] ] ] ] ] + $e_lock( $e_page ) ) : null;
			$h3 = YSElementorDynamic::parse( $e_dyn( $e_page, 'e140h3' )['title'] ?? null );
			$bd = $e_dyn( $e_page, 'e140b1' );
			$bl = YSElementorDynamic::parse( $bd['link'] ?? null );
			$bt = YSElementorDynamic::parse( $bd['text'] ?? null );
			$im = null === $c ? null : YSElementorDynamic::parse( $e_dyn( $e_page, 'e140i1' )['image'] ?? null );
			$ok = ! $a['error'] && ! $b['error'] && 'post-title' === ( $h3['name'] ?? '' ) && 'ysmcp03前:' === ( $h3['settings']['before'] ?? '' )
				&& 'post-url' === ( $bl['name'] ?? '' ) && 'post-custom-field' === ( $bt['name'] ?? '' ) && 'ysmcp03_140e_plain' === ( $bt['settings']['key'] ?? '' )
				&& 2 === count( (array) ( $b['data']['dynamic'] ?? [] ) )
				&& ( null === $c || ( ! $c['error'] && 'acf-image' === ( $im['name'] ?? '' ) && $e_att === ( $im['settings']['fallback']['id'] ?? 0 ) && (string) wp_get_attachment_url( $e_att ) === ( $im['settings']['fallback']['url'] ?? '' ) ) );
			return $ok ? true : $e_json( [ $a['code'], $a['text'], $b['code'], $b['text'], $c, $h3, $bl, $bt, $im ] );
		}
	);
	$e_try(
		'[4] 前台渲染（Elementor get_builder_content）：標題顯示 ACF 值、JetEngine 值、「前綴＋頁面標題」，按鈕顯示一般 meta、連到這頁網址；靜態文字被標籤取代；原本就有的標籤照常顯示頁面標題',
		static function () use ( $e_render, $e_page, $e_pro, $e_has_acf, $e_has_jet, $e_json ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$html  = $e_render( $e_page );
			$title = get_the_title( $e_page );
			$want  = [
				'pre'   => 'ysmcp03前:' . $title,
				'plain' => 'ysmcp03 一般 meta',
				'url'   => esc_url( (string) get_permalink( $e_page ) ),
			];
			if ( $e_has_acf && YSElementorDynamic::tag( 'acf-text' ) ) {
				$want['acf'] = 'ysmcp03 ACF 值';
			}
			if ( $e_has_jet && YSElementorDynamic::tag( 'jet-post-custom-field' ) ) {
				$want['jet'] = 'ysmcp03 Jet 值';
			}
			$miss = array_keys( array_filter( $want, static fn( string $w ): bool => false === strpos( $html, $w ) ) );
			$gone = array_values( array_filter( [ 'ysmcp03 靜態一', 'ysmcp03 靜態二', 'ysmcp03 靜態三', 'ysmcp03 按鈕', 'ysmcp03 既有' ], static fn( string $w ): bool => false !== strpos( $html, $w ) ) );
			if ( ! ( $e_has_acf && YSElementorDynamic::tag( 'acf-text' ) ) ) {
				$gone = array_values( array_diff( $gone, [ 'ysmcp03 靜態一' ] ) );
			}
			if ( ! ( $e_has_jet && YSElementorDynamic::tag( 'jet-post-custom-field' ) ) ) {
				$gone = array_values( array_diff( $gone, [ 'ysmcp03 靜態二' ] ) );
			}
			$ok = '' !== $html && [] === $miss && [] === $gone && substr_count( $html, $title ) >= 2;
			return $ok ? true : $e_json( [ $miss, $gone, mb_substr( wp_strip_all_tags( $html ), 0, 600 ) ] );
		}
	);

	// ═══════════════ 5. 重送、element-get、widget-schema ═══════════════
	$e_try(
		'[5] 同樣的綁定重送：成功、__dynamic__ 字串完全一樣（標籤 ID 沿用）',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$before = $e_dyn( $e_page, 'e140h3' )['title'] ?? '';
			$r      = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'dynamic' => [ 'title' => [ 'tag' => 'post-title', 'settings' => [ 'before' => 'ysmcp03前:' ] ] ] ] + $e_lock( $e_page ) );
			$after  = $e_dyn( $e_page, 'e140h3' )['title'] ?? '';
			return ! $r['error'] && '' !== $before && $before === $after ? true : $e_json( [ $r['code'], $r['text'], $before, $after ] );
		}
	);
	$e_try(
		'[5] element-get 回 dynamic：{ title: { tag, settings } }，settings.__dynamic__ 原始字串也在；沒綁的元素 dynamic 是空物件',
		static function () use ( $e_call, $e_json, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$a  = $e_call( 'element-get', [ 'post_id' => $e_page, 'element_id' => 'e140h3' ] );
			$b  = $e_call( 'element-get', [ 'post_id' => $e_page, 'element_id' => 'e140t1' ] );
			$ok = ! $a['error'] && 'post-title' === ( $a['data']['dynamic']['title']['tag'] ?? '' ) && 'ysmcp03前:' === ( $a['data']['dynamic']['title']['settings']['before'] ?? '' )
				&& is_string( $a['data']['settings']['__dynamic__']['title'] ?? null )
				&& ! $b['error'] && false !== strpos( $b['text'], '"dynamic":{}' );
			return $ok ? true : $e_json( [ $a['data']['dynamic'] ?? null, $a['code'], $b['code'], mb_substr( $b['text'], 0, 300 ) ] );
		}
	);
	$e_try(
		'[5] widget-schema：heading 的 title 標 dynamic（含 text），header_size 沒有；樣式分頁的控制項不標 dynamic',
		static function () use ( $e_call, $e_json ) {
			$c   = $e_call( 'widget-schema', [ 'widget' => 'heading' ] );
			$s   = $e_call( 'widget-schema', [ 'widget' => 'heading', 'tab' => 'style' ] );
			$by  = array_column( (array) ( $c['data']['controls'] ?? [] ), null, 'name' );
			$sty = array_filter( (array) ( $s['data']['controls'] ?? [] ), static fn( $x ): bool => isset( $x['dynamic'] ) );
			$ok  = ! $c['error'] && in_array( 'text', (array) ( $by['title']['dynamic'] ?? [] ), true ) && ! isset( $by['header_size']['dynamic'] ) && ! $s['error'] && [] === $sty;
			return $ok ? true : $e_json( [ $by['title'] ?? null, $by['header_size'] ?? null, array_column( $sty, 'name' ) ] );
		}
	);

	// ═══════════════ 6. 拒絕 ═══════════════
	$e_hash6  = md5( $e_raw( $e_page ) );
	$e_cases  = [
		[ '直接寫 settings.__dynamic__', 'e140t1', [ 'settings' => [ '__dynamic__' => [ 'editor' => '[elementor-tag id="x" name="post-title" settings="%7B%7D"]' ] ] ], [ 'unknown_control' ], [] ],
		[ '不存在的標籤', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'ysmcp03-nope' ] ] ], [ 'dynamic_tag_unknown' ], [] ],
		[ '短碼標籤 shortcode', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'shortcode', 'settings' => [ 'shortcode' => '[ysmcp03]' ] ] ] ], [ 'dynamic_tag_denied' ], [ 'shortcode' ] ],
		[ '網址參數 request-arg', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'request-arg' ] ] ], [ 'dynamic_tag_denied' ], [ 'request-arg' ] ],
		[ '登入者資料 user-info', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'user-info' ] ] ], [ 'dynamic_tag_denied' ], [ 'user-info' ] ],
		[ '作者群組 author-name', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'author-name' ] ] ], [ 'dynamic_group_denied' ], [ 'author-name' ] ],
		[ 'JetEngine 巨集 jet-macros', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-macros' ] ] ], [ 'dynamic_tag_denied' ], [ 'jet-macros' ] ],
		[ '不支援動態的控制項 header_size', 'e140h1', [ 'dynamic' => [ 'header_size' => [ 'tag' => 'post-title' ] ] ], [ 'dynamic_not_supported' ], [ 'post-title' ] ],
		[ '不存在的控制項', 'e140h1', [ 'dynamic' => [ 'ysmcp03_nope' => [ 'tag' => 'post-title' ] ] ], [ 'dynamic_not_supported' ], [ 'post-title' ] ],
		[ '分類不合：文字標籤套連結', 'e140b1', [ 'dynamic' => [ 'link' => [ 'tag' => 'post-title' ] ] ], [ 'dynamic_category_mismatch' ], [ 'post-title' ] ],
		[ '分類不合：網址標籤套標題', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-url' ] ] ], [ 'dynamic_category_mismatch' ], [ 'post-url' ] ],
		[ '標籤沒有的設定', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => [ 'ysmcp03' => 'x' ] ] ] ], [ 'dynamic_setting_unknown' ], [ 'post-title' ] ],
		[ '不開放的設定 custom_key', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field', 'settings' => [ 'custom_key' => 'ysmcp03_140e_plain' ] ] ] ], [ 'dynamic_setting_denied' ], [ 'post-custom-field' ] ],
		[ '不開放的設定 custom_object_prop', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-object-property', 'settings' => [ 'custom_object_prop' => 'user_pass' ] ] ] ], [ 'dynamic_setting_denied' ], [ 'jet-object-property' ] ],
		[ '只開放部分選項：object_prop=user_email', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-object-property', 'settings' => [ 'object_prop' => 'user_email' ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'jet-object-property' ] ],
		[ '只開放部分選項：object_context=current_user', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-object-property', 'settings' => [ 'object_context' => 'current_user' ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'jet-object-property' ] ],
		[ '選單不在選項裡', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-date', 'settings' => [ 'type' => 'ysmcp03' ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'post-date' ] ],
		[ '不支援的設定型別（搜尋選單）', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'woocommerce-product-title-tag', 'settings' => [ 'product_id' => 1 ] ] ] ], [ 'dynamic_setting_unsupported' ], [ 'woocommerce-product-title-tag' ] ],
		[ 'ACF 欄位不存在', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'acf-text', 'settings' => [ 'key' => 'field_ysmcp03_nope:x' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'acf-text' ] ],
		[ 'ACF key 格式不對', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'acf-text', 'settings' => [ 'key' => 'ysmcp03_140e_text' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'acf-text' ] ],
		[ 'ACF 欄位名稱對不上', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'acf-text', 'settings' => [ 'key' => 'field_ysmcp03_140e_text:wrong' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'acf-text' ] ],
		[ 'ACF 欄位類型不合（圖片標籤選文字欄位）', 'e140i1', [ 'dynamic' => [ 'image' => [ 'tag' => 'acf-image', 'settings' => [ 'key' => $e_acf_text ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'acf-image' ] ],
		[ 'ACF 沒給欄位', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'acf-text' ] ] ], [ 'dynamic_field_required' ], [ 'acf-text' ] ],
		[ 'JetEngine 欄位不存在', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-post-custom-field', 'settings' => [ 'meta_field' => 'ysmcp03_nope' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'jet-post-custom-field' ] ],
		[ 'JetEngine 使用者欄位 first_name', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-post-custom-field', 'settings' => [ 'meta_field' => 'first_name' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'jet-post-custom-field' ] ],
		[ 'JetEngine 欄位類型不合（圖片標籤選文字欄位）', 'e140i1', [ 'dynamic' => [ 'image' => [ 'tag' => 'jet-post-custom-image', 'settings' => [ 'img_field' => 'ysmcp03_140e_jet' ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'jet-post-custom-image' ] ],
		[ 'JetEngine 圖片情境 current_user', 'e140i1', [ 'dynamic' => [ 'image' => [ 'tag' => 'jet-post-custom-image', 'settings' => [ 'img_field' => 'ysmcp03_140e_jimg', 'object_context' => 'current_user' ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'jet-post-custom-image' ] ],
		[ 'JetEngine 沒給欄位', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-post-custom-field' ] ] ], [ 'dynamic_field_required' ], [ 'jet-post-custom-field' ] ],
		[ 'meta 鍵：私有鍵（底線開頭）', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field', 'settings' => [ 'key' => '_ysmcp03_140e_text' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'post-custom-field' ] ],
		[ 'meta 鍵：個資（email）', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field', 'settings' => [ 'key' => 'ysmcp03_140e_email' ] ] ] ], [ 'dynamic_field_denied' ], [ 'post-custom-field' ] ],
		[ 'meta 鍵：秘密（api_key）', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field', 'settings' => [ 'key' => 'ysmcp03_140e_api_key' ] ] ] ], [ 'dynamic_field_denied' ], [ 'post-custom-field' ] ],
		[ 'meta 鍵：站上沒有', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field', 'settings' => [ 'key' => 'ysmcp03_140e_missing' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'post-custom-field' ] ],
		[ 'meta 鍵：沒給', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field' ] ] ], [ 'dynamic_field_required' ], [ 'post-custom-field' ] ],
		[ 'HTML 規則：<script>', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => [ 'before' => '<script>alert(1)</script>' ] ] ] ], [ 'unsafe_html', 'ys_mcp_unsafe_html' ], [ 'post-title' ] ],
		[ 'HTML 規則：javascript: 網址', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => [ 'fallback' => 'javascript:alert(1)' ] ] ] ], [ 'unsafe_html', 'ys_mcp_unsafe_html' ], [ 'post-title' ] ],
		[ '文字太長', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => [ 'before' => str_repeat( 'a', 1001 ) ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'post-title' ] ],
		[ '同一個控制項同時在 settings 與 dynamic', 'e140t1', [ 'settings' => [ 'editor' => '<p>x</p>' ], 'dynamic' => [ 'editor' => [ 'tag' => 'post-title' ] ] ], [ 'dynamic_conflict' ], [ 'post-title' ] ],
		[ '移除沒綁的控制項', 'e140t1', [ 'dynamic' => [ 'editor' => null ] ], [ 'dynamic_not_set' ], [] ],
		[ 'fallback 媒體不是附件', 'e140i1', [ 'dynamic' => [ 'image' => [ 'tag' => 'acf-image', 'settings' => [ 'key' => $e_acf_img, 'fallback' => [ 'id' => 999999999 ] ] ] ] ], [ 'bad_media' ], [ 'acf-image' ] ],
		[ 'settings 跟 dynamic 都沒給', 'e140t1', [], [ 'ys_mcp_nothing_to_update', 'invalid_input', 'ys_mcp_invalid_input', 'ability_invalid_input' ], [] ],
	];
	foreach ( $e_cases as [ $e_label, $e_eid, $e_args, $e_codes, $e_need ] ) {
		$e_try(
			'[6] 拒絕：' . $e_label . ' → ' . implode( '／', $e_codes ),
			static function () use ( $e_call, $e_json, $e_lock, $e_page, $e_eid, $e_args, $e_codes, $e_need, $e_has, $e_has_acf, $e_has_jet ) {
				if ( [] !== $e_need && ! $e_has( $e_need ) ) {
					return [ 'skip' => '站上沒有標籤 ' . implode( '、', $e_need ) ];
				}
				if ( ( in_array( 'acf-text', $e_need, true ) || in_array( 'acf-image', $e_need, true ) ) && ! $e_has_acf ) {
					return [ 'skip' => '沒有 ACF' ];
				}
				if ( [] !== preg_grep( '/^jet-/', $e_need ) && ! $e_has_jet ) {
					return [ 'skip' => '沒有 JetEngine' ];
				}
				$before = md5( (string) get_post_meta( $e_page, '_elementor_data', true ) );
				$r      = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => $e_eid ] + $e_args + $e_lock( $e_page ) );
				wp_cache_delete( $e_page, 'post_meta' );
				$after = md5( (string) get_post_meta( $e_page, '_elementor_data', true ) );
				$ok    = $r['error'] && in_array( $r['code'], $e_codes, true ) && $before === $after && '' !== $r['text'];
				return $ok ? true : $e_json( [ $r['code'], mb_substr( $r['text'], 0, 400 ), $before === $after ] );
			}
		);
	}
	$e_try(
		'[6] 拒絕：filter 加擋的標籤（post-title）→ dynamic_tag_denied，訊息帶站方給的原因',
		static function () use ( $e_call, $e_json, $e_lock, $e_page ) {
			if ( ! YSElementorDynamic::tag( 'post-title' ) ) {
				return [ 'skip' => '沒有 post-title' ];
			}
			$add = static fn() => [ 'post-title' => 'ysmcp03 站方擋' ];
			add_filter( 'ys_mcp_elementor_dynamic_denied_tags', $add );
			try {
				$r = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title' ] ] ] + $e_lock( $e_page ) );
			} finally {
				remove_filter( 'ys_mcp_elementor_dynamic_denied_tags', $add );
			}
			return $r['error'] && 'dynamic_tag_denied' === $r['code'] && false !== strpos( $r['text'], 'ysmcp03 站方擋' ) ? true : $e_json( [ $r['code'], $r['text'] ] );
		}
	);
	$e_try(
		'[6] 格式不對（binding 多了鍵）在 schema 就擋、超過 20 個綁定在 schema 就擋；核准前驗證（validate_set_content）也擋 dynamic_invalid',
		static function () use ( $e_call, $e_json, $e_lock, $e_page ) {
			$many = [];
			for ( $i = 0; $i < 21; $i++ ) {
				$many[ 'c' . $i ] = [ 'tag' => 'post-title' ];
			}
			$a  = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'ysmcp03' => 1 ] ] ] + $e_lock( $e_page ) );
			$b  = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => $many ] + $e_lock( $e_page ) );
			$c  = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post title' ] ] ] + $e_lock( $e_page ) );
			$v  = YSElementorWriteTools::validate_set_content( [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'ysmcp03' => 1 ] ] ] + $e_lock( $e_page ) );
			$ok = $a['error'] && $b['error'] && $c['error'] && is_wp_error( $v ) && 'dynamic_invalid' === $v->get_error_code();
			return $ok ? true : $e_json( [ $a['code'], $b['code'], $c['code'], $v ] );
		}
	);
	$e_try(
		'[6] 拒絕的請求都沒有寫入（頁面的 _elementor_data 跟拒絕測項開始前一樣）、沒有開核准單',
		static function () use ( $e_raw, $e_page, $e_hash6, $e_count_approvals, $e_agent ) {
			return md5( $e_raw( $e_page ) ) === $e_hash6 && 0 === $e_count_approvals( $e_agent ) ? true : 'hash 或核准單數不對';
		}
	);

	// ═══════════════ 7. 移除、固定值提醒、舊鎖 ═══════════════
	$e_try(
		'[7] 綁著標籤時改固定值：成功但提醒「綁著動態標籤」；__dynamic__ 不動',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$before = $e_dyn( $e_page, 'e140h3' );
			$r      = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'settings' => [ 'title' => 'ysmcp03 靜態三改' ] ] + $e_lock( $e_page ) );
			$warn   = implode( ' ', (array) ( $r['data']['warnings'] ?? [] ) );
			$ok     = ! $r['error'] && false !== strpos( $warn, '綁著動態標籤' ) && $before === $e_dyn( $e_page, 'e140h3' );
			return $ok ? true : $e_json( [ $r['code'], $warn ] );
		}
	);
	$e_try(
		'[7] 移除（null）：h3 的 title 拿掉，元素沒有別的綁定時整個 __dynamic__ 鍵拿掉；回傳摘要是 null；前台改回顯示固定值',
		static function () use ( $e_call, $e_json, $e_lock, $e_node, $e_page, $e_pro, $e_render ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$r    = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'dynamic' => [ 'title' => null ] ] + $e_lock( $e_page ) );
			$node = $e_node( $e_page, 'e140h3' );
			$html = $e_render( $e_page );
			$ok   = ! $r['error'] && array_key_exists( 'title', (array) ( $r['data']['dynamic'] ?? [] ) ) && null === $r['data']['dynamic']['title']
				&& ! array_key_exists( '__dynamic__', (array) ( $node['settings'] ?? [] ) ) && 'ysmcp03 靜態三改' === ( $node['settings']['title'] ?? '' )
				&& false !== strpos( $html, 'ysmcp03 靜態三改' ) && false === strpos( $html, 'ysmcp03前:' );
			return $ok ? true : $e_json( [ $r['code'], $r['text'], $node['settings'] ?? null ] );
		}
	);
	$e_try(
		'[7] 移除其中一個：按鈕拿掉 link，text 還在',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$r   = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140b1', 'dynamic' => [ 'link' => null ] ] + $e_lock( $e_page ) );
			$dyn = $e_dyn( $e_page, 'e140b1' );
			return ! $r['error'] && [ 'text' ] === array_keys( $dyn ) ? true : $e_json( [ $r['code'], $dyn ] );
		}
	);
	$e_try(
		'[7] 舊的鎖（上一版的 hash）→ content_changed，沒有寫入',
		static function () use ( $e_call, $e_json, $e_lock, $e_raw, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$old    = $e_lock( $e_page );
			$r1     = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'dynamic' => [ 'title' => [ 'tag' => 'post-title' ] ] ] + $old );
			$before = $e_raw( $e_page );
			$r2     = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'dynamic' => [ 'title' => null ] ] + $old );
			$ok     = ! $r1['error'] && $r2['error'] && 'content_changed' === $r2['code'] && $before === $e_raw( $e_page );
			return $ok ? true : $e_json( [ $r1['code'], $r2['code'] ] );
		}
	);

	// ═══════════════ 8. 存檔被改掉 → 還原 ═══════════════
	// 模擬其他外掛在 Elementor 存檔時把 __dynamic__ 拿掉（只對這兩份測試文件）。
	$e_strip = static function ( $data, $document ) use ( &$e_page, &$e_list ) {
		$walk = static function ( array $els ) use ( &$walk ): array {
			foreach ( $els as $i => $el ) {
				if ( is_array( $el ) ) {
					unset( $el['settings']['__dynamic__'] );
					if ( isset( $el['elements'] ) && is_array( $el['elements'] ) ) {
						$el['elements'] = $walk( $el['elements'] );
					}
					$els[ $i ] = $el;
				}
			}
			return $els;
		};
		$id = is_object( $document ) && method_exists( $document, 'get_main_id' ) ? (int) $document->get_main_id() : 0;
		if ( in_array( $id, [ $e_page, $e_list ], true ) && isset( $data['elements'] ) && is_array( $data['elements'] ) ) {
			$data['elements'] = $walk( $data['elements'] );
		}
		return $data;
	};
	$e_try(
		'[8] set-content：存檔被改掉、讀回對不上 → verify_failed，_elementor_data 還原成改之前',
		static function () use ( $e_call, $e_json, $e_lock, $e_raw, $e_page, $e_strip, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$before = $e_raw( $e_page );
			add_filter( 'elementor/document/save/data', $e_strip, 10, 2 );
			try {
				$r = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title' ] ] ] + $e_lock( $e_page ) );
			} finally {
				remove_filter( 'elementor/document/save/data', $e_strip, 10 );
			}
			$ok = $r['error'] && 'verify_failed' === $r['code'] && false !== strpos( $r['text'], '還原' ) && $before === $e_raw( $e_page );
			return $ok ? true : $e_json( [ $r['code'], $r['text'] ] );
		}
	);
	$e_try(
		'[8] element-insert：同樣情況 → verify_failed，頁面還原、沒有多出元素',
		static function () use ( $e_call, $e_json, $e_lock, $e_raw, $e_page, $e_strip, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$before = $e_raw( $e_page );
			add_filter( 'elementor/document/save/data', $e_strip, 10, 2 );
			try {
				$r = $e_call( 'element-insert', [ 'post_id' => $e_page, 'parent_id' => 'e140c1', 'element' => [ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 插入' ], 'dynamic' => [ 'title' => [ 'tag' => 'post-title' ] ] ] ] + $e_lock( $e_page ) );
			} finally {
				remove_filter( 'elementor/document/save/data', $e_strip, 10 );
			}
			$ok = $r['error'] && 'verify_failed' === $r['code'] && $before === $e_raw( $e_page );
			return $ok ? true : $e_json( [ $r['code'], $r['text'] ] );
		}
	);

	// ═══════════════ 9. 核准流程 ═══════════════
	$e_try(
		'[9] 授權設「要核准」：set-content 帶 dynamic 開核准單、預覽列出「動態：editor」與標籤；核准後原樣重送就寫入',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_use, $e_all, $e_approve, $e_count_approvals, $e_agent, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$e_use( [ 'ys-mcp/elementor-element-set-content' => 'approval' ] + $e_all( 'auto' ) );
			try {
				$args = [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => [ 'after' => ' ysmcp03後' ] ] ] ] + $e_lock( $e_page );
				$a    = $e_call( 'element-set-content', $args );
				$id   = $a['approval_id'];
				$row  = $id > 0 ? YSApprovalRepository::find( $id ) : null;
				$prev = is_array( $row ) ? YSApprovalPreview::decode( (string) ( $row['human_preview'] ?? '' ) ) : null;
				$rows = wp_json_encode( $prev, JSON_UNESCAPED_UNICODE );
				$mid  = $e_dyn( $e_page, 'e140t1' );
				if ( $id > 0 ) {
					$e_approve( $id );
				}
				$b   = $e_call( 'element-set-content', $args + [ YSToolCatalog::APPROVAL_ARG => $id ] );
				$got = YSElementorDynamic::parse( $e_dyn( $e_page, 'e140t1' )['editor'] ?? null );
			} finally {
				$e_use( $e_all( 'auto' ) );
			}
			$ok = $a['error'] && 'approval_required' === $a['code'] && $id > 0 && [] === $mid
				&& false !== strpos( (string) $rows, '動態：editor' ) && false !== strpos( (string) $rows, 'post-title' )
				&& ! $b['error'] && 'post-title' === ( $got['name'] ?? '' ) && ' ysmcp03後' === ( $got['settings']['after'] ?? '' ) && 1 === $e_count_approvals( $e_agent );
			return $ok ? true : $e_json( [ $a['code'], $id, $rows, $b['code'], $b['text'], $got ] );
		}
	);
	$e_try(
		'[9] 核准前驗證：dynamic 有錯時不開核准單，直接回錯誤代碼',
		static function () use ( $e_call, $e_json, $e_lock, $e_page, $e_use, $e_all, $e_count_approvals, $e_agent ) {
			$e_use( [ 'ys-mcp/elementor-element-set-content' => 'approval' ] + $e_all( 'auto' ) );
			try {
				$before = $e_count_approvals( $e_agent );
				$r      = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'ysmcp03-nope' ] ] ] + $e_lock( $e_page ) );
				$after  = $e_count_approvals( $e_agent );
			} finally {
				$e_use( $e_all( 'auto' ) );
			}
			return $r['error'] && 'dynamic_tag_unknown' === $r['code'] && $before === $after ? true : $e_json( [ $r['code'], $before, $after ] );
		}
	);

	// ═══════════════ 10. 權限 ═══════════════
	$e_try(
		'[10] 沒登入（使用者 0）不能列標籤；投稿者（ysmcp03-140e-contrib）可以列標籤，但不能用 set-content 改別人的頁',
		static function () use ( $e_json, $e_page, $e_admin, &$e_users ) {
			$uid = wp_insert_user(
				[
					'user_login' => 'ysmcp03-140e-contrib',
					'user_pass'  => wp_generate_password( 24 ),
					'user_email' => 'ysmcp03-140e-contrib@example.invalid',
					'role'       => 'contributor',
				]
			);
			if ( is_wp_error( $uid ) ) {
				return '建立投稿者失敗：' . $uid->get_error_message();
			}
			$e_users[] = (int) $uid;
			try {
				wp_set_current_user( 0 );
				$anon = YSElementorPermission::general();
				wp_set_current_user( (int) $uid );
				$gen  = YSElementorPermission::general();
				$edit = YSElementorPermission::edit( [ 'post_id' => $e_page ] );
			} finally {
				wp_set_current_user( $e_admin );
			}
			$ok = is_wp_error( $anon ) && true === $gen && is_wp_error( $edit );
			return $ok ? true : $e_json( [ $anon, $gen, $edit ] );
		}
	);

	// ═══════════════ 11. insert、page-write ═══════════════
	$e_try(
		'[11] element-insert 元素上的 dynamic：伺服器組字串、元素上不留 dynamic 鍵、回 dynamic 摘要（以新元素 ID 為鍵）',
		static function () use ( $e_call, $e_json, $e_lock, $e_node, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$r    = $e_call( 'element-insert', [ 'post_id' => $e_page, 'parent_id' => 'e140c1', 'element' => [ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 插入' ], 'dynamic' => [ 'title' => [ 'tag' => 'post-title', 'settings' => [ 'before' => 'ysmcp03插:' ] ] ] ] ] + $e_lock( $e_page ) );
			$id   = (string) ( $r['data']['element_id'] ?? '' );
			$node = '' !== $id ? $e_node( $e_page, $id ) : [];
			$back = YSElementorDynamic::parse( $node['settings']['__dynamic__']['title'] ?? null );
			$ok   = ! $r['error'] && 'post-title' === ( $back['name'] ?? '' ) && 'ysmcp03插:' === ( $back['settings']['before'] ?? '' ) && ! array_key_exists( 'dynamic', $node )
				&& 'post-title' === ( $r['data']['dynamic'][ $id ]['title']['tag'] ?? '' );
			return $ok ? true : $e_json( [ $r['code'], $r['text'], $node ] );
		}
	);
	$e_try(
		'[11] element-insert：元素直接寫新的 __dynamic__ → dynamic_tag_rejected；dynamic 有錯（短碼）→ 對應代碼；都沒有寫入',
		static function () use ( $e_call, $e_json, $e_lock, $e_raw, $e_page ) {
			$before = $e_raw( $e_page );
			$a      = $e_call( 'element-insert', [ 'post_id' => $e_page, 'parent_id' => 'e140c1', 'element' => [ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'x', '__dynamic__' => [ 'title' => '[elementor-tag id="x1" name="post-title" settings="%7B%7D"]' ] ] ] ] + $e_lock( $e_page ) );
			$b      = $e_call( 'element-insert', [ 'post_id' => $e_page, 'parent_id' => 'e140c1', 'element' => [ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'x' ], 'dynamic' => [ 'title' => [ 'tag' => 'ysmcp03-nope' ] ] ] ] + $e_lock( $e_page ) );
			$ok     = $a['error'] && 'dynamic_tag_rejected' === $a['code'] && $b['error'] && 'dynamic_tag_unknown' === $b['code'] && $before === $e_raw( $e_page );
			return $ok ? true : $e_json( [ $a['code'], $a['text'], $b['code'] ] );
		}
	);
	$e_try(
		'[11] page-write：預覽有「動態標籤」列；執行後原本就有的 __dynamic__（e140h4）原樣保留、新元素的 dynamic 鍵組成 __dynamic__',
		static function () use ( $e_call, $e_json, $e_lock, $e_tree, $e_node, $e_page, $e_old_tag, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$tree   = $e_tree( $e_page );
			$tree[] = [
				'id'       => 'e140c9',
				'elType'   => $tree[0]['elType'],
				'settings' => [],
				'elements' => 'container' === $tree[0]['elType']
					? [ [ 'id' => 'e140h9', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 整頁' ], 'dynamic' => [ 'title' => [ 'tag' => 'post-title', 'settings' => [ 'after' => ' ysmcp03整' ] ] ], 'elements' => [] ] ]
					: [ [ 'id' => 'e140k9', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => [ [ 'id' => 'e140h9', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 整頁' ], 'dynamic' => [ 'title' => [ 'tag' => 'post-title', 'settings' => [ 'after' => ' ysmcp03整' ] ] ], 'elements' => [] ] ] ] ],
			];
			$args    = [ 'post_id' => $e_page, 'elements' => $tree ] + $e_lock( $e_page );
			$preview = YSElementorWriteTools::preview_page_write( $args );
			$rows    = is_array( $preview ) ? wp_json_encode( $preview['rows'] ?? [], JSON_UNESCAPED_UNICODE ) : '';
			$r       = YSElementorWriteTools::page_write( $args );
			$h4      = $e_node( $e_page, 'e140h4' );
			$h9      = $e_node( $e_page, 'e140h9' );
			$back    = YSElementorDynamic::parse( $h9['settings']['__dynamic__']['title'] ?? null );
			$ok      = false !== strpos( (string) $rows, '動態標籤' ) && false !== strpos( (string) $rows, 'e140h9.title' )
				&& is_array( $r ) && $e_old_tag === ( $h4['settings']['__dynamic__']['title'] ?? '' )
				&& 'post-title' === ( $back['name'] ?? '' ) && ' ysmcp03整' === ( $back['settings']['after'] ?? '' ) && ! array_key_exists( 'dynamic', $h9 )
				&& isset( $r['dynamic']['e140h9']['title'] );
			return $ok ? true : $e_json( [ $rows, is_wp_error( $r ) ? $r : array_keys( (array) $r ), $h4['settings'] ?? null, $h9 ] );
		}
	);
	$e_try(
		'[11] page-write 經 MCP（授權設「要核准」）：開核准單；dynamic 有錯時核准前驗證就擋、不開單',
		static function () use ( $e_call, $e_json, $e_lock, $e_tree, $e_page, $e_count_approvals, $e_agent, $e_use, $e_all ) {
			$e_use( [ 'ys-mcp/elementor-page-write' => 'approval' ] + $e_all( 'auto' ) );
			$tree = $e_tree( $e_page );
			$bad  = $tree;
			$path = YSElementorTree::resolve_one( $bad, 'e140h1' );
			if ( ! is_array( $path ) ) {
				return '找不到 e140h1';
			}
			YSElementorTree::apply_at(
				$bad,
				$path,
				static function ( array &$node ) {
					$node['dynamic'] = [ 'title' => [ 'tag' => 'ysmcp03-nope' ] ];
					return true;
				}
			);
			$before = $e_count_approvals( $e_agent );
			$a      = $e_call( 'page-write', [ 'post_id' => $e_page, 'elements' => $bad ] + $e_lock( $e_page ) );
			$mid    = $e_count_approvals( $e_agent );
			$b      = $e_call( 'page-write', [ 'post_id' => $e_page, 'elements' => $tree ] + $e_lock( $e_page ) );
			$after  = $e_count_approvals( $e_agent );
			$e_use( $e_all( 'auto' ) );
			$ok = $a['error'] && 'dynamic_tag_unknown' === $a['code'] && $mid === $before && $b['error'] && 'approval_required' === $b['code'] && $after === $mid + 1;
			return $ok ? true : $e_json( [ $a['code'], $b['code'], $before, $mid, $after ] );
		}
	);
	$e_try(
		'[11] page-write：頁面上有外掛停用後留下的標籤（站上沒註冊）原樣帶回 → 照常寫入（Elementor 丟掉它不算讀回對不上）',
		static function () use ( $e_json, $e_lock, $e_tree, $e_raw, $e_page ) {
			$tree = $e_tree( $e_page );
			$path = YSElementorTree::resolve_one( $tree, 'e140t1' );
			if ( ! is_array( $path ) ) {
				return '找不到 e140t1';
			}
			YSElementorTree::apply_at(
				$tree,
				$path,
				static function ( array &$node ) {
					$node['settings']['__dynamic__']['editor'] = '[elementor-tag id="b2c3d4e" name="ysmcp03-gone" settings="%7B%7D"]';
					return true;
				}
			);
			update_post_meta( $e_page, '_elementor_data', wp_slash( (string) wp_json_encode( $tree ) ) );
			clean_post_cache( $e_page );
			$r = YSElementorWriteTools::page_write( [ 'post_id' => $e_page, 'elements' => $tree ] + $e_lock( $e_page ) );
			return is_array( $r ) && ! is_wp_error( $r ) ? true : $e_json( $r );
		}
	);
	$e_try(
		'[11] page-write：存檔時原本就有的動態標籤被其他外掛拿掉 → verify_failed，還原（不會默默弄丟）',
		static function () use ( $e_json, $e_lock, $e_tree, $e_raw, $e_page, $e_strip, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$before = $e_raw( $e_page );
			$tree   = $e_tree( $e_page );
			add_filter( 'elementor/document/save/data', $e_strip, 10, 2 );
			try {
				$r = YSElementorWriteTools::page_write( [ 'post_id' => $e_page, 'elements' => $tree ] + $e_lock( $e_page ) );
			} finally {
				remove_filter( 'elementor/document/save/data', $e_strip, 10 );
			}
			$ok = is_wp_error( $r ) && 'verify_failed' === $r->get_error_code() && $before === $e_raw( $e_page );
			return $ok ? true : $e_json( $r );
		}
	);

	// ═══════════════ 12. JetEngine listing 範本 ═══════════════
	$e_jet_type = post_type_exists( 'jet-engine' ) ? get_post_type_object( 'jet-engine' ) : null;
	if ( $e_has_jet && $e_jet_type instanceof \WP_Post_Type ) {
		$e_list = $e_new_post(
			[
				'post_title' => 'ysmcp03-140e listing',
				'post_type'  => 'jet-engine',
				'post_status' => 'publish',
			]
		);
		update_post_meta( $e_list, '_elementor_edit_mode', 'builder' );
		update_post_meta( $e_list, '_elementor_template_type', 'jet-listing-items' );
		update_post_meta( $e_list, '_listing_type', 'elementor' );
		update_post_meta( $e_list, '_listing_data', [ 'source' => 'posts', 'post_type' => 'page', 'tax' => '' ] );
		update_post_meta(
			$e_list,
			'_elementor_data',
			wp_slash(
				(string) wp_json_encode(
					[
						[
							'id'       => 'e140lc',
							'elType'   => 'container' === $e_container ? 'container' : 'section',
							'settings' => [],
							'elements' => 'container' === $e_container
								? [ [ 'id' => 'e140lh', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 範本標題' ], 'elements' => [] ] ]
								: [ [ 'id' => 'e140lk', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => [ [ 'id' => 'e140lh', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 範本標題' ], 'elements' => [] ] ] ] ],
						],
					]
				)
			)
		);
		clean_post_cache( $e_list );
		// 模擬 MCP 請求：JetEngine 註冊 jet-engine 時使用者還沒認出來 → public、publicly_queryable 都是 false。
		$e_jet_keep_flags              = [ $e_jet_type->public, $e_jet_type->publicly_queryable ];
		$e_jet_type->public             = false;
		$e_jet_type->publicly_queryable = false;
		$e_hidden_cache                 = new \ReflectionProperty( YSPostTools::class, 'hidden_cache' );
		$e_hidden_cache->setAccessible( true );
		$e_hidden_cache->setValue( null, null );
		try {
			$e_try(
				'[12] 不公開的 jet-engine：文章工具與其他工具包照舊不開放（is_restricted_type、allowed_post_types）；elementor 工具包可以（restricted_type=false）；交易類型照擋',
				static function () use ( $e_json ) {
					$got = [
						'restricted' => YSPostTools::is_restricted_type( 'jet-engine' ),
						'allowed'    => in_array( 'jet-engine', YSPostTools::allowed_post_types(), true ),
						'elementor'  => YSElementorPermission::restricted_type( 'jet-engine' ),
						'order'      => YSElementorPermission::restricted_type( 'shop_order' ),
						'page'       => YSElementorPermission::restricted_type( 'page' ),
					];
					return true === $got['restricted'] && false === $got['allowed'] && false === $got['elementor'] && true === $got['order'] && false === $got['page'] ? true : $e_json( $got );
				}
			);
			$e_try(
				'[12] listing 範本：page-read 讀得到、set-content 綁 JetEngine 欄位成功（存進去讀得回）',
				static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_list ) {
					$a    = $e_call( 'page-read', [ 'post_id' => $e_list ] );
					$b    = $e_call( 'element-set-content', [ 'post_id' => $e_list, 'element_id' => 'e140lh', 'dynamic' => [ 'title' => [ 'tag' => 'jet-post-custom-field', 'settings' => [ 'meta_field' => 'ysmcp03_140e_jet' ] ] ] ] + $e_lock( $e_list ) );
					$back = YSElementorDynamic::parse( $e_dyn( $e_list, 'e140lh' )['title'] ?? null );
					$ok   = ! $a['error'] && 'jet-engine' === ( $a['data']['post']['type'] ?? '' ) && ! $b['error'] && 'jet-post-custom-field' === ( $back['name'] ?? '' );
					return $ok ? true : $e_json( [ $a['code'], $a['text'], $b['code'], $b['text'] ] );
				}
			);
			$e_try(
				'[12] listing 範本：放 JetEngine 的 Dynamic Field、Dynamic Image、Dynamic Link 元件（既有元件規則檢查通過、存得進去）',
				static function () use ( $e_call, $e_json, $e_lock, $e_node, $e_list ) {
					$out = [];
					foreach ( [ 'jet-listing-dynamic-field', 'jet-listing-dynamic-image', 'jet-listing-dynamic-link' ] as $w ) {
						if ( ! YSElementorRules::widget_type( $w ) ) {
							$out[ $w ] = 'skip';
							continue;
						}
						$r         = $e_call( 'element-insert', [ 'post_id' => $e_list, 'parent_id' => [] !== $e_node( $e_list, 'e140lk' ) ? 'e140lk' : 'e140lc', 'element' => [ 'elType' => 'widget', 'widgetType' => $w, 'settings' => [] ] ] + $e_lock( $e_list ) );
						$out[ $w ] = $r['error'] ? $r['code'] . '：' . mb_substr( $r['text'], 0, 200 ) : 'ok';
					}
					$bad = array_filter( $out, static fn( $v ): bool => 'ok' !== $v && 'skip' !== $v );
					if ( [] === array_filter( $out, static fn( $v ): bool => 'ok' === $v ) ) {
						return [ 'skip' => '站上沒有 JetEngine 的 listing 元件' ];
					}
					return [] === $bad ? true : $e_json( $out );
				}
			);
			$e_try(
				'[12] 頁面上放 Listing Grid（jet-listing-grid，lisitng_id 指到範本）：既有元件規則檢查通過、存得進去',
				static function () use ( $e_call, $e_json, $e_lock, $e_node, $e_page, $e_list ) {
					if ( ! YSElementorRules::widget_type( 'jet-listing-grid' ) ) {
						return [ 'skip' => '沒有 jet-listing-grid' ];
					}
					$r    = $e_call( 'element-insert', [ 'post_id' => $e_page, 'parent_id' => [] !== $e_node( $e_page, 'e140k1' ) ? 'e140k1' : 'e140c1', 'element' => [ 'elType' => 'widget', 'widgetType' => 'jet-listing-grid', 'settings' => [ 'lisitng_id' => (string) $e_list, 'posts_num' => 1 ] ] ] + $e_lock( $e_page ) );
					$node = $r['error'] ? [] : $e_node( $e_page, (string) ( $r['data']['element_id'] ?? '' ) );
					return ! $r['error'] && (string) $e_list === (string) ( $node['settings']['lisitng_id'] ?? '' ) ? true : $e_json( [ $r['code'], $r['text'] ] );
				}
			);
			$e_try(
				'[12] listing 範本渲染：目前物件是測試頁時，綁 JetEngine 欄位的標題顯示那一頁的欄位值',
				static function () use ( $e_render, $e_json, $e_list, $e_page ) {
					$html = $e_render( $e_list, get_post( $e_page ) );
					return false !== strpos( $html, 'ysmcp03 Jet 值' ) && false === strpos( $html, 'ysmcp03 範本標題' ) ? true : $e_json( mb_substr( wp_strip_all_tags( $html ), 0, 400 ) );
				}
			);
		} finally {
			[ $e_jet_type->public, $e_jet_type->publicly_queryable ] = $e_jet_keep_flags;
			$e_hidden_cache->setValue( null, null );
		}
	} else {
		$e_skipped( '[12] JetEngine listing 範本', '站上沒有 JetEngine 或 jet-engine 文章類型' );
	}
} catch ( \Throwable $e ) {
	$e_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	YSRequestContext::clear();
	wp_set_current_user( $e_admin );
	remove_filter( 'pre_http_request', $e_block_http, PHP_INT_MAX );
	if ( $e_agent > 0 ) {
		$e_ag = YSAgentRepository::find( $e_agent );
		if ( is_array( $e_ag ) && 'ysmcp03-140e-agent' === $e_ag['name'] ) {
			YSAgentRepository::revoke( $e_agent );
			YSAgentRepository::delete( $e_agent );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $e_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $e_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	foreach ( array_reverse( $e_posts ) as $e_pid ) {
		$e_p = get_post( $e_pid );
		if ( $e_p instanceof \WP_Post && false !== strpos( $e_p->post_title, 'ysmcp03-140e' ) ) {
			if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
				try {
					\Elementor\Core\Files\CSS\Post::create( $e_pid )->delete();
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
			if ( 'attachment' === $e_p->post_type ) {
				wp_delete_attachment( $e_pid, true );
			} else {
				wp_delete_post( $e_pid, true );
			}
		}
	}
	if ( [] !== $e_users ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $e_users as $e_uid ) {
			$e_u = get_userdata( $e_uid );
			if ( $e_u && 0 === strpos( (string) $e_u->user_login, 'ysmcp03-140e' ) ) {
				wp_delete_user( $e_uid );
			}
		}
	}
	if ( $e_has_acf && function_exists( 'acf_remove_local_field_group' ) ) {
		acf_remove_local_field_group( 'group_ysmcp03_140e' );
	}
	if ( $e_has_jet && is_array( $e_jet_keep ) ) {
		jet_engine()->meta_boxes->meta_fields = $e_jet_keep[0];
		$e_ctx_prop->setValue( jet_engine()->meta_boxes, $e_jet_keep[1] );
	}
	$e_opt_after   = (array) $wpdb->get_col( $e_opt_sql ); // phpcs:ignore WordPress.DB
	$e_left_posts  = (int) $wpdb->get_var( $e_left_sql ); // phpcs:ignore WordPress.DB
	$e_left_meta   = (int) $wpdb->get_var( $e_meta_sql ); // phpcs:ignore WordPress.DB
	$e_left_users  = (int) $wpdb->get_var( $e_user_sql ); // phpcs:ignore WordPress.DB
	$e_posts_end   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
	$e_users_end   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ); // phpcs:ignore WordPress.DB
	$e_left_agent  = 0;
	foreach ( YSAgentRepository::all() as $e_row ) {
		if ( 0 === strpos( (string) $e_row['name'], 'ysmcp03-140e' ) ) {
			++$e_left_agent;
		}
	}
	$e_left_audit = $e_agent > 0
		? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $e_agent ) ) + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $e_agent ) ) // phpcs:ignore WordPress.DB
		: 0;
	$e_check(
		'清理：代理（含核准單與稽核）、頁面、listing 範本、附件、投稿者帳號、測試 meta 都刪乾淨；文章總數、使用者總數、wp_options 名稱跟測前一樣',
		0 === $e_left_agent && 0 === $e_left_audit && 0 === $e_left_posts && 0 === $e_left_meta && 0 === $e_left_users
			&& $e_posts_end === $e_posts_all && $e_users_end === $e_users_all && $e_opt_names === $e_opt_after,
		$e_json(
			[
				'agent'   => $e_left_agent,
				'audit'   => $e_left_audit,
				'posts'   => [ $e_left_posts, $e_posts_all, $e_posts_end ],
				'meta'    => $e_left_meta,
				'users'   => [ $e_left_users, $e_users_all, $e_users_end ],
				'options' => [ array_values( array_diff( $e_opt_after, $e_opt_names ) ), array_values( array_diff( $e_opt_names, $e_opt_after ) ) ],
			]
		)
	);
}

echo "\n合計：{$e_pass} 通過，{$e_fail} 失敗，{$e_skip} 略過\n";
exit( $e_fail > 0 ? 1 : 0 );
