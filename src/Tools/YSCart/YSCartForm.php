<?php
/**
 * 後台表單：從 YS CART 後台頁面的 HTML 解析出一張表單，照瀏覽器的規則算出「送出時的欄位」，並在上面改值
 *
 * 規則（HTML 規格的 form data set，簡化版）：
 * - 收 input、select、textarea、button；表單外但帶 form="這張表單 id" 的也收。<template> 裡的（JS 複製用的樣板）不收。
 * - disabled（含在 disabled 的 fieldset 裡）不送；沒有 name 不送。
 * - checkbox／radio 只送勾選的（沒有 value 送 on）；select 單選送選中的（沒有選中送第一個可選的），多選送全部選中的。
 * - submit／image／button 只有「按下去的那顆」才送；file 不送（工具不上傳檔案，圖片用網址或媒體庫 ID）。
 *
 * 我們不跑 JS：只有伺服器端輸出的欄位才看得到。各工具在送出前用 require() 確認自己要的欄位都在，
 * 少一個就拒絕（避免 handler 把「沒送」當成清空）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartForm {

	/** 不送的 input 類型。 */
	private const SKIP_TYPES = [ 'file', 'reset' ];

	/** 只有被按下才送的類型。 */
	private const BUTTON_TYPES = [ 'submit', 'image', 'button' ];

	/** 送出網址（絕對網址）。 */
	public string $action = '';

	/** 送出方法（get／post）。 */
	public string $method = 'post';

	/** 表單所在頁面網址（Referer 用）。 */
	public string $page_url = '';

	/** 表單 id（沒有就空字串）。 */
	public string $id = '';

	/**
	 * 欄位（文件順序）。
	 *
	 * @var array<int, array{name:string, tag:string, type:string, value:string, checked:bool, disabled:bool, multiple:bool, options:array<int, array{value:string, label:string, selected:bool, disabled:bool}>, label:string}>
	 */
	public array $controls = [];

	/**
	 * JS 複製用的樣板列欄位（<template> 裡、或 data-*-template 屬性裡的 HTML）：regex → 欄位原型。
	 * 新增一列（例如新規格、新規則）時，欄位名要符合樣板（佔位字換成新的索引），值的檢查照樣板的類型與選項。
	 *
	 * @var array<string, array{name:string, tag:string, type:string, value:string, checked:bool, disabled:bool, multiple:bool, options:array<int, array{value:string, label:string, selected:bool, disabled:bool}>, label:string}>
	 */
	public array $row_templates = [];

	/** 樣板欄位名裡的佔位字（__YS_VI__、__i__、__INDEX__、{{index}}…）。 */
	private const PLACEHOLDER = '/__[A-Za-z][A-Za-z0-9_]*?__|\{\{\s*[A-Za-z_]+\s*\}\}/';

	/** 頁面上的表單讀不到（textarea 前處理的正則跑不完、或 HTML 載不進 DOM）的錯誤碼。 */
	public const UNREADABLE = 'ys_mcp_yscart_form_unreadable';

	/* ───────────── 解析 ───────────── */

	/**
	 * 從頁面 HTML 找出一張表單。
	 *
	 * 1.4.0 複審：頁面讀不到時回錯誤，不退回直接用 libxml 解析原始 HTML——那樣 textarea 裡沒轉義的 HTML 會被拆成元素，
	 * 讀到的描述只剩純文字，整張表單送回去時描述就被蓋成純文字。
	 *
	 * @param string               $html     頁面 HTML。
	 * @param string               $page_url 頁面網址。
	 * @param array<string, mixed> $match    has_field（表單裡要有這個欄位名，可以是陣列＝全部都要有）、id、action_contains。
	 * @return self|\WP_Error|null 找不到回 null；頁面讀不到回 WP_Error（UNREADABLE），呼叫端不能送出。
	 */
	public static function from_html( string $html, string $page_url, array $match ) {
		$dom = self::form_dom( $html );
		if ( ! $dom instanceof \DOMDocument ) {
			return $dom;
		}
		$xpath = new \DOMXPath( $dom );
		foreach ( $dom->getElementsByTagName( 'form' ) as $form ) {
			if ( ! $form instanceof \DOMElement || self::in_template( $form ) ) {
				continue;
			}
			$candidate = self::build( $form, $xpath, $page_url );
			if ( $candidate->matches( $match ) ) {
				$candidate->collect_templates( $dom, $xpath );
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * 收集頁面上的樣板列欄位（只收名稱裡有佔位字的）。
	 *
	 * @param \DOMDocument $dom   DOM。
	 * @param \DOMXPath    $xpath XPath。
	 */
	private function collect_templates( \DOMDocument $dom, \DOMXPath $xpath ): void {
		$sources = [];
		foreach ( $dom->getElementsByTagName( 'template' ) as $tpl ) {
			if ( $tpl instanceof \DOMElement ) {
				$sources[] = [ $xpath, $tpl ];
			}
		}
		foreach ( $xpath->query( '//*[@*[contains(name(), "template")]]' ) ?: [] as $el ) {
			if ( ! $el instanceof \DOMElement ) {
				continue;
			}
			foreach ( $el->attributes as $attr ) {
				$val = (string) $attr->value;
				if ( 0 === strpos( (string) $attr->name, 'data-' ) && false !== strpos( (string) $attr->name, 'template' ) && false !== strpos( $val, '<' ) ) {
					$sub = self::dom( '<div id="ys-mcp-tpl">' . $val . '</div>' );
					if ( null !== $sub ) {
						$sub_xpath = new \DOMXPath( $sub );
						foreach ( $sub_xpath->query( '//*[@id="ys-mcp-tpl"]' ) ?: [] as $root ) {
							$sources[] = [ $sub_xpath, $root ];
						}
					}
				}
			}
		}
		foreach ( $sources as [ $sx, $root ] ) {
			$proto = self::build_controls( $root, $sx );
			foreach ( $proto as $c ) {
				if ( 1 !== preg_match( self::PLACEHOLDER, $c['name'] ) ) {
					continue;
				}
				$regex = self::template_regex( $c['name'] );
				if ( ! isset( $this->row_templates[ $regex ] ) ) {
					$c['disabled']                 = false;
					$this->row_templates[ $regex ] = $c;
				}
			}
		}
	}

	/**
	 * 樣板欄位名 → regex（佔位字換成索引）。
	 *
	 * @param string $name 樣板欄位名。
	 */
	public static function template_regex( string $name ): string {
		$parts = preg_split( self::PLACEHOLDER, $name );
		$parts = is_array( $parts ) ? $parts : [ $name ];
		return '/^' . implode( '([A-Za-z0-9_-]{1,40})', array_map( static fn( $p ) => preg_quote( $p, '/' ), $parts ) ) . '$/';
	}

	/**
	 * 這個欄位名符合哪個樣板（沒有回 null）。
	 *
	 * @param string $name 欄位名。
	 * @return array<string, mixed>|null
	 */
	public function template_for( string $name ): ?array {
		foreach ( $this->row_templates as $regex => $proto ) {
			if ( 1 === preg_match( $regex, $name ) ) {
				return $proto;
			}
		}
		return null;
	}

	/**
	 * 把 HTML 載成 DOM（UTF-8；吞掉 libxml 的警告），給只讀頁面文字的地方用（提示、wp_die 訊息、樣板列）。
	 *
	 * textarea 前處理跑不完時回 null，不退回原始 HTML：textarea 裡沒轉義的標籤（例如描述裡的 <div class="notice">）
	 * 會被當成頁面元素。提示讀不到時，各寫入工具照常靠讀回資料判斷結果。
	 *
	 * @param string $html HTML。
	 */
	public static function dom( string $html ): ?\DOMDocument {
		if ( '' === trim( $html ) || ! class_exists( '\DOMDocument' ) ) {
			return null;
		}
		$prepared = self::textarea_rcdata( $html );
		return null === $prepared ? null : self::load( $prepared );
	}

	/**
	 * 表單用的 DOM：textarea 前處理跑不完、或載不進 DOM 都回錯誤（不退回原始 HTML）。空頁面或沒有 DOM 擴充回 null（＝找不到表單）。
	 *
	 * @param string $html 頁面 HTML。
	 * @return \DOMDocument|\WP_Error|null
	 */
	private static function form_dom( string $html ) {
		if ( '' === trim( $html ) || ! class_exists( '\DOMDocument' ) ) {
			return null;
		}
		$prepared = self::textarea_rcdata( $html );
		if ( null === $prepared ) {
			return new \WP_Error( self::UNREADABLE, '讀不到 YS CART 後台頁面上的表單：頁面裡多行文字欄位的內容超過解析上限（' . preg_last_error_msg() . '），沒辦法照原樣送回，這張表單沒有送出。' );
		}
		$dom = self::load( $prepared );
		return null !== $dom ? $dom : new \WP_Error( self::UNREADABLE, '讀不到 YS CART 後台頁面上的表單：頁面 HTML 載入失敗，這張表單沒有送出。' );
	}

	/**
	 * libxml 載入（已做過 textarea 前處理的 HTML）。
	 *
	 * @param string $html HTML。
	 */
	private static function load( string $html ): ?\DOMDocument {
		$dom      = new \DOMDocument();
		$internal = libxml_use_internal_errors( true );
		$ok       = $dom->loadHTML( '<?xml encoding="UTF-8"?>' . $html, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $internal );
		return $ok ? $dom : null;
	}

	/**
	 * textarea 的內容照瀏覽器的規則當純文字（RCDATA：到第一個 </textarea 為止，只解實體、不拆標籤）。
	 *
	 * 1.4.0：libxml 的 HTML 解析器會把 textarea 裡沒轉義的 <p>、<strong> 拆成子元素，textContent 只剩文字。
	 * YS CART 商品編輯頁的描述是 wp_editor，連線不是瀏覽器時（我們的 loopback）WordPress 不開視覺編輯器、內容不轉義，
	 * 表單原樣送回去時描述的 HTML 會整個被拿掉。這裡先把 textarea 內容裡的 < 換成 &lt;（實體照留，交給 DOM 解碼，
	 * 結果與瀏覽器相同）；script、style、註解裡出現的 <textarea 字串不動。
	 *
	 * @param string $html 頁面 HTML。
	 * @return string|null 正則跑不完（回溯上限、JIT 堆疊上限）回 null，由呼叫端拒收，不退回原始 HTML。
	 */
	private static function textarea_rcdata( string $html ): ?string {
		if ( false === stripos( $html, '<textarea' ) ) {
			return $html;
		}
		$out = preg_replace_callback(
			'~<script\b.*?</script\s*>|<style\b.*?</style\s*>|<!--.*?-->|(<textarea\b[^>]*>)(.*?)(</textarea\s*>)~is',
			static fn( array $m ): string => isset( $m[1] ) && '' !== $m[1] ? $m[1] . str_replace( '<', '&lt;', (string) $m[2] ) . $m[3] : $m[0],
			$html
		);
		return is_string( $out ) ? $out : null;
	}

	/**
	 * 是否在 <template> 裡。
	 *
	 * @param \DOMNode $node 節點。
	 */
	private static function in_template( \DOMNode $node ): bool {
		for ( $p = $node->parentNode; null !== $p; $p = $p->parentNode ) {
			if ( $p instanceof \DOMElement && 'template' === strtolower( $p->tagName ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 是否在 disabled 的 fieldset 裡。
	 *
	 * @param \DOMElement $el 元素。
	 */
	private static function in_disabled_fieldset( \DOMElement $el ): bool {
		for ( $p = $el->parentNode; null !== $p; $p = $p->parentNode ) {
			if ( $p instanceof \DOMElement && 'fieldset' === strtolower( $p->tagName ) && $p->hasAttribute( 'disabled' ) ) {
				return true;
			}
			if ( $p instanceof \DOMElement && 'form' === strtolower( $p->tagName ) ) {
				return false;
			}
		}
		return false;
	}

	/**
	 * 解析一張表單。
	 *
	 * @param \DOMElement $form     form 元素。
	 * @param \DOMXPath   $xpath    XPath。
	 * @param string      $page_url 頁面網址。
	 */
	private static function build( \DOMElement $form, \DOMXPath $xpath, string $page_url ): self {
		$self           = new self();
		$self->page_url = $page_url;
		$self->id       = (string) $form->getAttribute( 'id' );
		$self->method   = 'get' === strtolower( trim( (string) $form->getAttribute( 'method' ) ) ) ? 'get' : 'post';
		$action         = trim( html_entity_decode( (string) $form->getAttribute( 'action' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$self->action   = self::absolute( '' === $action ? $page_url : $action, $page_url );

		$nodes = [];
		foreach ( $xpath->query( './/input|.//select|.//textarea|.//button', $form ) ?: [] as $el ) {
			$nodes[] = $el;
		}
		if ( '' !== $self->id ) {
			$quoted = '"' . str_replace( '"', '', $self->id ) . '"';
			foreach ( $xpath->query( '//input[@form=' . $quoted . ']|//select[@form=' . $quoted . ']|//textarea[@form=' . $quoted . ']|//button[@form=' . $quoted . ']' ) ?: [] as $el ) {
				$nodes[] = $el;
			}
			// 依文件順序排（表單外的欄位插回正確位置）。
			usort( $nodes, static fn( \DOMNode $a, \DOMNode $b ): int => $a->getLineNo() <=> $b->getLineNo() );
		}
		$labels = self::labels( $xpath );
		$seen   = [];
		foreach ( $nodes as $el ) {
			if ( ! $el instanceof \DOMElement || isset( $seen[ spl_object_id( $el ) ] ) || self::in_template( $el ) ) {
				continue;
			}
			$seen[ spl_object_id( $el ) ] = true;
			$owner = (string) $el->getAttribute( 'form' );
			if ( '' !== $owner && $owner !== $self->id ) {
				continue; // 屬於別張表單
			}
			$control = self::control_from( $el, $xpath, $labels );
			if ( null !== $control ) {
				$self->controls[] = $control;
			}
		}
		return $self;
	}

	/**
	 * 某個節點底下的欄位（樣板用；不檢查 template）。
	 *
	 * @param \DOMNode  $root  根節點。
	 * @param \DOMXPath $xpath XPath。
	 * @return array<int, array<string, mixed>>
	 */
	private static function build_controls( \DOMNode $root, \DOMXPath $xpath ): array {
		$labels = self::labels( $xpath );
		$out    = [];
		foreach ( $xpath->query( './/input|.//select|.//textarea', $root ) ?: [] as $el ) {
			if ( $el instanceof \DOMElement ) {
				$control = self::control_from( $el, $xpath, $labels, true );
				if ( null !== $control ) {
					$out[] = $control;
				}
			}
		}
		return $out;
	}

	/**
	 * 一個元素 → 欄位描述（沒有 name 回 null）。
	 *
	 * @param \DOMElement           $el     元素。
	 * @param \DOMXPath             $xpath  XPath。
	 * @param array<string, string> $labels   label 對照。
	 * @param bool                  $template 是否在樣板裡（樣板欄位可以用 data-ys-ec-name 當名稱）。
	 * @return array<string, mixed>|null
	 */
	private static function control_from( \DOMElement $el, \DOMXPath $xpath, array $labels, bool $template = false ): ?array {
		$name = (string) $el->getAttribute( 'name' );
		if ( '' === $name && $template ) {
			$name = (string) $el->getAttribute( 'data-ys-ec-name' ); // 頁籤樣板用 data-ys-ec-name 存欄位名。
		}
		if ( '' === $name ) {
			return null;
		}
		{
			$tag     = strtolower( $el->tagName );
			$type    = 'input' === $tag ? strtolower( trim( (string) $el->getAttribute( 'type' ) ) ) : ( 'button' === $tag ? strtolower( trim( (string) ( $el->getAttribute( 'type' ) ?: 'submit' ) ) ) : $tag );
			$type    = '' === $type ? 'text' : $type;
			$control = [
				'name'     => $name,
				'tag'      => $tag,
				'type'     => $type,
				'value'    => '',
				'checked'  => false,
				'disabled' => $el->hasAttribute( 'disabled' ) || self::in_disabled_fieldset( $el ),
				'multiple' => false,
				'options'  => [],
				'label'    => self::label_for( $el, $labels ),
			];
			if ( 'select' === $tag ) {
				$control['multiple'] = $el->hasAttribute( 'multiple' );
				foreach ( $xpath->query( './/option', $el ) ?: [] as $opt ) {
					if ( ! $opt instanceof \DOMElement ) {
						continue;
					}
					$text                 = trim( preg_replace( '/\s+/u', ' ', (string) $opt->textContent ) ?? '' );
					$control['options'][] = [
						'value'    => $opt->hasAttribute( 'value' ) ? (string) $opt->getAttribute( 'value' ) : $text,
						'label'    => $text,
						'selected' => $opt->hasAttribute( 'selected' ),
						'disabled' => $opt->hasAttribute( 'disabled' ),
					];
				}
			} elseif ( 'textarea' === $tag ) {
				$control['value'] = (string) $el->textContent;
			} else {
				$control['value']   = $el->hasAttribute( 'value' ) ? (string) $el->getAttribute( 'value' ) : ( in_array( $type, [ 'checkbox', 'radio' ], true ) ? 'on' : '' );
				$control['checked'] = $el->hasAttribute( 'checked' );
			}
			return $control;
		}
	}

	/**
	 * label[for] 對照。
	 *
	 * @param \DOMXPath $xpath XPath。
	 * @return array<string, string>
	 */
	private static function labels( \DOMXPath $xpath ): array {
		$out = [];
		foreach ( $xpath->query( '//label[@for]' ) ?: [] as $label ) {
			if ( $label instanceof \DOMElement ) {
				$text = trim( preg_replace( '/\s+/u', ' ', (string) $label->textContent ) ?? '' );
				if ( '' !== $text ) {
					$out[ (string) $label->getAttribute( 'for' ) ] = mb_substr( $text, 0, 120 );
				}
			}
		}
		return $out;
	}

	/**
	 * 欄位的說明文字。
	 *
	 * @param \DOMElement           $el     元素。
	 * @param array<string, string> $labels label 對照。
	 */
	private static function label_for( \DOMElement $el, array $labels ): string {
		$id = (string) $el->getAttribute( 'id' );
		if ( '' !== $id && isset( $labels[ $id ] ) ) {
			return $labels[ $id ];
		}
		for ( $p = $el->parentNode; null !== $p; $p = $p->parentNode ) {
			if ( $p instanceof \DOMElement && 'label' === strtolower( $p->tagName ) ) {
				return mb_substr( trim( preg_replace( '/\s+/u', ' ', (string) $p->textContent ) ?? '' ), 0, 120 );
			}
			if ( $p instanceof \DOMElement && 'form' === strtolower( $p->tagName ) ) {
				break;
			}
		}
		foreach ( [ 'aria-label', 'placeholder', 'title' ] as $attr ) {
			$v = trim( (string) $el->getAttribute( $attr ) );
			if ( '' !== $v ) {
				return mb_substr( $v, 0, 120 );
			}
		}
		return '';
	}

	/**
	 * 相對網址轉絕對網址。
	 *
	 * @param string $url  網址。
	 * @param string $base 基準網址。
	 */
	public static function absolute( string $url, string $base ): string {
		if ( 1 === preg_match( '#^https?://#i', $url ) ) {
			return $url;
		}
		$b = wp_parse_url( $base );
		if ( ! is_array( $b ) ) {
			return $url;
		}
		$origin = (string) ( $b['scheme'] ?? 'https' ) . '://' . (string) ( $b['host'] ?? '' ) . ( isset( $b['port'] ) ? ':' . (int) $b['port'] : '' );
		if ( 0 === strpos( $url, '//' ) ) {
			return (string) ( $b['scheme'] ?? 'https' ) . ':' . $url;
		}
		if ( 0 === strpos( $url, '/' ) ) {
			return $origin . $url;
		}
		if ( 0 === strpos( $url, '?' ) ) {
			return $origin . (string) ( $b['path'] ?? '/' ) . $url;
		}
		$dir = (string) ( $b['path'] ?? '/' );
		$dir = substr( $dir, 0, (int) strrpos( $dir, '/' ) + 1 );
		return $origin . $dir . $url;
	}

	/**
	 * 這張表單符不符合條件。
	 *
	 * @param array<string, mixed> $match 條件。
	 */
	public function matches( array $match ): bool {
		if ( isset( $match['id'] ) && (string) $match['id'] !== $this->id ) {
			return false;
		}
		if ( isset( $match['action_contains'] ) && false === strpos( $this->action, (string) $match['action_contains'] ) ) {
			return false;
		}
		if ( isset( $match['method'] ) && strtolower( (string) $match['method'] ) !== strtolower( (string) $this->method ) ) {
			return false;
		}
		foreach ( (array) ( $match['has_field'] ?? [] ) as $name ) {
			if ( ! $this->has( (string) $name ) ) {
				return false;
			}
		}
		return true;
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * 有沒有這個名稱的欄位（不論是否勾選、是否 disabled）。
	 *
	 * @param string $name 欄位名。
	 */
	public function has( string $name ): bool {
		foreach ( $this->controls as $c ) {
			if ( $c['name'] === $name ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 欄位目前「會送出」的值：沒有回 null；一個值回字串；多個（name[]、多選）回陣列。
	 *
	 * @param string $name 欄位名。
	 * @return string|string[]|null
	 */
	public function value( string $name ) {
		$values = [];
		foreach ( $this->pairs() as [ $n, $v ] ) {
			if ( $n === $name ) {
				$values[] = $v;
			}
		}
		if ( [] === $values ) {
			return null;
		}
		return 1 === count( $values ) && '[]' !== substr( $name, -2 ) ? $values[0] : $values;
	}

	/**
	 * 欄位的可選值（select 的 option、checkbox／radio 群組的 value）。
	 *
	 * @param string $name 欄位名。
	 * @return array<int, array{value:string, label:string}>
	 */
	public function choices( string $name ): array {
		$out = [];
		foreach ( $this->controls as $c ) {
			if ( $c['name'] !== $name ) {
				continue;
			}
			if ( 'select' === $c['tag'] ) {
				foreach ( $c['options'] as $o ) {
					if ( ! $o['disabled'] ) {
						$out[] = [ 'value' => $o['value'], 'label' => $o['label'] ];
					}
				}
			} elseif ( in_array( $c['type'], [ 'checkbox', 'radio' ], true ) ) {
				$out[] = [ 'value' => $c['value'], 'label' => $c['label'] ];
			}
		}
		return $out;
	}

	/**
	 * 一個欄位給 AI 看的樣子（canonical 值）：
	 * - 單一 checkbox（可能前面有同名 hidden 當「沒勾送 0」）→ kind=checkbox，value=bool。
	 * - checkbox 群組（name[] 或多個同名）→ kind=checkbox_group，value=勾選值陣列。
	 * - select → select（字串）／select_multiple（陣列）；radio → radio（字串或 null）。
	 * - 其他 → 字串（同名多個時陣列）。
	 *
	 * @param string $name 欄位名。
	 * @return array{name:string, kind:string, type:string, label:string, value:mixed, choices:array<int, array{value:string, label:string}>, disabled:bool}|null
	 */
	public function field( string $name ): ?array {
		$all = array_values( array_filter( $this->controls, static fn( $c ) => $c['name'] === $name ) );
		if ( [] === $all ) {
			return null;
		}
		$boxes = array_values( array_filter( $all, static fn( $c ) => in_array( $c['type'], [ 'checkbox', 'radio' ], true ) ) );
		$main  = [] !== $boxes ? $boxes : $all;
		$first = $main[0];
		$label = '';
		foreach ( $main as $c ) {
			if ( '' !== $c['label'] ) {
				$label = $c['label'];
				break;
			}
		}
		$out = [
			'name'     => $name,
			'kind'     => $first['type'],
			'type'     => $first['type'],
			'label'    => $label,
			'value'    => null,
			'choices'  => [],
			'disabled' => (bool) array_product( array_map( static fn( $c ) => $c['disabled'] ? 1 : 0, $main ) ),
		];
		if ( 'select' === $first['tag'] ) {
			$out['kind']    = $first['multiple'] ? 'select_multiple' : 'select';
			$out['type']    = $out['kind'];
			$picked         = $this->value( $name );
			$out['value']   = $first['multiple'] ? array_values( (array) ( $picked ?? [] ) ) : ( is_array( $picked ) ? (string) end( $picked ) : $picked );
			$out['choices'] = $this->choices( $name );
			return $out;
		}
		if ( 'checkbox' === $first['type'] ) {
			$values         = [];
			foreach ( $main as $c ) {
				if ( $c['checked'] && ! $c['disabled'] ) {
					$values[] = $c['value'];
				}
			}
			$group          = count( $main ) > 1 || '[]' === substr( $name, -2 );
			$out['kind']    = $group ? 'checkbox_group' : 'checkbox';
			$out['value']   = $group ? $values : [] !== $values;
			$out['choices'] = $group ? array_map( static fn( $c ) => [ 'value' => $c['value'], 'label' => $c['label'] ], $main ) : [];
			return $out;
		}
		if ( 'radio' === $first['type'] ) {
			foreach ( $main as $c ) {
				if ( $c['checked'] ) {
					$out['value'] = $c['value'];
				}
			}
			$out['choices'] = array_map( static fn( $c ) => [ 'value' => $c['value'], 'label' => $c['label'] ], $main );
			return $out;
		}
		$out['value'] = count( $main ) > 1 ? array_map( static fn( $c ) => $c['value'], $main ) : $first['value'];
		return $out;
	}

	/**
	 * 兩個 canonical 值是否相同（數字比數值、陣列不管順序、bool 與 1／0 互通）。
	 * 1.4.8：只有一般寫法的數字（100、-1、0.5）才比數值；開頭有 0 或 +、科學記號的，以及兩邊都是整數的照文字比：
	 * 電話、郵遞區號、統編、帳號的 0912… 跟 912… 不是同一個值，位數多的也不會因為浮點數誤判成相同。
	 *
	 * @param mixed $a 值。
	 * @param mixed $b 值。
	 */
	public static function same_value( $a, $b ): bool {
		if ( is_array( $a ) || is_array( $b ) ) {
			$na = array_map( [ self::class, 'scalar' ], (array) ( $a ?? [] ) );
			$nb = array_map( [ self::class, 'scalar' ], (array) ( $b ?? [] ) );
			sort( $na );
			sort( $nb );
			return $na === $nb;
		}
		if ( is_bool( $a ) || is_bool( $b ) ) {
			return self::truthy( $a ) === self::truthy( $b );
		}
		$sa = null === $a ? '' : self::scalar( $a );
		$sb = null === $b ? '' : self::scalar( $b );
		$na = trim( $sa );
		$nb = trim( $sb );
		$is = static fn( string $v ): bool => 1 === preg_match( '/^-?(?:(?:0|[1-9]\d*)(?:\.\d*)?|\.\d+)$/D', $v );
		if ( $is( $na ) && $is( $nb ) ) {
			return ctype_digit( $na ) && ctype_digit( $nb ) ? $na === $nb : abs( (float) $na - (float) $nb ) < 0.000001;
		}
		return str_replace( "\r\n", "\n", $sa ) === str_replace( "\r\n", "\n", $sb );
	}

	/**
	 * 欄位的類型（第一個同名欄位）；沒有回空字串。
	 *
	 * @param string $name 欄位名。
	 */
	public function type_of( string $name ): string {
		foreach ( $this->controls as $c ) {
			if ( $c['name'] === $name ) {
				return 'select' === $c['tag'] ? ( $c['multiple'] ? 'select-multiple' : 'select' ) : $c['type'];
			}
		}
		return '';
	}

	/**
	 * 欄位的說明文字（第一個同名欄位）。
	 *
	 * @param string $name 欄位名。
	 */
	public function label_of( string $name ): string {
		foreach ( $this->controls as $c ) {
			if ( $c['name'] === $name && '' !== $c['label'] ) {
				return $c['label'];
			}
		}
		return '';
	}

	/**
	 * 送出時的欄位（依文件順序）。
	 *
	 * @param array{0:string,1:string}|null $submitter 按下的按鈕 [name, value]；null＝不送任何按鈕。
	 * @return array<int, array{0:string,1:string}>
	 */
	public function pairs( ?array $submitter = null ): array {
		$out        = [];
		$sent_click = false;
		foreach ( $this->controls as $c ) {
			if ( $c['disabled'] ) {
				continue;
			}
			if ( 'select' === $c['tag'] ) {
				$picked = array_values( array_filter( $c['options'], static fn( $o ) => $o['selected'] && ! $o['disabled'] ) );
				if ( ! $c['multiple'] ) {
					if ( [] === $picked ) {
						$first  = array_values( array_filter( $c['options'], static fn( $o ) => ! $o['disabled'] ) );
						$picked = [] === $first ? [] : [ $first[0] ];
					} else {
						$picked = [ end( $picked ) ];
					}
				}
				foreach ( $picked as $o ) {
					$out[] = [ $c['name'], $o['value'] ];
				}
				continue;
			}
			if ( in_array( $c['type'], self::SKIP_TYPES, true ) ) {
				continue;
			}
			if ( in_array( $c['type'], self::BUTTON_TYPES, true ) ) {
				if ( null !== $submitter && ! $sent_click && $c['name'] === $submitter[0] && ( '' === $submitter[1] || $c['value'] === $submitter[1] ) ) {
					$out[]      = [ $c['name'], $c['value'] ];
					$sent_click = true;
				}
				continue;
			}
			if ( in_array( $c['type'], [ 'checkbox', 'radio' ], true ) && ! $c['checked'] ) {
				continue;
			}
			$out[] = [ $c['name'], $c['value'] ];
		}
		if ( null !== $submitter && ! $sent_click && '' !== $submitter[0] ) {
			// 表單上沒有這顆按鈕（例如 JS 產生的）：照瀏覽器送出時的樣子補上。
			$out[] = [ $submitter[0], $submitter[1] ];
		}
		return $out;
	}

	/* ───────────── 改 ───────────── */

	/**
	 * 改一個欄位的值（依欄位類型）：
	 * - 文字類、textarea、hidden：$value 是字串（多個同名欄位時只改第一個；要改全部用陣列）。
	 * - select：字串（單選）或字串陣列（多選）；必須是選項之一。
	 * - checkbox：單一的用 true／false；群組（name[] 或多個同名）用值的陣列＝勾這些、其他不勾。
	 * - radio：字串＝選這個 value。
	 *
	 * @param string $name  欄位名。
	 * @param mixed  $value 新值。
	 * @return true|\WP_Error
	 */
	public function set( string $name, $value ) {
		$idx = [];
		foreach ( $this->controls as $i => $c ) {
			if ( $c['name'] === $name ) {
				$idx[] = $i;
			}
		}
		if ( [] === $idx ) {
			$proto = $this->template_for( $name );
			if ( null === $proto ) {
				return new \WP_Error( 'ys_mcp_yscart_field_missing', "後台表單上沒有「{$name}」這個欄位（可能是這個版本的 YS CART 沒有，或要開某個功能才會出現）。" );
			}
			// 新的一列（後台是 JS 從樣板複製出來的）：照樣板的類型加欄位。
			$proto['name']     = $name;
			$proto['checked']  = false;
			$proto['disabled'] = false;
			$copies            = ( is_array( $value ) && ! in_array( $proto['type'], [ 'checkbox' ], true ) && 'select' !== $proto['tag'] ) ? max( 1, count( $value ) ) : 1;
			for ( $k = 0; $k < $copies; $k++ ) {
				$this->controls[] = $proto;
				$idx[]            = count( $this->controls ) - 1;
			}
			if ( 'select' === $proto['tag'] && [] === $proto['options'] ) {
				return new \WP_Error( 'ys_mcp_yscart_bad_choice', "「{$name}」在後台樣板裡沒有選項，不能新增。" );
			}
		}
		// hidden＋checkbox 同名（「沒勾就送 0」的寫法）：只改 checkbox／radio，hidden 保持原樣。
		$boxes = array_values( array_filter( $idx, fn( $i ) => in_array( $this->controls[ $i ]['type'], [ 'checkbox', 'radio' ], true ) ) );
		if ( [] !== $boxes && count( $boxes ) !== count( $idx ) ) {
			$idx = $boxes;
		}
		$first = $this->controls[ $idx[0] ];
		if ( $first['disabled'] ) {
			return new \WP_Error( 'ys_mcp_yscart_field_disabled', "「{$name}」在後台是不能改的狀態（disabled），YS CART 不會收這個欄位。" );
		}
		$type = $first['type'];

		if ( 'select' === $first['tag'] ) {
			$want  = is_array( $value ) ? array_map( 'strval', $value ) : [ self::scalar( $value ) ];
			$valid = array_map( static fn( $o ) => $o['value'], $first['options'] );
			foreach ( $want as $w ) {
				if ( ! in_array( $w, $valid, true ) ) {
					return new \WP_Error( 'ys_mcp_yscart_bad_choice', "「{$name}」只能選：" . implode( '、', array_slice( $valid, 0, 30 ) ) . '（收到 ' . $w . '）。' );
				}
			}
			if ( ! $first['multiple'] && count( $want ) > 1 ) {
				return new \WP_Error( 'ys_mcp_yscart_bad_choice', "「{$name}」只能選一個。" );
			}
			foreach ( $this->controls[ $idx[0] ]['options'] as $k => $o ) {
				$this->controls[ $idx[0] ]['options'][ $k ]['selected'] = in_array( $o['value'], $want, true );
			}
			return true;
		}

		if ( 'checkbox' === $type ) {
			if ( 1 === count( $idx ) && ! is_array( $value ) ) {
				$this->controls[ $idx[0] ]['checked'] = self::truthy( $value );
				return true;
			}
			$want  = array_map( 'strval', is_array( $value ) ? $value : ( self::truthy( $value ) ? array_map( fn( $i ) => $this->controls[ $i ]['value'], $idx ) : [] ) );
			$valid = array_map( fn( $i ) => $this->controls[ $i ]['value'], $idx );
			foreach ( $want as $w ) {
				if ( ! in_array( $w, $valid, true ) ) {
					return new \WP_Error( 'ys_mcp_yscart_bad_choice', "「{$name}」只能勾：" . implode( '、', array_slice( $valid, 0, 50 ) ) . '（收到 ' . $w . '）。' );
				}
			}
			foreach ( $idx as $i ) {
				$this->controls[ $i ]['checked'] = in_array( $this->controls[ $i ]['value'], $want, true );
			}
			return true;
		}

		if ( 'radio' === $type ) {
			$want  = self::scalar( $value );
			$found = false;
			foreach ( $idx as $i ) {
				$hit                             = $this->controls[ $i ]['value'] === $want;
				$this->controls[ $i ]['checked'] = $hit;
				$found                           = $found || $hit;
			}
			if ( ! $found ) {
				$valid = array_map( fn( $i ) => $this->controls[ $i ]['value'], $idx );
				return new \WP_Error( 'ys_mcp_yscart_bad_choice', "「{$name}」只能選：" . implode( '、', $valid ) . '（收到 ' . $want . '）。' );
			}
			return true;
		}

		if ( in_array( $type, self::BUTTON_TYPES, true ) || in_array( $type, self::SKIP_TYPES, true ) ) {
			return new \WP_Error( 'ys_mcp_yscart_field_readonly', "「{$name}」不是可以填值的欄位。" );
		}

		if ( is_array( $value ) ) {
			$values = array_values( array_map( [ self::class, 'scalar' ], $value ) );
			if ( count( $values ) !== count( $idx ) ) {
				return new \WP_Error( 'ys_mcp_yscart_bad_value', "「{$name}」在表單上有 " . count( $idx ) . ' 個欄位，收到 ' . count( $values ) . ' 個值。' );
			}
			foreach ( $idx as $k => $i ) {
				$this->controls[ $i ]['value'] = $values[ $k ];
			}
			return true;
		}
		$this->controls[ $idx[0] ]['value'] = self::scalar( $value );
		return true;
	}

	/**
	 * 加一個表單上原本沒有的欄位（給 JS 才會產生的列用，例如新增規格列；呼叫端自己負責欄位名）。
	 *
	 * @param string $name  欄位名。
	 * @param string $value 值。
	 */
	public function add( string $name, string $value ): void {
		$this->controls[] = [
			'name'     => $name,
			'tag'      => 'input',
			'type'     => 'hidden',
			'value'    => $value,
			'checked'  => false,
			'disabled' => false,
			'multiple' => false,
			'options'  => [],
			'label'    => '',
		];
	}

	/**
	 * 拿掉某個名稱（或某個前綴）的所有欄位。
	 *
	 * @param string $name   欄位名或前綴。
	 * @param bool   $prefix true＝前綴比對。
	 */
	public function remove( string $name, bool $prefix = false ): void {
		$this->controls = array_values(
			array_filter(
				$this->controls,
				static fn( $c ) => $prefix ? 0 !== strpos( $c['name'], $name ) : $c['name'] !== $name
			)
		);
	}

	/**
	 * 少了哪些欄位（送出前確認 JS 沒參與的欄位都在）。
	 *
	 * @param string[] $names 欄位名。
	 * @return string[]
	 */
	public function missing( array $names ): array {
		return array_values( array_filter( $names, fn( $n ) => ! $this->has( (string) $n ) ) );
	}

	/**
	 * 所有欄位名（去重、依順序）。
	 *
	 * @return string[]
	 */
	public function names(): array {
		$out = [];
		foreach ( $this->controls as $c ) {
			$out[ $c['name'] ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * 值轉字串。
	 *
	 * @param mixed $value 值。
	 */
	public static function scalar( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( null === $value ) {
			return '';
		}
		if ( is_float( $value ) ) {
			return rtrim( rtrim( number_format( $value, 6, '.', '' ), '0' ), '.' );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * 是不是「是」。
	 *
	 * @param mixed $value 值。
	 */
	public static function truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_numeric( $value ) ) {
			return 0 !== (int) $value;
		}
		return in_array( strtolower( trim( (string) $value ) ), [ 'yes', 'on', 'true', '1' ], true );
	}
}
