<?php
/**
 * 單獨改、YS CART 存檔時會改回去的設定（1.5.0）
 *
 * YSCartOnlyWhen 管「另一欄沒選對就不會存」；這裡是要跟別的欄位一起給才算數的：選「限定期間」沒填日期會存成永久有效、
 * 沒有選生日券範本的那一格天數不會存、只換範本時天數留在原來那一格（配到別張）、排順序的數字會重新編成 1、2、3…。
 * YS CART 都不會說，核准完才發現沒有改到，所以開核准單之前就說明。規則寫在總表（YSCartSettingsMap 的 wants、slots、ranks），這裡只判斷與說明。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartGoesTogether {

	/**
	 * 檢查時要知道哪幾欄現在的值（YSCartFormMemo 記下來）。
	 *
	 * @param string   $key   區塊代碼。
	 * @param string[] $names 這一頁的欄位名。
	 * @return string[]
	 */
	public static function needed( string $key, array $names ): array {
		$rule = (array) YSCartSettingsMap::rule( $key );
		$out  = [];
		foreach ( (array) ( $rule['wants'] ?? [] ) as $field => [ , $any ] ) {
			array_push( $out, $field, ...$any );
		}
		foreach ( (array) ( $rule['slots'] ?? [] ) as $field => [ $by ] ) {
			array_push( $out, $field, $by );
		}
		if ( isset( $rule['ranks'] ) ) {
			array_push( $out, $rule['ranks'][1], ...array_values( (array) preg_grep( $rule['ranks'][0], $names ) ) );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * 這樣送出去，會不會有欄位存完又回到原來的樣子（純函式）；不會就回 null。
	 *
	 * @param string                              $key     區塊代碼。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param array<string, array<string, mixed>> $fields  欄位說明（needed() 的那幾欄要有現在的值）。
	 * @param array<int, int|string>              $given   這次有給的欄位名，跟現在一樣、不用送的也算。
	 */
	public static function error( string $key, array $changes, array $fields, array $given ): ?\WP_Error {
		$rule = (array) YSCartSettingsMap::rule( $key );
		$why  = array_filter(
			[
				self::wants( (array) ( $rule['wants'] ?? [] ), $changes, $fields ),
				self::slots( (array) ( $rule['slots'] ?? [] ), $changes, $fields, $given ),
				isset( $rule['ranks'] ) ? self::ranks( $rule['ranks'], $changes, $fields ) : '',
			]
		);
		return [] === $why ? null : new \WP_Error( 'ys_mcp_yscart_bad_value', (string) reset( $why ) );
	}

	/**
	 * 沒用到的格子，後台存檔後會自己多留或少留幾格（純函式）：照讀回的格數對齊，差的都是空格就不算不同。
	 *
	 * @param string $key  區塊代碼。
	 * @param string $name 欄位名。
	 * @param mixed  $want 送出的值。
	 * @param mixed  $like 讀回的值。
	 * @return mixed 對齊後的 $want；不是總表 slots 的清單照原樣。
	 */
	public static function fit( string $key, string $name, $want, $like ) {
		$blank = null;
		foreach ( (array) ( ( (array) YSCartSettingsMap::rule( $key ) )['slots'] ?? [] ) as $field => [ $by, $empty ] ) {
			$blank = [ $field => $empty, $by => '' ][ $name ] ?? $blank;
		}
		if ( null === $blank || ! is_array( $want ) || ! is_array( $like ) ) {
			return $want;
		}
		$size = count( $like );
		$more = array_filter( array_slice( array_values( $want ), $size ), static fn( $one ): bool => (string) $one !== $blank );
		return [] === $more ? array_pad( array_slice( array_values( $want ), 0, $size ), $size, $blank ) : $want;
	}

	/**
	 * 選了這個值，後面幾欄至少要填一個（純函式）。
	 *
	 * @param array<string, array{0: string, 1: string[]}> $wants   總表的 wants。
	 * @param array<string, mixed>                         $changes 要送出的欄位。
	 * @param array<string, array<string, mixed>>          $fields  欄位說明。
	 */
	private static function wants( array $wants, array $changes, array $fields ): string {
		foreach ( $wants as $field => [ $value, $any ] ) {
			$any    = array_values( array_filter( $any, static fn( string $name ): bool => isset( $fields[ $name ] ) ) );
			$asked  = [] !== array_intersect_key( $changes, array_flip( array_merge( [ $field ], $any ) ) );
			$filled = array_filter( $any, static fn( string $name ): bool => '' !== trim( (string) self::now( $name, $changes, $fields ) ) );
			if ( $asked && [] !== $any && [] === $filled && (string) self::now( $field, $changes, $fields ) === $value ) {
				$say = implode( '或', array_map( static fn( string $name ): string => '「' . $fields[ $name ]['label'] . '」', $any ) );
				return "「{$fields[ $field ]['label']}」選「" . ( $fields[ $field ]['names'][ $value ] ?? $value ) . "」時，要在同一次填{$say}（" . implode( '、', $any ) . '）；都空白的話，YS CART 存檔時會改回去。';
			}
		}
		return '';
	}

	/**
	 * 同一格的另一個清單有選，這一格的值才會存；選的那個清單前面空一格，存檔時後面的會往前移；
	 * 有選的格子換成別張、或從別格搬到空的格子時，這一格的值不會跟著搬，要一起給（純函式）。
	 *
	 * @param array<string, array{0: string, 1: string}> $slots 總表的 slots。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 * @param array<int, int|string>              $given   這次有給的欄位名。
	 */
	private static function slots( array $slots, array $changes, array $fields, array $given ): string {
		foreach ( $slots as $field => [ $by, $blank ] ) {
			if ( ! isset( $fields[ $field ], $fields[ $by ] ) ) {
				continue;
			}
			$free = [];
			$was  = array_map( 'strval', array_values( (array) ( $fields[ $by ]['value'] ?? [] ) ) );
			$told = in_array( $field, array_map( 'strval', $given ), true );
			foreach ( array_values( (array) self::now( $by, $changes, $fields ) ) as $i => $one ) {
				if ( in_array( (string) $one, [ '', '0' ], true ) ) {
					$free[ $i ] = true;
				} elseif ( [] !== $free && ( isset( $changes[ $by ] ) || isset( $changes[ $field ] ) ) ) {
					return "「{$fields[ $by ]['label']}」前面空了一格，YS CART 存檔時會把後面的往前移。請在同一次把 {$by} 和 {$field}（「{$fields[ $field ]['label']}」）都整份給，照移好的樣子排（空的放最後）。";
				} elseif ( ! $told && isset( $changes[ $by ] ) && ( $was[ $i ] ?? '' ) !== (string) $one && ( ! in_array( $was[ $i ] ?? '', [ '', '0' ], true ) || in_array( (string) $one, $was, true ) ) ) {
					return "「{$fields[ $by ]['label']}」第 " . ( $i + 1 ) . " 格換成別的了，但「{$fields[ $field ]['label']}」是照格子配的，不會跟著搬。請在同一次把 {$field} 也整份給，第幾格配第幾張；不用改的照抄現在的值。";
				}
			}
			$lost = array_filter( array_intersect_key( array_values( (array) ( $changes[ $field ] ?? [] ) ), $free ), static fn( $value ): bool => (string) $value !== $blank );
			if ( [] !== $lost ) {
				return "「{$fields[ $field ]['label']}」第 " . ( (int) array_key_first( $lost ) + 1 ) . " 格不會存：那一格沒有選「{$fields[ $by ]['label']}」。要用那一格，請在同一次把 {$by} 也選好；不用的那一格填 {$blank}。";
			}
		}
		return '';
	}

	/**
	 * 排順序的數字，存檔時會照大小重新編成 1、2、3…，沒有勾的欄位不排（純函式）。
	 *
	 * @param array{0: string, 1: string}         $ranks   總表的 ranks。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 */
	private static function ranks( array $ranks, array $changes, array $fields ): string {
		[ $re, $by ] = $ranks;
		$asked       = (array) preg_grep( $re, array_map( 'strval', array_keys( $changes ) ) );
		if ( [] === $asked || ! isset( $fields[ $by ] ) ) {
			return '';
		}
		$picked = array_map( 'strval', (array) self::now( $by, $changes, $fields ) );
		$have   = [];
		foreach ( array_keys( $fields ) as $name ) {
			if ( 1 === preg_match( $re, (string) $name, $hit ) && in_array( $hit[1], $picked, true ) ) {
				$have[ $name ] = (int) self::now( (string) $name, $changes, $fields );
			}
		}
		$off = array_diff( $asked, array_keys( $have ) );
		if ( [] !== $off ) {
			return "「{$fields[ reset( $off ) ]['label']}」不會存：那個欄位沒有勾。要排順序，請在同一次把它加進 {$by}。";
		}
		if ( [ 1 ] !== array_values( $have ) && 1 === count( $have ) ) {
			return '只勾了一個欄位，它的順序固定是 1，不用改。';
		}
		$sorted = array_values( $have );
		sort( $sorted );
		if ( range( 1, count( $have ) ) !== $sorted ) {
			$say = implode( '、', array_map( static fn( string $name ): string => "「{$fields[ $name ]['label']}」{$have[ $name ]}", array_keys( $have ) ) );
			return '順序要剛好是 1 到 ' . count( $have ) . "、不重複，不然 YS CART 存檔時會重新編號。照這次的改法會是：{$say}。請把要對調的幾個在同一次一起改。";
		}
		return '';
	}

	/**
	 * 送出後那一欄的值（純函式）：這次有改就用新的，沒有就用讀到的。
	 *
	 * @param string                              $name    欄位名。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 * @return mixed
	 */
	private static function now( string $name, array $changes, array $fields ) {
		return array_key_exists( $name, $changes ) ? $changes[ $name ] : ( $fields[ $name ]['value'] ?? null );
	}
}
