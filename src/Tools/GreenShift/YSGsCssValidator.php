<?php
/**
 * GreenShift：CSS 檢查（local-css-set、class-upsert、markup-validate 共用）
 *
 * 拒收（規格 §1.3）：
 * - 含 < 後面接英文字母、/、!、?（_gspb_post_css 前台輸出沒有過濾 HTML，</style> 可插入任意 HTML，規格 F4；0.3.0-beta.11 起
 *   媒體查詢的 width < 600px、<=、<數字 照收）、@import、expression(、
 *   javascript:、data:text/html、behavior:、-moz-binding；
 * - 選擇器超出範圍：每個選擇器都要以 .該類別 開頭（可前置 body ），不准 :root、html、body{}、*；
 * - css 欄位裡的 @keyframes 等其他 at-rule（請放 extra_css）。
 * 警告：寫死顏色（附建議的調色盤變數）、調色盤變數少了 hex 保底、local 類別名與全域類別同名。
 * 調色盤三層 fallback 兩種寫法都接受：
 *   var(--wp--preset--color--palette-color-N, var(--theme-palette-color-N, #hex))（建議）
 *   var(--theme-palette-color-N, var(--paletteColorN, #hex))
 *
 * @package YangSheep\MCP\Tools\GreenShift
 */

namespace YangSheep\MCP\Tools\GreenShift;

defined( 'ABSPATH' ) || exit;

final class YSGsCssValidator {

	/** 會帶顏色的屬性。 */
	private const COLOR_PROPS = [
		'color',
		'background',
		'background-color',
		'background-image',
		'border',
		'border-color',
		'border-top',
		'border-right',
		'border-bottom',
		'border-left',
		'border-top-color',
		'border-right-color',
		'border-bottom-color',
		'border-left-color',
		'outline',
		'outline-color',
		'box-shadow',
		'text-shadow',
		'fill',
		'stroke',
		'text-decoration',
		'text-decoration-color',
		'caret-color',
		'column-rule',
		'column-rule-color',
		'accent-color',
		'--',
	];

	/** 常見色名（只在顏色屬性的值裡比對）。 */
	private const NAMED_COLORS = [ 'black', 'white', 'red', 'green', 'blue', 'yellow', 'orange', 'purple', 'pink', 'brown', 'gray', 'grey', 'navy', 'teal', 'olive', 'maroon', 'lime', 'aqua', 'cyan', 'magenta', 'fuchsia', 'silver', 'gold', 'beige', 'ivory', 'indigo', 'violet', 'coral', 'salmon', 'tomato', 'crimson', 'khaki', 'lavender', 'tan', 'wheat', 'skyblue', 'steelblue', 'darkblue', 'darkred', 'darkgreen', 'lightgray', 'lightgrey', 'darkgray', 'darkgrey', 'whitesmoke', 'gainsboro' ];

	/**
	 * 一律拒收的片段（訊息後面會補「找到：…」）。0.3.0-beta.11：‹ 改成只擋後面接英文字母、/、!、?（TAG_OPEN；‹/style›、‹!--、‹script、‹?php），
	 * 媒體查詢的範圍寫法（width ‹ 600px、‹=、‹數字）照收。
	 */
	private const FORBIDDEN = [
		'@import'         => 'CSS 不能用 @import。',
		'expression('     => 'CSS 不能用 expression()。',
		'javascript:'     => 'CSS 不能含 javascript: 網址。',
		'vbscript:'       => 'CSS 不能含 vbscript: 網址。',
		'data:text/html'  => 'CSS 不能含 data:text/html。',
		'behavior:'       => 'CSS 不能用 behavior。',
		'-moz-binding'    => 'CSS 不能用 -moz-binding。',
		'@charset'        => 'CSS 不能用 @charset。',
		'@namespace'      => 'CSS 不能用 @namespace。',
	];

