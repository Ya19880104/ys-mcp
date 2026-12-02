<?php
/**
 * 結構化內容模型：欄位 schema 的清理、驗證與預設清理（0.3.0-beta.1）
 *
 * 欄位定義（模型宣告的 schema 裡每個欄位）：
 * - type：text｜richtext｜url｜image_id｜int｜bool｜select｜list｜object｜map（不認得的一律當 text）
 * - label：給人與 AI 看的名稱（選填）
 * - max：text／richtext 的字數上限、int 的最大值、list 的筆數上限（選填）
 * - min：int 的最小值（選填）
 * - options：select 的允許值（必填；字串或整數）
 * - pattern：text 的正規表示式（選填，PCRE 含分隔符號，例 /^#[0-9a-f]{6}$/i）
 * - items：list 每一筆的定義（欄位定義；物件清單用 type=object＋fields）
 * - fields：object 的子欄位（名稱 => 欄位定義；沒列的子鍵一律拒收）
 * - values、key_pattern：map 的值定義與鍵的格式（鍵是動態的，例：元素層樣式 el[欄位名]）
 *
 * 驗證只看 AI 這一次送來的值（未宣告的欄位、型別不符都拒收）；資料庫裡原本就有、這次沒動到的鍵原樣保留。
 * 模型沒有自己的 sanitize 時，用 sanitize_value() 依 schema 清理（text → sanitize_text_field、richtext → wp_kses_post…）。
 *
 * @package YangSheep\MCP\Tools\Content
 */

namespace YangSheep\MCP\Tools\Content;

defined( 'ABSPATH' ) || exit;

final class YSContentSchema {

	/** 支援的欄位型別。 */
	public const TYPES = [ 'text', 'richtext', 'url', 'image_id', 'int', 'bool', 'select', 'list', 'object', 'map' ];

	/** text 預設字數上限。 */
	public const DEFAULT_TEXT_MAX = 2000;

	/** richtext 預設字數上限。 */
	public const DEFAULT_RICHTEXT_MAX = 50000;

	/** list 預設筆數上限。 */
	public const DEFAULT_LIST_MAX = 100;

	/** 巢狀定義最深幾層（防止宣告寫成無限遞迴）。 */
	private const MAX_DEF_DEPTH = 6;

