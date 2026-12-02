<?php
/**
 * GreenShift：CSS 解析與 styleAttributes 產生
 *
 * 移植自 skill greenshift-gls 的 references/dgcgen.py（split_rules、parse_decls、expand_shorthand、rebuild_entry），
 * 用途：
 * - 把類別的 CSS 轉成 GreenShift 編輯器讀得懂的 attributes.styleAttributes（值一律是 [桌機,平板,橫式手機,手機] 陣列，尾端省略），
 *   表達不了的宣告放 customCSS_Extra（{CURRENT} 代表類別選擇器），避免使用者在編輯器存檔時丟樣式；
 * - 依類別局部修補 _gspb_post_css（不能從零重算，舊式區塊的 CSS 只有編輯器 JS 算得出來）；
 * - classes-list 的摘要。
 *
 * @package YangSheep\MCP\Tools\GreenShift
 */

namespace YangSheep\MCP\Tools\GreenShift;

defined( 'ABSPATH' ) || exit;

final class YSGsCssParser {

	/** CSS 屬性 → GreenShift styleAttributes 鍵（dgcgen.py PROP_MAP）。 */
	private const PROP_MAP = [
		'display'                    => 'display',
		'flex-direction'             => 'flexDirection',
		'justify-content'            => 'justifyContent',
		'align-items'                => 'alignItems',
		'align-content'              => 'alignContent',
		'flex-wrap'                  => 'flexWrap',
		'row-gap'                    => 'rowGap',
		'column-gap'                 => 'columnGap',
		'width'                      => 'width',
		'max-width'                  => 'maxWidth',
		'min-width'                  => 'minWidth',
		'height'                     => 'height',
		'min-height'                 => 'minHeight',
		'max-height'                 => 'maxHeight',
		'padding-top'                => 'paddingTop',
		'padding-right'              => 'paddingRight',
		'padding-bottom'             => 'paddingBottom',
		'padding-left'               => 'paddingLeft',
		'margin-top'                 => 'marginTop',
		'margin-right'               => 'marginRight',
		'margin-bottom'              => 'marginBottom',
		'margin-left'                => 'marginLeft',
		'background-color'           => 'backgroundColor',
		'background-image'           => 'backgroundImage',
		'background-position'        => 'backgroundPosition',
		'background-repeat'          => 'backgroundRepeat',
		'background-size'            => 'backgroundSize',
		'color'                      => 'color',
		'font-size'                  => 'fontSize',
		'font-weight'                => 'fontWeight',
		'font-style'                 => 'fontStyle',
		'letter-spacing'             => 'letterSpacing',
		'line-height'                => 'lineHeight',
		'text-align'                 => 'textAlign',
		'text-decoration'            => 'textDecoration',
		'border-style'               => 'borderStyle',
		'border-width'               => 'borderWidth',
		'border-color'               => 'borderColor',
		'border-top-left-radius'     => 'borderTopLeftRadius',
		'border-top-right-radius'    => 'borderTopRightRadius',
		'border-bottom-left-radius'  => 'borderBottomLeftRadius',
		'border-bottom-right-radius' => 'borderBottomRightRadius',
		'box-shadow'                 => 'boxShadow',
		'position'                   => 'position',
		'top'                        => 'top',
		'bottom'                     => 'bottom',
		'left'                       => 'left',
		'z-index'                    => 'zIndex',
		'overflow'                   => 'overflow',
		'background'                 => 'background',
		'align-self'                 => 'alignSelf',
		'justify-self'               => 'justifySelf',
		'transition'                 => 'transition',
		'transform'                  => 'transform',
		'aspect-ratio'               => 'aspectRatio',
		'border-bottom-width'        => 'borderBottomWidth',
		'border-bottom-style'        => 'borderBottomStyle',
		'border-bottom-color'        => 'borderBottomColor',
		'box-sizing'                 => 'boxSizing',
		'fill'                       => 'fill',
		'stroke'                     => 'stroke',
		'stroke-width'               => 'strokeWidth',
		'animation-timeline'         => 'animationTimeline',
	];

	/** 四角圓角鍵。 */
	private const CORNERS = [ 'borderTopLeftRadius', 'borderTopRightRadius', 'borderBottomLeftRadius', 'borderBottomRightRadius' ];

