<?php
/**
 * 優惠的表單總表（1.6.0）：六種優惠各有哪些欄位要補名稱、是金額還是編號、哪幾欄決定別的欄位用不用得到
 *
 * 寫法跟 YSCartSettingsMap 的區塊定義一樣（titles、allow、block），YSCartSettingsFields 才能用同一套讀；另外多幾項：
 * - formats：值怎麼寫（YSCartPromotionText::WORDS 的代碼：money 折多少、set_price 整組賣多少、unit_price 那一件賣多少、percent、times…），
 *   或編號的種類（YSCartIdNames）；要看別的欄位的寫成 [ '欄位:值' => 寫法, '' => 其他 ]，第一個符合的算，[method] 這種是同一列的那一格。
 *   寫在這裡的「別的欄位」變了，核准單會把這一欄也寫出來，開單後變了就不送（YSCartPromotionSeen）。
 * - opens：後台現在鎖住、改了類型就會打開的欄位。
 * - random：新增表單每次打開都不一樣的欄位（後台自動產生的優惠券代碼）。
 * 一列一列的欄位（rules[0][…]、rules[new1][…]）在 formats、cells 裡都寫成 rules[*][…]。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionMap {

	/** 區塊代碼的開頭（YSCartRecordTools::section()）。 */
	public const PREFIX = 'record_';

	/** 編輯表單有好幾列的：前綴 => [ 一列叫什麼, 新增一列叫什麼 ]。 */
	public const ROWS = [
		'rules'        => [ '第 %d 條規則', '新增一條規則' ],
		'bxgy_rules'   => [ '第 %d 階', '新增一階' ],
		'nth_tiers'    => [ '第 %d 階', '新增一階' ],
		'cross_groups' => [ '第 %d 組', '新增一組' ],
		'addon_items'  => [ '第 %d 個加價購商品', '新增一個加價購商品' ],
	];

	/**
	 * ROWS 換成目前畫面的語言（1.8.0，核准單用；ROWS 是記下來、比對用的中文原文）。
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function row_labels(): array {
		$step = [ /* translators: %d: 第幾階 */ __( '第 %d 階', 'ys-mcp' ), __( '新增一階', 'ys-mcp' ) ];
		return [
			'rules'        => [ /* translators: %d: 第幾條 */ __( '第 %d 條規則', 'ys-mcp' ), __( '新增一條規則', 'ys-mcp' ) ],
			'bxgy_rules'   => $step,
			'nth_tiers'    => $step,
			'cross_groups' => [ /* translators: %d: 第幾組 */ __( '第 %d 組', 'ys-mcp' ), __( '新增一組', 'ys-mcp' ) ],
			'addon_items'  => [ /* translators: %d: 第幾個 */ __( '第 %d 個加價購商品', 'ys-mcp' ), __( '新增一個加價購商品', 'ys-mcp' ) ],
		];
	}

	/** 一列裡的一格：[1] 前綴、[2] 編號、[3] 後面那一段。 */
	public const CELL = '/^(rules|bxgy_rules|nth_tiers|cross_groups|addon_items)\[([^\[\]]+)\]((?:\[[^\[\]]*\])+)$/D';

	/** 核准單照這個順序寫：折多少、送多少 → 其他金額 → 類型 → 條件 → 名稱、說明、顯示與排序。 */
	private const FIRST = '/^(discount_value|multiplier|bonus_amount|fixed_amount)$|\[(discount_value|addon_price|value)\]$/D';
	private const TYPES = '/^(type|discount_type|discount_method|gift_mode|trigger_type|campaign_type|trigger|upgrade_type)$/D';
	private const MINOR = '/^(title|code|campaign_name|name|description|benefits_note|show_|display_on|sort_order|priority|badge_color|icon_url|level)/';

	/** 店家在後台看不到的欄位：建立時照預設值，不用列在核准單上。 */
	public const UNSEEN = [ 'schedule_mode', 'icon_url' ];

	/** 沒有標題、或看不出是哪一格的（列裡的格子）。 */
	private const CELLS = [
		'rules[*][gift_product_id]'  => '贈品',
		'addon_items[*][product_id]' => '商品',
		'addon_items[*][variant_id]' => '規格',
	];

	/** 購物金活動與事件規則：後台是同一張表單。 */
	private const CREDIT = [
		'name_field' => 'campaign_name',
		'opens'      => [ 'multiplier', 'bonus_amount' ],
		'formats'    => [
			'multiplier'                      => 'times',
			'bonus_amount'                    => 'money',
			'min_order_amount'                => 'money',
			'fixed_amount'                    => 'money',
			'first_purchase_min_order_amount' => 'money',
			'expire_days'                     => 'days',
			'member_tier_ids[]'               => 'tier',
			'applicable_products[]'           => 'product',
			'excluded_products[]'             => 'product',
			'applicable_categories[]'         => 'category',
		],
	];

	/** 種類 => 定義。 */
	private const RULES = [
		'coupon'          => [
			'name_field' => 'code',
			'random'     => [ 'code' ],
			'formats'    => [
				'discount_value'         => [ 'discount_type:percent' => 'percent', '' => 'money' ],
				'min_amount'             => 'money',
				'max_discount'           => 'money',
				'valid_days'             => 'days',
				'product_ids[]'          => 'product',
				'exclude_product_ids[]'  => 'product',
				'category_ids[]'         => 'category',
				'exclude_category_ids[]' => 'category',
				'tier_ids[]'             => 'tier',
			],
		],
		'discount'        => [
			'name_field' => 'title',
			'titles'     => [ 'schedule_mode' => '每月循環的設定' ],
			'names'      => [ 'schedule_mode' => [ 'once' => '不循環', 'monthly' => '每月循環' ] ],
			'allow'      => [ '/^schedule_mode$/D', '/^rules\[[^\]]+\]\[gift_product_id\]$/D' ],
			'block'      => [ '/^rules\[\d+\]\[gift_product_id\]$/D' => '原有的規則不能換贈品。請新增一條規則（編號用 new1）帶 gift_product_id，或請店家到後台改。' ],
			'formats'    => [
				'discount_value'                  => [
					'type:second_half'             => 'percent',
					'discount_method:percent'      => 'percent',
					'type:bundle'                  => 'set_price', // 這三種的固定金額是整組賣多少（YSDiscountEngine 的 calc_bundle、calc_set、calc_cross_category）。
					'type:set'                     => 'set_price',
					'type:cross_category'          => 'set_price',
					'simple_fixed_scope:per_order' => 'money', // 每件折還是整筆只折一次：寫法一樣，但開單後變了就不能送。
					''                             => 'money',
				],
				'min_amount'                      => 'money',
				'max_discount'                    => 'money',
				'rules[*][threshold_amount]'      => 'money',
				'rules[*][discount_value]'        => [ '[discount_method]:percent' => 'percent', '' => 'money' ],
				'rules[*][gift_product_id]'       => 'product',
				'rules[*][gift_variant_id]'       => 'variant',
				'nth_tiers[*][value]'             => [ '[method]:percent' => 'percent', '[method]:none' => 'plain', '[method]:fixed_price' => 'unit_price', '' => 'money' ],
				'cross_groups[*][product_ids][]'  => 'product',
				'cross_groups[*][category_ids][]' => 'category',
				'apply_product_ids[]'             => 'product',
				'apply_variant_ids[]'             => 'variant',
				'exclude_product_ids[]'           => 'product',
				'apply_category_ids[]'            => 'category',
				'exclude_category_ids[]'          => 'category',
				'apply_brand_ids[]'               => 'brand',
				'exclude_brand_ids[]'             => 'brand',
				'tier_ids[]'                      => 'tier',
				'schedule_day_from'               => 'day',
				'schedule_day_to'                 => 'day',
			],
		],
		'addon_campaign'  => [
			'name_field' => 'title',
			'allow'      => [ '/^addon_items\[[A-Za-z0-9_-]+\]\[is_active\]$/D' ],
			'formats'    => [
				'trigger_amount'                 => 'money',
				'trigger_product_ids[]'          => 'product',
				'trigger_category_ids[]'         => 'category',
				'tier_ids[]'                     => 'tier',
				'addon_items[*][product_id]'     => 'product',
				'addon_items[*][variant_id]'     => 'variant',
				'addon_items[*][addon_price]'    => 'money',
				'addon_items[*][original_price]' => 'money',
			],
		],
		'credit_campaign' => self::CREDIT,
		'credit_rule'     => self::CREDIT,
		'member_tier'     => [
			'name_field' => 'name',
			'titles'     => [
				'upgrade_period_type'      => '期間的計算方式',
				'duration_unit'            => '有效時間的單位',
				'downgrade_target'         => '到期後降到哪裡',
				'downgrade_tier_id'        => '指定降到的等級',
				'default_discount_percent' => '全站折扣的百分比',
				'birthday_credit'          => '生日購物金的金額',
				'order_credit_percent'     => '訂單購物金回饋的百分比',
				'benefits_note'            => '權益說明',
				'icon_url'                 => '等級圖片',
			],
			'allow'      => [ '/^icon_url$/D' ],
			'opens'      => [ 'downgrade_tier_id' ],
			'formats'    => [
				'upgrade_amount'           => 'money',
				'upgrade_period_months'    => 'months',
				'duration_months'          => [ 'duration_unit:days' => 'days', 'duration_unit:years' => 'years', '' => 'months' ],
				'renew_amount'             => 'money',
				'birthday_credit'          => 'money',
				'default_discount_percent' => 'percent',
				'order_credit_percent'     => 'percent',
				'downgrade_tier_id'        => 'tier',
			],
		],
	];

	/**
	 * 是不是六種優惠之一。
	 *
	 * @param string $kind 種類（YSCartRecordTools::KINDS）。
	 */
	public static function has( string $kind ): bool {
		return isset( self::RULES[ $kind ] );
	}

	/**
	 * 一種優惠的定義；不是優惠回空陣列。keep：讀表單時每一欄都記現在的值（YSCartFormMemo），核准單要寫得出跟著變的欄位。
	 *
	 * @param string $kind 種類。
	 * @return array<string, mixed>
	 */
	public static function rule( string $kind ): array {
		return self::has( $kind ) ? self::RULES[ $kind ] + [ 'keep' => '/./' ] : [];
	}

	/**
	 * 列裡的格子叫什麼（表單上沒有寫的）；沒有另外定的回空字串。
	 *
	 * @param string $name 欄位名。
	 */
	public static function cell_title( string $name ): string {
		return self::CELLS[ self::shape( $name ) ] ?? '';
	}

	/**
	 * 一個值要怎麼寫：YSCartPromotionText::WORDS 的代碼或編號的種類；一般的回空字串。
	 *
	 * @param string   $kind 種類。
	 * @param string   $name 欄位名。
	 * @param callable $now  function( 欄位名 ): 那一欄的值。
	 */
	public static function format( string $kind, string $name, callable $now ): string {
		$how = self::rule( $kind )['formats'][ self::shape( $name ) ] ?? '';
		foreach ( is_array( $how ) ? $how : [] as $when => $one ) {
			[ $field, $value ] = array_pad( explode( ':', (string) $when ), 2, '' );
			if ( '' === $when || YSCartForm::scalar( $now( self::beside( $name, $field ) ) ) === $value ) {
				return $one;
			}
		}
		return is_array( $how ) ? '' : $how;
	}

	/**
	 * 這一欄的數字是什麼意思（元還是 %、折多少還是賣多少、幾個月還是幾天），要看哪幾欄。
	 *
	 * @param string $kind 種類。
	 * @param string $name 欄位名。
	 * @return string[] 欄位名。
	 */
	public static function depends( string $kind, string $name ): array {
		$out = [];
		foreach ( array_filter( array_keys( (array) ( self::rule( $kind )['formats'][ self::shape( $name ) ] ?? [] ) ), 'is_string' ) as $when ) {
			$out[] = '' === $when ? '' : self::beside( $name, explode( ':', $when )[0] );
		}
		return array_values( array_unique( array_filter( $out ) ) );
	}

	/**
	 * 這一欄在核准單上排第幾（數字小的先寫）。
	 *
	 * @param string $kind 種類。
	 * @param string $name 欄位名。
	 */
	public static function rank( string $kind, string $name ): int {
		if ( 1 === preg_match( self::FIRST, $name ) ) {
			return 0;
		}
		$how = self::rule( $kind )['formats'][ self::shape( $name ) ] ?? '';
		if ( is_array( $how ) || in_array( $how, [ 'money', 'percent', 'times' ], true ) ) {
			return 1;
		}
		return 1 === preg_match( self::TYPES, $name ) ? 2 : ( 1 === preg_match( self::MINOR, $name ) ? 4 : 3 );
	}

	/**
	 * 欄位名去掉第幾列：rules[0][discount_value] → rules[*][discount_value]。
	 *
	 * @param string $name 欄位名。
	 */
	private static function shape( string $name ): string {
		return 1 === preg_match( self::CELL, $name, $hit ) ? $hit[1] . '[*]' . $hit[3] : $name;
	}

	/**
	 * formats 裡寫的那一欄，是這一列的哪一格。
	 *
	 * @param string $name  正在看的欄位。
	 * @param string $field formats 寫的欄位；[method] 這種是同一列的。
	 */
	private static function beside( string $name, string $field ): string {
		return '' !== $field && '[' === $field[0] && 1 === preg_match( self::CELL, $name, $hit ) ? "{$hit[1]}[{$hit[2]}]{$field}" : $field;
	}
}
