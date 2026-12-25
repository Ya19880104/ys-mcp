<?php
/**
 * 商品匯入：核准單上的欄位名稱與值寫成店家看得懂的字（1.6.0）。
 *
 * 只用在給人看的核准單；給 AI 的 dry_run 結果照舊用欄位代號，AI 要拿它對下一次的輸入。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Fields\YSFieldRegistry;

defined( 'ABSPATH' ) || exit;

final class YSWooImportLabels {

	/** 欄位代號 => 名稱（跟 WooCommerce 商品編輯頁一樣的說法）。 */
	private const FIELDS = [
		'name'                           => '商品名稱',
		'slug'                           => '網址代稱',
		'status'                         => '狀態',
		'description'                    => '商品說明',
		'short_description'              => '簡短說明',
		'sku'                            => '貨號',
		'global_unique_id'               => '條碼',
		'regular_price'                  => '原價',
		'sale_price'                     => '特價',
		'date_on_sale_from'              => '特價開始',
		'date_on_sale_to'                => '特價結束',
		'manage_stock'                   => '管理庫存',
		'stock_quantity'                 => '庫存數量',
		'stock_status'                   => '庫存狀態',
		'backorders'                     => '缺貨時能不能下單',
		'low_stock_amount'               => '低庫存門檻',
		'sold_individually'              => '每張訂單限買一件',
		'weight'                         => '重量',
		'length'                         => '長',
		'width'                          => '寬',
		'height'                         => '高',
		'shipping_class'                 => '運送類別',
		'shipping_class_id'              => '運送類別',
		'tax_status'                     => '課稅',
		'tax_class'                      => '稅率類別',
		'catalog_visibility'             => '在哪裡看得到',
		'featured'                       => '精選商品',
		'virtual'                        => '虛擬商品',
		'downloadable'                   => '可下載',
		'reviews_allowed'                => '開放評價',
		'purchase_note'                  => '購買備註',
		'menu_order'                     => '排序',
		'product_url'                    => '外部網址',
		'button_text'                    => '按鈕文字',
		'categories'                     => '分類',
		'tags'                           => '標籤',
		'brands'                         => '品牌',
		'images'                         => '圖片',
		'attributes'                     => '屬性',
		'variations'                     => '規格',
		'default_attributes'             => '預設規格',
		'upsell_skus'                    => '推薦商品',
		'cross_sell_skus'                => '購物車推薦商品',
		'grouped_skus'                   => '組合裡的商品',
		'rank_math_title'                => 'SEO 標題',
		'rank_math_description'          => 'SEO 描述',
		'rank_math_focus_keyword'        => '焦點關鍵字',
		'rank_math_pillar_content'       => '支柱內容',
		'rank_math_robots'               => '搜尋引擎收錄',
		'rank_math_advanced_robots'      => '搜尋結果的顯示限制',
		'rank_math_canonical_url'        => '標準網址',
		'rank_math_breadcrumb_title'     => '麵包屑標題',
		'rank_math_facebook_title'       => 'Facebook 標題',
		'rank_math_facebook_description' => 'Facebook 描述',
		'rank_math_facebook_image'       => 'Facebook 圖片網址',
		'rank_math_facebook_image_id'    => 'Facebook 圖片',
		'rank_math_twitter_use_facebook' => 'X（Twitter）沿用 Facebook 的設定',
		'rank_math_twitter_title'        => 'X（Twitter）標題',
		'rank_math_twitter_description'  => 'X（Twitter）描述',
		'rank_math_twitter_image'        => 'X（Twitter）圖片網址',
		'rank_math_twitter_image_id'     => 'X（Twitter）圖片',
		'rank_math_twitter_card_type'    => 'X（Twitter）卡片樣式',
		'rank_math_primary_product_cat'  => '主要分類',
	];

	/** 值是代碼的欄位 => [ 代碼 => 名稱 ]。 */
	private const VALUES = [
		'status'             => [
			'publish'    => '已發佈',
			'draft'      => '草稿',
			'pending'    => '待審',
			'private'    => '私人',
			'future'     => '排程',
			'trash'      => '垃圾桶',
			'auto-draft' => '草稿',
		],
		'manage_stock'       => [ 'parent' => '跟著父商品' ],
		'stock_status'       => [
			'instock'     => '有庫存',
			'outofstock'  => '沒有庫存',
			'onbackorder' => '可延期交貨',
		],
		'backorders'         => [
			'no'     => '不可以',
			'notify' => '可以，會告訴顧客',
			'yes'    => '可以',
		],
		'tax_status'         => [
			'taxable'  => '應稅',
			'shipping' => '只有運費應稅',
			'none'     => '不課稅',
		],
		'tax_class'          => [ '' => '標準' ],
		'catalog_visibility' => [
			'visible' => '商店與搜尋結果',
			'catalog' => '只在商店',
			'search'  => '只在搜尋結果',
			'hidden'  => '都看不到',
		],
		'rank_math_pillar_content'       => [ 'on' => '是' ],
		'rank_math_twitter_use_facebook' => [
			'on'  => '是',
			'off' => '否',
		],
		'rank_math_twitter_card_type'    => [
			'summary'             => '小圖',
			'summary_large_image' => '大圖',
		],
	];

	/** 搜尋引擎收錄（robots）的每一項 => 說法。 */
	private const ROBOTS = [
		'index'        => '收錄',
		'noindex'      => '不收錄',
		'follow'       => '跟著頁面上的連結走',
		'nofollow'     => '不跟著頁面上的連結走',
		'noarchive'    => '不留頁庫存檔',
		'noimageindex' => '不收錄圖片',
		'nosnippet'    => '不顯示摘要',
	];

	/** 先寫的欄位，其他照規劃的順序接在後面：一件只列前 25 項，價格、庫存、狀態不能被擠掉。 */
	private const FIRST = [ 'name', 'sku', 'status', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'manage_stock', 'stock_quantity', 'stock_status', 'backorders', 'variations' ];

	/** 每個規格要寫出來的欄位：賣多少錢、賣不賣得出去、對到哪一個。 */
	private const VARIATION = [ 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'stock_quantity', 'stock_status', 'status', 'sku' ];

	/** 一件商品最多逐一寫幾個規格，其餘寫價格範圍。 */
	private const MAX_VARIATIONS = 12;

	/** 是／否的欄位。 */
	private const FLAGS = [ 'manage_stock', 'sold_individually', 'featured', 'virtual', 'downloadable', 'reviews_allowed' ];

	/** @var array<string, string>|null 自訂欄位的名稱（同一個請求只讀一次）。 */
	private static ?array $custom = null;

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
			return '結構化資料 ' . substr( $field, strlen( YSWooImportRankMath::SCHEMA_PREFIX ) );
		}
		return self::FIELDS[ $field ] ?? $field;
	}

	/**
	 * 值 → 給人看的寫法。
	 *
	 * @param string $field 欄位代號。
	 * @param string $text  YSWooImportPlanner::show() 的結果。
	 */
	public static function value( string $field, string $text ): string {
		if ( isset( self::VALUES[ $field ][ $text ] ) ) {
			return self::VALUES[ $field ][ $text ];
		}
		if ( in_array( $field, self::FLAGS, true ) || 0 === strpos( $field, 'fields.' ) ) {
			return [
				'true'  => '是',
				'false' => '否',
			][ $text ] ?? $text;
		}
		if ( 'shipping_class_id' === $field ) {
			return (int) $text > 0 ? YSWooImportTerms::path( YSWooImportTerms::SHIPPING, (int) $text ) : '（無）';
		}
		if ( 'rank_math_robots' === $field ) {
			$list = json_decode( $text, true );
			return is_array( $list ) && array_is_list( $list ) ? implode( '、', array_map( static fn( $one ): string => is_string( $one ) ? self::ROBOTS[ $one ] ?? $one : (string) wp_json_encode( $one ), $list ) ) : $text;
		}
		// 規劃的說明寫給 AI 看，叫「變體」；核准單上一律叫「規格」。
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
		$new = '' === $new ? '（空）' : mb_substr( $new, 0, 160 );
		if ( $create && '' === $before ) {
			return self::field( $field ) . '：' . $new;
		}
		return self::field( $field ) . '：' . ( '' === $old ? '（空）' : mb_substr( $old, 0, 120 ) ) . ' → ' . $new;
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
				$out[] = ( $new ? '新增規格「' : '規格「' ) . $v['name'] . '」' . implode( '、', array_map( static fn( array $c ): string => self::line( $c[0], $c[1], $c[2], $new ), $changes ) );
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
			$text = "…還有 {$rest} 個規格";
			foreach ( array_filter( $range ) as $field => $prices ) {
				sort( $prices, SORT_NUMERIC );
				$text .= '、' . self::field( $field ) . '改成 ' . $prices[0] . ( (float) end( $prices ) > (float) $prices[0] ? '～' . end( $prices ) : '' );
			}
			$out[] = $text;
		}
		if ( $still > 0 ) {
			$out[] = "另外 {$still} 個規格的價格、庫存不變";
		}
		return $out;
	}

	/** 清掉記住的名稱（測試、管理員改了開放清單之後用）。 */
	public static function forget(): void {
		self::$custom = null;
	}

	/**
	 * 商品的自訂欄位：名稱 => 給人看的名稱。兩個欄位取了一樣的名稱時，後面加上欄位名稱才分得出來。
	 *
	 * @return array<string, string>
	 */
	private static function custom(): array {
		if ( null === self::$custom ) {
			$labels = array_filter( array_map( 'strval', array_column( YSFieldRegistry::schema( 'post', 'product' ), 'label', 'name' ) ), 'strlen' );
			$times  = array_count_values( $labels );
			foreach ( $labels as $name => $label ) {
				$labels[ $name ] = $times[ $label ] > 1 ? $label . '（' . $name . '）' : $label;
			}
			self::$custom = $labels;
		}
		return self::$custom;
	}
}
