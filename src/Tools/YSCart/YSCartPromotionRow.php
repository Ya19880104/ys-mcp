<?php
/**
 * 優惠存在資料表裡的樣子，換成跟後台編輯表單同名的欄位（1.6.0）：啟用、停用的核准單用
 *
 * 啟用時沒有開後台表單，手上只有資料表的一列。換成同樣的欄位名與說明，才能跟修改、建立的核准單共用同一套規則：
 * 值怎麼寫看 YSCartPromotionMap、YSCartPromotionText，這個類型用不用得到看 YSCartPromotionUse，一列叫什麼看 YSCartPromotionForm。
 * 欄位與選項的名稱照 YS CART 後台，tests/selftest-160-cards.php 的 M9 拿網站上真的表單核對。資料表沒有的欄位（舊版 YS CART）就不寫。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionRow {

	/** 會員等級的購物金設定：商店沒有開購物金時後台編輯頁沒有這兩格，存一次檔就會清掉。 */
	public const TIER_CREDIT = [ 'birthday_credit', 'order_credit_percent' ];

	/** 固定金額或百分比。 */
	private const METHODS = [ 'fixed' => '固定金額', 'percent' => '百分比' ];

	/** 開關欄位：開或關。 */
	private const SWITCHES = [ 'first_purchase_only', 'show_in_center', 'is_cyclic', 'exclusive', 'manual_apply', 'renew_enabled', 'downgrade_enabled', 'is_default', 'first_purchase_upgrade', '[is_active]' ];

	/** 購物金活動與事件規則：後台是同一張表單；第三個是資料表的欄位（跟表單不同名的才寫）。 */
	private const CREDIT = [
		'trigger'                         => [ '觸發條件', [ 'paid' => '訂單付款', 'register' => '會員註冊', 'first_purchase' => '第一次購物', 'birthday' => '生日', 'birthday_fill' => '第一次填寫生日' ], 'rule_type' ],
		'campaign_type'                   => [ '活動類型', [ 'multiplier' => '倍率加碼', 'bonus' => '固定加碼', 'fixed' => '額外定額加碼（舊類型）' ] ],
		'multiplier'                      => [ '倍率' ],
		'bonus_amount'                    => [ '固定加碼金額（$）' ],
		'fixed_amount'                    => [ '贈送金額' ],
		'expire_days'                     => [ '入帳後有效天數' ],
		'member_tier_ids[]'               => [ '限定會員等級' ],
		'applicable_products[]'           => [ '指定商品' ],
		'applicable_categories[]'         => [ '指定分類' ],
		'excluded_products[]'             => [ '排除商品' ],
	];

	/** 種類 => [ 表單欄位 => [ 後台的名稱, 選項, 資料表的欄位（跟表單不同名的才寫） ] ]。 */
	private const FIELDS = [
		'coupon'          => [
			'discount_type'          => [ '折扣類型', self::METHODS + [ 'free_shipping' => '免運' ] ],
			'discount_value'         => [ '折扣值' ],
			'min_amount'             => [ '最低消費金額' ],
			'max_discount'           => [ '折扣上限' ],
			'type'                   => [ '使用類型', [ 'single' => '單次使用', 'multi' => '多次使用' ] ],
			'max_uses'               => [ '總使用次數上限' ],
			'max_uses_per_user'      => [ '每人使用次數' ],
			'tier_ids[]'             => [ '限定會員等級' ],
			'first_purchase_only'    => [ '僅限初次消費' ],
			'show_in_center'         => [ '在領券中心公開顯示' ],
			'claim_method'           => [ '領取方式', [ 'direct' => '直接領取', 'code' => '輸碼領取', 'link' => '連結領取' ] ],
			'max_claims'             => [ '最大領取數' ],
			'claim_start'            => [ '領取開始' ],
			'claim_end'              => [ '領取結束' ],
			'valid_days'             => [ '領取後可用天數' ],
			'product_ids[]'          => [ '指定商品' ],
			'category_ids[]'         => [ '指定分類' ],
			'exclude_product_ids[]'  => [ '排除商品' ],
			'exclude_category_ids[]' => [ '排除分類' ],
			'valid_from'             => [ '開始時間' ],
			'valid_to'               => [ '結束時間' ],
			YSCartPromotionLayers::FIELD => [ '套用溫層', [], 'apply_layer_keys' ],
		],
		'discount'        => [
			'type'                        => [
				'折扣類型',
				[
					'simple'         => '基本折扣（無門檻，全站/分類）',
					'product_amount' => '商品滿額折（範圍內小計達門檻）',
					'product_qty'    => '商品滿件折（範圍內件數達門檻）',
					'bundle'         => '組合價（達 N 件套組合價，取最貴 N 件）',
					'nth_item'       => '第 N 件階梯折扣（第 1/2/3 件不同折扣）',
					'set'            => '任選組合價（依組合件數套用折扣）',
					'order_amount'   => '訂單滿額折（每張訂單小計達門檻）',
					'order_qty'      => '訂單滿件折（每張訂單件數達門檻）',
					'step_discount'  => '階梯折扣（多階門檻匹配最高階）',
					'cross_category' => '紅配綠（跨分類組合）',
					'buy_x_get_y'    => '買 X 送 Y（最低價免費）',
					'free_shipping'  => '免運（達門檻免除運費）',
					'gift'           => '贈品活動（金額／件數門檻）',
					'second_half'    => '第二件半價（建議改用第 N 件階梯折扣）',
				],
			],
			'discount_method'             => [ '折扣方式', self::METHODS ],
			'discount_value'              => [ '折扣值' ],
			'gift_mode'                   => [ '贈送方式', [ 'cheapest' => '最低價免費', 'pick_one' => '自選贈品', 'specific' => '指定贈品', 'tiered' => '階梯贈品' ] ],
			'free_qty'                    => [ '免費件數' ],
			'gift_pick_qty'               => [ '可選件數' ],
			'set_target_qty'              => [ '組合件數' ],
			'is_cyclic'                   => [ '循環觸發（每組獨立計算）' ],
			'min_amount'                  => [ '最低消費金額' ],
			'min_qty'                     => [ '最低數量' ],
			'max_discount'                => [ '折扣上限' ],
			'max_per_order'               => [ '每筆訂單最多套用' ],
			'max_uses'                    => [ '活動總使用上限' ],
			'max_uses_per_customer'       => [ '每位顧客累計可享用次數' ],
			'max_quantity_per_customer'   => [ '每位顧客累計優惠數量' ],
			'tier_ids[]'                  => [ '限定會員等級' ],
			'first_purchase_only'         => [ '僅限初次消費' ],
			'birthday_months[]'           => [ '生日月份限定', [ 1 => '1 月', 2 => '2 月', 3 => '3 月', 4 => '4 月', 5 => '5 月', 6 => '6 月', 7 => '7 月', 8 => '8 月', 9 => '9 月', 10 => '10 月', 11 => '11 月', 12 => '12 月' ] ],
			'payment_methods[]'           => [ '限定付款方式' ],
			'restrict_shipping_methods[]' => [ '限定物流方式' ],
			'shipping_method_ids[]'       => [ '指定免運物流' ],
			'apply_scope'                 => [ '適用範圍', [ 'all' => '全部商品', 'products' => '指定商品', 'categories' => '指定分類', 'brands' => '指定品牌', 'mixed' => '指定商品與分類' ] ],
			'apply_product_ids[]'         => [ '指定商品' ],
			'apply_variant_ids[]'         => [ '指定規格' ],
			'apply_category_ids[]'        => [ '指定分類' ],
			'apply_brand_ids[]'           => [ '指定品牌' ],
			'exclude_product_ids[]'       => [ '排除商品' ],
			'exclude_category_ids[]'      => [ '排除分類' ],
			'exclude_brand_ids[]'         => [ '排除品牌' ],
			'exclusive'                   => [ '排他規則' ],
			'priority'                    => [ '優先順序' ],
			'manual_apply'                => [ '手動套用' ],
			'start_at'                    => [ '開始時間' ],
			'end_at'                      => [ '結束時間' ],
			'day_of_week[]'               => [ '星期限定', [ '週日', '週一', '週二', '週三', '週四', '週五', '週六' ] ],
			'time_from'                   => [ '時段開始' ],
			'time_to'                     => [ '時段結束' ],
			YSCartPromotionLayers::FIELD => [ '套用溫層', [], 'apply_layer_keys' ],
		],
		'addon_campaign'  => [
			'trigger_type'           => [ '觸發條件', [ 'always' => '永遠顯示', 'amount' => '滿額觸發', 'qty' => '滿件觸發', 'product' => '指定商品觸發', 'category' => '指定分類觸發' ] ],
			'trigger_amount'         => [ '觸發金額' ],
			'trigger_qty'            => [ '觸發數量' ],
			'trigger_product_ids[]'  => [ '觸發商品' ],
			'trigger_category_ids[]' => [ '觸發分類' ],
			'tier_ids[]'             => [ '限定會員等級' ],
			'max_per_order'          => [ '每張訂單上限' ],
			'start_at'               => [ '開始時間' ],
			'end_at'                 => [ '結束時間' ],
			YSCartPromotionLayers::FIELD => [ '套用溫層', [], 'apply_layer_keys' ],
		],
		'credit_campaign' => self::CREDIT + [ 'min_order_amount' => [ '最低消費（$）' ], 'start_at' => [ '開始時間' ], 'end_at' => [ '結束時間' ], YSCartPromotionLayers::FIELD => [ '套用溫層', [], 'apply_layer_keys' ] ],
		'credit_rule'     => self::CREDIT + [ 'priority' => [ '優先順序' ], 'first_purchase_min_order_amount' => [ '最低消費', [], 'min_order_amount' ], 'start_at' => [ '開始時間', [], 'valid_from' ], 'end_at' => [ '結束時間', [], 'valid_to' ] ],
		'member_tier'     => [
			'level'                    => [ '等級' ],
			'is_default'               => [ '設為預設等級（新會員自動取得）' ],
			'first_purchase_upgrade'   => [ '初次消費即可升級（不需達累計門檻）' ],
			'upgrade_type'             => [ '升級計算方式', [ 'period_total' => '期間累計消費', 'all_time' => '歷史累計消費' ] ],
			'upgrade_amount'           => [ '升級門檻金額' ],
			'upgrade_period_type'      => [ '期間的計算方式', [ 'months' => '回溯月數', 'fixed_dates' => '指定起迄日期' ] ],
			'upgrade_period_months'    => [ '回溯期間' ],
			'upgrade_period_start'     => [ '起始日期' ],
			'upgrade_period_end'       => [ '結束日期' ],
			'duration_type'            => [ '有效期類型', [ 'permanent' => '永久', 'period' => '指定時長', 'fixed_date' => '指定到期日' ] ],
			'duration_months'          => [ '有效時間' ],
			'duration_unit'            => [ '有效時間的單位', [ 'days' => '天', 'months' => '月', 'years' => '年' ] ],
			'duration_fixed_date'      => [ '到期日' ],
			'renew_enabled'            => [ '啟用自動續約' ],
			'renew_type'               => [ '續約方式', [ 'amount' => '消費金額達標', 'orders' => '訂單數量達標' ] ],
			'renew_amount'             => [ '續約消費門檻' ],
			'renew_order_count'        => [ '續約訂單數量' ],
			'downgrade_enabled'        => [ '啟用到期自動降級' ],
			'downgrade_target'         => [ '到期後降到哪裡', [ 'lowest' => '降到最低等級', 'one_step' => '降一級', 'specific' => '指定等級' ] ],
			'downgrade_tier_id'        => [ '指定降到的等級' ],
			'default_discount_percent' => [ '全站折扣的百分比' ],
			'birthday_credit'          => [ '生日購物金的金額' ],
			'order_credit_percent'     => [ '訂單購物金回饋的百分比' ],
		],
	];

	/** 結束的時間：YS CART 把 0000-00-00 當成已經過期；開始的當成沒有設。 */
	private const ENDS = [ 'valid_to', 'end_at', 'claim_end' ];

	/** 資料表沒有同名欄位、要算出來的：欄位名 => [ 名稱, 選項 ]。 */
	private const MADE = [
		'simple_fixed_scope' => [ '套用方式', [ 'per_item' => '每件折', 'per_order' => '整筆訂單只折一次' ] ],
		'schedule_day_from'  => [ '每月起始日' ],
		'schedule_day_to'    => [ '每月結束日' ],
	];

	/** 一列一列的：前綴 => [ 格子 => [ 名稱, 選項 ] ]。 */
	private const CELLS = [
		'rules'        => [
			'[threshold_amount]' => [ '門檻金額' ],
			'[threshold_qty]'    => [ '門檻數量' ],
			'[discount_method]'  => [ '折扣方式', self::METHODS ],
			'[discount_value]'   => [ '折扣值' ],
			'[gift_product_id]'  => [ '贈品' ],
			'[gift_variant_id]'  => [ '贈品規格' ],
			'[gift_qty]'         => [ '贈品數量' ],
		],
		'bxgy_rules'   => [
			'[threshold_qty]' => [ '買幾件' ],
			'[gift_qty]'      => [ '送幾件' ],
		],
		'nth_tiers'    => [
			'[nth]'    => [ '第幾件' ],
			'[method]' => [ '折扣方式', [ 'none' => '原價（不折扣）', 'percent' => '百分比折扣', 'fixed' => '固定金額折扣', 'fixed_price' => '固定售價' ] ],
			'[value]'  => [ '數值' ],
		],
		'cross_groups' => [
			'[min_qty]'        => [ '最少件數' ],
			'[category_ids][]' => [ '分類條件' ],
			'[product_ids][]'  => [ '商品條件' ],
		],
		'addon_items'  => [
			'[product_id]'     => [ '商品' ],
			'[variant_id]'     => [ '規格' ],
			'[addon_price]'    => [ '加價購價格' ],
			'[original_price]' => [ '原價' ],
			'[max_qty]'        => [ '最大數量' ],
			'[is_active]'      => [ '啟用' ],
		],
	];

	/** 一列一列的另外存在哪張表：種類 => [ 資料表（不含前綴）, 那一筆的編號欄 ]。 */
	private const CHILDREN = [
		'discount'       => [ 'ys_ec_discount_rules', 'discount_id' ],
		'addon_campaign' => [ 'ys_ec_addon_items', 'campaign_id' ],
	];

	/** 代號要問 YS CART 才知道名稱的。 */
	private const REGISTRY = [
		'payment_methods[]'           => '\YangSheep\Ecommerce\Gateways\YSGatewayRegistry',
		'restrict_shipping_methods[]' => '\YangSheep\Ecommerce\Shipping\YSShippingRegistry',
		'shipping_method_ids[]'       => '\YangSheep\Ecommerce\Shipping\YSShippingRegistry',
	];

	/**
	 * 整列讀出來，加上它的規則或加價購商品（唯讀）。整列讀，才不用管這一版的 YS CART 有沒有某個欄位。
	 *
	 * @param string $kind  種類。
	 * @param string $table 資料表（不含前綴）。
	 * @param int    $id    ID。
	 * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>}|null [ 那一列, 規則或加價購商品 ]；讀不到回 null。
	 */
	public static function load( string $kind, string $table, int $id ): ?array {
		global $wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}{$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB -- 唯讀、表名是常數
		$rows = [];
		if ( is_array( $row ) && isset( self::CHILDREN[ $kind ] ) ) {
			[ $child, $by ] = self::CHILDREN[ $kind ];
			$rows           = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}{$child} WHERE {$by} = %d ORDER BY sort_order ASC, id ASC", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB -- 唯讀、表名與欄位是常數
		}
		return is_array( $row ) && is_array( $rows ) && '' === (string) $wpdb->last_error ? [ $row, $rows ] : null;
	}

	/**
	 * 換成表單的欄位：欄位名 => 說明（label、kind、names、value，跟 YSCartPromotionForm::parts() 的一樣）。
	 *
	 * @param string                           $kind 種類。
	 * @param array<string, mixed>             $row  資料表的一列。
	 * @param array<int, array<string, mixed>> $rows 它的規則或加價購商品。
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields( string $kind, array $row, array $rows ): array {
		$row = self::ready( $kind, $row );
		$out = [];
		foreach ( self::FIELDS[ $kind ] ?? [] as $name => $one ) {
			$column = $one[2] ?? self::column( $name );
			if ( array_key_exists( $column, $row ) ) {
				$out[ $name ] = self::field( $name, $one, $row[ $column ] );
			}
		}
		foreach ( array_filter( [ 'simple_fixed_scope' => self::scope( $kind, $row ) ] + self::month( $row ) ) as $name => $value ) {
			$out[ $name ] = self::field( $name, self::MADE[ $name ], $value );
		}
		foreach ( self::tables( $kind, $row, $rows ) as $base => $all ) {
			foreach ( $all as $i => $values ) {
				foreach ( self::CELLS[ $base ] as $cell => $one ) {
					$key = self::column( trim( str_replace( '][', '', $cell ), '[]' ) );
					if ( array_key_exists( $key, (array) $values ) ) {
						$out[ "{$base}[{$i}]{$cell}" ] = self::field( $cell, $one, $values[ $key ] );
					}
				}
			}
		}
		return self::named( $kind, $out );
	}

	/**
	 * 只要在後台存檔，沒有送也會跟著變的（純函式）：手動套用變成自動套用，0000-00-00 的結束時間變成沒有結束時間。平常的優惠是空的。
	 * 後台編輯頁沒有手動套用的開關，送出去一律是自動套用；0000-00-00 顯示成空白，存回去就是沒有設。
	 * 領取結束（claim_end）不算：YS CART 不收 0000-00-00，整張不給存。
	 * 會員等級：商店沒有開購物金時，生日購物金與訂單購物金回饋會清掉；本來就沒有設的不算。
	 *
	 * @param string                              $kind   種類。
	 * @param array<string, array<string, mixed>> $fields fields()。
	 * @return array<string, array<string, mixed>> 欄位名 => 說明。
	 */
	public static function turns( string $kind, array $fields ): array {
		if ( 'member_tier' === $kind ) {
			return self::credit_off() ? array_filter( array_intersect_key( $fields, array_flip( self::TIER_CREDIT ) ), static fn( array $m ): bool => ! YSCartPromotionUse::is_blank( $m['value'] ) ) : [];
		}
		return array_filter(
			array_intersect_key( $fields, array_flip( [ 'manual_apply', 'end_at', 'valid_to' ] ) ),
			static fn( array $m ): bool => 'checkbox' === $m['kind'] ? YSCartPromotionText::is_on( $m['value'] ) : self::is_zero( $m['value'] )
		);
	}

	/**
	 * 商店有沒有關掉購物金（跟 YS CART 會員等級編輯頁同一個判斷）；問不到當作有開。
	 */
	public static function credit_off(): bool {
		$ask = [ '\YangSheep\Ecommerce\YSEcommerce', 'get_instance' ];
		return is_callable( $ask ) && '1' !== $ask()->get_setting( 'credit_enabled', '0' );
	}

	/**
	 * 每天幾點（純函式）：22:00:00 → 22:00；秒不是 0 的照寫。
	 *
	 * @param string $time 時間。
	 */
	public static function clock( string $time ): string {
		return (string) preg_replace( '/^(\d\d:\d\d):00$/D', '$1', $time );
	}

	/**
	 * 只記了值的（核准單上的那一份），補回跟 fields() 一樣的說明；不認得的欄位不留。
	 *
	 * @param string               $kind   種類。
	 * @param array<string, mixed> $values 欄位名 => 值。
	 * @return array<string, array<string, mixed>>
	 */
	public static function known( string $kind, array $values ): array {
		$out = [];
		foreach ( $values as $name => $value ) {
			$name = (string) $name;
			$cell = 1 === preg_match( YSCartPromotionMap::CELL, $name, $hit ) ? $hit[3] : $name;
			$one  = self::FIELDS[ $kind ][ $name ] ?? self::MADE[ $name ] ?? self::CELLS[ $hit[1] ?? '' ][ $cell ] ?? null;
			if ( null !== $one ) {
				$out[ $name ] = [ 'value' => $value ] + self::field( $cell, $one, '' );
			}
		}
		return self::named( $kind, $out );
	}

	/**
	 * 一欄的說明（純函式）。
	 *
	 * @param string               $name  欄位名或格子。
	 * @param array<int, mixed>    $one   [ 名稱, 選項 ]。
	 * @param mixed                $value 資料表的值。
	 * @return array<string, mixed>
	 */
	private static function field( string $name, array $one, $value ): array {
		$many = '[]' === substr( $name, -2 );
		if ( $many ) {
			$list  = is_string( $value ) ? json_decode( $value, true ) : $value;
			$value = array_map( [ YSCartForm::class, 'scalar' ], array_values( array_filter( is_array( $list ) ? $list : ( '' === trim( YSCartForm::scalar( $value ?? '' ) ) ? [] : [ $value ] ), 'is_scalar' ) ) ); // 看不懂的原樣寫出來，不當成沒有設。
		} else {
			$value = YSCartForm::scalar( $value ?? '' );
			$value = self::is_zero( $value ) && ! in_array( $name, self::ENDS, true ) ? '' : $value;
		}
		return [
			'label' => YSCartPromotionTexts::of( $one[0] ),
			'kind'  => $many ? 'checkbox_group' : ( in_array( $name, self::SWITCHES, true ) ? 'checkbox' : ( [] === ( $one[1] ?? [] ) ? 'number' : 'select' ) ),
			'names' => array_map( [ YSCartPromotionTexts::class, 'of' ], $one[1] ?? [] ),
			'value' => $value,
			'input' => 1 === preg_match( '/_(at|from|to|start|end|date)$/D', $name ) ? 'datetime-local' : '',
		];
	}

	/**
	 * 資料庫的「沒有日期」（純函式）：0000-00-00，後面可能有幾點。
	 *
	 * @param mixed $value 值。
	 */
	public static function is_zero( $value ): bool {
		return is_string( $value ) && 0 === strpos( $value, '0000-00-00' );
	}

	/**
	 * 資料表的存法跟表單不一樣的，先換成表單的（純函式）。
	 *
	 * @param string               $kind 種類。
	 * @param array<string, mixed> $row  資料表的一列。
	 * @return array<string, mixed>
	 */
	private static function ready( string $kind, array $row ): array {
		if ( array_key_exists( 'apply_layer_keys', $row ) ) {
			$row['apply_layer_keys'] = YSCartPromotionLayers::keys( $row['apply_layer_keys'] );
		}
		if ( 'credit_campaign' === $kind ) {
			$row['rule_type'] = 'paid'; // 這張表都是訂單付款時發的。
		}
		if ( 'coupon' === $kind && 'single' === ( $row['type'] ?? '' ) ) {
			unset( $row['max_uses_per_user'] ); // 單次使用就是每人一次，不看這一欄。
		}
		if ( 'member_tier' === $kind && isset( $row['level'] ) ) {
			$row['level'] = 'Lv ' . YSCartForm::scalar( $row['level'] );
		}
		if ( 'discount' !== $kind ) {
			return $row;
		}
		if ( 'fixed_price' === ( $row['discount_method'] ?? '' ) ) {
			$row['discount_method'] = 'fixed'; // 組合價選「固定金額」存成 fixed_price。
		}
		foreach ( array_intersect_key( $row, [ 'time_from' => 1, 'time_to' => 1 ] ) as $name => $time ) {
			$row[ $name ] = self::clock( YSCartForm::scalar( $time ?? '' ) );
		}
		if ( array_key_exists( 'auto_apply', $row ) ) {
			// 送贈品的（自選、指定、階梯）不看這一欄，其他的 YS CART 只自動折 1 的。後台編輯頁沒有這一格，存檔一律變成 1。
			$gift                = 'gift' === ( $row['type'] ?? '' ) && in_array( $row['gift_mode'] ?? '', [ 'pick_one', 'specific', 'tiered' ], true );
			$row['manual_apply'] = $gift || 0 !== (int) $row['auto_apply'] ? '0' : '1';
		}
		if ( 1 === (int) ( $row['max_per_order'] ?? 0 ) && ! self::once_per_order( $row ) ) {
			unset( $row['max_per_order'] );
		}
		return $row;
	}

	/**
	 * 每筆訂單最多套用存的是 1：以前的 YS CART 預設就是 1、實際上不限，升級做完或店家自己設的才算數（跟折扣引擎同一個判斷）。
	 *
	 * @param array<string, mixed> $row 資料表的一列。
	 */
	private static function once_per_order( array $row ): bool {
		global $wpdb;
		$class = '\YangSheep\Ecommerce\Services\Discount\YSDiscountOrderLimitPolicy';
		if ( ! is_object( $wpdb ) || ! is_callable( [ $class, 'nullable' ] ) || ! is_callable( [ $class, 'migration_complete' ] ) || ! is_callable( [ $class, 'explicit_limit_intent' ] ) ) {
			return false;
		}
		return ! $class::nullable( (string) ( $row['type'] ?? '' ) ) || $class::migration_complete( $wpdb ) || true === $class::explicit_limit_intent( $wpdb, (int) ( $row['id'] ?? 0 ) );
	}

	/**
	 * 基本折扣的固定金額是每件折還是整筆只折一次（純函式）：YS CART 沒有另外存，上限等於折扣值就是整筆。不是這種折扣回 null。
	 *
	 * @param string               $kind 種類。
	 * @param array<string, mixed> $row  資料表的一列。
	 */
	private static function scope( string $kind, array $row ): ?string {
		if ( 'discount' !== $kind || 'simple' !== ( $row['type'] ?? '' ) || 'fixed' !== ( $row['discount_method'] ?? '' ) || ! array_key_exists( 'max_discount', $row ) ) {
			return null;
		}
		$value = (float) ( $row['discount_value'] ?? 0 );
		return $value > 0 && is_numeric( $row['max_discount'] ) && abs( (float) $row['max_discount'] - $value ) < 0.005 ? 'per_order' : 'per_item';
	}

	/**
	 * 每月循環的起訖日（純函式）；沒有循環、日子不對（YS CART 不管它）回空陣列。
	 *
	 * @param array<string, mixed> $row 資料表的一列。
	 * @return array<string, int>
	 */
	private static function month( array $row ): array {
		$meta = is_string( $row['schedule_meta'] ?? null ) ? json_decode( $row['schedule_meta'], true ) : null;
		$days = [ (int) ( $meta['day_from'] ?? 0 ), (int) ( $meta['day_to'] ?? 0 ) ];
		return 'monthly' === ( $meta['mode'] ?? '' ) && min( $days ) >= 1 && max( $days ) <= 31 ? [ 'schedule_day_from' => $days[0], 'schedule_day_to' => $days[1] ] : [];
	}

	/**
	 * 一列一列的（純函式）：前綴 => 每一列。買 X 送 Y 沒有另外的規則時，用活動自己的兩欄（以前的存法）。
	 *
	 * @param string                           $kind 種類。
	 * @param array<string, mixed>             $row  資料表的一列。
	 * @param array<int, array<string, mixed>> $rows 它的規則或加價購商品。
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private static function tables( string $kind, array $row, array $rows ): array {
		if ( 'discount' !== $kind ) {
			return 'addon_campaign' === $kind ? [ 'addon_items' => array_values( $rows ) ] : [];
		}
		$json = static fn( string $name ): array => array_values( array_filter( (array) json_decode( (string) ( $row[ $name ] ?? '' ), true ), 'is_array' ) );
		$buy  = 'buy_x_get_y' === ( $row['type'] ?? '' );
		if ( $buy && [] === $rows && isset( $row['buy_qty'], $row['free_qty'] ) ) {
			$rows = [ [ 'threshold_qty' => $row['buy_qty'], 'gift_qty' => $row['free_qty'] ] ];
		}
		return [ $buy ? 'bxgy_rules' : 'rules' => array_values( $rows ), 'nth_tiers' => $json( 'nth_tiers' ), 'cross_groups' => $json( 'cross_groups' ) ];
	}

	/**
	 * 補上要查才知道的名稱：付款與物流方式、溫層、紅配綠的分類與商品（這一組叫什麼要用）。
	 *
	 * @param string                              $kind   種類。
	 * @param array<string, array<string, mixed>> $fields 欄位。
	 * @return array<string, array<string, mixed>>
	 */
	private static function named( string $kind, array $fields ): array {
		foreach ( $fields as $name => $m ) {
			$name = (string) $name;
			if ( [] === $m['value'] || '' === $m['value'] ) {
				continue;
			}
			if ( YSCartPromotionLayers::FIELD === $name ) {
				$fields[ $name ]['names'] = YSCartPromotionLayers::names( (array) $m['value'] );
				continue;
			}
			$all = isset( self::REGISTRY[ $name ] ) && is_callable( [ self::REGISTRY[ $name ], 'get_all' ] ) ? (array) self::REGISTRY[ $name ]::get_all() : [];
			foreach ( array_intersect( array_map( 'strval', array_keys( $all ) ), (array) $m['value'] ) as $id ) {
				$fields[ $name ]['names'][ $id ] = is_callable( [ $all[ $id ], 'get_title' ] ) ? (string) $all[ $id ]->get_title() : $id;
			}
			if ( 0 === strpos( $name, 'cross_groups[' ) && is_array( $m['value'] ) ) {
				$fields[ $name ]['names'] = (array) YSCartIdNames::of( YSCartPromotionMap::format( $kind, $name, static fn() => null ), $m['value'] );
			}
		}
		return $fields;
	}

	/**
	 * 去掉後面的 []（純函式）。
	 *
	 * @param string $name 欄位名。
	 */
	private static function column( string $name ): string {
		return '[]' === substr( $name, -2 ) ? substr( $name, 0, -2 ) : $name;
	}
}
