<?php
/**
 * 啟用優惠的核准單，執行時內容還跟開單時一樣嗎（1.6.0）
 *
 * 啟用只送「哪幾筆要打開」。開單到執行之間有人在後台改了折扣值、規則、適用商品，照送就會啟用一個沒有人核准過的優惠。
 * 所以開單時把每一欄的值與每一列的稱呼記在核准單上（YSApprovalPreview::STATE_KEY 的 active，不顯示），執行前重讀資料表比一次：
 * 有一筆不一樣，整批都不啟用。標題、已經用了幾次不影響折多少，不比；這個類型用不到的欄位也不比（後台存檔時會順手清掉）。
 * 規則先照門檻排好再比（後台存檔時會自己重排）。停用不比。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionSame {

	/** 一筆最多說幾項、最多說幾筆；選的東西超過這個數量只說幾個。 */
	private const MAX = 5;

	/** YS CART 挑規則時照這幾格由高到低看，不管存的先後：階梯折扣與階梯贈品看門檻，買 X 送 Y 看買幾件，第 N 件看第幾件。 */
	private const ORDER = [
		'rules'      => [ '[threshold_amount]', '[threshold_qty]' ],
		'bxgy_rules' => [ '[threshold_qty]' ],
		'nth_tiers'  => [ '[nth]' ],
	];

	private const AGAIN = '這次沒有啟用任何一筆。要啟用請照現在的內容重新送核准。';

	/**
	 * 要記的（純函式）。
	 *
	 * @param array<string, array<string, mixed>> $fields YSCartPromotionRow::fields()。
	 * @param array<string, string>               $titles 每一列叫什麼（YSCartPromotionActive::titles()）。
	 * @return array{values: array<string, mixed>, titles: array<string, string>}
	 */
	public static function of( array $fields, array $titles ): array {
		return [
			'values' => array_map( static fn( array $m ) => $m['value'], $fields ),
			'titles' => $titles,
		];
	}

	/**
	 * 要啟用的每一筆，都跟核准單記的一樣嗎；都一樣、或不是經核准執行的（$state 是 null）回 null。
	 *
	 * @param string                   $kind  種類。
	 * @param int[]                    $ids   ID。
	 * @param array<mixed>|null        $state YSCartRowMarks::state()。
	 */
	public static function error( string $kind, array $ids, ?array $state ): ?\WP_Error {
		if ( null === $state ) {
			return null;
		}
		$def = YSCartRecordTools::KINDS[ $kind ];
		$out = [];
		foreach ( $ids as $id ) {
			$was = $state['active'][ $id ] ?? null;
			if ( ! is_array( $was ) || ! is_array( $was['values'] ?? null ) ) {
				return new \WP_Error( 'ys_mcp_yscart_content_changed', '這張核准單沒有記下優惠當時的內容，沒有辦法確認現在跟核准時一不一樣，所以沒有啟用。請重新送核准。' );
			}
			$full = YSCartPromotionRow::load( $kind, $def['table'], $id );
			if ( null === $full ) {
				return new \WP_Error( 'ys_mcp_yscart_uncertain', "讀{$def['label']} #{$id} 的內容時資料庫沒有正常回覆，沒有辦法確認跟核准單上一不一樣。這次沒有啟用任何一筆，請再試一次。" );
			}
			$text = self::changes( $kind, $was, YSCartPromotionRow::fields( $kind, ...$full ) );
			if ( '' !== $text ) {
				$out[] = "{$def['label']} #{$id}「" . YSCartForm::scalar( $full[0][ $def['title'] ] ?? '' ) . "」：{$text}。";
			}
		}
		$more = count( $out ) - self::MAX;
		return [] === $out ? null : new \WP_Error( 'ys_mcp_yscart_content_changed', '送核准之後，優惠在後台被改過，跟核准單上寫的不一樣了。' . implode( '', array_slice( $out, 0, self::MAX ) ) . ( $more > 0 ? "另外還有 {$more} 筆也改過。" : '' ) . self::AGAIN );
	}

	/**
	 * 一筆改了什麼，寫成一句話；都一樣回空字串。
	 *
	 * @param string                              $kind 種類。
	 * @param array<string, mixed>                $was  of() 的結果。
	 * @param array<string, array<string, mixed>> $now  現在的欄位。
	 */
	private static function changes( string $kind, array $was, array $now ): string {
		[ $old, $before ] = self::sorted( $kind, YSCartPromotionRow::known( $kind, $was['values'] ), array_map( 'strval', (array) ( $was['titles'] ?? [] ) ) );
		[ $now, $after ]  = self::sorted( $kind, $now, YSCartPromotionActive::titles( $kind, $now ) );
		$whole            = []; // 整組只說一句的：前綴 => 那一句。
		foreach ( array_unique( array_filter( array_map( [ self::class, 'base' ], self::differs( $kind, $old, $now ) ) ) ) as $base ) {
			$rows = array_map( static fn( array $all ): array => array_filter( $all, static fn( string $row ): bool => self::base( $row ) === $base, ARRAY_FILTER_USE_KEY ), [ $before, $after ] );
			if ( count( $rows[0] ) !== count( $rows[1] ) ) {
				$whole[ $base ] = self::counted( $base, ...$rows ); // 少了或多了一列，後面每一列都會跟著不一樣，說少了哪一列就好。
				continue;
			}
			$now = self::paired( $kind, $base, $old, $now );
			if ( ! in_array( $base, array_map( [ self::class, 'base' ], self::differs( $kind, $old, $now ) ), true ) ) {
				$whole[ $base ] = '這幾' . str_replace( '第 %d ', '', YSCartPromotionMap::ROWS[ $base ][0] ) . '的先後順序不一樣了';
			}
		}
		$sets = [ $old, $now ];
		$read = self::readers( $sets );
		$out  = [];
		foreach ( self::differs( $kind, $old, $now ) as $name ) {
			if ( isset( $whole[ self::base( $name ) ] ) ) {
				continue;
			}
			$row          = 1 === preg_match( YSCartPromotionMap::CELL, $name, $hit ) ? "{$hit[1]}[{$hit[2]}]" : '';
			$title        = '' === $row ? '' : ( $before[ $row ] ?? YSCartPromotionForm::row_title( $hit[1], (int) $hit[2], '' ) ) . '的';
			$out[ $name ] = $title . ( $old[ $name ] ?? $now[ $name ] )['label'] . ' ' . self::moved( $kind, $name, $sets, $read );
		}
		$out += $whole;
		$more = count( $out ) - self::MAX;
		return implode( '；', array_slice( $out, 0, self::MAX ) ) . ( $more > 0 ? "；另外還有 {$more} 項" : '' );
	}

	/**
	 * 哪幾欄不一樣。
	 *
	 * @param string                              $kind 種類。
	 * @param array<string, array<string, mixed>> $old  開單時的欄位。
	 * @param array<string, array<string, mixed>> $now  現在的欄位。
	 * @return string[]
	 */
	private static function differs( string $kind, array $old, array $now ): array {
		$sets = [ $old, $now ];
		$read = self::readers( $sets );
		return array_values( array_filter( array_map( 'strval', array_keys( $old + $now ) ), static fn( string $name ): bool => ! self::same( $kind, [ $name, $name ], $sets, $read ) ) );
	}

	/**
	 * 規則照 YS CART 挑的順序重新編號，稱呼跟著走；門檻一樣的先後不動（先後會影響套用哪一條）。
	 *
	 * @param string                              $kind   種類。
	 * @param array<string, array<string, mixed>> $fields 欄位。
	 * @param array<string, string>               $titles 每一列叫什麼。
	 * @return array{0: array<string, array<string, mixed>>, 1: array<string, string>}
	 */
	private static function sorted( string $kind, array $fields, array $titles ): array {
		[ $read ] = self::readers( [ $fields ] );
		$to       = [];
		foreach ( self::ORDER as $base => $cells ) {
			$rank = [];
			foreach ( array_keys( self::rows( $base, $fields ) ) as $row ) {
				$rank[ $row ] = array_map( static fn( string $cell ): float => null === YSCartPromotionUse::missing( $kind, $row . $cell, $read, $fields ) ? (float) YSCartForm::scalar( $fields[ $row . $cell ]['value'] ?? '' ) : 0.0, $cells );
			}
			uasort( $rank, static fn( array $a, array $b ): int => $b <=> $a );
			foreach ( array_keys( $rank ) as $n => $row ) {
				$to[ $row ] = "{$base}[{$n}]";
			}
		}
		return [ self::renamed( $fields, $to ), self::renamed( $titles, $to ) ];
	}

	/**
	 * 現在的每一列對到開單時的哪一列：一模一樣的先對上，剩下的照順序。這樣改了一條的門檻、位置跟著換，只會說那一條。
	 *
	 * @param string                              $kind 種類。
	 * @param string                              $base 列的前綴。
	 * @param array<string, array<string, mixed>> $old  開單時的欄位。
	 * @param array<string, array<string, mixed>> $now  現在的欄位。
	 * @return array<string, array<string, mixed>> 現在的欄位，列換成開單時的編號。
	 */
	private static function paired( string $kind, string $base, array $old, array $now ): array {
		$sets = [ $old, $now ];
		$read = self::readers( $sets );
		$left = self::rows( $base, $now );
		$free = [];
		$to   = [];
		foreach ( self::rows( $base, $old ) as $row => $cells ) {
			foreach ( $left as $mine => $any ) {
				foreach ( $cells + $any as $cell => $x ) {
					if ( ! self::same( $kind, [ $row . $cell, $mine . $cell ], $sets, $read ) ) {
						continue 2;
					}
				}
				$to[ $mine ] = $row;
				unset( $left[ $mine ] );
				continue 2;
			}
			$free[] = $row;
		}
		foreach ( array_keys( $left ) as $n => $mine ) {
			$to[ $mine ] = $free[ $n ] ?? "{$base}[+{$n}]";
		}
		return self::renamed( $now, $to );
	}

	/**
	 * 一種列有哪幾列、每一列有哪幾格（純函式）：rules[0] => [ '[threshold_amount]' => true, … ]。
	 *
	 * @param string               $base   列的前綴。
	 * @param array<string, mixed> $fields 欄位。
	 * @return array<string, array<string, bool>>
	 */
	private static function rows( string $base, array $fields ): array {
		$out = [];
		foreach ( array_keys( $fields ) as $name ) {
			if ( 1 === preg_match( YSCartPromotionMap::CELL, (string) $name, $hit ) && $base === $hit[1] ) {
				$out[ "{$base}[{$hit[2]}]" ][ $hit[3] ] = true;
			}
		}
		return $out;
	}

	/**
	 * 列換編號（純函式）。
	 *
	 * @param array<string, mixed>  $all 用 rules[0]… 開頭的名稱當鍵的。
	 * @param array<string, string> $to  rules[0] => rules[2]。
	 * @return array<string, mixed>
	 */
	private static function renamed( array $all, array $to ): array {
		$out = [];
		foreach ( $all as $name => $value ) {
			$row          = 1 === preg_match( '/^\w+\[[^\[\]]+\]/', (string) $name, $hit ) ? $hit[0] : '';
			$name         = isset( $to[ $row ] ) ? $to[ $row ] . substr( (string) $name, strlen( $row ) ) : (string) $name;
			$out[ $name ] = $value;
		}
		return $out;
	}

	/** 這一欄是哪一種列的（rules[0][discount_value] → rules）；不是列的回空字串。 */
	private static function base( string $name ): string {
		$base = (string) strstr( $name, '[', true );
		return isset( YSCartPromotionMap::ROWS[ $base ] ) ? $base : '';
	}

	/**
	 * 每一份欄位各自的 reader()。
	 *
	 * @param array<int, array<string, array<string, mixed>>> $sets 欄位。
	 * @return callable[]
	 */
	private static function readers( array $sets ): array {
		return array_map( static fn( array $fields ): callable => YSCartPromotionUse::reader( [], [], $fields, [] ), $sets );
	}

	/**
	 * 一欄還一樣嗎。用不到的不比：從用得到變成用不到（或反過來），一定是決定它的那一欄改了，那一欄會說。
	 * 值一樣、意思變了也算（50 元變成 50%）。
	 *
	 * @param string                                          $kind  種類。
	 * @param string[]                                        $names [ 開單時的欄位名, 現在的欄位名 ]。
	 * @param array<int, array<string, array<string, mixed>>> $sets  [ 開單時的欄位, 現在的欄位 ]。
	 * @param callable[]                                      $read  各自的 reader()。
	 */
	private static function same( string $kind, array $names, array $sets, array $read ): bool {
		foreach ( [ 0, 1 ] as $side ) {
			if ( null !== YSCartPromotionUse::missing( $kind, $names[ $side ], $read[ $side ], $sets[ $side ] ) ) {
				return true;
			}
		}
		[ $a, $b ] = [ $sets[0][ $names[0] ]['value'] ?? '', $sets[1][ $names[1] ]['value'] ?? '' ];
		if ( YSCartPromotionUse::is_blank( $a ) && YSCartPromotionUse::is_blank( $b ) ) {
			return true; // 沒有設，有的存 NULL、有的存 0。
		}
		return YSCartForm::same_value( $a, $b ) && YSCartPromotionMap::format( $kind, $names[0], $read[0] ) === YSCartPromotionMap::format( $kind, $names[1], $read[1] );
	}

	/**
	 * 從什麼變成什麼。
	 *
	 * @param string                                          $kind 種類。
	 * @param string                                          $name 欄位名。
	 * @param array<int, array<string, array<string, mixed>>> $sets [ 開單時的欄位, 現在的欄位 ]。
	 * @param callable[]                                      $read 各自的 reader()。
	 */
	private static function moved( string $kind, string $name, array $sets, array $read ): string {
		$many = array_map( static fn( array $fields ): int => count( (array) ( $fields[ $name ]['value'] ?? [] ) ), $sets );
		if ( max( $many ) > self::MAX ) {
			return "選的不一樣了（原本 {$many[0]} 個，現在 {$many[1]} 個）";
		}
		$say = static function ( int $side ) use ( $kind, $name, $sets, $read ): string {
			$m    = $sets[ $side ][ $name ] ?? null;
			$text = null === $m ? '' : YSCartPromotionActive::say( $kind, $name, $m, $read[ $side ] );
			return '' !== $text ? $text : ( 'checkbox' === ( $m['kind'] ?? '' ) ? '關' : '（沒有設）' );
		};
		return $say( 0 ) . ' → ' . $say( 1 );
	}

	/**
	 * 規則（或加價購商品）的數量變了：原本幾條、現在幾條，少了或多了哪一條（純函式）。
	 *
	 * @param string                $base 列的前綴。
	 * @param array<string, string> $was  開單時每一列叫什麼。
	 * @param array<string, string> $now  現在每一列叫什麼。
	 */
	private static function counted( string $base, array $was, array $now ): string {
		$unit = str_replace( '第 %d ', '%d ', YSCartPromotionMap::ROWS[ $base ][0] );
		$name = static fn( array $all ): array => array_filter( array_map( static fn( string $title ): string => (string) preg_replace( '/^[^「]*/u', '', $title ), $all ) ); // 第 1 條規則「滿 $500」→「滿 $500」。
		$list = static fn( string $verb, array $all ): string => [] === $all ? '' : $verb . implode( '、', array_slice( $all, 0, self::MAX ) ) . ( count( $all ) > self::MAX ? '等' : '' );
		$diff = array_filter( [ $list( '少了', array_diff( $name( $was ), $name( $now ) ) ), $list( '多了', array_diff( $name( $now ), $name( $was ) ) ) ] );
		return '原本有 ' . sprintf( $unit, count( $was ) ) . '，現在有 ' . sprintf( $unit, count( $now ) ) . ( [] === $diff ? '' : '（' . implode( '，', $diff ) . '）' );
	}
}
