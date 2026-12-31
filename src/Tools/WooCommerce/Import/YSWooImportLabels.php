<?php
/**
 * 商品匯入：核准單上的欄位名稱與值寫成店家看得懂的字（1.6.0）。
 *
 * 只用在給人看的核准單；給 AI 的 dry_run 結果照舊用欄位代號，AI 要拿它對下一次的輸入。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Fields\YSFieldRegistry;
use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

final class YSWooImportLabels {

	/** 先寫的欄位，其他照規劃的順序接在後面：一件只列前 25 項，價格、庫存、狀態不能被擠掉。 */
	private const FIRST = [ 'name', 'sku', 'status', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'manage_stock', 'stock_quantity', 'stock_status', 'backorders', 'variations' ];

	/** 每個規格要寫出來的欄位：賣多少錢、賣不賣得出去、對到哪一個。 */
	private const VARIATION = [ 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'stock_quantity', 'stock_status', 'status', 'sku' ];

	/** 一件商品最多逐一寫幾個規格，其餘寫價格範圍。 */
	private const MAX_VARIATIONS = 12;

	/** 是／否的欄位。 */
	private const FLAGS = [ 'manage_stock', 'sold_individually', 'featured', 'virtual', 'downloadable', 'reviews_allowed' ];

	/** @var array<string, array<string, string>> 語言 => 自訂欄位的名稱（同一個請求、同一個語言只讀一次）。 */
	private static array $custom = [];

	/**
	 * 欄位代號 → 名稱；不認得的原樣回（不猜）。
	 *
	 * @param string $field 欄位代號（自訂欄位是 fields.名稱）。
	 */
	public static function field( string $field ): string {
		if ( 0 === strpos( $field, 'fields.' ) ) {
			$name = substr( $field, 7 );
			return self::custom()[ $name ] ?? $name;
		}
		if ( 0 === strpos( $field, YSWooImportRankMath::SCHEMA_PREFIX ) ) {
			return sprintf( /* translators: %s: 名稱 */ __( '結構化資料 %s', 'ys-mcp' ), substr( $field, strlen( YSWooImportRankMath::SCHEMA_PREFIX ) ) );
		}
		// 跟 WooCommerce 商品編輯頁一樣的說法。
		return match ( $field ) {
			'name'                           => __( '商品名稱', 'ys-mcp' ),
			'slug'                           => __( '網址代稱', 'ys-mcp' ),
			'status'                         => __( '狀態', 'ys-mcp' ),
			'description'                    => __( '商品說明', 'ys-mcp' ),
			'short_description'              => __( '簡短說明', 'ys-mcp' ),
			'sku'                            => __( '貨號', 'ys-mcp' ),
			'global_unique_id'               => __( '條碼', 'ys-mcp' ),
			'regular_price'                  => __( '原價', 'ys-mcp' ),
			'sale_price'                     => __( '特價', 'ys-mcp' ),
			'date_on_sale_from'              => __( '特價開始', 'ys-mcp' ),
			'date_on_sale_to'                => __( '特價結束', 'ys-mcp' ),
			'manage_stock'                   => __( '管理庫存', 'ys-mcp' ),
			'stock_quantity'                 => __( '庫存數量', 'ys-mcp' ),
			'stock_status'                   => __( '庫存狀態', 'ys-mcp' ),
			'backorders'                     => __( '缺貨時能不能下單', 'ys-mcp' ),
			'low_stock_amount'               => __( '低庫存門檻', 'ys-mcp' ),
			'sold_individually'              => __( '每張訂單限買一件', 'ys-mcp' ),
			'weight'                         => __( '重量', 'ys-mcp' ),
			'length'                         => __( '長', 'ys-mcp' ),
			'width'                          => __( '寬', 'ys-mcp' ),
			'height'                         => __( '高', 'ys-mcp' ),
			'shipping_class'                 => __( '運送類別', 'ys-mcp' ),
			'shipping_class_id'              => __( '運送類別', 'ys-mcp' ),
			'tax_status'                     => __( '課稅', 'ys-mcp' ),
			'tax_class'                      => __( '稅率類別', 'ys-mcp' ),
			'catalog_visibility'             => __( '在哪裡看得到', 'ys-mcp' ),
			'featured'                       => __( '精選商品', 'ys-mcp' ),
			'virtual'                        => __( '虛擬商品', 'ys-mcp' ),
			'downloadable'                   => __( '可下載', 'ys-mcp' ),
			'reviews_allowed'                => __( '開放評價', 'ys-mcp' ),
			'purchase_note'                  => __( '購買備註', 'ys-mcp' ),
			'menu_order'                     => __( '排序', 'ys-mcp' ),
			'product_url'                    => __( '外部網址', 'ys-mcp' ),
			'button_text'                    => __( '按鈕文字', 'ys-mcp' ),
			'categories'                     => YSAdminUi::pick( __( '分類|商品', 'ys-mcp' ) ),
			'tags'                           => YSAdminUi::pick( __( '標籤|商品', 'ys-mcp' ) ),
			'brands'                         => __( '品牌', 'ys-mcp' ),
			'images'                         => YSAdminUi::pick( __( '圖片|商品', 'ys-mcp' ) ),
			'attributes'                     => __( '屬性', 'ys-mcp' ),
			'variations'                     => YSAdminUi::pick( __( '規格|商品', 'ys-mcp' ) ),
			'default_attributes'             => __( '預設規格', 'ys-mcp' ),
			'upsell_skus'                    => __( '推薦商品', 'ys-mcp' ),
			'cross_sell_skus'                => __( '購物車推薦商品', 'ys-mcp' ),
			'grouped_skus'                   => __( '組合裡的商品', 'ys-mcp' ),
			'rank_math_title'                => __( 'SEO 標題', 'ys-mcp' ),
			'rank_math_description'          => __( 'SEO 描述', 'ys-mcp' ),
			'rank_math_focus_keyword'        => __( '焦點關鍵字', 'ys-mcp' ),
			'rank_math_pillar_content'       => __( '支柱內容', 'ys-mcp' ),
			'rank_math_robots'               => __( '搜尋引擎收錄', 'ys-mcp' ),
			'rank_math_advanced_robots'      => __( '搜尋結果的顯示限制', 'ys-mcp' ),
			'rank_math_canonical_url'        => __( '標準網址', 'ys-mcp' ),
			'rank_math_breadcrumb_title'     => __( '麵包屑標題', 'ys-mcp' ),
			'rank_math_facebook_title'       => __( 'Facebook 標題', 'ys-mcp' ),
			'rank_math_facebook_description' => __( 'Facebook 描述', 'ys-mcp' ),
			'rank_math_facebook_image'       => __( 'Facebook 圖片網址', 'ys-mcp' ),
			'rank_math_facebook_image_id'    => __( 'Facebook 圖片', 'ys-mcp' ),
			'rank_math_twitter_use_facebook' => __( 'X（Twitter）沿用 Facebook 的設定', 'ys-mcp' ),
			'rank_math_twitter_title'        => __( 'X（Twitter）標題', 'ys-mcp' ),
			'rank_math_twitter_description'  => __( 'X（Twitter）描述', 'ys-mcp' ),
			'rank_math_twitter_image'        => __( 'X（Twitter）圖片網址', 'ys-mcp' ),
			'rank_math_twitter_image_id'     => __( 'X（Twitter）圖片', 'ys-mcp' ),
			'rank_math_twitter_card_type'    => __( 'X（Twitter）卡片樣式', 'ys-mcp' ),
			'rank_math_primary_product_cat'  => __( '主要分類', 'ys-mcp' ),
			default                          => $field,
		};
	}

	/**
	 * 值是代碼的欄位：代碼 → 名稱；沒有的回 null。
	 *
	 * @param string $field 欄位代號。
	 * @param string $code  代碼。
	 */
	private static function code( string $field, string $code ): ?string {
		return match ( $field . '=' . $code ) {
			'status=publish'                                  => __( '已發佈', 'ys-mcp' ),
			'status=draft'                                    => __( '草稿', 'ys-mcp' ),
			'status=pending'                                  => __( '待審', 'ys-mcp' ),
			'status=private'                                  => __( '私人', 'ys-mcp' ),
			'status=future'                                   => __( '排程', 'ys-mcp' ),
			'status=trash'                                    => __( '垃圾桶', 'ys-mcp' ),
			'status=auto-draft'                               => __( '草稿', 'ys-mcp' ),
			'manage_stock=parent'                             => __( '跟著父商品', 'ys-mcp' ),
			'stock_status=instock'                            => __( '有庫存', 'ys-mcp' ),
			'stock_status=outofstock'                         => __( '沒有庫存', 'ys-mcp' ),
			'stock_status=onbackorder'                        => __( '可延期交貨', 'ys-mcp' ),
			'backorders=no'                                   => __( '不可以', 'ys-mcp' ),
			'backorders=notify'                               => __( '可以，會告訴顧客', 'ys-mcp' ),
			'backorders=yes'                                  => __( '可以', 'ys-mcp' ),
			'tax_status=taxable'                              => __( '應稅', 'ys-mcp' ),
			'tax_status=shipping'                             => __( '只有運費應稅', 'ys-mcp' ),
			'tax_status=none'                                 => __( '不課稅', 'ys-mcp' ),
			'tax_class='                                      => __( '標準', 'ys-mcp' ),
			'catalog_visibility=visible'                      => __( '商店與搜尋結果', 'ys-mcp' ),
			'catalog_visibility=catalog'                      => __( '只在商店', 'ys-mcp' ),
			'catalog_visibility=search'                       => __( '只在搜尋結果', 'ys-mcp' ),
			'catalog_visibility=hidden'                       => __( '都看不到', 'ys-mcp' ),
			'rank_math_pillar_content=on'                     => __( '是', 'ys-mcp' ),
			'rank_math_twitter_use_facebook=on'               => __( '是', 'ys-mcp' ),
			'rank_math_twitter_use_facebook=off'              => __( '否', 'ys-mcp' ),
			'rank_math_twitter_card_type=summary'             => __( '小圖', 'ys-mcp' ),
			'rank_math_twitter_card_type=summary_large_image' => __( '大圖', 'ys-mcp' ),
			default                                           => null,
		};
	}

	/**
	 * 搜尋引擎收錄（robots）的一項；不認得的原樣回。
	 *
	 * @param string $one 代碼。
	 */
	private static function robot( string $one ): string {
		return match ( $one ) {
			'index'        => __( '收錄', 'ys-mcp' ),
			'noindex'      => __( '不收錄', 'ys-mcp' ),
			'follow'       => __( '跟著頁面上的連結走', 'ys-mcp' ),
			'nofollow'     => __( '不跟著頁面上的連結走', 'ys-mcp' ),
			'noarchive'    => __( '不留頁庫存檔', 'ys-mcp' ),
			'noimageindex' => __( '不收錄圖片', 'ys-mcp' ),
			'nosnippet'    => __( '不顯示摘要', 'ys-mcp' ),
			default        => $one,
		};
	}

	/**
	 * 值 → 給人看的寫法。
	 *
	 * @param string $field 欄位代號。
	 * @param string $text  YSWooImportPlanner::show() 的結果。
	 */
	public static function value( string $field, string $text ): string {
		$code = self::code( $field, $text );
		if ( null !== $code ) {
			return $code;
		}
		if ( in_array( $field, self::FLAGS, true ) || 0 === strpos( $field, 'fields.' ) ) {
			return [
				'true'  => __( '是', 'ys-mcp' ),
				'false' => __( '否', 'ys-mcp' ),
			][ $text ] ?? $text;
		}
		if ( 'shipping_class_id' === $field ) {
			return (int) $text > 0 ? YSWooImportTerms::path( YSWooImportTerms::SHIPPING, (int) $text ) : __( '（無）', 'ys-mcp' );
		}
		if ( 'rank_math_robots' === $field ) {
			$list = json_decode( $text, true );
			return is_array( $list ) && array_is_list( $list ) ? implode( __( '、', 'ys-mcp' ), array_map( static fn( $one ): string => is_string( $one ) ? self::robot( $one ) : (string) wp_json_encode( $one ), $list ) ) : $text;
		}
		// 規劃的說明寫給 AI 看，叫「變體」；核准單上一律叫「規格」（1.8.0：英文、日文的譯文本來就用同一個詞，不用換）。
		if ( 'variations' === $field || 'attributes' === $field ) {
			return str_replace( [ ' 個既有變體不動', '（變體）' ], [ ' 個規格不動', '（用來分規格）' ], $text );
		}
		// 特價期間是整天：開始日 00:00:00、結束日 23:59:59，只寫日期。
		if ( 'date_on_sale_from' === $field ) {
			return (string) preg_replace( '/ 00:00:00$/', '', $text );
		}
		return 'date_on_sale_to' === $field ? (string) preg_replace( '/ 23:59:59$/', '', $text ) : $text;
	}

	/**
	 * 核准單的一項：新的商品只寫填了什麼，既有的寫改前 → 改後。
	 *
	 * @param string $field  欄位代號。
	 * @param string $before 改前。
	 * @param string $after  改後。
	 * @param bool   $create 這一列是新的商品。
	 */
	public static function line( string $field, string $before, string $after, bool $create ): string {
		$old = self::value( $field, $before );
		$new = self::value( $field, $after );
		$new = '' === $new ? __( '（空）', 'ys-mcp' ) : mb_substr( $new, 0, 160 );
		if ( $create && '' === $before ) {
			return sprintf( __( '%1$s：%2$s', 'ys-mcp' ), self::field( $field ), $new );
		}
		return sprintf( __( '%1$s：%2$s', 'ys-mcp' ), self::field( $field ), ( '' === $old ? __( '（空）', 'ys-mcp' ) : mb_substr( $old, 0, 120 ) ) . ' → ' . $new );
	}

	/**
	 * 變更排序：店家最先要看的在前。
	 *
	 * @param array<int, array{0: string, 1: string, 2: string}> $changes 規劃的 changes。
	 * @return array<int, array{0: string, 1: string, 2: string}>
	 */
	public static function sort( array $changes ): array {
		$rank = array_flip( self::FIRST );
		usort( $changes, static fn( array $a, array $b ): int => ( $rank[ $a[0] ] ?? 99 ) <=> ( $rank[ $b[0] ] ?? 99 ) );
		return $changes;
	}

	/**
	 * 一個規格要寫出來的變更；新規格的「已發佈」是預設，不寫。
	 *
	 * @param array<string, mixed> $v 規劃的一個變體。
	 * @return array<int, array{0: string, 1: string, 2: string}>
	 */
	public static function variation_changes( array $v ): array {
		$new = 0 === (int) $v['id'];
		return array_values( array_filter( self::sort( (array) ( $v['changes'] ?? [] ) ), static fn( array $c ): bool => in_array( $c[0], self::VARIATION, true ) && ! ( $new && 'status' === $c[0] && 'publish' === $c[2] ) ) );
	}

	/**
	 * 核准單：每個規格一行，例「規格「紅 / M」原價：590 → 650」。價格、庫存都不動的規格只寫有幾個。
	 *
	 * @param array<int, array<string, mixed>> $list 規劃的變體。
	 * @return string[]
	 */
	public static function variations( array $list ): array {
		$out   = [];
		$rest  = 0;
		$still = 0;
		$range = [
			'regular_price' => [],
			'sale_price'    => [],
		];
		foreach ( $list as $v ) {
			$changes = self::variation_changes( $v );
			if ( [] === $changes ) {
				++$still;
				continue;
			}
			$new = 0 === (int) $v['id'];
			if ( count( $out ) < self::MAX_VARIATIONS ) {
				$out[] = sprintf( $new ? /* translators: 1: 名稱 2: 變更 */ __( '新增規格「%1$s」%2$s', 'ys-mcp' ) : /* translators: 1: 名稱 2: 變更 */ __( '規格「%1$s」%2$s', 'ys-mcp' ), $v['name'], implode( __( '、', 'ys-mcp' ), array_map( static fn( array $c ): string => self::line( $c[0], $c[1], $c[2], $new ), $changes ) ) );
				continue;
			}
			++$rest;
			foreach ( $changes as [ $field, , $after ] ) {
				if ( isset( $range[ $field ] ) && is_numeric( $after ) ) {
					$range[ $field ][] = $after;
				}
			}
		}
		if ( $rest > 0 ) {
			$text = [ sprintf( /* translators: %s: 數量 */ __( '…還有 %s 個規格', 'ys-mcp' ), $rest ) ];
			foreach ( array_filter( $range ) as $field => $prices ) {
				sort( $prices, SORT_NUMERIC );
				$to     = (float) end( $prices ) > (float) $prices[0] ? sprintf( /* translators: 1: 最低 2: 最高 */ __( '%1$s～%2$s', 'ys-mcp' ), $prices[0], end( $prices ) ) : $prices[0];
				$text[] = sprintf( /* translators: 1: 欄位 2: 價格 */ __( '%1$s改成 %2$s', 'ys-mcp' ), self::field( $field ), $to );
			}
			$out[] = implode( __( '、', 'ys-mcp' ), $text );
		}
		if ( $still > 0 ) {
			$out[] = sprintf( /* translators: %s: 數量 */ __( '另外 %s 個規格的價格、庫存不變', 'ys-mcp' ), $still );
		}
		return $out;
	}

	/** 清掉記住的名稱（測試、管理員改了開放清單之後用）。 */
	public static function forget(): void {
		self::$custom = [];
	}

	/**
	 * 商品的自訂欄位：名稱 => 給人看的名稱。兩個欄位取了一樣的名稱時，後面加上欄位名稱才分得出來。
	 *
	 * @return array<string, string>
	 */
	private static function custom(): array {
		$lang = YSI18n::current();
		if ( ! isset( self::$custom[ $lang ] ) ) {
			$labels = array_filter( array_map( 'strval', array_column( YSFieldRegistry::schema( 'post', 'product' ), 'label', 'name' ) ), 'strlen' );
			$times  = array_count_values( $labels );
			foreach ( $labels as $name => $label ) {
				$labels[ $name ] = $times[ $label ] > 1 ? sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), $label, $name ) : $label;
			}
			self::$custom[ $lang ] = $labels;
		}
		return self::$custom[ $lang ];
	}
}
