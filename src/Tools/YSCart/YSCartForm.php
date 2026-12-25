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

	/**
	 * 1.5.0：樣板列整列的欄位（一個樣板一組，包括同名的 hidden＋checkbox；add_row() 用）。
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	private array $row_sets = [];

	/** 1.5.0：頁面的 XPath 與每個欄位名的元素，describe() 需要時才查（商品頁有幾百個欄位，不在解析時全部算）。 */
	private ?\DOMXPath $xpath = null;

	/** @var array<string, \DOMElement[]> 欄位名 => 元素。 */
	private array $nodes = [];

	/** @var array<string, \DOMNode>|null 頁面上的 id => 元素（by_ids() 第一次用到時建）。 */
	private ?array $ids = null;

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
	 * @param array<string, mixed> $match    has_field（表單裡要有這個欄位名，可以是陣列＝全部都要有）、id、action_contains、method、values（欄位名 → 送出的值要相同；同一頁有好幾張一樣的表單時用）、
	 *                                       visible（true＝至少有一個看得到的欄位；跳過只有按鈕的表單）、any（好幾組條件，符合一組就好；同一頁在新舊版的表單認法不同時用）。
	 * @return self|\WP_Error|null 找不到回 null；頁面讀不到回 WP_Error（UNREADABLE），呼叫端不能送出。
	 */
	public static function from_html( string $html, string $page_url, array $match ) {
		$dom = self::form_dom( $html );
		return $dom instanceof \DOMDocument ? self::from_dom( $dom, $page_url, $match ) : $dom;
	}

	/**
	 * 從已經載好的頁面找出一張表單（1.5.0：YSCartAppForms 先把用 JS 存檔的頁面整理成一張表單再交進來）。
	 *
	 * @param \DOMDocument         $dom      頁面。
	 * @param string               $page_url 頁面網址。
	 * @param array<string, mixed> $match    同 from_html()。
	 */
	public static function from_dom( \DOMDocument $dom, string $page_url, array $match ): ?self {
		$xpath = new \DOMXPath( $dom );
		foreach ( $dom->getElementsByTagName( 'form' ) as $form ) {
			if ( ! $form instanceof \DOMElement || self::in_template( $form ) ) {
				continue;
			}
			$candidate = self::build( $form, $xpath, $page_url );
			if ( $candidate->matches( $match ) ) {
				$candidate->collect_templates( $dom, $xpath, $form );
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
	private function collect_templates( \DOMDocument $dom, \DOMXPath $xpath, \DOMElement $form ): void {
		$sources = [];
		$other   = static function ( \DOMElement $el ) use ( $form ): bool { // 在別張表單裡的樣板，是那張表單的。
			for ( $own = $el->parentNode; $own instanceof \DOMElement && 'form' !== strtolower( $own->tagName ); ) {
				$own = $own->parentNode;
			}
			return $own instanceof \DOMElement && ! $own->isSameNode( $form );
		};
		foreach ( $dom->getElementsByTagName( 'template' ) as $tpl ) {
			if ( $tpl instanceof \DOMElement && ! $other( $tpl ) ) {
				$sources[] = [ $xpath, $tpl ];
			}
		}
		foreach ( $xpath->query( '//*[@*[contains(name(), "template")]]' ) ?: [] as $el ) {
			if ( ! $el instanceof \DOMElement || $other( $el ) ) {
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
			$set = [];
			foreach ( self::build_controls( $root, $sx ) as [ $c, $el ] ) {
				if ( 1 !== preg_match( self::PLACEHOLDER, $c['name'] ) ) {
					continue;
				}
				$c['disabled'] = false;
				$set[]         = $c;
				$regex         = self::template_regex( $c['name'] );
				if ( ! isset( $this->row_templates[ $regex ] ) ) {
					$this->row_templates[ $regex ] = $c;
				}
				if ( $sx === $xpath ) {
					$this->nodes[ $c['name'] ][] = $el;
				}
			}
			$this->row_sets[] = $set;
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
			static fn( array $m ): string => isset( $m[1] ) && '' !== $m[1] ? $m[1] . str_replace( '<', '&lt;', self::printed_raw( $m[1] ) ? self::keep_entities( (string) $m[2] ) : (string) $m[2] ) . $m[3] : $m[0],
			$html
		);
		return is_string( $out ) ? $out : null;
	}

	/**
	 * 這個 textarea 的內容是不是照原文印出來的（1.5.0）。
	 *
	 * WordPress 的 wp_editor() 只在能用視覺模式時才跳脫內容（那時標籤會帶 autocomplete="off"）；不認得瀏覽器、或這個帳號關掉「視覺化編輯器」時
	 * 直接印原文。照一般 textarea 讀，內容裡寫成文字的 &lt;b&gt; 會變成真的標籤，再存回去就改到了沒有要改的內容。
	 *
	 * @param string $tag textarea 的開始標籤。
	 */
	private static function printed_raw( string $tag ): bool {
		return 1 === preg_match( '~\sclass\s*=\s*(["\'])[^"\']*\bwp-editor-area\b~i', $tag ) && 1 !== preg_match( '~\sautocomplete\s*=~i', $tag );
	}

	/**
	 * 原文裡的 & 改成 &amp;，讀出來才會跟存的一樣；WordPress 印原文時只會把 </textarea 換成 &lt;/textarea，那一種照舊還原
	 * （後面接 &gt; 的是內容自己寫的文字，照原樣）。
	 *
	 * @param string $text textarea 裡的原文。
	 */
	private static function keep_entities( string $text ): string {
		return (string) preg_replace( '~&(?!lt;/textarea(?!&gt;))~i', '&amp;', $text );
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
			$own = count( $nodes );
			foreach ( $xpath->query( '//input[@form=' . $quoted . ']|//select[@form=' . $quoted . ']|//textarea[@form=' . $quoted . ']|//button[@form=' . $quoted . ']' ) ?: [] as $el ) {
				$nodes[] = $el;
			}
			if ( count( $nodes ) > $own ) { // 依文件順序排（表單外的欄位插回正確位置）。
				usort( $nodes, static fn( \DOMNode $a, \DOMNode $b ): int => $a->getLineNo() <=> $b->getLineNo() );
			}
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
				$self->controls[]                  = $control;
				$self->nodes[ $control['name'] ][] = $el;
			}
		}
		$self->xpath = $xpath;
		return $self;
	}

	/**
	 * 某個節點底下的欄位（樣板用；不檢查 template）。
	 *
	 * @param \DOMNode  $root  根節點。
	 * @param \DOMXPath $xpath XPath。
	 * @return array<int, array{0: array<string, mixed>, 1: \DOMElement}> 欄位描述與元素。
	 */
	private static function build_controls( \DOMNode $root, \DOMXPath $xpath ): array {
		$labels = self::labels( $xpath );
		$out    = [];
		foreach ( $xpath->query( './/input|.//select|.//textarea', $root ) ?: [] as $el ) {
			if ( $el instanceof \DOMElement ) {
				$control = self::control_from( $el, $xpath, $labels, true );
				if ( null !== $control ) {
					$out[] = [ $control, $el ];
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
				$text = self::words( self::label_text( $label ) );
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
				return mb_substr( self::words( self::label_text( $p ) ), 0, 120 );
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
	 * label 自己的字（1.5.0）：包在裡面的下拉與輸入框不算，不然下拉的選項會整串混進名稱。
	 *
	 * @param \DOMElement $label label 元素。
	 */
	private static function label_text( \DOMElement $label ): string {
		$text = '';
		foreach ( $label->childNodes as $n ) {
			if ( $n instanceof \DOMText ) {
				$text .= $n->textContent;
			} elseif ( $n instanceof \DOMElement && ! in_array( strtolower( $n->tagName ), [ 'select', 'textarea' ], true ) ) {
				$text .= ( 1 === preg_match( '/(^|\s)d-block(\s|$)/', $n->getAttribute( 'class' ) ) ? ' ' : '' ) . self::label_text( $n ); // 說明自成一行的，不要跟標題黏在一起。
			}
		}
		return $text;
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
		if ( isset( $match['any'] ) && [] === array_filter( (array) $match['any'], fn( $one ): bool => is_array( $one ) && $this->matches( $one ) ) ) {
			return false;
		}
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
		foreach ( (array) ( $match['values'] ?? [] ) as $name => $value ) {
			if ( (string) $value !== $this->value( (string) $name ) ) {
				return false;
			}
		}
		if ( ! empty( $match['visible'] ) ) {
			$hidden = array_merge( self::SKIP_TYPES, self::BUTTON_TYPES, [ 'hidden' ] );
			return [] !== array_filter( $this->controls, static fn( array $c ): bool => ! in_array( $c['type'], $hidden, true ) );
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
	 * @param string $name  欄位名。
	 * @param bool   $first 1.5.0：只看第一個同名欄位（好幾個同名下拉的選項都一樣）。
	 * @return array<int, array{value:string, label:string}>
	 */
	public function choices( string $name, bool $first = false ): array {
		$out = [];
		foreach ( $this->controls as $c ) {
			if ( $c['name'] !== $name || ( $first && [] !== $out ) ) {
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
	 * - select → select（字串）／select_multiple（陣列）／select_list（好幾個同名的下拉，陣列照順序）；radio → radio（字串或 null）。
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
			// 1.5.0：好幾個同名的下拉（一列一個，例如購物金階梯的上限類型）是清單，照順序一筆一個值；以前只讀得到最後一個。
			$list           = ! $first['multiple'] && count( $main ) > 1;
			$out['kind']    = $first['multiple'] ? 'select_multiple' : ( $list ? 'select_list' : 'select' );
			$out['type']    = $out['kind'];
			$picked         = $this->value( $name );
			$out['value']   = $first['multiple'] || $list ? array_values( (array) ( $picked ?? [] ) ) : ( is_array( $picked ) ? (string) end( $picked ) : $picked );
			$out['choices'] = $this->choices( $name, $list );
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
	 * 1.5.0：一個欄位在後台畫面上的標題、說明與限制（給 AI 與核准單看；沒有的項目不回）。
	 * - title：欄位標題。單選與多選的 label 是第一個選項的字，開關的 label 常常只有「啟用」，所以另外找。
	 * - area：所在小節的標題（同一頁有好幾個「執行環境」時分得出是哪一個）。
	 * - hint：YS CART 寫在欄位旁邊的說明（說明文字、問號提示）。
	 * - notes：單選每個選項自己的說明（選項值 => 說明）。
	 * - input：輸入框的種類（number、email、url、color、date、time；一般文字不回）。
	 * - min、max、step、maxlength、required、readonly、placeholder：欄位的限制；pattern、format：格式（正則）與後台寫的格式說明。
	 *
	 * @param string $name 欄位名。
	 * @return array<string, mixed>
	 */
	public function describe( string $name ): array {
		$nodes = $this->nodes[ $name ] ?? [];
		if ( null === $this->xpath || [] === $nodes ) {
			return [];
		}
		$shown = array_values( array_filter( $nodes, static fn( \DOMElement $e ): bool => 'hidden' !== strtolower( $e->getAttribute( 'type' ) ) ) );
		$el    = $shown[0] ?? $nodes[0];
		$out   = [];
		$radio = 'radio' === strtolower( $el->getAttribute( 'type' ) );
		$each  = $radio || ( 'checkbox' === strtolower( $el->getAttribute( 'type' ) ) && '[]' === substr( $name, -2 ) ); // 一個選項一個輸入框：aria-describedby 說的是那個選項。
		$group = self::up( $el, static fn( \DOMElement $p ): bool => in_array( $p->getAttribute( 'role' ), [ 'radiogroup', 'group' ], true ) || 'fieldset' === strtolower( $p->tagName ) );
		$cell  = static fn( \DOMElement $p ): bool => self::has_class( $p, [ 'ysca-field', 'ysca-wl-field', 'ysca-form-field', 'ysch-field', 'ys-ec-form-group' ] );
		$named = static fn( \DOMElement $p ): bool => self::has_class( $p, [ 'ysca-field__label', 'ysca-wl-field__label', 'ysca-form-field__label', 'form-label', 'fw-bold' ] );
		$box   = self::up( $el, $cell );
		$title = '';
		$quiet = '';
		if ( null !== $group ) {
			$legend = 'fieldset' === strtolower( $group->tagName ) ? $group->getElementsByTagName( 'legend' )->item( 0 ) : null;
			$title  = null !== $legend ? self::words( $legend->textContent ) : $this->by_ids( $group->getAttribute( 'aria-labelledby' ) );
			$title  = '' !== $title ? $title : self::words( $group->getAttribute( 'aria-label' ) );
			if ( null !== $legend && ! $each && self::has_class( $legend, [ 'visually-hidden', 'screen-reader-text' ] ) ) {
				$quiet = $title; // 畫面上看不到的標題，說的是這一區，不是這個欄位。
				$title = '';
			}
		}
		if ( '' === $title && null !== $box ) {
			foreach ( $this->xpath->query( './/*[self::label or self::span or self::strong]', $box ) ?: [] as $n ) {
				if ( $n instanceof \DOMElement && $named( $n ) ) {
					$title = self::words( $n->textContent );
					break;
				}
			}
			if ( '' === $title ) { // 沒有 class 的標題：這一格最前面那個 label，不是指到別的欄位、裡面也沒有輸入框。
				$first = $this->xpath->query( './label[not(.//input) and (not(@for) or @for=' . self::quoted( $el->getAttribute( 'id' ) ) . ')]', $box );
				$title = $first && $first->length > 0 ? self::words( $first->item( 0 )->textContent ) : '';
			}
		}
		for ( $more = $each && null !== $box ? self::up( $box, $cell ) : null; '' === $title && null !== $more; $more = self::up( $more, $cell ) ) {
			foreach ( $this->xpath->query( './/*[self::label or self::span or self::strong]', $more ) ?: [] as $n ) {
				if ( $n instanceof \DOMElement && $named( $n ) && self::up( $n, $cell ) === $more ) {
					$title = self::words( $n->textContent ); // 一個選項一格的勾選清單（指定商品、指定分類）：標題和說明都在外面那一格。
					$box   = $more;
					break;
				}
			}
		}
		if ( '' !== $title ) {
			$out['title'] = mb_substr( $title, 0, 120 );
		}
		$area = '' !== $quiet ? mb_substr( $quiet, 0, 60 ) : $this->area( $el );
		if ( '' !== $area ) {
			$out['area'] = $area;
		}
		$input = strtolower( $el->getAttribute( 'type' ) );
		if ( in_array( $input, [ 'number', 'email', 'url', 'color', 'date', 'time', 'datetime-local' ], true ) ) {
			$out['input'] = $input;
		}
		$whose = $each && count( $shown ) > 1 ? $group : ( $radio && null !== $group ? $group : $el );
		$hint  = [ null === $whose ? '' : $this->by_ids( $whose->getAttribute( 'aria-describedby' ) ) ];
		if ( null !== $box ) {
			foreach ( $this->xpath->query( './/*[@data-ys-help]', $box ) ?: [] as $n ) {
				$hint[] = $n instanceof \DOMElement ? self::words( $n->getAttribute( 'data-ys-help' ) ) : '';
			}
			foreach ( $this->xpath->query( './/*[contains(@class, "hint") or contains(@class, "__help") or contains(@class, "form-text") or contains(@class, "description")]', $box ) ?: [] as $n ) {
				if ( $n instanceof \DOMElement && self::has_class( $n, [ 'ysca-field__hint', 'ysca-wl-field__hint', 'ysca-form-field__help', 'form-text', 'description' ] ) && ! self::has_class( $n, [ 'ysca-radio-note' ] ) ) {
					$hint[] = self::words( $n->textContent );
				}
			}
		}
		$hint = implode( ' ', array_unique( array_filter( $hint ) ) );
		if ( '' !== $hint ) {
			$out['hint'] = mb_substr( $hint, 0, 400 );
		}
		foreach ( $each ? $shown : [] as $n ) {
			$note = $this->by_ids( $n->getAttribute( 'aria-describedby' ) );
			if ( '' !== $note && ( $radio || null !== $group ) ) {
				$out['notes'][ $n->getAttribute( 'value' ) ] = mb_substr( $note, 0, 200 );
			}
		}
		foreach ( $this->xpath->query( './/option[@title]', $el ) ?: [] as $n ) {
			$out['notes'][ $n->getAttribute( 'value' ) ] = mb_substr( self::words( $n->getAttribute( 'title' ) ), 0, 200 );
		}
		foreach ( [ 'min', 'max', 'step', 'maxlength', 'placeholder', 'pattern' ] as $attr ) {
			$v = trim( $el->getAttribute( $attr ) );
			if ( '' !== $v ) {
				$out[ $attr ] = mb_substr( $v, 0, 120 );
			}
		}
		if ( isset( $out['pattern'] ) && '' !== trim( $el->getAttribute( 'title' ) ) ) {
			$out['format'] = mb_substr( self::words( $el->getAttribute( 'title' ) ), 0, 200 );
		}
		foreach ( [ 'required', 'readonly' ] as $attr ) {
			if ( $el->hasAttribute( $attr ) ) {
				$out[ $attr ] = true;
			}
		}
		if ( $el->hasAttribute( 'data-ys-mcp-list' ) ) {
			$out['csv'] = true; // 一格放好幾個、用逗號分開的（YSCartRuleForm 自己加的記號）。
		}
		return $out;
	}

	/**
	 * 1.5.0：勾選清單與單選的每個選項，那一列上的說明（付款方式、運送方式、貨到付款：供應商、目前狀態、還缺什麼設定；單選：選項自己的說明）與鎖住沒有。
	 *
	 * @param string $name 欄位名。
	 * @return array<string, array{info?: string, locked?: bool}> 選項值 => 說明；都沒有的不回。
	 */
	public function rows( string $name ): array {
		$out = [];
		foreach ( null === $this->xpath ? [] : ( $this->nodes[ $name ] ?? [] ) as $el ) {
			$radio = 'radio' === strtolower( $el->getAttribute( 'type' ) );
			if ( ! $radio && 'checkbox' !== strtolower( $el->getAttribute( 'type' ) ) ) {
				continue;
			}
			$one  = $el->hasAttribute( 'disabled' ) ? [ 'locked' => true ] : [];
			$row  = $radio ? null : self::up( $el, static fn( \DOMElement $p ): bool => 'listitem' === $p->getAttribute( 'role' ) || 'tr' === strtolower( $p->tagName ) );
			$info = [ $this->by_ids( $el->getAttribute( 'aria-describedby' ) ) ];
			foreach ( null === $row ? [] : ( $this->xpath->query( './/*[contains(@class, "ysca-badge") or @data-ys-ec-shipping-setup-note]', $row ) ?: [] ) as $n ) {
				$info[] = self::words( $n->textContent );
			}
			$info = implode( '｜', array_unique( array_filter( $info ) ) );
			if ( '' !== $info ) {
				$one['info'] = mb_substr( $info, 0, 200 );
			}
			if ( [] !== $one ) {
				$out[ $el->getAttribute( 'value' ) ] = $one;
			}
		}
		return $out;
	}

	/**
	 * 1.5.0：表單所在那一頁上，第一個符合的元素的文字；沒有回空字串。
	 *
	 * @param string $query XPath。
	 */
	public function page_text( string $query ): string {
		$found = null === $this->xpath ? false : $this->xpath->query( $query );
		return $found && $found->length > 0 ? self::words( (string) $found->item( 0 )->textContent ) : '';
	}

	/**
	 * 所在小節的標題：往外找第一個自己有標題的小節或卡片（裡面另一個小節的標題不算）。
	 *
	 * @param \DOMElement $el 欄位元素。
	 */
	private function area( \DOMElement $el ): string {
		$is = static fn( \DOMElement $p ): bool => in_array( strtolower( $p->tagName ), [ 'section', 'details' ], true ) || self::has_class( $p, [ 'ysca-section', 'ysca-card', 'ysch-card', 'card' ] );
		for ( $p = self::up( $el, $is ); null !== $p; $p = self::up( $p, $is ) ) {
			foreach ( $this->xpath->query( './/*[self::h2 or self::h3 or self::h4 or self::h5 or self::h6 or self::summary]', $p ) ?: [] as $h ) {
				if ( $h instanceof \DOMElement && self::up( $h, $is ) === $p ) {
					return mb_substr( self::words( $h->textContent ), 0, 60 );
				}
				break;
			}
		}
		return '';
	}

	/**
	 * 往外找第一個符合的元素（到表單為止）。
	 *
	 * @param \DOMElement $el   元素。
	 * @param callable    $test function( \DOMElement $p ): bool。
	 */
	private static function up( \DOMElement $el, callable $test ): ?\DOMElement {
		for ( $p = $el->parentNode; $p instanceof \DOMElement && 'form' !== strtolower( $p->tagName ); $p = $p->parentNode ) {
			if ( $test( $p ) ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * XPath 裡的字串（帶單引號的 id 不存在，直接拿掉）。
	 *
	 * @param string $text 文字。
	 */
	private static function quoted( string $text ): string {
		return "'" . str_replace( "'", '', $text ) . "'";
	}

	/**
	 * 有沒有其中一個 class。
	 *
	 * @param \DOMElement $el      元素。
	 * @param string[]    $classes class。
	 */
	private static function has_class( \DOMElement $el, array $classes ): bool {
		return [] !== array_intersect( $classes, (array) preg_split( '/\s+/', $el->getAttribute( 'class' ), -1, PREG_SPLIT_NO_EMPTY ) );
	}

	/**
	 * 這幾個 id 的文字（aria-labelledby、aria-describedby）。
	 *
	 * @param string $ids 空白分隔的 id。
	 */
	private function by_ids( string $ids ): string {
		if ( null === $this->ids ) {
			$this->ids = [];
			foreach ( null === $this->xpath ? [] : ( $this->xpath->query( '//@id' ) ?: [] ) as $attr ) {
				$this->ids += [ (string) $attr->nodeValue => $attr->parentNode ];
			}
		}
		$out = [];
		foreach ( (array) preg_split( '/\s+/', $ids, -1, PREG_SPLIT_NO_EMPTY ) as $id ) {
			$out[] = isset( $this->ids[ $id ] ) ? self::words( $this->ids[ $id ]->textContent ) : '';
		}
		return implode( ' ', array_filter( $out ) );
	}

	/**
	 * 連續空白收成一個。
	 *
	 * @param string $text 文字。
	 */
	private static function words( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * 兩個 canonical 值是否相同（數字比數值、陣列不管順序、bool 與 1／0 互通）。
	 * 1.4.8：只有一般寫法的數字（100、-1、0.5）才比數值；開頭有 0 或 +、科學記號的，以及兩邊都是整數的照文字比：
	 * 電話、郵遞區號、統編、帳號的 0912… 跟 912… 不是同一個值，位數多的也不會因為浮點數誤判成相同。
	 * 1.5.0：日期時間有沒有寫出 0 秒、中間是 T 還是空白，都是同一個時間（後台存好後會補上秒）。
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
		$as = static fn( string $v ): string => (string) preg_replace( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(?::00)?$/D', '$1T$2', str_replace( "\r\n", "\n", $v ) );
		return $as( $sa ) === $as( $sb );
	}

	/**
	 * 1.5.0：欄位現在的值跟另一個值是否相同；每一筆有固定位置的清單（is_list()）連順序一起比，其他照 same_value()。
	 *
	 * @param array<string, mixed> $field field() 的結果。
	 * @param mixed                $value 另一個值。
	 */
	public static function same_field( array $field, $value ): bool {
		return self::is_list( $field ) ? self::same_list( $field['value'], $value ) : self::same_value( $field['value'], $value );
	}

	/**
	 * 1.5.0：是不是每一筆有固定位置的清單（好幾個同名的文字欄或下拉；跟別的清單第幾筆配第幾筆，順序不同就是不同的設定）。
	 * 勾選清單、多選與隱藏欄不算。
	 *
	 * @param array<string, mixed> $field field() 的結果。
	 */
	public static function is_list( array $field ): bool {
		return is_array( $field['value'] ) && ! in_array( $field['kind'], [ 'checkbox_group', 'select_multiple', 'hidden' ], true );
	}

	/**
	 * 1.5.0：兩份清單每一個位置的值都一樣。
	 *
	 * @param mixed $a 清單。
	 * @param mixed $b 清單。
	 */
	public static function same_list( $a, $b ): bool {
		$a = array_values( (array) $a );
		$b = array_values( (array) $b );
		foreach ( count( $a ) === count( $b ) ? $a : [ null ] as $i => $one ) {
			if ( count( $a ) !== count( $b ) || ! self::same_value( $one, $b[ $i ] ) ) {
				return false;
			}
		}
		return true;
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
		// 1.5.0：勾選清單只要還有一個能勾就能改（排第一個的被鎖住，不代表整份清單不能改），被鎖住的選項在下面個別擋；其他欄位看要改的那一格。
		$first = $this->controls[ $idx[0] ];
		$list  = in_array( $first['type'], [ 'checkbox', 'radio' ], true );
		if ( $first['disabled'] && ( ! $list || [] === array_filter( $idx, fn( $i ) => ! $this->controls[ $i ]['disabled'] ) ) ) {
			return new \WP_Error( 'ys_mcp_yscart_field_disabled', "「{$name}」在後台是不能改的狀態（disabled），YS CART 不會收這個欄位。" );
		}
		$type = $first['type'];

		if ( 'select' === $first['tag'] ) {
			$want = is_array( $value ) ? array_values( array_map( [ self::class, 'scalar' ], $value ) ) : [ self::scalar( $value ) ];
			if ( $first['multiple'] || 1 === count( $idx ) ) {
				return $this->pick( $idx[0], $want );
			}
			// 1.5.0：好幾個同名的下拉照順序一個一個選（以前只改到第一個）。
			if ( count( $want ) !== count( $idx ) ) {
				return new \WP_Error( 'ys_mcp_yscart_bad_value', "「{$name}」在表單上有 " . count( $idx ) . ' 個，要照順序給 ' . count( $idx ) . ' 個值（陣列），收到 ' . count( $want ) . ' 個。' );
			}
			foreach ( $idx as $k => $i ) {
				$ok = $this->pick( $i, [ $want[ $k ] ] );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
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
				foreach ( $idx as $i ) {
					if ( $this->controls[ $i ]['disabled'] && $this->controls[ $i ]['value'] === $w ) {
						$row = $this->rows( $name )[ $w ] ?? [];
						return new \WP_Error( 'ys_mcp_yscart_field_disabled', '「' . ( $this->controls[ $i ]['label'] ?: $w ) . '」現在不能打開' . ( isset( $row['info'] ) ? '：' . $row['info'] : '' ) . '。' );
					}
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
				if ( $this->controls[ $i ]['value'] === $want && $this->controls[ $i ]['disabled'] ) {
					$row = $this->rows( $name )[ $want ] ?? [];
					return new \WP_Error( 'ys_mcp_yscart_field_disabled', '「' . ( $this->controls[ $i ]['label'] ?: $want ) . '」現在不能選' . ( isset( $row['info'] ) ? '：' . $row['info'] : '' ) . '。' );
				}
			}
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
	 * 選一個下拉的選項。
	 *
	 * @param int      $i    第幾個欄位。
	 * @param string[] $want 要選的值。
	 * @return true|\WP_Error
	 */
	private function pick( int $i, array $want ) {
		$name  = $this->controls[ $i ]['name'];
		$valid = array_column( $this->controls[ $i ]['options'], 'value' );
		foreach ( $want as $w ) {
			if ( ! in_array( $w, $valid, true ) ) {
				return new \WP_Error( 'ys_mcp_yscart_bad_choice', "「{$name}」只能選：" . implode( '、', array_slice( $valid, 0, 30 ) ) . '（收到 ' . $w . '）。' );
			}
		}
		if ( ! $this->controls[ $i ]['multiple'] && count( $want ) > 1 ) {
			return new \WP_Error( 'ys_mcp_yscart_bad_choice', "「{$name}」只能選一個。" );
		}
		foreach ( $this->controls[ $i ]['options'] as $k => $o ) {
			$this->controls[ $i ]['options'][ $k ]['selected'] = in_array( $o['value'], $want, true );
		}
		return true;
	}

	/**
	 * 1.5.0：照樣板加一整列（等於在後台按「新增」）：樣板裡的每個欄位都帶樣板的預設值，之後再用 set() 填。
	 * 這個欄位已經在表單上、或沒有樣板時不動。
	 *
	 * @param string $name 新的一列裡任何一個欄位的名稱（佔位字已經換成新索引）。
	 */
	public function add_row( string $name ): void {
		foreach ( $this->has( $name ) ? [] : $this->row_sets as $set ) {
			foreach ( $set as $c ) {
				if ( 1 !== preg_match( self::template_regex( $c['name'] ), $name, $hit ) ) {
					continue;
				}
				preg_match_all( self::PLACEHOLDER, $c['name'], $marks );
				$index = array_combine( $marks[0], array_slice( $hit, 1 ) );
				foreach ( $set as $one ) {
					$one['name'] = strtr( $one['name'], $index );
					if ( 1 !== preg_match( self::PLACEHOLDER, $one['name'] ) ) {
						$this->controls[] = $one;
					}
				}
				return;
			}
		}
	}

	/**
	 * 1.5.0：只有樣板列的表單（欄位名留著佔位字）：看新增一列時有哪些欄位、預設值與限制用，不能送出。
	 */
	public function sample(): self {
		$out           = clone $this;
		$out->controls = array_merge( [], ...$this->row_sets );
		return $out;
	}

	/**
	 * 1.5.0：同名清單改成 N 筆：多的從最後面拿掉，少的照最後一筆加（等於在後台按「移除」「新增」）；值另外用 set() 填。
	 * 停用中的那幾格一起打開（購物金階梯最後一列勾「無限制」時，後台會把上限那一格停用；要送新的值就要打開）。
	 *
	 * @param string $name  欄位名。
	 * @param int    $count 幾筆（至少 1）。
	 */
	public function resize( string $name, int $count ): void {
		$idx  = array_keys( array_filter( $this->controls, static fn( array $c ): bool => $c['name'] === $name ) );
		$have = count( $idx );
		if ( 0 === $have || $count < 1 ) {
			return;
		}
		foreach ( $idx as $i ) {
			$this->controls[ $i ]['disabled'] = false;
		}
		if ( $have > $count ) {
			$this->controls = array_values( array_diff_key( $this->controls, array_flip( array_slice( $idx, $count ) ) ) );
			return;
		}
		$last = end( $idx );
		array_splice( $this->controls, $last + 1, 0, array_fill( 0, $count - $have, $this->controls[ $last ] ) );
	}

	/**
	 * 1.6.0：後台現在鎖住的那一格打開（改了類型，後台的 JS 就會打開它）；值另外用 set() 填。
	 *
	 * @param string $name 欄位名。
	 */
	public function enable( string $name ): void {
		foreach ( $this->controls as $i => $c ) {
			if ( $c['name'] === $name ) {
				$this->controls[ $i ]['disabled'] = false;
			}
		}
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
