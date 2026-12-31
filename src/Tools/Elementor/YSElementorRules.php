<?php
/**
 * elementor 工具包：寫入前的檢查（結構、已註冊的類型、原子元件的屬性、禁用設定、HTML、寫死的顏色與字型）
 *
 * 規則來源：規格 §2.3、§2.4 #8；結構與原子元件驗證的做法參考 vibe-ai `class-wpvibe-elementor-validator.php`（GPL，只參考做法）。
 * 每個錯誤回 { id, path, code, message }，讓 AI 只改那一個元素。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSElementorRules {

	/** 最深層數（vibe-ai 同值）。 */
	public const MAX_DEPTH = 64;

	/** 一次回傳的錯誤上限。 */
	private const MAX_ERRORS = 50;

	/** 不開放的設定鍵（Pro 自訂 CSS、自訂屬性、自訂 JS）。 */
	private const FORBIDDEN_KEYS = [ 'custom_css', '_attributes', 'custom_attributes', 'attributes', 'custom_js' ];

	/** 1.4.0：會讀資料的短代碼的指紋前綴（literal_fingerprints；YSShortcodeGuard 的 sig）。 */
	public const SHORTCODE_FP = 'shortcode:';

	/** 只有 UI、不存值的控制項類型。 */
	public const UI_CONTROL_TYPES = [ 'section', 'tab', 'tabs', 'heading', 'raw_html', 'divider', 'notice', 'alert', 'deprecated_notice', 'button', 'hidden' ];

	/** @var array<int, array<string, mixed>> */
	private array $errors = [];

	/** @var array<string, string> ID => 路徑。 */
	private array $ids = [];

	/** @var array<string, bool> 頁面上其他（不在這次檢查範圍內的）元素 ID。 */
	private array $taken = [];

	/**
	 * 檢查一串元素。
	 *
	 * @param array<int, mixed>   $nodes      元素清單。
	 * @param string|null         $parent     上層的類型：null＝頂層；否則是 elType（section、column、container、e-flexbox…）或 widget:<widgetType>。
	 * @param int                 $base_depth 上層所在的深度（頂層＝0）。
	 * @param array<string, bool> $taken      頁面上其他元素已用的 ID（不能重複）。
	 * @return array<int, array<string, mixed>>
	 */
	public static function validate_nodes( array $nodes, ?string $parent, int $base_depth = 0, array $taken = [] ): array {
		$v        = new self();
		$v->taken = $taken;
		$v->walk( $nodes, $parent, 'elements', $base_depth );
		return array_slice( $v->errors, 0, self::MAX_ERRORS );
	}

	/**
	 * 錯誤清單轉成給 AI 的 WP_Error。
	 *
	 * @param array<int, array<string, mixed>> $errors 錯誤。
	 */
	public static function to_error( array $errors ): \WP_Error {
		$lines = [];
		foreach ( array_slice( $errors, 0, 10 ) as $e ) {
			$lines[] = '[' . $e['code'] . '] ' . ( '' !== (string) $e['id'] ? '元素 ' . $e['id'] . '（' . $e['path'] . '）' : $e['path'] ) . '：' . $e['message'];
		}
		$more = count( $errors ) > 10 ? '（另有 ' . ( count( $errors ) - 10 ) . ' 個）' : '';
		return new \WP_Error( (string) $errors[0]['code'], "元素檢查沒過，沒有存檔{$more}：\n" . implode( "\n", $lines ) );
	}

	/**
	 * 走訪。
	 *
	 * @param mixed       $nodes  元素清單。
	 * @param string|null $parent 上層類型。
	 * @param string      $path   路徑字串（訊息用）。
	 * @param int         $depth  上層深度。
	 */
	private function walk( $nodes, ?string $parent, string $path, int $depth ): void {
		if ( $depth + 1 > self::MAX_DEPTH ) {
			$this->error( null, $path, 'too_deep', '元素巢狀超過 ' . self::MAX_DEPTH . ' 層。' );
			return;
		}
		if ( ! is_array( $nodes ) ) {
			$this->error( null, $path, 'invalid_elements', 'elements 要是元素陣列。' );
			return;
		}
		foreach ( array_values( $nodes ) as $i => $node ) {
			$this->node( $node, $parent, "{$path}[{$i}]", $depth + 1 );
		}
	}

	/**
	 * 一個元素。
	 *
	 * @param mixed       $node   元素。
	 * @param string|null $parent 上層類型。
	 * @param string      $path   路徑字串。
	 * @param int         $depth  這個元素的深度。
	 */
	private function node( $node, ?string $parent, string $path, int $depth ): void {
		if ( ! is_array( $node ) ) {
			$this->error( null, $path, 'not_an_element', '每個元素要是物件：{ id, elType, settings, elements }。' );
			return;
		}
		$id = $node['id'] ?? null;
		$id = is_int( $id ) ? (string) $id : $id;
		if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-z]{1,32}$/i', $id ) ) {
			$this->error( null, $path, 'missing_id', '元素沒有合法的 id（英數字）。' );
			$id = null;
		} elseif ( isset( $this->ids[ $id ] ) || isset( $this->taken[ $id ] ) ) {
			$this->error( $id, $path, 'duplicate_id', 'id「' . $id . '」重複了' . ( isset( $this->ids[ $id ] ) ? '（也在 ' . $this->ids[ $id ] . '）' : '（頁面上已有）' ) . '。' );
		} else {
			$this->ids[ $id ] = $path;
		}

		$el_type = isset( $node['elType'] ) && is_string( $node['elType'] ) ? $node['elType'] : '';
		$type    = null;
		$label   = $el_type;
		if ( '' === $el_type ) {
			$this->error( $id, $path, 'missing_el_type', '元素沒有 elType（例 container、section、column、widget）。' );
		} elseif ( 'widget' === $el_type ) {
			$widget = isset( $node['widgetType'] ) && is_string( $node['widgetType'] ) ? $node['widgetType'] : '';
			$label  = 'widget:' . $widget;
			if ( '' === $widget ) {
				$this->error( $id, $path, 'missing_widget_type', '元件沒有 widgetType。' );
			} else {
				$type = self::widget_type( $widget );
				if ( ! $type ) {
					$this->error( $id, $path, 'unknown_widget_type', '這個網站沒有註冊元件「' . $widget . '」（提供它的外掛可能沒啟用）；用 widgets-list 查可用的元件。' );
				} elseif ( 'html' === $widget && ! current_user_can( 'unfiltered_html' ) ) {
					$this->error( $id, $path, 'html_widget_forbidden', '綁定帳號沒有 unfiltered_html，不能放 HTML 元件。' );
				}
			}
		} else {
			$type = self::element_type( $el_type );
			if ( ! $type ) {
				$this->error( $id, $path, 'unknown_element_type', '這個網站沒有註冊元素類型「' . $el_type . '」。' );
			}
		}

		$why = self::parent_problem( $parent, $el_type, $type );
		if ( null !== $why ) {
			$this->error( $id, $path, null === $parent && 'widget' === $el_type ? 'widget_at_root' : 'bad_parent', $why );
		}

		$settings = $node['settings'] ?? [];
		if ( ! is_array( $settings ) ) {
			$this->error( $id, $path, 'invalid_settings', 'settings 要是物件。' );
		} else {
			$this->check_settings( $settings, $id, $path, $type );
			if ( $type && self::is_atomic( $type ) ) {
				$this->atomic_settings( $type, $settings, $id, $path );
			}
		}

		$children = $node['elements'] ?? [];
		if ( ! is_array( $children ) ) {
			$this->error( $id, $path, 'invalid_elements', 'elements 要是子元素陣列。' );
			return;
		}
		if ( 'widget' === $el_type && [] !== $children && ! self::is_nested_widget( $type ) ) {
			$this->error( $id, $path, 'widget_has_children', '一般元件不能有子元素。' );
			return;
		}
		$this->walk( $children, $label, "{$path}.elements", $depth );
	}

	/**
	 * 上層與這個元素能不能這樣放；可以回 null，不行回原因。
	 *
	 * @param string|null $parent  上層類型（null＝頂層）。
	 * @param string      $el_type 這個元素的 elType。
	 * @param object|null $type    這個元素的類型物件。
	 */
	public static function parent_problem( ?string $parent, string $el_type, $type = null ): ?string {
		if ( '' === $el_type ) {
			return null;
		}
		$is_atomic_box = 0 === strpos( $el_type, 'e-' );
		if ( null === $parent ) {
			if ( in_array( $el_type, [ 'container', 'section' ], true ) || $is_atomic_box ) {
				return null;
			}
			return 'widget' === $el_type
				? '元件不能放在頂層，要放進 container（或舊式 section > column）。'
				: '頂層只能放 container、section 或 Elementor 4 的版面元素（e-flexbox、e-div-block）。';
		}
		if ( 'section' === $parent ) {
			return 'column' === $el_type ? null : 'section 底下只能放 column。';
		}
		if ( 'column' === $parent ) {
			return in_array( $el_type, [ 'widget', 'section' ], true ) ? null : 'column 底下只能放元件或內層 section。';
		}
		if ( 'container' === $parent ) {
			return in_array( $el_type, [ 'widget', 'container' ], true ) || $is_atomic_box ? null : 'container 底下只能放元件或 container（section／column 是舊式結構，不能混放）。';
		}
		if ( 0 === strpos( $parent, 'e-' ) ) {
			return 'widget' === $el_type || $is_atomic_box ? null : 'Elementor 4 的版面元素底下只能放元件或 e-* 元素。';
		}
		if ( 0 === strpos( $parent, 'widget:' ) ) {
			if ( ! self::is_nested_widget( self::widget_type( substr( $parent, 7 ) ) ) ) {
				return '一般元件底下不能放子元素；請放進 container（或 column）。';
			}
			return 'container' === $el_type ? null : '巢狀元件（例如分頁、手風琴）底下只能放 container。';
		}
		return null;
	}

	/**
	 * 設定內容：禁用鍵、遮蔽字串、HTML 規則（任何深度的字串）。
	 *
	 * @param array<string, mixed> $settings 設定。
	 * @param string|null          $id       元素 ID。
	 * @param string               $path     路徑。
	 * @param object|null          $type     0.3.0-beta.12：元素的類型物件（拿控制項型別；沒有時 null）。
	 */
	private function check_settings( array $settings, ?string $id, string $path, $type = null ): void {
		if ( YSSecretMasker::holds_mask( $settings ) ) {
			$this->error( $id, $path, 'masked_value', '設定裡有遮蔽字串 [ys-mcp-masked…]，不能寫回；請拿掉那個欄位（不送就不會改）。' );
		}
		// 0.3.0-beta.9：整份設定跑一次 YSHtmlGuard::check_value（任何深度）：字串本身是 javascript: 網址（連結控制項的 url，
		// 含實體編碼）、{name: onclick} 成對寫法、事件鍵名、字串裡的 JSON、逃出引號、太深的設定，下面逐字串的 html_violation 看不到。
		// 0.3.0-beta.12：每個設定（第 1 層）不管鍵名都看危險網址（url_depth 1），只有 text_settings() 列的純文字控制項不看。
		// 1.4.0：會讀資料的短代碼不在這裡查（沒有舊值會連頁面上原本就有的也擋）：由寫入工具照整頁指紋比（literal_fingerprints 的 shortcode:）。
		$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_value( $settings, null, 'settings', false, 1, self::text_settings( $type ), false );
		if ( is_wp_error( $unsafe ) ) {
			$this->error( $id, $path, 'unsafe_html', $unsafe->get_error_message() );
		}
		$stack = [ [ $settings, 0 ] ];
		while ( [] !== $stack ) {
			[ $value, $level ] = array_pop( $stack );
			if ( $level > 16 ) {
				continue;
			}
			foreach ( $value as $key => $item ) {
				if ( is_string( $key ) && in_array( $key, self::FORBIDDEN_KEYS, true ) ) {
					// 空值（例：原子元件預設的 {"$$type":"attributes","value":[]}）不算。
					$empty = '' === $item || [] === $item || null === $item || ( is_array( $item ) && array_key_exists( 'value', $item ) && empty( $item['value'] ) );
					if ( ! $empty ) {
						$this->error( $id, $path, 'forbidden_setting', '不開放設定「' . $key . '」（自訂 CSS、自訂屬性、自訂 JS）。' );
					}
					continue;
				}
				if ( is_string( $item ) ) {
					$bad = self::html_violation( $item );
					if ( null !== $bad ) {
						$this->error( $id, $path, 'unsafe_html', '設定「' . $key . '」' . $bad . '。' );
					}
				} elseif ( is_array( $item ) ) {
					$stack[] = [ $item, $level + 1 ];
				}
			}
		}
	}

	/**
	 * 原子元件（Elementor 4）：用 Elementor 自己的 Props_Parser 驗證設定。
	 *
	 * @param object               $type     類型物件。
	 * @param array<string, mixed> $settings 設定。
	 * @param string|null          $id       元素 ID。
	 * @param string               $path     路徑。
	 */
	private function atomic_settings( $type, array $settings, ?string $id, string $path ): void {
		$parser = '\Elementor\Modules\AtomicWidgets\Parsers\Props_Parser';
		if ( ! class_exists( $parser ) ) {
			return;
		}
		try {
			$result = $parser::make( $type::get_props_schema() )->validate( $settings );
			if ( $result->is_valid() ) {
				return;
			}
			$detail = method_exists( $result->errors(), 'to_string' ) ? (string) $result->errors()->to_string() : '';
		} catch ( \Throwable $e ) {
			return; // 解析器版本不同時交給 Elementor 自己的存檔檢查。
		}
		$this->error( $id, $path, 'invalid_atomic_settings', '設定跟這個 Elementor 4 元素的屬性定義不合（' . $detail . '）。每個值要包成 {"$$type": …, "value": …}，用 widget-schema 查。' );
	}

	/**
	 * 記一筆錯誤。
	 *
	 * @param string|null $id      元素 ID。
	 * @param string      $path    路徑。
	 * @param string      $code    錯誤代碼。
	 * @param string      $message 訊息。
	 */
	private function error( ?string $id, string $path, string $code, string $message ): void {
		$this->errors[] = [
			'id'      => (string) $id,
			'path'    => $path,
			'code'    => $code,
			'message' => $message,
		];
	}

	/* ───────────── 類型查詢 ───────────── */

	/**
	 * 元件類型物件。
	 *
	 * @param string $name widgetType。
	 * @return object|null
	 */
	public static function widget_type( string $name ) {
		if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->widgets_manager ) ) {
			return null;
		}
		$type = \Elementor\Plugin::$instance->widgets_manager->get_widget_types( $name );
		return is_object( $type ) ? $type : null;
	}

	/**
	 * 元素類型物件（container、section、column、e-flexbox…）。
	 *
	 * @param string $name elType。
	 * @return object|null
	 */
	public static function element_type( string $name ) {
		if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->elements_manager ) ) {
			return null;
		}
		$type = \Elementor\Plugin::$instance->elements_manager->get_element_types( $name );
		return is_object( $type ) ? $type : null;
	}

	/**
	 * 元素節點對應的類型物件。
	 *
	 * @param array<string, mixed> $node 元素。
	 * @return object|null
	 */
	public static function type_of( array $node ) {
		$el_type = (string) ( $node['elType'] ?? '' );
		if ( 'widget' === $el_type ) {
			return self::widget_type( (string) ( $node['widgetType'] ?? '' ) );
		}
		return '' !== $el_type ? self::element_type( $el_type ) : null;
	}

	/**
	 * 是不是 Elementor 4 原子元件。
	 *
	 * @param object|null $type 類型物件。
	 */
	public static function is_atomic( $type ): bool {
		return is_object( $type ) && method_exists( $type, 'get_props_schema' );
	}

	/**
	 * 是不是巢狀元件（子元素是 container，例如 nested-tabs）。
	 *
	 * @param object|null $type 類型物件。
	 */
	public static function is_nested_widget( $type ): bool {
		return is_object( $type ) && class_exists( '\Elementor\Modules\NestedElements\Base\Widget_Nested_Base' ) && $type instanceof \Elementor\Modules\NestedElements\Base\Widget_Nested_Base;
	}

	/**
	 * 類型的控制項（name => 定義）。只有 REST 請求（MCP 端點）會載入樣式分頁的控制項；
	 * 前台與 WP-CLI 下 Elementor 會省略樣式控制項（Performance::should_optimize_controls）。
	 *
	 * @param object|null $type 類型物件。
	 * @return array<string, array<string, mixed>>
	 */
	public static function controls( $type ): array {
		if ( ! is_object( $type ) || ! method_exists( $type, 'get_controls' ) ) {
			return [];
		}
		try {
			$controls = $type->get_controls();
		} catch ( \Throwable $e ) {
			return [];
		}
		return is_array( $controls ) ? $controls : [];
	}

	/** 0.3.0-beta.12：值是純文字的 Elementor 控制項型別（Controls_Manager::TEXT、TEXTAREA、WYSIWYG）。 */
	private const TEXT_CONTROLS = [ 'text', 'textarea', 'wysiwyg' ];

	/**
	 * 0.3.0-beta.12：純文字的設定（給 YSHtmlGuard::check_value 的純文字路徑，第 1 層）：控制項型別是 text／textarea／wysiwyg、
	 * 鍵名也是純文字（title、text、description_text…，YSHtmlGuard::text_key）。兩個都要：連結、媒體控制項的值是 {url: …} 物件，
	 * url 在第 2 層照看；沒有類型物件（元件沒註冊）或控制項不認得時一律看網址。
	 * 依據：這三種控制項的值 Elementor 元件當內文或屬性文字輸出（heading 的 title、button 的 text），網址用 URL 控制項。
	 *
	 * @param object|null $type 類型物件。
	 * @return array<int, string[]>
	 */
	public static function text_settings( $type ): array {
		$out = [];
		foreach ( self::controls( $type ) as $name => $control ) {
			$name = (string) $name;
			if ( is_array( $control ) && in_array( (string) ( $control['type'] ?? '' ), self::TEXT_CONTROLS, true ) && \YangSheep\MCP\Security\YSHtmlGuard::text_key( $name ) ) {
				$out[] = [ $name ];
			}
		}
		return $out;
	}

	/* ───────────── 內容與樣式規則 ───────────── */

	/**
	 * 不准的 HTML（規格 §1.3 不可改的那幾條，與 woocommerce 包同一套）。
	 *
	 * @param string $html 內容。
	 */
	public static function html_violation( string $html ): ?string {
		if ( 1 === preg_match( '/<\s*(script|style)\b/i', $html ) ) {
			return '不能含 <script> 或 <style>';
		}
		if ( 1 === preg_match( '/<[^>]*\son[a-z]+\s*=/i', $html ) ) {
			return '不能含 on 開頭的事件屬性（例如 onclick、onerror）';
		}
		if ( 1 === preg_match( '/j\s*a\s*v\s*a\s*s\s*c\s*r\s*i\s*p\s*t\s*:/i', $html ) ) {
			return '不能含 javascript: 網址';
		}
		if ( 1 === preg_match( '/[\x{E000}-\x{F8FF}]/u', $html ) ) {
			return '不能含 Unicode 私用區字元';
		}
		// 0.3.0-beta.9：照 HTML 規格再掃一次（YSHtmlGuard：實體編碼的 javascript:、iframe、object、base、外站表單…）。
		$found = \YangSheep\MCP\Security\YSHtmlGuard::scan_document( $html );
		if ( [] !== $found ) {
			return '有' . \YangSheep\MCP\Security\YSHtmlGuard::unsafe_label( $found ) . '（' . (string) $found[0]['what'] . ( count( $found ) > 1 ? '…共 ' . count( $found ) . ' 處' : '' ) . '）';
		}
		return null;
	}

	/**
	 * 是不是寫死的顏色值（#hex、rgb()、hsl()）。var(…) 與空字串不算。
	 * 1.4.0 補審 E：rgb()／hsl() 要整串是合法的 CSS 顏色（三或四個數字，逗號或空白分隔，可以有 % 與角度單位、「/ 透明度」），
	 * 以前只看開頭，「rgb([jet_engine …])」也算顏色，管理員允許寫死顏色時就寫得進去。
	 *
	 * @param mixed $value 值。
	 */
	public static function is_literal_color( $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$value = trim( $value );
		if ( 1 === preg_match( '/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value ) ) {
			return true;
		}
		$n = '[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?(?:%|deg|rad|grad|turn)?';
		return 1 === preg_match( '/^(?:rgba?|hsla?)\(\s*' . $n . '(?:\s*,\s*' . $n . '){2,3}\s*\)$/i', $value )
			|| 1 === preg_match( '/^(?:rgba?|hsla?)\(\s*' . $n . '(?:\s+' . $n . '){2}(?:\s*\/\s*' . $n . ')?\s*\)$/i', $value );
	}

	/**
	 * Kit 參照字串。
	 *
	 * @param string $kind colors 或 typography。
	 * @param string $id   Kit 項目 ID。
	 */
	public static function global_ref( string $kind, string $id ): string {
		return 'globals/' . $kind . '?id=' . $id;
	}

	/**
	 * 設定裡寫死的顏色數（摘要用；鍵名是 *_color 或 color）。
	 *
	 * @param array<string, mixed> $settings 設定。
	 */
	public static function count_literal_colors( array $settings ): int {
		$count = 0;
		foreach ( $settings as $key => $value ) {
			if ( is_string( $key ) && ( 'color' === $key || '_color' === substr( $key, -6 ) || false !== strpos( $key, '_color_' ) ) && self::is_literal_color( $value ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * 一串元素裡「寫死的樣式」指紋：寫死的顏色、寫死的字型、動態標籤。page-write 用來判斷哪些是原本就有的（可以留）。
	 *
	 * @param array<int, mixed> $nodes 元素清單。
	 * @return array<string, array{id: string, key: string}>
	 */
	public static function literal_fingerprints( array $nodes ): array {
		$out = [];
		YSElementorTree::walk(
			$nodes,
			static function ( array $node ) use ( &$out ): void {
				$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];
				$controls = self::controls( self::type_of( $node ) );
				$id       = (string) ( $node['id'] ?? '' );
				foreach ( $settings as $key => $value ) {
					if ( ! is_string( $key ) ) {
						continue;
					}
					// 裝置版本（title_color_tablet）沒有獨立控制項，用基本名稱查。
					$base = (string) preg_replace( '/_(tablet|mobile|tablet_extra|mobile_extra|laptop|widescreen)$/', '', $key );
					$type = (string) ( $controls[ $key ]['type'] ?? $controls[ $base ]['type'] ?? '' );
					if ( ( 'color' === $type || ( '' === $type && ( 'color' === $base || '_color' === substr( $base, -6 ) ) ) ) && self::is_literal_color( $value ) ) {
						$out[ 'color:' . strtolower( trim( (string) $value ) ) ] = [ 'id' => $id, 'key' => $key ];
					} elseif ( ( 'font' === $type || '_font_family' === substr( $base, -12 ) ) && is_string( $value ) && '' !== trim( $value ) ) {
						$out[ 'font:' . strtolower( trim( $value ) ) ] = [ 'id' => $id, 'key' => $key ];
					} elseif ( '__dynamic__' === $key && ! empty( $value ) ) {
						$out[ 'dynamic:' . md5( (string) wp_json_encode( $value ) ) ] = [ 'id' => $id, 'key' => $key ];
					}
				}
				// Elementor 4 原子元件的本地樣式：{"$$type":"color","value":"#…"}。
				if ( isset( $node['styles'] ) && is_array( $node['styles'] ) ) {
					foreach ( self::atomic_literal_colors( $node['styles'] ) as $color ) {
						$out[ 'color:' . strtolower( $color ) ] = [ 'id' => $id, 'key' => 'styles' ];
					}
				}
				// 1.4.0：設定裡會讀資料的短代碼（文字編輯器、短代碼元件、按鈕文字…任何字串；YSShortcodeGuard）：頁面上原本就有的照收，新的拒收。
				// 1.4.0 補審 E：指紋一律綁元素 ID、設定路徑（清單的第幾項不算）與第幾個：以前只看短代碼本身，頁面上任何地方有一個，
				// 就能把同一個短代碼寫進別的元素、別的設定（洗成舊的）。換到別的元素、同一個位置變多、複製元素都算新的。
				// 1.4.0 複審 D3：靜態檢查之後，再加實際執行偵測攔到的（sig 是 p: 開頭，跟靜態的分開數；同一套綁元素 ID、路徑與第幾個）。
				$slots = [];
				$found = array_merge(
					\YangSheep\MCP\Security\YSShortcodeGuard::scan_value( $settings ),
					\YangSheep\MCP\Security\YSShortcodeGuard::probe_value( $settings )
				);
				foreach ( $found as $f ) {
					$slot           = $id . '|' . $f['path'] . '|' . $f['sig'];
					$slots[ $slot ] = ( $slots[ $slot ] ?? 0 ) + 1;
					$fp             = self::SHORTCODE_FP . $slot . '#' . $slots[ $slot ];
					$out[ $fp ] = [
						'id'   => $id,
						'key'  => '' !== $f['path'] ? $f['path'] : 'settings',
						'what' => \YangSheep\MCP\Security\YSShortcodeGuard::describe_one( $f ),
					];
				}
			}
		);
		// 1.4.0：會自己取資料的元件（JetEngine Dynamic Field…、Listing Grid）的資料來源設定，同一份指紋（YSElementorDataSources 檢查）。
		return $out + YSElementorDataSources::fingerprints( $nodes );
	}

	/**
	 * 原子元件樣式裡寫死的顏色。
	 *
	 * @param array<mixed> $styles 樣式。
	 * @param int          $depth  深度。
	 * @return string[]
	 */
	private static function atomic_literal_colors( array $styles, int $depth = 0 ): array {
		if ( $depth > 20 ) {
			return [];
		}
		$out = [];
		if ( 'color' === ( $styles['$$type'] ?? null ) && is_string( $styles['value'] ?? null ) ) {
			$out[] = trim( $styles['value'] );
		}
		foreach ( $styles as $item ) {
			if ( is_array( $item ) ) {
				$out = array_merge( $out, self::atomic_literal_colors( $item, $depth + 1 ) );
			}
		}
		return $out;
	}

	/**
	 * 管理員有沒有允許寫死的顏色與字型（預設不允許；規格 §2.3）。
	 */
	public static function literal_allowed(): bool {
		/**
		 * 允許 AI 寫死顏色與字型（預設 false＝拒收，要用 Kit 全站色與字型）。
		 *
		 * @param bool $allowed 是否允許。
		 */
		return true === apply_filters( 'ys_mcp_elementor_allow_literal', false );
	}

	/**
	 * 新寫入的元素裡，不在 allowed（原本就有的）裡面的寫死樣式；回錯誤清單（允許時回空，警告另外處理）。
	 *
	 * @param array<int, mixed>                             $nodes   要寫的元素。
	 * @param array<string, array{id: string, key: string}> $allowed 原本就有的指紋。
	 * @return array<int, array<string, mixed>>
	 */
	public static function new_literals( array $nodes, array $allowed ): array {
		$errors = [];
		foreach ( self::literal_fingerprints( $nodes ) as $fp => $where ) {
			if ( isset( $allowed[ $fp ] ) || 0 === strpos( $fp, YSElementorDataSources::FP ) ) {
				continue; // 資料來源設定由 YSElementorDataSources::violations 檢查（不是寫死的樣式）。
			}
			if ( 0 === strpos( $fp, self::SHORTCODE_FP ) ) {
				$errors[] = [
					'id'      => $where['id'],
					'path'    => $where['key'],
					'code'    => \YangSheep\MCP\Security\YSShortcodeGuard::CODE,
					'message' => '會讀資料的短代碼 ' . ( $where['what'] ?? '' ) . '。' . \YangSheep\MCP\Security\YSShortcodeGuard::rule(),
				];
				continue;
			}
			[ $kind, $value ] = explode( ':', $fp, 2 );
			$code     = 'color' === $kind ? 'literal_color_rejected' : ( 'font' === $kind ? 'literal_font_rejected' : 'dynamic_tag_rejected' );
			$message  = 'color' === $kind
				? sprintf( /* translators: 1: 色碼 2: 設定 */ __( '寫死的顏色 %1$s（設定 %2$s）。顏色請用 Kit 全站色：用 element-set-style 的 colors，或在設定的 __globals__ 寫 globals/colors?id=…（kit-get 查 ID）。', 'ys-mcp' ), $value, $where['key'] )
				: ( 'font' === $kind
					? sprintf( /* translators: 1: 字型 2: 設定 */ __( '寫死的字型 %1$s（設定 %2$s）。字型請用 Kit 全站字型（element-set-style 的 typography）。', 'ys-mcp' ), $value, $where['key'] )
					: '不能直接寫新的 __dynamic__（原始標籤字串）。要綁動態標籤請在元素上用 dynamic：{ "控制項": { "tag": 標籤名稱, "settings": { … } } }（element-set-content 的 dynamic 參數，或 insert／page-write 元素物件裡的 dynamic 鍵），由伺服器檢查後組成；可用的標籤用 elementor-dynamic-tags-list 查。' );
			$errors[] = [
				'id'      => $where['id'],
				'path'    => $where['key'],
				'code'    => $code,
				'message' => $message,
			];
		}
		return $errors;
	}
}
