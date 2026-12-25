<?php
/**
 * YS MCP 1.4.8 自我測試：YS CART 3.0.5 起印結果的新寫法讀得懂、被拒的原因照實帶回；送出之後沒有拿到結果一律「結果待確認」，
 * 清快取照這次改的東西決定。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-148.php --user=<管理員>
 * 涵蓋：
 * 1 讀頁面上的提示：不帶框的一行（ysca-notice-line）、藏起來的操作結果標記（data-ysca-operation-feedback）、同一句印兩次只留一則；
 *   樣板、沒有打開的視窗、藏起來的區塊、常駐通知、庫存衝突那幾行、別的外掛印在外框外面的不收；舊寫法照舊；太多則時先留有語氣的；送出前就有的扣掉。
 *   站上有 YS CART 3.0.5 以上時用它自己的 YSAdminNoticePartial 印，沒有就用照它輸出寫的樣本。
 * 2 開後台頁找不到表單時，只帶 YS CART 自己說的話，不帶 WordPress 的更新通知。
 * 3 純函式：reason()、said()、unsure_text()、refused()、compare()、settled()、kept_note()，以及值的比對 same_value()（開頭的 0 不能不見）。
 * 4 請求失敗是「根本沒送出去」還是「可能已經送到」：never_sent()。
 * 5 訂單（真的後台）：收件資料不准改的訂單，回被拒、帶 YS CART 說的原因；帳單改了、收件人沒改到，照實分開回；備註有標籤與換行照樣算加上了；
 *   狀態改好後又自動變成別的狀態，照現在的狀態回。
 * 6 送出後逾時、斷線、5xx、導到的頁面打不開＝結果待確認；連不上、只是開頁失敗不算；YS CART 明說沒有做的 wp_die 不算；寫完讀不到資料表也是待確認；
 *   庫存加減好、只是讀不到數量不算失敗。
 * 7 結果待確認時清哪些快取（經 YSToolCaller）：訂單不清、草稿不清、上架的商品清整站、隱藏的只清自己的頁、改上下架與設定清整站、批次上架照列。
 * 8 每一支 YS CART 寫入工具「結果待確認」時怎麼清都有歸類（新增工具沒歸類就 FAIL）。
 * 9 外掛資料表：沒有 edit_posts 的帳號改到時照樣清（YS CACHE 不看這種帳號改的）；JetEngine 關聯先標記再檢查；還原描述時草稿不清。
 * 12 規格沒有給價格（真的後台）：用商品的價格，商品也沒有價格就不送出；明確給 0 才是 0；既有規格的價格不能清空；預覽寫明「價格同商品」。
 * 10 品牌與優惠券（真的後台）：名稱空白被拒帶原因；改名讀回一致；刪好幾個、中途斷線或有一個被拒＝報出已經刪掉的與沒刪的、照樣清；讀不到資料表不當成刪掉了；
 *   做好了但頁面上另有紅字＝成功，那句話不能不見；新增時同一頁說已儲存又有紅字；只新增規則列、讀回比不出來時 verified＝false。
 * 11 設定只存了一部分（真的後台）：統一編號不合規則、電話照存＝回成功，寫出沒改到的欄位與原因。
 * V 版本 1.4.8 以上、CHANGELOG、README、guides/yscart.md。
 * 自建資料一律 ysmcp03-148 前綴（訂單編號 YSMCP03148…），結束時讀回前綴再刪。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSCart\YSCartAdmin;
use YangSheep\MCP\Tools\YSCart\YSCartAdminSession;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartForm;
use YangSheep\MCP\Tools\YSCart\YSCartFormOps;
use YangSheep\MCP\Tools\YSCart\YSCartImportTools;
use YangSheep\MCP\Tools\YSCart\YSCartOrderTools;
use YangSheep\MCP\Tools\YSCart\YSCartPageCache;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;
use YangSheep\MCP\Tools\YSCart\YSCartRecordTools;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsTools;
use YangSheep\MCP\Tools\YSCart\YSCartWriteTools;

global $wpdb;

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
$t_dump = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : $t_json( $r );
$t_has  = static function ( string $text, array $parts ): bool {
	foreach ( $parts as $p ) {
		if ( false === mb_strpos( $text, $p ) ) {
			return false;
		}
	}
	return true;
};

$t_admin = get_current_user_id();
if ( ! user_can( $t_admin, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}
$t_tag    = 'ysmcp03-148';
$t_shop   = class_exists( YSCartEnv::class ) && YSCartEnv::available();
$t_p      = $wpdb->prefix;
$t_goods  = [];
$t_orders = [];
$t_brands = [];
$t_coupons = [];
$t_user   = 0;
$t_agent  = 0;
$t_caps   = [];
$t_set    = null; // 測到的設定原本的值（贈品卡標題）。
$t_was    = []; // 同上（商店基本設定）。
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

/* ───── 後台請求的替身：只動「會寫入」的請求（送出表單、按下動作連結）與測試自己的假頁面 ───── */
$t_net    = [ 'mode' => '', 'body' => '', 'skip' => 0, 'max' => 99, 'hits' => 0 ];
$t_writes = static function ( array $a, string $url ): bool {
	if ( 0 !== strpos( $url, admin_url() ) ) {
		return false;
	}
	return 'POST' === strtoupper( (string) ( $a['method'] ?? 'GET' ) ) || ( false !== strpos( $url, '_wpnonce=' ) && 1 === preg_match( '/[?&]action=(?:duplicate|trash|restore|delete|force_delete)/', $url ) );
};
$t_answer = static fn( int $code, string $body = '', string $location = '' ): array => [
	'headers'  => '' !== $location ? [ 'location' => $location ] : [],
	'body'     => $body,
	'response' => [ 'code' => $code, 'message' => 'ysmcp03' ],
	'cookies'  => [],
	'filename' => null,
];
// YS CART 的後台頁：$inner 在它的外框裡面，$outside 是 WordPress 與別的外掛印在外框外面的通知；已經是整頁的原樣用。
$t_page   = static fn( string $inner, string $outside = '' ): string => 0 === strpos( $inner, '<!DOCTYPE' ) ? $inner : '<!DOCTYPE html><html><head><title>x</title></head><body class="wp-admin"><div id="wpcontent">' . $outside . '<div id="ysca-admin" class="ysca-mirbal"><div class="wrap">' . $inner . '</div></div></div></body></html>';
add_filter(
	'pre_http_request',
	static function ( $pre, $a, $url ) use ( &$t_net, $t_writes, $t_answer, $t_page ) {
		if ( false !== $pre || '' === $t_net['mode'] ) {
			return $pre;
		}
		$timeout = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received' );
		if ( false !== strpos( (string) $url, 'ysmcp03-148-gone' ) ) {
			return $timeout; // 導到的頁面打不開。
		}
		if ( 'open' === $t_net['mode'] ) {
			return 'GET' === strtoupper( (string) ( $a['method'] ?? 'GET' ) ) && 0 === strpos( (string) $url, admin_url() ) ? $timeout : $pre; // 只是開頁就逾時。
		}
		if ( 'form' === $t_net['mode'] ) { // 後台每一頁（送出也是）都拿到這個內容；函式＝看請求決定。
			return 0 === strpos( (string) $url, admin_url() ) ? $t_answer( 200, $t_page( $t_net['body'] instanceof \Closure ? $t_net['body']( (array) $a ) : $t_net['body'] ) ) : $pre;
		}
		if ( ! $t_writes( (array) $a, (string) $url ) || in_array( $t_net['mode'], [ 'late', 'said' ], true ) || $t_net['hits'] >= $t_net['max'] ) {
			return $pre;
		}
		if ( $t_net['skip'] > 0 ) {
			--$t_net['skip'];
			return $pre;
		}
		++$t_net['hits'];
		switch ( $t_net['mode'] ) {
			case 'never': // 根本沒連上。
				return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to localhost port 443 after 0 ms: Could not connect to server' );
			case 'lost': // 送出去了，等不到回應（這裡沒有真的寫入）。
				return $timeout;
			case '504':
				return $t_answer( 504, '<html><head><title>504 Gateway Time-out</title></head><body><center><h1>504 Gateway Time-out</h1></center></body></html>' );
			case 'page': // YS CART 留在同一頁、印了這些話。
				return $t_answer( 200, $t_page( $t_net['body'] ) );
			case 'die': // YS CART 用 wp_die() 停下來，沒給代碼＝500。
				return $t_answer( 500, '<!DOCTYPE html><html><head><title>WordPress &rsaquo; 錯誤</title></head><body id="error-page"><div class="wp-die-message">' . esc_html( $t_net['body'] ) . '</div></body></html>' );
			case 'moved': // 處理完導到一個打不開的頁面。
				return $t_answer( 302, '', admin_url( 'admin.php?page=ysmcp03-148-gone' ) );
		}
		return $pre;
	},
	20,
	3
);
add_filter( // 真的送到、YS CART 也處理完了：late＝只是回應沒回來；said＝留在同一頁、印了這些話（函式＝這時候才產生）。
	'http_response',
	static function ( $response, $a, $url ) use ( &$t_net, $t_writes, $t_answer, $t_page ) {
		if ( ! in_array( $t_net['mode'], [ 'late', 'said' ], true ) || ! is_array( $response ) || ! $t_writes( (array) $a, (string) $url ) || $t_net['hits'] >= $t_net['max'] ) {
			return $response;
		}
		++$t_net['hits'];
		if ( 'said' === $t_net['mode'] ) {
			return $t_answer( 200, $t_page( $t_net['body'] instanceof \Closure ? $t_net['body']() : $t_net['body'] ) );
		}
		return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received' );
	},
	20,
	3
);
/** 在某種狀況下執行；回傳 [結果, 攔到幾個會寫入的請求]。 */
$t_under = static function ( string $mode, callable $fn, $body = '', int $skip = 0, int $max = 99 ) use ( &$t_net ): array {
	$t_net = [ 'mode' => $mode, 'body' => $body, 'skip' => $skip, 'max' => $max, 'hits' => 0 ];
	try {
		$out = $fn();
	} finally {
		$hits          = $t_net['hits'];
		$t_net['mode'] = '';
	}
	return [ $out, $hits ];
};

/* ───── YS CART 印結果的寫法：有 3.0.5 以上的核心就用它自己的程式印 ───── */
$t_part  = '\YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial';
$t_core  = $t_shop && class_exists( $t_part ) && method_exists( $t_part, 'line' ) && method_exists( $t_part, 'feedback' ) && method_exists( $t_part, 'settings_feedback' );
$t_print = static function ( callable $fn ): string {
	ob_start();
	try {
		$fn();
	} finally {
		$out = (string) ob_get_clean();
	}
	return $out;
};
$t_line = static function ( string $tone, string $text, array $link = [] ) use ( $t_core, $t_part, $t_print ): string {
	if ( $t_core ) {
		return $t_print( static fn() => $t_part::line( [ 'tone' => $tone, 'text' => $text, 'link' => $link ] ) );
	}
	$red = in_array( $tone, [ 'danger', 'error' ], true );
	return '<div class="ysca-notice-line ' . ( $red ? 'text-danger" role="alert' : 'text-muted' ) . '">' . esc_html( $text ) . ( [] !== $link ? ' <a href="' . esc_url( $link['href'] ) . '">' . esc_html( $link['text'] ) . '</a>' : '' ) . '</div>';
};
$t_mark = static function ( string $tone, string $text ) use ( $t_core, $t_part, $t_print ): string {
	if ( $t_core ) {
		return $t_print( static fn() => $t_part::feedback( [ 'tone' => $tone, 'text' => $text ] ) );
	}
	$type = [ 'success' => 'success', 'danger' => 'danger', 'error' => 'danger', 'warning' => 'warning' ][ $tone ] ?? 'info';
	return '<span hidden data-ysca-operation-feedback="' . $type . '" data-ysca-operation-query="">' . esc_html( $text ) . '</span>';
};
echo 'INFO  YS CART：' . ( defined( 'YS_ECOMMERCE_VERSION' ) ? (string) YS_ECOMMERCE_VERSION : '沒有' ) . '；提示用' . ( $t_core ? ' YS CART 自己的程式印' : '樣本' ) . "\n";
$t_see = static fn( string $inner ): array => YSCartAdmin::notices( $t_page( $inner ) );
$t_n   = static fn( string $tone, string $text ): array => [ 'tone' => $tone, 'text' => $text ];

