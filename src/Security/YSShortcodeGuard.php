<?php
/**
 * 會讀資料的短代碼（1.4.0）
 *
 * 內容裡直接寫短代碼，可以繞過 Elementor／JetEngine 工具的資料來源規則（前台渲染時執行，不經過任何元件檢查）：
 * - [jet_engine component="meta_field" post_id="123" field="_billing_phone"]：讀任意文章的任意 meta；component="option" 讀選項頁。
 * - [jet_engine_data …]：整個 JetEngine Dynamic Field 由屬性決定（來源、meta 鍵、object_context="current_user"、filter callback）。
 * - [jet_engine_condition …]：拿任意 meta 或使用者資料當條件，內容顯示與否就洩漏了資料。
 * - [acf field="…" post_id="…"]：讀任意文章、選項頁（post_id="option"）或使用者（post_id="user_1"）的 ACF 欄位。
 * - [elementor-element k data]：直接輸出一份 Elementor 元素資料，跳過所有元件規則。
 * - [elementor-template id]：輸出任意 Elementor 文章，不看文章狀態（Elementor 只擋密碼保護）；只收已發布（沒有密碼）、
 *   或綁定帳號能編輯的。
 * - JetEngine 日曆會把 [jet-engine …] 換回 [jet_engine …] 再執行，所以連字號寫法（jet-engine、jet-engine_data…）一樣算。
 * - Elementor 的動態標籤字串 [elementor-tag … settings="（網址編碼的 JSON）"]：解開 settings 再掃（Elementor Pro 的
 *   Shortcode 動態標籤會執行裡面的短代碼）。
 *
 * 新出現的一律拒收（ys_mcp_data_shortcode；不看 unfiltered_html、不吃「允許原始 HTML」、不能核准）；
 * 舊內容本來就有的（同一把鍵、數量沒有變多）照收並警告，規則同 YSHtmlGuard 的新舊比對。
 * 寫入工具經 YSHtmlGuard::check_document()／check_value() 自動套用；Elementor 寫入工具用元素指紋
 * （YSElementorRules::literal_fingerprints() 的 shortcode: 指紋），YS CART 商品描述另外呼叫 check_document()。
 * 1.4.0 複審：兩層括號 [[jet_engine …]] 不算跳脫（Elementor 文字編輯器先執行一次短代碼，輸出進 the_content 又執行一次），
 * 照字面顯示要寫十六進位 &#x5B;（十進位 &#91; 出現在短代碼輸出裡會被 WordPress 換回 [）；存檔前會被過濾或解析時會換掉的（wp_kses_post、拿掉標籤、%xx、反斜線、&#91;、\x5b）內容，換完的樣子也看；
 * 沒有閉合的開頭（「標題 [jet_engine」）也算（JetEngine 巨集換成站上資料後可以補成完整的短代碼）。
 *
 * @package YangSheep\MCP\Security
 */

namespace YangSheep\MCP\Security;

use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;

defined( 'ABSPATH' ) || exit;

final class YSShortcodeGuard {

	/** 錯誤碼。 */
	public const CODE = 'ys_mcp_data_shortcode';

	/** 加更多短代碼的 filter（只能加，不能拿掉內建的）：回 [ 名稱 => 原因 ] 或 [ 名稱, … ]。 */
	public const FILTER = 'ys_mcp_data_shortcodes';

	/** 一律不收的短代碼 => 原因。 */
	private const DENIED = [
		'jet_engine'           => '依參數讀任意文章的 meta（component="meta_field" 的 post_id、field）或 JetEngine 選項頁（component="option"）',
		'jet_engine_data'      => '整個 JetEngine Dynamic Field 由屬性決定（來源、meta 鍵、object_context="current_user" 這類情境、filter callback）',
		'jet_engine_condition' => '拿任意 meta 或使用者資料當顯示條件，內容出不出現就洩漏了資料',
		'acf'                  => '依參數讀任意文章、選項頁（post_id="option"）或使用者（post_id="user_1"）的 ACF 欄位',
		'elementor-element'    => '直接輸出一份 Elementor 元素資料，跳過所有元件規則',
	];

	/** 有條件開放：id 要是已發布（沒有密碼）的文章，或綁定帳號能編輯它。 */
	private const TEMPLATE = 'elementor-template';