	/** GreenShift 預設斷點（max-width）對應的陣列位置。 */
	public const DEFAULT_SLOTS = [
		'991.98px' => 1,
		'767.98px' => 2,
		'575.98px' => 3,
	];

	/**
	 * 去掉註解。
	 *
	 * @param string $css CSS。
	 */
	public static function strip_comments( string $css ): string {
		return (string) preg_replace( '#/\*.*?\*/#s', '', $css );
	}

	/**
	 * 拆成頂層 [選擇器, 內容]（字串感知；@media 的內容是巢狀 CSS）。
	 * 選擇器前面若有以分號結尾的陳述（例 @import x;）會被丟掉，驗證器另外會擋。
	 *
	 * @param string $css CSS。
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function split_rules( string $css ): array {
		$css = self::strip_comments( $css );
		$out = [];
		$n   = strlen( $css );
		$i   = 0;
		while ( $i < $n ) {
			$b = self::find_open( $css, $i );
			if ( $b < 0 ) {
				break;
			}
			$selector = substr( $css, $i, $b - $i );
			$semi     = strrpos( $selector, ';' );
			if ( false !== $semi ) {
				$selector = substr( $selector, $semi + 1 );
			}
			$depth = 1;
			$j     = $b + 1;
			$quote = '';
			while ( $j < $n && $depth > 0 ) {
				$c = $css[ $j ];
				if ( '' !== $quote ) {
					if ( '\\' === $c ) {
						$j += 2;
						continue;
					}
					if ( $c === $quote ) {
						$quote = '';
					}
				} elseif ( '"' === $c || "'" === $c ) {
					$quote = $c;
				} elseif ( '{' === $c ) {
					++$depth;
				} elseif ( '}' === $c ) {
					--$depth;
				}
				++$j;
			}
			$out[] = [ trim( $selector ), substr( $css, $b + 1, max( 0, $j - $b - 2 ) ) ];
			$i     = $j;
		}
		return $out;
	}

	/**
	 * 攤平：@media 內的規則帶上條件；其他 at-rule（@keyframes 等）原樣保留（selector 以 @ 開頭）。
	 *
	 * @param string $css CSS。
	 * @return array<int, array{media: string|null, selector: string, body: string}>
	 */
	public static function flatten( string $css ): array {
		$out = [];
		foreach ( self::split_rules( $css ) as [ $selector, $body ] ) {
			if ( 0 === stripos( $selector, '@media' ) ) {
				$condition = trim( substr( $selector, 6 ) );
				foreach ( self::split_rules( $body ) as [ $inner_sel, $inner_body ] ) {
					$out[] = [
						'media'    => $condition,
						'selector' => $inner_sel,
						'body'     => $inner_body,
					];
				}
				continue;
			}
			$out[] = [
				'media'    => null,
				'selector' => $selector,
				'body'     => $body,
			];
		}
		return $out;
	}