/* ───── 1 讀頁面上的提示 ───── */
$t_try(
	'[1] 不帶框的一行：紅字＝danger，其他語氣印出來都一樣，一律當 info',
	static function () use ( $t_line, $t_see, $t_n, $t_json ) {
		$bad = [];
		foreach ( [ 'danger' => 'danger', 'error' => 'danger', 'warning' => 'info', 'info' => 'info', 'neutral' => 'info', 'success' => 'info' ] as $tone => $want ) {
			$got = $t_see( $t_line( $tone, '這句是 ' . $tone ) );
			if ( [ $t_n( $want, '這句是 ' . $tone ) ] !== $got ) {
				$bad[ $tone ] = $got;
			}
		}
		return [] === $bad ? true : $t_json( $bad );
	}
);
$t_try(
	'[1] 重做頁的 class（text-danger-emphasis、text-body-secondary）與舊寫法（提示框、WordPress 通知、紅字段落）',
	static function () use ( $t_see, $t_n, $t_json ) {
		$got = $t_see(
			'<div class="ysca-notice-line text-danger-emphasis mt-2" role="alert">重做頁紅字</div><div class="ysca-notice-line text-body-secondary">重做頁灰字</div>'
			. '<div class="ysca-notice ysca-notice--warning alert alert-warning mb-0"><span>舊的提醒框</span></div><div class="notice notice-error"><p>WordPress 錯誤</p></div><p class="text-danger mb-0">紅字段落</p>'
		);
		return [ $t_n( 'danger', '重做頁紅字' ), $t_n( 'info', '重做頁灰字' ), $t_n( 'warning', '舊的提醒框' ), $t_n( 'danger', 'WordPress 錯誤' ), $t_n( 'danger', '紅字段落' ) ] === $got ? true : $t_json( $got );
	}
);
$t_try(
	'[1] 頁面有 YS CART 外框時只收它自己印的：外框裡面的 WordPress 提示照收，WordPress 與別的外掛印在外面的不收；沒有外框的頁分不出來，照舊都收',
	static function () use ( $t_page, $t_line, $t_n, $t_json ) {
		$other = '<div class="notice notice-error"><p>寄信外掛：連線失敗</p></div><div class="notice notice-success"><p>備份外掛：完成</p></div>';
		$a     = YSCartAdmin::notices( $t_page( '<div class="notice notice-error settings-error"><p><strong>值不對</strong></p></div>' . $t_line( 'danger', '這次的錯誤' ), $other ) );
		$b     = YSCartAdmin::notices( $t_page( '<p>沒有提示</p>', $other ) );
		$c     = YSCartAdmin::notices( '<!DOCTYPE html><html><body><div class="wrap">' . $other . '</div></body></html>' );
		return [ $t_n( 'danger', '值不對' ), $t_n( 'danger', '這次的錯誤' ) ] === $a && [] === $b && [ $t_n( 'danger', '寄信外掛：連線失敗' ), $t_n( 'success', '備份外掛：完成' ) ] === $c ? true : $t_json( [ $a, $b, $c ] );
	}
);
$t_try(
	'[1] 操作結果的標記（藏起來的）：讀得到，語氣照標記',
	static function () use ( $t_mark, $t_see, $t_n, $t_json ) {
		$bad = [];
		foreach ( [ 'success' => 'success', 'danger' => 'danger', 'error' => 'danger', 'warning' => 'warning', 'info' => 'info' ] as $tone => $want ) {
			$got = $t_see( '<div hidden>' . $t_mark( $tone, '結果 ' . $tone ) . '</div>' );
			if ( [ $t_n( $want, '結果 ' . $tone ) ] !== $got ) {
				$bad[ $tone ] = $got;
			}
		}
		return [] === $bad ? true : $t_json( $bad );
	}
);
$t_try(
	'[1] 同一句印兩次（標記＋頁面上那一行，後面可能接連結）只留一則：語氣相同留頁面上那一行，不同留標記的；不同句、只是開頭一樣的都留',
	static function () use ( $t_mark, $t_line, $t_see, $t_n, $t_json ) {
		$same  = $t_see( $t_mark( 'danger', '儲存失敗。' ) . $t_line( 'danger', '儲存失敗。', [ 'href' => admin_url(), 'text' => '回列表' ] ) );
		$tone  = $t_see( $t_mark( 'warning', '有一筆沒改到。' ) . $t_line( 'warning', '有一筆沒改到。', [ 'href' => admin_url(), 'text' => '看那一筆' ] ) );
		$other = $t_see( $t_mark( 'success', '已儲存' ) . $t_line( 'info', '已儲存的資料會在明天生效。' ) . $t_line( 'info', '已儲存' . '嗎' ) );
		return [ $t_n( 'danger', '儲存失敗。 回列表' ) ] === $same && [ $t_n( 'warning', '有一筆沒改到。' ) ] === $tone
			&& [ $t_n( 'success', '已儲存' ), $t_n( 'info', '已儲存的資料會在明天生效。' ), $t_n( 'info', '已儲存嗎' ) ] === $other ? true : $t_json( [ $same, $tone, $other ] );
	}
);
$t_try(
	'[1] 樣板、沒有打開的視窗與側邊面板、藏起來的區塊、庫存衝突那幾行都不收；打開的視窗要收；樣板裡的標記不收',
	static function () use ( $t_mark, $t_line, $t_see, $t_n, $t_json ) {
		$l      = $t_line( 'danger', '不要讀到' );
		$hidden = $t_see(
			'<template>' . $l . $t_mark( 'danger', '樣板裡的標記' ) . '</template><dialog>' . $l . '</dialog><div class="modal fade">' . $l . '</div><div class="offcanvas offcanvas-end">' . $l . '</div>'
			. '<div class="d-none">' . $l . '</div><div hidden>' . $l . '</div><div class="visually-hidden">' . $l . '</div>'
			. '<div class="ysca-notice-line text-danger" data-ys-ec-stock-conflict="changed">庫存在你編輯期間已變成 4</div><p class="text-danger" data-ys-ec-stock-conflict="changed">庫存在你編輯期間已變成 4</p>'
		);
		$open = $t_see( '<dialog open>' . $t_line( 'danger', '打開的視窗' ) . '</dialog><div class="modal fade show">' . $t_line( 'warning', '打開的 modal' ) . '</div>' );
		return [] === $hidden && [ $t_n( 'danger', '打開的視窗' ), $t_n( 'info', '打開的 modal' ) ] === $open ? true : $t_json( [ $hidden, $open ] );
	}
);
$t_try(
	'[1] YS CART 的常駐通知（data-ys-notice-id）跟這次送出無關：notices() 與 danger_lines() 都不收',
	static function () use ( $t_line, $t_see, $t_page, $t_n, $t_json ) {
		$html = '<div data-ys-notice-id="ys.cart_partition/unavailable">' . $t_line( 'danger', '購物車受阻' ) . '</div><div class="ysca-notice-line text-danger" data-ys-notice-id="ys.x/y">直接標在那一行</div>' . $t_line( 'danger', '這次的錯誤' );
		$got  = $t_see( $html );
		$red  = YSCartAdmin::danger_lines( $t_page( $html ) );
		return [ $t_n( 'danger', '這次的錯誤' ) ] === $got && [ '這次的錯誤' ] === $red ? true : $t_json( [ $got, $red ] );
	}
);
$t_try(
	'[1] 設定頁登記的結果（settings_feedback()）：錯誤＝紅字一則、提醒＝灰字、成功與說明＝只有標記',
	static function () use ( $t_core, $t_part, $t_print, $t_mark, $t_line, $t_see, $t_n, $t_json ) {
		if ( $t_core ) {
			require_once ABSPATH . 'wp-admin/includes/template.php';
			$keep                          = $GLOBALS['wp_settings_errors'] ?? null;
			$GLOBALS['wp_settings_errors'] = [];
			foreach ( [ 'error' => '值不對', 'warning' => '有一項沒存', 'success' => '設定已儲存', 'info' => '順便說明' ] as $type => $text ) {
				add_settings_error( 'ysmcp03_148', 'ysmcp03_' . $type, $text, $type );
			}
			$html = $t_print( static fn() => $t_part::settings_feedback( 'ysmcp03_148' ) );
			$GLOBALS['wp_settings_errors'] = $keep;
		} else {
			$html = $t_mark( 'danger', '值不對' ) . $t_line( 'danger', '值不對' ) . $t_line( 'warning', '有一項沒存' ) . $t_mark( 'success', '設定已儲存' ) . $t_mark( 'info', '順便說明' );
		}
		$got = $t_see( $html );
		return [ $t_n( 'danger', '值不對' ), $t_n( 'info', '有一項沒存' ), $t_n( 'success', '設定已儲存' ), $t_n( 'info', '順便說明' ) ] === $got ? true : $t_json( [ $got, $html ] );
	}
);
$t_try(
	'[1] 一頁很多則：最多 12 則，先留紅字、提醒、已儲存，照頁面順序；送出前就有的 30 行說明扣得乾淨、後面新出現的那句讀得到',
	static function () use ( $t_line, $t_mark, $t_see, $t_n, $t_json ) {
		$many = '';
		for ( $i = 1; $i <= 30; $i++ ) {
			$many .= $t_line( 'info', '說明 ' . $i );
		}
		$before = $t_see( $many );
		$after  = $t_see( $many . $t_line( 'warning', '這次沒有改到收件資料。' ) );
		$new    = YSCartFormOps::new_notices( $before, $after );
		$all    = YSCartFormOps::new_notices( [], $t_see( $many . $t_line( 'danger', '最後的紅字' ) . $t_mark( 'success', '最後的已儲存' ) ) );
		return 30 === count( $before ) && [ $t_n( 'info', '這次沒有改到收件資料。' ) ] === $new && YSCartAdmin::MAX_NOTICES === count( $all )
			&& [ $t_n( 'info', '說明 1' ), $t_n( 'danger', '最後的紅字' ), $t_n( 'success', '最後的已儲存' ) ] === [ $all[0], $all[10], $all[11] ] ? true : $t_json( [ count( $before ), $new, $all ] );
	}
);

/* ───── 2 找不到表單時帶的話 ───── */
if ( $t_shop ) {
	$t_says = static function ( string $body ) use ( $t_under ): string {
		[ $r ] = $t_under(
			'form',
			static fn() => YSCartAdminSession::with( static fn( YSCartAdminSession $s ) => YSCartAdmin::load_form( $s, 'admin.php?page=ysmcp03-148', [ 'id' => 'ysmcp03-form' ] ) ),
			$body
		);
		return is_wp_error( $r ) ? $r->get_error_code() . '｜' . $r->get_error_message() : '開到了表單';
	};
	$t_nag = '<div class="update-nag notice notice-warning inline">WordPress 9.9 已經可以使用</div>';
	$t_try(
		'[2] 找不到表單：帶 YS CART 這一頁說的話；只有它的常駐通知就帶那一則；只有 WordPress 的更新通知就都不帶',
		static function () use ( $t_says, $t_page, $t_nag, $t_line, $t_has, $t_json ) {
			$up       = '<div data-ys-notice-id="ys.db/upgrade">' . $t_line( 'danger', '資料表要先修復。' ) . '</div>';
			$own      = $t_says( $t_page( $t_line( 'warning', '這張訂單已經刪除。' ), $t_nag ) );
			$standing = $t_says( $t_page( '<p></p>', $t_nag . $up ) );
			$both     = $t_says( $t_page( $t_line( 'info', '找不到這個活動。' ), $t_nag . $up ) );
			$none     = $t_says( $t_page( '<p></p>', $t_nag ) );
			return $t_has( $own, [ 'ys_mcp_yscart_form_missing', '（頁面提示：這張訂單已經刪除。）' ] ) && $t_has( $standing, [ '（頁面提示：資料表要先修復。）' ] ) && $t_has( $both, [ '（頁面提示：找不到這個活動。）' ] )
				&& $t_has( $none, [ 'ys_mcp_yscart_form_missing', '找不到要送出的表單。' ] ) && false === mb_strpos( $own . $standing . $both . $none, 'WordPress 9.9' ) ? true : $t_json( [ $own, $standing, $both, $none ] );
		}
	);
} else {
	$t_skipped( '[2] 找不到表單時帶的話', '站上沒有 YS CART' );
}

