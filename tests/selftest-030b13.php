<?php
/**
 * YS MCP 0.3.0-beta.13 自我測試：讓連進來的 AI 懂 WordPress 與 WooCommerce（內附官方知識、兩份入門 skill），
 * 官方 abilities（WordPress 核心、WooCommerce）經 YS MCP 的授權、核准與 HTML 檢查使用；網址被擋的訊息。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-030b13.php --user=<管理員>
 * 涵蓋（編號＝測項分組）：
 * 1 共用層 skill：wordpress-basics、woocommerce-basics、wp-block-markup、wp-block-style 有檔、前言格式對（name、description、applies_to）、
 *   官方內容有來源與授權標示、不含會被遮蔽的長十六進位字串；guide-get 不帶前言；woocommerce-basics 只在 WooCommerce 工具包啟用時可用；
 *   站台層同名檔照舊規則覆蓋。
 * 2 initialize 的提示：wordpress-basics 一律提示；woocommerce-basics 只在有 WooCommerce、沒有 YS CART 時提示；有 YS CART 時
 *   提示讀 yscart、不要套 WooCommerce 的觀念；有 skill-get 授權時建議用 skill-get。
 * 3 授權條件：mcp-adapter/ 整個命名空間封鎖（不列、不給、組合不含、已存的授權也叫不到）；filter 只能加；
 *   woocommerce/order-update-status 永遠核准；已知官方 ability 的條件核准（寄信給顧客、上架、改價、永久刪除）。
 * 4 網址訊息：只有網址類的發現時訊息是「不安全的網址」、details 的 kind 是 url；HTML 類維持「不安全的 HTML」；錯誤碼不變。
 * 5 第三方 abilities 的分組與預設模式（假的 ability，只在這個程序註冊）：woocommerce/ → 「WooCommerce 官方能力」、core/ →
 *   「WordPress 官方能力」；唯讀進「唯讀」、寫入與破壞性進「商店管理」；破壞性預設核准；最上層 oneOf 的 inputSchema 攤平；
 *   經 YSToolCaller 的流程（列出、HTML 檢查、核准、skill-get、guide-get、initialize）。
 * 6 指引內容：兩份入門 skill 涵蓋規格列出的主題、附對應工具；woocommerce／yscart 指引互相指路；規格文件更新。
 * 7 真的官方 abilities（網站有 WooCommerce 10.9 以上的 7 個 woocommerce/ ability 才跑）：分組、風險與預設模式、預設組合、tools/list
 *   與 inputSchema 攤平、唯讀工具執行、mcp-adapter 封鎖、描述的 HTML／網址檢查、上架開核准單、草稿直接建、改名直接執行／改價開核准單、
 *   永久刪除開核准單／移到垃圾桶直接執行、改訂單狀態永遠核准、寄給顧客的訂單備註開核准單（用真的訂單 ID，只到核准單為止）。
 * V 版本與文件（含 README 的第三方授權段）。
 * 自建的東西一律帶 ysmcp03-b13 前綴：代理 ysmcp03-b13-agent、ysmcp03-b13-real（含核准單與稽核）、只在這個程序註冊的假 ability
 * （woocommerce/ysmcp03-b13-*、core/ysmcp03-b13-info、mcp-adapter/ysmcp03-b13-exec；網站沒有真的 WooCommerce abilities 時另外
 * 以官方名稱註冊假的 woocommerce/product-create 等，只記呼叫次數、不寫資料）、暫存資料夾 ysmcp03-b13-*（站台層覆蓋測試）；
 * [7] 只建名稱 ysmcp03-b13-real 開頭的草稿商品（結束時讀回名稱、永久刪除）；訂單只拿最新一筆的 ID 測「停在核准單」（不執行、不寫訂單，
 * 核准單在結束時跟代理一起刪）。
 * 結束時讀回比對，wp_options 名稱跟測前一樣、沒有留下文章。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（0.3.0-beta.12）新方法不存在時，該項以例外或不符記 FAIL，不會中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Agents\YSQuickCreate;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Guides\YSGuideRepository;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Server\YSMcpServer;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\Skills\YSSkillParser;
use YangSheep\MCP\Tools\Skills\YSSkillRepository;
use YangSheep\MCP\Tools\Skills\YSSkillTools;
use YangSheep\MCP\Tools\WooCommerce\YSWooHelper;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

$b13_fail  = 0;
$b13_pass  = 0;
$b13_skip  = 0;
$b13_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b13_fail, &$b13_pass ): void {
	if ( $ok ) {
		++$b13_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b13_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$b13_skipped = static function ( string $label, string $why ) use ( &$b13_skip ): void {
	++$b13_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b13_try = static function ( string $label, callable $fn ) use ( $b13_check ): void {
	try {
		$r = $fn();
		$b13_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b13_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b13_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$b13_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$b13_has  = static fn( string $hay, string ...$needles ): bool => [] === array_filter( $needles, static fn( $n ) => false === strpos( $hay, $n ) );
$b13_miss = static fn( string $hay, array $needles ): array => array_values( array_filter( $needles, static fn( $n ) => false === strpos( $hay, (string) $n ) ) );

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb, $wp_current_filter;
// 有沒有註冊（wp_get_ability 查不到會印 _doing_it_wrong 通知，先用 wp_has_ability）。
$b13_exists     = static fn( string $n ): bool => function_exists( 'wp_has_ability' ) ? wp_has_ability( $n ) : ( function_exists( 'wp_get_ability' ) && wp_get_ability( $n ) instanceof \WP_Ability );
$b13_admin      = get_current_user_id();
$b13_agent      = 0;
$b13_agent7     = 0;
$b13_registered = [];
$b13_tmp        = trailingslashit( get_temp_dir() ) . 'ysmcp03-b13-' . strtolower( wp_generate_password( 8, false ) );
$b13_left_sql   = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $wpdb->esc_like( 'ysmcp03-b13' ) . '%' ); // phpcs:ignore WordPress.DB
$b13_posts_pre  = (int) $wpdb->get_var( $b13_left_sql ); // phpcs:ignore WordPress.DB
if ( $b13_posts_pre > 0 ) {
	echo "FAIL  已經有標題含 ysmcp03-b13 的文章（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
// 不新增 wp_options 列：測前測後比 option 名稱（非 transient、名稱提到 ys_mcp 或 ysmcp03）。
$b13_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$b13_opt_names = (array) $wpdb->get_col( $b13_opt_sql ); // phpcs:ignore WordPress.DB
$b13_count_all = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB

$b13_woo    = isset( YSPackRegistry::active_packs()['woocommerce'] );
$b13_yscart = isset( YSPackRegistry::active_packs()['yscart'] );
echo "環境：WooCommerce 工具包" . ( $b13_woo ? '啟用' : '沒啟用' ) . "、YS CART 工具包" . ( $b13_yscart ? '啟用' : '沒啟用' ) . '、WooCommerce 官方 abilities ' . ( $b13_exists( 'woocommerce/products-query' ) ? '有' : '沒有' ) . "\n";

$b13_guides = [
	'wordpress-basics'   => 'guides/wordpress-basics.md',
	'woocommerce-basics' => 'guides/woocommerce-basics.md',
	'wp-block-markup'    => 'guides/wp-block-markup.md',
	'wp-block-style'     => 'guides/wp-block-style.md',
];
$b13_wp_sha  = '32ea909f7d01';
$b13_woo_sha = '89cc969d2273';

try {
	// ═══════════════ 1. 共用層 skill ═══════════════
	$b13_try(
		'[1] 四份共用 skill 有檔、前言格式對：name＝檔名、description 一行 300 字內、applies_to 有寫（物件、至少一項）',
		static function () use ( $b13_guides, $b13_read, $b13_json ) {
			$bad = [];
			foreach ( $b13_guides as $slug => $rel ) {
				$text = $b13_read( $rel );
				if ( '' === $text ) {
					$bad[] = $rel . ' 沒有檔';
					continue;
				}
				$parsed = YSSkillParser::parse_markdown( $text );
				$skill  = $parsed['skill'];
				if ( null === $skill ) {
					$bad[] = $rel . ' 解析失敗 ' . $b13_json( $parsed['errors'] );
					continue;
				}
				if ( $slug !== $skill['name'] || '' === trim( (string) $skill['description'] ) || mb_strlen( (string) $skill['description'] ) > 300 ) {
					$bad[] = $rel . ' name／description 不對 ' . $b13_json( $skill );
				}
				if ( ! is_array( $skill['applies_to'] ?? null ) || [] === $skill['applies_to'] ) {
					$bad[] = $rel . ' 沒有 applies_to';
				}
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);
	$b13_try(
		'[1] 官方內容有來源與授權標示（repo、路徑、12 字短 sha、GPL-2.0-or-later、Copyright）；檔內沒有 32 字以上的十六進位（skill-get 會遮蔽）',
		static function () use ( $b13_guides, $b13_read, $b13_wp_sha, $b13_woo_sha ) {
			$need = [
				'wp-block-markup'    => [ 'github.com/WordPress/agent-skills', 'skills/wp-patterns/references/block-markup-reference.md', $b13_wp_sha, 'GPL-2.0-or-later', 'Copyright (C) 2026 WordPress Contributors' ],
				'wp-block-style'     => [ 'github.com/WordPress/agent-skills', 'skills/wp-patterns/references/design-with-tokens.md', 'skills/wp-patterns/references/anti-patterns.md', $b13_wp_sha, 'GPL-2.0-or-later' ],
				'wordpress-basics'   => [ 'github.com/WordPress/agent-skills', 'skills/wp-block-themes', $b13_wp_sha, 'GPL-2.0-or-later' ],
				'woocommerce-basics' => [ 'github.com/woocommerce/agent-skills', $b13_woo_sha, 'GPL-2.0-or-later' ],
			];
			$bad = [];
			foreach ( $b13_guides as $slug => $rel ) {
				$text = $b13_read( $rel );
				$miss = array_values( array_filter( $need[ $slug ], static fn( $n ) => false === strpos( $text, $n ) ) );
				if ( [] !== $miss ) {
					$bad[] = $rel . ' 缺 ' . implode( '、', $miss );
				}
				if ( 1 === preg_match( '/[0-9a-f]{32,}/i', $text ) ) {
					$bad[] = $rel . ' 有 32 字以上的十六進位';
				}
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);
	$b13_try(
		'[1] 不照搬開發用內容：wp-block-style、wp-block-markup 沒有 PHP 程式（esc_html_e、get_theme_file_uri、<?php）、沒有 register_block_type、block.json、PHPStan',
		static function () use ( $b13_read ) {
			$bad = [];
			foreach ( [ 'guides/wp-block-style.md', 'guides/wp-block-markup.md', 'guides/wordpress-basics.md', 'guides/woocommerce-basics.md' ] as $rel ) {
				$text = $b13_read( $rel );
				foreach ( [ 'esc_html_e', 'get_theme_file_uri', '<?php', 'register_block_type', 'block.json', 'PHPStan', 'phpstan' ] as $word ) {
					if ( false !== strpos( $text, $word ) ) {
						$bad[] = $rel . ' 有 ' . $word;
					}
				}
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);
	$b13_try(
		'[1] 指引清單：wordpress-basics、wp-block-markup、wp-block-style 一律可用；woocommerce-basics 只在 WooCommerce 工具包啟用時可用',
		static function () use ( $b13_woo, $b13_json ) {
			$list = YSGuideRepository::available();
			$ok   = isset( $list['wordpress-basics'], $list['wp-block-markup'], $list['wp-block-style'] ) && $b13_woo === isset( $list['woocommerce-basics'] );
			return $ok ? true : $b13_json( array_keys( $list ) );
		}
	);
	$b13_try(
		'[1] guide-get／prompts 讀到的內容拿掉 YAML 前言（開頭不是 ---），本文還在',
		static function () {
			$text = (string) YSGuideRepository::get( 'wordpress-basics' );
			$ok   = '' !== $text && 0 !== strpos( ltrim( $text ), '---' ) && false === strpos( $text, 'applies_to:' ) && false !== strpos( $text, '# ' );
			return $ok ? true : mb_substr( $text, 0, 200 );
		}
	);
	$b13_try(
		'[1] 共用層索引收進四份（woocommerce-basics 看工具包）、沒有錯誤；skill-get 讀得到、layer=shared、description 照前言',
		static function () use ( $b13_woo, $b13_json ) {
			$index = YSSkillRepository::build( YSSkillRepository::roots() );
			$names = [];
			foreach ( $index['skills'] as $skill ) {
				if ( 'shared' === $skill['layer'] ) {
					$names[ $skill['name'] ] = $skill;
				}
			}
			$errs = array_values( array_filter( $index['errors'], static fn( $e ) => 'shared' === $e['layer'] ) );
			$want = [ 'wordpress-basics', 'wp-block-markup', 'wp-block-style' ];
			if ( $b13_woo ) {
				$want[] = 'woocommerce-basics';
			}
			$miss = array_values( array_diff( $want, array_keys( $names ) ) );
			$get  = YSSkillTools::get_from( $index, [ 'name' => 'wordpress-basics' ] );
			$ok   = [] === $miss && [] === $errs && $b13_woo === isset( $names['woocommerce-basics'] ) && is_array( $get ) && 'shared' === $get['layer'] && false !== strpos( (string) $get['content'], '草稿' )
				&& [] !== (array) ( $names['wp-block-markup']['applies_to']['blocks'] ?? [] );
			return $ok ? true : $b13_json( [ 'miss' => $miss, 'errors' => $errs, 'get' => is_array( $get ) ? array_diff_key( $get, [ 'content' => 1 ] ) : $get ] );
		}
	);
	$b13_try(
		'[1] 站台層同名檔覆蓋共用層（沿用既有規則）：skill-get 預設讀站台版、指定 layer=shared 讀內附版（被蓋掉）',
		static function () use ( $b13_tmp, $b13_json ) {
			if ( ! wp_mkdir_p( $b13_tmp ) || false === file_put_contents( $b13_tmp . '/wordpress-basics.md', "---\nname: wordpress-basics\ndescription: ysmcp03-b13 站台版\n---\n站台版本文 ysmcp03-b13\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return '建不了暫存資料夾';
			}
			$roots   = array_values( array_filter( YSSkillRepository::roots(), static fn( array $r ): bool => 'shared' === $r['layer'] ) );
			$roots[] = [ 'id' => 'site', 'layer' => 'site', 'rank' => 0, 'dir' => $b13_tmp, 'label' => 'wp-content/ys-mcp-skills', 'module' => '' ];
			$index   = YSSkillRepository::build( $roots );
			$a       = YSSkillTools::get_from( $index, [ 'name' => 'wordpress-basics' ] );
			$b       = YSSkillTools::get_from( $index, [ 'name' => 'wordpress-basics', 'layer' => 'shared' ] );
			$ok      = is_array( $a ) && 'site' === $a['layer'] && false !== strpos( (string) $a['content'], '站台版本文' ) && is_array( $b ) && 'shared' === $b['layer'] && true === $b['shadowed'];
			return $ok ? true : $b13_json( [ $a, is_array( $b ) ? array_diff_key( $b, [ 'content' => 1 ] ) : $b ] );
		}
	);

	// ═══════════════ 2. initialize 的提示 ═══════════════
	$b13_try(
		'[2] 提示條件（純函式）：wordpress-basics 一律；woocommerce-basics 只在有 Woo 沒 YS CART；有 YS CART 提示 yscart、不要套 WooCommerce；有 skill-get 用 skill-get，沒有用 guide-get',
		static function () use ( $b13_json ) {
			$cases = [
				'none'          => [ false, false, false ],
				'woo'           => [ true, false, true ],
				'woo-noskill'   => [ true, false, false ],
				'yscart'        => [ false, true, true ],
				'woo+yscart'    => [ true, true, true ],
			];
			$bad = [];
			foreach ( $cases as $label => [ $woo, $yscart, $skill ] ) {
				$text = YSGuideRepository::starter_text( $woo, $yscart, $skill );
				$want_woo = $woo && ! $yscart;
				if ( false === strpos( $text, 'wordpress-basics' ) ) {
					$bad[] = $label . ' 沒有 wordpress-basics';
				}
				if ( $want_woo !== ( false !== strpos( $text, 'woocommerce-basics' ) ) ) {
					$bad[] = $label . ' woocommerce-basics 提示不對';
				}
				if ( $yscart && ( false === strpos( $text, 'YS CART' ) || false === strpos( $text, 'yscart' ) || false === strpos( $text, '不是 WooCommerce' ) ) ) {
					$bad[] = $label . ' 沒有 YS CART 提示';
				}
				if ( ! $yscart && false !== strpos( $text, 'YS CART' ) ) {
					$bad[] = $label . ' 沒 YS CART 卻提到';
				}
				if ( $skill !== ( false !== strpos( $text, 'ys-mcp__skill-get' ) ) ) {
					$bad[] = $label . ' skill-get 提示不對';
				}
				if ( ! $skill && false === strpos( $text, 'ys-mcp__guide-get' ) ) {
					$bad[] = $label . ' 沒 skill-get 時沒有 guide-get';
				}
				if ( mb_strlen( $text ) > 600 ) {
					$bad[] = $label . ' 太長 ' . mb_strlen( $text );
				}
			}
			return [] === $bad ? true : implode( '；', $bad ) . ' ' . $b13_json( YSGuideRepository::starter_text( true, false, true ) );
		}
	);

	// ═══════════════ 3. 授權條件（純函式）═══════════════
	$b13_try(
		'[3] mcp-adapter/ 整個命名空間封鎖；woocommerce/、core/、ys-mcp/ 不封；filter ys_mcp_blocked_abilities 只能加（回空陣列也照樣封 mcp-adapter/）',
		static function () use ( $b13_json ) {
			$add   = static fn( $list ) => array_merge( (array) $list, [ 'ysmcp03-b13/blocked' ] );
			$clear = static fn() => [];
			$a     = [
				YSAbilityPolicy::is_blocked( 'mcp-adapter/execute-ability' ),
				YSAbilityPolicy::is_blocked( 'mcp-adapter/discover-abilities' ),
				YSAbilityPolicy::is_blocked( 'mcp-adapter/ysmcp03-b13-exec' ),
				YSAbilityPolicy::is_blocked( 'woocommerce/products-query' ),
				YSAbilityPolicy::is_blocked( 'core/get-site-info' ),
				YSAbilityPolicy::is_blocked( 'ys-mcp/post-create' ),
			];
			add_filter( 'ys_mcp_blocked_abilities', $add );
			$b = YSAbilityPolicy::is_blocked( 'ysmcp03-b13/blocked' );
			remove_filter( 'ys_mcp_blocked_abilities', $add );
			add_filter( 'ys_mcp_blocked_abilities', $clear );
			$c = YSAbilityPolicy::is_blocked( 'mcp-adapter/execute-ability' );
			remove_filter( 'ys_mcp_blocked_abilities', $clear );
			$d  = YSAbilityPolicy::is_blocked( 'ysmcp03-b13/blocked' );
			$ok = [ true, true, true, false, false, false ] === $a && $b && $c && ! $d;
			return $ok ? true : $b13_json( [ $a, $b, $c, $d ] );
		}
	);
	$b13_try(
		'[3] woocommerce/order-update-status 永遠要核准（比照 ys-mcp/woocommerce-order-status-update）；sanitize_mode 存 auto 也變 approval',
		static function () {
			$ok = YSAbilityPolicy::is_always_approval_name( 'woocommerce/order-update-status' ) && YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::sanitize_mode( 'woocommerce/order-update-status', 'auto' )
				&& ! YSAbilityPolicy::is_always_approval_name( 'woocommerce/products-query' );
			return $ok ? true : 'is_always_approval_name 不對';
		}
	);
	$b13_try(
		'[3] 已知官方 ability 的條件核准：order-add-note 的 customer_note=true（寄給顧客）、product-create 的 status=publish／future、product-update 改價或上架、product-delete 的 force=true；其他情況與不認得的名稱不加',
		static function () use ( $b13_json ) {
			$k     = static fn( string $n, $in ) => YSAbilityPolicy::known_approval_when( $n, $in );
			$cases = [
				[ 'woocommerce/order-add-note', [ 'order_id' => 1, 'note' => 'x', 'customer_note' => true ], true ],
				[ 'woocommerce/order-add-note', [ 'order_id' => 1, 'note' => 'x', 'customer_note' => false ], false ],
				[ 'woocommerce/order-add-note', [ 'order_id' => 1, 'note' => 'x' ], false ],
				[ 'woocommerce/product-create', [ 'name' => 'x', 'status' => 'publish' ], true ],
				[ 'woocommerce/product-create', [ 'name' => 'x', 'status' => 'future' ], true ],
				[ 'woocommerce/product-create', [ 'name' => 'x', 'status' => 'draft' ], false ],
				// 0.4.0-beta.1 起：WooCommerce 建商品沒帶 status 預設直接上架，所以要核准；只有 draft／pending／private 放行。
				[ 'woocommerce/product-create', [ 'name' => 'x' ], true ],
				[ 'woocommerce/product-create', [ 'name' => 'x', 'status' => 'pending' ], false ],
				[ 'woocommerce/product-create', [ 'name' => 'x', 'status' => 'private' ], false ],
				// 照 WooCommerce 的 (bool) 轉型：字串 "false"、"1"、數字 1 在 Woo 那邊都是 true（寄給顧客／永久刪除），要核准。
				[ 'woocommerce/order-add-note', [ 'order_id' => 1, 'note' => 'x', 'customer_note' => 'false' ], true ],
				[ 'woocommerce/order-add-note', [ 'order_id' => 1, 'note' => 'x', 'customer_note' => 1 ], true ],
				[ 'woocommerce/product-delete', [ 'id' => 1, 'force' => '1' ], true ],
				[ 'woocommerce/product-update', [ 'id' => 1, 'status' => 'draft' ], false ],
				[ 'woocommerce/product-update', [ 'id' => 1, 'regular_price' => '10' ], true ],
				[ 'woocommerce/product-update', [ 'id' => 1, 'sale_price' => '' ], true ],
				[ 'woocommerce/product-update', [ 'id' => 1, 'status' => 'publish' ], true ],
				[ 'woocommerce/product-update', [ 'id' => 1, 'name' => 'x' ], false ],
				[ 'woocommerce/product-delete', [ 'id' => 1, 'force' => true ], true ],
				[ 'woocommerce/product-delete', [ 'id' => 1 ], false ],
				[ 'woocommerce/product-create', 'not-an-array', true ],
				[ 'woocommerce/products-query', [ 'search' => 'x' ], null ],
				[ 'ys-mcp/post-create', [ 'status' => 'publish' ], null ],
			];
			$bad = [];
			foreach ( $cases as [ $name, $input, $want ] ) {
				$got = $k( $name, $input );
				if ( $got !== $want ) {
					$bad[] = $name . ' ' . $b13_json( $input ) . ' → ' . var_export( $got, true );
				}
			}
			$notes = '' !== YSAbilityPolicy::known_approval_note( 'woocommerce/product-create' ) && '' === YSAbilityPolicy::known_approval_note( 'woocommerce/products-query' );
			return [] === $bad && $notes ? true : implode( '；', $bad ) . ( $notes ? '' : '；known_approval_note 不對' );
		}
	);
	$b13_try(
		'[3] 商店管理的說明寫到 WooCommerce 官方 abilities',
		static function () {
			return false !== strpos( YSToolScope::PRESET_HINTS['store'], 'WooCommerce 官方' ) ? true : YSToolScope::PRESET_HINTS['store'];
		}
	);

	// ═══════════════ 4. 網址訊息 ═══════════════
	$b13_blocked = static fn( $r ): bool => is_wp_error( $r ) && 'ys_mcp_unsafe_html' === $r->get_error_code();
	$b13_kinds   = static function ( $r ): array {
		$data = is_wp_error( $r ) ? $r->get_error_data() : null;
		return array_values( array_unique( array_map( static fn( $d ) => (string) ( $d['kind'] ?? '' ), (array) ( is_array( $data ) ? ( $data['details'] ?? [] ) : [] ) ) ) );
	};
	$b13_try(
		'[4] check_url：javascript: 網址拒收，錯誤碼 ys_mcp_unsafe_html、訊息「url 有不安全的網址，沒有寫入」、details kind=url；正常網址照收',
		static function () use ( $b13_blocked, $b13_kinds, $b13_json ) {
			$a  = YSHtmlGuard::check_url( 'javascript:alert(1)', 'url' );
			$b  = YSHtmlGuard::check_url( 'https://example.com/a', 'url' );
			$m  = is_wp_error( $a ) ? $a->get_error_message() : '';
			$ok = $b13_blocked( $a ) && 0 === strpos( $m, 'url 有不安全的網址，沒有寫入' ) && false === strpos( $m, '不安全的 HTML' ) && [ 'url' ] === $b13_kinds( $a ) && true === $b;
			return $ok ? true : $b13_json( [ $a, $b ] );
		}
	);
	$b13_try(
		'[4] 內容只有危險網址（href、實體編碼）：訊息「content 有不安全的網址」、kind=url；事件屬性、script 維持「不安全的 HTML」；網址加事件屬性一起時用「不安全的 HTML」',
		static function () use ( $b13_blocked, $b13_kinds, $b13_json ) {
			$p   = static fn( string $html ): string => '<!-- wp:paragraph --><p>' . $html . '</p><!-- /wp:paragraph -->';
			$url = YSHtmlGuard::check_document( $p( '<a href="javascript:alert(1)">x</a>' ), '', 'content' );
			$ent = YSHtmlGuard::check_document( $p( '<a href="&#106;avascript:alert(1)">x</a>' ), '', 'content' );
			$on  = YSHtmlGuard::check_document( $p( '<img src="/a.png" onerror="alert(1)">' ), '', 'content' );
			$mix = YSHtmlGuard::check_document( $p( '<a href="javascript:alert(1)" onclick="alert(1)">x</a>' ), '', 'content' );
			$msg = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_message() : '';
			$bad = [];
			foreach ( [ 'url' => $url, 'ent' => $ent ] as $k => $r ) {
				if ( ! $b13_blocked( $r ) || 0 !== strpos( $msg( $r ), 'content 有不安全的網址，沒有寫入' ) || false !== strpos( $msg( $r ), '不安全的 HTML' ) || [ 'url' ] !== $b13_kinds( $r ) ) {
					$bad[] = $k . ' ' . $b13_json( $r );
				}
			}
			if ( ! $b13_blocked( $on ) || 0 !== strpos( $msg( $on ), 'content 有不安全的 HTML，沒有寫入' ) ) {
				$bad[] = 'on ' . $b13_json( $on );
			}
			if ( ! $b13_blocked( $mix ) || 0 !== strpos( $msg( $mix ), 'content 有不安全的 HTML，沒有寫入' ) ) {
				$bad[] = 'mix ' . $b13_json( $mix );
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);
	$b13_try(
		'[4] unsafe_label：全部是 url＝「不安全的網址」；有其他種類或空的＝「不安全的 HTML」',
		static function () {
			$u  = [ 'kind' => 'url' ];
			$t  = [ 'kind' => 'tag' ];
			$ok = '不安全的網址' === YSHtmlGuard::unsafe_label( [ $u, $u ] ) && '不安全的 HTML' === YSHtmlGuard::unsafe_label( [ $u, $t ] ) && '不安全的 HTML' === YSHtmlGuard::unsafe_label( [] );
			return $ok ? true : 'unsafe_label 不對';
		}
	);
	$b13_try(
		'[4] 第三方寫入的值是危險網址（check_value 的 url_depth=1、foreign_html_check）：訊息「arguments 有不安全的網址」、kind=url',
		static function () use ( $b13_blocked, $b13_kinds, $b13_json ) {
			$a  = YSHtmlGuard::check_value( [ 'external_url' => 'javascript:alert(1)' ], null, 'arguments', false, 1 );
			$b  = YSToolCaller::foreign_html_check( 'woocommerce/ysmcp03-b13-write', YSAbilityPolicy::RISK_WRITE, [ 'external_url' => 'javascript:alert(1)' ] );
			$ok = $b13_blocked( $a ) && 0 === strpos( $a->get_error_message(), 'arguments 有不安全的網址' ) && [ 'url' ] === $b13_kinds( $a ) && $b13_blocked( $b ) && false !== strpos( $b->get_error_message(), '不安全的網址' );
			return $ok ? true : $b13_json( [ $a, $b ] );
		}
	);
	$b13_try(
		'[4] WooCommerce、Elementor 的輔助檢查（html_violation）：實體編碼的 javascript: 網址說「不安全的網址」，事件屬性照舊',
		static function () use ( $b13_json ) {
			$a  = YSWooHelper::html_violation( '<a href="&#106;avascript:alert(1)">x</a>' );
			$b  = \YangSheep\MCP\Tools\Elementor\YSElementorRules::html_violation( '<a href="&#106;avascript:alert(1)">x</a>' );
			$c  = YSWooHelper::html_violation( '<img src=x onerror=alert(1)>' );
			$ok = is_string( $a ) && false !== strpos( $a, '不安全的網址' ) && is_string( $b ) && false !== strpos( $b, '不安全的網址' ) && is_string( $c ) && false !== strpos( $c, '事件屬性' );
			return $ok ? true : $b13_json( [ $a, $b, $c ] );
		}
	);

	// ═══════════════ 5. 假的第三方 abilities（只在這個程序註冊）═══════════════
	$b13_cat = function_exists( 'wp_get_ability' ) && wp_get_ability( 'ys-mcp/site-overview' ) ? (string) wp_get_ability( 'ys-mcp/site-overview' )->get_category() : '';
	$GLOBALS['ysmcp03_b13_calls'] = [];
	$b13_exec = static function ( string $name ): callable {
		return static function ( $input = null ) use ( $name ) {
			$GLOBALS['ysmcp03_b13_calls'][ $name ] = (int) ( $GLOBALS['ysmcp03_b13_calls'][ $name ] ?? 0 ) + 1;
			unset( $input );
			return [ 'ok' => true ];
		};
	};
	$b13_ann  = static fn( ?bool $ro, ?bool $de ): array => array_filter( [ 'readonly' => $ro, 'destructive' => $de ], static fn( $v ) => null !== $v );
	$b13_str  = [ 'type' => 'string' ];
	$b13_oneof = [
		'type'  => 'object',
		'oneOf' => [
			[
				'type'                 => 'object',
				'properties'           => [
					'product_type_alias' => [ 'type' => 'string', 'enum' => [ 'physical' ], 'default' => 'physical' ],
					'name'               => $b13_str,
					'status'             => [ 'type' => 'string', 'enum' => [ 'draft', 'pending', 'private', 'publish', 'future' ] ],
					'regular_price'      => $b13_str,
				],
				'required'             => [ 'name' ],
				'additionalProperties' => false,
			],
			[
				'type'                 => 'object',
				'properties'           => [
					'product_type_alias' => [ 'type' => 'string', 'enum' => [ 'affiliate' ] ],
					'name'               => $b13_str,
					'status'             => [ 'type' => 'string', 'enum' => [ 'draft', 'pending', 'private', 'publish', 'future' ] ],
					'external_url'       => [ 'type' => 'string', 'format' => 'uri' ],
				],
				'required'             => [ 'name', 'product_type_alias' ],
				'additionalProperties' => false,
			],
		],
	];
	$b13_defs = [
		'woocommerce/ysmcp03-b13-read'    => [ $b13_ann( true, false ), [ 'type' => 'object', 'properties' => [ 'search' => $b13_str ] ] ],
		'woocommerce/ysmcp03-b13-write'   => [ $b13_ann( false, false ), [ 'type' => 'object', 'properties' => [ 'name' => $b13_str, 'description' => $b13_str, 'external_url' => $b13_str ], 'additionalProperties' => false ] ],
		'woocommerce/ysmcp03-b13-destroy' => [ $b13_ann( false, true ), [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ] ] ],
		'woocommerce/ysmcp03-b13-oneof'   => [ $b13_ann( false, false ), $b13_oneof ],
		'core/ysmcp03-b13-info'           => [ $b13_ann( true, null ), [] ],
		'mcp-adapter/ysmcp03-b13-exec'    => [ [], [ 'type' => 'object', 'properties' => [ 'ability_name' => $b13_str ] ] ],
	];
	// 網站沒有真的 WooCommerce abilities 時，以官方名稱註冊假的（annotations 照 WooCommerce 10.9.1 實測）。
	$b13_real = [
		'woocommerce/product-create'      => [ $b13_ann( false, false ), $b13_oneof ],
		'woocommerce/order-add-note'      => [ $b13_ann( false, false ), [ 'type' => 'object', 'properties' => [ 'order_id' => [ 'type' => 'integer' ], 'note' => $b13_str, 'customer_note' => [ 'type' => 'boolean' ] ], 'required' => [ 'order_id', 'note' ], 'additionalProperties' => false ] ],
		'woocommerce/order-update-status' => [ $b13_ann( null, true ), [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'status' => $b13_str ], 'required' => [ 'id', 'status' ] ] ],
	];
	$b13_fake_real = [];
	foreach ( array_keys( $b13_real ) as $b13_name ) {
		if ( ! $b13_exists( $b13_name ) ) {
			$b13_defs[ $b13_name ] = $b13_real[ $b13_name ];
			$b13_fake_real[]       = $b13_name;
		}
	}
	if ( '' !== $b13_cat && function_exists( 'wp_register_ability' ) ) {
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊測試 ability 時模擬 hook 中
		try {
			foreach ( $b13_defs as $b13_name => [ $b13_a, $b13_schema ] ) {
				if ( $b13_exists( $b13_name ) ) {
					continue;
				}
				$b13_args = [
					'label'               => 'ysmcp03 b13 ' . $b13_name,
					'description'         => 'ysmcp03 測試用（只在這個程序註冊；只記呼叫次數、不寫資料）。',
					'category'            => $b13_cat,
					'execute_callback'    => $b13_exec( $b13_name ),
					'permission_callback' => static fn() => current_user_can( 'manage_options' ),
					'meta'                => [
						'annotations'  => $b13_a,
						'show_in_rest' => true,
						'mcp'          => [ 'public' => true, 'type' => 'tool' ],
					],
				];
				if ( [] !== $b13_schema ) {
					$b13_args['input_schema'] = $b13_schema;
				}
				if ( wp_register_ability( $b13_name, $b13_args ) instanceof \WP_Ability ) {
					$b13_registered[] = $b13_name;
				}
			}
		} finally {
			array_pop( $wp_current_filter );
		}
	}
	$b13_ab = static fn( string $n ): ?\WP_Ability => $b13_exists( $n ) ? wp_get_ability( $n ) : null;
	if ( count( $b13_registered ) < 6 ) {
		$b13_skipped( '[5] 假 ability 的分組、模式與流程', '註冊不了測試用的 ability（' . count( $b13_registered ) . ' 個）' );
	} else {
		$b13_try(
			'[5] 授權頁分組：woocommerce/ 歸「WooCommerce 官方能力」、core/ 歸「WordPress 官方能力」；mcp-adapter/ 不列；排序 ys-mcp → 自建模組 → 官方 → 其他',
			static function () use ( $b13_json ) {
				$groups = YSPackRegistry::abilities_by_category();
				$names  = static fn( string $g ): array => array_map( static fn( \WP_Ability $a ): string => $a->get_name(), (array) ( $groups[ $g ] ?? [] ) );
				$all    = [];
				foreach ( $groups as $g => $list ) {
					foreach ( $list as $a ) {
						$all[ $a->get_name() ] = (string) $g;
					}
				}
				$woo  = $names( 'ys-official:woocommerce' );
				$core = $names( 'ys-official:wordpress' );
				$keys = array_keys( $groups );
				$rank = static fn( string $c ): int => 0 === strpos( $c, 'ys-mcp-' ) ? 0 : ( 0 === strpos( $c, 'ys-module:' ) ? 1 : ( 0 === strpos( $c, 'ys-official:' ) ? 2 : 3 ) );
				$ranks  = array_map( $rank, $keys );
				$sorted = $ranks;
				sort( $sorted );
				$ok = in_array( 'woocommerce/ysmcp03-b13-read', $woo, true ) && in_array( 'woocommerce/ysmcp03-b13-destroy', $woo, true ) && in_array( 'core/ysmcp03-b13-info', $core, true )
					&& ! isset( $all['mcp-adapter/ysmcp03-b13-exec'] ) && $ranks === $sorted
					&& 'WooCommerce 官方能力' === YSPackRegistry::category_label( 'ys-official:woocommerce' ) && 'WordPress 官方能力' === YSPackRegistry::category_label( 'ys-official:wordpress' );
				return $ok ? true : $b13_json( [ 'woo' => $woo, 'core' => $core, 'adapter' => $all['mcp-adapter/ysmcp03-b13-exec'] ?? '—', 'keys' => $keys ] );
			}
		);
		$b13_try(
			'[5] 風險與預設模式：唯讀＝read／auto、寫入＝write／auto、破壞性＝destructive／approval、沒寫 annotations＝destructive；order-update-status 預設 approval',
			static function () use ( $b13_ab, $b13_json ) {
				$row = static function ( string $n ) use ( $b13_ab ): string {
					$a = $b13_ab( $n );
					return null === $a ? '—' : YSAbilityPolicy::risk( $a ) . '/' . YSAbilityPolicy::default_mode_for( $a );
				};
				$got  = [
					'read'    => $row( 'woocommerce/ysmcp03-b13-read' ),
					'write'   => $row( 'woocommerce/ysmcp03-b13-write' ),
					'destroy' => $row( 'woocommerce/ysmcp03-b13-destroy' ),
					'core'    => $row( 'core/ysmcp03-b13-info' ),
					'adapter' => $row( 'mcp-adapter/ysmcp03-b13-exec' ),
					'status'  => $row( 'woocommerce/order-update-status' ),
				];
				$want = [
					'read'    => 'read/auto',
					'write'   => 'write/auto',
					'destroy' => 'destructive/approval',
					'core'    => 'read/auto',
					'adapter' => 'destructive/approval',
					'status'  => 'destructive/approval',
				];
				return $want === $got ? true : $b13_json( $got );
			}
		);
		$b13_try(
			'[5] 預設組合：woocommerce/ 的寫入與破壞性歸商店家族（進「商店管理」、不進「內容編輯」「唯讀」）；唯讀的每個組合都有；core/ 唯讀進「唯讀」；mcp-adapter/ 連「全部」、逐一勾都不含',
			static function () use ( $b13_ab, $b13_json ) {
				$s   = static fn( array $presets, array $tools = [] ): array => [ 'presets' => $presets, 'tools' => $tools ];
				$got = [
					YSToolScope::family( $b13_ab( 'woocommerce/ysmcp03-b13-write' ) ),
					YSToolScope::covers( $s( [ 'store' ] ), 'woocommerce/ysmcp03-b13-write' ),
					YSToolScope::covers( $s( [ 'store' ] ), 'woocommerce/ysmcp03-b13-destroy' ),
					YSToolScope::covers( $s( [ 'content' ] ), 'woocommerce/ysmcp03-b13-write' ),
					YSToolScope::covers( $s( [ 'read' ] ), 'woocommerce/ysmcp03-b13-write' ),
					YSToolScope::covers( $s( [ 'read' ] ), 'woocommerce/ysmcp03-b13-read' ),
					YSToolScope::covers( $s( [ 'content' ] ), 'woocommerce/ysmcp03-b13-read' ),
					YSToolScope::covers( $s( [ 'read' ] ), 'core/ysmcp03-b13-info' ),
					YSToolScope::covers( $s( [ 'all' ] ), 'mcp-adapter/ysmcp03-b13-exec' ),
					YSToolScope::covers( $s( [], [ 'mcp-adapter/ysmcp03-b13-exec' ] ), 'mcp-adapter/ysmcp03-b13-exec' ),
					YSToolScope::covers( $s( [ 'all' ] ), 'woocommerce/ysmcp03-b13-destroy' ),
				];
				$want = [ 'store', true, true, false, false, true, true, true, false, false, true ];
				return $want === $got ? true : $b13_json( $got );
			}
		);
		$b13_try(
			'[5] 快速建立的預設授權不給 mcp-adapter/；依賴檢查把 mcp-adapter/ 當成不在（已存的授權也叫不到）',
			static function () use ( $b13_registered, $b13_json ) {
				$grants = YSQuickCreate::default_grants( $b13_registered );
				$ok     = ! isset( $grants['mcp-adapter/ysmcp03-b13-exec'] ) && 'approval' === ( $grants['woocommerce/ysmcp03-b13-destroy'] ?? '' ) && 'auto' === ( $grants['woocommerce/ysmcp03-b13-write'] ?? '' )
					&& ! YSPackRegistry::dependency_ok( 'mcp-adapter/ysmcp03-b13-exec' ) && YSPackRegistry::dependency_ok( 'woocommerce/ysmcp03-b13-write' );
				return $ok ? true : $b13_json( $grants );
			}
		);
		$b13_try(
			'[5] 最上層 oneOf 的 inputSchema 攤平：沒有 oneOf／anyOf／allOf、properties 取聯集（enum 合併）、required 取交集、additionalProperties=false；說明補一句；一般 schema 不變',
			static function () use ( $b13_ab, $b13_json ) {
				$a      = $b13_ab( 'woocommerce/ysmcp03-b13-oneof' );
				$schema = YSToolCatalog::input_schema( $a, 'auto' );
				$props  = (array) ( $schema['properties'] ?? [] );
				$enum   = (array) ( $props['product_type_alias']['enum'] ?? [] );
				sort( $enum );
				$tool  = YSToolCatalog::to_tool( $a, 'auto', YSAbilityPolicy::RISK_WRITE );
				$plain = YSToolCatalog::input_schema( $b13_ab( 'woocommerce/ysmcp03-b13-write' ), 'auto' );
				$ok    = ! isset( $schema['oneOf'] ) && ! isset( $schema['anyOf'] ) && ! isset( $schema['allOf'] ) && 'object' === ( $schema['type'] ?? '' )
					&& [ 'affiliate', 'physical' ] === $enum && isset( $props['external_url'], $props['regular_price'], $props['status'], $props['name'] )
					&& [ 'name' ] === array_values( (array) ( $schema['required'] ?? [] ) ) && false === ( $schema['additionalProperties'] ?? null )
					&& false !== strpos( (string) $tool['description'], '參數依類型' ) && ! isset( $tool['inputSchema']['oneOf'] )
					&& false === strpos( (string) YSToolCatalog::to_tool( $b13_ab( 'woocommerce/ysmcp03-b13-write' ), 'auto', YSAbilityPolicy::RISK_WRITE )['description'], '參數依類型' )
					&& [ 'name', 'description', 'external_url' ] === array_keys( (array) $plain['properties'] );
				return $ok ? true : $b13_json( [ $schema, $plain ] );
			}
		);
		$b13_try(
			'[5] 官方名稱的條件核准接到 approval_when（工具說明寫出哪些情況要核准）；order-update-status 永遠核准（授權存自動也生效為要核准），說明寫「需要網站管理員核准」',
			static function () use ( $b13_ab, $b13_json ) {
				$pc  = $b13_ab( 'woocommerce/product-create' );
				$ou  = $b13_ab( 'woocommerce/order-update-status' );
				$cb  = null === $pc ? null : YSAbilityPolicy::approval_when( $pc );
				$d1  = null === $pc ? '' : (string) YSToolCatalog::to_tool( $pc, 'auto', YSAbilityPolicy::RISK_WRITE )['description'];
				// 永遠核准的工具生效模式一律是 approval（effective_mode），tools/list 走「需要網站管理員核准」那句（跟本外掛自己的永遠核准工具一樣）。
				$always = null !== $ou && YSAbilityPolicy::is_always_approval( $ou ) && YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::default_mode_for( $ou )
					&& YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::effective_mode( YSAbilityPolicy::RISK_DESTRUCTIVE, YSAbilityPolicy::MODE_AUTO, true );
				$d2  = null === $ou ? '' : (string) YSToolCatalog::to_tool( $ou, 'approval', YSAbilityPolicy::RISK_DESTRUCTIVE )['description'];
				$ok  = null !== $cb && true === $cb( [ 'name' => 'x', 'status' => 'publish' ] ) && false === $cb( [ 'name' => 'x', 'status' => 'draft' ] )
					&& false !== strpos( $d1, 'draft' ) && $always && false !== strpos( $d2, '需要網站管理員核准' );
				return $ok ? true : $b13_json( [ null === $cb, $always, $d1, $d2 ] );
			}
		);

		// ─── 經過 YSToolCaller 的流程：代理綁目前的管理員 ───
		$b13_made = YSAgentRepository::create( [ 'name' => 'ysmcp03-b13-agent', 'user_id' => $b13_admin ], $b13_admin );
		if ( is_wp_error( $b13_made ) ) {
			$b13_skipped( '[5] YSToolCaller 流程', '建立測試代理失敗：' . $b13_made->get_error_message() );
		} else {
			$b13_agent  = (int) $b13_made[0];
			$b13_grants = YSQuickCreate::default_grants( $b13_registered );
			// 直接寫進去的 mcp-adapter 授權（模擬舊資料）也要叫不到。
			$b13_grants['mcp-adapter/ysmcp03-b13-exec'] = 'auto';
			$b13_grants['ys-mcp/skill-get']             = 'auto';
			$b13_grants['ys-mcp/guide-get']             = 'auto';
			YSGrantRepository::replace( $b13_agent, $b13_grants );
			YSRequestContext::set( YSAgentRepository::find( $b13_agent ), '127.0.0.1' );
			$b13_tools = YSToolCatalog::list_tools();
			$b13_names = array_column( $b13_tools, 'name' );
			$b13_rpc   = static function ( int $rpc, string $tool, array $args ): array {
				$res = YSToolCaller::call( $rpc, [ 'name' => $tool, 'arguments' => $args ] );
				$r   = (array) ( $res['result'] ?? [] );
				return [
					'error' => true === ( $r['isError'] ?? null ),
					'text'  => (string) ( $r['content'][0]['text'] ?? '' ),
					'sc'    => is_array( $r['structuredContent'] ?? null ) ? $r['structuredContent'] : null,
				];
			};
			$b13_calls = static fn( string $n ): int => (int) ( $GLOBALS['ysmcp03_b13_calls'][ $n ] ?? 0 );
			$b13_try(
				'[5] tools/list：列出 woocommerce__ysmcp03-b13-*、core__ysmcp03-b13-info；授權裡的 mcp-adapter__ysmcp03-b13-exec 不列；oneOf 工具的 inputSchema 已攤平',
				static function () use ( $b13_names, $b13_tools, $b13_json ) {
					$want = [ 'woocommerce__ysmcp03-b13-read', 'woocommerce__ysmcp03-b13-write', 'woocommerce__ysmcp03-b13-destroy', 'woocommerce__ysmcp03-b13-oneof', 'core__ysmcp03-b13-info' ];
					$miss = array_values( array_diff( $want, $b13_names ) );
					$one  = null;
					foreach ( $b13_tools as $t ) {
						if ( 'woocommerce__ysmcp03-b13-oneof' === $t['name'] ) {
							$one = $t;
						}
					}
					$ok = [] === $miss && ! in_array( 'mcp-adapter__ysmcp03-b13-exec', $b13_names, true ) && is_array( $one ) && ! isset( $one['inputSchema']['oneOf'] );
					return $ok ? true : $b13_json( [ 'miss' => $miss, 'names' => array_values( array_filter( $b13_names, static fn( $n ) => false !== strpos( $n, 'b13' ) ) ) ] );
				}
			);
			$b13_try(
				'[5] 流程：直接呼叫 mcp-adapter__ysmcp03-b13-exec（授權表裡有舊授權）回 not_granted、訊息說被封鎖（不叫人去改存取政策或勾授權）、沒執行',
				static function () use ( $b13_rpc, $b13_calls, $b13_json ) {
					$r  = $b13_rpc( 1301, 'mcp-adapter__ysmcp03-b13-exec', [ 'ability_name' => 'woocommerce/ysmcp03-b13-destroy' ] );
					$ok = $r['error'] && 'not_granted' === ( $r['sc']['code'] ?? '' ) && 0 === $b13_calls( 'mcp-adapter/ysmcp03-b13-exec' )
						&& false !== strpos( $r['text'], '封鎖' ) && false === strpos( $r['text'], '存取政策' ) && false === strpos( $r['text'], '勾選授權' );
					return $ok ? true : $b13_json( $r );
				}
			);
			$b13_try(
				'[5] 流程：第三方寫入的 HTML 檢查——事件屬性拒收「不安全的 HTML」、javascript: 網址拒收「不安全的網址」（details kind=url），都沒執行；正常值照執行',
				static function () use ( $b13_rpc, $b13_calls, $b13_json ) {
					$a     = $b13_rpc( 1302, 'woocommerce__ysmcp03-b13-write', [ 'name' => 'ysmcp03-b13 <img src=x onerror=alert(1)>' ] );
					$b     = $b13_rpc( 1303, 'woocommerce__ysmcp03-b13-write', [ 'name' => 'ysmcp03-b13', 'external_url' => 'javascript:alert(1)' ] );
					$after = $b13_calls( 'woocommerce/ysmcp03-b13-write' );
					$c     = $b13_rpc( 1304, 'woocommerce__ysmcp03-b13-write', [ 'name' => 'ysmcp03-b13 正常', 'external_url' => 'https://example.com/x' ] );
					$kinds = array_values( array_unique( array_map( static fn( $d ) => (string) ( $d['kind'] ?? '' ), (array) ( $b['sc']['details'] ?? [] ) ) ) );
					$ok    = $a['error'] && false !== strpos( $a['text'], '不安全的 HTML' ) && $b['error'] && false !== strpos( $b['text'], '不安全的網址' ) && false === strpos( $b['text'], '不安全的 HTML' )
						&& 'ys_mcp_unsafe_html' === ( $b['sc']['code'] ?? '' ) && [ 'url' ] === $kinds && 0 === $after && ! $c['error'] && 1 === $b13_calls( 'woocommerce/ysmcp03-b13-write' );
					return $ok ? true : $b13_json( [ $a, $b, $c ] );
				}
			);
			$b13_try(
				'[5] 流程：破壞性的官方能力預設要核准——第一次呼叫回核准單、沒執行',
				static function () use ( $b13_rpc, $b13_calls, $b13_json ) {
					$r  = $b13_rpc( 1305, 'woocommerce__ysmcp03-b13-destroy', [ 'id' => 1 ] );
					$ok = $r['error'] && 'approval_required' === ( $r['sc']['code'] ?? '' ) && (int) ( $r['sc']['approval_id'] ?? 0 ) > 0 && 0 === $b13_calls( 'woocommerce/ysmcp03-b13-destroy' );
					return $ok ? true : $b13_json( $r );
				}
			);
			if ( in_array( 'woocommerce/product-create', $b13_registered, true ) && in_array( 'woocommerce/order-add-note', $b13_registered, true ) ) {
				$b13_try(
					'[5] 流程（官方名稱的假 ability）：product-create 草稿直接執行、status=publish 開核准單；order-add-note 的 customer_note=true 開核准單、false 直接執行',
					static function () use ( $b13_rpc, $b13_calls, $b13_json ) {
						$a  = $b13_rpc( 1306, 'woocommerce__product-create', [ 'name' => 'ysmcp03-b13 草稿', 'status' => 'draft' ] );
						$b  = $b13_rpc( 1307, 'woocommerce__product-create', [ 'name' => 'ysmcp03-b13 上架', 'status' => 'publish' ] );
						$c  = $b13_rpc( 1308, 'woocommerce__order-add-note', [ 'order_id' => 1, 'note' => 'ysmcp03-b13', 'customer_note' => true ] );
						$d  = $b13_rpc( 1309, 'woocommerce__order-add-note', [ 'order_id' => 1, 'note' => 'ysmcp03-b13', 'customer_note' => false ] );
						$ok = ! $a['error'] && 'approval_required' === ( $b['sc']['code'] ?? '' ) && 1 === $b13_calls( 'woocommerce/product-create' )
							&& 'approval_required' === ( $c['sc']['code'] ?? '' ) && ! $d['error'] && 1 === $b13_calls( 'woocommerce/order-add-note' );
						return $ok ? true : $b13_json( [ $a, $b, $c, $d ] );
					}
				);
			} else {
				$b13_skipped( '[5] 流程（官方名稱）', '網站有真的 WooCommerce abilities，改在 [7] 用真的測' );
			}
			$b13_try(
				'[5] 流程：skill-get 讀 wordpress-basics（layer=shared、本文沒有前言）；guide-get 讀 wp-block-markup',
				static function () use ( $b13_rpc, $b13_json ) {
					$a  = $b13_rpc( 1310, 'ys-mcp__skill-get', [ 'name' => 'wordpress-basics' ] );
					$b  = $b13_rpc( 1311, 'ys-mcp__guide-get', [ 'name' => 'wp-block-markup' ] );
					$ok = ! $a['error'] && 'shared' === ( $a['sc']['layer'] ?? '' ) && 0 !== strpos( ltrim( (string) ( $a['sc']['content'] ?? '' ) ), '---' ) && false !== strpos( (string) ( $a['sc']['content'] ?? '' ), '草稿' )
						&& ! $b['error'] && false !== strpos( $b['text'], 'wp:group' );
					return $ok ? true : $b13_json( [ $a['error'], $a['sc']['layer'] ?? null, mb_substr( $a['text'], 0, 200 ), $b['error'], mb_substr( $b['text'], 0, 200 ) ] );
				}
			);
			$b13_try(
				'[2] initialize：提示 wordpress-basics（建議用 skill-get）；woocommerce-basics 只在這個網站有 WooCommerce 工具包、沒有 YS CART 工具包時提示',
				static function () use ( $b13_woo, $b13_yscart, $b13_json ) {
					$res  = YSMcpServer::dispatch( [ 'jsonrpc' => '2.0', 'id' => 1312, 'method' => 'initialize', 'params' => [ 'protocolVersion' => '2025-06-18' ] ] );
					$text = (string) ( $res['result']['instructions'] ?? '' );
					$ok   = false !== strpos( $text, 'wordpress-basics' ) && false !== strpos( $text, 'ys-mcp__skill-get' ) && ( $b13_woo && ! $b13_yscart ) === ( false !== strpos( $text, 'woocommerce-basics' ) )
						&& $b13_yscart === ( false !== strpos( $text, '不是 WooCommerce' ) );
					return $ok ? true : $b13_json( $text );
				}
			);
			YSRequestContext::clear();
		}
	}

	// ═══════════════ 7. 真的官方 abilities（WooCommerce 10.9 以上、WordPress 核心；網站有才跑）═══════════════
	$b13_woo_real  = [ 'woocommerce/products-query', 'woocommerce/orders-query', 'woocommerce/order-add-note', 'woocommerce/order-update-status', 'woocommerce/product-create', 'woocommerce/product-delete', 'woocommerce/product-update' ];
	$b13_real_have = array_values( array_filter( $b13_woo_real, static fn( string $n ): bool => $b13_exists( $n ) && ! in_array( $n, $b13_registered, true ) ) );
	if ( count( $b13_real_have ) < count( $b13_woo_real ) || ! function_exists( 'wc_get_product' ) ) {
		$b13_skipped( '[7] 真的 WooCommerce 官方 abilities', '這個網站沒有（WooCommerce 10.9 以上才有；現有 ' . count( $b13_real_have ) . ' 個）' );
	} else {
		$b13_core_have = array_values( array_filter( [ 'core/get-site-info', 'core/get-user-info', 'core/get-environment-info' ], $b13_exists ) );
		$b13_adapter   = array_values( array_filter( [ 'mcp-adapter/execute-ability', 'mcp-adapter/discover-abilities', 'mcp-adapter/get-ability-info' ], $b13_exists ) );
		$b13_writes    = [ 'woocommerce/order-add-note', 'woocommerce/order-update-status', 'woocommerce/product-create', 'woocommerce/product-delete', 'woocommerce/product-update' ];
		// 名稱 ysmcp03-b13-real 開頭的商品（含垃圾桶）。
		$b13_pids = static function () use ( $wpdb ): array {
			return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_title LIKE %s ORDER BY ID", $wpdb->esc_like( 'ysmcp03-b13-real' ) . '%' ) ) ); // phpcs:ignore WordPress.DB
		};
		$b13_prod = static function ( int $id ): array {
			$p = wc_get_product( $id );
			return $p ? [ 'name' => $p->get_name(), 'status' => $p->get_status(), 'price' => (string) $p->get_regular_price() ] : [];
		};
		$b13_try(
			'[7] 真的：分組——7 個 woocommerce/ 歸「WooCommerce 官方能力」、core/ 的歸「WordPress 官方能力」；mcp-adapter/ 一個都不列',
			static function () use ( $b13_woo_real, $b13_core_have, $b13_json ) {
				$all = [];
				foreach ( YSPackRegistry::abilities_by_category() as $g => $list ) {
					foreach ( $list as $a ) {
						$all[ $a->get_name() ] = (string) $g;
					}
				}
				$bad = [];
				foreach ( $b13_woo_real as $n ) {
					if ( 'ys-official:woocommerce' !== ( $all[ $n ] ?? '' ) ) {
						$bad[ $n ] = $all[ $n ] ?? '—';
					}
				}
				foreach ( $b13_core_have as $n ) {
					if ( 'ys-official:wordpress' !== ( $all[ $n ] ?? '' ) ) {
						$bad[ $n ] = $all[ $n ] ?? '—';
					}
				}
				$adapter = array_values( array_filter( array_keys( $all ), static fn( $n ) => 0 === strpos( (string) $n, 'mcp-adapter/' ) ) );
				return [] === $bad && [] === $adapter && [] !== $b13_core_have ? true : $b13_json( [ 'bad' => $bad, 'adapter' => $adapter, 'core' => $b13_core_have ] );
			}
		);
		$b13_try(
			'[7] 真的：風險與預設模式（照 WooCommerce 的 annotations）——兩個查詢、core/ 的＝read／auto；order-add-note、product-create＝write／auto；order-update-status、product-delete、product-update＝destructive／approval；order-update-status 永遠核准；add-note、create、update、delete 有條件核准',
			static function () use ( $b13_core_have, $b13_json ) {
				$want = [
					'woocommerce/products-query'      => 'read/auto',
					'woocommerce/orders-query'        => 'read/auto',
					'woocommerce/order-add-note'      => 'write/auto',
					'woocommerce/product-create'      => 'write/auto',
					'woocommerce/order-update-status' => 'destructive/approval',
					'woocommerce/product-delete'      => 'destructive/approval',
					'woocommerce/product-update'      => 'destructive/approval',
				];
				foreach ( $b13_core_have as $n ) {
					$want[ $n ] = 'read/auto';
				}
				$got = [];
				foreach ( array_keys( $want ) as $n ) {
					$a         = wp_get_ability( $n );
					$got[ $n ] = $a instanceof \WP_Ability ? YSAbilityPolicy::risk( $a ) . '/' . YSAbilityPolicy::default_mode_for( $a ) : '—';
				}
				$cond = [];
				foreach ( [ 'woocommerce/order-add-note', 'woocommerce/product-create', 'woocommerce/product-update', 'woocommerce/product-delete' ] as $n ) {
					$cond[ $n ] = null !== YSAbilityPolicy::approval_when( wp_get_ability( $n ) );
				}
				$ok = $want === $got && ! in_array( false, $cond, true ) && YSAbilityPolicy::is_always_approval( wp_get_ability( 'woocommerce/order-update-status' ) );
				return $ok ? true : $b13_json( [ $got, $cond ] );
			}
		);
		$b13_try(
			'[7] 真的：預設組合——兩個查詢與 core/ 的在「唯讀」；五個寫入與破壞性在「商店管理」、不在「唯讀」「內容編輯」；mcp-adapter/ 連「全部」都不含',
			static function () use ( $b13_core_have, $b13_adapter, $b13_writes ) {
				$s   = static fn( string $p ): array => [ 'presets' => [ $p ], 'tools' => [] ];
				$bad = [];
				foreach ( array_merge( [ 'woocommerce/products-query', 'woocommerce/orders-query' ], $b13_core_have ) as $n ) {
					if ( ! YSToolScope::covers( $s( 'read' ), $n ) ) {
						$bad[] = 'read 不含 ' . $n;
					}
				}
				foreach ( $b13_writes as $n ) {
					if ( ! YSToolScope::covers( $s( 'store' ), $n ) ) {
						$bad[] = 'store 不含 ' . $n;
					}
					if ( YSToolScope::covers( $s( 'read' ), $n ) ) {
						$bad[] = 'read 含 ' . $n;
					}
					if ( YSToolScope::covers( $s( 'content' ), $n ) ) {
						$bad[] = 'content 含 ' . $n;
					}
				}
				foreach ( $b13_adapter as $n ) {
					if ( YSToolScope::covers( $s( 'all' ), $n ) ) {
						$bad[] = 'all 含 ' . $n;
					}
				}
				return [] === $bad ? true : implode( '；', $bad );
			}
		);

		// ─── 經過 YSToolCaller 的流程：代理綁目前的管理員 ───
		$b13_made7 = YSAgentRepository::create( [ 'name' => 'ysmcp03-b13-real', 'user_id' => $b13_admin ], $b13_admin );
		if ( is_wp_error( $b13_made7 ) ) {
			$b13_skipped( '[7] 真的：YSToolCaller 流程', '建立測試代理失敗：' . $b13_made7->get_error_message() );
		} else {
			$b13_agent7 = (int) $b13_made7[0];
			$b13_g7     = YSQuickCreate::default_grants( array_merge( $b13_woo_real, $b13_core_have ) );
			// 管理員可以把破壞性的改成自動：這時才看得出條件核准（改價、永久刪除要核准）。
			$b13_g7['woocommerce/product-update'] = 'auto';
			$b13_g7['woocommerce/product-delete'] = 'auto';
			// 直接寫進去的 mcp-adapter 授權（模擬舊資料）也要叫不到。
			foreach ( $b13_adapter as $b13_n ) {
				$b13_g7[ $b13_n ] = 'auto';
			}
			YSGrantRepository::replace( $b13_agent7, $b13_g7 );
			YSRequestContext::set( YSAgentRepository::find( $b13_agent7 ), '127.0.0.1' );
			$b13_tools7 = YSToolCatalog::list_tools();
			$b13_rpc7   = static function ( int $rpc, string $tool, array $args ): array {
				$res = YSToolCaller::call( $rpc, [ 'name' => $tool, 'arguments' => $args ] );
				$r   = (array) ( $res['result'] ?? [] );
				return [
					'error' => true === ( $r['isError'] ?? null ),
					'text'  => (string) ( $r['content'][0]['text'] ?? '' ),
					'sc'    => is_array( $r['structuredContent'] ?? null ) ? $r['structuredContent'] : null,
				];
			};
			$b13_try(
				'[7] 真的：tools/list 列出 woocommerce__…（7 個）與 core__…、不列 mcp-adapter__…；product-create／product-update 的 inputSchema 已攤平（product_type_alias 五種合併）；product-create 說明寫出上架要核准；order-update-status 說明寫「需要網站管理員核准」',
				static function () use ( $b13_tools7, $b13_woo_real, $b13_core_have, $b13_json ) {
					$by = [];
					foreach ( $b13_tools7 as $t ) {
						$by[ (string) $t['name'] ] = $t;
					}
					$want    = array_map( [ YSAbilityPolicy::class, 'tool_name' ], array_merge( $b13_woo_real, $b13_core_have ) );
					$miss    = array_values( array_diff( $want, array_keys( $by ) ) );
					$adapter = array_values( array_filter( array_keys( $by ), static fn( $n ) => 0 === strpos( (string) $n, 'mcp-adapter__' ) ) );
					$flat    = static function ( string $n ) use ( $by ): bool {
						$s    = (array) ( $by[ $n ]['inputSchema'] ?? [] );
						$enum = (array) ( $s['properties']['product_type_alias']['enum'] ?? [] );
						sort( $enum );
						return ! isset( $s['oneOf'] ) && ! isset( $s['anyOf'] ) && ! isset( $s['allOf'] ) && [ 'affiliate', 'digital', 'grouped', 'physical', 'virtual' ] === $enum;
					};
					$pc = (string) ( $by['woocommerce__product-create']['description'] ?? '' );
					$ou = (string) ( $by['woocommerce__order-update-status']['description'] ?? '' );
					$ok = [] === $miss && [] === $adapter && $flat( 'woocommerce__product-create' ) && $flat( 'woocommerce__product-update' )
						&& false !== strpos( $pc, 'status: "draft"' ) && false !== strpos( $pc, '網站管理員核准' ) && false !== strpos( $pc, '參數依類型' ) && false !== strpos( $ou, '需要網站管理員核准' );
					return $ok ? true : $b13_json( [ 'miss' => $miss, 'adapter' => $adapter, 'pc' => mb_substr( $pc, 0, 400 ), 'ou' => mb_substr( $ou, 0, 200 ), 'props' => array_keys( (array) ( $by['woocommerce__product-create']['inputSchema']['properties'] ?? [] ) ) ] );
				}
			);
			$b13_try(
				'[7] 真的：唯讀工具照執行——woocommerce__products-query、woocommerce__orders-query（各 1 筆）、core__get-site-info（只取 name）；成功時不印回傳內容（訂單含個資）',
				static function () use ( $b13_rpc7, $b13_core_have ) {
					$a  = $b13_rpc7( 1701, 'woocommerce__products-query', [ 'per_page' => 1 ] );
					$b  = $b13_rpc7( 1702, 'woocommerce__orders-query', [ 'per_page' => 1 ] );
					$c  = in_array( 'core/get-site-info', $b13_core_have, true ) ? $b13_rpc7( 1703, 'core__get-site-info', [ 'fields' => [ 'name' ] ] ) : [ 'error' => false, 'text' => '', 'sc' => null ];
					$ok = ! $a['error'] && ! $b['error'] && ! $c['error'];
					return $ok ? true : (string) wp_json_encode( [ $a['error'] ? mb_substr( $a['text'], 0, 200 ) : 'ok', $b['error'] ? mb_substr( $b['text'], 0, 200 ) : 'ok', $c['error'] ? mb_substr( $c['text'], 0, 200 ) : 'ok' ], JSON_UNESCAPED_UNICODE );
				}
			);
			if ( in_array( 'mcp-adapter/execute-ability', $b13_adapter, true ) ) {
				$b13_try(
					'[7] 真的：mcp-adapter__execute-ability（授權表裡有舊授權）回 not_granted、說明被封鎖，沒有代為執行 product-create',
					static function () use ( $b13_rpc7, $b13_pids, $b13_json ) {
						$r  = $b13_rpc7( 1704, 'mcp-adapter__execute-ability', [ 'ability_name' => 'woocommerce/product-create', 'parameters' => [ 'name' => 'ysmcp03-b13-real adapter', 'status' => 'draft' ] ] );
						$ok = $r['error'] && 'not_granted' === ( $r['sc']['code'] ?? '' ) && false !== strpos( $r['text'], '封鎖' ) && [] === $b13_pids();
						return $ok ? true : $b13_json( [ $r, $b13_pids() ] );
					}
				);
			} else {
				$b13_skipped( '[7] 真的：mcp-adapter 封鎖', '這個網站沒有 mcp-adapter/execute-ability' );
			}
			$b13_try(
				'[7] 真的：product-create 的描述——javascript: 連結拒收「不安全的網址」（ys_mcp_unsafe_html、kind=url）、onerror 拒收「不安全的 HTML」，都沒建商品',
				static function () use ( $b13_rpc7, $b13_pids, $b13_json ) {
					$a     = $b13_rpc7( 1705, 'woocommerce__product-create', [ 'name' => 'ysmcp03-b13-real url', 'status' => 'draft', 'description' => '<p><a href="javascript:alert(1)">看這裡</a></p>' ] );
					$b     = $b13_rpc7( 1706, 'woocommerce__product-create', [ 'name' => 'ysmcp03-b13-real html', 'status' => 'draft', 'description' => '<p><img src="x" onerror="alert(1)"></p>' ] );
					$kinds = array_values( array_unique( array_map( static fn( $d ) => (string) ( $d['kind'] ?? '' ), (array) ( $a['sc']['details'] ?? [] ) ) ) );
					$ok    = $a['error'] && 'ys_mcp_unsafe_html' === ( $a['sc']['code'] ?? '' ) && false !== strpos( $a['text'], '不安全的網址' ) && [ 'url' ] === $kinds
						&& $b['error'] && 'ys_mcp_unsafe_html' === ( $b['sc']['code'] ?? '' ) && false !== strpos( $b['text'], '不安全的 HTML' ) && [] === $b13_pids();
					return $ok ? true : $b13_json( [ $a, $b, $b13_pids() ] );
				}
			);
			$b13_try(
				'[7] 真的：product-create status=publish 開核准單、沒建商品',
				static function () use ( $b13_rpc7, $b13_pids, $b13_json ) {
					$r  = $b13_rpc7( 1707, 'woocommerce__product-create', [ 'name' => 'ysmcp03-b13-real 上架', 'status' => 'publish', 'regular_price' => '1' ] );
					$ok = $r['error'] && 'approval_required' === ( $r['sc']['code'] ?? '' ) && (int) ( $r['sc']['approval_id'] ?? 0 ) > 0 && [] === $b13_pids();
					return $ok ? true : $b13_json( [ $r, $b13_pids() ] );
				}
			);
			$b13_pid = 0;
			$b13_try(
				'[7] 真的：product-create 草稿（physical、原價 100）直接執行——商品建好、是草稿、原價 100',
				static function () use ( $b13_rpc7, $b13_pids, $b13_prod, $b13_json, &$b13_pid ) {
					$r       = $b13_rpc7( 1708, 'woocommerce__product-create', [ 'product_type_alias' => 'physical', 'name' => 'ysmcp03-b13-real 草稿', 'status' => 'draft', 'regular_price' => '100' ] );
					$ids     = $b13_pids();
					$b13_pid = 1 === count( $ids ) ? $ids[0] : 0;
					$p       = $b13_pid > 0 ? $b13_prod( $b13_pid ) : [];
					$ok      = ! $r['error'] && [ 'name' => 'ysmcp03-b13-real 草稿', 'status' => 'draft', 'price' => '100' ] === $p;
					return $ok ? true : $b13_json( [ $r['error'], mb_substr( $r['text'], 0, 300 ), $ids, $p ] );
				}
			);
			if ( $b13_pid > 0 ) {
				$b13_try(
					'[7] 真的：product-update（授權改成自動）只改名稱直接執行；改原價開核准單、原價沒變',
					static function () use ( $b13_rpc7, $b13_prod, $b13_pid, $b13_json ) {
						$a  = $b13_rpc7( 1709, 'woocommerce__product-update', [ 'id' => $b13_pid, 'name' => 'ysmcp03-b13-real 改名' ] );
						$b  = $b13_rpc7( 1710, 'woocommerce__product-update', [ 'id' => $b13_pid, 'product_type_alias' => 'physical', 'regular_price' => '90' ] );
						$p  = $b13_prod( $b13_pid );
						$ok = ! $a['error'] && 'approval_required' === ( $b['sc']['code'] ?? '' ) && 'ysmcp03-b13-real 改名' === ( $p['name'] ?? '' ) && '100' === ( $p['price'] ?? '' );
						return $ok ? true : $b13_json( [ $a['error'], mb_substr( $a['text'], 0, 300 ), $b['sc']['code'] ?? null, $p ] );
					}
				);
				$b13_try(
					'[7] 真的：product-delete（授權改成自動）force=true 開核准單、商品還在；不帶 force 直接執行＝移到垃圾桶',
					static function () use ( $b13_rpc7, $b13_prod, $b13_pid, $b13_json ) {
						$a   = $b13_rpc7( 1711, 'woocommerce__product-delete', [ 'id' => $b13_pid, 'force' => true ] );
						$mid = $b13_prod( $b13_pid );
						$b   = $b13_rpc7( 1712, 'woocommerce__product-delete', [ 'id' => $b13_pid ] );
						$p   = $b13_prod( $b13_pid );
						$ok  = 'approval_required' === ( $a['sc']['code'] ?? '' ) && 'draft' === ( $mid['status'] ?? '' ) && ! $b['error'] && 'trash' === ( $p['status'] ?? '' );
						return $ok ? true : $b13_json( [ $a['sc']['code'] ?? null, $mid, $b['error'], mb_substr( $b['text'], 0, 300 ), $p ] );
					}
				);
			} else {
				$b13_skipped( '[7] 真的：product-update、product-delete', '上一項沒有建出商品' );
			}
			// 訂單：WooCommerce 的權限檢查看得到那張訂單才放行（不存在的 ID 回 forbidden、走不到核准），所以用最新一筆真的訂單，
			// 只測會停在核准單的兩種（不執行、不寫訂單）；customer_note=false 會真的寫備註，不在真的訂單上跑（[3] 已測純函式）。
			$b13_oids = function_exists( 'wc_get_orders' ) ? (array) wc_get_orders( [ 'limit' => 1, 'return' => 'ids', 'type' => 'shop_order', 'orderby' => 'ID', 'order' => 'DESC' ] ) : [];
			$b13_oid  = (int) ( $b13_oids[0] ?? 0 );
			if ( $b13_oid <= 0 ) {
				$b13_skipped( '[7] 真的：訂單的核准', '這個網站沒有訂單' );
			} else {
				$b13_try(
					'[7] 真的：order-update-status 永遠要核准、order-add-note 的 customer_note=true（寄給顧客）開核准單——用最新一筆訂單、狀態送它現在的狀態，兩個都停在核准單；訂單狀態與備註數不變',
					static function () use ( $b13_rpc7, $b13_oid, $b13_json ) {
						$o      = wc_get_order( $b13_oid );
						$status = $o ? (string) $o->get_status() : '';
						$notes  = count( (array) wc_get_order_notes( [ 'order_id' => $b13_oid ] ) );
						$a      = $b13_rpc7( 1713, 'woocommerce__order-update-status', [ 'id' => $b13_oid, 'status' => $status ] );
						$b      = $b13_rpc7( 1714, 'woocommerce__order-add-note', [ 'id' => $b13_oid, 'note' => 'ysmcp03-b13-real', 'customer_note' => true ] );
						$o2     = wc_get_order( $b13_oid );
						$ok     = 'approval_required' === ( $a['sc']['code'] ?? '' ) && 'approval_required' === ( $b['sc']['code'] ?? '' )
							&& $o2 && $status === (string) $o2->get_status() && count( (array) wc_get_order_notes( [ 'order_id' => $b13_oid ] ) ) === $notes;
						// 只印代碼，不印訂單內容。
						return $ok ? true : $b13_json( [ $a['sc']['code'] ?? null, $b['sc']['code'] ?? null, mb_substr( $a['text'], 0, 160 ), mb_substr( $b['text'], 0, 160 ) ] );
					}
				);
			}
			YSRequestContext::clear();
		}
	}

	// ═══════════════ 6. 指引內容 ═══════════════
	$b13_try(
		'[6] wordpress-basics 涵蓋規格列出的主題，附對應工具',
		static function () use ( $b13_read, $b13_miss ) {
			$miss = $b13_miss(
				$b13_read( 'guides/wordpress-basics.md' ),
				[ 'post', 'page', '草稿', 'draft', '待審', 'pending', '已發佈', 'publish', '排程', 'future', '私密', 'private', '修訂', 'revision',
					'core/paragraph', 'core/heading', 'core/image', 'core/group', 'core/columns', 'core/buttons', '分類', 'category', '標籤', 'post_tag', '精選圖片', '媒體庫',
					'選單', '導覽', 'wp_navigation', '範本', 'wp_template', '範本元件', 'wp_template_part', '小工具', 'slug', '固定網址', '自訂文章類型',
					'垃圾桶', '首頁', 'show_on_front', 'inline style', 'script', 'theme.json',
					'posts-list', 'post-get', 'post-create', 'post-update', 'post-schedule', 'post-trash', 'revisions-list', 'revision-restore', 'blocks-get', 'block-update', 'block-insert',
					'block-types-list', 'terms-list', 'terms-assign', 'post-featured-image-set', 'media-list', 'media-upload', 'media-sideload', 'menus-list', 'navigation-get',
					'site-front-page-update', 'permalinks-flush', 'post-types-list', 'rest-request', 'wp-block-markup', 'wp-block-style' ]
			);
			return [] === $miss ? true : '缺 ' . implode( '、', $miss );
		}
	);
	$b13_try(
		'[6] woocommerce-basics 涵蓋規格列出的主題，附 YS MCP 的 woocommerce 工具與 WooCommerce 官方 abilities',
		static function () use ( $b13_read, $b13_miss ) {
			$miss = $b13_miss(
				$b13_read( 'guides/woocommerce-basics.md' ),
				[ '簡單', 'simple', '可變', 'variable', '群組', 'grouped', '外部', 'external', '規格', '變體', 'variation', '原價', '特價', 'sale_price', '庫存', 'SKU',
					'商品分類', 'product_cat', '商品標籤', 'product_tag', '訂單狀態', 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed',
					'退款', '金流', '優惠券', '運送', '稅', '購物車', '寄信', '父商品',
					'ys-mcp__woocommerce-products-list', 'ys-mcp__woocommerce-product-price-update', 'ys-mcp__woocommerce-order-status-update', 'ys-mcp__woocommerce-order-refund-create',
					'woocommerce/products-query', 'woocommerce/orders-query', 'woocommerce/product-create', 'woocommerce/product-update', 'woocommerce/product-delete',
					'woocommerce/order-update-status', 'woocommerce/order-add-note', '10.9', 'YS CART' ]
			);
			return [] === $miss ? true : '缺 ' . implode( '、', $miss );
		}
	);
	$b13_try(
		'[6] woocommerce 指引指向 woocommerce-basics；yscart 指引點出「不要套 WooCommerce 的觀念」並說差在哪；規格文件寫到兩份入門 skill 與 initialize 提示',
		static function () use ( $b13_read, $b13_miss ) {
			$bad  = [];
			$miss = $b13_miss( $b13_read( 'guides/woocommerce.md' ), [ 'woocommerce-basics' ] );
			if ( [] !== $miss ) {
				$bad[] = 'woocommerce.md 缺 ' . implode( '、', $miss );
			}
			$miss = $b13_miss( $b13_read( 'guides/yscart.md' ), [ '不要套 WooCommerce 的觀念', 'woocommerce-basics', 'wc_get_order' ] );
			if ( [] !== $miss ) {
				$bad[] = 'yscart.md 缺 ' . implode( '、', $miss );
			}
			$miss = $b13_miss( $b13_read( 'docs/skills-spec.md' ), [ 'wordpress-basics', 'woocommerce-basics', 'wp-block-markup', 'wp-block-style', 'starter_text' ] );
			if ( [] !== $miss ) {
				$bad[] = 'skills-spec.md 缺 ' . implode( '、', $miss );
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);

	// ═══════════════ V. 版本與文件 ═══════════════
	$b13_try(
		'[V] 版本不早於 0.4.0-beta.1（外掛標頭等於常數、README 寫目前版本、CHANGELOG 的 1.0.0 段寫到官方 abilities 與 mcp-adapter）；README 有第三方授權段（兩個 repo 的完整 commit、GPL-2.0-or-later）',
		static function () use ( $b13_read ) {
			$main   = $b13_read( 'ys-mcp.php' );
			$readme = $b13_read( 'README.md' );
			$log    = $b13_read( 'CHANGELOG.md' );
			$ok     = defined( 'YS_MCP_VERSION' ) && 1 === preg_match( '/\*\s*Version:\s*' . preg_quote( YS_MCP_VERSION, '/' ) . '\s*$/m', $main );
			$ok     = $ok && version_compare( YS_MCP_VERSION, '0.4.0-beta.1', '>=' );
			$ok     = $ok && false !== strpos( $log, '## 1.0.0（2026-12-02）' ) && false !== strpos( $log, '官方 abilities' ) && false !== strpos( $log, 'mcp-adapter/' ) && false !== strpos( $readme, '版本：' . YS_MCP_VERSION );
			$ok     = $ok && false !== strpos( $readme, '第三方授權' ) && false !== strpos( $readme, '32ea909f7d01be2e08fee6aff6ae449a42b9b34f' ) && false !== strpos( $readme, '89cc969d2273ac9eb668c48b7284f77e0862bb21' ) && false !== strpos( $readme, 'GPL-2.0-or-later' );
			return $ok ? true : 'YS_MCP_VERSION=' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '—' );
		}
	);
} catch ( \Throwable $e ) {
	$b13_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	YSRequestContext::clear();
	wp_set_current_user( $b13_admin );
	if ( function_exists( 'wp_unregister_ability' ) ) {
		foreach ( $b13_registered as $b13_name ) {
			if ( $b13_exists( $b13_name ) ) {
				wp_unregister_ability( $b13_name );
			}
		}
	}
	unset( $GLOBALS['ysmcp03_b13_calls'] );
	// 代理（含核准單與稽核）：讀回名稱再刪。
	if ( $b13_agent > 0 ) {
		$b13_ag = YSAgentRepository::find( $b13_agent );
		if ( is_array( $b13_ag ) && 'ysmcp03-b13-agent' === $b13_ag['name'] ) {
			YSAgentRepository::revoke( $b13_agent );
			YSAgentRepository::delete( $b13_agent );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $b13_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $b13_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	if ( $b13_agent7 > 0 ) {
		$b13_ag = YSAgentRepository::find( $b13_agent7 );
		if ( is_array( $b13_ag ) && 'ysmcp03-b13-real' === $b13_ag['name'] ) {
			YSAgentRepository::revoke( $b13_agent7 );
			YSAgentRepository::delete( $b13_agent7 );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $b13_agent7 ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $b13_agent7 ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	// [7] 建的商品（含垃圾桶）：讀回名稱、確認是 ysmcp03-b13-real 開頭再永久刪除。
	if ( function_exists( 'wc_get_product' ) ) {
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_title LIKE %s", $wpdb->esc_like( 'ysmcp03-b13-real' ) . '%' ) ) as $b13_x ) { // phpcs:ignore WordPress.DB
			$b13_p = wc_get_product( (int) $b13_x );
			if ( $b13_p && 0 === strpos( (string) $b13_p->get_name(), 'ysmcp03-b13-real' ) ) {
				$b13_p->delete( true );
			}
		}
	}
	// 暫存資料夾（站台層覆蓋測試）：只刪自己建的 ysmcp03-b13-* 與裡面那一個檔。
	if ( 0 === strpos( basename( $b13_tmp ), 'ysmcp03-b13-' ) && is_dir( $b13_tmp ) && ! is_link( $b13_tmp ) ) {
		if ( is_file( $b13_tmp . '/wordpress-basics.md' ) ) {
			unlink( $b13_tmp . '/wordpress-basics.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		rmdir( $b13_tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
	$b13_left_ab    = array_values( array_filter( $b13_registered, $b13_exists ) );
	$b13_opt_after  = (array) $wpdb->get_col( $b13_opt_sql ); // phpcs:ignore WordPress.DB
	$b13_left_posts = (int) $wpdb->get_var( $b13_left_sql ); // phpcs:ignore WordPress.DB
	$b13_count_end  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
	$b13_left_agent = ( $b13_agent > 0 && is_array( YSAgentRepository::find( $b13_agent ) ) ) || ( $b13_agent7 > 0 && is_array( YSAgentRepository::find( $b13_agent7 ) ) );
	$b13_made_ids   = array_values( array_filter( [ (int) $b13_agent, (int) $b13_agent7 ] ) );
	$b13_left_appr  = [] === $b13_made_ids ? 0 : (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id IN (' . implode( ',', $b13_made_ids ) . ')' ); // phpcs:ignore WordPress.DB
	$b13_check(
		'清理：假 ability 取消註冊、兩個代理與核准單刪掉、暫存資料夾刪掉、[7] 的商品刪掉、沒有新增文章；wp_options 名稱跟測前一樣',
		[] === $b13_left_ab && ! $b13_left_agent && 0 === $b13_left_appr && ! file_exists( $b13_tmp ) && 0 === $b13_left_posts && $b13_count_all === $b13_count_end && $b13_opt_names === $b13_opt_after,
		'abilities=' . implode( ',', $b13_left_ab ) . " agent=" . ( $b13_left_agent ? 'yes' : 'no' ) . " approvals={$b13_left_appr} dir=" . ( file_exists( $b13_tmp ) ? 'yes' : 'no' ) . " posts={$b13_left_posts} all={$b13_count_all}->{$b13_count_end} options=" . $b13_json( [ array_values( array_diff( $b13_opt_after, $b13_opt_names ) ), array_values( array_diff( $b13_opt_names, $b13_opt_after ) ) ] )
	);
}

echo "\n合計：{$b13_pass} 通過，{$b13_fail} 失敗，{$b13_skip} 略過\n";
if ( $b13_fail > 0 ) {
	exit( 1 );
}