	/**
	 * 清理一個欄位定義（宣告端寫錯時盡量收斂成能用的定義，不認得的型別當 text）。
	 *
	 * @param mixed $raw   原始定義（字串＝只給型別）。
	 * @param int   $depth 深度。
	 * @return array<string, mixed>
	 */
	public static function normalize_def( $raw, int $depth = 0 ): array {
		if ( is_string( $raw ) ) {
			$raw = [ 'type' => $raw ];
		}
		$raw  = is_array( $raw ) ? $raw : [];
		$type = (string) ( $raw['type'] ?? 'text' );
		if ( ! in_array( $type, self::TYPES, true ) ) {
			$type = 'text';
		}
		$def = [ 'type' => $type ];
		if ( isset( $raw['label'] ) && is_scalar( $raw['label'] ) ) {
			$def['label'] = mb_substr( (string) $raw['label'], 0, 80 );
		}
		if ( isset( $raw['description'] ) && is_scalar( $raw['description'] ) ) {
			$def['description'] = mb_substr( (string) $raw['description'], 0, 300 );
		}
		if ( isset( $raw['max'] ) && is_numeric( $raw['max'] ) ) {
			$def['max'] = (int) $raw['max'];
		}
		if ( isset( $raw['min'] ) && is_numeric( $raw['min'] ) ) {
			$def['min'] = (int) $raw['min'];
		}
		if ( 'text' === $type && isset( $raw['pattern'] ) && is_string( $raw['pattern'] ) && '' !== $raw['pattern'] && false !== @preg_match( $raw['pattern'], '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 只用來檢查宣告的正規表示式能不能編譯
			$def['pattern'] = $raw['pattern'];
		}
		if ( 'select' === $type ) {
			$options = [];
			foreach ( (array) ( $raw['options'] ?? [] ) as $option ) {
				if ( is_string( $option ) || is_int( $option ) ) {
					$options[] = $option;
				}
			}
			$def['options'] = $options;
		}
		if ( $depth >= self::MAX_DEF_DEPTH ) {
			if ( in_array( $type, [ 'list', 'object', 'map' ], true ) ) {
				$def['type'] = 'text'; // 太深的宣告當成文字（實際上不會有這麼深的區塊資料）。
			}
			return $def;
		}
		if ( 'list' === $type ) {
			$def['items'] = self::normalize_def( $raw['items'] ?? 'text', $depth + 1 );
		}
		if ( 'object' === $type ) {
			$def['fields'] = self::normalize_fields( $raw['fields'] ?? [], $depth + 1 );
		}
		if ( 'map' === $type ) {
			$def['values']      = self::normalize_def( $raw['values'] ?? 'text', $depth + 1 );
			$pattern            = is_string( $raw['key_pattern'] ?? null ) && false !== @preg_match( (string) $raw['key_pattern'], '' ) ? (string) $raw['key_pattern'] : '/^[a-z0-9_]{1,64}$/'; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$def['key_pattern'] = $pattern;
		}
		return $def;
	}

	/**
	 * 清理一組欄位（名稱 => 定義）。名稱只收小寫英數、底線、連字號。
	 *
	 * @param mixed $raw   原始欄位。
	 * @param int   $depth 深度。
	 * @return array<string, array<string, mixed>>
	 */
	public static function normalize_fields( $raw, int $depth = 0 ): array {
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $name => $def ) {
			$name = (string) $name;
			if ( preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $name ) ) {
				$out[ $name ] = self::normalize_def( $def, $depth );
			}
		}
		return $out;
	}

	/**
	 * 驗證 AI 送來的一個值（null 由呼叫端處理成「刪掉這個鍵」，這裡不收）。
	 *
	 * @param array<string, mixed> $def   欄位定義。
	 * @param mixed                $value 值。
	 * @param string               $path  欄位路徑（訊息用，例 data.items.0.title）。
	 * @return true|\WP_Error
	 */
	public static function validate( array $def, $value, string $path ) {
		$type = (string) $def['type'];
		if ( $value instanceof \stdClass ) {
			$value = (array) $value;
		}
		switch ( $type ) {
			case 'text':
			case 'richtext':
				if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
					return self::type_error( $path, $type, $value );
				}
				$text = (string) $value;
				$max  = (int) ( $def['max'] ?? ( 'text' === $type ? self::DEFAULT_TEXT_MAX : self::DEFAULT_RICHTEXT_MAX ) );
				if ( $max > 0 && mb_strlen( $text ) > $max ) {
					return new \WP_Error( 'ys_mcp_content_too_long', "欄位 {$path} 太長（" . mb_strlen( $text ) . " 字，上限 {$max} 字）。" );
				}
				if ( 'text' === $type && isset( $def['pattern'] ) && '' !== $text && 1 !== preg_match( (string) $def['pattern'], $text ) ) {
					return new \WP_Error( 'ys_mcp_content_type_error', "欄位 {$path} 的格式不對（要符合 " . $def['pattern'] . '），收到：' . self::short( $text ) . '。' );
				}
				return true;
			case 'url':
				if ( ! is_string( $value ) ) {
					return self::type_error( $path, $type, $value );
				}
				return self::valid_url( $value ) ? true : new \WP_Error( 'ys_mcp_content_type_error', "欄位 {$path} 不是可用的網址（只收 http(s)、mailto、tel、站內路徑 / 或錨點 #）：" . self::short( $value ) . '。' );
			case 'image_id':
				if ( ! self::is_intlike( $value ) || (int) $value < 0 ) {
					return self::type_error( $path, $type, $value );
				}
				if ( (int) $value > 0 && 'attachment' !== get_post_type( (int) $value ) ) {
					return new \WP_Error( 'ys_mcp_content_bad_image', "欄位 {$path} 的媒體 #" . (int) $value . ' 不存在（不是媒體庫裡的附件）。請先用 media-list 或 media-upload 取得媒體 ID。' );
				}
				return true;
			case 'int':
				if ( ! self::is_intlike( $value ) ) {
					return self::type_error( $path, $type, $value );
				}
				if ( isset( $def['min'] ) && (int) $value < (int) $def['min'] ) {
					return new \WP_Error( 'ys_mcp_content_out_of_range', "欄位 {$path} 不能小於 " . (int) $def['min'] . '。' );
				}
				if ( isset( $def['max'] ) && (int) $value > (int) $def['max'] ) {
					return new \WP_Error( 'ys_mcp_content_out_of_range', "欄位 {$path} 不能大於 " . (int) $def['max'] . '。' );
				}
				return true;
			case 'bool':
				if ( is_bool( $value ) || 0 === $value || 1 === $value || '0' === $value || '1' === $value ) {
					return true;
				}
				return self::type_error( $path, $type, $value );
			case 'select':
				if ( ! is_string( $value ) && ! is_int( $value ) ) {
					return self::type_error( $path, $type, $value );
				}
				foreach ( (array) ( $def['options'] ?? [] ) as $option ) {
					if ( (string) $option === (string) $value ) {
						return true;
					}
				}
				return new \WP_Error( 'ys_mcp_content_type_error', "欄位 {$path} 只收這些值：" . implode( '、', array_map( static fn( $o ): string => '' === (string) $o ? '（空字串）' : (string) $o, (array) ( $def['options'] ?? [] ) ) ) . '；收到：' . self::short( (string) $value ) . '。' );
			case 'list':
				if ( ! is_array( $value ) || ( [] !== $value && ! array_is_list( $value ) ) ) {
					return self::type_error( $path, $type, $value );
				}
				$max = (int) ( $def['max'] ?? self::DEFAULT_LIST_MAX );
				if ( $max > 0 && count( $value ) > $max ) {
					return new \WP_Error( 'ys_mcp_content_too_long', "欄位 {$path} 最多 {$max} 筆（收到 " . count( $value ) . ' 筆）。' );
				}
				foreach ( $value as $i => $item ) {
					if ( null === $item ) {
						return new \WP_Error( 'ys_mcp_content_type_error', "欄位 {$path}.{$i} 不能是 null。" );
					}
					$ok = self::validate( (array) $def['items'], $item, $path . '.' . $i );
					if ( true !== $ok ) {
						return $ok;
					}
				}
				return true;
			case 'object':
				if ( ! is_array( $value ) || ( [] !== $value && array_is_list( $value ) ) ) {
					return self::type_error( $path, $type, $value );
				}
				$fields = (array) ( $def['fields'] ?? [] );
				foreach ( $value as $key => $sub ) {
					$key = (string) $key;
					if ( ! isset( $fields[ $key ] ) ) {
						return self::undeclared( $path . '.' . $key, array_keys( $fields ) );
					}
					if ( null === $sub ) {
						continue; // 物件裡的 null＝刪掉這個子鍵（合併時處理）。
					}
					$ok = self::validate( $fields[ $key ], $sub, $path . '.' . $key );
					if ( true !== $ok ) {
						return $ok;
					}
				}
				return true;
			case 'map':
				if ( ! is_array( $value ) || ( [] !== $value && array_is_list( $value ) ) ) {
					return self::type_error( $path, $type, $value );
				}
				foreach ( $value as $key => $sub ) {
					$key = (string) $key;
					if ( 1 !== preg_match( (string) $def['key_pattern'], $key ) ) {
						return new \WP_Error( 'ys_mcp_content_type_error', "欄位 {$path} 的鍵 " . self::short( $key ) . ' 格式不對（要符合 ' . $def['key_pattern'] . '）。' );
					}
					if ( null === $sub ) {
						continue;
					}
					$ok = self::validate( (array) $def['values'], $sub, $path . '.' . $key );
					if ( true !== $ok ) {
						return $ok;
					}
				}
				return true;
		}
		return self::type_error( $path, $type, $value );
	}

	/**
	 * 依 schema 清理一個值（模型沒有自己的 sanitize 時用；只清宣告過的欄位，沒宣告的鍵原樣保留）。
	 *
	 * @param array<string, mixed> $def   欄位定義。
	 * @param mixed                $value 值。
	 * @return mixed
	 */
	public static function sanitize_value( array $def, $value ) {
		switch ( (string) $def['type'] ) {
			case 'text':
				return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
			case 'richtext':
				return is_scalar( $value ) ? wp_kses_post( (string) $value ) : '';
			case 'url':
				return is_scalar( $value ) ? esc_url_raw( (string) $value ) : '';
			case 'image_id':
				return absint( is_scalar( $value ) ? $value : 0 );
			case 'int':
				$int = is_scalar( $value ) ? (int) $value : 0;
				if ( isset( $def['min'] ) ) {
					$int = max( (int) $def['min'], $int );
				}
				if ( isset( $def['max'] ) ) {
					$int = min( (int) $def['max'], $int );
				}
				return $int;
			case 'bool':
				return (bool) ( is_scalar( $value ) ? $value : false );
			case 'select':
				return $value;
			case 'list':
				$out = [];
				foreach ( is_array( $value ) ? $value : [] as $item ) {
					$out[] = self::sanitize_value( (array) $def['items'], $item );
				}
				return $out;
			case 'object':
				if ( $value instanceof \stdClass ) {
					return $value;
				}
				$out = [];
				foreach ( is_array( $value ) ? $value : [] as $key => $sub ) {
					$out[ $key ] = isset( $def['fields'][ $key ] ) ? self::sanitize_value( $def['fields'][ $key ], $sub ) : $sub;
				}
				return $out;
			case 'map':
				if ( $value instanceof \stdClass ) {
					return $value;
				}
				$out = [];
				foreach ( is_array( $value ) ? $value : [] as $key => $sub ) {
					$out[ $key ] = self::sanitize_value( (array) $def['values'], $sub );
				}
				return $out;
		}
		return $value;
	}

	/**
	 * 給 AI 看的欄位定義（拿掉內部用的 key_pattern 以外不需要的東西）。
	 *
	 * @param array<string, mixed> $def 欄位定義。
	 * @return array<string, mixed>
	 */
	public static function export_def( array $def ): array {
		$out = [ 'type' => $def['type'] ];
		foreach ( [ 'label', 'description', 'max', 'min', 'options', 'pattern', 'key_pattern' ] as $key ) {
			if ( isset( $def[ $key ] ) ) {
				$out[ $key ] = $def[ $key ];
			}
		}
		if ( isset( $def['items'] ) ) {
			$out['items'] = self::export_def( (array) $def['items'] );
		}
		if ( isset( $def['fields'] ) ) {
			$out['fields'] = [];
			foreach ( (array) $def['fields'] as $name => $sub ) {
				$out['fields'][ $name ] = self::export_def( (array) $sub );
			}
		}
		if ( isset( $def['values'] ) ) {
			$out['values'] = self::export_def( (array) $def['values'] );
		}
		return $out;
	}

	/**
	 * 是不是整數或整數字串。
	 *
	 * @param mixed $value 值。
	 */
	public static function is_intlike( $value ): bool {
		return is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^-?\d{1,18}$/', $value ) );
	}

	/**
	 * 網址檢查：空字串、站內路徑、錨點、或 WordPress 允許的通訊協定（擋 javascript:、data: 之類）。
	 *
	 * @param string $url 網址。
	 */
	public static function valid_url( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url || '#' === $url[0] || ( '/' === $url[0] && ! str_starts_with( $url, '//' ) ) || '?' === $url[0] ) {
			return true;
		}
		if ( ! preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $url, $m ) ) {
			return false;
		}
		$scheme = strtolower( $m[1] );
		return in_array( $scheme, [ 'http', 'https', 'mailto', 'tel' ], true ) && in_array( $scheme, wp_allowed_protocols(), true );
	}

	/**
	 * 未宣告欄位的錯誤。
	 *
	 * @param string   $path    欄位路徑。
	 * @param string[] $allowed 可以用的欄位。
	 */
	public static function undeclared( string $path, array $allowed ): \WP_Error {
		return new \WP_Error(
			'ys_mcp_content_undeclared_field',
			"欄位 {$path} 沒有在這個區塊型別的 schema 裡宣告，不收。可以用的欄位：" . ( [] === $allowed ? '（沒有）' : implode( '、', $allowed ) ) . '。先用 content-models-list 看 schema。'
		);
	}

	/**
	 * 型別不符的錯誤。
	 *
	 * @param string $path  欄位路徑。
	 * @param string $type  應該的型別。
	 * @param mixed  $value 收到的值。
	 */
	private static function type_error( string $path, string $type, $value ): \WP_Error {
		$names = [
			'text'     => '文字（字串）',
			'richtext' => 'HTML 文字（字串）',
			'url'      => '網址（字串）',
			'image_id' => '媒體 ID（非負整數）',
			'int'      => '整數',
			'bool'     => '布林（true／false）',
			'select'   => '選項值',
			'list'     => '陣列',
			'object'   => '物件',
			'map'      => '物件（鍵 => 值）',
		];
		$got = is_array( $value ) ? ( array_is_list( $value ) ? '陣列' : '物件' ) : ( is_bool( $value ) ? '布林' : ( is_int( $value ) ? '整數' : ( is_float( $value ) ? '小數' : ( is_string( $value ) ? '字串' : gettype( $value ) ) ) ) );
		return new \WP_Error( 'ys_mcp_content_type_error', "欄位 {$path} 要是" . ( $names[ $type ] ?? $type ) . "，收到的是{$got}。" );
	}

	/**
	 * 截短（訊息用）。
	 *
	 * @param string $text 文字。
	 */
	private static function short( string $text ): string {
		return mb_strlen( $text ) > 60 ? mb_substr( $text, 0, 60 ) . '…' : $text;
	}
}
