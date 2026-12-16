<?php
/**
 * YS CART 後台頁面的操作：開表單頁、送出、讀提示（建在 YSCartAdminSession、YSCartForm 上）
 *
 * 回報解讀：
 * - YS CART 的提示是 `<div class="ysca-notice ysca-notice--{tone} …">`（src/Admin/Partials/YSAdminNoticePartial.php:218、:570），
 *   tone＝info／success／warning／danger／neutral；WordPress 的 `.notice-*`／`.settings-error`、wp_die 頁（body#error-page）也認得。
 * - YS CART 3.0.5 起，錯誤改成不帶框的紅字段落（YSAdminTextPartial tag=p tone=danger：一般頁 `<p class="text-danger mb-0">`、
 *   重做頁 `<p class="text-danger-emphasis mb-0">`，有的另帶 aria-live），跟提示框一樣當成 danger；
 *   庫存衝突那幾行（data-ys-ec-stock-conflict）另外處理，藏起來的、<template> 裡的不算。
 * - 轉到 wp-login.php、回 403、或 wp_die 的「沒有權限」頁：當成權限不足（綁定帳號在後台打不開這一頁）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartAdmin {

	/** 提示最多回幾則。 */
	private const MAX_NOTICES = 12;

	/**
	 * 送出之後沒有拿到結果時，新增、複製的下一步（後台表單與後台 REST 共用）：YS CART 可能已經建好那一筆才回錯誤，
	 * 照「讀不到就再送」會多建一筆，所以先在列表找。
	 */
	public const CREATE_NEXT = '新增或複製的話，沒有既有的那一筆可以讀：先用對應的列表工具找有沒有剛建立的那一筆（同名或編號最新的），找到就不要再送；找不到再送一次。';

	/**
	 * 3.0.5 起的紅字段落（XPath，不含開頭的 //）：class 有 text-danger 或 text-danger-emphasis 的 p，
	 * 不含庫存衝突那幾行（stock_notes() 另外處理）。藏起來的、<template> 裡的由 shown() 再排除。
	 */
	private const RED_LINE = 'p[(contains(concat(" ", normalize-space(@class), " "), " text-danger ") or contains(concat(" ", normalize-space(@class), " "), " text-danger-emphasis ")) and not(@data-ys-ec-stock-conflict)]';

	/**
	 * 開後台頁並找表單。
	 *
	 * @param YSCartAdminSession   $session 工作階段。
	 * @param string               $path    admin.php?page=…
	 * @param array<string, mixed> $match   YSCartForm::from_html 的條件。
	 * @return array{form: YSCartForm, html: string, url: string}|\WP_Error
	 */
	public static function load_form( YSCartAdminSession $session, string $path, array $match ) {
		$url = YSCartAdminSession::admin_url( $path );
		$res = $session->get_follow( $url );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$bad = self::access_problem( $res );
		if ( null !== $bad ) {
			return $bad;
		}
		$form = YSCartForm::from_html( $res['body'], $res['final_url'], $match );
		if ( is_wp_error( $form ) ) {
			return $form; // 頁面讀不到（YSCartForm::UNREADABLE）：不送出。
		}
		if ( null === $form ) {
			$notices = self::notices( $res['body'] );
			$hint    = [] !== $notices ? '（頁面提示：' . $notices[0]['text'] . '）' : '';
			return new \WP_Error( 'ys_mcp_yscart_form_missing', 'YS CART 後台頁面上找不到要送出的表單' . $hint . '。可能是這筆資料不存在、這個版本的 YS CART 介面不同，或這個功能沒有開。' );
		}
		return [
			'form' => $form,
			'html' => $res['body'],
			'url'  => $res['final_url'],
		];
	}

	/**
	 * 送出表單；有轉址就跟過去讀提示。
	 *
	 * @param YSCartAdminSession            $session   工作階段。
	 * @param YSCartForm                    $form      表單。
	 * @param array{0:string,1:string}|null $submitter 按下的按鈕。
	 * @return array{code:int, location:string, notices:array<int, array{tone:string, text:string}>, final_url:string, html:string}|\WP_Error
	 */
	public static function submit( YSCartAdminSession $session, YSCartForm $form, ?array $submitter ) {
		if ( 'post' !== $form->method ) {
			return new \WP_Error( 'ys_mcp_yscart_form_method', '這張後台表單不是 POST 表單，不支援。' );
		}
		$res = $session->post( $form->action, $form->pairs( $submitter ), $form->page_url );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$bad = self::access_problem( $res, true );
		if ( null !== $bad ) {
			return $bad;
		}
		$location = $res['location'];
		$html     = $res['body'];
		$final    = $form->action;
		if ( '' === $location && 200 === $res['code'] ) {
			// 頁首已輸出時 YS CART 改用腳本轉址（YSAdminApp::safe_redirect()、商品頁的 data-ysca-product-redirect）。
			$location = self::script_redirect( $html, $form->action );
			if ( '' !== $location ) {
				$res['code'] = 303;
			}
		}
		if ( $res['code'] >= 300 && $res['code'] < 400 && '' !== $location ) {
			$next = $session->get_follow( $location );
			if ( is_wp_error( $next ) ) {
				return $next;
			}
			$html  = $next['body'];
			$final = $next['final_url'];
		}
		return [
			'code'      => $res['code'],
			'location'  => $location,
			'notices'   => self::notices( $html ),
			'final_url' => $final,
			'html'      => $html,
		];
	}

	/**
	 * 頁面裡的腳本轉址（只認本站後台網址）。
	 *
	 * @param string $html HTML。
	 * @param string $base 相對網址的基準。
	 */
	public static function script_redirect( string $html, string $base ): string {
		$candidates = [];
		if ( preg_match( '/window\.location\.replace\(\s*("(?:[^"\\\\]|\\\\.)*")\s*\)/', $html, $m ) ) {
			$decoded = json_decode( $m[1] );
			if ( is_string( $decoded ) ) {
				$candidates[] = $decoded;
			}
		}
		if ( preg_match( '/data-ysca-product-redirect="([^"]+)"/', $html, $m ) ) {
			$candidates[] = html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		foreach ( $candidates as $url ) {
			$abs = YSCartForm::absolute( $url, $base );
			if ( YSCartAdminSession::is_own_admin_url( $abs ) ) {
				return $abs;
			}
		}
		return '';
	}

	/**
	 * 回應是不是「打不開」（沒登入、沒權限、wp_die）。
	 *
	 * 伺服器回 5xx 時照事實寫：開頁（$sent＝false）就是頁面沒有打開；送出表單或按下動作連結之後（$sent＝true）
	 * 就是內容送出了、回應裡沒有存檔結果，下一步先讀再決定要不要再送（新增、複製沒有既有的那一筆可讀，改成先在列表找剛建立的那一筆）。
	 *
	 * @param array{code:int, body:string, location:string} $res  回應。
	 * @param bool                                          $sent 這個回應是不是送出內容之後拿到的。
	 */
	public static function access_problem( array $res, bool $sent = false ): ?\WP_Error {
		$loc = $res['location'];
		if ( $res['code'] >= 300 && $res['code'] < 400 && ( false !== strpos( $loc, 'wp-login.php' ) || false !== strpos( $loc, 'reauth=1' )
			|| ( '' !== $loc && ! YSCartAdminSession::is_own_admin_url( $loc ) && false !== strpos( $loc, 'redirect_to=' ) ) ) ) {
			return new \WP_Error( 'ys_mcp_yscart_admin_login', 'YS CART 後台沒有接受這次的登入身分（被轉回登入頁），沒有執行。可能有安全外掛擋了 loopback 或限制登入。' );
		}
		if ( 403 === $res['code'] || 401 === $res['code'] ) {
			$text = self::die_message( $res['body'] );
			return new \WP_Error( 'ys_mcp_forbidden', '綁定的帳號在 YS CART 後台打不開這一頁（' . ( '' !== $text ? $text : 'HTTP ' . $res['code'] ) . '），沒有執行。' );
		}
		if ( $res['code'] >= 500 ) {
			$text = self::die_message( $res['body'] );
			$http = 'HTTP ' . $res['code'] . ( '' !== $text ? '：' . $text : '' );
			if ( ! $sent ) {
				return new \WP_Error( 'ys_mcp_yscart_admin_error', 'YS CART 後台開這一頁時回了錯誤（' . $http . '），頁面沒有打開。一直出現請網站管理員看伺服器的錯誤紀錄。' );
			}
			return new \WP_Error( 'ys_mcp_yscart_admin_error', 'YS CART 後台處理這次送出的內容時回了錯誤（' . $http . '），回應裡沒有存檔結果。改既有資料的話，請先用讀取工具讀一次這筆資料（後台表單用 yscart-admin-form-get），比對要改的欄位：已經是要的值就不用再送；不是再送一次。' . self::CREATE_NEXT );
		}
		if ( false !== strpos( $res['body'], 'id="error-page"' ) ) {
			$text = self::die_message( $res['body'] );
			return new \WP_Error( 'ys_mcp_yscart_admin_die', 'YS CART 後台停止了這次操作' . ( '' !== $text ? '：' . $text : '' ) . '。' );
		}
		return null;
	}

	/**
	 * wp_die 頁的訊息文字。
	 *
	 * @param string $html HTML。
	 */
	private static function die_message( string $html ): string {
		if ( false === strpos( $html, 'error-page' ) ) {
			return '';
		}
		$dom = YSCartForm::dom( $html );
		if ( null === $dom ) {
			return '';
		}
		$xpath = new \DOMXPath( $dom );
		foreach ( [ '//*[contains(concat(" ", normalize-space(@class), " "), " wp-die-message ")]', '//body' ] as $q ) {
			foreach ( $xpath->query( $q ) ?: [] as $node ) {
				$text = trim( preg_replace( '/\s+/u', ' ', (string) $node->textContent ) ?? '' );
				if ( '' !== $text ) {
					return mb_substr( $text, 0, 300 );
				}
			}
		}
		return '';
	}

	/**
	 * 頁面上的提示（YS CART 的 ysca-notice 與 WordPress 的 notice／settings-error），以及 3.0.5 起的紅字段落（tone 一律 danger）。
	 * 照頁面順序；巢狀的只取最外層；<template> 裡的不收（樣板不顯示）。紅字段落自己或外層藏起來的也不收
	 * （例如重做頁頁首通知面板裡 hidden 的錯誤段落），庫存衝突那幾行不收（不算失敗，stock_notes() 另外處理）。
	 *
	 * @param string $html HTML。
	 * @return array<int, array{tone:string, text:string}>
	 */
	public static function notices( string $html ): array {
		if ( false === strpos( $html, 'notice' ) && false === strpos( $html, 'settings-error' ) && false === strpos( $html, 'text-danger' ) ) {
			return [];
		}
		$dom = YSCartForm::dom( $html );
		if ( null === $dom ) {
			return [];
		}
		$xpath = new \DOMXPath( $dom );
		$out   = [];
		$seen  = [];
		$query = '//div[contains(concat(" ", normalize-space(@class), " "), " ysca-notice ")]'
			. '|//div[contains(concat(" ", normalize-space(@class), " "), " notice ")]'
			. '|//div[contains(concat(" ", normalize-space(@class), " "), " settings-error ")]'
			. '|//div[contains(concat(" ", normalize-space(@class), " "), " updated ")]'
			. '|//div[contains(concat(" ", normalize-space(@class), " "), " error ")]'
			. '|//' . self::RED_LINE;
		foreach ( $xpath->query( $query ) ?: [] as $node ) {
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}
			$line = 'p' === strtolower( $node->nodeName );
			// 巢狀的提示只取最外層一次。
			$skip = false;
			foreach ( $seen as $outer ) {
				if ( self::is_inside( $node, $outer ) ) {
					$skip = true;
					break;
				}
			}
			if ( $skip ) {
				continue;
			}
			$class = ' ' . (string) $node->getAttribute( 'class' ) . ' ';
			if ( ! self::shown( $node, $line ) ) {
				continue;
			}
			$text = trim( preg_replace( '/\s+/u', ' ', (string) $node->textContent ) ?? '' );
			if ( '' === $text ) {
				continue;
			}
			$seen[] = $node;
			$out[]  = [
				'tone' => $line ? 'danger' : self::tone( $class ),
				'text' => mb_substr( $text, 0, 400 ),
			];
			if ( count( $out ) >= self::MAX_NOTICES ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * 商品存檔時庫存沒有套用的說明（純函式）：YS CART 3.0.5 起，存檔期間庫存被訂單或其他人改過時，
	 * 編輯頁會出帶 data-ys-ec-stock-conflict 的一般紅字段落（src/Admin/YSProductAdmin.php render_stock_conflict_notes()）。
	 * 商品與規格的句子用同一個屬性（規格的句子以「規格「…」」開頭），這裡兩種都收、照頁面順序。
	 * 這些段落不在提示框裡，notices() 不收（其他紅字段落收），也就不會被當成失敗；舊版沒有，回空陣列。
	 *
	 * @param string $html HTML。
	 * @return string[]
	 */
	public static function stock_notes( string $html ): array {
		if ( false === strpos( $html, 'data-ys-ec-stock-conflict' ) ) {
			return [];
		}
		$dom = YSCartForm::dom( $html );
		if ( null === $dom ) {
			return [];
		}
		$out = [];
		foreach ( ( new \DOMXPath( $dom ) )->query( '//*[@data-ys-ec-stock-conflict]' ) ?: [] as $node ) {
			$text = trim( preg_replace( '/\s+/u', ' ', (string) $node->textContent ) ?? '' );
			if ( '' !== $text ) {
				$out[] = mb_substr( $text, 0, 400 );
			}
			if ( count( $out ) >= self::MAX_NOTICES ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * 頁面上的一般紅字段落（純函式）：YS CART 3.0.5 起，錯誤與中止處理的說明改成不帶框的紅字段落
	 * （YSAdminTextPartial 的 `<p class="text-danger mb-0">`，重做頁是 text-danger-emphasis）。notices() 也收（tone＝danger），這裡只回字句。
	 * 只收段落（p）；不收庫存那幾行（data-ys-ec-stock-conflict，另外由 stock_notes() 處理）、自己或外層藏起來的
	 * （hidden、d-none、visually-hidden）、<template> 裡的（例如商品編輯頁「重新產生規格」確認視窗的樣板）。
	 * 舊版沒有這種段落，回空陣列。
	 *
	 * @param string $html HTML。
	 * @return string[]
	 */
	public static function danger_lines( string $html ): array {
		if ( false === strpos( $html, 'text-danger' ) ) {
			return [];
		}
		$dom = YSCartForm::dom( $html );
		if ( null === $dom ) {
			return [];
		}
		$out = [];
		foreach ( ( new \DOMXPath( $dom ) )->query( '//' . self::RED_LINE ) ?: [] as $node ) {
			if ( ! $node instanceof \DOMElement || ! self::shown( $node, true ) ) {
				continue;
			}
			$text = trim( preg_replace( '/\s+/u', ' ', (string) $node->textContent ) ?? '' );
			if ( '' !== $text ) {
				$out[] = mb_substr( $text, 0, 400 );
			}
			if ( count( $out ) >= self::MAX_NOTICES ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * class → tone。
	 *
	 * @param string $class class（前後有空白）。
	 */
	private static function tone( string $class ): string {
		$map = [
			'success' => [ 'ysca-notice--success', 'notice-success', ' updated ', 'alert-success' ],
			'danger'  => [ 'ysca-notice--danger', 'notice-error', ' error ', 'alert-danger' ],
			'warning' => [ 'ysca-notice--warning', 'notice-warning', 'alert-warning' ],
			'neutral' => [ 'ysca-notice--neutral', 'alert-secondary', 'alert-light' ],
		];
		foreach ( $map as $tone => $needles ) {
			foreach ( $needles as $needle ) {
				if ( false !== strpos( $class, $needle ) ) {
					return $tone;
				}
			}
		}
		return 'info';
	}

	/**
	 * 節點在頁面上看不看得到：在 <template> 裡（樣板不顯示）就不算；自己有 hidden 屬性或 hidden 類別也不算。
	 * $line 為 true（紅字段落）時再看 d-none、visually-hidden，而且外層也一起看（藏起來的區塊裡的段落不是這次的結果）。
	 *
	 * @param \DOMElement $node 節點。
	 * @param bool        $line 是不是紅字段落。
	 */
	private static function shown( \DOMElement $node, bool $line ): bool {
		for ( $p = $node; $p instanceof \DOMElement; $p = $p->parentNode ) {
			if ( 'template' === strtolower( $p->nodeName ) ) {
				return false;
			}
			if ( $p !== $node && ! $line ) {
				continue;
			}
			$class = ' ' . (string) preg_replace( '/\s+/', ' ', (string) $p->getAttribute( 'class' ) ) . ' ';
			if ( $p->hasAttribute( 'hidden' ) || false !== strpos( $class, ' hidden ' ) ) {
				return false;
			}
			if ( $line && ( false !== strpos( $class, ' d-none ' ) || false !== strpos( $class, ' visually-hidden ' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * $node 是否在 $outer 裡。
	 *
	 * @param \DOMNode $node  節點。
	 * @param \DOMNode $outer 外層。
	 */
	private static function is_inside( \DOMNode $node, \DOMNode $outer ): bool {
		for ( $p = $node->parentNode; null !== $p; $p = $p->parentNode ) {
			if ( $p === $outer ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 提示裡有沒有某個 tone（danger／warning…）。
	 *
	 * @param array<int, array{tone:string, text:string}> $notices 提示。
	 * @param string                                      $tone    tone。
	 */
	public static function has_tone( array $notices, string $tone ): bool {
		foreach ( $notices as $n ) {
			if ( $n['tone'] === $tone ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 第一則符合條件的提示文字。
	 *
	 * @param array<int, array{tone:string, text:string}> $notices 提示。
	 * @param string[]                                    $tones   tone。
	 */
	public static function first_text( array $notices, array $tones ): string {
		foreach ( $notices as $n ) {
			if ( in_array( $n['tone'], $tones, true ) ) {
				return $n['text'];
			}
		}
		return '';
	}

	/**
	 * 頁面上帶 nonce 的動作連結（例如商品列表的複製、刪除）：查詢參數要全部符合，而且是本站後台網址。
	 * nonce 綁工作階段，所以一定要從同一個工作階段開的頁面取。
	 *
	 * @param string                $html HTML。
	 * @param string                $base 基準網址。
	 * @param array<string, string> $args 必須符合的查詢參數。
	 */
	public static function find_link( string $html, string $base, array $args ): string {
		if ( ! preg_match_all( '/href=(["\'])([^"\']*_wpnonce[^"\']*)\1/', $html, $m ) ) {
			return '';
		}
		foreach ( $m[2] as $raw ) {
			$url   = YSCartForm::absolute( html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $base );
			$query = self::query_args( $url );
			$hit   = YSCartAdminSession::is_own_admin_url( $url );
			foreach ( $args as $k => $v ) {
				$hit = $hit && isset( $query[ $k ] ) && (string) $v === $query[ $k ];
			}
			if ( $hit ) {
				return $url;
			}
		}
		return '';
	}

	/**
	 * 網址的查詢參數。
	 *
	 * @param string $url 網址。
	 * @return array<string, string>
	 */
	public static function query_args( string $url ): array {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$args  = [];
		parse_str( $query, $args );
		return array_map( static fn( $v ) => is_scalar( $v ) ? (string) $v : '', $args );
	}
}