	/** 0.3.0-beta.11：會被瀏覽器當成標籤或註解開頭的 ‹（後面接英文字母、/、!、?）。 */
	private const TAG_OPEN = '/<[a-z\/!?]/i';

	/**
	 * 檢查一個類別的 CSS。
	 *
	 * @param string               $css   CSS。
	 * @param string               $class 這段 CSS 所屬的類別名（選擇器必須以它開頭）。
	 * @param string               $kind  local 或 global。
	 * @param array<string, mixed> $ctx   global_names（全域類別名）、palette（[N => #hex]）、path（錯誤訊息的位置）。
	 * @return array{errors: array<int, array<string, string>>, warnings: array<int, array<string, string>>}
	 */
	public static function validate( string $css, string $class, string $kind, array $ctx = [] ): array {
		$path     = (string) ( $ctx['path'] ?? $class );
		$errors   = self::forbidden( $css, $path );
		$warnings = [];
		if ( [] !== $errors ) {
			return [
				'errors'   => $errors,
				'warnings' => $warnings,
			];
		}
		$syntax = self::syntax( $css, $path );
		if ( null !== $syntax ) {
			return [
				'errors'   => [ $syntax ],
				'warnings' => [],
			];
		}

		foreach ( YSGsCssParser::split_rules( $css ) as [ $selector, $body ] ) {
			if ( 0 === stripos( $selector, '@media' ) ) {
				foreach ( YSGsCssParser::split_rules( $body ) as [ $inner_sel, $inner_body ] ) {
					if ( '' !== $inner_sel && '@' === $inner_sel[0] ) {
						$errors[] = self::item( 'css_at_rule_not_allowed', $path, '@media 裡不能再放 ' . self::short( $inner_sel ) . '。' );
						continue;
					}
					self::check_scope( $inner_sel, $class, $path, $errors );
					$warnings = array_merge( $warnings, self::check_colors( $inner_body, (array) ( $ctx['palette'] ?? [] ), $path ) );
				}
				continue;
			}
			if ( '' !== $selector && '@' === $selector[0] ) {
				$errors[] = self::item( 'css_at_rule_not_allowed', $path, 'css 只能放 .' . $class . ' 開頭的規則與 @media；' . self::short( $selector ) . ' 請放 extra_css。' );
				continue;
			}
			self::check_scope( $selector, $class, $path, $errors );
			$warnings = array_merge( $warnings, self::check_colors( $body, (array) ( $ctx['palette'] ?? [] ), $path ) );
		}

		if ( 'local' === $kind && in_array( $class, (array) ( $ctx['global_names'] ?? [] ), true ) ) {
			$warnings[] = self::item( 'local_hits_global', $path, sprintf( /* translators: %s: 類別 */ __( '.%s 是全域類別，全站都會變？請改用 greenshift-class-upsert，或另取一個本頁 local 類別名。', 'ys-mcp' ), $class ) );
		}
		return [
			'errors'   => $errors,
			'warnings' => $warnings,
		];
	}

	/**
	 * 檢查 extra_css（放 @keyframes 與表達不了的規則，選擇器用 {CURRENT} 代表類別）。
	 *
	 * @param string               $extra extra_css。
	 * @param array<string, mixed> $ctx   palette、path。
	 * @return array{errors: array<int, array<string, string>>, warnings: array<int, array<string, string>>}
	 */
	public static function validate_extra( string $extra, array $ctx = [] ): array {
		$path   = (string) ( $ctx['path'] ?? 'extra_css' );
		$errors = self::forbidden( $extra, $path );
		if ( [] !== $errors ) {
			return [
				'errors'   => $errors,
				'warnings' => [],
			];
		}
		$work   = str_replace( '{CURRENT}', '.ys-mcp-current', $extra );
		$syntax = self::syntax( $work, $path );
		if ( null !== $syntax ) {
			return [
				'errors'   => [ $syntax ],
				'warnings' => [],
			];
		}
		$warnings = [];
		foreach ( YSGsCssParser::split_rules( $work ) as [ $selector, $body ] ) {
			if ( preg_match( '/^@(-webkit-)?keyframes\s+[A-Za-z0-9_-]+$/i', $selector ) ) {
				continue;
			}
			if ( 0 === stripos( $selector, '@media' ) ) {
				foreach ( YSGsCssParser::split_rules( $body ) as [ $inner_sel, $inner_body ] ) {
					self::check_scope( $inner_sel, 'ys-mcp-current', $path, $errors, '{CURRENT}' );
					$warnings = array_merge( $warnings, self::check_colors( $inner_body, (array) ( $ctx['palette'] ?? [] ), $path ) );
				}
				continue;
			}
			self::check_scope( $selector, 'ys-mcp-current', $path, $errors, '{CURRENT}' );
			$warnings = array_merge( $warnings, self::check_colors( $body, (array) ( $ctx['palette'] ?? [] ), $path ) );
		}
		return [
			'errors'   => $errors,
			'warnings' => $warnings,
		];
	}

