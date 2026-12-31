<?php
/**
 * 啟用、停用優惠的核准單寫什麼（1.6.0）：折多少、什麼時候開始、對誰、上限、適用哪些商品；一定會折很多的標高風險
 *
 * 值的寫法跟修改、建立的核准單是同一套（YSCartPromotionText、YSCartPromotionMap），這裡只決定寫哪幾欄、怎麼排。
 * 資料表的列先由 YSCartPromotionRow 換成表單的欄位；這個類型用不到的（YSCartPromotionUse）、沒有設的不寫。
 * 同一份欄位也交給 YSCartPromotionSame 記在核准單上，執行前拿來比。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionActive {

	/** 啟用之後什麼時候開始：馬上、還沒到時間、不會開始（YSCartPromotionWhen::never()）。 */
	public const NOW   = 'now';
	public const LATER = 'later';
	public const NEVER = 'never';

	/** 一次折這個金額以上就標高風險。 */
	private const BIG = 1000;

	/** 編號一次最多寫幾個，其他的只說一共幾個。 */
	private const MAX_IDS = 10;

	/** 加價購商品最多列幾個、一共最多幾個字；一次啟用很多筆時一筆要放進核准單的一格（YSApprovalPreview::MAX_VALUE）。 */
	private const MAX_ITEMS = 20;
	private const MAX_CHARS = 2000;

	/** 不是欄位的三段：每一條規則、生效時間、套用溫層。 */
	private const ROWS  = '*rows';
	private const TIME  = '*time';
	private const LAYER = '*layer';

	/** 指定範圍的清單：又設了品牌時，YS CART 要兩個都符合才適用。 */
	private const INSIDE = [ 'apply_product_ids[]', 'apply_variant_ids[]', 'apply_category_ids[]' ];
	private const BRAND  = 'apply_brand_ids[]';

	/** 折掉多少的欄位（賣多少、送多少的不算）。 */
	private const OFF = '/^(discount_value|default_discount_percent)$|^rules\[[^\]]+\]\[discount_value\]$|^nth_tiers\[[^\]]+\]\[value\]$/D';

	private const WHO   = [ 'tier_ids[]', 'first_purchase_only', 'birthday_months[]' ];
	private const SCOPE = [ 'product_ids[]', 'category_ids[]', 'exclude_product_ids[]', 'exclude_category_ids[]' ];

	/** 購物金活動與事件規則。 */
	private const CREDIT = [
		'trigger',
		'campaign_type',
		'multiplier',
		'bonus_amount',
		'fixed_amount',
		'入帳後有效天數' => [ [ 'expire_days' ], '照全站設定的購物金有效天數' ],
		'門檻'           => [ [ 'min_order_amount', 'first_purchase_min_order_amount' ], '沒有門檻' ],
		self::TIME,
		'對誰'           => [ [ 'member_tier_ids[]' ], '所有會員' ],
		'適用商品'       => [ [ 'applicable_products[]', 'applicable_categories[]', 'excluded_products[]' ], '全部商品' ],
		self::LAYER,
	];

	/** 種類 => 照順序寫什麼：一個欄位一列（列名用後台的名稱），或好幾欄合成一列（列名 => [ 欄位, 都沒有設時寫什麼 ]）。 */
	private const LINES = [
		'coupon'          => [
			'discount_type',
			'discount_value',
			'門檻'     => [ [ 'min_amount' ], '沒有門檻' ],
			self::TIME,
			'type',
			'對誰'     => [ self::WHO, '所有顧客' ],
			'領取方式' => [ [ 'claim_method', 'show_in_center', 'max_claims', 'claim_start', 'claim_end', 'valid_days' ], '' ],
			'上限'     => [ [ 'max_discount', 'max_uses', 'max_uses_per_user' ], '沒有設上限' ],
			'適用商品' => [ self::SCOPE, '全部商品' ],
			self::LAYER,
		],
		'discount'        => [
			'type',
			'gift_mode',
			'discount_value',
			'simple_fixed_scope',
			'set_target_qty',
			'free_qty',
			'gift_pick_qty',
			'is_cyclic',
			self::ROWS,
			'門檻'     => [ [ 'min_amount', 'min_qty' ], '沒有門檻' ],
			self::TIME,
			'對誰'     => [ self::WHO, '所有顧客' ],
			'上限'     => [ [ 'max_discount', 'max_per_order', 'max_uses', 'max_uses_per_customer', 'max_quantity_per_customer' ], '沒有設上限' ],
			'適用範圍' => [ [ 'apply_scope', 'apply_product_ids[]', 'apply_variant_ids[]', 'apply_category_ids[]', 'apply_brand_ids[]', 'exclude_product_ids[]', 'exclude_category_ids[]', 'exclude_brand_ids[]' ], '' ],
			self::LAYER,
			'payment_methods[]',
			'restrict_shipping_methods[]',
			'shipping_method_ids[]',
			'exclusive',
		],
		'addon_campaign'  => [
			'觸發條件'       => [ [ 'trigger_type', 'trigger_amount', 'trigger_qty', 'trigger_product_ids[]', 'trigger_category_ids[]' ], '' ],
			self::TIME,
			'對誰'           => [ self::WHO, '所有顧客' ],
			'每張訂單上限'   => [ [ 'max_per_order' ], '沒有設上限' ],
			self::LAYER,
			self::ROWS, // 商品可能很多，放最後。
		],
		'credit_campaign' => self::CREDIT,
		'credit_rule'     => self::CREDIT,
		'member_tier'     => [
			'level',
			'default_discount_percent',
			'birthday_credit',
			'order_credit_percent',
			self::TIME,
			'對誰'   => [ [ 'is_default', 'upgrade_type', 'upgrade_amount', 'upgrade_period_months', 'upgrade_period_start', 'upgrade_period_end', 'first_purchase_upgrade' ], '' ],
			'有效期' => [ [ 'duration_type', 'duration_months', 'duration_fixed_date', 'renew_type', 'renew_amount', 'renew_order_count', 'downgrade_target', 'downgrade_tier_id' ], '' ],
		],
	];

	/**
	 * 一筆優惠的明細與高風險。
	 *
	 * @param string                           $kind 種類。
	 * @param array<string, mixed>             $row  資料表的一列。
	 * @param bool                             $to   true＝啟用，false＝停用。
	 * @param array<int, array<string, mixed>> $rows 它的規則或加價購商品。
	 * @param string                           $now  現在的站台時間（Y-m-d H:i:s）。
	 * @return array{rows: array<int, array{label: string, value: string, tone?: string}>, danger: string[], starts: string, seen: array<string, mixed>, turns: array<string, mixed>}
	 */
	public static function lines( string $kind, array $row, bool $to, array $rows, string $now ): array {
		$all               = YSCartPromotionRow::fields( $kind, $row, $rows );
		$turns             = isset( YSCartRecordTools::KINDS[ $kind ]['bulk'] ) ? [] : YSCartPromotionRow::turns( $kind, $all ); // 購物金活動與規則、會員等級沒有批次啟用，是打開編輯頁存一次，這幾欄會跟著變。
		$fields            = array_diff_key( $all, $turns ); // 會跟著變的，不照原來的值說。
		$also              = [] === $turns ? '' : YSCartPromotionWhen::turned( $kind, $turns, '' );
		$own               = '' !== $also && 'member_tier' === $kind; // 清掉購物金設定跟什麼時候生效沒有關係，自己寫一列。
		$read              = YSCartPromotionUse::reader( [], [], $fields, [] );
		$list              = self::rows( $kind, $fields, $read );
		[ $time, $starts ] = YSCartPromotionWhen::lines( $fields, $to, $now );
		$time              = array_merge( $time, '' === $also || $own ? [] : [ YSCartPromotionWhen::also() . YSI18n::colon() . $also ] );
		$used              = (float) YSCartForm::scalar( $row['used_count'] ?? 0 );
		$out               = [];
		foreach ( self::LINES[ $kind ] ?? [] as $label => $one ) {
			if ( self::TIME === $one ) {
				$out[] = [ 'label' => __( '生效時間', 'ys-mcp' ), 'value' => implode( "\n", $time ) ];
				$out   = array_merge( $out, $own ? [ [ 'label' => YSCartPromotionWhen::also(), 'value' => $also ] ] : [] );
			} elseif ( self::LAYER === $one ) {
				$text = YSCartPromotionLayers::text( $fields[ YSCartPromotionLayers::FIELD ] ?? [] );
				$out  = array_merge( $out, '' === $text ? [] : [ [ 'label' => __( '套用溫層', 'ys-mcp' ), 'value' => $text ] ] );
			} elseif ( self::ROWS === $one ) {
				$out = array_merge( $out, 'addon_campaign' === $kind ? self::few( $list, $read ) : array_values( $list ) );
			} else {
				if ( '門檻' === $label && [] !== $list && 'gift' === $read( 'type' ) && 'tiered' === $read( 'gift_mode' ) ) {
					$one[1] = ''; // 階梯贈品的門檻寫在每一條規則裡，活動自己沒有再設就不用說沒有門檻。
				}
				if ( '適用範圍' === $label && 'cross_category' === $read( 'type' ) ) {
					$one[0] = preg_grep( '/^exclude_/', $one[0] ); // 紅配綠看每一組自己的分類與商品，不看適用範圍，只看排除哪些。
				}
				$line = self::line( $kind, is_string( $label ) ? $label : '', (array) $one, $fields, $read, $used );
				$none = '適用範圍' === $label ? YSCartPromotionUse::unpicked( $fields ) : '';
				if ( '' !== $none && [] !== $line ) {
					$line[0]['value'] .= "\n" . sprintf( /* translators: %s: 商品、分類或品牌 */ __( '沒有選%s，不會生效', 'ys-mcp' ), $none );
				}
				$out = array_merge( $out, $line );
			}
		}
		$titles = array_column( array_map( null, array_keys( $list ), array_column( $list, 'label' ) ), 1, 0 );
		$danger = $to ? self::danger( $kind, $fields, $read, $titles ) : [];
		return [
			'rows'   => array_merge( $out, array_map( static fn( string $text ): array => [ 'label' => __( '高風險', 'ys-mcp' ), 'value' => $text, 'tone' => 'danger' ], $danger ) ),
			'danger' => $danger,
			'starts' => $starts,
			'seen'   => YSCartPromotionSame::of( $all, self::titles( $kind, $fields ) ), // 記中文原文，執行前跟當下的比（1.8.0）。
			'turns'  => YSCartPromotionSeen::kept( $turns ),
		];
	}

	/**
	 * 每一條規則、每個加價購商品叫什麼：rules[0] => 第 1 條規則「滿 $500」。這個類型用不到的不算。
	 * 記在核准單上、執行前比對用的，一律是中文原文（1.8.0）。
	 *
	 * @param string                              $kind   種類。
	 * @param array<string, array<string, mixed>> $fields YSCartPromotionRow::fields()。
	 * @return array<string, string>
	 */
	public static function titles( string $kind, array $fields ): array {
		return array_map( static fn( array $one ): string => $one['label'], self::rows( $kind, $fields, YSCartPromotionUse::reader( [], [], $fields, [] ), true ) );
	}

	/**
	 * 加價購商品很多時只列前面幾個，其餘說有幾件、最低賣多少（純函式）：賣 $0 的排在後面也看得出來。
	 *
	 * @param array<string, array{label: string, value: string}> $list 每個商品一列：addon_items[0] => 那一列。
	 * @param callable                                           $read function( 欄位名 ): 值。
	 * @return array<int, array{label: string, value: string}>
	 */
	private static function few( array $list, callable $read ): array {
		$out  = [];
		$long = 0;
		foreach ( array_slice( $list, 0, self::MAX_ITEMS ) as $one ) {
			$long += mb_strlen( $one['label'] . $one['value'] );
			if ( [] !== $out && $long > self::MAX_CHARS ) {
				break;
			}
			$out[] = $one;
		}
		$rest = array_keys( array_slice( $list, count( $out ) ) );
		if ( [] === $rest ) {
			return $out;
		}
		$on    = array_filter( $rest, static fn( string $row ): bool => YSCartPromotionText::is_on( $read( "{$row}[is_active]" ) ?? '1' ) );
		$price = array_map( static fn( string $row ): float => (float) YSCartForm::scalar( $read( "{$row}[addon_price]" ) ?? 0 ), $on );
		$text  = [] === $price
			? sprintf( /* translators: %d: 幾件 */ __( '其餘 %d 件沒有列在這裡（都是關的），要看全部請開後台的加價購活動。', 'ys-mcp' ), count( $rest ) )
			: sprintf( /* translators: 1: 幾件 2: 金額 */ __( '其餘 %1$d 件沒有列在這裡（加價購價格最低 %2$s），要看全部請開後台的加價購活動。', 'ys-mcp' ), count( $rest ), YSCartPromotionText::money( min( $price ) ) );
		return array_merge( $out, [ [ 'label' => __( '其他加價購商品', 'ys-mcp' ), 'value' => $text ] ] );
	}

	/**
	 * 啟用後什麼時候影響結帳（純函式）：都一樣就一句，不一樣的各說是哪幾筆。
	 *
	 * @param array<int, string> $starts 編號 => NOW／LATER／NEVER。
	 * @return string[]
	 */
	public static function notes( array $starts ): array {
		$say = [
			self::NOW   => __( '啟用後立刻影響顧客結帳金額。', 'ys-mcp' ),
			self::LATER => __( '還沒到開始時間，到了會自動生效，不用再核准一次。', 'ys-mcp' ),
			self::NEVER => __( '啟用後顧客也用不到，原因寫在「生效時間」；要用的話請先改好再啟用。', 'ys-mcp' ),
		];
		$out = [];
		foreach ( $say as $when => $text ) {
			$ids = array_keys( $starts, $when, true );
			if ( [] !== $ids ) {
				$out[] = ( count( $ids ) === count( $starts ) ? '' : '#' . implode( __( '、', 'ys-mcp' ) . '#', $ids ) . YSI18n::colon() ) . $text;
			}
		}
		return $out;
	}

	/**
	 * 列數超過核准單放得下的：一筆優惠收成一列，內容一行一行寫在裡面，後面幾筆才不會整筆看不到（純函式）。
	 *
	 * @param array<int, array<int, array{label: string, value: string, tone?: string}>> $all 每一筆的列（第一列是它的名稱）。
	 * @return array<int, array{label: string, value: string, tone?: string}>
	 */
	public static function pack( array $all ): array {
		if ( count( array_merge( ...$all ) ) <= YSApprovalPreview::MAX_ROWS ) {
			return array_merge( ...$all );
		}
		$out = [];
		foreach ( $all as $rows ) {
			$head  = array_shift( $rows );
			$lines = array_map( static fn( array $one ): string => preg_replace( '/^　+/u', '', $one['label'] ) . YSI18n::colon() . str_replace( "\n", __( '；', 'ys-mcp' ), $one['value'] ), $rows ); // ltrim() 是一個位元組一個位元組拿，日文假名會被切壞。
			$out[] = [ 'value' => implode( "\n", array_merge( [ $head['value'] ], $lines ) ), 'tone' => in_array( 'danger', array_column( $rows, 'tone' ), true ) ? 'danger' : ( $head['tone'] ?? '' ) ] + $head;
		}
		return $out;
	}

	/**
	 * 一列：一個欄位，或好幾欄合起來。用不到的、沒有設的不寫；整列都沒有設就寫 $one[1]。
	 *
	 * @param string                              $kind   種類。
	 * @param string                              $label  列名；空字串＝用那一欄在後台的名稱。
	 * @param array<int, mixed>                   $one    [ 欄位 ] 或 [ 欄位清單, 都沒有設時寫什麼 ]。
	 * @param array<string, array<string, mixed>> $fields 欄位。
	 * @param callable                            $read   function( 欄位名 ): 值。
	 * @param float                               $used   已經用了幾次。
	 * @return array<int, array{label: string, value: string}> 0 或 1 列。
	 */
	private static function line( string $kind, string $label, array $one, array $fields, callable $read, float $used ): array {
		$names  = array_filter( (array) $one[0], static fn( string $name ): bool => isset( $fields[ $name ] ) && null === YSCartPromotionUse::missing( $kind, $name, $read, $fields ) );
		$out    = [];
		$inside = [];
		$shown  = YSCartPromotionTexts::of( $label );
		foreach ( $names as $name ) {
			$text = self::say( $kind, $name, $fields[ $name ], $read );
			if ( '' === $text || ( 'apply_scope' === $name && [] !== array_filter( $names, static fn( string $other ): bool => 1 === preg_match( '/^apply_.*\[\]$/D', $other ) && [] !== $read( $other ) ) ) ) {
				continue; // 沒有設的不寫；下面會寫是哪些商品，就不用先寫「指定商品」。
			}
			$title = $fields[ $name ]['label'];
			if ( 'checkbox' === $fields[ $name ]['kind'] ) {
				$text = '' === $label ? $text : $title;
			} elseif ( ! in_array( $shown, [ '', $title ], true ) ) {
				$text = $title . YSI18n::colon() . $text;
			}
			$out[] = 'max_uses' === $name && $used > 0 ? sprintf( /* translators: 1: 使用次數的上限 2: 已經用了幾次 */ __( '%1$s（已經用了 %2$s 次）', 'ys-mcp' ), $text, number_format( $used ) ) : $text;
			if ( in_array( $name, self::INSIDE, true ) ) {
				$inside[] = $title;
			} elseif ( self::BRAND === $name && [] !== $inside ) {
				$out[] = sprintf( /* translators: 1: 指定商品或指定分類 2: 指定品牌 */ __( '兩個都符合才適用：是%1$s，而且是%2$s', 'ys-mcp' ), implode( __( '或', 'ys-mcp' ), $inside ), $title );
			}
		}
		$text = [] !== $out ? implode( "\n", $out ) : ( [] !== $names ? YSCartPromotionTexts::of( (string) ( $one[1] ?? '' ) ) : '' );
		return '' === $text ? [] : [ [ 'label' => '' !== $label ? $shown : $fields[ reset( $names ) ]['label'], 'value' => $text ] ];
	}

	/**
	 * 每一條規則、每一階、每一組、每個加價購商品各一列。
	 *
	 * @param string                              $kind   種類。
	 * @param array<string, array<string, mixed>> $fields 欄位。
	 * @param callable                            $read   function( 欄位名 ): 值。
	 * @param bool                                $plain  1.8.0：true＝列名一律用中文原文（titles() 用）。
	 * @return array<string, array{label: string, value: string}> rules[0] => 那一列。
	 */
	private static function rows( string $kind, array $fields, callable $read, bool $plain = false ): array {
		$all = [];
		foreach ( $fields as $name => $m ) {
			if ( 1 === preg_match( YSCartPromotionMap::CELL, (string) $name, $hit ) && null === YSCartPromotionUse::missing( $kind, (string) $name, $read, $fields ) ) {
				$all[ $hit[1] ][ $hit[2] ][ $hit[3] ] = [ (string) $name, $m ];
			}
		}
		$out = [];
		foreach ( $all as $base => $rows ) {
			foreach ( $rows as $i => $cells ) {
				$lines = [];
				foreach ( $cells as $cell => [ $name, $m ] ) {
					$text = '[is_active]' !== $cell ? self::say( $kind, $name, $m, $read ) : ( YSCartPromotionText::is_on( $m['value'] ) ? '' : __( '關', 'ys-mcp' ) ); // 加價購商品有開是當然的，沒開才說。
					if ( '' !== $text ) {
						$lines[] = $m['label'] . YSI18n::colon() . $text;
					}
				}
				if ( [] !== $lines ) {
					$about                 = array_map( static fn( array $one ): array => $one[1], $cells );
					$name                  = YSCartPromotionForm::row_name( $base, array_map( static fn( array $m ) => $m['value'], $about ), $about, $plain );
					$out[ "{$base}[{$i}]" ] = [ 'label' => YSCartPromotionForm::row_title( $base, (int) $i, $name, $plain ), 'value' => implode( "\n", $lines ) ];
				}
			}
		}
		return $out;
	}

	/**
	 * 一欄的值；沒有設（空的、0、關）的回空字串。折多少、賣多少的 0 照寫：0 元加價購、折 0 元都要看得出來。
	 *
	 * @param string               $kind 種類。
	 * @param string               $name 欄位名。
	 * @param array<string, mixed> $m    欄位說明。
	 * @param callable             $read function( 欄位名 ): 值。
	 */
	public static function say( string $kind, string $name, array $m, callable $read ): string {
		$value = $m['value'];
		$zero  = 0 === YSCartPromotionMap::rank( $kind, $name ) && 'plain' !== YSCartPromotionMap::format( $kind, $name, $read );
		if ( '' === $value || ( ! $zero && YSCartPromotionUse::is_blank( $value ) ) ) {
			return '';
		}
		if ( YSCartPromotionRow::is_zero( $value ) ) {
			return __( '0000-00-00，YS CART 當成已經過期', 'ys-mcp' );
		}
		$total = is_array( $value ) ? count( $value ) : 0;
		$text  = YSCartPromotionText::value( $kind, $name, $m, $total > self::MAX_IDS ? array_slice( $value, 0, self::MAX_IDS ) : $value, $read );
		return $total > self::MAX_IDS ? sprintf( /* translators: 1: 前幾個 2: 一共幾個 */ __( '%1$s，一共 %2$d 個', 'ys-mcp' ), $text, $total ) : $text;
	}

	/**
	 * 一定會折很多、送很多的。整組賣多少（組合售價）、那一件賣多少（售價）不是折掉的金額，不算。
	 *
	 * @param string                              $kind   種類。
	 * @param array<string, array<string, mixed>> $fields 欄位。
	 * @param callable                            $read   function( 欄位名 ): 值。
	 * @param array<string, string>               $titles 每一列叫什麼：rules[0] => 第 1 條規則「滿 $500」。
	 * @return string[]
	 */
	private static function danger( string $kind, array $fields, callable $read, array $titles ): array {
		$out = [];
		foreach ( $fields as $name => $m ) {
			$name = (string) $name;
			$row  = 1 === preg_match( YSCartPromotionMap::CELL, $name, $hit ) ? "{$hit[1]}[{$hit[2]}]" : '';
			if ( 1 !== preg_match( self::OFF, $name ) || null !== YSCartPromotionUse::missing( $kind, $name, $read, $fields ) || ! is_numeric( $m['value'] ) ) {
				continue;
			}
			$how   = YSCartPromotionMap::format( $kind, $name, $read );
			$value = (float) $m['value'];
			$what  = $m['label'] . ' ' . YSCartPromotionText::value( $kind, $name, $m, $m['value'], $read );
			$what  = '' === $row ? $what : sprintf( /* translators: 1: 哪一列 2: 欄位名稱 */ __( '%1$s的%2$s', 'ys-mcp' ), $titles[ $row ] ?? '', $what );
			if ( 'percent' === $how && $value >= 100 ) {
				$out[] = sprintf( /* translators: %s: 折扣的名稱與數字 */ __( '%s：等於免費。', 'ys-mcp' ), $what );
			}
			if ( 'money' !== $how ) {
				continue;
			}
			$floor = '' === $row ? 'min_amount' : "{$row}[threshold_amount]";
			$least = isset( $fields[ $floor ] ) && null === YSCartPromotionUse::missing( $kind, $floor, $read, $fields ) ? (float) YSCartForm::scalar( $read( $floor ) ) : 0.0;
			if ( $value >= self::BIG ) {
				$out[] = sprintf( /* translators: 1: 折扣的名稱與數字 2: 金額 */ __( '%1$s，一次折 %2$s 以上。', 'ys-mcp' ), $what, YSCartPromotionText::money( self::BIG ) );
			}
			if ( $least > 0 && $value >= $least ) {
				$out[] = sprintf( /* translators: 1: 折扣的名稱與數字 2: 門檻的金額 */ __( '%1$s，大於等於門檻 %2$s：剛好達門檻的訂單幾乎不用付錢。', 'ys-mcp' ), $what, YSCartPromotionText::money( $least ) );
			}
		}
		$has = static fn( string $name ): bool => ! YSCartPromotionUse::is_blank( $read( $name ) );
		if ( 'credit_campaign' === $kind ) {
			$out[] = __( '購物金加碼活動會直接發放購物金（等同現金折抵），啟用期間每筆符合的訂單都會發。', 'ys-mcp' );
		} elseif ( 'credit_rule' === $kind ) {
			$out[] = 'register' === $read( 'trigger' ) ? __( '註冊送購物金：任何人註冊帳號就能領，容易被大量註冊套利。', 'ys-mcp' ) : __( '購物金事件規則會自動發放購物金（等同現金折抵）給每個符合條件的會員。', 'ys-mcp' );
		} elseif ( 'member_tier' === $kind ) {
			$out = array_merge(
				$out,
				$has( 'birthday_credit' ) || $has( 'order_credit_percent' ) ? [ __( '會員等級帶生日購物金或訂單購物金回饋：啟用後會自動發放購物金給這個等級的會員。', 'ys-mcp' ) ] : [],
				$has( 'is_default' ) && $has( 'default_discount_percent' ) ? [ __( '預設等級帶全站折扣：所有會員（含新註冊）都會打折。', 'ys-mcp' ) ] : []
			);
		}
		return $out;
	}
}