	/**
	 * 用頂層逗號拆選擇器（括號內的逗號不拆，例 :is(h1,h2)）。
	 *
	 * @param string $selector 選擇器。
	 * @return string[]
	 */
	public static function split_selectors( string $selector ): array {
		$parts = [];
		$depth = 0;
		$buf   = '';
		$len   = strlen( $selector );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $selector[ $i ];
			if ( '(' === $c || '[' === $c ) {
				++$depth;
			} elseif ( ')' === $c || ']' === $c ) {
				$depth = max( 0, $depth - 1 );
			}
			if ( ',' === $c && 0 === $depth ) {
				$parts[] = trim( $buf );
				$buf     = '';
				continue;
			}
			$buf .= $c;
		}
		$parts[] = trim( $buf );
		return array_values( array_filter( $parts, static fn( string $p ): bool => '' !== $p ) );
	}

	/**
	 * 宣告拆成 [屬性, 值]（括號與引號內的分號不拆）。
	 *
	 * @param string $body 宣告區。
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function parse_decls( string $body ): array {
		$decls = [];
		$depth = 0;
		$quote = '';
		$buf   = '';
		$len   = strlen( $body );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $body[ $i ];
			if ( '' !== $quote ) {
				if ( $c === $quote ) {
					$quote = '';
				}
			} elseif ( '"' === $c || "'" === $c ) {
				$quote = $c;
			} elseif ( '(' === $c ) {
				++$depth;
			} elseif ( ')' === $c ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( ';' === $c && 0 === $depth ) {
				self::push_decl( $decls, $buf );
				$buf = '';
				continue;
			}
			$buf .= $c;
		}
		self::push_decl( $decls, $buf );
		return $decls;
	}

	/**
	 * 這個選擇器是不是屬於某類別（可前置 body，類別名後面不能再接名稱字元）。
	 *
	 * @param string $selector 單一選擇器。
	 * @param string $class    類別名（不含點）。
	 */
	public static function selector_belongs( string $selector, string $class ): bool {
		$s = ltrim( $selector );
		if ( 0 === strpos( $s, 'body ' ) ) {
			$s = ltrim( substr( $s, 5 ) );
		}
		return 1 === preg_match( '/^\.' . preg_quote( $class, '/' ) . '(?![A-Za-z0-9_-])/', $s );
	}

	/**
	 * 從 CSS 裡拿掉某類別的規則（含 @media 內；多選擇器規則只拿掉該類別那一段；空的 @media 一起拿掉）。
	 *
	 * @param string $css   CSS。
	 * @param string $class 類別名。
	 */
	public static function remove_class_rules( string $css, string $class ): string {
		$out = '';
		foreach ( self::split_rules( $css ) as [ $selector, $body ] ) {
			if ( 0 === stripos( $selector, '@media' ) ) {
				$inner = self::remove_class_rules( $body, $class );
				if ( '' !== trim( $inner ) ) {
					$out .= $selector . '{' . $inner . '}';
				}
				continue;
			}
			if ( '' !== $selector && '@' === $selector[0] ) {
				$out .= $selector . '{' . $body . '}';
				continue;
			}
			$keep = array_filter( self::split_selectors( $selector ), static fn( string $s ): bool => ! self::selector_belongs( $s, $class ) );
			if ( [] !== $keep ) {
				$out .= implode( ',', $keep ) . '{' . $body . '}';
			}
		}
		return $out;
	}

	/**
	 * 依「主類別」（選擇器裡第一個 .類別）分桶。
	 *
	 * @param string $css CSS。
	 * @return array<string, string[]> 類別 => 選擇器清單。
	 */
	public static function classes_in_css( string $css ): array {
		$out = [];
		foreach ( self::flatten( $css ) as $rule ) {
			if ( '' === $rule['selector'] || '@' === $rule['selector'][0] ) {
				continue;
			}
			foreach ( self::split_selectors( $rule['selector'] ) as $sel ) {
				if ( preg_match( '/^\s*(?:body\s+)?\.(-?[A-Za-z_][A-Za-z0-9_-]*)/', $sel, $m ) ) {
					$out[ $m[1] ][] = $sel;
				}
			}
		}
		return $out;
	}

	/**
	 * 類別 CSS 的重點摘要（classes-list 用）。
	 *
	 * @param string $class 類別名。
	 * @param string $css   CSS。
	 * @return array<string, mixed>
	 */
	public static function summary( string $class, string $css ): array {
		$keep = [ 'display', 'width', 'max-width', 'font-size', 'grid-template-columns', 'flex-direction', 'background-image' ];
		$out  = [];
		foreach ( self::flatten( $css ) as $rule ) {
			if ( null !== $rule['media'] ) {
				continue;
			}
			foreach ( self::split_selectors( $rule['selector'] ) as $sel ) {
				$norm = self::normalize_selector( $sel, '.' . $class );
				if ( 'base' !== $norm[0] ) {
					continue;
				}
				foreach ( self::expand_shorthand( self::parse_decls( $rule['body'] ) ) as [ $prop, $value ] ) {
					if ( in_array( $prop, $keep, true ) ) {
						$out[ $prop ] = mb_substr( $value, 0, 80 );
					}
				}
			}
		}
		if ( preg_match_all( '/(?:palette-color-|paletteColor)(\d+)/', $css, $m ) ) {
			$nums = array_values( array_unique( array_map( 'intval', $m[1] ) ) );
			sort( $nums );
			$out['palette_colors'] = $nums;
		}
		return $out;
	}

	/**
	 * 把類別的 CSS 重建成 styleAttributes＋子選擇器（dgcgen.py rebuild_entry）。
	 *
	 * @param string             $class     類別名。
	 * @param string             $css       CSS（選擇器以 .類別 開頭）。
	 * @param array<string, int> $slot_map  max-width 值（例 999.98px）=> 陣列位置 1～3。
	 * @return array{style_attributes: array<string, mixed>, selectors: array<int, array<string, mixed>>}
	 */
	public static function rebuild_entry( string $class, string $css, array $slot_map ): array {
		$base  = '.' . $class;
		$sa    = [];
		$extra = [];
		$subs  = [];
		foreach ( self::flatten( $css ) as $rule ) {
			$media = $rule['media'];
			if ( '' !== $rule['selector'] && '@' === $rule['selector'][0] ) {
				$extra[] = str_replace( $base, '{CURRENT}', $rule['selector'] ) . '{' . $rule['body'] . '}';
				continue;
			}
			$slot = self::slot_of( $media, $slot_map );
			foreach ( self::split_selectors( $rule['selector'] ) as $sel ) {
				[ $kind, $suffix ] = self::normalize_selector( $sel, $base );
				if ( ( 'base' === $kind || 'hover' === $kind ) && null !== $slot ) {
					$sfx  = 'hover' === $kind ? '_hover' : '';
					$left = [];
					foreach ( self::expand_shorthand( self::parse_decls( $rule['body'] ) ) as [ $prop, $value ] ) {
						$key = self::native_key( $prop );
						if ( null !== $key ) {
							self::put( $sa, $key . $sfx, $slot, $value );
						} else {
							$left[] = $prop . ':' . $value;
						}
					}
					if ( [] !== $left ) {
						$frag    = '{CURRENT}' . ( 'hover' === $kind ? ':hover' : '' ) . '{' . implode( ';', $left ) . '}';
						$extra[] = null !== $media ? '@media ' . $media . '{' . $frag . '}' : $frag;
					}
				} elseif ( 'sub' === $kind ) {
					if ( ! isset( $subs[ $suffix ] ) ) {
						$subs[ $suffix ] = [
							'sa'    => [],
							'extra' => [],
							'css'   => [],
						];
					}
					$rule_css                 = $base . $suffix . '{' . trim( $rule['body'] ) . '}';
					$subs[ $suffix ]['css'][] = null !== $media ? '@media ' . $media . '{' . $rule_css . '}' : $rule_css;
					if ( null !== $slot ) {
						$left = [];
						foreach ( self::expand_shorthand( self::parse_decls( $rule['body'] ) ) as [ $prop, $value ] ) {
							$key = self::native_key( $prop );
							if ( null !== $key ) {
								self::put( $subs[ $suffix ]['sa'], $key, $slot, $value );
							} else {
								$left[] = $prop . ':' . $value;
							}
						}
						if ( [] !== $left ) {
							$subs[ $suffix ]['extra'][] = '{CURRENT}{' . implode( ';', $left ) . '}';
						}
					} else {
						$subs[ $suffix ]['extra'][] = '@media ' . $media . '{{CURRENT}{' . trim( $rule['body'] ) . '}}';
					}
				} else {
					$frag    = str_replace( $base, '{CURRENT}', $sel ) . '{' . trim( $rule['body'] ) . '}';
					$extra[] = null !== $media ? '@media ' . $media . '{' . $frag . '}' : $frag;
				}
			}
		}

		$sa_out = self::trim_store( $sa );
		if ( [] !== $extra ) {
			$sa_out['customCSS_Extra'] = implode( '', $extra );
		}
		$selectors = [];
		foreach ( $subs as $suffix => $store ) {
			$s_sa = self::trim_store( $store['sa'] );
			if ( [] !== $store['extra'] ) {
				$s_sa['customCSS_Extra'] = implode( '', $store['extra'] );
			}
			$selectors[] = [
				'value'      => (string) $suffix,
				'attributes' => [ 'styleAttributes' => $s_sa ],
				'css'        => implode( '', $store['css'] ),
			];
		}
		return [
			'style_attributes' => $sa_out,
			'selectors'        => $selectors,
		];
	}

	/**
	 * 只留類別本身（含 :hover、body .cls:is()）的規則，子選擇器的規則拿掉（它們放在條目的 selectors[].css）。
	 *
	 * @param string $class 類別名。
	 * @param string $css   CSS。
	 */
	public static function main_css( string $class, string $css ): string {
		$base = '.' . $class;
		$out  = '';
		foreach ( self::split_rules( $css ) as [ $selector, $body ] ) {
			if ( 0 === stripos( $selector, '@media' ) ) {
				$inner = self::main_css( $class, $body );
				if ( '' !== trim( $inner ) ) {
					$out .= $selector . '{' . $inner . '}';
				}
				continue;
			}
			if ( '' !== $selector && '@' === $selector[0] ) {
				$out .= $selector . '{' . $body . '}';
				continue;
			}
			$keep = array_filter( self::split_selectors( $selector ), static fn( string $s ): bool => 'sub' !== self::normalize_selector( $s, $base )[0] );
			if ( [] !== $keep ) {
				$out .= implode( ',', $keep ) . '{' . $body . '}';
			}
		}
		return $out;
	}

	/**
	 * extra_css（含 {CURRENT}）換成真正的選擇器。
	 *
	 * @param string $extra extra_css。
	 * @param string $class 類別名。
	 */
	public static function render_extra( string $extra, string $class ): string {
		return str_replace( '{CURRENT}', '.' . $class, $extra );
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 找下一個（不在引號內的）{。
	 *
	 * @param string $css   CSS。
	 * @param int    $start 起點。
	 */
	private static function find_open( string $css, int $start ): int {
		$n     = strlen( $css );
		$quote = '';
		for ( $i = $start; $i < $n; $i++ ) {
			$c = $css[ $i ];
			if ( '' !== $quote ) {
				if ( '\\' === $c ) {
					++$i;
					continue;
				}
				if ( $c === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '"' === $c || "'" === $c ) {
				$quote = $c;
			} elseif ( '{' === $c ) {
				return $i;
			}
		}
		return -1;
	}

	/**
	 * 收一條宣告。
	 *
	 * @param array<int, array{0: string, 1: string}> $decls 清單。
	 * @param string                                  $part  原文。
	 */
	private static function push_decl( array &$decls, string $part ): void {
		$part = trim( $part );
		if ( '' === $part || false === strpos( $part, ':' ) ) {
			return;
		}
		[ $prop, $value ] = explode( ':', $part, 2 );
		$decls[]          = [ strtolower( trim( $prop ) ), trim( $value ) ];
	}

	/**
	 * 簡寫展開（dgcgen.py expand_shorthand）。
	 *
	 * @param array<int, array{0: string, 1: string}> $decls 宣告。
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function expand_shorthand( array $decls ): array {
		$out = [];
		foreach ( $decls as [ $prop, $value ] ) {
			if ( ( 'padding' === $prop || 'margin' === $prop ) && false === strpos( $value, 'calc(' ) && false === strpos( $value, '!important' ) ) {
				$parts = preg_split( '/\s+/', $value ) ?: [];
				$count = count( $parts );
				if ( $count >= 1 && $count <= 4 ) {
					if ( 1 === $count ) {
						$sides = [ $parts[0], $parts[0], $parts[0], $parts[0] ];
					} elseif ( 2 === $count ) {
						$sides = [ $parts[0], $parts[1], $parts[0], $parts[1] ];
					} elseif ( 3 === $count ) {
						$sides = [ $parts[0], $parts[1], $parts[2], $parts[1] ];
					} else {
						$sides = $parts;
					}
					foreach ( [ 'top', 'right', 'bottom', 'left' ] as $k => $side ) {
						$out[] = [ $prop . '-' . $side, $sides[ $k ] ];
					}
					continue;
				}
			}
			if ( 'border-radius' === $prop && false === strpos( $value, ' ' ) ) {
				foreach ( [ 'top-left', 'top-right', 'bottom-left', 'bottom-right' ] as $corner ) {
					$out[] = [ 'border-' . $corner . '-radius', $value ];
				}
				continue;
			}
			if ( 'border' === $prop && preg_match( '/^(\S+)\s+(solid|dashed|dotted|none)\s+(.+)$/', $value, $m ) ) {
				$out[] = [ 'border-width', $m[1] ];
				$out[] = [ 'border-style', $m[2] ];
				$out[] = [ 'border-color', $m[3] ];
				continue;
			}
			if ( 'gap' === $prop && false === strpos( $value, ' ' ) ) {
				$out[] = [ 'row-gap', $value ];
				$out[] = [ 'column-gap', $value ];
				continue;
			}
			if ( 'margin-inline' === $prop && 'auto' === $value ) {
				$out[] = [ 'margin-left', 'auto' ];
				$out[] = [ 'margin-right', 'auto' ];
				continue;
			}
			if ( 'background' === $prop && self::is_simple_color( $value ) ) {
				$out[] = [ 'background-color', $value ];
				continue;
			}
			$out[] = [ $prop, $value ];
		}
		return $out;
	}

	/**
	 * 是不是單純的一個顏色值（var()、#hex、rgb()、hsl()、色名）。
	 *
	 * @param string $value 值。
	 */
	private static function is_simple_color( string $value ): bool {
		$value = trim( $value );
		return 1 === preg_match( '/^(var\([^()]*(?:\([^()]*(?:\([^()]*\))?[^()]*\))?[^()]*\)|#[0-9a-fA-F]{3,8}|rgba?\([^)]*\)|hsla?\([^)]*\)|[a-z]+)$/', $value );
	}

	/**
	 * CSS 屬性 → 原生鍵；非原生回 null。
	 *
	 * @param string $prop CSS 屬性。
	 */
	private static function native_key( string $prop ): ?string {
		return self::PROP_MAP[ $prop ] ?? null;
	}

	/**
	 * @media 條件 → 陣列位置；null＝不是單純 max-width（走 customCSS_Extra）。
	 *
	 * @param string|null        $media    條件（不含 @media）。
	 * @param array<string, int> $slot_map 對照。
	 */
	private static function slot_of( ?string $media, array $slot_map ): ?int {
		if ( null === $media ) {
			return 0;
		}
		if ( ! preg_match( '/^\(\s*max-width\s*:\s*([\d.]+px)\s*\)$/', trim( $media ), $m ) ) {
			return null;
		}
		return $slot_map[ $m[1] ] ?? null;
	}

	/**
	 * 選擇器正規化：base（.cls、body .cls:is(...)）、hover、sub（子選擇器，回後綴）、other。
	 *
	 * @param string $selector 選擇器。
	 * @param string $base     .類別。
	 * @return array{0: string, 1: string}
	 */
	private static function normalize_selector( string $selector, string $base ): array {
		$s = trim( $selector );
		if ( 0 === strpos( $s, 'body ' ) ) {
			$s = trim( substr( $s, 5 ) );
		}
		$s = (string) preg_replace( '/' . preg_quote( $base, '/' ) . ':is\([^)]*\)/', $base, $s );
		if ( $s === $base ) {
			return [ 'base', '' ];
		}
		if ( $s === $base . ':hover' ) {
			return [ 'hover', '' ];
		}
		if ( 0 === strpos( $s, $base ) && ! preg_match( '/^[A-Za-z0-9_-]/', substr( $s, strlen( $base ) ) ) ) {
			return [ 'sub', substr( $s, strlen( $base ) ) ];
		}
		return [ 'other', $s ];
	}

	/**
	 * 放進響應式陣列。
	 *
	 * @param array<string, array<int, string|null>> $store 陣列。
	 * @param string                                  $key   鍵。
	 * @param int                                     $slot  位置。
	 * @param string                                  $value 值。
	 */
	private static function put( array &$store, string $key, int $slot, string $value ): void {
		if ( ! isset( $store[ $key ] ) ) {
			$store[ $key ] = [ null, null, null, null ];
		}
		$store[ $key ][ $slot ] = $value;
	}

	/**
	 * 修剪尾端 null；四角圓角相同補 borderRadiusLink_Extra。
	 *
	 * @param array<string, array<int, string|null>> $store 陣列。
	 * @return array<string, mixed>
	 */
	private static function trim_store( array $store ): array {
		$out = [];
		foreach ( $store as $key => $arr ) {
			while ( [] !== $arr && null === end( $arr ) ) {
				array_pop( $arr );
			}
			if ( [] !== $arr ) {
				$out[ $key ] = array_values( $arr );
			}
		}
		$have = array_intersect_key( $out, array_flip( self::CORNERS ) );
		if ( 4 === count( $have ) && 1 === count( array_unique( array_map( 'wp_json_encode', $have ) ) ) ) {
			$out['borderRadiusLink_Extra'] = true;
		}
		return $out;
	}
}