	/** 不擋，但它的 settings（網址編碼的 JSON）裡可能藏短代碼：解開再掃。 */
	private const TAG = 'elementor-tag';

	/** 遞迴上限。 */
	private const MAX_DEPTH = 24;

	/** 一份內容最多記幾個發現（超過時加一個整份內容的發現：內容沒變才算舊的）。 */
	private const MAX_FINDINGS = 200;

	/** 錯誤訊息最多列幾個。 */
	private const MAX_LIST = 5;

	/** 這次掃描的短代碼名稱 => 原因（scan 開頭算一次）。 */
	private static array $names = [];

	/* ───────────── 檢查（YSHtmlGuard 與寫入工具用） ───────────── */

	/**
	 * 整篇內容：跟舊內容比，新出現的拒收、舊的只警告。
	 *
	 * @param string $content 要寫的內容。
	 * @param string $old     資料庫裡的舊內容（新建時空字串）。
	 * @param string $field   訊息裡的欄位名。
	 * @return string[]|\WP_Error 警告。
	 */
	public static function check_document( string $content, string $old, string $field ) {
		$new = self::scan_document( $content );
		if ( [] === $new ) {
			return [];
		}
		$split = YSHtmlGuard::diff( $new, '' === $old ? [] : self::scan_document( $old ) );
		return self::decide( $split['fresh'], $split['legacy'], $field );
	}

	/**
	 * 任意值（設定、meta、option、工具參數…）：每個字串遞迴檢查；跟舊值比，新出現的拒收、舊的只警告。
	 *
	 * @param mixed  $value 要寫的值。
	 * @param mixed  $old   舊值（沒有時 null）。
	 * @param string $field 訊息裡的欄位名。
	 * @return string[]|\WP_Error 警告。
	 */
	public static function check_value( $value, $old, string $field ) {
		$new = self::scan_value( $value );
		if ( [] === $new ) {
			return [];
		}
		$split = YSHtmlGuard::diff( $new, null === $old ? [] : self::scan_value( $old ) );
		return self::decide( $split['fresh'], $split['legacy'], $field );
	}

	/**
	 * 一份內容裡的發現（原文、拿掉區塊註解後、區塊屬性）。
	 *
	 * @param string $content 內容。
	 * @return array<int, array<string, string>>
	 */
	public static function scan_document( string $content ): array {
		$out = [];
		self::begin();
		self::scan_string( $content, '', 0, $out );
		return self::capped( $out, $content );
	}

	/**
	 * 任意值裡的發現（鍵：路徑＋短代碼；sig：只看短代碼，Elementor 指紋用）。
	 *
	 * @param mixed $value 值。
	 * @return array<int, array<string, string>>
	 */
	public static function scan_value( $value ): array {
		$out = [];
		self::begin();
		self::scan_tree( $value, '', 0, $out );
		return self::capped( $out, $value );
	}

	/**
	 * 不開放的短代碼名稱 => 原因（含 filter 加的、JetEngine 日曆會換回來的連字號寫法；不含有條件開放的 elementor-template）。
	 *
	 * @return array<string, string>
	 */
	public static function denied(): array {
		$list  = self::DENIED;
		$extra = apply_filters( self::FILTER, [] );
		foreach ( is_array( $extra ) ? $extra : [] as $tag => $why ) {
			if ( is_int( $tag ) ) {
				$tag = $why;
				$why = '';
			}
			if ( ! is_string( $tag ) || 1 !== preg_match( '/^[^<>&\/\[\]\x00-\x20=]{1,64}$/', $tag ) || isset( $list[ $tag ] ) ) {
				continue;
			}
			$list[ $tag ] = is_string( $why ) && '' !== $why ? $why : '網站設定為會讀資料的短代碼（ys_mcp_data_shortcodes）';
		}
		// JetEngine 日曆（decode_engine_shortcode）把 [jet-engine 換回 [jet_engine 再執行：jet-engine、jet-engine_data… 一樣不收。
		foreach ( $list as $tag => $why ) {
			if ( 0 === strpos( $tag, 'jet_engine' ) ) {
				$alias = 'jet-engine' . substr( $tag, 10 );
				if ( ! isset( $list[ $alias ] ) ) {
					$list[ $alias ] = $why . '（JetEngine 日曆會把 [jet-engine 換回 [jet_engine 執行）';
				}
			}
		}
		return $list;
	}

