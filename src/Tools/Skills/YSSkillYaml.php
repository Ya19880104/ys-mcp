<?php
/**
 * SKILLS：YAML 前言的最小解析器（0.3.0-beta.1）
 *
 * 只解析 skills 檔頭需要的子集，不引入套件、不執行任何東西：
 * - 最外層是「鍵: 值」；值可以是純量、單行流式陣列 [a, b]，或下一行起的區塊陣列（- a）或一層巢狀物件（applies_to）。
 * - 巢狀物件的值同樣是純量、流式陣列或區塊陣列；再深一層一律拒收（最多兩層）。
 * - 純量：雙引號（\" \\ \/ \n \t \r \uXXXX）、單引號（'' 是單引號）、純文字（空白加 # 之後是註解）。
 * - 不支援（回錯誤）：流式物件 {…}、多行字串 | 與 >、錨點 & 與參照 *、標籤 !、tab 縮排、重複的鍵、
 *   純文字值裡的「: 」（YAML 規定要加引號）。
 * 純量一律回字串（型別由 YSSkillParser 驗證時轉），~ 與 null 回 null。
 *
 * @package YangSheep\MCP\Tools\Skills
 */

namespace YangSheep\MCP\Tools\Skills;

defined( 'ABSPATH' ) || exit;

final class YSSkillYaml {

	/** 前言最多幾行。 */
	public const MAX_LINES = 100;

	/** 前言最多幾個 byte。 */
	public const MAX_BYTES = 8192;

	/**
	 * 把檔案切成前言與本文。檔案要以「---」整行開頭才算有前言；結尾是「---」或「...」整行。
	 * 先去掉 UTF-8 BOM、換行統一成 \n。本文去掉開頭的空行。
	 *
	 * @param string $text 檔案內容。
	 * @return array{has: bool, yaml: string, body: string, error: string}
	 */
	public static function split( string $text ): array {
		if ( 0 === strncmp( $text, "\xEF\xBB\xBF", 3 ) ) {
			$text = substr( $text, 3 );
		}
		$text = str_replace( [ "\r\n", "\r" ], "\n", $text );
		if ( ! preg_match( '/^---[ \t]*\n/', $text, $open ) ) {
			return [
				'has'   => false,
				'yaml'  => '',
				'body'  => $text,
				'error' => '',
			];
		}
		$rest = (string) substr( $text, strlen( $open[0] ) );
		if ( ! preg_match( '/^(?:---|\.\.\.)[ \t]*$/m', $rest, $close, PREG_OFFSET_CAPTURE ) ) {
			return [
				'has'   => true,
				'yaml'  => '',
				'body'  => '',
				'error' => 'frontmatter_unclosed',
			];
		}
		$yaml = (string) substr( $rest, 0, (int) $close[0][1] );
		$body = ltrim( (string) substr( $rest, (int) $close[0][1] + strlen( (string) $close[0][0] ) ), "\n" );
		if ( strlen( $yaml ) > self::MAX_BYTES || substr_count( $yaml, "\n" ) > self::MAX_LINES ) {
			return [
				'has'   => true,
				'yaml'  => '',
				'body'  => $body,
				'error' => 'frontmatter_too_long',
			];
		}
		return [
			'has'   => true,
			'yaml'  => $yaml,
			'body'  => $body,
			'error' => '',
		];
	}

