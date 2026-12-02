<?php
/**
 * GreenShift：區塊註解的位置式解析
 *
 * parse_blocks() 不給位置，序列化回去也會改到別的區塊的空白與屬性順序。這裡用 WordPress 區塊解析器同一條正則
 * （WP_Block_Parser::next_token）把區塊註解切出來，記下每個區塊在原文的起訖位置，讓工具能：
 * - 只替換一個區塊（block-update），其他字元一個都不動；
 * - 只改某個區塊註解裡的 JSON（local-css-set 併入 dynamicGClasses）；
 * - 用同一套路徑（例 0.2.1，只算有名字的區塊）在讀取與寫入之間對應。
 *
 * @package YangSheep\MCP\Tools\GreenShift
 */

namespace YangSheep\MCP\Tools\GreenShift;

defined( 'ABSPATH' ) || exit;

final class YSGsBlockText {

	/**
	 * 與 WP_Block_Parser::next_token() 相同的區塊註解正則（WordPress 6.9 用 \s；7.x 改成 [ \t\f\r\n]，差在 \x0B，
	 * 見 matches()：對到的註解裡有 \x0B 一律當「沒辦法確定」）。
	 */
	private const TOKEN = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

	/** 錯誤碼：正則跑不完（超過 pcre.backtrack_limit 之類）。 */
	public const PARSE_FAILED = 'block_parse_failed';

	/** 錯誤碼：區塊註解裡有各版本 WordPress 解析不一樣的字元（\x0B）。 */
	public const PARSE_AMBIGUOUS = 'block_parse_ambiguous';

	/** 0.3.0-beta.11：錯誤碼：最上層有沒配對的結尾註解（WordPress 的解析器在這裡停下，後面的內容原樣輸出）。 */
	public const PARSE_STRAY_CLOSER = 'block_parse_stray_closer';

	/** 0.3.0-beta.11：區塊註解沒辦法安全解析時的說明（訊息與 details 用；不帶 PHP 內部的錯誤字串）。 */
	public const PARSE_MESSAGE = '區塊註解太大或格式異常，無法安全解析';

	/**
	 * 0.3.0-beta.11：這個錯誤是不是「區塊註解沒辦法安全解析」（正則跑不完、\x0B、最上層沒配對的結尾註解）：
	 * 這幾種 WordPress 的解析器都會把後面的內容原樣輸出，檢查器看不到前台實際的樣子，呼叫端一律當不安全 HTML（kind=blockparse）。
	 *
	 * @param mixed $error tokenize()／strip_delimiters()／openers() 的結果。
	 */
	public static function is_parse_error( $error ): bool {
		return is_wp_error( $error ) && in_array( $error->get_error_code(), [ self::PARSE_FAILED, self::PARSE_AMBIGUOUS, self::PARSE_STRAY_CLOSER ], true );
	}

