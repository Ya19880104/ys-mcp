<?php
/**
 * YS MCP 1.6.0 自我測試：優惠的核准單寫看得懂的名稱；用不到的欄位先擋；讀取失敗要說
 *
 * 用法：
 * - 本機（不用 WordPress）：php tests/selftest-160-cards.php
 * - 測試站：wp eval-file <外掛目錄>/tests/selftest-160-cards.php --user=<管理員>
 * 涵蓋：
 * A 讀表單：每一欄叫什麼、第幾條「名稱」的哪一欄、選項的名稱；讀的時候記下來，存檔後要改列得重讀。
 * B 修改的核准單：六種優惠；選項寫名稱、金額與百分比、日期、編號附名稱；一次改很多項時摘要先寫最重要的；改了類型，跟著變的欄位也要寫；
 *   核准單上靠別的欄位才成立的內容（是元還是 %），送出前那一欄變了就不送。
 * C 建立的核准單：六種優惠；同一列合成一段；預先填好的只列用得到的；新的一列寫出沒給的那幾格用的預設值；每次都不一樣的（優惠券代碼）不寫讀到的那一個。
 * D 沒有讀過：不開核准單；執行時不要求讀過；分類與品牌照舊。
 * E 送核准前就擋：這個類型用不到的、表單上沒有的、選項不在清單上的、後台不能改的、不是數字的、少了一定要給的、YS CART 會拒絕的組合。
 * F 用不到的欄位：六種優惠逐一核對；一起改類型的用改完之後的類型；空的、沒有變的不算。
 * G 跟 YS CART 的原始碼核對（有 YS CART 才跑）：YS CART 改了哪個類型用得到哪些欄位，這裡就會變紅。
 * H 讀取時查詢失敗：回傳多一個說明；只看 YS CART 的資料表；寫入、別的工具包、自己處理過的兩支不加。
 * I 啟用與停用的核准單：跟修改的核准單同一種寫法；什麼時候開始、對誰、上限、套用溫層；整組賣多少的不當成折抵；讀不到不開單；開單之後內容被改過就不啟用。
 * S 修改時沒有送、YS CART 存檔也會一起改的：手動套用變自動套用、結束時間 0000-00-00 變沒有結束時間、沒有開購物金時會員等級的購物金設定被清掉；寫原本 → 存檔後與結果；開單之後被改過就不送。
 * M 這個網站真的後台（有 YS CART 才跑）：六種優惠各建一筆停用的、讀表單、開核准單、核准、執行、讀回，做完刪掉；組合價與每月循環一步一步改，每一步都看資料表；啟用的核准單跟後台編輯表單逐欄比（只開單，不啟用）。
 * V 工具定義與說明文件。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	if ( 'cli' !== PHP_SAPI ) {
		exit;
	}
	define( 'ABSPATH', __DIR__ . '/' );
	require_once __DIR__ . '/fixtures/i18n-stubs.php';
	spl_autoload_register(
		static function ( string $class ): void {
			$prefix = 'YangSheep\\MCP\\';
			$file   = dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( 0 === strncmp( $prefix, $class, strlen( $prefix ) ) && is_file( $file ) ) {
				require_once $file;
			}
		}
	);
}
require_once __DIR__ . '/fixtures/promotion-fakes.php';

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\YSCart\YSCartForm;
use YangSheep\MCP\Tools\YSCart\YSCartFormMemo;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionActive;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionForm;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionLayers;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionRow;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionSame;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionSeen;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionText;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionUse;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionValues;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionWhen;
use YangSheep\MCP\Tools\YSCart\YSCartRecordTools;
use YangSheep\MCP\Tools\YSCart\YSCartRowMarks;

$c_real = defined( 'YS_ECOMMERCE_VERSION' );
$c_wp   = ! defined( 'YS_CARDS_NO_WP' );
$c_fail = 0;
$c_pass = 0;
$c_skip = 0;
$c_try  = static function ( string $label, callable $fn ) use ( &$c_fail, &$c_pass ): void {
	try {
		$r = $fn();
	} catch ( \Throwable $e ) {
		$r = '例外 ' . get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine();
	}
	if ( true === $r ) {
		++$c_pass;
		echo "PASS  {$label}\n";
		return;
	}
	++$c_fail;
	echo "FAIL  {$label}\n      " . str_replace( "\n", "\n      ", mb_substr( is_string( $r ) ? $r : (string) wp_json_encode( $r, 320 ), 0, 3000 ) ) . "\n";
};
$c_skipped = static function ( string $label, string $why ) use ( &$c_skip ): void {
	++$c_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
/** 逐項核對：[ 名稱 => [ 收到的, 要的 ] ]；都一樣回 true，不一樣的列出來。 */
$c_same = static function ( array $all ) {
	$bad = [];
	foreach ( $all as $name => [ $got, $want ] ) {
		if ( $got !== $want ) {
			$bad[] = "{$name}\n  收到：" . ( is_string( $got ) ? $got : wp_json_encode( $got, 320 ) ) . "\n  要的：" . ( is_string( $want ) ? $want : wp_json_encode( $want, 320 ) );
		}
	}
	return [] === $bad ? true : implode( "\n", $bad );
};
$c_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';
$c_text = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_message() : '（沒有錯誤）' . wp_json_encode( $r, 320 );
$c_has  = static fn( string $text, array $parts ): bool => [] === array_filter( $parts, static fn( string $one ): bool => false === mb_strpos( $text, $one ) );

/* 資料庫換成替身：YS CART 的資料表用下面這份，其他（YS MCP 的快取表）照舊。 */
$c_db         = new \YSCardsDb( $GLOBALS['wpdb'] ?? null );
$c_db->tables = [
	'ys_ec_products'         => [ [ 'id' => 3, 'title' => '杯子' ], [ 'id' => 1, 'title' => '紅茶' ], [ 'id' => 4, 'title' => '涼杯', 'status' => 'draft' ], [ 'id' => 900, 'title' => '一早上架' ] ],
	'ys_ec_product_variants' => [ [ 'id' => 12, 'label' => '白色' ] ],
	'ys_ec_categories'       => [ [ 'id' => 1, 'title' => '', 'name' => '飲料' ] ],
	'ys_ec_member_tiers'     => [ [ 'id' => 99001, 'name' => '金卡', 'is_active' => '1' ] ],
	'ys_ec_brands'           => [ [ 'id' => 99001, 'name' => '好茶', 'is_active' => '1' ] ],
	'ys_ec_coupons'          => [ [ 'id' => 99001, 'code' => 'NEWYEAR', 'is_active' => '1' ] ],
	'ys_ec_discounts'        => [ [ 'id' => 99001, 'title' => '階梯折扣', 'is_active' => '0' ], [ 'id' => 99002, 'title' => '沒讀過的', 'is_active' => '0' ] ],
	'ys_ec_addon_campaigns'  => [ [ 'id' => 99001, 'title' => '加價購', 'is_active' => '0' ] ],
	'ys_ec_credit_campaigns' => [ [ 'id' => 99001, 'campaign_name' => '雙倍週', 'is_active' => '0' ] ],
	'ys_ec_credit_rules'     => [ [ 'id' => 99001, 'rule_name' => '註冊禮', 'is_active' => '0' ] ],
];
/** 換上替身跑一段，做完換回來。 */
$c_fake = static function ( callable $fn ) use ( $c_db ) {
	$old             = $GLOBALS['wpdb'] ?? null;
	$GLOBALS['wpdb'] = $c_db;
	try {
		return $fn();
	} finally {
		$GLOBALS['wpdb'] = $old;
	}
};
$c_html = require __DIR__ . '/fixtures/promotion-forms.php';
$c_form = static fn( string $kind, array $set = [], bool $new = false ): YSCartForm => YSCartForm::from_html( $c_html( $kind, $set, $new ), 'https://shop.example.test/wp-admin/admin.php?page=x', [ 'id' => 'form' ] );
/** 等於 AI 用 yscart-admin-form-get 讀了一次。 */
$c_read = static function ( string $kind, array $set = [], int $id = 99001 ) use ( $c_form ): YSCartForm {
	$form = $c_form( $kind, $set, 0 === $id );
	YSCartFormMemo::remember( YSCartRecordTools::section( $kind, $id ), [ 'form' => $form, 'html' => '' ] + YSCartPromotionForm::parts( $form, $kind ) );
	return $form;
};
/** 修改：讀過、檢查、出核准單。expected 照表單上的值給。 */
$c_edit = static function ( string $kind, array $set, array $changes ) use ( $c_read, $c_fake ) {
	return $c_fake(
		static function () use ( $kind, $set, $changes, $c_read ) {
			$form = $c_read( $kind, $set );
			$was  = [];
			foreach ( array_keys( $changes ) as $name ) {
				$field = $form->field( (string) $name );
				$was[ $name ] = null !== $field ? $field['value'] : null;
			}
			$in = [ 'kind' => $kind, 'id' => 99001, 'changes' => $changes, 'expected' => $was ];
			$ok = YSCartRecordTools::validate_update( $in );
			return is_wp_error( $ok ) ? $ok : YSCartRecordTools::preview_update( $in );
		}
	);
};
/** 建立：讀過空白表單、檢查、出核准單。 */
$c_make = static function ( string $kind, array $fields, array $set = [] ) use ( $c_read, $c_fake ) {
	return $c_fake(
		static function () use ( $kind, $fields, $set, $c_read ) {
			$c_read( $kind, $set, 0 );
			$in = [ 'kind' => $kind, 'fields' => $fields ];
			$ok = YSCartRecordTools::validate_create( $in );
			return is_wp_error( $ok ) ? $ok : YSCartRecordTools::preview_create( $in );
		}
	);
};
/** 核准單寫成一段字：摘要、每一列「標題＝內容」。 */
$c_card = static function ( $card ) use ( $c_text ): string {
	if ( ! is_array( $card ) ) {
		return $c_text( $card );
	}
	return $card['summary'] . "\n" . implode( "\n", array_map( static fn( array $r ): string => $r['label'] . '＝' . str_replace( "\n", '／', $r['value'] ), $card['rows'] ) );
};
$c_steps = [ [ '500', '', 'fixed', '30' ], [ '1000', '', 'fixed', '50' ], [ '', '6', 'percent', '15' ] ];

echo "== A 讀表單 ==\n";
$c_try(
	'[A1] 第幾條「名稱」的哪一欄：規則、買幾送幾、第 N 件、紅配綠的組、加價購的商品；新的一列只寫欄位名稱',
	static function () use ( $c_form, $c_fake, $c_same, $c_steps ) {
		$d = $c_fake( static fn() => YSCartPromotionForm::parts( $c_form( 'discount', [ 'type' => 'step_discount', '_rules' => $c_steps, 'cross_groups[0][category_ids][]' => [ '2' ] ] ), 'discount' ) );
		$a = $c_fake( static fn() => YSCartPromotionForm::parts( $c_form( 'addon_campaign', [ '_items' => [ [ '3', '12', '99', '250' ], [ '404', '', '50', '60' ] ] ] ), 'addon_campaign' ) );
		$l = static fn( array $p, string $n ): string => (string) ( $p['meta'][ $n ]['label'] ?? '（沒有這一欄）' );
		return $c_same(
			[
				'門檻金額'   => [ $l( $d, 'rules[1][discount_value]' ), '第 2 條規則「滿 $1,000」的折扣值' ],
				'門檻數量'   => [ $l( $d, 'rules[2][threshold_qty]' ), '第 3 條規則「滿 6 件」的門檻數量' ],
				'贈品'       => [ $l( $d, 'rules[0][gift_product_id]' ), '第 1 條規則「滿 $500」的贈品' ],
				'買幾送幾'   => [ $l( $d, 'bxgy_rules[0][threshold_qty]' ), '第 1 階「買 2 送 1」的買幾件' ],
				'第幾件'     => [ $l( $d, 'nth_tiers[1][method]' ), '第 2 階「第 2 件」的折扣方式' ],
				'紅配綠'     => [ $l( $d, 'cross_groups[0][category_ids][]' ), '第 1 組「杯具」的分類條件' ],
				'加價購'     => [ $l( $a, 'addon_items[0][addon_price]' ), '第 1 個加價購商品「杯子（白色）」的加價購價格' ],
				'查不到商品' => [ $l( $a, 'addon_items[1][original_price]' ), '第 2 個加價購商品「#404」的原價' ],
				'新的一列'   => [ array_values( array_column( array_filter( $d['new'], static fn( array $m ): bool => 0 === strpos( $m['name'], 'rules[' ) ), 'label' ) ), [ '門檻金額', '門檻數量', '折扣方式', '折扣值', '贈品', '贈品規格', '贈品數量' ] ],
				'一般欄位'   => [ $l( $d, 'type' ), '折扣類型' ],
			]
		);
	}
);
$c_try(
	'[A2] 選項的名稱：排程模式不含說明；三個同名的勾選框當成一個開關；沒有標題的欄位補上名稱',
	static function () use ( $c_form, $c_fake, $c_same ) {
		$d = $c_fake( static fn() => YSCartPromotionForm::parts( $c_form( 'discount', [ 'is_cyclic' => true ] ), 'discount' ) )['meta'];
		$t = YSCartPromotionForm::parts( $c_form( 'member_tier' ), 'member_tier' )['meta'];
		$c = YSCartPromotionForm::parts( $c_form( 'credit_campaign' ), 'credit_campaign' )['meta'];
		return $c_same(
			[
				'排程模式'     => [ $d['schedule_ui_mode']['names'], [ 'always' => '永久有效', 'scheduled' => '限定期間', 'recurring' => '每月循環' ] ],
				'隱藏的排程欄' => [ [ $d['schedule_mode']['label'], $d['schedule_mode']['names'] ], [ '每月循環的設定', [ 'once' => '不循環', 'monthly' => '每月循環' ] ] ],
				'循環'         => [ [ $d['is_cyclic']['kind'], $d['is_cyclic']['value'], $d['is_cyclic']['label'] ], [ 'checkbox', true, '循環觸發（每組獨立計算）' ] ],
				'降級'         => [ [ $t['downgrade_target']['label'], $t['downgrade_target']['names'] ], [ '到期後降到哪裡', [ 'lowest' => '降到最低等級', 'one_step' => '降一級', 'specific' => '指定等級' ] ] ],
				'降到哪一級'   => [ $t['downgrade_tier_id']['label'], '指定降到的等級' ],
				'權益說明'     => [ $t['benefits_note']['label'], '權益說明' ],
				'百分比'       => [ $t['default_discount_percent']['label'], '全站折扣的百分比' ],
				'改類型就能填' => [ [ isset( $t['downgrade_tier_id']['why'] ), isset( $c['bonus_amount']['why'] ) ], [ false, false ] ],
				'一直不能改'   => [ isset( $d['max_uses_per_customer']['why'] ), true ],
				'系統欄位'     => [ [ isset( $d['_wpnonce'] ), isset( $c['trigger'] ), isset( $t['sort_order'] ) ], [ false, false, false ] ],
			]
		);
	}
);
$c_try(
	'[A3] 讀的時候記下來：名稱、選項、哪一列、每一欄現在的值；存檔後記的不含列，要改列得重讀',
	static function () use ( $c_read, $c_form, $c_fake, $c_same, $c_steps ) {
		return $c_fake(
			static function () use ( $c_read, $c_form, $c_same, $c_steps ) {
				$sec  = YSCartRecordTools::section( 'discount', 99001 );
				$set  = [ 'title' => '現在的名稱', 'type' => 'step_discount', '_rules' => $c_steps ];
				$form = $c_read( 'discount', $set );
				$memo = (array) YSCartFormMemo::recall( $sec );
				$rows = YSCartFormMemo::rows( $sec );
				YSCartFormMemo::remember( $sec, [ 'form' => $form, 'html' => '' ] + YSCartPromotionForm::parts( $form, 'discount' ), false );
				$after = [ is_array( YSCartFormMemo::recall( $sec ) ), YSCartFormMemo::rows( $sec ) ];
				$c_read( 'discount', [], 0 );
				$blank = (array) YSCartFormMemo::recall( YSCartRecordTools::section( 'discount', 0 ) );
				YSCartFormMemo::forget_rows( $sec );
				return $c_same(
					[
						'類型的值'       => [ $memo['fields']['type']['value'] ?? null, 'step_discount' ],
						'那一列的方式'   => [ $memo['fields']['rules[2][discount_method]']['value'] ?? null, 'percent' ],
						'其他欄位的值'   => [ [ $memo['fields']['title']['value'] ?? null, $memo['fields']['rules[2][threshold_qty]']['value'] ?? null ], [ '現在的名稱', '6' ] ],
						'選項'           => [ $memo['fields']['apply_scope']['names'], [ 'all' => '全部商品', 'products' => '指定商品', 'categories' => '指定分類' ] ],
						'每一列'         => [ array_values( preg_grep( '/^rules/', array_keys( (array) $rows ) ) ), [ 'rules[0]', 'rules[1]', 'rules[2]' ] ],
						'存檔後'         => [ $after, [ true, null ] ],
						'預先填好的'     => [ [ $blank['fields']['priority']['value'] ?? null, $blank['fields']['title']['value'] ?? null ], [ '10', '' ] ],
						'忘掉'           => [ YSCartFormMemo::recall( $sec ), null ],
					]
				);
			}
		);
	}
);

echo "== B 修改的核准單 ==\n";
$c_try(
	'[B1] 折扣：規則寫第幾條「門檻」的哪一欄，金額有 $、百分比有 %；啟用中的提醒與對象照舊',
	static function () use ( $c_edit, $c_card, $c_same, $c_steps ) {
		$set  = [ 'type' => 'step_discount', '_rules' => $c_steps ];
		$one  = $c_edit( 'discount', $set, [ 'rules[1][discount_value]' => '80' ] );
		$two  = $c_edit( 'discount', $set, [ 'rules[1][discount_method]' => 'percent', 'rules[1][discount_value]' => '10', 'rules[2][discount_value]' => '20' ] );
		$swap = $c_edit( 'discount', $set, [ 'rules[1][discount_method]' => 'percent' ] );
		return $c_same(
			[
				'改金額'         => [ $c_card( $one ), "折扣活動 #99001「階梯折扣」：第 2 條規則「滿 \$1,000」的折扣值 \$50 → \$80\n對象＝折扣活動 #99001「階梯折扣」（停用中）\n第 2 條規則「滿 \$1,000」的折扣值＝\$50 → \$80" ],
				'那一列的內容'   => [ array_keys( (array) ( $one[ YSApprovalPreview::STATE_KEY ]['rows'] ?? [] ) ), [ 'rules[1]' ] ],
				'一起改方式'     => [ $c_card( $two ), "折扣活動 #99001「階梯折扣」：第 2 條規則「滿 \$1,000」的折扣值 \$50 → 10%、第 3 條規則「滿 6 件」的折扣值 15% → 20%、第 2 條規則「滿 \$1,000」的折扣方式 固定金額 → 百分比\n對象＝折扣活動 #99001「階梯折扣」（停用中）\n第 2 條規則「滿 \$1,000」的折扣值＝\$50 → 10%\n第 3 條規則「滿 6 件」的折扣值＝15% → 20%\n第 2 條規則「滿 \$1,000」的折扣方式＝固定金額 → 百分比" ],
				'只改方式'       => [ $c_card( $swap ), "折扣活動 #99001「階梯折扣」：第 2 條規則「滿 \$1,000」的折扣值 \$50 → 50%、第 2 條規則「滿 \$1,000」的折扣方式 固定金額 → 百分比\n對象＝折扣活動 #99001「階梯折扣」（停用中）\n第 2 條規則「滿 \$1,000」的折扣值＝\$50 → 50%\n第 2 條規則「滿 \$1,000」的折扣方式＝固定金額 → 百分比" ],
			]
		);
	}
);
$c_try(
	'[B2] 折扣：新增一條規則只給幾格時，沒給的那幾格寫出用的預設值，這個類型用不到的（贈品）不列；滿額贈的贈品寫商品名稱，找不到的照實說',
	static function () use ( $c_edit, $c_card, $c_same, $c_steps ) {
		$add  = $c_edit( 'discount', [ 'type' => 'step_discount', '_rules' => $c_steps ], [ 'rules[new1][threshold_amount]' => '3000', 'rules[new1][discount_value]' => '200' ] );
		$gift = $c_edit( 'discount', [ 'type' => 'gift', 'gift_mode' => 'tiered', '_rules' => [ [ '1500', '', 'fixed', '', '3' ] ] ], [ 'rules[new1][threshold_amount]' => '3000', 'rules[new1][gift_product_id]' => '1' ] );
		$lost = $c_edit( 'discount', [ 'type' => 'gift', 'gift_mode' => 'tiered', '_rules' => [ [ '1500', '', 'fixed', '', '3' ] ] ], [ 'rules[new1][threshold_amount]' => '3000', 'rules[new1][gift_product_id]' => '999' ] );
		return $c_same(
			[
				'階梯折扣' => [ $c_card( $add ), "折扣活動 #99001「階梯折扣」：新增一條規則「滿 \$3,000」\n對象＝折扣活動 #99001「階梯折扣」（停用中）\n新增一條規則「滿 \$3,000」＝門檻金額：\$3,000／折扣值：\$200／其他欄位用預設值：折扣方式 固定金額" ],
				'沒有這個商品' => [ false !== mb_strpos( $c_card( $lost ), '／贈品：#999（找不到這一筆）／' ), true ],
				'滿額贈'   => [ $c_card( $gift ), "折扣活動 #99001「階梯折扣」：新增一條規則「滿 \$3,000」\n對象＝折扣活動 #99001「階梯折扣」（停用中）\n新增一條規則「滿 \$3,000」＝門檻金額：\$3,000／贈品：紅茶（#1）／其他欄位用預設值：贈品規格 不指定、贈品數量 1" ],
			]
		);
	}
);
$c_try(
	'[B3] 優惠券、加價購：類型與值一起改、日期照後台的寫法、商品與等級附編號、自動切換的排程模式也寫出來',
	static function () use ( $c_edit, $c_card, $c_same ) {
		$c = $c_edit(
			'coupon',
			[ 'discount_value' => '100', 'min_amount' => '1000', 'product_ids[]' => [ '1' ] ],
			[ 'description' => '年節', 'valid_to' => '2027-02-15T23:59', 'discount_type' => 'percent', 'discount_value' => '15', 'product_ids[]' => [ '1', '3' ], 'tier_ids[]' => [ '2' ] ]
		);
		$a = $c_edit( 'addon_campaign', [ 'trigger_type' => 'amount', 'trigger_amount' => '1000', '_items' => [ [ '3', '', '99', '250' ] ] ], [ 'trigger_type' => 'product', 'trigger_product_ids[]' => [ '1' ], 'addon_items[0][product_id]' => '1', 'addon_items[0][addon_price]' => '1299.5' ] );
		return $c_same(
			[
				'優惠券' => [ $c_card( $c ), "優惠券 #99001「NEWYEAR」：折扣值 \$100 → 15%、折扣類型 固定金額 → 百分比、結束時間 （空白） → 2027-02-15 23:59、指定商品 多出：杯子（#3）、限定會員等級 多出：金卡（#2）、排程模式 永久有效 → 限定期間、說明 （空白） → 年節\n對象＝優惠券 #99001「NEWYEAR」（啟用中）\n折扣值＝\$100 → 15%\n折扣類型＝固定金額 → 百分比\n結束時間＝（空白） → 2027-02-15 23:59\n指定商品＝多出：杯子（#3）\n限定會員等級＝多出：金卡（#2）\n排程模式＝永久有效 → 限定期間\n說明＝（空白） → 年節" ],
				'提醒'   => [ $c['warnings'] ?? null, [ '這筆目前是啟用中，改完立刻影響顧客結帳金額。' ] ],
				'加價購' => [ $c_card( $a ), "加價購活動 #99001「加價購」：第 1 個加價購商品「杯子」的加價購價格 \$99 → \$1,299.50、觸發條件 滿額觸發 → 指定商品觸發、觸發商品 多出：紅茶（#1）、第 1 個加價購商品「杯子」的商品 杯子（#3） → 紅茶（#1）、跟著不再用到的欄位\n對象＝加價購活動 #99001「加價購」（停用中）\n第 1 個加價購商品「杯子」的加價購價格＝\$99 → \$1,299.50\n觸發條件＝滿額觸發 → 指定商品觸發\n觸發商品＝多出：紅茶（#1）\n第 1 個加價購商品「杯子」的商品＝杯子（#3） → 紅茶（#1）\n跟著不再用到的欄位＝觸發金額：\$1,000" ],
			]
		);
	}
);
$c_try(
	'[B4] 購物金活動、購物金規則、會員等級：倍率、金額、百分比、降級到哪一級；改三項以內附上欄位說明',
	static function () use ( $c_edit, $c_card, $c_same ) {
		$m = $c_edit( 'credit_campaign', [ 'campaign_name' => '雙倍週', 'multiplier' => '2' ], [ 'multiplier' => '3' ] );
		$t = $c_edit( 'credit_campaign', [ 'campaign_name' => '雙倍週', 'multiplier' => '2' ], [ 'campaign_type' => 'bonus', 'bonus_amount' => '50' ] );
		$r = $c_edit( 'credit_rule', [], [ 'fixed_amount' => '150', 'expire_days' => '60' ] );
		$l = $c_edit( 'member_tier', [ 'duration_type' => 'period' ], [ 'enable_discount' => true, 'default_discount_percent' => '5', 'downgrade_target' => 'specific', 'downgrade_tier_id' => '1', 'renew_amount' => '3000' ] );
		return $c_same(
			[
				'倍率'     => [ $c_card( $m ), "購物金活動 #99001「雙倍週」：倍率 2 倍 → 3 倍\n對象＝購物金活動 #99001「雙倍週」（停用中）\n倍率＝2 倍 → 3 倍" ],
				'說明'     => [ $m['notes'] ?? null, [ '倍率：「倍率加碼」用。2 = 回饋 x2。' ] ],
				'改類型'   => [ $c_card( $t ), "購物金活動 #99001「雙倍週」：固定加碼金額（\$） （空白） → \$50、活動類型 倍率加碼 → 固定加碼、跟著不再用到的欄位\n對象＝購物金活動 #99001「雙倍週」（停用中）\n固定加碼金額（\$）＝（空白） → \$50\n活動類型＝倍率加碼 → 固定加碼\n跟著不再用到的欄位＝倍率：2 倍" ],
				'規則'     => [ $c_card( $r ), "購物金事件規則 #99001「註冊禮」：贈送金額 \$100 → \$150、入帳後有效天數 90 天 → 60 天\n對象＝購物金事件規則 #99001「註冊禮」（停用中）\n贈送金額＝\$100 → \$150\n入帳後有效天數＝90 天 → 60 天" ],
				'會員等級' => [ $c_card( $l ), "會員等級 #99001「金卡」：全站折扣的百分比 （空白） → 5%、續約消費門檻 （空白） → \$3,000、全站折扣 關 → 開、到期後降到哪裡 降到最低等級 → 指定等級、指定降到的等級 （空白） → 一般會員（#1）\n對象＝會員等級 #99001「金卡」（啟用中）\n全站折扣的百分比＝（空白） → 5%\n續約消費門檻＝（空白） → \$3,000\n全站折扣＝關 → 開\n到期後降到哪裡＝降到最低等級 → 指定等級\n指定降到的等級＝（空白） → 一般會員（#1）" ],
			]
		);
	}
);
$c_try(
	'[B5] 摘要一行 200 字以內：先寫金額與條件，寫不下的寫「等 N 項」；名稱這類不重要的排最後；太長的只寫名稱；值沒有變的不寫',
	static function () use ( $c_edit, $c_card, $c_same ) {
		$long = $c_edit(
			'discount',
			[ 'title' => '舊名稱', 'type' => 'order_amount', 'min_amount' => '1000', 'discount_value' => '100', 'apply_scope' => 'all' ],
			[ 'title' => str_repeat( '很長的名稱', 20 ), 'show_in_cart' => false, 'priority' => '5', 'schedule_ui_mode' => 'scheduled', 'start_at' => '2027-01-01T00:00', 'end_at' => '2027-01-31T23:59', 'apply_scope' => 'products', 'apply_product_ids[]' => [ '1', '2', '3' ], 'tier_ids[]' => [ '1', '2' ], 'min_amount' => '2000', 'discount_value' => '250' ]
		);
		$same = $c_edit( 'discount', [ 'type' => 'order_amount', 'min_amount' => '1000' ], [ 'min_amount' => '1000.00', 'priority' => '10' ] );
		$name = $c_edit( 'discount', [ 'title' => '舊名稱' ], [ 'title' => str_repeat( '很長的名稱', 12 ) ] );
		$text = (string) ( $long['summary'] ?? '' );
		return $c_same(
			[
				'長度'         => [ mb_strlen( $text ) <= 200 && false === strpos( $text, "\n" ), true ],
				'先寫重要的'   => [ mb_substr( $text, 0, 73 ), '折扣活動 #99001「階梯折扣」：折扣值 $100 → $250、最低消費金額 $1,000 → $2,000、排程模式 永久有效 → 限定期間' ],
				'等幾項'       => [ 1 === preg_match( '/，等 11 項$/u', $text ), true ],
				'名稱排最後'   => [ array_slice( array_column( $long['rows'] ?? [], 'label' ), -3 ), [ '活動名稱', '顯示於購物車頁', '優先順序' ] ],
				'都沒有變'     => [ $c_card( $same ), "折扣活動 #99001「階梯折扣」：（值都和現在一樣）\n對象＝折扣活動 #99001「階梯折扣」（停用中）" ],
				'太長只寫名稱' => [ $name['summary'] ?? null, '折扣活動 #99001「階梯折扣」：活動名稱' ],
			]
		);
	}
);

$c_try(
	'[B6] 改了類型或打開開關，沒有要改的欄位跟著不再用到、開始用到的，也要寫出來；一整條規則不用了只寫那一條；沒有跟著變的不寫',
	static function () use ( $c_edit, $c_same, $c_steps ) {
		$row  = static fn( $card, string $label ): string => is_array( $card ) ? str_replace( "\n", '／', (string) ( array_column( $card['rows'], 'value', 'label' )[ $label ] ?? '' ) ) : $card->get_error_message();
		$both = static fn( $card ): array => [ $row( $card, '跟著不再用到的欄位' ), $row( $card, '跟著開始用到的欄位' ) ];
		$gift = [ 'type' => 'gift', 'gift_mode' => 'tiered', '_rules' => [ [ '1500', '', '', '', '3' ] ] ];
		return $c_same(
			[
				'階梯改滿額折'   => [ $both( $c_edit( 'discount', [ 'type' => 'step_discount', '_rules' => $c_steps, 'max_discount' => '500' ], [ 'type' => 'order_amount', 'min_amount' => '1000', 'discount_value' => '100' ] ) ), [ '第 1 條規則「滿 $500」／第 2 條規則「滿 $1,000」／第 3 條規則「滿 6 件」／折扣上限：$500', '折扣方式：固定金額' ] ],
				'階梯贈品改自選' => [ $both( $c_edit( 'discount', $gift, [ 'gift_mode' => 'pick_one' ] ) ), [ '第 1 條規則「滿 $1,500」的門檻金額：$1,500', '' ] ],
				'適用範圍'       => [ $both( $c_edit( 'discount', [ 'type' => 'simple', 'apply_scope' => 'products', 'apply_product_ids[]' => [ '1', '3' ] ], [ 'apply_scope' => 'all' ] ) ), [ '指定商品：杯子（#3）、紅茶（#1）', '' ] ],
				'領取碼'         => [ $both( $c_edit( 'coupon', [ 'claim_method' => 'code', 'claim_code' => 'ABC', 'max_claims' => '20' ], [ 'claim_method' => 'direct' ] ) ), [ '領取碼：ABC／最大領取數：20', '' ] ],
				'改成不限期間'   => [ $both( $c_edit( 'coupon', [ 'schedule_ui_mode' => 'scheduled', 'valid_to' => '2027-02-15T23:59' ], [ 'schedule_ui_mode' => 'always' ] ) ), [ '結束時間：2027-02-15 23:59', '' ] ],
				'打開全站折扣'   => [ $both( $c_edit( 'member_tier', [ 'default_discount_percent' => '10' ], [ 'enable_discount' => true ] ) ), [ '', '全站折扣的百分比：10%' ] ],
				'改成有期限'     => [ $both( $c_edit( 'member_tier', [], [ 'duration_type' => 'period' ] ) ), [ '', '有效時間：12 個月／有效時間的單位：月／啟用自動續約：開／續約方式：消費金額達標／啟用到期自動降級：開／到期後降到哪裡：降到最低等級' ] ],
				'給了一樣的值'   => [ $both( $c_edit( 'discount', [ 'type' => 'nth_item', 'discount_method' => 'percent', 'discount_value' => '10' ], [ 'type' => 'order_amount', 'min_amount' => '900', 'discount_value' => '10' ] ) ), [ '第 1 階「第 1 件」／第 2 階「第 2 件」', '折扣方式：百分比／折扣值：10%' ] ],
				'一起給的不重複' => [ $both( $c_edit( 'member_tier', [ 'default_discount_percent' => '10' ], [ 'enable_discount' => true, 'default_discount_percent' => '5' ] ) ), [ '', '' ] ],
				'只改金額'       => [ $both( $c_edit( 'coupon', [ 'discount_value' => '10' ], [ 'discount_value' => '20' ] ) ), [ '', '' ] ],
			]
		);
	}
);
$c_try(
	'[B7] 核准單靠別的欄位才成立的內容：開單時記下那幾欄，送出前跟當下的表單比，變了就不送、說哪一欄從什麼變成什麼；一樣的照送；沒有經過核准的直接執行不受影響',
	static function () use ( $c_edit, $c_make, $c_form, $c_fake, $c_same, $c_code, $c_text ) {
		$seen = static fn( $card ) => is_array( $card ) ? ( $card[ YSApprovalPreview::STATE_KEY ]['seen'] ?? [] ) : $card->get_error_message();
		$send = static fn( string $kind, array $now, array $changes, array $was, array $seen ) => $c_fake( static fn() => YSCartRecordTools::fill( $c_form( $kind, $now ), $kind, $changes, $was, $seen ) );
		$ten  = [ 'discount_value' => '20' ];
		$gone = $send( 'coupon', [ 'discount_type' => 'percent', 'discount_value' => '10' ], $ten, [ 'discount_value' => '10' ], [ 'discount_type' => 'fixed' ] );
		$same = $send( 'coupon', [ 'discount_type' => 'fixed', 'discount_value' => '10' ], $ten, [ 'discount_value' => '10' ], [ 'discount_type' => 'fixed' ] );
		$val  = $send( 'coupon', [ 'discount_type' => 'fixed', 'discount_value' => '80' ], [ 'discount_type' => 'percent' ], [ 'discount_type' => 'fixed' ], [ 'discount_value' => '50.00' ] );
		$cap  = $send( 'coupon', [ 'discount_type' => 'fixed', 'discount_value' => '50', 'max_discount' => '300' ], [ 'discount_type' => 'percent' ], [ 'discount_type' => 'fixed' ], (array) $seen( $c_edit( 'coupon', [ 'discount_value' => '50' ], [ 'discount_type' => 'percent' ] ) ) );
		$row  = [ // 自動模式直接執行：沒有核准單，列用 AI 上次讀到的比，其他欄位沒有核准單寫過、不用比。
			'section' => YSCartRecordTools::section( 'discount', 99001 ),
			'changes' => [ 'rules[1][discount_value]' => '10' ],
			'remove'  => [],
			'memo'    => [
				'fields' => [ 'rules[1][discount_value]' => [] ],
				'marks'  => [
					'rules[0]' => 'a',
					'rules[1]' => 'b',
				],
			],
		];
		$tier = $send( 'member_tier', [ 'default_discount_percent' => '30' ], [ 'enable_discount' => true ], [ 'enable_discount' => false ], [ 'default_discount_percent' => '10' ] );
		return $c_same(
			[
				'改金額'           => [ $seen( $c_edit( 'coupon', [ 'discount_value' => '10' ], $ten ) ), [ 'discount_type' => 'fixed' ] ],
				'改方式'           => [ $seen( $c_edit( 'coupon', [ 'discount_value' => '50' ], [ 'discount_type' => 'percent' ] ) ), [ 'discount_value' => '50', 'max_discount' => '' ] ],
				'兩個都改'         => [ $seen( $c_edit( 'coupon', [ 'discount_value' => '50' ], [ 'discount_type' => 'percent' ] + $ten ) ), [ 'max_discount' => '' ] ],
				'折扣改方式'       => [ $seen( $c_edit( 'discount', [ 'type' => 'simple' ], [ 'discount_method' => 'percent' ] ) )['max_discount'] ?? '沒有記', '' ],
				'別人加了上限'     => [ $c_code( $cap ), 'ys_mcp_yscart_content_changed' ],
				'給了日期'         => [ $seen( $c_edit( 'coupon', [], [ 'valid_to' => '2027-02-15T23:59' ] ) ), [ 'schedule_ui_mode' => 'always' ] ],
				'改名稱'           => [ $seen( $c_edit( 'coupon', [], [ 'description' => '年節' ] ) ), [] ],
				'打開全站折扣'     => [ $seen( $c_edit( 'member_tier', [ 'default_discount_percent' => '10' ], [ 'enable_discount' => true ] ) ), [ 'default_discount_percent' => '10' ] ],
				'建立時預先填好的' => [ $seen( $c_make( 'credit_campaign', [ 'campaign_name' => '生日禮', 'trigger' => 'birthday', 'fixed_amount' => '100' ] ) ), [ 'expire_days' => '365', 'schedule_ui_mode' => 'always' ] ],
				'類型變了'         => [ [ $c_code( $gone ), $c_text( $gone ) ], [ 'ys_mcp_yscart_content_changed', '核准單上的內容是照「折扣類型」是「固定金額」寫的，後台現在是「百分比」，所以沒有送出。請用 yscart-admin-form-get 重讀一次，再照現在的內容重新送核准。' ] ],
				'沒有變'           => [ $same, true ],
				'數字變了'         => [ [ $c_code( $val ), $c_code( $tier ) ], [ 'ys_mcp_yscart_content_changed', 'ys_mcp_yscart_content_changed' ] ],
				'沒有經過核准'     => [ [ YSCartRowMarks::approved( $row ), YSCartPromotionSeen::approved() ], [ [ 'rules[1]' => 'b' ], [] ] ],
			]
		);
	}
);

$c_types = [ '_types' => [ 'second_half' => '第二件折扣', 'bundle' => '組合價', 'set' => '任選組合價' ] ];
$c_rows  = static fn( $card ): array => is_array( $card ) ? array_map( static fn( string $v ): string => str_replace( "\n", '／', $v ), array_column( $card['rows'], 'value', 'label' ) ) : [ '錯誤' => $card->get_error_message() ];
$c_sum   = static fn( $card, int $length ): string => is_array( $card ) ? mb_substr( (string) $card['summary'], 0, $length ) : $card->get_error_message();
$c_seen  = static fn( $card ) => is_array( $card ) ? ( $card[ YSApprovalPreview::STATE_KEY ]['seen'] ?? [] ) : $card->get_error_message();
$c_try(
	'[B8] 整組賣多少寫「組合售價」、那一件賣多少寫「售價」、折多少照舊只寫金額；只換類型或方式、數字沒改也要寫出來，摘要看得到；類型、方式變了就不送',
	static function () use ( $c_edit, $c_rows, $c_sum, $c_seen, $c_same, $c_types ) {
		$pack = [ 'type' => 'bundle', 'discount_value' => '999', 'min_qty' => '3' ] + $c_types;
		$off  = [ 'type' => 'simple', 'discount_value' => '50' ] + $c_types;
		$val  = static fn( $card ): string => $c_rows( $card )['折扣值'] ?? wp_json_encode( $c_rows( $card ), 320 );
		$into = $c_edit( 'discount', $off, [ 'type' => 'bundle', 'min_qty' => '3' ] );
		$only = $c_edit( 'discount', $pack, [ 'discount_value' => '899' ] );
		$tier = static fn( string $how, array $changes ) => $c_edit( 'discount', [ 'type' => 'nth_item', 'nth_tiers[1][method]' => $how, 'nth_tiers[1][value]' => '99' ], $changes );
		$nth  = static fn( $card ): string => $c_rows( $card )['第 2 階「第 2 件」的數值'] ?? wp_json_encode( $c_rows( $card ), 320 );
		return $c_same(
			[
				'改金額'           => [ $val( $only ), '組合售價 $999 → 組合售價 $899' ],
				'折扣改組合'       => [ $val( $into ), '$50 → 組合售價 $50' ],
				'摘要'             => [ $c_sum( $into, 37 ), '折扣活動 #99001「階梯折扣」：折扣值 $50 → 組合售價 $50、' ],
				'組合改折扣'       => [ $val( $c_edit( 'discount', $pack, [ 'type' => 'order_amount', 'min_amount' => '1000' ] ) ), '組合售價 $999 → $999' ],
				'百分比改售價'     => [ $val( $c_edit( 'discount', [ 'discount_method' => 'percent', 'discount_value' => '15' ] + $pack, [ 'discount_method' => 'fixed' ] ) ), '15% → 組合售價 $15' ],
				'第二件一律百分比' => [ $val( $c_edit( 'discount', [ 'discount_value' => '40' ] + $off, [ 'type' => 'second_half' ] ) ), '$40 → 40%' ],
				'任選與紅配綠'     => [ [ $val( $c_edit( 'discount', [ 'type' => 'set' ] + $pack, [ 'discount_value' => '500' ] ) ), $val( $c_edit( 'discount', [ 'type' => 'cross_category' ] + $pack, [ 'discount_value' => '500' ] ) ) ], [ '組合售價 $999 → 組合售價 $500', '組合售價 $999 → 組合售價 $500' ] ],
				'兩種組合互換'     => [ $c_rows( $c_edit( 'discount', $pack, [ 'type' => 'set' ] ) )['折扣值'] ?? '沒有寫', '沒有寫' ],
				'不再用到'         => [ false !== mb_strpos( $c_rows( $c_edit( 'discount', $pack, [ 'type' => 'gift' ] ) )['跟著不再用到的欄位'] ?? '', '折扣值：組合售價 $999' ), true ],
				'開始用到'         => [ false !== mb_strpos( $c_rows( $c_edit( 'discount', [ 'type' => 'gift' ] + $pack, [ 'type' => 'bundle' ] ) )['跟著開始用到的欄位'] ?? '', '折扣值：組合售價 $999' ), true ],
				'那一件的售價'     => [ $nth( $tier( 'fixed_price', [ 'nth_tiers[1][value]' => '79' ] ) ), '售價 $99 → 售價 $79' ],
				'折多少改成售價'   => [ $nth( $tier( 'fixed', [ 'nth_tiers[1][method]' => 'fixed_price' ] ) ), '$99 → 售價 $99' ],
				'原價的不是金額'   => [ $c_rows( $c_edit( 'discount', [ 'type' => 'nth_item' ], [ 'nth_tiers[0][value]' => '5.5' ] ) )['第 1 階「第 1 件」的數值'] ?? '', '0 → 5.5' ],
				'新的一階'         => [ $c_rows( $tier( 'fixed', [ 'nth_tiers[new1][nth]' => '3', 'nth_tiers[new1][method]' => 'fixed_price', 'nth_tiers[new1][value]' => '199' ] ) )['新增一階「第 3 件」'] ?? '', '第幾件：3／折扣方式：固定售價／數值：售價 $199' ],
				'靠哪幾欄'         => [ $c_seen( $only ), [ 'type' => 'bundle', 'discount_method' => 'fixed', 'simple_fixed_scope' => 'per_item' ] ],
				'第幾階靠哪一欄'   => [ $c_seen( $tier( 'fixed_price', [ 'nth_tiers[1][value]' => '79' ] ) ), [ 'nth_tiers[1][method]' => 'fixed_price' ] ],
				'只改每件或整筆'   => [ $c_seen( $c_edit( 'discount', $off, [ 'simple_fixed_scope' => 'per_order' ] ) )['discount_value'] ?? null, '50' ],
			]
		);
	}
);
$c_loop = [ 'type' => 'simple', 'discount_value' => '50', 'schedule_ui_mode' => 'recurring', 'schedule_mode' => 'monthly' ];
$c_put  = static fn( string $kind, array $now, array $changes, array $seen = [] ) => $c_fake(
	static function () use ( $c_form, $kind, $now, $changes, $seen ) {
		$form = $c_form( $kind, $now );
		$ok   = YSCartRecordTools::fill( $form, $kind, $changes, [], $seen );
		return is_wp_error( $ok ) ? $ok : array_column( $form->pairs(), 1, 0 );
	}
);
$c_try(
	'[B9] 每月循環：核准單寫的跟送出去的一樣；沒給日子寫出會用的；只改起訖日維持每月循環，並說後台看不到；改永久就真的變永久；以前教的 schedule_mode 照樣看得懂',
	static function () use ( $c_edit, $c_put, $c_rows, $c_seen, $c_same, $c_loop ) {
		$off  = [ 'schedule_ui_mode' => 'always', 'schedule_mode' => 'once' ] + $c_loop;
		$date = [ 'start_at' => '2027-01-01T00:00', 'end_at' => '2027-06-30T23:59' ];
		$tell = static fn( $card ): string => implode( '｜', array_filter( is_array( $card ) ? $card['notes'] : [], static fn( string $one ): bool => false !== strpos( $one, '循環' ) || 0 === strpos( $one, '限定期間' ) ) );
		$mode = static function ( $pairs ): string {
			return is_array( $pairs ) ? $pairs['schedule_ui_mode'] . '／' . $pairs['schedule_mode'] . '／' . $pairs['schedule_day_from'] . '～' . $pairs['schedule_day_to'] . '／' . $pairs['start_at'] . '／' . $pairs['end_at'] : $pairs->get_error_message();
		};
		$on   = $c_edit( 'discount', $off, [ 'schedule_ui_mode' => 'recurring' ] );
		$old  = $c_edit( 'discount', $off, [ 'schedule_mode' => 'monthly' ] );
		$end  = $c_edit( 'discount', $c_loop, [ 'end_at' => '2027-06-30T23:59' ] );
		$from = $c_edit( 'discount', [ 'schedule_ui_mode' => 'scheduled', 'schedule_mode' => 'once' ] + $date + $c_loop, [ 'schedule_ui_mode' => 'recurring' ] );
		$stop = $c_edit( 'discount', $date + $c_loop, [ 'schedule_ui_mode' => 'always' ] );
		$once = $c_edit( 'discount', $date + $c_loop, [ 'schedule_mode' => 'once' ] );
		return $c_same(
			[
				'改成每月循環'       => [ array_slice( $c_rows( $on ), 1 ), [ '排程模式' => '永久有效 → 每月循環', '跟著開始用到的欄位' => '每月起始日：1 號／每月結束日：5 號' ] ],
				'送出去的'           => [ $mode( $c_put( 'discount', $off, [ 'schedule_ui_mode' => 'recurring' ] ) ), 'recurring／monthly／1～5／／' ],
				'記下日子'           => [ $c_seen( $on ), [ 'start_at' => '', 'end_at' => '', 'schedule_day_from' => '1', 'schedule_day_to' => '5' ] ],
				'以前的寫法'         => [ [ array_slice( $c_rows( $old ), 1 ), $mode( $c_put( 'discount', $off, [ 'schedule_mode' => 'monthly' ] ) ) ], [ [ '排程模式' => '永久有效 → 每月循環', '跟著開始用到的欄位' => '每月起始日：1 號／每月結束日：5 號' ], 'recurring／monthly／1～5／／' ] ],
				'給了日子'           => [ $c_rows( $c_edit( 'discount', $off, [ 'schedule_ui_mode' => 'recurring', 'schedule_day_from' => '10', 'schedule_day_to' => '15' ] ) )['每月起始日'] ?? '', '1 號 → 10 號' ],
				'只改結束日'         => [ [ array_slice( $c_rows( $end ), 1 ), $tell( $end ) ], [ [ '結束時間' => '（空白） → 2027-06-30 23:59' ], '這個活動是每月循環，後台編輯頁看不到起訖日；到了結束日（2027-06-30 23:59）活動就會停止。' ] ],
				'只改結束日送出'     => [ $mode( $c_put( 'discount', $c_loop, [ 'end_at' => '2027-06-30T23:59' ] ) ), 'recurring／monthly／1～5／／2027-06-30T23:59' ],
				'原本有起訖日'       => [ $tell( $from ), '這個活動是每月循環，後台編輯頁看不到起訖日；開始日（2027-01-01 00:00）之前不會開始，到了結束日（2027-06-30 23:59）活動就會停止。' ],
				'清掉結束日'         => [ $tell( $c_edit( 'discount', [ 'end_at' => '2027-06-30T23:59' ] + $c_loop, [ 'end_at' => '' ] ) ), '' ],
				'起訖日也要比'       => [ array_intersect_key( (array) $c_seen( $from ), $date ), $date ],
				'沒改的那一天也要比' => [ $c_seen( $c_edit( 'discount', $date + $c_loop, [ 'end_at' => '2027-07-31T23:59' ] ) ), [ 'schedule_ui_mode' => 'recurring', 'start_at' => $date['start_at'] ] ],
				'改永久'             => [ array_slice( $c_rows( $stop ), 1 ), [ '排程模式' => '每月循環 → 永久有效', '跟著不再用到的欄位' => '開始時間：2027-01-01 00:00／結束時間：2027-06-30 23:59／每月起始日：1 號／每月結束日：5 號' ] ],
				'改永久送出'         => [ 0 === strpos( $mode( $c_put( 'discount', $date + $c_loop, [ 'schedule_ui_mode' => 'always' ] ) ), 'always／once／' ), true ],
				'不循環有起訖日'     => [ [ $c_rows( $once )['排程模式'] ?? '', $tell( $once ), 0 === strpos( $mode( $c_put( 'discount', $date + $c_loop, [ 'schedule_mode' => 'once' ] ) ), 'scheduled／once／' ) ], [ '每月循環 → 限定期間', '限定期間用的是原本就有的時間：開始時間 2027-01-01 00:00、結束時間 2027-06-30 23:59。', true ] ],
				'不循環沒有起訖日'   => [ $c_rows( $c_edit( 'discount', $c_loop, [ 'schedule_mode' => 'once' ] ) )['排程模式'] ?? '', '每月循環 → 永久有效' ],
				'不是每月循環的照舊' => [ $mode( $c_put( 'discount', $off, [ 'end_at' => '2027-06-30T23:59' ] ) ), 'scheduled／once／1～5／／2027-06-30T23:59' ],
				'開單後起訖日變了'   => [ is_wp_error( $c_put( 'discount', $c_loop, [ 'schedule_mode' => 'once' ], [ 'end_at' => '2027-06-30T23:59' ] ) ), true ],
			]
		);
	}
);
$c_try(
	'[B10] 會員等級的有效時間寫單位；只改單位、數字沒改也寫出來；單位變了就不送。已經選了、後台清單沒列的商品寫商品名稱',
	static function () use ( $c_edit, $c_rows, $c_seen, $c_same ) {
		$set  = [ 'duration_type' => 'period' ];
		$less = $c_edit( 'member_tier', $set, [ 'duration_months' => '6' ] );
		$unit = $c_edit( 'member_tier', $set, [ 'duration_unit' => 'days' ] );
		$gone = $c_edit( 'discount', [ 'apply_scope' => 'products', 'apply_product_ids[]' => [ '1', '4' ], '_more' => [ 4 => '已選項目 #4（目前不在清單）' ] ], [ 'apply_product_ids[]' => [ '1' ] ] );
		return $c_same(
			[
				'改數字'   => [ $c_rows( $less )['有效時間'] ?? '', '12 個月 → 6 個月' ],
				'只改單位' => [ array_slice( $c_rows( $unit ), 1 ), [ '有效時間' => '12 個月 → 12 天', '有效時間的單位' => '月 → 天' ] ],
				'年'       => [ $c_rows( $c_edit( 'member_tier', $set, [ 'duration_months' => '2', 'duration_unit' => 'years' ] ) )['有效時間'] ?? '', '12 個月 → 2 年' ],
				'靠哪一欄' => [ [ $c_seen( $less ), $c_seen( $unit ) ], [ [ 'duration_unit' => 'months' ], [ 'duration_months' => '12' ] ] ],
				'沒列的'   => [ $c_rows( $gone )['指定商品'] ?? '', '少掉：涼杯（#4）' ],
			]
		);
	}
);
$c_try(
	'[B11] 原本是限定期間、把日期都清掉：核准單多寫一列「排程模式：限定期間 → 永久有效」；還剩一個日期、每月循環的不寫；開單後有人補了另一個日期就不送',
	static function () use ( $c_edit, $c_form, $c_fake, $c_same, $c_code ) {
		$row  = static fn( $card ): array => is_array( $card ) ? [ (string) ( array_column( $card['rows'], 'value', 'label' )['排程模式'] ?? '' ), false !== mb_strpos( $card['summary'], '排程模式 限定期間 → 永久有效' ) ] : [ $card->get_error_message(), false ];
		$seen = static fn( $card ) => is_array( $card ) ? ( $card[ YSApprovalPreview::STATE_KEY ]['seen'] ?? [] ) : $card->get_error_message();
		$says = [ '限定期間 → 永久有效', true ];
		$none = [ '', false ];
		$end  = [ 'type' => 'simple', 'schedule_ui_mode' => 'scheduled', 'end_at' => '2030-06-30T23:59' ];
		$both = [ 'start_at' => '2030-06-01T00:00' ] + $end;
		$off  = [ 'end_at' => '' ];
		$late = $c_fake( static fn() => YSCartRecordTools::fill( $c_form( 'discount', $both ), 'discount', $off, [ 'end_at' => '2030-06-30T23:59' ], $seen( $c_edit( 'discount', $end, $off ) ) ) );
		return $c_same(
			[
				'只有結束日'     => [ $row( $c_edit( 'discount', $end, $off ) ), $says ],
				'兩個都清'       => [ $row( $c_edit( 'discount', $both, [ 'start_at' => '' ] + $off ) ), $says ],
				'優惠券'         => [ $row( $c_edit( 'coupon', [ 'schedule_ui_mode' => 'scheduled', 'valid_from' => '2030-06-01T00:00' ], [ 'valid_from' => '' ] ) ), $says ],
				'購物金規則'     => [ $row( $c_edit( 'credit_rule', [ 'schedule_ui_mode' => 'scheduled', 'end_at' => '2030-06-01T00:00' ], $off ) ), $says ],
				'還剩開始日'     => [ $row( $c_edit( 'discount', $both, $off ) ), $none ],
				'每月循環'       => [ $row( $c_edit( 'discount', [ 'schedule_ui_mode' => 'recurring', 'schedule_mode' => 'monthly' ] + $end, $off ) ), $none ],
				'只改名稱'       => [ $row( $c_edit( 'discount', $end, [ 'title' => 'B' ] ) ), $none ],
				'本來就沒有日期' => [ $row( $c_edit( 'discount', [ 'type' => 'simple', 'schedule_ui_mode' => 'scheduled' ], [ 'title' => 'B' ] ) ), $none ],
				'記下來比的'     => [ $seen( $c_edit( 'discount', $end, $off ) ), [ 'schedule_ui_mode' => 'scheduled', 'start_at' => '' ] ],
				'有人補了開始日' => [ $c_code( $late ), 'ys_mcp_yscart_content_changed' ],
			]
		);
	}
);
$c_try(
	'[B12] 1e1、+5、007、.5 這些 YS CART 收的寫法：核准單寫一般的數字，第幾條的名稱也是；代碼不動；送出去的還是原來給的',
	static function () use ( $c_edit, $c_make, $c_form, $c_fake, $c_same, $c_steps ) {
		$row  = static fn( $card, string $label ): string => is_array( $card ) ? str_replace( "\n", '／', (string) ( array_column( $card['rows'], 'value', 'label' )[ $label ] ?? '沒有這一列：' . implode( '、', array_column( $card['rows'], 'label' ) ) ) ) : $card->get_error_message();
		$step = $c_edit( 'discount', [ 'type' => 'step_discount', '_rules' => $c_steps ], [ 'rules[new1][threshold_qty]' => '1e1', 'rules[new1][discount_value]' => '+5' ] );
		$loop = $c_make( 'discount', [ 'title' => 'A', 'type' => 'simple', 'discount_value' => '5e1', 'schedule_ui_mode' => 'recurring', 'schedule_day_from' => '1e1', 'schedule_day_to' => '15.0', 'priority' => '007' ] );
		$form = $c_form( 'discount', [ 'type' => 'buy_x_get_y' ] );
		$c_fake( static fn() => YSCartRecordTools::fill( $form, 'discount', [ 'bxgy_rules[0][threshold_qty]' => '1e1' ], [ 'bxgy_rules[0][threshold_qty]' => '2' ] ) );
		return $c_same(
			[
				'買幾件'       => [ $row( $c_edit( 'discount', [ 'type' => 'buy_x_get_y' ], [ 'bxgy_rules[0][threshold_qty]' => '1e1' ] ), '第 1 階「買 2 送 1」的買幾件' ), '2 → 10' ],
				'新的一條'     => [ 1 === preg_match( '#^門檻金額：（空白）／|門檻數量：10／折扣值：\$5／#u', $row( $step, '新增一條規則「滿 10 件」' ) ), true ],
				'第幾件'       => [ $row( $c_edit( 'discount', [ 'type' => 'nth_item' ], [ 'nth_tiers[1][nth]' => '3e0' ] ), '第 2 階「第 2 件」的第幾件' ), '2 → 3' ],
				'每月幾號'     => [ [ $row( $loop, '每月起始日' ), $row( $loop, '每月結束日' ) ], [ '10 號', '15 號' ] ],
				'金額與排序'   => [ [ $row( $loop, '折扣值' ), $row( $loop, '優先順序' ) ], [ '$50', '7' ] ],
				'百分比'       => [ $row( $c_edit( 'coupon', [ 'discount_type' => 'percent', 'discount_value' => '10' ], [ 'discount_value' => '.5' ] ), '折扣值' ), '10% → 0.5%' ],
				'商品編號'     => [ false !== mb_strpos( $row( $c_edit( 'discount', [ 'type' => 'gift', 'gift_mode' => 'tiered', '_rules' => [ [ '1500', '', 'fixed', '', '1' ] ] ], [ 'rules[new1][threshold_amount]' => '3e3', 'rules[new1][gift_product_id]' => '3.0' ] ), '新增一條規則「滿 $3,000」' ), '贈品：杯子（#3）' ), true ],
				'負數'         => [ $row( $c_edit( 'discount', [ 'type' => 'simple' ], [ 'priority' => '-5' ] ), '優先順序' ), '10 → -5' ],
				'優惠券代碼'   => [ $row( $c_edit( 'coupon', [], [ 'code' => '1e1' ] ), '優惠券代碼' ), 'NEWYEAR → 1e1' ],
				'送出去的'     => [ $form->field( 'bxgy_rules[0][threshold_qty]' )['value'] ?? null, '1e1' ],
			]
		);
	}
);

echo "== C 建立的核准單 ==\n";
$c_try(
	'[C1] 折扣：給的欄位寫名稱，同一列合成一段；預先填好的只列這個類型用得到的；註明建立後是停用',
	static function () use ( $c_make, $c_card, $c_same ) {
		$s = $c_make( 'discount', [ 'title' => '夏季', 'type' => 'step_discount', 'rules[0][threshold_amount]' => '500', 'rules[0][discount_value]' => '30', 'rules[new1][threshold_amount]' => '1000', 'rules[new1][discount_method]' => 'percent', 'rules[new1][discount_value]' => '8' ] );
		$b = $c_make( 'discount', [ 'title' => '買二送一', 'type' => 'buy_x_get_y' ] );
		return $c_same(
			[
				'階梯折扣' => [ $c_card( $s ), "新增折扣活動「夏季」：第 1 條規則「滿 \$500」、新增一條規則「滿 \$1,000」、折扣類型 階梯折扣（多階門檻匹配最高階）、活動名稱 夏季\n第 1 條規則「滿 \$500」＝門檻金額：\$500／折扣值：\$30／其他欄位用預設值：折扣方式 固定金額\n新增一條規則「滿 \$1,000」＝門檻金額：\$1,000／折扣方式：百分比／折扣值：8%\n折扣類型＝階梯折扣（多階門檻匹配最高階）\n活動名稱＝夏季\n其他欄位（預先填好的，沒列的是空白或沒勾）＝顯示於購物車頁：開／適用範圍：全部商品／優先順序：10／排程模式：永久有效" ],
				'買二送一' => [ $c_card( $b ), "新增折扣活動「買二送一」：折扣類型 買 X 送 Y、活動名稱 買二送一\n折扣類型＝買 X 送 Y\n活動名稱＝買二送一\n其他欄位（預先填好的，沒列的是空白或沒勾）＝顯示於購物車頁：開／第 1 階「買 2 送 1」的買幾件：2／第 1 階「買 2 送 1」的送幾件：1／適用範圍：全部商品／優先順序：10／排程模式：永久有效" ],
				'說明'     => [ in_array( '建立後是停用的，確認內容後要另外啟用。', $b['notes'] ?? [], true ), true ],
			]
		);
	}
);
$c_try(
	'[C2] 其他五種：優惠券、加價購、購物金活動、購物金事件規則、會員等級',
	static function () use ( $c_make, $c_card, $c_same ) {
		return $c_same(
			[
				'優惠券'     => [ $c_card( $c_make( 'coupon', [ 'code' => 'SPRING', 'discount_type' => 'percent', 'discount_value' => '20', 'min_amount' => '1500', 'max_discount' => '300', 'valid_from' => '2027-03-01T00:00' ] ) ), "新增優惠券「SPRING」：折扣值 20%、最低消費金額 \$1,500、折扣上限 \$300、折扣類型 百分比、開始時間 2027-03-01 00:00、排程模式 限定期間、優惠券代碼 SPRING\n折扣值＝20%\n最低消費金額＝\$1,500\n折扣上限＝\$300\n折扣類型＝百分比\n開始時間＝2027-03-01 00:00\n排程模式＝限定期間\n優惠券代碼＝SPRING\n其他欄位（預先填好的，沒列的是空白或沒勾）＝領取方式：直接領取" ],
				'加價購'     => [ $c_card( $c_make( 'addon_campaign', [ 'title' => '加購杯子', 'trigger_type' => 'amount', 'trigger_amount' => '1000', 'addon_items[new1][product_id]' => '3', 'addon_items[new1][variant_id]' => '12', 'addon_items[new1][addon_price]' => '99', 'addon_items[new1][original_price]' => '250' ] ) ), "新增加價購活動「加購杯子」：新增一個加價購商品「杯子（白色）」、觸發金額 \$1,000、觸發條件 滿額觸發、活動名稱 加購杯子\n新增一個加價購商品「杯子（白色）」＝商品：杯子（#3）／規格：白色（#12）／加價購價格：\$99／原價：\$250／其他欄位用預設值：最大數量 1、啟用 開\n觸發金額＝\$1,000\n觸發條件＝滿額觸發\n活動名稱＝加購杯子\n其他欄位（預先填好的，沒列的是空白或沒勾）＝排程模式：永久有效" ],
				'購物金活動' => [ $c_card( $c_make( 'credit_campaign', [ 'campaign_name' => '加碼', 'campaign_type' => 'bonus', 'bonus_amount' => '50', 'min_order_amount' => '500' ] ) ), "新增購物金活動「加碼」：固定加碼金額（\$） \$50、最低消費（\$） \$500、活動類型 固定加碼、活動名稱 加碼\n固定加碼金額（\$）＝\$50\n最低消費（\$）＝\$500\n活動類型＝固定加碼\n活動名稱＝加碼\n其他欄位（預先填好的，沒列的是空白或沒勾）＝觸發條件：訂單付款／排程模式：永久有效" ],
				'事件規則'   => [ $c_card( $c_make( 'credit_rule', [ 'campaign_name' => '生日禮', 'fixed_amount' => '200' ] ) ), "新增購物金事件規則「生日禮」：贈送金額 \$200、活動名稱 生日禮\n贈送金額＝\$200\n活動名稱＝生日禮\n其他欄位（預先填好的，沒列的是空白或沒勾）＝入帳後有效天數：90 天／優先順序：0／排程模式：永久有效" ],
				'會員等級'   => [ $c_card( $c_make( 'member_tier', [ 'name' => '鑽石', 'upgrade_amount' => '20000', 'enable_discount' => true, 'default_discount_percent' => '8' ] ) ), "新增會員等級「鑽石」：升級門檻金額 \$20,000、全站折扣的百分比 8%、全站折扣 開、等級名稱 鑽石\n升級門檻金額＝\$20,000\n全站折扣的百分比＝8%\n全站折扣＝開\n等級名稱＝鑽石\n其他欄位（預先填好的，沒列的是空白或沒勾）＝升級計算方式：歷史累計消費／有效期類型：永久" ],
			]
		);
	}
);

$c_try(
	'[C3] 優惠券沒有給代碼：後台每次打開都是新的亂數，核准單不寫讀到的那一個，也不拿它比（不然永遠送不出去）',
	static function () use ( $c_make, $c_card, $c_same ) {
		$card = $c_make( 'coupon', [ 'discount_type' => 'fixed', 'discount_value' => '50' ] );
		return $c_same(
			[
				'核准單' => [ $c_card( $card ), "新增優惠券：折扣值 \$50、折扣類型 固定金額\n折扣值＝\$50\n折扣類型＝固定金額\n其他欄位（預先填好的，沒列的是空白或沒勾）＝優惠券代碼：由後台自動產生，建立後才知道／最低消費金額：\$0／排程模式：永久有效／領取方式：直接領取" ],
				'記下的' => [ $card[ YSApprovalPreview::STATE_KEY ]['seen'] ?? null, [ 'min_amount' => '0', 'schedule_ui_mode' => 'always', 'claim_method' => 'direct' ] ],
			]
		);
	}
);

$c_try(
	'[C4] 折扣：建立組合價、第 N 件售價、每月循環，寫法跟修改一樣；沒給日子寫出會用的',
	static function () use ( $c_make, $c_rows, $c_sum, $c_seen, $c_same, $c_types ) {
		$pack = $c_make( 'discount', [ 'title' => '三件組', 'type' => 'bundle', 'min_qty' => '3', 'discount_value' => '999' ], $c_types );
		$nth  = $c_make( 'discount', [ 'title' => '第二件', 'type' => 'nth_item', 'nth_tiers[1][method]' => 'fixed_price', 'nth_tiers[1][value]' => '99' ] );
		$loop = $c_make( 'discount', [ 'title' => '每月', 'type' => 'simple', 'discount_value' => '50', 'schedule_ui_mode' => 'recurring', 'end_at' => '2027-06-30T23:59' ] );
		$rest = '其他欄位（預先填好的，沒列的是空白或沒勾）';
		return $c_same(
			[
				'組合價'     => [ [ $c_rows( $pack )['折扣值'] ?? '', $c_sum( $pack, 25 ) ], [ '組合售價 $999', '新增折扣活動「三件組」：折扣值 組合售價 $999' ] ],
				'第二件'     => [ $c_rows( $nth )['第 2 階「第 2 件」'] ?? '', '折扣方式：固定售價／數值：售價 $99／其他欄位用預設值：第幾件 2' ],
				'每月循環'   => [ [ $c_rows( $loop )['排程模式'] ?? '', false !== strpos( $c_rows( $loop )[ $rest ] ?? '', '每月起始日：1 號／每月結束日：5 號' ), isset( $c_rows( $loop )['每月循環的設定'] ) ], [ '每月循環', true, false ] ],
				'說明'       => [ in_array( '這個活動是每月循環，後台編輯頁看不到起訖日；到了結束日（2027-06-30 23:59）活動就會停止。', is_array( $loop ) ? $loop['notes'] : [], true ), true ],
				'靠哪幾欄'   => [ array_intersect_key( (array) $c_seen( $loop ), [ 'schedule_day_from' => 1, 'schedule_day_to' => 1 ] ), [ 'schedule_day_from' => '1', 'schedule_day_to' => '5' ] ],
			]
		);
	}
);

echo "== D 沒有讀過 ==\n";
$c_try(
	'[D1] 修改：沒讀過的不開核准單，請 AI 先讀那一筆；建立：開核准單時才要先讀，直接執行的不用；分類照舊不用先讀',
	static function () use ( $c_fake, $c_code, $c_text, $c_has, $c_same ) {
		return $c_fake(
			static function () use ( $c_code, $c_text, $c_has, $c_same ) {
				$in   = [ 'kind' => 'discount', 'id' => 99002, 'changes' => [ 'title' => '新的' ], 'expected' => [ 'title' => '沒讀過的' ] ];
				$edit = YSCartRecordTools::validate_update( $in );
				YSCartFormMemo::forget_rows( YSCartRecordTools::section( 'coupon', 0 ) );
				$new  = [ 'kind' => 'coupon', 'fields' => [ 'code' => 'A', 'discount_type' => 'free_shipping', 'max_claims' => '5' ] ];
				$card = YSCartRecordTools::preview_create( $new );
				$cat  = YSCartRecordTools::validate_update( [ 'kind' => 'category', 'id' => 1, 'changes' => [ 'name' => '茶' ], 'expected' => [ 'name' => '飲料' ] ] );
				$show = YSCartRecordTools::preview_update( [ 'kind' => 'category', 'id' => 1, 'changes' => [ 'name' => '茶' ], 'expected' => [ 'name' => '飲料' ] ] );
				return $c_same(
					[
						'修改'         => [ [ $c_code( $edit ), $c_has( $c_text( $edit ), [ '先用 yscart-admin-form-get（kind=discount，id=99002）讀一次', '已經核准的不用重新核准' ] ) ], [ 'ys_mcp_yscart_read_first', true ] ],
						'建立的檢查'   => [ YSCartRecordTools::validate_create( $new ), true ],
						'建立的核准單' => [ [ $c_code( $card ), $c_has( $c_text( $card ), [ '先用 yscart-admin-form-get（kind=coupon，id=0）讀一次' ] ), YSApprovalPreview::no_ticket( $card ) ], [ 'ys_mcp_yscart_read_first', true, true ] ],
						'其他錯誤'     => [ [ YSApprovalPreview::no_ticket( new \WP_Error( 'x', 'y' ) ), YSApprovalPreview::no_ticket( [ 'summary' => '' ] ) ], [ false, false ] ],
						'分類'         => [ [ $cat, $show['summary'] ?? '' ], [ true, '商品分類 #1「飲料」：改 name' ] ],
					]
				);
			}
		);
	}
);

echo "== E 送核准前就擋 ==\n";
$c_try(
	'[E1] 表單上沒有的欄位、選項不在清單上的值、後台不能改的欄位、既有規則的贈品：都不開核准單，說哪裡、為什麼、怎麼辦',
	static function () use ( $c_edit, $c_make, $c_code, $c_text, $c_has, $c_same, $c_steps ) {
		$set = [ 'type' => 'step_discount', '_rules' => $c_steps ];
		$got = [
			'沒有這一欄'     => [ $c_edit( 'discount', $set, [ 'discount_rate' => '5' ] ), 'ys_mcp_yscart_field_missing', [ '「discount_rate」', 'yscart-admin-form-get' ] ],
			'沒有這種列'     => [ $c_make( 'coupon', [ 'code' => 'A', 'rules[new1][threshold_amount]' => '5' ] ), 'ys_mcp_yscart_field_missing', [ '「rules[new1][threshold_amount]」' ] ],
			'選項'           => [ $c_edit( 'discount', $set, [ 'apply_scope' => 'brand' ] ), 'ys_mcp_yscart_bad_choice', [ '「適用範圍」', '「brand」', 'products（指定商品）' ] ],
			'勾選清單'       => [ $c_edit( 'discount', $set, [ 'tier_ids[]' => [ '1', '9' ] ] ), 'ys_mcp_yscart_bad_choice', [ '「限定會員等級」', '「9」', '剛新增的，先用 yscart-admin-form-get 重讀一次' ] ],
			'後台不能改'     => [ $c_edit( 'discount', $set, [ 'max_uses_per_customer' => '2' ] ), 'ys_mcp_yscart_field_disabled', [ '「每位顧客累計可享用次數」', '不能改' ] ],
			'既有規則的贈品' => [ $c_edit( 'discount', [ 'type' => 'gift', 'gift_mode' => 'tiered', '_rules' => [ [ '1500', '', '', '', '3' ] ] ], [ 'rules[0][gift_product_id]' => '1' ] ), 'ys_mcp_yscart_field_not_allowed', [ '「第 1 條規則「滿 $1,500」的贈品」', '新增一條' ] ],
		];
		$bad = [];
		foreach ( $got as $name => [ $r, $code, $parts ] ) {
			$bad[ $name ] = [ [ $c_code( $r ), $c_has( $c_text( $r ), $parts ) ? true : $c_text( $r ) ], [ $code, true ] ];
		}
		return $c_same( $bad );
	}
);

/** 一種優惠、現在的值、要改的（或建立時給的）→ [ 錯誤代碼, 錯誤說明 ]；沒有擋是 [ '', '' ]。 */
$c_no = static function ( string $kind, array $set, array $changes, bool $new = false ) use ( $c_edit, $c_make, $c_code, $c_text ): array {
	$r = $new ? $c_make( $kind, $changes, $set ) : $c_edit( $kind, $set, $changes );
	return is_wp_error( $r ) ? [ $c_code( $r ), $c_text( $r ) ] : [ '', '' ];
};
$c_try(
	'[E2] 數字：YS CART 不收的、會悄悄存成別的數字的，開單之前就擋，說那一格要給什麼；YS CART 收的照樣開單',
	static function () use ( $c_no, $c_same ) {
		$simple = [ 'type' => 'simple' ];
		$loop   = [ 'schedule_ui_mode' => 'recurring', 'schedule_mode' => 'monthly' ] + $simple;
		$bad    = 'ys_mcp_yscart_bad_number';
		$got    = [];
		foreach (
			[
				'千分位'             => [ $c_no( 'discount', $simple, [ 'discount_value' => '1,000' ] ), [ $bad, '「折扣值」（discount_value）要給 0 以上的數字，只寫數字（例如 1000 或 99.5），不要加逗號、%、$ 或其他文字；這次給的是「1,000」。這次沒有送出。' ] ],
				'百分號'             => [ $c_no( 'coupon', [ 'discount_type' => 'percent' ], [ 'discount_value' => '20%' ] )[0], $bad ],
				'負數'               => [ $c_no( 'coupon', [], [ 'min_amount' => '-5' ] )[0], $bad ],
				'全形'               => [ $c_no( 'coupon', [], [ 'discount_value' => '５０' ] )[0], $bad ],
				'件數有小數'         => [ $c_no( 'discount', [ 'type' => 'buy_x_get_y' ], [ 'bxgy_rules[0][threshold_qty]' => '5.5' ] ), [ $bad, '「第 1 階「買 2 送 1」的買幾件」（bxgy_rules[0][threshold_qty]）要給 0 以上的整數，只寫數字（例如 3），不要加逗號、%、$ 或其他文字；這次給的是「5.5」。這次沒有送出。' ] ],
				'新的一列'           => [ $c_no( 'discount', [ 'type' => 'step_discount', '_rules' => [ [ '500', '', 'fixed', '30' ] ] ], [ 'rules[new1][threshold_amount]' => '1,000', 'rules[new1][discount_value]' => '50' ] )[1], '「門檻金額」（rules[new1][threshold_amount]）要給 0 以上的數字，只寫數字（例如 1000 或 99.5），不要加逗號、%、$ 或其他文字；這次給的是「1,000」。這次沒有送出。' ],
				'建立也一樣'         => [ $c_no( 'discount', [], [ 'title' => 'A', 'type' => 'order_amount', 'min_amount' => '1,000', 'discount_value' => '50' ], true )[0], $bad ],
				'倍率最多兩位小數'   => [ $c_no( 'credit_campaign', [], [ 'multiplier' => '1e1' ] ), [ $bad, '「倍率」（multiplier）要給 0 以上的數字，最多兩位小數，只寫數字（例如 1000 或 99.5），不要加逗號、%、$ 或其他文字；這次給的是「1e1」。這次沒有送出。' ] ],
				'購物金的天數'       => [ $c_no( 'credit_rule', [ 'event_type' => 'register' ], [ 'expire_days' => '1e1' ] )[0], $bad ],
				'加價購的件數'       => [ [ $c_no( 'addon_campaign', [ 'trigger_type' => 'qty' ], [ 'trigger_qty' => '1e1' ] )[0], $c_no( 'addon_campaign', [ 'trigger_type' => 'qty' ], [ 'trigger_qty' => ' 3' ] )[0] ], [ $bad, '' ] ],
				'加價購價格'         => [ $c_no( 'addon_campaign', [ '_items' => [ [ '3', '', '99', '250' ] ] ], [ 'addon_items[0][addon_price]' => '88.125' ] )[0], $bad ],
				'會員等級會變成 1'   => [ $c_no( 'member_tier', [], [ 'upgrade_amount' => '10,000' ] )[0], $bad ],
				'優先順序會變成 1'   => [ $c_no( 'discount', $simple, [ 'priority' => '1,000' ] ), [ $bad, '「優先順序」（priority）要給整數，只寫數字（例如 3），不要加逗號、%、$ 或其他文字；這次給的是「1,000」。這次沒有送出。' ] ],
				'贈品編號'           => [ $c_no( 'discount', [ 'type' => 'gift', 'gift_mode' => 'pick_one', '_rules' => [ [ '', '', '', '', '3' ] ] ], [ 'rules[new1][gift_product_id]' => '杯子' ] ), [ $bad, '「贈品」（rules[new1][gift_product_id]）要給商品編號，只寫數字（例如 3）；這次給的是「杯子」。這次沒有送出。' ] ],
				'每月幾號'           => [ $c_no( 'discount', $loop, [ 'schedule_day_to' => '32' ] ), [ $bad, '「每月結束日」（schedule_day_to）要給 1～31 的整數；這次給的是「32」。每月循環的日子不對時，YS CART 不會存成每月循環，活動會變成一直有效。這次沒有送出。' ] ],
				'每月幾號不能空白'   => [ $c_no( 'discount', $loop, [ 'schedule_day_to' => '' ] )[1], '「每月結束日」（schedule_day_to）要給 1～31 的整數；這次給的是空白。每月循環的日子不對時，YS CART 不會存成每月循環，活動會變成一直有效。這次沒有送出。' ],
				'改成循環時 0 號'    => [ $c_no( 'discount', $simple, [ 'schedule_ui_mode' => 'recurring', 'schedule_day_from' => '0' ] )[0], $bad ],
				'一般數字'           => [ $c_no( 'discount', $simple, [ 'discount_value' => '99.50' ] )[0], '' ],
				'數字型別'           => [ $c_no( 'discount', $simple, [ 'discount_value' => 1000, 'priority' => 5 ] )[0], '' ],
				'YS CART 收的寫法'   => [ [ $c_no( 'discount', $simple, [ 'discount_value' => '1e2' ] )[0], $c_no( 'discount', $simple, [ 'discount_value' => ' 50' ] )[0], $c_no( 'discount', $simple, [ 'priority' => '-5' ] )[0], $c_no( 'credit_campaign', [], [ 'multiplier' => '1.25' ] )[0] ], [ '', '', '', '' ] ],
				'清空'               => [ $c_no( 'discount', [ 'max_discount' => '300' ] + $simple, [ 'max_discount' => '' ] )[0], '' ],
				'代碼、名稱不用是數字' => [ $c_no( 'coupon', [ 'claim_method' => 'code', 'claim_code' => 'A' ], [ 'code' => '1,000', 'claim_code' => '20OFF' ] )[0], '' ],
			] as $name => $pair
		) {
			$got[ $name ] = $pair;
		}
		return $c_same( $got );
	}
);
$c_try(
	'[E3] 兩個排程欄位互相矛盾、輸碼領取沒有領取碼、加價購新的一列沒有商品：開單之前就擋，說要給什麼',
	static function () use ( $c_no, $c_same, $c_put, $c_code, $c_loop, $c_fake ) {
		$simple = [ 'type' => 'simple' ];
		$need   = 'ys_mcp_yscart_missing_value';
		$code   = '「領取方式」是「輸碼領取」時要給「領取碼」（claim_code），顧客要輸入它才領得到；可以跟優惠券代碼一樣。這次沒有送出。';
		$item   = '新增加價購商品要給是哪一個商品（addon_items[new1][product_id]，商品編號）；沒有給的話 YS CART 會整列略過。這次沒有送出。';
		$clash  = [ 'ys_mcp_invalid_input', 'schedule_ui_mode（always）跟 schedule_mode（monthly）互相矛盾。請只給 schedule_ui_mode（排程模式），schedule_mode 會自動跟著改。這次沒有送出。' ];
		$raw    = $c_fake( static fn() => YSCartRecordTools::create( [ 'kind' => 'discount', 'fields' => [ 'title' => 'A', 'schedule_ui_mode' => 'always', 'schedule_mode' => 'monthly' ] ] ) );
		return $c_same(
			[
				'矛盾'               => [ $c_no( 'discount', $simple, [ 'schedule_ui_mode' => 'always', 'schedule_mode' => 'monthly' ] ), $clash ],
				'建立時矛盾'         => [ $c_no( 'discount', [], [ 'title' => 'A', 'schedule_ui_mode' => 'always', 'schedule_mode' => 'monthly' ], true ), $clash ],
				'沒有這種循環'       => [ $c_no( 'discount', $simple, [ 'schedule_mode' => 'weekly' ] ), [ 'ys_mcp_invalid_input', 'schedule_mode 沒有「weekly」這個選項。請只給 schedule_ui_mode（排程模式），schedule_mode 會自動跟著改。這次沒有送出。' ] ],
				'直接執行也擋'       => [ $c_code( $raw ), 'ys_mcp_invalid_input' ],
				'一致的不擋'         => [ $c_no( 'discount', $simple, [ 'schedule_ui_mode' => 'recurring', 'schedule_mode' => 'monthly' ] ), [ '', '' ] ],
				'改成輸碼領取'       => [ $c_no( 'coupon', [], [ 'claim_method' => 'code' ] ), [ $need, $code ] ],
				'清掉領取碼'         => [ $c_no( 'coupon', [ 'claim_method' => 'code', 'claim_code' => 'A' ], [ 'claim_code' => ' ' ] ), [ $need, $code ] ],
				'建立'               => [ $c_no( 'coupon', [], [ 'code' => 'A', 'discount_value' => '50', 'claim_method' => 'code' ], true ), [ $need, $code ] ],
				'有給'               => [ $c_no( 'coupon', [], [ 'claim_method' => 'code', 'claim_code' => 'A' ] ), [ '', '' ] ],
				'以前就沒有、沒動到' => [ $c_no( 'coupon', [ 'claim_method' => 'code' ], [ 'discount_value' => '60' ] ), [ '', '' ] ],
				'沒有商品'           => [ $c_no( 'addon_campaign', [], [ 'addon_items[new1][addon_price]' => '99' ] ), [ $need, $item ] ],
				'商品給 0'           => [ $c_no( 'addon_campaign', [], [ 'title' => 'A', 'addon_items[new1][product_id]' => '0', 'addon_items[new1][addon_price]' => '99' ], true ), [ $need, $item ] ],
				'第幾件沒有給'       => [ $c_no( 'discount', [ 'type' => 'nth_item' ], [ 'nth_tiers[new1][method]' => 'fixed', 'nth_tiers[new1][value]' => '50' ] ), [ $need, '新增一階要給是第幾件（nth_tiers[new1][nth]，1 以上的整數）；沒有給的話 YS CART 會整列略過。這次沒有送出。' ] ],
				'既有的一列'         => [ $c_no( 'addon_campaign', [ '_items' => [ [ '3', '', '99', '250' ] ] ], [ 'addon_items[0][addon_price]' => '88' ] ), [ '', '' ] ],
				'送出前也看'         => [ [ $c_code( $c_put( 'coupon', [], [ 'claim_method' => 'code' ] ) ), $c_code( $c_put( 'addon_campaign', [], [ 'addon_items[new1][addon_price]' => '99' ] ) ), $c_code( $c_put( 'discount', $c_loop, [ 'schedule_day_from' => '0' ] ) ) ], [ $need, $need, 'ys_mcp_yscart_bad_number' ] ],
			]
		);
	}
);
$c_try(
	'[E4] 商品選單滿 500 個、要選的不在裡面：說後台只列前 500 個、改用分類，不叫 AI 重讀；沒有這個商品直接說；選單沒滿的照舊請 AI 重讀',
	static function () use ( $c_no, $c_same ) {
		$more = [ '_more' => array_combine( range( 5, 501 ), array_map( static fn( int $id ): string => "商品 {$id}", range( 5, 501 ) ) ) ]; // 加上原本的 3 個，剛好 500 個。
		$some = [ '_more' => array_slice( $more['_more'], 0, 100, true ) ];
		$over = [ 'apply_product_ids[]' => [ '4' ], '_more' => [ 4 => '已選項目 #4（目前不在清單）' ] + $more['_more'] ];
		$set  = [ 'type' => 'simple', 'apply_scope' => 'products' ];
		$pick = [ 'apply_product_ids[]' => [ '1', '4' ] ];
		return $c_same(
			[
				'滿了'           => [ $c_no( 'discount', $more + $set, $pick ), [ 'ys_mcp_yscart_bad_choice', '「指定商品」的選單裡沒有涼杯（#4）。YS CART 後台這一格只列上架與隱藏的商品裡、照名稱排在前 500 個的，搜尋也只找這 500 個，所以在後台一樣選不到，重讀也不會出現。請問使用者要不要改用「指定分類」（apply_category_ids[]）選它所在的分類，或改選清單上有的商品。這次沒有送出。' ] ],
				'沒有分類可以換' => [ $c_no( 'coupon', $more, [ 'product_ids[]' => [ '4' ] ] )[1], '「指定商品」的選單裡沒有涼杯（#4）。YS CART 後台這一格只列上架與隱藏的商品裡、照名稱排在前 500 個的，搜尋也只找這 500 個，所以在後台一樣選不到，重讀也不會出現。請改選清單上有的商品。這次沒有送出。' ],
				'讀過之後才上架' => [ [ false !== strpos( $c_no( 'discount', $more + $set, [ 'apply_product_ids[]' => [ '900' ] ] )[1], '共 500 個。選項是照上次讀到的表單；剛新增的，先用 yscart-admin-form-get 重讀一次再送。' ), false !== strpos( $c_no( 'discount', $more + $set, [ 'apply_product_ids[]' => [ '4', '900' ] ] )[1], '選單裡沒有涼杯（#4）。YS CART' ) ], [ true, true ] ],
				'沒有這個商品'   => [ $c_no( 'discount', $more + $set, [ 'apply_product_ids[]' => [ '1', '777' ] ] ), [ 'ys_mcp_yscart_bad_choice', '「指定商品」找不到商品 #777，請先用 yscart-products-list 查商品編號。這次沒有送出。' ] ],
				'多的是已經選的' => [ [ $c_no( 'discount', $over + $set, [ 'apply_product_ids[]' => [ '4', '777' ] ] )[0], $c_no( 'discount', $over + $set, [ 'apply_product_ids[]' => [ '4', '1' ] ] ) ], [ 'ys_mcp_yscart_bad_choice', [ '', '' ] ] ],
				'沒有滿'         => [ false !== strpos( $c_no( 'discount', $some + $set, $pick )[1], '剛新增的，先用 yscart-admin-form-get 重讀一次' ), true ],
				'分類照舊'       => [ false !== strpos( $c_no( 'discount', $more + [ 'apply_scope' => 'categories' ] + $set, [ 'apply_category_ids[]' => [ '9' ] ] )[1], '重讀一次' ), true ],
				'分類很多也照舊' => [ false !== strpos( $c_no( 'discount', [ '_cats' => [ 502 => '加一個' ] + $more['_more'], 'apply_scope' => 'categories' ] + $set, [ 'apply_category_ids[]' => [ '777' ] ] )[1], '重讀一次' ), true ],
			]
		);
	}
);
$c_try(
	'[E5] 折扣上限：固定金額、整筆訂單只折一次時，YS CART 會把上限改成折扣值，開單之前就擋；每件折與百分比照樣可以給',
	static function () use ( $c_no, $c_same ) {
		$once = [ 'type' => 'simple', 'discount_value' => '50', 'simple_fixed_scope' => 'per_order' ];
		$why  = 'YS CART 會把折扣上限改成跟折扣值一樣（整筆本來就只折那個金額）';
		return $c_same(
			[
				'整筆只折一次' => [ $c_no( 'discount', $once, [ 'max_discount' => '300' ] ), [ 'ys_mcp_yscart_field_unused', "「套用方式」是「整筆訂單只折一次」時不會存「折扣上限」：{$why}。要改它，請在同一次把「套用方式」（simple_fixed_scope）一起改成「每件折」（per_item）；不是的話，這一欄就不要改。這次沒有送出。" ] ],
				'一起改成整筆' => [ $c_no( 'discount', [ 'simple_fixed_scope' => 'per_item' ] + $once, [ 'simple_fixed_scope' => 'per_order', 'max_discount' => '300' ] )[0], 'ys_mcp_yscart_field_unused' ],
				'建立'         => [ $c_no( 'discount', [], [ 'title' => 'A', 'type' => 'simple', 'discount_value' => '50', 'simple_fixed_scope' => 'per_order', 'max_discount' => '300' ], true )[0], 'ys_mcp_yscart_field_unused' ],
				'每件折'       => [ $c_no( 'discount', [ 'simple_fixed_scope' => 'per_item' ] + $once, [ 'max_discount' => '300' ] ), [ '', '' ] ],
				'百分比'       => [ $c_no( 'discount', [ 'discount_method' => 'percent' ] + $once, [ 'max_discount' => '300' ] ), [ '', '' ] ],
				'階梯折扣'     => [ $c_no( 'discount', [ 'type' => 'step_discount', '_rules' => [ [ '500', '', 'fixed', '30' ] ] ] + $once, [ 'max_discount' => '300' ] ), [ '', '' ] ],
			]
		);
	}
);

$c_try(
	'[E6] 優惠券的固定金額：這個網站的幣別不收的小數，開單之前就擋，說要給整數；百分比可以有小數；以前存的小數沒有改就照收；YS CART 3.0.5.1 照收，不擋',
	static function () use ( $c_no, $c_same ) {
		$most = \YangSheep\Ecommerce\Utils\YSPriceHelper::input_decimals();
		$over = 0 === $most ? '99.5' : '99.' . str_repeat( '5', $most + 1 );
		$want = 0 === $most ? '整數（例如 100）' : "最多 {$most} 位小數的數字（例如 99.5）";
		$say  = static fn( string $have ): array => ! method_exists( '\YangSheep\Ecommerce\Admin\YSCouponAdmin', 'fixed_discount_decimal_places' ) ? [ '', '' ] : [ 'ys_mcp_yscart_bad_number', "「折扣值」（discount_value）要給{$want}；這次給的是「{$have}」。「折扣類型」是「固定金額」時，YS CART 照這個網站的幣別收小數，多的不會存。這次沒有送出。" ];
		return $c_same(
			[
				'修改'             => [ $c_no( 'coupon', [], [ 'discount_value' => $over ] ), $say( $over ) ],
				'建立'             => [ $c_no( 'coupon', [], [ 'code' => 'A', 'discount_value' => $over ], true ), $say( $over ) ],
				'只改成固定金額'   => [ $c_no( 'coupon', [ 'discount_type' => 'percent', 'discount_value' => $over ], [ 'discount_type' => 'fixed' ] ), $say( $over ) ],
				'百分比'           => [ $c_no( 'coupon', [ 'discount_type' => 'percent' ], [ 'discount_value' => '12.5' ] ), [ '', '' ] ],
				'後面多的 0'       => [ $c_no( 'coupon', [], [ 'discount_value' => '99.00' ] ), [ '', '' ] ],
				'以前存的沒有改'   => [ $c_no( 'coupon', [ 'discount_value' => '99.55' ], [ 'discount_value' => '99.55', 'min_amount' => '500' ] ), [ '', '' ] ],
				'只改別的欄位'     => [ $c_no( 'coupon', [ 'discount_value' => '99.555' ], [ 'min_amount' => '500' ] ), [ '', '' ] ],
				'折扣活動可以有'   => [ $c_no( 'discount', [ 'type' => 'simple' ], [ 'discount_value' => '99.5' ] ), [ '', '' ] ],
			]
		);
	}
);
$c_try(
	'[E7] 每件折的上限填成跟折扣值一樣：開單之前就擋，說兩種想要的各要怎麼給；沒有「套用方式」那一欄的版本不擋',
	static function () use ( $c_no, $c_same, $c_form ) {
		$each = [ 'type' => 'simple', 'discount_value' => '50', 'simple_fixed_scope' => 'per_item' ];
		$once = [ 'simple_fixed_scope' => 'per_order', 'max_discount' => '50' ] + $each;
		$say  = [ 'ys_mcp_yscart_bad_number', '「折扣上限」（max_discount）不能跟「折扣值」一樣是 $50：「套用方式」是「每件折」時，這樣等於整筆訂單只折一次，YS CART 不會存。要每件都折，「折扣上限」請給比 $50 大的金額，或給空白（不限）；只要折一次，請把「套用方式」（simple_fixed_scope）改成「整筆訂單只折一次」（per_order）。這次沒有送出。' ];
		$form = YSCartPromotionForm::parts( $c_form( 'discount', $each ), 'discount' )['meta'];
		unset( $form['simple_fixed_scope'] );
		return $c_same(
			[
				'上限給一樣的'     => [ $c_no( 'discount', $each, [ 'max_discount' => '50' ] ), $say ],
				'寫法不同也一樣'   => [ $c_no( 'discount', $each, [ 'max_discount' => '50.00' ] ), $say ],
				'折扣值改成跟上限一樣' => [ $c_no( 'discount', [ 'discount_value' => '30', 'max_discount' => '50' ] + $each, [ 'discount_value' => '50' ] ), $say ],
				'整筆改成每件'     => [ $c_no( 'discount', $once, [ 'simple_fixed_scope' => 'per_item' ] ), $say ],
				'百分比改成固定'   => [ $c_no( 'discount', [ 'discount_method' => 'percent', 'max_discount' => '50' ] + $each, [ 'discount_method' => 'fixed' ] ), $say ],
				'建立'             => [ $c_no( 'discount', [], [ 'title' => 'A', 'type' => 'simple', 'discount_value' => '50', 'max_discount' => '50' ], true ), $say ],
				'一起清掉上限'     => [ $c_no( 'discount', $once, [ 'simple_fixed_scope' => 'per_item', 'max_discount' => '' ] ), [ '', '' ] ],
				'上限給大一點'     => [ $c_no( 'discount', $each, [ 'max_discount' => '150' ] ), [ '', '' ] ],
				'整筆的改名稱'     => [ $c_no( 'discount', $once, [ 'title' => 'A' ] ), [ '', '' ] ],
				'整筆一起改金額'   => [ $c_no( 'discount', $once, [ 'discount_value' => '60' ] ), [ '', '' ] ],
				'百分比'           => [ $c_no( 'discount', [ 'discount_method' => 'percent' ] + $each, [ 'max_discount' => '50' ] ), [ '', '' ] ],
				'滿額折百分比'     => [ $c_no( 'discount', [ 'type' => 'order_amount', 'discount_method' => 'percent' ] + $each, [ 'max_discount' => '50' ] ), [ '', '' ] ],
				'沒有那一欄的版本' => [ YSCartPromotionValues::error( 'discount', [ 'max_discount' => '50' ], [], $form, [] ), null ],
			]
		);
	}
);
$c_try(
	'[E8] 紅配綠少於兩組：開單之前就擋，說哪一組還沒選、要給哪一格；換成紅配綠、清掉一組、只改別的欄位都看；別的類型不看',
	static function () use ( $c_no, $c_same, $c_form ) {
		$ask  = static fn( int $row ): string => '「第 ' . ( $row + 1 ) . " 組的分類條件」（cross_groups[{$row}][category_ids][]）或「第 " . ( $row + 1 ) . " 組的商品條件」（cross_groups[{$row}][product_ids][]）";
		$say  = static fn( string $have, int ...$rows ): array => [ 'ys_mcp_yscart_missing_value', "紅配綠至少要兩組，每一組都要選分類或商品；現在{$have}。請給" . implode( '，還有', array_map( $ask, $rows ) ) . '。這次沒有送出。' ];
		$half = '只有 1 組有選';
		$none = '每一組都還沒選';
		$new  = [ 'title' => 'A', 'type' => 'cross_category', 'discount_value' => '888' ];
		$one  = [ 'type' => 'cross_category', 'cross_groups[1][category_ids][]' => [] ];
		$form = array_filter( YSCartPromotionForm::parts( $c_form( 'discount', $one ), 'discount' )['meta'], static fn( string $name ): bool => 0 !== strpos( $name, 'cross_groups' ), ARRAY_FILTER_USE_KEY );
		return $c_same(
			[
				'建立只給一組'     => [ $c_no( 'discount', [], $new + [ 'cross_groups[0][category_ids][]' => [ '1' ] ], true ), $say( $half, 1 ) ],
				'只給第二組'       => [ $c_no( 'discount', [], $new + [ 'cross_groups[1][product_ids][]' => [ '3' ] ], true ), $say( $half, 0 ) ],
				'一組都沒給'       => [ $c_no( 'discount', [], $new, true ), $say( $none, 0, 1 ) ],
				'只給件數不算'     => [ $c_no( 'discount', [], $new + [ 'cross_groups[0][category_ids][]' => [ '1' ], 'cross_groups[1][min_qty]' => '2' ], true ), $say( $half, 1 ) ],
				'兩組都給'         => [ $c_no( 'discount', [], $new + [ 'cross_groups[0][category_ids][]' => [ '1' ], 'cross_groups[1][product_ids][]' => [ '3' ] ], true ), [ '', '' ] ],
				'換成紅配綠'       => [ $c_no( 'discount', [ 'type' => 'simple' ], [ 'type' => 'cross_category' ] ), $say( $none, 0, 1 ) ],
				'清掉一組'         => [ $c_no( 'discount', [ 'type' => 'cross_category' ], [ 'cross_groups[0][category_ids][]' => [] ] )[0], 'ys_mcp_yscart_missing_value' ],
				'本來就少一組'     => [ $c_no( 'discount', $one, [ 'title' => 'B' ] )[1], $say( $half, 1 )[1] ],
				'兩組改名稱'       => [ $c_no( 'discount', [ 'type' => 'cross_category' ], [ 'title' => 'B' ] ), [ '', '' ] ],
				'換成別的類型'     => [ $c_no( 'discount', $one, [ 'type' => 'simple' ] ), [ '', '' ] ],
				'看不到那幾格'     => [ YSCartPromotionValues::error( 'discount', [ 'title' => 'B' ], [], $form, [] ), null ],
			]
		);
	}
);

$c_try(
	'[E9] 選了「限定期間」卻沒有任何日期（YS CART 會存成一直有效）：開單之前就擋，說要給日期或選永久有效；藏著的日期也算有；沒給模式、只把日期清掉的不擋；執行時再看一次',
	static function () use ( $c_no, $c_same, $c_form, $c_fake, $c_code ) {
		$mode = [ 'schedule_ui_mode' => 'scheduled' ];
		$say  = static fn( string $from = 'start_at', string $to = 'end_at' ): array => [ 'ys_mcp_yscart_missing_value', "「排程模式」選「限定期間」時，至少要給「開始時間」（{$from}）或「結束時間」（{$to}）；兩個都空白，YS CART 會存成一直有效。要一直有效，「排程模式」（schedule_ui_mode）請選「永久有效」（always）。這次沒有送出。" ];
		$loop = [ 'type' => 'simple', 'schedule_ui_mode' => 'recurring', 'schedule_mode' => 'monthly' ];
		$hide = [ 'end_at' => '2030-06-30T23:59' ] + $loop;
		$have = [ 'end_at' => '2030-06-30T23:59' ] + $mode;
		$ok   = [ '', '' ];
		$late = $c_fake( static fn() => YSCartRecordTools::fill( $c_form( 'discount', $loop ), 'discount', $mode, [ 'schedule_ui_mode' => 'recurring' ] ) );
		return $c_same(
			[
				'每月改成限定期間'   => [ $c_no( 'discount', $loop, $mode ), $say() ],
				'藏著的一起清掉'     => [ $c_no( 'discount', $hide, $mode + [ 'end_at' => '' ] ), $say() ],
				'清掉寫成 null'      => [ $c_no( 'discount', $hide, $mode + [ 'end_at' => null ] ), $say() ],
				'建立折扣'           => [ $c_no( 'discount', [], [ 'title' => 'A', 'type' => 'simple', 'discount_value' => '50' ] + $mode, true ), $say() ],
				'建立優惠券'         => [ $c_no( 'coupon', [], [ 'code' => 'A', 'discount_value' => '50' ] + $mode, true ), $say( 'valid_from', 'valid_to' ) ],
				'建立加價購'         => [ $c_no( 'addon_campaign', [], [ 'title' => 'A' ] + $mode, true ), $say() ],
				'建立購物金活動'     => [ $c_no( 'credit_campaign', [], [ 'campaign_name' => 'A', 'multiplier' => '2' ] + $mode, true ), $say() ],
				'建立購物金事件規則' => [ $c_no( 'credit_campaign', [], [ 'campaign_name' => 'A', 'trigger' => 'birthday', 'fixed_amount' => '100' ] + $mode, true ), $say() ],
				'修改優惠券'         => [ $c_no( 'coupon', [], $mode ), $say( 'valid_from', 'valid_to' ) ],
				'修改加價購'         => [ $c_no( 'addon_campaign', [], $mode ), $say() ],
				'修改購物金活動'     => [ $c_no( 'credit_campaign', [ 'multiplier' => '2' ], $mode ), $say() ],
				'修改購物金規則'     => [ $c_no( 'credit_rule', [], $mode ), $say() ],
				'給了模式又清日期'   => [ $c_no( 'discount', [ 'type' => 'simple' ] + $have, $mode + [ 'end_at' => '' ] ), $say() ],
				'只給空白的日期'     => [ $c_no( 'discount', [], [ 'title' => 'A', 'type' => 'simple', 'discount_value' => '50', 'start_at' => ' ' ] + $mode, true )[0], 'ys_mcp_yscart_missing_value' ],
				'有一個就好'         => [ $c_no( 'coupon', [], $mode + [ 'valid_from' => '2030-01-01T00:00' ] ), $ok ],
				'用藏著的'           => [ $c_no( 'discount', $hide, $mode ), $ok ],
				'只清日期'           => [ $c_no( 'discount', [ 'type' => 'simple' ] + $have, [ 'end_at' => '' ] ), $ok ],
				'永久有效'           => [ $c_no( 'discount', $loop, [ 'schedule_ui_mode' => 'always' ] ), $ok ],
				'每月循環'           => [ $c_no( 'discount', [ 'type' => 'simple' ], [ 'schedule_ui_mode' => 'recurring' ] ), $ok ],
				'執行時'             => [ $c_code( $late ), 'ys_mcp_yscart_missing_value' ],
				'表單上沒有日期'     => [ YSCartPromotionValues::error( 'discount', $mode, [], array_diff_key( YSCartPromotionForm::parts( $c_form( 'discount', $loop ), 'discount' )['meta'], [ 'start_at' => 1, 'end_at' => 1 ] ), [] ), null ],
			]
		);
	}
);
$c_try(
	'[E13] 起訖日期：看不懂的字、沒有這一天、沒有寫幾點、結束比開始早，開單之前就擋，說哪一格、怎麼寫；後台收的寫法都過；清空照舊；這次沒送的不看；執行時再看一次',
	static function () use ( $c_no, $c_same, $c_form, $c_fake, $c_code ) {
		$bad  = static fn( string $label, string $name, string $text, string $why = 'YS CART 看不懂這個日期。' ): array => [ 'ys_mcp_yscart_bad_date', "「{$label}」（{$name}）要寫成 2027-02-28T23:59 這樣（年-月-日T時:分，月、日、時、分都是兩位數），而且要是真的有的日期；這次給的是「{$text}」，{$why}這次沒有送出。" ];
		$rev  = static fn( string $from, string $to, string $a, string $b ): array => [ 'ys_mcp_yscart_bad_date', "「結束時間」（{$to}，{$b}）比「開始時間」（{$from}，{$a}）還早，活動不會生效；請改其中一個。這次沒有送出。" ];
		$ok   = [ '', '' ];
		$end  = static fn( $text ): array => $c_no( 'discount', [ 'type' => 'simple' ], [ 'end_at' => $text ] );
		$have = [ 'type' => 'simple', 'schedule_ui_mode' => 'scheduled', 'start_at' => '2027-03-01T10:00', 'end_at' => '2027-03-31T23:59' ];
		$odd  = [ 'start_at' => '2027-05-01T00:00', 'end_at' => '2027-03-31T23:59' ] + $have; // 以前存的就顛倒了。
		$new  = [ 'title' => 'A', 'type' => 'simple', 'discount_value' => '50' ];
		$late = $c_fake( static fn() => YSCartRecordTools::fill( $c_form( 'discount', $have ), 'discount', [ 'end_at' => '2027-02-31T00:00' ], [ 'end_at' => '2027-03-31T23:59' ] ) );
		$auto = $c_fake( static fn() => YSCartRecordTools::fill( $c_form( 'coupon', [] ), 'coupon', [ 'code' => 'A', 'discount_value' => '50', 'valid_to' => '明年二月' ], [] ) );
		return $c_same(
			[
				'文字'             => [ $end( '明年二月' ), $bad( '結束時間', 'end_at', '明年二月' ) ],
				'斜線、沒有這天'   => [ $end( '2027/2/31' ), $bad( '結束時間', 'end_at', '2027/2/31' ) ],
				'沒有這天、這時'   => [ array_column( array_map( $end, [ '2027-02-31', '2027-02-29T10:00', '2027-13-01T10:00', '2027-02-28T24:00', '2027-02-28T10:60', '2027-02-28T10:00:60', '0000-00-00 00:00:00' ] ), 0 ), array_fill( 0, 7, 'ys_mcp_yscart_bad_date' ) ],
				'別的寫法'         => [ array_column( array_map( $end, [ '2027/2/28', '2027-2-8', '20270228', '2027-02-28 10', '2027-02-28T10:00Z', '2027-02-28T10:00:00+08:00', '2027-02-28  10:00', '2027年2月28日', '28-02-2027', 'x2027-02-28', true, 20270228 ] ), 0 ), array_fill( 0, 12, 'ys_mcp_yscart_bad_date' ) ],
				'給清單'           => [ $c_no( 'discount', [ 'type' => 'simple' ], [ 'schedule_ui_mode' => 'scheduled', 'end_at' => [ '2027-02-28' ] ] ), $bad( '結束時間', 'end_at', '一串清單' ) ],
				'後台收的寫法'     => [ array_map( $end, [ '2027-02-28T23:59', '2027-02-28 23:59', '2027-02-28T23:59:30', '2027-02-28 23:59:30', '2028-02-29T00:00', ' 2027-02-28T23:59 ' ] ), array_fill( 0, 6, $ok ) ],
				'沒有寫幾點'       => [ $end( '2027-02-28' ), $bad( '結束時間', 'end_at', '2027-02-28', '沒有寫幾點。那一天要整天都算，開始寫 T00:00，結束寫 T23:59。' ) ],
				'開始'             => [ $c_no( 'discount', [ 'type' => 'simple' ], [ 'start_at' => '下週一' ] ), $bad( '開始時間', 'start_at', '下週一' ) ],
				'優惠券'           => [ $c_no( 'coupon', [], [ 'valid_to' => '明年二月' ] ), $bad( '結束時間', 'valid_to', '明年二月' ) ],
				'加價購'           => [ $c_no( 'addon_campaign', [], [ 'end_at' => '明年二月' ] ), $bad( '結束時間', 'end_at', '明年二月' ) ],
				'購物金活動'       => [ $c_no( 'credit_campaign', [ 'multiplier' => '2' ], [ 'end_at' => '明年二月' ] ), $bad( '結束時間', 'end_at', '明年二月' ) ],
				'購物金規則'       => [ $c_no( 'credit_rule', [], [ 'end_at' => '明年二月' ] ), $bad( '結束時間', 'end_at', '明年二月' ) ],
				'每月循環'         => [ $c_no( 'discount', [ 'type' => 'simple', 'schedule_ui_mode' => 'recurring' ], [ 'end_at' => '明年二月' ] )[0], 'ys_mcp_yscart_bad_date' ],
				'建立'             => [ $c_no( 'discount', [], $new + [ 'end_at' => '明年二月' ], true ), $bad( '結束時間', 'end_at', '明年二月' ) ],
				'建立優惠券'       => [ $c_no( 'coupon', [], [ 'code' => 'A', 'discount_value' => '50', 'valid_from' => '2027/2/31' ], true ), $bad( '開始時間', 'valid_from', '2027/2/31' ) ],
				'結束比開始早'     => [ $c_no( 'discount', [], $new + [ 'start_at' => '2027-03-01T00:00', 'end_at' => '2027-02-01T00:00' ], true ), $rev( 'start_at', 'end_at', '2027-03-01 00:00', '2027-02-01 00:00' ) ],
				'優惠券也是'       => [ $c_no( 'coupon', [], [ 'valid_from' => '2027-02-28T10:01', 'valid_to' => '2027-02-28 10:00:59' ] ), $rev( 'valid_from', 'valid_to', '2027-02-28 10:01', '2027-02-28 10:00:59' ) ],
				'跟原本的比'       => [ $c_no( 'discount', $have, [ 'end_at' => '2027-02-01T00:00' ] ), $rev( 'start_at', 'end_at', '2027-03-01 10:00，這次沒改', '2027-02-01 00:00' ) ],
				'一樣的時間'       => [ $c_no( 'discount', $have, [ 'end_at' => '2027-03-01 10:00:00' ] ), $ok ],
				'一起往後改'       => [ $c_no( 'discount', $have, [ 'start_at' => '2027-04-01T00:00', 'end_at' => '2027-04-30T23:59' ] ), $ok ],
				'清空'             => [ [ $c_no( 'discount', $have, [ 'end_at' => '' ] ), $c_no( 'discount', $have, [ 'start_at' => null ] ), $c_no( 'discount', $odd, [ 'start_at' => ' ' ] ) ], [ $ok, $ok, $ok ] ],
				'沒送的不看'       => [ [ $c_no( 'discount', $odd, [ 'title' => 'B' ] ), $c_no( 'discount', $odd, [ 'discount_value' => '60' ] ), $c_no( 'discount', [ 'start_at' => '0000-00-00 00:00:00' ] + $have, [ 'end_at' => '2027-04-30T23:59' ] ) ], [ $ok, $ok, $ok ] ],
				'執行時'           => [ [ $c_code( $late ), $c_code( $auto ) ], [ 'ys_mcp_yscart_bad_date', 'ys_mcp_yscart_bad_date' ] ],
			]
		);
	}
);
$c_try(
	'[E14] 領取期間、最晚到期、會員等級的起迄日期與到期日：看不懂的、沒有這一天的、結束比開始早的，跟起訖日期一樣開單之前就擋；只有日期的欄位不收幾點；讀到什麼原樣送回都不擋',
	static function () use ( $c_no, $c_same, $c_form, $c_fake, $c_code ) {
		$say  = static fn( string $how, string $label, string $name, string $text, string $why ): array => [ 'ys_mcp_yscart_bad_date', "「{$label}」（{$name}）要寫成 {$how}，而且要是真的有的日期；這次給的是「{$text}」，{$why}這次沒有送出。" ];
		$time = static fn( string $label, string $name, string $text, string $why = 'YS CART 看不懂這個日期。' ): array => $say( '2027-02-28T23:59 這樣（年-月-日T時:分，月、日、時、分都是兩位數）', $label, $name, $text, $why );
		$day  = static fn( string $label, string $name, string $text, string $why = 'YS CART 看不懂這個日期。' ): array => $say( '2027-02-28 這樣（年-月-日，月、日都是兩位數）', $label, $name, $text, $why );
		$rev  = static fn( string $from, string $to, string $then ): array => [ 'ys_mcp_yscart_bad_date', "{$to}比{$from}還早，{$then}；請改其中一個。這次沒有送出。" ];
		$ok   = [ '', '' ];
		$link = [ 'claim_method' => 'link' ];
		$days = [ 'schedule_ui_mode' => 'relative_days', 'valid_days' => '30' ] + $link;
		$from = [ 'upgrade_type' => 'period_total', 'upgrade_period_type' => 'fixed_dates' ];
		$till = [ 'duration_type' => 'fixed_date' ];
		$claim = static fn( string $text ): array => $c_no( 'coupon', $link, [ 'claim_end' => $text ] );
		$until = static fn( string $text ): array => $c_no( 'coupon', $days, [ 'valid_until' => $text ] );
		$start = static fn( string $text ): array => $c_no( 'member_tier', $from, [ 'upgrade_period_start' => $text ] );
		$ends  = static fn( string $text ): array => $c_no( 'member_tier', $till, [ 'duration_fixed_date' => $text ] );
		$late  = $c_fake( static fn() => YSCartRecordTools::fill( $c_form( 'member_tier', $till ), 'member_tier', [ 'duration_fixed_date' => '明年底' ], [ 'duration_fixed_date' => '' ] ) );
		return $c_same(
			[
				'領取開始'         => [ $c_no( 'coupon', $link, [ 'claim_start' => '明年二月' ] ), $time( '領取開始', 'claim_start', '明年二月' ) ],
				'領取結束'         => [ $claim( '2027/2/31' ), $time( '領取結束', 'claim_end', '2027/2/31' ) ],
				'領取沒寫幾點'     => [ $claim( '2027-02-28' ), $time( '領取結束', 'claim_end', '2027-02-28', '沒有寫幾點。那一天要整天都算，開始寫 T00:00，結束寫 T23:59。' ) ],
				'領取的寫法比較嚴' => [ [ $claim( '2027-02-28 23:59' ), $claim( ' 2027-02-28T23:59' )[0] ], [ $time( '領取結束', 'claim_end', '2027-02-28 23:59' ), 'ys_mcp_yscart_bad_date' ] ],
				'領取收的寫法'     => [ array_map( $claim, [ '2027-02-28T23:59', '2027-02-28T23:59:30', '2027-02-28 23:59:30', '' ] ), array_fill( 0, 4, $ok ) ],
				'領取結束比開始早' => [ $c_no( 'coupon', [ 'claim_start' => '2027-03-01T10:00:00' ] + $link, [ 'claim_end' => '2027-02-01T00:00' ] ), $rev( '「領取開始」（claim_start，2027-03-01 10:00，這次沒改）', '「領取結束」（claim_end，2027-02-01 00:00）', '顧客領不到' ) ],
				'最晚到期'         => [ [ $until( '明年底' ), $until( '2027-12-31' )[0], $until( '2027-02-30T00:00' )[0] ], [ $time( '最晚到期', 'valid_until', '明年底' ), 'ys_mcp_yscart_bad_date', 'ys_mcp_yscart_bad_date' ] ],
				'最晚到期收的'     => [ array_map( $until, [ '2027-12-31T23:59', '2027-12-31 23:59', ' 2027-12-31T23:59:30 ', '' ] ), array_fill( 0, 4, $ok ) ],
				'起始日期'         => [ $start( '2027/1/1' ), $day( '起始日期', 'upgrade_period_start', '2027/1/1' ) ],
				'沒有這天'         => [ array_column( array_map( $start, [ '2027-02-29', '2027-13-01', '2027-1-5', '0000-00-00', '20270101' ] ), 0 ), array_fill( 0, 5, 'ys_mcp_yscart_bad_date' ) ],
				'多寫了幾點'       => [ [ $start( '2027-01-01T00:00' ), $ends( '2027-12-31 23:59:59' ) ], [ $day( '起始日期', 'upgrade_period_start', '2027-01-01T00:00', '這一格只寫日期，不要寫幾點。' ), $day( '到期日', 'duration_fixed_date', '2027-12-31 23:59:59', '這一格只寫日期，不要寫幾點。' ) ] ],
				'起始日期收的'     => [ array_map( $start, [ '2027-01-01', ' 2028-02-29 ', '' ] ), array_fill( 0, 3, $ok ) ],
				'結束日期比較早'   => [ $c_no( 'member_tier', [ 'upgrade_period_start' => '2027-02-01' ] + $from, [ 'upgrade_period_end' => '2027-01-01' ] ), $rev( '「起始日期」（upgrade_period_start，2027-02-01，這次沒改）', '「結束日期」（upgrade_period_end，2027-01-01）', '算不到任何消費' ) ],
				'同一天'           => [ $c_no( 'member_tier', [ 'upgrade_period_start' => '2027-02-01' ] + $from, [ 'upgrade_period_end' => '2027-02-01' ] ), $ok ],
				'到期日'           => [ [ $ends( '明年底' ), $ends( '2027-12-31' ) ], [ $day( '到期日', 'duration_fixed_date', '明年底' ), $ok ] ],
				'給清單'           => [ $c_no( 'member_tier', $till, [ 'duration_fixed_date' => [ '2027-12-31' ] ] ), $day( '到期日', 'duration_fixed_date', '一串清單' ) ],
				'原樣送回'         => [
					[
						$c_no( 'coupon', [ 'claim_start' => '0000-00-00T00:00:00' ] + $link, [ 'claim_start' => '0000-00-00T00:00:00', 'min_amount' => '100' ] ),
						$c_no( 'coupon', [ 'claim_start' => '2027-05-01T00:00:00', 'claim_end' => '2027-01-01T00:00:00' ] + $link, [ 'claim_start' => '2027-05-01T00:00:00', 'claim_end' => '2027-01-01T00:00:00', 'min_amount' => '100' ] ),
						$c_no( 'member_tier', [ 'upgrade_period_start' => '0000-00-00' ] + $from, [ 'upgrade_period_start' => '0000-00-00', 'name' => 'B' ] ),
						$c_no( 'member_tier', [ 'duration_fixed_date' => '0000-00-00' ] + $till, [ 'duration_fixed_date' => '0000-00-00', 'name' => 'B' ] ),
						$c_no( 'coupon', [ 'valid_until' => '2027-12-31T23:59:00' ] + $days, [ 'valid_until' => '2027-12-31T23:59:00', 'min_amount' => '100' ] ),
					],
					array_fill( 0, 5, $ok ),
				],
				'意思一樣換寫法'   => [ $c_no( 'coupon', [ 'claim_end' => '2027-02-28T23:59:00' ] + $link, [ 'claim_end' => '2027-02-28 23:59' ] )[0], 'ys_mcp_yscart_bad_date' ],
				'建立'             => [ $c_no( 'coupon', [], [ 'code' => 'A', 'discount_value' => '50', 'claim_method' => 'link', 'claim_end' => '明年二月' ], true ), $time( '領取結束', 'claim_end', '明年二月' ) ],
				'執行時'           => [ $c_code( $late ), 'ys_mcp_yscart_bad_date' ],
			]
		);
	}
);
$c_try(
	'[E10] 會員等級的升級門檻：這個網站的幣別不收小數時，小數會被捨掉，開單之前就擋；續約門檻照樣可以有小數。購物金事件規則的有效天數不能清空',
	static function () use ( $c_no, $c_same ) {
		$none = 0 === \YangSheep\Ecommerce\Utils\YSPriceHelper::input_decimals();
		$ok   = [ '', '' ];
		$days = static fn( string $have ): array => [ 'ys_mcp_yscart_bad_number', "「入帳後有效天數」（expire_days）要給 0～365000 的整數（0＝照全站設定的購物金有效天數）；這次給的是{$have}。這次沒有送出。" ];
		$rule = [ 'campaign_name' => 'A', 'trigger' => 'register', 'fixed_amount' => '100' ];
		return $c_same(
			[
				'門檻有小數'     => [ $c_no( 'member_tier', [], [ 'upgrade_amount' => '1999.5' ] ), $none ? [ 'ys_mcp_yscart_bad_number', '「升級門檻金額」（upgrade_amount）要給 0 以上的整數，只寫數字（例如 3），不要加逗號、%、$ 或其他文字；這次給的是「1999.5」。這次沒有送出。' ] : $ok ],
				'建立也一樣'     => [ $c_no( 'member_tier', [], [ 'name' => 'A', 'upgrade_amount' => '1999.5' ], true )[0], $none ? 'ys_mcp_yscart_bad_number' : '' ],
				'整數'           => [ $c_no( 'member_tier', [], [ 'upgrade_amount' => '2000.00' ] ), $ok ],
				'續約門檻'       => [ $c_no( 'member_tier', [ 'duration_type' => 'period' ], [ 'renew_amount' => '1999.5' ] ), $ok ],
				'天數清空'       => [ $c_no( 'credit_rule', [], [ 'expire_days' => '' ] ), $days( '空白' ) ],
				'天數給 null'    => [ $c_no( 'credit_rule', [], [ 'expire_days' => null ] )[0], 'ys_mcp_yscart_bad_number' ],
				'建立時清空'     => [ $c_no( 'credit_campaign', [], $rule + [ 'expire_days' => '' ], true ), $days( '空白' ) ],
				'天數太大'       => [ $c_no( 'credit_rule', [], [ 'expire_days' => '365001' ] )[0], 'ys_mcp_yscart_bad_number' ],
				'天數 0'         => [ $c_no( 'credit_rule', [], [ 'expire_days' => '0' ] ), $ok ],
				'只改金額'       => [ $c_no( 'credit_rule', [], [ 'fixed_amount' => '80' ] ), $ok ],
				'付款的用不到'   => [ $c_no( 'credit_campaign', [], [ 'campaign_name' => 'A', 'multiplier' => '2', 'expire_days' => '' ], true ), $ok ],
			]
		);
	}
);
$c_try(
	'[E11] 購物金活動換了類型：新類型的那一格（倍率、固定加碼金額）後台原本鎖著、不會跟著送出，沒有一起給就先擋；倍率空白或 0 也擋；沒換類型的不受影響',
	static function () use ( $c_no, $c_same ) {
		$say   = static fn( string $type, string $label, string $field, string $eg ): array => [ 'ys_mcp_yscart_missing_value', "「活動類型」是「{$type}」時，要一起給「{$label}」（{$field}），{$eg}這次沒有送出。" ];
		$times = $say( '倍率加碼', '倍率', 'multiplier', '大於 0 的數字，例如 2（兩倍）；沒有給、空白或 0，YS CART 都不會存。' );
		$fixed = $say( '固定加碼', '固定加碼金額（$）', 'bonus_amount', '例如 50；沒有給的話，YS CART 不會存。' );
		$bonus = [ 'campaign_type' => 'bonus', 'bonus_amount' => '50', 'multiplier' => '1.00' ];
		$two   = [ 'multiplier' => '2' ];
		$to    = [ 'campaign_type' => 'multiplier' ];
		$ok    = [ '', '' ];
		return $c_same(
			[
				'改倍率加碼沒給倍率' => [ $c_no( 'credit_campaign', $bonus, $to ), $times ],
				'給空白'             => [ $c_no( 'credit_campaign', $bonus, $to + [ 'multiplier' => '' ] ), $times ],
				'給 0'               => [ $c_no( 'credit_campaign', $bonus, $to + [ 'multiplier' => '0.00' ] ), $times ],
				'一起給了'           => [ $c_no( 'credit_campaign', $bonus, $to + $two ), $ok ],
				'改固定加碼沒給金額' => [ $c_no( 'credit_campaign', $two, [ 'campaign_type' => 'bonus' ] ), $fixed ],
				'固定加碼給了'       => [ $c_no( 'credit_campaign', $two, [ 'campaign_type' => 'bonus', 'bonus_amount' => '50' ] ), $ok ],
				'兩種固定互換'       => [ $c_no( 'credit_campaign', $bonus, [ 'campaign_type' => 'fixed' ] ), $ok ],
				'倍率清空'           => [ $c_no( 'credit_campaign', $two, [ 'multiplier' => '' ] ), $times ],
				'以前存的 0 沒動'    => [ $c_no( 'credit_campaign', [ 'multiplier' => '0.00' ], [ 'campaign_name' => 'B' ] ), $ok ],
				'以前存的 0 原樣送'  => [ $c_no( 'credit_campaign', [ 'multiplier' => '0.00' ], [ 'campaign_name' => 'B', 'multiplier' => '0' ] ), $ok ],
				'建立沒給倍率'       => [ $c_no( 'credit_campaign', [], [ 'campaign_name' => 'A' ], true ), $times ],
				'建立固定加碼沒給'   => [ $c_no( 'credit_campaign', [], [ 'campaign_name' => 'A', 'campaign_type' => 'bonus' ], true ), $fixed ],
				'建立事件規則不用'   => [ $c_no( 'credit_campaign', [], [ 'campaign_name' => 'A', 'trigger' => 'register', 'fixed_amount' => '100' ], true ), $ok ],
			]
		);
	}
);

$c_try(
	'[E12] 買 X 送 Y 的免費件數改了沒有作用：先擋，說要改哪一格；建立時也擋；最低價免費的贈品活動照樣能改',
	static function () use ( $c_no, $c_edit, $c_rows, $c_same ) {
		$buy  = [ 'type' => 'buy_x_get_y' ];
		$stop = '「折扣類型」是「買 X 送 Y」時，「免費件數」改了也沒有作用：送幾件看規則裡的「送幾件」，要改請改 bxgy_rules[0][gift_qty]。這次沒有送出。';
		$gift = [ 'type' => 'gift', 'gift_mode' => 'cheapest' ];
		return $c_same(
			[
				'修改'           => [ $c_no( 'discount', $buy, [ 'free_qty' => '2' ] ), [ 'ys_mcp_yscart_field_unused', $stop ] ],
				'改成買送'       => [ $c_no( 'discount', [ 'type' => 'simple' ], [ 'type' => 'buy_x_get_y', 'free_qty' => '2' ] ), [ 'ys_mcp_yscart_field_unused', str_replace( '是「買 X 送 Y」時', '改成「買 X 送 Y」之後', $stop ) ] ],
				'建立'           => [ $c_no( 'discount', [], [ 'title' => 'A', 'type' => 'buy_x_get_y', 'free_qty' => '2' ], true ), [ 'ys_mcp_yscart_field_unused', str_replace( '是「買 X 送 Y」時', '改成「買 X 送 Y」之後', $stop ) ] ],
				'跟別的一起'     => [ $c_no( 'discount', $buy, [ 'free_qty' => '2', 'discount_value' => '5' ] )[0], 'ys_mcp_yscart_field_unused' ],
				'送幾件照樣能改' => [ $c_no( 'discount', $buy, [ 'bxgy_rules[0][gift_qty]' => '2' ] ), [ '', '' ] ],
				'別的類型'       => [ $c_no( 'discount', [ 'type' => 'simple' ], [ 'free_qty' => '2' ] ), [ 'ys_mcp_yscart_field_unused', '「折扣類型」是「基本折扣」時不會存「免費件數」。要改它，請在同一次把「折扣類型」（type）一起改成「滿額贈」（gift）；不是的話，這一欄就不要改。這次沒有送出。' ] ],
				'最低價免費'     => [ $c_rows( $c_edit( 'discount', $gift, [ 'free_qty' => '2' ] ) )['免費件數'] ?? '（沒有）', '1 → 2' ],
			]
		);
	}
);

$c_try(
	'[E15] 折扣的適用範圍選了指定的、卻一個都沒選：YS CART 不給存，修改（只改名稱也是）與建立都在開單之前就擋，說要選哪一格；同一次有給、或改回全部商品的照常',
	static function () use ( $c_no, $c_same, $c_form ) {
		$more = [ '_scopes' => true, 'type' => 'simple' ];
		$name = [ 'products' => '指定商品', 'categories' => '指定分類', 'brands' => '指定品牌', 'mixed' => '指定商品與分類' ];
		$cell = [ '「指定商品」（apply_product_ids[]）', '「指定分類」（apply_category_ids[]）', '「指定品牌」（apply_brand_ids[]）', '「指定規格」（apply_variant_ids[]）' ];
		$say  = static fn( string $scope, string $what ): array => [ 'ys_mcp_yscart_missing_value', "「適用範圍」是「{$name[ $scope ]}」時，一定要選{$what}，現在都沒有選，YS CART 不會存。請先問使用者要選哪些，同一次一起給（剛在後台選好的，先用 yscart-admin-form-get 重讀一次再送）；要全部商品都適用，就把「適用範圍」（apply_scope）一起改成「全部商品」（all）。這次沒有送出。" ];
		$at   = static fn( string $scope, array $set = [] ): array => $set + [ 'apply_scope' => $scope ] + $more;
		$edit = [ 'title' => 'A' ];
		$fine = [ '', '' ];
		$one  = is_callable( [ '\YangSheep\Ecommerce\Services\Discount\YSDiscountAdminPolicy', 'variant_scope_in_use' ] ); // 3.0.6 才有指定規格。
		$form = array_filter( YSCartPromotionForm::parts( $c_form( 'discount', $at( 'products' ) ), 'discount' )['meta'], static fn( string $field ): bool => 0 !== strpos( $field, 'apply_product' ), ARRAY_FILTER_USE_KEY );
		$ship = [ 'type' => 'free_shipping', 'apply_variant_ids[]' => [ '12' ] ];
		return $c_same(
			[
				'指定商品、只改名稱'   => [ $c_no( 'discount', $at( 'products' ), $edit ), $say( 'products', $cell[0] ) ],
				'指定分類、只改名稱'   => [ $c_no( 'discount', $at( 'categories' ), $edit ), $say( 'categories', $cell[1] ) ],
				'指定品牌、只改名稱'   => [ $c_no( 'discount', $at( 'brands' ), $edit ), $say( 'brands', $cell[2] ) ],
				'混合、只改名稱'       => [ $c_no( 'discount', $at( 'mixed' ), $edit ), $say( 'mixed', "{$cell[0]}、{$cell[1]}或{$cell[2]}" ) ],
				'紅配綠也一樣'         => [ $c_no( 'discount', $at( 'products', [ 'type' => 'cross_category' ] ), $edit ), $say( 'products', $cell[0] ) ],
				'指定商品、只選品牌'   => [ $c_no( 'discount', $at( 'products', [ 'apply_brand_ids[]' => [ '5' ] ] ), $edit ), $say( 'products', $cell[0] ) ],
				'換成指定分類'         => [ $c_no( 'discount', $at( 'all' ), [ 'apply_scope' => 'categories' ] ), $say( 'categories', $cell[1] ) ],
				'清掉選的'             => [ $c_no( 'discount', $at( 'products', [ 'apply_product_ids[]' => [ '3' ] ] ), [ 'apply_product_ids[]' => [] ] ), $say( 'products', $cell[0] ) ],
				'清掉選的、給 null'    => [ $c_no( 'discount', $at( 'products', [ 'apply_product_ids[]' => [ '3' ] ] ), [ 'apply_product_ids[]' => null ] ), $say( 'products', $cell[0] ) ],
				'建立'                 => [ $c_no( 'discount', $more, [ 'title' => 'A', 'apply_scope' => 'categories' ], true ), $say( 'categories', $cell[1] ) ],
				'免運只選規格'         => [ $c_no( 'discount', $at( 'products', $ship ), $edit ), $one ? $fine : $say( 'products', $cell[0] ) ],
				'免運什麼都沒選'       => [ $c_no( 'discount', $at( 'products', [ 'type' => 'free_shipping' ] ), $edit ), $say( 'products', $one ? "{$cell[0]}或{$cell[3]}" : $cell[0] ) ],
				'別的類型只選規格'     => [ $c_no( 'discount', $at( 'products', [ 'type' => 'simple' ] + $ship ), $edit ), $say( 'products', $cell[0] ) ],
				'同一次給商品'         => [ $c_no( 'discount', $at( 'products' ), $edit + [ 'apply_product_ids[]' => [ '3' ] ] ), $fine ],
				'同一次換範圍並選好'   => [ $c_no( 'discount', $at( 'products' ), [ 'apply_scope' => 'categories', 'apply_category_ids[]' => [ '1' ] ] ), $fine ],
				'同一次改回全部商品'   => [ $c_no( 'discount', $at( 'products' ), [ 'apply_scope' => 'all' ] ), $fine ],
				'混合只選品牌'         => [ $c_no( 'discount', $at( 'mixed', [ 'apply_brand_ids[]' => [ '5' ] ] ), $edit ), $fine ],
				'本來就有選'           => [ $c_no( 'discount', $at( 'categories', [ 'apply_category_ids[]' => [ '1' ] ] ), $edit ), $fine ],
				'全部商品'             => [ $c_no( 'discount', $at( 'all' ), $edit ), $fine ],
				'建立時選好'           => [ $c_no( 'discount', $more, [ 'title' => 'A', 'apply_scope' => 'products', 'apply_product_ids[]' => [ '3' ] ], true ), $fine ],
				'看不到那一格的不擋'   => [ YSCartPromotionValues::error( 'discount', $edit, [], $form, [] ), null ],
			]
		);
	}
);

echo "== F 用不到的欄位 ==\n";
/** 一種優惠、現在的值、要改的 → 擋下時的那幾句；沒有擋回空字串。 */
$c_use = static function ( string $kind, array $set, array $changes, bool $new = false ) use ( $c_edit, $c_make, $c_code, $c_text ): string {
	$r = $new ? $c_make( $kind, $changes ) : $c_edit( $kind, $set, $changes );
	return 'ys_mcp_yscart_field_unused' === $c_code( $r ) ? $c_text( $r ) : ( is_wp_error( $r ) ? '別的錯誤：' . $c_text( $r ) : '' );
};
$c_try(
	'[F1] 折扣：說清楚是哪個類型（贈送方式、適用範圍）用不到、要改哪一欄成什麼；一起改類型的用改完之後的類型判斷',
	static function () use ( $c_use, $c_same ) {
		$simple = [ 'type' => 'product_amount', 'min_amount' => '1000' ];
		$gift   = [ 'type' => 'gift', '_rules' => [ [ '1500', '', '', '', '3' ] ] ];
		return $c_same(
			[
				'買幾件'           => [ $c_use( 'discount', $simple, [ 'bxgy_rules[0][threshold_qty]' => '3' ] ), '「折扣類型」是「商品滿額折」時不會存「第 1 階「買 2 送 1」的買幾件」。要改它，請在同一次把「折扣類型」（type）一起改成「買 X 送 Y」（buy_x_get_y）；不是的話，這一欄就不要改。這次沒有送出。' ],
				'連類型一起改'     => [ $c_use( 'discount', $simple, [ 'type' => 'buy_x_get_y', 'bxgy_rules[0][threshold_qty]' => '3' ] ), '' ],
				'改完就用不到'     => [ $c_use( 'discount', $simple, [ 'type' => 'buy_x_get_y', 'min_amount' => '2000' ] ), '「折扣類型」改成「買 X 送 Y」之後不會存「最低消費金額」。要改它，請在同一次把「折扣類型」（type）一起改成「商品滿額折」（product_amount）、「訂單滿額折」（order_amount）、「免運活動」（free_shipping）或「滿額贈」（gift）；不是的話，這一欄就不要改。這次沒有送出。' ],
				'好幾欄一起說'     => [ $c_use( 'discount', $simple, [ 'min_qty' => '2', 'rules[new1][threshold_amount]' => '500', 'rules[new1][discount_value]' => '50', 'apply_product_ids[]' => [ '1' ] ] ), '「折扣類型」是「商品滿額折」時不會存「最低數量」。要改它，請在同一次把「折扣類型」（type）一起改成「免運活動」（free_shipping）或「滿額贈」（gift）；不是的話，這一欄就不要改。「折扣類型」是「商品滿額折」時不會存「門檻金額」。要改它，請在同一次把「折扣類型」（type）一起改成「階梯折扣」（step_discount）或「滿額贈」（gift）；不是的話，這一欄就不要改。「折扣類型」是「商品滿額折」時不會存「折扣值」。要改它，請在同一次把「折扣類型」（type）一起改成「階梯折扣」（step_discount）；不是的話，這一欄就不要改。「適用範圍」是「全部商品」時不會存「指定商品」。要改它，請在同一次把「適用範圍」（apply_scope）一起改成「指定商品」（products）；不是的話，這一欄就不要改。這次沒有送出。' ],
				'贈送方式'         => [ $c_use( 'discount', $gift, [ 'rules[0][gift_qty]' => '2' ] ), '「贈送方式」是「最低價免費」時不會存「第 1 條規則「滿 $1,500」的贈品數量」。要改它，請在同一次把「贈送方式」（gift_mode）一起改成「自選贈品」（pick_one）或「階梯贈品」（tiered）；不是的話，這一欄就不要改。這次沒有送出。' ],
				'自選贈品沒有門檻' => [ $c_use( 'discount', [ 'gift_mode' => 'pick_one' ] + $gift, [ 'rules[0][threshold_amount]' => '2000' ] ), '「贈送方式」是「自選贈品」時不會存「第 1 條規則「滿 $1,500」的門檻金額」。要改它，請在同一次把「贈送方式」（gift_mode）一起改成「階梯贈品」（tiered）；不是的話，這一欄就不要改。這次沒有送出。' ],
				'階梯折扣沒有贈品' => [ $c_use( 'discount', [ 'type' => 'step_discount' ] + $gift, [ 'rules[0][gift_qty]' => '2' ] ), '「折扣類型」是「階梯折扣」時不會存「第 1 條規則「滿 $1,500」的贈品數量」。要改它，請在同一次把「折扣類型」（type）一起改成「滿額贈」（gift）；不是的話，這一欄就不要改。這次沒有送出。' ],
				'固定金額的上限'   => [ $c_use( 'discount', $simple, [ 'max_discount' => '300' ] ), '「折扣方式」是「固定金額」時不會存「折扣上限」。要改它，請在同一次把「折扣方式」（discount_method）一起改成「百分比」（percent）；不是的話，這一欄就不要改。這次沒有送出。' ],
				'百分比有上限'     => [ $c_use( 'discount', [ 'discount_method' => 'percent' ] + $simple, [ 'max_discount' => '300' ] ), '' ],
				'基本折扣有上限'   => [ $c_use( 'discount', [ 'type' => 'simple' ], [ 'max_discount' => '300' ] ), '' ],
				'整筆折一次'       => [ $c_use( 'discount', [ 'type' => 'simple', 'discount_method' => 'percent' ], [ 'simple_fixed_scope' => 'per_order' ] ), '「折扣方式」是「百分比」時不會存「套用方式」。要改它，請在同一次把「折扣方式」（discount_method）一起改成「固定金額」（fixed）；不是的話，這一欄就不要改。這次沒有送出。' ],
				'每月的日子'       => [ $c_use( 'discount', $simple, [ 'schedule_day_from' => '10' ] ), '「排程模式」是「永久有效」時不會存「每月起始日」。要改它，請在同一次把「排程模式」（schedule_ui_mode）一起改成「每月循環」（recurring）；不是的話，這一欄就不要改。這次沒有送出。' ],
				'一起改成每月循環' => [ $c_use( 'discount', $simple, [ 'schedule_ui_mode' => 'recurring', 'schedule_day_from' => '10' ] ), '' ],
				'一起給就會存'     => [ $c_use( 'discount', $simple, [ 'schedule_ui_mode' => 'recurring', 'schedule_mode' => 'monthly', 'schedule_day_from' => '10', 'start_at' => '2027-01-01T00:00' ] ), '' ],
				'改成永久又給日期' => [ $c_use( 'discount', $simple, [ 'schedule_ui_mode' => 'always', 'start_at' => '2027-01-01T00:00' ] ), '「排程模式」是「永久有效」時不會存「開始時間」。要改它，請在同一次把「排程模式」（schedule_ui_mode）一起改成「限定期間」（scheduled）或「每月循環」（recurring）；不是的話，這一欄就不要改。這次沒有送出。' ],
				'只給日期會自動換' => [ $c_use( 'discount', $simple, [ 'start_at' => '2027-01-01T00:00' ] ), '' ],
				'清空與沒有變'     => [ $c_use( 'discount', $simple, [ 'min_qty' => '', 'bxgy_rules[0][threshold_qty]' => '2', 'set_target' => '' ] ), '別的錯誤：後台表單上沒有「set_target」這個欄位，沒有送出。先用 yscart-admin-form-get 看有哪些欄位。' ],
				'清空不擋'         => [ $c_use( 'discount', $simple, [ 'min_qty' => '', 'bxgy_rules[0][threshold_qty]' => '2', 'is_cyclic' => false ] ), '' ],
			]
		);
	}
);
$c_try(
	'[F2] 其他五種：優惠券、加價購、購物金活動與規則、會員等級，一層一層往外說要先改哪一欄；建立也一樣，給空的不擋',
	static function () use ( $c_use, $c_same ) {
		$say = static fn( string $text ): string => 1 === preg_match( '/^「(.+?)」(是「.+?」時|沒有打開時|改成「.+?」之後|改成關之後)不會存(.+?)。要改它，請在同一次把「.+?」（(\w+)）一起改成(.+?)；/u', $text, $m ) ? "{$m[1]} {$m[2]}：{$m[3]} → {$m[4]}：{$m[5]}" : $text;
		return $c_same(
			[
				'免運券的折扣值'   => [ $say( $c_use( 'coupon', [ 'discount_type' => 'free_shipping' ], [ 'discount_value' => '50' ] ) ), '折扣類型 是「免運」時：「折扣值」 → discount_type：「固定金額」（fixed）或「百分比」（percent）' ],
				'直接領取的領取碼' => [ $say( $c_use( 'coupon', [], [ 'claim_code' => 'ABC' ] ) ), '領取方式 是「直接領取」時：「領取碼」 → claim_method：「輸碼領取」（code）' ],
				'沒有公開的領取數' => [ $say( $c_use( 'coupon', [], [ 'max_claims' => '50', 'claim_start' => '2027-01-01T00:00' ] ) ), '領取方式 是「直接領取」時：「最大領取數」、「領取開始」 → claim_method：「輸碼領取」（code）或「連結領取」（link）' ],
				'公開就能領'       => [ $c_use( 'coupon', [], [ 'show_in_center' => true, 'max_claims' => '50' ] ), '' ],
				'建立免運券'       => [ $say( $c_use( 'coupon', [], [ 'code' => 'A', 'discount_type' => 'free_shipping', 'max_discount' => '50' ], true ) ), '折扣類型 改成「免運」之後：「折扣上限」 → discount_type：「固定金額」（fixed）或「百分比」（percent）' ],
				'建立給 0 不擋'    => [ $c_use( 'coupon', [], [ 'code' => 'A', 'discount_type' => 'free_shipping', 'discount_value' => '0', 'max_discount' => '' ], true ), '' ],
				'加價購的門檻'     => [ $say( $c_use( 'addon_campaign', [ 'trigger_type' => 'amount', 'trigger_amount' => '500' ], [ 'trigger_qty' => '2' ] ) ), '觸發條件 是「滿額觸發」時：「觸發數量」 → trigger_type：「滿件觸發」（qty）' ],
				'加價購一起改'     => [ $c_use( 'addon_campaign', [ 'trigger_type' => 'amount' ], [ 'trigger_type' => 'qty', 'trigger_qty' => '2' ] ), '' ],
				'固定加碼金額'     => [ $say( $c_use( 'credit_campaign', [ 'multiplier' => '2' ], [ 'bonus_amount' => '50' ] ) ), '活動類型 是「倍率加碼」時：「固定加碼金額（$）」 → campaign_type：「固定加碼」（bonus）或「額外定額加碼」（fixed）' ],
				'倍率'             => [ $say( $c_use( 'credit_campaign', [ 'campaign_type' => 'bonus', 'bonus_amount' => '50' ], [ 'multiplier' => '3' ] ) ), '活動類型 是「固定加碼」時：「倍率」 → campaign_type：「倍率加碼」（multiplier）' ],
				'建立註冊禮給倍率' => [ $say( $c_use( 'credit_campaign', [], [ 'campaign_name' => 'A', 'trigger' => 'register', 'fixed_amount' => '100', 'multiplier' => '2' ], true ) ), '觸發條件 改成「會員註冊」之後：「倍率」 → trigger：「訂單付款」（paid）' ],
				'付款活動給贈送額' => [ $say( $c_use( 'credit_campaign', [], [ 'campaign_name' => 'A', 'fixed_amount' => '100' ], true ) ), '觸發條件 是「訂單付款」時：「贈送金額」 → trigger：「會員註冊」（register）、「第一次購物」（first_purchase）、「生日」（birthday）或「第一次填寫生日」（birthday_fill）' ],
				'生日沒有優先順序' => [ $say( $c_use( 'credit_campaign', [], [ 'campaign_name' => 'A', 'trigger' => 'birthday', 'fixed_amount' => '100', 'priority' => '3' ], true ) ), '觸發條件 改成「生日」之後：「優先順序」 → trigger：「會員註冊」（register）、「第一次購物」（first_purchase）或「第一次填寫生日」（birthday_fill）' ],
				'第一次購物門檻'   => [ $say( $c_use( 'credit_campaign', [], [ 'campaign_name' => 'A', 'trigger' => 'register', 'fixed_amount' => '1', 'first_purchase_min_order_amount' => '500' ], true ) ), '觸發條件 改成「會員註冊」之後：「最低消費」 → trigger：「第一次購物」（first_purchase）' ],
				'規則的日期'       => [ $say( $c_use( 'credit_rule', [ 'schedule_ui_mode' => 'scheduled' ], [ 'schedule_ui_mode' => 'always', 'end_at' => '2027-01-01T00:00' ] ) ), '排程模式 改成「永久有效」之後：「結束時間」 → schedule_ui_mode：「限定期間」（scheduled）' ],
				'永久沒有續約'     => [ $say( $c_use( 'member_tier', [], [ 'renew_amount' => '3000' ] ) ), '有效期類型 是「永久」時：「續約消費門檻」 → duration_type：「指定時長」（period）或「指定到期日」（fixed_date）' ],
				'續約沒有打開'     => [ $say( $c_use( 'member_tier', [ 'duration_type' => 'period' ], [ 'renew_enabled' => false, 'renew_type' => 'orders' ] ) ), '啟用自動續約 改成關之後：「續約方式」 → renew_enabled：打開（true）' ],
				'續約方式'         => [ $say( $c_use( 'member_tier', [ 'duration_type' => 'period' ], [ 'renew_order_count' => '3' ] ) ), '續約方式 是「消費金額達標」時：「續約訂單數量」 → renew_type：「訂單數量達標」（orders）' ],
				'指定等級'         => [ $say( $c_use( 'member_tier', [ 'duration_type' => 'fixed_date' ], [ 'downgrade_tier_id' => '1' ] ) ), '到期後降到哪裡 是「降到最低等級」時：「指定降到的等級」 → downgrade_target：「指定等級」（specific）' ],
				'期間累計'         => [ $say( $c_use( 'member_tier', [], [ 'upgrade_period_months' => '6' ] ) ), '升級計算方式 是「歷史累計消費」時：「回溯期間」 → upgrade_type：「期間累計消費」（period_total）' ],
				'期間的計算方式'   => [ $say( $c_use( 'member_tier', [ 'upgrade_type' => 'period_total' ], [ 'upgrade_period_start' => '2027-01-01' ] ) ), '期間的計算方式 是「回溯月數」時：「起始日期」 → upgrade_period_type：「指定起迄日期」（fixed_dates）' ],
				'到期日'           => [ $say( $c_use( 'member_tier', [ 'duration_type' => 'period' ], [ 'duration_fixed_date' => '2027-12-31' ] ) ), '有效期類型 是「指定時長」時：「到期日」 → duration_type：「指定到期日」（fixed_date）' ],
				'有效時間'         => [ $say( $c_use( 'member_tier', [ 'duration_type' => 'fixed_date' ], [ 'duration_months' => '6', 'duration_unit' => 'years' ] ) ), '有效期類型 是「指定到期日」時：「有效時間」、「有效時間的單位」 → duration_type：「指定時長」（period）' ],
				'全站折扣沒有打開' => [ $say( $c_use( 'member_tier', [], [ 'default_discount_percent' => '5' ] ) ), '全站折扣 沒有打開時：「全站折扣的百分比」 → enable_discount：打開（true）' ],
			]
		);
	}
);
$c_try(
	'[F3] 送出前用當下的表單再檢查一次：讀過之後類型被改掉也擋得到；看不出現在的值就不擋；類型一起改時，後台鎖住的那一格要先打開才填得進去',
	static function () use ( $c_form, $c_fake, $c_same, $c_code, $c_text ) {
		$form  = $c_form( 'credit_campaign', [ 'multiplier' => '2' ] );
		$parts = YSCartPromotionForm::parts( $form, 'credit_campaign' );
		$open  = $c_form( 'credit_campaign', [ 'multiplier' => '2' ] );
		$tier  = $c_form( 'member_tier', [ 'duration_type' => 'period' ] );
		$stay  = $c_form( 'discount' );
		$put   = static fn( YSCartForm $f, string $kind, array $changes ) => YSCartRecordTools::fill( $f, $kind, $changes, [] );
		$got   = [ $put( $open, 'credit_campaign', [ 'campaign_type' => 'bonus', 'bonus_amount' => '50' ] ), $put( $tier, 'member_tier', [ 'downgrade_target' => 'specific', 'downgrade_tier_id' => '1' ] ), $put( $form, 'credit_campaign', [ 'bonus_amount' => '50' ] ), $put( $stay, 'discount', [ 'max_uses_per_customer' => '3' ] ) ];
		$sent  = static fn( YSCartForm $f, string $name ): array => array_values( array_column( array_filter( $f->pairs(), static fn( array $p ): bool => $p[0] === $name ), 1 ) );
		return $c_same(
			[
				'當下的表單' => [ [ $c_code( $got[2] ), 0 === strpos( $c_text( $got[2] ), '「活動類型」是「倍率加碼」時不會存「固定加碼金額（$）」' ) ], [ 'ys_mcp_yscart_field_unused', true ] ],
				'打開加碼'   => [ [ $got[0], $sent( $open, 'bonus_amount' ), $sent( $open, 'campaign_type' ) ], [ true, [ '50' ], [ 'bonus' ] ] ],
				'打開等級'   => [ [ $got[1], $sent( $tier, 'downgrade_tier_id' ) ], [ true, [ '1' ] ] ],
				'其他照鎖'   => [ $c_code( $got[3] ), 'ys_mcp_yscart_field_disabled' ],
				'看不出來'   => [ YSCartPromotionUse::error( 'credit_campaign', [ 'bonus_amount' => '50' ], [], array_diff_key( $parts['meta'], [ 'campaign_type' => 1 ] ), [] ), null ],
			]
		);
	}
);

echo "== G 跟 YS CART 的原始碼核對 ==\n";
$c_source = static fn( string $class ): string => class_exists( $class ) ? (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( (string) ( new \ReflectionClass( $class ) )->getFileName() ) ) : '';
if ( ! $c_real ) {
	$c_skipped( '[G1]～[G9] YS CART 存檔時清掉哪些欄位、拒絕哪些值', '沒有 YS CART' );
} else {
	$c_policy = '\YangSheep\Ecommerce\Services\Discount\YSDiscountAdminPolicy';
	/** 照這裡的規則，這一欄在這些選擇下會不會存。 */
	$c_kept = static function ( string $kind, string $field, array $now ): bool {
		$fields = [ $field => [ 'label' => $field, 'kind' => 'text', 'names' => [], 'value' => '' ] ];
		foreach ( $now as $name => $value ) {
			$fields[ $name ] = [ 'label' => $name, 'kind' => is_bool( $value ) ? 'checkbox' : 'select', 'names' => [], 'value' => $name === $field ? null : $value ]; // 要改的那一欄本身當成還不知道原來的值，才算有改。
		}
		return null === YSCartPromotionUse::error( $kind, [ $field => $now[ $field ] ?? '7' ], [], $fields, [] );
	};
	$c_try(
		'[G1] 折扣：規則列裡的格子與折扣上限，每一種類型、贈送方式都跟 YS CART 存檔時清掉的一樣',
		static function () use ( $c_policy, $c_kept ) {
			$bad = [];
			foreach ( [ 'step_discount' => [ 'cheapest' ], 'gift' => [ 'pick_one', 'specific', 'tiered' ] ] as $type => $modes ) {
				foreach ( $modes as $mode ) {
					$row   = [ 'threshold_amount' => 100.0, 'threshold_qty' => 7, 'discount_method' => 'percent', 'discount_value' => 7.0, 'gift_product_id' => 7, 'gift_variant_id' => 7, 'gift_qty' => 7 ];
					$saved = $c_policy::rules_for_type( [ 'type' => $type, 'gift_mode' => $mode ], [ $row ] )[0];
					foreach ( $row as $cell => $value ) {
						if ( $c_kept( 'discount', "rules[0][{$cell}]", [ 'type' => $type, 'gift_mode' => $mode, 'apply_scope' => 'all' ] ) !== ( $saved[ $cell ] === $value ) ) {
							$bad[] = "{$type}／{$mode}／{$cell}：YS CART 存成 " . wp_json_encode( $saved[ $cell ] );
						}
					}
				}
			}
			$base = [ 'title' => 'A', 'min_amount' => 1000, 'min_qty' => 9, 'set_target_qty' => 3, 'free_qty' => 1, 'gift_mode' => 'cheapest', 'apply_scope' => 'all', 'nth_tiers' => '[{"nth":2,"method":"percent","value":5}]', 'cross_groups' => '[{"min_qty":1,"category_ids":[1]},{"min_qty":1,"category_ids":[2]}]' ];
			foreach ( [ 'simple', 'product_amount', 'product_qty', 'order_amount', 'order_qty', 'step_discount', 'bundle', 'set', 'nth_item', 'free_shipping' ] as $type ) {
				foreach ( [ 'fixed', 'percent' ] as $method ) {
					$saved = $c_policy::normalize( [ 'type' => $type, 'discount_method' => $method, 'discount_value' => 5, 'max_discount' => 7 ] + $base );
					if ( $c_kept( 'discount', 'max_discount', [ 'type' => $type, 'discount_method' => $method, 'gift_mode' => 'cheapest', 'apply_scope' => 'all' ] ) !== ( 7 == $saved['max_discount'] ) ) { // phpcs:ignore Universal.Operators.StrictComparisons -- 數字的型別兩版不同。
						$bad[] = "{$type}／{$method}／折扣上限：YS CART 存成 " . wp_json_encode( $saved['max_discount'] );
					}
				}
			}
			return [] === $bad ? true : implode( "\n", $bad );
		}
	);
	$c_try(
		'[G2] 會員等級：每一種選擇的組合都跟 YS CART 存檔時清掉的一樣',
		static function () use ( $c_kept ) {
			$clear = new \ReflectionMethod( '\YangSheep\Ecommerce\Admin\YSMemberTierAdmin', 'clear_inactive_tier_fields' );
			PHP_VERSION_ID < 80100 && $clear->setAccessible( true );
			$cells = [ 'upgrade_period_type' => 'fixed_dates', 'upgrade_period_months' => 7, 'upgrade_period_start' => '2027-01-01', 'upgrade_period_end' => '2027-02-01', 'duration_months' => 7, 'duration_unit' => 'years', 'duration_fixed_date' => '2027-03-01', 'renew_enabled' => 1, 'renew_type' => 'orders', 'renew_amount' => 7, 'renew_order_count' => 7, 'downgrade_enabled' => 1, 'downgrade_target' => 'specific', 'downgrade_tier_id' => 7 ];
			$bad   = [];
			foreach ( [ 'all_time', 'period_total' ] as $up ) {
				foreach ( [ 'months', 'fixed_dates' ] as $by ) {
					foreach ( [ 'permanent', 'period', 'fixed_date' ] as $long ) {
						foreach ( [ [ 0, 'amount', 0, 'lowest' ], [ 1, 'amount', 1, 'one_step' ], [ 1, 'orders', 1, 'specific' ], [ 1, 'amount', 0, 'specific' ], [ 0, 'orders', 1, 'lowest' ] ] as [ $renew, $how, $down, $to ] ) {
							$now   = [ 'upgrade_type' => $up, 'upgrade_period_type' => $by, 'duration_type' => $long, 'renew_enabled' => $renew, 'renew_type' => $how, 'downgrade_enabled' => $down, 'downgrade_target' => $to ];
							$saved = $clear->invoke( null, $now + $cells );
							foreach ( $cells as $name => $value ) {
								$see = [ 'renew_enabled' => (bool) $renew, 'downgrade_enabled' => (bool) $down ] + $now;
								if ( isset( $now[ $name ] ) ) {
									if ( (string) $now[ $name ] === (string) ( [ 'upgrade_period_type' => 'months', 'renew_enabled' => 0, 'renew_type' => 'amount', 'downgrade_enabled' => 0, 'downgrade_target' => 'lowest' ][ $name ] ) ) {
										continue; // 選的跟清掉之後的一樣，看不出來。
									}
									$value = $now[ $name ];
								}
								if ( $c_kept( 'member_tier', $name, $see ) !== ( $saved[ $name ] === $value ) ) {
									$bad[] = wp_json_encode( $now ) . "／{$name}：YS CART 存成 " . wp_json_encode( $saved[ $name ] );
								}
							}
						}
					}
				}
			}
			return [] === $bad ? true : implode( "\n", array_slice( $bad, 0, 12 ) );
		}
	);
	$c_try(
		'[G3] 優惠券、購物金、會員等級的權益、排程：自己列的規則，YS CART 存檔的那幾行還是一樣的寫法',
		static function () use ( $c_source, $c_has ) {
			$all = [
				'\YangSheep\Ecommerce\Admin\YSCouponAdmin'         => [
					"[ 'fixed' => [ 'discount_value', 'max_discount' ], 'percent' => [ 'discount_value', 'max_discount' ], 'free_shipping' => [] ]",
					"\$claim_managed_fields = [ 'max_claims', 'claim_start', 'claim_end' ];",
					"'direct' === \$claim_method && ! \$show_in_center ? 'legacy' : 'managed', [ 'legacy' => [], 'managed' => \$claim_managed_fields ]",
					"\$claim_code = null;",
					"if ( 'code' === \$claim_method ) { \$claim_code = YSCouponClaimService::canonicalize_claim_code(",
					"if ( 'relative_days' !== (string) ( \$sched['ui_mode'] ?? '' ) ) { return \$sched; } \$sched['start'] = null; \$sched['end'] = null;",
				],
				'\YangSheep\Ecommerce\Admin\YSCreditCampaignAdmin' => [
					"if ( YSCreditCampaignFields::TRIGGER_PAID !== \$trigger ) { self::handle_rule_save(",
					"foreach ( [ 'fixed_amount', 'expire_days', 'priority', 'is_active', 'member_tier_ids', '_ys_credit_rule_field_member_tier_ids' ] as \$key )",
					"if ( 'first_purchase' === \$trigger && array_key_exists( 'first_purchase_min_order_amount', \$post ) )",
					"if ( ! in_array( \$trigger, YSCreditCampaignFields::PRIORITY_TRIGGERS, true ) ) { unset( \$rule_post['priority'] ); }",
				],
				'\YangSheep\Ecommerce\Admin\YSMemberTierAdmin'     => [
					"isset( \$_POST['enable_discount'] ) && ! empty( \$_POST['default_discount_percent'] )",
					"isset( \$_POST['enable_birthday'] ) && ! empty( \$_POST['birthday_credit'] )",
					"isset( \$_POST['enable_order_credit'] ) && ! empty( \$_POST['order_credit_percent'] )",
				],
				'\YangSheep\Ecommerce\Admin\YSDiscountAdmin'       => [ "if ( 'monthly' !== \$mode ) { return null; }" ],
				'\YangSheep\Ecommerce\Admin\YSAdminApp'            => [ "if ( 'always' === \$ui_mode ) { \$start = null; \$end = null; }" ],
			];
			$bad = [];
			foreach ( $all as $class => $lines ) {
				$code = $c_source( $class );
				foreach ( $lines as $line ) {
					if ( ! $c_has( $code, [ $line ] ) ) {
						$bad[] = "{$class}：找不到 {$line}";
					}
				}
			}
			return [] === $bad ? true : implode( "\n", $bad );
		}
	);
	$c_try(
		'[G4] 直接問 YS CART 的四個判斷都還在；整筆折一次只有基本折扣加固定金額',
		static function () use ( $c_policy, $c_source, $c_has ) {
			$bad = [];
			foreach ( [ 'YANGSHEEP' => is_callable( [ $c_policy, 'form_fields_in_use' ] ), 'BY_TYPE' => defined( '\YangSheep\Ecommerce\Services\Credit\YSCreditCampaignFields::BY_TYPE' ), 'EVENT_TYPES' => defined( '\YangSheep\Ecommerce\Services\Credit\YSCreditRuleFields::EVENT_TYPES' ), 'BY_TRIGGER' => defined( '\YangSheep\Ecommerce\Services\Addon\YSAddonCampaignFields::BY_TRIGGER' ) ] as $name => $ok ) {
				$bad = $ok ? $bad : array_merge( $bad, [ $name ] );
			}
			foreach ( [ [ 'simple', 'fixed', true ], [ 'simple', 'percent', false ], [ 'order_amount', 'fixed', false ] ] as [ $type, $method, $want ] ) {
				$saved = $c_policy::apply_simple_fixed_scope( [ 'type' => $type, 'discount_method' => $method, 'discount_value' => 50, 'max_discount' => null ], 'per_order' );
				if ( ( null !== $saved['max_discount'] ) !== $want ) {
					$bad[] = "整筆折一次 {$type}／{$method}：" . wp_json_encode( $saved );
				}
			}
			return [] === $bad ? true : implode( "\n", $bad );
		}
	);
	$c_try(
		'[G5] 折扣值是整組賣多少的三種類型、那一件賣多少的方式、每月循環的日子與起訖日、後台的商品選單只列 500 個：YS CART 還是這樣寫',
		static function () use ( $c_source, $c_has ) {
			$list = "WHERE status IN (%s,%s) ORDER BY title ASC LIMIT %d\", 'publish', 'hidden', 500 )";
			$all  = [
				'\YangSheep\Ecommerce\Handlers\YSDiscountEngine' => [
					"// discount_value 為「整組固定價」 \$total_discount += max( 0.0, \$original - \$value );",
					"// 固定組合價：original - value（不得為負） if ( \$value <= 0 ) { return 0.0; } \$total_discount += max( 0.0, \$original - \$value );",
					"\$total_discount += max( 0.0, \$bundle_original - \$value );",
					"} elseif ( 'fixed_price' === \$method ) { \$unit_discount = max( 0.0, \$unit_price - max( 0.0, \$value ) );",
				],
				'\YangSheep\Ecommerce\Admin\YSDiscountAdmin' => [ "if ( \$df < 1 || \$df > 31 || \$dt < 1 || \$dt > 31 ) { return null; }", $list ],
				'\YangSheep\Ecommerce\Admin\YSCouponAdmin'   => [ $list ],
			];
			$bad = [];
			foreach ( $all as $class => $lines ) {
				$code = $c_source( $class );
				foreach ( $lines as $line ) {
					if ( ! $c_has( $code, [ $line ] ) ) {
						$bad[] = "{$class}：找不到 {$line}";
					}
				}
			}
			$js = (string) file_get_contents( YS_ECOMMERCE_PATH . 'assets/js/admin/ys-ec-schedule-field.js' );
			if ( ! $c_has( $js, [ "meta.value = 'recurring' === mode ? 'monthly' : 'once';" ] ) ) {
				$bad[] = '排程模式的 JS 改了';
			}
			return [] === $bad ? true : implode( "\n", $bad );
		}
	);
	$c_try(
		'[G6] 優惠券固定金額的小數、每件折的上限、紅配綠的組數：擋的跟 YS CART 拒絕的一模一樣',
		static function () use ( $c_policy, $c_source, $c_has ) {
			$bad  = [];
			$m    = static fn( string $kind, $value, array $names = [] ): array => [ 'label' => 'x', 'kind' => $kind, 'names' => $names, 'value' => $value ];
			$most = \YangSheep\Ecommerce\Utils\YSPriceHelper::input_decimals();
			$had  = method_exists( '\YangSheep\Ecommerce\Admin\YSCouponAdmin', 'fixed_discount_decimal_places' ); // 3.0.5.1 沒有這個檢查，99.5 照收。
			$ask  = $had ? new \ReflectionMethod( '\YangSheep\Ecommerce\Admin\YSCouponAdmin', 'fixed_discount_decimal_places' ) : null;
			if ( $had !== $c_has( $c_source( '\YangSheep\Ecommerce\Admin\YSCouponAdmin' ), [ '固定金額折扣值須為整數' ] ) ) {
				$bad[] = 'YS CART 檢查優惠券固定金額小數的那一段換了名字';
			}
			foreach ( [ '50', '50.', '50.0', '50.5', '50.50', '50.55', '50.550', '50.555', '.5', '+5', '1e2', ' 50.5' ] as $text ) {
				$mine = null !== YSCartPromotionValues::error( 'coupon', [ 'discount_value' => $text ], [], [ 'discount_type' => $m( 'select', 'fixed' ), 'discount_value' => $m( 'number', '1' ) ], [] );
				if ( $mine !== ( $had && $ask->invoke( null, $text ) > $most ) ) {
					$bad[] = "優惠券 {$text}：" . ( $mine ? '多擋' : '沒擋到' );
				}
			}
			foreach ( [ 'simple', 'order_amount' ] as $type ) {
				foreach ( [ 'fixed', 'percent' ] as $method ) {
					foreach ( [ 'per_item', 'per_order' ] as $scope ) {
						foreach ( [ '', '0', '49.99', '49.996', '50', '50.00', '50.004', '50.01', '300' ] as $cap ) {
							$now = [ 'type' => $type, 'discount_method' => $method, 'discount_value' => '50', 'simple_fixed_scope' => $scope, 'max_discount' => $cap ];
							try {
								$c_policy::apply_simple_fixed_scope( [ 'max_discount' => ! empty( $cap ) ? (float) $cap : null, 'discount_value' => 50.0 ] + $now, $scope );
								$no = false;
							} catch ( \InvalidArgumentException $e ) {
								$no = true;
							}
							if ( $no !== ( null !== YSCartPromotionValues::error( 'discount', [ 'max_discount' => $cap ], [], array_map( static fn( $v ): array => $m( 'number', $v ), $now ), [] ) ) ) {
								$bad[] = "上限 {$type}／{$method}／{$scope}／{$cap}：" . ( $no ? '沒擋到' : '多擋' );
							}
						}
					}
				}
			}
			$tidy = new \ReflectionMethod( '\YangSheep\Ecommerce\Admin\YSDiscountAdmin', 'sanitize_cross_groups_input' );
			$rows = [ [ [ '1' ], [] ], [ [], [ '3' ] ], [ [ '0' ], [] ], [ [], [] ] ];
			foreach ( $rows as $a => $one ) {
				foreach ( $rows as $b => $two ) {
					$raw    = [];
					$fields = [ 'type' => $m( 'select', 'cross_category' ) ];
					foreach ( [ $one, $two ] as $i => $group ) {
						$raw[ $i ] = [ 'min_qty' => '1', 'category_ids' => $group[0], 'product_ids' => $group[1] ];
						$fields   += [ "cross_groups[{$i}][category_ids][]" => $m( 'checkbox_group', $group[0] ), "cross_groups[{$i}][product_ids][]" => $m( 'checkbox_group', $group[1] ) ];
					}
					try {
						$c_policy::normalize( [ 'title' => 'A', 'type' => 'cross_category', 'discount_method' => 'fixed', 'discount_value' => 50, 'apply_scope' => 'all', 'cross_groups' => $tidy->invoke( null, $raw ) ] );
						$no = false;
					} catch ( \InvalidArgumentException $e ) {
						$no = true;
					}
					if ( $no !== ( null !== YSCartPromotionValues::error( 'discount', [ 'title' => 'A' ], [], $fields, [] ) ) ) {
						$bad[] = "紅配綠 {$a}／{$b}：" . ( $no ? '沒擋到' : '多擋' );
					}
				}
			}
			return [] === $bad ? true : implode( "\n", $bad );
		}
	);
	$c_try(
		'[G7] 升級門檻的小數、購物金的有效天數、活動類型要一起給的那一格：擋的跟 YS CART 拒絕（或存成別的數字）的一模一樣',
		static function () {
			$bad  = [];
			$m    = static fn( string $kind, $value, array $names = [] ): array => [ 'label' => 'x', 'kind' => $kind, 'names' => $names, 'value' => $value ];
			$no   = static function ( callable $fn ): bool {
				try {
					$fn();
					return false;
				} catch ( \InvalidArgumentException $e ) {
					return true;
				}
			};
			$tell = static function ( string $what, bool $mine, bool $theirs ) use ( &$bad ): void {
				if ( $mine !== $theirs ) {
					$bad[] = $what . ( $mine ? '：多擋' : '：沒擋到' );
				}
			};
			foreach ( [ '2000', '2000.0', '1999.5', '0', '0.4', '1e3', ' 5' ] as $text ) {
				$tell( "升級門檻 {$text}", null !== YSCartPromotionValues::error( 'member_tier', [ 'upgrade_amount' => $text ], [], [ 'upgrade_amount' => $m( 'number', '1' ) ], [] ), abs( (float) \YangSheep\Ecommerce\Utils\YSPriceHelper::input_amount( $text ) - (float) $text ) > 0.001 );
			}
			$rules = '\YangSheep\Ecommerce\Services\Credit\YSCreditRuleFields';
			foreach ( [ '', '0', '30', '365000', '365001', '007', '1.5', '-1', '1e1' ] as $text ) {
				$tell( "有效天數 {$text}", null !== YSCartPromotionValues::error( 'credit_rule', [ 'expire_days' => $text ], [], [ 'trigger' => $m( 'hidden', 'register' ), 'expire_days' => $m( 'number', '90' ) ], [] ), $no( static fn() => $rules::prepare( [ 'rule_name' => 'A', 'rule_type' => 'register' ], [ 'fixed_amount' => '100', 'expire_days' => $text ], null ) ) );
			}
			$camp = '\YangSheep\Ecommerce\Services\Credit\YSCreditCampaignFields';
			$own  = [ 'multiplier' => 'multiplier', 'bonus' => 'bonus_amount', 'fixed' => 'bonus_amount' ];
			foreach ( [ null, 'multiplier', 'bonus', 'fixed' ] as $from ) { // null＝建立：空白表單預設倍率加碼。
				foreach ( $own as $to => $need ) {
					foreach ( [ null, '', '0', '0.00', '2' ] as $give ) {
						foreach ( [ '2.00', '0.00' ] as $kept ) {
							$was    = $from ?? 'multiplier';
							$old    = [ 'campaign_type' => $was, 'multiplier' => null === $from ? '' : $kept, 'bonus_amount' => 'multiplier' === $was ? '' : '50.00' ];
							$change = ( $was === $to ? [ 'campaign_name' => 'B' ] : [ 'campaign_type' => $to ] ) + ( null === $give ? [] : [ $need => $give ] );
							$post   = ( null === $give ? [] : [ $need => $give ] ) + ( $own[ $was ] === $need ? [ $need => $old[ $need ] ] : [] ); // 後台鎖住的那一格不會送出。
							$fields = [ 'trigger' => $m( 'hidden', 'paid' ), 'campaign_name' => $m( 'text', 'A' ), 'campaign_type' => $m( 'select', $was, [ 'multiplier' => '倍率加碼', 'bonus' => '固定加碼', 'fixed' => '額外定額加碼' ] ), 'multiplier' => $m( 'number', $old['multiplier'] ), 'bonus_amount' => $m( 'number', $old['bonus_amount'] ) ];
							$expect = null === $from ? [] : array_intersect_key( $old + [ 'campaign_name' => 'A' ], $change );
							$tell( ( $from ?? '建立' ) . " → {$to}，給 " . wp_json_encode( $give ) . "，原來 {$kept}", null !== YSCartPromotionValues::error( 'credit_campaign', $change, $expect, $fields, [] ), $no( static fn() => $camp::prepare( [ 'campaign_type' => $to ], $post, null === $from ? null : $old ) ) );
						}
					}
				}
			}
			return [] === $bad ? true : implode( "\n", array_unique( $bad ) );
		}
	);
	$c_try(
		'[G9] 起訖日期：放行的寫法 YS CART 都存得對；結束比開始早，擋的跟 YS CART 拒絕的一模一樣；看不懂的字 YS CART 照收，所以要先擋',
		static function () {
			$ask = static fn( string $from, string $to ): array => \YangSheep\Ecommerce\Admin\YSAdminApp::parse_schedule_input( [ 'schedule_ui_mode' => 'scheduled', 'start_at' => $from, 'end_at' => $to ], 'start_at', 'end_at' );
			$m   = [ 'label' => 'x', 'kind' => 'input', 'names' => [], 'value' => '' ];
			$no  = static fn( string $from, string $to ): bool => null !== YSCartPromotionValues::error( 'discount', [ 'start_at' => $from, 'end_at' => $to ], [], [ 'start_at' => $m, 'end_at' => $m ], [] );
			$ok  = [ '2027-02-28T23:59' => '2027-02-28 23:59:00', '2027-02-28 23:59' => '2027-02-28 23:59:00', '2027-02-28T23:59:30' => '2027-02-28 23:59:30', '2027-02-28 23:59:30' => '2027-02-28 23:59:30', ' 2028-02-29T00:00 ' => '2028-02-29 00:00:00' ];
			$bad = [];
			foreach ( $ok as $text => $stored ) {
				if ( $no( '', $text ) || $stored !== $ask( '', $text )['end'] ) {
					$bad[] = "「{$text}」存成 " . wp_json_encode( $ask( '', $text )['end'] );
				}
				foreach ( $ok as $other => $any ) {
					if ( $no( $text, $other ) !== ( '' !== $ask( $text, $other )['range_error'] ) ) {
						$bad[] = "「{$text}」到「{$other}」";
					}
				}
			}
			foreach ( [ '明年二月', '2027/2/31' ] as $text ) {
				if ( ! $no( '', $text ) || $text !== $ask( '', $text )['end'] || '' !== $ask( '', $text )['range_error'] ) {
					$bad[] = "「{$text}」YS CART 不照收了，可以不用先擋";
				}
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);
	$c_try(
		'[G10] 領取期間、最晚到期、會員等級的日期：擋的跟 YS CART 收不收一模一樣；到期日 YS CART 照存、卻看不懂，所以要先擋',
		static function () {
			$call = static function ( string $class, string $name, ...$args ) {
				$method = new \ReflectionMethod( $class, $name );
				PHP_VERSION_ID < 80100 && $method->setAccessible( true );
				return $method->invoke( null, ...$args );
			};
			$no    = static function ( string $kind, array $changes, array $set = [] ): bool {
				$m = [ 'label' => 'x', 'kind' => 'input', 'names' => [], 'value' => '' ];
				return null !== YSCartPromotionValues::error( $kind, $changes, [], array_map( static fn() => $m, $changes ) + $set, [] );
			};
			$text  = [ '2027-02-28T23:59', '2027-02-28 23:59', '2027-02-28T23:59:30', '2027-02-28 23:59:30', ' 2028-02-29T00:00 ', '2027-02-28', '2027-02-29T00:00', '2027/2/28 10:00', '明年二月', '2027-2-8T10:00', '2027-02-28T24:00', '2027-02-28T10:00Z', '0000-00-00T00:00:00' ];
			$dates = [ '2027-01-01', '2027-02-28', '2028-02-29', '2027-02-29', '2027/2/28', '2027-2-8', '明年二月', '0000-00-00', '2027-02-28T00:00', '20270228' ];
			$bad   = [];
			foreach ( array_merge( [ '' ], $text ) as $a ) {
				foreach ( array_merge( [ '' ], $text ) as $b ) {
					$want = null !== \YangSheep\Ecommerce\Services\Coupon\YSCouponInputValidator::error( [ 'discount_value' => '50', 'claim_method' => 'link', 'claim_start' => $a, 'claim_end' => $b ] );
					if ( $want !== $no( 'coupon', [ 'claim_start' => $a, 'claim_end' => $b ] ) ) {
						$bad[] = "領取「{$a}」到「{$b}」，YS CART " . ( $want ? '拒絕' : '收' );
					}
				}
				$sched = $call( '\YangSheep\Ecommerce\Admin\YSCouponAdmin', 'relative_schedule_input', [ 'valid_days' => '30', 'valid_until' => $a ], [ 'ui_mode' => 'relative_days' ], true, 'link', false );
				if ( ( '' !== $sched['range_error'] ) !== $no( 'coupon', [ 'valid_until' => $a ] ) ) {
					$bad[] = "最晚到期「{$a}」，YS CART：" . wp_json_encode( $sched, 320 );
				}
			}
			foreach ( $dates as $a ) {
				foreach ( $dates as $b ) {
					$want = ! $call( '\YangSheep\Ecommerce\Admin\YSMemberTierAdmin', 'validate_upgrade_window', [ 'upgrade_period_type' => 'fixed_dates', 'upgrade_period_start' => $a, 'upgrade_period_end' => $b ] );
					if ( $want !== $no( 'member_tier', [ 'upgrade_period_start' => $a, 'upgrade_period_end' => $b ] ) ) {
						$bad[] = "起迄「{$a}」到「{$b}」，YS CART " . ( $want ? '拒絕' : '收' );
					}
				}
				if ( $call( '\YangSheep\Ecommerce\Handlers\YSMemberTierEngine', 'exact_tier_date', $a ) === $no( 'member_tier', [ 'duration_fixed_date' => $a ] ) ) {
					$bad[] = "到期日「{$a}」";
				}
			}
			if ( [] !== $call( '\YangSheep\Ecommerce\Admin\YSMemberTierAdmin', 'validate_tier_input', [ 'name' => 'A', 'duration_type' => 'fixed_date', 'duration_fixed_date' => '明年二月' ] ) ) {
				$bad[] = '到期日 YS CART 會自己拒絕了，可以不用先擋';
			}
			return [] === $bad ? true : implode( '；', array_slice( $bad, 0, 12 ) );
		}
	);
	$c_try(
		'[G11] 適用範圍沒有選東西：說不會折的跟 YS CART 算不到商品的一模一樣；紅配綠不看適用範圍、只看排除；結束時間 0000-00-00 當成已過期；手動套用不會折、贈品照送；購物金事件規則照優先順序挑一條',
		static function () use ( $c_source, $c_same ) {
			$rule  = '\YangSheep\Ecommerce\Services\Discount\YSDiscountEligibilityService';
			$cart  = [ [ 'product_id' => 3, 'variant_id' => 12, 'category_ids' => [ 1 ], 'quantity' => 1, 'unit_price' => 100 ] ];
			$names = [ 'apply_product_ids' => 3, 'apply_variant_ids' => 12, 'apply_category_ids' => 1, 'apply_brand_ids' => 5 ];
			if ( ! method_exists( '\YangSheep\Ecommerce\Services\Discount\YSDiscountAdminPolicy', 'variant_scope_in_use' ) ) {
				unset( $names['apply_variant_ids'] ); // 3.0.6 才有指定規格。
			}
			$bad = [];
			foreach ( [ 'all', 'products', 'categories', 'brands', 'mixed' ] as $scope ) {
				for ( $bits = 0; $bits < 2 ** count( $names ); $bits++ ) {
					$row = [ 'type' => 'free_shipping', 'apply_scope' => $scope ];
					foreach ( array_keys( $names ) as $n => $name ) {
						$row[ $name ] = $bits & ( 1 << $n ) ? "[{$names[ $name ]}]" : ( 0 === $n ? '[]' : null );
					}
					$none = [] === $rule::apply_scope_filter( (object) $row, $cart, static fn(): array => [ 5 ] );
					if ( $none !== ( '' !== YSCartPromotionUse::unpicked( YSCartPromotionRow::fields( 'discount', $row, [] ) ) ) ) {
						$bad[] = wp_json_encode( $row );
					}
				}
			}
			$cross  = [ 'type' => 'cross_category', 'apply_scope' => 'products', 'apply_product_ids' => null ];
			$cutoff = new \ReflectionMethod( '\YangSheep\Ecommerce\Services\Coupon\YSCouponClaimService', 'claim_window_error' );
			PHP_VERSION_ID < 80100 && $cutoff->setAccessible( true );
			$zero   = '0000-00-00 00:00:00';
			$engine = $c_source( '\YangSheep\Ecommerce\Handlers\YSDiscountEngine' );
			$gifts  = $c_source( '\YangSheep\Ecommerce\Handlers\YSGiftHandler' );
			$admin  = $c_source( '\YangSheep\Ecommerce\Admin\YSDiscountAdmin' );
			$pick   = static fn( array $rules ): int => (int) ( \YangSheep\Ecommerce\Services\Credit\YSFirstPurchaseCredit::select_rule( array_map( static fn( array $one ): array => [ 'id' => $one[0], 'priority' => $one[1], 'fixed_amount' => $one[2], 'min_order_amount' => null, 'expire_days' => 0, 'member_tier_ids' => [] ], $rules ), 1000, static fn(): bool => true )['rule']['id'] ?? 0 );
			return $c_same(
				[
					'範圍'           => [ $bad, [] ],
					'紅配綠不看範圍' => [ [ count( $rule::apply_scope_filter( (object) $cross, $cart, null, $rule::SET_PARTICIPATION, true ) ), YSCartPromotionUse::unpicked( YSCartPromotionRow::fields( 'discount', $cross, [] ) ), false !== strpos( $engine, "SET_PARTICIPATION, 'cross_category' === \$type );" ) ], [ 1, '', true ] ],
					'紅配綠看排除'   => [ $rule::apply_scope_filter( (object) ( [ 'exclude_product_ids' => '[3]' ] + $cross ), $cart, null, $rule::SET_PARTICIPATION, true ), [] ],
					'結束時間'       => [ [ false !== strpos( $engine, 'AND ( start_at IS NULL OR start_at <= %s ) AND ( end_at IS NULL OR end_at >= %s ) ORDER BY priority ASC, id ASC' ), false !== strpos( $engine, 'if ( $coupon->valid_to && $now > $coupon->valid_to ) {' ) ], [ true, true ] ],
					'領取期間'       => [ [ '' !== (string) $cutoff->invoke( null, (object) [ 'claim_start' => null, 'claim_end' => $zero ] ), $cutoff->invoke( null, (object) [ 'claim_start' => $zero, 'claim_end' => null ] ) ], [ true, null ] ],
					'手動套用'       => [ [ false !== strpos( $engine, 'return ! empty( $d->auto_apply ); } ) );' ), 1 === preg_match( '/->auto_apply\b/', $gifts ), false !== strpos( $admin, "YSAdminFormPartial::hidden( [ 'auto_apply' => '1' ] );" ), false !== strpos( $admin, "'手動套用'" ) ], [ true, false, true, true ] ],
					'第一次購物'     => [ [ $pick( [ [ 1, 5, 9000 ], [ 2, 1, 100 ] ] ), $pick( [ [ 1, 5, 9000 ], [ 2, 5, 100 ] ] ) ], [ 2, 1 ] ],
					'註冊、填生日'   => [ false !== strpos( $c_source( '\YangSheep\Ecommerce\Services\Member\YSBirthdayCreditRules' ), 'ORDER BY priority ASC, id ASC' ), true ],
					'哪幾種看'       => [ \YangSheep\Ecommerce\Services\Credit\YSCreditCampaignFields::PRIORITY_TRIGGERS, [ 'register', 'first_purchase', 'birthday_fill' ] ],
				]
			);
		}
	);
	$c_try(
		'[G8] 買 X 送 Y 有規則時只看規則的送幾件；贈品、免運、範圍加品牌、套用溫層的欄位：YS CART 還是這樣寫',
		static function () use ( $c_fake, $c_db, $c_same ) {
			$old = $c_db->tables;
			$ask = static function ( array $rules ) use ( $c_db, $c_fake ): array {
				$c_db->tables['ys_ec_discount_rules'] = $rules;
				$read = new \ReflectionMethod( '\YangSheep\Ecommerce\Handlers\YSDiscountEngine', 'buy_x_get_y_rules' );
				PHP_VERSION_ID < 80100 && $read->setAccessible( true );
				$all = $c_fake( static fn() => $read->invoke( new \YangSheep\Ecommerce\Handlers\YSDiscountEngine(), (object) [ 'id' => 99001, 'type' => 'buy_x_get_y', 'buy_qty' => 2, 'free_qty' => 7 ] ) );
				return array_map( static fn( $one ): int => (int) ( (array) $one )['gift_qty'], (array) $all );
			};
			$fits  = static fn( array $set, int $brand ): bool => \YangSheep\Ecommerce\Services\Discount\YSDiscountEligibilityService::is_item_eligible( (object) ( $set + [ 'apply_product_ids' => '[3]', 'apply_category_ids' => '[1]', 'apply_brand_ids' => '[5]' ] ), [ 'product_id' => 3, 'category_ids' => [ 1 ] ], [ $brand ] );
			$scope = [];
			foreach ( [ 'products', 'categories', 'mixed', 'all', 'brands' ] as $one ) {
				$scope[ $one ] = [ $fits( [ 'apply_scope' => $one ], 5 ), $fits( [ 'apply_scope' => $one ], 6 ), $fits( [ 'apply_scope' => $one, 'apply_product_ids' => '[9]', 'apply_category_ids' => '[9]' ], 5 ) ];
			}
			$field = '\YangSheep\Ecommerce\Admin\YSLayerTargetingField';
			$got   = [
				'有規則'   => [ $ask( [ [ 'discount_id' => 99001, 'threshold_qty' => 3, 'gift_qty' => 1 ] ] ), [ 1 ] ],
				'沒有規則' => [ $ask( [] ), [ 7 ] ],
				'範圍'     => [ $scope, [ 'products' => [ true, false, false ], 'categories' => [ true, false, false ], 'mixed' => [ true, false, false ], 'all' => [ true, false, true ], 'brands' => [ true, false, true ] ] ],
				'溫層'     => [ [ $field::COLUMN, $field::POST_KEYS . '[]', $field::LABEL ], [ 'apply_layer_keys', YSCartPromotionLayers::FIELD, '套用溫層' ] ],
				'溫層清單' => [ array_keys( array_intersect_key( \YangSheep\Ecommerce\Services\Cart\YSConfiguredPartitionCatalog::read(), [ 'partitions' => 1, 'state' => 1, 'authoritative' => 1 ] ) ), [ 'partitions', 'state', 'authoritative' ] ],
			];
			$c_db->tables = $old;
			return $c_same( $got );
		}
	);
}

echo "== H 讀取時查詢失敗 ==\n";
$c_try(
	'[H1] YS CART 的讀取工具中間有查詢失敗：回傳多一個說明；都成功、別的資料表、寫入、別的工具包、自己處理過的兩支、回錯誤的都不加',
	static function () use ( $c_db, $c_fake, $c_same ) {
		return $c_fake(
			static function () use ( $c_db, $c_same ) {
				$run = static function ( string $name, bool $writes, string $broken, array $sql, $back = [ 'items' => [] ] ) use ( $c_db ) {
					$c_db->broken = $broken;
					$got          = YSToolCaller::run_watched(
						'ys-mcp/' . $name,
						$writes,
						static function () use ( $c_db, $sql, $back ) {
							foreach ( $sql as $one ) {
								$c_db->get_results( $one );
							}
							return $back;
						}
					);
					$c_db->broken = '';
					return is_array( $got ) ? ( $got['read_warning'] ?? '沒有加' ) : $got;
				};
				$p     = $c_db->prefix;
				$first = [ "SELECT * FROM {$p}ys_ec_orders", "SELECT 1 FROM {$p}ys_ec_order_items" ];
				$text  = '這次讀取有資料庫查詢失敗，內容可能不完整；請再讀一次，不要當成沒有資料。';
				$err   = new \WP_Error( 'x', 'y' );
				return $c_same(
					[
						'前一句失敗'     => [ $run( 'yscart-orders-list', false, 'ys_ec_orders', $first ), $text ],
						'最後一句失敗'   => [ $run( 'yscart-orders-list', false, 'ys_ec_order_items', $first ), $text ],
						'舊的前綴'       => [ $run( 'yscart-orders-list', false, 'ys_ecommerce_x', [ "SELECT 1 FROM {$p}ys_ecommerce_x -- cards_", "SELECT 1 FROM {$p}ys_ec_orders" ] ), $text ],
						'都成功'         => [ $run( 'yscart-orders-list', false, '', $first ), '沒有加' ],
						'別的外掛的表'   => [ $run( 'yscart-orders-list', false, 'cards_other', [ "SELECT 1 FROM {$p}cards_other", $first[0] ] ), '沒有加' ],
						'別的表但提到'   => [ $run( 'yscart-orders-list', false, 'cards_other', [ "SELECT 1 FROM {$p}cards_other WHERE t = 'ys_ec_orders'", $first[0] ] ), '沒有加' ],
						'寫入工具'       => [ $run( 'yscart-order-note-add', true, 'ys_ec_orders', $first ), '沒有加' ],
						'別的工具包'     => [ $run( 'posts-list', false, 'ys_ec_orders', $first ), '沒有加' ],
						'會員資料'       => [ $run( 'yscart-customer-get', false, 'ys_ec_orders', $first ), '沒有加' ],
						'購物金明細'     => [ $run( 'yscart-customer-credit-ledger', false, 'ys_ec_orders', $first ), '沒有加' ],
						'回錯誤的照回'   => [ $run( 'yscart-orders-list', false, 'ys_ec_orders', $first, $err ), $err ],
					]
				);
			}
		);
	}
);
$c_try(
	'[H2] 之前留下的錯誤不算；丟例外照樣往外丟，filter 也拿掉',
	static function () use ( $c_db, $c_fake, $c_same ) {
		return $c_fake(
			static function () use ( $c_db, $c_same ) {
				$count            = static function (): int {
					$all = $GLOBALS['wp_filter']['query'] ?? null;
					return is_object( $all ) ? array_sum( array_map( 'count', $all->callbacks ) ) : array_sum( array_map( 'count', $GLOBALS['ys_cards_filters']['query'] ?? [] ) );
				};
				$c_db->last_error = 'old';
				$c_db->last_query = "SELECT 1 FROM {$c_db->prefix}ys_ec_orders";
				$before           = $count();
				$old              = YSToolCaller::run_watched( 'ys-mcp/yscart-status', false, static fn(): array => [ 'ok' => true ] );
				$threw            = '';
				try {
					YSToolCaller::run_watched(
						'ys-mcp/yscart-status',
						false,
						static function (): array {
							throw new \RuntimeException( '壞了' );
						}
					);
				} catch ( \RuntimeException $e ) {
					$threw = $e->getMessage();
				}
				return $c_same( [ '舊的錯誤' => [ $old, [ 'ok' => true ] ], '例外' => [ $threw, '壞了' ], 'filter' => [ $count(), $before ] ] );
			}
		);
	}
);

echo "== I 啟用與停用的核准單 ==\n";
/** 折扣活動資料表的一列（沒給的照 YS CART 新增時存的）。 */
$c_disc = static fn( array $set ): array => $set + [ 'type' => 'simple', 'discount_method' => 'fixed', 'discount_value' => '50.00', 'max_discount' => null, 'min_amount' => null, 'min_qty' => null, 'set_target_qty' => null, 'free_qty' => '1', 'buy_qty' => '2', 'gift_mode' => 'cheapest', 'is_cyclic' => '0', 'nth_tiers' => null, 'cross_groups' => null, 'apply_scope' => 'all', 'apply_product_ids' => null, 'exclude_product_ids' => null, 'tier_ids' => null, 'first_purchase_only' => '0', 'birthday_months' => null, 'payment_methods' => null, 'max_uses' => null, 'used_count' => '0', 'max_per_order' => null, 'start_at' => null, 'end_at' => null, 'schedule_meta' => null, 'day_of_week' => null, 'time_from' => null, 'time_to' => null, 'exclusive' => '0' ];
/** 資料表放這一筆（與它的規則、加價購商品），跑一段，做完放回去。 */
$c_with = static function ( string $kind, array $row, array $children, bool $on, string $broken, callable $fn ) use ( $c_db, $c_fake ) {
	$def                           = YSCartRecordTools::KINDS[ $kind ];
	$old                           = $c_db->tables;
	$c_db->tables[ $def['table'] ] = [ [ 'id' => 99001, $def['title'] => '測試的', 'is_active' => $on ? '1' : '0' ] + $row ];
	$own                           = 'discount' === $kind ? [ 'ys_ec_discount_rules', 'discount_id' ] : [ 'ys_ec_addon_items', 'campaign_id' ];
	$c_db->tables[ $own[0] ]       = array_merge( [ [ $own[1] => 5, 'threshold_amount' => '7', 'product_id' => '1' ] ], array_map( static fn( array $one ): array => [ $own[1] => 99001 ] + $one, $children ) ); // 第一列是別筆的。
	$c_db->broken                  = $broken;
	try {
		return $c_fake( $fn );
	} finally {
		$c_db->tables = $old;
		$c_db->broken = '';
	}
};
/** 這一筆的啟用（或停用）核准單。 */
$c_on = static fn( string $kind, array $row, array $children = [], bool $to = true, string $broken = '' ) => $c_with( $kind, $row, $children, ! $to, $broken, static fn() => YSCartRecordTools::preview_set_active( [ 'kind' => $kind, 'ids' => [ 99001 ], 'active' => $to ] ) );
/** 核准單上的一列（標題前面的空格不算）；沒有這一列回「（沒有）」。 */
$c_line = static function ( $card, string $label ) use ( $c_text ): string {
	foreach ( is_array( $card ) ? $card['rows'] : [] as $one ) {
		if ( ltrim( $one['label'], '　' ) === $label ) {
			return str_replace( "\n", '／', $one['value'] );
		}
	}
	return is_array( $card ) ? '（沒有）' : $c_text( $card );
};
/** 購物金有沒有開（只換這次執行記住的設定，不動資料庫）。 */
$c_credit = static function ( string $on, callable $fn ) {
	$kept = new \ReflectionProperty( '\YangSheep\Ecommerce\YSEcommerce', 'settings_cache' );
	PHP_VERSION_ID < 80100 && $kept->setAccessible( true );
	$old = $kept->getValue();
	$kept->setValue( null, array_replace_recursive( $old, [ ( $GLOBALS['wpdb']->prefix ?? 'wp_' ) . 'ys_ec_settings' => [ 'credit_enabled' => $on ] ] ) );
	try {
		return $fn();
	} finally {
		$kept->setValue( null, $old );
	}
};
$c_try(
	'[I1] 折扣值跟修改的核准單同一種寫法：每一種類型都一樣（整組賣多少、折多少、百分比），整組賣多少的不說成折抵',
	static function () use ( $c_on, $c_disc, $c_line, $c_edit, $c_same, $c_types ) {
		$all = [];
		$types = [ '_types' => (array) ( $c_types['_types'] ?? [] ) + [ 'second_half' => '第二件半價' ] ];
		foreach ( [ [ 'bundle', 'fixed', 'fixed_price', '1999', '組合售價 $1,999' ], [ 'bundle', 'percent', 'percent', '15', '15%' ], [ 'set', 'fixed', 'fixed', '1999', '組合售價 $1,999' ], [ 'cross_category', 'fixed', 'fixed', '1999', '組合售價 $1,999' ], [ 'cross_category', 'percent', 'percent', '10', '10%' ], [ 'second_half', 'fixed', 'fixed', '50', '50%' ], [ 'order_amount', 'fixed', 'fixed', '99.5', '$99.50' ], [ 'simple', 'fixed', 'fixed', '60', '$60' ], [ 'simple', 'percent', 'percent', '12.5', '12.5%' ] ] as [ $type, $method, $stored, $value, $want ] ) {
			$on   = $c_on( 'discount', $c_disc( [ 'type' => $type, 'discount_method' => $stored, 'discount_value' => $value . ( false === strpos( $value, '.' ) ? '.00' : '0' ), 'min_amount' => 'order_amount' === $type ? '3000.00' : null ] ) );
			$edit = $c_edit( 'discount', [ 'type' => $type, 'discount_method' => $method, 'discount_value' => '1' ] + $types, [ 'discount_value' => $value ] );
			$all += [
				"{$type}／{$method}" => [ [ $c_line( $on, '折扣值' ), explode( ' → ', $c_line( $edit, '折扣值' ) )[1] ?? $c_line( $edit, '折扣值' ) ], [ $want, $want ] ],
				"{$type}／{$method} 高風險" => [ $c_line( $on, '高風險' ), '（沒有）' ],
			];
		}
		$tier = $c_on( 'member_tier', [ 'level' => '2', 'upgrade_type' => 'all_time', 'upgrade_amount' => '5000.00', 'duration_type' => 'period', 'duration_months' => '12', 'duration_unit' => 'days', 'default_discount_percent' => '5.00', 'birthday_credit' => '0', 'order_credit_percent' => '0', 'is_default' => '0' ] );
		$once = $c_on( 'discount', $c_disc( [ 'max_discount' => '50.00' ] ) );
		$each = $c_on( 'discount', $c_disc( [ 'max_discount' => '150.00' ] ) );
		return $c_same(
			$all + [
				'類型'         => [ $c_line( $c_on( 'discount', $c_disc( [ 'type' => 'set', 'set_target_qty' => '3', 'is_cyclic' => '1' ] ) ), '折扣類型' ), '任選組合價（依組合件數套用折扣）' ],
				'組合件數'     => [ $c_line( $c_on( 'discount', $c_disc( [ 'type' => 'set', 'set_target_qty' => '3', 'is_cyclic' => '1' ] ) ), '組合件數' ), '3' ],
				'每組都算'     => [ $c_line( $c_on( 'discount', $c_disc( [ 'type' => 'set', 'set_target_qty' => '3', 'is_cyclic' => '1' ] ) ), '循環觸發（每組獨立計算）' ), '開' ],
				'整筆只折一次' => [ [ $c_line( $once, '套用方式' ), $c_line( $once, '上限' ) ], [ '整筆訂單只折一次', '沒有設上限' ] ],
				'每件折'       => [ [ $c_line( $each, '套用方式' ), $c_line( $each, '上限' ) ], [ '每件折', '折扣上限：$150' ] ],
				'會員等級單位' => [ $c_line( $tier, '有效期' ), '有效期類型：指定時長／有效時間：12 天' ],
				'會員等級折扣' => [ $c_line( $tier, '全站折扣的百分比' ), '5%' ],
			]
		);
	}
);
$c_try(
	'[I2] 一列一列的內容也寫：第 N 件、階梯規則、滿額贈、買幾送幾、紅配綠、加價購商品；別筆的規則不混進來；免運不寫折扣值',
	static function () use ( $c_on, $c_disc, $c_line, $c_same ) {
		$nth  = $c_on( 'discount', $c_disc( [ 'type' => 'nth_item', 'nth_tiers' => '[{"nth":1,"method":"none","value":0},{"nth":2,"method":"fixed_price","value":99},{"nth":3,"method":"percent","value":50}]' ] ) );
		$step = $c_on( 'discount', $c_disc( [ 'type' => 'step_discount' ] ), [ [ 'threshold_amount' => '500.00', 'threshold_qty' => null, 'discount_method' => 'fixed', 'discount_value' => '30.00', 'gift_product_id' => '3' ], [ 'threshold_amount' => null, 'threshold_qty' => '6', 'discount_method' => 'percent', 'discount_value' => '15.00' ] ] );
		$gift = $c_on( 'discount', $c_disc( [ 'type' => 'gift', 'gift_mode' => 'tiered' ] ), [ [ 'threshold_amount' => '1500.00', 'discount_method' => 'fixed', 'discount_value' => '0.00', 'gift_product_id' => '3', 'gift_variant_id' => '12', 'gift_qty' => '1' ] ] );
		$buy  = $c_on( 'discount', $c_disc( [ 'type' => 'buy_x_get_y' ] ), [ [ 'threshold_qty' => '3', 'gift_qty' => '1' ] ] );
		$old  = $c_on( 'discount', $c_disc( [ 'type' => 'buy_x_get_y' ] ) );
		$two  = $c_on( 'discount', $c_disc( [ 'type' => 'cross_category', 'cross_groups' => '[{"min_qty":2,"category_ids":[1],"product_ids":[]},{"min_qty":1,"category_ids":[],"product_ids":[3,404]}]' ] ) );
		$add  = $c_on( 'addon_campaign', [ 'trigger_type' => 'amount', 'trigger_amount' => '1000.00', 'trigger_qty' => null, 'max_per_order' => '2' ], [ [ 'product_id' => '3', 'variant_id' => '12', 'addon_price' => '99.00', 'original_price' => '250.00', 'max_qty' => '1', 'is_active' => '1' ], [ 'product_id' => '1', 'variant_id' => null, 'addon_price' => '50.00', 'original_price' => null, 'max_qty' => '1', 'is_active' => '0' ] ] );
		$free = $c_on( 'discount', $c_disc( [ 'type' => 'free_shipping', 'min_amount' => '1000.00' ] ) );
		return $c_same(
			[
				'第 1 件'      => [ $c_line( $nth, '第 1 階「第 1 件」' ), '第幾件：1／折扣方式：原價（不折扣）' ],
				'第 2 件'      => [ $c_line( $nth, '第 2 階「第 2 件」' ), '第幾件：2／折扣方式：固定售價／數值：售價 $99' ],
				'第 3 件'      => [ $c_line( $nth, '第 3 階「第 3 件」' ), '第幾件：3／折扣方式：百分比折扣／數值：50%' ],
				'沒有用到的'   => [ $c_line( $nth, '折扣值' ), '（沒有）' ],
				'階梯'         => [ [ $c_line( $step, '第 1 條規則「滿 $500」' ), $c_line( $step, '第 2 條規則「滿 6 件」' ) ], [ '門檻金額：$500／折扣方式：固定金額／折扣值：$30', '門檻數量：6／折扣方式：百分比／折扣值：15%' ] ],
				'別筆的'       => [ [ $c_line( $step, '第 1 條規則「滿 $7」' ), $c_line( $step, '第 3 條規則「滿 6 件」' ) ], [ '（沒有）', '（沒有）' ] ],
				'滿額贈'       => [ [ $c_line( $gift, '贈送方式' ), $c_line( $gift, '第 1 條規則「滿 $1,500」' ) ], [ '階梯贈品', '門檻金額：$1,500／贈品：杯子（#3）／贈品規格：白色（#12）／贈品數量：1' ] ],
				'買幾送幾'     => [ [ $c_line( $buy, '第 1 階「買 3 送 1」' ), $c_line( $old, '第 1 階「買 2 送 1」' ) ], [ '買幾件：3／送幾件：1', '買幾件：2／送幾件：1' ] ],
				'紅配綠'       => [ [ $c_line( $two, '第 1 組「飲料」' ), $c_line( $two, '第 2 組「杯子、404」' ) ], [ '最少件數：2／分類條件：飲料（#1）', '最少件數：1／商品條件：杯子（#3）、#404（找不到這一筆）' ] ],
				'加價購'       => [ [ $c_line( $add, '第 1 個加價購商品「杯子（白色）」' ), $c_line( $add, '第 2 個加價購商品「紅茶」' ) ], [ '商品：杯子（#3）／規格：白色（#12）／加價購價格：$99／原價：$250／最大數量：1', '商品：紅茶（#1）／加價購價格：$50／最大數量：1／啟用：關' ] ],
				'加價購條件'   => [ [ $c_line( $add, '觸發條件' ), $c_line( $add, '每張訂單上限' ) ], [ '滿額觸發／觸發金額：$1,000', '2' ] ],
				'免運'         => [ [ $c_line( $free, '折扣類型' ), $c_line( $free, '折扣值' ), $c_line( $free, '門檻' ) ], [ '免運（達門檻免除運費）', '（沒有）', '最低消費金額：$1,000' ] ],
			]
		);
	}
);
$c_try(
	'[I3] 什麼時候開始：馬上、某一天、每月幾號、星期幾、幾點；已經過期說不會生效；停用說馬上停',
	static function () use ( $c_disc, $c_line, $c_fake, $c_same ) {
		$when = static function ( array $set, bool $to = true, string $kind = 'discount' ) use ( $c_disc, $c_line, $c_fake ): string {
			return $c_line( $c_fake( static fn() => YSCartRecordTools::promotion_preview( $kind, 'discount' === $kind ? $c_disc( $set ) : $set, $to, [], '2026-12-25 10:00:00' ) ), '生效時間' ); // 星期五。
		};
		$month = static fn( int $from, int $to ): array => [ 'schedule_meta' => sprintf( '{"mode":"monthly","day_from":%d,"day_to":%d}', $from, $to ) ];
		$wait  = '核准後先不會生效，要等到下面的時間';
		return $c_same(
			[
				'一直有效'     => [ $when( [] ), '核准後馬上生效／沒有結束時間' ],
				'有結束'       => [ $when( [ 'start_at' => '2026-12-01 00:00:00', 'end_at' => '2027-01-31 23:59:00' ] ), '核准後馬上生效（開始時間 2026-12-01 00:00 已過）／2027-01-31 23:59 結束' ],
				'還沒開始'     => [ $when( [ 'start_at' => '2027-01-01 00:00:00' ] ), '2027-01-01 00:00 才開始／沒有結束時間' ],
				'過期'         => [ $when( [ 'end_at' => '2026-12-01 00:00:00' ] ), '2026-12-01 00:00 已經結束，啟用也不會生效' ],
				'空的開始'     => [ $when( [ 'start_at' => '0000-00-00 00:00:00', 'end_at' => null ] ), '核准後馬上生效／沒有結束時間' ],
				'每月，輪到了' => [ $when( $month( 20, 31 ) ), '核准後馬上生效／每月 20 號到 31 號／沒有結束時間' ],
				'每月，還沒'   => [ $when( $month( 1, 5 ) ), "{$wait}／每月 1 號到 5 號／沒有結束時間" ],
				'每月跨月'     => [ $when( $month( 28, 3 ) ), "{$wait}／每月 28 號到下個月 3 號／沒有結束時間" ],
				'跨月，輪到了' => [ $when( $month( 24, 3 ) ), '核准後馬上生效／每月 24 號到下個月 3 號／沒有結束時間' ],
				'每月一天'     => [ $when( $month( 5, 5 ) ), "{$wait}／每月 5 號／沒有結束時間" ],
				'日子不對'     => [ [ $when( $month( 0, 5 ) ), $when( $month( 5, 40 ) ) ], [ '核准後馬上生效／沒有結束時間', '核准後馬上生效／沒有結束時間' ] ],
				'下個月起每月' => [ $when( [ 'start_at' => '2027-01-01 00:00:00', 'end_at' => '2027-06-30 23:59:00' ] + $month( 1, 5 ) ), '2027-01-01 00:00 才開始／每月 1 號到 5 號／2027-06-30 23:59 結束' ],
				'星期'         => [ $when( [ 'day_of_week' => '[1,3]' ] ), "{$wait}／每週一、週三／沒有結束時間" ],
				'今天星期五'   => [ $when( [ 'day_of_week' => '[5]' ] ), '核准後馬上生效／每週五／沒有結束時間' ],
				'時段'         => [ $when( [ 'time_from' => '09:00:00', 'time_to' => '12:00:00' ] ), '核准後馬上生效／每天 09:00 到 12:00／沒有結束時間' ],
				'過夜的時段'   => [ $when( [ 'time_from' => '22:00:00', 'time_to' => '02:00:00' ] ), "{$wait}／每天 22:00 到隔天 02:00／沒有結束時間" ],
				'記的時段'     => [ array_column( YSCartPromotionRow::fields( 'discount', [ 'time_from' => '22:00:00', 'time_to' => '23:59:59' ], [] ), 'value' ), [ '22:00', '23:59:59' ] ],
				'時段寫到秒'   => [ $c_line( $c_fake( static fn() => YSCartRecordTools::promotion_preview( 'discount', $c_disc( [ 'time_from' => '09:00:00', 'time_to' => '23:59:59' ] ), true, [], '2026-12-25 23:59:30' ) ), '生效時間' ), '核准後馬上生效／每天 09:00 到 23:59:59／沒有結束時間' ],
				'優惠券'       => [ $when( [ 'code' => 'A', 'valid_from' => '2027-01-01 00:00:00', 'valid_to' => null ], true, 'coupon' ), '2027-01-01 00:00 才開始／沒有結束時間' ],
				'購物金規則'   => [ $when( [ 'rule_type' => 'register', 'valid_from' => null, 'valid_to' => '2027-02-01 00:00:00' ], true, 'credit_rule' ), '核准後馬上生效／2027-02-01 00:00 結束' ],
				'會員等級'     => [ $when( [ 'level' => '1' ], true, 'member_tier' ), '核准後馬上生效' ],
				'停用'         => [ $when( [ 'start_at' => '2027-01-01 00:00:00' ], false ), '核准後馬上停用' ],
			]
		);
	}
);
$c_try(
	'[I4] 對誰、上限、適用範圍：六種優惠資料表裡有的才寫，編號寫名稱；選了很多個只寫前 10 個；都沒有設的說沒有',
	static function () use ( $c_on, $c_disc, $c_line, $c_same, $c_credit ) {
		$c = $c_on( 'coupon', [ 'type' => 'multi', 'discount_type' => 'percent', 'discount_value' => '15.00', 'min_amount' => '1000.00', 'max_discount' => '300.00', 'max_uses' => '50', 'max_uses_per_user' => '2', 'used_count' => '3', 'product_ids' => '[3]', 'category_ids' => null, 'exclude_product_ids' => '[1]', 'exclude_category_ids' => null, 'tier_ids' => '[99001]', 'first_purchase_only' => '1', 'claim_method' => 'code', 'show_in_center' => '1', 'max_claims' => '100', 'claim_start' => '2027-01-01 00:00:00', 'claim_end' => null, 'valid_days' => '30', 'valid_from' => null, 'valid_to' => null ] );
		$s = $c_on( 'coupon', [ 'type' => 'single', 'discount_type' => 'fixed', 'discount_value' => '50.00', 'min_amount' => null, 'max_discount' => null, 'max_uses' => null, 'max_uses_per_user' => '5', 'used_count' => '0', 'product_ids' => null, 'tier_ids' => null, 'first_purchase_only' => '0', 'claim_method' => 'direct', 'show_in_center' => '0', 'max_claims' => null ] );
		$d = $c_on( 'discount', $c_disc( [ 'apply_scope' => 'products', 'apply_product_ids' => wp_json_encode( range( 1, 12 ) ), 'exclude_product_ids' => '[3]', 'birthday_months' => '[1,12]', 'payment_methods' => '["ysmcp_none"]', 'max_uses' => '100', 'used_count' => '1200', 'max_per_order' => '2', 'max_uses_per_customer' => '1', 'max_quantity_per_customer' => '0', 'exclusive' => '1' ] ) );
		$n = $c_on( 'discount', $c_disc( [] ) );
		$k = $c_on( 'credit_campaign', [ 'campaign_type' => 'multiplier', 'multiplier' => '2.00', 'bonus_amount' => '50.00', 'min_order_amount' => '500.00', 'member_tier_ids' => '[99001]', 'applicable_products' => '[3]', 'excluded_products' => null, 'start_at' => null, 'end_at' => null ] );
		$r = $c_on( 'credit_rule', [ 'rule_type' => 'first_purchase', 'fixed_amount' => '100.00', 'min_order_amount' => '800.00', 'expire_days' => null, 'member_tier_ids' => null, 'valid_from' => null, 'valid_to' => null ] );
		$t = $c_credit( '1', static fn() => $c_on( 'member_tier', [ 'level' => '2', 'is_default' => '0', 'first_purchase_upgrade' => '1', 'upgrade_type' => 'period_total', 'upgrade_amount' => '5000.00', 'upgrade_period_type' => 'months', 'upgrade_period_months' => '12', 'upgrade_period_start' => '2026-01-01', 'duration_type' => 'period', 'duration_months' => '1', 'duration_unit' => 'years', 'renew_enabled' => '1', 'renew_type' => 'amount', 'renew_amount' => '3000.00', 'renew_order_count' => '7', 'downgrade_enabled' => '1', 'downgrade_target' => 'specific', 'downgrade_tier_id' => '99001', 'default_discount_percent' => '0.00', 'birthday_credit' => '200.00', 'order_credit_percent' => '1.50' ] ) );
		$all = '折扣類型＝基本折扣（無門檻，全站/分類）｜折扣值＝$50｜套用方式＝每件折｜生效時間＝核准後馬上生效／沒有結束時間｜對誰＝所有顧客｜上限＝沒有設上限｜適用範圍＝全部商品';
		return $c_same(
			[
				'優惠券'           => [ [ $c_line( $c, '折扣類型' ), $c_line( $c, '折扣值' ), $c_line( $c, '門檻' ) ], [ '百分比', '15%', '最低消費金額：$1,000' ] ],
				'優惠券對誰'       => [ $c_line( $c, '對誰' ), '限定會員等級：金卡（#99001）／僅限初次消費' ],
				'優惠券領取'       => [ $c_line( $c, '領取方式' ), '輸碼領取／在領券中心公開顯示／最大領取數：100／領取開始：2027-01-01 00:00／領取後可用天數：30 天' ],
				'優惠券上限'       => [ $c_line( $c, '上限' ), '折扣上限：$300／總使用次數上限：50（已經用了 3 次）／每人使用次數：2' ],
				'優惠券商品'       => [ $c_line( $c, '適用商品' ), '指定商品：杯子（#3）／排除商品：紅茶（#1）' ],
				'單次使用'         => [ [ $c_line( $s, '使用類型' ), $c_line( $s, '上限' ), $c_line( $s, '對誰' ), $c_line( $s, '適用商品' ), $c_line( $s, '門檻' ), $c_line( $s, '領取方式' ) ], [ '單次使用', '沒有設上限', '所有顧客', '全部商品', '沒有門檻', '直接領取' ] ],
				'折扣對誰'         => [ $c_line( $d, '對誰' ), '生日月份限定：1 月、12 月' ],
				'折扣上限'         => [ $c_line( $d, '上限' ), '每筆訂單最多套用：2／活動總使用上限：100（已經用了 1,200 次）／每位顧客累計可享用次數：1' ],
				'折扣商品'         => [ $c_line( $d, '適用範圍' ), '指定商品：紅茶（#1）、#2（找不到這一筆）、杯子（#3）、涼杯（#4）、' . implode( '、', array_map( static fn( int $i ): string => "#{$i}（找不到這一筆）", range( 5, 10 ) ) ) . '，一共 12 個／排除商品：杯子（#3）' ],
				'付款方式、排他'   => [ [ $c_line( $d, '限定付款方式' ), $c_line( $d, '排他規則' ) ], [ 'ysmcp_none', '開' ] ],
				'什麼都沒設'       => [ implode( '｜', array_map( static fn( array $one ): string => ltrim( $one['label'], '　' ) . '＝' . str_replace( "\n", '／', $one['value'] ), array_slice( $n['rows'], 1 ) ) ), $all ],
				'購物金活動'       => [ [ $c_line( $k, '活動類型' ), $c_line( $k, '倍率' ), $c_line( $k, '固定加碼金額（$）' ), $c_line( $k, '門檻' ), $c_line( $k, '對誰' ), $c_line( $k, '適用商品' ) ], [ '倍率加碼', '2 倍', '（沒有）', '最低消費（$）：$500', '限定會員等級：金卡（#99001）', '指定商品：杯子（#3）' ] ],
				'購物金規則'       => [ [ $c_line( $r, '觸發條件' ), $c_line( $r, '贈送金額' ), $c_line( $r, '門檻' ), $c_line( $r, '入帳後有效天數' ), $c_line( $r, '對誰' ) ], [ '第一次購物', '$100', '最低消費：$800', '照全站設定的購物金有效天數', '所有會員' ] ],
				'會員等級'         => [ [ $c_line( $t, '等級' ), $c_line( $t, '對誰' ) ], [ 'Lv 2', '升級計算方式：期間累計消費／升級門檻金額：$5,000／回溯期間：12 個月／初次消費即可升級（不需達累計門檻）' ] ],
				'會員等級有效期'   => [ $c_line( $t, '有效期' ), '有效期類型：指定時長／有效時間：1 年／續約方式：消費金額達標／續約消費門檻：$3,000／到期後降到哪裡：指定等級／指定降到的等級：測試的（#99001）' ],
				'會員等級優惠'     => [ [ $c_line( $t, '全站折扣的百分比' ), $c_line( $t, '生日購物金的金額' ), $c_line( $t, '訂單購物金回饋的百分比' ) ], [ '（沒有）', '$200', '1.5%' ] ],
			]
		);
	}
);
$c_try(
	'[I5] 高風險：真的折掉的才算（整組賣多少、那一件賣多少不算）；規則列、第 N 件也看；提醒照開始的時間說；停用不提醒',
	static function () use ( $c_on, $c_disc, $c_line, $c_same ) {
		$step = $c_on( 'discount', $c_disc( [ 'type' => 'step_discount' ] ), [ [ 'threshold_amount' => '500.00', 'discount_method' => 'fixed', 'discount_value' => '600.00' ], [ 'threshold_amount' => '5000.00', 'discount_method' => 'percent', 'discount_value' => '100.00' ] ] );
		$nth  = $c_on( 'discount', $c_disc( [ 'type' => 'nth_item', 'nth_tiers' => '[{"nth":2,"method":"fixed_price","value":1500},{"nth":3,"method":"percent","value":100}]' ] ) );
		$big  = $c_on( 'coupon', [ 'discount_type' => 'fixed', 'discount_value' => '1500.00', 'min_amount' => '1000.00', 'valid_from' => '2099-01-01 00:00:00', 'valid_to' => null ] );
		$gone = $c_on( 'discount', $c_disc( [ 'end_at' => '2001-01-01 00:00:00' ] ) );
		$off  = $c_on( 'discount', $c_disc( [ 'discount_method' => 'percent', 'discount_value' => '100.00' ] ), [], false );
		$soon = '還沒到開始時間，到了會自動生效，不用再核准一次。';
		return $c_same(
			[
				'階梯'     => [ $step['warnings'], [ '#99001：第 1 條規則「滿 $500」的折扣值 $600，大於等於門檻 $500：剛好達門檻的訂單幾乎不用付錢。', '#99001：第 2 條規則「滿 $5,000」的折扣值 100%：等於免費。', '啟用後立刻影響顧客結帳金額。' ] ],
				'第 N 件'  => [ $nth['warnings'], [ '#99001：第 2 階「第 3 件」的數值 100%：等於免費。', '啟用後立刻影響顧客結帳金額。' ] ],
				'優惠券'   => [ $big['warnings'], [ '#99001：折扣值 $1,500，一次折 $1,000 以上。', '#99001：折扣值 $1,500，大於等於門檻 $1,000：剛好達門檻的訂單幾乎不用付錢。', $soon ] ],
				'幾筆不同' => [ YSCartPromotionActive::notes( [ 1 => 'now', 2 => 'later', 3 => 'now' ] ), [ '#1、#3：啟用後立刻影響顧客結帳金額。', "#2：{$soon}" ] ],
				'過期'     => [ $gone['warnings'], [ '啟用後顧客也用不到，原因寫在「生效時間」；要用的話請先改好再啟用。' ] ],
				'一般'     => [ $c_on( 'discount', $c_disc( [] ) )['warnings'], [ '啟用後立刻影響顧客結帳金額。' ] ],
				'停用'     => [ [ $off['warnings'], $c_line( $off, '高風險' ), $c_line( $off, '折扣值' ), $off['summary'] ], [ [], '（沒有）', '100%', '停用 1 筆折扣活動' ] ],
				'紅字'     => [ array_column( array_filter( $step['rows'], static fn( array $one ): bool => 'danger' === ( $one['tone'] ?? '' ) ), 'label' ), [ '　高風險', '　高風險' ] ],
			]
		);
	}
);
$c_try(
	'[I6] 一次啟用很多筆：放不下時一筆寫成一格，內容都在；讀不到內容不開單；啟用時整列讀，資料表多了欄位也不會壞',
	static function () use ( $c_db, $c_fake, $c_on, $c_disc, $c_same, $c_code, $c_text ) {
		$old = $c_db->tables;
		$c_db->tables['ys_ec_discounts'] = array_map( static fn( int $i ): array => [ 'id' => 99000 + $i, 'title' => "活動 {$i}", 'is_active' => '0' ] + $c_disc( [ 'type' => 'set', 'set_target_qty' => '3', 'discount_value' => "{$i}00.00", 'discount_method' => 20 === $i ? 'percent' : 'fixed' ] ), range( 1, 20 ) );
		$many = $c_fake( static fn() => YSCartRecordTools::preview_set_active( [ 'kind' => 'discount', 'ids' => range( 99001, 99020 ), 'active' => true ] ) );
		$c_db->tables = $old;
		$rows = $c_on( 'discount', $c_disc( [ 'type' => 'step_discount' ] ), [], true, 'ys_ec_discount_rules' );
		$main = $c_on( 'discount', $c_disc( [] ), [], true, 'SELECT * FROM' );
		$say  = '讀折扣活動 #99001 的內容時資料庫沒有正常回覆，寫不出核准單。這次沒有送出，請再試一次。';
		return $c_same(
			[
				'一筆一格'   => [ [ count( $many['rows'] ), $many['rows'][2]['label'] ], [ 20, '折扣活動 #99003' ] ],
				'內容都在'   => [ $many['rows'][2]['value'], "「活動 3」停用 → 啟用\n折扣類型：任選組合價（依組合件數套用折扣）\n折扣值：組合售價 \$300\n組合件數：3\n生效時間：核准後馬上生效；沒有結束時間\n對誰：所有顧客\n上限：沒有設上限\n適用範圍：全部商品" ],
				'高風險標紅' => [ [ $many['rows'][18]['tone'], $many['rows'][19]['tone'] ], [ 'warning', 'danger' ] ],
				'規則讀不到' => [ [ $c_code( $rows ), $c_text( $rows ), is_wp_error( $rows ) ? ( (array) $rows->get_error_data() )[ YSApprovalPreview::NO_TICKET ] ?? null : null ], [ 'ys_mcp_yscart_uncertain', $say, true ] ],
				'整筆讀不到' => [ [ $c_code( $main ), $c_text( $main ) ], [ 'ys_mcp_yscart_uncertain', $say ] ],
				'一筆分開列' => [ count( $c_on( 'discount', $c_disc( [] ) )['rows'] ), 8 ],
			]
		);
	}
);

if ( ! class_exists( '\YangSheep\Ecommerce\Services\Discount\YSDiscountOrderLimitPolicy' ) ) {
	$c_skipped( '[I7] 每筆訂單最多套用 1 次', '沒有 YS CART' );
} else {
	$c_try(
		'[I7] 每筆訂單最多套用存的是 1：以前預設就是 1、實際上不限，YS CART 的資料升級做完才算數；贈品活動一直都算數',
		static function () use ( $c_on, $c_disc, $c_line, $c_same, $c_db ) {
			$limit = static function ( array $set, array $settings ) use ( $c_on, $c_disc, $c_line, $c_db ): string {
				$old                             = $c_db->tables;
				$c_db->tables['ys_ec_settings'] = $settings;
				try {
					return $c_line( $c_on( 'discount', $c_disc( [ 'max_per_order' => '1' ] + $set ) ), '上限' );
				} finally {
					$c_db->tables = $old;
				}
			};
			$done = [ [ 'setting_key' => \YangSheep\Ecommerce\Services\Discount\YSDiscountOrderLimitPolicy::MARKER, 'setting_value' => 'complete' ] ];
			return $c_same(
				[
					'還沒升級' => [ $limit( [], [] ), '沒有設上限' ],
					'升級完'   => [ $limit( [], $done ), '每筆訂單最多套用：1' ],
					'贈品活動' => [ $limit( [ 'type' => 'gift' ], [] ), '每筆訂單最多套用：1' ],
				]
			);
		}
	);
}

$c_try(
	'[I15] 啟用了也不會折的，「生效時間」說為什麼、提醒不說立刻影響：結束時間是 0000-00-00、手動套用、適用範圍沒有選；贈品活動照送的不說；紅配綠不寫適用範圍、只寫排除',
	static function () use ( $c_on, $c_disc, $c_line, $c_same ) {
		$see  = static function ( array $set, string $kind = 'discount' ) use ( $c_on, $c_disc, $c_line ): array {
			$card = $c_on( $kind, 'discount' === $kind ? $c_disc( $set ) : $set );
			return [ $c_line( $card, '生效時間' ), end( $card['warnings'] ) ];
		};
		$zero = '0000-00-00 00:00:00';
		$gone = '結束時間存的是 0000-00-00，YS CART 會當成已經過期，啟用也不會生效（後台看到的是空白，在後台打開再存一次就會變成沒有結束時間）';
		$hand = '這個活動是手動套用，YS CART 不會自動折，啟用也不會生效（後台編輯頁沒有這個開關，在後台打開再存一次就會變成自動套用）';
		$none = static fn( string $what ): string => "適用範圍沒有選{$what}，啟用也不會生效";
		$why  = '啟用後顧客也用不到，原因寫在「生效時間」；要用的話請先改好再啟用。';
		$now  = [ '核准後馬上生效／沒有結束時間', '啟用後立刻影響顧客結帳金額。' ];
		$b    = [ 'apply_brand_ids' => '[99001]' ];
		$area = static fn( array $set ): string => $c_line( $c_on( 'discount', $c_disc( $set ) ), '適用範圍' );
		$two  = [ 'type' => 'cross_category', 'cross_groups' => '[{"min_qty":1,"category_ids":[1]},{"min_qty":1,"product_ids":[3]}]' ];
		$claim = $c_on( 'coupon', [ 'type' => 'single', 'discount_type' => 'fixed', 'discount_value' => '50.00', 'claim_method' => 'link', 'claim_start' => $zero, 'claim_end' => $zero, 'valid_from' => null, 'valid_to' => null ] );
		return $c_same(
			[
				'結束是 0000'      => [ $see( [ 'end_at' => $zero ] ), [ $gone, $why ] ],
				'開始是 0000'      => [ $see( [ 'start_at' => $zero ] ), $now ],
				'優惠券'           => [ $see( [ 'discount_type' => 'fixed', 'discount_value' => '50.00', 'valid_from' => null, 'valid_to' => $zero ], 'coupon' ), [ $gone, $why ] ],
				'領取期間'         => [ $c_line( $claim, '領取方式' ), '連結領取／領取結束：0000-00-00，YS CART 當成已經過期' ],
				'手動套用'         => [ $see( [ 'auto_apply' => '0' ] ), [ $hand, $why ] ],
				'自動套用'         => [ $see( [ 'auto_apply' => '1' ] ), $now ],
				'手動的最低價免費' => [ $see( [ 'auto_apply' => '0', 'type' => 'gift', 'gift_mode' => 'cheapest', 'min_qty' => '3' ] ), [ $hand, $why ] ],
				'手動的贈品照送'   => [ array_map( static fn( string $mode ): array => $see( [ 'auto_apply' => '0', 'type' => 'gift', 'gift_mode' => $mode, 'min_qty' => '3' ] ), [ 'pick_one', 'specific', 'tiered' ] ), [ $now, $now, $now ] ],
				'手動沒有這一欄'   => [ $see( [ 'auto_apply' => '0', 'type' => 'order_amount', 'gift_mode' => 'specific', 'min_amount' => '900.00' ] )[0], $hand ],
				'商品沒選'         => [ [ $see( [ 'apply_scope' => 'products' ] ), $area( [ 'apply_scope' => 'products' ] ) ], [ [ $none( '商品' ), $why ], '指定商品／沒有選商品，不會生效' ] ],
				'商品只選品牌'     => [ [ $see( [ 'apply_scope' => 'products' ] + $b )[0], $area( [ 'apply_scope' => 'products' ] + $b ) ], [ $none( '商品' ), '指定品牌：好茶（#99001）／沒有選商品，不會生效' ] ],
				'分類只選品牌'     => [ [ $see( [ 'apply_scope' => 'categories', 'apply_product_ids' => '[3]' ] + $b )[0], $area( [ 'apply_scope' => 'categories', 'apply_product_ids' => '[3]' ] + $b ) ], [ $none( '分類' ), '指定品牌：好茶（#99001）／沒有選分類，不會生效' ] ],
				'兩種都可以'       => [ [ $see( [ 'apply_scope' => 'mixed' ] )[0], $see( [ 'apply_scope' => 'mixed' ] + $b ), $area( [ 'apply_scope' => 'mixed' ] + $b ) ], [ $none( '商品或分類' ), $now, '指定品牌：好茶（#99001）' ] ],
				'品牌沒選'         => [ $see( [ 'apply_scope' => 'brands' ] )[0], $none( '品牌' ) ],
				'只選規格'         => [ $see( [ 'type' => 'free_shipping', 'min_amount' => '900.00', 'apply_scope' => 'products', 'apply_variant_ids' => '[12]' ] ), $now ],
				'有選、全部商品'   => [ [ $see( [ 'apply_scope' => 'products', 'apply_product_ids' => '[3]' ] ), $see( [ 'apply_scope' => 'all' ] + $b ) ], [ $now, $now ] ],
				'好幾個原因'       => [ $see( [ 'end_at' => $zero, 'auto_apply' => '0', 'apply_scope' => 'products' ] ), [ "{$gone}／{$hand}／" . $none( '商品' ), $why ] ],
				'紅配綠'           => [ [ $see( [ 'apply_scope' => 'products' ] + $b + $two ), $area( [ 'apply_scope' => 'products', 'apply_product_ids' => '[3]' ] + $b + $two ), $area( [ 'apply_scope' => 'all' ] + $two ) ], [ $now, '（沒有）', '（沒有）' ] ],
				'紅配綠的排除'     => [ $area( [ 'apply_scope' => 'products', 'apply_product_ids' => '[3]', 'exclude_product_ids' => '[1]' ] + $two ), '排除商品：紅茶（#1）' ],
				'停用不說'         => [ $c_line( $c_on( 'discount', $c_disc( [ 'end_at' => $zero, 'auto_apply' => '0' ] ), [], false ), '生效時間' ), '核准後馬上停用' ],
			]
		);
	}
);

/** 開好啟用單，後台再把內容改成 $set（規則換成 $after），執行前比一次；沒有擋是「照常」。單子記的內容照真的存法繞一次 JSON。 */
$c_then = static function ( string $kind, array $row, array $children, array $set, ?array $after = null, string $broken = '' ) use ( $c_on, $c_with, $c_code, $c_text ): string {
	$card = $c_on( $kind, $row, $children );
	$kept = json_decode( (string) wp_json_encode( $card[ YSApprovalPreview::STATE_KEY ] ?? [] ), true );
	$r    = $c_with( $kind, $set + $row, $after ?? $children, false, $broken, static fn() => YSCartPromotionSame::error( $kind, [ 99001 ], $kept ) );
	return null === $r ? '照常' : ( 'ys_mcp_yscart_content_changed' === $c_code( $r ) ? '' : $c_code( $r ) . '｜' ) . preg_replace( '/^送核准之後.*? #99001「測試的」：|。這次沒有啟用任何一筆。要啟用請照現在的內容重新送核准。$/u', '', $c_text( $r ) );
};
$c_try(
	'[I8] 啟用單開單之後內容被改過：改了什麼都擋，說哪一欄從什麼變什麼、少了或多了哪一條，不寫欄位代號；只改標題、多用掉幾次、後台順手清掉用不到的欄位照常',
	static function () use ( $c_then, $c_disc, $c_same ) {
		$step  = $c_disc( [ 'type' => 'step_discount' ] );
		$rule  = static fn( string $at, string $off, string $how = 'fixed' ): array => [ 'threshold_amount' => $at, 'threshold_qty' => null, 'discount_method' => $how, 'discount_value' => $off ];
		$three = [ $rule( '500.00', '30.00' ), $rule( '1000.00', '50.00' ), $rule( '2000.00', '120.00' ) ];
		$c     = [ 'type' => 'multi', 'discount_type' => 'fixed', 'discount_value' => '50.00', 'min_amount' => '1000.00', 'max_uses' => '100', 'used_count' => '3', 'tier_ids' => '[99001]', 'valid_to' => null ];
		$item  = [ 'product_id' => '3', 'variant_id' => null, 'addon_price' => '99.00', 'original_price' => '250.00', 'max_qty' => '1', 'is_active' => '1' ];
		$add   = [ 'trigger_type' => 'amount', 'trigger_amount' => '1000.00', 'max_per_order' => '2', 'tier_ids' => null ];
		$gift  = $c_disc( [ 'type' => 'buy_x_get_y' ] );
		$month = [ 'schedule_meta' => '{"mode":"monthly","day_from":1,"day_to":5}' ];
		return $c_same(
			[
				'改金額'           => [ $c_then( 'discount', $c_disc( [] ), [], [ 'discount_value' => '500.00' ] ), '折扣值 $50 → $500' ],
				'固定改百分比'     => [ $c_then( 'discount', $c_disc( [] ), [], [ 'discount_method' => 'percent' ] ), '折扣方式 固定金額 → 百分比；折扣值 $50 → 50%' ],
				'換類型'           => [ $c_then( 'discount', $c_disc( [] ), [], [ 'type' => 'set', 'set_target_qty' => '3' ] ), '折扣類型 基本折扣（無門檻，全站/分類） → 任選組合價（依組合件數套用折扣）；折扣值 $50 → 組合售價 $50' ],
				'每件改成整筆'     => [ $c_then( 'discount', $c_disc( [] ), [], [ 'max_discount' => '50.00' ] ), '套用方式 每件折 → 整筆訂單只折一次' ],
				'拿掉門檻'         => [ $c_then( 'discount', $c_disc( [ 'type' => 'order_amount', 'min_amount' => '3000.00' ] ), [], [ 'min_amount' => null ] ), '最低消費金額 $3,000 → （沒有設）' ],
				'改規則'           => [ $c_then( 'discount', $step, $three, [], [ $three[0], $rule( '1000.00', '500.00' ), $three[2] ] ), '第 2 條規則「滿 $1,000」的折扣值 $50 → $500' ],
				'規則改百分比'     => [ $c_then( 'discount', $step, $three, [], [ $rule( '500.00', '30.00', 'percent' ), $three[1], $three[2] ] ), '第 1 條規則「滿 $500」的折扣方式 固定金額 → 百分比；第 1 條規則「滿 $500」的折扣值 $30 → 30%' ],
				'加規則'           => [ $c_then( 'discount', $step, [ $three[0] ], [], [ $three[0], $rule( '5000.00', '4000.00' ) ] ), '原本有 1 條規則，現在有 2 條規則（多了「滿 $5,000」）' ],
				'加門檻比較低的'   => [ $c_then( 'discount', $step, [ $three[1] ], [], [ $three[1], $rule( '1.00', '900.00' ) ] ), '原本有 1 條規則，現在有 2 條規則（多了「滿 $1」）' ],
				'刪規則'           => [ $c_then( 'discount', $step, $three, [], [ $three[1], $three[2] ] ), '原本有 3 條規則，現在有 2 條規則（少了「滿 $500」）' ],
				'規則全刪'         => [ $c_then( 'discount', $step, [ $three[0] ], [], [] ), '原本有 1 條規則，現在有 0 條規則（少了「滿 $500」）' ],
				'買送改件數'       => [ $c_then( 'discount', $gift, [ [ 'threshold_qty' => '2', 'gift_qty' => '1' ] ], [], [ [ 'threshold_qty' => '2', 'gift_qty' => '2' ] ] ), '第 1 階「買 2 送 1」的送幾件 1 → 2' ],
				'每月循環拿掉'     => [ $c_then( 'discount', $c_disc( $month ), [], [ 'schedule_meta' => null ] ), '每月起始日 1 號 → （沒有設）；每月結束日 5 號 → （沒有設）' ],
				'全部改指定'       => [ $c_then( 'discount', $c_disc( [ 'apply_scope' => 'products', 'apply_product_ids' => '[3]' ] ), [], [ 'apply_scope' => 'all', 'apply_product_ids' => null ] ), '適用範圍 指定商品 → 全部商品' ],
				'商品換很多個'     => [ $c_then( 'discount', $c_disc( [ 'apply_scope' => 'products', 'apply_product_ids' => (string) wp_json_encode( range( 1, 12 ) ) ] ), [], [ 'apply_product_ids' => (string) wp_json_encode( array_merge( range( 1, 11 ), [ 900 ] ) ) ] ), '指定商品 選的不一樣了（原本 12 個，現在 12 個）' ],
				'改很多項'         => [ $c_then( 'discount', $c_disc( [ 'type' => 'order_amount', 'min_amount' => '3000.00', 'max_uses' => '10', 'max_per_order' => '3', 'tier_ids' => '[99001]' ] ), [], [ 'discount_value' => '60.00', 'min_amount' => '4000.00', 'max_uses' => '11', 'max_per_order' => '4', 'tier_ids' => null, 'exclusive' => '1', 'end_at' => '2027-01-31 23:59:00' ] ), '折扣值 $50 → $60；最低消費金額 $3,000 → $4,000；每筆訂單最多套用 3 → 4；活動總使用上限 10 → 11；限定會員等級 金卡（#99001） → （沒有設）；另外還有 2 項' ],
				'優惠券'           => [ $c_then( 'coupon', $c, [], [ 'discount_value' => '500.00', 'valid_to' => '2027-02-01 00:00:00' ] ), '折扣值 $50 → $500；結束時間 （沒有設） → 2027-02-01 00:00' ],
				'加價購改價'       => [ $c_then( 'addon_campaign', $add, [ $item ], [], [ [ 'addon_price' => '9.00' ] + $item ] ), '第 1 個加價購商品「杯子」的加價購價格 $99 → $9' ],
				'加價購商品停用'   => [ $c_then( 'addon_campaign', $add, [ $item ], [], [ [ 'is_active' => '0' ] + $item ] ), '第 1 個加價購商品「杯子」的啟用 開 → 關' ],
				'會員等級'         => [ $c_then( 'member_tier', [ 'level' => '2', 'default_discount_percent' => '5.00' ], [], [ 'default_discount_percent' => '50.00' ] ), '全站折扣的百分比 5% → 50%' ],
				'沒動'             => [ $c_then( 'discount', $step, $three, [] ), '照常' ],
				'只改標題'         => [ $c_then( 'discount', $c_disc( [] ), [], [ 'title' => '換個名字', 'description' => 'x' ] ), '照常' ],
				'改優先順序'       => [ $c_then( 'discount', $c_disc( [ 'priority' => '10' ] ), [], [ 'priority' => '1' ] ), '優先順序 10 → 1' ],
				'結束 0000 存成空' => [ $c_then( 'discount', $c_disc( [ 'end_at' => '0000-00-00 00:00:00' ] ), [], [ 'end_at' => null ] ), '結束時間 0000-00-00，YS CART 當成已經過期 → （沒有設）' ],
				'開始 0000 存成空' => [ $c_then( 'discount', $c_disc( [ 'start_at' => '0000-00-00 00:00:00' ] ), [], [ 'start_at' => null ] ), '照常' ],
				'領取結束 0000'    => [ $c_then( 'coupon', [ 'claim_method' => 'link', 'claim_end' => '0000-00-00 00:00:00' ] + $c, [], [ 'claim_end' => null ] ), '領取結束 0000-00-00，YS CART 當成已經過期 → （沒有設）' ],
				'手動變自動'       => [ $c_then( 'discount', $c_disc( [ 'auto_apply' => '0' ] ), [], [ 'auto_apply' => '1' ] ), '手動套用 開 → 關' ],
				'贈品的手動變自動' => [ $c_then( 'discount', $c_disc( [ 'type' => 'gift', 'gift_mode' => 'tiered', 'auto_apply' => '0' ] ), [], [ 'auto_apply' => '1' ] ), '照常' ],
				'規則的優先順序'   => [ [ $c_then( 'credit_rule', [ 'rule_type' => 'register', 'fixed_amount' => '100.00', 'priority' => '10' ], [], [ 'priority' => '1' ] ), $c_then( 'credit_rule', [ 'rule_type' => 'birthday', 'fixed_amount' => '100.00', 'priority' => '10' ], [], [ 'priority' => '1' ] ) ], [ '優先順序 10 → 1', '照常' ] ],
				'多用掉幾次'       => [ $c_then( 'coupon', $c, [], [ 'used_count' => '9' ] ), '照常' ],
				'沒有設的存法不同' => [ $c_then( 'discount', $c_disc( [ 'type' => 'order_amount', 'max_uses' => null ] ), [], [ 'max_uses' => '0' ] ), '照常' ],
				'用不到的被清掉'   => [ $c_then( 'discount', $c_disc( [ 'set_target_qty' => '4', 'free_qty' => '7', 'min_amount' => '900.00', 'apply_product_ids' => '[3]' ] ), [ $three[0] ], [ 'set_target_qty' => null, 'free_qty' => '1', 'min_amount' => null, 'apply_product_ids' => null ], [] ), '照常' ],
				'舊買送換存法'     => [ $c_then( 'discount', $gift, [], [], [ [ 'threshold_qty' => '2', 'gift_qty' => '1' ] ] ), '照常' ],
				'讀不到'           => [ $c_then( 'discount', $step, $three, [], null, 'ys_ec_discount_rules' ), 'ys_mcp_yscart_uncertain｜讀折扣活動 #99001 的內容時資料庫沒有正常回覆，沒有辦法確認跟核准單上一不一樣。這次沒有啟用任何一筆，請再試一次。' ],
			]
		);
	}
);
$c_try(
	'[I9] 啟用單一次很多筆，其中一筆被改過：整批都不啟用，只說改過的那幾筆；開單時沒有記到內容的舊單請重新送；停用的不記、不是經核准執行的不比',
	static function () use ( $c_db, $c_fake, $c_disc, $c_same, $c_code, $c_text, $c_on ) {
		$old  = $c_db->tables;
		$put  = static function ( array $set ) use ( $c_db, $c_disc ): void {
			$c_db->tables['ys_ec_discounts'] = array_map( static fn( int $i ): array => [ 'id' => 99000 + $i, 'title' => "活動 {$i}", 'is_active' => '0' ] + ( $set[ $i ] ?? [] ) + $c_disc( [] ), range( 1, 20 ) );
		};
		$ids  = range( 99001, 99020 );
		$put( [] );
		$kept = json_decode( (string) wp_json_encode( $c_fake( static fn() => YSCartRecordTools::preview_set_active( [ 'kind' => 'discount', 'ids' => $ids, 'active' => true ] ) )[ YSApprovalPreview::STATE_KEY ] ?? [] ), true );
		$ask  = static function ( array $set, ?array $state ) use ( $put, $c_fake, $ids, $c_code, $c_text ): array {
			$put( $set );
			$r = $c_fake( static fn() => YSCartPromotionSame::error( 'discount', $ids, $state ) );
			return null === $r ? [ '照常' ] : [ $c_code( $r ), $c_text( $r ) ];
		};
		$got  = [
			'都一樣'       => [ $ask( [], $kept ), [ '照常' ] ],
			'一筆被改'     => [ $ask( [ 7 => [ 'discount_value' => '5000.00' ] ], $kept ), [ 'ys_mcp_yscart_content_changed', '送核准之後，優惠在後台被改過，跟核准單上寫的不一樣了。折扣活動 #99007「活動 7」：折扣值 $50 → $5,000。這次沒有啟用任何一筆。要啟用請照現在的內容重新送核准。' ] ],
			'三筆被改'     => [ $ask( [ 1 => [ 'discount_value' => '1.00' ], 2 => [ 'discount_method' => 'percent' ], 20 => [ 'max_uses' => '5' ] ], $kept )[1], '送核准之後，優惠在後台被改過，跟核准單上寫的不一樣了。折扣活動 #99001「活動 1」：折扣值 $50 → $1。折扣活動 #99002「活動 2」：折扣方式 固定金額 → 百分比；折扣值 $50 → 50%。折扣活動 #99020「活動 20」：活動總使用上限 （沒有設） → 5。這次沒有啟用任何一筆。要啟用請照現在的內容重新送核准。' ],
			'舊單'         => [ $ask( [], [] ), [ 'ys_mcp_yscart_content_changed', '這張核准單沒有記下優惠當時的內容，沒有辦法確認現在跟核准時一不一樣，所以沒有啟用。請重新送核准。' ] ],
			'少記一筆'     => [ $ask( [], [ 'active' => array_diff_key( (array) ( $kept['active'] ?? [] ), [ 99020 => 1 ] ) ] )[0], 'ys_mcp_yscart_content_changed' ],
			'不是經核准的' => [ $ask( [ 7 => [ 'discount_value' => '5000.00' ] ], null ), [ '照常' ] ],
		];
		$c_db->tables = $old;
		return $c_same( $got + [ '停用不記' => [ $c_on( 'discount', $c_disc( [] ), [], false )[ YSApprovalPreview::STATE_KEY ] ?? null, null ], '記的不多' => [ strlen( (string) wp_json_encode( $kept ) ) < 60000, true ] ] );
	}
);
$c_try(
	'[I14] 後台存檔會把規則改成門檻由高到低：只是重排的照常；重排又改了一條，只說那一條；先後會影響套用哪一條的（門檻一樣、自選贈品）對調要擋',
	static function () use ( $c_then, $c_disc, $c_same ) {
		$rule  = static fn( string $at, string $off ): array => [ 'threshold_amount' => $at, 'threshold_qty' => null, 'discount_method' => 'fixed', 'discount_value' => $off ];
		$gift  = static fn( ?string $at, int $id ): array => [ 'threshold_amount' => $at, 'gift_product_id' => (string) $id, 'gift_qty' => '1' ];
		$item  = static fn( int $id ): array => [ 'product_id' => (string) $id, 'variant_id' => null, 'addon_price' => '99.00', 'original_price' => '250.00', 'max_qty' => '1', 'is_active' => '1' ];
		$three = [ $rule( '500.00', '30.00' ), $rule( '1000.00', '50.00' ), $rule( '2000.00', '120.00' ) ];
		$step  = $c_disc( [ 'type' => 'step_discount' ] );
		$buy   = [ [ 'threshold_qty' => '2', 'gift_qty' => '1' ], [ 'threshold_qty' => '5', 'gift_qty' => '3' ] ];
		$add   = [ 'trigger_type' => 'always', 'tier_ids' => null ];
		$nth   = static fn( array $all ): array => [ 'type' => 'nth_item', 'nth_tiers' => (string) wp_json_encode( array_map( static fn( array $one ): array => [ 'nth' => $one[0], 'method' => 'percent', 'value' => $one[1] ], $all ) ) ];
		return $c_same(
			[
				'階梯折扣重排'     => [ $c_then( 'discount', $step, $three, [ 'title' => '換標題' ], array_reverse( $three ) ), '照常' ],
				'階梯贈品重排'     => [ $c_then( 'discount', $c_disc( [ 'type' => 'gift', 'gift_mode' => 'tiered' ] ), [ $gift( '500.00', 3 ), $gift( '1000.00', 1 ) ], [], [ $gift( '1000.00', 1 ), $gift( '500.00', 3 ) ] ), '照常' ],
				'買送重排'         => [ $c_then( 'discount', $c_disc( [ 'type' => 'buy_x_get_y' ] ), $buy, [], array_reverse( $buy ) ), '照常' ],
				'第幾件重排'       => [ $c_then( 'discount', $c_disc( $nth( [ [ 3, 50 ], [ 2, 20 ] ] ) ), [], $nth( [ [ 2, 20 ], [ 3, 50 ] ] ) ), '照常' ],
				'用不到的門檻'     => [ $c_then( 'discount', $c_disc( [ 'type' => 'gift', 'gift_mode' => 'pick_one' ] ), [ $gift( '500.00', 3 ), $gift( '1000.00', 1 ) ], [], [ $gift( null, 3 ), $gift( null, 1 ) ] ), '照常' ],
				'重排又改一條'     => [ $c_then( 'discount', $step, $three, [], [ $three[2], $rule( '1000.00', '500.00' ), $three[0] ] ), '第 2 條規則「滿 $1,000」的折扣值 $50 → $500' ],
				'改門檻換了位置'   => [ $c_then( 'discount', $step, $three, [], [ $rule( '5000.00', '30.00' ), $three[2], $three[1] ] ), '第 1 條規則「滿 $500」的門檻金額 $500 → $5,000' ],
				'門檻一樣的對調'   => [ $c_then( 'discount', $step, [ $rule( '500.00', '30.00' ), $rule( '500.00', '50.00' ) ], [], [ $rule( '500.00', '50.00' ), $rule( '500.00', '30.00' ) ] ), '這幾條規則的先後順序不一樣了' ],
				'自選贈品對調'     => [ $c_then( 'discount', $c_disc( [ 'type' => 'gift', 'gift_mode' => 'pick_one' ] ), [ $gift( null, 3 ), $gift( null, 1 ) ], [], [ $gift( null, 1 ), $gift( null, 3 ) ] ), '這幾條規則的先後順序不一樣了' ],
				'加價購換掉第一個' => [ $c_then( 'addon_campaign', $add, [ $item( 3 ), $item( 1 ) ], [], [ $item( 1 ), $item( 2 ) ] ), '第 1 個加價購商品「杯子」的商品 杯子（#3） → #2（找不到這一筆）' ],
				'重排又少一條'     => [ $c_then( 'discount', $step, $three, [], [ $three[2], $three[1] ] ), '原本有 3 條規則，現在有 2 條規則（少了「滿 $500」）' ],
			]
		);
	}
);
$c_try(
	'[I10] 買 X 送 Y 送幾件只看規則，啟用單、建立單不寫沒有作用的「免費件數」；階梯贈品的門檻寫在規則裡，不再多寫「沒有門檻」',
	static function () use ( $c_on, $c_disc, $c_line, $c_same, $c_make, $c_card ) {
		$tier = [ [ 'threshold_amount' => '1000.00', 'gift_product_id' => '3', 'gift_qty' => '1' ] ];
		$buy  = $c_on( 'discount', $c_disc( [ 'type' => 'buy_x_get_y' ] ), [ [ 'threshold_qty' => '1', 'gift_qty' => '2' ] ] );
		$gift = static fn( array $set, array $rules = [] ): array => array_map( static fn( string $name ): string => $c_line( $c_on( 'discount', $c_disc( [ 'type' => 'gift' ] + $set ), $rules ), $name ), [ '免費件數', '門檻' ] );
		return $c_same(
			[
				'買 1 送 2'        => [ [ $c_line( $buy, '第 1 階「買 1 送 2」' ), $c_line( $buy, '免費件數' ), $c_line( $buy, '門檻' ) ], [ '買幾件：1／送幾件：2', '（沒有）', '（沒有）' ] ],
				'建立單'           => [ false === strpos( $c_card( $c_make( 'discount', [ 'title' => 'A', 'type' => 'buy_x_get_y' ] ) ), '免費件數' ), true ],
				'最低價免費'       => [ $gift( [ 'free_qty' => '2', 'min_qty' => '5' ] ), [ '2', '最低數量：5' ] ],
				'最低價免費沒門檻' => [ $gift( [ 'free_qty' => '2' ] ), [ '2', '沒有門檻' ] ],
				'階梯贈品'         => [ $gift( [ 'gift_mode' => 'tiered' ], $tier ), [ '（沒有）', '（沒有）' ] ],
				'階梯贈品又設門檻' => [ $gift( [ 'gift_mode' => 'tiered', 'min_amount' => '800.00' ], $tier ), [ '（沒有）', '最低消費金額：$800' ] ],
				'階梯贈品沒有規則' => [ $gift( [ 'gift_mode' => 'tiered' ] ), [ '（沒有）', '沒有門檻' ] ],
				'自選贈品'         => [ $gift( [ 'gift_mode' => 'pick_one' ], $tier ), [ '（沒有）', '沒有門檻' ] ],
			]
		);
	}
);
/** 這個網站的溫層清單換成測試的，跑一段。 */
$c_layers = static function ( array $catalog, callable $fn ) {
	$memo = new \ReflectionProperty( '\YangSheep\Ecommerce\Services\Cart\YSConfiguredPartitionCatalog', 'request_memo' );
	PHP_VERSION_ID < 80100 && $memo->setAccessible( true );
	$old = $memo->getValue();
	$memo->setValue( null, $catalog );
	try {
		return $fn();
	} finally {
		$memo->setValue( null, $old );
	}
};
$c_try(
	'[I11] 有指定溫層的多一列「套用溫層」，寫溫層的名稱；停用、移除的註明；沒有開多溫層、格式不對的說目前不會套用；沒有指定的不寫',
	static function () use ( $c_on, $c_disc, $c_line, $c_same, $c_layers, $c_then ) {
		$list = [ 'state' => 'active', 'authoritative' => true, 'partitions' => [ [ 'key' => 'default', 'title' => '一般商品', 'enabled' => true ], [ 'key' => 'cold', 'title' => '冷藏', 'enabled' => true ], [ 'key' => 'frozen', 'title' => '冷凍', 'enabled' => false ] ] ];
		$off  = [ 'state' => 'off', 'authoritative' => false, 'partitions' => [ $list['partitions'][0] ] ];
		$gone = [ 'state' => 'unavailable' ] + $off;
		$see  = static fn( ?string $keys, array $catalog, string $kind = 'discount', array $row = [] ): string => $c_layers( $catalog, static fn(): string => $c_line( $c_on( $kind, [ 'apply_layer_keys' => $keys ] + ( 'discount' === $kind ? $c_disc( [] ) : $row ) ), '套用溫層' ) );
		return $c_same(
			[
				'沒有指定'     => [ [ $see( null, $list ), $see( null, $off ) ], [ '（沒有）', '（沒有）' ] ],
				'指定'         => [ $see( '["cold","default"]', $list ), '只在這些溫層套用：冷藏、一般商品' ],
				'停用、移除'   => [ $see( '["cold","frozen","dry"]', $list ), '只在這些溫層套用：冷藏、冷凍（已停用）、dry（已移除）' ],
				'沒有開多溫層' => [ $see( '["cold"]', $off ), '只在這些溫層套用：cold／目前沒有開多溫層，指定了溫層的優惠不會套用' ],
				'讀不到清單'   => [ $see( '["cold"]', $gone ), '只在這些溫層套用：cold／這次讀不到溫層的名稱，先寫代號' ],
				'格式不對'     => [ [ $see( '[]', $list ), $see( 'x', $list ), $see( '[1]', $list ), $see( '["A B"]', $list ) ], array_fill( 0, 4, '指定溫層的資料格式不對，目前不會套用' ) ],
				'優惠券'       => [ $see( '["cold"]', $list, 'coupon', [ 'discount_type' => 'fixed', 'discount_value' => '50' ] ), '只在這些溫層套用：冷藏' ],
				'加價購'       => [ $see( '["cold"]', $list, 'addon_campaign', [ 'trigger_type' => 'always' ] ), '只在這些溫層套用：冷藏' ],
				'購物金活動'   => [ $see( '["cold"]', $list, 'credit_campaign', [ 'campaign_type' => 'multiplier', 'multiplier' => '2' ] ), '只在這些溫層套用：冷藏' ],
				'開單後改'     => [ $c_layers( $list, static fn(): string => $c_then( 'discount', $c_disc( [ 'apply_layer_keys' => '["cold"]' ] ), [], [ 'apply_layer_keys' => null ] ) ), '套用溫層 冷藏 → （沒有設）' ],
			]
		);
	}
);
$c_try(
	'[I12] 加價購商品很多：什麼時候開始、對誰、上限排在商品前面；只列前面幾個，其餘寫幾件；整段不超過核准單放得下的字數',
	static function () use ( $c_on, $c_with, $c_db, $c_fake, $c_same ) {
		$add   = [ 'trigger_type' => 'amount', 'trigger_amount' => '1000.00', 'max_per_order' => '2', 'tier_ids' => null ];
		$items = static fn( int $n ): array => array_map( static fn( int $i ): array => [ 'product_id' => (string) $i, 'variant_id' => null, 'addon_price' => '99.00', 'original_price' => '250.00', 'max_qty' => '1', 'is_active' => '1' ], range( 1, $n ) );
		$names = static fn( array $card ): array => array_map( static fn( array $one ): string => ltrim( $one['label'], '　' ), $card['rows'] );
		$old   = $c_db->tables;
		$few   = $names( $c_on( 'addon_campaign', $add, $items( 2 ) ) );
		$edge  = $names( $c_on( 'addon_campaign', $add, $items( 20 ) ) );
		$c_db->tables['ys_ec_products'] = array_map( static fn( int $i ): array => [ 'id' => $i, 'title' => "商品 {$i} " . str_repeat( '名', 120 ) ], range( 1, 120 ) );
		$long  = $c_on( 'addon_campaign', $add, $items( 120 ) );
		$c_db->tables['ys_ec_addon_campaigns'] = array_map( static fn( int $i ): array => [ 'id' => 99000 + $i, 'title' => "加價購 {$i}", 'is_active' => '0' ] + $add, range( 1, 20 ) );
		$c_db->tables['ys_ec_addon_items']     = array_merge( ...array_map( static fn( int $i ): array => array_map( static fn( array $one ): array => [ 'campaign_id' => 99000 + $i ] + $one, $items( 90 ) ), range( 1, 20 ) ) );
		$many  = $c_fake( static fn() => YSCartRecordTools::preview_set_active( [ 'kind' => 'addon_campaign', 'ids' => range( 99001, 99020 ), 'active' => true ] ) );
		$c_db->tables = $old;
		$left  = static function ( array $set ) use ( $c_on, $add, $items ): string {
			$all  = array_map( static fn( array $one, int $i ): array => ( $set[ $i ] ?? [] ) + $one, $items( 30 ), range( 0, 29 ) );
			$rows = $c_on( 'addon_campaign', $add, $all )['rows'];
			return end( $rows )['value'];
		};
		$last  = end( $long['rows'] );
		$shown = count( preg_grep( '/^第 \d+ 個加價購商品/u', $names( $long ) ) );
		$text  = $many['rows'][19]['value'];
		$spot  = array_map( static fn( string $one ) => mb_strpos( $text, $one ), [ "\n觸發條件：", "\n生效時間：", "\n對誰：", "\n每張訂單上限：", "\n第 1 個加價購商品", "\n其他加價購商品：" ] );
		$sort  = $spot;
		sort( $sort );
		return $c_same(
			[
				'兩個'         => [ $few, [ '加價購活動 #99001', '觸發條件', '生效時間', '對誰', '每張訂單上限', '第 1 個加價購商品「紅茶」', '第 2 個加價購商品「#2」' ] ],
				'剛好二十個'   => [ [ count( $edge ), end( $edge ) ], [ 25, '第 20 個加價購商品「#20」' ] ],
				'很多個'       => [ [ $last['label'], $last['value'] ], [ '　其他加價購商品', '其餘 ' . ( 120 - $shown ) . ' 件沒有列在這裡（加價購價格最低 $99），要看全部請開後台的加價購活動。' ] ],
				'最低價'       => [ [ $left( [ 25 => [ 'addon_price' => '0.00' ] ] ), $left( [ 25 => [ 'addon_price' => '0.00', 'is_active' => '0' ], 29 => [ 'addon_price' => '9.50' ] ] ), $left( [ 3 => [ 'addon_price' => '0.00' ] ] ), $left( array_fill( 20, 10, [ 'is_active' => '0' ] ) ) ], [ '其餘 10 件沒有列在這裡（加價購價格最低 $0），要看全部請開後台的加價購活動。', '其餘 10 件沒有列在這裡（加價購價格最低 $9.50），要看全部請開後台的加價購活動。', '其餘 10 件沒有列在這裡（加價購價格最低 $99），要看全部請開後台的加價購活動。', '其餘 10 件沒有列在這裡（都是關的），要看全部請開後台的加價購活動。' ] ],
				'列幾個'       => [ $shown >= 5 && $shown <= 20, true ],
				'一次很多筆'   => [ [ count( $many['rows'] ), max( array_map( static fn( array $one ): int => mb_strlen( $one['value'] ), $many['rows'] ) ) <= YSApprovalPreview::MAX_VALUE ], [ 20, true ] ],
				'順序都在前面' => [ [ in_array( false, $spot, true ), $spot === $sort ], [ false, true ] ],
			]
		);
	}
);
$c_try(
	'[I13] 指定了範圍又設品牌：說兩個都符合才適用；只設品牌、沒有設品牌的不用說',
	static function () use ( $c_on, $c_disc, $c_line, $c_same ) {
		$see = static fn( array $set ): string => $c_line( $c_on( 'discount', $c_disc( $set ) ), '適用範圍' );
		$b   = [ 'apply_brand_ids' => '[99001]' ];
		$all = [ 'apply_product_ids' => '[3]', 'apply_category_ids' => '[1]' ];
		return $c_same(
			[
				'指定商品'       => [ $see( [ 'apply_scope' => 'products' ] + $b + $all ), '指定商品：杯子（#3）／指定品牌：好茶（#99001）／兩個都符合才適用：是指定商品，而且是指定品牌' ],
				'指定分類'       => [ $see( [ 'apply_scope' => 'categories', 'exclude_product_ids' => '[1]' ] + $b + $all ), '指定分類：飲料（#1）／指定品牌：好茶（#99001）／兩個都符合才適用：是指定分類，而且是指定品牌／排除商品：紅茶（#1）' ],
				'商品與分類'     => [ $see( [ 'apply_scope' => 'mixed' ] + $b + $all ), '指定商品：杯子（#3）／指定分類：飲料（#1）／指定品牌：好茶（#99001）／兩個都符合才適用：是指定商品或指定分類，而且是指定品牌' ],
				'全部商品加品牌' => [ $see( [ 'apply_scope' => 'all' ] + $b + $all ), '指定品牌：好茶（#99001）' ],
				'只有品牌'       => [ $see( [ 'apply_scope' => 'brands' ] + $b ), '指定品牌：好茶（#99001）' ],
				'沒有品牌'       => [ $see( [ 'apply_scope' => 'products' ] + $all ), '指定商品：杯子（#3）' ],
			]
		);
	}
);

echo "== S 修改時沒有送、存檔也會一起改的 ==\n";
$c_zero = '0000-00-00 00:00:00';
/** 資料表是 $row、表單是 $set 時，修改的核准單。 */
$c_save = static fn( string $kind, array $row, array $changes, array $set = [], bool $on = false, string $broken = '' ) => $c_with( $kind, $row, [], $on, $broken, static fn() => $c_edit( $kind, $set, $changes ) );
/** 每一種優惠：資料表的一列、結束時間的欄位、要改的（表單上隨便一格）。 */
$c_ends = [
	'discount'        => [ $c_disc( [] ), 'end_at', [ 'title' => '新名稱' ] ],
	'coupon'          => [ [ 'discount_type' => 'fixed', 'discount_value' => '50.00', 'valid_from' => null, 'valid_to' => null ], 'valid_to', [ 'description' => '新說明' ] ],
	'addon_campaign'  => [ [ 'trigger_type' => 'always', 'start_at' => null, 'end_at' => null ], 'end_at', [ 'title' => '新名稱' ] ],
	'credit_campaign' => [ [ 'campaign_type' => 'multiplier', 'multiplier' => '2.00', 'start_at' => null, 'end_at' => null ], 'end_at', [ 'campaign_name' => '新名稱' ] ],
	'credit_rule'     => [ [ 'rule_type' => 'register', 'fixed_amount' => '100.00', 'valid_from' => null, 'valid_to' => null ], 'valid_to', [ 'campaign_name' => '新名稱' ] ],
];
$c_try(
	'[S1] 手動套用、結束時間 0000-00-00：核准單寫原本 → 存檔後，並寫存檔後會不會生效（啟用中、停用中、還沒到開始時間、還是不會生效的原因）；同一次給了結束時間照給的寫；平常的活動一個字都不多',
	static function () use ( $c_save, $c_disc, $c_line, $c_rows, $c_same, $c_zero, $c_ends ) {
		$also = '存檔時 YS CART 會一起改';
		$to   = [ 'discount_value' => '60' ];
		$set  = [ 'discount_value' => '50' ];
		$off  = [ 'auto_apply' => '0' ];
		$end  = [ 'end_at' => $c_zero ];
		$see  = static function ( array $row, array $changes, array $form = [], bool $on = false ) use ( $c_save, $c_disc, $c_line, $also, $set ): array {
			$card = $c_save( 'discount', $c_disc( $row ), $changes, $form + $set, $on );
			return is_array( $card ) ? [ $c_line( $card, $also ), $card['warnings'] ] : [ $card->get_error_message(), [] ];
		};
		$hand = '手動套用 → 自動套用';
		$gone = '結束時間 0000-00-00，YS CART 當成已經過期 → 沒有結束時間';
		$now  = '這筆目前是啟用中，改完立刻影響顧客結帳金額。';
		$say  = static fn( string $why, string $then ): string => "這筆現在不會生效（{$why}）。{$then}";
		$h    = '手動套用，YS CART 不會自動折';
		$e    = '結束時間是 0000-00-00，YS CART 當成已經過期';
		$go   = '存檔後，啟用就會生效。';
		$date = $c_save( 'discount', $c_disc( $end ), [ 'end_at' => '2099-06-30T23:59' ] + $to, $set );
		$both = $c_save( 'discount', $c_disc( $off + $end ), [ 'end_at' => '2099-06-30T23:59' ], $set, true );
		$all  = [
			'手動套用'           => [ $see( $off, $to ), [ $hand, [ $say( $h, $go ) ] ] ],
			'手動套用、啟用中'   => [ $see( $off, $to, [], true ), [ $hand, [ $say( $h, '存檔後就會開始生效。' ), $now ] ] ],
			'沒有值也是手動'     => [ $see( [ 'auto_apply' => null ], $to )[0], $hand ],
			'結束 0000'          => [ $see( $end, $to ), [ $gone, [ $say( $e, $go ) ] ] ],
			'結束 0000、啟用中'  => [ $see( $end, $to, [], true ), [ $gone, [ $say( $e, '存檔後就會開始生效。' ), $now ] ] ],
			'只有日期的 0000'    => [ $see( [ 'end_at' => '0000-00-00' ], $to )[0], $gone ],
			'兩個一起'           => [ $see( $off + $end, $to ), [ "{$hand}／{$gone}", [ $say( "{$h}；{$e}", $go ) ] ] ],
			'只改名稱也寫'       => [ $see( $off, [ 'title' => '新名稱' ] )[0], $hand ],
			'有給結束時間'       => [ [ $c_line( $date, '結束時間' ), $c_line( $date, $also ), $date['warnings'], strpos( (string) wp_json_encode( $date, 320 ), '沒有結束時間' ) ], [ '0000-00-00，YS CART 當成已經過期 → 2099-06-30 23:59', '（沒有）', [ $say( $e, $go ) ], false ] ],
			'手動、有給結束時間' => [ [ $c_line( $both, '結束時間' ), $c_line( $both, $also ), $both['warnings'] ], [ '0000-00-00，YS CART 當成已經過期 → 2099-06-30 23:59', $hand, [ $say( "{$h}；{$e}", '存檔後就會開始生效。' ), $now ] ] ],
			'給的已經過了'       => [ $see( $end, [ 'end_at' => '2020-01-01T00:00' ] ), [ '（沒有）', [ $say( $e, '存檔後還是不會生效：2020-01-01 00:00 已經結束。' ) ] ] ],
			'結束時間給空白'     => [ $see( $end, [ 'end_at' => '' ] + $to )[0], $gone ],
			'改成永久有效'       => [ $see( [ 'start_at' => '2099-01-01 00:00:00' ] + $end, [ 'schedule_ui_mode' => 'always' ], [ 'schedule_ui_mode' => 'scheduled', 'start_at' => '2099-01-01T00:00' ] ), [ $gone, [ $say( $e, $go ) ] ] ],
			'還沒到開始時間'     => [ $see( [ 'start_at' => '2099-01-01 00:00:00' ] + $off, $to, [ 'schedule_ui_mode' => 'scheduled', 'start_at' => '2099-01-01T00:00' ], true )[1], [ $say( $h, '存檔後，時間到了就會開始生效：2099-01-01 00:00 才開始、沒有結束時間。' ), $now ] ],
			'停用、還沒到'       => [ $see( [ 'start_at' => '2099-01-01 00:00:00' ] + $off, $to, [ 'schedule_ui_mode' => 'scheduled', 'start_at' => '2099-01-01T00:00' ] )[1], [ $say( $h, '存檔後，啟用了、時間到了就會生效：2099-01-01 00:00 才開始、沒有結束時間。' ) ] ],
			'範圍沒選就不開單'   => [ 0 === strpos( $see( [ 'apply_scope' => 'products' ] + $off, $to, [ 'apply_scope' => 'products' ] )[0], '「適用範圍」是「指定商品」時，一定要選「指定商品」' ), true ],
			'範圍這次選了'       => [ $see( [ 'apply_scope' => 'products' ] + $off, [ 'apply_product_ids[]' => [ '3' ] ], [ 'apply_scope' => 'products' ] )[1], [ $say( $h, $go ) ] ],
			'贈品照送的不說'     => [ array_map( static fn( string $mode ): array => $see( [ 'auto_apply' => '0', 'type' => 'gift', 'gift_mode' => $mode, 'min_qty' => '3' ], [ 'title' => '新名稱' ], [ 'type' => 'gift', 'gift_mode' => $mode, 'min_qty' => '3' ] ), [ 'pick_one', 'tiered' ] ), [ [ '（沒有）', [] ], [ '（沒有）', [] ] ] ],
			'讀不到'             => [ $c_save( 'discount', $c_disc( $off ), $to, $set, false, 'ys_ec_discount_rules' ) instanceof \WP_Error, true ],
		];
		foreach ( [ '平常的' => [], '有起訖日' => [ 'start_at' => '2027-01-01 00:00:00', 'end_at' => '2099-01-01 00:00:00' ], '開始 0000' => [ 'start_at' => $c_zero ], '已經結束' => [ 'end_at' => '2020-01-01 00:00:00' ] ] as $name => $row ) {
			$card                  = $c_save( 'discount', $c_disc( $row ), $to, $set, true );
			$all[ "{$name}不多字" ] = [ [ array_slice( $c_rows( $card ), 1 ), $card['warnings'], $card['notes'], array_keys( $card[ YSApprovalPreview::STATE_KEY ] ) ], [ [ '折扣值' => '$50 → $60' ], [ $now ], [], [ 'seen' ] ] ];
		}
		foreach ( $c_ends as $kind => [ $row, $field, $changes ] ) {
			$card                    = $c_save( $kind, [ $field => $c_zero ] + $row, $changes );
			$plain                   = $c_save( $kind, $row, $changes );
			$all[ "{$kind} 結束 0000" ] = [ [ $c_line( $card, $also ), $card['warnings'] ], [ $gone, [ $say( $e, $go ) ] ] ];
			$all[ "{$kind} 平常的" ]    = [ [ $c_line( $plain, $also ), $plain['warnings'] ], [ '（沒有）', [] ] ];
		}
		// 星期、時段、每月幾號：固定在 2026-12-26（週六）10:00 看。
		$week  = static function ( array $form, bool $on = true ): string {
			$fields = array_map( static fn( $value ): array => [ 'value' => $value ], $form + [ 'schedule_ui_mode' => 'always', 'start_at' => '', 'end_at' => '', 'schedule_day_from' => '1', 'schedule_day_to' => '5' ] );
			return YSCartPromotionWhen::saved( [ 'manual_apply' => [ 'value' => '1' ] ], $fields, YSCartPromotionUse::reader( [], [], $fields, [] ), $on, '2026-12-26 10:00:00' );
		};
		$dates = [ 'start_at' => '2027-01-01T00:00', 'end_at' => '2027-06-30T23:59' ];
		$all  += [
			'今天沒輪到'       => [ $week( [ 'day_of_week[]' => [ '1', '3' ] ] ), $say( $h, '存檔後，時間到了就會開始生效：每週一、週三、沒有結束時間。' ) ],
			'今天輪到'         => [ $week( [ 'day_of_week[]' => [ '6' ] ] ), $say( $h, '存檔後就會開始生效。' ) ],
			'時段還沒到'       => [ $week( [ 'time_from' => '22:00', 'time_to' => '02:00' ], false ), $say( $h, '存檔後，啟用了、時間到了就會生效：每天 22:00 到隔天 02:00、沒有結束時間。' ) ],
			'每月循環沒輪到'   => [ $week( [ 'schedule_ui_mode' => 'recurring' ] ), $say( $h, '存檔後，時間到了就會開始生效：每月 1 號到 5 號、沒有結束時間。' ) ],
			'每月循環看起訖日' => [ $week( [ 'schedule_ui_mode' => 'recurring' ] + $dates ), $say( $h, '存檔後，時間到了就會開始生效：2027-01-01 00:00 才開始、每月 1 號到 5 號、2027-06-30 23:59 結束。' ) ],
			'永久有效不看日期' => [ $week( $dates ), $say( $h, '存檔後就會開始生效。' ) ],
			'同一天比到幾點'   => [ $week( [ 'schedule_ui_mode' => 'scheduled', 'start_at' => '2026-12-26T10:01', 'end_at' => '2026-12-26T09:59' ] ), $say( $h, '存檔後還是不會生效：2026-12-26 09:59 已經結束。' ) ],
			'同一天已經開始'   => [ $week( [ 'schedule_ui_mode' => 'scheduled', 'start_at' => '2026-12-26T09:59' ] ), $say( $h, '存檔後就會開始生效。' ) ],
		];
		$until = static fn( array $changes ): array => ( static fn( $card ): array => [ $c_line( $card, $also ), $card['warnings'] ] )( $c_save( 'coupon', [ 'valid_to' => $c_zero, 'valid_days' => '7' ] + $c_ends['coupon'][0], $changes, [ 'claim_method' => 'link', 'schedule_ui_mode' => 'relative_days', 'valid_days' => '7' ] ) );
		$all  += [
			'領取後 N 天'              => [ $until( [ 'description' => '新說明' ] ), [ $gone, [ $say( $e, $go ) ] ] ],
			'領取後 N 天、給最晚到期' => [ $until( [ 'valid_until' => '2099-06-30T23:59' ] ), [ '結束時間 0000-00-00，YS CART 當成已經過期 → 2099-06-30 23:59', [ $say( $e, $go ) ] ] ],
			'領取後 N 天、已經過了'   => [ $until( [ 'valid_until' => '2020-01-01T00:00' ] ), [ '結束時間 0000-00-00，YS CART 當成已經過期 → 2020-01-01 00:00', [ $say( $e, '存檔後還是不會生效：2020-01-01 00:00 已經結束。' ) ] ] ],
		];
		return $c_same( $all );
	}
);
$c_try(
	'[S2] 核准單記下這兩格、啟用與結果靠的那幾欄；讀不到內容不開單',
	static function () use ( $c_save, $c_disc, $c_seen, $c_same, $c_zero, $c_code ) {
		$to   = [ 'discount_value' => '60' ];
		$card = $c_save( 'discount', $c_disc( [ 'auto_apply' => '0', 'end_at' => $c_zero ] ), $to, [ 'discount_value' => '50', 'apply_scope' => 'products', 'apply_product_ids[]' => [ '3' ] ] );
		$seen = (array) $c_seen( $card );
		$none = $c_save( 'discount', $c_disc( [ 'auto_apply' => '0' ] ), $to, [ 'discount_value' => '50' ], false, 'ys_ec_discount_rules' );
		return $c_same(
			[
				'兩格與啟用' => [ $card[ YSApprovalPreview::STATE_KEY ]['turns'] ?? null, [ 'is_active' => '0', 'manual_apply' => '1', 'end_at' => $c_zero ] ],
				'結果靠的'   => [ array_intersect_key( $seen, array_flip( [ 'type', 'apply_scope', 'apply_product_ids[]', 'schedule_ui_mode', 'start_at', 'schedule_day_from' ] ) ), [ 'type' => 'simple', 'apply_scope' => 'products', 'apply_product_ids[]' => [ '3' ], 'schedule_ui_mode' => 'always', 'start_at' => '', 'schedule_day_from' => '1' ] ],
				'讀不到'     => [ [ $c_code( $none ), $none->get_error_message(), $none->get_error_data()[ YSApprovalPreview::NO_TICKET ] ?? null ], [ 'ys_mcp_yscart_uncertain', '讀折扣活動 #99001 的內容時資料庫沒有正常回覆，寫不出核准單。這次沒有送出，請再試一次。', true ] ],
			]
		);
	}
);
$c_try(
	'[S3] 開單之後、執行之前，這兩格或啟用在後台被改過（重存、改日期、啟用了、平常的變成手動）：不送，說哪一格從什麼變什麼；沒有變、別的欄位變了、不是經核准執行的照常；以前開的單沒有寫這兩格也不送',
	static function () use ( $c_save, $c_with, $c_disc, $c_same, $c_zero, $c_ends, $c_code, $c_text ) {
		$then = static function ( string $kind, array $row, array $set, bool $on = false, ?array $kept = null, string $broken = '' ) use ( $c_save, $c_with, $c_ends, $c_code, $c_text ): string {
			$card = $c_save( $kind, $row, $c_ends[ $kind ][2] );
			$kept = $kept ?? json_decode( (string) wp_json_encode( $card[ YSApprovalPreview::STATE_KEY ] ?? [] ), true );
			$r    = $c_with( $kind, $set + $row, [], $on, $broken, static fn() => YSCartPromotionSeen::turned( $kind, 99001, $kept ) );
			return null === $r ? '照常' : ( 'ys_mcp_yscart_content_changed' === $c_code( $r ) ? '' : $c_code( $r ) . '｜' ) . preg_replace( '/^核准單上的內容是照|，所以沒有送出。請用 yscart-admin-form-get 重讀一次，再照現在的內容重新送核准。$/u', '', $c_text( $r ) );
		};
		$hand = $c_disc( [ 'auto_apply' => '0' ] );
		$end  = $c_disc( [ 'end_at' => $c_zero ] );
		$is   = static fn( string $name, string $was, string $now ): string => "「{$name}」是{$was}寫的，後台現在是{$now}";
		$gone = "「{$c_zero}」";
		$all  = [
			'沒有變'             => [ [ $then( 'discount', $hand, [] ), $then( 'discount', $end, [] ), $then( 'discount', $c_disc( [] ), [] ) ], [ '照常', '照常', '照常' ] ],
			'手動、後台重存過'   => [ $then( 'discount', $hand, [ 'auto_apply' => '1' ] ), $is( '手動套用', '「開」', '「關」' ) ],
			'結束、後台重存過'   => [ $then( 'discount', $end, [ 'end_at' => null ] ), $is( '結束時間', $gone, '（空白）' ) ],
			'結束、後台改日期'   => [ $then( 'discount', $end, [ 'end_at' => '2099-01-31 23:59:00' ] ), $is( '結束時間', $gone, '「2099-01-31 23:59:00」' ) ],
			'後台啟用了'         => [ $then( 'discount', $hand, [], true ), $is( '啟用', '「關」', '「開」' ) ],
			'平常的變成手動'     => [ $then( 'discount', $c_disc( [] ), [ 'auto_apply' => '0' ] ), $is( '手動套用', '「關」', '「開」' ) ],
			'平常的變成 0000'    => [ $then( 'discount', $c_disc( [] ), [ 'end_at' => $c_zero ] ), $is( '結束時間', '（空白）', $gone ) ],
			'手動又多了 0000'    => [ $then( 'discount', $hand, [ 'end_at' => $c_zero ] ), $is( '結束時間', '（空白）', $gone ) ],
			'平常的啟用了'       => [ $then( 'discount', $c_disc( [] ), [], true ), '照常' ],
			'平常的換結束時間'   => [ $then( 'discount', $c_disc( [ 'end_at' => '2099-01-01 00:00:00' ] ), [ 'end_at' => '2098-01-01 00:00:00' ] ), '照常' ],
			'贈品改成一般折扣'   => [ $then( 'discount', $c_disc( [ 'auto_apply' => '0', 'type' => 'gift', 'gift_mode' => 'pick_one', 'min_qty' => '3' ] ), [ 'type' => 'simple' ] ), $is( '手動套用', '「關」', '「開」' ) ],
			'以前開的單'         => [ [ $then( 'discount', $hand, [], false, [] ), $then( 'discount', $c_disc( [] ), [], false, [] ) ], [ $is( '手動套用', '「關」', '「開」' ), '照常' ] ],
			'讀不到'             => [ $then( 'discount', $hand, [], false, null, 'ys_ec_discount_rules' ), 'ys_mcp_yscart_uncertain｜讀折扣活動 #99001 的內容時資料庫沒有正常回覆，沒有辦法確認跟核准單上一不一樣。這次沒有送出，請再試一次。' ],
			'不是經核准執行的'   => [ $c_with( 'discount', $hand, [], false, '', static fn() => YSCartPromotionSeen::turned( 'discount', 99001, null ) ), null ],
			'分類不用比'         => [ YSCartPromotionSeen::turned( 'category', 99001, [] ), null ],
		];
		foreach ( $c_ends as $kind => [ $row, $field ] ) {
			$all[ "{$kind} 後台重存過" ] = [ $then( $kind, [ $field => $c_zero ] + $row, [ $field => null ] ), $is( '結束時間', $gone, '（空白）' ) ];
		}
		return $c_same( $all );
	}
);

$c_try(
	'[S4] 購物金活動與事件規則啟用、停用時是打開編輯頁存一次，結束時間 0000-00-00 也會跟著變：核准單寫一起改的，啟用不說不會生效；優惠券、折扣、加價購用批次啟用，不會變，照舊',
	static function () use ( $c_on, $c_line, $c_same, $c_zero, $c_ends ) {
		$also = '存檔時 YS CART 會一起改：結束時間 0000-00-00，YS CART 當成已經過期 → 沒有結束時間';
		$all  = [];
		foreach ( $c_ends as $kind => [ $row, $field ] ) {
			$form = in_array( $kind, [ 'credit_campaign', 'credit_rule' ], true );
			$see  = static function ( array $set, bool $to ) use ( $kind, $row, $c_on, $c_line ): array {
				$card = $c_on( $kind, $set + $row, [], $to );
				return [ $c_line( $card, '生效時間' ), (string) end( $card['warnings'] ) ];
			};
			$all += [
				"{$kind} 啟用"         => [ $form ? $see( [ $field => $c_zero ], true ) : 0 === strpos( $see( [ $field => $c_zero ], true )[0], '結束時間存的是 0000-00-00，YS CART 會當成已經過期，啟用也不會生效' ), $form ? [ "核准後馬上生效／{$also}", '啟用後立刻影響顧客結帳金額。' ] : true ],
				"{$kind} 停用"         => [ $see( [ $field => $c_zero ], false )[0], '核准後馬上停用' . ( $form ? "／{$also}" : '' ) ],
				"{$kind} 平常的"       => [ $see( [], true )[0], '核准後馬上生效／沒有結束時間' ],
				"{$kind} 平常的、停用" => [ $see( [], false )[0], '核准後馬上停用' ],
			];
		}
		return $c_same( $all );
	}
);
$c_try(
	'[S5] 開始、結束就在今天：後台表單上的時間有 T、有秒，存檔後會不會生效照先後說，單上不寫 T；五種優惠都一樣；每天幾點有寫秒的也一樣',
	static function () use ( $c_save, $c_disc, $c_line, $c_same, $c_zero, $c_ends ) {
		$t0   = (int) strtotime( current_time( 'mysql' ) . ' UTC' );
		$time = static fn( int $more, string $as = 'Y-m-d\TH:i:s' ): string => gmdate( $as, $t0 + $more );
		$min  = static fn( int $more ): string => gmdate( 'Y-m-d H:i', $t0 + $more );
		$e    = '結束時間是 0000-00-00，YS CART 當成已經過期';
		$say  = static fn( string $why, string $then ): string => "這筆現在不會生效（{$why}）。{$then}";
		$go   = '存檔後，啟用就會生效。';
		$all  = [];
		foreach ( $c_ends as $kind => [ $row, $field, $changes ] ) {
			[ $from, $to ] = 'coupon' === $kind ? [ 'valid_from', 'valid_to' ] : [ 'start_at', 'end_at' ];
			$see = static function ( int $start, array $more = [] ) use ( $c_save, $kind, $row, $field, $changes, $from, $c_zero, $time ): string {
				$form = 0 === $start ? [] : [ 'schedule_ui_mode' => 'scheduled', $from => $time( $start ) ];
				$card = $c_save( $kind, [ $field => $c_zero, 'valid_to' === $field ? 'valid_from' : 'start_at' => 0 === $start ? null : $time( $start, 'Y-m-d H:i:s' ) ] + $row, $more + $changes, $form );
				return is_array( $card ) ? (string) reset( $card['warnings'] ) : $card->get_error_message();
			};
			$all += [
				"{$kind} 一小時前開始"       => [ $see( -3600 ), $say( $e, $go ) ],
				"{$kind} 一小時後才開始"     => [ $see( 3600 ), $say( $e, '存檔後，啟用了、時間到了就會生效：' . $min( 3600 ) . ' 才開始、沒有結束時間。' ) ],
				"{$kind} 給一小時前結束"     => [ $see( 0, [ $to => $time( -3600 ) ] ), $say( $e, '存檔後還是不會生效：' . $min( -3600 ) . ' 已經結束。' ) ],
				"{$kind} 給一小時後結束"     => [ $see( 0, [ $to => $time( 3600 ) ] ), $say( $e, $go ) ],
				"{$kind} 結束沒有寫秒"       => [ $see( 0, [ $to => $time( -3600, 'Y-m-d\TH:i' ) ] ), $say( $e, '存檔後還是不會生效：' . $min( -3600 ) . ' 已經結束。' ) ],
			];
		}
		$hand = static function ( int $end ) use ( $c_save, $c_disc, $time ): string {
			$card = $c_save( 'discount', $c_disc( [ 'auto_apply' => '0', 'end_at' => $time( $end, 'Y-m-d H:i:s' ) ] ), [ 'title' => '新名稱' ], [ 'schedule_ui_mode' => 'scheduled', 'end_at' => $time( $end ) ], true );
			return (string) reset( $card['warnings'] );
		};
		$h    = '手動套用，YS CART 不會自動折';
		// 差一秒：固定在 2026-12-26 10:00:00 看。
		$week = static function ( array $form ): string {
			$fields = array_map( static fn( $value ): array => [ 'value' => $value ], $form + [ 'schedule_ui_mode' => 'scheduled', 'start_at' => '', 'end_at' => '' ] );
			return (string) preg_replace( '/^.*。(存檔後.*)$/u', '$1', YSCartPromotionWhen::saved( [ 'manual_apply' => [ 'value' => '1' ] ], $fields, YSCartPromotionUse::reader( [], [], $fields, [] ), true, '2026-12-26 10:00:00' ) );
		};
		$yes  = '存檔後就會開始生效。';
		$wait = static fn( string $what ): string => "存檔後，時間到了就會開始生效：{$what}、沒有結束時間。";
		$over = static fn( string $what ): string => "存檔後還是不會生效：{$what} 已經結束。";
		return $c_same(
			$all + [
				'手動、一小時前結束' => [ $hand( -3600 ), $say( $h, '存檔後還是不會生效：' . $min( -3600 ) . ' 已經結束。' ) ],
				'手動、一小時後結束' => [ $hand( 3600 ), $say( $h, $yes ) ],
				'剛好開始'           => [ $week( [ 'start_at' => '2026-12-26T10:00:00' ] ), $yes ],
				'差一秒開始'         => [ $week( [ 'start_at' => '2026-12-26T10:00:01' ] ), $wait( '2026-12-26 10:00 才開始' ) ],
				'剛好結束'           => [ $week( [ 'end_at' => '2026-12-26T10:00:00' ] ), $yes ],
				'過了一秒'           => [ $week( [ 'end_at' => '2026-12-26T09:59:59' ] ), $over( '2026-12-26 09:59' ) ],
				'空白隔開、有秒'     => [ $week( [ 'end_at' => '2026-12-26 09:59:59' ] ), $over( '2026-12-26 09:59' ) ],
				'空白隔開、沒有秒'   => [ $week( [ 'end_at' => '2026-12-26 10:00' ] ), $yes ],
				'不是今天也不寫 T'   => [ $week( [ 'start_at' => '2099-01-01T00:00:30' ] ), $wait( '2099-01-01 00:00 才開始' ) ],
				'最晚到期有秒'       => [ $week( [ 'schedule_ui_mode' => 'relative_days', 'valid_until' => '2026-12-26T09:59:59' ] ), $over( '2026-12-26 09:59' ) ],
				'時段有秒'           => [ $week( [ 'time_from' => '10:00:00', 'time_to' => '12:00:00' ] ), $yes ],
				'時段剛好結束'       => [ $week( [ 'time_from' => '08:00', 'time_to' => '10:00' ] ), $yes ],
				'時段還沒到'         => [ $week( [ 'time_from' => '10:00:01', 'time_to' => '12:00:00' ] ), $wait( '每天 10:00:01 到 12:00' ) ],
			]
		);
	}
);
$c_try(
	'[S6] 商店沒有開購物金時，存會員等級會清掉生日購物金與訂單購物金回饋：修改、啟用、停用的核准單都寫哪幾個（原本 → 沒有）；本來就沒有設的、購物金有開的一個字都不多；開單後購物金開關或金額變了就不送',
	static function () use ( $c_save, $c_on, $c_line, $c_same, $c_credit, $c_with, $c_text, $c_code, $c_real ) {
		$row  = [ 'level' => '2', 'upgrade_type' => 'all_time', 'upgrade_amount' => '5000.00', 'duration_type' => 'permanent', 'default_discount_percent' => '5.00', 'birthday_credit' => '300.00', 'order_credit_percent' => '5.00', 'is_default' => '0' ];
		$also = '存檔時 YS CART 會一起改';
		$bday = '生日購物金的金額 $300 → 沒有';
		$back = '訂單購物金回饋的百分比 5% → 沒有';
		$why  = '商店沒有開購物金，存檔就會清掉；以後打開購物金，要再設一次。';
		$none = '（沒有）';
		$edit = static fn( string $on, array $set = [], bool $live = false ) => $c_credit( $on, static fn() => $c_save( 'member_tier', $set + $row, [ 'name' => '新名稱' ], [], $live ) );
		$go   = static fn( string $on, bool $to, array $set = [] ) => $c_credit( $on, static fn() => $c_on( 'member_tier', $set + $row, [], $to ) );
		$kept = static fn( $card ) => $card[ YSApprovalPreview::STATE_KEY ]['turns'] ?? null;
		$turn = [ 'credit_enabled' => '0', 'birthday_credit' => '300.00', 'order_credit_percent' => '5.00' ];
		$then = static function ( string $was, string $now, array $set = [], ?array $state = null ) use ( $edit, $row, $c_with, $c_credit, $c_text, $c_code ): string {
			$state = $state ?? json_decode( (string) wp_json_encode( $edit( $was )[ YSApprovalPreview::STATE_KEY ] ?? [] ), true );
			$r     = $c_credit( $now, static fn() => $c_with( 'member_tier', $set + $row, [], false, '', static fn() => YSCartPromotionSeen::turned( 'member_tier', 99001, $state ) ) );
			return null === $r ? '照常' : ( 'ys_mcp_yscart_content_changed' === $c_code( $r ) ? '' : $c_code( $r ) . '｜' ) . $c_text( $r );
		};
		$tail = '，所以沒有送出。請用 yscart-admin-form-get 重讀一次，再照現在的內容重新送核准。';
		$new  = '商店沒有開購物金，存檔時 YS CART 會清掉「生日購物金的金額」、「訂單購物金回饋的百分比」，核准單上沒有寫，所以沒有送出。請用 yscart-admin-form-get 重讀一次，再重新送核准。';
		$both = static fn( $card ): array => [ $c_line( $card, $also ), $c_line( $card, '生日購物金的金額' ), $c_line( $card, '訂單購物金回饋的百分比' ), $c_line( $card, '生效時間' ), $c_line( $card, '高風險' ) ];
		return $c_same(
			[
				'修改'               => [ [ $c_line( $edit( '0' ), $also ), $edit( '0' )['warnings'], $edit( '0', [], true )['warnings'] ], [ "{$bday}／{$back}／{$why}", [], [ '這筆目前是啟用中，改完立刻影響顧客結帳金額。' ] ] ],
				'修改、只設生日'     => [ $c_line( $edit( '0', [ 'order_credit_percent' => null ] ), $also ), "{$bday}／{$why}" ],
				'修改、只設回饋'     => [ $c_line( $edit( '0', [ 'birthday_credit' => '0.00' ] ), $also ), "{$back}／{$why}" ],
				'修改、都沒有設'     => [ [ $c_line( $edit( '0', [ 'birthday_credit' => null, 'order_credit_percent' => '0.00' ] ), $also ), $kept( $edit( '0', [ 'birthday_credit' => null, 'order_credit_percent' => '0.00' ] ) ) ], [ $none, null ] ],
				'修改、有開購物金'   => [ [ $c_line( $edit( '1' ), $also ), $kept( $edit( '1' ) ) ], [ $none, null ] ],
				'修改記的'           => [ [ $kept( $edit( '0' ) ), isset( $edit( '0' )[ YSApprovalPreview::STATE_KEY ]['seen'] ) ], [ $turn, false ] ],
				'啟用'               => [ $both( $go( '0', true ) ), [ "{$bday}／{$back}／{$why}", $none, $none, '核准後馬上生效', $none ] ],
				'停用'               => [ $both( $go( '0', false ) ), [ "{$bday}／{$back}／{$why}", $none, $none, '核准後馬上停用', $none ] ],
				'啟用、有開購物金'   => [ $both( $go( '1', true ) ), [ $none, '$300', '5%', '核准後馬上生效', '會員等級帶生日購物金或訂單購物金回饋：啟用後會自動發放購物金給這個等級的會員。' ] ],
				'停用、有開購物金'   => [ [ $c_line( $go( '1', false ), $also ), $go( '1', false )[ YSApprovalPreview::STATE_KEY ] ?? null ], [ $none, null ] ],
				'啟用、都沒有設'     => [ $c_line( $go( '0', true, [ 'birthday_credit' => null, 'order_credit_percent' => null ] ), $also ), $none ],
				'啟用停用記的'       => [ [ $kept( $go( '0', true ) ), $kept( $go( '0', false ) ), $kept( $go( '1', true ) ) ], [ [ 99001 => $turn ], [ 99001 => $turn ], null ] ],
				'沒有變'             => [ [ $then( '0', '0' ), $then( '1', '1' ), $then( '1', '1', [ 'birthday_credit' => '500.00' ] ) ], [ '照常', '照常', '照常' ] ],
				'後來打開購物金'     => [ $then( '0', '1' ), '核准單上的內容是照「購物金」是「關」寫的，後台現在是「開」' . $tail ],
				'後來關掉購物金'     => [ $then( '1', '0' ), $new ],
				'金額變了'           => [ $then( '0', '0', [ 'birthday_credit' => '500.00' ] ), '核准單上的內容是照「生日購物金的金額」是「300.00」寫的，後台現在是「500.00」' . $tail ],
				'以前開的單'         => [ [ $then( '0', '0', [], [] ), $then( '1', '1', [], [] ) ], [ $new, '照常' ] ],
				'啟用單記的內容'     => [ array_intersect_key( $go( '0', true )[ YSApprovalPreview::STATE_KEY ]['active'][99001]['values'], $turn ), array_slice( $turn, 1 ) ],
				'開關從來沒有存過'   => [ $c_real || YSCartPromotionRow::credit_off(), true ], // 預設是沒有開。
				'別種優惠不看'       => [ $c_line( $c_credit( '0', static fn() => $c_on( 'credit_rule', [ 'rule_type' => 'birthday', 'fixed_amount' => '100.00', 'valid_from' => null, 'valid_to' => null ] ) ), $also ), $none ],
			]
		);
	}
);

echo "== M 這個網站真的後台 ==\n";
if ( ! $c_real || ! $c_wp || ! class_exists( '\YangSheep\Ecommerce\Admin\YSCouponAdmin' ) ) {
	$c_skipped( '[M1]～[M18] 六種優惠各建一筆、改一次；組合價、每月循環；啟用的核准單；限定期間沒有日期；啟用單開單後被改', '沒有 YS CART' );
} else {
	/**
	 * 一個測試代理：讀表單自動、建立與修改要核准。
	 *
	 * @param string $kind 種類。
	 * @return array{0: callable, 1: callable, 2: callable} [ 叫一支工具, 開單加核准加執行, 收尾（刪掉代理、授權、核准單） ]。
	 */
	$c_site = static function ( string $kind ) use ( $c_has ): array {
		global $wpdb;
		$admin = get_current_user_id();
		$agent = \YangSheep\MCP\Agents\YSAgentRepository::create( [ 'name' => 'ysmcp03-160-' . strtolower( wp_generate_password( 5, false, false ) ), 'user_id' => $admin ], $admin );
		if ( is_wp_error( $agent ) ) {
			throw new \RuntimeException( '建代理失敗：' . $agent->get_error_message() );
		}
		$agent = (int) $agent[0];
		\YangSheep\MCP\Agents\YSGrantRepository::replace( $agent, [ 'ys-mcp/yscart-admin-form-get' => 'auto', 'ys-mcp/yscart-promotion-create' => 'approval', 'ys-mcp/yscart-promotion-update' => 'approval', 'ys-mcp/yscart-promotion-set-active' => 'approval' ], \YangSheep\MCP\Agents\YSGrantRepository::SET_BY_ADMIN );
		$call = static function ( string $tool, array $in ) use ( $agent, $kind ): array {
			\YangSheep\MCP\Auth\YSRequestContext::set( \YangSheep\MCP\Agents\YSAgentRepository::find( $agent ), '127.0.0.1' );
			$res = YSToolCaller::call( 1600, [ 'name' => \YangSheep\MCP\Tools\YSAbilityPolicy::tool_name( 'ys-mcp/' . $tool ), 'arguments' => [ 'kind' => $kind ] + $in ] );
			$r   = (array) ( $res['result'] ?? [] );
			return [ 'ok' => empty( $r['isError'] ) && ! isset( $res['error'] ), 'data' => (array) ( $r['structuredContent'] ?? [] ), 'text' => (string) ( $r['content'][0]['text'] ?? ( $res['error']['message'] ?? '' ) ) ];
		};
		/** 開單、讀核准單上的字、核准、執行。 */
		$go  = static function ( string $tool, array $in, array $need ) use ( $call, $admin, $c_has ): array {
			$r  = $call( $tool, $in );
			$no = (int) ( $r['data']['approval_id'] ?? 0 );
			if ( $no <= 0 ) {
				throw new \RuntimeException( '沒有開核准單：' . mb_substr( $r['text'], 0, 600 ) );
			}
			$see = (array) json_decode( (string) ( \YangSheep\MCP\Approvals\YSApprovalRepository::find( $no )['human_preview'] ?? '' ), true );
			$all = ( $see['summary'] ?? '' ) . "\n" . implode( "\n", array_map( static fn( array $one ): string => $one['label'] . '＝' . str_replace( "\n", '／', $one['value'] ), (array) ( $see['rows'] ?? [] ) ) ) . "\n" . implode( "\n", (array) ( $see['notes'] ?? [] ) );
			if ( getenv( 'YS_CARDS_SHOW' ) ) {
				echo "      〔核准單〕\n      " . str_replace( "\n", "\n      ", $all ) . "\n";
			}
			if ( ! $c_has( $all, $need ) ) {
				throw new \RuntimeException( "核准單少了：" . implode( '｜', array_filter( $need, static fn( string $one ): bool => false === strpos( $all, $one ) ) ) . "\n" . $all );
			}
			\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $no, $admin, 24 );
			$r = $call( $tool, $in + [ '_ys_approval_id' => $no ] );
			if ( ! $r['ok'] ) {
				throw new \RuntimeException( '執行失敗：' . mb_substr( $r['text'], 0, 800 ) );
			}
			return $r['data'];
		};
		$clean = static function () use ( $agent ): void {
			global $wpdb;
			$wpdb->delete( $wpdb->prefix . 'ys_mcp_approvals', [ 'agent_id' => $agent ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( $wpdb->prefix . 'ys_mcp_grants', [ 'agent_id' => $agent ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( $wpdb->prefix . 'ys_mcp_agents', [ 'id' => $agent ] ); // phpcs:ignore WordPress.DB
			\YangSheep\MCP\Auth\YSRequestContext::clear();
		};
		return [ $call, $go, $clean ];
	};
	/**
	 * 啟用的核准單只讀資料表：每一欄的名稱、寫出來的字，都要跟打開後台那一筆編輯表單讀到的一樣；後台有設、核准單沒寫的也算錯（名稱、排序這類不影響折扣的除外）。
	 *
	 * @param callable $call 叫一支工具。
	 * @param string   $kind 種類。
	 * @param int      $id   ID。
	 * @return true|string
	 */
	$c_twin = static function ( callable $call, string $kind, int $id ) {
		$call( 'yscart-admin-form-get', [ 'id' => $id ] );
		$form = (array) ( YSCartFormMemo::recall( YSCartRecordTools::section( $kind, $id ) )['fields'] ?? [] );
		$mine = YSCartPromotionRow::fields( $kind, ...( YSCartPromotionRow::load( $kind, YSCartRecordTools::KINDS[ $kind ]['table'], $id ) ?? [ [], [] ] ) );
		$read = YSCartPromotionUse::reader( [], [], $form, [] );
		$own  = YSCartPromotionUse::reader( [], [], $mine, [] );
		$skip = '/^(title|code|campaign_name|name|description|benefits_note|is_active|priority|sort_order|badge_color|icon_url|schedule_ui_mode|schedule_mode|enable_\w+|display_on(\[\])?|show_\w+|gift_allow_repeat|gift_unselected_policy|customer_limit_statuses\[\]|inactive_policy)$|\[(sort_order|id)\]$/D';
		$once = [ 'trigger', 'level', 'birthday_credit', 'order_credit_percent' ]; // 建立之後後台編輯頁就沒有前兩欄；沒有開購物金的網站沒有後兩欄。
		$bad  = [] === $form || [] === $mine ? [ '讀不到' ] : [];
		foreach ( $form + $mine as $name => $any ) {
			$name = (string) $name;
			$blank = YSCartPromotionUse::is_blank( ( $mine[ $name ] ?? $any )['value'] ?? null );
			if ( null !== YSCartPromotionUse::missing( $kind, $name, $read, $form ) || ( ! isset( $mine[ $name ] ) && ( $blank || 1 === preg_match( $skip, $name ) ) ) || ( ! isset( $form[ $name ] ) && ( $blank || in_array( $name, $once, true ) ) ) ) {
				continue;
			}
			if ( 'max_per_order' === $name && ! isset( $mine[ $name ] ) && 1 === (int) ( $form[ $name ]['value'] ?? 0 ) ) {
				continue; // 還沒做完資料升級的網站，後台寫 1、實際上不限：核准單照實際的（I7）。
			}
			$say = static fn( array $all, callable $now ): string => isset( $all[ $name ] ) ? preg_replace( '/^第 \d+ [^「]+(「.*」)?的/u', '', $all[ $name ]['label'] ) . '＝' . ( YSCartPromotionUse::is_blank( $all[ $name ]['value'] ?? null ) ? '' : YSCartPromotionText::value( $kind, $name, $all[ $name ], $all[ $name ]['value'], $now ) ) : '（沒有）';
			if ( $say( $form, $read ) !== $say( $mine, $own ) ) {
				$bad[] = "{$name}：後台 " . $say( $form, $read ) . '，核准單 ' . $say( $mine, $own );
			}
		}
		return [] === $bad ? true : implode( "\n", $bad );
	};
	/**
	 * 一種優惠從頭做一次：沒讀過先擋 → 讀新增表單 → 開建立的核准單 → 核准 → 建立（停用）→ 讀那一筆 → 用不到的先擋 → 開修改的核准單 → 核准 → 修改 → 讀回 → 不用再讀就能再開單。做完刪掉。
	 *
	 * @param string   $kind   種類。
	 * @param array    $fields 建立時給的欄位。
	 * @param string[] $made   建立的核准單要有的字。
	 * @param array    $unused 修改時用不到、要擋下的欄位。
	 * @param array    $edit   要改的欄位。
	 * @param string[] $card   修改的核准單要有的字。
	 * @param array    $stored 改完那一筆要存成的（資料表欄位 => 值）。
	 * @param string   $child  一列一列的另外存在哪張表、哪一欄（刪除用）。
	 * @param array    $moved  [ 要改的, 核准之後別人改了哪一欄, 改成什麼, 錯誤要有的字 ]：核准單靠的那一欄變了就不能送出。
	 */
	$c_live = static function ( string $kind, array $fields, array $made, array $unused, array $edit, array $card, array $stored, string $child = '', array $moved = [] ) use ( $c_has, $c_site, $c_twin ) {
		global $wpdb;
		$admin = get_current_user_id();
		$table = $wpdb->prefix . YSCartRecordTools::KINDS[ $kind ]['table'];
		try {
			[ $call, $go, $clean ] = $c_site( $kind );
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		$id   = 0;
		$name = (string) reset( $fields );
		try {
			YSCartFormMemo::forget_rows( YSCartRecordTools::section( $kind, 0 ) );
			$first = $call( 'yscart-promotion-create', [ 'fields' => $fields ] );
			if ( 'ys_mcp_yscart_read_first' !== ( $first['data']['code'] ?? '' ) || isset( $first['data']['approval_id'] ) ) {
				return '沒讀過也開了核准單：' . mb_substr( $first['text'], 0, 400 );
			}
			$blank = $call( 'yscart-admin-form-get', [ 'id' => 0 ] );
			if ( ! $blank['ok'] ) {
				return '讀不到新增表單：' . mb_substr( $blank['text'], 0, 400 );
			}
			$new = $go( 'yscart-promotion-create', [ 'fields' => $fields ], $made );
			$id  = (int) ( $new['id'] ?? 0 );
			if ( $id <= 0 || ! empty( $new['record']['is_active'] ) ) {
				return '沒有建成停用的一筆：' . wp_json_encode( $new, 320 );
			}
			$read = $call( 'yscart-admin-form-get', [ 'id' => $id ] );
			$have = array_column( (array) ( $read['data']['fields'] ?? [] ), 'value', 'name' );
			$ask  = static fn( array $changes ): array => [ 'id' => $id, 'changes' => $changes, 'expected' => array_intersect_key( $have, $changes ) ];
			$stop = [] === $unused ? null : $call( 'yscart-promotion-update', $ask( $unused ) );
			if ( null !== $stop && 'ys_mcp_yscart_field_unused' !== ( $stop['data']['code'] ?? '' ) ) {
				return '用不到的欄位沒有擋：' . mb_substr( $stop['text'], 0, 400 );
			}
			if ( [] !== $moved ) {
				[ $few, $col, $to, $need ] = $moved;
				$was  = $wpdb->get_var( $wpdb->prepare( "SELECT {$col} FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
				$r    = $call( 'yscart-promotion-update', $ask( $few ) );
				$no   = (int) ( $r['data']['approval_id'] ?? 0 );
				\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $no, $admin, 24 );
				$wpdb->update( $table, [ $col => $to ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
				$r    = $call( 'yscart-promotion-update', $ask( $few ) + [ '_ys_approval_id' => $no ] );
				$wpdb->update( $table, [ $col => $was ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
				if ( 'ys_mcp_yscart_content_changed' !== ( $r['data']['code'] ?? '' ) || ! $c_has( $r['text'], [ $need ] ) ) {
					return "核准之後 {$col} 被改掉，沒有擋下：" . mb_substr( $r['text'], 0, 400 );
				}
				$call( 'yscart-admin-form-get', [ 'id' => $id ] );
			}
			$done = $go( 'yscart-promotion-update', $ask( $edit ), $card );
			$row  = (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
			$bad  = array_filter( $stored, static fn( $want, string $col ): bool => ! YSCartForm::same_value( $want, $row[ $col ] ?? null ), ARRAY_FILTER_USE_BOTH );
			if ( [] !== $bad || empty( $done['readback']['verified'] ) ) {
				return '存的跟要的不一樣：' . wp_json_encode( [ array_intersect_key( $row, $stored ), $done['readback'] ?? null, $done['warnings'] ?? null ], 320 );
			}
			$title = YSCartRecordTools::KINDS[ $kind ]['title_field'] ?? ( 'credit_rule' === $kind ? 'campaign_name' : YSCartRecordTools::KINDS[ $kind ]['title'] );
			$again = $call( 'yscart-promotion-update', [ 'id' => $id, 'changes' => [ $title => $name . '2' ], 'expected' => [ $title => $name ] ] );
			if ( ! isset( $again['data']['approval_id'] ) ) {
				return '存好之後要再讀一次才能改：' . mb_substr( $again['text'], 0, 400 );
			}
			$twin = $c_twin( $call, $kind, $id );
			return true === $twin ? true : "啟用的核准單跟後台的表單不一樣：\n{$twin}";
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			if ( $id > 0 && 0 === strpos( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ' . YSCartRecordTools::KINDS[ $kind ]['title'] . " FROM {$table} WHERE id = %d", $id ) ), $name ) ) { // phpcs:ignore WordPress.DB
				if ( '' !== $child ) {
					[ $rows, $by ] = explode( '.', $child );
					$wpdb->delete( $wpdb->prefix . $rows, [ $by => $id ] ); // phpcs:ignore WordPress.DB
				}
				$wpdb->delete( $table, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
			}
			$clean();
		}
	};
	/**
	 * 一筆優惠連做好幾步：第一步建立，後面每一步都重讀、開核准單、核准、執行，再看資料表真的存成什麼。做完刪掉。
	 *
	 * @param string $kind  種類。
	 * @param array  $steps 每一步 [ 要給的欄位, 核准單要有的字（給字串＝要先擋下的錯誤代碼）, 資料表要存成的（欄位 => 值；schedule_meta 給 JSON 或 null） ]。
	 * @param array  $full  最後直接在資料表填滿的欄位（這個版本沒有的不填）。
	 * @param string[] $on  啟用的核准單要有的字；空的不開。
	 * @param array  $rows  直接寫進資料表的規則或加價購商品 [ 哪張表, 那一筆的編號欄, 每一列 ]；沒有步驟時整筆都直接寫（加價購：換了資料庫的網站 YS CART 存不了）。
	 */
	$c_walk = static function ( string $kind, array $steps, array $full = [], array $on = [], array $rows = [] ) use ( $c_site, $c_twin, $c_has ) {
		global $wpdb;
		[ $call, $go, $clean ] = $c_site( $kind );
		$table = $wpdb->prefix . YSCartRecordTools::KINDS[ $kind ]['table'];
		$id    = 0;
		try {
			$call( 'yscart-admin-form-get', [ 'id' => 0 ] );
			foreach ( $steps as $n => [ $fields, $need, $stored ] ) {
				if ( 0 === $n ) {
					$id = (int) ( $go( 'yscart-promotion-create', [ 'fields' => $fields ], $need )['id'] ?? 0 );
				} else {
					$have = array_column( (array) ( $call( 'yscart-admin-form-get', [ 'id' => $id ] )['data']['fields'] ?? [] ), 'value', 'name' );
					$ask  = [ 'id' => $id, 'changes' => $fields, 'expected' => array_intersect_key( $have, $fields ) ];
					$stop = is_string( $need ) ? $call( 'yscart-promotion-update', $ask ) : $go( 'yscart-promotion-update', $ask, $need );
					if ( is_string( $need ) && ( $need !== ( $stop['data']['code'] ?? '' ) || isset( $stop['data']['approval_id'] ) ) ) {
						return '第 ' . ( $n + 1 ) . ' 步沒有先擋：' . mb_substr( $stop['text'], 0, 400 );
					}
				}
				$row = (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
				foreach ( $stored as $col => $want ) {
					$got = $row[ $col ] ?? null;
					if ( null === $want || null === $got ? $want !== $got : ! YSCartForm::same_value( $want, $got ) ) {
						return '第 ' . ( $n + 1 ) . " 步 {$col} 存成 " . wp_json_encode( $got, 320 ) . '，要的是 ' . wp_json_encode( $want, 320 );
					}
				}
			}
			if ( [] === $steps ) {
				$wpdb->insert( $table, $full ); // phpcs:ignore WordPress.DB
				$id = (int) $wpdb->insert_id;
			} elseif ( [] !== $full ) {
				$wpdb->update( $table, array_intersect_key( $full, $row ), [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
			}
			foreach ( $rows[2] ?? [] as $n => $one ) {
				$wpdb->insert( $wpdb->prefix . $rows[0], [ $rows[1] => $id, 'sort_order' => $n ] + $one ); // phpcs:ignore WordPress.DB
			}
			$twin = $c_twin( $call, $kind, $id );
			if ( true !== $twin || [] === $on ) {
				return true === $twin ? true : "啟用的核准單跟後台的表單不一樣：\n{$twin}";
			}
			$card = $call( 'yscart-promotion-set-active', [ 'ids' => [ $id ], 'active' => true ] );
			$see  = (array) json_decode( (string) ( \YangSheep\MCP\Approvals\YSApprovalRepository::find( (int) ( $card['data']['approval_id'] ?? 0 ) )['human_preview'] ?? '' ), true );
			$all  = implode( "\n", array_map( static fn( array $one ): string => ltrim( $one['label'], '　' ) . '＝' . str_replace( "\n", '／', $one['value'] ), (array) ( $see['rows'] ?? [] ) ) );
			if ( getenv( 'YS_CARDS_SHOW' ) ) {
				echo "      〔啟用的核准單〕{$see['summary']}\n      " . str_replace( "\n", "\n      ", $all ) . "\n";
			}
			$live = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT is_active FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
			if ( ! $c_has( $all, $on ) || 0 !== $live() ) {
				return '啟用的核准單少了：' . implode( '｜', array_filter( $on, static fn( string $one ): bool => false === strpos( $all, $one ) ) ) . "\n" . $all;
			}
			if ( [] === $steps ) {
				return true; // 整筆直接寫的（加價購）：這個網站的後台可能存不了。
			}
			// 核准之後，後台把這一筆打開、只改標題再存一次（其他欄位後台會自己整理），還是照核准的啟用。
			$no   = (int) ( $card['data']['approval_id'] ?? 0 );
			$name = YSCartRecordTools::KINDS[ $kind ]['title_field'] ?? ( in_array( $kind, [ 'credit_rule', 'credit_campaign' ], true ) ? 'campaign_name' : YSCartRecordTools::KINDS[ $kind ]['title'] );
			$was  = (string) reset( $steps[0][0] );
			\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $no, get_current_user_id(), 24 );
			$go( 'yscart-promotion-update', [ 'id' => $id, 'changes' => [ $name => $was . 'B' ], 'expected' => [ $name => $was ] ], [ $was . 'B' ] );
			$lost = isset( $full['birthday_credit'] ) && null === $wpdb->get_var( $wpdb->prepare( "SELECT birthday_credit FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
			$done = $call( 'yscart-promotion-set-active', [ 'ids' => [ $id ], 'active' => true, '_ys_approval_id' => $no ] );
			if ( $lost ) { // 沒有開購物金的網站，後台存會員等級會把生日購物金清掉：內容真的變了，要擋。
				return 0 === $live() && false !== strpos( $done['text'], '生日購物金的金額 $200 → （沒有設）' ) ? true : '生日購物金被清掉了還是啟用：' . mb_substr( $done['text'], 0, 600 );
			}
			return $done['ok'] && 1 === $live() ? true : '只改標題再存一次就不能啟用了：' . mb_substr( $done['text'], 0, 600 );
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			if ( $id > 0 && [] !== $rows ) {
				$wpdb->delete( $wpdb->prefix . $rows[0], [ $rows[1] => $id ] ); // phpcs:ignore WordPress.DB
			}
			if ( $id > 0 ) {
				$wpdb->delete( $table, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
			}
			$clean();
		}
	};
	$c_goods = (array) $GLOBALS['wpdb']->get_row( "SELECT id, title FROM {$GLOBALS['wpdb']->prefix}ys_ec_products WHERE status = 'publish' ORDER BY id LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB
	$c_tier  = (array) $GLOBALS['wpdb']->get_row( "SELECT id, name FROM {$GLOBALS['wpdb']->prefix}ys_ec_member_tiers WHERE is_active = 1 ORDER BY level, id LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB
	$c_only  = (string) getenv( 'YS_CARDS_ONLY' ); // 只跑其中一種（每一種要開十幾次後台頁）。
	$c_lives = [
		'coupon'          => [ '[M1] 優惠券：核准之後別人改了折扣類型就不送；固定金額改成百分比、加上結束時間，排程模式跟著換', [ 'code' => 'YSMCP160', 'discount_type' => 'fixed', 'discount_value' => '50', 'min_amount' => '1000' ], [ '新增優惠券「YSMCP160」', '折扣值＝$50', '最低消費金額＝$1,000', '折扣類型＝固定金額' ], [ 'claim_code' => 'ABC' ], [ 'discount_type' => 'percent', 'discount_value' => '15', 'valid_to' => '2030-02-15T23:59' ], [ '折扣值＝$50 → 15%', '折扣類型＝固定金額 → 百分比', '結束時間＝（空白） → 2030-02-15 23:59', '排程模式＝永久有效 → 限定期間' ], [ 'discount_type' => 'percent', 'discount_value' => '15', 'valid_to' => '2030-02-15 23:59:00' ], '', [ [ 'discount_value' => '60' ], 'discount_type', 'percent', '「折扣類型」是「固定金額」寫的，後台現在是「百分比」' ] ],
		'discount'        => [ '[M2] 折扣：階梯折扣改一條規則的折扣值與方式', [ 'title' => 'ysmcp160 階梯', 'type' => 'step_discount', 'rules[new1][threshold_amount]' => '500', 'rules[new1][discount_value]' => '30', 'rules[new2][threshold_amount]' => '1000', 'rules[new2][discount_value]' => '50', 'rules[new3][threshold_amount]' => '2000', 'rules[new3][discount_value]' => '120' ], [ '新增折扣活動「ysmcp160 階梯」', '新增一條規則「滿 $1,000」＝門檻金額：$1,000／折扣值：$50／其他欄位用預設值：折扣方式 固定金額', '折扣類型＝階梯折扣' ], [ 'min_amount' => '900' ], [ 'rules[1][discount_method]' => 'percent', 'rules[1][discount_value]' => '10' ], [ '第 2 條規則「滿 $1,000」的折扣值＝$50 → 10%', '第 2 條規則「滿 $1,000」的折扣方式＝固定金額 → 百分比' ], [ 'type' => 'step_discount' ], 'ys_ec_discount_rules.discount_id' ],
		'addon_campaign'  => [] === $c_goods ? [] : [ '[M3] 加價購：改加價購價格與觸發金額', [ 'title' => 'ysmcp160 加價購', 'trigger_type' => 'amount', 'trigger_amount' => '1000', 'addon_items[new1][product_id]' => (string) $c_goods['id'], 'addon_items[new1][addon_price]' => '99' ], [ "新增一個加價購商品「{$c_goods['title']}", "商品：{$c_goods['title']}（#{$c_goods['id']}）", '加價購價格：$99', '觸發金額＝$1,000' ], [ 'trigger_qty' => '3' ], [ 'trigger_amount' => '1500', 'addon_items[0][addon_price]' => '88' ], [ "第 1 個加價購商品「{$c_goods['title']}", '的加價購價格＝$99 → $88', '觸發金額＝$1,000 → $1,500' ], [ 'trigger_amount' => '1500' ], 'ys_ec_addon_items.campaign_id' ],
		'credit_campaign' => [ '[M4] 購物金活動：倍率改成固定加碼（後台那一格本來是鎖住的）', [ 'campaign_name' => 'ysmcp160 加碼', 'campaign_type' => 'multiplier', 'multiplier' => '2' ], [ '新增購物金活動「ysmcp160 加碼」', '倍率＝2 倍', '活動類型＝倍率加碼' ], [ 'bonus_amount' => '50' ], [ 'campaign_type' => 'bonus', 'bonus_amount' => '50' ], [ '→ $50', '活動類型＝倍率加碼 → 固定加碼' ], [ 'campaign_type' => 'bonus', 'bonus_amount' => '50' ] ],
		'credit_rule'     => [ '[M5] 購物金事件規則：改贈送金額', [ 'campaign_name' => 'ysmcp160 生日禮', 'trigger' => 'birthday', 'fixed_amount' => '100' ], [ '新增購物金事件規則「ysmcp160 生日禮」', '贈送金額＝$100', '觸發條件＝生日' ], [ 'start_at' => '', 'end_at' => '2030-01-01T00:00', 'schedule_ui_mode' => 'always' ], [ 'fixed_amount' => '150' ], [ '贈送金額＝$100 → $150' ], [ 'fixed_amount' => '150' ] ],
		'member_tier'     => [] === $c_tier ? [] : [ '[M6] 會員等級：到期後改成降到指定等級（後台那一格本來是鎖住的）', [ 'name' => 'ysmcp160 等級', 'upgrade_amount' => '999999', 'duration_type' => 'period' ], [ '新增會員等級「ysmcp160 等級」', '升級門檻金額＝$999,999', '有效期類型＝' ], [ 'default_discount_percent' => '5' ], [ 'enable_discount' => true, 'default_discount_percent' => '5', 'downgrade_target' => 'specific', 'downgrade_tier_id' => (string) $c_tier['id'] ], [ '全站折扣的百分比＝（空白） → 5%', '到期後降到哪裡＝', "指定降到的等級＝（空白） → {$c_tier['name']}（#{$c_tier['id']}）" ], [ 'downgrade_target' => 'specific', 'downgrade_tier_id' => (string) $c_tier['id'], 'default_discount_percent' => '5' ] ],
	];
	foreach ( $c_lives as $kind => $case ) {
		if ( [] === $case || ( '' !== $c_only && $kind !== $c_only ) ) {
			$c_skipped( "[M] {$kind}", [] === $case ? '這個網站沒有上架的商品或會員等級' : '只跑 ' . $c_only );
			continue;
		}
		$name = (string) array_shift( $case );
		$got  = $c_live( $kind, ...$case );
		// YS CART 的加價購存檔直接用 mysqli 開交易：資料庫換成別的（SQLite）一定存不進去，走到這裡表示建立的核准單已經核對過。
		if ( 'addon_campaign' === $kind && ! ( ( $GLOBALS['wpdb']->dbh ?? null ) instanceof \mysqli ) && false !== strpos( (string) $got, '已全部回復' ) ) {
			$c_skipped( $name, '這個網站的資料庫不是 mysqli，YS CART 存不了加價購；建立的核准單核對過了，存檔與修改要在真的網站驗' );
			continue;
		}
		$c_try( $name, static fn() => $got );
	}
	if ( '' === $c_only || 'discount' === $c_only ) {
		$c_loops = '{"mode":"monthly","day_from":%d,"day_to":%d}';
		$c_try(
			'[M7] 組合價：建立時存成整組 $999；只換成滿額折、數字沒改，核准單寫組合售價 $999 → $999，資料表跟著換；再換成任選組合價',
			static fn() => $c_walk(
				'discount',
				[
					[ [ 'title' => 'ysmcp160 三件組', 'type' => 'bundle', 'min_qty' => '3', 'discount_value' => '999' ], [ '折扣值＝組合售價 $999', '折扣值 組合售價 $999' ], [ 'type' => 'bundle', 'discount_value' => '999', 'min_qty' => '3' ] ],
					[ [ 'type' => 'order_amount', 'min_amount' => '3000' ], [ '折扣值＝組合售價 $999 → $999', ' → $3,000' ], [ 'type' => 'order_amount', 'discount_method' => 'fixed', 'discount_value' => '999', 'min_amount' => '3000' ] ],
					[ [ 'type' => 'set', 'set_target_qty' => '3', 'discount_value' => '888' ], [ '折扣值＝$999 → 組合售價 $888' ], [ 'type' => 'set', 'discount_value' => '888', 'set_target_qty' => '3' ] ],
				]
			)
		);
		$c_try(
			'[M8] 每月循環：建立、只改結束日、改日子、改永久、只給 schedule_mode，每一步資料表都跟核准單寫的一樣',
			static fn() => $c_walk(
				'discount',
				[
					[ [ 'title' => 'ysmcp160 每月', 'type' => 'simple', 'discount_value' => '50', 'schedule_ui_mode' => 'recurring' ], [ '排程模式＝每月循環', '每月起始日：1 號', '每月結束日：5 號' ], [ 'schedule_meta' => sprintf( $c_loops, 1, 5 ), 'end_at' => null ] ],
					[ [ 'schedule_ui_mode' => 'scheduled' ], 'ys_mcp_yscart_missing_value', [ 'schedule_meta' => sprintf( $c_loops, 1, 5 ) ] ],
					[ [ 'end_at' => '2030-06-30T23:59' ], [ '結束時間＝（空白） → 2030-06-30 23:59', '後台編輯頁看不到起訖日；到了結束日（2030-06-30 23:59）活動就會停止' ], [ 'schedule_meta' => sprintf( $c_loops, 1, 5 ), 'end_at' => '2030-06-30 23:59:00' ] ],
					[ [ 'schedule_day_from' => '10', 'schedule_day_to' => '15' ], [ '每月起始日＝1 號 → 10 號', '每月結束日＝5 號 → 15 號' ], [ 'schedule_meta' => sprintf( $c_loops, 10, 15 ), 'end_at' => '2030-06-30 23:59:00' ] ],
					[ [ 'schedule_ui_mode' => 'always' ], [ '排程模式＝每月循環 → 永久有效', '結束時間：2030-06-30 23:59', '每月起始日：10 號' ], [ 'schedule_meta' => null, 'start_at' => null, 'end_at' => null ] ],
					[ [ 'schedule_mode' => 'monthly' ], [ '排程模式＝永久有效 → 每月循環', '每月起始日：1 號' ], [ 'schedule_meta' => sprintf( $c_loops, 1, 5 ) ] ],
					[ [ 'schedule_ui_mode' => 'scheduled', 'end_at' => '2030-07-31T23:59' ], [ '排程模式＝每月循環 → 限定期間' ], [ 'schedule_meta' => null, 'end_at' => '2030-07-31 23:59:00' ] ],
					[ [ 'end_at' => '' ], [ '排程模式＝限定期間 → 永久有效', '結束時間＝2030-07-31 23:59 → （空白）' ], [ 'schedule_meta' => null, 'start_at' => null, 'end_at' => null ] ],
				]
			)
		);
	}
	// 啟用的核准單只讀資料表：每一種都把欄位填滿，跟打開後台編輯表單讀到的逐欄比，再真的開一張（不核准）。
	$c_ids   = static fn( $id ): string => (string) wp_json_encode( [ (int) $id ] );
	$c_who   = [] === $c_tier ? [] : [ 'tier_ids' => $c_ids( $c_tier['id'] ), 'member_tier_ids' => $c_ids( $c_tier['id'] ) ];
	$c_named = [] === $c_tier ? [] : [ "限定會員等級：{$c_tier['name']}（#{$c_tier['id']}）" ];
	$c_what  = [] === $c_goods ? [] : [ 'product_ids' => $c_ids( $c_goods['id'] ), 'apply_product_ids' => $c_ids( $c_goods['id'] ), 'applicable_products' => $c_ids( $c_goods['id'] ) ];
	$c_sold  = [] === $c_goods ? [] : [ "指定商品：{$c_goods['title']}（#{$c_goods['id']}）" ];
	$c_fulls = [
		'優惠券'       => [ 'coupon', [ [ [ 'code' => 'YSMCP160B', 'type' => 'multi', 'discount_type' => 'percent', 'discount_value' => '15', 'min_amount' => '1000', 'max_discount' => '300' ], [], [] ] ], $c_who + $c_what + [ 'max_uses' => 50, 'max_uses_per_user' => 2, 'used_count' => 3, 'first_purchase_only' => 1, 'claim_method' => 'link', 'max_claims' => 100, 'valid_from' => '2030-01-01 00:00:00' ], array_merge( $c_named, $c_sold, [ '折扣值＝15%', '生效時間＝2030-01-01 00:00 才開始／沒有結束時間', '僅限初次消費', '折扣上限：$300／總使用次數上限：50（已經用了 3 次）／每人使用次數：2', '連結領取／最大領取數：100' ] ) ],
		'組合價'       => [ 'discount', [ [ [ 'title' => 'ysmcp160 填滿', 'type' => 'bundle', 'min_qty' => '3', 'discount_value' => '1999' ], [], [] ] ], $c_who + $c_what + [ 'apply_scope' => 'products', 'max_uses' => 100, 'max_per_order' => 2, 'first_purchase_only' => 1, 'birthday_months' => '[1,12]', 'schedule_meta' => '{"mode":"monthly","day_from":28,"day_to":3}', 'start_at' => '2030-01-01 00:00:00', 'end_at' => '2030-12-31 23:59:00', 'day_of_week' => '[1,3]', 'time_from' => '22:00:00', 'time_to' => '02:00:00' ], array_merge( $c_named, $c_sold, [ '折扣值＝組合售價 $1,999', '生效時間＝2030-01-01 00:00 才開始／每月 28 號到下個月 3 號／每週一、週三／每天 22:00 到隔天 02:00／2030-12-31 23:59 結束', '每筆訂單最多套用：2／活動總使用上限：100', '生日月份限定：1 月、12 月' ] ) ],
		'每件折'       => [ 'discount', [ [ [ 'title' => 'ysmcp160 每件', 'type' => 'simple', 'discount_value' => '50', 'max_discount' => '150' ], [], [] ] ], [ 'max_per_order' => 1 ], [ '套用方式＝每件折', '折扣值＝$50', '折扣上限：$150', '生效時間＝核准後馬上生效／沒有結束時間', '對誰＝所有顧客', '適用範圍＝全部商品' ] ],
		'第 N 件'      => [ 'discount', [ [ [ 'title' => 'ysmcp160 第二件', 'type' => 'nth_item' ], [], [] ] ], [ 'nth_tiers' => '[{"nth":1,"method":"none","value":0},{"nth":2,"method":"fixed_price","value":99}]' ], [ '第 2 階「第 2 件」＝第幾件：2／折扣方式：固定售價／數值：售價 $99' ] ],
		'購物金活動'   => [ 'credit_campaign', [ [ [ 'campaign_name' => 'ysmcp160 填滿', 'campaign_type' => 'multiplier', 'multiplier' => '2' ], [], [] ] ], $c_who + $c_what + [ 'min_order_amount' => 500, 'end_at' => '2030-12-31 23:59:00' ], array_merge( $c_named, $c_sold, [ '倍率＝2 倍', '最低消費（$）：$500', '2030-12-31 23:59 結束' ] ) ],
		'購物金規則'   => [ 'credit_rule', [ [ [ 'campaign_name' => 'ysmcp160 首購禮', 'trigger' => 'first_purchase', 'fixed_amount' => '100' ], [], [] ] ], $c_who + [ 'min_order_amount' => 800, 'expire_days' => 30, 'valid_from' => '2030-01-01 00:00:00' ], array_merge( $c_named, [ '觸發條件＝第一次購物', '贈送金額＝$100', '入帳後有效天數＝30 天', '最低消費：$800', '2030-01-01 00:00 才開始' ] ) ],
		'會員等級'     => [ 'member_tier', [ [ [ 'name' => 'ysmcp160 填滿', 'upgrade_amount' => '5000' ], [], [] ] ], [ 'upgrade_type' => 'period_total', 'upgrade_period_type' => 'months', 'upgrade_period_months' => 12, 'duration_type' => 'period', 'duration_months' => 1, 'duration_unit' => 'years', 'renew_enabled' => 1, 'renew_type' => 'amount', 'renew_amount' => 3000, 'birthday_credit' => 200 ], [ '1' === \YangSheep\Ecommerce\YSEcommerce::get_instance()->get_setting( 'credit_enabled', '0' ) ? '生日購物金的金額＝$200' : '存檔時 YS CART 會一起改＝生日購物金的金額 $200 → 沒有', '回溯期間：12 個月', '有效時間：1 年', '續約消費門檻：$3,000' ] ],
	];
	if ( [] !== $c_goods ) {
		$c_base = static fn( string $title ): array => [ [ [ 'title' => "ysmcp160 {$title}", 'type' => 'simple', 'discount_value' => '50' ], [], [] ] ];
		$c_fulls += [
			'紅配綠'     => [ 'discount', $c_base( '紅配綠' ), [ 'type' => 'cross_category', 'discount_value' => '888', 'cross_groups' => (string) wp_json_encode( [ [ 'min_qty' => 2, 'category_ids' => [], 'product_ids' => [ (int) $c_goods['id'] ] ], [ 'min_qty' => 1, 'category_ids' => [], 'product_ids' => [ (int) $c_goods['id'] ] ] ] ) ], [ '折扣值＝組合售價 $888', "第 1 組「{$c_goods['title']}」＝最少件數：2／商品條件：{$c_goods['title']}（#{$c_goods['id']}）", "第 2 組「{$c_goods['title']}」" ] ],
			'買 X 送 Y'  => [ 'discount', $c_base( '買三送一' ), [ 'type' => 'buy_x_get_y' ], [ '第 1 階「買 3 送 1」＝買幾件：3／送幾件：1' ], [ 'ys_ec_discount_rules', 'discount_id', [ [ 'threshold_qty' => 3, 'gift_qty' => 1, 'discount_method' => 'fixed', 'discount_value' => 0 ] ] ] ],
			'以前的買送' => [ 'discount', $c_base( '買二送一' ), [ 'type' => 'buy_x_get_y', 'buy_qty' => 2, 'free_qty' => 1 ], [ '第 1 階「買 2 送 1」＝買幾件：2／送幾件：1' ] ],
			'滿額贈'     => [ 'discount', $c_base( '滿額贈' ), [ 'type' => 'gift', 'gift_mode' => 'tiered', 'max_per_order' => 1 ], [ '贈送方式＝階梯贈品', '上限＝每筆訂單最多套用：1', "第 1 條規則「滿 $1,500」＝門檻金額：$1,500／贈品：{$c_goods['title']}（#{$c_goods['id']}）／贈品數量：1" ], [ 'ys_ec_discount_rules', 'discount_id', [ [ 'threshold_amount' => 1500, 'gift_product_id' => (int) $c_goods['id'], 'gift_qty' => 1, 'discount_method' => 'fixed', 'discount_value' => 0 ] ] ] ],
			'加價購'     => [ 'addon_campaign', [], [ 'title' => 'ysmcp160 加價購', 'trigger_type' => 'amount', 'trigger_amount' => 1000, 'max_per_order' => 2, 'is_active' => 0, 'end_at' => '2030-12-31 23:59:00' ], [ '觸發條件＝滿額觸發／觸發金額：$1,000', "第 1 個加價購商品「{$c_goods['title']}」＝商品：{$c_goods['title']}（#{$c_goods['id']}）／加價購價格：$99／最大數量：1", '每張訂單上限＝2', '2030-12-31 23:59 結束' ], [ 'ys_ec_addon_items', 'campaign_id', [ [ 'product_id' => (int) $c_goods['id'], 'addon_price' => 99, 'max_qty' => 1, 'is_active' => 1 ] ] ] ],
		];
	}
	foreach ( $c_fulls as $what => $case ) {
		$kind = array_shift( $case );
		if ( '' === $c_only || $kind === $c_only ) {
			$c_try( "[M9] 啟用的核准單，{$what}：每一欄的名稱與寫法跟打開後台編輯表單讀到的一樣；什麼時候開始、對誰、上限都在；只開單不會啟用", static fn() => $c_walk( $kind, ...$case ) );
		}
	}
	$c_dates = [
		'coupon'          => [ [ 'code' => 'YSMCP160D', 'discount_type' => 'fixed', 'discount_value' => '50' ], 'valid_to', 'valid_from', 'valid_to' ],
		'discount'        => [ [ 'title' => 'ysmcp160 沒有日期', 'type' => 'simple', 'discount_value' => '50' ], 'end_at', 'start_at', 'end_at' ],
		'credit_campaign' => [ [ 'campaign_name' => 'ysmcp160 沒有日期', 'campaign_type' => 'bonus', 'bonus_amount' => '50' ], 'end_at', 'start_at', 'end_at' ],
		'credit_rule'     => [ [ 'campaign_name' => 'ysmcp160 沒有日期', 'trigger' => 'birthday', 'fixed_amount' => '100' ], 'end_at', 'valid_from', 'valid_to' ],
	];
	foreach ( $c_dates as $kind => [ $fields, $end, $from, $to ] ) {
		if ( '' !== $c_only && $kind !== $c_only ) {
			continue;
		}
		$c_try(
			"[M10] {$kind}：限定期間沒有日期，建立、修改都不開核准單；只把日期清掉的寫「限定期間 → 永久有效」，資料表兩個日期都空了",
			static function () use ( $c_site, $c_walk, $kind, $fields, $end, $from, $to ) {
				[ $call, , $clean ] = $c_site( $kind );
				$call( 'yscart-admin-form-get', [ 'id' => 0 ] );
				$stop = [ $call( 'yscart-promotion-create', [ 'fields' => $fields + [ 'schedule_ui_mode' => 'scheduled' ] ] ) ];
				if ( 'credit_campaign' === $kind ) {
					$stop[] = $call( 'yscart-promotion-create', [ 'fields' => [ 'campaign_name' => 'ysmcp160 沒有金額', 'campaign_type' => 'bonus' ] ] );
				}
				$clean();
				foreach ( $stop as $one ) {
					if ( 'ys_mcp_yscart_missing_value' !== ( $one['data']['code'] ?? '' ) || isset( $one['data']['approval_id'] ) ) {
						return '沒有先擋：' . mb_substr( $one['text'], 0, 400 );
					}
				}
				$kept = [ $from => null, $to => '2030-06-30 23:59:00' ];
				return $c_walk(
					$kind,
					array_merge(
						[
							[ $fields + [ $end => '2030-06-30T23:59' ], [ '排程模式＝限定期間', '結束時間＝2030-06-30 23:59' ], $kept ],
							[ [ 'schedule_ui_mode' => 'scheduled', $end => '' ], 'ys_mcp_yscart_missing_value', $kept ],
						],
						'credit_campaign' === $kind ? [ [ [ 'campaign_type' => 'multiplier' ], 'ys_mcp_yscart_missing_value', [ 'campaign_type' => 'bonus' ] ] ] : [],
						'credit_rule' === $kind ? [ [ [ 'expire_days' => '' ], 'ys_mcp_yscart_bad_number', [ 'expire_days' => '365' ] ] ] : [],
						[ [ [ $end => '' ], [ '排程模式＝限定期間 → 永久有效', '結束時間＝2030-06-30 23:59 → （空白）' ], [ $from => null, $to => null ] ] ]
					)
				);
			}
		);
	}
	foreach ( $c_dates + [ 'addon_campaign' => [ [ 'title' => 'ysmcp160 日期', 'trigger_type' => 'always' ], 'end_at', '', '' ] ] as $kind => [ $fields, $end, $from, $to ] ) {
		if ( '' !== $c_only && $kind !== $c_only ) {
			continue;
		}
		$c_try(
			"[M13] {$kind}：起訖日期看不懂、結束比開始早，要核准的不開單、不用核准的直接建立也擋、沒有多一筆；後台收的寫法建得成、日期存得對",
			static function () use ( $c_site, $kind, $fields, $end, $from, $to ) {
				global $wpdb;
				[ $call, , $clean ] = $c_site( $kind );
				$table = $wpdb->prefix . YSCartRecordTools::KINDS[ $kind ]['table'];
				$start = 'end_at' === $end ? 'start_at' : 'valid_from';
				$count = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB
				$had   = $count();
				$bad   = [];
				$ids   = [];
				try {
					$call( 'yscart-admin-form-get', [ 'id' => 0 ] );
					foreach ( [ [ $end => '明年二月' ], [ $end => '2027/2/31' ], [ $end => '2030-06-30' ], [ $start => '2030-02-30T00:00' ], [ $start => '2030-06-30T00:00', $end => '2030-06-01T00:00' ] ] as $n => $dates ) {
						$r = $call( 'yscart-promotion-create', [ 'fields' => $fields + $dates ] );
						if ( 'ys_mcp_yscart_bad_date' !== ( $r['data']['code'] ?? '' ) || isset( $r['data']['approval_id'] ) ) {
							$bad[] = "要核准的第 {$n} 種：" . mb_substr( $r['text'], 0, 300 );
						}
						$r = YSCartRecordTools::create( [ 'kind' => $kind, 'fields' => $fields + $dates ] );
						if ( ! is_wp_error( $r ) || 'ys_mcp_yscart_bad_date' !== $r->get_error_code() ) {
							$bad[] = "直接建立的第 {$n} 種：" . mb_substr( is_wp_error( $r ) ? $r->get_error_message() : (string) wp_json_encode( $r, 320 ), 0, 300 );
						}
					}
					if ( $had !== $count() ) {
						$bad[] = '多了 ' . ( $count() - $had ) . ' 筆';
					}
					$good = [ [ '2030-01-01 08:30', '2030-06-30T23:59:30', '2030-01-01 08:30:00', '2030-06-30 23:59:30' ], [ '2030-01-01T00:00', '2030-06-30 23:59:00', '2030-01-01 00:00:00', '2030-06-30 23:59:00' ] ];
					foreach ( '' === $to ? [] : $good as [ $a, $b, $x, $y ] ) {
						$code  = 'coupon' === $kind ? [ 'code' => 'YSMCP160E' . count( $ids ) ] : [];
						$r     = YSCartRecordTools::create( [ 'kind' => $kind, 'fields' => $code + $fields + [ $start => $a, $end => $b ] ] );
						$ids[] = $id = is_wp_error( $r ) ? 0 : (int) $r['id'];
						$row   = (array) $wpdb->get_row( $wpdb->prepare( "SELECT {$from} AS a, {$to} AS b FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
						if ( [ $x, $y ] !== [ $row['a'] ?? '', $row['b'] ?? '' ] ) {
							$bad[] = "{$a}～{$b} 存成 " . wp_json_encode( $row, 320 ) . ( is_wp_error( $r ) ? $r->get_error_message() : '' );
						}
					}
				} finally {
					foreach ( $ids as $id ) {
						$wpdb->delete( $table, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
					}
					$clean();
				}
				return [] === $bad ? true : implode( "\n", $bad );
			}
		);
	}
	$c_after = '1' === (string) $GLOBALS['wpdb']->get_var( "SELECT setting_value FROM {$GLOBALS['wpdb']->prefix}ys_ec_settings WHERE setting_key = 'coupon_claim_expiry_schema_ready_302'" ); // phpcs:ignore WordPress.DB -- 資料庫升級完，後台才有「領取後 N 天」。
	$c_until = static fn( string $until ): array => [ 'schedule_ui_mode' => 'relative_days', 'valid_days' => '30', 'valid_until' => $until ];
	$c_days  = [
		'coupon'      => [
			[ 'code' => 'YSMCP170', 'discount_type' => 'fixed', 'discount_value' => '50', 'claim_method' => 'link' ],
			[ [ 'claim_end' => '明年二月' ], [ 'claim_start' => '2030-06-30' ], [ 'claim_end' => '2030-06-30 23:59' ], [ 'claim_start' => '2030-06-30T00:00', 'claim_end' => '2030-06-01T00:00' ], ...( $c_after ? [ $c_until( '明年底' ) ] : [] ) ],
			[ [ [ 'claim_start' => '2030-01-01T08:30', 'claim_end' => '2030-06-30 23:59:00' ], [ 'claim_start' => '2030-01-01 08:30:00', 'claim_end' => '2030-06-30 23:59:00' ] ], ...( $c_after ? [ [ $c_until( '2030-12-31 23:59' ), [ 'valid_days' => '30', 'valid_to' => '2030-12-31 23:59:00' ] ] ] : [] ) ],
			[ [ 'claim_start' => '0000-00-00 00:00:00' ], 'claim_start', [ 'min_amount' => '100' ] ],
		],
		'member_tier' => [
			[ 'name' => 'ysmcp170 日期', 'upgrade_amount' => '999999', 'upgrade_type' => 'period_total', 'upgrade_period_type' => 'fixed_dates', 'upgrade_period_start' => '2030-01-01', 'upgrade_period_end' => '2030-12-31', 'duration_type' => 'fixed_date', 'duration_fixed_date' => '2031-12-31' ],
			[ [ 'upgrade_period_start' => '2030/1/1' ], [ 'upgrade_period_end' => '2030-02-30' ], [ 'upgrade_period_end' => '2029-12-31' ], [ 'duration_fixed_date' => '明年底' ], [ 'duration_fixed_date' => '2031-12-31T23:59' ] ],
			[ [ [], [ 'upgrade_period_start' => '2030-01-01', 'upgrade_period_end' => '2030-12-31', 'duration_fixed_date' => '2031-12-31' ] ] ],
			[ [ 'duration_fixed_date' => '0000-00-00' ], 'duration_fixed_date', [ 'name' => 'ysmcp170 換名稱' ] ],
		],
	];
	foreach ( $c_days as $kind => [ $fields, $wrong, $good, [ $odd, $same, $also ] ] ) {
		if ( '' !== $c_only && $kind !== $c_only ) {
			continue;
		}
		$c_try(
			"[M14] {$kind}：" . ( 'coupon' === $kind ? '領取期間與最晚到期' : '起迄日期與到期日' ) . '看不懂、多寫或少寫幾點、結束比開始早，要核准的不開單、直接建立也擋；後台收的寫法存得對；資料表是 0000-00-00 的，讀到什麼原樣送回不會被日期擋下',
			static function () use ( $c_site, $kind, $fields, $wrong, $good, $odd, $same, $also ) {
				global $wpdb;
				[ $call, , $clean ] = $c_site( $kind );
				$table = $wpdb->prefix . YSCartRecordTools::KINDS[ $kind ]['table'];
				$count = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB
				$had   = $count();
				$bad   = [];
				$ids   = [];
				try {
					$call( 'yscart-admin-form-get', [ 'id' => 0 ] );
					foreach ( $wrong as $n => $dates ) {
						$r = $call( 'yscart-promotion-create', [ 'fields' => $dates + $fields ] );
						if ( 'ys_mcp_yscart_bad_date' !== ( $r['data']['code'] ?? '' ) || isset( $r['data']['approval_id'] ) ) {
							$bad[] = "要核准的第 {$n} 種：" . mb_substr( $r['text'], 0, 300 );
						}
						$r = YSCartRecordTools::create( [ 'kind' => $kind, 'fields' => $dates + $fields ] );
						if ( ! is_wp_error( $r ) || 'ys_mcp_yscart_bad_date' !== $r->get_error_code() ) {
							$bad[] = "直接建立的第 {$n} 種：" . mb_substr( is_wp_error( $r ) ? $r->get_error_message() : (string) wp_json_encode( $r, 320 ), 0, 300 );
						}
					}
					if ( $had !== $count() ) {
						$bad[] = '多了 ' . ( $count() - $had ) . ' 筆';
					}
					foreach ( $good as $n => [ $dates, $want ] ) {
						$r     = YSCartRecordTools::create( [ 'kind' => $kind, 'fields' => $dates + ( 'coupon' === $kind ? [ 'code' => "YSMCP170{$n}" ] : [] ) + $fields ] );
						$ids[] = $id = is_wp_error( $r ) ? 0 : (int) $r['id'];
						$row   = (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
						$have  = array_map( 'strval', array_merge( $want, array_intersect_key( $row, $want ) ) );
						if ( [] === $row || $want !== $have ) {
							$bad[] = '要存成 ' . wp_json_encode( $want, 320 ) . '，存成 ' . wp_json_encode( [] === $row ? $row : $have, 320 ) . ( is_wp_error( $r ) ? $r->get_error_message() : '' );
						}
					}
					$wpdb->update( $table, $odd, [ 'id' => $ids[0] ] ); // phpcs:ignore WordPress.DB
					$was = array_intersect_key( array_column( (array) ( $call( 'yscart-admin-form-get', [ 'id' => $ids[0] ] )['data']['fields'] ?? [] ), 'value', 'name' ), $also + [ $same => 1 ] );
					$r   = $call( 'yscart-promotion-update', [ 'id' => $ids[0], 'changes' => $also + [ $same => $was[ $same ] ?? '（沒有讀到）' ], 'expected' => $was ] );
					if ( 'ys_mcp_yscart_bad_date' === ( $r['data']['code'] ?? '' ) || (int) ( $r['data']['approval_id'] ?? 0 ) <= 0 || 0 !== strpos( (string) ( $was[ $same ] ?? '' ), '0000-00-00' ) ) {
						$bad[] = '原樣送回：讀到 ' . wp_json_encode( $was, 320 ) . '，回覆 ' . mb_substr( $r['text'], 0, 300 );
					}
				} finally {
					foreach ( $ids as $id ) {
						$wpdb->delete( $table, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
					}
					$clean();
				}
				return [] === $bad ? true : implode( "\n", $bad );
			}
		);
	}
	if ( ( '' === $c_only || 'discount' === $c_only ) && [] !== $c_goods ) {
		$c_try(
			'[M15] 啟用之後 YS CART 真的算一次購物車：核准單說不會生效的都沒有折，說馬上生效的都有折；結束時間 0000-00-00、手動套用的，開單核准後後台重存一次就不啟用',
			static function () use ( $c_site, $c_goods ) {
				global $wpdb;
				[ $call, , $clean ] = $c_site( 'discount' );
				$main  = $wpdb->prefix . 'ys_ec_discounts';
				$goods = (int) $c_goods['id'];
				$zero  = '0000-00-00 00:00:00';
				$group = (string) wp_json_encode( array_fill( 0, 2, [ 'min_qty' => 1, 'category_ids' => [], 'product_ids' => [ $goods ] ] ) );
				$cart  = [ [ 'product_id' => $goods, 'variant_id' => null, 'category_ids' => [], 'title' => 'x', 'quantity' => 4, 'unit_price' => 500, 'subtotal' => 2000 ] ];
				$cases = [
					'一般'               => [ [], true ],
					'開始 0000'          => [ [ 'start_at' => $zero ], true ],
					'結束 0000'          => [ [ 'end_at' => $zero ], false ],
					'已經結束'           => [ [ 'end_at' => '2020-01-01 00:00:00' ], false ],
					'手動套用'           => [ [ 'auto_apply' => 0 ], false ],
					'指定商品'           => [ [ 'apply_scope' => 'products', 'apply_product_ids' => "[{$goods}]" ], true ],
					'指定商品沒選'       => [ [ 'apply_scope' => 'products' ], false ],
					'指定分類選了商品'   => [ [ 'apply_scope' => 'categories', 'apply_product_ids' => "[{$goods}]" ], false ],
					'商品與分類沒選'     => [ [ 'apply_scope' => 'mixed' ], false ],
					'滿額折、範圍沒選'   => [ [ 'type' => 'order_amount', 'min_amount' => 100, 'apply_scope' => 'products' ], false ],
					'紅配綠、範圍沒選'   => [ [ 'type' => 'cross_category', 'discount_value' => 600, 'cross_groups' => $group, 'apply_scope' => 'products' ], true ],
				];
				$bad   = [];
				$id    = 0;
				$now   = current_time( 'mysql' );
				$make  = static function ( array $row ) use ( $wpdb, $main, $now ): int {
					$wpdb->insert( $main, $row + [ 'title' => 'ysmcp170 真的算', 'type' => 'simple', 'discount_method' => 'fixed', 'discount_value' => 50, 'apply_scope' => 'all', 'auto_apply' => 1, 'priority' => 1, 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now ] ); // phpcs:ignore WordPress.DB
					return (int) $wpdb->insert_id;
				};
				try {
					foreach ( $cases as $name => [ $row, $want ] ) {
						$id   = $make( $row );
						$full = YSCartPromotionRow::load( 'discount', 'ys_ec_discounts', $id );
						$says = YSCartPromotionActive::NEVER !== YSCartPromotionActive::lines( 'discount', $full[0], true, $full[1], $now )['starts'];
						$wpdb->update( $main, [ 'is_active' => 1 ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
						\YangSheep\Ecommerce\Handlers\YSDiscountEngine::reset_cache();
						$got  = ( new \YangSheep\Ecommerce\Handlers\YSDiscountEngine() )->calculate( $cart );
						$is   = false !== strpos( (string) wp_json_encode( $got['breakdown'], 320 ), 'ysmcp170 真的算' );
						$wpdb->delete( $main, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
						if ( $want !== $is || $want !== $says ) {
							$bad[] = "{$name}：YS CART " . ( $is ? '有折' : '沒有折' ) . '，核准單說' . ( $says ? '會' : '不會' ) . '生效，明細 ' . mb_substr( (string) wp_json_encode( $got, 320 ), 0, 300 );
						}
					}
					$id = $make( [ 'end_at' => $zero, 'auto_apply' => 0 ] );
					$in = [ 'ids' => [ $id ], 'active' => true ];
					$no = (int) ( $call( 'yscart-promotion-set-active', $in )['data']['approval_id'] ?? 0 );
					\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $no, get_current_user_id(), 24 );
					$call( 'yscart-admin-form-get', [ 'id' => $id ] );
					$ask  = [ 'id' => $id, 'changes' => [ 'title' => 'ysmcp170 換標題' ], 'expected' => [ 'title' => 'ysmcp170 真的算' ] ];
					$save = (int) ( $call( 'yscart-promotion-update', $ask )['data']['approval_id'] ?? 0 );
					\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $save, get_current_user_id(), 24 );
					$call( 'yscart-promotion-update', $ask + [ '_ys_approval_id' => $save ] );
					$r    = $call( 'yscart-promotion-set-active', $in + [ '_ys_approval_id' => $no ] );
					$row  = (array) $wpdb->get_row( $wpdb->prepare( "SELECT title, end_at, auto_apply, is_active FROM {$main} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
					if ( [ 'ysmcp170 換標題', null, '1', '0' ] !== array_map( static fn( $x ) => null === $x ? null : (string) $x, array_values( $row ) ) || false === strpos( $r['text'], '手動套用 開 → 關；結束時間 0000-00-00，YS CART 當成已經過期 → （沒有設）' ) ) {
						$bad[] = '後台重存：' . wp_json_encode( $row, 320 ) . '，回覆 ' . mb_substr( $r['text'], 0, 400 );
					}
				} finally {
					$wpdb->delete( $main, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
					\YangSheep\Ecommerce\Handlers\YSDiscountEngine::reset_cache();
					$clean();
				}
				return [] === $bad ? true : implode( "\n", $bad );
			}
		);
	}
	foreach ( [ 'discount' => 'title', 'coupon' => 'code', 'credit_campaign' => 'campaign_name', 'credit_rule' => 'rule_name' ] as $c_kind => $c_title ) {
		if ( '' !== $c_only && $c_only !== $c_kind ) {
			continue;
		}
		$c_try(
			"[M16] {$c_kind} 手動套用、結束時間 0000-00-00 的，修改一次：核准單寫會一起改的，跟存檔後的資料表一樣，存檔後真的會生效；開單後後台先重存過、或先啟用了就不送；同一次給結束時間照給的存；購物金的啟用、停用單也寫一起改的",
			static function () use ( $c_kind, $c_title, $c_site, $c_after ) {
				global $wpdb;
				[ $call, $go, $clean ] = $c_site( $c_kind );
				$main = $wpdb->prefix . YSCartRecordTools::KINDS[ $c_kind ]['table'];
				$zero = '0000-00-00'; // 不寫幾點：離線站的 YS CART 升級沒有做完，每次開後台都重跑，會先把 0000-00-00 00:00:00 清掉，就量不到是不是存檔改的。MySQL 存進去是同一個值。
				$is   = static fn( $value ) => YSCartPromotionRow::is_zero( $value ) ? $zero : $value;
				$ends = in_array( $c_kind, [ 'coupon', 'credit_rule' ], true ) ? 'valid_to' : 'end_at';
				$form = 'credit_rule' === $c_kind ? 'end_at' : $ends;
				$own  = [
					'discount'        => [ 'type' => 'simple', 'discount_method' => 'fixed', 'discount_value' => 50, 'apply_scope' => 'all', 'priority' => 1 ],
					'coupon'          => [ 'type' => 'multi', 'discount_type' => 'fixed', 'discount_value' => 50 ],
					'credit_campaign' => [ 'campaign_type' => 'multiplier', 'multiplier' => 2 ],
					'credit_rule'     => [ 'rule_type' => 'register', 'fixed_amount' => 100, 'expire_days' => 30 ],
				][ $c_kind ];
				$edit = 'coupon' === $c_kind ? 'description' : ( 'discount' === $c_kind ? 'title' : 'campaign_name' );
				$now  = current_time( 'mysql' );
				$ids  = [];
				$bad  = [];
				$make = static function ( array $row ) use ( $wpdb, $main, $own, $c_title, $now, &$ids ): int {
					$wpdb->insert( $main, $row + $own + [ $c_title => 'YSMCP170S' . count( $ids ), 'is_active' => 0, 'created_at' => $now ] ); // phpcs:ignore WordPress.DB
					$ids[] = (int) $wpdb->insert_id;
					return (int) $wpdb->insert_id;
				};
				$get  = static fn( int $id ): array => (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$main} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
				$ask  = static function ( int $id, array $changes ) use ( $call ): array {
					$read = $call( 'yscart-admin-form-get', [ 'id' => $id ] );
					$have = array_column( (array) ( $read['data']['fields'] ?? [] ), 'value', 'name' );
					return [ 'id' => $id, 'changes' => $changes, 'expected' => array_intersect_key( $have, $changes ) ];
				};
				$file = static function ( array $in ) use ( $call ): array {
					$r  = $call( 'yscart-promotion-update', $in );
					$no = (int) ( $r['data']['approval_id'] ?? 0 );
					\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $no, get_current_user_id(), 24 );
					return [ $no, (string) ( \YangSheep\MCP\Approvals\YSApprovalRepository::find( $no )['human_preview'] ?? '' ) . $r['text'] ];
				};
				$live = static function ( int $id ) use ( $c_kind, $main, $now ): string {
					$full = YSCartPromotionRow::load( $c_kind, YSCartRecordTools::KINDS[ $c_kind ]['table'], $id );
					return YSCartPromotionWhen::lines( YSCartPromotionRow::fields( $c_kind, ...$full ), true, $now )[1];
				};
				$cart = [ [ 'product_id' => 1, 'variant_id' => null, 'category_ids' => [], 'title' => 'x', 'quantity' => 4, 'unit_price' => 500, 'subtotal' => 2000 ] ];
				$cut  = static function ( string $title ) use ( $cart ): bool {
					\YangSheep\Ecommerce\Handlers\YSDiscountEngine::reset_cache();
					return false !== strpos( (string) wp_json_encode( ( new \YangSheep\Ecommerce\Handlers\YSDiscountEngine() )->calculate( $cart )['breakdown'], 320 ), $title );
				};
				$rows = [ '結束 0000' => [ [ $ends => $zero ], [ '結束時間 0000-00-00，YS CART 當成已經過期 → 沒有結束時間' ] ] ];
				if ( 'discount' === $c_kind ) {
					$rows += [
						'手動套用' => [ [ 'auto_apply' => 0 ], [ '手動套用 → 自動套用' ] ],
						'兩個一起' => [ [ 'auto_apply' => 0, $ends => $zero ], [ '手動套用 → 自動套用', '結束時間 0000-00-00，YS CART 當成已經過期 → 沒有結束時間' ] ],
					];
				}
				if ( 'coupon' === $c_kind && $c_after ) {
					$rows += [ '領取後 N 天' => [ [ 'valid_days' => 7, 'claim_method' => 'link', 'claim_code' => md5( 'ysmcp170' ), $ends => $zero ], $rows['結束 0000'][1] ] ];
				}
				try {
					foreach ( $rows as $name => [ $row, $need ] ) {
						// 停用中的：寫一起改的那幾格，存檔後資料表真的是那樣。
						$id  = $make( $row );
						$was = [ $live( $id ), $get( $id ) ];
						$go( 'yscart-promotion-update', $ask( $id, [ $edit => 'ysmcp170 改過' ] ), array_merge( [ '存檔時 YS CART 會一起改＝' ], $need ) );
						$new = $get( $id );
						$say = [ $was[0], $is( $was[1][ $ends ] ), null, $live( $id ), $new[ $ends ], $new['auto_apply'] ?? '1', $new['is_active'] ];
						if ( [ YSCartPromotionActive::NEVER, $row[ $ends ] ?? null, null, YSCartPromotionActive::NOW, null, '1', '0' ] !== array_map( static fn( $x ) => is_int( $x ) ? (string) $x : $x, $say ) ) {
							$bad[] = "{$name}、停用中：" . wp_json_encode( $say, 320 );
						}
						// 啟用中的折扣：存檔前沒有折、存檔後開始折；核准單說的是這個。
						if ( 'discount' === $c_kind ) {
							$id        = $make( $row + [ 'is_active' => 1, 'title' => 'ysmcp170 啟用中' ] );
							$before    = $cut( 'ysmcp170' );
							[ $no, $all ] = $file( $ask( $id, [ 'title' => 'ysmcp170 啟用中改過' ] ) );
							$r         = $call( 'yscart-promotion-update', $ask( $id, [ 'title' => 'ysmcp170 啟用中改過' ] ) + [ '_ys_approval_id' => $no ] );
							if ( $before || ! $r['ok'] || ! $cut( 'ysmcp170 啟用中改過' ) || false === strpos( $all, '存檔後就會開始生效。' ) ) {
								$bad[] = "{$name}、啟用中：" . wp_json_encode( [ $before, $r['ok'], $cut( 'ysmcp170 啟用中改過' ), mb_substr( $all, 0, 900 ), $get( $id ) ], 320 );
							}
							$wpdb->update( $main, [ 'is_active' => 0 ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
						}
						// 開單核准後，後台先重存過；或先啟用了：不送。
						foreach ( [ '先重存過' => [ $ends => null ] + ( 'discount' === $c_kind ? [ 'auto_apply' => 1 ] : [] ), '先啟用了' => [ 'is_active' => 1 ] ] as $what => $set ) {
							$id      = $make( $row );
							$in      = $ask( $id, [ $edit => 'ysmcp170 不該存到' ] );
							[ $no, $all ] = $file( $in );
							$wpdb->update( $main, $set, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
							$r       = $call( 'yscart-promotion-update', $in + [ '_ys_approval_id' => $no ] );
							if ( $r['ok'] || false === strpos( $r['text'], '核准單上的內容是照「' ) || false !== strpos( (string) wp_json_encode( $get( $id ), 320 ), '不該存到' ) ) {
								$bad[] = "{$name}、{$what}：" . mb_substr( $r['text'], 0, 500 ) . ' ' . wp_json_encode( $get( $id ), 320 );
							}
							$wpdb->update( $main, [ 'is_active' => 0 ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
						}
					}
					// 購物金活動與規則的啟用、停用是打開編輯頁存一次：核准單寫一起改的，資料表真的是那樣；開單後後台先重存過就不啟用。
					foreach ( in_array( $c_kind, [ 'credit_campaign', 'credit_rule' ], true ) ? [ [ true, '核准後馬上生效／存檔時 YS CART 會一起改：結束時間 0000-00-00' ], [ false, '核准後馬上停用／存檔時 YS CART 會一起改：結束時間 0000-00-00' ] ] : [] as [ $to, $need ] ) {
						$id = $make( [ $ends => $zero, 'is_active' => $to ? 0 : 1 ] );
						$go( 'yscart-promotion-set-active', [ 'ids' => [ $id ], 'active' => $to ], [ $need ] );
						$row = $get( $id );
						if ( [ null, $to ? '1' : '0' ] !== [ $row[ $ends ], (string) $row['is_active'] ] ) {
							$bad[] = ( $to ? '啟用' : '停用' ) . '：' . wp_json_encode( $row, 320 );
						}
						$wpdb->update( $main, [ 'is_active' => 0 ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
					}
					// 批次啟用的（優惠券、折扣）只改啟用，不會一起改：核准單說不會生效。
					if ( isset( YSCartRecordTools::KINDS[ $c_kind ]['bulk'] ) ) {
						$id = $make( [ $ends => $zero ] );
						$go( 'yscart-promotion-set-active', [ 'ids' => [ $id ], 'active' => true ], [ '啟用也不會生效' ] );
						$row = $get( $id );
						if ( [ $zero, '1' ] !== [ $is( $row[ $ends ] ), (string) $row['is_active'] ] ) {
							$bad[] = '批次啟用：' . wp_json_encode( $row, 320 );
						}
						$wpdb->update( $main, [ 'is_active' => 0 ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
					}
					// 同一次給了結束時間：照給的寫、照給的存。
					$id = $make( [ $ends => $zero ] );
					$in = $ask( $id, [ $form => '2099-06-30T23:59' ] );
					[ $no, $all ] = $file( $in );
					$r  = $call( 'yscart-promotion-update', $in + [ '_ys_approval_id' => $no ] );
					if ( ! $r['ok'] || '2099-06-30 23:59:00' !== $get( $id )[ $ends ] || false === strpos( $all, '當成已經過期 → 2099-06-30 23:59' ) || false !== strpos( $all, '沒有結束時間' ) ) {
						$bad[] = '給結束時間：' . mb_substr( $r['text'] . $all, 0, 1200 ) . wp_json_encode( $get( $id ), 320 );
					}
					// 開始、結束就在今天（後台表單的時間帶 T、帶秒）：單上說的跟存檔後照先後算的一樣。
					$from  = 'end_at' === $ends ? 'start_at' : 'valid_from';
					$t0    = (int) strtotime( current_time( 'mysql' ) . ' UTC' );
					$clock = static fn( int $more, string $as = 'Y-m-d H:i:s' ): string => gmdate( $as, $t0 + $more );
					$today = [
						'一小時前開始'     => [ [ $from => $clock( -3600 ), $ends => $zero ], [], YSCartPromotionActive::NOW, '存檔後，啟用就會生效。' ],
						'一個半小時後開始' => [ [ $from => $clock( 5400 ), $ends => $zero ], [], YSCartPromotionActive::LATER, '時間到了就會生效：' . $clock( 5400, 'Y-m-d H:i' ) . ' 才開始' ],
						'給一小時前結束'   => [ [ $ends => $zero ], [ $form => $clock( -3600, 'Y-m-d\TH:i:s' ) ], YSCartPromotionActive::NEVER, '存檔後還是不會生效：' . $clock( -3600, 'Y-m-d H:i' ) . ' 已經結束。' ],
						'給一個半小時後結束' => [ [ $ends => $zero ], [ $form => $clock( 5400, 'Y-m-d\TH:i:s' ) ], YSCartPromotionActive::NOW, '存檔後，啟用就會生效。' ],
					] + ( 'discount' !== $c_kind ? [] : [
						'手動、一小時前結束' => [ [ 'auto_apply' => 0, $ends => $clock( -3600 ) ], [], YSCartPromotionActive::NEVER, '存檔後還是不會生效：' . $clock( -3600, 'Y-m-d H:i' ) . ' 已經結束。' ],
					] );
					foreach ( $today as $name => [ $row, $set, $want, $need ] ) {
						$id = $make( $row );
						$in = $ask( $id, $set + [ $edit => 'ysmcp170 今天' ] );
						[ $no, $all ] = $file( $in );
						$r    = $call( 'yscart-promotion-update', $in + [ '_ys_approval_id' => $no ] );
						$real = $live( $id );
						if ( ! $r['ok'] || $want !== $real || false === strpos( $all, $need ) ) {
							$bad[] = "今天、{$name}：資料表是 {$real}，" . mb_substr( $r['text'] . $all, 0, 900 );
						}
					}
					// 平常的：不多字，照常存。
					$id = $make( [] );
					$in = $ask( $id, [ $edit => 'ysmcp170 平常的' ] );
					[ $no, $all ] = $file( $in );
					$r  = $call( 'yscart-promotion-update', $in + [ '_ys_approval_id' => $no ] );
					if ( ! $r['ok'] || false !== strpos( $all, '一起改' ) || false !== strpos( $all, '現在不會生效' ) || false !== strpos( $all, 'turns' ) ) {
						$bad[] = '平常的：' . mb_substr( $r['text'] . $all, 0, 1200 );
					}
				} finally {
					foreach ( $ids as $one ) {
						$wpdb->delete( $main, [ 'id' => $one ] ); // phpcs:ignore WordPress.DB
					}
					\YangSheep\Ecommerce\Handlers\YSDiscountEngine::reset_cache();
					$clean();
				}
				return [] === $bad ? true : implode( "\n", $bad );
			}
		);
	}
	/** 會員等級：商店沒有開購物金時，存一次就清掉的兩格。 */
	if ( '' === $c_only || 'member_tier' === $c_only ) {
		$c_try(
			'[M17] 會員等級，購物金關著、開著各做一次：修改、啟用、停用的核准單寫會清掉的，跟存檔後的資料表一樣；開著的不多字、存檔後還在；開單後購物金開關變了就不送',
			static function () use ( $c_site ) {
				global $wpdb;
				[ $call, $go, $clean ] = $c_site( 'member_tier' );
				$main = $wpdb->prefix . 'ys_ec_member_tiers';
				$shop = \YangSheep\Ecommerce\YSEcommerce::get_instance();
				$was  = $shop->get_setting( 'credit_enabled' );
				$id   = 0;
				$bad  = [];
				$gone = '存檔時 YS CART 會一起改＝生日購物金的金額 $300 → 沒有／訂單購物金回饋的百分比 5% → 沒有／商店沒有開購物金';
				$put  = static function ( array $set ) use ( $wpdb, $main, &$id ): void {
					$wpdb->update( $main, $set + [ 'birthday_credit' => 300, 'order_credit_percent' => 5 ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
				};
				$get  = static function () use ( $wpdb, $main, &$id ): array {
					return array_map( static fn( $value ) => null === $value ? null : (float) $value, (array) $wpdb->get_row( $wpdb->prepare( "SELECT birthday_credit, order_credit_percent, is_active FROM {$main} WHERE id = %d", $id ), ARRAY_N ) ); // phpcs:ignore WordPress.DB
				};
				$ask  = static function ( string $title ) use ( $call, &$id ): array {
					$have = array_column( (array) ( $call( 'yscart-admin-form-get', [ 'id' => $id ] )['data']['fields'] ?? [] ), 'value', 'name' );
					return [ 'yscart-promotion-update', [ 'id' => $id, 'changes' => [ 'name' => $title ], 'expected' => [ 'name' => $have['name'] ?? '' ] ] ];
				};
				try {
					$call( 'yscart-admin-form-get', [ 'id' => 0 ] );
					$id = (int) ( $go( 'yscart-promotion-create', [ 'fields' => [ 'name' => 'ysmcp170 購物金', 'upgrade_amount' => '5000' ] ], [] )['id'] ?? 0 );
					$do = [
						'修改' => [ 0, static fn(): array => $ask( 'ysmcp170 購物金' . wp_rand( 100, 999 ) ), 0.0 ],
						'啟用' => [ 0, static function () use ( &$id ): array { return [ 'yscart-promotion-set-active', [ 'ids' => [ $id ], 'active' => true ] ]; }, 1.0 ],
						'停用' => [ 1, static function () use ( &$id ): array { return [ 'yscart-promotion-set-active', [ 'ids' => [ $id ], 'active' => false ] ]; }, 0.0 ],
					];
					foreach ( [ '0', '1' ] as $on ) {
						foreach ( $do as $what => [ $before, $in, $after ] ) {
							$shop->update_setting( 'credit_enabled', $on );
							$put( [ 'is_active' => $before ] );
							[ $tool, $args ] = $in();
							$r   = $call( $tool, $args );
							$no  = (int) ( $r['data']['approval_id'] ?? 0 );
							$see = (array) json_decode( (string) ( \YangSheep\MCP\Approvals\YSApprovalRepository::find( $no )['human_preview'] ?? '' ), true );
							$all = implode( "\n", array_map( static fn( array $one ): string => ltrim( $one['label'], '　' ) . '＝' . str_replace( "\n", '／', $one['value'] ), (array) ( $see['rows'] ?? [] ) ) );
							if ( getenv( 'YS_CARDS_SHOW' ) ) {
								echo "      〔{$what}，購物金" . ( '1' === $on ? '開' : '關' ) . "〕\n      " . str_replace( "\n", "\n      ", $all ) . "\n";
							}
							\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $no, get_current_user_id(), 24 );
							$r    = $call( $tool, $args + [ '_ys_approval_id' => $no ] );
							$want = '1' === $on ? [ 300.0, 5.0, $after ] : [ null, null, $after ];
							if ( ! $r['ok'] || $get() !== $want || ( '0' === $on ) !== ( false !== strpos( $all, $gone ) ) || ( '1' === $on && false !== strpos( $all, '一起改' ) ) ) {
								$bad[] = "{$what}、{$on}：" . wp_json_encode( $get(), 320 ) . mb_substr( $r['text'], 0, 300 ) . "\n{$all}";
							}
							// 開單核准之後，購物金開關被改過：不送，資料表沒有動。
							$put( [ 'is_active' => $before ] );
							[ $tool, $args ] = $in();
							$no = (int) ( $call( $tool, $args )['data']['approval_id'] ?? 0 );
							\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $no, get_current_user_id(), 24 );
							$shop->update_setting( 'credit_enabled', '1' === $on ? '0' : '1' );
							$r = $call( $tool, $args + [ '_ys_approval_id' => $no ] );
							if ( $no <= 0 || $r['ok'] || 'ys_mcp_yscart_content_changed' !== ( $r['data']['code'] ?? '' ) || $get() !== [ 300.0, 5.0, (float) $before ] || false === strpos( $r['text'], '1' === $on ? '商店沒有開購物金，存檔時 YS CART 會清掉「生日購物金的金額」、「訂單購物金回饋的百分比」' : '「購物金」是「關」寫的，後台現在是「開」' ) ) {
								$bad[] = "{$what}、{$on}、開關變了：" . wp_json_encode( $get(), 320 ) . mb_substr( $r['text'], 0, 500 );
							}
						}
					}
				} finally {
					null === $was ? $wpdb->delete( $wpdb->prefix . 'ys_ec_settings', [ 'setting_key' => 'credit_enabled' ] ) : $shop->update_setting( 'credit_enabled', $was ); // phpcs:ignore WordPress.DB
					$wpdb->delete( $main, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
					$clean();
				}
				return [] === $bad ? true : implode( "\n", $bad );
			}
		);
	}
	/** 折扣：適用範圍選了指定的、卻一個都沒選。 */
	if ( [] !== $c_goods && ( '' === $c_only || 'discount' === $c_only ) ) {
		$c_try(
			'[M18] 適用範圍沒有選的折扣，只改名稱：開單之前就擋；不經過檢查直接在後台存，YS CART 真的不給存；同一次選了商品就照常存',
			static function () use ( $c_site, $c_goods ) {
				global $wpdb;
				[ $call, $go, $clean ] = $c_site( 'discount' );
				$main = $wpdb->prefix . 'ys_ec_discounts';
				$ids  = [];
				$bad  = [];
				$pair = (string) wp_json_encode( array_fill( 0, 2, [ 'min_qty' => 1, 'category_ids' => [], 'product_ids' => [ (int) $c_goods['id'] ] ] ) );
				$rows = [
					'指定商品'         => [ 'apply_scope' => 'products' ],
					'指定商品、手動'   => [ 'apply_scope' => 'products', 'auto_apply' => 0 ],
					'指定分類'         => [ 'apply_scope' => 'categories' ],
					'指定品牌'         => [ 'apply_scope' => 'brands' ],
					'混合'             => [ 'apply_scope' => 'mixed' ],
					'紅配綠'           => [ 'apply_scope' => 'products', 'type' => 'cross_category', 'cross_groups' => $pair ],
					'免運'             => [ 'apply_scope' => 'products', 'type' => 'free_shipping' ],
				];
				try {
					foreach ( $rows as $name => $row ) {
						$wpdb->insert( $main, $row + [ 'title' => 'ysmcp170 沒選', 'type' => 'simple', 'discount_method' => 'fixed', 'discount_value' => 50, 'priority' => 1, 'is_active' => 0, 'created_at' => current_time( 'mysql' ) ] ); // phpcs:ignore WordPress.DB
						$id    = (int) $wpdb->insert_id;
						$ids[] = $id;
						$get   = static fn(): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$main} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
						$have  = array_column( (array) ( $call( 'yscart-admin-form-get', [ 'id' => $id ] )['data']['fields'] ?? [] ), 'value', 'name' );
						$ask   = static fn( array $set ): array => [ 'id' => $id, 'changes' => $set, 'expected' => array_intersect_key( $have, $set ) ];
						$stop  = $call( 'yscart-promotion-update', $ask( [ 'title' => 'ysmcp170 改名' ] ) );
						$raw   = \YangSheep\MCP\Tools\YSCart\YSCartAdminSession::with( static fn( $s ) => \YangSheep\MCP\Tools\YSCart\YSCartFormOps::submit_form( $s, YSCartRecordTools::form_path( 'discount', $id ), [ 'id' => 'ys-ec-discount-form' ], static fn( YSCartForm $form ) => $form->set( 'title', 'ysmcp170 硬存' ), null ) );
						if ( 'ys_mcp_yscart_missing_value' !== ( $stop['data']['code'] ?? '' ) || isset( $stop['data']['approval_id'] ) || 'ysmcp170 沒選' !== $get() ) {
							$bad[] = "{$name}：" . mb_substr( $stop['text'], 0, 300 ) . ' 硬存之後：' . $get() . ' ' . mb_substr( is_wp_error( $raw ) ? $raw->get_error_message() : (string) wp_json_encode( $raw, 320 ), 0, 300 );
							continue;
						}
						if ( isset( $row['type'] ) ) {
							continue;
						}
						$go( 'yscart-promotion-update', $ask( [ 'title' => 'ysmcp170 選好', 'apply_scope' => 'products', 'apply_product_ids[]' => [ (string) $c_goods['id'] ] ] ), [ '指定商品' ] );
						if ( 'ysmcp170 選好' !== $get() ) {
							$bad[] = "{$name}、選好：" . $get();
						}
					}
				} finally {
					foreach ( $ids as $one ) {
						$wpdb->delete( $main, [ 'id' => $one ] ); // phpcs:ignore WordPress.DB
					}
					$clean();
				}
				return [] === $bad ? true : implode( "\n", $bad );
			}
		);
	}
	/** 折扣活動一筆（與它的規則），經過「開單 → 核准 → 後台改內容 → 執行」。 */
	if ( '' === $c_only || 'discount' === $c_only ) {
		$c_try(
			'[M11] 啟用的核准單，開單核准之後後台改了內容：改金額、固定改百分比、加規則、刪規則、三筆其中一筆被改，都不啟用；只改標題、多用掉幾次、停用照常',
			static function () use ( $c_site ) {
				global $wpdb;
				[ $call, , $clean ] = $c_site( 'discount' );
				$main = $wpdb->prefix . 'ys_ec_discounts';
				$side = $wpdb->prefix . 'ys_ec_discount_rules';
				$ids  = [];
				$bad  = [];
				$make = static function ( array $row, array $rules = [] ) use ( $wpdb, $main, $side, &$ids ): int {
					$now = current_time( 'mysql' );
					$wpdb->insert( $main, $row + [ 'title' => 'ysmcp160 開單後改', 'type' => 'simple', 'discount_method' => 'fixed', 'discount_value' => 50, 'apply_scope' => 'all', 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now ] ); // phpcs:ignore WordPress.DB
					$id = (int) $wpdb->insert_id;
					foreach ( $rules as $n => $one ) {
						$wpdb->insert( $side, $one + [ 'discount_id' => $id, 'discount_method' => 'fixed', 'sort_order' => $n ] ); // phpcs:ignore WordPress.DB
					}
					return $ids[] = $id;
				};
				$live = static fn( int $id ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT is_active FROM {$main} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
				/** 開單、核准、改（$then）、執行；回執行的結果。 */
				$run = static function ( array $in, callable $then ) use ( $call ): array {
					$no = (int) ( $call( 'yscart-promotion-set-active', $in )['data']['approval_id'] ?? 0 );
					\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $no, get_current_user_id(), 24 );
					$then();
					return $no > 0 ? $call( 'yscart-promotion-set-active', $in + [ '_ys_approval_id' => $no ] ) : [ 'ok' => false, 'data' => [], 'text' => '沒有開單' ];
				};
				$step  = [ [ 'threshold_amount' => 500, 'discount_value' => 30 ], [ 'threshold_amount' => 1000, 'discount_value' => 50 ] ];
				$cases = [
					'改金額'       => [ [], [], static fn( int $id ) => $wpdb->update( $main, [ 'discount_value' => 5000 ], [ 'id' => $id ] ), '折扣值 $50 → $5,000' ], // phpcs:ignore WordPress.DB
					'固定改百分比' => [ [], [], static fn( int $id ) => $wpdb->update( $main, [ 'discount_method' => 'percent' ], [ 'id' => $id ] ), '折扣值 $50 → 50%' ], // phpcs:ignore WordPress.DB
					'加規則'       => [ [ 'type' => 'step_discount' ], $step, static fn( int $id ) => $wpdb->insert( $side, [ 'discount_id' => $id, 'threshold_amount' => 9000, 'discount_method' => 'fixed', 'discount_value' => 8000, 'sort_order' => 2 ] ), '原本有 2 條規則，現在有 3 條規則（多了「滿 $9,000」）' ], // phpcs:ignore WordPress.DB
					'刪規則'       => [ [ 'type' => 'step_discount' ], $step, static fn( int $id ) => $wpdb->delete( $side, [ 'discount_id' => $id, 'sort_order' => 0 ] ), '原本有 2 條規則，現在有 1 條規則（少了「滿 $500」）' ], // phpcs:ignore WordPress.DB
				];
				try {
					foreach ( $cases as $name => [ $row, $rules, $change, $say ] ) {
						$id = $make( $row, $rules );
						$r  = $run( [ 'ids' => [ $id ], 'active' => true ], static fn() => $change( $id ) );
						if ( $r['ok'] || 'ys_mcp_yscart_content_changed' !== ( $r['data']['code'] ?? '' ) || false === strpos( $r['text'], $say ) || 1 === preg_match( '/\w+\[|discount_|threshold_/', $r['text'] ) || 0 !== $live( $id ) ) {
							$bad[] = "{$name}：啟用狀態 " . $live( $id ) . '，回覆 ' . mb_substr( $r['text'], 0, 300 );
						}
					}
					$all = [ $make( [] ), $make( [] ), $make( [ 'type' => 'step_discount' ], $step ) ];
					$in  = [ 'ids' => $all, 'active' => true ];
					$r   = $run( $in, static fn() => $wpdb->update( $main, [ 'discount_value' => 60 ], [ 'id' => $all[1] ] ) ); // phpcs:ignore WordPress.DB
					if ( $r['ok'] || [ 0, 0, 0 ] !== array_map( $live, $all ) || false === strpos( $r['text'], "#{$all[1]}" ) || false !== strpos( $r['text'], "#{$all[0]}「" ) ) {
						$bad[] = '三筆其中一筆被改：' . implode( '', array_map( $live, $all ) ) . '，回覆 ' . mb_substr( $r['text'], 0, 300 );
					}
					// 重新送核准，這次從後台的表單只改標題，資料表再多用掉幾次。
					$r = $run(
						$in,
						static function () use ( $call, $all, $wpdb, $main ): void {
							$call( 'yscart-admin-form-get', [ 'id' => $all[2] ] );
							$ask = [ 'id' => $all[2], 'changes' => [ 'title' => 'ysmcp160 換標題' ], 'expected' => [ 'title' => 'ysmcp160 開單後改' ] ];
							$no  = (int) ( $call( 'yscart-promotion-update', $ask )['data']['approval_id'] ?? 0 );
							\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $no, get_current_user_id(), 24 );
							$call( 'yscart-promotion-update', $ask + [ '_ys_approval_id' => $no ] );
							$wpdb->update( $main, [ 'used_count' => 7 ], [ 'id' => $all[0] ] ); // phpcs:ignore WordPress.DB
						}
					);
					$title = (string) $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$main} WHERE id = %d", $all[2] ) ); // phpcs:ignore WordPress.DB
					if ( ! $r['ok'] || [ 1, 1, 1 ] !== array_map( $live, $all ) || 'ysmcp160 換標題' !== $title ) {
						$bad[] = "只改標題、多用掉幾次：標題 {$title}，啟用狀態 " . implode( '', array_map( $live, $all ) ) . '，回覆 ' . mb_substr( $r['text'], 0, 300 );
					}
					$r = $run( [ 'active' => false ] + $in, static fn() => $wpdb->update( $main, [ 'discount_value' => 70 ], [ 'id' => $all[0] ] ) ); // phpcs:ignore WordPress.DB
					if ( ! $r['ok'] || [ 0, 0, 0 ] !== array_map( $live, $all ) ) {
						$bad[] = '停用不比內容：' . implode( '', array_map( $live, $all ) ) . '，回覆 ' . mb_substr( $r['text'], 0, 300 );
					}
				} finally {
					foreach ( $ids as $id ) {
						$wpdb->delete( $main, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
						$wpdb->delete( $side, [ 'discount_id' => $id ] ); // phpcs:ignore WordPress.DB
					}
					$clean();
				}
				return [] === $bad ? true : implode( "\n", $bad );
			}
		);
	}
	if ( '' === $c_only || 'credit_campaign' === $c_only ) {
		$c_try(
			'[M12] 購物金活動（後台一筆一筆存的）：開單核准之後倍率被改就不啟用；沒有改的照常啟用',
			static function () use ( $c_site ) {
				global $wpdb;
				[ $call, , $clean ] = $c_site( 'credit_campaign' );
				$main = $wpdb->prefix . 'ys_ec_credit_campaigns';
				$wpdb->insert( $main, [ 'campaign_name' => 'ysmcp160 開單後改', 'campaign_type' => 'multiplier', 'multiplier' => 2, 'is_active' => 0, 'created_at' => current_time( 'mysql' ) ] ); // phpcs:ignore WordPress.DB
				$id  = (int) $wpdb->insert_id;
				$in  = [ 'ids' => [ $id ], 'active' => true ];
				$run = static function ( ?int $times ) use ( $call, $wpdb, $main, $id, $in ): array {
					$no = (int) ( $call( 'yscart-promotion-set-active', $in )['data']['approval_id'] ?? 0 );
					\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $no, get_current_user_id(), 24 );
					if ( null !== $times ) {
						$wpdb->update( $main, [ 'multiplier' => $times ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
					}
					$r = $call( 'yscart-promotion-set-active', $in + [ '_ys_approval_id' => $no ] );
					return [ $r['text'], (int) $wpdb->get_var( $wpdb->prepare( "SELECT is_active FROM {$main} WHERE id = %d", $id ) ) ]; // phpcs:ignore WordPress.DB
				};
				try {
					$no  = $run( 20 );
					$yes = $run( null );
				} finally {
					$wpdb->delete( $main, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
					$clean();
				}
				return 0 === $no[1] && false !== strpos( $no[0], '倍率 2 倍 → 20 倍' ) && 1 === $yes[1] ? true : wp_json_encode( [ $no, $yes ], 320 );
			}
		);
	}
}

echo "== V 工具定義與說明 ==\n";
$c_try(
	'[V1] 建立優惠有核准前檢查與核准單；說明文件寫了先讀、用不到的欄位、讀取失敗',
	static function () use ( $c_wp, $c_same, $c_has ) {
		$pack  = (string) file_get_contents( dirname( __DIR__ ) . '/src/Tools/YSCart/YSCartPack.php' );
		$guide = (string) file_get_contents( dirname( __DIR__ ) . '/guides/yscart.md' );
		$one   = substr( $pack, (int) strpos( $pack, "\$t['promotion-create']" ), 1600 );
		return $c_same(
			[
				'建立' => [ $c_has( $one, [ "[ YSCartRecordTools::class, 'validate_create' ]", "[ YSCartRecordTools::class, 'preview_create' ]" ] ), true ],
				'指引' => [ $c_has( $guide, [ 'ys_mcp_yscart_field_unused', 'read_warning', '建立優惠要核准時' ] ), true ],
				'指引：數字、期間、錯誤代碼' => [ $c_has( $guide, [ '整組賣多少', '`schedule_ui_mode`', '`schedule_day_from`', '至少要有一個日期', 'ys_mcp_yscart_bad_number', 'ys_mcp_yscart_missing_value' ] ), true ],
				'指引：日期' => [ $c_has( $guide, [ '`2027-02-28T23:59`', 'ys_mcp_yscart_bad_date', '沒有寫幾點', '`claim_start`', '`upgrade_period_start`', '`2027-12-31`' ] ), true ],
				'指引：啟用、買送' => [ $c_has( $guide, [ '開單之後優惠在後台被改過', '`bxgy_rules[…][gift_qty]`' ] ), true ],
				'指引：存檔會一起改' => [ $c_has( $guide, [ '有兩種舊資料只要存檔就會變', '「存檔時 YS CART 會一起改」', '商店沒有開購物金時' ] ), true ],
				'指引：範圍要選' => [ $c_has( $guide, [ '適用範圍選了指定的卻一個都沒選' ] ), true ],
				'指引只教一種' => [ false !== strpos( $guide, 'schedule_mode' ), false ],
			]
		);
	}
);

echo "\n";
echo "PASS {$c_pass}  FAIL {$c_fail}  SKIP {$c_skip}\n";
if ( $c_fail > 0 ) {
	exit( 1 );
}