	/**
	 * 給 AI 看的規則說明（錯誤訊息後半段；Elementor 的錯誤也用）。
	 */
	public static function rule(): string {
		return 'MCP 寫入不收會依參數讀資料的短代碼（jet_engine、jet_engine_data、jet_engine_condition、acf、elementor-element，'
			. '與不公開文章的 elementor-template；不看 unfiltered_html、不能核准）：它們在前台執行時直接讀任意文章、選項頁或使用者的資料，'
			. '繞過 Elementor／JetEngine 工具的資料來源規則。要顯示欄位請用 Elementor 動態標籤或 JetEngine 元件（elementor-dynamic 指引）；'
			. '要照字面顯示短代碼，開頭的 [ 請寫成十六進位實體 &#x5B;（例：&#x5B;jet_engine …]）。十進位 &#91;、兩層括號 [[…]] 都不算跳脫：'
			. '短代碼輸出裡的 &#91; 會被 WordPress 換回 [、[[x]] 會變成 [x]，Elementor 文字編輯器執行一次、頁面輸出又執行一次就生效；'
			. '用 HTML 標籤、%xx、反斜線（\x5b）把名稱拆開也一樣不收（檢查看存檔、解析後的樣子）；'
			. '沒有閉合的開頭（例「標題 [jet_engine」「標題 [jet_e」）也不收：JetEngine 會把巨集換成這段文字，接上後面的設定就是完整的短代碼。';
	}

	/**
	 * 一個發現的說明（錯誤、警告、Elementor 用）。
	 *
	 * @param array<string, string> $f 發現。
	 */
	public static function describe_one( array $f ): string {
		return '[' . $f['tag'] . ']（' . $f['why'] . '）：' . $f['text'];
	}

	/* ───────────── 掃描 ───────────── */

	/** 這次要找的短代碼名稱。 */
	private static function begin(): void {
		self::$names = self::denied();
	}

	/**
	 * 值（陣列、物件、字串）遞迴。
	 *
	 * @param mixed                             $value 值。
	 * @param string                            $path  鍵路徑。
	 * @param int                               $depth 深度。
	 * @param array<int, array<string, string>> $out   發現。
	 */
	private static function scan_tree( $value, string $path, int $depth, array &$out ): void {
		if ( count( $out ) >= self::MAX_FINDINGS ) {
			return;
		}
		if ( $depth > self::MAX_DEPTH ) {
			$out[] = self::finding( '?', '太深，沒辦法逐一檢查', md5( (string) wp_json_encode( $value ) ), $path, 'd' );
			return;
		}
		if ( is_string( $value ) ) {
			self::scan_string( $value, $path, $depth, $out );
			return;
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return;
		}
		foreach ( $value as $key => $item ) {
			// 數字索引不算進路徑：清單裡的項目換了順序，舊的照樣算舊的。
			self::scan_tree( $item, $path . '/' . ( is_int( $key ) ? '#' : (string) $key ), $depth + 1, $out );
		}
	}

	/**
	 * 一個字串：原文；有區塊註解時再看拿掉註解後與區塊屬性；像 JSON 時解開一層再看。
	 *
	 * @param string                            $text  字串。
	 * @param string                            $path  鍵路徑。
	 * @param int                               $depth 深度。
	 * @param array<int, array<string, string>> $out   發現。
	 */
	private static function scan_string( string $text, string $path, int $depth, array &$out ): void {
		// 沒有 [ 也沒有 JSON 跳脫的 [（區塊屬性解開後會變成 [）就不用看。
		// 1.4.0 複審：實體（&#91;）與反斜線跳脫（\x5b、\133）也會變回 [，有這兩種的也要看。
		if ( false === strpos( $text, '[' ) && false === stripos( $text, '\\u005b' ) && false === strpos( $text, '&#' ) && false === strpos( $text, '\\' ) ) {
			return;
		}
		self::scan_text( $text, $path, 'o', $depth, $out );
		// 1.4.0 複審 C：先檢查後過濾——存檔或輸出前被過濾掉的東西可以把名稱拆開（[jet<x></x>_engine …] 過 wp_kses_post 就是
		// [jet_engine …]）；過濾後的幾種樣子也看。
		foreach ( self::filtered_views( $text ) as $view => $filtered ) {
			self::scan_text( $filtered, $path, $view, $depth, $out );
		}
		if ( false !== strpos( $text, '<!--' ) ) {
			$segments = [];
			$strip    = YSGsBlockText::strip_delimiters( $text, $segments );
			if ( is_string( $strip ) && $strip !== $text ) {
				self::scan_text( $strip, $path, 's', $depth, $out );
			}
			$openers = is_wp_error( $strip ) ? [] : YSGsBlockText::openers( $text );
			foreach ( is_array( $openers ) ? $openers : [] as $opener ) {
				if ( is_array( $opener['attrs'] ?? null ) && [] !== $opener['attrs'] ) {
					self::scan_tree( $opener['attrs'], $path . '|wp:' . (string) $opener['name'], $depth + 1, $out );
				}
			}
		}
		$trim = ltrim( $text );
		if ( '' !== $trim && in_array( $trim[0], [ '{', '[', '"' ], true ) ) {
			$decoded = json_decode( $trim, true );
			if ( is_array( $decoded ) ) {
				self::scan_tree( $decoded, $path . '|json', $depth + 1, $out );
			} elseif ( is_string( $decoded ) && $decoded !== $text ) {
				self::scan_string( $decoded, $path . '|json', $depth + 1, $out );
			}
		}
	}

