<?php
/**
 * SVG 淨化（v0.2，media-upload／media-sideload 用；設定頁打開「允許 AI 上傳 SVG」才會用到）
 *
 * 白名單：只留畫圖需要的元素與屬性；連結只能指向檔內（#id）；拒 DOCTYPE 與 ENTITY（XML 實體攻擊）；只收 UTF-8
 * （其他編碼可以把 DOCTYPE 藏起來）；CSS 不准跳脫字元、不准載入外部資源的 at-rule 與帶引號的網址；
 * <use> 展開數量與巢狀深度有上限（避免開圖的人瀏覽器卡死）。
 *
 * 邏輯參考 miniOrange Secure MCP Server 1.5.9 的 Svg_Sanitizer（MIT 授權），改寫成本外掛的命名與訊息。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

defined( 'ABSPATH' ) || exit;

final class YSSvgSanitizer {

	/** SVG 最大 512 KB（圖示與 logo 遠小於此；大的 SVG 多半夾帶了點陣圖或別的東西）。 */
	public const MAX_BYTES = 524288;

	/** <use> 最多展開幾份（含巢狀）。 */
	public const MAX_USE_COPIES = 1000;

	/** <use> 指向的圖形裡又有 <use> 的最大深度。 */
	public const MAX_USE_DEPTH = 15;

	/** CSS 可以有的 at-rule（都不會載入東西）。 */
	private const AT_RULES = [ 'media', 'supports', 'keyframes' ];

	/** 保留的元素（小寫 local name）。 */
	public const ELEMENTS = [
		'svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'textpath',
		'defs', 'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'pattern', 'symbol', 'use', 'title', 'desc',
		'style', 'marker', 'filter', 'feblend', 'fecolormatrix', 'fecomposite', 'fedropshadow', 'feflood', 'fegaussianblur',
		'femerge', 'femergenode', 'femorphology', 'feoffset',
	];

	/** 保留的屬性（小寫，含命名空間前綴）。 */
	public const ATTRIBUTES = [
		'id', 'class', 'style', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'dx', 'dy',
		'width', 'height', 'viewbox', 'preserveaspectratio', 'd', 'points', 'transform', 'fill', 'fill-opacity', 'fill-rule',
		'clip-rule', 'clip-path', 'clippathunits', 'mask', 'maskunits', 'maskcontentunits', 'stroke', 'stroke-width',
		'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity',
		'opacity', 'offset', 'stop-color', 'stop-opacity', 'gradientunits', 'gradienttransform', 'spreadmethod',
		'patternunits', 'patterncontentunits', 'patterntransform', 'font-family', 'font-size', 'font-weight', 'font-style',
		'text-anchor', 'dominant-baseline', 'letter-spacing', 'word-spacing', 'text-decoration', 'textlength', 'lengthadjust',
		'rotate', 'display', 'visibility', 'overflow', 'color', 'xmlns', 'xmlns:xlink', 'version', 'href', 'xlink:href',
		'filter', 'filterunits', 'primitiveunits', 'stddeviation', 'in', 'in2', 'result', 'mode', 'values', 'type', 'operator',
		'k1', 'k2', 'k3', 'k4', 'flood-color', 'flood-opacity', 'radius', 'markerwidth', 'markerheight', 'markerunits', 'refx',
		'refy', 'orient', 'marker-start', 'marker-mid', 'marker-end', 'vector-effect', 'shape-rendering', 'paint-order',
		'mix-blend-mode', 'isolation', 'aria-hidden', 'aria-label', 'role', 'focusable', 'xml:space',
	];

	/**
	 * 就地淨化一個 SVG 檔。
	 *
	 * @param string $path 檔案路徑。
	 * @return array{removed: string[]}|\WP_Error
	 */
	public static function clean_file( string $path ) {
		$size = (int) filesize( $path );
		if ( $size > self::MAX_BYTES ) {
			return self::refuse( '這個 SVG 有 ' . (int) ceil( $size / 1024 ) . ' KB，超過 ' . (int) ( self::MAX_BYTES / 1024 ) . ' KB 上限（圖示與 logo 遠小於此，大的 SVG 多半夾帶了別的東西）。' );
		}
		$clean = self::clean( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 本機暫存檔
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		if ( false === file_put_contents( $path, $clean['svg'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- 本機暫存檔
			return self::refuse( '淨化後的 SVG 寫不進暫存檔。' );
		}
		return [ 'removed' => $clean['removed'] ];
	}

	/**
	 * 淨化 SVG 文字。
	 *
	 * @param string $svg SVG。
	 * @return array{svg: string, removed: string[]}|\WP_Error
	 */
	public static function clean( string $svg ) {
		if ( false !== strpos( $svg, "\0" ) || ! preg_match( '//u', $svg ) ) {
			return self::refuse( '這個 SVG 不是 UTF-8 文字檔，請另存成 UTF-8 再試。' );
		}
		if ( preg_match( '/<!(DOCTYPE|ENTITY)/i', $svg ) ) {
			return self::refuse( self::doctype_message() );
		}
		if ( ! class_exists( '\DOMDocument' ) ) {
			return self::refuse( '伺服器沒有 PHP DOM 擴充，無法檢查 SVG，已拒收。' );
		}
		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $dom->loadXML( $svg, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( $loaded && null !== $dom->doctype ) {
			return self::refuse( self::doctype_message() );
		}
		$root = $loaded ? $dom->documentElement : null;
		if ( ! $root instanceof \DOMElement || 'svg' !== strtolower( (string) $root->localName ) ) {
			return self::refuse( '這不是有效的 SVG 圖檔。' );
		}
		$removed = [];
		self::walk( $root, $removed );
		$uses = self::check_uses( $dom );
		if ( is_wp_error( $uses ) ) {
			return $uses;
		}
		$xpath = new \DOMXPath( $dom );
		$junk  = $xpath->query( '//comment() | //processing-instruction()' );
		foreach ( false === $junk ? [] : iterator_to_array( $junk ) as $node ) {
			if ( $node->parentNode ) {
				$node->parentNode->removeChild( $node );
			}
		}
		return [
			'svg'     => '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $dom->saveXML( $root ),
			'removed' => array_values( array_unique( $removed ) ),
		];
	}

	/**
	 * 深度優先拿掉白名單以外的元素與屬性。
	 *
	 * @param \DOMElement $element 元素。
	 * @param string[]    $removed 拿掉了什麼。
	 */
	private static function walk( \DOMElement $element, array &$removed ): void {
		foreach ( iterator_to_array( $element->attributes ) as $attribute ) {
			$name  = strtolower( (string) $attribute->nodeName );
			$value = (string) $attribute->value;
			if ( ! in_array( $name, self::ATTRIBUTES, true ) || ! self::safe_value( $name, $value ) ) {
				$element->removeAttributeNode( $attribute );
				$removed[] = '@' . $name;
			}
		}
		foreach ( iterator_to_array( $element->childNodes ) as $child ) {
			if ( ! $child instanceof \DOMElement ) {
				continue;
			}
			$local = strtolower( (string) $child->localName );
			if ( ! in_array( $local, self::ELEMENTS, true ) ) {
				$element->removeChild( $child );
				$removed[] = '<' . $local . '>';
				continue;
			}
			if ( 'style' === $local && ! self::safe_css( (string) $child->textContent ) ) {
				$element->removeChild( $child );
				$removed[] = '<style>';
				continue;
			}
			self::walk( $child, $removed );
		}
	}

	/**
	 * 屬性值是否安全：連結只能指向檔內、不准 script、不准外部資源。
	 *
	 * @param string $name  屬性名。
	 * @param string $value 值。
	 */
	private static function safe_value( string $name, string $value ): bool {
		if ( false !== strpos( $value, '\\' ) ) {
			return false; // 呈現屬性會被當 CSS 讀，u\72l( 這種跳脫會躲過下面的檢查。
		}
		$compact = strtolower( (string) preg_replace( '/\s+/', '', $value ) );
		if ( 'href' === $name || 'xlink:href' === $name ) {
			return 0 === strpos( $compact, '#' );
		}
		if ( 'style' === $name ) {
			return self::safe_css( $value );
		}
		if ( false !== strpos( $compact, 'javascript:' ) || false !== strpos( $compact, 'data:' ) ) {
			return false;
		}
		return self::local_urls( $compact );
	}

	/**
	 * CSS 是否只在檔內：沒有 import、script、外部網址；有反斜線一律拒（跳脫可以改名）。
	 *
	 * @param string $css CSS。
	 */
	public static function safe_css( string $css ): bool {
		if ( false !== strpos( $css, '\\' ) ) {
			return false;
		}
		$css     = strtolower( (string) preg_replace( '#/\*.*?(\*/|$)#s', '', $css ) );
		$compact = (string) preg_replace( '/\s+/', '', $css );
		foreach ( [ 'javascript:', 'expression(', 'behavior:', '-moz-binding', '</', 'image-set(', 'image(', 'src(' ] as $bad ) {
			if ( false !== strpos( $compact, $bad ) ) {
				return false;
			}
		}
		preg_match_all( '/@(-[a-z]+-)?([a-z-]+)/', $css, $rules );
		foreach ( $rules[2] as $rule ) {
			if ( ! in_array( $rule, self::AT_RULES, true ) ) {
				return false;
			}
		}
		if ( preg_match( '/["\'][^"\']*(\/\/|[a-z][a-z0-9+.-]*:)/', $compact ) ) {
			return false;
		}
		return self::local_urls( $compact );
	}

	/**
	 * <use> 展開太多（或循環、太深）就拒收。
	 *
	 * @param \DOMDocument $dom 已淨化的文件。
	 * @return true|\WP_Error
	 */
	private static function check_uses( \DOMDocument $dom ) {
		$xpath = new \DOMXPath( $dom );
		$ids   = [];
		$found = $xpath->query( '//*[@id]' );
		foreach ( false === $found ? [] : $found as $node ) {
			if ( $node instanceof \DOMElement ) {
				$id = $node->getAttribute( 'id' );
				if ( ! isset( $ids[ $id ] ) ) {
					$ids[ $id ] = $node;
				}
			}
		}
		$memo = [];
		if ( $dom->documentElement instanceof \DOMElement && self::copies( $dom->documentElement, $ids, $xpath, $memo, 0 ) > self::MAX_USE_COPIES ) {
			return self::refuse( '這個 SVG 用 <use> 重複展開太多份（超過 ' . self::MAX_USE_COPIES . ' 份或巢狀超過 ' . self::MAX_USE_DEPTH . ' 層），可能讓開圖的瀏覽器卡死，已拒收。' );
		}
		return true;
	}

	/**
	 * 一個元素會畫出幾份 <use>（含指向目標裡面的）。
	 *
	 * @param \DOMElement                $element 元素。
	 * @param array<string, \DOMElement> $ids     依 id 找元素。
	 * @param \DOMXPath                  $xpath   XPath。
	 * @param array<int, int>            $memo    已算過的。
	 * @param int                        $depth   深度。
	 */
	private static function copies( \DOMElement $element, array $ids, \DOMXPath $xpath, array &$memo, int $depth ): int {
		$key = spl_object_id( $element );
		if ( isset( $memo[ $key ] ) ) {
			return $memo[ $key ];
		}
		if ( $depth > self::MAX_USE_DEPTH ) {
			return self::MAX_USE_COPIES + 1;
		}
		$memo[ $key ] = self::MAX_USE_COPIES + 1; // 計算中又指回自己＝循環。
		$count        = 0;
		$uses         = 'use' === strtolower( (string) $element->localName ) ? [ $element ] : $xpath->query( './/*[local-name()="use"]', $element );
		foreach ( false === $uses ? [] : $uses as $use ) {
			if ( ! $use instanceof \DOMElement ) {
				continue;
			}
			$ref    = '' !== $use->getAttribute( 'href' ) ? $use->getAttribute( 'href' ) : $use->getAttribute( 'xlink:href' );
			$target = '#' === substr( $ref, 0, 1 ) && isset( $ids[ substr( $ref, 1 ) ] ) ? $ids[ substr( $ref, 1 ) ] : null;
			$count += 1 + ( null !== $target ? self::copies( $target, $ids, $xpath, $memo, $depth + 1 ) : 0 );
			if ( $count > self::MAX_USE_COPIES ) {
				break;
			}
		}
		$memo[ $key ] = $count;
		return $count;
	}

	/**
	 * 每個 url() 都指向檔內。
	 *
	 * @param string $compact 小寫、去空白的值。
	 */
	private static function local_urls( string $compact ): bool {
		preg_match_all( '/url\(([^)]*)\)/', $compact, $found );
		foreach ( $found[1] as $target ) {
			if ( 0 !== strpos( trim( $target, '\'"' ), '#' ) ) {
				return false;
			}
		}
		return true;
	}

	/** DOCTYPE 拒收原因。 */
	private static function doctype_message(): string {
		return '這個 SVG 宣告了 DOCTYPE 或實體（ENTITY）：畫圖用不到，還可以拿來攻擊伺服器，已拒收。';
	}

	/**
	 * 拒收。
	 *
	 * @param string $message 原因。
	 */
	private static function refuse( string $message ): \WP_Error {
		return new \WP_Error( 'ys_mcp_svg_refused', $message );
	}
}