	/**
	 * 切出所有區塊註解（tokenize、strip_delimiters、openers 共用）。
	 *
	 * 0.3.0-beta.10（審查）：正則失敗（例如 520 KB 的 `} ` 重複讓 preg_match_all 超過 pcre.backtrack_limit）以前回空陣列或原文，
	 * 等於「沒有區塊」：檢查器看不到拿掉區塊註解後的內容，WordPress 的解析器卻照樣拿掉前面的註解（它失敗時把剩下的當 freeform）。
	 * 現在一律回 WP_Error，呼叫端拒收或記成發現。
	 *
	 * 0.3.0-beta.11：
	 * - 照 WP_Block_Parser 算深度（同時是結尾又帶 /--> 的當 void、不算結尾）：最上層出現結尾註解時，WordPress 的解析器整個停下、
	 *   從上一個區塊註解之後原樣輸出（後面的區塊註解變成一般 HTML 註解），拿掉區塊註解的掃法與原文掃法都跟前台不一樣 → 回 WP_Error。
	 * - 錯誤訊息與 data.reason 不帶 PHP 內部的錯誤字串（Backtrack limit exhausted 這類）。
	 *
	 * @param string $content 原文。
	 * @return array<int, array<string|int, array{0: string, 1: int}>>|\WP_Error
	 */
	private static function matches( string $content ) {
		$n = preg_match_all( self::TOKEN, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		if ( false === $n || PREG_NO_ERROR !== preg_last_error() ) {
			$why = '區塊註解太長或太複雜，正則跑不完';
			return new \WP_Error( self::PARSE_FAILED, self::PARSE_MESSAGE . '（' . $why . '），沒有處理。', [ 'reason' => $why ] );
		}
		$depth = 0;
		foreach ( $matches as $tok ) {
			if ( false !== strpos( (string) $tok[0][0], "\x0B" ) ) {
				$why = '位置 ' . (int) $tok[0][1] . ' 的區塊註解有垂直定位字元 U+000B，各版本 WordPress 的判斷不同';
				return new \WP_Error( self::PARSE_AMBIGUOUS, self::PARSE_MESSAGE . '（' . $why . '），沒有處理。', [ 'reason' => $why ] );
			}
			if ( '' !== self::group( $tok, 'void' ) ) {
				continue;
			}
			if ( '' === self::group( $tok, 'closer' ) ) {
				++$depth;
				continue;
			}
			if ( 0 === $depth ) {
				$why = '位置 ' . (int) $tok[0][1] . ' 有沒配對的結尾註解，WordPress 會從這裡起原樣輸出';
				return new \WP_Error( self::PARSE_STRAY_CLOSER, self::PARSE_MESSAGE . '（' . $why . '），沒有處理。', [ 'reason' => $why ] );
			}
			--$depth;
		}
		return $matches;
	}

	/**
	 * 解析成區塊樹。結構錯（開關不平衡）回 WP_Error；JSON 解析失敗的區塊照樣列出（json_ok=false），讓驗證器指出位置。
	 * 0.3.0-beta.10：正則失敗或不明確也回 WP_Error（matches()）。
	 *
	 * 節點：name、attrs（陣列）、attrs_raw、attrs_offset、attrs_length、json_ok、start、opener_end、closer_start、end、void、children、path。
	 *
	 * @param string $content 文章內容。
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public static function tokenize( string $content ) {
		if ( false === strpos( $content, '<!--' ) ) {
			return [];
		}
		$matches = self::matches( $content );
		if ( is_wp_error( $matches ) ) {
			return $matches;
		}
		if ( [] === $matches ) {
			return [];
		}
		$root  = [];
		$stack = [];
		foreach ( $matches as $tok ) {
			$at        = (int) $tok[0][1];
			$length    = strlen( (string) $tok[0][0] );
			$is_void   = self::group( $tok, 'void' ) !== '';
			// 0.3.0-beta.11：同 WP_Block_Parser::next_token()，同時帶 /wp: 與 /--> 的是 void 區塊（屬性照樣傳給 render），不是結尾。
			$is_closer = ! $is_void && self::group( $tok, 'closer' ) !== '';
			$namespace = self::group( $tok, 'namespace' );
			$name      = ( '' !== $namespace ? $namespace : 'core/' ) . self::group( $tok, 'name' );

			if ( $is_closer ) {
				$open = array_pop( $stack );
				if ( null === $open || $open['name'] !== $name ) {
					return new \WP_Error( 'block_unbalanced', '區塊開關註解不平衡：位置 ' . $at . ' 的 /wp:' . $name . ' 沒有對應的開頭。' );
				}
				$open['closer_start'] = $at;
				$open['end']          = $at + $length;
				self::attach( $root, $stack, $open );
				continue;
			}

			$attrs_raw    = '';
			$attrs_offset = -1;
			if ( isset( $tok['attrs'] ) && -1 !== $tok['attrs'][1] && '' !== $tok['attrs'][0] ) {
				$attrs_raw    = rtrim( (string) $tok['attrs'][0] );
				$attrs_offset = (int) $tok['attrs'][1];
			}
			$attrs   = [];
			$json_ok = true;
			if ( '' !== $attrs_raw ) {
				$decoded = json_decode( $attrs_raw, true );
				if ( is_array( $decoded ) ) {
					$attrs = $decoded;
				} else {
					$json_ok = false;
				}
			}
			$node = [
				'name'         => $name,
				'attrs'        => $attrs,
				'attrs_raw'    => $attrs_raw,
				'attrs_offset' => $attrs_offset,
				'attrs_length' => strlen( $attrs_raw ),
				'json_ok'      => $json_ok,
				'start'        => $at,
				'opener_end'   => $at + $length,
				'closer_start' => $at + $length,
				'end'          => $at + $length,
				'void'         => $is_void,
				'children'     => [],
				'path'         => '',
			];
			if ( $is_void ) {
				self::attach( $root, $stack, $node );
			} else {
				$stack[] = $node;
			}
		}
		if ( [] !== $stack ) {
			$open = end( $stack );
			return new \WP_Error( 'block_unbalanced', '區塊開關註解不平衡：wp:' . $open['name'] . '（位置 ' . $open['start'] . '）沒有結尾註解。' );
		}
		self::assign_paths( $root, '' );
		return $root;
	}

	/**
	 * 依 id／localId 或路徑找區塊。
	 *
	 * @param array<int, array<string, mixed>> $nodes 區塊樹。
	 * @param string                           $id    區塊 id 或 localId（空字串＝不用）。
	 * @param string                           $path  路徑（空字串＝不用）。
	 * @return array<string, mixed>|null
	 */
	public static function find( array $nodes, string $id, string $path ): ?array {
		foreach ( self::flatten( $nodes ) as $node ) {
			if ( '' !== $id ) {
				$attrs = $node['attrs'];
				if ( ( isset( $attrs['id'] ) && $attrs['id'] === $id ) || ( isset( $attrs['localId'] ) && $attrs['localId'] === $id ) ) {
					return $node;
				}
			} elseif ( '' !== $path && $node['path'] === $path ) {
				return $node;
			}
		}
		return null;
	}

	/**
	 * 依文件順序攤平。
	 *
	 * @param array<int, array<string, mixed>> $nodes 區塊樹。
	 * @return array<int, array<string, mixed>>
	 */
	public static function flatten( array $nodes ): array {
		$out = [];
		foreach ( $nodes as $node ) {
			$out[] = $node;
			foreach ( self::flatten( $node['children'] ) as $child ) {
				$out[] = $child;
			}
		}
		return $out;
	}

	/**
	 * 區塊總數（含子區塊）。
	 *
	 * @param array<int, array<string, mixed>> $nodes 區塊樹。
	 */
	public static function count( array $nodes ): int {
		$n = 0;
		foreach ( $nodes as $node ) {
			$n += 1 + self::count( $node['children'] );
		}
		return $n;
	}

	/**
	 * 拿掉所有區塊註解（0.3.0-beta.9，YSHtmlGuard 用）：靜態區塊經過 do_blocks 後瀏覽器看到的就是這個樣子
	 * （註解中間的 HTML 接在一起）。用跟 WordPress 區塊解析器同一條正則，開關不平衡也照拿。
	 * 0.3.0-beta.10：正則失敗或不明確回 WP_Error（以前回原文，等於沒拿掉任何註解）。
	 * 0.3.0-beta.11：最上層有沒配對的結尾註解也回 WP_Error（matches()）；$segments 回每段保留下來的文字在結果與原文的起點
	 * （[[結果位置, 原文位置], …]，YSHtmlGuard 把發現對回原文的區塊用）。
	 *
	 * @param string                       $content  原文。
	 * @param array<int, array{0:int,1:int}> $segments 輸出：保留段的起點對照。
	 * @return string|\WP_Error
	 */
	public static function strip_delimiters( string $content, ?array &$segments = null ) {
		$segments = [ [ 0, 0 ] ];
		if ( false === strpos( $content, '<!--' ) ) {
			return $content;
		}
		$matches = self::matches( $content );
		if ( is_wp_error( $matches ) ) {
			return $matches;
		}
		$out      = '';
		$cursor   = 0;
		$segments = [];
		foreach ( $matches as $tok ) {
			$at         = (int) $tok[0][1];
			$segments[] = [ strlen( $out ), $cursor ];
			$out       .= substr( $content, $cursor, $at - $cursor );
			$cursor     = $at + strlen( (string) $tok[0][0] );
		}
		$segments[] = [ strlen( $out ), $cursor ];
		return $out . substr( $content, $cursor );
	}

	/**
	 * 0.3.0-beta.11：strip_delimiters() 結果裡的位置換回原文的位置。
	 *
	 * @param array<int, array{0:int,1:int}> $segments strip_delimiters() 的 $segments。
	 * @param int                            $at       結果裡的位置。
	 */
	public static function original_offset( array $segments, int $at ): int {
		$best = [ 0, 0 ];
		foreach ( $segments as $seg ) {
			if ( $seg[0] > $at ) {
				break;
			}
			$best = $seg;
		}
		return $best[1] + ( $at - $best[0] );
	}

	/**
	 * 0.3.0-beta.11：原文某個位置所在的最內層區塊（區塊註解本身也算那個區塊）；不在任何區塊裡回 null。
	 *
	 * @param array<int, array<string, mixed>> $nodes 區塊樹。
	 * @param int                              $at    原文位置。
	 * @return array<string, mixed>|null
	 */
	public static function node_at( array $nodes, int $at ): ?array {
		foreach ( $nodes as $node ) {
			if ( $at >= (int) $node['start'] && $at < (int) $node['end'] ) {
				return self::node_at( $node['children'], $at ) ?? $node;
			}
		}
		return null;
	}

	/**
	 * 每個區塊開頭註解的名稱與屬性（0.3.0-beta.9，YSHtmlGuard 用）：不看開關平不平衡（結構壞掉的內容也照列），
	 * JSON 解不開的屬性回 null（WordPress 的解析器一樣當沒有屬性）。
	 * 0.3.0-beta.10：正則失敗或不明確回 WP_Error（以前回空陣列）。
	 *
	 * @param string $content 原文。
	 * @return array<int, array{name: string, attrs: array<string, mixed>|null, offset: int}>|\WP_Error
	 */
	public static function openers( string $content ) {
		if ( false === strpos( $content, '<!--' ) ) {
			return [];
		}
		$matches = self::matches( $content );
		if ( is_wp_error( $matches ) ) {
			return $matches;
		}
		$out = [];
		foreach ( $matches as $tok ) {
			// 0.3.0-beta.11：同時帶 /wp: 與 /--> 的是 void 區塊（WordPress 照樣把屬性交給 render），要列。
			if ( '' !== self::group( $tok, 'closer' ) && '' === self::group( $tok, 'void' ) ) {
				continue;
			}
			$namespace = self::group( $tok, 'namespace' );
			$raw       = self::group( $tok, 'attrs' );
			$attrs     = null;
			if ( '' !== trim( $raw ) ) {
				$decoded = json_decode( $raw, true );
				$attrs   = is_array( $decoded ) ? $decoded : null;
			}
			$out[] = [
				'name'   => ( '' !== $namespace ? $namespace : 'core/' ) . self::group( $tok, 'name' ),
				'attrs'  => $attrs,
				'offset' => (int) $tok[0][1],
			];
		}
		return $out;
	}

	/**
	 * 區塊自己的 HTML（去掉子區塊）。
	 *
	 * @param string               $content 原文。
	 * @param array<string, mixed> $node    節點。
	 */
	public static function own_html( string $content, array $node ): string {
		if ( $node['void'] ) {
			return '';
		}
		$html   = '';
		$cursor = (int) $node['opener_end'];
		foreach ( $node['children'] as $child ) {
			$html  .= substr( $content, $cursor, (int) $child['start'] - $cursor );
			$cursor = (int) $child['end'];
		}
		return $html . substr( $content, $cursor, (int) $node['closer_start'] - $cursor );
	}

	/**
	 * 只換掉一個區塊註解裡的 JSON（其他字元不動）。
	 * 原本 JSON 裡是空物件 {}（或數字鍵物件）的地方照原型別寫回，不會變成 []（YSGsJson）。
	 *
	 * @param string               $content 原文。
	 * @param array<string, mixed> $node    節點。
	 * @param array<string, mixed> $attrs   新屬性。
	 */
	public static function replace_attrs( string $content, array $node, array $attrs ): string {
		$json = [] === $attrs ? '' : serialize_block_attributes( YSGsJson::restore_attrs( $attrs, (string) ( $node['attrs_raw'] ?? '' ) ) );
		if ( (int) $node['attrs_offset'] >= 0 ) {
			$before = substr( $content, 0, (int) $node['attrs_offset'] );
			$after  = substr( $content, (int) $node['attrs_offset'] + (int) $node['attrs_length'] );
			if ( '' === $json ) {
				return rtrim( $before ) . ' ' . ltrim( $after );
			}
			return $before . $json . $after;
		}
		if ( '' === $json ) {
			return $content;
		}
		// 原本沒有 JSON：插在區塊名稱之後。
		$opener = substr( $content, (int) $node['start'], (int) $node['opener_end'] - (int) $node['start'] );
		$name   = 0 === strpos( (string) $node['name'], 'core/' ) ? substr( (string) $node['name'], 5 ) : (string) $node['name'];
		$pos    = strpos( $opener, 'wp:' . $name );
		if ( false === $pos ) {
			return $content;
		}
		$insert_at = (int) $node['start'] + $pos + strlen( 'wp:' . $name );
		return substr( $content, 0, $insert_at ) . ' ' . $json . substr( $content, $insert_at );
	}

	/**
	 * 取具名群組（沒對到回空字串）。
	 *
	 * @param array<string|int, mixed> $tok  match。
	 * @param string                   $name 群組名。
	 */
	private static function group( array $tok, string $name ): string {
		return isset( $tok[ $name ] ) && -1 !== $tok[ $name ][1] ? (string) $tok[ $name ][0] : '';
	}

	/**
	 * 把完成的節點掛到父層或頂層。
	 *
	 * @param array<int, array<string, mixed>> $root  頂層。
	 * @param array<int, array<string, mixed>> $stack 開啟中的區塊。
	 * @param array<string, mixed>             $node  節點。
	 */
	private static function attach( array &$root, array &$stack, array $node ): void {
		if ( [] === $stack ) {
			$root[] = $node;
			return;
		}
		$stack[ count( $stack ) - 1 ]['children'][] = $node;
	}

	/**
	 * 指定路徑。
	 *
	 * @param array<int, array<string, mixed>> $nodes  區塊樹。
	 * @param string                           $prefix 父路徑。
	 */
	private static function assign_paths( array &$nodes, string $prefix ): void {
		foreach ( $nodes as $i => &$node ) {
			$node['path'] = '' === $prefix ? (string) $i : $prefix . '.' . $i;
			self::assign_paths( $node['children'], $node['path'] );
		}
		unset( $node );
	}
}
