<?php
/**
 * YS MCP 1.1.0 自我測試（C 件）：頁面快取改成單頁或整站清除、cache-purge 工具。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-110c.php --user=<管理員>
 * 站上有 YS CACHE（有 purgePage() 的版本）時多跑 [7]，用 YS CACHE 的世代值（全站 generation、各頁的 page generation）判斷清了哪些頁；
 * 沒有 YS CACHE 時 [7] 記 SKIP。YS CACHE 自己的自動清除（auto_purge）會在請求結束時另外清，跑這個測試時建議先關掉，結果才看得出 YS MCP 清了什麼。
 * 涵蓋：
 * 1 工具註冊：cache-purge 在 core、寫入、要 manage_options、剛授權時是自動；只在「全部」預設組合（網站管理家族），
 *   說明寫「整站清除會讓所有頁面重新生成」。
 * 2 own_url：本站網址才收（協定換成本站的）；別的主機、連接埠、帳號密碼、查詢字串、錨點、. 與 ..、相對路徑都拒收。
 * 3 核准前驗證：scope=site 不收 url、post_id；scope=page 要 url 或 post_id 其中一個；別站網址、草稿拒收。
 * 4 清除範圍（ys_mcp_purge_cache 收到的參數）：只改文章＝單頁（文章網址，含首頁等相關網址）；全站性變更、超過 20 篇、網址超過 100 個＝整站；
 *   草稿沒有網址；ys_mcp_purge_urls 補的網址只收本站的。
 * 5 寫入期間的記錄：改文章＝單頁；移到垃圾桶清的是移之前的網址；新增分類、改 option＝整站；工具失敗不清；
 *   清除本身改到的 option 不算變更。
 * 6 經 YSToolCaller 叫 cache-purge：別站網址、帶查詢字串拒收（不執行）；post_id 單頁、整站成功；稽核寫清了什麼。
 * 7 YS CACHE：單頁只換那一頁的世代、全站世代不變、別頁不變；整站換全站世代；寫入後自動清也一樣（改文章＝單頁、新增分類＝整站）；
 *   經 YSToolCaller 時稽核寫清除範圍，清整站附原因。
 * 8 SiteGround Optimizer（站上沒有時換成測試替身，只在這個測試行程裡）：整站叫一次、單頁逐個網址、只改草稿不叫。
 *   替身在 [7] 之後才定義，前面的測項看不到它。
 * 9 舊版 YS CACHE（沒有 purgePage()，例如 0.1.0）：整站清除要清到本機 HTML（舊版的 purge('cdn') 只清 CDN），先清本機再清 CDN；逐頁退回本機整站。
 *   站上有舊版就用真的（看全站世代）；站上沒有 YS CACHE 就換成測試替身（tests/fixtures/ys-cache-old-stub.php，只在這個測試行程裡，所以放在最後）；
 *   站上是新版記 SKIP（新版由 [7] 測）。
 * V CHANGELOG、README、guides/core.md 寫到 cache-purge。
 * 自建資料一律 ysmcp03-110c 前綴（文章、分類、option、代理），結束時讀回前綴再刪。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Core\YSSiteTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCachePurger;

global $wpdb;

$c_fail  = 0;
$c_pass  = 0;
$c_skip  = 0;
$c_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$c_fail, &$c_pass ): void {
	if ( $ok ) {
		++$c_pass;
		echo "PASS  {$label}\n";
	} else {
		++$c_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$c_try = static function ( string $label, callable $fn ) use ( $c_check ): void {
	try {
		$r = $fn();
		$c_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$c_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$c_skipped = static function ( string $label, string $why ) use ( &$c_skip ): void {
	++$c_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$c_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$c_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$c_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';

$c_admin = get_current_user_id();
if ( ! user_can( $c_admin, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

$c_new   = method_exists( YSCachePurger::class, 'own_url' ) && method_exists( YSSiteTools::class, 'can_purge_cache' );
$c_posts = [];
$c_terms = [];
$c_opts  = [];
$c_agent = 0;
$c_home  = home_url( '/' );
$c_host  = (string) wp_parse_url( $c_home, PHP_URL_HOST );
$c_mk    = static function ( string $suffix, string $status = 'publish' ) use ( &$c_posts ): int {
	$id = wp_insert_post( [ 'post_title' => 'ysmcp03-110c ' . $suffix, 'post_name' => 'ysmcp03-110c-' . sanitize_title( $suffix ), 'post_status' => $status, 'post_type' => 'post', 'post_content' => 'ysmcp03-110c' ], true );
	if ( is_wp_error( $id ) ) {
		return 0;
	}
	$c_posts[] = (int) $id;
	return (int) $id;
};
// 記下 ys_mcp_purge_cache 收到的參數（判斷清了什麼範圍）。
$c_seen = [];
add_action(
	'ys_mcp_purge_cache',
	static function ( $post_ids, $site_wide, $urls = [] ) use ( &$c_seen ): void {
		$c_seen[] = [ 'posts' => (array) $post_ids, 'site' => (bool) $site_wide, 'urls' => (array) $urls ];
	},
	10,
	3
);
$c_last_seen = static function () use ( &$c_seen ): ?array {
	return [] === $c_seen ? null : $c_seen[ count( $c_seen ) - 1 ];
};

try {
	$c_p1 = $c_mk( 'one' );
	$c_p2 = $c_mk( 'two' );
	$c_p3 = $c_mk( 'three' );
	$c_d1 = $c_mk( 'draft', 'draft' );

	/* ───── 1 工具註冊 ───── */
	$c_try(
		'[1] cache-purge：core、寫入、manage_options、剛授權時自動；只在「全部」組合；說明寫「整站清除會讓所有頁面重新生成」',
		static function () use ( $c_json ) {
			$a = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'ys-mcp/cache-purge' ) : null;
			if ( ! $a ) {
				return 'ys-mcp/cache-purge 沒有註冊';
			}
			$ok = YSAbilityPolicy::RISK_WRITE === YSAbilityPolicy::risk( $a ) && 'manage_options' === $a->get_meta_item( 'ys_capability' )
				&& YSAbilityPolicy::MODE_AUTO === YSAbilityPolicy::default_mode_for( $a ) && 'core' === $a->get_meta_item( 'ys_pack' )
				&& YSToolScope::preset_matches( 'all', $a ) && ! YSToolScope::preset_matches( 'content', $a ) && ! YSToolScope::preset_matches( 'read', $a )
				&& YSToolScope::FAMILY_SITE === YSToolScope::family( $a )
				&& false !== strpos( $a->get_description(), '整站清除會讓所有頁面重新生成' );
			return $ok ? true : $c_json( [ YSAbilityPolicy::risk( $a ), YSAbilityPolicy::default_mode_for( $a ), YSToolScope::family( $a ), $a->get_meta_item( 'ys_pack' ) ] );
		}
	);

	if ( ! $c_new ) {
		$c_check( '[2]～[7] YSCachePurger::own_url／YSSiteTools::can_purge_cache 存在', false, '還沒實作' );
	} else {
		/* ───── 2 own_url ───── */
		$c_try(
			'[2] own_url：本站網址照收、http 換成本站協定、沒有路徑補 /',
			static function () use ( $c_home, $c_host, $c_json ) {
				$scheme = (string) wp_parse_url( $c_home, PHP_URL_SCHEME );
				$a      = YSCachePurger::own_url( $c_home . 'ysmcp03-110c-x/' );
				$b      = YSCachePurger::own_url( 'http://' . $c_host . '/ysmcp03-110c-x/' );
				$c      = YSCachePurger::own_url( $scheme . '://' . strtoupper( $c_host ) );
				$ok     = $a === $c_home . 'ysmcp03-110c-x/' && $b === $scheme . '://' . $c_host . '/ysmcp03-110c-x/' && $c === $scheme . '://' . $c_host . '/';
				return $ok ? true : $c_json( [ $a, $b, $c ] );
			}
		);
		$c_try(
			'[2] own_url：別的主機、子網域、連接埠、帳號密碼、查詢字串、錨點、..、編碼過的斜線、不完整的 % 編碼、相對路徑、javascript: 都拒收',
			static function () use ( $c_host, $c_code, $c_json ) {
				$bad = [
					'https://example.com/x/'                => 'ys_mcp_cache_url_foreign',
					'https://evil.' . $c_host . '/x/'       => 'ys_mcp_cache_url_foreign',
					'https://' . $c_host . '.evil.test/x/'  => 'ys_mcp_cache_url_foreign',
					'https://' . $c_host . ':8443/x/'       => 'ys_mcp_cache_url_foreign',
					'https://' . $c_host . ':80/x/'         => 'ys_mcp_cache_url_foreign',
					'https://' . $c_host . '/a%2fb/'        => 'ys_mcp_cache_url_invalid',
					'https://' . $c_host . '/a%zz/'         => 'ys_mcp_cache_url_invalid',
					'https://u:p@' . $c_host . '/x/'        => 'ys_mcp_cache_url_invalid',
					'https://' . $c_host . '/x/?a=1'        => 'ys_mcp_cache_url_invalid',
					'https://' . $c_host . '/x/#top'        => 'ys_mcp_cache_url_invalid',
					'https://' . $c_host . '/a/../b/'       => 'ys_mcp_cache_url_invalid',
					'/ysmcp03-110c-x/'                      => 'ys_mcp_cache_url_invalid',
					'javascript:alert(1)'                   => 'ys_mcp_cache_url_invalid',
					"https://{$c_host}/x /"                 => 'ys_mcp_cache_url_invalid',
				];
				$wrong = [];
				foreach ( $bad as $url => $code ) {
					$got = $c_code( YSCachePurger::own_url( $url ) );
					if ( $got !== $code ) {
						$wrong[ $url ] = $got;
					}
				}
				return [] === $wrong ? true : $c_json( $wrong );
			}
		);

		/* ───── 3 核准前驗證 ───── */
		$c_try(
			'[3] can_purge_cache：site 帶 url 拒收；page 都沒給或都給拒收；別站網址、草稿拒收；已公開文章、本站網址、site 通過',
			static function () use ( $c_p1, $c_d1, $c_home, $c_code, $c_json ) {
				$got = [
					$c_code( YSSiteTools::can_purge_cache( [ 'scope' => 'site', 'url' => $c_home ] ) ),
					$c_code( YSSiteTools::can_purge_cache( [ 'scope' => 'page' ] ) ),
					$c_code( YSSiteTools::can_purge_cache( [ 'scope' => 'page', 'url' => $c_home, 'post_id' => $c_p1 ] ) ),
					$c_code( YSSiteTools::can_purge_cache( [ 'scope' => 'page', 'url' => 'https://example.com/' ] ) ),
					$c_code( YSSiteTools::can_purge_cache( [ 'scope' => 'page', 'post_id' => $c_d1 ] ) ),
					YSSiteTools::can_purge_cache( [ 'scope' => 'page', 'post_id' => $c_p1 ] ),
					YSSiteTools::can_purge_cache( [ 'scope' => 'page', 'url' => $c_home ] ),
					YSSiteTools::can_purge_cache( [ 'scope' => 'site' ] ),
				];
				$want = [ 'ys_mcp_invalid_input', 'ys_mcp_invalid_input', 'ys_mcp_invalid_input', 'ys_mcp_cache_url_foreign', 'ys_mcp_cache_post_not_public', true, true, true ];
				return $want === $got ? true : $c_json( $got );
			}
		);

		/* ───── 4 清除範圍 ───── */
		$c_try(
			'[4] report()：只有文章＝單頁（文章網址）；全站性變更＝整站；超過 20 篇＝整站並寫原因；草稿沒有網址',
			static function () use ( $c_p1, $c_d1, $c_json, &$c_seen, $c_last_seen ) {
				$c_seen = [];
				$a      = YSCachePurger::report( [ $c_p1 ], false );
				$sa     = $c_last_seen();
				$b      = YSCachePurger::report( [ $c_p1 ], true );
				$sb     = $c_last_seen();
				$c      = YSCachePurger::report( range( 990000001, 990000021 ), false );
				$d      = YSCachePurger::report( [ $c_d1 ], false );
				// 多語網站上 post_urls() 也含各語言的網址；1.1.0 審查後另外含首頁、彙整頁、feed 這些相關網址（selftest-110d [5]）。
				$urls   = YSCachePurger::post_urls( $c_p1 );
				$ok     = 'page' === $a['scope'] && in_array( get_permalink( $c_p1 ), $urls, true ) && [] === array_diff( $urls, $a['urls'] ) && in_array( home_url( '/' ), $a['urls'], true )
					&& false === $sa['site'] && $a['urls'] === $sa['urls'] && [ $c_p1 ] === $sa['posts']
					&& 'site' === $b['scope'] && [] === $b['urls'] && true === $sb['site']
					&& 'site' === $c['scope'] && false !== strpos( $c['reason'], '超過 20 篇' )
					&& 'page' === $d['scope'] && [] === $d['urls'];
				return $ok ? true : $c_json( [ $a, $b, $c['scope'], $c['reason'], $d ] );
			}
		);
		$c_try(
			'[4] ys_mcp_purge_urls：補的本站網址加進去、別站網址丟掉；網址超過 100 個改清整站',
			static function () use ( $c_p1, $c_home, $c_json ) {
				$base = YSCachePurger::report( [ $c_p1 ], false )['urls'];
				$add  = static function ( $urls ) use ( $c_home ) {
					$urls[] = $c_home . 'ysmcp03-110c-extra/';
					$urls[] = 'https://example.com/ysmcp03-110c-foreign/';
					return $urls;
				};
				add_filter( 'ys_mcp_purge_urls', $add );
				$a = YSCachePurger::report( [ $c_p1 ], false );
				remove_filter( 'ys_mcp_purge_urls', $add );
				$many = static function ( $urls ) use ( $c_home ) {
					for ( $i = 0; $i < 101; $i++ ) {
						$urls[] = $c_home . 'ysmcp03-110c-many-' . $i . '/';
					}
					return $urls;
				};
				add_filter( 'ys_mcp_purge_urls', $many );
				$b = YSCachePurger::report( [ $c_p1 ], false );
				remove_filter( 'ys_mcp_purge_urls', $many );
				$ok = in_array( $c_home . 'ysmcp03-110c-extra/', $a['urls'], true ) && ! in_array( 'https://example.com/ysmcp03-110c-foreign/', $a['urls'], true ) && count( $base ) + 1 === count( $a['urls'] )
					&& 'site' === $b['scope'] && false !== strpos( $b['reason'], '超過 100 個' );
				return $ok ? true : $c_json( [ $a['urls'], $b['scope'], $b['reason'] ] );
			}
		);

		/* ───── 5 寫入期間的記錄 ───── */
		$c_try(
			'[5] 改文章（標題）＝單頁，清的是那篇的網址',
			static function () use ( $c_p1, $c_json ) {
				YSCachePurger::begin();
				wp_update_post( [ 'ID' => $c_p1, 'post_title' => 'ysmcp03-110c one 改' ] );
				$names = YSCachePurger::end( true );
				$last  = YSCachePurger::last();
				return 'page' === ( $last['scope'] ?? '' ) && [] === array_diff( YSCachePurger::post_urls( $c_p1 ), $last['urls'] ) && in_array( home_url( '/' ), $last['urls'], true ) ? true : $c_json( [ $names, $last ] );
			}
		);
		$c_try(
			'[5] 已發佈的文章移到垃圾桶（wp_trash_post 或直接改狀態）：只清移之前的網址（不含 __trashed 的網址）',
			static function () use ( $c_p2, $c_mk, $c_json ) {
				$before = YSCachePurger::post_urls( $c_p2 );
				YSCachePurger::begin();
				wp_trash_post( $c_p2 );
				YSCachePurger::end( true );
				$last = YSCachePurger::last();
				$no_trashed = static fn( array $urls ): bool => [] === array_filter( $urls, static fn( $u ) => false !== strpos( (string) $u, '__trashed' ) );
				$ok   = [] !== $before && [] === YSCachePurger::post_urls( $c_p2 ) && 'page' === ( $last['scope'] ?? '' ) && [] === array_diff( $before, $last['urls'] ) && $no_trashed( $last['urls'] );
				// 直接用 wp_update_post 改成 trash（不經 wp_trash_post）也一樣。
				$p4      = $c_mk( 'four' );
				$before4 = YSCachePurger::post_urls( $p4 );
				YSCachePurger::begin();
				wp_update_post( [ 'ID' => $p4, 'post_status' => 'trash' ] );
				YSCachePurger::end( true );
				$last4 = YSCachePurger::last();
				$ok    = $ok && [] !== $before4 && 'page' === ( $last4['scope'] ?? '' ) && [] === array_diff( $before4, $last4['urls'] ) && $no_trashed( $last4['urls'] );
				return $ok ? true : $c_json( [ $before, $last, $before4, $last4 ] );
			}
		);
		$c_try(
			'[5] 新增分類＝整站；改 option＝整站；工具失敗：已經改到的照樣清（1.4.7），什麼都沒改到＝不清',
			static function () use ( &$c_terms, &$c_opts, $c_json ) {
				YSCachePurger::begin();
				$t = wp_insert_term( 'ysmcp03-110c 分類', 'category', [ 'slug' => 'ysmcp03-110c-cat' ] );
				if ( is_array( $t ) ) {
					$c_terms[] = (int) $t['term_id'];
				}
				YSCachePurger::end( true );
				$a = YSCachePurger::last();
				YSCachePurger::begin();
				$c_opts[] = 'ysmcp03_110c_opt';
				update_option( 'ysmcp03_110c_opt', (string) time(), false );
				YSCachePurger::end( true );
				$b = YSCachePurger::last();
				YSCachePurger::begin();
				update_option( 'ysmcp03_110c_opt', 'x' . time(), false );
				YSCachePurger::end( false );
				$c = YSCachePurger::last();
				YSCachePurger::begin();
				$d  = YSCachePurger::end( false );
				$ok = 'site' === ( $a['scope'] ?? '' ) && 'site' === ( $b['scope'] ?? '' ) && 'site' === ( $c['scope'] ?? '' ) && [] === $d && [] === YSCachePurger::last();
				return $ok ? true : $c_json( [ $a, $b, $c, $d ] );
			}
		);
		$c_try(
			'[5] 清除本身（快取外掛在 ys_mcp_purge_cache 裡改 option）不算變更：手動清一頁後 end() 不再清',
			static function () use ( $c_p3, &$c_opts, $c_json ) {
				$c_opts[] = 'ysmcp03_110c_opt2';
				$writer   = static function () {
					update_option( 'ysmcp03_110c_opt2', (string) microtime( true ), false );
				};
				add_action( 'ys_mcp_purge_cache', $writer );
				YSCachePurger::begin();
				YSCachePurger::manual( 'page', YSCachePurger::post_urls( $c_p3 ), [ $c_p3 ] );
				$after = YSCachePurger::end( true );
				remove_action( 'ys_mcp_purge_cache', $writer );
				return [] === $after ? true : $c_json( $after );
			}
		);

		/* ───── 6 經 YSToolCaller ───── */
		$c_made = YSAgentRepository::create( [ 'name' => 'ysmcp03-110c-agent', 'user_id' => $c_admin ], $c_admin );
		if ( is_wp_error( $c_made ) ) {
			$c_check( '[6] 建立測試代理', false, $c_made->get_error_message() );
		} else {
			$c_agent = (int) $c_made[0];
			YSGrantRepository::replace( $c_agent, [ 'ys-mcp/cache-purge' => 'auto' ] );
			YSRequestContext::set( YSAgentRepository::find( $c_agent ), '127.0.0.1' );
			$c_rpc = static function ( array $args ): array {
				$res = YSToolCaller::call( 7, [ 'name' => 'ys-mcp__cache-purge', 'arguments' => $args ] );
				$r   = (array) ( $res['result'] ?? [] );
				return [
					'error' => true === ( $r['isError'] ?? null ),
					'text'  => (string) ( $r['content'][0]['text'] ?? '' ),
					'sc'    => is_array( $r['structuredContent'] ?? null ) ? $r['structuredContent'] : [],
				];
			};
			$c_try(
				'[6] 別站網址 → ys_mcp_cache_url_foreign；帶查詢字串 → ys_mcp_cache_url_invalid；都沒執行（沒有清除）',
				static function () use ( $c_rpc, $c_home, $c_json, &$c_seen ) {
					$c_seen = [];
					$a      = $c_rpc( [ 'scope' => 'page', 'url' => 'https://example.com/' ] );
					$b      = $c_rpc( [ 'scope' => 'page', 'url' => $c_home . '?p=1' ] );
					$ok     = $a['error'] && 'ys_mcp_cache_url_foreign' === ( $a['sc']['code'] ?? '' ) && $b['error'] && 'ys_mcp_cache_url_invalid' === ( $b['sc']['code'] ?? '' ) && [] === $c_seen;
					return $ok ? true : $c_json( [ $a, $b, $c_seen ] );
				}
			);
			$c_try(
				'[6] post_id 單頁：scope=page、urls 是那篇的網址、ys_mcp_purge_cache 收到那個網址；整站：scope=site',
				static function () use ( $c_rpc, $c_p1, $c_json, $c_last_seen ) {
					$a  = $c_rpc( [ 'scope' => 'page', 'post_id' => $c_p1 ] );
					$sa = $c_last_seen();
					$b  = $c_rpc( [ 'scope' => 'site' ] );
					$sb = $c_last_seen();
					$url = YSCachePurger::post_urls( $c_p1 );
					$ok  = ! $a['error'] && 'page' === ( $a['sc']['scope'] ?? '' ) && $url === ( $a['sc']['urls'] ?? null ) && is_array( $sa ) && $url === $sa['urls'] && false === $sa['site']
						&& ! $b['error'] && 'site' === ( $b['sc']['scope'] ?? '' ) && is_array( $sb ) && true === $sb['site'] && '' !== (string) ( $b['sc']['message'] ?? '' );
					return $ok ? true : $c_json( [ $a, $b ] );
				}
			);
		}

		/* ───── 7 YS CACHE ───── */
		$c_ys = class_exists( '\YangSheep\Cache\YSCache' ) && method_exists( '\YangSheep\Cache\YSCache', 'purgePage' ) && class_exists( '\YangSheep\Cache\Database\YSCacheSettingsRepo' );
		if ( ! $c_ys ) {
			$c_skipped( '[7] YS CACHE 單頁與整站', '站上沒有 YS CACHE（或沒有 purgePage()）' );
		} else {
			$c_gen  = static fn(): string => \YangSheep\Cache\Database\YSCacheSettingsRepo::generation();
			$c_page = static fn( int $id ): string => \YangSheep\Cache\Database\YSCacheSettingsRepo::pageGenerations( (string) wp_parse_url( get_permalink( $id ), PHP_URL_PATH ) )[1];
			$c_try(
				'[7] cache-purge 單頁：只換那一頁的世代，全站世代與別頁不變；結果有 YS CACHE 那一層',
				static function () use ( $c_p1, $c_p3, $c_gen, $c_page, $c_json ) {
					$g0 = $c_gen();
					$a0 = $c_page( $c_p1 );
					$b0 = $c_page( $c_p3 );
					sleep( 1 );
					$r  = YSSiteTools::purge_cache( [ 'scope' => 'page', 'post_id' => $c_p1 ] );
					$layers = is_array( $r ) ? array_column( (array) $r['results'], 'layer' ) : [];
					$ok = is_array( $r ) && $g0 === $c_gen() && $a0 !== $c_page( $c_p1 ) && $b0 === $c_page( $c_p3 ) && in_array( 'YS CACHE', $layers, true );
					return $ok ? true : $c_json( [ $r, $g0, $c_gen(), $a0, $c_page( $c_p1 ), $b0, $c_page( $c_p3 ) ] );
				}
			);
			$c_try(
				'[7] cache-purge 整站：換全站世代',
				static function () use ( $c_gen, $c_json ) {
					$g0 = $c_gen();
					$r  = YSSiteTools::purge_cache( [ 'scope' => 'site' ] );
					return is_array( $r ) && 'site' === $r['scope'] && $g0 !== $c_gen() ? true : $c_json( [ $r, $g0, $c_gen() ] );
				}
			);
			$c_try(
				'[7] 寫入後自動清：改一篇＝那頁換世代、全站世代不變、別頁不變，回傳「YS CACHE（單頁 N 個網址）」；新增分類＝全站世代換掉',
				static function () use ( $c_p1, $c_p3, $c_gen, $c_page, &$c_terms, $c_json ) {
					$g0 = $c_gen();
					$a0 = $c_page( $c_p1 );
					$b0 = $c_page( $c_p3 );
					sleep( 1 );
					YSCachePurger::begin();
					wp_update_post( [ 'ID' => $c_p1, 'post_content' => 'ysmcp03-110c ' . time() ] );
					$names = YSCachePurger::end( true );
					$ok1   = $g0 === $c_gen() && $a0 !== $c_page( $c_p1 ) && $b0 === $c_page( $c_p3 ) && in_array( 'YS CACHE（單頁 ' . count( (array) ( YSCachePurger::last()['urls'] ?? [] ) ) . ' 個網址）', $names, true );
					YSCachePurger::begin();
					$t = wp_insert_term( 'ysmcp03-110c 分類二', 'category', [ 'slug' => 'ysmcp03-110c-cat2' ] );
					if ( is_array( $t ) ) {
						$c_terms[] = (int) $t['term_id'];
					}
					$names2 = YSCachePurger::end( true );
					$ok2    = $g0 !== $c_gen() && in_array( 'YS CACHE（整站）', $names2, true );
					return $ok1 && $ok2 ? true : $c_json( [ $names, $names2, $g0, $c_gen(), $a0, $c_page( $c_p1 ), $b0, $c_page( $c_p3 ) ] );
				}
			);
			if ( $c_agent > 0 ) {
				$c_try(
					'[7] 經 YSToolCaller：post-update 的稽核寫「已清快取：YS CACHE（單頁 N 個網址）」、不附原因；term-create 寫「YS CACHE（整站）；原因：有全站性的變更…」',
					static function () use ( $c_agent, $c_p3, &$c_terms, $c_json, $wpdb ) {
						YSGrantRepository::set( $c_agent, 'ys-mcp/post-update', 'auto' );
						YSGrantRepository::set( $c_agent, 'ys-mcp/term-create', 'auto' );
						YSRequestContext::set( YSAgentRepository::find( $c_agent ), '127.0.0.1' );
						$audit = static fn( string $ability ): string => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT message FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d AND ability = %s ORDER BY id DESC LIMIT 1', $c_agent, $ability ) ); // phpcs:ignore WordPress.DB
						YSToolCaller::call( 8, [ 'name' => 'ys-mcp__post-update', 'arguments' => [ 'post_id' => $c_p3, 'content' => 'ysmcp03-110c 稽核' ] ] );
						$n1 = count( (array) ( YSCachePurger::last()['urls'] ?? [] ) );
						$m1 = $audit( 'ys-mcp/post-update' );
						YSToolCaller::call( 9, [ 'name' => 'ys-mcp__term-create', 'arguments' => [ 'taxonomy' => 'category', 'name' => 'ysmcp03-110c 分類三', 'slug' => 'ysmcp03-110c-cat3' ] ] );
						$t = get_term_by( 'slug', 'ysmcp03-110c-cat3', 'category' );
						if ( $t instanceof \WP_Term ) {
							$c_terms[] = (int) $t->term_id;
						}
						$m2 = $audit( 'ys-mcp/term-create' );
						$ok = $n1 > 1 && false !== strpos( $m1, '已清快取：YS CACHE（單頁 ' . $n1 . ' 個網址）' ) && false === strpos( $m1, '原因' )
							&& false !== strpos( $m2, '已清快取：YS CACHE（整站）；原因：有全站性的變更' );
						return $ok ? true : $c_json( [ $m1, $m2 ] );
					}
				);
			}
		}

		/* ───── 8 SiteGround Optimizer（測試替身） ───── */
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			$c_skipped( '[8] SiteGround Optimizer 的單頁與整站', '站上有 SiteGround Optimizer，不換成測試替身' );
		} else {
			/**
			 * 測試替身：記下 SiteGround Optimizer 清除函式的呼叫（只在這個測試行程裡定義）。
			 *
			 * @param string|false $url 網址；不給＝整站。
			 */
			function sg_cachepress_purge_cache( $url = false ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed
				$GLOBALS['ysmcp03_110c_sg'][] = $url;
				return true;
			}
			$c_try(
				'[8] SiteGround Optimizer（替身）：整站不帶網址叫一次；單頁逐個網址；只改草稿（沒有網址）不叫',
				static function () use ( $c_p1, $c_d1, $c_json ) {
					$GLOBALS['ysmcp03_110c_sg'] = [];
					YSCachePurger::report( [ $c_p1 ], true );
					$site                         = $GLOBALS['ysmcp03_110c_sg'];
					$GLOBALS['ysmcp03_110c_sg'] = [];
					$a                            = YSCachePurger::report( [ $c_p1 ], false );
					$page                         = $GLOBALS['ysmcp03_110c_sg'];
					$GLOBALS['ysmcp03_110c_sg'] = [];
					$d                            = YSCachePurger::report( [ $c_d1 ], false );
					$draft                        = $GLOBALS['ysmcp03_110c_sg'];
					unset( $GLOBALS['ysmcp03_110c_sg'] );
					$ok = [ false ] === $site && [] !== $a['urls'] && $a['urls'] === $page && [] === $draft
						&& in_array( 'SiteGround Optimizer（單頁）', $a['caches'], true ) && ! in_array( 'SiteGround Optimizer（單頁）', $d['caches'], true );
					return $ok ? true : $c_json( [ $site, $page, $draft, $a['caches'], $d['caches'] ] );
				}
			);
		}

		/* ───── 9 舊版 YS CACHE（沒有 purgePage()）的整站清除 ───── */
		$c_ys_rows = static fn( array $r ): array => array_column( array_filter( (array) ( $r['results'] ?? [] ), static fn( $row ): bool => 'YS CACHE' === ( $row['cache'] ?? '' ) ), 'layer' );
		if ( class_exists( '\YangSheep\Cache\YSCache' ) && method_exists( '\YangSheep\Cache\YSCache', 'purgePage' ) ) {
			$c_skipped( '[9] 舊版 YS CACHE（沒有 purgePage()）的整站清除', '站上是新版 YS CACHE，新版由 [7] 測' );
		} elseif ( class_exists( '\YangSheep\Cache\YSCache' ) ) {
			$c_try(
				'[9] 舊版 YS CACHE（站上的）：整站清除換全站世代（本機 HTML 有清），第一層是 YS CACHE 且成功、寫「YS CACHE（整站）」；寫入後自動清（改 option）也換世代',
				static function () use ( &$c_opts, $c_ys_rows, $c_json ) {
					$gen = static fn(): string => class_exists( '\YangSheep\Cache\Database\YSCacheSettingsRepo' ) ? \YangSheep\Cache\Database\YSCacheSettingsRepo::generation() : '';
					$g0  = $gen();
					$a   = YSCachePurger::manual( 'site', [], [] );
					$g1  = $gen();
					YSCachePurger::begin();
					$c_opts[] = 'ysmcp03_110c_opt9';
					update_option( 'ysmcp03_110c_opt9', (string) microtime( true ), false );
					$names = YSCachePurger::end( true );
					$g2    = $gen();
					$first = (array) ( $a['results'][0] ?? [] );
					$ok    = '' !== $g0 && $g0 !== $g1 && $g1 !== $g2 && 'YS CACHE' === ( $c_ys_rows( $a )[0] ?? '' ) && 'ok' === ( $first['status'] ?? '' )
						&& in_array( 'YS CACHE（整站）', $a['caches'], true ) && in_array( 'YS CACHE（整站）', $names, true );
					return $ok ? true : $c_json( [ $g0, $g1, $g2, $a, $names, YSCachePurger::last() ] );
				}
			);
		} else {
			require_once __DIR__ . '/fixtures/ys-cache-old-stub.php';
			$c_try(
				'[9] 舊版 YS CACHE（替身）：整站先 purge(local) 再 purge(cdn)，結果依序是 YS CACHE、CDN，寫「YS CACHE（整站）」；逐頁退回 purge(local)，寫「YS CACHE（本機整站）」',
				static function () use ( $c_p1, $c_ys_rows, $c_json ) {
					$stub         = '\YangSheep\Cache\YSCache';
					$stub::$calls = [];
					$a            = YSCachePurger::manual( 'site', [], [] );
					$site         = $stub::$calls;
					$stub::$calls = [];
					$b            = YSCachePurger::report( [ $c_p1 ], false );
					$page         = $stub::$calls;
					$stub::$calls = [];
					$ok           = [ 'local', 'cdn' ] === $site && [ 'YS CACHE', 'CDN' ] === $c_ys_rows( $a ) && in_array( 'YS CACHE（整站）', $a['caches'], true )
						&& [ 'local' ] === $page && in_array( 'YS CACHE（本機整站）', $b['caches'], true );
					return $ok ? true : $c_json( [ $site, $a, $page, $b ] );
				}
			);
		}
	}

	/* ───── V 文件 ───── */
	$c_try(
		'[V] CHANGELOG 的 1.1.0 段、README、guides/core.md 寫到 cache-purge 與單頁清除',
		static function () use ( $c_read ) {
			$log   = $c_read( 'CHANGELOG.md' );
			$from  = strpos( $log, '## 1.1.0' );
			$to    = strpos( $log, '## 1.0.0' );
			$sec   = false !== $from && false !== $to ? substr( $log, $from, $to - $from ) : '';
			$ok    = false !== strpos( $sec, 'cache-purge' ) && false !== strpos( $c_read( 'README.md' ), 'cache-purge' ) && false !== strpos( $c_read( 'guides/core.md' ), 'cache-purge' )
				&& false !== strpos( $sec, '單頁' );
			return $ok ? true : 'CHANGELOG 1.1.0 段或 README、guides/core.md 沒寫';
		}
	);
} finally {
	/* ───── 清理（讀回前綴才刪） ───── */
	YSRequestContext::clear();
	if ( $c_agent > 0 ) {
		$c_ag = YSAgentRepository::find( $c_agent );
		if ( is_array( $c_ag ) && 'ysmcp03-110c-agent' === $c_ag['name'] ) {
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $c_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $c_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			YSAgentRepository::revoke( $c_agent );
			YSAgentRepository::delete( $c_agent );
		}
	}
	foreach ( $c_posts as $c_pid ) {
		$c_post = get_post( $c_pid );
		if ( $c_post && 0 === strpos( (string) $c_post->post_title, 'ysmcp03-110c' ) ) {
			wp_delete_post( $c_pid, true );
		}
	}
	foreach ( $c_terms as $c_tid ) {
		$c_term = get_term( $c_tid, 'category' );
		if ( $c_term instanceof \WP_Term && 0 === strpos( $c_term->slug, 'ysmcp03-110c' ) ) {
			wp_delete_term( $c_tid, 'category' );
		}
	}
	foreach ( array_unique( $c_opts ) as $c_opt ) {
		if ( 0 === strpos( $c_opt, 'ysmcp03_110c_' ) ) {
			delete_option( $c_opt );
		}
	}
	$c_left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 'ysmcp03-110c %'" ) // phpcs:ignore WordPress.DB
		+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE slug LIKE 'ysmcp03-110c-cat%'" ) // phpcs:ignore WordPress.DB
		+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'ysmcp03\\_110c\\_%'" ); // phpcs:ignore WordPress.DB
	$c_check( '[清理] 測試文章、分類、option、代理都刪掉了', 0 === $c_left, "left={$c_left}" );
}

echo "\n合計：PASS {$c_pass}、FAIL {$c_fail}、SKIP {$c_skip}\n";
exit( $c_fail > 0 ? 1 : 0 );