	/**
	 * 解析前言（split() 的 yaml）。
	 *
	 * @param string $yaml 前言文字。
	 * @return array{data: array<string, mixed>, error: string, code: string, line: int}
	 */
	public static function parse( string $yaml ): array {
		$data      = [];
		$top       = null; // 目前等著接下一行的最外層鍵（值空白）。
		$top_kind  = '';   // '' | list | map。
		$child_ind = -1;   // 最外層鍵底下第一層的縮排。
		$sub       = null; // 巢狀物件裡等著接區塊陣列的鍵。
		$sub_ind   = -1;   // 那個區塊陣列的縮排。
		$lines     = explode( "\n", str_replace( [ "\r\n", "\r" ], "\n", $yaml ) );
		$fail      = static function ( int $line, $error ) use ( &$data ): array {
			$code    = $error instanceof \WP_Error ? (string) $error->get_error_code() : 'yaml_syntax';
			$message = $error instanceof \WP_Error ? $error->get_error_message() : (string) $error;
			return [
				'data'  => $data,
				'error' => sprintf( /* translators: 1: 行號 2: 說明 */ __( '第 %1$s 行：%2$s', 'ys-mcp' ), $line, $message ),
				'code'  => $code,
				'line'  => $line,
			];
		};
		foreach ( $lines as $i => $raw ) {
			$no      = $i + 1;
			$trimmed = trim( $raw );
			if ( '' === $trimmed || '#' === $trimmed[0] ) {
				continue;
			}
			if ( preg_match( '/^ *\t/', $raw ) ) {
				return $fail( $no, self::error( 'yaml_syntax', __( '縮排不能用 tab，請改用空白。', 'ys-mcp' ) ) );
			}
			$indent = strlen( $raw ) - strlen( ltrim( $raw, ' ' ) );
			$line   = rtrim( (string) substr( $raw, $indent ) );
			$item   = self::list_item( $line );

			// 與鍵同縮排的區塊陣列（YAML 允許）：最外層「key:」下一行直接「- a」。
			if ( null !== $item && 0 === $indent && null !== $top && in_array( $top_kind, [ '', 'list' ], true ) ) {
				$value = self::item_value( $item );
				if ( is_wp_error( $value ) ) {
					return $fail( $no, $value );
				}
				$child_ind      = 0;
				$top_kind       = 'list';
				$data[ $top ]   = is_array( $data[ $top ] ) ? $data[ $top ] : [];
				$data[ $top ][] = $value;
				continue;
			}

			if ( 0 === $indent ) {
				$top       = null;
				$top_kind  = '';
				$child_ind = -1;
				$sub       = null;
				$sub_ind   = -1;
				$pair      = self::pair( $line );
				if ( null === $pair ) {
					return $fail( $no, self::error( 'yaml_syntax', __( '要寫成「鍵: 值」（冒號後面要有空白）。', 'ys-mcp' ) ) );
				}
				[ $key, $rest ] = $pair;
				if ( array_key_exists( $key, $data ) ) {
					return $fail( $no, self::error( 'yaml_duplicate_key', sprintf( /* translators: %s: 鍵 */ __( '鍵「%s」重複了。', 'ys-mcp' ), $key ) ) );
				}
				if ( '' === self::strip_comment( $rest ) ) {
					$data[ $key ] = null;
					$top          = $key;
					continue;
				}
				$value = self::value( $rest );
				if ( is_wp_error( $value ) ) {
					return $fail( $no, $value );
				}
				$data[ $key ] = $value;
				continue;
			}

			if ( null === $top ) {
				return $fail( $no, self::error( 'yaml_syntax', __( '縮排的內容前面沒有可以接的鍵。', 'ys-mcp' ) ) );
			}
			if ( -1 === $child_ind ) {
				$child_ind = $indent;
			}
			if ( $indent < $child_ind ) {
				return $fail( $no, self::error( 'yaml_syntax', __( '縮排不一致。', 'ys-mcp' ) ) );
			}

			if ( $indent === $child_ind ) {
				if ( null !== $item ) {
					// 巢狀物件裡「blocks:」下一行同縮排的「- a」（YAML 允許）。
					if ( 'map' === $top_kind && null !== $sub && -1 === $sub_ind ) {
						$value = self::item_value( $item );
						if ( is_wp_error( $value ) ) {
							return $fail( $no, $value );
						}
						$data[ $top ][ $sub ]   = is_array( $data[ $top ][ $sub ] ) ? $data[ $top ][ $sub ] : [];
						$data[ $top ][ $sub ][] = $value;
						continue;
					}
					if ( 'map' === $top_kind ) {
						return $fail( $no, self::error( 'yaml_syntax', __( '同一個鍵底下不能同時有陣列項目和「鍵: 值」。', 'ys-mcp' ) ) );
					}
					$value = self::item_value( $item );
					if ( is_wp_error( $value ) ) {
						return $fail( $no, $value );
					}
					$top_kind       = 'list';
					$data[ $top ]   = is_array( $data[ $top ] ) ? $data[ $top ] : [];
					$data[ $top ][] = $value;
					continue;
				}
				if ( 'list' === $top_kind ) {
					return $fail( $no, self::error( 'yaml_syntax', __( '同一個鍵底下不能同時有陣列項目和「鍵: 值」。', 'ys-mcp' ) ) );
				}
				$pair = self::pair( $line );
				if ( null === $pair ) {
					return $fail( $no, self::error( 'yaml_syntax', __( '要寫成「鍵: 值」（冒號後面要有空白）。', 'ys-mcp' ) ) );
				}
				[ $key, $rest ] = $pair;
				$top_kind       = 'map';
				$data[ $top ]   = is_array( $data[ $top ] ) ? $data[ $top ] : [];
				if ( array_key_exists( $key, $data[ $top ] ) ) {
					return $fail( $no, self::error( 'yaml_duplicate_key', sprintf( /* translators: %s: 鍵 */ __( '鍵「%s」重複了。', 'ys-mcp' ), $top . '.' . $key ) ) );
				}
				$sub     = null;
				$sub_ind = -1;
				if ( '' === self::strip_comment( $rest ) ) {
					$data[ $top ][ $key ] = null;
					$sub                  = $key;
					continue;
				}
				$value = self::value( $rest );
				if ( is_wp_error( $value ) ) {
					return $fail( $no, $value );
				}
				$data[ $top ][ $key ] = $value;
				continue;
			}

			// 比第一層更深：只能是巢狀物件裡某個鍵的區塊陣列。
			if ( 'map' !== $top_kind || null === $sub || null === $item ) {
				return $fail( $no, self::error( 'yaml_unsupported', __( '最多兩層（例如 applies_to 底下的 blocks 陣列），不支援更深的結構。', 'ys-mcp' ) ) );
			}
			if ( -1 === $sub_ind ) {
				$sub_ind = $indent;
			}
			if ( $indent !== $sub_ind ) {
				return $fail( $no, self::error( 'yaml_syntax', __( '陣列項目的縮排不一致。', 'ys-mcp' ) ) );
			}
			$value = self::item_value( $item );
			if ( is_wp_error( $value ) ) {
				return $fail( $no, $value );
			}
			$data[ $top ][ $sub ]   = is_array( $data[ $top ][ $sub ] ) ? $data[ $top ][ $sub ] : [];
			$data[ $top ][ $sub ][] = $value;
		}
		return [
			'data'  => $data,
			'error' => '',
			'code'  => '',
			'line'  => 0,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 錯誤。
	 *
	 * @param string $code    代碼。
	 * @param string $message 訊息。
	 */
	private static function error( string $code, string $message ): \WP_Error {
		return new \WP_Error( $code, $message );
	}

	/**
	 * 「鍵: 值」：鍵是英數、底線、連字號；冒號後面是空白或行尾。
	 *
	 * @param string $line 一行（已去縮排）。
	 * @return array{0: string, 1: string}|null
	 */
	private static function pair( string $line ): ?array {
		if ( ! preg_match( '/^([A-Za-z0-9_-]{1,64})[ \t]*:(?:[ \t]+(.*))?$/', $line, $m ) ) {
			return null;
		}
		return [ $m[1], (string) ( $m[2] ?? '' ) ];
	}

	/**
	 * 陣列項目「- 值」的值文字；不是陣列項目回 null。
	 *
	 * @param string $line 一行（已去縮排）。
	 */
	private static function list_item( string $line ): ?string {
		if ( '-' === $line ) {
			return '';
		}
		return 0 === strncmp( $line, '- ', 2 ) ? (string) substr( $line, 2 ) : null;
	}

	/**
	 * 陣列項目的值（不能是「鍵: 值」、巢狀陣列或物件）。
	 *
	 * @param string $item 項目文字。
	 * @return string|null|\WP_Error
	 */
	private static function item_value( string $item ) {
		$item = trim( $item );
		if ( null !== self::pair( $item ) || null !== self::list_item( $item ) || ( '' !== $item && '[' === $item[0] ) ) {
			return self::error( 'yaml_unsupported', __( '陣列項目只能是單一值，不支援物件或巢狀陣列。', 'ys-mcp' ) );
		}
		return self::scalar( $item );
	}

	/**
	 * 值：流式陣列或純量。
	 *
	 * @param string $text 值文字。
	 * @return string|null|array<int, string|null>|\WP_Error
	 */
	private static function value( string $text ) {
		$text = trim( $text );
		if ( '' !== $text && '[' === $text[0] ) {
			return self::flow_list( $text );
		}
		return self::scalar( $text );
	}

	/**
	 * 單行流式陣列 [a, 'b', "c"]（可接行尾註解）。
	 *
	 * @param string $text 文字（以 [ 開頭）。
	 * @return array<int, string|null>|\WP_Error
	 */
	private static function flow_list( string $text ) {
		$out   = [];
		$buf   = '';
		$quote = '';
		$len   = strlen( $text );
		$done  = false;
		for ( $i = 1; $i < $len; $i++ ) {
			$ch = $text[ $i ];
			if ( '' !== $quote ) {
				$buf .= $ch;
				if ( '"' === $quote && '\\' === $ch && $i + 1 < $len ) {
					$buf .= $text[ ++$i ];
					continue;
				}
				if ( $ch === $quote ) {
					if ( "'" === $quote && $i + 1 < $len && "'" === $text[ $i + 1 ] ) {
						$buf .= $text[ ++$i ];
						continue;
					}
					$quote = '';
				}
				continue;
			}
			if ( '"' === $ch || "'" === $ch ) {
				$quote = $ch;
				$buf  .= $ch;
				continue;
			}
			if ( '[' === $ch || '{' === $ch ) {
				return self::error( 'yaml_unsupported', __( '流式陣列裡不支援巢狀陣列或物件。', 'ys-mcp' ) );
			}
			if ( ',' === $ch || ']' === $ch ) {
				$piece = trim( $buf );
				$buf   = '';
				if ( '' !== $piece ) {
					$value = self::scalar( $piece );
					if ( is_wp_error( $value ) ) {
						return $value;
					}
					$out[] = $value;
				} elseif ( ',' === $ch || [] !== $out ) {
					return self::error( 'yaml_syntax', __( '流式陣列裡有空的項目。', 'ys-mcp' ) );
				}
				if ( ']' === $ch ) {
					$done = true;
					$tail = trim( (string) substr( $text, $i + 1 ) );
					if ( '' !== $tail && '#' !== $tail[0] ) {
						return self::error( 'yaml_syntax', __( '] 後面還有其他內容。', 'ys-mcp' ) );
					}
					break;
				}
				continue;
			}
			$buf .= $ch;
		}
		if ( ! $done ) {
			return self::error( 'yaml_syntax', __( '流式陣列沒有用 ] 收尾（只支援寫在同一行）。', 'ys-mcp' ) );
		}
		return $out;
	}

	/**
	 * 純量。
	 *
	 * @param string $text 文字。
	 * @return string|null|\WP_Error
	 */
	private static function scalar( string $text ) {
		$text = trim( $text );
		if ( '' === $text ) {
			return '';
		}
		$first = $text[0];
		if ( '"' === $first ) {
			return self::double_quoted( $text );
		}
		if ( "'" === $first ) {
			return self::single_quoted( $text );
		}
		if ( '{' === $first ) {
			return self::error( 'yaml_unsupported', __( '不支援流式物件 {…}，請改成縮排的寫法。', 'ys-mcp' ) );
		}
		if ( '|' === $first || '>' === $first ) {
			return self::error( 'yaml_unsupported', __( '不支援多行字串（| 或 >）；description 要寫在同一行。', 'ys-mcp' ) );
		}
		if ( false !== strpos( '&*!%@`', $first ) ) {
			return self::error( 'yaml_unsupported', __( '不支援錨點、參照、標籤與保留字元開頭的值（& * ! % @ `），請加引號。', 'ys-mcp' ) );
		}
		$plain = self::strip_comment( $text );
		if ( preg_match( '/:(?:[ \t]|$)/', $plain ) ) {
			return self::error( 'yaml_syntax', __( '值裡有「: 」，請用引號把整個值包起來。', 'ys-mcp' ) );
		}
		if ( in_array( $plain, [ '~', 'null', 'Null', 'NULL' ], true ) ) {
			return null;
		}
		return $plain;
	}

	/**
	 * 雙引號字串。
	 *
	 * @param string $text 文字（以 " 開頭）。
	 * @return string|\WP_Error
	 */
	private static function double_quoted( string $text ) {
		$out = '';
		$len = strlen( $text );
		$map = [
			'"'  => '"',
			'\\' => '\\',
			'/'  => '/',
			'n'  => "\n",
			't'  => "\t",
			'r'  => "\r",
		];
		for ( $i = 1; $i < $len; $i++ ) {
			$ch = $text[ $i ];
			if ( '\\' === $ch ) {
				if ( $i + 1 >= $len ) {
					break;
				}
				$next = $text[ ++$i ];
				if ( isset( $map[ $next ] ) ) {
					$out .= $map[ $next ];
					continue;
				}
				if ( 'u' === $next && preg_match( '/^[0-9a-fA-F]{4}$/', (string) substr( $text, $i + 1, 4 ) ) ) {
					$char = mb_chr( (int) hexdec( (string) substr( $text, $i + 1, 4 ) ), 'UTF-8' );
					$out .= false === $char ? '' : $char;
					$i   += 4;
					continue;
				}
				return self::error( 'yaml_syntax', sprintf( /* translators: %s: 跳脫字元 */ __( '雙引號字串裡有不認得的跳脫 %s。', 'ys-mcp' ), '\\' . $next ) );
			}
			if ( '"' === $ch ) {
				$tail = trim( (string) substr( $text, $i + 1 ) );
				if ( '' !== $tail && '#' !== $tail[0] ) {
					return self::error( 'yaml_syntax', __( '引號後面還有其他內容。', 'ys-mcp' ) );
				}
				return $out;
			}
			$out .= $ch;
		}
		return self::error( 'yaml_syntax', __( '雙引號沒有關上（字串要寫在同一行）。', 'ys-mcp' ) );
	}

	/**
	 * 單引號字串（'' 是一個單引號）。
	 *
	 * @param string $text 文字（以 ' 開頭）。
	 * @return string|\WP_Error
	 */
	private static function single_quoted( string $text ) {
		$out = '';
		$len = strlen( $text );
		for ( $i = 1; $i < $len; $i++ ) {
			$ch = $text[ $i ];
			if ( "'" === $ch ) {
				if ( $i + 1 < $len && "'" === $text[ $i + 1 ] ) {
					$out .= "'";
					++$i;
					continue;
				}
				$tail = trim( (string) substr( $text, $i + 1 ) );
				if ( '' !== $tail && '#' !== $tail[0] ) {
					return self::error( 'yaml_syntax', __( '引號後面還有其他內容。', 'ys-mcp' ) );
				}
				return $out;
			}
			$out .= $ch;
		}
		return self::error( 'yaml_syntax', __( '單引號沒有關上（字串要寫在同一行）。', 'ys-mcp' ) );
	}

	/**
	 * 去掉純文字值的行尾註解（空白或 tab 後面的 #）；引號與流式陣列原樣回（由各自的解析處理註解）。
	 *
	 * @param string $text 文字。
	 */
	private static function strip_comment( string $text ): string {
		$text = trim( $text );
		if ( '' === $text ) {
			return '';
		}
		if ( '#' === $text[0] ) {
			return '';
		}
		if ( '"' === $text[0] || "'" === $text[0] || '[' === $text[0] ) {
			return $text;
		}
		if ( preg_match( '/[ \t]#/', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			$text = (string) substr( $text, 0, (int) $m[0][1] );
		}
		return trim( $text );
	}
}