	/**
	 * 1.4.0 複審 C：文字存檔或輸出前會被過濾成的樣子（跟原文、彼此不同的才回；掃法代號 => 文字）：
	 * - k：wp_kses_post（沒有 unfiltered_html 的綁定帳號存文章內容；YS CART 描述、頁籤、WooCommerce 描述存檔前）。
	 * - t：strip_tags（標題、摘要存檔的 kses 只留很少的標籤；拿掉全部標籤涵蓋它）。
	 * - x：sanitize_textarea_field（純文字欄位：拿掉標籤、%xx 編碼，例如 YS CART 短描述）。
	 * - u：拿掉反斜線（meta、選項存檔前 wp_unslash）。
	 * - e：實體換回括號（&#91;、&#093;…）：WordPress do_shortcode 結尾的 unescape_invalid_shortcodes() 把 &#91;／&#93; 換回 [／]。
	 *   原文裡的 &#91; 執行前會先被改成 &#091;（不換回），但短代碼輸出裡的會換回（例 [caption caption="\x26#91;jet_engine …"]），
	 *   Elementor 文字編輯器先跑一次 do_shortcode，頁面輸出再跑一次就執行；原文直接寫的也一起擋（求保守）。
	 * - c：stripcslashes（短代碼屬性解析會做：caption="\x5bjet_engine …\x5d" 經 [caption] 原樣輸出就是 [jet_engine …]）。
	 * - ce、ke、kc、kce：上面幾種串起來（過 wp_kses_post 之後再換實體、再拿掉跳脫）。
	 * 原文沒有 <、%、&、反斜線、控制字元時這幾種都跟原文一樣，不用算。十六進位實體（&#x5B;）WordPress 不會換回，是照字面顯示的寫法。
	 *
	 * @param string $text 文字。
	 * @return array<string, string>
	 */
	private static function filtered_views( string $text ): array {
		if ( 1 !== preg_match( '/[<%&\\\\\x00-\x08\x0B\x0C\x0E-\x1F]/', $text ) ) {
			return [];
		}
		$kses  = (string) wp_kses_post( $text );
		$slash = stripcslashes( $text );
		$kc    = stripcslashes( $kses );
		$views = [
			'k'   => $kses,
			't'   => strip_tags( $text ), // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- 要的是單純拿掉標籤（不 trim、不拿掉 script 內容）。
			'x'   => sanitize_textarea_field( $text ),
			'u'   => stripslashes( $text ),
			'e'   => self::unescape_brackets( $text ),
			'c'   => $slash,
			'ce'  => self::unescape_brackets( $slash ),
			'ke'  => self::unescape_brackets( $kses ),
			'kc'  => $kc,
			'kce' => self::unescape_brackets( $kc ),
		];
		$seen = [ $text => true ];
		$out  = [];
		foreach ( $views as $view => $one ) {
			if ( isset( $seen[ $one ] ) || false === strpos( $one, '[' ) ) {
				continue;
			}
			$seen[ $one ] = true;
			$out[ $view ] = $one;
		}
		return $out;
	}

