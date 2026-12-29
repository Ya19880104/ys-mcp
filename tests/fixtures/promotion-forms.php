<?php
/**
 * selftest-160-cards.php 用的表單：六種優惠的後台編輯頁，只留測試要用的欄位（欄位名、標題、選項的寫法跟 YS CART 一樣）
 *
 * 用法：$html = ( require 'promotion-forms.php' )( 種類, [ 欄位名 => 現值 ], 是不是新增頁 )。
 * 底線開頭的是另外的安排：_rules、_items 每一列的值，_types 多幾種折扣類型，_more 多幾個商品，_cats 多幾個分類，_scopes 多品牌、混合兩種適用範圍與指定規格。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

return static function ( string $kind, array $set = [], bool $new = false ): string {
	$e     = static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	$value = static fn( string $name, $default = '' ) => array_key_exists( $name, $set ) ? $set[ $name ] : $default;
	$box   = static fn( string $label, string $body, string $hint = '' ): string => '<div class="ysca-field"><span class="ysca-field__label">' . $label . '</span>' . $body . ( '' !== $hint ? '<p class="ysca-field__hint">' . $hint . '</p>' : '' ) . '</div>';
	$input = static fn( string $type, string $name, $default = '', string $more = '' ): string => '<input type="' . $type . '" name="' . $name . '" value="' . $e( $value( $name, $default ) ) . '"' . $more . '>';
	$field = static fn( string $type, string $name, string $label, $default = '', string $hint = '', string $more = '' ): string => $box( $label, $input( $type, $name, $default, $more ), $hint );
	$cell  = static fn( string $type, string $name, string $label, $default = '' ): string => $input( $type, $name, $default, ' aria-label="' . $label . '"' );
	$pick  = static function ( string $name, array $options, $default = '', string $more = '' ) use ( $e, $value ): string {
		$out = '<select name="' . $name . '"' . $more . '>';
		foreach ( $options as $id => $label ) {
			$out .= '<option value="' . $e( $id ) . '"' . ( (string) $value( $name, $default ) === (string) $id ? ' selected' : '' ) . '>' . $label . '</option>';
		}
		return $out . '</select>';
	};
	$radio = static function ( string $name, string $label, array $options, $default ) use ( $box, $value ): string {
		$out = '';
		foreach ( $options as $id => $text ) {
			$out .= '<label><input type="radio" name="' . $name . '" value="' . $id . '"' . ( $value( $name, $default ) === $id ? ' checked' : '' ) . '>' . $text . '</label>';
		}
		return $box( $label, $out );
	};
	$many = static function ( string $name, string $label, array $options, string $hint = '', array $default = [] ) use ( $box, $value ): string {
		$out = '';
		foreach ( $options as $id => $text ) {
			$out .= '<label><input type="checkbox" name="' . $name . '" value="' . $id . '"' . ( in_array( (string) $id, array_map( 'strval', (array) $value( $name, $default ) ), true ) ? ' checked' : '' ) . '>' . $text . '</label>';
		}
		return $box( $label, $out, $hint );
	};
	$on       = static fn( string $name, string $label, bool $default = false ): string => $box( $label, '<input type="checkbox" name="' . $name . '" value="1"' . ( $value( $name, $default ) ? ' checked' : '' ) . '>' );
	$products = [ 3 => '杯子', 1 => '紅茶', 2 => '綠茶' ] + (array) $value( '_more', [] ); // _more：再多幾個商品。
	$cats     = [ 2 => '杯具', 1 => '飲料' ] + (array) $value( '_cats', [] ); // _cats：再多幾個分類。
	$tiers    = [ 1 => '一般會員', 2 => '金卡' ];
	$period   = static fn( string $from, string $to, array $more = [] ): string => $radio( 'schedule_ui_mode', '排程模式', [ 'always' => '永久有效 <small>無時間限制，建立後持續生效</small>', 'scheduled' => '限定期間 <small>設定開始 / 結束</small>' ] + $more, 'always' )
		. $field( 'datetime-local', $from, '開始時間', '', '留空＝立即生效' ) . $field( 'datetime-local', $to, '結束時間', '', '留空＝不限結束時間（此期間內永久有效）' );
	$forms = [
		'coupon'         => static fn(): string => $field( 'text', 'code', '優惠券代碼*', 'NEWYEAR' ) . $box( '說明', '<textarea name="description">' . $e( $value( 'description' ) ) . '</textarea>' )
			. $box( '折扣類型', $pick( 'discount_type', [ 'fixed' => '固定金額', 'percent' => '百分比', 'free_shipping' => '免運' ], 'fixed' ) )
			. $field( 'number', 'discount_value', '折扣值*', '0', '折 100% 等於免費。' ) . $field( 'number', 'min_amount', '最低消費金額', '0' ) . $field( 'number', 'max_discount', '折扣上限' )
			. $many( 'product_ids[]', '指定商品', $products, '不勾選 = 適用所有商品' ) . $many( 'tier_ids[]', '限定會員等級', $tiers ) . $on( 'is_active', '啟用優惠券', true )
			. $period( 'valid_from', 'valid_to', [ 'relative_days' => '領取後 N 天 <small>每位顧客各自計算</small>' ] ) . $field( 'number', 'valid_days', '領取後可用天數' ) . $field( 'datetime-local', 'valid_until', '最晚到期' ) . $on( 'show_in_center', '在領券中心公開顯示' )
			. $box( '領取方式', $pick( 'claim_method', [ 'direct' => '直接領取', 'code' => '輸碼領取', 'link' => '連結領取' ], 'direct' ) )
			. $field( 'text', 'claim_code', '領取碼' ) . $field( 'number', 'max_claims', '最大領取數' ) . $field( 'datetime-local', 'claim_start', '領取開始' ) . $field( 'datetime-local', 'claim_end', '領取結束' ),
		'discount'       => static function () use ( $field, $input, $box, $pick, $radio, $many, $on, $cell, $period, $products, $cats, $tiers, $value ): string {
			$rule = static fn( string $i, array $v ): string => $cell( 'number', "rules[{$i}][threshold_amount]", '門檻金額', $v[0] ?? '' ) . $cell( 'number', "rules[{$i}][threshold_qty]", '門檻數量', $v[1] ?? '' )
				. $pick( "rules[{$i}][discount_method]", [ 'fixed' => '固定金額', 'percent' => '百分比' ], $v[2] ?? 'fixed', ' aria-label="折扣方式"' ) . $cell( 'number', "rules[{$i}][discount_value]", '折扣值', $v[3] ?? '' )
				. $input( 'hidden', "rules[{$i}][gift_product_id]", $v[4] ?? '' ) . $pick( "rules[{$i}][gift_variant_id]", [ '' => '不指定' ], '', ' aria-label="贈品規格"' ) . $cell( 'number', "rules[{$i}][gift_qty]", '贈品數量', '1' );
			$nth  = static fn( string $i, array $v ): string => $cell( 'number', "nth_tiers[{$i}][nth]", '第幾件', $v[0] ) . $pick( "nth_tiers[{$i}][method]", [ 'none' => '原價（不折扣）', 'percent' => '百分比折扣', 'fixed' => '固定金額折扣', 'fixed_price' => '固定售價' ], $v[1], ' aria-label="折扣方式"' ) . $cell( 'number', "nth_tiers[{$i}][value]", '數值', $v[2] );
			$bxgy = static fn( string $i ): string => $cell( 'number', "bxgy_rules[{$i}][threshold_qty]", '買幾件', '2' ) . $cell( 'number', "bxgy_rules[{$i}][gift_qty]", '送幾件', '1' );
			// 紅配綠：後台一開始就有兩組；已經是紅配綠的，兩組都選了分類。
			$group = static fn( int $i, string $qty, string $cat ): string => '<section><h2>第 ' . ( $i + 1 ) . ' 組</h2>' . $field( 'number', "cross_groups[{$i}][min_qty]", '最少件數', $qty )
				. $many( "cross_groups[{$i}][category_ids][]", '分類條件', $cats, '', 'cross_category' === $value( 'type' ) ? [ $cat ] : [] ) . $many( "cross_groups[{$i}][product_ids][]", '商品條件', $products ) . '</section>';
			$rows = '';
			foreach ( (array) $value( '_rules', [ [] ] ) as $i => $v ) {
				$rows .= $rule( (string) $i, (array) $v );
			}
			return $field( 'text', 'title', '活動名稱 *', '' ) . $on( 'is_active', '啟用活動' ) . $on( 'exclusive', '排他規則' ) . $on( 'show_in_cart', '顯示於購物車頁', true )
				. $box( '折扣類型 *', $pick( 'type', [ 'simple' => '基本折扣（無門檻，全站/分類）', 'product_amount' => '商品滿額折（範圍內小計達門檻）', 'order_amount' => '訂單滿額折', 'nth_item' => '第 N 件階梯折扣', 'cross_category' => '紅配綠', 'buy_x_get_y' => '買 X 送 Y', 'step_discount' => '階梯折扣（多階門檻匹配最高階）', 'free_shipping' => '免運活動', 'gift' => '滿額贈' ] + (array) $value( '_types', [] ), 'simple' ) )
				. $box( '折扣方式 *', $pick( 'discount_method', [ 'fixed' => '固定金額', 'percent' => '百分比' ], 'fixed' ) ) . $field( 'number', 'discount_value', '折扣值 *', '0' )
				. $radio( 'simple_fixed_scope', '套用方式', [ 'per_item' => '每件折', 'per_order' => '整筆訂單只折一次' ], 'per_item' ) . $field( 'number', 'max_discount', '折扣上限', '', '留空不限。' )
				. $field( 'number', 'min_amount', '最低消費金額' ) . $field( 'number', 'min_qty', '最低數量' ) . $bxgy( '0' )
				. $box( '循環觸發（每組獨立計算）', str_repeat( '<label><input type="checkbox" name="is_cyclic" value="1"' . ( $value( 'is_cyclic', false ) ? ' checked' : '' ) . '>循環觸發</label>', 3 ) )
				. $radio( 'gift_mode', '贈送方式', [ 'cheapest' => '最低價免費', 'pick_one' => '自選贈品', 'tiered' => '階梯贈品' ], 'cheapest' ) . $field( 'number', 'free_qty', '免費件數', '1' )
				. $nth( '0', [ '1', 'none', '0' ] ) . $nth( '1', [ '2', 'percent', '15' ] )
				. $group( 0, '2', '2' ) . $group( 1, '1', '1' )
				. $rows . $box( '適用範圍', $pick( 'apply_scope', [ 'all' => '全部商品', 'products' => '指定商品', 'categories' => '指定分類' ] + ( $value( '_scopes' ) ? [ 'brands' => '指定品牌', 'mixed' => '指定商品與分類' ] : [] ), 'all' ) ) . $field( 'number', 'priority', '優先順序', '10', '越小越優先' )
				. $field( 'number', 'max_uses_per_customer', '每位顧客累計可享用次數', '0', '付款前即預留。', ' disabled' )
				. ( $value( '_scopes' ) ? $many( 'apply_brand_ids[]', '指定品牌', [ 5 => '好茶' ] ) . $many( 'apply_variant_ids[]', '指定規格', [ 12 => '白色' ] ) : '' ) . $many( 'apply_product_ids[]', '指定商品', $products ) . $many( 'apply_category_ids[]', '指定分類', $cats ) . $many( 'tier_ids[]', '限定會員等級', $tiers )
				. $period( 'start_at', 'end_at', [ 'recurring' => '每月循環 <small>每月特定日期區間生效</small>' ] ) . $input( 'hidden', 'schedule_mode', 'once' )
				. $field( 'number', 'schedule_day_from', '每月起始日', '1' ) . $field( 'number', 'schedule_day_to', '每月結束日', '5' )
				. '<template>' . $rule( '__i__', [] ) . '</template><template>' . $bxgy( '__i__' ) . '</template><template>' . $nth( '__i__', [ '__n__', 'percent', '0' ] ) . '</template>';
		},
		'addon_campaign' => static function () use ( $field, $box, $pick, $many, $on, $cell, $period, $products, $cats, $value ): string {
			$item = static fn( string $i, array $v ): string => $cell( 'number', "addon_items[{$i}][product_id]", '商品 ID', $v[0] ?? '' ) . $cell( 'number', "addon_items[{$i}][variant_id]", '規格 ID', $v[1] ?? '' ) . $cell( 'number', "addon_items[{$i}][addon_price]", '加價購價格', $v[2] ?? '' )
				. $cell( 'number', "addon_items[{$i}][original_price]", '原價', $v[3] ?? '' ) . $cell( 'number', "addon_items[{$i}][max_qty]", '最大數量', '1' ) . '<input type="checkbox" name="addon_items[' . $i . '][is_active]" value="1" aria-label="啟用" checked>';
			$rows = '';
			foreach ( (array) $value( '_items', [] ) as $i => $v ) {
				$rows .= $item( (string) $i, (array) $v );
			}
			return $field( 'text', 'title', '活動名稱*', '加價購' ) . $many( 'display_on[]', '顯示位置', [ 'cart' => '購物車頁', 'checkout' => '結帳頁' ] )
				. $box( '觸發條件', $pick( 'trigger_type', [ 'always' => '永遠顯示', 'amount' => '滿額觸發', 'qty' => '滿件觸發', 'product' => '指定商品觸發', 'category' => '指定分類觸發' ], 'always' ) )
				. $field( 'number', 'trigger_amount', '觸發金額' ) . $field( 'number', 'trigger_qty', '觸發數量' ) . $many( 'trigger_product_ids[]', '觸發商品', $products ) . $many( 'trigger_category_ids[]', '觸發分類', $cats )
				. $field( 'number', 'max_per_order', '每張訂單上限' ) . $on( 'is_active', '啟用活動' ) . $rows . $period( 'start_at', 'end_at' ) . '<template>' . $item( '__YS_ADDON_INDEX__', [] ) . '</template>';
		},
		'credit_campaign' => static fn(): string => ( $new ? $box( '觸發條件', $pick( 'trigger', [ 'paid' => '訂單付款', 'register' => '會員註冊', 'first_purchase' => '第一次購物', 'birthday' => '生日', 'birthday_fill' => '第一次填寫生日' ], 'paid' ) ) : $input( 'hidden', 'trigger', 'paid' ) )
			. $on( 'is_active', '啟用活動', true ) . $field( 'text', 'campaign_name', '活動名稱*' ) . $box( '活動類型', $pick( 'campaign_type', [ 'multiplier' => '倍率加碼', 'bonus' => '固定加碼', 'fixed' => '額外定額加碼（舊類型）' ], 'multiplier' ) )
			. $field( 'number', 'multiplier', '倍率', '', '「倍率加碼」用。2 = 回饋 x2。', 'multiplier' === $value( 'campaign_type', 'multiplier' ) ? '' : ' disabled' ) . $field( 'number', 'bonus_amount', '固定加碼金額（$）', '', '', in_array( $value( 'campaign_type', 'multiplier' ), [ 'bonus', 'fixed' ], true ) ? '' : ' disabled' )
			. $field( 'number', 'min_order_amount', '最低消費（$）' ) . ( $new ? $field( 'number', 'fixed_amount', '贈送金額' ) . $field( 'number', 'expire_days', '入帳後有效天數', '365' ) . $field( 'number', 'first_purchase_min_order_amount', '最低消費' ) . $field( 'number', 'priority', '優先順序', '0' ) : '' )
			. $many( 'member_tier_ids[]', '限定會員等級', $tiers ) . $many( 'applicable_products[]', '指定商品', $products ) . $period( 'start_at', 'end_at' ),
		'credit_rule'    => static fn(): string => $input( 'hidden', 'trigger', 'register' ) . $on( 'is_active', '啟用活動' ) . $field( 'text', 'campaign_name', '活動名稱*', '註冊禮' ) . $field( 'number', 'fixed_amount', '贈送金額', '100', '填 0 表示不發。' )
			. $field( 'number', 'expire_days', '入帳後有效天數', '90', '0＝依全域購物金有效天數；全域也為 0 才永久。' ) . $field( 'number', 'priority', '優先順序', '0' ) . $many( 'member_tier_ids[]', '限定會員等級', $tiers ) . $period( 'start_at', 'end_at' ),
		'member_tier'    => static fn(): string => $input( 'hidden', 'sort_order', '1' ) . $field( 'text', 'name', '等級名稱*', '金卡' ) . $input( 'hidden', 'icon_url' ) . $on( 'is_active', '啟用', true )
			. $box( '升級計算方式', $pick( 'upgrade_type', [ 'period_total' => '期間累計消費', 'all_time' => '歷史累計消費' ], 'all_time' ) ) . $field( 'number', 'upgrade_amount', '升級門檻金額 *', '5000' )
			. $box( '計算方式', $pick( 'upgrade_period_type', [ 'months' => '回溯月數', 'fixed_dates' => '指定起迄日期' ], 'months' ) ) . $field( 'number', 'upgrade_period_months', '回溯期間', '12' ) . $field( 'date', 'upgrade_period_start', '起始日期' ) . $field( 'date', 'upgrade_period_end', '結束日期' )
			. $box( '有效期類型', $pick( 'duration_type', [ 'permanent' => '永久', 'period' => '指定時長', 'fixed_date' => '指定到期日' ], 'permanent' ) ) . $field( 'number', 'duration_months', '有效時間', '12' )
			. '<label for="unit">有效時間</label>' . $pick( 'duration_unit', [ 'days' => '天', 'months' => '月', 'years' => '年' ], 'months', ' id="unit"' ) . $field( 'date', 'duration_fixed_date', '到期日' )
			. $on( 'renew_enabled', '啟用自動續約', true ) . $box( '續約方式', $pick( 'renew_type', [ 'amount' => '消費金額達標', 'orders' => '訂單數量達標' ], 'amount' ) ) . $field( 'number', 'renew_amount', '續約消費門檻' ) . $field( 'number', 'renew_order_count', '續約訂單數量' )
			. $on( 'downgrade_enabled', '啟用到期自動降級', true ) . '<section><h2>到期降級</h2><label><input type="radio" name="downgrade_target" value="lowest"' . ( 'specific' !== $value( 'downgrade_target' ) ? ' checked' : '' ) . '>降到最低等級</label><label><input type="radio" name="downgrade_target" value="one_step">降一級</label>'
			. '<label><input type="radio" name="downgrade_target" value="specific"' . ( 'specific' === $value( 'downgrade_target' ) ? ' checked' : '' ) . '>指定等級：</label><select name="downgrade_tier_id" aria-label="指定等級："' . ( 'specific' === $value( 'downgrade_target' ) ? '' : ' disabled' ) . '><option value="">-- 請選擇 --</option><option value="1">一般會員</option></select></section>'
			. $on( 'enable_discount', '全站折扣' ) . '<div class="ysca-field">' . $cell( 'number', 'default_discount_percent', '全站折扣' ) . '</div>' . '<section><h2>權益說明（給會員看的）</h2><textarea name="benefits_note">' . $e( $value( 'benefits_note' ) ) . '</textarea></section>',
	];
	return '<!DOCTYPE html><html><body><form id="form" method="post" action="https://shop.example.test/wp-admin/admin.php?page=x"><input type="hidden" name="_wpnonce" value="n">' . $forms[ $kind ]() . '</form></body></html>';
};
