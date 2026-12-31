<?php
/**
 * 讀試算表：找表頭列、檢查欄名（純函式）。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetHeader {

	/** 沒指定表頭列時，看前面幾列（有內容的）。 */
	public const LOOK_ROWS = 30;

	/**
	 * 猜表頭在第幾列：第一個「有字的格子超過一半」的列（標題、更新日期這種只有一兩格的列會跳過）。
	 *
	 * 一半以第二多的那一列來算，免得某一列多寫了幾格就全部不合。
	 *
	 * @param array<int, array<int, string>> $rows 列號 => 有字的格子；要有一列以上。
	 */
	public static function guess( array $rows ): int {
		$counts = array_map( 'count', $rows );
		$sorted = $counts;
		rsort( $sorted );
		$wide = $sorted[1] ?? $sorted[0];
		foreach ( $counts as $line => $n ) {
			if ( $n * 2 > $wide ) {
				return (int) $line;
			}
		}
		return (int) array_key_first( $counts );
	}

	/**
	 * 一列格子 → 欄名（去前後空白、中間空的補上空字串、結尾空的不要）。
	 *
	 * @param array<int, string> $cells 欄 => 內容。
	 * @return string[]
	 */
	public static function names( array $cells ): array {
		$cells = array_filter( array_map( 'trim', $cells ), static fn( string $v ): bool => '' !== $v );
		$out   = [];
		for ( $i = 0, $last = [] === $cells ? -1 : max( array_keys( $cells ) ); $i <= $last; $i++ ) {
			$out[] = $cells[ $i ] ?? '';
		}
		return $out;
	}

	/**
	 * 重複的欄名在哪幾欄。
	 *
	 * @param string[] $header 欄名。
	 * @return array<int|string, int[]> 欄名 => 欄（兩個以上才列）。
	 */
	public static function twice( array $header ): array {
		$at = [];
		foreach ( $header as $col => $name ) {
			if ( '' !== $name ) {
				$at[ $name ][] = $col;
			}
		}
		return array_filter( $at, static fn( array $cols ): bool => count( $cols ) > 1 );
	}

	/**
	 * 欄名的問題：重複、下面有資料但沒有欄名。
	 *
	 * @param string[]         $header 欄名。
	 * @param int[]            $used   有資料的欄。
	 * @param int              $line   表頭是第幾列。
	 * @param YSSheetNotes     $notes  注意事項。
	 * @param YSSheetMask|null $mask   要遮的格子（沒有＝都可以寫出來）。
	 */
	public static function check( array $header, array $used, int $line, YSSheetNotes $notes, ?YSSheetMask $mask = null ): void {
		$say = [];
		foreach ( array_slice( self::twice( $header ), 0, 10, true ) as $name => $cols ) {
			$hide  = null !== $mask && [] !== array_filter( $cols, static fn( int $c ): bool => $mask->hides( $line, $c ) );
			$say[] = $hide ? sprintf( /* translators: %s: 欄的代號 */ __( '%s 欄（內容已遮蔽）', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_map( [ YSSheetRef::class, 'letters' ], array_slice( $cols, 0, 10 ) ) ) ) : sprintf( __( '「%s」', 'ys-mcp' ), mb_substr( (string) $name, 0, 60 ) );
		}
		if ( [] !== $say ) {
			$notes->say( sprintf( /* translators: %s: 欄名 */ __( '欄名重複：%s；請改成不同的名稱，不然會分不出是哪一欄。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $say ) ) );
		}
		$blank = array_filter( $used, static fn( int $c ): bool => '' === ( $header[ $c ] ?? '' ) );
		sort( $blank );
		if ( [] !== $blank ) {
			$notes->say( sprintf( /* translators: 1: 列號 2: 欄的代號 */ __( '有資料但第 %1$s 列沒有欄名的欄：%2$s。', 'ys-mcp' ), $line, implode( __( '、', 'ys-mcp' ), array_map( [ YSSheetRef::class, 'letters' ], array_slice( $blank, 0, 10 ) ) ) . ( count( $blank ) > 10 ? '…' : '' ) ) );
		}
	}
}