	/**
	 * 十進位實體 &#91;、&#93;（可以多寫幾個 0）換回 [、]（WordPress unescape_invalid_shortcodes() 換的是 &#91;／&#93;，多換前導 0 的寫法求保守）。
	 *
	 * @param string $text 文字。
	 */
	public static function unescape_brackets( string $text ): string {
		if ( false === strpos( $text, '&#' ) ) {
			return $text;
		}
		return (string) preg_replace( [ '/&#0*91;/', '/&#0*93;/' ], [ '[', ']' ], $text );
	}

	/**
	 * 一段文字裡的短代碼（照 WordPress 的短代碼正則；包起來的內容再掃）。
	 *
	 * @param string                            $text  文字。
	 * @param string                            $path  鍵路徑。
	 * @param string                            $view  掃法（o＝原文、s＝拿掉區塊註解後）。
	 * @param int                               $depth 深度。
	 * @param array<int, array<string, string>> $out   發現。
	 */
	private static function scan_text( string $text, string $path, string $view, int $depth, array &$out ): void {
		if ( false === strpos( $text, '[' ) || count( $out ) >= self::MAX_FINDINGS ) {
			return;
		}
		if ( $depth > self::MAX_DEPTH ) {
			$out[] = self::finding( '?', '短代碼包太多層，沒辦法逐一檢查', $text, $path, $view );
			return;
		}
		// 1.4.0 複審：第一輪只用被拒的名稱對全文。以前 elementor-tag、elementor-template 跟被拒的名稱放在同一個正則裡，
		// 「[elementor-tag [jet_engine …]」整段被對成 elementor-tag（被拒的短代碼變成它的屬性）；網站沒註冊 elementor-tag 時，
		// WordPress 跳過它、照樣執行裡面的 [jet_engine …]。分開對，任何包裝都吞不掉。
		$found = preg_match_all( '/' . get_shortcode_regex( array_keys( self::$names ) ) . '/', $text, $m, PREG_SET_ORDER );
		if ( false === $found ) {
			// 正則跑不完（很長的內容）：當作有發現，鍵含整段文字（沒變才算舊的）。
			$out[] = self::finding( '?', '內容太大，沒辦法檢查短代碼', $text, $path, $view );
			return;
		}
		foreach ( $m as $one ) {
			// 1.4.0 複審 A：[[tag]] 不再當跳脫。Elementor 文字編輯器先 do_shortcode 一次把 [[x]] 變 [x]，輸出再進 the_content
			// （priority 11 的 do_shortcode）就執行；舊內容本來就有的照指紋照收。照字面顯示請寫 &#x5B;。
			$tag   = (string) $one[2];
			$out[] = self::finding( $tag, self::$names[ $tag ] ?? '會讀資料', $one[0], $path, $view );
			if ( isset( $one[5] ) && '' !== $one[5] ) {
				self::scan_text( (string) $one[5], $path, $view, $depth + 1, $out );
			}
		}
		// 第二輪：elementor-template（id 要公開或能編輯）、elementor-tag（解開 settings）；屬性與包起來的內容再掃一次（巢狀的包裝）。
		$found = preg_match_all( '/' . get_shortcode_regex( [ self::TEMPLATE, self::TAG ] ) . '/', $text, $m, PREG_SET_ORDER );
		if ( false === $found ) {
			$out[] = self::finding( '?', '內容太大，沒辦法檢查短代碼', $text, $path, $view );
			return;
		}
		foreach ( $m as $one ) {
			$tag  = (string) $one[2];
			$atts = shortcode_parse_atts( (string) $one[3] );
			$atts = is_array( $atts ) ? $atts : [];
			if ( self::TAG === $tag ) {
				$settings = isset( $atts['settings'] ) && is_string( $atts['settings'] ) ? json_decode( urldecode( $atts['settings'] ), true ) : null;
				if ( is_array( $settings ) ) {
					self::scan_tree( $settings, $path . '|elementor-tag', $depth + 1, $out );
				}
			} else {
				$why = self::template_problem( $atts );
				if ( null !== $why ) {
					$out[] = self::finding( $tag, $why, $one[0], $path, $view );
				}
			}
			foreach ( [ 3, 5 ] as $part ) {
				if ( isset( $one[ $part ] ) && false !== strpos( (string) $one[ $part ], '[' ) ) {
					self::scan_text( (string) $one[ $part ], $path, $view, $depth + 1, $out );
				}
			}
		}
		self::scan_openers( $text, $path, $view, $out );
	}

