<?php
/**
 * YS MCP 0.3.0-beta.11 自我測試：beta.10 安全檢查剩下的發現與客戶站 beta.10 寫入測試回報的四項。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-030b11.php --user=<有 unfiltered_html 的管理員>
 * 涵蓋（編號＝測項分組）：
 * 1 不生效容器看命名空間與 shadow DOM（svg／math 裡的 template、noscript；template 的 shadowrootmode／shadowroot）。
 * 2 rest-request 範本路由的舊值（/wp/v2/templates/theme//123 不再抓 ID 123 的文章；範本用 get_block_template()）。
 * 3 content-restore 跟目前內容比（備份裡有、目前沒有的不安全 HTML 拒收）。
 * 4 data-* 與自訂屬性改排除法（data-redirect 的 javascript: 拒收；GreenShift 與兩個自建模組實際用的 data-* 照收）。
 * 5 事件名補 interest、loseinterest；{name, value} 的 name 用 /^on[a-z]+$/。
 * 6 最上層沒配對的區塊結尾註解（WordPress 從那裡起原樣輸出）→ blockparse；closer 同時帶 /--> 照 WordPress 當 void 區塊。
 * 7 meta、option 的最外層值不管鍵名都看危險網址。 8 GreenShift 驗證器的註解移除不用正則（沒關的 <!-- 後面超過 1MB）。
 * 9 已知限制寫進 README（CHANGELOG 1.0.0 指向 README）。 10 錯誤 code 白名單。
 * A local-css-set 的 <：width < 600px 照收、</style>、<!--、<script、<? 照擋，訊息寫出禁字。
 * B 解析不了的區塊註解所有路徑都回 ys_mcp_unsafe_html（details kind=blockparse），訊息沒有 PHP 內部字串。
 * C 整篇掃描的發現對回所在區塊（CDATA 也有 block_path）。 D core/html 的 o\nerror 原樣存；Woo 走 check_stored；分類說明、媒體 alt／caption
 *   先 wp_slash 存原樣（存進去的沒有生效的事件屬性）。D 是確認項：0.3.0-beta.10 本來就對，紅的那輪這幾項照樣 PASS。
 * V 版本與文件。
 * 自建的東西一律帶 ysmcp03-b11 前綴：標題 ysmcp03-b11-* 的文章、範本（wp_template）、附件，標籤 ysmcp03-b11-*，只在這個程序註冊的
 * 內容模型 ysmcp03-b11-json 與 meta ysmcp03_b11_button_text。內容備份表只刪這幾篇、這個模型的列。結束時讀回比對，wp_options 名稱跟測前一樣；
 * 範本要用的 wp_theme 分類項目原本不存在時，刪掉這次建的。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（0.3.0-beta.10）新方法不存在時，該項以例外或「沒有 …」記 FAIL，不會中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Server\YSProtocol;
use YangSheep\MCP\Tools\Content\YSContentBackups;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Content\YSContentTools;
use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\Core\YSMediaWriteTools;
use YangSheep\MCP\Tools\Core\YSOptionTools;
use YangSheep\MCP\Tools\Core\YSPostMetaTools;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Core\YSRestTools;
use YangSheep\MCP\Tools\Core\YSSettingsTools;
use YangSheep\MCP\Tools\Core\YSTermWriteTools;
use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;
use YangSheep\MCP\Tools\GreenShift\YSGsCssValidator;
use YangSheep\MCP\Tools\GreenShift\YSGsMarkupValidator;
use YangSheep\MCP\Tools\GreenShift\YSGsWriteTools;

$b11_fail  = 0;
$b11_pass  = 0;
$b11_skip  = 0;
$b11_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b11_fail, &$b11_pass ): void {
	if ( $ok ) {
		++$b11_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b11_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$b11_skipped = static function ( string $label, string $why ) use ( &$b11_skip ): void {
	++$b11_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b11_try = static function ( string $label, callable $fn ) use ( $b11_check ): void {
	try {
		$r = $fn();
		$b11_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b11_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b11_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() . ' ' . (string) wp_json_encode( $v->get_error_data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$b11_call = static function ( string $class, string $method, array $args ) {
	$m = new \ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true ); // 8.1 起不用（8.5 起呼叫會有棄用警告）。
	}
	return $m->invokeArgs( null, $args );
};
$b11_read    = static fn( string $rel ): string => (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$b11_blocked = static fn( $r ): bool => is_wp_error( $r ) && 'ys_mcp_unsafe_html' === $r->get_error_code();
$b11_details = static fn( $r ): array => is_wp_error( $r ) ? array_values( (array) ( ( (array) $r->get_error_data() )['details'] ?? [] ) ) : [];
$b11_kinds   = static fn( $r ): array => array_values( array_map( static fn( $d ) => is_array( $d ) ? (string) ( $d['kind'] ?? '' ) : '', $b11_details( $r ) ) );
$b11_p       = static fn( string $html ): string => '<!-- wp:paragraph -->' . $html . '<!-- /wp:paragraph -->';
$b11_html    = static fn( string $html ): string => '<!-- wp:html -->' . $html . '<!-- /wp:html -->';
$b11_doc     = static fn( $html, string $old = '' ) => YSHtmlGuard::check_document( (string) $html, $old, 'content' );
$b11_pay     = '<img src=x onerror=alert(1)>';
// 一組 [標籤, 輸入, 期望（block／pass）] 逐個跑，回 true 或不符的清單。
$b11_matrix = static function ( array $cases, callable $run ): string|bool {
	$bad = [];
	foreach ( $cases as $case ) {
		[ $label, $input, $want ] = $case;
		$r   = $run( $input );
		$got = is_wp_error( $r ) ? ( 'ys_mcp_unsafe_html' === $r->get_error_code() ? 'block' : 'error:' . $r->get_error_code() ) : 'pass';
		if ( $got !== $want ) {
			$bad[] = $label . '＝' . $got . ( is_wp_error( $r ) ? '（' . mb_substr( $r->get_error_message(), 0, 200 ) . '）' : '' );
		}
	}
	return [] === $bad ? true : implode( '；', $bad );
};
// 建一篇內容原樣存的文章（被改了就直接寫回，當作「之前就存在的內容」）。
$b11_insert = static function ( string $title, string $content, string $type = 'post', string $status = 'draft' ): int {
	global $wpdb;
	$id = (int) wp_insert_post(
		wp_slash(
			[
				'post_type'    => $type,
				'post_title'   => $title,
				'post_name'    => sanitize_title( $title ),
				'post_status'  => $status,
				'post_content' => $content,
			]
		)
	);
	if ( $id > 0 && (string) get_post( $id )->post_content !== $content ) {
		$wpdb->update( $wpdb->posts, [ 'post_content' => $content ], [ 'ID' => $id ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		clean_post_cache( $id );
	}
	return $id;
};

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb;
$b11_admin    = get_current_user_id();
$b11_left_sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( 'ysmcp03-b11-' ) . '%' ); // phpcs:ignore WordPress.DB
if ( (int) $wpdb->get_var( $b11_left_sql ) > 0 ) { // phpcs:ignore WordPress.DB
	echo "FAIL  已經有標題 ysmcp03-b11-* 的文章（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( [] !== (array) get_terms( [ 'taxonomy' => 'post_tag', 'hide_empty' => false, 'name__like' => 'ysmcp03-b11', 'fields' => 'ids' ] ) ) {
	echo "FAIL  已經有標籤 ysmcp03-b11-*（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
// 不新增 wp_options 列：測前測後比 option 名稱（非 transient、名稱提到 ys_mcp 或 ysmcp03）。
$b11_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$b11_opt_names = (array) $wpdb->get_col( $b11_opt_sql ); // phpcs:ignore WordPress.DB
$b11_theme     = get_stylesheet();
$b11_theme_had = taxonomy_exists( 'wp_theme' ) && null !== term_exists( $b11_theme, 'wp_theme' );
$b11_model     = 'ysmcp03-b11-json';
$b11_models    = static function ( $models ) use ( $b11_model ) {
	$models               = is_array( $models ) ? $models : [];
	$models[ $b11_model ] = [
		'label'      => 'ysmcp03 b11 JSON 測試模型',
		'post_types' => [ 'post' ],
		'meta_key'   => '_ysmcp03_b11_blocks',
		'format'     => 'json',
		'keys'       => [ 'id' => 'id', 'type' => 'type', 'data' => 'data' ],
		'schema'     => [ 'note' => [ 'label' => 'Note', 'fields' => [ 'text' => 'text' ] ] ],
	];
	return $models;
};
$b11_meta_key = 'ysmcp03_b11_button_text';
$b11_meta_reg = false;
$b11_posts    = [];

try {
	// ═══════════════ 0. 前提 ═══════════════
	$b11_check( '[0] 前提：執行的管理員有 unfiltered_html', current_user_can( 'unfiltered_html' ) );
	$b11_check( '[0] 前提：WordPress 有 WP_HTML_Processor（get_namespace）', class_exists( '\WP_HTML_Processor' ) && method_exists( '\WP_HTML_Processor', 'get_namespace' ), 'WP ' . get_bloginfo( 'version' ) );

	// ═══════════════ 1. 不生效容器的命名空間與 shadow DOM ═══════════════
	$b11_old_tpl = '<div><template>' . $b11_pay . '</template></div>';
	$b11_old_ns  = '<div><noscript>' . $b11_pay . '</noscript></div>';
	$b11_try(
		'[1] 舊內容 div>template／div>noscript 裡的 ‹img onerror›（不生效、只警告）搬到 svg／math 裡的 template、noscript，或帶 shadowrootmode／shadowroot 的 template（會生效）：拒收；foreignObject、mi、annotation-xml(text/html) 裡的（整合點，一樣不生效）照收',
		static fn() => $b11_matrix(
			[
				[ 'svg>template', [ $b11_old_tpl, '<svg><template>' . $b11_pay . '</template></svg>' ], 'block' ],
				[ 'math>template', [ $b11_old_tpl, '<math><template>' . $b11_pay . '</template></math>' ], 'block' ],
				[ 'svg>g>template', [ $b11_old_tpl, '<svg><g><template>' . $b11_pay . '</template></g></svg>' ], 'block' ],
				[ 'template[shadowrootmode]', [ $b11_old_tpl, '<div><template shadowrootmode="open">' . $b11_pay . '</template></div>' ], 'block' ],
				[ 'template[shadowroot]', [ $b11_old_tpl, '<div><template shadowroot="open">' . $b11_pay . '</template></div>' ], 'block' ],
				[ 'svg>noscript', [ $b11_old_ns, '<svg><noscript>' . $b11_pay . '</noscript></svg>' ], 'block' ],
				[ 'math>noscript', [ $b11_old_ns, '<math><noscript>' . $b11_pay . '</noscript></math>' ], 'block' ],
				[ 'svg>foreignObject>template', [ $b11_old_tpl, '<svg><foreignObject><template>' . $b11_pay . '</template></foreignObject></svg>' ], 'pass' ],
				[ 'math>mi>template', [ $b11_old_tpl, '<math><mi><template>' . $b11_pay . '</template></mi></math>' ], 'pass' ],
				[ 'math>annotation-xml(html)>template', [ $b11_old_tpl, '<math><annotation-xml encoding="text/html"><template>' . $b11_pay . '</template></annotation-xml></math>' ], 'pass' ],
				[ 'svg>p>template（p 跳出 svg）', [ $b11_old_tpl, '<svg><p><template>' . $b11_pay . '</template></p></svg>' ], 'pass' ],
				[ '舊 div>template 不動、加一段', [ $b11_old_tpl, $b11_old_tpl . '<p>加一段</p>' ], 'pass' ],
			],
			static fn( array $io ) => $b11_doc( $io[1], $io[0] )
		)
	);
	$b11_try(
		'[1] 一樣的結構只改別處（svg>template、shadowrootmode 的 template、foreignObject 裡的）：照收（只警告），不會因為鍵含整份雜湊而每次都擋',
		static fn() => $b11_matrix(
			[
				[ 'svg>template', '<svg><template>' . $b11_pay . '</template></svg>', 'pass' ],
				[ 'shadowrootmode', '<div><template shadowrootmode="open">' . $b11_pay . '</template></div>', 'pass' ],
				[ 'shadowroot', '<section><template shadowroot="closed">' . $b11_pay . '</template></section>', 'pass' ],
				[ 'foreignObject', '<svg><foreignObject><template>' . $b11_pay . '</template></foreignObject></svg>', 'pass' ],
			],
			static fn( string $html ) => $b11_doc( '<p>前面改了</p>' . $html . '<p>後面也加</p>', $html )
		)
	);
	$b11_try(
		'[1] shadowrootmode 的 template 換宿主（li 不能掛 shadow root → div 可以）、換順序（第二個掛不上 → 第一個）：拒收',
		static fn() => $b11_matrix(
			[
				[ 'li→div', [ '<ul><li><template shadowrootmode="open">' . $b11_pay . '</template></li></ul>', '<div><template shadowrootmode="open">' . $b11_pay . '</template></div>' ], 'block' ],
				[ '第二個→第一個', [ '<div><template shadowrootmode="open">x</template><template shadowrootmode="open">' . $b11_pay . '</template></div>', '<div><template shadowrootmode="open">' . $b11_pay . '</template><template shadowrootmode="open">x</template></div>' ], 'block' ],
			],
			static fn( array $io ) => $b11_doc( $io[1], $io[0] )
		)
	);
	$b11_try(
		'[1+] svg>style 的內容在瀏覽器當標記解析（同根因）：舊 div>style 裡的搬到 svg>style 拒收',
		static function () use ( $b11_doc, $b11_pay, $b11_blocked, $b11_json ) {
			$r = $b11_doc( '<svg><style><template>' . $b11_pay . '</template></style></svg>', '<div><style><template>' . $b11_pay . '</template></style></div>' );
			return $b11_blocked( $r ) ? true : $b11_json( $r );
		}
	);
	$b11_legacy = $b11_insert( 'ysmcp03-b11-legacy-tpl', $b11_html( $b11_old_tpl ) );
	$b11_posts[] = $b11_legacy;
	$b11_try(
		'[1] post-update（核准前驗證）：既有文章 div>template 的舊內容改成 svg>template 拒收；只加一段照收',
		static function () use ( $b11_legacy, $b11_html, $b11_p, $b11_old_tpl, $b11_pay, $b11_blocked, $b11_json ) {
			$a = YSPostTools::validate_update( [ 'post_id' => $b11_legacy, 'content' => $b11_html( '<svg><template>' . $b11_pay . '</template></svg>' ) ] );
			$b = YSPostTools::validate_update( [ 'post_id' => $b11_legacy, 'content' => $b11_html( $b11_old_tpl ) . "\n\n" . $b11_p( '<p>加一段</p>' ) ] );
			return $b11_blocked( $a ) && true === $b ? true : $b11_json( [ $a, $b ] );
		}
	);

	// ═══════════════ 2. rest-request 範本路由的舊值 ═══════════════
	$b11_victim_html = $b11_html( '<p>ysmcp03 別篇</p>' . $b11_pay );
	$b11_victim      = $b11_insert( 'ysmcp03-b11-victim', $b11_victim_html );
	$b11_posts[]     = $b11_victim;
	$b11_try(
		'[2] POST /wp/v2/templates/{theme}//ysmcp03-b11/{別篇 ID}（範本 id 不是數字）：不再拿別篇文章的內容當舊值，送別篇原有的 ‹img onerror› 拒收',
		static function () use ( $b11_theme, $b11_victim, $b11_victim_html, $b11_blocked, $b11_json ) {
			$r = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/templates/' . $b11_theme . '//ysmcp03-b11/' . $b11_victim, 'params' => [ 'content' => $b11_victim_html ] ] );
			$t = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/template-parts/' . $b11_theme . '//ysmcp03-b11/' . $b11_victim, 'params' => [ 'content' => $b11_victim_html ] ] );
			return $b11_blocked( $r ) && $b11_blocked( $t ) ? true : $b11_json( [ 'templates' => $r, 'template-parts' => $t ] );
		}
	);
	$b11_try(
		'[2] POST /wp/v2/posts/{ID}：照舊跟這篇的內容比（原有的只警告、加一段照收；新的 onerror 拒收）',
		static function () use ( $b11_victim, $b11_victim_html, $b11_p, $b11_html, $b11_blocked, $b11_json ) {
			$a = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts/' . $b11_victim, 'params' => [ 'content' => $b11_victim_html . "\n\n" . $b11_p( '<p>加一段</p>' ) ] ] );
			$b = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts/' . $b11_victim, 'params' => [ 'content' => $b11_victim_html . $b11_html( '<p onclick="x()">新</p>' ) ] ] );
			return true === $a && $b11_blocked( $b ) ? true : $b11_json( [ $a, $b ] );
		}
	);
	// 資料庫裡的範本（wp_template，wp_theme＝目前佈景）：get_block_template() 讀得到時用它的內容當舊值。
	$b11_tpl_slug = 'ysmcp03-b11-tpl';
	$b11_tpl_html = $b11_html( '<p>ysmcp03 範本</p>' . $b11_pay );
	$b11_tpl      = 0;
	if ( post_type_exists( 'wp_template' ) && taxonomy_exists( 'wp_theme' ) ) {
		$b11_tpl = $b11_insert( $b11_tpl_slug, $b11_tpl_html, 'wp_template', 'publish' );
		if ( $b11_tpl > 0 ) {
			$b11_posts[] = $b11_tpl;
			wp_set_post_terms( $b11_tpl, [ $b11_theme ], 'wp_theme' );
		}
	}
	$b11_found = $b11_tpl > 0 && function_exists( 'get_block_template' ) ? get_block_template( $b11_theme . '//' . $b11_tpl_slug, 'wp_template' ) : null;
	if ( ! $b11_found instanceof \WP_Block_Template ) {
		$b11_skipped( '[2] 資料庫裡的範本', '建不了 wp_template 或 get_block_template() 讀不到（' . $b11_theme . '）' );
	} else {
		$b11_try(
			'[2] POST /wp/v2/templates/{theme}//ysmcp03-b11-tpl（資料庫裡的範本）：舊值是範本自己的內容（原有的 onerror 只警告、加一段照收；新的 onclick 拒收）',
			static function () use ( $b11_theme, $b11_tpl_slug, $b11_tpl_html, $b11_p, $b11_html, $b11_blocked, $b11_json ) {
				$path = '/wp/v2/templates/' . $b11_theme . '//' . $b11_tpl_slug;
				$a    = YSRestTools::validate( [ 'method' => 'POST', 'path' => $path, 'params' => [ 'content' => $b11_tpl_html . "\n\n" . $b11_p( '<p>加一段</p>' ) ] ] );
				$b    = YSRestTools::validate( [ 'method' => 'POST', 'path' => $path, 'params' => [ 'content' => $b11_tpl_html . $b11_html( '<p onclick="x()">新</p>' ) ] ] );
				return true === $a && $b11_blocked( $b ) ? true : $b11_json( [ $a, $b ] );
			}
		);
	}

	// ═══════════════ 3. content-restore 跟目前內容比 ═══════════════
	add_filter( YSContentModels::FILTER, $b11_models );
	YSContentModels::reset();
	$b11_items = static fn( string $text ): string => (string) wp_json_encode( [ [ 'id' => 'n1', 'type' => 'note', 'data' => [ 'text' => $text ] ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$b11_cm_a  = $b11_insert( 'ysmcp03-b11-model-a', '' );
	$b11_cm_b  = $b11_insert( 'ysmcp03-b11-model-b', '' );
	array_push( $b11_posts, $b11_cm_a, $b11_cm_b );
	update_post_meta( $b11_cm_a, '_ysmcp03_b11_blocks', wp_slash( $b11_items( '目前乾淨' ) ) );
	update_post_meta( $b11_cm_b, '_ysmcp03_b11_blocks', wp_slash( $b11_items( '目前 ' . $b11_pay ) ) );
	$b11_bk_a = YSContentBackups::create( $b11_cm_a, $b11_model, '_ysmcp03_b11_blocks', true, $b11_items( '備份 ' . $b11_pay ), 'ys-mcp/content-update' );
	$b11_bk_b = YSContentBackups::create( $b11_cm_b, $b11_model, '_ysmcp03_b11_blocks', true, $b11_items( '備份 ' . $b11_pay ), 'ys-mcp/content-update' );
	$b11_try(
		'[3] content-restore：備份裡有 ‹img onerror›、目前的內容沒有 → 核准前驗證與執行都拒收（ys_mcp_unsafe_html），內容沒動',
		static function () use ( $b11_cm_a, $b11_bk_a, $b11_model, $b11_items, $b11_blocked, $b11_json ) {
			if ( ! is_int( $b11_bk_a ) || $b11_bk_a <= 0 ) {
				return '建不了備份：' . $b11_json( $b11_bk_a );
			}
			$g = YSContentTools::get( [ 'post_id' => $b11_cm_a, 'model' => $b11_model ] );
			if ( ! is_array( $g ) ) {
				return $b11_json( $g );
			}
			$in = [ 'post_id' => $b11_cm_a, 'model' => $b11_model, 'backup_id' => $b11_bk_a, 'expected_hash' => (string) $g['content_hash'] ];
			$v  = YSContentTools::validate_restore( $in );
			$r  = YSContentTools::restore( $in );
			$now = (string) get_post_meta( $b11_cm_a, '_ysmcp03_b11_blocks', true );
			return $b11_blocked( $v ) && $b11_blocked( $r ) && $b11_items( '目前乾淨' ) === $now ? true : $b11_json( [ $v, $r, $now ] );
		}
	);
	$b11_try(
		'[3] content-restore：目前的內容就有同一段 ‹img onerror›（原本就有）→ 照還原、帶警告',
		static function () use ( $b11_cm_b, $b11_bk_b, $b11_model, $b11_items, $b11_json ) {
			if ( ! is_int( $b11_bk_b ) || $b11_bk_b <= 0 ) {
				return '建不了備份：' . $b11_json( $b11_bk_b );
			}
			$g = YSContentTools::get( [ 'post_id' => $b11_cm_b, 'model' => $b11_model ] );
			if ( ! is_array( $g ) ) {
				return $b11_json( $g );
			}
			$in = [ 'post_id' => $b11_cm_b, 'model' => $b11_model, 'backup_id' => $b11_bk_b, 'expected_hash' => (string) $g['content_hash'] ];
			$v  = YSContentTools::validate_restore( $in );
			$r  = YSContentTools::restore( $in );
			$now = (string) get_post_meta( $b11_cm_b, '_ysmcp03_b11_blocks', true );
			return true === $v && is_array( $r ) && ! empty( $r['ok'] ) && [] !== (array) ( $r['warnings'] ?? [] ) && $b11_items( '備份 <img src=x onerror=alert(1)>' ) === $now ? true : $b11_json( [ $v, $r, $now ] );
		}
	);
	remove_filter( YSContentModels::FILTER, $b11_models );
	YSContentModels::reset();

	// ═══════════════ 4. data-* 與自訂屬性 ═══════════════
	$b11_try(
		'[4] data-* 與自訂屬性的危險網址拒收（data-redirect、data-go 的實體編碼、data-next-page 的 vbscript:、data-x 的 data:text/html、自訂元素的 redirect-to）',
		static fn() => $b11_matrix(
			[
				[ 'data-redirect', '<a data-redirect="javascript:alert(1)">x</a>', 'block' ],
				[ 'data-go 實體', '<a data-go="&#106;avascript:alert(1)">x</a>', 'block' ],
				[ 'data-next-page', '<div data-next-page="vbscript:msgbox(1)">x</div>', 'block' ],
				[ 'data-x', '<div data-x="data:text/html,<script>alert(1)</script>">x</div>', 'block' ],
				[ 'redirect-to', '<my-link redirect-to="javascript:alert(1)">x</my-link>', 'block' ],
				[ 'data-gspbactions 的 JSON', '<div data-gspbactions=\'[{"actions":[{"actionname":"link","link":"javascript:alert(1)"}]}]\'>x</div>', 'block' ],
			],
			static fn( string $html ) => $b11_doc( $b11_p( $html ) )
		)
	);
	// 不誤擋對照組：GreenShift 13（原始碼裡的 data-*）、兩個客戶站自建模組（這裡叫 ys-acme、ys-nova；屬性名的前綴換成中性代稱）區塊輸出實際用到的 data-* 與值。
	$b11_gs = '<div class="gspb_row" data-aos="fade-up" data-aos-delay="100" data-aos-duration="800" data-aos-easing="ease-in-out" data-aos-once="true" data-id="gsbp-1a2b"'
		. ' data-href="https://example.com/x" data-src="https://example.com/a.jpg" data-target="_blank" data-service="facebook" data-slug="ys" data-key="k1" data-text="JavaScript: 入門"'
		. ' data-endtime="2026-12-31 23:59" data-loop="true" data-from="0" data-stagger="0.1" data-playsinline="true" data-controls="false" data-color-mode="dark" data-triggertype="scroll"'
		. ' data-gspbactions=\'[{"actions":[{"actionname":"link","link":"https://example.com/"}],"triggerData":{"trigger":"click"}}]\' data-swiper-parallax="-300" data-svgdraw="1"'
		. ' data-duration="1" data-delay="0.2" data-device="all" data-theme="light" data-x="10" data-y="-20" data-r="45" data-prehidden="1" data-sitekey="6Lc_example">x</div>';
	$b11_mt = '<section data-reveal="up" data-ac-f="hero.title" data-ac-e="1" data-acd="12" data-region-open="1" data-group="north" data-ys-ac-media="1" data-ac-img="https://example.com/b.jpg"'
		. ' data-gallery="g1" data-slider="1" data-cap="說明：JavaScript: 入門" data-zoom="1" data-ctable="1" data-filter="all" data-home="1" data-count-text="共 3 筆" data-label="地區" data-title="選擇缺失照片"'
		. ' data-yt="dQw4w9WgXcQ" data-video="https://www.youtube.com/watch?v=dQw4w9WgXcQ" data-pager="名稱" data-page="2" data-tabs="1" data-faq="1" data-modal-close="1" data-lb-prev="1" data-interval="6000"'
		. ' data-max="30" data-ys-ac-repeater="kpi" data-ctable-q="q" data-names="a,b" data-cat="5" data-empty="沒有資料">x</section>';
	$b11_zy = '<div data-nova-carousel="1" data-nv-f="hero.title" data-nv-e="1" data-nvd="3" data-nv-img="pick" data-nv-ic="leaf" data-nv-shuffle="1" data-joint="knee" data-joint-description="JavaScript: 關節說明"'
		. ' data-joint-copy="1" data-dir="-1" data-nv-slider="1" data-nv-slide="0" data-nv-pause="1" data-nv-status="1" data-autoplay="1" data-nv-toc="1" data-topic="膝蓋" data-content="normal"'
		. ' data-nv-copy="1" data-news-layout="row" data-interval="6000" data-id="7">x</div>';
	$b11_try(
		'[4] 不誤擋對照組：GreenShift（data-aos、data-gspbactions…）、兩個自建模組（ys-acme、ys-nova）實際用到的 data-*（含文字欄位寫「JavaScript: 入門」）照收；aria-label、alt、title 照舊不看',
		static fn() => $b11_matrix(
			[
				[ 'GreenShift', $b11_gs, 'pass' ],
				[ 'ys-acme', $b11_mt, 'pass' ],
				[ 'ys-nova', $b11_zy, 'pass' ],
				[ 'aria/alt/title', '<a href="/x" aria-label="JavaScript: 入門" title="javascript: 教學"><img src="/a.jpg" alt="JavaScript: 入門"></a>', 'pass' ],
				[ 'data-tooltip-text', '<span data-tooltip-text="javascript: 文字">x</span>', 'pass' ],
			],
			static fn( string $html ) => $b11_doc( $b11_html( $html ) )
		)
	);
	$b11_try(
		'[4] post-create（核准前驗證）：core/html 的 data-redirect javascript: 拒收；GreenShift 的 data-aos 照收',
		static function () use ( $b11_html, $b11_gs, $b11_blocked, $b11_json ) {
			$a = YSPostTools::validate_create( [ 'title' => 'ysmcp03-b11-v4', 'content' => $b11_html( '<a href="/x" data-redirect="javascript:alert(1)">x</a>' ) ] );
			$b = YSPostTools::validate_create( [ 'title' => 'ysmcp03-b11-v4', 'content' => $b11_html( $b11_gs ) ] );
			return $b11_blocked( $a ) && true === $b ? true : $b11_json( [ $a, $b ] );
		}
	);

	// ═══════════════ 5. 事件名 ═══════════════
	$b11_try(
		'[5] oninterest、onloseinterest 屬性與鍵拒收；{name, value} 的 name 是 on 加字母（onpointerfoo、onInterest）拒收；key／清單照舊只認已知事件',
		static fn() => $b11_matrix(
			[
				[ 'oninterest 屬性', [ 'doc', '<button oninterest="alert(1)">x</button>' ], 'block' ],
				[ 'onloseinterest 屬性', [ 'doc', '<button onloseinterest="alert(1)">x</button>' ], 'block' ],
				[ 'oninterest 鍵', [ 'val', [ 'oninterest' => 'alert(1)' ] ], 'block' ],
				[ 'pair onpointerfoo', [ 'val', [ [ 'name' => 'onpointerfoo', 'value' => 'alert(1)' ] ] ], 'block' ],
				[ 'pair onInterest', [ 'val', [ [ 'attribute' => 'onInterest', 'value' => 'alert(1)' ] ] ], 'block' ],
				[ 'pair one size', [ 'val', [ [ 'name' => 'one size', 'value' => 'L' ] ] ], 'pass' ],
				[ 'pair key onsale', [ 'val', [ [ 'key' => 'onsale', 'value' => '1' ] ] ], 'pass' ],
			],
			static fn( array $io ) => 'doc' === $io[0] ? $b11_doc( $b11_html( $io[1] ) ) : YSHtmlGuard::check_value( $io[1], null, 'value' )
		)
	);

	// ═══════════════ 6. 最上層沒配對的區塊結尾註解 ═══════════════
	$b11_stray = '<!-- wp:paragraph {"--!><a title=\'":1} --><p>x</p><!-- /wp:paragraph --><!-- /wp:z --><!-- wp:q {"--!><img src=x onerror=alert(1)>":1} /-->\'>';
	$b11_try(
		'[6] 前提：WordPress 的區塊解析器遇到最上層沒配對的結尾註解，後面原樣輸出（‹img onerror› 出現在 serialize 後的內容裡）',
		static function () use ( $b11_stray ) {
			$out = '';
			foreach ( parse_blocks( $b11_stray ) as $block ) {
				$out .= null === $block['blockName'] ? (string) $block['innerHTML'] : '';
			}
			return false !== strpos( $out, 'onerror=alert(1)>' ) ? true : $out;
		}
	);
	$b11_try(
		'[6] check_document：拒收（kind blockparse）；tokenize 回 block_parse_stray_closer；post-create（核准前驗證）拒收；一般巢狀區塊照收',
		static function () use ( $b11_stray, $b11_doc, $b11_p, $b11_blocked, $b11_kinds, $b11_json ) {
			$a = $b11_doc( $b11_stray );
			$t = YSGsBlockText::tokenize( $b11_stray );
			$c = YSPostTools::validate_create( [ 'title' => 'ysmcp03-b11-v6', 'content' => $b11_stray ] );
			$n = $b11_doc( '<!-- wp:group --><div class="wp-block-group">' . $b11_p( '<p>x</p>' ) . '</div><!-- /wp:group -->' );
			return $b11_blocked( $a ) && in_array( 'blockparse', $b11_kinds( $a ), true ) && is_wp_error( $t ) && 'block_parse_stray_closer' === $t->get_error_code() && $b11_blocked( $c ) && is_array( $n )
				? true : $b11_json( [ $a, is_wp_error( $t ) ? $t->get_error_code() : 'tree', $c, $n ] );
		}
	);
	$b11_try(
		'[6+] 結尾註解同時帶 /-->（‹!-- /wp:x {…} /--›）照 WordPress 當 void 區塊：tokenize 不報錯、屬性裡的 ‹img onerror› 看得到、拒收',
		static function () use ( $b11_doc, $b11_blocked, $b11_json ) {
			$html = '<!-- /wp:ysmcp03/x {"a":"<img src=x onerror=alert(1)>"} /-->';
			$t    = YSGsBlockText::tokenize( $html );
			$r    = $b11_doc( $html );
			return is_array( $t ) && 1 === count( $t ) && $b11_blocked( $r ) ? true : $b11_json( [ $t, $r ] );
		}
	);

	// ═══════════════ 7. meta、option 的最外層值 ═══════════════
	$b11_meta_reg = register_post_meta(
		'post',
		$b11_meta_key,
		[
			'type'          => 'string',
			'single'        => true,
			'show_in_rest'  => true,
			'auth_callback' => static fn() => current_user_can( 'edit_posts' ),
		]
	);
	$b11_meta_post = $b11_insert( 'ysmcp03-b11-meta', $b11_p( '<p>x</p>' ) );
	$b11_posts[]   = $b11_meta_post;
	$b11_try(
		'[7] post-meta-update：鍵叫 button_text（純文字鍵）但值是 javascript: → 拒收、沒寫入（區塊綁定會把它放進 core/button 的 url）；一般文字照寫',
		static function () use ( $b11_meta_reg, $b11_meta_post, $b11_meta_key, $b11_blocked, $b11_json ) {
			if ( ! $b11_meta_reg ) {
				return '註冊不了 meta';
			}
			$a   = YSPostMetaTools::update_meta( [ 'post_id' => $b11_meta_post, 'meta' => [ $b11_meta_key => 'javascript:alert(1)' ] ] );
			$now = (string) get_post_meta( $b11_meta_post, $b11_meta_key, true );
			$b   = YSPostMetaTools::update_meta( [ 'post_id' => $b11_meta_post, 'meta' => [ $b11_meta_key => '立即購買' ] ] );
			return $b11_blocked( $a ) && '' === $now && is_array( $b ) && '立即購買' === (string) get_post_meta( $b11_meta_post, $b11_meta_key, true ) ? true : $b11_json( [ $a, $now, $b ] );
		}
	);
	$b11_try(
		'[7] option-update（寫入前檢查）：值本身是 javascript:（不管鍵名）拒收；物件值裡的 title「JavaScript: 入門」照舊不看',
		static function () use ( $b11_blocked, $b11_json ) {
			$a = YSOptionTools::can_update( [ 'name' => 'ysmcp03_b11_opt', 'value' => 'javascript:alert(1)' ] );
			$b = YSOptionTools::can_update( [ 'name' => 'ysmcp03_b11_opt', 'value' => [ 'title' => 'JavaScript: 入門', 'url' => 'https://example.com/' ] ] );
			$c = YSHtmlGuard::check_value( [ 'cfg' => [ 'title' => 'JavaScript: 入門' ] ], [ 'cfg' => [] ], 'meta', false, 1 );
			$d = YSHtmlGuard::check_value( [ 'button_text' => 'javascript:alert(1)' ], null, 'meta', false, 1 );
			return $b11_blocked( $a ) && true === $b && is_array( $c ) && $b11_blocked( $d ) && null === get_option( 'ysmcp03_b11_opt', null ) ? true : $b11_json( [ $a, $b, $c, $d ] );
		}
	);
	$b11_try(
		'[7] 網站設定的寫入（write()，每個 option 的值）：鍵叫 title 的值是 javascript: 也拒收（原始碼：check_value 帶 url_depth 1；0.3.0-beta.12 起 write() 多第 6 個參數，網站標題、標語不看網址）',
		static function () use ( $b11_read ) {
			$src = $b11_read( 'src/Tools/Core/YSSettingsTools.php' ) . $b11_read( 'src/Tools/Core/YSPostMetaTools.php' ) . $b11_read( 'src/Tools/Core/YSOptionTools.php' );
			// 0.3.0-beta.12：write() 的呼叫多了純文字路徑（第 6 個參數），'settings', false, 1 後面接 ) 或 , 都算。
			$n   = (int) preg_match_all( "/'settings', false, 1\s*[,)]/", $src ) + substr_count( $src, "'meta', false, 1 )" ) + substr_count( $src, "'value', false, 0 )" );
			return 3 === $n ? true : 'url_depth 呼叫 ' . $n . ' 處';
		}
	);

	// ═══════════════ 8. GreenShift 驗證器的註解移除 ═══════════════
	$b11_try(
		'[8] 沒關的 ‹!-- 後面 1.1MB：‹script› 照抓到（以前 preg_replace 回 null、整份變空字串，什麼都看不到）',
		static function () use ( $b11_json ) {
			$m = '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --><!-- wp:html --><script>alert(1)</script><!-- ' . str_repeat( 'a', 1100000 ) . '<!-- /wp:html -->';
			$v = YSGsMarkupValidator::validate( $m, [ 'unfiltered_html' => true ] );
			$codes = array_column( (array) $v['errors'], 'code' );
			return in_array( 'script_rejected', $codes, true ) || in_array( 'blockparse', $codes, true ) || in_array( 'markup_too_complex', $codes, true ) ? true : $b11_json( $codes );
		}
	);
	$b11_try(
		'[8] 註解移除跟原本的 /‹!--.*?--›/s 一樣（一般註解、相鄰、‹!--›、沒關的保留到結尾）',
		static function () {
			$bad = [];
			foreach ( [ 'a<!-- x -->b', 'a<!--x--><!--y-->b', 'a<!-->b-->c', 'a<!--->b', 'a<!-- 沒關 <script>', '<!-- wp:p --><p>x</p><!-- /wp:p -->', 'x--><!--y' ] as $s ) {
				$want = (string) preg_replace( '/<!--.*?-->/s', '', $s );
				$got  = YSGsMarkupValidator::strip_comments( $s );
				if ( $want !== $got ) {
					$bad[] = $s . ' → ' . $got . '（應為 ' . $want . '）';
				}
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);

	// ═══════════════ 9. 已知限制 ═══════════════
	$b11_try(
		'[9] README 的已知限制寫出 style 的少量誤擋（content:"‹b"、/* ‹br› */、content:"‹?"）；CHANGELOG 1.0.0 指向 README 的「已知限制」',
		static function () use ( $b11_read ) {
			$lost = [];
			if ( false === strpos( $b11_read( 'CHANGELOG.md' ), '「已知限制」' ) ) {
				$lost[] = 'CHANGELOG 沒指向 README 的已知限制';
			}
			foreach ( [ 'README.md' ] as $file ) {
				$text = $b11_read( $file );
				foreach ( [ 'content:"<b"', '/* <br> */', 'content:"<?"' ] as $needle ) {
					if ( false === strpos( $text, $needle ) ) {
						$lost[] = $file . ' ' . $needle;
					}
				}
			}
			return [] === $lost ? true : implode( '；', $lost );
		}
	);

	// ═══════════════ 10. 錯誤 code 白名單 ═══════════════
	$b11_try(
		'[10] tool_error 的 code 不符 ^[a-z0-9_]{1,64}$（大寫、-、‹、超過 64 字、空字串）換成 ys_mcp_error；合法的照舊',
		static function () use ( $b11_json ) {
			$out = [];
			foreach ( [ 'Bad-Code<script>' => 'ys_mcp_error', str_repeat( 'a', 65 ) => 'ys_mcp_error', '' => 'ys_mcp_error', "ok\n" => 'ys_mcp_error', 'ys_mcp_unsafe_html' => 'ys_mcp_unsafe_html', 'rest_no_route' => 'rest_no_route' ] as $code => $want ) {
				$e   = YSProtocol::tool_error( 'x', (string) $code );
				$got = (string) ( $e['structuredContent']['code'] ?? '' );
				$meta = json_decode( (string) ( $e['content'][1]['text'] ?? '' ), true );
				if ( $want !== $got || $want !== ( $meta['code'] ?? '' ) ) {
					$out[] = $code . '→' . $got;
				}
			}
			return [] === $out ? true : $b11_json( $out );
		}
	);

	// ═══════════════ A. local-css-set 的 < ═══════════════
	$b11_try(
		'[A] CSS：媒體查詢的 width ‹ 600px、‹=、‹數字照收；‹/style›、‹!--、‹script、‹?、‹/STYLE› 照擋，訊息寫出找到的禁字（‹› 跳脫，去標籤後還看得到）；@import 的訊息也寫出找到的字串',
		static function () use ( $b11_json ) {
			$bad = [];
			foreach ( [ '.pg-ysmt-text{font-size:17px}@media (width < 600px){.pg-ysmt-text{font-size:15px}}', '.pg-ysmt-text{a:1}@media (400px <= width <= 700px){.pg-ysmt-text{a:2}}@media (width<600px){.pg-ysmt-text{a:3}}' ] as $css ) {
				$v = YSGsCssValidator::validate( $css, 'pg-ysmt-text', 'local', [] );
				if ( [] !== $v['errors'] ) {
					$bad[] = '誤擋 ' . $css . '：' . $b11_json( $v['errors'] );
				}
			}
			foreach ( [ '.x{a:1}</style><script>alert(1)</script>', '.x{a:1}<!--', '.x{a:1}<script>', '.x{content:"<?php"}', '.x{a:1}</STYLE>' ] as $css ) {
				$v   = YSGsCssValidator::validate( $css, 'x', 'local', [] );
				$msg = wp_strip_all_tags( implode( ' ', array_column( $v['errors'], 'message' ) ) );
				if ( ! in_array( 'css_forbidden', array_column( $v['errors'], 'code' ), true ) || 1 !== preg_match( '/‹[\/!?a-z]/i', $msg ) ) {
					$bad[] = '沒擋或訊息沒寫出禁字 ' . $css . '：' . $msg;
				}
			}
			$v = YSGsCssValidator::validate( '.x{a:1}@import url(x.css);', 'x', 'local', [] );
			if ( false === strpos( wp_strip_all_tags( implode( ' ', array_column( $v['errors'], 'message' ) ) ), '@import url(x.css)' ) ) {
				$bad[] = '@import 的訊息：' . $b11_json( $v['errors'] );
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);

	// ═══════════════ B. blockparse 的錯誤碼 ═══════════════
	$b11_big = '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --><!-- wp:ysmcp03/y {' . str_repeat( '} ', 260000 ) . '} /-->';
	$b11_vt  = "<!-- wp:paragraph\x0B--><p>x</p><!-- /wp:paragraph -->";
	$b11_no_php = static fn( $r ): bool => is_wp_error( $r ) && 0 === preg_match( '/backtrack|preg_|PREG_|JIT|pcre/i', $r->get_error_message() . (string) wp_json_encode( $r->get_error_data(), JSON_UNESCAPED_UNICODE ) );
	$b11_try(
		'[B] 超大區塊註解、\x0B、沒配對的結尾註解：check_content（post-create／update 那條）、block-insert 的 markup 檢查、GreenShift 寫入的驗證錯誤都回 ys_mcp_unsafe_html、details kind=blockparse，訊息沒有 PHP 的內部錯誤字串',
		static function () use ( $b11_big, $b11_vt, $b11_stray, $b11_call, $b11_blocked, $b11_kinds, $b11_no_php, $b11_json ) {
			$bad = [];
			foreach ( [ 'big' => $b11_big, 'vt' => $b11_vt, 'stray' => $b11_stray ] as $label => $content ) {
				$c = YSBlockTools::check_content( $content, [ 'field' => 'content' ] );
				$m = $b11_call( YSBlockTools::class, 'check_markup', [ $content, false ] );
				$v = YSGsMarkupValidator::validate( $content, [ 'unfiltered_html' => true ] );
				$g = $b11_call( YSGsWriteTools::class, 'validation_error', [ (array) $v['errors'] ] );
				foreach ( [ 'check_content' => $c, 'check_markup' => $m, 'greenshift' => $g ] as $path => $r ) {
					if ( ! $b11_blocked( $r ) || ! in_array( 'blockparse', $b11_kinds( $r ), true ) || ! $b11_no_php( $r ) ) {
						$bad[] = $label . ' ' . $path . '：' . mb_substr( $b11_json( $r ), 0, 240 );
					}
				}
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);

	// ═══════════════ C. 發現對回所在區塊 ═══════════════
	$b11_try(
		'[C] 整篇掃描的發現都帶 block_path／block：core/html 裡的 svg CDATA（第 2 個區塊）、群組裡第 2 個段落的 onclick（0.1）',
		static function () use ( $b11_doc, $b11_p, $b11_details, $b11_json ) {
			$a  = $b11_doc( $b11_p( '<p>前</p>' ) . '<!-- wp:html --><svg><![CDATA[><a title="]]><img src=x onerror=alert(1)>">x</a>]]></svg><!-- /wp:html -->' );
			$b  = $b11_doc( '<!-- wp:group --><div class="wp-block-group">' . $b11_p( '<p>a</p>' ) . $b11_p( '<p onclick="x()">b</p>' ) . '</div><!-- /wp:group -->' );
			$ok = [] !== $b11_details( $a ) && [] !== $b11_details( $b );
			foreach ( $b11_details( $a ) as $d ) {
				$ok = $ok && '1' === (string) ( $d['block_path'] ?? '' ) && 'core/html' === (string) ( $d['block'] ?? '' );
			}
			foreach ( $b11_details( $b ) as $d ) {
				$ok = $ok && '0.1' === (string) ( $d['block_path'] ?? '' ) && 'core/paragraph' === (string) ( $d['block'] ?? '' );
			}
			return $ok ? true : $b11_json( [ $a, $b ] );
		}
	);

	// ═══════════════ D. 反斜線 ═══════════════
	$b11_try(
		'[D] post-create：core/html 裡的 ‹img o\\nerror›（反斜線＋n，不是事件屬性）照收、原樣存（post_content 沒被拿掉反斜線）',
		static function () use ( &$b11_posts, $b11_json ) {
			$content = '<!-- wp:html --><p>ysmcp03 <img src="/x.png" o\\nerror=alert(1) alt="a\\b"></p><!-- /wp:html -->';
			$r       = YSPostTools::create_post( [ 'post_type' => 'post', 'status' => 'draft', 'title' => 'ysmcp03-b11-slash', 'content' => $content ] );
			$id      = is_array( $r ) ? (int) ( $r['post']['id'] ?? $r['id'] ?? 0 ) : 0;
			if ( $id > 0 ) {
				$b11_posts[] = $id;
			}
			clean_post_cache( $id );
			$saved = $id > 0 ? (string) get_post( $id )->post_content : '';
			return $id > 0 && $content === $saved ? true : $b11_json( [ $r, $saved ] );
		}
	);
	$b11_try(
		'[D] check_stored：‹img o\\nerror›（存的時候會被拿掉反斜線的欄位：分類說明、alt、WooCommerce）拒收；一般的反斜線照收；舊值就有的只警告',
		static function () use ( $b11_json ) {
			$a = YSHtmlGuard::check_stored( '<p><img src=x o\\nerror=alert(1)></p>', '', 'description' );
			$b = YSHtmlGuard::check_stored( '<p>C:\\new\\folder <code>a\\b</code></p>', '', 'description' );
			$c = YSHtmlGuard::check_stored( '<p><img src=x o\\nerror=alert(1)></p>', '<p><img src=x onerror=alert(1)></p>', 'description' );
			return is_wp_error( $a ) && is_array( $b ) && is_array( $c ) && [] !== $c ? true : $b11_json( [ $a, $b, $c ] );
		}
	);
	// 分類說明與 alt 不走 check_stored：beta.10 起存之前先 wp_slash（wp_insert_term／wp_update_term／update_post_meta 會拿掉一層），
	// 存進去的就是 check_document 檢查過的原樣，`o\nerror` 存成 `o\nerror`（不是事件屬性）。這裡核的是結果：拒收，或存進去的沒有生效的事件屬性。
	$b11_live_on = static function ( string $stored ): bool {
		$p = new \WP_HTML_Tag_Processor( $stored );
		while ( $p->next_tag() ) {
			foreach ( (array) $p->get_attribute_names_with_prefix( 'on' ) as $n ) {
				if ( 1 === preg_match( '/^on[a-z]/', (string) $n ) ) {
					return true;
				}
			}
		}
		return false;
	};
	$b11_try(
		'[D] term-create：描述的 ‹a o\\nerror›（反斜線＋n）拒收，或存進去的沒有生效的事件屬性（反斜線原樣保留）；名稱與描述一般的反斜線照存',
		static function () use ( $b11_blocked, $b11_json, $b11_live_on ) {
			$in = '<p><a href="/x" o\\nerror=alert(1)>ysmcp03</a> o\\nerror</p>';
			$a  = YSTermWriteTools::create( [ 'taxonomy' => 'post_tag', 'name' => 'ysmcp03-b11-term-x', 'description' => $in ] );
			$ta = is_array( $a ) ? get_term( (int) ( $a['term']['id'] ?? 0 ), 'post_tag' ) : null;
			$sa = $ta instanceof \WP_Term ? (string) $ta->description : '';
			$ok = $b11_blocked( $a ) || ( $ta instanceof \WP_Term && ! $b11_live_on( $sa ) && false === stripos( $sa, 'onerror' ) && false !== strpos( $sa, 'o\\nerror' ) );
			$b  = YSTermWriteTools::create( [ 'taxonomy' => 'post_tag', 'name' => 'ysmcp03-b11-term a\\b', 'description' => '<p>路徑 C:\\new</p>' ] );
			$t  = is_array( $b ) ? get_term( (int) ( $b['term']['id'] ?? 0 ), 'post_tag' ) : null;
			return $ok && $t instanceof \WP_Term && 'ysmcp03-b11-term a\\b' === $t->name && false !== strpos( (string) $t->description, 'C:\\new' ) ? true : $b11_json( [ $a, $sa, current_user_can( 'unfiltered_html' ), $b ] );
		}
	);
	$b11_att = (int) wp_insert_attachment(
		[
			'post_title'     => 'ysmcp03-b11-att',
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
			'post_content'   => '',
		],
		false,
		0
	);
	if ( $b11_att > 0 ) {
		$b11_posts[] = $b11_att;
	}
	$b11_try(
		'[D] media-update：alt 的 ‹img o\\nerror› 拒收或存成沒有標籤；caption 的 ‹a o\\nerror› 拒收或原樣存（沒有生效的事件屬性）；一般的反斜線照存',
		static function () use ( $b11_att, $b11_blocked, $b11_json, $b11_live_on ) {
			if ( $b11_att <= 0 ) {
				return '建不了附件';
			}
			$a   = YSMediaWriteTools::update( [ 'media_id' => $b11_att, 'alt' => '<img src=x o\\nerror=alert(1)>' ] );
			$mid = (string) get_post_meta( $b11_att, '_wp_attachment_image_alt', true );
			$c   = YSMediaWriteTools::update( [ 'media_id' => $b11_att, 'caption' => '<a href="/x" o\\nerror=alert(1)>ysmcp03</a>' ] );
			clean_post_cache( $b11_att );
			$cap = (string) get_post( $b11_att )->post_excerpt;
			$b   = YSMediaWriteTools::update( [ 'media_id' => $b11_att, 'alt' => 'ysmcp03 a\\b 圖' ] );
			$alt = (string) get_post_meta( $b11_att, '_wp_attachment_image_alt', true );
			$ok  = ( $b11_blocked( $a ) || false === strpos( $mid, '<' ) ) && ( $b11_blocked( $c ) || ( ! $b11_live_on( $cap ) && false === stripos( $cap, 'onerror' ) ) );
			return $ok && is_array( $b ) && 'ysmcp03 a\\b 圖' === $alt ? true : $b11_json( [ $a, $mid, $c, $cap, $b, $alt ] );
		}
	);
	$b11_try(
		'[D] 原始碼：WooCommerce 商品名稱與描述走 check_stored（存法可能拿掉反斜線）；分類項目與媒體的寫入先 wp_slash（存原樣，check_document 檢查的就是存進去的）',
		static function () use ( $b11_read ) {
			$term  = $b11_read( 'src/Tools/Core/YSTermWriteTools.php' );
			$media = $b11_read( 'src/Tools/Core/YSMediaWriteTools.php' );
			$n     = [
				'woo_check_stored'  => substr_count( $b11_read( 'src/Tools/WooCommerce/YSWooProductTools.php' ), 'YSHtmlGuard::check_stored(' ),
				'term_insert_slash' => substr_count( $term, 'wp_insert_term( wp_slash( $name ), $tax->name, wp_slash( $args ) )' ),
				'term_update_slash' => substr_count( $term, 'wp_update_term( $term->term_id, $tax->name, wp_slash( $args ) )' ),
				'media_post_slash'  => substr_count( $media, 'wp_update_post( wp_slash( $postarr ), true )' ),
				'media_alt_slash'   => substr_count( $media, "update_post_meta( \$post->ID, '_wp_attachment_image_alt', wp_slash( \$alt ) )" ),
			];
			return $n['woo_check_stored'] >= 3 && $n['term_insert_slash'] >= 1 && $n['term_update_slash'] >= 1 && $n['media_post_slash'] >= 1 && $n['media_alt_slash'] >= 1 ? true : (string) wp_json_encode( $n );
		}
	);
	if ( class_exists( 'WooCommerce' ) ) {
		$b11_skipped( '[D] WooCommerce 實際存檔', 'WooCommerce 有裝：這個測試檔沒有建商品（要測請用 selftest-030b10 的 [4]）' );
	} else {
		$b11_skipped( '[D] WooCommerce 實際存檔', 'WooCommerce 沒裝，只核原始碼' );
	}

	// ═══════════════ V. 版本與文件 ═══════════════
	$b11_try(
		'[V] 版本不早於 0.3.0-beta.11（外掛標頭等於常數、README 寫目前版本、CHANGELOG 有 1.0.0 段）',
		static function () use ( $b11_read ) {
			// 0.3.0-beta.12：原本寫死等於 0.3.0-beta.11，改成標頭等於 YS_MCP_VERSION、而且不早於（同 selftest-030b9 [11]），下一版不用改這項。
			$main = $b11_read( 'ys-mcp.php' );
			$ok   = defined( 'YS_MCP_VERSION' ) && 1 === preg_match( '/\*\s*Version:\s*' . preg_quote( YS_MCP_VERSION, '/' ) . '\s*$/m', $main );
			$ok   = $ok && version_compare( YS_MCP_VERSION, '0.3.0-beta.11', '>=' );
			$ok   = $ok && false !== strpos( $b11_read( 'CHANGELOG.md' ), '## 1.0.0（2026-12-02）' ) && false !== strpos( $b11_read( 'README.md' ), '版本：' . YS_MCP_VERSION );
			return $ok ? true : 'YS_MCP_VERSION=' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '—' );
		}
	);
} catch ( \Throwable $e ) {
	$b11_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	wp_set_current_user( $b11_admin );
	remove_filter( YSContentModels::FILTER, $b11_models );
	YSContentModels::reset();
	if ( $b11_meta_reg ) {
		unregister_post_meta( 'post', $b11_meta_key );
	}
	delete_option( 'ysmcp03_b11_opt' );
	// 內容備份：只刪這幾篇、這個模型的列（讀回模型名）。
	$b11_bk_table = YSContentBackups::table();
	foreach ( array_unique( array_map( 'intval', $b11_posts ) ) as $b11_id ) {
		$wpdb->delete( $b11_bk_table, [ 'post_id' => $b11_id, 'model' => $b11_model ], [ '%d', '%s' ] ); // phpcs:ignore WordPress.DB
	}
	// 標籤 ysmcp03-b11-*：讀回名稱再刪。
	foreach ( (array) get_terms( [ 'taxonomy' => 'post_tag', 'hide_empty' => false, 'name__like' => 'ysmcp03-b11' ] ) as $b11_term ) {
		if ( $b11_term instanceof \WP_Term && 0 === strpos( $b11_term->name, 'ysmcp03-b11-' ) ) {
			wp_delete_term( $b11_term->term_id, 'post_tag' );
		}
	}
	// 標題 ysmcp03-b11-* 的文章、範本、附件（含修訂版本；meta 跟著刪）：讀回標題再刪。
	$b11_ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s AND post_type <> 'revision'", $wpdb->esc_like( 'ysmcp03-b11-' ) . '%' ) ); // phpcs:ignore WordPress.DB
	foreach ( $b11_ids as $b11_id ) {
		$b11_id   = (int) $b11_id;
		$b11_post = get_post( $b11_id );
		if ( ! $b11_post instanceof \WP_Post || 0 !== strpos( (string) $b11_post->post_title, 'ysmcp03-b11-' ) ) {
			continue;
		}
		if ( 'attachment' === $b11_post->post_type ) {
			wp_delete_attachment( $b11_id, true );
			continue;
		}
		foreach ( wp_get_post_revisions( $b11_id ) as $b11_rev ) {
			wp_delete_post_revision( $b11_rev );
		}
		wp_delete_post( $b11_id, true );
	}
	// 範本用的 wp_theme 分類項目：原本沒有、這次建的，沒有別的範本用才刪（讀回名稱）。
	if ( ! $b11_theme_had && taxonomy_exists( 'wp_theme' ) ) {
		$b11_tt = get_term_by( 'name', $b11_theme, 'wp_theme' );
		if ( $b11_tt instanceof \WP_Term && $b11_theme === $b11_tt->name && 0 === (int) $b11_tt->count ) {
			wp_delete_term( $b11_tt->term_id, 'wp_theme' );
		}
	}
	$b11_opt_after  = (array) $wpdb->get_col( $b11_opt_sql ); // phpcs:ignore WordPress.DB
	$b11_left_posts = (int) $wpdb->get_var( $b11_left_sql ); // phpcs:ignore WordPress.DB
	$b11_left_terms = count( (array) get_terms( [ 'taxonomy' => 'post_tag', 'hide_empty' => false, 'name__like' => 'ysmcp03-b11', 'fields' => 'ids' ] ) );
	$b11_left_bk    = 0;
	foreach ( array_unique( array_map( 'intval', $b11_posts ) ) as $b11_id ) {
		$b11_left_bk += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$b11_bk_table} WHERE post_id = %d", $b11_id ) ); // phpcs:ignore WordPress.DB
	}
	$b11_left_theme = ! $b11_theme_had && taxonomy_exists( 'wp_theme' ) && null !== term_exists( $b11_theme, 'wp_theme' ) ? 1 : 0;
	$b11_check(
		'清理：ysmcp03-b11-* 文章／範本／附件／修訂版、標籤、內容備份列、這次建的 wp_theme 項目都刪乾淨；wp_options 名稱跟測前一樣',
		0 === $b11_left_posts && 0 === $b11_left_terms && 0 === $b11_left_bk && 0 === $b11_left_theme && $b11_opt_names === $b11_opt_after,
		"posts={$b11_left_posts} terms={$b11_left_terms} backups={$b11_left_bk} wp_theme={$b11_left_theme} options=" . $b11_json( [ array_values( array_diff( $b11_opt_after, $b11_opt_names ) ), array_values( array_diff( $b11_opt_names, $b11_opt_after ) ) ] )
	);
}

echo "\n合計：{$b11_pass} 通過，{$b11_fail} 失敗，{$b11_skip} 略過\n";
if ( $b11_fail > 0 ) {
	exit( 1 );
}