/* ───── 3 純函式 ───── */
$t_try(
	'[3] reason()：先紅字、再提醒、再說明；已儲存那句不是原因、不算，除非它自己說了哪些沒有存；said() 沒有話就空字串',
	static function () use ( $t_n, $t_json ) {
		$part = '收件/帳單資訊已更新。超商取貨的訂單沒有收件地址，地址欄位沒有儲存。';
		if ( $part !== YSCartAdmin::reason( [ $t_n( 'info', '順便說明' ), $t_n( 'success', $part ) ] ) || '提醒' !== YSCartAdmin::reason( [ $t_n( 'success', $part ), $t_n( 'warning', '提醒' ) ] ) ) {
			return '已儲存但有一部分沒存的那句沒有當成原因';
		}
		$a = [ YSCartAdmin::reason( [ $t_n( 'success', 'S' ), $t_n( 'info', 'I' ), $t_n( 'warning', 'W' ), $t_n( 'danger', 'D' ) ] ), YSCartAdmin::reason( [ $t_n( 'success', 'S' ), $t_n( 'info', 'I' ), $t_n( 'warning', 'W' ) ] ), YSCartAdmin::reason( [ $t_n( 'success', 'S' ), $t_n( 'info', 'I' ) ] ), YSCartAdmin::reason( [ $t_n( 'success', 'S' ) ] ), YSCartAdmin::reason( [] ) ];
		return [ 'D', 'W', 'I', '', '' ] === $a && '（YS CART：W）' === YSCartFormOps::said( [ $t_n( 'info', 'I' ), $t_n( 'warning', 'W' ) ] ) && '' === YSCartFormOps::said( [] ) && '' === YSCartFormOps::said( [ $t_n( 'success', '設定已儲存。' ) ] ) ? true : $t_json( $a );
	}
);
$t_grey = '收件資訊儲存時沒有收到資料庫的完成回覆，請重新整理確認。';
$t_try(
	'[3] unsure_text()：灰字也看；「沒有收到這次儲存的結果」「資料庫沒有正常回覆」算；明說這次沒有儲存、已儲存那句、紅字不算',
	static function () use ( $t_n, $t_grey, $t_json ) {
		$yes = [ $t_grey, '沒有收到這次儲存的結果，請重新整理。', '寫入活動時資料庫沒有正常回覆。' ];
		$no  = [ '上一筆分類變更沒有收到資料庫的完成回覆，這次沒有儲存。', '這張訂單目前是「已取消」，收件資料不能再改。' ];
		$bad = array_merge(
			array_filter( $yes, static fn( $s ) => $s !== YSCartFormOps::unsure_text( [ $t_n( 'info', $s ) ] ) || $s !== YSCartFormOps::unsure_text( [ $t_n( 'warning', $s ) ] ) || '' !== YSCartFormOps::unsure_text( [ $t_n( 'success', $s ), $t_n( 'danger', $s ) ] ) ),
			array_filter( $no, static fn( $s ) => '' !== YSCartFormOps::unsure_text( [ $t_n( 'info', $s ) ] ) )
		);
		return [] === $bad ? true : $t_json( $bad );
	}
);
$t_try(
	'[3] refused()：紅字照紅字寫；灰字說可能已經寫入＝結果待確認；其他＝被拒、事實後面接 YS CART 的原因；沒有話就只寫事實',
	static function () use ( $t_n, $t_grey, $t_dump, $t_json ) {
		$r = array_map(
			$t_dump,
			[
				YSCartFormOps::refused( [ $t_n( 'info', '順便說明' ), $t_n( 'danger', '名稱必填。' ) ], '修改品牌', '品牌沒有變。' ),
				YSCartFormOps::refused( [ $t_n( 'info', $t_grey ) ], '修改品牌', '品牌沒有變。' ),
				YSCartFormOps::refused( [ $t_n( 'info', '這張訂單已經有物流單。' ) ], '修改品牌', '品牌沒有變。' ),
				YSCartFormOps::refused( [], '修改品牌', '品牌沒有變。' ),
				YSCartFormOps::refused( [ $t_n( 'danger', '名稱必填' ) ], '修改品牌', '品牌沒有變。', '已經改好的：#3。沒有改到的：#4。' ),
				YSCartFormOps::refused( [ $t_n( 'info', '這張訂單已經有物流單。' ) ], '修改品牌', '品牌沒有變。', '現在的值：甲。' ),
				YSCartFormOps::refused( [ $t_n( 'danger', '寫入品牌時資料庫沒有正常回覆。' ) ], '修改品牌', '品牌沒有變。', '沒有改到的：#4。' ),
			]
		);
		return [
			'ys_mcp_yscart_write_refused：YS CART 拒絕了這次修改品牌：名稱必填。',
			'ys_mcp_yscart_uncertain：品牌沒有變。（YS CART：' . $t_grey . '）請先用讀取工具重讀核對，不要直接再送一次。',
			'ys_mcp_yscart_write_refused：品牌沒有變。（YS CART：這張訂單已經有物流單。）',
			'ys_mcp_yscart_write_refused：品牌沒有變。',
			'ys_mcp_yscart_write_refused：YS CART 拒絕了這次修改品牌：名稱必填。已經改好的：#3。沒有改到的：#4。',
			'ys_mcp_yscart_write_refused：品牌沒有變。現在的值：甲。（YS CART：這張訂單已經有物流單。）',
			'ys_mcp_yscart_uncertain：YS CART 回報這次修改品牌停在半路，可能已經寫入：寫入品牌時資料庫沒有正常回覆。沒有改到的：#4。 請先用讀取工具重讀核對，不要直接再送一次。',
		] === $r ? true : $t_json( $r );
	}
);
$t_try(
	'[3] compare()：改到的、存成別的值的、沒有改到的、沒辦法比對的分開列；送出的值本來就一樣的都不算',
	static function () use ( $t_json ) {
		$a = YSCartFormOps::compare(
			[ 'x' => '1', 'y' => 'B', 'z' => '5', 'same' => 'k', 'new' => '7', 'odd' => '8', 'tel' => '0912345678' ],
			[ 'x' => '2', 'y' => 'b', 'z' => '5', 'same' => 'k', 'new' => '7', 'odd' => '9', 'tel' => '0912345678', 'gone' => '1' ],
			[ 'x' => '1', 'y' => 'a', 'z' => '4', 'same' => 'k', 'tel' => '912345678', 'gone' => '0' ]
		);
		return [ 'changed' => [ 'y', 'z', 'new', 'tel' ], 'other' => [ 'y' ], 'kept' => [ 'x' ], 'unread' => [ 'odd', 'gone' ] ] === $a ? true : $t_json( $a );
	}
);
$t_try(
	'[3] same_value()：開頭有 0 或 +、科學記號的照文字比（電話、郵遞區號、統編），位數很多的整數不會算成一樣；金額 100 與 100.00、0.5 與 0.50 照舊算一樣',
	static function () use ( $t_json ) {
		$same = [ [ '100', '100.00' ], [ '0.5', '0.50' ], [ 5, '5' ], [ '-1', -1 ], [ '0', 0 ], [ 1, true ], [ '0912345678', '0912345678' ], [ [ '2', '1' ], [ 1, 2 ] ], [ ' 100 ', '100' ], [ '.5', '0.50' ], [ '-0.5', '-0.50' ], [ '+886912345678', '+886912345678' ], [ '2027-01-31T10:00', '2027-01-31T10:00:00' ], [ '2027-01-31 10:00:00', '2027-01-31T10:00' ] ];
		$not  = [ [ '0912345678', '912345678' ], [ '00123', '123' ], [ '12345678901234567890', '12345678901234567891' ], [ '100', '101' ], [ '0', '' ], [ '+886912345678', '886912345678' ], [ '1E5', '100000' ], [ '0e5', '0e9' ], [ '-1', '1' ], [ '1.5', '1.6' ], [ '2027-01-31T10:00', '2027-01-31T10:00:30' ], [ '2027-01-31', '2027-01-31T00:00' ] ];
		$bad  = array_merge( array_filter( $same, static fn( $p ) => ! YSCartForm::same_value( $p[0], $p[1] ) ), array_filter( $not, static fn( $p ) => YSCartForm::same_value( $p[0], $p[1] ) ) );
		return [] === $bad ? true : $t_json( $bad );
	}
);
$t_try(
	'[3] settled()：以讀回為準——都是原來的值＝被拒帶原因；一部分（有紅字也一樣）＝存好了，寫出沒改到的欄位；存成別的值要寫出來；說可能已寫入又證明不了＝待確認；沒辦法比對的照 YS CART 說的',
	static function () use ( $t_n, $t_grey, $t_dump, $t_json, $t_has ) {
		$res = static fn( array $stored, bool $ok, array $notices, int $code = 302 ): array => [ 'code' => $code, 'notices' => $notices, 'readback' => [ 'verified' => $ok, 'stored' => $stored, 'differs' => [] ] ];
		$go  = static fn( array $r, array $c = [ 'x' => '2', 'y' => 'b' ] ) => YSCartFormOps::settled( $r, $c, [ 'x' => '1', 'y' => 'a' ], '儲存設定', '請先讀一次。' );
		$all = $go( $res( [ 'x' => '1', 'y' => 'a' ], false, [ $t_n( 'info', '數量不能是 2。' ) ], 200 ) );
		$odd = $go( $res( [ 'x' => '1', 'y' => 'a' ], false, [ $t_n( 'success', '設定已儲存。' ) ], 200 ) );
		$both = $go( $res( [ 'x' => '1', 'y' => 'a' ], false, [ $t_n( 'success', '設定已儲存。' ), $t_n( 'danger', '數量不能是 2' ) ], 200 ) );
		$one  = $go( $res( [ 'x' => '1', 'y' => 'b' ], false, [ $t_n( 'info', '數量不能是 2。' ) ] ) );
		$half = $go( $res( [ 'x' => '1', 'y' => 'b' ], false, [ $t_n( 'success', '設定已儲存。' ), $t_n( 'danger', '數量不能是 2。' ) ], 200 ) );
		$fix  = $go( $res( [ 'x' => '3', 'y' => 'B!' ], false, [ $t_n( 'success', '已儲存' ) ] ) );
		$zero = $go( $res( [ 'x' => '0', 'y' => 'b' ], false, [ $t_n( 'success', '設定已儲存。' ), $t_n( 'danger', '不是圖片，未儲存。' ) ], 200 ) );
		$hmm  = $go( $res( [ 'x' => '1', 'y' => 'b' ], false, [ $t_n( 'info', $t_grey ) ] ) );
		$cut  = $go( $res( [ 'x' => '1', 'y' => 'b' ], false, [ $t_n( 'danger', '寫入設定時資料庫沒有正常回覆。' ) ], 200 ) );
		$sure = $go( $res( [ 'x' => '2', 'y' => 'b' ], true, [ $t_n( 'info', $t_grey ) ] ) );
		$red  = $go( $res( [ 'x' => '2', 'y' => 'b' ], true, [ $t_n( 'danger', '那一頁自己的錯誤' ) ] ) );
		$here = $go( $res( [ 'x' => '2', 'y' => 'b' ], true, [ $t_n( 'success', '設定已儲存。' ), $t_n( 'danger', '別的欄位有錯' ) ], 200 ) );
		$noop = $go( $res( [ 'x' => '1', 'y' => 'a' ], true, [ $t_n( 'danger', '名稱必填。' ) ], 200 ), [ 'x' => '1' ] );
		$row  = [ 'rows[new1][min]' => 'x' ];
		$new  = $go( $res( [], false, [ $t_n( 'info', '門檻要填數字。' ) ], 200 ), $row );
		$went = $go( $res( [], false, [ $t_n( 'info', '門檻要填數字。' ) ], 302 ), $row );
		$lost = $go( $res( [], false, [ $t_n( 'danger', '讀不到列表。' ) ], 302 ), $row );
		$mute = $go( $res( [], false, [], 200 ), $row );
		$some = $go( $res( [ 'x' => '1' ], false, [], 302 ), [ 'x' => '2' ] + $row );
		$fine = static fn( array $kept, bool $verified, array $warnings ): array => [ 'kept' => $kept, 'verified' => $verified, 'warnings' => $warnings ];
		$same = '重開後台讀回，要改的欄位都還是原來的值：x、y。';
		$bad  = array_filter(
			[
				'all'  => 'ys_mcp_yscart_write_refused：YS CART 沒有儲存這次修改。' . $same . '（YS CART：數量不能是 2。）' !== $t_dump( $all ),
				'odd'  => 'ys_mcp_yscart_write_refused：YS CART 回報已儲存，但沒有收下這次的值。' . $same !== $t_dump( $odd ),
				'both' => 'ys_mcp_yscart_write_refused：YS CART 拒絕了這次儲存設定：數量不能是 2。' . $same !== $t_dump( $both ),
				'one'  => $fine( [ 'x' ], false, [ '這些欄位沒有改到，讀回還是原來的值：x。（YS CART：數量不能是 2。）' ] ) !== $one,
				'half' => $one !== $half,
				'fix'  => $fine( [], false, [ '這些欄位存的值和送出的不同（YS CART 可能整理過，現在的值看 readback.stored）：x、y。' ] ) !== $fix,
				'zero' => $fine( [], false, [ '這些欄位存的值和送出的不同（現在的值看 readback.stored）：x。（YS CART：不是圖片，未儲存。）' ] ) !== $zero,
				'hmm'  => ! is_wp_error( $hmm ) || 'ys_mcp_yscart_uncertain' !== $hmm->get_error_code() || ! $t_has( $t_dump( $hmm ), [ $t_grey, '讀回已經改到的：y。還是原來的值：x。', '請先讀一次。' ] ),
				'cut'  => ! is_wp_error( $cut ) || 'ys_mcp_yscart_uncertain' !== $cut->get_error_code() || ! $t_has( $t_dump( $cut ), [ '資料庫沒有正常回覆', '讀回已經改到的：y。還是原來的值：x。' ] ),
				'sure' => $fine( [], true, [] ) !== $sure,
				'red'  => $fine( [], true, [ YSCartFormOps::landed_note( [ $t_n( 'danger', '那一頁自己的錯誤' ) ] ) ] ) !== $red,
				'here' => $fine( [], true, [ YSCartFormOps::landed_note( [ $t_n( 'danger', '別的欄位有錯' ) ], false ) ] ) !== $here,
				'noop' => 'ys_mcp_yscart_write_refused：YS CART 拒絕了這次儲存設定：名稱必填。' !== $t_dump( $noop ),
				'new'  => ! is_wp_error( $new ) || 'ys_mcp_yscart_write_refused' !== $new->get_error_code() || ! $t_has( $t_dump( $new ), [ '門檻要填數字。' ] ),
				'went' => $fine( [], false, [ '這些欄位讀回沒辦法比對（新增的一列存檔後編號會換；也可能是別的設定改了，頁面不再顯示這一格），請用讀取工具看一次，不要直接再送：rows[new1][min]。（YS CART：門檻要填數字。）' ] ) !== $went,
				'lost' => ! is_wp_error( $lost ) || 'ys_mcp_yscart_uncertain' !== $lost->get_error_code() || ! $t_has( $t_dump( $lost ), [ '讀不到列表。', 'rows[new1][min]', '請先讀一次。' ] ),
				'mute' => ! is_wp_error( $mute ) || 'ys_mcp_yscart_uncertain' !== $mute->get_error_code(),
				'some' => ! is_wp_error( $some ) || 'ys_mcp_yscart_uncertain' !== $some->get_error_code() || ! $t_has( $t_dump( $some ), [ '還是原來的值：x。讀回沒辦法比對：rows[new1][min]。' ] ),
				'note' => '這些欄位沒有改到，讀回還是原來的值：x。（YS CART：數量不能是 2。）' !== YSCartFormOps::kept_note( [ 'x' ], [ $t_n( 'info', '數量不能是 2。' ) ] ),
				'land' => 'YS CART 存好後導到的頁面上有錯誤訊息：讀不到列表。這次的寫入已經讀回確認；這則訊息是導到的那一頁顯示的，請另外照它說的確認。' !== YSCartFormOps::landed_note( [ $t_n( 'danger', '讀不到列表' ) ] )
					|| 'YS CART 存好後，頁面上有錯誤訊息：讀不到列表。這次要改的已經讀回確認；這則訊息說的可能是別的欄位，請另外照它說的確認。' !== YSCartFormOps::landed_note( [ $t_n( 'danger', '讀不到列表。' ) ], false )
					|| 'YS CART 存好後，頁面上有錯誤訊息：讀不到列表。只看到名稱。' !== YSCartFormOps::landed_note( [ $t_n( 'danger', '讀不到列表。' ) ], false, '只看到名稱。' )
					|| 'YS CART 存好後導到的頁面上有錯誤訊息：讀不到列表。只看到名稱。' !== YSCartFormOps::landed_note( [ $t_n( 'danger', '讀不到列表。' ) ], true, '只看到名稱。' ),
			]
		);
		$got  = compact( 'all', 'odd', 'both', 'one', 'half', 'fix', 'zero', 'hmm', 'cut', 'sure', 'red', 'here', 'noop', 'new', 'went', 'lost', 'mute', 'some' );
		return [] === $bad ? true : $t_json( array_map( $t_dump, array_intersect_key( $got, $bad ) ) + array_fill_keys( array_keys( $bad ), '？' ) );
	}
);

/* ───── 4 根本沒送出去，還是可能已經送到 ───── */
$t_try(
	'[4] never_sent()：連不上、查不到主機、憑證或加密交握失敗、WordPress 不准連線＝沒送出去；等回應逾時、斷線、看不懂的＝可能已經送到',
	static function () use ( $t_json ) {
		$err = static fn( string $m, string $c = 'http_request_failed' ): \WP_Error => new \WP_Error( $c, $m );
		$yes = [
			$err( 'cURL error 7: Failed to connect to x port 443 after 1 ms: Could not connect to server' ),
			$err( 'cURL error 6: Could not resolve host: x' ),
			$err( 'cURL error 60: SSL certificate problem: self-signed certificate' ),
			$err( 'cURL error 35: OpenSSL SSL_connect: SSL_ERROR_SYSCALL' ),
			$err( 'cURL error 28: Connection timed out after 10001 milliseconds' ),
			$err( 'cURL error 28: Resolving timed out after 5000 milliseconds' ),
			$err( 'cURL error 28: SSL connection timeout' ),
			$err( 'cURL error 28: Connection timeout after 10002 ms' ),
			$err( 'cURL error 28: Failed to connect to x port 443 after 10001 ms: Timeout was reached' ),
			$err( 'User has blocked requests through HTTP.', 'http_request_not_executed' ),
			$err( 'There are no HTTP transports available which can complete the requested request.', 'http_failure' ),
		];
		$no  = [
			$err( 'cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received' ),
			$err( 'cURL error 52: Empty reply from server' ),
			$err( 'cURL error 56: Recv failure: Connection was reset' ),
			$err( 'cURL error 56: OpenSSL SSL_read: Connection timed out, errno 110' ),
			$err( 'cURL error 55: Send failure: Broken pipe' ),
			$err( 'cURL error 55: Send failure: Connection timed out' ),
			$err( 'cURL error 80: SSL shutdown failed' ),
			$err( 'cURL error 92: HTTP/2 stream 1 was not closed cleanly' ),
			$err( '看不懂的錯誤' ),
		];
		$bad = array_merge( array_filter( $yes, static fn( $e ) => ! YSCartAdminSession::never_sent( $e ) ), array_filter( $no, static fn( $e ) => YSCartAdminSession::never_sent( $e ) ) );
		return [] === $bad ? true : $t_json( array_map( static fn( $e ) => $e->get_error_message(), $bad ) );
	}
);

// 在 begin()／end() 之間執行；回傳 [結果, last(), 清了什麼（沒清是 null）]。
$t_run = static function ( callable $fn ) use ( &$t_caps ): array {
	$t_caps = [];
	YSCachePurger::begin( 'global' );
	$out = null;
	try {
		$out = $fn();
	} finally {
		YSCachePurger::end( ! is_wp_error( $out ), is_wp_error( $out ) ? (string) $out->get_error_code() : '' );
	}
	return [ $out, YSCachePurger::last(), $t_caps[0] ?? null ];
};