	/**
	 * 1.4.0 複審：沒有閉合的開頭（「標題 [jet_engine」「前綴 [acf」）也算。JetEngine 會跑短代碼的欄位先把巨集換成站上的資料再執行：
	 * 文章標題是「[jet_engine」時，「%title% component=option …]」換完就是完整的短代碼。名稱後面接的不是英數字、底線、連字號
	 * （空白、]、/、引號、字串結尾…，跟 WordPress 短代碼正則一樣）就算開頭。
	 * 後面還有 ] 的開頭都已經被上面的短代碼正則整段對到（屬性可以是 ] 以外的任何字），這裡只看最後一個 ] 之後的部分。
	 *
	 * @param string                            $text 文字。
	 * @param string                            $path 鍵路徑。
	 * @param string                            $view 掃法。
	 * @param array<int, array<string, string>> $out  發現。
	 */
	private static function scan_openers( string $text, string $path, string $view, array &$out ): void {
		$end  = strrpos( $text, ']' );
		$tail = false === $end ? $text : substr( $text, $end + 1 );
		if ( false === strpos( $tail, '[' ) ) {
			return;
		}
		$names = array_merge( array_keys( self::$names ), [ self::TEMPLATE ] );
		$alt   = implode( '|', array_map( static fn( string $n ): string => preg_quote( $n, '/' ), $names ) );
		if ( preg_match_all( '/\[(' . $alt . ')(?![\w-])/', $tail, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $one ) {
				$tag   = (string) $one[1];
				$why   = self::$names[ $tag ] ?? '輸出任意 Elementor 文章，判斷不了 id';
				$out[] = self::finding( $tag, $why . '；這是沒有閉合的開頭，後面接上的文字（例如 JetEngine 把巨集換成這段文字）就能補成完整的短代碼', $one[0], $path, $view, true );
			}
		}
		// 1.4.0 複審：字串最後是「[」加某個被拒名稱的開頭幾個字（「[jet_e」「[ac」；至少一個名稱字元，只有「[」不算）：
		// 巨集換成這段文字，後面接上「ngine component=option …]」就拼成完整的短代碼。
		if ( 1 === preg_match( '/\[([\w-]+)$/', $tail, $end_m ) ) {
			$prefix = (string) $end_m[1];
			foreach ( $names as $tag ) {
				if ( $prefix !== $tag && 0 === strpos( $tag, $prefix ) ) {
					$why   = '短代碼名稱只寫了開頭（可以補成 [' . $tag . ']：' . ( self::$names[ $tag ] ?? '輸出任意 Elementor 文章' ) . '）；接上後面的文字（例如 JetEngine 把巨集換成這段文字）就是完整的短代碼';
					$out[] = self::finding( $tag, $why, $end_m[0], $path, $view, true );
					break;
				}
			}
		}
	}

	/**
	 * elementor-template：id 要是已發布、沒有密碼的文章，或綁定帳號能編輯它；可以回 null，不行回原因。
	 *
	 * @param array<string, string> $atts 屬性。
	 */
	private static function template_problem( array $atts ): ?string {
		$raw = trim( (string) ( $atts['id'] ?? '' ) );
		if ( '' === $raw ) {
			return null; // 沒有 id 不輸出任何東西。
		}
		if ( ! ctype_digit( $raw ) || (int) $raw <= 0 ) {
			return '輸出任意 Elementor 文章；id「' . mb_substr( $raw, 0, 20 ) . '」不是正整數，判斷不了是哪一篇';
		}
		$post = get_post( (int) $raw );
		if ( ! $post instanceof \WP_Post ) {
			return '輸出任意 Elementor 文章；找不到 #' . $raw;
		}
		if ( ( 'publish' === $post->post_status && '' === (string) $post->post_password ) || current_user_can( 'edit_post', $post->ID ) ) {
			return null;
		}
		return '輸出任意 Elementor 文章（不看文章狀態）；#' . $post->ID . ' 不是公開的已發布文章（狀態 ' . $post->post_status . ( '' !== (string) $post->post_password ? '、有密碼' : '' ) . '），綁定帳號也不能編輯它';
	}

