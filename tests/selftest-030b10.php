<?php
/**
 * YS MCP 0.3.0-beta.10 自我測試：beta.9 不安全 HTML 檢查（YSHtmlGuard）獨立審查找到的繞法與漏查的寫入路徑、錯誤回應的錯誤碼與細節、
 * SKILLS「適用」欄。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-030b10.php --user=<有 unfiltered_html 的管理員>
 * 涵蓋（編號＝測項分組）：
 * 1 svg／math 的 CDATA。 2 svg／math 與 select 裡 style、title、textarea、xmp 的 <!--（CSS 的 width < 600px 照收）。
 * 3 區塊註解正則解析失敗（520KB 的 `} ` 回溯上限）與 \x0B：拒收、記整份內容雜湊的發現、tokenize 回 WP_Error。
 * 4 反斜線：check_stored（原樣與 wp_unslash 後都查）、WooCommerce 存檔模擬、訂單筆記；分類項目、媒體 alt、Navigation 標題存進去的跟送來的一樣；
 *   terms-assign 用名稱新建的項目要檢查。
 * 5 check_value 遇到含 <!-- 與 wp: 的字串走整篇內容檢查（小工具 instance.raw.content）。
 * 6 引號逃脫模擬不擋一般英文（Don't、Women's、JSON 的 It's \"online\"）。 7 rest-request：params 的 id 跟路徑不同拒收。
 * 8 YS CART 訂單追蹤號、收件資料、備註、規格 update[] 的檢查；工具定義的 validate 與 customer_facing。
 * 9 第三方非唯讀 ability 的輸入嚴格檢查（不誤擋 ys-acme 名稱儲存的輸入）。
 * 10 清洗後再查：GreenShift page-create（local_css 的 tag）、內容模型的 sanitize、多語系譯文的清洗（模擬 trp_sanitize_string）。
 * 11 revision-restore 只擋修訂版裡有、目前沒有的。 12 多重集合重複抵銷。 13 屬性換順序算同一個元素。
 * 14 javascript: 只看網址屬性與網址鍵（alt="JavaScript: 入門" 照收；GreenShift dynamicAttributes 的 href、Elementor 的 link.url 照擋）。
 * 15 兩層字串化的 JSON。 16 template 裡的舊內容搬到外面算新的。 17 小工具 instance.encoded 照 WordPress 用寬鬆的 base64 解。
 * 18 錯誤回應的 structuredContent（code、message、details、approval_id）與 content[1] 的 JSON。 19 SKILLS「適用」欄（模板與 CSS）。
 * V 版本與文件。
 * 自建的東西一律帶 ysmcp03-b10 前綴：標題 ysmcp03-b10-* 的文章、頁面、附件、Navigation（含修訂版）、標籤 ysmcp03-b10-*、代理 ysmcp03-b10-agent
 * （含核准單與稽核）、只在這個程序註冊的第三方 ability ysmcp03-b10-mt/name-save 與內容模型 ysmcp03-b10-json。結束時讀回比對，wp_options 名稱跟測前一樣。
 * TranslatePress 沒裝時，這個程序裡定義一個模擬的 trp_sanitize_string()（拿掉 %xx，同 TranslatePress 的前半段；不做 kses），只影響這次執行。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（0.3.0-beta.9）新方法不存在時，該項以例外或「沒有 …」記 FAIL，不會中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Server\YSProtocol;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Content\YSContentTools;
use YangSheep\MCP\Tools\Core\YSMediaWriteTools;
use YangSheep\MCP\Tools\Core\YSNavigationTools;
use YangSheep\MCP\Tools\Core\YSOptionTools;
use YangSheep\MCP\Tools\Core\YSPostLifecycleTools;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Core\YSRestTools;
use YangSheep\MCP\Tools\Core\YSTermWriteTools;
use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;
use YangSheep\MCP\Tools\GreenShift\YSGsEnvironment;
use YangSheep\MCP\Tools\GreenShift\YSGsWriteTools;
use YangSheep\MCP\Tools\Multilingual\YSMultilingualWriter;
use YangSheep\MCP\Tools\WooCommerce\YSWooHelper;
use YangSheep\MCP\Tools\WooCommerce\YSWooOrderTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartOrderTools;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;

$b10_fail  = 0;
$b10_pass  = 0;
$b10_skip  = 0;
$b10_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b10_fail, &$b10_pass ): void {
	if ( $ok ) {
		++$b10_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b10_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$b10_skipped = static function ( string $label, string $why ) use ( &$b10_skip ): void {
	++$b10_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b10_try = static function ( string $label, callable $fn ) use ( $b10_check ): void {
	try {
		$r = $fn();
		$b10_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b10_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b10_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$b10_call = static function ( string $class, string $method, array $args ) {
	$m = new \ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true ); // 8.1 起不用（8.5 起呼叫會有棄用警告）。
	}
	return $m->invokeArgs( null, $args );
};
$b10_read    = static fn( string $rel ): string => (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$b10_unsafe  = 'ys_mcp_unsafe_html';
$b10_blocked = static fn( $r ): bool => is_wp_error( $r ) && 'ys_mcp_unsafe_html' === $r->get_error_code();
$b10_kinds   = static fn( $r ): array => is_wp_error( $r ) ? array_values( array_map( 'strval', array_column( (array) ( ( (array) $r->get_error_data() )['details'] ?? [] ), 'kind' ) ) ) : [];
$b10_p       = static fn( string $html ): string => '<!-- wp:paragraph -->' . $html . '<!-- /wp:paragraph -->';
$b10_html    = static fn( string $html ): string => '<!-- wp:html -->' . $html . '<!-- /wp:html -->';
$b10_doc     = static fn( $html, string $old = '' ) => YSHtmlGuard::check_document( (string) $html, $old, 'content' );
$b10_val     = static fn( $value ) => YSHtmlGuard::check_value( $value, null, 'value' );
// 一組 [標籤, 輸入, 期望（block／pass）] 逐個跑，回 true 或不符的清單。
$b10_matrix = static function ( array $cases, callable $run ): string|bool {
	$bad = [];
	foreach ( $cases as $case ) {
		[ $label, $input, $want ] = $case;
		$r   = $run( $input );
		$got = is_wp_error( $r ) ? ( 'ys_mcp_unsafe_html' === $r->get_error_code() ? 'block' : 'error:' . $r->get_error_code() ) : 'pass';
		if ( $got !== $want ) {
			$bad[] = $label . '＝' . $got . ( is_wp_error( $r ) ? '（' . mb_substr( $r->get_error_message(), 0, 160 ) . '）' : '' );
		}
	}
	return [] === $bad ? true : implode( '；', $bad );
};
$b10_count = static function ( string $title ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = %s AND post_type <> 'revision'", $title ) ); // phpcs:ignore WordPress.DB
};
// 建一篇內容原樣存的文章（被改了就直接寫回，當作「之前就存在的內容」）。
$b10_insert = static function ( string $title, string $content, string $type = 'post', string $status = 'draft' ): int {
	global $wpdb;
	$id = (int) wp_insert_post(
		wp_slash(
			[
				'post_type'    => $type,
				'post_title'   => $title,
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
// 直接改資料庫裡的內容（不經 wp_update_post，不另外產生修訂版）。
$b10_set_content = static function ( int $id, string $content ): void {
	global $wpdb;
	$wpdb->update( $wpdb->posts, [ 'post_content' => $content ], [ 'ID' => $id ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	clean_post_cache( $id );
};
$b10_content = static function ( int $id ): string {
	clean_post_cache( $id );
	$post = get_post( $id );
	return $post instanceof \WP_Post ? (string) $post->post_content : '';
};

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb, $wp_current_filter;
$b10_admin    = get_current_user_id();
$b10_left_sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( 'ysmcp03-b10-' ) . '%' ); // phpcs:ignore WordPress.DB
if ( (int) $wpdb->get_var( $b10_left_sql ) > 0 ) { // phpcs:ignore WordPress.DB
	echo "FAIL  已經有標題 ysmcp03-b10-* 的文章（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( [] !== (array) get_terms( [ 'taxonomy' => 'post_tag', 'hide_empty' => false, 'name__like' => 'ysmcp03-b10', 'fields' => 'ids' ] ) ) {
	echo "FAIL  已經有標籤 ysmcp03-b10-*（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
$b10_ability = 'ysmcp03-b10-mt/name-save';
if ( function_exists( 'wp_get_ability' ) && null !== wp_get_ability( $b10_ability ) ) {
	echo "FAIL  ability {$b10_ability} 已經註冊（不是這個測試建的），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
// 不新增 wp_options 列：測前測後比 option 名稱（非 transient、名稱提到 ys_mcp 或 ysmcp03）。
$b10_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$b10_opt_names = (array) $wpdb->get_col( $b10_opt_sql ); // phpcs:ignore WordPress.DB

// ─── 共用的 payload ───
// 藏在區塊註解屬性裡的引號：HTML 規則看到 <a title="…">（img 在屬性值裡），WordPress 拿掉區塊註解後 img 跑出來。
$b10_hid = static fn( string $inner ): string => '<!-- wp:paragraph --><div><a title="<!-- wp:ysmcp03/x {"a":"x\' b=\'"} /-->">' . $inner . '\'>y</a></div><!-- /wp:paragraph -->';
$b10_big = '<!-- wp:paragraph --><p><a title="<!-- wp:ysmcp03/x {"a":"x\' b=\'"} /-->"><img src=x onerror=alert(1)>\'>ysmcp03</a></p><!-- /wp:paragraph -->'
	. '<!-- wp:ysmcp03/y {' . str_repeat( '} ', 260000 ) . '} /-->';
$b10_vt  = "<!-- wp:paragraph\x0B--><p>x</p><!-- /wp:paragraph -->";
// 內容模型：清理回呼會解開實體（模擬模組的 sanitize 把文字轉成 HTML）。
$b10_models = static function ( $models ) {
	$models                     = is_array( $models ) ? $models : [];
	$models['ysmcp03-b10-json'] = [
		'label'      => 'ysmcp03 b10 JSON 測試模型',
		'post_types' => [ 'post' ],
		'meta_key'   => '_ysmcp03_b10_blocks',
		'format'     => 'json',
		'keys'       => [ 'id' => 'id', 'type' => 'type', 'data' => 'data' ],
		'schema'     => [ 'note' => [ 'label' => 'Note', 'fields' => [ 'text' => 'text' ] ] ],
		'sanitize'   => static function ( array $items ): array {
			foreach ( $items as $i => $item ) {
				if ( is_array( $item ) && isset( $item['data']['text'] ) && is_string( $item['data']['text'] ) ) {
					$items[ $i ]['data']['text'] = html_entity_decode( $item['data']['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
			}
			return $items;
		},
	];
	return $models;
};
$b10_trp_sim = false;
if ( ! function_exists( 'trp_sanitize_string' ) ) {
	$b10_trp_sim = true;
	/**
	 * 測試用的模擬（TranslatePress 沒裝時才定義，只在這次執行）：同 TranslatePress trp_sanitize_string() 的前半段，拿掉 %xx（不做 kses）。
	 *
	 * @param string $filtered 譯文。
	 */
	function trp_sanitize_string( $filtered ) {
		$filtered = trim( (string) $filtered );
		$found    = false;
		while ( preg_match( '/%[a-f0-9]{2}/i', $filtered, $match ) ) {
			$filtered = str_replace( $match[0], '', $filtered );
			$found    = true;
		}
		return $found ? trim( (string) preg_replace( '/ +/', ' ', $filtered ) ) : $filtered;
	}
}
$b10_agent   = 0;
$b10_reg_ok  = false;
$b10_gs_on   = YSGsEnvironment::available() && \WP_Block_Type_Registry::get_instance()->is_registered( 'greenshift-blocks/element' );
$b10_cart_on = class_exists( YSCartOrderTools::class ) && function_exists( 'wp_get_ability' ) && null !== wp_get_ability( 'ys-mcp/yscart-order-note-add' );

