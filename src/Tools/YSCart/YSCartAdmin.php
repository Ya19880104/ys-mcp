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
 * - YS CART 3.0.5 起另外兩種（1.4.8 起讀，YSAdminNoticePartial）：
 *   · 操作結果放在藏起來的 `<span hidden data-ysca-operation-feedback="success|danger|warning|info">`，由後台腳本跳成浮出通知；
 *   · 頁面上不帶框的一行 `<div class="ysca-notice-line …">`：text-danger、text-danger-emphasis 是真的錯誤，其他語氣都印成同一種灰字，
 *     看不出原本是提醒還是說明，一律當 info。
 *   多數被拒的原因（訂單狀態、收件資料、設定）只有灰字；常駐的說明也是灰字，送出前就有的由 new_notices() 扣掉。
 * - 轉到 wp-login.php、回 403、或 wp_die 的「沒有權限」頁：當成權限不足（綁定帳號在後台打不開這一頁）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartAdmin {

	/** 提示最多回幾則。 */
	public const MAX_NOTICES = 12;

	/** 一頁最多看幾則：YS CART 3.0.5 起常駐說明也是灰字行，一頁可能有幾十行；扣掉送出前就有的之後才照 MAX_NOTICES 取。 */
	private const SCAN_NOTICES = 200;

	/** 接在一起的紅字最多幾句、幾個字（red_text()）。 */
	private const RED_LINES  = 6;
	private const RED_LENGTH = 800;

	/** 3.0.5 起操作結果的標記（YSAdminNoticePartial::feedback()）；值是語氣。 */
	private const FEEDBACK = 'data-ysca-operation-feedback';

	/**
	 * YS CART 用 wp_die() 擋下、而且明說沒有做的用語（1.4.8）。wp_die() 沒給代碼時是 HTTP 500，跟伺服器出錯分不出來，只能看文字；
	 * 其他的（例：「社群登入設定沒有全部存好」）可能已經寫了一部分，照結果待確認。
	 */
	private const DIE_REFUSED = '/未儲存|未送出寫入|沒有儲存|沒有刪除|沒有變更|權限不足|沒有權限|無權限|沒有足夠的權限|驗證失敗|包含無效的/u';

	/** 「已儲存」那句裡也說了哪些沒有存的用語（1.4.8；例：超商取貨的訂單改收件地址，「…已更新。…地址欄位沒有儲存。」）。 */
	private const NOT_SAVED = '/(?:沒有|未)(?:儲存|更新|套用|變更)|略過/u';

	/** YS CART 的常駐通知（YSAdminNoticeRegistry：網站狀況的提醒），跟這次送出沒有關係。 */
	private const STANDING = 'data-ys-notice-id';

	/**
	 * 送出之後沒有拿到結果時，新增、複製的下一步（後台表單與後台 REST 共用）：YS CART 可能已經建好那一筆才回錯誤，
	 * 照「讀不到就再送」會多建一筆，所以先在列表找。
	 */
	public const CREATE_NEXT = '新增或複製的話，沒有既有的那一筆可以讀：先用對應的列表工具找有沒有剛建立的那一筆（同名或編號最新的），找到就不要再送；找不到再送一次。';

	/** 送出之後沒有拿到結果時的下一步（1.4.8 起共用）：改既有資料先讀，新增、複製先在列表找（CREATE_NEXT）。 */
	public const SENT_NEXT = '改既有資料的話，請先用讀取工具讀一次這筆資料（後台表單用 yscart-admin-form-get），比對要改的欄位：已經是要的值就不用再送；還是原來的值再送一次。確認已經存好、前台卻還是舊的，用 cache-purge 清那一頁。' . self::CREATE_NEXT;

	/**
	 * 3.0.5 起的紅字段落（XPath，不含開頭的 //）：class 有 text-danger 或 text-danger-emphasis 的 p，
	 * 不含庫存衝突那幾行（stock_notes() 另外處理）。藏起來的、<template> 裡的由 shown() 再排除。
	 */
	private const RED_LINE = 'p[' . self::RED_CLASS . ' and not(@data-ys-ec-stock-conflict)]';

	/** 紅字的 class（XPath 條件）。 */
	private const RED_CLASS = '(contains(concat(" ", normalize-space(@class), " "), " text-danger ") or contains(concat(" ", normalize-space(@class), " "), " text-danger-emphasis "))';

	/** 3.0.5 起不帶框的一行（XPath，不含開頭的 //）；庫存衝突那幾行同上。 */
	private const LINE = 'div[contains(concat(" ", normalize-space(@class), " "), " ysca-notice-line ") and not(@data-ys-ec-stock-conflict)]';

	/** 欄位旁邊的錯誤（1.5.0）：YS CART 3.0.5.1 以前只有這個樣式，沒有 role="alert"。沒有 d-block 的是預先放好、還沒顯示的。 */
	private const FIELD_ERROR = 'div[contains(concat(" ", normalize-space(@class), " "), " invalid-feedback ") and contains(concat(" ", normalize-space(@class), " "), " d-block ")]';

	/**
	 * 開後台頁並找表單。
	 *
	 * @param YSCartAdminSession   $session 工作階段。
	 * @param string               $path    admin.php?page=…
	 * @param array<string, mixed> $match   YSCartForm::from_html 的條件。
	 * @return array{form: YSCartForm, html: string, url: string}|\WP_Error
	 */
	public static function load_form( YSCartAdminSession $session, string $path, array $match ) {
		$page = self::open( $session, $path );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$form = YSCartForm::from_html( $page['html'], $page['url'], $match );
		if ( is_wp_error( $form ) ) {
			return $form; // 頁面讀不到（YSCartForm::UNREADABLE）：不送出。
		}
		return null === $form ? self::form_missing( $page['html'] ) : [ 'form' => $form ] + $page;
	}

	/**
	 * 打開一個後台頁。
	 *
	 * @param YSCartAdminSession $session 工作階段。
	 * @param string             $path    後台路徑（admin.php?page=…）。
	 * @return array{html: string, url: string}|\WP_Error
	 */
	public static function open( YSCartAdminSession $session, string $path ) {
		$res = $session->get_follow( YSCartAdminSession::admin_url( $path ) );
		return is_wp_error( $res ) ? $res : ( self::access_problem( $res ) ?? [
			'html' => $res['body'],
			'url'  => $res['final_url'],
		] );
	}

	/**
	 * 頁面上沒有要找的表單。
	 *
	 * @param string $html 頁面。
	 */
	public static function form_missing( string $html ): \WP_Error {
		$text = self::page_says( $html );
		$hint = '' !== $text ? '（頁面提示：' . $text . '）' : '';
		return new \WP_Error( 'ys_mcp_yscart_form_missing', 'YS CART 後台頁面上找不到要送出的表單' . $hint . '。可能是這筆資料不存在、這個版本的 YS CART 介面不同，或這個功能沒有開。' );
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
				// 1.4.8：表單已經處理完、導到別的頁面了，只是那一頁打不開。
				return new \WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 處理了這次送出的內容，但處理完導到的頁面打不開，看不到結果。' . self::SENT_NEXT );
			}
			if ( YSCartAdminSession::to_login( $next ) ) {
				// 1.5.0：送出的那一次登入是有效的（不然上面 access_problem() 就擋下了），只是看結果的那一頁被轉回登入頁。
				return new \WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 處理了這次送出的內容，但看結果的那一頁被轉回登入頁，看不到結果。' . self::SENT_NEXT );
			}
			$html  = $next['body'];
			$final = $next['final_url'];
		}
		return [
			'code'      => $res['code'],
			'location'  => $location,
			'notices'   => self::json_notice( $html ) ?? self::notices( $html ),
			'final_url' => $final,
			'html'      => $html,
		];
	}

	/**
	 * 後台 REST 與 admin-ajax 的回應是 JSON（1.5.0；頁面用 JS 送出的表單，例如多溫層的 Webhook、聊天按鈕）：把它的 message 當成提示。不是 JSON 回 null。
	 *
	 * @param string $body 回應內容。
	 * @return array<int, array{tone:string, text:string}>|null
	 */
	public static function json_notice( string $body ): ?array {
		$data = '{' === substr( ltrim( $body ), 0, 1 ) ? json_decode( $body, true ) : null;
		if ( ! is_array( $data ) ) {
			return null;
		}
		$text = $data['message'] ?? ( is_array( $data['data'] ?? null ) ? ( $data['data']['message'] ?? '' ) : '' ); // wp_send_json_success()、wp_send_json_error() 放在 data 裡。
		$text = is_scalar( $text ) ? trim( (string) $text ) : '';
		$done = true === ( $data['ok'] ?? ( $data['success'] ?? null ) );
		return [
			[
				'tone' => $done ? 'success' : 'danger',
				'text' => '' !== $text ? mb_substr( $text, 0, 300 ) : ( $done ? '已儲存。' : 'YS CART 沒有說原因。' ),
			],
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
		if ( YSCartAdminSession::to_login( $res ) ) {
			return new \WP_Error( 'ys_mcp_yscart_admin_login', 'YS CART 後台沒有接受這次的登入身分（被轉回登入頁），沒有執行。可能有安全外掛擋了 loopback 或限制登入。' );
		}
		if ( 403 === $res['code'] || 401 === $res['code'] ) {
			$text = self::die_message( $res['body'] );
			return new \WP_Error( 'ys_mcp_forbidden', '綁定的帳號在 YS CART 後台打不開這一頁（' . ( '' !== $text ? $text : 'HTTP ' . $res['code'] ) . '），沒有執行。' );
		}
		if ( $res['code'] >= 500 ) {
			$text = self::die_message( $res['body'] );
			if ( $sent && 1 === preg_match( self::DIE_REFUSED, $text ) && ! YSCartFormOps::is_uncertain_text( $text ) ) {
				return self::died( $text ); // 1.4.8：YS CART 自己擋下的，不是伺服器出錯。
			}
			$http = 'HTTP ' . $res['code'] . ( '' !== $text ? '：' . $text : '' );
			if ( ! $sent ) {
				return new \WP_Error( 'ys_mcp_yscart_admin_error', 'YS CART 後台開這一頁時回了錯誤（' . $http . '），頁面沒有打開。一直出現請網站管理員看伺服器的錯誤紀錄。' );
			}
			// 1.4.8：可能已經寫入，代碼跟後台 REST 的 5xx 一樣用「結果待確認」（批次上架與清快取都照這個代碼判斷）。
			return new \WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 後台處理這次送出的內容時回了錯誤（' . $http . '），回應裡沒有存檔結果。' . self::SENT_NEXT );
		}
		if ( false !== strpos( $res['body'], 'id="error-page"' ) ) {
			return self::died( self::die_message( $res['body'] ) );
		}
		return null;
	}

	/**
	 * YS CART 用 wp_die() 停下來時回的錯誤。
	 *
	 * @param string $text wp_die 頁的訊息文字。
	 */
	private static function died( string $text ): \WP_Error {
		$text = (string) preg_replace( '/。$/u', '', $text );
		return new \WP_Error( 'ys_mcp_yscart_admin_die', 'YS CART 後台停止了這次操作' . ( '' !== $text ? '：' . $text : '' ) . '。' );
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
	 * 頁面上的提示（YS CART 的 ysca-notice 與 WordPress 的 notice／settings-error），以及 3.0.5 起的紅字段落（tone 一律 danger）、
	 * 操作結果的標記與不帶框的一行（1.4.8；見檔頭）。
	 * 照頁面順序；巢狀的只取最外層；<template> 裡的不收（樣板不顯示）。紅字段落與不帶框的一行，自己或外層藏起來的、
	 * 在沒有打開的視窗裡的也不收（例如重做頁頁首通知面板裡 hidden 的錯誤段落、刪除確認視窗裡的警語）；
	 * 庫存衝突那幾行不收（不算失敗，stock_notes() 另外處理）；YS CART 的常駐通知不收（1.4.8）。
	 * 頁面有 YS CART 的外框（#ysca-admin）時只收 YS CART 自己印的（1.4.8）：WordPress 與別的外掛的通知印在外框外面，跟這次送出沒有關係，
	 * 不能當成 YS CART 說的話，也不能因為別的外掛的紅字就當成被拒。沒有外框的頁分不出來，照舊都收。
	 *
	 * @param string $html HTML。
	 * @return array<int, array{tone:string, text:string}>
	 */
	public static function notices( string $html ): array {
		$framed = false !== strpos( $html, 'id="ysca-admin"' );
		return self::plain( array_filter( self::collect( $html ), static fn( $n ) => ! $n['standing'] && ( $n['own'] || ! $framed ) ) );
	}

	/**
	 * 1.5.0：YS CART 的常駐通知（待處理的事），照頁面順序。
	 *
	 * @param string $html HTML。
	 * @return string[]
	 */
	public static function standing( string $html ): array {
		return array_values( array_unique( array_column( array_filter( self::collect( $html ), static fn( $n ) => $n['standing'] ), 'text' ) ) );
	}

	/**
	 * 頁面上找不到表單時，YS CART 在這一頁說了什麼（1.4.8）：先看它這一頁印的，沒有再看它的常駐通知（例如資料表要修復）。
	 * WordPress 與別的外掛的通知不看：有更新可以裝、搜尋引擎設定這類每一頁都有，跟這一頁沒有表單沒有關係。
	 *
	 * @param string $html HTML。
	 */
	private static function page_says( string $html ): string {
		$own  = array_filter( self::collect( $html ), static fn( $n ) => $n['own'] );
		$text = self::reason( array_filter( $own, static fn( $n ) => ! $n['standing'] ) );
		return '' !== $text ? $text : self::reason( $own );
	}

	/**
	 * 只留語氣與文字。
	 *
	 * @param array<int, array<string, mixed>> $notices collect() 的結果。
	 * @return array<int, array{tone:string, text:string}>
	 */
	private static function plain( array $notices ): array {
		return array_values(
			array_map(
				static fn( $n ) => [
					'tone' => $n['tone'],
					'text' => $n['text'],
				],
				$notices
			)
		);
	}

	/**
	 * 收集一頁的提示：notices() 的內容，加上是不是 YS CART 自己印的（own）、是不是它的常駐通知（standing）。
	 *
	 * @param string $html HTML。
	 * @return array<int, array{tone:string, text:string, own:bool, standing:bool, mark:bool}>
	 */
	private static function collect( string $html ): array {
		if ( false === strpos( $html, 'notice' ) && false === strpos( $html, 'settings-error' ) && false === strpos( $html, 'text-danger' ) && false === strpos( $html, 'role="alert"' ) && false === strpos( $html, 'invalid-feedback' ) && false === strpos( $html, self::FEEDBACK ) ) {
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
			. '|//' . self::RED_LINE
			. '|//' . self::LINE
			. '|//*[@role="alert" and not(@data-ys-ec-stock-conflict)]'
			. '|//' . self::FIELD_ERROR
			. '|//*[@' . self::FEEDBACK . ']';
		foreach ( $xpath->query( $query ) ?: [] as $node ) {
			if ( ! $node instanceof \DOMElement ) {
				continue;
			}
			$class    = ' ' . (string) preg_replace( '/\s+/', ' ', (string) $node->getAttribute( 'class' ) ) . ' ';
			$feedback = $node->hasAttribute( self::FEEDBACK );
			$plain    = ! $feedback && false !== strpos( $class, ' ysca-notice-line ' );
			$red      = ! $feedback && ! $plain && 'p' === strtolower( $node->nodeName ) && 1 === preg_match( '/ text-danger(?:-emphasis)? /', $class );
			// 附加外掛自己寫的錯誤段落，與欄位旁邊的錯誤（1.5.0；3.0.5.1 以前的欄位錯誤沒有 role）。一般的提示框也常帶 role="alert"，那些照原本的樣子判斷語氣與是誰說的。
			$alert = ! $feedback && ! $plain && ! $red && ( 'alert' === $node->getAttribute( 'role' ) || false !== strpos( $class, ' invalid-feedback ' ) ) && 1 !== preg_match( '/ (?:ysca-notice|notice|settings-error|updated|error) /', $class );
			$line  = $plain || $red || $alert;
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
			if ( $feedback ? self::in_template( $node ) : ! self::shown( $node, $line ) ) {
				continue; // 操作結果的標記本來就是藏起來的，只有樣板裡的不算（後台腳本也查不到）。
			}
			$text = trim( preg_replace( '/\s+/u', ' ', (string) $node->textContent ) ?? '' );
			if ( '' === $text ) {
				continue;
			}
			$seen[] = $node;
			if ( false !== strpos( $class, ' invalid-feedback ' ) ) {
				$text = self::field_name( $xpath, $node ) . $text;
			}
			if ( $feedback ) {
				$tone = strtolower( trim( (string) $node->getAttribute( self::FEEDBACK ) ) );
				$tone = in_array( $tone, [ 'success', 'danger', 'warning' ], true ) ? $tone : 'info';
			} elseif ( $plain ) {
				$tone = false !== strpos( $class, ' text-danger ' ) || false !== strpos( $class, ' text-danger-emphasis ' ) ? 'danger' : 'info';
			} else {
				$tone = self::tone( $class );
				$tone = $line && ( ! $alert || 'info' === $tone ) ? 'danger' : $tone;
			}
			$standing = (bool) $xpath->evaluate( 'boolean(ancestor-or-self::*[@' . self::STANDING . '])', $node );
			$out[]    = [
				'tone'     => $tone,
				'text'     => mb_substr( $text, 0, 400 ),
				'own'      => $feedback || $plain || $red || $standing || false !== strpos( $class, ' ysca-notice ' )
					|| (bool) $xpath->evaluate( 'boolean(ancestor::*[not(self::body or self::html) and (contains(@class, "ysca-") or contains(@class, "ys-ec-"))])', $node ),
				'standing' => $standing,
				'mark'     => $feedback,
			];
			if ( count( $out ) >= self::SCAN_NOTICES ) {
				break;
			}
		}
		return self::without_repeats( $out );
	}

	/**
	 * 欄位旁邊的紅字是哪一個欄位的（1.5.0）：控制項用 aria-describedby 指到這段紅字，名稱從它的 label 來。找不到回空字串。
	 *
	 * @param \DOMXPath  $xpath XPath。
	 * @param \DOMElement $node  紅字。
	 */
	private static function field_name( \DOMXPath $xpath, \DOMElement $node ): string {
		$id = (string) $node->getAttribute( 'id' );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_\-:.]{1,190}$/', $id ) ) {
			return '';
		}
		$for   = (string) $xpath->evaluate( 'string(//*[contains(concat(" ", normalize-space(@aria-describedby), " "), " ' . $id . ' ")][1]/@id)' );
		$label = 1 === preg_match( '/^[A-Za-z0-9_\-:.\[\]]{1,190}$/', $for ) ? (string) $xpath->evaluate( 'string(//label[@for="' . $for . '"][1])' ) : '';
		$label = trim( (string) preg_replace( [ '/\s+/u', '/\s*[*＊]\s*$/u' ], [ ' ', '' ], $label ) );
		return '' !== $label && mb_strlen( $label ) <= 40 ? "「{$label}」" : '';
	}

	/**
	 * 3.0.5 起真的錯誤同一句印兩次：操作結果的標記，加上頁面上的那一行（後面可能接連結的文字）。只留一則（純函式）：
	 * 語氣相同留頁面上那一行；不同（那一行是灰字）留標記的，語氣才對。
	 *
	 * @param array<int, array{tone:string, text:string, own:bool, standing:bool, mark:bool}> $notices 提示。
	 * @return array<int, array{tone:string, text:string, own:bool, standing:bool, mark:bool}>
	 */
	private static function without_repeats( array $notices ): array {
		$out = $notices;
		foreach ( $notices as $m => $mark ) {
			foreach ( $mark['mark'] ? $notices : [] as $i => $n ) {
				if ( $n['mark'] || ! isset( $out[ $m ], $out[ $i ] ) || ( $n['text'] !== $mark['text'] && 0 !== strpos( $n['text'], $mark['text'] . ' ' ) ) ) {
					continue;
				}
				unset( $out[ $n['tone'] === $mark['tone'] ? $m : $i ] );
			}
		}
		return array_values( $out );
	}

	/**
	 * 取前 MAX_NOTICES 則（純函式）：超過時先留紅字、提醒、已儲存這些有語氣的，剩下的位置才給說明；照頁面順序。
	 *
	 * @param array<int, array{tone:string, text:string}> $notices 提示。
	 * @return array<int, array{tone:string, text:string}>
	 */
	public static function limit( array $notices ): array {
		$notices = array_values( $notices );
		if ( count( $notices ) <= self::MAX_NOTICES ) {
			return $notices;
		}
		$first = array_filter( $notices, static fn( $n ) => in_array( $n['tone'], [ 'danger', 'warning', 'success' ], true ) );
		$keep  = array_slice( $first + $notices, 0, self::MAX_NOTICES, true );
		ksort( $keep );
		return array_values( $keep );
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
	 * 頁面上不帶框的紅字（純函式）：YS CART 3.0.5 起，錯誤與中止處理的說明改成不帶框的紅字段落
	 * （YSAdminTextPartial 的 `<p class="text-danger mb-0">`，重做頁是 text-danger-emphasis），或不帶框的一行
	 * （`<div class="ysca-notice-line text-danger">`，1.4.8 起讀）。notices() 也收（tone＝danger），這裡只回字句。
	 * 不收庫存那幾行（data-ys-ec-stock-conflict，另外由 stock_notes() 處理）、自己或外層藏起來的
	 * （hidden、d-none、visually-hidden、沒有打開的視窗）、<template> 裡的（例如商品編輯頁「重新產生規格」確認視窗的樣板）、YS CART 的常駐通知。
	 * 舊版沒有這種寫法，回空陣列。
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
		$xpath = new \DOMXPath( $dom );
		foreach ( $xpath->query( '//' . self::RED_LINE . '|//' . self::LINE . '[' . self::RED_CLASS . ']' ) ?: [] as $node ) {
			if ( ! $node instanceof \DOMElement || ! self::shown( $node, true ) || $xpath->evaluate( 'boolean(ancestor-or-self::*[@' . self::STANDING . '])', $node ) ) {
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
	 * $line 為 true（紅字段落、不帶框的一行）時再看 d-none、visually-hidden，而且外層也一起看（藏起來的區塊裡的段落不是這次的結果）；
	 * 1.4.8 起沒有打開的 <dialog>、視窗（modal）與側邊面板（offcanvas）裡的也不算。
	 *
	 * @param \DOMElement $node 節點。
	 * @param bool        $line 是不是紅字段落或不帶框的一行。
	 */
	private static function shown( \DOMElement $node, bool $line ): bool {
		for ( $p = $node; $p instanceof \DOMElement; $p = $p->parentNode ) {
			$tag = strtolower( $p->nodeName );
			if ( 'template' === $tag ) {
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
			if ( $line && ( 'dialog' === $tag
				? ! $p->hasAttribute( 'open' )
				: ( false !== strpos( $class, ' modal ' ) || false !== strpos( $class, ' offcanvas ' ) ) && false === strpos( $class, ' show ' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 節點在不在 <template> 裡。
	 *
	 * @param \DOMElement $node 節點。
	 */
	private static function in_template( \DOMElement $node ): bool {
		for ( $p = $node; $p instanceof \DOMElement; $p = $p->parentNode ) {
			if ( 'template' === strtolower( $p->nodeName ) ) {
				return true;
			}
		}
		return false;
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
	 * 全部紅字接成一段（純函式，1.5.0）：有的設定頁最上面只說「請修正標示的欄位」，真正的原因寫在各個欄位旁邊。
	 *
	 * @param array<int, array{tone:string, text:string}> $notices 提示。
	 */
	public static function red_text( array $notices ): string {
		$red = array_unique( array_column( array_filter( $notices, static fn( $n ) => 'danger' === $n['tone'] ), 'text' ) );
		$out = '';
		foreach ( array_slice( $red, 0, self::RED_LINES ) as $text ) {
			$out .= ( '' === $out || 1 === preg_match( '/[。！？.!?）」]$/u', $out ) ? '' : '；' ) . $text;
		}
		return mb_strlen( $out ) > self::RED_LENGTH ? mb_substr( $out, 0, self::RED_LENGTH ) . '…' : $out;
	}

	/**
	 * 最能說明「為什麼沒有改到」的一則（純函式，1.4.8）：先紅字，再提醒，再說明；「已儲存」那句不是原因，不算，
	 * 除非它自己也說了哪些沒有存（NOT_SAVED），那就排在說明前面。first_text() 只照頁面順序，前面的說明文字會蓋過後面的提醒。
	 *
	 * @param array<int, array{tone:string, text:string}> $notices 提示。
	 */
	public static function reason( array $notices ): string {
		$partly = array_values( array_filter( $notices, static fn( $n ) => 'success' === $n['tone'] && 1 === preg_match( self::NOT_SAVED, $n['text'] ) ) );
		foreach ( [ 'danger', 'warning', 'success', 'info', 'neutral' ] as $tone ) {
			$text = 'danger' === $tone ? self::red_text( $notices ) : self::first_text( 'success' === $tone ? $partly : $notices, [ $tone ] );
			if ( '' !== $text ) {
				return $text;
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
