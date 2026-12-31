<?php
/**
 * 優惠的核准單（1.6.0）：用後台畫面上的名稱寫「第 2 條規則「滿 $1,000」的折扣值：$50 → $80」，不寫欄位代號
 *
 * 名稱、選項、哪一列從 YSCartFormMemo 拿（AI 用 yscart-admin-form-get 讀的時候記下來的）；值怎麼寫看 YSCartPromotionText。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionCard {

	/** 摘要最多幾個字（YSApprovalPreview 超過會切掉）。 */
	private const MAX_SUMMARY = 200;

	/** 摘要裡一項最多幾個字；超過只寫名稱，內容看下面的表。 */
	private const MAX_PART = 60;

	/** 改幾項以內才附上後台的欄位說明。 */
	private const MAX_HINTS = 3;

	/** 還沒選的下拉，不用寫。 */
	private const NOT_CHOSEN = '/^(請選|不帶|未選|沒有|無$|[-—－]+)/u';

	/**
	 * 修改的核准單。
	 *
	 * @param array<string, mixed>                $plan   YSCartRecordTools::plan_update() 的結果。
	 * @param string                              $head   這一筆叫什麼（折扣活動 #3「…」）。
	 * @param array<string, array<string, mixed>> $stored 資料表現在存的（YSCartPromotionRow::fields()）：表單上看不出手動套用與 0000-00-00。
	 * @return array{summary: string, rows: array<int, array<string, string>>, warnings: string[], notes: string[]}
	 */
	public static function update( array $plan, string $head, array $stored ): array {
		$kind = $plan['kind'];
		$memo = YSCartPromotionForm::shown( $kind, $plan['memo'] );

		$plan['changes'] = YSCartPromotionValues::plain( $kind, $plan['changes'], $plan['expected'], $memo );

		$old  = YSCartPromotionUse::reader( [], $plan['expected'], $memo['fields'], $memo['new'] );
		$now  = YSCartPromotionUse::reader( $plan['changes'], $plan['expected'], $memo['fields'], $memo['new'] );
		$out  = [];
		$rows = [];
		$hint = [];
		$same = [];
		$turn = YSCartPromotionRow::turns( $kind, $stored );
		$wake = array_diff_key( $turn, array_flip( YSCartPromotionRow::TIER_CREDIT ) ); // 存檔後可能開始生效的；會員等級的購物金設定是被清掉，跟生不生效沒有關係。
		$also = self::follows( $kind, $plan['changes'], $old, $now, $memo['fields'] );
		$none = YSCartPromotionSchedule::emptied( $plan['changes'], $old, $now, $memo['fields'] );
		if ( [] !== $none ) {
			$also[ YSCartPromotionSchedule::MODE ] = 'always';
		}
		foreach ( $plan['changes'] + $also as $name => $value ) {
			$name = (string) $name;
			if ( YSCartPromotionSchedule::HIDDEN === $name ) {
				$same[ $name ] = true; // 跟著排程模式算出來的，單上寫排程模式就好。
				continue;
			}
			$m = $memo['fields'][ $name ] ?? null;
			if ( null === $m ) {
				preg_match( YSCartPromotionMap::CELL, $name, $hit );
				$rows[ $hit[1] ][ $hit[2] ][ $hit[3] ] = $value;
				continue;
			}
			$text = YSCartPromotionText::change( $kind, $name, $m, $old( $name ), $value, $old, $now );
			if ( '' === $text ) {
				$same[ $name ] = true;
				continue;
			}
			if ( isset( $turn[ $name ] ) ) {
				$text = YSCartPromotionActive::say( $kind, $name, $turn[ $name ], $old ) . ' → ' . YSCartPromotionText::value( $kind, $name, $m, $value, $now ); // 表單上是空白，資料表是 0000-00-00。
			}
			$out[] = self::line( YSCartPromotionMap::rank( $kind, $name ), $m['label'], $text );
			if ( isset( $m['hint'] ) ) {
				$hint[] = $m['label'] . YSI18n::colon() . $m['hint'];
			}
		}
		foreach ( $rows as $base => $group ) {
			foreach ( $group as $index => $cells ) {
				$out[] = self::row( $kind, (string) $base, (string) $index, false, $cells, $now, $memo );
			}
		}
		[ $lost, $begun ] = self::switched( $kind, array_diff_key( $plan['changes'], $same ), $old, $now, $memo['fields'] ); // 給了、但跟現在一樣的，也算沒有要改。
		foreach ( [ __( '跟著不再用到的欄位', 'ys-mcp' ) => $lost, __( '跟著開始用到的欄位', 'ys-mcp' ) => $begun ] as $title => $all ) {
			if ( [] !== $all ) {
				$out[] = self::line( 5, $title, implode( "\n", $all ), true );
			}
		}
		$rest = array_diff_key( $turn, array_diff_key( $plan['changes'], $same ) ); // 這次給了結束時間的，上面照給的寫過了。
		if ( [] !== $rest ) {
			$out[] = self::line( 5, YSCartPromotionWhen::also(), YSCartPromotionWhen::turned( $kind, $rest, YSCartPromotionSchedule::saved( $now )[1] ), true );
		}
		$note = YSCartPromotionSchedule::notes( $kind, array_diff_key( $plan['changes'], $same ), $old, $now, $memo['fields'] );
		$on   = ! empty( $plan['row']['is_active'] );
		$then = [] === $wake ? [] : [ YSCartPromotionWhen::saved( $wake, $memo['fields'], $now, $on, (string) current_time( 'mysql' ) ) ];
		$seen = self::seen( $kind, $plan['changes'], $plan['expected'], $memo['fields'], array_merge( array_keys( $also ), $none, array_keys( $begun ), [] === $wake ? [] : YSCartPromotionWhen::USES, ...array_values( $note ) ) );
		if ( [] !== $turn ) {
			$seen[ YSApprovalPreview::STATE_KEY ]['turns'] = YSCartPromotionSeen::kept( $turn, $on ); // 執行前重讀資料表比（YSCartPromotionSeen::turned()）。
		}
		return [
			'summary'  => self::summary( $head, $out, __( '（值都和現在一樣）', 'ys-mcp' ) ),
			'rows'     => array_merge(
				[
					[
						'label' => __( '對象', 'ys-mcp' ),
						'value' => sprintf( $on ? /* translators: %s: 哪一筆 */ __( '%s（啟用中）', 'ys-mcp' ) : /* translators: %s: 哪一筆 */ __( '%s（停用中）', 'ys-mcp' ), $head ),
					],
				],
				self::sorted( $out )
			),
			'warnings' => array_merge( $then, $on ? [ __( '這筆目前是啟用中，改完立刻影響顧客結帳金額。', 'ys-mcp' ) ] : [] ),
			'notes'    => array_merge( array_keys( $note ), count( $out ) <= self::MAX_HINTS ? $hint : [] ),
		] + $seen;
	}

	/**
	 * 建立的核准單：給的欄位、同一列的合成一段、沒給的會存成什麼。
	 *
	 * @param string               $kind    種類。
	 * @param string               $label   種類的名稱（折扣活動）。
	 * @param array<string, mixed> $changes 要送出的欄位。
	 * @param array<string, mixed> $memo    空白表單的 YSCartFormMemo::recall()。
	 * @return array{summary: string, rows: array<int, array<string, string>>, warnings: string[], notes: string[]}
	 */
	public static function create( string $kind, string $label, array $changes, array $memo ): array {
		$memo    = YSCartPromotionForm::shown( $kind, $memo );
		$changes = YSCartPromotionValues::plain( $kind, $changes, [], $memo );

		$now  = YSCartPromotionUse::reader( $changes, [], $memo['fields'], $memo['new'] );
		$out  = [];
		$rows = [];
		foreach ( $changes as $name => $value ) {
			$name = (string) $name;
			if ( in_array( $name, [ 'is_active', YSCartPromotionSchedule::HIDDEN ], true ) ) {
				continue; // 一律先停用，寫在說明裡；跟著排程模式算出來的，單上寫排程模式就好。
			}
			if ( 1 === preg_match( YSCartPromotionMap::CELL, $name, $hit ) ) {
				$rows[ $hit[1] ][ $hit[2] ][ $hit[3] ] = $value;
				continue;
			}
			$m     = $memo['fields'][ $name ];
			$out[] = self::line( YSCartPromotionMap::rank( $kind, $name ), $m['label'], self::shown( YSCartPromotionText::value( $kind, $name, $m, $value, $now ) ) );
		}
		$used = [ 'is_active' => true ] + $changes;
		foreach ( $rows as $base => $group ) {
			foreach ( $group as $index => $cells ) {
				$own   = array_filter( $memo['fields'], static fn( string $name ): bool => 0 === strpos( $name, "{$base}[{$index}][" ), ARRAY_FILTER_USE_KEY ); // 空白表單上本來就有的第一列。
				$used += $own;
				$out[] = self::row( $kind, (string) $base, (string) $index, [] !== $own, $cells, $now, $memo );
			}
		}
		$rule = YSCartPromotionMap::rule( $kind );
		$rand = (array) ( $rule['random'] ?? [] );
		$rest = [];
		foreach ( array_diff_key( $memo['fields'], $used, array_flip( YSCartPromotionMap::UNSEEN ) ) as $name => $m ) {
			$text = in_array( $name, $rand, true ) ? __( '由後台自動產生，建立後才知道', 'ys-mcp' ) : self::preset( $kind, (string) $name, $m, $now, $memo['fields'] );
			if ( '' !== $text && ! ( 'checkbox' === $m['kind'] && ! YSCartPromotionText::is_on( $m['value'] ?? null ) ) ) {
				$rest[ $name ] = $m['label'] . YSI18n::colon() . $text;
			}
		}
		$name  = mb_substr( trim( YSCartForm::scalar( $changes[ $rule['name_field'] ] ?? '' ) ), 0, 40 );
		$lines = self::sorted( $out );
		if ( [] !== $rest ) {
			$lines[] = [
				'label' => __( '其他欄位（預先填好的，沒列的是空白或沒勾）', 'ys-mcp' ),
				'value' => implode( "\n", $rest ),
				'tone'  => 'normal',
			];
		}
		$head = '' !== $name
			? sprintf( /* translators: 1: 種類，例如折扣活動 2: 名稱 */ __( '新增%1$s「%2$s」', 'ys-mcp' ), $label, $name )
			: sprintf( /* translators: %s: 種類，例如折扣活動 */ __( '新增%s', 'ys-mcp' ), $label );
		return [
			'summary'  => self::summary( $head, $out, __( '（都用預先填好的值）', 'ys-mcp' ) ),
			'rows'     => $lines,
			'warnings' => [],
			'notes'    => array_merge( [ __( '建立後是停用的，確認內容後要另外啟用。', 'ys-mcp' ) ], array_keys( YSCartPromotionSchedule::notes( $kind, $changes, YSCartPromotionUse::reader( [], [], $memo['fields'], [] ), $now, $memo['fields'] ) ) ),
		] + self::seen( $kind, [], [], $memo['fields'], array_values( array_diff( array_keys( $rest ), $rand ) ) );
	}

	/**
	 * 核准單靠哪幾欄才成立，記在單子上（YSCartPromotionSeen）；沒有要記的是空的。
	 *
	 * @param string                              $kind     種類。
	 * @param array<string, mixed>                $changes  要送出的欄位。
	 * @param array<string, mixed>                $expected AI 給的現值。
	 * @param array<string, array<string, mixed>> $fields   欄位說明。
	 * @param string[]                            $shown    寫到、但沒有要改的欄位。
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private static function seen( string $kind, array $changes, array $expected, array $fields, array $shown ): array {
		$seen = YSCartPromotionSeen::of( $kind, $changes, $expected, $fields, $shown );
		return [] === $seen ? [] : [ YSApprovalPreview::STATE_KEY => [ 'seen' => $seen ] ];
	}

	/**
	 * 數字沒有改、但意思變了的（只改了折扣方式：$50 → 50%；只改了類型：$50 → 組合售價 $50；只改了單位：12 個月 → 12 天）：也要寫出來。
	 *
	 * @param string                              $kind    種類。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $old     原來的值。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 * @return array<string, mixed> 欄位名 => 值。
	 */
	private static function follows( string $kind, array $changes, callable $old, callable $now, array $fields ): array {
		$out = [];
		foreach ( array_keys( array_diff_key( $fields, $changes ) ) as $name ) {
			$name  = (string) $name;
			$value = (float) YSCartForm::scalar( is_array( $old( $name ) ) ? '' : $old( $name ) );
			if ( [] !== array_intersect( YSCartPromotionMap::depends( $kind, $name ), array_keys( $changes ) ) && 0.0 !== $value && null === YSCartPromotionUse::missing( $kind, $name, $now, $fields ) && null === YSCartPromotionUse::missing( $kind, $name, $old, $fields ) ) {
				$out[ $name ] = $old( $name );
			}
		}
		return $out;
	}

	/**
	 * 改了類型或開關，沒有要改的欄位跟著怎樣：原來用得到、改完用不到的（YS CART 存檔時會清掉或略過）；原來用不到、改完開始用到的。
	 * 空的、關著的不寫；一整列都不用了，只寫那一列的稱呼。
	 *
	 * @param string                              $kind    種類。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $old     原來的值。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 * @return array{0: array<string, string>, 1: array<string, string>} [ 不再用到, 開始用到 ]：欄位名（或列）=> 「名稱：值」。
	 */
	private static function switched( string $kind, array $changes, callable $old, callable $now, array $fields ): array {
		$out = [ [], [] ];
		foreach ( array_diff_key( $fields, $changes, array_flip( YSCartPromotionMap::UNSEEN ) ) as $name => $m ) {
			$name = (string) $name;
			$was  = null === YSCartPromotionUse::missing( $kind, $name, $old, $fields );
			if ( YSCartPromotionUse::is_blank( $old( $name ) ) || ( null === YSCartPromotionUse::missing( $kind, $name, $now, $fields ) ) === $was ) {
				continue;
			}
			$out[ $was ? 0 : 1 ][ $name ] = $m['label'] . YSI18n::colon() . self::shown( YSCartPromotionText::value( $kind, $name, $m, $old( $name ), $was ? $old : $now ) );
		}
		$whole = [];
		foreach ( YSCartPromotionForm::rows( $fields ) as $row => $cells ) {
			$used = array_filter( array_keys( $cells ), static fn( $name ): bool => null === YSCartPromotionUse::missing( $kind, (string) $name, $now, $fields ) );
			if ( [] === $used && [] !== array_intersect_key( $cells, $out[0] ) ) {
				[ $base, $index ] = explode( '[', rtrim( (string) $row, ']' ) );
				$whole[ $row ]    = YSCartPromotionForm::row_title( $base, (int) $index, YSCartPromotionForm::row_name( $base, array_column( $cells, 'value', 'cell' ), array_column( $cells, null, 'cell' ) ) );
				$out[0]           = array_diff_key( $out[0], $cells );
			}
		}
		return [ $whole + $out[0], $out[1] ];
	}

	/**
	 * 新的一列：給的每一格，加上沒給的那幾格會用的預設值（這個類型用不到的、空白的不寫）；空白表單上本來就有的那一列用那一列填好的值。
	 *
	 * @param string               $kind  種類。
	 * @param string               $base  列的前綴（rules）。
	 * @param string               $index 編號（new1）。
	 * @param bool                 $first 是不是空白表單上本來就有的那一列。
	 * @param array<string, mixed> $cells 給的值（[threshold_amount] => 3000）。
	 * @param callable             $now   改完的值。
	 * @param array<string, mixed> $memo  { fields, new }。
	 * @return array{rank: int, label: string, value: string, short: bool}
	 */
	private static function row( string $kind, string $base, string $index, bool $first, array $cells, callable $now, array $memo ): array {
		$all = [];
		foreach ( $memo['new'] as $m ) {
			if ( 1 === preg_match( YSCartPromotionMap::CELL, (string) $m['name'], $hit ) && $hit[1] === $base ) {
				$all[ $hit[3] ] = $m;
			}
		}
		$given = [];
		$rest  = [];
		$have  = [];
		foreach ( $all + array_fill_keys( array_keys( $cells ), [] ) as $cell => $m ) {
			$name          = "{$base}[{$index}]{$cell}";
			$m             = [] !== $m ? $m : ( $memo['fields'][ $name ] ?? [ 'label' => trim( $cell, '[]' ), 'kind' => 'text' ] );
			$m['value']    = $first ? $memo['fields'][ $name ]['value'] ?? null : $m['value'] ?? null;
			$have[ $cell ] = $now( $name );
			if ( array_key_exists( $cell, $cells ) ) {
				$text    = YSCartPromotionText::value( $kind, $name, $m, $cells[ $cell ], $now );
				$given[] = $m['label'] . YSI18n::colon() . self::shown( $text );
				continue;
			}
			$text = self::preset( $kind, $name, $m, $now, $memo['fields'] );
			if ( '' !== $text ) {
				$rest[] = $m['label'] . ' ' . $text;
			}
		}
		$title = YSCartPromotionForm::row_title( $base, $first ? (int) $index : null, YSCartPromotionForm::row_name( $base, $have, $all ) );
		return self::line( 0, $title, implode( "\n", array_merge( $given, [] === $rest ? [] : [ sprintf( /* translators: %s: 每一欄的名稱與值 */ __( '其他欄位用預設值：%s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $rest ) ) ] ) ), true );
	}

	/**
	 * 沒有給的欄位會存成什麼；空白的、還沒選的、後台鎖住的、這個類型用不到的回空字串。
	 *
	 * @param string                              $kind   種類。
	 * @param string                              $name   欄位名。
	 * @param array<string, mixed>                $m      欄位說明（value 是預先填好的值）。
	 * @param callable                            $now    改完的值。
	 * @param array<string, array<string, mixed>> $fields 欄位說明（決定的那幾欄）。
	 */
	private static function preset( string $kind, string $name, array $m, callable $now, array $fields ): string {
		if ( isset( $m['why'] ) || null !== YSCartPromotionUse::missing( $kind, $name, $now, $fields ) ) {
			return '';
		}
		$value = $m['value'] ?? null;
		$text  = YSCartPromotionText::value( $kind, $name, $m, $value, $now );
		return in_array( $value, [ '', null ], true ) && 1 === preg_match( self::NOT_CHOSEN, $text ) ? '' : $text;
	}

	/**
	 * 一項。
	 *
	 * @param int    $rank  排第幾。
	 * @param string $label 標題。
	 * @param string $value 內容。
	 * @param bool   $short 摘要裡只寫標題。
	 * @return array{rank: int, label: string, value: string, short: bool}
	 */
	private static function line( int $rank, string $label, string $value, bool $short = false ): array {
		return [
			'rank'  => $rank,
			'label' => $label,
			'value' => $value,
			'short' => $short,
		];
	}

	/**
	 * 照重要的先寫排好（同一級照給的順序），換成核准單的列。
	 *
	 * @param array<int, array{rank: int, label: string, value: string, short: bool}> $lines 每一項。
	 * @return array<int, array{label: string, value: string, tone: string}>
	 */
	private static function sorted( array $lines ): array {
		usort( $lines, static fn( array $a, array $b ): int => $a['rank'] <=> $b['rank'] );
		return array_map(
			static fn( array $one ): array => [
				'label' => $one['label'],
				'value' => $one['value'],
				'tone'  => 'warning',
			],
			$lines
		);
	}

	/**
	 * 摘要：一行，寫不下的用「等 N 項」。
	 *
	 * @param string                                                                  $head  開頭。
	 * @param array<int, array{rank: int, label: string, value: string, short: bool}> $lines 每一項。
	 * @param string                                                                  $none  一項都沒有時寫什麼。
	 */
	private static function summary( string $head, array $lines, string $none ): string {
		usort( $lines, static fn( array $a, array $b ): int => $a['rank'] <=> $b['rank'] );
		$tail = sprintf( /* translators: %d: 一共幾項 */ __( '，等 %d 項', 'ys-mcp' ), count( $lines ) );
		$text = $head . YSI18n::colon();
		foreach ( $lines as $i => $one ) {
			$part = str_replace( "\n", __( '；', 'ys-mcp' ), $one['label'] . ' ' . $one['value'] );
			$part = ( 0 === $i ? '' : __( '、', 'ys-mcp' ) ) . ( $one['short'] || mb_strlen( $part ) > self::MAX_PART ? $one['label'] : $part );
			if ( mb_strlen( $text . $part ) > self::MAX_SUMMARY - ( count( $lines ) - 1 === $i ? 0 : mb_strlen( $tail ) ) ) {
				return 0 === $i ? $text . sprintf( /* translators: %d: 一共幾項 */ __( '%d 項', 'ys-mcp' ), count( $lines ) ) : $text . $tail;
			}
			$text .= $part;
		}
		return [] === $lines ? $text . $none : $text;
	}

	/**
	 * 空的寫「（空白）」。
	 *
	 * @param string $text 文字。
	 */
	private static function shown( string $text ): string {
		return '' === trim( $text ) ? __( '（空白）', 'ys-mcp' ) : $text;
	}
}