try {
	// ═══════════════ 0. 前提 ═══════════════
	$b10_check(
		'[0] 前提：執行的管理員有 unfiltered_html（網站沒有 DISALLOW_UNFILTERED_HTML）',
		current_user_can( 'unfiltered_html' ),
		'unfiltered_html=' . ( current_user_can( 'unfiltered_html' ) ? 'yes' : 'no' )
	);

	// ═══════════════ 1. svg／math 的 CDATA ═══════════════
	$b10_try(
		'[1] svg／math 的 CDATA（瀏覽器在 svg／math 裡當文字到 ]]>，HTML 規則當假註解到第一個 >）：藏在裡面的 ‹img onerror› 拒收；一般 HTML 的 CDATA 樣子、svg style 的 CDATA 照收',
		static fn() => $b10_matrix(
			[
				[ 'svg', '<svg><![CDATA[><a title="]]><img src=x onerror=alert(1)>">x</a>]]></svg>', 'block' ],
				[ 'math', '<math><![CDATA[x><a title="]]><img src=x onerror=alert(1)>">x</a>]]></math>', 'block' ],
				[ 'html 的 CDATA 樣子', '<p><![CDATA[ hello ]]></p>', 'pass' ],
				[ 'svg style 的 CDATA', '<svg><style><![CDATA[.st0{fill:red}]]></style></svg>', 'pass' ],
			],
			$b10_doc
		)
	);
	$b10_try(
		'[1] post-create（核准前驗證）：core/html 區塊裡的 svg CDATA 繞法拒收',
		static function () use ( $b10_html, $b10_blocked, $b10_json ) {
			$r = YSPostTools::validate_create( [ 'title' => 'ysmcp03-b10-v1', 'content' => $b10_html( '<svg><![CDATA[><a title="]]><img src=x onerror=alert(1)>">x</a>]]></svg>' ) ] );
			return $b10_blocked( $r ) ? true : $b10_json( $r );
		}
	);

	// ═══════════════ 2. rawtext 元素裡的 <!-- ═══════════════
	$b10_try(
		'[2] svg／math／select 裡的 style、title、textarea、xmp 有 ‹!--（在 svg／math 裡會被當 HTML 解析）拒收；CSS 的 width < 600px、舊網站 style 裡關好的 ‹!-- --› 照收',
		static fn() => $b10_matrix(
			[
				[ 'svg style', '<svg><style><!--</style><a title="--><img src=x onerror=alert(1)>">x</a></svg>', 'block' ],
				[ 'svg title', '<svg><title><!--</title><a title="--><img src=x onerror=alert(1)>">x</a></svg>', 'block' ],
				[ 'math textarea', '<math><textarea><!--</textarea><a title="--><img src=x onerror=alert(1)>">x</a></math>', 'block' ],
				[ 'svg xmp', '<svg><xmp><!--</xmp><a title="--><img src=x onerror=alert(1)>">x</a></svg>', 'block' ],
				[ 'select style', '<select><style><!--</style><a title="--><img src=x onerror=alert(1)>">x</a></select>', 'block' ],
				[ 'CSS width < 600px', '<style>@media (width < 600px){a{color:red}}</style>', 'pass' ],
				[ '關好的註解', '<style><!-- a{color:red} --></style>', 'pass' ],
			],
			$b10_doc
		)
	);
	$b10_try(
		'[2] post-create（核准前驗證）：‹svg›‹style›‹!--… 拒收；‹style› 的 width < 600px 照收',
		static function () use ( $b10_html, $b10_blocked, $b10_json ) {
			$a = YSPostTools::validate_create( [ 'title' => 'ysmcp03-b10-v2', 'content' => $b10_html( '<svg><style><!--</style><a title="--><img src=x onerror=alert(1)>">x</a></svg>' ) ] );
			$b = YSPostTools::validate_create( [ 'title' => 'ysmcp03-b10-v2', 'content' => $b10_html( '<style>@media (width < 600px){a{color:red}}</style><p>x</p>' ) ] );
			return $b10_blocked( $a ) && true === $b ? true : $b10_json( [ $a, $b ] );
		}
	);

	// ═══════════════ 3. 區塊註解解析失敗 ═══════════════
	$b10_token   = ( new \ReflectionClassConstant( YSGsBlockText::class, 'TOKEN' ) )->getValue();
	$b10_matches = [];
	$b10_pcre    = @preg_match_all( (string) $b10_token, $b10_big, $b10_matches ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 前提：這台主機上解析失敗
	unset( $b10_matches );
	if ( false !== $b10_pcre ) {
		$b10_skipped( '[3] 520KB 的區塊註解（回溯上限）', '這台主機上 preg_match_all 沒有失敗（pcre 設定不同），重現不到' );
	} else {
		$b10_check( '[3] 前提：區塊註解正則對 520KB 的 `} ` 內容解析失敗（' . preg_last_error_msg() . '）', true );
		$b10_try(
			'[3] check_document：解析失敗拒收（details 的 kind 是 parse；0.3.0-beta.11 起叫 blockparse），不當成沒有發現；同一份內容當舊內容照收（只警告）',
			static function () use ( $b10_big, $b10_doc, $b10_blocked, $b10_kinds, $b10_json ) {
				$a = $b10_doc( $b10_big );
				$b = $b10_doc( $b10_big, $b10_big );
				return $b10_blocked( $a ) && [] !== array_intersect( [ 'parse', 'blockparse' ], $b10_kinds( $a ) ) && is_array( $b ) && [] !== $b ? true : $b10_json( [ $a, $b ] );
			}
		);
		$b10_try(
			'[3] YSGsBlockText::tokenize：解析失敗回 WP_Error block_parse_failed（不是空的區塊樹）',
			static function () use ( $b10_big, $b10_json ) {
				$t = YSGsBlockText::tokenize( $b10_big );
				return is_wp_error( $t ) && 'block_parse_failed' === $t->get_error_code() ? true : ( is_wp_error( $t ) ? $b10_json( $t ) : '回了區塊樹（' . count( (array) $t ) . ' 個節點）' );
			}
		);
		$b10_try(
			'[3] post-create（核准前驗證）：520KB 的 payload 拒收',
			static function () use ( $b10_big, $b10_json ) {
				$r = YSPostTools::validate_create( [ 'title' => 'ysmcp03-b10-v3', 'content' => $b10_big ] );
				return is_wp_error( $r ) ? true : $b10_json( $r );
			}
		);
	}
	$b10_try(
		'[3] 區塊註解有 \x0B（各版本 WordPress 判斷不同）：check_document 拒收（kind parse；0.3.0-beta.11 起叫 blockparse）、tokenize 回 block_parse_ambiguous；一般內容照常解析',
		static function () use ( $b10_vt, $b10_doc, $b10_p, $b10_blocked, $b10_kinds, $b10_json ) {
			$a = $b10_doc( $b10_vt );
			$t = YSGsBlockText::tokenize( $b10_vt );
			$n = YSGsBlockText::tokenize( $b10_p( '<p>一般</p>' ) );
			return $b10_blocked( $a ) && [] !== array_intersect( [ 'parse', 'blockparse' ], $b10_kinds( $a ) ) && is_wp_error( $t ) && 'block_parse_ambiguous' === $t->get_error_code() && is_array( $n ) ? true : $b10_json( [ $a, is_wp_error( $t ) ? $t->get_error_code() : 'tree', is_wp_error( $n ) ? $n->get_error_code() : 'tree' ] );
		}
	);

	// ═══════════════ 4. 反斜線 ═══════════════
	$b10_try(
		'[4] check_stored：‹img o\\nerror›、java\\script: 拿掉反斜線後是事件屬性與危險網址，拒收；一般的反斜線（路徑、程式碼）照收',
		static function () use ( $b10_json ) {
			$a = YSHtmlGuard::check_stored( '<p><img src=x o\\nerror=alert(1)></p>', '', 'description' );
			$b = YSHtmlGuard::check_stored( '<a href="java\\script:alert(1)">x</a>', '', 'description' );
			$c = YSHtmlGuard::check_stored( '<p>C:\\new\\folder <code>a\\b</code></p>', '', 'description' );
			$d = YSHtmlGuard::check_stored( '<p><img src=x o\\nerror=alert(1)></p>', '<p><img src=x onerror=alert(1)></p>', 'description' );
			return is_wp_error( $a ) && is_wp_error( $b ) && is_array( $c ) && is_array( $d ) ? true : $b10_json( [ $a, $b, $c, $d ] );
		}
	);
	$b10_try(
		'[4] WooCommerce 存檔模擬（資料存放層的 wp_update_post 不先加反斜線＝存 wp_unslash 後的）：原樣檢查會漏，拿掉反斜線後的 html_violation 抓得到；product-update 的描述與名稱改用 check_stored',
		static function () use ( $b10_read ) {
			$html   = '<p>說明 <img src=x o\\nerror=alert(1)></p>';
			$stored = (string) wp_unslash( $html );
			$src    = $b10_read( 'src/Tools/WooCommerce/YSWooProductTools.php' );
			$ok     = is_array( YSHtmlGuard::check_document( $html, '', 'description' ) ) && false !== strpos( $stored, 'onerror' ) && null !== YSWooHelper::html_violation( $stored )
				&& is_wp_error( YSHtmlGuard::check_stored( $html, '', 'description' ) ) && substr_count( $src, 'YSHtmlGuard::check_stored(' ) >= 3 && false !== strpos( $src, 'html_violation( (string) wp_unslash( $html ) )' );
			return $ok ? true : 'check_stored 呼叫 ' . substr_count( $src, 'YSHtmlGuard::check_stored(' ) . ' 處';
		}
	);
	$b10_try(
		'[4] WooCommerce 訂單筆記（wp_insert_comment 會拿掉反斜線）：‹img o\\nerror› 拒收',
		static function () use ( $b10_call, $b10_blocked, $b10_json ) {
			$r = $b10_call( YSWooOrderTools::class, 'note_arg', [ [ 'note' => 'ysmcp03 <img src=x o\\nerror=alert(1)> 筆記' ] ] );
			$o = $b10_call( YSWooOrderTools::class, 'note_arg', [ [ 'note' => 'ysmcp03 路徑 C:\\new 一般筆記' ] ] );
			return $b10_blocked( $r ) && is_string( $o ) ? true : $b10_json( [ $r, $o ] );
		}
	);
	$b10_term_id = 0;
	$b10_try(
		'[4] term-create：描述與名稱的反斜線照存（wp_insert_term 會拿掉反斜線，`o\\nerror` 存成 onerror）',
		static function () use ( &$b10_term_id, $b10_json ) {
			$desc = '<p>ysmcp03 a\\b <img src=x o\\nerror=alert(1)></p>';
			$r    = YSTermWriteTools::create( [ 'taxonomy' => 'post_tag', 'name' => 'ysmcp03-b10-term a\\b', 'description' => $desc ] );
			if ( ! is_array( $r ) ) {
				return $b10_json( $r );
			}
			$b10_term_id = (int) ( $r['term']['id'] ?? 0 );
			$term        = get_term( $b10_term_id, 'post_tag' );
			$saved       = $term instanceof \WP_Term ? (string) $term->description : '';
			$name        = $term instanceof \WP_Term ? (string) $term->name : '';
			return false !== strpos( $saved, 'a\\b' ) && false === stripos( $saved, 'onerror' ) && 'ysmcp03-b10-term a\\b' === $name ? true : $b10_json( [ $name, $saved ] );
		}
	);
	$b10_try(
		'[4] term-update：名稱的反斜線照存（wp_update_term 會拿掉反斜線）',
		static function () use ( &$b10_term_id, $b10_json ) {
			if ( $b10_term_id <= 0 ) {
				return '上一項沒有建立標籤';
			}
			$r    = YSTermWriteTools::update( [ 'taxonomy' => 'post_tag', 'term_id' => $b10_term_id, 'name' => 'ysmcp03-b10-term2 c\\d' ] );
			$term = get_term( $b10_term_id, 'post_tag' );
			return is_array( $r ) && $term instanceof \WP_Term && 'ysmcp03-b10-term2 c\\d' === $term->name ? true : $b10_json( [ $r, $term instanceof \WP_Term ? $term->name : null ] );
		}
	);
	$b10_asg = $b10_insert( 'ysmcp03-b10-assign', $b10_p( '<p>分類測試</p>' ) );
	$b10_try(
		'[4] terms-assign：用名稱新建的項目也檢查不安全 HTML（拒收、沒有建標籤）；一般名稱照建',
		static function () use ( $b10_asg, $b10_blocked, $b10_json ) {
			$a = YSTermWriteTools::assign( [ 'post_id' => $b10_asg, 'taxonomy' => 'post_tag', 'mode' => 'append', 'terms' => [ 'ysmcp03-b10-asg<img src=x onerror=alert(1)>' ] ] );
			$x = get_terms( [ 'taxonomy' => 'post_tag', 'hide_empty' => false, 'name__like' => 'ysmcp03-b10-asg', 'fields' => 'names' ] );
			$b = YSTermWriteTools::assign( [ 'post_id' => $b10_asg, 'taxonomy' => 'post_tag', 'mode' => 'append', 'terms' => [ 'ysmcp03-b10-ok e\\f' ] ] );
			$y = get_terms( [ 'taxonomy' => 'post_tag', 'hide_empty' => false, 'name__like' => 'ysmcp03-b10-ok', 'fields' => 'names' ] );
			return $b10_blocked( $a ) && [] === (array) $x && is_array( $b ) && [ 'ysmcp03-b10-ok e\\f' ] === array_values( (array) $y ) ? true : $b10_json( [ $a, $x, $b, $y ] );
		}
	);
	$b10_att = (int) wp_insert_attachment(
		[
			'post_title'     => 'ysmcp03-b10-att',
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
			'post_content'   => '',
		],
		false,
		0
	);
	$b10_try(
		'[4] media-update：alt 的反斜線照存（update_post_meta 會拿掉反斜線）',
		static function () use ( $b10_att, $b10_json ) {
			if ( $b10_att <= 0 ) {
				return '建不了附件';
			}
			$r   = YSMediaWriteTools::update( [ 'media_id' => $b10_att, 'alt' => 'ysmcp03 a\\b 圖' ] );
			$alt = (string) get_post_meta( $b10_att, '_wp_attachment_image_alt', true );
			return is_array( $r ) && 'ysmcp03 a\\b 圖' === $alt ? true : $b10_json( [ $r, $alt ] );
		}
	);
	$b10_nav = $b10_insert( 'ysmcp03-b10-nav', '<!-- wp:navigation-link {"label":"首頁","url":"/"} /-->', 'wp_navigation', 'publish' );
	$b10_try(
		'[4] navigation-update：標題的反斜線照存（wp_update_post 會拿掉反斜線）',
		static function () use ( $b10_nav, $b10_json ) {
			$r = YSNavigationTools::update( [ 'navigation_id' => $b10_nav, 'title' => 'ysmcp03-b10-nav a\\b' ] );
			clean_post_cache( $b10_nav );
			$t = (string) get_post( $b10_nav )->post_title;
			return is_array( $r ) && 'ysmcp03-b10-nav a\\b' === $t ? true : $b10_json( [ $r, $t ] );
		}
	);

	// ═══════════════ 5. check_value 遇到區塊內容 ═══════════════
	$b10_widget = '<!-- wp:paragraph --><p><a title="<!-- wp:ysmcp03/x {"a":"x\' b=\'"} /-->"><img src=x onerror=alert(1)>\'>x</a></p><!-- /wp:paragraph -->';
	$b10_try(
		'[5] check_value：字串同時有 ‹!-- 與 wp: 時走整篇內容檢查（拿掉區塊註解後 img 跑出來），拒收；一般值照收',
		static function () use ( $b10_widget, $b10_val, $b10_blocked, $b10_json ) {
			$a = $b10_val( [ 'instance' => [ 'raw' => [ 'content' => $b10_widget ] ] ] );
			$b = $b10_val( [ 'instance' => [ 'raw' => [ 'content' => '<!-- wp:paragraph --><p>一般</p><!-- /wp:paragraph -->' ] ] ] );
			return $b10_blocked( $a ) && is_array( $b ) ? true : $b10_json( [ $a, $b ] );
		}
	);
	$b10_try(
		'[5] rest-request（核准前驗證）：小工具格式的 instance.raw.content 拒收（1.1.0 起 POST /wp/v2/widgets 整條封鎖 ys_mcp_rest_blocked；同樣的內容送 /wp/v2/widget-types/block/encode 照樣擋不安全 HTML）',
		static function () use ( $b10_widget, $b10_blocked, $b10_json ) {
			$r = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/widgets', 'params' => [ 'id_base' => 'block', 'sidebar' => 'wp_inactive_widgets', 'instance' => [ 'raw' => [ 'content' => $b10_widget ] ] ] ] );
			$e = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/widget-types/block/encode', 'params' => [ 'instance' => [ 'raw' => [ 'content' => $b10_widget ] ] ] ] );
			return is_wp_error( $r ) && 'ys_mcp_rest_blocked' === $r->get_error_code() && $b10_blocked( $e ) ? true : $b10_json( [ $r, $e ] );
		}
	);

	// ═══════════════ 6. 引號逃脫模擬不擋一般英文 ═══════════════
	$b10_try(
		'[6] 一般英文的撇號與引號照收（Don\'t miss our online store、Women\'s Only、{"textContent":"It\'s \"online\""}、ys-acme 名稱）；真的逃出引號的事件屬性照擋',
		static fn() => $b10_matrix(
			[
				[ 'Don\'t miss', [ 'text' => "Don't miss our online store" ], 'pass' ],
				[ 'Women\'s Only', [ 'label' => "Women's Only" ], 'pass' ],
				[ 'textContent', [ 'v' => '{"textContent":"It\'s \"online\""}' ], 'pass' ],
				[ 'onboarding', [ 'v' => "We're onboarding \"online\" stores" ], 'pass' ],
				[ 'acme 名冊', [ 'list' => 'group', 'name' => "Women's Tower 社區", 'city' => '台北市', 'region' => '', 'status' => '招募中' ], 'pass' ],
				[ '單引號逃脫', [ 'x' => "x' onmouseover='alert(1)" ], 'block' ],
				[ '雙引號逃脫', [ 'x' => 'x" onfocus="alert(1)" autofocus="' ], 'block' ],
			],
			$b10_val
		)
	);
	$b10_try(
		'[6] option-update（只檢查）：「Don\'t miss our online store」照收、沒寫入',
		static function () use ( $b10_json ) {
			$r = YSOptionTools::can_update( [ 'name' => 'ysmcp03_b10_opt', 'value' => "Don't miss our online store" ] );
			return true === $r && false === get_option( 'ysmcp03_b10_opt' ) ? true : $b10_json( $r );
		}
	);

	// ═══════════════ 7. rest-request 的 params.id ═══════════════
	$b10_rest_a = $b10_insert( 'ysmcp03-b10-rest-a', $b10_p( '<p onclick="track()">A 的舊追蹤</p>' ) );
	$b10_rest_b = $b10_insert( 'ysmcp03-b10-rest-b', $b10_p( '<p>B 一般</p>' ) );
	$b10_try(
		'[7] rest-request：POST /wp/v2/posts/{A} 帶 params.id={B}（WordPress 會改 B）拒收 ys_mcp_rest_param_conflict（details 寫 params.id）；同一個 id 照收；GET 的查詢參數蓋過路徑也拒收',
		static function () use ( $b10_rest_a, $b10_rest_b, $b10_content, $b10_json ) {
			$a = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts/' . $b10_rest_a, 'params' => [ 'id' => $b10_rest_b, 'content' => $b10_content( $b10_rest_a ) ] ] );
			$b = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts/' . $b10_rest_a, 'params' => [ 'id' => $b10_rest_a, 'title' => 'ysmcp03-b10-rest-a' ] ] );
			$c = YSRestTools::validate( [ 'method' => 'GET', 'path' => '/wp/v2/posts/' . $b10_rest_a, 'params' => [ 'id' => (string) $b10_rest_b ] ] );
			$d = is_wp_error( $a ) ? (array) ( ( (array) $a->get_error_data() )['details'] ?? [] ) : [];
			$ok = is_wp_error( $a ) && 'ys_mcp_rest_param_conflict' === $a->get_error_code() && 'params.id' === ( $d[0]['field'] ?? '' ) && true === $b
				&& is_wp_error( $c ) && 'ys_mcp_rest_param_conflict' === $c->get_error_code();
			return $ok ? true : $b10_json( [ $a, $b, $c ] );
		}
	);

	// ═══════════════ 8. YS CART ═══════════════
	if ( ! $b10_cart_on ) {
		$b10_skipped( '[8] YS CART', 'YS CART 工具包沒載入' );
	} else {
		$b10_try(
			'[8] 備註與追蹤號的檢查（note_check、tracking_check）：新寫的 onerror 拒收；訂單原本的追蹤號就有的只警告、照收；一般值照收',
			static function () use ( $b10_call, $b10_blocked, $b10_json ) {
				$o = (object) [
					'tracking_number'  => 'TW<b onclick="t()">1</b>',
					'shipping_carrier' => '',
				];
				$a = $b10_call( YSCartOrderTools::class, 'note_check', [ 'ysmcp03 <img src=x onerror=alert(1)>' ] );
				$b = $b10_call( YSCartOrderTools::class, 'note_check', [ 'ysmcp03 一般備註' ] );
				$c = $b10_call( YSCartOrderTools::class, 'tracking_check', [ $o, '<img src=x onerror=alert(1)>', '' ] );
				$d = $b10_call( YSCartOrderTools::class, 'tracking_check', [ $o, 'TW<b onclick="t()">1</b>', '' ] );
				$e = $b10_call( YSCartOrderTools::class, 'tracking_check', [ $o, 'TW123456789', '黑貓' ] );
				$f = $b10_call( YSCartOrderTools::class, 'tracking_check', [ $o, 'TW1', '<a href="javascript:alert(1)">x</a>' ] );
				return $b10_blocked( $a ) && true === $b && $b10_blocked( $c ) && true === $d && true === $e && $b10_blocked( $f ) ? true : $b10_json( [ $a, $b, $c, $d, $e, $f ] );
			}
		);
		$b10_try(
			'[8] 工具定義：order-note-add、order-tracking-update 有核准前驗證（ys_validate）；order-tracking-update、order-customer-update 標成 customer_facing',
			static function () use ( $b10_json ) {
				$note  = wp_get_ability( 'ys-mcp/yscart-order-note-add' );
				$track = wp_get_ability( 'ys-mcp/yscart-order-tracking-update' );
				$cust  = wp_get_ability( 'ys-mcp/yscart-order-customer-update' );
				$got   = [
					'note_validate'  => $note ? is_callable( $note->get_meta_item( 'ys_validate', null ) ) : null,
					'track_validate' => $track ? is_callable( $track->get_meta_item( 'ys_validate', null ) ) : null,
					'track_facing'   => $track ? true === $track->get_meta_item( 'ys_customer_facing', false ) : null,
					'cust_facing'    => $cust ? true === $cust->get_meta_item( 'ys_customer_facing', false ) : null,
				];
				return [ true, true, true, true ] === array_values( $got ) ? true : $b10_json( $got );
			}
		);
		$b10_orders = $wpdb->prefix . 'ys_ec_orders';
		$b10_order  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $b10_orders ) ) === $b10_orders ? (int) $wpdb->get_var( "SELECT id FROM {$b10_orders} ORDER BY id DESC LIMIT 1" ) : 0; // phpcs:ignore WordPress.DB
		if ( $b10_order <= 0 || ! YSCartOrderTools::fresh( $b10_order ) ) {
			$b10_skipped( '[8] 真的訂單（validate_customer、validate_note、validate_tracking）', '這個網站沒有 YS CART 訂單' );
		} else {
			$b10_try(
				'[8] 真的訂單 #' . $b10_order . '（只驗證、不寫）：收件資料、備註、追蹤號的 onerror 都在開核准單前拒收；一般值照收',
				static function () use ( $b10_order, $b10_blocked, $b10_json ) {
					$a = YSCartOrderTools::validate_customer( [ 'order_id' => $b10_order, 'fields' => [ 'shipping_address' => 'ysmcp03 <img src=x onerror=alert(1)>' ] ] );
					$b = method_exists( YSCartOrderTools::class, 'validate_note' ) ? YSCartOrderTools::validate_note( [ 'order_id' => $b10_order, 'note' => '<img src=x onerror=alert(1)>' ] ) : '沒有 validate_note';
					$c = method_exists( YSCartOrderTools::class, 'validate_tracking' ) ? YSCartOrderTools::validate_tracking( [ 'order_id' => $b10_order, 'tracking_number' => '<img src=x onerror=alert(1)>' ] ) : '沒有 validate_tracking';
					$d = method_exists( YSCartOrderTools::class, 'validate_note' ) ? YSCartOrderTools::validate_note( [ 'order_id' => $b10_order, 'note' => 'ysmcp03 一般備註' ] ) : '沒有 validate_note';
					return $b10_blocked( $a ) && $b10_blocked( $b ) && $b10_blocked( $c ) && true === $d ? true : $b10_json( [ $a, $b, $c, $d ] );
				}
			);
		}
		$b10_products = $wpdb->prefix . 'ys_ec_products';
		$b10_variants = $wpdb->prefix . 'ys_ec_product_variants';
		$b10_var_row  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $b10_variants ) ) === $b10_variants
			? $wpdb->get_row( "SELECT p.id AS pid, v.id AS vid FROM {$b10_products} p JOIN {$b10_variants} v ON v.product_id = p.id AND v.is_active = 1 WHERE p.type = 'variable' AND p.status <> 'trash' ORDER BY p.id DESC, v.id ASC LIMIT 1" ) // phpcs:ignore WordPress.DB
			: null;
		if ( ! is_object( $b10_var_row ) ) {
			$b10_skipped( '[8] 規格 update[]（validate_variants）', '這個網站沒有啟用中的多規格 YS CART 商品' . ( '' !== (string) $wpdb->last_error ? '（查詢錯誤：' . mb_substr( (string) $wpdb->last_error, 0, 120 ) . '）' : '' ) );
		} else {
			$b10_try(
				'[8] 規格 update[]（商品 #' . (int) $b10_var_row->pid . ' 規格 #' . (int) $b10_var_row->vid . '，只驗證、不寫）：sku 的 onerror 拒收；一般 sku 照收',
				static function () use ( $b10_var_row, $b10_blocked, $b10_json ) {
					$p    = YSCartProductTools::fresh_product( (int) $b10_var_row->pid );
					$base = [ 'product_id' => (int) $b10_var_row->pid, 'expected_hash' => $p ? YSCartEnv::product_hash( $p ) : '' ];
					$a    = YSCartProductTools::validate_variants( $base + [ 'update' => [ [ 'variant_id' => (int) $b10_var_row->vid, 'sku' => '<img src=x onerror=alert(1)>' ] ] ] );
					$b    = YSCartProductTools::validate_variants( $base + [ 'update' => [ [ 'variant_id' => (int) $b10_var_row->vid, 'sku' => 'YSMCP03-B10-SKU' ] ] ] );
					return $b10_blocked( $a ) && true === $b ? true : $b10_json( [ $a, $b ] );
				}
			);
		}
	}

	// ═══════════════ 9. 第三方非唯讀 ability ═══════════════
	$b10_mt = [
		'list'   => 'group',
		'name'   => "Women's Tower 社區",
		'city'   => '台北市',
		'region' => '',
		'status' => '招募中',
	];
	$b10_try(
		'[9] foreign_html_check：第三方寫入工具的整份輸入嚴格檢查（‹img onerror› 拒收）；ys-acme 名稱儲存的輸入照收；唯讀工具、本外掛的工具不在這裡查',
		static function () use ( $b10_ability, $b10_mt, $b10_blocked, $b10_json ) {
			$a = YSToolCaller::foreign_html_check( $b10_ability, YSAbilityPolicy::RISK_WRITE, $b10_mt );
			$b = YSToolCaller::foreign_html_check( $b10_ability, YSAbilityPolicy::RISK_WRITE, [ 'name' => '<img src=x onerror=alert(1)>' ] );
			$c = YSToolCaller::foreign_html_check( $b10_ability, YSAbilityPolicy::RISK_READ, [ 'name' => '<img src=x onerror=alert(1)>' ] );
			$d = YSToolCaller::foreign_html_check( 'ys-mcp/post-create', YSAbilityPolicy::RISK_WRITE, [ 'name' => '<img src=x onerror=alert(1)>' ] );
			return true === $a && $b10_blocked( $b ) && true === $c && true === $d ? true : $b10_json( [ $a, $b, $c, $d ] );
		}
	);
	// 註冊測試用的第三方 ability（只在這次請求；模擬 ys-acme 的名稱儲存，只記呼叫次數、不寫資料）。
	$b10_cat = function_exists( 'wp_get_ability' ) && wp_get_ability( 'ys-mcp/site-overview' ) ? (string) wp_get_ability( 'ys-mcp/site-overview' )->get_category() : '';
	if ( '' !== $b10_cat && function_exists( 'wp_register_ability' ) ) {
		$GLOBALS['ysmcp03_b10_mt_calls'] = 0;
		$wp_current_filter[]             = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊這一個測試 ability 時模擬 hook 中
		try {
			$b10_str    = [ 'type' => 'string' ];
			$b10_reg_ok = (bool) wp_register_ability(
				$b10_ability,
				[
					'label'               => 'ysmcp03 b10 第三方寫入測試',
					'description'         => 'ysmcp03 測試用（模擬名稱儲存），測完取消註冊；只記呼叫次數、不寫資料。',
					'category'            => $b10_cat,
					'input_schema'        => [
						'type'       => 'object',
						'properties' => [
							'list'   => $b10_str,
							'name'   => $b10_str,
							'city'   => $b10_str,
							'region' => $b10_str,
							'status' => $b10_str,
						],
					],
					'execute_callback'    => static function () {
						$GLOBALS['ysmcp03_b10_mt_calls'] = (int) ( $GLOBALS['ysmcp03_b10_mt_calls'] ?? 0 ) + 1;
						return [ 'ok' => true ];
					},
					'permission_callback' => static fn() => current_user_can( 'manage_options' ),
					'meta'                => [
						'annotations'   => [
							'readonly'    => false,
							'destructive' => false,
						],
						'ys_capability' => 'read',
					],
				]
			);
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	// ─── 經過 YSToolCaller 的流程（9、18）：代理綁目前的管理員 ───
	$b10_made_agent = YSAgentRepository::create( [ 'name' => 'ysmcp03-b10-agent', 'user_id' => $b10_admin ], $b10_admin );
	if ( is_wp_error( $b10_made_agent ) ) {
		$b10_skipped( '[9][18] YSToolCaller 流程', '建立測試代理失敗：' . $b10_made_agent->get_error_message() );
	} else {
		$b10_agent  = (int) $b10_made_agent[0];
		$b10_grants = [
			'ys-mcp/post-create' => 'auto',
			'ys-mcp/post-update' => 'approval',
		];
		if ( $b10_reg_ok ) {
			$b10_grants[ $b10_ability ] = 'auto';
		}
		YSGrantRepository::replace( $b10_agent, $b10_grants );
		YSRequestContext::set( YSAgentRepository::find( $b10_agent ), '127.0.0.1' );
		$b10_names = array_column( YSToolCatalog::list_tools(), 'name' );
		$b10_rpc   = static function ( int $rpc, string $tool, array $args ): array {
			$res  = YSToolCaller::call( $rpc, [ 'name' => $tool, 'arguments' => $args ] );
			$r    = (array) ( $res['result'] ?? [] );
			$meta = json_decode( (string) ( $r['content'][1]['text'] ?? '' ), true );
			return [
				'error' => true === ( $r['isError'] ?? null ),
				'text'  => (string) ( $r['content'][0]['text'] ?? '' ),
				'meta'  => is_array( $meta ) ? $meta : null,
				'sc'    => is_array( $r['structuredContent'] ?? null ) ? $r['structuredContent'] : null,
			];
		};
		$b10_mt_tool = YSAbilityPolicy::tool_name( $b10_ability );
		if ( ! $b10_reg_ok || ! in_array( $b10_mt_tool, $b10_names, true ) ) {
			$b10_skipped( '[9] 第三方寫入工具的完整流程', $b10_reg_ok ? '工具不在這個代理的 tools/list（站上的存取政策）' : '註冊不了測試用的 ability' );
		} else {
			$b10_try(
				'[9] 流程：第三方寫入工具送 ys-acme 名稱照執行；送 ‹img onerror› 拒收 ys_mcp_unsafe_html、沒執行',
				static function () use ( $b10_rpc, $b10_mt_tool, $b10_mt, $b10_json ) {
					$a     = $b10_rpc( 1001, $b10_mt_tool, $b10_mt );
					$after = (int) ( $GLOBALS['ysmcp03_b10_mt_calls'] ?? 0 );
					$b     = $b10_rpc( 1002, $b10_mt_tool, [ 'name' => 'ysmcp03 <img src=x onerror=alert(1)>' ] );
					$calls = (int) ( $GLOBALS['ysmcp03_b10_mt_calls'] ?? 0 );
					$ok    = ! $a['error'] && 1 === $after && $b['error'] && false !== strpos( $b['text'], '不安全的 HTML' ) && 1 === $calls;
					return $ok ? true : $b10_json( [ $a, $b, $calls ] );
				}
			);
		}
		if ( ! in_array( 'ys-mcp__post-create', $b10_names, true ) ) {
			$b10_skipped( '[18] 錯誤回應（post-create）', '管理員的權限上限不含 post-create（站上的存取政策）' );
		} else {
			$b10_try(
				'[18] 錯誤回應：post-create 寫 onerror → isError、structuredContent {code: ys_mcp_unsafe_html, message, details[kind=on, field, message]}、content[1] 是 {code, details} 的 JSON；沒建文章',
				static function () use ( $b10_rpc, $b10_count, $b10_json ) {
					$r       = $b10_rpc( 1801, 'ys-mcp__post-create', [ 'title' => 'ysmcp03-b10-flow', 'content' => '<!-- wp:paragraph --><p>x <img src=x onerror=alert(1)></p><!-- /wp:paragraph -->' ] );
					$sc      = (array) $r['sc'];
					$details = (array) ( $sc['details'] ?? [] );
					$ok      = $r['error'] && 'ys_mcp_unsafe_html' === ( $sc['code'] ?? '' ) && $r['text'] === ( $sc['message'] ?? null ) && [] !== $details
						&& in_array( 'on', array_column( $details, 'kind' ), true ) && '' !== (string) ( $details[0]['message'] ?? '' ) && '' !== (string) ( $details[0]['field'] ?? '' )
						&& 'ys_mcp_unsafe_html' === ( $r['meta']['code'] ?? '' ) && is_array( $r['meta']['details'] ?? null ) && ! isset( $r['meta']['message'] ) && 0 === $b10_count( 'ysmcp03-b10-flow' );
					return $ok ? true : $b10_json( $r );
				}
			);
			$b10_try(
				'[18] 錯誤回應：沒授權的工具 → structuredContent.code not_granted（同一個出口）',
				static function () use ( $b10_rpc, $b10_json ) {
					$r = $b10_rpc( 1802, 'ys-mcp__post-trash', [ 'post_id' => 1 ] );
					return $r['error'] && 'not_granted' === ( $r['sc']['code'] ?? '' ) && 'not_granted' === ( $r['meta']['code'] ?? '' ) ? true : $b10_json( $r );
				}
			);
		}
		$b10_upd = $b10_insert( 'ysmcp03-b10-flow-upd', $b10_p( '<p>要核准</p>' ) );
		if ( ! in_array( 'ys-mcp__post-update', $b10_names, true ) ) {
			$b10_skipped( '[18] 錯誤回應（待核准）', '管理員的權限上限不含 post-update（站上的存取政策）' );
		} else {
			$b10_try(
				'[18] 待核准：structuredContent {code: approval_required, approval_id}，跟訊息裡的核准單號一樣；content[1] 也帶 approval_id',
				static function () use ( $b10_rpc, $b10_upd, $b10_json ) {
					$r  = $b10_rpc( 1803, 'ys-mcp__post-update', [ 'post_id' => $b10_upd, 'title' => 'ysmcp03-b10-flow-upd2' ] );
					$id = preg_match( '/核准單 #(\d+)/u', $r['text'], $m ) ? (int) $m[1] : 0;
					$ok = $r['error'] && 'approval_required' === ( $r['sc']['code'] ?? '' ) && $id > 0 && $id === (int) ( $r['sc']['approval_id'] ?? 0 ) && $id === (int) ( $r['meta']['approval_id'] ?? 0 );
					return $ok ? true : $b10_json( $r );
				}
			);
		}
		YSRequestContext::clear();
		wp_set_current_user( $b10_admin );
	}
	$b10_try(
		'[18] error_details：只留小寫英數底線鍵的純量（最多 8 鍵）、字串拿掉 HTML 與主機路徑並截 200 字、秘密鍵遮蔽、最多 20 項；tool_error 的格式',
		static function () use ( $b10_json ) {
			$items = [];
			for ( $i = 0; $i < 25; $i++ ) {
				$items[] = [
					'kind'    => 'on',
					'Bad-Key' => 'x',
					'message' => '<b>粗</b> /var/lib/ysmcp03/secret.php ' . str_repeat( '長', 300 ),
					'nested'  => [ 'a' => 1 ],
					'api_key' => 'ysmcp03-not-a-real-secret',
					'line'    => 3,
				];
			}
			$d   = YSToolCaller::error_details( new \WP_Error( 'x', 'm', [ 'details' => $items ] ) );
			$one = $d[0] ?? [];
			$enc = (string) wp_json_encode( $d, JSON_UNESCAPED_UNICODE );
			$e   = YSProtocol::tool_error( '訊息', 'ysmcp03_code', [ [ 'kind' => 'x' ] ], [ 'approval_id' => 0 ] );
			$m   = json_decode( (string) ( $e['content'][1]['text'] ?? '' ), true );
			$ok  = 20 === count( $d ) && [ 'kind', 'message', 'api_key', 'line' ] === array_keys( $one ) && false === strpos( $enc, '<b>' ) && false === strpos( $enc, '/var/lib' )
				&& mb_strlen( (string) $one['message'] ) <= 200 && false === strpos( $enc, 'ysmcp03-not-a-real-secret' ) && 3 === $one['line']
				&& [] === YSToolCaller::error_details( null ) && [] === YSToolCaller::error_details( new \WP_Error( 'x', 'm', [ 'details' => 'str' ] ) )
				&& true === $e['isError'] && '訊息' === $e['content'][0]['text'] && [ 'code' => 'ysmcp03_code', 'details' => [ [ 'kind' => 'x' ] ] ] === $m
				&& [ 'code' => 'ysmcp03_code', 'message' => '訊息', 'details' => [ [ 'kind' => 'x' ] ] ] === $e['structuredContent'];
			return $ok ? true : $b10_json( [ $one, count( $d ), $e ] );
		}
	);
	$b10_try(
		'[18] 錯誤的 details：YSHtmlGuard（kind、field、message、attribute）都帶；最多 20 項；一樣的發現只列一次',
		static function () use ( $b10_doc, $b10_json ) {
			// 一樣的發現會去重（同一個 ‹p onclick› 30 次只算 1 項），所以用 30 個不同名稱的 on* 屬性。
			$many = '';
			for ( $i = 0; $i < 30; $i++ ) {
				$many .= '<p onysmcp' . chr( 97 + intdiv( $i, 26 ) ) . chr( 97 + $i % 26 ) . '="a()">x</p>';
			}
			$a  = $b10_doc( '<img src=x onerror=alert(1)>' );
			$b  = $b10_doc( $many );
			$c  = $b10_doc( str_repeat( '<p onclick="a()">x</p>', 30 ) );
			$da = is_wp_error( $a ) ? (array) ( ( (array) $a->get_error_data() )['details'] ?? [] ) : [];
			$db = is_wp_error( $b ) ? (array) ( ( (array) $b->get_error_data() )['details'] ?? [] ) : [];
			$dc = is_wp_error( $c ) ? (array) ( ( (array) $c->get_error_data() )['details'] ?? [] ) : [];
			$ok = 'on' === ( $da[0]['kind'] ?? '' ) && 'content' === ( $da[0]['field'] ?? '' ) && 'onerror' === ( $da[0]['attribute'] ?? '' ) && '' !== (string) ( $da[0]['message'] ?? '' ) && 20 === count( $db ) && 1 === count( $dc );
			return $ok ? true : $b10_json( [ $da, count( $db ), count( $dc ) ] );
		}
	);

	// ═══════════════ 10. 清洗後再查 ═══════════════
	if ( $b10_gs_on ) {
		$b10_try(
			'[10] greenshift-page-create：local_css 的 tag 帶 ‹img onerror›（正規化後併進 dynamicGClasses）拒收，沒有建頁面',
			static function () use ( $b10_blocked, $b10_count, $b10_json ) {
				$attrs = [
					'id'        => 'gsbp-b10a001',
					'localId'   => 'gsbp-b10a001',
					'type'      => 'inner',
					'className' => 'pg-ysmcp03-b10',
				];
				$markup = '<!-- wp:greenshift-blocks/element ' . serialize_block_attributes( $attrs ) . ' --><div class="pg-ysmcp03-b10"></div><!-- /wp:greenshift-blocks/element -->';
				$r      = YSGsWriteTools::page_create(
					[
						'title'     => 'ysmcp03-b10-gs',
						'markup'    => $markup,
						'local_css' => [
							[
								'name' => 'pg-ysmcp03-b10',
								'css'  => '.pg-ysmcp03-b10{margin:0}',
								'tag'  => '<img src=x onerror=alert(1)>',
							],
						],
					]
				);
				return $b10_blocked( $r ) && 0 === $b10_count( 'ysmcp03-b10-gs' ) ? true : $b10_json( $r );
			}
		);
	} else {
		$b10_skipped( '[10] greenshift-page-create', 'GreenShift 沒載入' );
	}
	add_filter( YSContentModels::FILTER, $b10_models );
	YSContentModels::reset();
	$b10_cm = $b10_insert( 'ysmcp03-b10-model', '' );
	update_post_meta( $b10_cm, '_ysmcp03_b10_blocks', wp_slash( (string) wp_json_encode( [ [ 'id' => 'n1', 'type' => 'note', 'data' => [ 'text' => '一般' ] ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );
	$b10_try(
		'[10] content-update：模型的 sanitize 把實體解開成 ‹img onerror›（清理前看不到）→ 清理後再查，拒收；一般文字照收',
		static function () use ( $b10_cm, $b10_blocked, $b10_json ) {
			$g = YSContentTools::get( [ 'post_id' => $b10_cm, 'model' => 'ysmcp03-b10-json' ] );
			if ( ! is_array( $g ) ) {
				return $b10_json( $g );
			}
			$base = [ 'post_id' => $b10_cm, 'model' => 'ysmcp03-b10-json', 'expected_hash' => (string) $g['content_hash'] ];
			$a    = YSContentTools::validate_update( $base + [ 'ops' => [ [ 'op' => 'update', 'uid' => 'n1', 'data' => [ 'text' => '&lt;img src=x onerror=alert(1)&gt;' ] ] ] ] );
			$b    = YSContentTools::validate_update( $base + [ 'ops' => [ [ 'op' => 'update', 'uid' => 'n1', 'data' => [ 'text' => '一般 &amp; 文字' ] ] ] ] );
			return $b10_blocked( $a ) && true === $b ? true : $b10_json( [ $a, $b ] );
		}
	);
	remove_filter( YSContentModels::FILTER, $b10_models );
	YSContentModels::reset();
	$b10_try(
		'[10] 多語系譯文：清洗（' . ( $b10_trp_sim ? '模擬的 trp_sanitize_string，拿掉 %xx' : 'TranslatePress 的 trp_sanitize_string' ) . '）後才出現的 onerror 拒收；一般譯文照收',
		static function () use ( $b10_trp_sim, $b10_blocked, $b10_json ) {
			if ( ! $b10_trp_sim ) {
				return true; // 真的 TranslatePress 清洗後還會跑 kses，這裡只驗模擬的情境。
			}
			$raw = 'ysmcp03 <img src=x o%41nerror=alert(1)>';
			if ( method_exists( YSMultilingualWriter::class, 'checked' ) ) {
				$a = YSMultilingualWriter::checked( $raw, '', 'Hello' );
				$b = YSMultilingualWriter::checked( '你好 %41', '', 'Hello' );
			} else {
				// 0.3.0-beta.9 的寫入順序（apply()）：清洗前查一次，清洗完就存。
				$a = null === YSMultilingualWriter::unsafe_error( $raw, '', 'Hello' ) ? YSMultilingualWriter::clean( $raw ) : new \WP_Error( 'ys_mcp_unsafe_html', 'x' );
				$b = YSMultilingualWriter::clean( '你好 %41' );
			}
			return $b10_blocked( $a ) && '你好' === $b ? true : $b10_json( [ $a, $b ] );
		}
	);

	// ═══════════════ 11. revision-restore ═══════════════
	$b10_rv = $b10_insert( 'ysmcp03-b10-rev', $b10_p( '<p><img src=x onerror=alert(1)>舊版</p>' ) );
	$b10_r1 = $b10_rv > 0 && wp_revisions_enabled( get_post( $b10_rv ) ) ? (int) wp_save_post_revision( $b10_rv ) : 0;
	if ( $b10_r1 <= 0 ) {
		$b10_skipped( '[11] revision-restore', '存不了修訂版（這個網站關了修訂版？）' );
	} else {
		$b10_safe = $b10_p( '<p>已經清掉的新版</p>' );
		$b10_set_content( $b10_rv, $b10_safe );
		$b10_try(
			'[11] revision-restore：修訂版有、目前沒有的 onerror（還原會放回去）在核准前驗證與執行都拒收，內容沒動',
			static function () use ( $b10_rv, $b10_r1, $b10_safe, $b10_content, $b10_blocked, $b10_json ) {
				$args = [ 'post_id' => $b10_rv, 'revision_id' => $b10_r1 ];
				$a    = method_exists( YSPostLifecycleTools::class, 'validate_restore_revision' ) ? YSPostLifecycleTools::validate_restore_revision( $args ) : '沒有 validate_restore_revision';
				$b    = YSPostLifecycleTools::restore_revision( $args );
				return $b10_blocked( $a ) && $b10_blocked( $b ) && $b10_safe === $b10_content( $b10_rv ) ? true : $b10_json( [ $a, $b, mb_substr( $b10_content( $b10_rv ), 0, 120 ) ] );
			}
		);
		$b10_try(
			'[11] revision-restore：目前內容也有同一個 onerror（舊的）只警告、照收（只驗證）',
			static function () use ( $b10_rv, $b10_r1, $b10_p, $b10_set_content, $b10_json ) {
				$b10_set_content( $b10_rv, $b10_p( '<p><img src=x onerror=alert(1)>舊版</p>' ) . $b10_p( '<p>多一段</p>' ) );
				$r = method_exists( YSPostLifecycleTools::class, 'validate_restore_revision' ) ? YSPostLifecycleTools::validate_restore_revision( [ 'post_id' => $b10_rv, 'revision_id' => $b10_r1 ] ) : '沒有 validate_restore_revision';
				return true === $r ? true : $b10_json( $r );
			}
		);
	}

	// ═══════════════ 12～16 舊內容的比對、網址判斷、JSON、template ═══════════════
	$b10_old12 = $b10_p( '<p onclick="t()">x</p>' );
	$b10_try(
		'[12] 多重集合：舊內容有 1 個 onclick，新內容藏 2 個同樣的（一個在別的屬性值裡、拿掉區塊註解後才出現）拒收；原樣保留舊的照收',
		static function () use ( $b10_hid, $b10_old12, $b10_doc, $b10_blocked, $b10_json ) {
			$a = $b10_doc( $b10_hid( '<p onclick="t()">x</p>' ) . $b10_hid( '<p onclick="t()">x</p>' ), $b10_old12 );
			$b = $b10_doc( $b10_old12 . '<p>新</p>', $b10_old12 );
			return $b10_blocked( $a ) && is_array( $b ) ? true : $b10_json( [ $a, $b ] );
		}
	);
	$b10_try(
		'[13] 屬性只換順序算同一個元素（舊的只警告、照收）；多一個屬性算新的',
		static function () use ( $b10_doc, $b10_blocked, $b10_json ) {
			$a = $b10_doc( '<img class=a onerror=alert(1) src=x>', '<img src=x onerror=alert(1) class=a>' );
			$b = $b10_doc( '<img class=a onerror=alert(1) src=x id=n>', '<img src=x onerror=alert(1) class=a>' );
			return is_array( $a ) && [] !== $a && $b10_blocked( $b ) ? true : $b10_json( [ $a, $b ] );
		}
	);
	$b10_try(
		'[14] javascript: 只看網址屬性與網址鍵：alt／title 的「JavaScript: 入門」、JSON 的 alt、GreenShift 成對的 alt、core/image 的 alt 照收；href、src、url、linkUrl、自訂鍵、成對的 href、Elementor link.url 照擋',
		static function () use ( $b10_matrix, $b10_doc, $b10_val ) {
			$docs = $b10_matrix(
				[
					[ 'img alt', '<img src="a.png" alt="JavaScript: 入門">', 'pass' ],
					[ 'a title', '<a href="/js/" title="javascript: guide">x</a>', 'pass' ],
					[ 'core/image alt', '<!-- wp:image {"alt":"JavaScript: 入門"} --><figure class="wp-block-image"><img src="a.png" alt="JavaScript: 入門"/></figure><!-- /wp:image -->', 'pass' ],
					[ 'a href', '<a href="javascript:alert(1)">x</a>', 'block' ],
					[ 'img src', '<img src="javascript:alert(1)">', 'block' ],
					[ '自訂元素 data-link-url', '<ys-x data-link-url="javascript:alert(1)">x</ys-x>', 'block' ],
				],
				$b10_doc
			);
			$vals = $b10_matrix(
				[
					[ 'JSON alt／title', [ 'alt' => 'JavaScript: 入門', 'title' => 'javascript: guide', 'imageAlt' => 'JavaScript: 入門' ], 'pass' ],
					[ '成對的 alt', [ 'dynamicAttributes' => [ [ 'name' => 'alt', 'value' => 'JavaScript: 入門' ] ] ], 'pass' ],
					[ 'url', [ 'url' => 'javascript:alert(1)' ], 'block' ],
					[ 'linkUrl', [ 'linkUrl' => 'javascript:alert(1)' ], 'block' ],
					[ '自訂鍵', [ 'foo' => 'javascript:alert(1)' ], 'block' ],
					[ '成對的 href', [ 'dynamicAttributes' => [ [ 'name' => 'href', 'value' => 'javascript:alert(1)' ] ] ], 'block' ],
					[ 'Elementor link.url', [ 'settings' => [ 'link' => [ 'url' => 'javascript:alert(1)', 'is_external' => '' ] ] ], 'block' ],
				],
				$b10_val
			);
			return true === $docs && true === $vals ? true : trim( ( true === $docs ? '' : $docs ) . '；' . ( true === $vals ? '' : $vals ), '；' );
		}
	);
	$b10_try(
		'[15] 兩層字串化的 JSON（字串解開還是 JSON 字串）：裡面的 href javascript:、onclick 鍵、區塊屬性裡的 url 都拒收；一般內容照收',
		static function () use ( $b10_matrix, $b10_val, $b10_doc, $b10_blocked, $b10_json ) {
			$vals = $b10_matrix(
				[
					[ 'href', [ 'v' => wp_json_encode( wp_json_encode( [ 'href' => 'javascript:alert(1)' ] ) ) ], 'block' ],
					[ 'onclick 鍵', [ 'v' => wp_json_encode( wp_json_encode( [ 'onclick' => 'alert(1)' ] ) ) ], 'block' ],
					[ 'HEX_TAG 的 HTML', [ 'v' => wp_json_encode( wp_json_encode( [ 'html' => '<img src=x onerror=alert(1)>' ], JSON_HEX_TAG ) ) ], 'block' ],
					[ '一般', [ 'v' => wp_json_encode( wp_json_encode( [ 'title' => 'Hello', 'url' => 'https://example.com/' ] ) ) ], 'pass' ],
				],
				$b10_val
			);
			$doc = $b10_doc( '<!-- wp:ysmcp03/x ' . wp_json_encode( [ 'v' => wp_json_encode( wp_json_encode( [ 'url' => 'javascript:alert(1)' ] ) ) ] ) . ' /-->' );
			return true === $vals && $b10_blocked( $doc ) ? true : ( true === $vals ? '' : $vals ) . ' doc=' . $b10_json( $doc );
		}
	);
	$b10_try(
		'[16] template／noscript 的位置：舊內容在 ‹template› 裡的 onerror 搬到外面拒收；留在原位照收',
		static function () use ( $b10_doc, $b10_blocked, $b10_json ) {
			$old = '<template><img src=x onerror=alert(1)></template>';
			$a   = $b10_doc( '<img src=x onerror=alert(1)><template></template>', $old );
			$b   = $b10_doc( $old . '<p>新</p>', $old );
			$c   = $b10_doc( '<img src=x onerror=alert(1)>', '<noscript><img src=x onerror=alert(1)></noscript>' );
			return $b10_blocked( $a ) && is_array( $b ) && $b10_blocked( $c ) ? true : $b10_json( [ $a, $b, $c ] );
		}
	);
	$b10_try(
		'[17] 小工具 instance.encoded：跟 WordPress 一樣用寬鬆的 base64 解（插了 * 的照解），裡面的 onerror 在 rest-request 核准前驗證拒收',
		static function () use ( $b10_blocked, $b10_json ) {
			$b64 = base64_encode( serialize( [ 'title' => 'ysmcp03', 'text' => '<img src=x onerror=alert(1)>' ] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- 測試資料
			$enc = substr( $b64, 0, 4 ) . '*' . substr( $b64, 4 );
			$d   = YSRestTools::decoded_params( [ 'instance' => [ 'encoded' => $enc ] ] );
			// 1.1.0 起 /wp/v2/widgets 整條寫入封鎖，解碼改在 /wp/v2/widget-types/{id}/encode（同樣收 instance）驗。
			$r   = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/widget-types/text/encode', 'params' => [ 'instance' => [ 'encoded' => $enc, 'hash' => 'ysmcp03' ] ] ] );
			return false !== strpos( (string) wp_json_encode( $d ), 'onerror' ) && $b10_blocked( $r ) ? true : $b10_json( [ $d, $r ] );
		}
	);

	// ═══════════════ 19. SKILLS「適用」欄 ═══════════════
	$b10_render = static function ( array $data ): string {
		ob_start();
		YSAdminMenu::include_template( 'admin/skills.php', $data );
		return (string) ob_get_clean();
	};
	$b10_try(
		'[19] SKILLS 模組層表格：來源都在 30 字寬以內時加 ys-mcp-src-fit（依內容寬）；超過或全形字太寬時不加；「+N」跟最後一個標籤包在 ys-mcp-applies__tail 一起換行',
		static function () use ( $b10_render ) {
			$folder = static fn( string $layer, string $label ): array => [ 'id' => $layer . ':' . $label, 'layer' => $layer, 'label' => $label, 'module' => '', 'exists' => true, 'files' => 1, 'bytes' => 1, 'skills' => 1, 'examples' => 0, 'errors' => 0 ];
			$skill  = static fn( string $layer, string $name, string $source, array $applies = [] ): array => [ 'name' => $name, 'description' => '說明', 'layer' => $layer, 'source' => $source, 'applies_to' => $applies, 'shadowed' => false ];
			$blocks = [];
			foreach ( [ 'product-hero', 'product-tabs', 'product-sticky-bar', 'product-faq', 'product-cta', 'product-specs', 'product-gallery' ] as $n ) {
				$blocks[] = 'ysmcp03-b10/' . $n;
			}
			$mod  = $b10_render( [ 'folders' => [ $folder( 'module', 'plugins/ysmcp03-b10/ys-mcp-skills' ) ], 'skills' => [ $skill( 'module', 'ysmcp03-b10-blocks', 'plugins/ysmcp03-b10/ys-mcp-skills/ysmcp03-b10-blocks.md', [ 'blocks' => array_slice( $blocks, 0, 7 ) ] ) ], 'examples' => [], 'errors' => [] ] );
			$cell = (string) strstr( (string) strstr( $mod, 'ysmcp03-b10-blocks</code>' ), '</tr>', true );
			$long = $b10_render( [ 'folders' => [ $folder( 'site', 'wp-content/ys-mcp-skills' ) ], 'skills' => [ $skill( 'site', 'a', 'wp-content/ys-mcp-skills/ysmcp03-a-very-long-skill-file-name-31.md' ) ], 'examples' => [], 'errors' => [] ] );
			$cjk  = $b10_render( [ 'folders' => [ $folder( 'site', 'wp-content/ys-mcp-skills' ) ], 'skills' => [ $skill( 'site', 'b', 'wp-content/ys-mcp-skills/範例官網設計規則與品牌色票說明檔.md' ) ], 'examples' => [], 'errors' => [] ] );
			$edge = $b10_render( [ 'folders' => [ $folder( 'site', 'wp-content/ys-mcp-skills' ) ], 'skills' => [ $skill( 'site', 'c', 'wp-content/ys-mcp-skills/' . str_repeat( 'a', 27 ) . '.md' ) ], 'examples' => [], 'errors' => [] ] );
			$lost = [];
			if ( false === strpos( $mod, '<table class="ysca-table ys-admin-table--compact ys-mcp-src-fit">' ) ) {
				$lost[] = '模組層沒有 ys-mcp-src-fit';
			}
			if ( 1 !== preg_match( '#<span class="ys-mcp-applies__tail"><code class="ys-mcp-tag" title="ysmcp03-b10/product-sticky-bar">product-sticky-bar</code><details class="ys-mcp-applies__more">.*?</details></span>#su', $cell ) ) {
				$lost[] = 'tail 沒有包住第 3 個標籤與 details';
			}
			if ( false !== strpos( $long, 'ys-mcp-src-fit' ) || false !== strpos( $cjk, 'ys-mcp-src-fit' ) || false === strpos( $edge, 'ys-mcp-src-fit' ) ) {
				$lost[] = '30 字寬的界線（長、全形、剛好 30）';
			}
			return [] === $lost ? true : implode( '；', $lost );
		}
	);
	$b10_try(
		'[19] SKILLS CSS：.ys-mcp-src-fit 的來源欄 width:auto、min-width:0、路徑不換行；.ys-mcp-tag margin 0、line-height 1.3；.ys-mcp-applies__tail 與展開時拆掉外框（:has(…[open])）；原本 18em／37% 的規則還在',
		static function () use ( $b10_read ) {
			$css  = $b10_read( 'assets/css/ys-mcp-admin.css' );
			$lost = [];
			foreach (
				[
					'src-fit 來源欄' => '/\.ys-mcp-src-fit\s+\.ys-mcp-col-source\s*\{[^}]*width:\s*auto;[^}]*min-width:\s*0/',
					'src-fit 路徑'  => '/\.ys-mcp-src-fit\s+\.ys-mcp-code-path\s*\{[^}]*white-space:\s*nowrap/',
					'tag margin'  => '/\.ys-mcp-tag\s*\{[^}]*margin:\s*0;/',
					'tag 行高'      => '/\.ys-mcp-tag\s*\{[^}]*line-height:\s*1\.3;/',
					'tail'        => '/\.ys-mcp-applies__tail\s*\{[^}]*display:\s*inline-flex/',
					'展開拆框'        => '/\.ys-mcp-applies__tail:has\(\s*>\s*\.ys-mcp-applies__more\[open\]\s*\)\s*\{[^}]*display:\s*contents/',
					'18em'        => '/\.ys-mcp-col-source\s*\{[^}]*min-width:\s*18em;/',
					'37%'         => '/\.ys-mcp-col-desc\s*\{[^}]*width:\s*37%;/',
				] as $label => $re
			) {
				if ( 1 !== preg_match( $re, $css ) ) {
					$lost[] = $label;
				}
			}
			return [] === $lost ? true : implode( '、', $lost );
		}
	);

	// ═══════════════ V. 版本與文件 ═══════════════
	$b10_try(
		'[V] 版本 0.3.0-beta.10 以上（外掛標頭與常數一致）；README 有安全規則的細節與錯誤回應格式；CHANGELOG 有 1.0.0 段，寫到 ys_mcp_unsafe_html、structuredContent（1.0.0 起 CHANGELOG 只有正式版一段）',
		static function () use ( $b10_read ) {
			$readme = $b10_read( 'README.md' );
			$log    = $b10_read( 'CHANGELOG.md' );
			$main   = $b10_read( 'ys-mcp.php' );
			$lost   = [];
			if ( ! version_compare( YS_MCP_VERSION, '0.3.0-beta.10', '>=' ) || false === strpos( $main, 'Version:     ' . YS_MCP_VERSION ) ) {
				$lost[] = 'version ' . YS_MCP_VERSION;
			}
			foreach ( [ '### 錯誤回應', 'structuredContent', 'ys_mcp_rest_param_conflict', '解析與比對的細節', 'check_stored' ] as $needle ) {
				if ( false === strpos( $readme, $needle ) ) {
					$lost[] = 'README ' . $needle;
				}
			}
			foreach ( [ '## 1.0.0（2026-12-02）', '1.0.0 以前的測試版不公開', 'ys_mcp_unsafe_html', 'structuredContent' ] as $needle ) {
				if ( false === strpos( $log, $needle ) ) {
					$lost[] = 'CHANGELOG ' . $needle;
				}
			}
			return [] === $lost ? true : implode( '；', $lost );
		}
	);
} catch ( \Throwable $e ) {
	$b10_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	YSRequestContext::clear();
	wp_set_current_user( $b10_admin );
	remove_filter( YSContentModels::FILTER, $b10_models );
	YSContentModels::reset();
	if ( $b10_reg_ok && function_exists( 'wp_unregister_ability' ) && null !== wp_get_ability( $b10_ability ) ) {
		wp_unregister_ability( $b10_ability );
	}
	unset( $GLOBALS['ysmcp03_b10_mt_calls'] );
	// 代理（含核准單與稽核）：讀回名稱再刪。
	if ( $b10_agent > 0 ) {
		$b10_ag = YSAgentRepository::find( $b10_agent );
		if ( is_array( $b10_ag ) && 'ysmcp03-b10-agent' === $b10_ag['name'] ) {
			YSAgentRepository::revoke( $b10_agent );
			YSAgentRepository::delete( $b10_agent );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $b10_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $b10_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	// 標籤 ysmcp03-b10-*：讀回名稱再刪。
	foreach ( (array) get_terms( [ 'taxonomy' => 'post_tag', 'hide_empty' => false, 'name__like' => 'ysmcp03-b10' ] ) as $b10_term ) {
		if ( $b10_term instanceof \WP_Term && 0 === strpos( $b10_term->name, 'ysmcp03-b10-' ) ) {
			wp_delete_term( $b10_term->term_id, 'post_tag' );
		}
	}
	delete_option( 'ysmcp03_b10_opt' );
	// 標題 ysmcp03-b10-* 的文章、頁面、附件、Navigation（含修訂版本；meta 跟著刪）：讀回標題再刪。
	$b10_ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s AND post_type <> 'revision'", $wpdb->esc_like( 'ysmcp03-b10-' ) . '%' ) ); // phpcs:ignore WordPress.DB
	foreach ( $b10_ids as $b10_id ) {
		$b10_id   = (int) $b10_id;
		$b10_post = get_post( $b10_id );
		if ( ! $b10_post instanceof \WP_Post || 0 !== strpos( (string) $b10_post->post_title, 'ysmcp03-b10-' ) ) {
			continue;
		}
		if ( 'attachment' === $b10_post->post_type ) {
			wp_delete_attachment( $b10_id, true );
			continue;
		}
		foreach ( wp_get_post_revisions( $b10_id ) as $b10_rev ) {
			wp_delete_post_revision( $b10_rev );
		}
		wp_delete_post( $b10_id, true );
	}
	$b10_opt_after   = (array) $wpdb->get_col( $b10_opt_sql ); // phpcs:ignore WordPress.DB
	$b10_left_posts  = (int) $wpdb->get_var( $b10_left_sql ); // phpcs:ignore WordPress.DB
	$b10_left_revs   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_title LIKE %s", $wpdb->esc_like( 'ysmcp03-b10-' ) . '%' ) ); // phpcs:ignore WordPress.DB
	$b10_left_terms  = count( (array) get_terms( [ 'taxonomy' => 'post_tag', 'hide_empty' => false, 'name__like' => 'ysmcp03-b10', 'fields' => 'ids' ] ) );
	$b10_left_agent  = $b10_agent > 0 && is_array( YSAgentRepository::find( $b10_agent ) ) ? 1 : 0;
	$b10_left_abil   = function_exists( 'wp_get_ability' ) && null !== wp_get_ability( $b10_ability ) ? 1 : 0;
	$b10_check(
		'清理：ysmcp03-b10-* 文章／頁面／附件／Navigation／修訂版、標籤、代理、測試用 ability 都刪乾淨；wp_options 名稱跟測前一樣',
		0 === $b10_left_posts && 0 === $b10_left_revs && 0 === $b10_left_terms && 0 === $b10_left_agent && 0 === $b10_left_abil && $b10_opt_names === $b10_opt_after,
		"posts={$b10_left_posts} revisions={$b10_left_revs} terms={$b10_left_terms} agent={$b10_left_agent} ability={$b10_left_abil} options=" . $b10_json( [ array_values( array_diff( $b10_opt_after, $b10_opt_names ) ), array_values( array_diff( $b10_opt_names, $b10_opt_after ) ) ] )
	);
}

echo "\n合計：{$b10_pass} 通過，{$b10_fail} 失敗，{$b10_skip} 略過\n";
if ( $b10_fail > 0 ) {
	exit( 1 );
}
