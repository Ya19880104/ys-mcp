<?php
/**
 * 用網頁程式存檔的設定頁（1.5.0）
 *
 * 有些設定頁按「儲存」時不是送出表單：頁面上的 JS 把欄位整理成一份資料，再呼叫後台 REST 或 admin-ajax（分潤設定、分潤主等級、進階搜尋、
 * 限制規則、AI 設置、聊天按鈕）。這些欄位常常沒有 name，或整張清單由 JS 畫出來。
 * 每一頁一個類別，先把那一頁整理成跟一般設定頁一樣的表單（欄位名、標題、說明、選項、現值），讀取、核准單、核對都用同一套；
 * 送出時照那一頁的 JS 組資料、走同一支後台 API，權限與驗證都由 YS CART 或附加外掛自己做。有沒有改到，一樣重開頁面讀回來比。
 *
 * 每個類別要有 form()、save()；有很多筆的多一個 items()，存之前要一起看好幾個欄位的多一個 error()，存的是代號的多一個 names()，
 * 看欄位看不出整體意思的多一個 notes()。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartAppForms {

	/** 整理出來的表單的 id。 */
	public const FORM_ID = 'ys-mcp-app-form';

	/** 區塊代碼 => 處理那一頁的類別。 */
	private const PAGES = [
		'affiliate'         => YSCartAffiliateForm::class,
		'affiliate_tier'    => YSCartAffiliateTierForm::class,
		'smart_search'      => YSCartSearchForm::class,
		'restriction_rules' => YSCartRuleForm::class,
		'ai_settings'       => YSCartAiForm::class,
		'chat_widgets'      => YSCartChatForm::class,
	];

	/**
	 * 這個區塊是不是用網頁程式存檔的。
	 *
	 * @param string $key 區塊代碼。
	 */
	public static function has( string $key ): bool {
		return isset( self::PAGES[ $key ] );
	}

	/**
	 * 打開那一頁，整理成表單。
	 *
	 * @param YSCartAdminSession   $s   工作階段。
	 * @param array<string, mixed> $sec YSCartSettingsLocator::find() 的結果。
	 * @return array{form: YSCartForm, html: string, url: string}|\WP_Error 跟 YSCartAdmin::load_form() 一樣。
	 */
	public static function load( YSCartAdminSession $s, array $sec ) {
		$page = YSCartAdmin::open( $s, $sec['path'] );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$form = self::PAGES[ $sec['key'] ]::form( $page, $sec );
		if ( is_wp_error( $form ) ) {
			return $form;
		}
		return null === $form ? YSCartAdmin::form_missing( $page['html'] ) : [ 'form' => $form ] + $page;
	}

	/**
	 * 填好、送出。
	 *
	 * @param YSCartAdminSession   $s      工作階段。
	 * @param array<string, mixed> $sec    區塊。
	 * @param callable             $mutate function( YSCartForm $form, string $html ): true|WP_Error。
	 * @return array<string, mixed>|\WP_Error 跟 YSCartFormOps::submit_form() 一樣。
	 */
	public static function submit( YSCartAdminSession $s, array $sec, callable $mutate ) {
		$page = self::load( $s, $sec );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$before = self::values( $page['form'] );
		$ok     = $mutate( $page['form'], $page['html'] );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$after   = self::values( $page['form'] );
		$changed = array_filter( $after, static fn( $value, string $name ): bool => ! array_key_exists( $name, $before ) || $before[ $name ] !== $value, ARRAY_FILTER_USE_BOTH );
		$notices = self::PAGES[ $sec['key'] ]::save( $s, $sec, $page, $after, $changed );
		return is_wp_error( $notices ) ? $notices : [
			'code'      => 200,
			'final_url' => '',
			'query'     => [],
			'notices'   => $notices,
			'before'    => [],
			'html'      => '',
		];
	}

	/**
	 * 有哪幾筆。
	 *
	 * @param YSCartAdminSession   $s   工作階段。
	 * @param array<string, mixed> $sec 區塊。
	 * @return array<int, array{item: string, label: string}>|\WP_Error
	 */
	public static function items( YSCartAdminSession $s, array $sec ) {
		if ( ! method_exists( self::PAGES[ $sec['key'] ], 'items' ) ) {
			return [];
		}
		$page = YSCartAdmin::open( $s, 'admin.php?page=' . $sec['page'] );
		return is_wp_error( $page ) ? $page : self::PAGES[ $sec['key'] ]::items( $page['html'] );
	}

	/**
	 * 要一起看好幾個欄位才知道對不對的（純函式）：限制規則的條件跟值、預設服務商跟模型。
	 *
	 * @param string               $key     區塊代碼。
	 * @param array<string, mixed> $changes 要改的欄位。
	 * @param array<string, mixed> $memo    { fields, new }：每個欄位的說明與現值。
	 */
	public static function error( string $key, array $changes, array $memo ): ?\WP_Error {
		$why = self::has( $key ) && method_exists( self::PAGES[ $key ], 'error' ) ? self::PAGES[ $key ]::error( $changes, $memo ) : null;
		return null === $why ? null : new \WP_Error( 'ys_mcp_yscart_bad_value', $why );
	}

	/**
	 * 欄位存的是代號時，核准單上寫名稱：回傳 值 => 顯示的字。
	 *
	 * @param string               $key    區塊代碼。
	 * @param string               $name   欄位名。
	 * @param array<int, mixed>    $values 舊值與新值。
	 * @param array<string, mixed> $plan   計畫。
	 * @return array<string, string>
	 */
	public static function names( string $key, string $name, array $values, array $plan ): array {
		return self::has( $key ) && method_exists( self::PAGES[ $key ], 'names' ) ? self::PAGES[ $key ]::names( $name, array_filter( array_map( [ YSCartForm::class, 'scalar' ], $values ), 'strlen' ), $plan ) : [];
	}

	/**
	 * 核准單上的灰字說明：改完之後整條規則是什麼意思。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @return string[]
	 */
	public static function notes( array $plan ): array {
		$key = $plan['section']['key'];
		return self::has( $key ) && method_exists( self::PAGES[ $key ], 'notes' ) ? self::PAGES[ $key ]::notes( $plan ) : [];
	}

	/* ───────────── 各頁共用 ───────────── */

	/**
	 * 把頁面的一塊包成表單（純函式）：頁面本來沒有表單，欄位名由 $name 決定；$name 回空字串的欄位不要。
	 *
	 * @param array{html: string, url: string} $page  頁面。
	 * @param string                           $root  那一塊的 XPath。
	 * @param callable                         $name  function( DOMElement $el ): string。
	 * @param string                           $extra 另外加進去的 HTML（JS 才畫出來的清單）。
	 */
	public static function wrap( array $page, string $root, callable $name, string $extra = '' ): ?YSCartForm {
		$dom = YSCartForm::dom( $page['html'] );
		if ( null === $dom ) {
			return null;
		}
		$xpath = new \DOMXPath( $dom );
		$box   = $xpath->query( $root );
		$box   = $box && $box->length > 0 ? $box->item( 0 ) : null;
		if ( ! $box instanceof \DOMElement ) {
			return null;
		}
		foreach ( $xpath->query( './/input|.//select|.//textarea|.//button', $box ) ?: [] as $el ) {
			$to = $el instanceof \DOMElement ? $name( $el ) : '';
			if ( '' === $to ) {
				$el->removeAttribute( 'name' );
			} else {
				$el->setAttribute( 'name', $to );
			}
		}
		$form = $dom->createElement( 'form' );
		$form->setAttribute( 'id', self::FORM_ID );
		$box->parentNode->replaceChild( $form, $box );
		$form->appendChild( $box );
		$more = '' === $extra ? null : YSCartForm::dom( '<div id="ys-mcp-app-more">' . $extra . '</div>' );
		$more = null === $more ? null : $more->getElementById( 'ys-mcp-app-more' );
		if ( null !== $more ) {
			$form->appendChild( $dom->importNode( $more, true ) );
		}
		return YSCartForm::from_dom( $dom, $page['url'], [ 'id' => self::FORM_ID ] );
	}

	/**
	 * 從資料畫出一張表單（純函式）：整頁都由 JS 畫的。
	 *
	 * @param string $html 欄位的 HTML（用 field()、check()… 產生）。
	 * @param string $url  頁面網址。
	 */
	public static function made( string $html, string $url ): ?YSCartForm {
		$form = YSCartForm::from_html( '<form id="' . self::FORM_ID . '">' . $html . '</form>', $url, [ 'id' => self::FORM_ID ] );
		return $form instanceof YSCartForm ? $form : null;
	}

	/**
	 * HTML 跳脫：文字裡本來就有的 &amp; 也要照原樣讀回來，不能用 esc_attr()（它不會再跳脫一次）。
	 *
	 * @param string $text 文字。
	 */
	public static function e( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * 一組欄位（標題會變成 area）。
	 *
	 * @param string $title 標題。
	 * @param string $body  欄位的 HTML。
	 */
	public static function section( string $title, string $body ): string {
		return '<section><h2>' . self::e( $title ) . '</h2>' . $body . '</section>';
	}

	/**
	 * 一般輸入框。
	 *
	 * @param string               $name  欄位名。
	 * @param string               $label 標題。
	 * @param string               $value 現值。
	 * @param array<string, mixed> $attrs 屬性（true＝只有名稱的屬性）。
	 * @param string               $hint  說明。
	 */
	public static function text( string $name, string $label, string $value, array $attrs = [], string $hint = '' ): string {
		return self::box( $label, '<input name="' . self::e( $name ) . '" value="' . self::e( $value ) . '"' . self::attrs( $attrs + [ 'type' => 'text' ] ) . '>', $hint );
	}

	/**
	 * 開關。
	 *
	 * @param string $name  欄位名。
	 * @param string $label 標題。
	 * @param bool   $on    現在是不是開的。
	 * @param string $hint  說明。
	 */
	public static function toggle( string $name, string $label, bool $on, string $hint = '' ): string {
		return self::box( $label, '<input type="checkbox" name="' . self::e( $name ) . '" value="1"' . ( $on ? ' checked' : '' ) . '>', $hint );
	}

	/**
	 * 下拉選單。現在的值不在選項裡的，補一個選項（不然會變成第一個，送出時就改掉了）。
	 *
	 * @param string                                                          $name    欄位名。
	 * @param string                                                          $label   標題。
	 * @param array<string, string|array{label: string, info?: string, off?: bool}> $options 選項值 => 名稱，或 { label, info 說明, off 不能選 }。
	 * @param string                                                          $value   現值。
	 * @param string                                                          $hint    說明。
	 */
	public static function pick( string $name, string $label, array $options, string $value, string $hint = '' ): string {
		$out = isset( $options[ $value ] ) ? '' : '<option value="' . self::e( $value ) . '" selected>' . self::e( '' === $value ? '（沒有選）' : $value . '（清單上沒有）' ) . '</option>';
		foreach ( $options as $id => $one ) {
			$one  = is_array( $one ) ? $one : [ 'label' => $one ];
			$out .= '<option value="' . self::e( (string) $id ) . '"' . ( (string) $id === $value ? ' selected' : '' ) . ( ! empty( $one['off'] ) && (string) $id !== $value ? ' disabled' : '' ) . ( isset( $one['info'] ) ? ' title="' . self::e( $one['info'] ) . '"' : '' ) . '>' . self::e( $one['label'] ) . '</option>';
		}
		return self::box( $label, '<select name="' . self::e( $name ) . '">' . $out . '</select>', $hint );
	}

	/**
	 * 一格：標題、輸入框、說明。
	 *
	 * @param string $label 標題。
	 * @param string $input 輸入框的 HTML。
	 * @param string $hint  說明。
	 */
	public static function box( string $label, string $input, string $hint = '' ): string {
		return '<div class="ysca-field"><span class="ysca-field__label">' . self::e( $label ) . '</span>' . $input . ( '' !== $hint ? '<p class="ysca-field__hint">' . self::e( $hint ) . '</p>' : '' ) . '</div>';
	}

	/**
	 * 屬性。
	 *
	 * @param array<string, mixed> $attrs 屬性名 => 值；true＝只有名稱，null、false＝不要。
	 */
	private static function attrs( array $attrs ): string {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			$out .= null === $value || false === $value ? '' : ' ' . $name . ( true === $value ? '' : '="' . self::e( (string) $value ) . '"' );
		}
		return $out;
	}

	/**
	 * 表單上每個欄位現在的值（純函式）：開關是 true／false，多選是陣列，其他是字串。
	 *
	 * @param YSCartForm $form 表單。
	 * @return array<string, bool|string|string[]>
	 */
	public static function values( YSCartForm $form ): array {
		$out = [];
		foreach ( $form->names() as $name ) {
			$f = $form->field( $name );
			if ( null === $f || in_array( $f['type'], [ 'submit', 'button', 'image', 'reset', 'file' ], true ) ) {
				continue;
			}
			$out[ $name ] = is_array( $f['value'] ) ? array_values( array_map( 'strval', $f['value'] ) ) : ( is_bool( $f['value'] ) ? $f['value'] : (string) $f['value'] );
		}
		return $out;
	}

	/**
	 * products[limit] 這種欄位名，拆成一層層的資料（純函式）：[ 'products' => [ 'limit' => 6 ] ]。
	 *
	 * @param array<string, mixed> $flat 欄位名 => 值。
	 * @return array<string, mixed>
	 */
	public static function nested( array $flat ): array {
		$out = [];
		foreach ( $flat as $name => $value ) {
			$at = &$out;
			foreach ( explode( '[', str_replace( ']', '', (string) preg_replace( '/\[\]$/', '', (string) $name ) ) ) as $part ) {
				$at[ $part ] = $at[ $part ] ?? [];
				$at          = &$at[ $part ];
			}
			$at = $value;
			unset( $at );
		}
		return $out;
	}

	/**
	 * 一列一列的欄位（rules[0][name]），整理成每一列一組（純函式，照出現順序）。
	 *
	 * @param array<string, mixed> $values 欄位名 => 值。
	 * @param string               $prefix 列的前綴（rules）。
	 * @return array<string, array<string, mixed>> 編號 => { 欄位 => 值 }。
	 */
	public static function by_row( array $values, string $prefix ): array {
		$out = [];
		foreach ( $values as $name => $value ) {
			if ( 1 === preg_match( '/^' . preg_quote( $prefix, '/' ) . '\[([^\[\]]+)\]\[([^\[\]]+)\](?:\[\])?$/D', (string) $name, $hit ) ) {
				$out[ $hit[1] ][ $hit[2] ] = $value;
			}
		}
		return $out;
	}

	/**
	 * 後台 REST 的回應整理成提示（純函式）：哪一格不對，寫後台上的名稱。
	 *
	 * @param array{status:int, ok:bool, data:mixed, message:string, code:string} $res    YSCartRest::call() 的結果。
	 * @param YSCartForm                                                          $form   表單（查欄位名稱）。
	 * @return array<int, array{tone: string, text: string}>
	 */
	public static function said( array $res, YSCartForm $form ): array {
		if ( $res['ok'] ) {
			return [
				[
					'tone' => 'success',
					'text' => '' !== $res['message'] ? $res['message'] : '已儲存。',
				],
			];
		}
		$wrong = [];
		$data  = is_array( $res['data'] ) ? $res['data'] : [];
		foreach ( (array) ( $data['fields'] ?? ( $data['errors'] ?? [] ) ) as $name => $why ) {
			$own     = $form->describe( (string) $name )['title'] ?? '';
			$wrong[] = '「' . ( '' !== $own ? $own : $name ) . '」' . ( is_scalar( $why ) ? (string) $why : '不對' );
		}
		$text = '' !== $res['message'] ? $res['message'] : 'YS CART 沒有說原因（HTTP ' . $res['status'] . ( '' !== $res['code'] ? '，' . $res['code'] : '' ) . '）。';
		return [
			[
				'tone' => 'danger',
				'text' => rtrim( $text, '。' ) . ( [] !== $wrong ? '：' . implode( '；', array_slice( $wrong, 0, 8 ) ) : '' ) . '。',
			],
		];
	}
}
