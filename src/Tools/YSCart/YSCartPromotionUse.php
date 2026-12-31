<?php
/**
 * 這個類型用不到的欄位（1.6.0）：YS CART 存檔時會清掉或略過，也不會說；送核准前與送出前都先擋下
 *
 * 用不用得到，問得到 YS CART 自己的判斷就用它的（3.0.5.1、3.0.6 都有的）：
 * - 折扣：YSDiscountAdminPolicy::form_fields_in_use()（類型、贈送方式、適用範圍）。
 * - 購物金活動：YSCreditCampaignFields::BY_TYPE、PRIORITY_TRIGGERS、YSCreditRuleFields::EVENT_TYPES；加價購：YSAddonCampaignFields::BY_TRIGGER。
 * 沒有公開判斷可以問的列在 OWN：優惠券、會員等級、折扣規則列裡的格子、排程；YS CART 會存、但存了沒有作用的（買 X 送 Y 的免費件數）也列在這裡。tests/selftest-160-cards.php 的 G 拿 YS CART 的原始碼核對，YS CART 改了就會變紅。
 * 看不出現在是哪個類型（表單上沒有那一欄）就不擋，照舊由 YS CART 決定。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Admin\YSAdminUi;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionUse {

	/** 勾選框打開、關掉的值。 */
	private const ON  = '1';
	private const OFF = '0';

	/**
	 * 自己列的規則：種類 => [ [ 欄位（正則）, [ 決定的欄位 => 可以的值 ] ], … ]。右邊有一個成立就會存；
	 * 一個欄位對到好幾條時每一條都要成立，照順序說（外層先說）。
	 */
	private const OWN = [
		'coupon'         => [
			[ '/^(discount_value|max_discount)$/D', [ 'discount_type' => [ 'fixed', 'percent' ] ] ],
			[ '/^claim_code$/D', [ 'claim_method' => [ 'code' ] ] ],
			[ '/^(max_claims|claim_start|claim_end|valid_days)$/D', [ 'claim_method' => [ 'code', 'link' ], 'show_in_center' => [ self::ON ] ] ],
			[ '/^(valid_from|valid_to)$/D', [ 'schedule_ui_mode' => [ 'scheduled' ] ] ],
			[ '/^(valid_days|valid_until)$/D', [ 'schedule_ui_mode' => [ 'relative_days' ] ] ],
		],
		'discount'       => [
			[ '/^rules\[[^\]]+\]\[gift_/', [ 'type' => [ 'gift' ] ] ],
			[ '/^rules\[[^\]]+\]\[discount_/', [ 'type' => [ 'step_discount' ] ] ],
			[ '/^free_qty$/D', [ 'type' => [ 'gift' ] ] ], // 買 X 送 Y 也會存，但有規則時只看規則的送幾件。
			[ '/^simple_fixed_scope$/D', [ 'type' => [ 'simple' ] ] ],
			[ '/^simple_fixed_scope$/D', [ 'discount_method' => [ 'fixed' ] ] ],
			[ '/^(start_at|end_at)$/D', [ 'schedule_ui_mode' => [ 'scheduled', 'recurring' ] ] ],
			[ '/^schedule_day_(from|to)$/D', [ 'schedule_ui_mode' => [ 'recurring' ] ] ],
			[ '/^gift_(pick_qty|allow_repeat|unselected_policy)$/D', [ 'type' => [ 'gift' ] ] ],
			[ '/^gift_(pick_qty|allow_repeat|unselected_policy)$/D', [ 'gift_mode' => [ 'pick_one', 'specific' ] ] ],
			[ '/^apply_variant_ids\[\]$/D', [ 'type' => [ 'free_shipping' ] ] ],
			[ '/^apply_variant_ids\[\]$/D', [ 'apply_scope' => [ 'products', 'mixed' ] ] ],
		],
		'addon_campaign' => [
			[ '/^(start_at|end_at)$/D', [ 'schedule_ui_mode' => [ 'scheduled' ] ] ],
		],
		'credit'         => [
			[ '/^(campaign_type|multiplier|bonus_amount|min_order_amount|(applicable|excluded)_(products|categories)\[\])$/D', [ 'trigger' => [ 'paid' ] ] ],
			[ '/^first_purchase_min_order_amount$/D', [ 'trigger' => [ 'first_purchase' ] ] ],
			[ '/^(start_at|end_at)$/D', [ 'schedule_ui_mode' => [ 'scheduled' ] ] ],
		],
		'member_tier'    => [
			[ '/^upgrade_period_/D', [ 'upgrade_type' => [ 'period_total' ] ] ],
			[ '/^upgrade_period_months$/D', [ 'upgrade_period_type' => [ 'months' ] ] ],
			[ '/^upgrade_period_(start|end)$/D', [ 'upgrade_period_type' => [ 'fixed_dates' ] ] ],
			[ '/^duration_(months|unit)$/D', [ 'duration_type' => [ 'period' ] ] ],
			[ '/^duration_fixed_date$/D', [ 'duration_type' => [ 'fixed_date' ] ] ],
			[ '/^(renew|downgrade)_/D', [ 'duration_type' => [ 'period', 'fixed_date' ] ] ],
			[ '/^renew_(type|amount|order_count)$/D', [ 'renew_enabled' => [ self::ON ] ] ],
			[ '/^renew_amount$/D', [ 'renew_type' => [ 'amount' ] ] ],
			[ '/^renew_order_count$/D', [ 'renew_type' => [ 'orders' ] ] ],
			[ '/^downgrade_(target|tier_id)$/D', [ 'downgrade_enabled' => [ self::ON ] ] ],
			[ '/^downgrade_tier_id$/D', [ 'downgrade_target' => [ 'specific' ] ] ],
			[ '/^default_discount_percent$/D', [ 'enable_discount' => [ self::ON ] ] ],
			[ '/^birthday_credit$/D', [ 'enable_birthday' => [ self::ON ] ] ],
			[ '/^order_credit_percent$/D', [ 'enable_order_credit' => [ self::ON ] ] ],
		],
	];

	/** 折扣：form_fields_in_use() 沒有分到這麼細的，問過它之後再看。 */
	private const DISCOUNT_LATER = [
		[ '/^rules\[[^\]]+\]\[threshold_/', [ 'gift_mode' => [ 'tiered' ], 'type' => [ 'step_discount' ] ] ],
		[ '/^max_discount$/D', [ 'discount_method' => [ 'percent' ], 'type' => [ 'simple', 'step_discount' ] ] ],
		[ '/^max_discount$/D', [ 'simple_fixed_scope' => [ 'per_item' ], 'discount_method' => [ 'percent' ], 'type' => [ 'step_discount' ] ] ],
	];

	/** 決定的那一欄 => 為什麼不會存（光說「不會存」看不懂的）。 */
	private const WHY = [
		'simple_fixed_scope' => 'YS CART 會把折扣上限改成跟折扣值一樣（整筆本來就只折那個金額）',
	];

	/** 這個類型另外有一格的：欄位 => [ 決定的那一欄, 值, 為什麼, 要改的那一格（正則）, 還沒有那一格時的寫法 ]。 */
	private const INSTEAD = [
		'free_qty' => [ 'type', 'buy_x_get_y', '送幾件看規則裡的「送幾件」', '/^bxgy_rules\[[^\]]+\]\[gift_qty\]$/D', 'bxgy_rules[new1][gift_qty]' ],
	];

	/**
	 * 要改的欄位裡，有沒有改了也不會存的（純函式，除了問 YS CART 的判斷）。清空、給 0、跟原來一樣的不算。
	 *
	 * @param string                              $kind    種類。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param array<string, mixed>                $was     原來的值（expected；沒有的看 $fields）。
	 * @param array<string, array<string, mixed>> $fields  表單上的欄位說明。
	 * @param array<string, array<string, mixed>> $new     新增一列時的欄位說明。
	 */
	public static function error( string $kind, array $changes, array $was, array $fields, array $new ): ?\WP_Error {
		$old = self::reader( [], $was, $fields, $new );
		$now = self::reader( $changes, $was, $fields, $new );
		$bad = [];
		foreach ( $changes as $name => $value ) {
			$name = (string) $name;
			if ( self::is_blank( $value ) || YSCartForm::same_value( $value, $old( $name ) ) ) {
				continue;
			}
			$needs = self::missing( $kind, $name, $now, $fields );
			if ( null !== $needs ) {
				$other                    = self::instead( $name, $now, $fields );
				$key                      = (string) wp_json_encode( [ $needs, $other ] );
				$bad[ $key ]['needs']     = $needs;
				$bad[ $key ]['other']     = $other;
				$bad[ $key ]['labels'][]  = '「' . ( ( $fields[ $name ] ?? YSCartSettingsFields::find( $new, $name ) )['label'] ?? $name ) . '」';
			}
		}
		if ( [] === $bad ) {
			return null;
		}
		$out = array_map( static fn( array $one ): string => self::sentence( $one['needs'], $one['labels'], $one['other'], $fields, $old, $now ), $bad );
		return new \WP_Error( 'ys_mcp_yscart_field_unused', implode( '', $out ) . '這次沒有送出。' );
	}

	/**
	 * 一欄現在（或改完之後）的值怎麼找：這次要送的 → expected → 表單上的 → 新的一列預設的。
	 *
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param array<string, mixed>                $was     原來的值。
	 * @param array<string, array<string, mixed>> $fields  表單上的欄位說明。
	 * @param array<string, array<string, mixed>> $new     新增一列時的欄位說明。
	 * @return callable function( 欄位名 ): mixed；不知道回 null。
	 */
	public static function reader( array $changes, array $was, array $fields, array $new ): callable {
		return static fn( string $name ) => $changes[ $name ] ?? ( $was[ $name ] ?? ( ( $fields[ $name ] ?? YSCartSettingsFields::find( $new, $name ) )['value'] ?? null ) );
	}

	/**
	 * 這一欄還差什麼才會存；會存、或看不出來的回 null。
	 *
	 * @param string                              $kind   種類。
	 * @param string                              $name   欄位名。
	 * @param callable                            $now    reader()。
	 * @param array<string, array<string, mixed>> $fields 欄位說明（決定的那幾欄有哪些選項）。
	 * @return array{0: string, 1: string[]}|null [ 要改哪一欄, 可以改成的值 ]
	 */
	public static function missing( string $kind, string $name, callable $now, array $fields ): ?array {
		foreach ( self::needs( $kind, $name, $now, $fields ) as $any ) {
			$ok = array_filter(
				$any,
				static function ( array $values, string $field ) use ( $now, $fields ): bool {
					$have = self::flat( $fields[ $field ] ?? [], $now( $field ) );
					return null === $have || in_array( $have, $values, true ); // 不知道現在的值，就不說它不會存。
				},
				ARRAY_FILTER_USE_BOTH
			);
			if ( [] === $ok ) {
				return [ (string) array_key_first( $any ), reset( $any ) ];
			}
		}
		return null;
	}

	/**
	 * 折扣的適用範圍要選、卻沒有選的是什麼（純函式）；有選、不用選的回空字串。沒有選，YS CART 就算不到任何商品。
	 * 判斷跟 YS CART 一樣（YSDiscountEligibilityService::apply_scope_filter()）：指定商品、指定分類只選了品牌也不算；「指定商品與分類」只選品牌會照品牌算；紅配綠不看範圍。
	 *
	 * @param array<string, array<string, mixed>> $fields YSCartPromotionRow::fields()。
	 */
	public static function unpicked( array $fields ): string {
		$read  = self::reader( [], [], $fields, [] );
		$none  = static fn( string ...$names ): bool => [] === array_filter( array_map( static fn( string $name ): array => (array) $read( "apply_{$name}_ids[]" ), $names ) );
		$needs = [
			'products'   => [ YSAdminUi::pick( __( '商品|沒有選的', 'ys-mcp' ) ), [ 'product', 'variant' ] ],
			'categories' => [ YSAdminUi::pick( __( '分類|沒有選的', 'ys-mcp' ) ), [ 'category' ] ],
			'brands'     => [ YSAdminUi::pick( __( '品牌|沒有選的', 'ys-mcp' ) ), [ 'brand' ] ],
			'mixed'      => [ YSAdminUi::pick( __( '商品或分類|沒有選的', 'ys-mcp' ) ), [ 'product', 'variant', 'category', 'brand' ] ],
		][ YSCartForm::scalar( $read( 'apply_scope' ) ) ] ?? null;
		return null !== $needs && 'cross_category' !== $read( 'type' ) && $none( ...$needs[1] ) ? $needs[0] : '';
	}

	/**
	 * 這一欄要存進去的每一個條件（外層在前）。
	 *
	 * @param string                              $kind   種類。
	 * @param string                              $name   欄位名。
	 * @param callable                            $now    reader()。
	 * @param array<string, array<string, mixed>> $fields 欄位說明。
	 * @return array<int, array<string, string[]>> 每一條是 [ 決定的欄位 => 可以的值 ]。
	 */
	private static function needs( string $kind, string $name, callable $now, array $fields ): array {
		$credit = in_array( $kind, [ 'credit_campaign', 'credit_rule' ], true );
		$out    = self::matched( self::OWN[ $credit ? 'credit' : $kind ] ?? [], $name );
		if ( $credit ) {
			return array_merge( $out, self::credit( $name ) );
		}
		if ( 'addon_campaign' === $kind ) {
			$by = self::constant_of( '\YangSheep\Ecommerce\Services\Addon\YSAddonCampaignFields::BY_TRIGGER' );
			return array_merge( $out, self::listed_in( $by, $name, 'trigger_type' ) );
		}
		return 'discount' === $kind ? array_merge( $out, self::discount( $name, $now, $fields ), self::matched( self::DISCOUNT_LATER, $name ) ) : $out;
	}

	/**
	 * 對到的規則（純函式）。
	 *
	 * @param array<int, array{0: string, 1: array<string, string[]>}> $rules 規則。
	 * @param string                                                   $name  欄位名。
	 * @return array<int, array<string, string[]>>
	 */
	private static function matched( array $rules, string $name ): array {
		return array_column( array_filter( $rules, static fn( array $one ): bool => 1 === preg_match( $one[0], $name ) ), 1 );
	}

	/**
	 * YS CART「哪個選擇用到哪些欄位」的對照表裡，這一欄屬於哪幾個選擇（純函式）；不在表裡的不受限制。
	 *
	 * @param array<string, string[]> $by    選擇 => 欄位（不含 []）。
	 * @param string                  $name  欄位名。
	 * @param string                  $field 決定的那一欄。
	 * @return array<int, array<string, string[]>>
	 */
	private static function listed_in( array $by, string $name, string $field ): array {
		$base = self::base( $name );
		$ok   = array_keys( array_filter( $by, static fn( $names ): bool => in_array( $base, (array) $names, true ) ) );
		return [] === $ok ? [] : [ [ $field => array_map( 'strval', $ok ) ] ];
	}

	/**
	 * 購物金活動與事件規則。
	 *
	 * @param string $name 欄位名。
	 * @return array<int, array<string, string[]>>
	 */
	private static function credit( string $name ): array {
		$events = [
			'fixed_amount' => '\YangSheep\Ecommerce\Services\Credit\YSCreditRuleFields::EVENT_TYPES',
			'expire_days'  => '\YangSheep\Ecommerce\Services\Credit\YSCreditRuleFields::EVENT_TYPES',
			'priority'     => '\YangSheep\Ecommerce\Services\Credit\YSCreditCampaignFields::PRIORITY_TRIGGERS',
		];
		$when   = isset( $events[ $name ] ) ? self::constant_of( $events[ $name ] ) : [];
		return array_merge( [] === $when ? [] : [ [ 'trigger' => array_map( 'strval', $when ) ] ], self::listed_in( self::constant_of( '\YangSheep\Ecommerce\Services\Credit\YSCreditCampaignFields::BY_TYPE' ), $name, 'campaign_type' ) );
	}

	/**
	 * 折扣：問 YS CART 這個類型、贈送方式、適用範圍用不用得到。用不到時，先試只換適用範圍，再試贈送方式，最後才是類型。
	 *
	 * @param string                              $name   欄位名。
	 * @param callable                            $now    reader()。
	 * @param array<string, array<string, mixed>> $fields 欄位說明。
	 * @return array<int, array<string, string[]>>
	 */
	private static function discount( string $name, callable $now, array $fields ): array {
		$ask  = [ '\YangSheep\Ecommerce\Services\Discount\YSDiscountAdminPolicy', 'form_fields_in_use' ];
		$pick = [];
		foreach ( [ 'type' => null, 'gift_mode' => 'cheapest', 'apply_scope' => 'all' ] as $field => $default ) {
			$pick[ $field ] = self::flat( $fields[ $field ] ?? [], $now( $field ) ) ?? $default;
		}
		if ( null === $pick['type'] || ! is_callable( $ask ) ) {
			return [];
		}
		$base = self::base( $name );
		$used = static fn( array $try ): bool => (bool) ( $ask( $try['type'], $try['gift_mode'], $try['apply_scope'] )[ $base ] ?? true );
		if ( $used( $pick ) ) {
			return [];
		}
		$choices = static fn( string $field ): array => array_map( 'strval', array_keys( (array) ( $fields[ $field ]['names'] ?? [] ) ) );
		foreach ( [ 'apply_scope', 'gift_mode' ] as $field ) {
			$ok = array_values( array_filter( $choices( $field ), static fn( string $one ): bool => $used( [ $field => $one ] + $pick ) ) );
			if ( [] !== $ok ) {
				return [ [ $field => $ok ] ];
			}
		}
		$ok = array_filter( $choices( 'type' ), static fn( string $type ): bool => [] !== array_filter( array_merge( [ $pick['gift_mode'] ], $choices( 'gift_mode' ) ), static fn( string $mode ): bool => $used( [ 'type' => $type, 'gift_mode' => $mode ] + $pick ) ) );
		return [ [ 'type' => array_values( $ok ) ] ];
	}

	/**
	 * YS CART 的常數；這個版本沒有就回空陣列（不擋）。
	 *
	 * @param string $name 類別::常數。
	 * @return array<int|string, mixed>
	 */
	public static function constant_of( string $name ): array {
		return class_exists( explode( '::', $name )[0] ) && defined( $name ) ? (array) constant( $name ) : [];
	}

	/**
	 * 欄位名最前面那一段：rules[0][gift_qty] → rules，apply_product_ids[] → apply_product_ids（純函式）。
	 *
	 * @param string $name 欄位名。
	 */
	private static function base( string $name ): string {
		return explode( '[', $name )[0];
	}

	/**
	 * 決定的那一欄的值寫成文字（純函式）：勾選框是 1 或 0；不知道回 null。
	 *
	 * @param array<string, mixed> $m     欄位說明。
	 * @param mixed                $value 值。
	 */
	private static function flat( array $m, $value ): ?string {
		if ( null === $value || [] === $m ) {
			return null;
		}
		return 'checkbox' === ( $m['kind'] ?? '' ) ? ( YSCartPromotionText::is_on( $value ) ? self::ON : self::OFF ) : YSCartForm::scalar( $value );
	}

	/**
	 * 等於沒有給：空的、關的、0。
	 *
	 * @param mixed $value 值。
	 */
	public static function is_blank( $value ): bool {
		return in_array( $value, [ null, '', false, [] ], true ) || ( is_numeric( $value ) && 0.0 === (float) $value );
	}

	/**
	 * 這個類型不是換類型，是要改別的那一格：說為什麼、改哪一格；不是這種情形回空字串。
	 *
	 * @param string                              $name   欄位名。
	 * @param callable                            $now    reader()：改完的值。
	 * @param array<string, array<string, mixed>> $fields 欄位說明。
	 */
	private static function instead( string $name, callable $now, array $fields ): string {
		[ $field, $value, $why, $cell, $new ] = self::INSTEAD[ $name ] ?? [ '', '', '', '', '' ];
		if ( '' === $field || $value !== self::flat( $fields[ $field ] ?? [], $now( $field ) ) ) {
			return '';
		}
		return $why . '，要改請改 ' . implode( '、', preg_grep( $cell, array_map( 'strval', array_keys( $fields ) ) ) ?: [ $new ] ) . '。';
	}

	/**
	 * 一句話：哪個選擇用不到哪幾欄、要改哪一欄成什麼。
	 *
	 * @param array{0: string, 1: string[]}       $needs  [ 要改哪一欄, 可以改成的值 ]。
	 * @param string[]                            $labels 用不到的欄位（有括號）。
	 * @param string                              $other  instead() 的結果。
	 * @param array<string, array<string, mixed>> $fields 欄位說明。
	 * @param callable                            $old    reader()：原來的值。
	 * @param callable                            $now    reader()：改完的值。
	 */
	private static function sentence( array $needs, array $labels, string $other, array $fields, callable $old, callable $now ): string {
		[ $field, $ok ] = $needs;
		$m              = $fields[ $field ];
		$have           = (string) self::flat( $m, $now( $field ) );
		$moved          = $have !== self::flat( $m, $old( $field ) );
		$say            = static fn( string $value ): string => '「' . ( preg_replace( '/（[^（）]*）$/u', '', (string) ( $m['names'][ $value ] ?? $value ) ) ) . '」'; // 選項名稱後面括號裡的說明不用念。
		if ( 'checkbox' === ( $m['kind'] ?? '' ) ) {
			$when = $moved ? '改成關之後' : '沒有打開時';
			$to   = [ '打開（true）' ];
		} else {
			$when = $moved ? '改成' . $say( $have ) . '之後' : '是' . $say( $have ) . '時';
			$shown = array_intersect( array_map( 'strval', array_keys( (array) ( $m['names'] ?? [] ) ) ), $ok ); // 照表單上的順序，表單上沒有的選項不說。
			$to    = array_map( static fn( string $value ): string => $say( $value ) . "（{$value}）", array_values( [] !== $shown ? $shown : $ok ) );
		}
		if ( '' !== $other ) {
			return "「{$m['label']}」{$when}，" . implode( '、', $labels ) . "改了也沒有作用：{$other}";
		}
		$last = array_pop( $to );
		$how  = null === $last ? '這一欄就不要改。' : "要改它，請在同一次把「{$m['label']}」（{$field}）一起改成" . ( [] === $to ? '' : implode( '、', $to ) . '或' ) . $last . '；不是的話，這一欄就不要改。';
		return "「{$m['label']}」{$when}不會存" . implode( '、', $labels ) . ( isset( self::WHY[ $field ] ) ? '：' . self::WHY[ $field ] : '' ) . '。' . $how;
	}
}