	/**
	 * 一段宣告裡的顏色檢查。
	 *
	 * @param string            $body    宣告區。
	 * @param array<int,string> $palette 調色盤 [N => #hex]。
	 * @param string            $path    位置。
	 * @return array<int, array<string, string>>
	 */
	public static function check_colors( string $body, array $palette, string $path ): array {
		$warnings = [];
		foreach ( YSGsCssParser::parse_decls( $body ) as [ $prop, $value ] ) {
			$is_custom_prop = 0 === strpos( $prop, '--' );
			if ( ! $is_custom_prop && ! in_array( $prop, self::COLOR_PROPS, true ) ) {
				continue;
			}
			$masked = self::mask_vars( $value, $chains );
			foreach ( $chains as $chain ) {
				if ( $chain['palette'] && ! $chain['literal'] ) {
					$warnings[] = self::item( 'palette_no_fallback', $path, sprintf( /* translators: %s: CSS 屬性 */ __( '%s 的調色盤變數少了 hex 保底，請寫成 var(--wp--preset--color--palette-color-N, var(--theme-palette-color-N, #hex))。', 'ys-mcp' ), $prop ) );
				}
			}
			$lenient_shadow = in_array( $prop, [ 'box-shadow', 'text-shadow' ], true ) || false !== stripos( $value, 'gradient(' );
			foreach ( self::literals( $masked, $lenient_shadow ) as $literal ) {
				$suggest    = self::suggest( $literal, $palette );
				$message    = '' !== $suggest ? sprintf( /* translators: 1: CSS 屬性 2: 顏色 3: 建議的寫法 */ __( '%1$s 寫死了顏色 %2$s，請改用調色盤變數，例：%3$s。', 'ys-mcp' ), $prop, $literal, $suggest ) : sprintf( /* translators: 1: CSS 屬性 2: 顏色 */ __( '%1$s 寫死了顏色 %2$s，請改用調色盤變數（先呼叫 greenshift-palette-get）。', 'ys-mcp' ), $prop, $literal );
				$warnings[] = self::item( 'hardcoded_color', $path, $message );
			}
		}
		return $warnings;
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 一律拒收的片段。
	 *
	 * @param string $css  CSS。
	 * @param string $path 位置。
	 * @return array<int, array<string, string>>
	 */
	private static function forbidden( string $css, string $path ): array {
		$errors = [];
		$lower  = strtolower( $css );
		$m      = [];
		$tag    = preg_match( self::TAG_OPEN, $css, $m, PREG_OFFSET_CAPTURE );
		if ( 1 === $tag || false === $tag ) {
			$errors[] = self::item(
				'css_forbidden',
				$path,
				'CSS 不能含 ‹ 後面接英文字母、/、!、?（會被當成 HTML，例如 ‹/style›、‹!--、‹script）；媒體查詢的 width ‹ 600px、‹= 照收。'
					. ( 1 === $tag ? self::found( $css, (int) $m[0][1] ) : '' )
			);
		}
		foreach ( self::FORBIDDEN as $needle => $message ) {
			$at = strpos( $lower, $needle );
			if ( false !== $at ) {
				$errors[] = self::item( 'css_forbidden', $path, $message . self::found( $css, $at ) );
			}
		}
		if ( preg_match( '/[\x{E000}-\x{F8FF}]/u', $css ) ) {
			$errors[] = self::item( 'private_use_char', $path, 'CSS 裡有 Unicode 私用區字元（U+E000–U+F8FF），請拿掉。' );
		}
		return $errors;
	}

	/**
	 * 大括號平衡與殘留陳述。
	 *
	 * @param string $css  CSS。
	 * @param string $path 位置。
	 * @return array<string, string>|null
	 */
	private static function syntax( string $css, string $path ): ?array {
		$plain = (string) preg_replace( '/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/s', '""', YSGsCssParser::strip_comments( $css ) );
		$depth = 0;
		$len   = strlen( $plain );
		for ( $i = 0; $i < $len; $i++ ) {
			if ( '{' === $plain[ $i ] ) {
				++$depth;
			} elseif ( '}' === $plain[ $i ] ) {
				--$depth;
				if ( $depth < 0 ) {
					break;
				}
			}
		}
		if ( 0 !== $depth ) {
			return self::item( 'css_syntax', $path, 'CSS 的大括號沒有成對。' );
		}
		// 頂層不能有大括號之外的殘留文字（例：少了選擇器的宣告）。
		$top = '';
		$d   = 0;
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $plain[ $i ];
			if ( '{' === $c ) {
				++$d;
				$top = '';
				continue;
			}
			if ( '}' === $c ) {
				--$d;
				continue;
			}
			if ( 0 === $d ) {
				$top .= $c;
			}
		}
		if ( '' !== trim( $top ) ) {
			return self::item( 'css_syntax', $path, 'CSS 結尾有不完整的規則：' . self::short( trim( $top ) ) . '。' );
		}
		if ( '' === trim( $plain ) ) {
			return self::item( 'css_syntax', $path, 'CSS 是空的。' );
		}
		return null;
	}