try {
	/* ───── 9 外掛資料表與還原 ───── */
	$t_watch = class_exists( '\YangSheep\Cache\YSCache' ) && defined( 'YS_CACHE_VERSION' ) && version_compare( (string) YS_CACHE_VERSION, '0.2.0-beta.12', '>=' );
	$t_made  = wp_insert_user( [ 'user_login' => $t_tag . '-reader', 'user_email' => $t_tag . '-reader@example.com', 'user_pass' => wp_generate_password( 24 ), 'role' => 'subscriber' ] );
	$t_user  = is_wp_error( $t_made ) ? 0 : (int) $t_made;
	if ( $t_user > 0 ) {
		$t_try(
			'[9] 外掛資料表：沒有 edit_posts 的帳號改到時照樣清整站；管理員改的，YS CACHE 自己會看的版本就不重複清',
			static function () use ( $t_run, $t_user, $t_admin, $t_watch, $t_json ) {
				wp_set_current_user( $t_user );
				try {
					[ , , $reader ] = $t_run( static fn() => YSCachePurger::on_plugin_table( 'ysmcp03-148 資料表' ) );
				} finally {
					wp_set_current_user( $t_admin );
				}
				[ , , $boss ] = $t_run( static fn() => YSCachePurger::on_plugin_table( 'ysmcp03-148 資料表' ) );
				return is_array( $reader ) && $reader['site'] && ( $t_watch ? null === $boss : is_array( $boss ) && $boss['site'] ) ? true : $t_json( [ $reader, $boss, $t_watch ] );
			}
		);
	} else {
		$t_check( '[9] 建立沒有 edit_posts 的測試帳號', false, is_wp_error( $t_made ) ? $t_made->get_error_message() : '' );
	}
	$t_src = $t_read( 'src/Tools/JetEngine/YSJetRelationTools.php' );
	$t_at  = strpos( $t_src, "\$relation->reset_db_cache();\n\t\tself::mark_pages( \$relation, \$plan );" );
	$t_check( '[9] JetEngine 關聯：寫完就標記兩邊的頁，再檢查有沒有寫對（還原失敗而回錯誤時也清）', false !== $t_at && $t_at < (int) strpos( $t_src, '$undo = self::undo( $plan, $meta );', (int) $t_at ) );

	if ( ! $t_shop ) {
		$t_skipped( '[5]～[8]、[10] YS CART 的訂單、商品、品牌與設定', '站上沒有 YS CART' );
	} else {
		/* ───── 測試資料：兩張訂單、三件商品、三個品牌 ───── */
		$t_order = static function ( string $no, array $data ) use ( $wpdb, $t_p, $t_admin, &$t_orders ): int {
			$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$t_p . 'ys_ec_orders',
				$data + [
					'order_number'       => 'YSMCP03148' . $no,
					'customer_id'        => 0,
					'user_id'            => $t_admin,
					'status'             => 'processing',
					'subtotal'           => 100,
					'total'              => 100,
					'billing_name'       => 'ysmcp03-148 帳單',
					'billing_phone'      => '0900000000',
					'billing_email'      => 'ysmcp03-148@example.com',
					'shipping_name'      => 'ysmcp03-148 收件',
					'shipping_phone'     => '0900000000',
					'shipping_postcode'  => '100',
					'shipping_city'      => '臺北市',
					'shipping_district'  => '中正區',
					'shipping_address'   => 'ysmcp03 路 1 號',
					'created_at'         => current_time( 'mysql' ),
				]
			);
			if ( ! $ok ) {
				throw new \RuntimeException( '建測試訂單失敗：' . $wpdb->last_error );
			}
			$t_orders[] = (int) $wpdb->insert_id;
			return (int) $wpdb->insert_id;
		};
		$t_off  = $t_order( 'A' . wp_rand( 1000, 9999 ), [ 'status' => 'cancelled' ] );
		$t_on   = $t_order( 'B' . wp_rand( 1000, 9999 ), [] );
		$t_cell = static fn( int $id, string $col ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT {$col} FROM {$t_p}ys_ec_orders WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB

		/* ───── 5 訂單 ───── */
		$t_try(
			'[5] 已取消的訂單只改收件人：回被拒，寫出哪個欄位沒改到，帶 YS CART 說的原因；資料沒有變',
			static function () use ( $t_off, $t_cell, $t_dump, $t_has ) {
				$r = YSCartOrderTools::update_customer( [ 'order_id' => $t_off, 'fields' => [ 'shipping_name' => 'ysmcp03-148 改收件' ] ] );
				return is_wp_error( $r ) && 'ys_mcp_yscart_write_refused' === $r->get_error_code() && $t_has( $r->get_error_message(), [ '讀回還是原來的值：shipping_name。', '（YS CART：', '已取消' ] )
					&& 'ysmcp03-148 收件' === $t_cell( $t_off, 'shipping_name' ) ? true : $t_dump( $r );
			}
		);
		$t_try(
			'[5] 已取消的訂單帳單與收件人一起改：帳單改了、收件人沒改到——changed 只有帳單，verified=false，warnings 寫出欄位與原因',
			static function () use ( $t_off, $t_cell, $t_dump, $t_has ) {
				$r = YSCartOrderTools::update_customer( [ 'order_id' => $t_off, 'fields' => [ 'billing_name' => 'ysmcp03-148 改帳單', 'shipping_name' => 'ysmcp03-148 改收件' ] ] );
				return is_array( $r ) && [ 'billing_name' ] === $r['changed'] && false === $r['verified'] && [ 'shipping_name' ] === $r['differs']
					&& $t_has( implode( '', (array) ( $r['warnings'] ?? [] ) ), [ '這些欄位沒有改到，讀回還是原來的值：shipping_name。', '（YS CART：', '已取消' ] )
					&& 'ysmcp03-148 改帳單' === $t_cell( $t_off, 'billing_name' ) && 'ysmcp03-148 收件' === $t_cell( $t_off, 'shipping_name' ) ? true : $t_dump( $r );
			}
		);
		$t_try(
			'[5] 處理中的訂單兩個都改：都改到，verified=true，沒有 warnings',
			static function () use ( $t_on, $t_cell, $t_dump ) {
				$r = YSCartOrderTools::update_customer( [ 'order_id' => $t_on, 'fields' => [ 'billing_name' => 'ysmcp03-148 甲', 'shipping_name' => 'ysmcp03-148 乙' ] ] );
				return is_array( $r ) && [ 'billing_name', 'shipping_name' ] === $r['changed'] && true === $r['verified'] && ! isset( $r['warnings'] )
					&& 'ysmcp03-148 甲' === $t_cell( $t_on, 'billing_name' ) && 'ysmcp03-148 乙' === $t_cell( $t_on, 'shipping_name' ) ? true : $t_dump( $r );
			}
		);
		$t_try(
			'[5] 收件資料儲存時資料庫沒有回覆（灰字）：回結果待確認，不說被拒',
			static function () use ( $t_on, $t_under, $t_line, $t_grey, $t_dump, $t_has ) {
				[ $r, $n ] = $t_under( 'page', static fn() => YSCartOrderTools::update_customer( [ 'order_id' => $t_on, 'fields' => [ 'shipping_name' => 'ysmcp03-148 丙' ] ] ), $t_line( 'warning', $t_grey ) );
				return 1 === $n && is_wp_error( $r ) && 'ys_mcp_yscart_uncertain' === $r->get_error_code() && $t_has( $r->get_error_message(), [ $t_grey, '不要直接再送一次' ] ) ? true : $n . '｜' . $t_dump( $r );
			}
		);
		$t_try(
			'[5] 訂單狀態、備註、追蹤號被拒：原因只印灰字也帶得回來',
			static function () use ( $t_on, $t_under, $t_line, $t_dump, $t_has, $t_json ) {
				$why = $t_line( 'warning', '這筆訂單用離線付款，要先確認退款。' );
				$bad = [];
				foreach (
					[
						'狀態'   => static fn() => YSCartOrderTools::update_status( [ 'order_id' => $t_on, 'status' => 'cancelled', 'expected_status' => 'processing' ] ),
						'備註'   => static fn() => YSCartOrderTools::add_note( [ 'order_id' => $t_on, 'note' => 'ysmcp03-148 備註' ] ),
						'追蹤號' => static fn() => YSCartOrderTools::update_tracking( [ 'order_id' => $t_on, 'tracking_number' => 'YSMCP03148', 'carrier' => 'ysmcp03' ] ),
					] as $k => $fn
				) {
					[ $r, $n ] = $t_under( 'page', $fn, $why );
					if ( 1 !== $n || ! is_wp_error( $r ) || 'ys_mcp_yscart_write_refused' !== $r->get_error_code() || ! $t_has( $r->get_error_message(), [ '（YS CART：這筆訂單用離線付款，要先確認退款。）' ] ) ) {
						$bad[ $k ] = $n . '｜' . $t_dump( $r );
					}
				}
				return [] === $bad ? true : $t_json( $bad );
			}
		);

		$t_try(
			'[5] 備註有標籤、換行與小於號：YS CART 存的是整理過的，照樣算加上了；物流商單獨改、頁面上有紅字：追蹤號本來就一樣也要回被拒',
			static function () use ( $t_on, $t_under, $t_line, $t_cell, $t_dump, $t_has ) {
				$mark      = 'ysmcp03-148 標籤 ' . wp_rand( 1000, 9999 );
				$a         = YSCartOrderTools::add_note( [ 'order_id' => $t_on, 'note' => "<b>{$mark}</b>\n第二行 3 < 5" ] );
				$ok        = is_array( $a ) && true === $a['added'] && $t_has( $t_cell( $t_on, 'admin_note' ), [ $mark, '第二行' ] );
				$b         = YSCartOrderTools::update_tracking( [ 'order_id' => $t_on, 'tracking_number' => 'YSMCP03148T', 'carrier' => 'ysmcp03 甲' ] );
				[ $c, $n ] = $t_under( 'page', static fn() => YSCartOrderTools::update_tracking( [ 'order_id' => $t_on, 'tracking_number' => 'YSMCP03148T', 'carrier' => 'ysmcp03 乙' ] ), $t_line( 'danger', '寫入訂單紀錄失敗' ) );
				return $ok && is_array( $b ) && 'YSMCP03148T' === $t_cell( $t_on, 'tracking_number' ) && 1 === $n && is_wp_error( $c ) && 'ys_mcp_yscart_write_refused' === $c->get_error_code()
					&& $t_has( $c->get_error_message(), [ '寫入訂單紀錄失敗。訂單現在的追蹤號：YSMCP03148T。' ] ) ? true : $t_dump( $a ) . '｜' . $t_cell( $t_on, 'admin_note' ) . '｜' . $t_dump( $b ) . '｜' . $n . '｜' . $t_dump( $c );
			}
		);

		$t_try(
			'[5] YS CART 說狀態改好了、接著又自動變成別的狀態：回成功，status 是現在的狀態，warnings 寫出來；YS CART 說沒有變更，就算狀態同時被別人改了也回被拒；另有紅字（物流單沒有跟著取消）時放進 warnings',
			static function () use ( $t_order, $t_under, $t_writes, $t_mark, $t_line, $t_dump, $t_has, $wpdb, $t_p ) {
				$id   = $t_order( 'D' . wp_rand( 1000, 9999 ), [] );
				$put  = static fn( string $to ) => $wpdb->update( $t_p . 'ys_ec_orders', [ 'status' => $to ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 自己剛建的測試訂單
				$then = 'completed'; // 送出之後訂單變成的狀態。
				$auto = static function ( $pre, $a, $url ) use ( $put, $t_writes, &$then ) {
					if ( $t_writes( (array) $a, (string) $url ) ) {
						$put( $then );
					}
					return $pre;
				};
				$go   = static function ( string $body, string $is = 'completed' ) use ( $id, $put, $auto, $t_under, &$then ): array {
					$then = $is;
					$put( 'processing' );
					add_filter( 'pre_http_request', $auto, 5, 3 );
					try {
						return $t_under( 'page', static fn() => YSCartOrderTools::update_status( [ 'order_id' => $id, 'status' => 'awaiting_ship', 'expected_status' => 'processing' ] ), $body );
					} finally {
						remove_filter( 'pre_http_request', $auto, 5 );
					}
				};
				$to        = YSCartEnv::status_label( 'awaiting_ship' );
				$now       = YSCartEnv::status_label( 'completed' );
				[ $a, $n ] = $go( $t_mark( 'success', '訂單狀態已更新。' ) );
				[ $b, $m ] = $go( $t_line( 'warning', '訂單狀態剛有變更，這次沒有變更。' ) );
				$say       = $t_mark( 'success', '訂單狀態已更新。' ) . $t_line( 'danger', '訂單已取消；物流單已進入配送，請另行處理。' );
				[ $c ]     = $go( $say );
				[ $d ]     = $go( $say, 'awaiting_ship' );
				$red       = static fn( $r, string $is ): bool => is_array( $r ) && $t_has( (string) end( $r['warnings'] ), [ '頁面上有錯誤訊息：訂單已取消；物流單已進入配送，請另行處理。訂單現在是「' . $is . '」（已經讀回確認）' ] );
				if ( ! $red( $c, $now ) || 'completed' !== $c['status'] || 2 !== count( $c['warnings'] ) || ! $red( $d, $to ) || 'awaiting_ship' !== $d['status'] || 1 !== count( $d['warnings'] ) ) {
					return $t_dump( $c ) . '｜' . $t_dump( $d );
				}
				return 1 === $n && is_array( $a ) && 'completed' === $a['status'] && $now === $a['status_label'] && 1 === count( (array) ( $a['warnings'] ?? [] ) ) && $t_has( $a['warnings'][0], [ '狀態已更新成「' . $to . '」', '訂單現在是「' . $now . '」。' ] )
					&& 1 === $m && is_wp_error( $b ) && 'ys_mcp_yscart_write_refused' === $b->get_error_code() && $t_has( $b->get_error_message(), [ '訂單沒有變成「' . $to . '」。訂單現在是「' . $now . '」。（YS CART：訂單狀態剛有變更，這次沒有變更。）' ] ) ? true : $n . '｜' . $t_dump( $a ) . '｜' . $m . '｜' . $t_dump( $b );
			}
		);

		/* ───── 6 送出後沒有拿到結果 ───── */
		$t_note = static fn( string $note ): callable => static fn() => YSCartOrderTools::add_note( [ 'order_id' => $t_on, 'note' => $note ] );
		$t_err  = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '沒有回錯誤';
		$t_try(
			'[6] 送出後逾時、504、導到的頁面打不開＝結果待確認，說先讀回再決定；根本連不上、只是開頁逾時＝連不到後台',
			static function () use ( $t_under, $t_note, $t_err, $t_dump, $t_has, $t_json ) {
				$bad = [];
				foreach (
					[
						'lost'  => [ 'ys_mcp_yscart_uncertain', [ '已經送到 YS CART 後台', '沒有收到回應', '請先用讀取工具讀一次' ], 1 ],
						'504'   => [ 'ys_mcp_yscart_uncertain', [ 'HTTP 504', '回應裡沒有存檔結果', '請先用讀取工具讀一次' ], 1 ],
						'moved' => [ 'ys_mcp_yscart_uncertain', [ '導到的頁面打不開', '請先用讀取工具讀一次' ], 1 ],
						'never' => [ 'ys_mcp_yscart_loopback_failed', [ '連不到自己的後台' ], 1 ],
						'open'  => [ 'ys_mcp_yscart_loopback_failed', [ '連不到自己的後台' ], 0 ],
					] as $mode => $want
				) {
					[ $r, $n ] = $t_under( (string) $mode, $t_note( 'ysmcp03-148 ' . $mode ) );
					if ( $want[0] !== $t_err( $r ) || ! $t_has( $t_dump( $r ), $want[1] ) || $want[2] !== $n ) {
						$bad[ $mode ] = $n . '｜' . $t_dump( $r );
					}
				}
				return [] === $bad ? true : $t_json( $bad );
			}
		);
		$t_try(
			'[6] YS CART 其實寫進去了、只是回應沒回來：回結果待確認，不說失敗、也不說成功；備註真的在訂單裡',
			static function () use ( $t_under, $t_note, $t_on, $t_cell, $t_err, $t_dump ) {
				$mark      = 'ysmcp03-148 晚到 ' . wp_rand( 1000, 9999 );
				[ $r, $n ] = $t_under( 'late', $t_note( $mark ) );
				return 1 === $n && 'ys_mcp_yscart_uncertain' === $t_err( $r ) && false !== strpos( $t_cell( $t_on, 'admin_note' ), $mark ) ? true : $n . '｜' . $t_dump( $r ) . '｜' . $t_cell( $t_on, 'admin_note' );
			}
		);

		$t_try(
			'[6] YS CART 用 wp_die 停下來（HTTP 500）：明說沒有做的（未儲存、沒有權限…）照它的話回，不說伺服器出錯；可能寫了一部分的、看不出來的＝結果待確認',
			static function () use ( $t_under, $t_note, $t_err, $t_dump, $t_has, $t_json ) {
				$bad = [];
				foreach (
					[
						'活動欄位格式錯誤，未儲存。'       => 'ys_mcp_yscart_admin_die',
						'規則名稱、類型、金額、天數、期間或選項無效，或舊列無法讀取；本次未送出寫入。' => 'ys_mcp_yscart_admin_die',
						'權限不足'                         => 'ys_mcp_yscart_admin_die',
						'安全性驗證失敗，請重新整理頁面。' => 'ys_mcp_yscart_admin_die',
						'匯入中止：新增 3 筆，第 4 筆有錯。' => 'ys_mcp_yscart_uncertain',
						'社群登入設定沒有全部存好，請重新整理確認。' => 'ys_mcp_yscart_uncertain',
						'寫入時資料庫沒有正常回覆，未儲存與否請重新整理確認。' => 'ys_mcp_yscart_uncertain',
						'網站發生嚴重錯誤。'               => 'ys_mcp_yscart_uncertain',
					] as $text => $want
				) {
					[ $r, $n ] = $t_under( 'die', $t_note( 'ysmcp03-148 停下來' ), $text );
					if ( 1 !== $n || $want !== $t_err( $r ) || ( 'ys_mcp_yscart_admin_die' === $want && ! $t_has( $t_dump( $r ), [ '停止了這次操作：' . rtrim( $text, '。' ) . '。' ] ) ) ) {
						$bad[ $text ] = $n . '｜' . $t_dump( $r );
					}
				}
				return [] === $bad ? true : $t_json( $bad );
			}
		);
		/** 送出寫入之後（$now＝一開始就）讓某個方法讀資料表時資料庫回錯誤；回傳執行的結果。 */
		$t_blind = static function ( callable $fn, string $reader, string $table, bool $now = false ) use ( $t_p, $t_writes, $wpdb ) {
			$on    = $now;
			$break = static function ( $q ) use ( &$on, $reader, $table, $t_p ) {
				return $on && is_string( $q ) && 1 === preg_match( '/FROM `?' . preg_quote( $t_p . $table, '/' ) . '`? WHERE id = \d+/', $q ) && false !== strpos( implode( ' ', (array) wp_debug_backtrace_summary( null, 0, false ) ), $reader )
					? 'SELECT ysmcp03_no_such_column FROM ' . $t_p . $table : $q;
			};
			$arm   = static function ( $pre, $a, $url ) use ( &$on, $t_writes ) {
				$on = $on || $t_writes( (array) $a, (string) $url );
				return $pre;
			};
			add_filter( 'query', $break );
			add_filter( 'pre_http_request', $arm, 5, 3 );
			$was = $wpdb->suppress_errors( true );
			try {
				return $fn();
			} finally {
				$wpdb->suppress_errors( $was );
				remove_filter( 'query', $break );
				remove_filter( 'pre_http_request', $arm, 5 );
			}
		};
		$t_try(
			'[6] 寫入之後讀不到訂單（資料庫回錯誤）：改狀態、加備註、設追蹤號都回結果待確認，寫出下一步，不說沒有改到',
			static function () use ( $t_blind, $t_order, $t_err, $t_dump, $t_has, $t_json ) {
				$id  = $t_order( 'C' . wp_rand( 1000, 9999 ), [] );
				$bad = [];
				foreach (
					[
						'追蹤號' => static fn() => YSCartOrderTools::update_tracking( [ 'order_id' => $id, 'tracking_number' => 'YSMCP03148U', 'carrier' => 'ysmcp03' ] ),
						'備註'   => static fn() => YSCartOrderTools::add_note( [ 'order_id' => $id, 'note' => 'ysmcp03-148 讀不到' ] ),
						'狀態'   => static fn() => YSCartOrderTools::update_status( [ 'order_id' => $id, 'status' => 'awaiting_ship', 'expected_status' => 'processing' ] ),
					] as $k => $fn
				) {
					$r = $t_blind( $fn, 'YSCartOrderTools::fresh', 'ys_ec_orders' );
					if ( 'ys_mcp_yscart_uncertain' !== $t_err( $r ) || ! $t_has( $t_dump( $r ), [ '已經送出', '讀不到這張訂單', 'yscart-order-get（order_id=' . $id . '）' ] ) ) {
						$bad[ $k ] = $t_dump( $r );
					}
				}
				return [] === $bad ? true : $t_json( $bad );
			}
		);

		/* ───── 7 結果待確認時清哪些快取（經 YSToolCaller） ───── */
		$t_new = static function ( string $name, string $status ) use ( $wpdb, $t_p, $t_tag, &$t_goods ): int {
			$r  = YSCartProductTools::create( [ 'title' => $t_tag . ' ' . $name, 'type' => 'simple', 'price' => 100, 'stock_qty' => 5 ] );
			$id = is_array( $r ) ? (int) ( $r['product_id'] ?? ( $r['id'] ?? 0 ) ) : 0;
			if ( $id <= 0 ) {
				throw new \RuntimeException( '建測試商品失敗：' . ( is_wp_error( $r ) ? $r->get_error_message() : '' ) );
			}
			$t_goods[] = $id;
			if ( 'draft' !== $status ) {
				$wpdb->update( $t_p . 'ys_ec_products', [ 'status' => $status ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 自己剛建的測試商品
				YSCartProductTools::fresh_product( $id );
			}
			return $id;
		};
		$t_pub    = $t_new( '上架', 'publish' );
		$t_hidden = $t_new( '隱藏', 'hidden' );
		$t_draft  = $t_new( '草稿', 'draft' );
		$t_made   = YSAgentRepository::create( [ 'name' => $t_tag . '-agent', 'user_id' => $t_admin ], $t_admin );
		if ( is_wp_error( $t_made ) ) {
			throw new \RuntimeException( '建立測試代理失敗：' . $t_made->get_error_message() );
		}
		$t_agent = (int) $t_made[0];
		YSGrantRepository::replace(
			$t_agent,
			array_fill_keys( array_map( static fn( string $s ): string => 'ys-mcp/yscart-' . $s, [ 'order-note-add', 'product-update', 'product-status-update', 'product-duplicate', 'products-import', 'settings-update' ] ), 'auto' )
		);
		YSRequestContext::set( YSAgentRepository::find( $t_agent ), '127.0.0.1' );
		$t_call = static function ( string $tool, array $args ) use ( &$t_agent, &$t_caps, $wpdb ): array {
			$ability = 'ys-mcp/yscart-' . $tool;
			$t_caps  = [];
			$r       = YSToolCaller::call( 1, [ 'name' => YSAbilityPolicy::tool_name( $ability ), 'arguments' => $args ] );
			$res     = is_array( $r['result'] ?? null ) ? $r['result'] : [];
			$text    = (string) ( $res['content'][0]['text'] ?? ( $r['error']['message'] ?? '' ) );
			return [
				'error'    => ! empty( $res['isError'] ) || isset( $r['error'] ),
				'text'     => $text,
				'data'     => is_array( $res['structuredContent'] ?? null ) ? $res['structuredContent'] : [],
				'approval' => 1 === preg_match( '/核准單 #(\d+)/u', $text, $m ) ? (int) $m[1] : 0,
				'audit'    => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT message FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d AND ability = %s ORDER BY id DESC LIMIT 1', $t_agent, $ability ) ), // phpcs:ignore WordPress.DB
				'cap'      => $t_caps[0] ?? null,
			];
		};
		// 送出（要核准的先核准）；中斷只發生在真的寫入的那一次。
		$t_cut = static function ( string $mode, string $tool, array $args, int $max = 99 ) use ( $t_call, $t_under, $t_admin ): array {
			[ $r, $n ] = $t_under( $mode, static fn() => $t_call( $tool, $args ), '', 0, $max );
			if ( 0 === $n && $r['approval'] > 0 ) {
				YSApprovalRepository::approve( $r['approval'], $t_admin, 24 );
				[ $r, $n ] = $t_under( $mode, static fn() => $t_call( $tool, $args + [ '_ys_approval_id' => $r['approval'] ] ), '', 0, $max );
			}
			return $r + [ 'hits' => $n ];
		};
		$t_unsure = static fn( array $r ): bool => $r['error'] && 1 === $r['hits'] && ( false !== mb_strpos( $r['text'], '已經送到 YS CART 後台' ) || false !== mb_strpos( $r['text'], 'HTTP 504' ) );
		$t_none   = static fn( array $r ): bool => null === $r['cap'] && false === mb_strpos( $r['audit'], '已清快取' );
		$t_site   = static fn( array $r, string $why ): bool => is_array( $r['cap'] ) && true === $r['cap']['site'] && false !== mb_strpos( $r['audit'], $why );
		// 顯示這個商品的網址，拿掉查詢字串（中文名稱的商品連到商店頁加 ?product=，清的是商店頁那一頁與友善網址）。
		$t_urls = static fn( int $id ): array => array_values( array_unique( array_filter( array_map( static fn( string $u ) => YSCachePurger::own_url( (string) strtok( $u, '?' ) ), YSCartPageCache::product_urls( YSCartProductTools::fresh_product( $id ) ) ) ) ) );
		$t_try(
			'[7] 訂單備註：公開頁面看不到，不清',
			static function () use ( $t_cut, $t_on, $t_unsure, $t_none, $t_json ) {
				$r = $t_cut( 'lost', 'order-note-add', [ 'order_id' => $t_on, 'note' => 'ysmcp03-148 快取' ] );
				return $t_unsure( $r ) && $t_none( $r ) ? true : $t_json( $r );
			}
		);
		$t_try(
			'[7] 改商品名稱：草稿不清；上架的清整站（原因寫 YS CART 商品）；隱藏的只清自己的頁',
			static function () use ( $t_cut, $t_draft, $t_pub, $t_hidden, $t_unsure, $t_none, $t_site, $t_urls, $t_tag, $t_json ) {
				$go = static fn( int $id ): array => $t_cut( 'lost', 'product-update', [ 'product_id' => $id, 'expected_hash' => YSCartEnv::product_hash( YSCartProductTools::fresh_product( $id ) ), 'title' => $t_tag . ' 新名稱' ] );
				$d  = $go( $t_draft );
				$p  = $go( $t_pub );
				$h  = $go( $t_hidden );
				$u  = $t_urls( $t_hidden );
				return $t_unsure( $d ) && $t_none( $d ) && $t_unsure( $p ) && $t_site( $p, 'YS CART 商品' ) && $t_unsure( $h ) && is_array( $h['cap'] ) && false === $h['cap']['site'] && [] !== $u && [] === array_diff( $u, $h['cap']['urls'] ) ? true : $t_json( [ $d, $p, $h, $u ] );
			}
		);
		$t_try(
			'[7] unsure()：隱藏的商品改網址代稱，之前的網址已經查不到＝清整站；頁籤只清商品自己的頁；草稿都不清',
			static function () use ( &$t_caps, $t_draft, $t_pub, $t_hidden, $t_urls, $t_json ) {
				$go = static function ( string $tool, array $args ) use ( &$t_caps ) {
					$t_caps = [];
					YSCachePurger::begin( 'global' );
					$known = YSCartPageCache::unsure( 'ys-mcp/yscart-' . $tool, $args );
					YSCachePurger::end( true );
					return [ $known, $t_caps[0] ?? null ];
				};
				$slug = $go( 'product-update', [ 'product_id' => $t_hidden, 'slug' => 'ysmcp03-148-new' ] );
				$tabs = $go( 'product-tabs-update', [ 'product_id' => $t_pub ] );
				$none = [ $go( 'product-update', [ 'product_id' => $t_draft, 'slug' => 'ysmcp03-148-x' ] ), $go( 'product-tabs-update', [ 'product_id' => $t_draft ] ), $go( 'promotion-create', [ 'kind' => 'coupon' ] ) ];
				return true === $slug[0] && is_array( $slug[1] ) && $slug[1]['site'] && true === $tabs[0] && is_array( $tabs[1] ) && ! $tabs[1]['site'] && [] === array_diff( $t_urls( $t_pub ), $tabs[1]['urls'] )
					&& [ [ true, null ], [ true, null ], [ true, null ] ] === $none ? true : $t_json( [ $slug, $tabs, $none ] );
			}
		);
		$t_try(
			'[6] 寫入之後讀不到商品（資料庫回錯誤）：丟垃圾桶、還原、永久刪除都回結果待確認，不說沒有改到、也不說已經刪掉',
			static function () use ( $t_blind, $t_new, $t_err, $t_dump, $t_has, $t_json ) {
				$id  = $t_new( '讀不到', 'draft' );
				$bad = [];
				foreach (
					[
						'丟垃圾桶' => static fn() => YSCartProductTools::trash( [ 'product_id' => $id ] ),
						'還原'     => static fn() => YSCartProductTools::restore( [ 'product_id' => $id ] ),
						'再丟一次' => static fn() => YSCartProductTools::trash( [ 'product_id' => $id ] ),
						'永久刪除' => static fn() => YSCartProductTools::delete( [ 'product_id' => $id ] ),
					] as $k => $fn
				) {
					$r = $t_blind( $fn, 'YSCartProductTools::reread', 'ys_ec_products' );
					if ( 'ys_mcp_yscart_uncertain' !== $t_err( $r ) || ! $t_has( $t_dump( $r ), [ '已經送出', '資料庫沒有正常回覆', 'yscart-product-get（product_id=' . $id . '）' ] ) ) {
						$bad[ $k ] = $t_dump( $r );
					}
				}
				return [] === $bad ? true : $t_json( $bad );
			}
		);
		$t_try(
			'[6] 庫存加減好、只是讀不到現在的數量：回成功，數量是 null、寫明不要再送；資料表只加了一次。YS CART 說沒有更新、又讀不到＝結果待確認',
			static function () use ( $t_blind, $t_draft, $t_err, $t_dump, $t_has, $wpdb, $t_p ) {
				$qty  = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT stock_qty FROM {$t_p}ys_ec_products WHERE id = %d", $t_draft ) ); // phpcs:ignore WordPress.DB
				$add  = static function ( int $n, bool $blind ) use ( $t_blind, $t_draft ) {
					YSCartProductTools::fresh_product( $t_draft );
					$fn = static fn() => YSCartProductTools::update_stock( [ 'product_id' => $t_draft, 'mode' => 'adjust', 'delta' => $n ] );
					return $blind ? $t_blind( $fn, 'YSCartProductTools::fresh_product', 'ys_ec_products', true ) : $fn();
				};
				$was  = $qty();
				$a    = $add( 1, true );
				$one  = $qty();
				$b    = $add( -1, false );
				$end  = $qty();
				$stop = static fn( $q ) => is_string( $q ) && 1 === preg_match( '/^\s*UPDATE `?' . preg_quote( $t_p . 'ys_ec_products', '/' ) . '`?\s/', $q ) ? 'UPDATE ' . $t_p . 'ys_ec_products SET ysmcp03_no_such_column = 1 WHERE id = 0' : $q;
				add_filter( 'query', $stop );
				try {
					$c = $add( 1, true );
				} finally {
					remove_filter( 'query', $stop );
				}
				return is_array( $a ) && true === $a['changed'] && null === $a['stock_qty'] && 1 === count( (array) ( $a['warnings'] ?? [] ) ) && $t_has( $a['warnings'][0], [ '不要再送一次' ] ) && $was + 1 === $one
					&& is_array( $b ) && $was === $b['stock_qty'] && ! isset( $b['warnings'] ) && $was === $end
					&& 'ys_mcp_yscart_uncertain' === $t_err( $c ) && $t_has( $t_dump( $c ), [ 'yscart-product-get（product_id=' . $t_draft . '）' ] ) && $was === $qty() ? true : $t_dump( $a ) . '｜' . $was . '→' . $one . '｜' . $t_dump( $b ) . '｜' . $end . '｜' . $t_dump( $c ) . '｜' . $qty();
			}
		);
		$t_try(
			'[7] 上架的商品改成草稿、結果待確認：看不出改成了沒有，清整站',
			static function () use ( $t_cut, $t_pub, $t_unsure, $t_site, $t_json ) {
				$r = $t_cut( '504', 'product-status-update', [ 'product_id' => $t_pub, 'status' => 'draft' ] );
				return $t_unsure( $r ) && $t_site( $r, '結果待確認的寫入' ) ? true : $t_json( $r );
			}
		);
		$t_try(
			'[7] 複製商品（按下連結後逾時）：結果待確認、說先找有沒有剛建立的；複製出來的是草稿，不清',
			static function () use ( $t_cut, $t_pub, $t_unsure, $t_none, $t_json ) {
				$r = $t_cut( 'lost', 'product-duplicate', [ 'product_id' => $t_pub ] );
				return $t_unsure( $r ) && false !== mb_strpos( $r['text'], '先用對應的列表工具找有沒有剛建立的那一筆' ) && $t_none( $r ) ? true : $t_json( $r );
			}
		);
		$t_try(
			'[7] 批次上架：新增的那一列逾時＝uncertain、說去哪裡找，不清；同一批另一列照常建立；修改上架商品逾時＝清整站',
			static function () use ( $t_cut, $t_pub, $t_none, $t_site, $t_tag, $t_json, &$t_goods, $wpdb, $t_p ) {
				$sku = 'YSMCP03148-' . wp_rand( 1000, 9999 );
				$wpdb->update( $t_p . 'ys_ec_products', [ 'sku' => $sku . '-P' ], [ 'id' => $t_pub ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 自己剛建的測試商品
				$p   = YSCartProductTools::fresh_product( $t_pub );
				$new = $t_cut( 'lost', 'products-import', [ 'rows' => [ [ 'sku' => $sku . '-1', 'title' => $t_tag . ' 批次一' ], [ 'sku' => $sku . '-2', 'title' => $t_tag . ' 批次二' ] ] ], 1 );
				$row = array_column( (array) ( $new['data']['results'] ?? [] ), null, 'index' );
				$t_goods[] = (int) ( $row[2]['product_id'] ?? 0 );
				$old = $t_cut( 'lost', 'products-import', [ 'match_by' => 'sku', 'on_existing' => 'update', 'rows' => [ [ 'sku' => $sku . '-P', 'title' => $t_tag . ' 批次改名', 'expected_hash' => YSCartEnv::product_hash( $p ) ] ] ] );
				return ! $new['error'] && 'uncertain' === ( $row[1]['result'] ?? '' ) && false !== mb_strpos( (string) ( $row[1]['retry'] ?? '' ), 'yscart-products-list（用 SKU 搜尋）找有沒有剛建立的商品' ) && 'created' === ( $row[2]['result'] ?? '' ) && $t_none( $new )
					&& $old['error'] && false !== mb_strpos( $old['text'], '有 1 列可能已寫入' ) && $t_site( $old, 'YS CART 商品' ) ? true : $t_json( [ $new, $old ] );
			}
		);
		$t_field = 'ys_ec_gift_checkout_card_title';
		$t_get   = static function () use ( $t_field ): ?string {
			$r = YSCartSettingsTools::get( [ 'section' => 'discount_settings' ] );
			$f = is_array( $r ) ? array_column( (array) $r['fields'], null, 'name' ) : [];
			return isset( $f[ $t_field ]['value'] ) && is_scalar( $f[ $t_field ]['value'] ) ? (string) $f[ $t_field ]['value'] : null;
		};
		$t_set = $t_get();
		if ( null === $t_set ) {
			$t_skipped( '[7] 設定', '這個版本的 YS CART 折扣設定沒有贈品卡標題' );
		} else {
			$t_try(
				'[7] 改設定、結果待確認：每一頁都可能受影響，清整站；讀回沒變',
				static function () use ( $t_cut, $t_field, $t_set, $t_get, $t_unsure, $t_site, $t_json ) {
					$r = $t_cut( 'lost', 'settings-update', [ 'section' => 'discount_settings', 'changes' => [ $t_field => 'ysmcp03-148 贈品' ], 'expected' => [ $t_field => $t_set ] ] );
					return $t_unsure( $r ) && $t_site( $r, '結果待確認的寫入' ) && $t_set === $t_get() ? true : $t_json( $r );
				}
			);
			$t_save = static fn( string $to, string $from ) => YSCartSettingsTools::update( [ 'section' => 'discount_settings', 'changes' => [ $t_field => $to ], 'expected' => [ $t_field => $from ] ] );
			$t_try(
				'[7] 改設定被拒、原因只印灰字：回被拒、寫出欄位與原因；真的改得到、讀回一致，再改回原樣',
				static function () use ( $t_under, $t_save, $t_set, $t_get, $t_line, $t_dump, $t_has, $t_field ) {
					[ $r, $n ] = $t_under( 'page', static fn() => $t_save( 'ysmcp03-148 贈品', $t_set ), $t_line( 'warning', '標題太長，這一項沒有套用。' ) );
					$a         = $t_save( 'ysmcp03-148 贈品', $t_set );
					$mid       = $t_get();
					$b         = $t_save( $t_set, (string) $mid );
					return 1 === $n && is_wp_error( $r ) && 'ys_mcp_yscart_write_refused' === $r->get_error_code() && $t_has( $r->get_error_message(), [ '都還是原來的值：' . $t_field, '（YS CART：標題太長，這一項沒有套用。）' ] )
						&& is_array( $a ) && true === $a['readback']['verified'] && ! isset( $a['warnings'] ) && 'ysmcp03-148 贈品' === $mid && is_array( $b ) && $t_set === $t_get() ? true : $n . '｜' . $t_dump( $r ) . '｜' . $t_dump( $a ) . '｜' . $mid . '｜' . $t_dump( $b );
				}
			);
		}

		/* ───── 9 還原描述時草稿不清 ───── */
		$t_try(
			'[9] 描述存好後檢查不過、換回原本的值而回錯誤：草稿不清、也不說清了（不能因為商品目錄的版本換了就清整站）；隱藏的商品（中文名稱）真的清到它的頁',
			static function () use ( $t_run, $t_draft, $t_hidden, $t_urls, $t_p, $t_json, $t_dump ) {
				$swap = static function ( $q ) use ( $t_p ) { // 只在存完讀回的那幾次查詢換成會讀資料的短代碼：跟存檔時被別的外掛改掉一樣。
					if ( ! is_string( $q ) || 1 !== preg_match( '/^\s*SELECT \* FROM `?' . preg_quote( $t_p . 'ys_ec_products', '/' ) . '`? WHERE id = \d+/', $q ) ) {
						return $q;
					}
					$stack = implode( ' ', (array) wp_debug_backtrace_summary( null, 0, false ) );
					return false !== strpos( $stack, 'YSCartWriteTools::recheck_saved' ) && false === strpos( $stack, 'YSCartWriteTools::save' )
						? (string) preg_replace( '/SELECT \*/', "SELECT *, REPLACE( description, 'ysmcp03-148-swap', '[acf field=ysmcp03]' ) AS description", $q, 1 ) : $q;
				};
				$go = static function ( int $id ) use ( $t_run, $swap ): array {
					$p = YSCartProductTools::fresh_product( $id );
					add_filter( 'query', $swap );
					try {
						[ $r, , $cap ] = $t_run( static fn() => YSCartWriteTools::update_content( [ 'product_id' => $id, 'expected_hash' => YSCartEnv::product_hash( $p ), 'description' => '<p>ysmcp03-148-swap</p>' ] ) );
					} finally {
						remove_filter( 'query', $swap );
					}
					$back = is_wp_error( $r ) && 'ys_mcp_data_shortcode' === $r->get_error_code() && (string) $p->description === (string) YSCartProductTools::fresh_product( $id )->description;
					return [ $back, $r, $cap ];
				};
				$d  = $go( $t_draft );
				$h  = $go( $t_hidden );
				$ok = $d[0] && null === $d[2] && false === mb_strpos( $t_dump( $d[1] ), '頁面快取' )
					&& $h[0] && is_array( $h[2] ) && false === $h[2]['site'] && [] !== $t_urls( $t_hidden ) && [] === array_diff( $t_urls( $t_hidden ), $h[2]['urls'] ) && false !== mb_strpos( $t_dump( $h[1] ), '商品頁的頁面快取會一起清掉。' );
				return $ok ? true : $t_json( [ $d[0], $d[2], mb_substr( $t_dump( $d[1] ), 0, 120 ), $h[0], $h[2], mb_substr( $t_dump( $h[1] ), 0, 120 ), $t_urls( $t_hidden ) ] );
			}
		);

		/* ───── 8 每一支寫入工具都有歸類 ───── */
		$t_quiet = [ 'order-status-update', 'order-trash', 'order-note-add', 'order-tracking-update', 'order-customer-update', 'order-delete', 'order-shipment-create', 'order-invoice-issue', 'invoice-refresh', 'customer-birthday-update', 'customer-tier-assign', 'product-create', 'product-duplicate', 'product-restore', 'product-delete', 'products-import', 'products-import-file', 'import-job-cancel', 'promotion-create' ];
		$t_item  = [ 'product-content-update', 'product-price-update', 'product-update', 'product-variants-update', 'product-stock-update', 'product-tabs-update' ];
		$t_whole = [ 'product-status-update', 'product-trash', 'global-tabs-update', 'settings-update', 'custom-shipping-update', 'addon-write', 'category-save', 'category-delete', 'brand-save', 'brand-delete', 'promotion-update', 'promotion-set-active', 'promotion-delete' ];
		$t_try(
			'[8] 每一支 YS CART 寫入工具：結果待確認時不清、清那件商品、清整站，三類各一張表；新工具沒歸類就 FAIL',
			static function () use ( $t_quiet, $t_item, $t_whole, $t_draft, $t_json ) {
				$bad = [];
				$n   = 0;
				foreach ( wp_get_abilities() as $a ) {
					$name = $a->get_name();
					if ( 0 !== strpos( $name, 'ys-mcp/yscart-' ) || YSAbilityPolicy::RISK_READ === YSAbilityPolicy::risk( $a ) ) {
						continue;
					}
					++$n;
					$short = substr( $name, strlen( 'ys-mcp/yscart-' ) );
					$known = in_array( $short, $t_quiet, true ) ? [ true, true ] : ( in_array( $short, $t_item, true ) ? [ false, true ] : ( in_array( $short, $t_whole, true ) ? [ false, false ] : null ) );
					$got   = [ YSCartPageCache::unsure( $name, [] ), YSCartPageCache::unsure( $name, [ 'product_id' => $t_draft ] ) ]; // 沒給商品時認不出來，清整站。
					if ( $known !== $got ) {
						$bad[ $short ] = null === $known ? '沒歸類（先想好這支工具結果待確認時要清哪些頁）' : $got;
					}
				}
				return $n >= 30 && [] === $bad && false === YSCartPageCache::unsure( 'ys-mcp/post-update', [ 'product_id' => $t_draft ] ) ? true : $t_json( [ $n, $bad ] );
			}
		);
		$t_try(
			'[8] end() 的第三個參數：說處理好了就照它標記的清；說不認得、或什麼都沒給＝清整站；途中記到別的東西（例如先上傳的圖片）也照樣問；不是結果待確認就不問',
			static function () use ( &$t_caps, $t_json ) {
				$go = static function ( string $error, ?callable $unsure, bool $mark = false ) use ( &$t_caps ) {
					$t_caps = [];
					YSCachePurger::begin( 'global' );
					if ( $mark ) {
						YSCachePurger::on_url( home_url( '/ysmcp03-148-b/' ) );
					}
					YSCachePurger::end( false, $error, $unsure );
					return $t_caps[0] ?? null;
				};
				$asked = 0;
				$count = static function () use ( &$asked ): bool {
					++$asked;
					return true;
				};
				$one = static function (): bool {
					YSCachePurger::on_url( home_url( '/ysmcp03-148-a/' ) );
					return true;
				};
				$a = $go( 'x_uncertain', $count );
				$b = $go( 'x_uncertain', $one );
				$c = $go( 'x_uncertain', static fn(): bool => false );
				$d = $go( 'x_uncertain', null );
				$n = $asked;
				$e = $go( 'x_uncertain', $count, true );
				$f = $go( 'x_refused', $count );
				$g = $go( 'x_uncertain', $one, true );
				$h = $go( 'x_uncertain', static fn(): bool => false, true );
				$u = is_array( $g ) ? $g['urls'] : [];
				sort( $u );
				return null === $a && 1 === $n && is_array( $b ) && ! $b['site'] && [ home_url( '/ysmcp03-148-a/' ) ] === $b['urls'] && is_array( $c ) && $c['site'] && is_array( $d ) && $d['site']
					&& is_array( $e ) && ! $e['site'] && [ home_url( '/ysmcp03-148-b/' ) ] === $e['urls'] && null === $f && 2 === $asked
					&& is_array( $g ) && ! $g['site'] && [ home_url( '/ysmcp03-148-a/' ), home_url( '/ysmcp03-148-b/' ) ] === $u && is_array( $h ) && $h['site'] ? true : $t_json( [ $a, $b, $c, $d, $e, $f, $g, $h, $asked ] );
			}
		);

		/* ───── 10 品牌 ───── */
		$t_brand = static function ( string $name ) use ( $wpdb, $t_p, $t_tag, &$t_brands, $t_dump ): int {
			$r  = YSCartRecordTools::save_brand( [ 'fields' => [ 'brand_name' => $t_tag . ' ' . $name ] ] );
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t_p}ys_ec_brands WHERE name = %s", $t_tag . ' ' . $name ) ); // phpcs:ignore WordPress.DB
			if ( $id <= 0 ) {
				throw new \RuntimeException( '建測試品牌失敗：' . $t_dump( $r ) );
			}
			$t_brands[] = $id;
			return $id;
		};
		$t_b1    = $t_brand( '品牌一' );
		$t_b2    = $t_brand( '品牌二' );
		$t_name  = static fn( int $id ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$t_p}ys_ec_brands WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
		$t_brand_save = static function ( int $id, string $to ) use ( $t_name ) {
			return YSCartRecordTools::save_brand( [ 'id' => $id, 'fields' => [ 'brand_name' => $to ], 'expected' => [ 'brand_name' => $t_name( $id ) ] ] );
		};
		$t_try(
			'[10] 品牌名稱改成空白：回被拒、帶 YS CART 自己的原因，名稱沒變；改名：讀回一致、沒有 warnings',
			static function () use ( $t_b1, $t_brand_save, $t_name, $t_tag, $t_dump, $t_has ) {
				$a = $t_brand_save( $t_b1, '' );
				$k = $t_name( $t_b1 );
				$b = $t_brand_save( $t_b1, $t_tag . ' 品牌一改' );
				return is_wp_error( $a ) && 'ys_mcp_yscart_write_refused' === $a->get_error_code() && $t_has( $a->get_error_message(), [ '名稱' ] ) && $t_tag . ' 品牌一' === $k
					&& is_array( $b ) && true === ( $b['readback']['verified'] ?? null ) && ! isset( $b['warnings'] ) && $t_tag . ' 品牌一改' === $t_name( $t_b1 ) ? true : $t_dump( $a ) . '｜' . $k . '｜' . $t_dump( $b );
			}
		);
		$t_try(
			'[10] 刪兩個品牌、第二個斷線：回連不到後台，寫出已經刪除或停用的那一個，並且清整站',
			static function () use ( $t_run, $t_under, $t_b1, $t_b2, $t_dump, $t_has, $t_json ) {
				$hits = 0;
				[ $r, $last, $cap ] = $t_run(
					static function () use ( $t_under, $t_b1, $t_b2, &$hits ) {
						[ $out, $hits ] = $t_under( 'never', static fn() => YSCartRecordTools::delete_brand( [ 'ids' => [ $t_b1, $t_b2 ] ] ), '', 1 );
						return $out;
					}
				);
				return 1 === $hits && is_wp_error( $r ) && 'ys_mcp_yscart_loopback_failed' === $r->get_error_code() && $t_has( $r->get_error_message(), [ '已經刪除或停用的：#' . $t_b1 . '。' ] )
					&& is_array( $cap ) && $cap['site'] && $t_has( (string) ( $last['reason'] ?? '' ), [ 'YS CART 品牌' ] ) ? true : $hits . '｜' . $t_dump( $r ) . '｜' . $t_json( [ $cap, $last ] );
			}
		);
		$t_try(
			'[10] 刪除後讀不到資料表：不當成已經刪掉，回結果待確認',
			static function () use ( $t_blind, $t_b2, $t_dump, $t_has ) {
				$r = $t_blind( static fn() => YSCartRecordTools::delete_brand( [ 'ids' => [ $t_b2 ] ] ), 'YSCartRecordTools::row', 'ys_ec_brands' );
				return is_wp_error( $r ) && 'ys_mcp_yscart_uncertain' === $r->get_error_code() && $t_has( $r->get_error_message(), [ '讀不到、還沒確認的：#' . $t_b2 . '。', '資料庫沒有正常回覆' ] ) ? true : $t_dump( $r );
			}
		);
		$t_try(
			'[10] 刪兩個、第二個被 YS CART 擋下（紅字）：寫出哪個已經刪除或停用、哪個沒有，原因只帶沒刪的那個；清整站。本來就停用的再刪、頁面上有紅字：不說已經處理好',
			static function () use ( $t_run, $t_under, $t_brand, $t_line, $t_dump, $t_has, $t_json ) {
				$x    = $t_brand( '品牌三' );
				$y    = $t_brand( '品牌四' );
				$hits = 0;
				[ $r, , $cap ] = $t_run(
					static function () use ( $t_under, $t_line, $x, $y, &$hits ) {
						[ $out, $hits ] = $t_under( 'page', static fn() => YSCartRecordTools::delete_brand( [ 'ids' => [ $x, $y ] ] ), $t_line( 'danger', '這個品牌還有商品在用' ), 1 );
						return $out;
					}
				);
				[ $z, $n ] = $t_under( 'page', static fn() => YSCartRecordTools::delete_brand( [ 'ids' => [ $x ] ] ), $t_line( 'danger', '刪除失敗。' ) );
				return 1 === $hits && is_wp_error( $r ) && 'ys_mcp_yscart_write_refused' === $r->get_error_code() && $t_has( $r->get_error_message(), [ '#' . $y . ' 這個品牌還有商品在用。已經刪除或停用的：#' . $x . '。沒有刪除的：#' . $y . '。' ] ) && is_array( $cap ) && $cap['site']
					&& 1 === $n && is_wp_error( $z ) && 'ys_mcp_yscart_write_refused' === $z->get_error_code() && $t_has( $z->get_error_message(), [ '刪除失敗。沒有刪除的：#' . $x . '。' ] ) ? true : $hits . '｜' . $t_dump( $r ) . '｜' . $t_json( $cap ) . '｜' . $n . '｜' . $t_dump( $z );
			}
		);

		$t_try(
			'[10] 品牌真的刪了、頁面上另有紅字：回成功，那句話放進 warnings 與 notices，不能不見；沒有紅字就沒有這兩項',
			static function () use ( $t_brand, $t_under, $t_line, $t_n, $t_dump, $t_has ) {
				$x         = $t_brand( '品牌五' );
				$y         = $t_brand( '品牌六' );
				[ $a, $n ] = $t_under( 'said', static fn() => YSCartRecordTools::delete_brand( [ 'ids' => [ $x ] ] ), $t_line( 'danger', '品牌已停用，但通知信沒有寄出' ) );
				$b         = YSCartRecordTools::delete_brand( [ 'ids' => [ $y ] ] );
				return 1 === $n && is_array( $a ) && 0 === strpos( (string) ( $a['result'][ $x ] ?? '' ), 'deactivated' ) && [ $t_n( 'danger', '品牌已停用，但通知信沒有寄出' ) ] === ( $a['notices'] ?? null )
					&& 1 === count( (array) ( $a['warnings'] ?? [] ) ) && $t_has( $a['warnings'][0], [ '頁面上有錯誤訊息：品牌已停用，但通知信沒有寄出。這次的每一筆都已經讀回確認' ] )
					&& is_array( $b ) && 0 === strpos( (string) ( $b['result'][ $y ] ?? '' ), 'deactivated' ) && ! isset( $b['notices'] ) && ! isset( $b['warnings'] ) ? true : $n . '｜' . $t_dump( $a ) . '｜' . $t_dump( $b );
			}
		);
		$t_try(
			'[10] 優惠券真的啟用了、頁面上另有紅字：回成功，那句話放進 warnings；真的沒有啟用、頁面上有紅字：回被拒；最後停用',
			static function () use ( $t_under, $t_line, $t_dump, $t_has, &$t_coupons, $wpdb, $t_p ) {
				$made = YSCartRecordTools::create( [ 'kind' => 'coupon', 'fields' => [ 'code' => 'YSMCP03148' . wp_rand( 1000, 9999 ), 'discount_type' => 'fixed', 'discount_value' => '1' ] ] );
				$id   = is_array( $made ) ? (int) ( $made['id'] ?? 0 ) : 0;
				if ( $id <= 0 ) {
					return '建立測試優惠券失敗：' . $t_dump( $made );
				}
				$t_coupons[] = $id;
				$on          = static fn(): bool => '1' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT is_active FROM {$t_p}ys_ec_coupons WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
				$set         = static fn( bool $to ): callable => static fn() => YSCartRecordTools::set_active( [ 'kind' => 'coupon', 'ids' => [ $id ], 'active' => $to ] );
				$red         = $t_line( 'danger', '優惠券已啟用，但通知信沒有寄出。' );
				[ $a, $n ]   = $t_under( 'page', $set( true ), $red );
				$was         = $on();
				[ $b, $m ]   = $t_under( 'said', $set( true ), $red );
				$now         = $on();
				$c           = $set( false )();
				return 1 === $n && is_wp_error( $a ) && 'ys_mcp_yscart_write_refused' === $a->get_error_code() && $t_has( $a->get_error_message(), [ '沒有啟用的：#' . $id . '。' ] ) && ! $was
					&& 1 === $m && is_array( $b ) && true === $b['active'] && $now && 1 === count( (array) ( $b['warnings'] ?? [] ) ) && $t_has( $b['warnings'][0], [ '優惠券已啟用，但通知信沒有寄出。這次的每一筆都已經讀回確認' ] )
					&& is_array( $c ) && false === $c['active'] && ! isset( $c['warnings'] ) && ! $on() ? true : $n . '｜' . $t_dump( $a ) . '｜' . (int) $was . '｜' . $m . '｜' . $t_dump( $b ) . '｜' . (int) $now . '｜' . $t_dump( $c );
			}
		);
		$t_try(
			'[10] 新增品牌、同一頁說已儲存又有紅字：頁面上有這次的 ID＝已建立，warnings 說沒有逐欄比對、要讀一次；沒有 ID＝結果待確認，附上可能的那一筆，不說導到別的頁面',
			static function () use ( $t_under, $t_mark, $t_line, $t_tag, $t_dump, $t_has, &$t_brands, $wpdb, $t_p ) {
				$go = static function ( string $name, bool $with ) use ( $t_under, $t_mark, $t_line, $t_tag, &$t_brands, $wpdb, $t_p ): array {
					$page      = static fn(): string => $t_mark( 'success', '品牌已儲存。' ) . $t_line( 'danger', '圖片沒有存到' )
						. ( $with ? '<form id="' . YSCartRecordTools::KINDS['brand']['form'] . '" method="post"><input type="hidden" name="brand_id" value="' . (int) $wpdb->get_var( "SELECT MAX(id) FROM {$t_p}ys_ec_brands" ) . '"></form>' : '' ); // phpcs:ignore WordPress.DB
					[ $r, $n ] = $t_under( 'said', static fn() => YSCartRecordTools::save_brand( [ 'fields' => [ 'brand_name' => $t_tag . ' ' . $name ] ] ), $page );
					$id        = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t_p}ys_ec_brands WHERE name = %s", $t_tag . ' ' . $name ) ); // phpcs:ignore WordPress.DB
					$t_brands[] = $id;
					return [ $r, $n, $id ];
				};
				[ $a, $n, $x ] = $go( '品牌七', true );
				[ $b, $m, $y ] = $go( '品牌八', false );
				return 1 === $n && $x > 0 && is_array( $a ) && true === $a['created'] && $x === $a['id'] && 1 === count( (array) ( $a['warnings'] ?? [] ) ) && $t_has( $a['warnings'][0], [ '頁面上有錯誤訊息：圖片沒有存到。品牌 #' . $x . ' 已經建立，但沒有逐欄比對' ] )
					&& 1 === $m && $y > 0 && is_wp_error( $b ) && 'ys_mcp_yscart_uncertain' === $b->get_error_code() && $t_has( $b->get_error_message(), [ '送出後的頁面上有錯誤訊息（YS CART：圖片沒有存到）', '#' . $y . '「' . $t_tag . ' 品牌八」' ] ) ? true : $n . '｜' . $x . '｜' . $t_dump( $a ) . '｜' . $m . '｜' . $y . '｜' . $t_dump( $b );
			}
		);
		$t_try(
			'[10] 要改的欄位在重開的表單上找不到、比不出來：YS CART 說存好了也只能回 verified＝false，readback.unread 與 warnings 寫出是哪一欄（品牌只新增一列規則；設定頁少了那一欄）',
			static function () use ( $t_b1, $t_under, $t_mark, $t_dump, $t_has ) {
				$page = static function ( string $id, string $first, string $then ) use ( $t_mark ): callable { // 送出之前是 $first，送出之後是 $then。
					$sent = false;
					return static function ( array $a ) use ( &$sent, $id, $first, $then, $t_mark ): string {
						$post = 'POST' === strtoupper( (string) ( $a['method'] ?? 'GET' ) );
						$sent = $sent || $post;
						return '<form id="' . $id . '" method="post" action="' . esc_url( admin_url( 'admin.php?page=ysmcp03-148' ) ) . '">' . ( $sent ? $then : $first ) . '</form>' . ( $post ? $t_mark( 'success', '已儲存。' ) : '' );
					};
				};
				$row   = 'rows[new1][min]';
				$brand = '<input type="text" name="brand_name" value="甲"><template><input type="text" name="rows[__INDEX__][min]"></template>';
				$field = 'ys_ec_gift_checkout_card_title';
				[ $a ] = $t_under( 'form', static fn() => YSCartRecordTools::save_brand( [ 'id' => $t_b1, 'fields' => [ $row => '5' ] ] ), $page( YSCartRecordTools::KINDS['brand']['form'], $brand, $brand ) );
				[ $b ] = $t_under(
					'form',
					static fn() => YSCartSettingsTools::update( [ 'section' => 'discount_settings', 'changes' => [ $field => '乙' ], 'expected' => [ $field => '甲' ] ] ),
					$page( 'ys-ec-discount-settings-form', '<input type="text" name="' . $field . '" value="甲">', '<input type="text" name="price_rounding" value="x">' )
				);
				$bad   = [];
				foreach ( [ $row => $a, $field => $b ] as $name => $r ) {
					if ( ! is_array( $r ) || true !== $r['updated'] || false !== $r['readback']['verified'] || [ $name ] !== ( $r['readback']['unread'] ?? null ) || 1 !== count( (array) ( $r['warnings'] ?? [] ) ) || ! $t_has( $r['warnings'][0], [ '這些欄位讀回沒辦法比對', '：' . $name . '。' ] ) ) {
						$bad[] = $name . '：' . $t_dump( $r );
					}
				}
				return [] === $bad ? true : implode( '｜', $bad );
			}
		);

		/* ───── 12 規格沒有給價格（真的後台） ───── */
		$t_try(
			'[12] 新增規格沒給價格（或空白）用商品的價格、寫明 0 才是 0（資料表讀回）；商品也沒有價格、特價比商品的價格高、把既有規格的價格改成空白＝不送出；三種預覽都寫出實際會存的價格',
			static function () use ( $t_tag, $t_err, $t_dump, $t_has, $t_json, &$t_goods, $wpdb, $t_p ) {
				$say   = static fn( int $n ): string => YSCartProductTools::money_form_value( $n, YSCartEnv::money_decimals() ); // 台幣 120、美元 120.00。
				$row   = static fn( string $name, array $more ): array => $more + [ 'title' => $t_tag . ' ' . $name, 'type' => 'variable', 'attributes' => [ [ 'name' => '顏色', 'values' => [ '紅', '藍', '綠' ] ] ], 'variants' => [ [ 'attributes' => [ '顏色' => '紅' ] ], [ 'attributes' => [ '顏色' => '藍' ], 'price' => 0 ], [ 'attributes' => [ '顏色' => '綠' ], 'price' => '' ] ] ];
				$is    = static function ( int $id ) use ( $wpdb, $t_p ): array {
					$out = [];
					foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT attributes, price FROM {$t_p}ys_ec_product_variants WHERE product_id = %d AND is_active = 1 ORDER BY id", $id ) ) as $v ) { // phpcs:ignore WordPress.DB
						$out[ implode( '', (array) json_decode( (string) $v->attributes, true ) ) ] = (string) $v->price;
					}
					return $out;
				};
				$none  = [
					YSCartProductTools::create( $row( '規格甲', [] ) ),
					YSCartProductTools::create( $row( '規格乙', [ 'price' => 0 ] ) ),
					YSCartProductTools::create( $row( '規格戊', [ 'price' => 120, 'variants' => [ [ 'attributes' => [ '顏色' => '紅' ], 'sale_price' => 150 ] ] ] ) ),
				];
				$kept  = 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_p}ys_ec_products WHERE title LIKE %s", $wpdb->esc_like( $t_tag . ' 規格' ) . '%' ) ); // phpcs:ignore WordPress.DB
				$made  = YSCartProductTools::create( $row( '規格丙', [ 'price' => 120 ] ) );
				$id    = is_array( $made ) ? (int) ( $made['product_id'] ?? ( $made['id'] ?? 0 ) ) : 0;
				if ( $id <= 0 ) {
					return '建立測試商品失敗：' . $t_dump( $made );
				}
				$t_goods[] = $id;
				$first     = $is( $id );
				$ask       = static fn( array $more ): array => $more + [ 'product_id' => $id, 'expected_hash' => YSCartEnv::product_hash( YSCartProductTools::fresh_product( $id ) ) ];
				$add       = [ 'add' => [ [ 'attributes' => [ '顏色' => '黃' ] ], [ 'attributes' => [ '顏色' => '白' ], 'price' => 90 ] ] ];
				$red       = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(id) FROM {$t_p}ys_ec_product_variants WHERE product_id = %d", $id ) ); // phpcs:ignore WordPress.DB
				$blank     = YSCartProductTools::update_variants( $ask( [ 'update' => [ [ 'variant_id' => $red, 'price' => '' ] ] ] ) );
				$still     = $is( $id );
				$see       = $t_json( YSCartProductTools::preview_variants( $ask( $add ) ) );
				$rows      = $t_json(
					YSCartImportTools::preview(
						[
							'match_by'    => 'id',
							'on_existing' => 'update',
							'rows'        => [ $row( '規格丁', [ 'price' => 130, 'sku' => $t_tag . '-v4' ] ), $ask( [ 'variant_changes' => $add ] ) ],
						]
					)
				);
				$done      = YSCartProductTools::update_variants( $ask( $add ) );
				$bad       = array_keys(
					array_filter(
						[
							'沒有價格'   => array_fill( 0, 3, 'ys_mcp_yscart_price_required' ) !== array_map( $t_err, $none ) || ! $kept || ! $t_has( $t_dump( $none[0] ), [ '規格「顏色：紅」沒有給 price', '0 元' ] ) || ! $t_has( $t_dump( $none[2] ), [ '特價 150 比商品的價格 ' . $say( 120 ) . ' 高' ] ),
							'新增'       => [ '紅' => '120.00', '藍' => '0.00', '綠' => '120.00' ] !== $first,
							'清空'       => 'ys_mcp_yscart_price_required' !== $t_err( $blank ) || $first !== $still,
							'預覽'       => ! $t_has( $see, [ '顏色：黃：價格同商品 ' . $say( 120 ) . '、', '顏色：白：價格 ' . $say( 90 ) . '、' ] ),
							'批次預覽'   => ! $t_has( $rows, [ '顏色=紅（價格同商品 ' . $say( 130 ) . '、', '顏色=藍（價格 0、', '顏色=綠（價格同商品 ' . $say( 130 ) . '、', '顏色=黃（價格同商品 ' . $say( 120 ) . '、', '顏色=白（價格 ' . $say( 90 ) . '、' ] ),
							'加規格'     => ! is_array( $done ) || $first + [ '黃' => '120.00', '白' => '90.00' ] !== $is( $id ),
						]
					)
				);
				return [] === $bad ? true : $t_json( [ $bad, array_map( $t_dump, $none ), $first, $t_dump( $blank ), $still, $see, $rows, $t_dump( $done ), $is( $id ) ] );
			}
		);

		/* ───── 11 設定只存了一部分（真的後台） ───── */
		$t_shop_get = static function (): array {
			$r = YSCartSettingsTools::get( [ 'section' => 'store_general' ] );
			return is_array( $r ) ? array_column( (array) $r['fields'], 'value', 'name' ) : [];
		};
		$t_was      = $t_shop_get();
		if ( ! isset( $t_was['shop_tax_id'], $t_was['shop_phone'] ) ) {
			$t_skipped( '[11] 設定只存了一部分', '這個版本的 YS CART 基本設定沒有統一編號與電話' );
		} else {
			$t_try(
				'[11] 統一編號不合規則、電話照存：回 updated、verified＝false，warnings 寫出沒改到的欄位與 YS CART 的原因；只送統一編號：回被拒，帶原因與欄位；最後改回原樣。1.5.0 起頁面寫了格式的，送出之前就擋',
				static function () use ( $t_shop_get, $t_was, $t_dump, $t_has, $t_json ) {
					$early = YSCartSettingsTools::validate_update( [ 'section' => 'store_general', 'changes' => [ 'shop_tax_id' => '1234567' ], 'expected' => [ 'shop_tax_id' => $t_was['shop_tax_id'] ] ] );
					$blind = static fn( $res ) => is_array( $res ) && isset( $res['body'] ) ? [ 'body' => str_replace( ' pattern="\d{8}"', '', (string) $res['body'] ) ] + $res : $res; // 拿掉頁面上的格式，才走得到 YS CART 自己擋。
					add_filter( 'http_response', $blind );
					$t_shop_get();
					$tel  = '02-0000-' . wp_rand( 1000, 9999 );
					$save = static fn( array $changes, array $from ) => YSCartSettingsTools::update( [ 'section' => 'store_general', 'changes' => $changes, 'expected' => array_intersect_key( $from, $changes ) ] );
					$a    = $save( [ 'shop_tax_id' => '1234567', 'shop_phone' => $tel ], $t_was );
					$mid  = $t_shop_get();
					$b    = $save( [ 'shop_tax_id' => '7654321' ], $mid );
					$c    = $save( [ 'shop_phone' => $t_was['shop_phone'] ], $mid );
					remove_filter( 'http_response', $blind );
					$end  = $t_shop_get();
					$why  = '統一編號';
					$ok   = is_wp_error( $early ) && 'ys_mcp_yscart_bad_value' === $early->get_error_code() && $t_has( $early->get_error_message(), [ $why, '格式不對' ] ) && is_array( $a ) && true === $a['updated'] && false === $a['readback']['verified'] && [ 'shop_tax_id' ] === $a['readback']['differs'] && 1 === count( (array) ( $a['warnings'] ?? [] ) )
						&& $t_has( (string) $a['warnings'][0], [ '這些欄位沒有改到，讀回還是原來的值：shop_tax_id。', '（YS CART：', $why ] ) && $tel === $mid['shop_phone'] && $t_was['shop_tax_id'] === $mid['shop_tax_id']
						&& is_wp_error( $b ) && 'ys_mcp_yscart_write_refused' === $b->get_error_code() && $t_has( $b->get_error_message(), [ $why, '要改的欄位都還是原來的值：shop_tax_id。' ] )
						&& is_array( $c ) && $t_was === $end;
					return $ok ? true : $t_dump( $a ) . '｜' . $t_dump( $b ) . '｜' . $t_dump( $c ) . '｜' . $t_json( array_diff_assoc( array_filter( $end, 'is_scalar' ), array_filter( $t_was, 'is_scalar' ) ) );
				}
			);
		}
	}

	/* ───── V 版本與文件 ───── */
	$t_log = 1 === preg_match( '/^## 1\.4\.8（.+?(?=^## )/msu', $t_read( 'CHANGELOG.md' ), $t_m ) ? $t_m[0] : '';
	$t_check( '[V] 版本 1.4.8 以上', version_compare( YS_MCP_VERSION, '1.4.8', '>=' ), YS_MCP_VERSION );
	$t_check( '[V] CHANGELOG 有 1.4.8，寫到被拒的原因、結果待確認、連不到後台的代碼與清快取', $t_has( $t_log, [ '附上 YS CART 說的原因', '`ys_mcp_yscart_uncertain`', '`ys_mcp_yscart_loopback_failed`', '`warnings`', '頁面快取' ] ) );
	$t_check( '[V] README 寫到送出後逾時算結果待確認', $t_has( $t_read( 'README.md' ), [ '錯誤碼以 `_uncertain` 結尾（結果待確認，例如 YS CART 後台送出後逾時）' ] ) );
	$t_table = 1 === preg_match( '/^## 常見回覆與處理\s.+?(?=^## |\z)/msu', $t_read( 'guides/yscart.md' ), $t_m ) ? $t_m[0] : '';
	$t_words = $t_read( 'src/Tools/YSCart/YSCartFormOps.php' ) . $t_read( 'src/Tools/YSCart/YSCartOrderTools.php' );
	$t_said  = [ '這些欄位沒有改到', '存的值和送出的不同', '讀回的值和送出的不同', '讀回沒辦法比對', '頁面上有錯誤訊息' ];
	$t_check(
		'[V] guides/yscart.md「常見回覆與處理」：YS CART 寫入會回的四種代碼與這幾種 warnings 說法都有一列，用詞跟程式一樣',
		$t_has( $t_table, array_merge( [ '（`uncertain`）', '（`write_refused`）', '（`admin_die`）', '（`loopback_failed`）', '逾時' ], $t_said ) ) && $t_has( $t_words, $t_said ),
		$t_json( array_values( array_filter( $t_said, static fn( string $s ): bool => false === mb_strpos( $t_table, $s ) || false === mb_strpos( $t_words, $s ) ) ) )
	);
} catch ( \Throwable $e ) {
	$t_check( '例外：' . get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine(), false );
} finally {
	$t_net['mode'] = '';
	YSRequestContext::clear();
	wp_set_current_user( $t_admin );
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
	if ( $t_user > 0 && $t_tag . '-reader' === ( get_userdata( $t_user )->user_login ?? '' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $t_user );
	}
	$t_left = [ '帳號' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ) ]; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $t_shop ) {
		foreach ( array_unique( array_filter( $t_goods ) ) as $t_id ) {
			$t_row = YSCartProductTools::fresh_product( $t_id );
			if ( $t_row && 0 === strpos( (string) $t_row->title, $t_tag ) ) {
				if ( 'trash' !== (string) $t_row->status ) {
					YSCartProductTools::trash( [ 'product_id' => $t_id ] );
				}
				YSCartProductTools::delete( [ 'product_id' => $t_id ] );
			}
		}
		foreach ( $t_orders as $t_id ) {
			if ( 0 === strpos( (string) $wpdb->get_var( $wpdb->prepare( "SELECT order_number FROM {$t_p}ys_ec_orders WHERE id = %d", $t_id ) ), 'YSMCP03148' ) ) { // phpcs:ignore WordPress.DB
				$wpdb->delete( $t_p . 'ys_ec_order_logs', [ 'order_id' => $t_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->delete( $t_p . 'ys_ec_orders', [ 'id' => $t_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
		foreach ( $t_brands as $t_id ) { // 品牌刪除是停用保留，測試建的那幾列直接刪掉。
			if ( 0 === strpos( (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$t_p}ys_ec_brands WHERE id = %d", $t_id ) ), $t_tag ) ) { // phpcs:ignore WordPress.DB
				$wpdb->delete( $t_p . 'ys_ec_brands', [ 'id' => $t_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
		foreach ( $t_coupons as $t_id ) {
			if ( 0 === strpos( (string) $wpdb->get_var( $wpdb->prepare( "SELECT code FROM {$t_p}ys_ec_coupons WHERE id = %d", $t_id ) ), 'YSMCP03148' ) ) { // phpcs:ignore WordPress.DB
				$wpdb->delete( $t_p . 'ys_ec_coupons', [ 'id' => $t_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
		// 設定：中途中斷時還沒放回去的在這裡放回去，再讀一次核對。
		$t_bad = [];
		if ( null !== $t_set && isset( $t_get, $t_save ) && $t_get() !== $t_set ) {
			$t_save( $t_set, (string) $t_get() );
			$t_bad[] = $t_get() === $t_set ? '' : 'ys_ec_gift_checkout_card_title';
		}
		foreach ( [] !== $t_was && isset( $t_shop_get ) ? [ 'shop_tax_id', 'shop_phone' ] : [] as $t_key ) {
			$t_now = $t_shop_get()[ $t_key ] ?? null;
			if ( isset( $t_was[ $t_key ] ) && $t_now !== $t_was[ $t_key ] ) {
				YSCartSettingsTools::update( [ 'section' => 'store_general', 'changes' => [ $t_key => $t_was[ $t_key ] ], 'expected' => [ $t_key => $t_now ] ] );
				$t_bad[] = ( $t_shop_get()[ $t_key ] ?? null ) === $t_was[ $t_key ] ? '' : $t_key;
			}
		}
		$t_like = $wpdb->esc_like( $t_tag ) . '%';
		$t_left += [
			'商品'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_p}ys_ec_products WHERE title LIKE %s", $t_like ) ), // phpcs:ignore WordPress.DB
			'規格'     => [] === $t_goods ? 0 : (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t_p}ys_ec_product_variants WHERE product_id IN (" . implode( ',', array_map( 'intval', $t_goods ) ) . ')' ), // phpcs:ignore WordPress.DB
			'訂單'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_p}ys_ec_orders WHERE order_number LIKE %s", 'YSMCP03148%' ) ), // phpcs:ignore WordPress.DB
			'品牌'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_p}ys_ec_brands WHERE name LIKE %s", $t_like ) ), // phpcs:ignore WordPress.DB
			'優惠券'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_p}ys_ec_coupons WHERE code LIKE %s", 'YSMCP03148%' ) ), // phpcs:ignore WordPress.DB
			'設定還原' => implode( '、', array_filter( $t_bad ) ),
		];
	}
	$t_check( '[清] 自建的帳號、商品、訂單、品牌、優惠券都刪了，設定放回原樣', [] === array_filter( $t_left ), $t_json( $t_left ) );
}

echo "\n{$t_pass} PASS / {$t_fail} FAIL / {$t_skip} SKIP\n";
exit( $t_fail > 0 ? 1 : 0 );