	/**
	 * 一個發現。
	 *
	 * @param string $tag  短代碼名稱（? ＝沒辦法檢查）。
	 * @param string $why  原因。
	 * @param string $text 短代碼原文（鍵用；說明截短）。
	 * @param string $path 鍵路徑。
	 * @param string $view 掃法。
	 * @param bool   $open 1.4.0 複審：沒有閉合的開頭（「[acf」這種指紋不分內容都一樣；Elementor 的指紋要照數量比，見 YSElementorRules）。
	 * @return array<string, string>
	 */
	private static function finding( string $tag, string $why, string $text, string $path, string $view, bool $open = false ): array {
		$norm = (string) preg_replace( '/\s+/u', ' ', trim( $text ) );
		$sig  = $tag . '|' . md5( $norm );
		return [
			'kind' => 'shortcode',
			'tag'  => $tag,
			'why'  => $why,
			'text' => mb_substr( $norm, 0, 120 ) . ( mb_strlen( $norm ) > 120 ? '…' : '' ),
			'path' => ltrim( $path, '/' ),
			'sig'  => $sig,
			'key'  => $view . '|' . $path . '|' . $sig,
			'open' => $open ? '1' : '',
		];
	}

	/**
	 * 發現超過上限：留前面的，再加一個整份內容的發現（內容沒變才算舊的；不加的話舊內容塞滿上限，新加的會被截掉而漏擋）。
	 *
	 * @param array<int, array<string, string>> $out   發現。
	 * @param mixed                             $whole 整份內容。
	 * @return array<int, array<string, string>>
	 */
	private static function capped( array $out, $whole ): array {
		if ( count( $out ) < self::MAX_FINDINGS ) {
			return $out;
		}
		$out   = array_slice( $out, 0, self::MAX_FINDINGS );
		$out[] = self::finding( '?', '會讀資料的短代碼超過 ' . self::MAX_FINDINGS . ' 個，沒辦法逐一跟舊內容比對', is_string( $whole ) ? $whole : (string) wp_json_encode( $whole ), '', 'cap' );
		return $out;
	}

	/* ───────────── 判斷 ───────────── */

	/**
	 * 新的拒收、舊的只警告。
	 *
	 * @param array<int, array<string, string>> $fresh  新的發現。
	 * @param array<int, array<string, string>> $legacy 舊內容就有的發現。
	 * @param string                            $field  欄位名。
	 * @return string[]|\WP_Error
	 */
	private static function decide( array $fresh, array $legacy, string $field ) {
		$warnings = [];
		if ( [] !== $legacy ) {
			$warnings[] = $field . '：既有內容含會讀資料的短代碼（沒有變動，這次照收、沒有拿掉）：' . self::listing( $legacy ) . '。';
		}
		if ( [] === $fresh ) {
			return $warnings;
		}
		$details = [];
		$listed  = [];
		foreach ( $fresh as $f ) {
			// 同一個短代碼在原文與過濾後的樣子都找得到時只列一次。
			if ( count( $details ) >= 20 ) {
				break;
			}
			if ( isset( $listed[ $f['sig'] . '|' . $f['path'] ] ) ) {
				continue;
			}
			$listed[ $f['sig'] . '|' . $f['path'] ] = true;
			$item = [
				'kind'      => 'shortcode',
				'field'     => $field,
				'shortcode' => $f['tag'],
				'message'   => mb_substr( self::describe_one( $f ), 0, 200 ),
			];
			if ( '' !== $f['path'] ) {
				$item['path'] = mb_substr( $f['path'], 0, 120 );
			}
			$details[] = $item;
		}
		return new \WP_Error(
			self::CODE,
			$field . ' 有會讀資料的短代碼，沒有寫入：' . self::listing( $fresh ) . '。' . self::rule(),
			[ 'details' => $details ]
		);
	}

	/**
	 * 發現串成一行（同一個短代碼只列一次）。
	 *
	 * @param array<int, array<string, string>> $findings 發現。
	 */
	private static function listing( array $findings ): string {
		$seen = [];
		foreach ( $findings as $f ) {
			$seen[ $f['sig'] ] = self::describe_one( $f );
		}
		$list = array_values( $seen );
		return implode( '；', array_slice( $list, 0, self::MAX_LIST ) ) . ( count( $list ) > self::MAX_LIST ? '…（共 ' . count( $list ) . ' 個）' : '' );
	}
}