	/**
	 * 選擇器範圍。
	 *
	 * @param string                            $selector 選擇器（可能含逗號）。
	 * @param string                            $class    類別。
	 * @param string                            $path     位置。
	 * @param array<int, array<string, string>> $errors   錯誤（累加）。
	 * @param string                            $display  訊息裡顯示的類別寫法。
	 */
	private static function check_scope( string $selector, string $class, string $path, array &$errors, string $display = '' ): void {
		$display = '' !== $display ? $display : '.' . $class;
		$parts   = YSGsCssParser::split_selectors( $selector );
		if ( [] === $parts ) {
			$errors[] = self::item( 'css_selector_scope', $path, '有規則沒有選擇器。' );
			return;
		}
		foreach ( $parts as $part ) {
			if ( ! YSGsCssParser::selector_belongs( $part, $class ) ) {
				$shown    = str_replace( '.ys-mcp-current', '{CURRENT}', $part );
				$errors[] = self::item( 'css_selector_scope', $path, '選擇器「' . self::short( $shown ) . '」超出範圍：每個選擇器都要以 ' . $display . ' 開頭（可前置 body ），不能用 :root、html、body{}、*。' );
			}
		}
	}

	/**
	 * 把 var(...) 換成佔位，順便記下每條 var 鏈有沒有調色盤變數、最後有沒有實值保底。
	 *
	 * @param string                                       $value  值。
	 * @param array<int, array{palette: bool, literal: bool}> $chains 輸出：各條 var 鏈。
	 */
	private static function mask_vars( string $value, ?array &$chains ): string {
		$chains = [];
		$out    = '';
		$len    = strlen( $value );
		$i      = 0;
		while ( $i < $len ) {
			if ( 0 === strncasecmp( substr( $value, $i, 4 ), 'var(', 4 ) ) {
				$end = self::match_paren( $value, $i + 3 );
				if ( $end < 0 ) {
					$out .= substr( $value, $i );
					break;
				}
				$chains[] = self::analyze_var( substr( $value, $i + 4, $end - $i - 4 ) );
				$out     .= ' VAR ';
				$i        = $end + 1;
				continue;
			}
			$out .= $value[ $i ];
			++$i;
		}
		return $out;
	}

