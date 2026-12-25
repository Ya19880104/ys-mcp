<?php
/**
 * 讀試算表：共用字串（Excel 把文字集中存一份，儲存格只記編號）。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetStrings {

	/** 最多幾個字串。 */
	public const MAX_COUNT = 500000;

	/** 全部字串合計的上限（位元組）。 */
	public const MAX_BYTES = 33554432;

	/** 一格最多幾個字（Google 試算表的上限；Excel 是 32,767）。 */
	public const MAX_CELL = 50000;

	/** 一格的文字在檔案裡最多幾個位元組（中文一個字 3 個、_x000D_ 這種寫法一個字 7 個）。 */
	public const MAX_CELL_BYTES = 400000;

	/**
	 * 讀成清單。一個字串可以有好幾段格式（粗體、顏色），合起來；標注讀音的不算。
	 *
	 * @param YSSheetPackage $package 檔案。
	 * @param string         $part    共用字串檔（空字串＝沒有）。
	 * @return array<int, string|null> null＝超過一格的上限（用到它的那一格才報錯，才說得出是哪一格）。
	 */
	public static function read( YSSheetPackage $package, string $part ): array {
		if ( '' === $part || ! $package->has( $part ) ) {
			return [];
		}
		return (array) $package->xml(
			$part,
			static function ( YSSheetReader $reader ): array {
				$out   = [];
				$bytes = 0;
				$text  = '';
				$ruby  = false;
				while ( $reader->read() ) {
					$name = $reader->localName;
					if ( \XMLReader::ELEMENT === $reader->nodeType ) {
						if ( 't' === $name && ! $ruby ) {
							$text = self::join( $text, $reader );
						} elseif ( 'rPh' === $name ) {
							$ruby = ! $reader->isEmptyElement;
						} elseif ( 'si' === $name ) {
							$text = '';
							if ( $reader->isEmptyElement ) {
								$out[] = '';
							}
						}
					} elseif ( \XMLReader::END_ELEMENT === $reader->nodeType ) {
						if ( 'rPh' === $name ) {
							$ruby = false;
						} elseif ( 'si' === $name ) {
							$text   = null === $text ? null : self::decode( $text );
							$out[]  = self::too_long( $text ) ? null : $text;
							$bytes += strlen( (string) $text );
						}
					}
					if ( count( $out ) > self::MAX_COUNT || $bytes > self::MAX_BYTES ) {
						throw YSSheetException::too_big( '裡面的文字太多' );
					}
				}
				return $out;
			}
		);
	}

	/**
	 * 接上目前這個元素裡的文字。
	 *
	 * @param string|null   $text   前面的（null＝已經太長）。
	 * @param YSSheetReader $reader 停在有文字的元素。
	 * @return string|null null＝太長。
	 */
	public static function join( ?string $text, YSSheetReader $reader ): ?string {
		$more = null === $text ? null : $reader->text( self::MAX_CELL_BYTES - strlen( $text ) );
		return null === $more ? null : $text . $more;
	}

	/**
	 * 超過一格的上限。
	 *
	 * @param string|null $text 換好的文字（null＝讀到一半就太長了）。
	 */
	public static function too_long( ?string $text ): bool {
		return null === $text || ( strlen( $text ) > self::MAX_CELL && mb_strlen( $text ) > self::MAX_CELL );
	}

	/**
	 * 是不是空白：沒有字，或只有空白（含全形空白、不換行空白）。
	 *
	 * @param string $text 一格的內容。
	 */
	public static function blank( string $text ): bool {
		$text = ltrim( $text );
		return '' === $text || ( $text[0] > '~' && 1 === preg_match( '/^[\s\p{Z}]++$/Du', $text ) );
	}

	/**
	 * Excel 把控制字元寫成 _x000D_ 這種樣子，換回來；換行統一成 \n。
	 *
	 * @param string $text 文字。
	 */
	public static function decode( string $text ): string {
		if ( false !== strpos( $text, '_x' ) ) {
			$text = (string) preg_replace_callback(
				'/(?:_x[0-9A-Fa-f]{4}_)++/',
				static fn( array $m ): string => str_replace( "\0", '', (string) mb_convert_encoding( (string) hex2bin( str_replace( [ '_x', '_' ], '', $m[0] ) ), 'UTF-8', 'UTF-16BE' ) ),
				$text
			);
		}
		return str_replace( [ "\r\n", "\r" ], "\n", $text );
	}
}
