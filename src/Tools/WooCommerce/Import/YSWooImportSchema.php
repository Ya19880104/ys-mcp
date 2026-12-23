<?php
/**
 * 商品匯入：輸入的 JSON schema（列、變體、圖片、rank_math、比對選項）。
 * 工具定義（YSWooImportTools、YSWooImportFileTools）共用；這裡只有結構與上限，值的規則在 YSWooImportProps 等類別。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Tools\RankMath\YSRankMathTools;

defined( 'ABSPATH' ) || exit;

final class YSWooImportSchema {

	/** 金額字串（空字串＝清掉）。 */
	private const MONEY = [
		'type'        => 'string',
		'pattern'     => '^(\d{1,12}(\.\d{1,6})?)?$',
		'description' => '金額字串，例 "1200"、"99.50"（不要用數字型別）；空字串＝清掉。',
	];

	/**
	 * 物件。
	 *
	 * @param array<string, mixed> $props    屬性。
	 * @param string[]             $required 必填。
	 * @return array<string, mixed>
	 */
	public static function object( array $props, array $required = [] ): array {
		$out = [
			'type'                 => 'object',
			'properties'           => $props,
			'additionalProperties' => false,
		];
		if ( [] !== $required ) {
			$out['required'] = $required;
		}
		return $out;
	}

	/**
	 * 比對與更新選項（列匯入、檔案匯入共用）。
	 *
	 * @return array<string, mixed>
	 */
	public static function options(): array {
		return [
			'match_by'             => [ 'type' => 'string', 'enum' => YSWooImportPlanner::MATCH_BY, 'default' => 'sku', 'description' => '用什麼比對既有商品：sku（預設）、id、global_unique_id（GTIN／EAN／UPC／ISBN）、import_key（自訂匯入鍵，例：來源網址；存在 _ys_mcp_import_key）。比對值是空的列一律新增。' ],
			'on_existing'          => [ 'type' => 'string', 'enum' => [ 'update', 'skip' ], 'default' => 'update', 'description' => '找到既有商品時：update（預設）或 skip（略過，不動既有商品）。' ],
			'on_missing'           => [ 'type' => 'string', 'enum' => [ 'create', 'skip' ], 'default' => 'create', 'description' => '找不到時：create（預設）或 skip（只更新既有的，例：價格更新檔）。' ],
			'update_fields'        => [
				'type'        => 'array',
				'items'       => [ 'type' => 'string', 'enum' => array_keys( YSWooImportPlanner::GROUPS ) ],
				'uniqueItems' => true,
				'maxItems'    => count( YSWooImportPlanner::GROUPS ),
				'description' => '更新既有商品時只改這些欄位群（不給＝列裡有的全部改；新增的商品一律全部套用）：content（名稱、代稱、描述、短描述、購買備註、排序、評論）、status（狀態、目錄可見度、精選）、identifiers（SKU、GTIN）、price（價格、特價期間、稅）、inventory（庫存）、shipping（重量、尺寸、運送類別、虛擬、可下載）、taxonomies（分類、標籤、品牌）、attributes、variations（新增與整個變體）、linked（追加銷售、交叉銷售、組合子商品）、external、images、fields、rank_math。變體上的欄位照同一張表分群（例：只給 price 就只改商品與變體的價格）。',
			],
			'on_price_conflict'    => [ 'type' => 'string', 'enum' => YSWooImportPlanner::PRICE_RULES, 'default' => 'error', 'description' => '商品的自訂欄位會算出價格（例：代購定價）、這一列也給了價格而且兩邊不一樣時：error（預設）＝這一列不合格，訊息列出兩邊的值；row＝照這一列（檔案）的原價、特價寫，算出的價格不套；computed＝用算出的價格，這一列給的不用。照客人自己算好的價格檔匯入用 row。' ],
			'create_missing_terms' => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝找不到的分類、標籤、品牌、全域屬性選項自動新增（分類路徑「父 > 子」缺的那幾層一起建）。預設 false：找不到就是錯誤並列出名稱相近的。' ],
		];
	}

	/**
	 * 一列。
	 *
	 * @return array<string, mixed>
	 */
	public static function row(): array {
		$terms = [
			'type'     => 'array',
			'maxItems' => 50,
			'items'    => [
				'type'      => [ 'integer', 'string' ],
				'minimum'   => 1,
				'maxLength' => 500,
			],
		];
		$refs  = [
			'type'     => 'array',
			'maxItems' => YSWooImportLinks::MAX_REFS,
			'items'    => [ 'type' => 'string', 'maxLength' => 120 ],
		];
		return self::object(
			array_merge(
				[
					'id'                 => [ 'type' => 'integer', 'minimum' => 1, 'description' => '商品 ID（match_by=id 時用）。' ],
					'import_key'         => [ 'type' => 'string', 'maxLength' => YSWooImportPlanner::MAX_IMPORT_KEY, 'description' => '自訂匯入鍵（例：來源網址），存在商品上，之後可以用 match_by=import_key 比對。' ],
					'expected_modified'  => [ 'type' => 'string', 'maxLength' => 40, 'description' => '選填樂觀鎖：product-get 的 date_modified；商品之後被改過就不寫這一列。' ],
					'type'               => [ 'type' => 'string', 'enum' => YSWooImportPlanner::TYPES, 'description' => '新增時的商品類型（預設 simple）；既有商品不能改類型。' ],
					'name'               => [ 'type' => 'string', 'maxLength' => YSWooImportProps::MAX_NAME ],
					'slug'               => [ 'type' => 'string', 'maxLength' => 200 ],
					'status'             => [ 'type' => 'string', 'enum' => YSWooImportProps::STATUSES, 'description' => '新增時預設 draft。publish、private（或更新已上架的商品）要核准。' ],
					'catalog_visibility' => [ 'type' => 'string', 'enum' => YSWooImportProps::VISIBILITY ],
					'featured'           => [ 'type' => 'boolean' ],
					'description'        => [ 'type' => 'string', 'maxLength' => YSWooImportProps::MAX_DESCRIPTION, 'description' => '完整描述（HTML；不收 script、style、on* 事件屬性、javascript: 網址）。' ],
					'short_description'  => [ 'type' => 'string', 'maxLength' => YSWooImportProps::MAX_SHORT ],
					'purchase_note'      => [ 'type' => 'string', 'maxLength' => YSWooImportProps::MAX_PURCHASE_NOTE ],
					'menu_order'         => [ 'type' => 'integer' ],
					'reviews_allowed'    => [ 'type' => 'boolean' ],
					'comment_status'     => [ 'type' => 'string', 'enum' => [ 'open', 'closed' ], 'description' => '同 reviews_allowed（open＝開放評論）。' ],
					'external_url'       => [ 'type' => 'string', 'maxLength' => 2000, 'description' => '外部商品的購買網址。' ],
					'button_text'        => [ 'type' => 'string', 'maxLength' => 200 ],
					'grouped_skus'       => $refs + [ 'description' => '組合商品的子商品（SKU 或 id:商品ID；可以是同一批後面才建的 SKU）。' ],
					'upsell_skus'        => $refs + [ 'description' => '追加銷售（SKU 或 id:商品ID）。' ],
					'cross_sell_skus'    => $refs + [ 'description' => '交叉銷售（SKU 或 id:商品ID）。' ],
					'categories'         => $terms + [ 'description' => '商品分類：term id 或名稱／「父 > 子」路徑（整份取代）。' ],
					'tags'               => $terms + [ 'description' => '商品標籤：term id 或名稱（整份取代）。' ],
					'brands'             => $terms + [ 'description' => '品牌（product_brand）：term id 或名稱／路徑（整份取代）。' ],
					'attributes'         => [
						'type'        => 'array',
						'maxItems'    => YSWooImportAttributes::MAX_ATTRIBUTES,
						'description' => '屬性（整份取代）：全域屬性 name 用 pa_ 開頭（例 pa_color）或給 global: true；其他是自訂屬性。可變商品用於變體的屬性 variation: true（沒給時被變體用到會自動打開）。',
						'items'       => self::object(
							[
								'name'      => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ],
								'options'   => [
									'type'     => 'array',
									'minItems' => 1,
									'maxItems' => YSWooImportAttributes::MAX_OPTIONS,
									'items'    => [
										'type'      => [ 'string', 'integer' ],
										'maxLength' => 200,
									],
								],
								'visible'   => [ 'type' => 'boolean', 'default' => true ],
								'variation' => [ 'type' => 'boolean' ],
								'global'    => [ 'type' => 'boolean', 'description' => 'true＝用站上的全域屬性（用名稱或代稱找；不會新增全域屬性本身）。' ],
							],
							[ 'name', 'options' ]
						),
					],
					'default_attributes' => [
						'type'                 => 'object',
						'maxProperties'        => 50,
						'additionalProperties' => [ 'type' => 'string', 'maxLength' => 200 ],
						'description'          => '可變商品的預設選項 { 屬性名稱: 值 }；{} ＝清掉。',
					],
					'variations'         => [
						'type'        => 'array',
						'maxItems'    => YSWooImportPlanner::MAX_VARIATIONS,
						'description' => '可變商品的變體。比對既有變體：id → sku → 屬性組合；對不到的新增。沒列到的既有變體不動（不會刪）。',
						'items'       => self::variation(),
					],
					'images'             => [
						'type'        => 'array',
						'maxItems'    => YSWooImportImages::MAX_IMAGES,
						'items'       => self::image(),
						'description' => '圖片（整份取代；第一張是主圖）：url 在背景下載（同網址下載過的直接重用），attachment_id 直接用。',
					],
					'fields'             => [
						'type'                 => 'object',
						'maxProperties'        => 100,
						'additionalProperties' => true,
						'description'          => '自訂欄位（欄位層：已註冊的 meta、模組宣告、ACF、JetEngine）{ 名稱: 值 }；名稱用 fields-schema（object_type=post、subtype=product）查。模組宣告的 compute 算出的價格會套到商品上。',
					],
					'rank_math'          => self::rank_math(),
				],
				self::shared_props()
			)
		);
	}

	/**
	 * 商品與變體共用的欄位。
	 *
	 * @return array<string, mixed>
	 */
	private static function shared_props(): array {
		$decimal = [ 'type' => 'string', 'pattern' => '^(\d{1,12}(\.\d{1,6})?)?$' ];
		return [
			'sku'              => [ 'type' => 'string', 'maxLength' => YSWooImportProps::MAX_SKU ],
			'global_unique_id' => [ 'type' => 'string', 'maxLength' => 50, 'description' => 'GTIN、UPC、EAN 或 ISBN（只有數字與連字號）。' ],
			'regular_price'    => self::MONEY,
			'sale_price'       => self::MONEY,
			'sale_from'        => [ 'type' => 'string', 'maxLength' => 30, 'description' => '特價開始 YYYY-MM-DD（當天 00:00）或 YYYY-MM-DD HH:MM；空字串＝清除。' ],
			'sale_to'          => [ 'type' => 'string', 'maxLength' => 30, 'description' => '特價結束 YYYY-MM-DD（當天 23:59:59）或 YYYY-MM-DD HH:MM；空字串＝清除。' ],
			'tax_status'       => [ 'type' => 'string', 'enum' => YSWooImportProps::TAX_STATUS ],
			'tax_class'        => [ 'type' => 'string', 'maxLength' => 100, 'description' => '稅率類別代稱；空字串＝標準。變體可用 parent。' ],
			'manage_stock'     => [ 'type' => 'boolean' ],
			'stock_quantity'   => [ 'type' => 'integer', 'minimum' => -YSWooImportProps::MAX_STOCK, 'maximum' => YSWooImportProps::MAX_STOCK, 'description' => '庫存數量（要 manage_stock: true）。' ],
			'stock_status'     => [ 'type' => 'string', 'enum' => YSWooImportProps::STOCK ],
			'backorders'       => [ 'type' => 'string', 'enum' => YSWooImportProps::BACKORDERS ],
			'low_stock_amount' => [ 'type' => [ 'integer', 'string' ], 'minimum' => 0, 'pattern' => '^\d{0,9}$', 'description' => '低庫存門檻；空字串＝用全站設定。' ],
			'sold_individually' => [ 'type' => 'boolean' ],
			'weight'           => $decimal,
			'dimensions'       => self::object(
				[
					'length' => $decimal,
					'width'  => $decimal,
					'height' => $decimal,
				]
			),
			'shipping_class'   => [ 'type' => [ 'string', 'integer' ], 'maxLength' => 200, 'description' => '運送類別（代稱、名稱或 id；空字串＝清除；不會自動新增）。' ],
			'virtual'          => [ 'type' => 'boolean' ],
			'downloadable'     => [ 'type' => 'boolean' ],
		];
	}

	/**
	 * 變體。
	 *
	 * @return array<string, mixed>
	 */
	public static function variation(): array {
		$shared = self::shared_props();
		unset( $shared['tax_status'], $shared['sold_individually'] );
		return self::object(
			array_merge(
				[
					'id'          => [ 'type' => 'integer', 'minimum' => 1, 'description' => '既有變體 ID（選填）。' ],
					'attributes'  => [
						'type'                 => 'object',
						'maxProperties'        => 50,
						'additionalProperties' => [ 'type' => 'string', 'maxLength' => 200 ],
						'description'          => '{ 屬性名稱: 選項 }；空字串＝任何。新增變體必填。',
					],
					'enabled'     => [ 'type' => 'boolean', 'description' => 'false＝停用這個變體（新增時預設 true）。' ],
					'description' => [ 'type' => 'string', 'maxLength' => YSWooImportProps::MAX_SHORT ],
					'menu_order'  => [ 'type' => 'integer' ],
					'image'       => self::image(),
					'fields'      => [
						'type'                 => 'object',
						'maxProperties'        => 100,
						'additionalProperties' => true,
						'description'          => '變體的自訂欄位（subtype=product_variation）。',
					],
				],
				$shared
			)
		);
	}

	/**
	 * 一張圖。
	 *
	 * @return array<string, mixed>
	 */
	public static function image(): array {
		return self::object(
			[
				'url'           => [ 'type' => 'string', 'maxLength' => 2048, 'description' => 'http／https 圖片網址（背景下載）。' ],
				'attachment_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => '媒體庫裡的圖片 ID。' ],
				'alt'           => [ 'type' => 'string', 'maxLength' => 300 ],
				'title'         => [ 'type' => 'string', 'maxLength' => 200 ],
			]
		);
	}

	/**
	 * rank_math。
	 *
	 * @return array<string, mixed>
	 */
	public static function rank_math(): array {
		$text = static fn( int $max ): array => [ 'type' => 'string', 'maxLength' => $max ];
		return self::object(
			[
				'title'                => $text( 500 ) + [ 'description' => 'SEO 標題（上限 120 字；空字串＝回到模板）。' ],
				'description'          => $text( 1000 ) + [ 'description' => 'SEO 描述（上限 320 字）。' ],
				'focus_keywords'       => [
					'type'      => [ 'array', 'string' ],
					'maxItems'  => YSRankMathTools::max_keywords(),
					'maxLength' => max( 600, 100 * YSRankMathTools::max_keywords() ),
					'items'     => [ 'type' => 'string', 'maxLength' => 100 ],
					'description' => '焦點關鍵字（最多 ' . YSRankMathTools::max_keywords() . ' 個，第一個是主關鍵字；也收逗號分隔字串）。',
				],
				'breadcrumb_title'     => $text( 500 ),
				'pillar_content'       => [ 'type' => 'boolean' ],
				'primary_category'     => [ 'type' => [ 'integer', 'string' ], 'minimum' => 0, 'maxLength' => 500, 'description' => '主要分類（id 或「父 > 子」路徑，要是這個商品的分類之一）。' ],
				'robots'               => [
					'type'      => [ 'array', 'string' ],
					'maxItems'  => 7,
					'maxLength' => 200,
					'items'     => [ 'type' => 'string', 'enum' => [ 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' ] ],
				],
				'advanced_robots'      => [
					'type'                 => 'object',
					'maxProperties'        => 3,
					'additionalProperties' => [ 'type' => [ 'string', 'integer' ] ],
					'description'          => '{ max-snippet, max-video-preview, max-image-preview }；{} ＝回到預設。',
				],
				'canonical_url'        => $text( 2000 ) + [ 'description' => '只能指向本站。' ],
				'facebook_title'       => $text( 500 ),
				'facebook_description' => $text( 1000 ),
				'facebook_image_id'    => [ 'type' => 'integer', 'minimum' => 0, 'description' => '媒體庫圖片 ID；0＝清掉。' ],
				'twitter_use_facebook' => [ 'type' => 'boolean' ],
				'twitter_title'        => $text( 500 ),
				'twitter_description'  => $text( 1000 ),
				'twitter_image_id'     => [ 'type' => 'integer', 'minimum' => 0 ],
				'twitter_card_type'    => [ 'type' => 'string', 'enum' => YSWooImportRankMath::CARD_TYPES ],
				'rich_snippet'         => [ 'type' => [ 'string', 'null' ], 'maxLength' => 40, 'description' => 'Rank Math 的 Schema 類型舊欄（rank_math_rich_snippet）：off、product、article…（照 Rank Math 的選項）；null 或空字串＝清掉。' ],
				'schema'               => [
					'type'        => [ 'object', 'array', 'null' ],
					'description' => 'Rank Math 結構化資料：{ 類型: schema 物件（null＝刪掉這個類型）} 或 schema 物件的陣列；每個要有 @type 與 metadata（Rank Math 匯出的格式，例 WooCommerceProduct）。同類型既有的整個換掉；null＝刪掉這個商品所有 Rank Math schema。需要 Rank Math 的 onpage_snippet 權限。',
				],
			]
		) + [ 'description' => 'Rank Math SEO（規則同 Rank Math 工具包；Rank Math 沒啟用時略過並警告）。空字串＝清掉、回到模板。' ];
	}
}