	/**
	 * 分析一條 var 鏈（var( 後面到對應的 ) 之前的內容）。
	 *
	 * @param string $inner 內容。
	 * @return array{palette: bool, literal: bool}
	 */
	private static function analyze_var( string $inner ): array {
		$comma    = self::top_level_comma( $inner );
		$name     = trim( false === $comma ? $inner : substr( $inner, 0, $comma ) );
		$fallback = false === $comma ? '' : trim( substr( $inner, $comma + 1 ) );
		$palette  = 1 === preg_match( '/^--(?:wp--preset--color--palette-color-\d+|theme-palette-color-\d+|paletteColor\d+)$/', $name );
		if ( '' === $fallback ) {
			return [
				'palette' => $palette,
				'literal' => false,
			];
		}
		if ( 0 === strncasecmp( $fallback, 'var(', 4 ) ) {
			$end = self::match_paren( $fallback, 3 );
			if ( $end === strlen( $fallback ) - 1 ) {
				$sub = self::analyze_var( substr( $fallback, 4, $end - 4 ) );
				return [
					'palette' => $palette || $sub['palette'],
					'literal' => $sub['literal'],
				];
			}
		}
		return [
			'palette' => $palette,
			'literal' => true,
		];
	}

	/**
	 * 找出寫死的顏色。
	 *
	 * @param string $masked         已把 var() 換掉的值。
	 * @param bool   $lenient_shadow 陰影或漸層：黑白半透明不算。
	 * @return string[]
	 */
	private static function literals( string $masked, bool $lenient_shadow ): array {
		$found = [];
		if ( preg_match_all( '/#[0-9a-fA-F]{3,8}\b/', $masked, $m ) ) {
			$found = array_merge( $found, $m[0] );
		}
		if ( preg_match_all( '/\b(?:rgba?|hsla?)\([^)]*\)/i', $masked, $m ) ) {
			foreach ( $m[0] as $fn ) {
				if ( $lenient_shadow && preg_match( '/^rgba?\(\s*(0\s*,\s*0\s*,\s*0|255\s*,\s*255\s*,\s*255)\s*[,\/]/i', $fn ) ) {
					continue;
				}
				$found[] = $fn;
			}
		}
		$words = (string) preg_replace( '/\b(?:rgba?|hsla?)\([^)]*\)|url\([^)]*\)|"[^"]*"|\'[^\']*\'/i', ' ', $masked );
		if ( preg_match_all( '/(?<![-\w#.])(' . implode( '|', self::NAMED_COLORS ) . ')(?![-\w(])/i', $words, $m ) ) {
			$found = array_merge( $found, $m[1] );
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * 找最接近的調色盤格，回可直接貼的三層字串。
	 *
	 * @param string            $literal 顏色。
	 * @param array<int,string> $palette 調色盤。
	 */
	private static function suggest( string $literal, array $palette ): string {
		$rgb = self::to_rgb( $literal );
		if ( null === $rgb || [] === $palette ) {
			return '';
		}
		$best      = null;
		$best_dist = PHP_INT_MAX;
		foreach ( $palette as $index => $hex ) {
			$p = self::to_rgb( (string) $hex );
			if ( null === $p ) {
				continue;
			}
			$dist = ( $p[0] - $rgb[0] ) ** 2 + ( $p[1] - $rgb[1] ) ** 2 + ( $p[2] - $rgb[2] ) ** 2;
			if ( $dist < $best_dist ) {
				$best_dist = $dist;
				$best      = (int) $index;
			}
		}
		if ( null === $best ) {
			return '';
		}
		return 'var(--wp--preset--color--palette-color-' . $best . ', var(--theme-palette-color-' . $best . ', ' . strtoupper( (string) $palette[ $best ] ) . '))';
	}

	/**
	 * #hex 或 rgb() 轉 [r,g,b]。
	 *
	 * @param string $color 顏色。
	 * @return int[]|null
	 */
	private static function to_rgb( string $color ): ?array {
		$color = trim( $color );
		if ( preg_match( '/^#([0-9a-f]{3,8})$/i', $color, $m ) ) {
			$h = $m[1];
			if ( 3 === strlen( $h ) || 4 === strlen( $h ) ) {
				return [ hexdec( $h[0] . $h[0] ), hexdec( $h[1] . $h[1] ), hexdec( $h[2] . $h[2] ) ];
			}
			if ( strlen( $h ) >= 6 ) {
				return [ hexdec( substr( $h, 0, 2 ) ), hexdec( substr( $h, 2, 2 ) ), hexdec( substr( $h, 4, 2 ) ) ];
			}
			return null;
		}
		if ( preg_match( '/^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)/i', $color, $m ) ) {
			return [ (int) $m[1], (int) $m[2], (int) $m[3] ];
		}
		return null;
	}

	/**
	 * 對應的右括號位置。
	 *
	 * @param string $s     字串。
	 * @param int    $open  ( 的位置。
	 */
	private static function match_paren( string $s, int $open ): int {
		$depth = 0;
		$len   = strlen( $s );
		for ( $i = $open; $i < $len; $i++ ) {
			if ( '(' === $s[ $i ] ) {
				++$depth;
			} elseif ( ')' === $s[ $i ] ) {
				--$depth;
				if ( 0 === $depth ) {
					return $i;
				}
			}
		}
		return -1;
	}

	/**
	 * 第一個頂層逗號。
	 *
	 * @param string $s 字串。
	 * @return int|false
	 */
	private static function top_level_comma( string $s ) {
		$depth = 0;
		$len   = strlen( $s );
		for ( $i = 0; $i < $len; $i++ ) {
			if ( '(' === $s[ $i ] ) {
				++$depth;
			} elseif ( ')' === $s[ $i ] ) {
				--$depth;
			} elseif ( ',' === $s[ $i ] && 0 === $depth ) {
				return $i;
			}
		}
		return false;
	}

	/**
	 * 錯誤或警告項目。
	 *
	 * @param string $code    代碼。
	 * @param string $path    位置。
	 * @param string $message 訊息。
	 * @return array<string, string>
	 */
	private static function item( string $code, string $path, string $message ): array {
		return [
			'code'    => $code,
			'path'    => $path,
			'message' => $message,
		];
	}

	/**
	 * 截短（訊息用）。
	 *
	 * @param string $s 字串。
	 */
	private static function short( string $s ): string {
		// 0.3.0-beta.11：‹› 換掉 <>（錯誤訊息會拿掉標籤，原樣放會整段不見）。
		return strtr( mb_strlen( $s ) > 80 ? mb_substr( $s, 0, 80 ) . '…' : $s, [ '<' => '‹', '>' => '›' ] );
	}

	/**
	 * 0.3.0-beta.11：訊息裡的「找到：…」（從禁字開始最多 24 字、換行截掉、‹› 換掉 <>）。
	 *
	 * @param string $css CSS。
	 * @param int    $at  禁字的位置（位元組）。
	 */
	private static function found( string $css, int $at ): string {
		$piece = (string) preg_replace( '/[\r\n].*$/s', '', mb_strcut( $css, $at, 72 ) );
		$piece = mb_strlen( $piece ) > 24 ? mb_substr( $piece, 0, 24 ) . '…' : $piece;
		return '找到：「' . strtr( $piece, [ '<' => '‹', '>' => '›' ] ) . '」。';
	}
}
