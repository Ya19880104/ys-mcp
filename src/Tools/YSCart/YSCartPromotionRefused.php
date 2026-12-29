<?php
/**
 * YS CART 一定會拒絕的幾種（1.6.0）：每一格單看都對，湊在一起存不進去；開單之前就說要怎麼給
 *
 * - 優惠券折固定金額、這個網站的幣別不收小數（3.0.6 起：小數位數多於 YSPriceHelper::input_decimals() 就拒絕；3.0.5.1 照收，不擋）。
 * - 基本折扣選「每件折」，折扣上限又跟折扣值一樣（YSDiscountAdminPolicy::apply_simple_fixed_scope()）。
 * - 紅配綠有選分類或商品的少於兩組（YSDiscountAdminPolicy::normalize()）。
 * - 折扣的適用範圍選了指定的，卻一個都沒選（YSDiscountAdmin::handle_save()；品牌在 YSDiscountAdminPolicy::normalize()）：原本就這樣、這次只改別的也存不進去。
 * - 購物金事件規則的有效天數空白或超過 365000（YSCreditRuleFields::prepare()）。
 * - 購物金活動換了類型，沒有一起給新類型的那一格：後台原本鎖著、不會送出（YSCreditCampaignFields::prepare()）；倍率空白或 0。
 * 後五種 3.0.5.1、3.0.6 一樣（指定規格 3.0.6 才有）。tests/selftest-160-cards.php 的 G6、G7、M18 拿網站上那一版核對；看不出來的（那個版本沒有那一欄、問不到幣別）不擋。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionRefused {

	/** YS CART 檢查優惠券固定金額小數的那一段（3.0.6 起才有）。 */
	private const CENTS_CHECK = [ '\YangSheep\Ecommerce\Admin\YSCouponAdmin', 'fixed_discount_decimal_places' ];

	/** 紅配綠一組裡的條件：分類、商品，選其中一種就算一組。 */
	private const GROUP = '/^cross_groups\[([^\[\]]+)\]\[(?:category_ids|product_ids)\]\[\]$/D';

	/** 適用範圍 => 至少要有一格選了東西。 */
	private const SCOPES = [
		'products'   => [ 'apply_product_ids[]' ],
		'categories' => [ 'apply_category_ids[]' ],
		'brands'     => [ 'apply_brand_ids[]' ],
		'mixed'      => [ 'apply_product_ids[]', 'apply_category_ids[]', 'apply_brand_ids[]' ],
	];

	/** 只選指定規格算不算有選（3.0.6 起的免運活動）。 */
	private const VARIANTS = [ '\YangSheep\Ecommerce\Services\Discount\YSDiscountAdminPolicy', 'variant_scope_in_use' ];

	/** YS CART 購物金活動每種類型用哪一格、事件規則有哪幾種。 */
	private const CREDIT_TYPES  = '\YangSheep\Ecommerce\Services\Credit\YSCreditCampaignFields::BY_TYPE';
	private const CREDIT_EVENTS = '\YangSheep\Ecommerce\Services\Credit\YSCreditRuleFields::EVENT_TYPES';

	/** 紅配綠至少幾組。 */
	private const GROUPS = 2;

	/**
	 * 會被拒絕就回那一項；不會、或看不出來回 null。
	 *
	 * @param string                              $kind    種類。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $old     原來的值（YSCartPromotionUse::reader()）。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  表單上的欄位說明。
	 * @param bool                                $create  是不是建立。
	 */
	public static function error( string $kind, array $changes, callable $old, callable $now, array $fields, bool $create = false ): ?\WP_Error {
		if ( 'coupon' === $kind ) {
			return self::cents( $changes, $old, $now, $fields );
		}
		if ( in_array( $kind, [ 'credit_campaign', 'credit_rule' ], true ) ) {
			return self::expiry( $kind, $changes, $now, $fields ) ?? self::amount( $changes, $old, $now, $fields, $create );
		}
		return 'discount' === $kind ? ( self::cap( $now, $fields ) ?? self::groups( $changes, $now, $fields ) ?? self::scope( $changes, $now, $fields ) ) : null;
	}

	/**
	 * 這個網站的幣別，金額收幾位小數；問不到回 null。
	 */
	public static function decimals(): ?int {
		$ask = [ '\YangSheep\Ecommerce\Utils\YSPriceHelper', 'input_decimals' ];
		return is_callable( $ask ) ? (int) $ask() : null;
	}

	/**
	 * 優惠券的固定金額：小數位數比這個網站的幣別多（YS CART 有檢查的版本才擋）。原來存的沒有改、又在兩位以內的，YS CART 照收。
	 *
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $old     原來的值。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 */
	private static function cents( array $changes, callable $old, callable $now, array $fields ): ?\WP_Error {
		$most = self::decimals();
		$is   = static fn( callable $read ): bool => 'fixed' === YSCartForm::scalar( $read( 'discount_type' ) ?? '' );
		$text = trim( YSCartForm::scalar( $now( 'discount_value' ) ?? '' ) );
		if ( [] === array_intersect_key( $changes, [ 'discount_type' => 1, 'discount_value' => 1 ] ) || ! $is( $now ) || 1 !== preg_match( '/^\+?\d*\.(\d*?)0*$/D', $text, $hit ) || null === $most || ! method_exists( ...self::CENTS_CHECK ) ) {
			return null;
		}
		$have = strlen( $hit[1] );
		if ( $have <= $most || ( $have <= 2 && $is( $old ) && (float) YSCartForm::scalar( $old( 'discount_value' ) ?? '' ) === (float) $text ) ) {
			return null;
		}
		$want = $most > 0 ? "最多 {$most} 位小數的數字（例如 99.5）" : '整數（例如 100）';
		return new \WP_Error( 'ys_mcp_yscart_bad_number', '「' . self::label( $fields, 'discount_value', '折扣值' ) . "」（discount_value）要給{$want}；這次給的是「{$text}」。「" . self::label( $fields, 'discount_type', '折扣類型' ) . '」是「固定金額」時，YS CART 照這個網站的幣別收小數，多的不會存。這次沒有送出。' );
	}

	/**
	 * 選「每件折」，折扣上限又跟折扣值一樣：YS CART 分不出是每件折還是整筆只折一次。
	 *
	 * @param callable                            $now    改完的值。
	 * @param array<string, array<string, mixed>> $fields 欄位說明。
	 */
	private static function cap( callable $now, array $fields ): ?\WP_Error {
		$pick = [ 'type' => 'simple', 'discount_method' => 'fixed', 'simple_fixed_scope' => 'per_item' ];
		foreach ( $pick as $name => $want ) {
			if ( ! isset( $fields[ $name ] ) || YSCartForm::scalar( $now( $name ) ?? '' ) !== $want ) {
				return null;
			}
		}
		[ $value, $cap ] = [ YSCartForm::scalar( $now( 'discount_value' ) ?? '' ), YSCartForm::scalar( $now( 'max_discount' ) ?? '' ) ];
		if ( ! is_numeric( $value ) || ! is_numeric( $cap ) || (float) $value <= 0 || abs( (float) $cap - (float) $value ) >= 0.005 ) {
			return null;
		}
		$money = YSCartPromotionText::money( $value );
		$top   = self::label( $fields, 'max_discount', '折扣上限' );
		$scope = self::label( $fields, 'simple_fixed_scope', '套用方式' );
		return new \WP_Error( 'ys_mcp_yscart_bad_number', "「{$top}」（max_discount）不能跟「" . self::label( $fields, 'discount_value', '折扣值' ) . "」一樣是 {$money}：「{$scope}」是「每件折」時，這樣等於整筆訂單只折一次，YS CART 不會存。要每件都折，「{$top}」請給比 {$money} 大的金額，或給空白（不限）；只要折一次，請把「{$scope}」（simple_fixed_scope）改成「整筆訂單只折一次」（per_order）。這次沒有送出。" );
	}

	/**
	 * 紅配綠：分類、商品都沒選的那一組 YS CART 不算，剩不到兩組就拒絕（只改別的欄位也一樣）。
	 *
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 */
	private static function groups( array $changes, callable $now, array $fields ): ?\WP_Error {
		if ( 'cross_category' !== YSCartForm::scalar( $now( 'type' ) ?? '' ) ) {
			return null;
		}
		$all = [];
		foreach ( array_keys( $fields + $changes ) as $name ) {
			if ( 1 === preg_match( self::GROUP, (string) $name, $hit ) ) {
				$chosen                    = array_filter( array_map( static fn( $id ): int => (int) YSCartForm::scalar( $id ), (array) $now( (string) $name ) ) );
				$all[ $hit[1] ][ $name ] = [] !== $chosen;
			}
		}
		$empty = array_filter( $all, static fn( array $cells ): bool => ! in_array( true, $cells, true ) );
		$have  = count( $all ) - count( $empty );
		if ( [] === $all || $have >= self::GROUPS ) {
			return null;
		}
		$need = [];
		foreach ( array_slice( $empty, 0, self::GROUPS - $have ) as $cells ) {
			$need[] = implode( '或', array_map( static fn( $name ): string => '「' . self::label( $fields, (string) $name, '分類或商品' ) . "」（{$name}）", array_keys( $cells ) ) );
		}
		return new \WP_Error( 'ys_mcp_yscart_missing_value', '紅配綠至少要兩組，每一組都要選分類或商品；現在' . ( $have > 0 ? "只有 {$have} 組有選" : '每一組都還沒選' ) . '。' . ( [] === $need ? '' : '請給' . implode( '，還有', $need ) . '。' ) . '這次沒有送出。' );
	}

	/**
	 * 適用範圍選了指定的，卻一個都沒選（只改別的欄位也一樣）；表單上看不到那幾格的不擋。
	 *
	 * @param array<string, mixed>                $changes 要送出的欄位；給 null 的算清空。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 */
	private static function scope( array $changes, callable $now, array $fields ): ?\WP_Error {
		$scope = YSCartForm::scalar( $now( 'apply_scope' ) ?? '' );
		$need  = self::SCOPES[ $scope ] ?? [];
		if ( is_callable( self::VARIANTS ) && ( self::VARIANTS )( YSCartForm::scalar( $now( 'type' ) ?? '' ), $scope ) ) {
			$need[] = 'apply_variant_ids[]';
		}
		$need   = array_values( array_filter( $need, static fn( string $name ): bool => isset( $fields[ $name ] ) ) );
		$chosen = array_filter( $need, static fn( string $name ): bool => [] !== (array) ( array_key_exists( $name, $changes ) ? $changes[ $name ] : $now( $name ) ) );
		if ( [] === $need || [] !== $chosen ) {
			return null;
		}
		$ask  = array_map( static fn( string $name ): string => '「' . self::label( $fields, $name, '商品、分類或品牌' ) . "」（{$name}）", $need );
		$last = array_pop( $ask );
		$ask  = ( [] === $ask ? '' : implode( '、', $ask ) . '或' ) . $last;
		$name = '「' . self::label( $fields, 'apply_scope', '適用範圍' ) . '」';
		$is   = $fields['apply_scope']['names'] ?? [];
		return new \WP_Error( 'ys_mcp_yscart_missing_value', "{$name}是「" . ( $is[ $scope ] ?? $scope ) . "」時，一定要選{$ask}，現在都沒有選，YS CART 不會存。請先問使用者要選哪些，同一次一起給（剛在後台選好的，先用 yscart-admin-form-get 重讀一次再送）；要全部商品都適用，就把{$name}（apply_scope）一起改成「" . ( $is['all'] ?? '全部商品' ) . '」（all）。這次沒有送出。' );
	}

	/**
	 * 購物金事件規則的有效天數：不能空白，0～365000。用不到這一格的（訂單付款的活動）不看。
	 *
	 * @param string                              $kind    種類。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 */
	private static function expiry( string $kind, array $changes, callable $now, array $fields ): ?\WP_Error {
		$text   = trim( YSCartForm::scalar( $changes['expire_days'] ?? '' ) );
		$events = YSCartPromotionUse::constant_of( self::CREDIT_EVENTS );
		$when   = $now( 'trigger' ) ?? ( 'credit_rule' === $kind ? reset( $events ) : '' ); // 編輯已經建好的規則時，表單上改不了觸發條件，也就讀不到。
		if ( ! array_key_exists( 'expire_days', $changes ) || ! in_array( $when, $events, true ) || ( 1 === preg_match( '/^(0|[1-9]\d{0,5})$/D', $text ) && (int) $text <= 365000 ) ) {
			return null;
		}
		return YSCartPromotionValues::bad_number( 'expire_days', self::label( $fields, 'expire_days', '入帳後有效天數' ), ' 0～365000 的整數（0＝照全站設定的購物金有效天數）', $text );
	}

	/**
	 * 購物金活動：這個類型的那一格（倍率、固定加碼金額）。原本是別的類型時後台鎖著、不會送出，要一起給；倍率空白或 0 一律拒絕，原本就存成這樣、沒有動的除外。
	 *
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $old     原來的值。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 * @param bool                                $create  是不是建立。
	 */
	private static function amount( array $changes, callable $old, callable $now, array $fields, bool $create ): ?\WP_Error {
		$by   = YSCartPromotionUse::constant_of( self::CREDIT_TYPES );
		$type = YSCartForm::scalar( $now( 'campaign_type' ) ?? '' );
		$need = (string) ( $by[ $type ][0] ?? '' );
		if ( ! isset( $fields['campaign_type'], $fields[ $need ] ) || null !== YSCartPromotionUse::missing( 'credit_campaign', 'campaign_type', $now, $fields ) ) {
			return null;
		}
		$open  = in_array( $need, (array) ( $by[ YSCartForm::scalar( $old( 'campaign_type' ) ?? '' ) ] ?? [] ), true );
		$had   = YSCartForm::scalar( $old( $need ) ?? '' );
		$given = array_key_exists( $need, $changes );
		$value = $given ? YSCartForm::scalar( $changes[ $need ] ) : $had;
		$times = 'multiplier' === $need;
		if ( ( $given || $open ) && ( ! $times || (float) $value > 0 || ( $open && ! $create && YSCartForm::same_value( $value, $had ) ) ) ) {
			return null;
		}
		$is = $fields['campaign_type']['names'][ $type ] ?? $type;
		return new \WP_Error( 'ys_mcp_yscart_missing_value', '「' . self::label( $fields, 'campaign_type', '活動類型' ) . "」是「{$is}」時，要一起給「" . self::label( $fields, $need, $need ) . "」（{$need}），" . ( $times ? '大於 0 的數字，例如 2（兩倍）；沒有給、空白或 0，YS CART 都不會存。' : '例如 50；沒有給的話，YS CART 不會存。' ) . '這次沒有送出。' );
	}

	/**
	 * 一欄在後台叫什麼。
	 *
	 * @param array<string, array<string, mixed>> $fields 欄位說明。
	 * @param string                              $name   欄位名。
	 * @param string                              $else   不知道時寫什麼。
	 */
	private static function label( array $fields, string $name, string $else ): string {
		return (string) ( $fields[ $name ]['label'] ?? $else );
	}
}
