<?php
/**
 * YS CART 檔案匯入：一格的內容怎麼看（純函式，不讀資料庫）。
 *
 * 規則跟 YS CART 3.0.6 自己的匯入一樣（YSCsv、YSProductImportUpdater），3.0.5.1 沒有那幾個函式，所以寫在這裡兩版都用：
 * - 匯出檔會在 = + - @ 開頭的內容前面加一個單引號（例如庫存 -1），匯回來要拿掉。
 * - 用試算表開過的檔，貨號 10-12 會變成日期、長數字變成 4.71E+12、00123 變成 123。
 * 數字、日期、是否這些不分網站的寫法在 Import\YSImportCell（跟 WooCommerce 共用）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Import\YSImportCell;

defined( 'ABSPATH' ) || exit;

final class YSCartImportCell {

	/** 試算表存出來的日期：2026-10-12（.xlsx 的日期格子都讀成這樣）、10月12日、2026年3月、2026/10/12、10/12/2026、12-Oct、12-Oct-26、Oct-12。 */
	private const SHEET_DATE = '#^(?:\d{4}-\d\d-\d\d(?: \d\d:\d\d(?::\d\d)?)?|\d{1,2}月\d{1,2}日|\d{4}年\d{1,2}月(?:\d{1,2}日)?|\d{4}/\d{1,2}/\d{1,2}|\d{1,2}/\d{1,2}/\d{4}'
		. '|\d{1,2}-(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)(?:-\d{2,4})?|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)-\d{2})$#u';

	/** 試算表存出來的長數字：4.71235E+12；超過 15 位的，第 16 位起都是 0。 */
	private const SHEET_NUMBER = '/^\d(?:\.(\d{1,14}))?E\+\d+$/i';

	/** 類型：代號 => 後台顯示的名稱。早期的代號（physical、hybrid、service、bundle）就是一般商品。 */
	private const TYPES = [
		'simple'       => [ '一般商品', '一般', 'physical', 'hybrid', 'service', 'bundle' ],
		'variable'     => [ '多規格商品', '多規格' ],
		'subscription' => [ '訂閱商品', '訂閱' ],
		'gift'         => [ '贈品' ],
		'digital'      => [ '數位商品' ],
		'kit'          => [ '組合商品' ],
	];

	/** 狀態：代號 => 後台顯示的名稱與常見寫法。 */
	private const STATUSES = [
		'publish' => [ '已發佈', '已發布', '發佈', '發布', '上架' ],
		'draft'   => [ '草稿', '下架' ],
		'hidden'  => [ '隱藏' ],
		'pending' => [ '待審核' ],
		'private' => [ '私人' ],
		'trash'   => [ '已刪除', '垃圾桶' ],
	];

	/**
	 * 整理一格：去頭尾空白、換行統一、拿掉匯出時加的單引號。
	 *
	 * @param string $cell 內容。
	 */
	public static function text( string $cell ): string {
		$cell = trim( str_replace( [ "\r\n", "\r" ], "\n", $cell ) );
		return "'" === substr( $cell, 0, 1 ) && 1 === preg_match( '/^\'(?:[\t\n]|\s*[=+\-@])/', $cell ) ? substr( $cell, 1 ) : $cell;
	}

	/**
	 * 這一格跟網站上的是不是同一個內容（換一種寫法不算修改）。
	 *
	 * @param string $kind text、code、slug、number、int、date、flag、list。
	 * @param string $cell 檔案裡的（text() 整理過）。
	 * @param string $now  網站上的。
	 */
	public static function same( string $kind, string $cell, string $now ): bool {
		if ( $cell === $now || $cell === self::text( $now ) ) {
			return true;
		}
		switch ( $kind ) {
			case 'slug':
				return rawurldecode( $cell ) === rawurldecode( $now );
			case 'number':
			case 'int':
				$a = YSImportCell::number( $cell );
				$b = YSImportCell::number( $now );
				return null !== $a && null !== $b && (float) $a === (float) $b;
			case 'date':
				$time = YSImportCell::time( $cell );
				return '' !== $now && YSImportCell::date( $cell ) === substr( $now, 0, 10 ) && ( '' === $time || $time === substr( $now, 11, 5 ) );
			case 'flag':
				return null !== YSImportCell::flag( $cell ) && YSImportCell::flag( $cell ) === ( YSImportCell::flag( $now ) ?? false );
			case 'list':
				return self::sorted( $cell ) === self::sorted( $now );
		}
		return false;
	}

	/**
	 * 看起來像不像試算表存出來的日期（貨號 10-12 會被改成 10月12日）。
	 *
	 * @param string $cell 內容。
	 */
	public static function sheet_date( string $cell ): bool {
		return 1 === preg_match( self::SHEET_DATE, $cell );
	}

	/**
	 * 看起來像不像試算表存壞的長數字：科學記號、第 16 位起都是 0。
	 *
	 * @param string $cell 內容。
	 */
	public static function sheet_number( string $cell ): bool {
		return 1 === preg_match( self::SHEET_NUMBER, $cell ) || 1 === preg_match( '/^\d{15}0+$/', $cell );
	}

	/**
	 * $cell 是不是試算表把 $now 存成的樣子：短代碼變日期、長數字變科學記號或第 16 位起變 0、前面的 0 不見。
	 *
	 * @param string $cell 檔案裡的。
	 * @param string $now  網站上的。
	 */
	public static function sheet_form_of( string $cell, string $now ): bool {
		if ( is_numeric( $cell ) && is_numeric( $now ) ) {
			if ( 1 === preg_match( self::SHEET_NUMBER, $cell, $m ) ) {
				return (float) $cell === (float) sprintf( '%.' . strlen( $m[1] ?? '' ) . 'E', (float) $now );
			}
			$digits = ltrim( $now, '0' );
			if ( strlen( $digits ) > 15 && ctype_digit( $digits ) ) {
				return ctype_digit( $cell ) && strlen( $cell ) === strlen( $digits ) && '' === trim( substr( $cell, 15 ), '0' )
					&& abs( (int) substr( $cell, 0, 15 ) - (int) substr( $digits, 0, 15 ) ) < 2;
			}
			return strlen( $cell ) < strlen( $now ) && (float) $cell === (float) $now;
		}
		$month = '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|June?|July?|Aug(?:ust)?|Sept?(?:ember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)';
		return 1 === preg_match( self::SHEET_DATE, $cell )
			&& 1 === preg_match( "#^(?:\\d{1,4}[-/]\\d{1,4}(?:[-/]\\d{1,4})?|\\d{1,2}[- ]?{$month}(?:[- ]?\\d{2,4})?|{$month}[- ]?\\d{1,4})$#i", $now )
			&& [] === array_diff( self::date_numbers( $now ), self::date_numbers( $cell ) );
	}

	/**
	 * 日期裡的數字：月份名稱換成數字，四位數的年份只留後兩碼。
	 *
	 * @param string $text 日期。
	 * @return int[]
	 */
	private static function date_numbers( string $text ): array {
		$text = (string) preg_replace_callback( '/[a-z]+/i', static fn( array $m ): string => '-' . (int) date_parse( $m[0] )['month'] . '-', $text );
		preg_match_all( '/\d+/', $text, $found );
		return array_map( static fn( string $n ): int => 4 === strlen( $n ) ? (int) $n % 100 : (int) $n, $found[0] );
	}

	/**
	 * 類型的代號；看不懂回 null。
	 *
	 * @param string $cell 內容。
	 */
	public static function type( string $cell ): ?string {
		return self::pick( self::TYPES, $cell );
	}

	/**
	 * 狀態的代號；看不懂回 null。
	 *
	 * @param string $cell 內容。
	 */
	public static function status( string $cell ): ?string {
		return self::pick( self::STATUSES, $cell );
	}

	/**
	 * 狀態或類型的顯示名稱（1.8.0 起是目前畫面的語言；TYPES、STATUSES 是認檔案內容用的，不跟著換）。
	 *
	 * @param string $code 代號。
	 */
	public static function label( string $code ): string {
		return match ( $code ) {
			'publish'      => __( '已發佈', 'ys-mcp' ),
			'draft'        => __( '草稿', 'ys-mcp' ),
			'hidden'       => __( '隱藏', 'ys-mcp' ),
			'pending'      => __( '待審核', 'ys-mcp' ),
			'private'      => __( '私人', 'ys-mcp' ),
			'trash'        => __( '已刪除', 'ys-mcp' ),
			'simple'       => __( '一般商品', 'ys-mcp' ),
			'variable'     => __( '多規格商品', 'ys-mcp' ),
			'subscription' => __( '訂閱商品', 'ys-mcp' ),
			'gift'         => __( '贈品', 'ys-mcp' ),
			'digital'      => __( '數位商品', 'ys-mcp' ),
			'kit'          => __( '組合商品', 'ys-mcp' ),
			default        => $code,
		};
	}

	/**
	 * 清單：照分隔符號拆開，空的不算。
	 *
	 * @param string $cell 內容。
	 * @param string $sep  分隔符號。
	 * @return string[]
	 */
	public static function split( string $cell, string $sep ): array {
		return array_values( array_filter( array_map( 'trim', '' === $sep ? [ $cell ] : explode( $sep, $cell ) ), 'strlen' ) );
	}

	/**
	 * 逗號串起來的清單排序後再串（比對用）。
	 *
	 * @param string $list 清單。
	 */
	private static function sorted( string $list ): string {
		$items = self::split( $list, ',' );
		sort( $items );
		return implode( ',', $items );
	}

	/**
	 * 代號或顯示名稱 → 代號。
	 *
	 * @param array<string, string[]> $table 對照表。
	 * @param string                  $cell  內容。
	 */
	private static function pick( array $table, string $cell ): ?string {
		$v = strtolower( trim( $cell ) );
		foreach ( $table as $code => $names ) {
			if ( $v === $code || in_array( $v, $names, true ) ) {
				return $code;
			}
		}
		return null;
	}
}
