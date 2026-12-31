<?php
/**
 * yscart 商品寫入工具（v0.2 W2）：新增、修改、規格、庫存、上下架、複製、垃圾桶、還原、永久刪除、分類與品牌
 *
 * 新增、修改、規格走 YS CART 商品編輯頁那張表單（YSProductAdmin::handle_save，src/Admin/YSProductAdmin.php:2654）：
 * 開頁 → 只改指定欄位 → 原樣送回，YS CART 自己的守門（form_complete 完整性標記、規格刪除清單、價格取整、分類必須啟用、
 * 訂閱引用保護）、hook（ys_ec_product_saved、ys_ec_product_admin_saved 給多溫層與浮水印 add-on）、修訂紀錄全部照常。
 * 上下架走列表的批次表單、複製／垃圾桶／還原／永久刪除走頁面上的 nonce 連結（與店家按的是同一個連結）。
 *
 * 庫存走結帳同一組原子 SQL 條件的模型方法（YSProduct::reduce_stock／restore_stock 與規格版），見設計稿 §3。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\Ecommerce\Models\YSProduct;
use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSCartProductTools {

	/** 商品編輯表單。 */
	public const MATCH = [ 'has_field' => '_ys_ec_product_nonce' ];

	/**
	 * product-update 的 fields 只收這些表單欄位（白名單，0.2.0-beta.1 發布前 fix3；照 WooCommerce 工具包的做法）：
	 * 名稱、網址代稱、描述、短描述、SKU、重量與尺寸、分類、SEO 與 Open Graph、搜尋引擎指令、精選、排序。
	 * 其他一律不收：價格與特價（yscart-product-price-update，要核准）、成本、庫存與低庫存門檻（yscart-product-stock-update）、
	 * 狀態與排程、類型、訂閱週期與間隔、試用天數、略過扣款規則、下載次數與期限、存取類型、稅別、贈品、加購品、數位檔（ys_ec_product_digital_file*）、
	 * 可升級商品（upgrade_to_products[*）、物流方式、自訂 CSS、描述圖庫、圖片網址直填（用 image／gallery 參數）、規格與屬性、頁籤、
	 * add-on 欄位（浮水印 ys_cw_*、多溫層 ys_mt_*）、hidden 與樣板列，以及 YS CART 以後新增、還沒評估的欄位。
	 */
	public const UPDATE_FIELDS = [
		'title',
		'slug',
		'description',
		'short_description',
		'sku',
		'weight',
		'length',
		'width',
		'height',
		'category_ids[]',
		'seo_title',
		'seo_description',
		'og_title',
		'og_description',
		'og_image_url',
		'robots_directives[]',
		'is_featured',
		'sort_order',
	];

	/**
	 * 0.3.0-beta.12：商品的純文字欄位（不看危險網址；其他欄位第 1 層不管鍵名都看）。依據（測試站，YS CART 3.0.2.1）：
	 * 名稱在模板與短代碼用 esc_html()／esc_attr()（templates/products/_product-card.php:71,98,108、product-detail.php:72,101,157、
	 * YSAddToCartShortcode.php:117,122,170,177、YSProductDetailShortcode.php:292），短描述用 wp_kses_post()（product-detail.php:162），
	 * SEO、OG 進 meta content 的 esc_attr()（YSShopSeo::output_og_tags）與 ld+json（wp_json_encode）；都沒有放進 href、src。
	 * 這就是以前因鍵名（title、description）不看的那幾個，行為不變；fields 裡新增的欄位預設照看。
	 */
	private const TEXT_FIELDS = [ 'title', 'short_description', 'seo_title', 'seo_description', 'og_title', 'og_description' ];

	/**
	 * 0.3.0-beta.12：規格的純文字路徑（new_variant_rows 的 {attributes, variants}）：屬性名稱、屬性值、規格的屬性對照值。
	 * 依據：product-detail.php:241,243,254,255,260,287 用 esc_attr()／esc_html()，前台腳本（ys-ec-products.js:1467,1494）用 escHtml／escAttr。
	 * 以前屬性值（鍵 values）與規格的屬性對照（鍵是屬性名，例「書名」）不是純文字鍵，「JavaScript: 入門書」這種規格值被擋。
	 */
	private const VARIANT_TEXT_PATHS = [ [ 'attributes', '*', 'name' ], [ 'attributes', '*', 'values', '*' ], [ 'variants', '*', 'attributes', '*' ] ];

	/** 商品表單上可以填值的 hidden 欄位（1.4.0：批次上架共用）。 */
	public const HIDDEN_OK = ['/^image_url$/', '/^gallery_urls\[\]$/', '/^attributes\[[A-Za-z0-9_-]+\]\[values\]$/', '/^variants\[[A-Za-z0-9_-]+\]\[(attributes|image_url)\]$/', '/^ys_mt_layer_present$/' ];

	/** 具名參數 → 表單欄位。 */
	private const TYPED = [
		'title'               => 'title',
		'slug'                => 'slug',
		'description'         => 'description',
		'short_description'   => 'short_description',
		'sku'                 => 'sku',
		'seo_title'           => 'seo_title',
		'seo_description'     => 'seo_description',
		'og_title'            => 'og_title',
		'og_description'      => 'og_description',
		'is_featured'         => 'is_featured',
		'sort_order'          => 'sort_order',
		'low_stock_threshold' => 'low_stock_threshold',
		'weight'              => 'weight',
		'is_virtual'          => 'is_virtual',
		'no_coupon'           => 'no_coupon',
		'no_discount'         => 'no_discount',
		'no_credit'           => 'no_credit',
	];

	/** product-stock-update 一次能加減的上限（delta 的範圍是正負這個數；庫存沒有套用時的下一步也照這個範圍建議）。 */
	public const STOCK_DELTA_MAX = 100000;

	/** product-stock-update 的 mode=set 能設的最大數量（quantity 的上限）。 */
	public const STOCK_QUANTITY_MAX = 10000000;

	/** 一次最多幾個規格。 */
	private const MAX_VARIANTS = 100;

	/** 最多幾張圖庫圖片。 */
	private const MAX_GALLERY = 20;

	/* ───────────── 權限 ───────────── */

	/**
	 * 新增商品。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_create( $input = null ) {
		unset( $input );
		return YSCartEnv::can( YSCartEnv::PAGE_PRODUCTS, '新增商品' );
	}

	/**
	 * 改某個商品。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_edit( $input = null ) {
		return YSCartEnv::can_product( YSPermission::int_arg( $input, 'product_id' ), '修改這個商品' );
	}

	/* ───────────── 新增 ───────────── */

	/**
	 * product-create 的開單前驗證：商品與每個規格的特價期間（規格連重量、成本）有沒有寫錯。其他檢查在 plan_create()。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_create( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$bad   = YSCartSalePeriod::problem( $input, '商品的' );
		foreach ( (array) ( $input['variants'] ?? [] ) as $v ) {
			$bad = $bad ?? self::new_variant_problem( (array) $v, self::attr_text( (array) ( $v['attributes'] ?? [] ) ) );
		}
		return $bad ?? true;
	}

	/**
	 * product-create：一律存成草稿（按「儲存草稿」）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = self::plan_create( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$changes = $plan['changes'];
		$media   = self::resolve_media( $input );
		if ( is_wp_error( $media ) ) {
			return $media;
		}

		// 1.4.0 複審 D2 L5-7：YS CART 停在半路、送出後連線中斷時用來找回可能已建立的商品（只認送出之後才出現的，見 YSCartImportRunner::find_created()）。
		$since  = [ YSCartImportRunner::max_product_id(), (string) current_time( 'mysql' ) ];
		$result = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $changes, $media ) {
				return YSCartProductForm::submit(
					$s,
					0,
					$changes,
					static function ( YSCartForm $form ) use ( $changes, $media ) {
						$ok = YSCartFormOps::apply( $form, $changes, null, self::HIDDEN_OK );
						return is_wp_error( $ok ) ? $ok : self::apply_media( $form, $media );
					}
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			// 1.4.0 複審 D2：送出後連線中斷這類錯誤（submit_form 回錯誤）時商品可能已經建立：比照批次上架找回這次建立的商品，
			// 找到就讀回再檢查並回 ys_mcp_yscart_uncertain（帶商品 ID）；找不到才回原來的錯誤（送出前就出錯的也找不到）。
			$found = YSCartImportRunner::find_created( (string) ( $changes['sku'] ?? '' ), (string) ( $changes['title'] ?? '' ), $since[0], $since[1] );
			return null === $found ? $result : self::create_found( $found, $changes, '但這次送出沒有拿到 YS CART 的結果（' . mb_substr( $result->get_error_message(), 0, 120 ) . '）。', false );
		}
		$id = (int) ( $result['query']['id'] ?? 0 );
		if ( ! self::created_ok( $result['query'] ) || $id <= 0 ) {
			$halt = self::form_halt( $result );
			if ( null === $halt ) {
				return YSCartFormOps::refused( $result['notices'], '新增商品', 'YS CART 沒有建立商品（沒有回到編輯頁）。' );
			}
			return self::create_halted( $halt, $id, $changes, $since );
		}
		// 1.4.0 複審 D1：實際存下的描述、短描述再檢查一次會讀資料的短代碼（YS CART 後台存檔的過濾之後才拼出來的），有就整筆刪掉。
		$recheck = YSCartWriteTools::recheck_saved( $id, null, $changes, '商品 #' . $id );
		if ( null !== $recheck ) {
			return $recheck;
		}
		$payload = self::payload( $id );
		$payload['created']  = true;
		$payload['warnings'] = array_merge( self::redirect_warnings( $result['query'] ), array_filter( [ $result['short'] ] ) );
		$payload['media']    = self::media_report( $media );
		self::log( $id, '新增商品（草稿）', [ 'title' => $changes['title'] ?? '' ] );
		return $payload;
	}

	/**
	 * 1.4.0 複審 D2 L5-7：新增商品時 YS CART 停在半路（form_halt()）：商品可能已經建立。導回網址有 id 就用它，沒有就找這次送出之後
	 * 才出現的同 SKU（沒有 SKU 時同名稱）商品；找到就照存好的路徑讀回再檢查（有新的會讀資料的短代碼就整筆刪掉），
	 * 再回 ys_mcp_yscart_uncertain 並帶商品 ID；找不到也回 ys_mcp_yscart_uncertain（不當成沒建立，呼叫端重送會多建一件）。
	 *
	 * @param array{saved: bool, part: string, text: string} $halt    form_halt()。
	 * @param int                                             $id      導回網址的商品 ID（沒有＝0）。
	 * @param array<string, mixed>                            $changes 送出的欄位。
	 * @param array{0:int, 1:string}                          $since   送出前的最大商品 ID 與時間。
	 */
	private static function create_halted( array $halt, int $id, array $changes, array $since ): \WP_Error {
		$sku = (string) ( $changes['sku'] ?? '' );
		// 導回網址帶的 id 要比送出前的最大 ID 大才算這次建立的（同批次上架）；不是就改用 SKU／名稱找。
		$own = $id > $since[0];
		if ( ! $own ) {
			$id = (int) YSCartImportRunner::find_created( $sku, (string) ( $changes['title'] ?? '' ), $since[0], $since[1] );
		}
		if ( $id <= 0 ) {
			$e = self::halt_error( $halt, '新增商品', 'yscart-products-list（用' . ( '' !== $sku ? ' SKU' : '名稱' ) . '搜尋）' );
			return new \WP_Error( $e->get_error_code(), $e->get_error_message() . '送出之後還找不到這件新商品，但可能已經建立；重送前先搜尋，避免多建一件。' );
		}
		return self::create_found( $id, $changes, '但 YS CART 停在半路（' . mb_substr( $halt['text'], 0, 160 ) . '），' . ( $halt['saved'] ? ( '' !== $halt['part'] ? $halt['part'] : '後面的部分' ) . '沒有存好，或停在半路沒有寫完。' : '結果待確認。' ), $own );
	}

	/**
	 * 新增商品沒有正常完成、但找到這次建立的商品：照存好的路徑讀回再檢查（有新的會讀資料的短代碼就整筆刪掉，回那個錯誤），
	 * 沒有就回 ys_mcp_yscart_uncertain 並帶商品 ID（create_halted() 與送出後連線中斷共用）。
	 *
	 * @param int                  $id      找到的商品 ID。
	 * @param array<string, mixed> $changes 送出的欄位。
	 * @param string               $why     YS CART 回了什麼（接在商品 ID 那句後面）。
	 * @param bool                 $own     商品 ID 是 YS CART 導回網址帶的（確定是這次建立的）；事後用 SKU／名稱找到的 false：再檢查不過時不整筆刪掉，只清空描述。
	 */
	private static function create_found( int $id, array $changes, string $why, bool $own ): \WP_Error {
		$recheck = YSCartWriteTools::recheck_saved( $id, null, $changes, '商品 #' . $id, $own );
		if ( null !== $recheck ) {
			return $recheck;
		}
		return new \WP_Error( 'ys_mcp_yscart_uncertain', '送出之後站上出現了商品 #' . $id . '（草稿），應該就是這次建立的，' . $why . '請先用 yscart-product-get 核對，不要直接再送一次（重送會再建立一件）。' );
	}

	/**
	 * 新增商品要填的表單欄位（只讀；product-create 與 1.4.0 批次上架共用）：類型只收一般與多規格、fields 白名單、
	 * 描述與文字欄位檢查、金額位數、規格列。圖片另外處理（resolve_media 會下載，不在這裡）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{changes: array<string, mixed>, type: string, variants: int}|\WP_Error
	 */
	public static function plan_create( array $input ) {
		$type = (string) ( $input['type'] ?? 'simple' );
		// 只建立一般與多規格商品；訂閱、數位等類型的週期、試用、下載設定不經 MCP 填（fix3 補：新增與修改同一份 fields 白名單）。
		if ( ! in_array( $type, [ 'simple', 'variable' ], true ) ) {
			return new \WP_Error( 'ys_mcp_yscart_field_not_allowed', 'product-create 只建立 simple（一般）或 variable（多規格）商品；訂閱、數位等類型請到 YS CART 後台建立。' );
		}
		$plan = self::plan_common( $input, false );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$changes         = $plan['changes'];
		$changes['type'] = $type;
		foreach ( [ 'price' => '原價', 'sale_price' => '特價' ] as $key => $label ) {
			$bad = self::money_input_error( $input[ $key ] ?? null, $label, YSCartEnv::money_decimals() );
			if ( null !== $bad ) {
				return $bad;
			}
		}
		$bad = YSCartSalePeriod::problem( $input, '商品的' );
		if ( null !== $bad ) {
			return $bad;
		}
		foreach ( [ 'price', 'sale_price', 'sale_price_from', 'sale_price_to', 'stock_qty' ] as $key ) {
			if ( array_key_exists( $key, $input ) && null !== $input[ $key ] ) {
				// 金額送正規化後的值（上面已檢查過位數），不送原始字串。
				$changes[ $key ] = in_array( $key, [ 'price', 'sale_price' ], true ) ? self::money_form_value( $input[ $key ], YSCartEnv::money_decimals() ) : $input[ $key ];
			}
		}
		$count = 0;
		if ( 'variable' === $type ) {
			$rows = self::new_variant_rows( (array) ( $input['attributes'] ?? [] ), (array) ( $input['variants'] ?? [] ), [], 0, 0, null, (string) ( $changes['price'] ?? '' ) );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			if ( [] === $rows['variants'] ) {
				return new \WP_Error( 'ys_mcp_invalid_input', '多規格商品要給 attributes 與 variants（至少一個規格）。' );
			}
			$changes = array_merge( $changes, $rows['fields'] );
			$count   = count( $rows['variants'] );
		} elseif ( ! empty( $input['attributes'] ) || ! empty( $input['variants'] ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'attributes／variants 只用在 type=variable（多規格）商品。' );
		}
		return [
			'changes'  => $changes,
			'type'     => $type,
			'variants' => $count,
		];
	}

	/* ───────────── 修改 ───────────── */

	/**
	 * product-update 的開單前驗證（只讀）：fields 白名單、描述檢查、庫存開關都在核准關卡之前擋，不合規的請求不開核准單。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = self::plan_common( $input, true );
		return is_wp_error( $plan ) ? $plan : ( YSCartProductForm::status_problem( (int) ( $input['product_id'] ?? 0 ) ) ?? true );
	}

	/**
	 * product-update：只改指定欄位（價格、庫存、狀態、類型、規格各有專用工具）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$product = self::load_checked( $input );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$plan = self::plan_update( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$media = self::resolve_media( $input );
		if ( is_wp_error( $media ) ) {
			return $media;
		}
		if ( [] === $plan['changes'] && [] === $media ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '沒有要改的欄位。' );
		}
		$id      = (int) $product->id;
		$changes = $plan['changes'];
		$result  = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $id, $changes, $media ) {
				$res = YSCartProductForm::submit(
					$s,
					$id,
					$changes,
					static function ( YSCartForm $form ) use ( $id, $changes, $media ) {
						if ( (string) $id !== (string) $form->value( 'product_id' ) ) {
							return new \WP_Error( 'ys_mcp_yscart_form_missing', '後台編輯頁開的不是這個商品。' );
						}
						$ok = YSCartFormOps::apply( $form, $changes, null, self::HIDDEN_OK );
						return is_wp_error( $ok ) ? $ok : self::apply_media( $form, $media );
					}
				);
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$res['readback'] = '1' === ( $res['query']['updated'] ?? '' ) ? YSCartFormOps::readback( $s, self::edit_path( $id ), self::MATCH, $changes ) : null;
				return $res;
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$halt = null;
		if ( '1' !== ( $result['query']['updated'] ?? '' ) || $id !== (int) ( $result['query']['id'] ?? 0 ) ) {
			// 1.4.0 複審 D2 L5-7：YS CART 停在半路（商品本體可能已經存了）不當成拒絕：下面照存好的路徑先讀回再檢查，再回 ys_mcp_yscart_uncertain。
			$halt = self::form_halt( $result );
			if ( null === $halt ) {
				return YSCartFormOps::refused( $result['notices'], '修改商品', 'YS CART 沒有儲存這次修改。' );
			}
		}
		// 1.4.7：商品已經存了，先標記要清的頁面：下面描述被換回、或 YS CART 停在半路而回錯誤時也要清。
		YSCartPageCache::product( $id, $product );
		// 1.4.0 複審 D1：實際存下的描述、短描述再檢查一次會讀資料的短代碼，有就換回寫入前的值（讀回核對、清商品頁快取）。
		$old = [];
		foreach ( YSCartWriteTools::RECHECK_FIELDS as $field ) {
			if ( array_key_exists( $field, $changes ) ) {
				$old[ $field ] = (string) ( $product->{$field} ?? '' );
			}
		}
		$recheck = [] === $old ? null : YSCartWriteTools::recheck_saved( $id, $old, $changes, '商品 #' . $id );
		if ( null !== $recheck ) {
			$rest = array_diff( array_keys( $changes ), array_keys( $old ) );
			$tail = ( [] === $rest && [] === $media ? '' : '這次其他欄位（' . implode( '、', array_slice( array_merge( $rest, [] === $media ? [] : [ 'image／gallery' ] ), 0, 10 ) ) . '）的修改' . ( null === $halt ? '已經存了' : '可能已經存了' ) . '，沒有還原，請用 yscart-product-get 確認。' )
				. ( null === $halt ? '' : 'YS CART 這次送出停在半路（' . mb_substr( $halt['text'], 0, 60 ) . '），其他部分可能只寫了一部分，請先重讀核對，不要直接再送一次。' ) . $result['short'];
			return '' === $tail ? $recheck : new \WP_Error( $recheck->get_error_code(), $recheck->get_error_message() . $tail, $recheck->get_error_data() );
		}
		if ( null !== $halt ) {
			return self::halt_error( $halt, '修改商品', 'yscart-product-get（頁籤用 yscart-product-tabs-get）', $result['short'] );
		}
		$payload = self::payload( $id );
		// YS CART 3.0.5 起，庫存可能為了不蓋掉存檔期間的訂單扣量而沒有套用（其他欄位照存）：不算失敗、不重送，另外回報。
		$stock               = self::stock_unapplied( $changes, $result['query'], (string) ( $result['html'] ?? '' ), isset( $payload['stock_qty'] ) ? (int) $payload['stock_qty'] : null );
		$payload['changed']  = null === $stock ? array_keys( $changes ) : array_values( array_diff( array_keys( $changes ), [ 'stock_qty' ] ) );
		$readback            = YSCartDescriptionReadback::apply( is_array( $result['readback'] ?? null ) ? $result['readback'] : null, $id, $changes ); // 描述看資料庫（表單顯示值不準）。
		unset( $readback['lists'] ); // 1.5.0：只給設定比對用。
		$payload['readback'] = null === $stock || ! is_array( $readback ) ? $readback : self::readback_without_stock( $readback );
		$payload['warnings'] = array_merge( (array) ( $plan['warnings'] ?? [] ), self::redirect_warnings( $result['query'] ), array_filter( [ $result['short'] ] ) );
		$payload['media']    = self::media_report( $media );
		$log                 = [ 'fields' => $payload['changed'] ];
		if ( null !== $stock ) {
			$stock['message']         = self::stock_message( $stock['message'], $payload['changed'], array_keys( $payload['media'] ), (array) $payload['readback'] );
			$payload['warnings'][]    = $stock['message'];
			$payload['stock']         = $stock;
			$log['stock_not_applied'] = [
				'requested' => $stock['requested'],
				'current'   => $stock['current'],
			];
		}
		self::log( $id, '修改商品', $log );
		return $payload;
	}

	/**
	 * 修改商品要改的表單欄位（只讀；product-update 與 1.4.0 批次上架共用）：白名單、檢查、庫存開關（manage_stock）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{changes: array<string, mixed>}|\WP_Error
	 */
	public static function plan_update( array $input ) {
		$plan = self::plan_common( $input, true );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( array_key_exists( 'manage_stock', $input ) && false === $input['manage_stock'] ) {
			$plan['changes']['stock_qty'] = -1;
		}
		return $plan;
	}

	/* ───────────── 規格 ───────────── */

	/**
	 * product-variants-update 的驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_variants( $input = null ) {
		$plan = self::plan_variants( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : ( YSCartProductForm::status_problem( (int) $plan['product']->id ) ?? true );
	}

	/**
	 * product-variants-update 的預覽：每個規格改前改後、新增、刪除。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_variants( $input = null ) {
		$plan = self::plan_variants( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$rows  = [ [ 'label' => __( '商品', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 商品 ID 2: 商品名稱 */ __( '#%1$s「%2$s」', 'ys-mcp' ), (int) $plan['product']->id, (string) $plan['product']->title ) ] ];
		$parts = [];
		foreach ( $plan['update'] as $vid => $fields ) {
			$cur = $plan['current'][ $vid ];
			foreach ( $fields as $k => $v ) {
				$rows[] = [
					'label' => sprintf( /* translators: 1: 規格 ID 2: 規格名稱 3: 欄位 */ __( '規格 #%1$s「%2$s」 %3$s', 'ys-mcp' ), $vid, (string) $cur->label, self::variant_label( $k ) ),
					'value' => YSCartFormOps::show( $cur->{$k} ?? null ) . ' → ' . YSCartFormOps::show( $v ),
					'tone'  => 'warning',
				];
			}
			$parts[] = sprintf( /* translators: %s: 規格 ID */ __( '改規格 #%s', 'ys-mcp' ), $vid );
		}
		foreach ( $plan['add'] as $i => $v ) {
			$rows[]  = [
				'label' => __( '新增規格', 'ys-mcp' ),
				'value' => sprintf(
					/* translators: 1: 屬性組合 2: 價格 3: 特價（後面可能接期間） 4: 庫存 5: 重量、成本（可能是空的） */
					in_array( $i, $plan['same_price'], true ) ? __( '%1$s：價格同商品 %2$s、特價 %3$s、庫存 %4$s%5$s', 'ys-mcp' ) : __( '%1$s：價格 %2$s、特價 %3$s、庫存 %4$s%5$s', 'ys-mcp' ),
					self::attr_text( (array) $v['attributes'] ),
					YSCartFormOps::show( $v['price'] ?? null ),
					YSCartFormOps::show( $v['sale_price'] ?? null ) . YSCartImportNew::period( $v ),
					YSCartFormOps::show( $v['stock_qty'] ?? -1 ),
					YSCartImportNew::extras( $v )
				),
				'tone'  => 'warning',
			];
			$parts[] = sprintf( /* translators: %s: 屬性組合 */ __( '新增 %s', 'ys-mcp' ), self::attr_text( (array) $v['attributes'] ) );
		}
		foreach ( $plan['delete'] as $vid ) {
			$rows[]  = [
				'label' => __( '刪除規格', 'ys-mcp' ),
				'value' => sprintf( /* translators: 1: 規格 ID 2: 規格名稱 */ __( '#%1$s「%2$s」（被訂閱引用時 YS CART 會改成停用保留）', 'ys-mcp' ), $vid, (string) $plan['current'][ $vid ]->label ),
				'tone'  => 'danger',
			];
			$parts[] = sprintf( /* translators: %s: 規格 ID */ __( '刪除規格 #%s', 'ys-mcp' ), $vid );
		}
		return [
			'summary'  => sprintf( /* translators: 1: 商品 ID 2: 改了什麼 */ __( '商品 #%1$s：%2$s', 'ys-mcp' ), (int) $plan['product']->id, implode( __( '；', 'ys-mcp' ), $parts ) ),
			'rows'     => $rows,
			'warnings' => [ __( '規格價格會直接影響顧客付的錢；刪除規格後，購物車裡的這個規格會失效。', 'ys-mcp' ) ],
		];
	}

	/**
	 * product-variants-update：新增、修改、刪除規格（走商品編輯表單）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_variants( $input = null ) {
		$plan = self::plan_variants( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$id     = (int) $plan['product']->id;
		$result = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $id, $plan ) {
				return YSCartProductForm::submit(
					$s,
					$id,
					[],
					static function ( YSCartForm $form ) use ( $id, $plan ) {
						if ( (string) $id !== (string) $form->value( 'product_id' ) ) {
							return new \WP_Error( 'ys_mcp_yscart_form_missing', '後台編輯頁開的不是這個商品。' );
						}
						return self::apply_variant_plan( $form, $plan );
					}
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( '1' !== ( $result['query']['updated'] ?? '' ) ) {
			// 1.4.0 複審 D2 L5-7：YS CART 停在半路（規格可能已經寫了一部分）不當成拒絕。規格欄位不跑短代碼，不用讀回再檢查。
			$halt = self::form_halt( $result );
			if ( null !== $halt ) {
				YSCartPageCache::product( $id ); // 1.4.7：可能已經寫了一部分，照樣清。
				return self::halt_error( $halt, '修改規格', 'yscart-product-get（看 variants）', $result['short'] );
			}
			return YSCartFormOps::refused( $result['notices'], '修改規格', 'YS CART 沒有儲存這次規格修改。' );
		}
		$warnings = array_merge( self::redirect_warnings( $result['query'] ), array_filter( [ $result['short'] ] ) );
		$payload  = self::payload( $id );
		$payload['warnings'] = $warnings;
		$payload['summary']  = [
			'updated' => array_keys( $plan['update'] ),
			'added'   => count( $plan['add'] ),
			'deleted' => $plan['delete'],
		];
		self::log( $id, '修改規格', $payload['summary'] );
		YSCartPageCache::product( $id );
		return $payload;
	}

	/* ───────────── 庫存 ───────────── */

	/**
	 * product-stock-update：用結帳同一組原子條件加減庫存。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_stock( $input = null ) {
		$plan = self::plan_stock( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$id      = $plan['product_id'];
		$vid     = $plan['variant_id'];
		$current = $plan['current'];
		$delta   = $plan['delta'];
		if ( 0 === $delta ) {
			return [
				'product_id' => $id,
				'variant_id' => $vid ?: null,
				'stock_qty'  => $current,
				'changed'    => false,
			];
		}
		$had = self::available( $id, $vid );
		if ( $delta < 0 ) {
			$ok = $vid > 0 ? YSProduct::reduce_variant_stock( $vid, abs( $delta ) ) : YSProduct::reduce_stock( $id, abs( $delta ) );
		} else {
			$ok = $vid > 0 ? YSProduct::restore_variant_stock( $vid, $delta ) : YSProduct::restore_stock( $id, $delta );
		}
		$row   = $vid > 0 ? null : self::fresh_product( $id );
		$after = $vid > 0 ? self::variant_stock( $id, $vid ) : ( null === $row ? null : (int) ( $row->stock_qty ?? -1 ) ); // null＝讀不到。
		if ( ! $ok && null === $after ) {
			return YSCartFormOps::unread_error( '調整庫存', [], 'YS CART 回報沒有更新，現在的庫存也讀不到。', '請先用 yscart-product-get（product_id=' . $id . '）看現在的庫存：已經是要的就不用再送；還是原來的再送一次。' );
		}
		if ( ! $ok ) {
			return new \WP_Error( 'ys_mcp_yscart_write_refused', 'YS CART 沒有更新庫存（可能剛好被買到不夠減，或庫存不在管理中）。現在的庫存是 ' . $after . '。' );
		}
		self::log( $id, '調整庫存', [ 'variant_id' => $vid, 'delta' => $delta, 'before' => $current, 'after' => $after ] );
		YSCartPageCache::stock( $id, $had, self::available( $id, $vid ) );
		$out = [
			'product_id' => $id,
			'variant_id' => $vid ?: null,
			'before'     => $current,
			'delta'      => $delta,
			'stock_qty'  => $after,
			'changed'    => true,
			'note'       => '用結帳同一組原子條件加減（不會覆蓋同時間顧客下單扣掉的數量）。',
		];
		if ( null === $after ) {
			$out['warnings'] = [ '庫存已經加減好了，不要再送一次；只是讀不到現在的數量，請用 yscart-product-get 看。' ]; // 1.4.8：之前回 -1（不管理庫存）。
		}
		return $out;
	}

	/**
	 * 庫存調整的檢查與要加減的數量（只讀；product-stock-update 與 1.4.0 批次上架共用）。
	 * 不夠減的檢查也在這裡（寫入時 YS CART 的原子條件會再擋一次）。
	 *
	 * @param array<string, mixed> $input product_id、variant_id、mode、delta、quantity、expected_stock。
	 * @return array{product_id: int, variant_id: int, current: int, delta: int}|\WP_Error
	 */
	public static function plan_stock( array $input ) {
		$id      = (int) ( $input['product_id'] ?? 0 );
		$product = $id > 0 ? YSProduct::find( $id ) : null;
		if ( ! $product || 'trash' === (string) ( $product->status ?? '' ) ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個商品（或在垃圾桶裡）。' );
		}
		$vid     = (int) ( $input['variant_id'] ?? 0 );
		$variant = YSProduct::is_variant_managed_type( (string) $product->type );
		if ( $variant && $vid <= 0 ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '多規格商品的庫存在各規格上，要給 variant_id（yscart-product-get 的 variants）。' );
		}
		if ( ! $variant && $vid > 0 ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '這不是多規格商品，不要給 variant_id。' );
		}
		$current = $vid > 0 ? self::variant_stock( $id, $vid ) : (int) ( $product->stock_qty ?? -1 );
		if ( null === $current ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', "規格 #{$vid} 不屬於商品 #{$id}。" );
		}
		if ( -1 === $current ) {
			return new \WP_Error( 'ys_mcp_yscart_stock_unmanaged', '這個' . ( $vid > 0 ? '規格' : '商品' ) . '沒有管理庫存（-1）。要開始管理庫存請用 ' . ( $vid > 0 ? 'yscart-product-variants-update 的 stock_qty' : 'yscart-product-update 的 manage_stock 與 initial_stock' ) . '（後台同一條路）。' );
		}
		$mode = (string) ( $input['mode'] ?? 'adjust' );
		if ( 'set' === $mode ) {
			if ( ! isset( $input['quantity'], $input['expected_stock'] ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', 'mode=set 要給 quantity 與 expected_stock（讀到的現值）。' );
			}
			if ( (int) $input['expected_stock'] !== $current ) {
				return new \WP_Error( 'ys_mcp_yscart_content_changed', "庫存現在是 {$current}，和 expected_stock 不同（可能剛有人下單）。請重讀後再決定。" );
			}
			$delta = (int) $input['quantity'] - $current;
		} else {
			if ( ! isset( $input['delta'] ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', 'mode=adjust 要給 delta（正數加、負數減）。' );
			}
			$delta = (int) $input['delta'];
		}
		if ( $delta < 0 && $current + $delta < 0 ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "庫存不夠減（現在 {$current}，要減 " . abs( $delta ) . '）。' );
		}
		return [
			'product_id' => $id,
			'variant_id' => $vid,
			'current'    => $current,
			'delta'      => $delta,
		];
	}

	/* ───────────── 上下架、複製、垃圾桶 ───────────── */

	/**
	 * product-status-update：上架（publish）或改回草稿（draft），走列表批次表單。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_status( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$id      = (int) ( $input['product_id'] ?? 0 );
		$status  = (string) ( $input['status'] ?? '' );
		$product = $id > 0 ? YSProduct::find( $id ) : null;
		if ( ! $product || 'trash' === (string) $product->status ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個商品（或在垃圾桶裡）。' );
		}
		if ( ! in_array( $status, [ 'publish', 'draft' ], true ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'status 只能是 publish（上架）或 draft（下架成草稿）。其他狀態（隱藏、私人、排程）用後台編輯頁。' );
		}
		$before = (string) $product->status;
		$was    = clone $product;
		$result = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $id, $status ) {
				return YSCartFormOps::submit_form(
					$s,
					'admin.php?page=' . YSCartEnv::PAGE_PRODUCTS,
					[ 'has_field' => '_ys_ec_product_bulk_nonce' ],
					static function ( YSCartForm $form ) use ( $id, $status ) {
						$form->remove( 'product_ids[]' );
						$form->add( 'product_ids[]', (string) $id );
						if ( ! $form->has( 'ys_ec_product_bulk_action' ) ) {
							$form->add( 'ys_ec_product_bulk_action', $status );
							return true;
						}
						return $form->set( 'ys_ec_product_bulk_action', $status );
					},
					null
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$now = self::reread( $id, '改商品 #' . $id . ' 的狀態', $result['notices'] );
		if ( is_wp_error( $now ) ) {
			return $now;
		}
		$after = (string) ( $now->status ?? '' );
		if ( $after !== $status ) {
			return YSCartFormOps::refused( $result['notices'], '改商品狀態', "YS CART 沒有把商品改成 {$status}。", "商品現在是 {$after}。" );
		}
		self::log( $id, '改商品狀態', [ 'before' => $before, 'after' => $after ] );
		YSCartPageCache::product( $id, $was );
		return [
			'product_id' => $id,
			'before'     => $before,
			'status'     => $after,
		];
	}

	/**
	 * product-status-update 這一次是不是一定要核准（approval_when 回呼）：上架（publish）一律要。
	 * 商品先用 product-create 存成草稿（價格不用核准），上架才讓顧客看得到、買得到，所以價格在上架這一步給管理員看。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function status_approval_when( $input = null ): bool {
		return 'draft' !== (string) ( ( is_array( $input ) ? $input : [] )['status'] ?? '' );
	}

	/**
	 * product-status-update 的驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_status( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$p      = self::fresh_product( (int) ( $input['product_id'] ?? 0 ) );
		$status = (string) ( $input['status'] ?? '' );
		if ( ! $p || 'trash' === (string) $p->status ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個商品（或在垃圾桶裡）。' );
		}
		if ( ! in_array( $status, [ 'publish', 'draft' ], true ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'status 只能是 publish（上架）或 draft（下架成草稿）。' );
		}
		return true;
	}

	/**
	 * product-status-update 的核准單預覽：上架時列出價格、特價與各規格價格。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_status( $input = null ) {
		$ok = self::validate_status( $input );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$p      = self::fresh_product( (int) $input['product_id'] );
		$status = (string) $input['status'];
		$rows   = 'publish' === $status
			? self::publish_preview_rows( $p, 'variable' === (string) ( $p->type ?? '' ) ? self::variant_rows( (int) $p->id ) : [] )
			: [ [ 'label' => __( '商品', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 商品 ID 2: 商品名稱 */ __( '#%1$s「%2$s」', 'ys-mcp' ), (int) $p->id, (string) $p->title ) ] ];
		$rows[] = [ 'label' => __( '狀態', 'ys-mcp' ), 'value' => (string) $p->status . ' → ' . $status, 'tone' => 'publish' === $status ? 'danger' : 'warning' ];
		return [
			'summary'  => sprintf( /* translators: 1: 商品 ID 2: 商品名稱 */ 'publish' === $status ? __( '上架商品 #%1$s「%2$s」', 'ys-mcp' ) : __( '改回草稿商品 #%1$s「%2$s」', 'ys-mcp' ), (int) $p->id, (string) $p->title ),
			'rows'     => $rows,
			'warnings' => 'publish' === $status ? [ __( '上架後顧客立刻看得到、買得到，會用上面的價格結帳。請確認價格正確再核准。', 'ys-mcp' ) ] : [ __( '改回草稿後前台看不到、不能買。', 'ys-mcp' ) ],
		];
	}

	/**
	 * 上架預覽的價格列（純函式，方便測試）：商品、價格、特價（含期間）、各規格價格。
	 *
	 * @param object             $p        商品。
	 * @param array<int, object> $variants 規格列（多規格商品）。
	 * @return array<int, array{label: string, value: string, tone?: string}>
	 */
	public static function publish_preview_rows( object $p, array $variants ): array {
		$rows = [
			[ 'label' => __( '商品', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 商品 ID 2: 商品名稱 3: 商品類型 */ __( '#%1$s「%2$s」（%3$s）', 'ys-mcp' ), (int) ( $p->id ?? 0 ), (string) ( $p->title ?? '' ), (string) ( $p->type ?? '' ) ) ],
		];
		$sale = (string) ( $p->sale_price ?? '' );
		$from = (string) ( $p->sale_price_from ?? '' );
		$to   = (string) ( $p->sale_price_to ?? '' );
		$span = '' !== $from && '' !== $to ? sprintf( /* translators: 1: 開始 2: 結束 */ __( '%1$s ～ %2$s', 'ys-mcp' ), $from, $to ) : $from . $to;
		if ( [] === $variants ) {
			$rows[] = [ 'label' => __( '價格', 'ys-mcp' ), 'value' => YSCartFormOps::show( $p->price ?? null ), 'tone' => 'warning' ];
			$rows[] = [ 'label' => __( '特價', 'ys-mcp' ), 'value' => '' !== $sale && '' !== $span ? sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), YSCartFormOps::show( $sale ), $span ) : YSCartFormOps::show( '' !== $sale ? $sale : null ), 'tone' => 'warning' ];
			return $rows;
		}
		foreach ( array_slice( $variants, 0, 50 ) as $v ) {
			$vsale  = (string) ( $v->sale_price ?? '' );
			$rows[] = [
				'label' => sprintf( /* translators: 1: 規格 ID 2: 規格名稱 */ __( '規格 #%1$s %2$s', 'ys-mcp' ), (int) ( $v->id ?? 0 ), (string) ( $v->label ?? '' ) ),
				'value' => sprintf( /* translators: 1: 價格 2: 特價 */ __( '價格 %1$s、特價 %2$s', 'ys-mcp' ), YSCartFormOps::show( $v->price ?? null ), YSCartFormOps::show( '' !== $vsale ? $vsale : null ) ),
				'tone'  => 'warning',
			];
		}
		if ( count( $variants ) > 50 ) {
			$rows[] = [ 'label' => __( '規格', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 規格數 */ __( '…共 %s 個規格，只列前 50 個', 'ys-mcp' ), count( $variants ) ), 'tone' => 'warning' ];
		}
		return $rows;
	}

	/**
	 * product-duplicate：按編輯頁的「複製」連結（成品是草稿、SKU 清空）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function duplicate( $input = null ) {
		$id  = (int) ( ( is_array( $input ) ? $input : [] )['product_id'] ?? 0 );
		$res = self::follow_link( self::edit_path( $id ), [ 'action' => 'duplicate', 'id' => (string) $id ] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$query = YSCartAdmin::query_args( $res['final_url'] );
		$new   = (int) ( $query['id'] ?? 0 );
		if ( '1' !== ( $query['duplicated'] ?? '' ) || $new <= 0 || $new === $id ) {
			return YSCartFormOps::refused( $res['notices'], '複製商品', 'YS CART 沒有複製這個商品。' );
		}
		self::log( $new, '複製商品', [ 'from' => $id ] );
		$payload                    = self::payload( $new );
		$payload['duplicated_from'] = $id;
		return $payload;
	}

	/**
	 * product-trash 的驗證與預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_trash( $input = null ) {
		$p = self::fresh_product( (int) ( ( is_array( $input ) ? $input : [] )['product_id'] ?? 0 ) );
		if ( ! $p ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個商品。' );
		}
		return 'trash' === (string) $p->status ? new \WP_Error( 'ys_mcp_yscart_trashed', '這個商品已經在垃圾桶裡。' ) : true;
	}

	/**
	 * product-trash 預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_trash( $input = null ) {
		$ok = self::validate_trash( $input );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$p = self::fresh_product( (int) $input['product_id'] );
		return [
			'summary'  => sprintf( /* translators: 1: 商品 ID 2: 商品名稱 */ __( '把商品 #%1$s「%2$s」丟進垃圾桶（前台立刻下架，可以還原）', 'ys-mcp' ), (int) $p->id, (string) $p->title ),
			'rows'     => [
				[ 'label' => __( '商品', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 商品 ID 2: 商品名稱 */ __( '#%1$s「%2$s」', 'ys-mcp' ), (int) $p->id, (string) $p->title ) ],
				[ 'label' => __( '狀態', 'ys-mcp' ), 'value' => (string) $p->status . ' → trash', 'tone' => 'danger' ],
			],
			'warnings' => [ __( '顧客購物車裡的這個商品會失效。', 'ys-mcp' ) ],
		];
	}

	/**
	 * product-trash：按編輯頁的「刪除」連結（YS CART 的刪除＝丟垃圾桶）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function trash( $input = null ) {
		$ok = self::validate_trash( $input );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$id  = (int) $input['product_id'];
		$was = self::fresh_product( $id );
		$res = self::follow_link( self::edit_path( $id ), [ 'action' => 'delete', 'id' => (string) $id ] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$now = self::reread( $id, '把商品 #' . $id . ' 丟進垃圾桶', $res['notices'] );
		if ( is_wp_error( $now ) ) {
			return $now;
		}
		$after = (string) ( $now->status ?? '' );
		if ( 'trash' !== $after ) {
			return YSCartFormOps::refused( $res['notices'], '把商品丟進垃圾桶', 'YS CART 沒有把商品丟進垃圾桶。' );
		}
		self::log( $id, '商品丟垃圾桶', [] );
		YSCartPageCache::product( $id, $was );
		return [
			'product_id' => $id,
			'status'     => 'trash',
		];
	}

	/**
	 * product-restore：垃圾桶列表的「還原」連結（還原成草稿）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function restore( $input = null ) {
		$id = (int) ( ( is_array( $input ) ? $input : [] )['product_id'] ?? 0 );
		$p  = self::fresh_product( $id );
		if ( ! $p || 'trash' !== (string) $p->status ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '這個商品不在垃圾桶裡。' );
		}
		$res = self::follow_link( self::trash_path( $p ), [ 'action' => 'restore', 'id' => (string) $id ] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$now = self::reread( $id, '還原商品 #' . $id, $res['notices'] );
		if ( is_wp_error( $now ) ) {
			return $now;
		}
		$after = (string) ( $now->status ?? '' );
		if ( 'trash' === $after || '' === $after ) {
			return YSCartFormOps::refused( $res['notices'], '還原商品', 'YS CART 沒有還原這個商品。' );
		}
		self::log( $id, '還原商品', [ 'status' => $after ] );
		YSCartPageCache::product( $id );
		return [
			'product_id' => $id,
			'status'     => $after,
		];
	}

	/**
	 * product-delete 的驗證：只刪垃圾桶裡的。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_delete( $input = null ) {
		$p = self::fresh_product( (int) ( ( is_array( $input ) ? $input : [] )['product_id'] ?? 0 ) );
		if ( ! $p ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個商品。' );
		}
		return 'trash' !== (string) $p->status ? new \WP_Error( 'ys_mcp_invalid_input', '永久刪除只能刪垃圾桶裡的商品；先用 yscart-product-trash。' ) : true;
	}

	/**
	 * product-delete 預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_delete( $input = null ) {
		$ok = self::validate_delete( $input );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$p = self::fresh_product( (int) $input['product_id'] );
		return [
			'summary'  => sprintf( /* translators: 1: 商品 ID 2: 商品名稱 */ __( '永久刪除商品 #%1$s「%2$s」（不能復原）', 'ys-mcp' ), (int) $p->id, (string) $p->title ),
			'rows'     => [ [ 'label' => __( '商品', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 商品 ID 2: 商品名稱 3: 商品類型 */ __( '#%1$s「%2$s」（%3$s）', 'ys-mcp' ), (int) $p->id, (string) $p->title, (string) $p->type ), 'tone' => 'danger' ] ],
			'warnings' => [ __( '刪除後商品、規格、屬性、分類關聯都會消失；還被訂閱引用的商品 YS CART 會拒絕刪除。歷史訂單保留自己的品項快照。', 'ys-mcp' ) ],
		];
	}

	/**
	 * product-delete：垃圾桶列表的「永久刪除」連結。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$ok = self::validate_delete( $input );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$id  = (int) $input['product_id'];
		$p   = self::fresh_product( $id );
		$res = self::follow_link( self::trash_path( $p ), [ 'action' => 'force_delete', 'id' => (string) $id ] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$now = self::reread( $id, '永久刪除商品 #' . $id, $res['notices'] );
		if ( is_wp_error( $now ) ) {
			return $now;
		}
		if ( null !== $now ) {
			return YSCartFormOps::refused( $res['notices'], '永久刪除商品', 'YS CART 沒有刪除這個商品。' );
		}
		self::log( $id, '永久刪除商品', [ 'title' => (string) $p->title ] );
		return [
			'product_id' => $id,
			'deleted'    => true,
		];
	}

	/* ───────────── 內部：計畫 ───────────── */

	/**
	 * 新增與修改共用的欄位計畫（具名參數＋fields 原始欄位＋分類）。
	 *
	 * @param array<string, mixed> $input  輸入。
	 * @param bool                 $update 是否是修改（修改時擋價格、庫存等）。
	 * @return array{changes: array<string, mixed>}|\WP_Error
	 */
	private static function plan_common( array $input, bool $update ) {
		$changes = [];
		foreach ( self::TYPED as $param => $field ) {
			if ( array_key_exists( $param, $input ) ) {
				$changes[ $field ] = $input[ $param ];
			}
		}
		if ( ! $update ) {
			$title = trim( (string) ( $input['title'] ?? '' ) );
			if ( '' === $title ) {
				return new \WP_Error( 'ys_mcp_invalid_input', '新增商品要給 title。' );
			}
		}
		if ( array_key_exists( 'category_ids', $input ) ) {
			$changes['category_ids[]'] = array_map( 'strval', array_map( 'intval', (array) $input['category_ids'] ) );
		}
		if ( $update && array_key_exists( 'manage_stock', $input ) && true === $input['manage_stock'] ) {
			if ( ! isset( $input['initial_stock'] ) || (int) $input['initial_stock'] < 0 ) {
				return new \WP_Error( 'ys_mcp_invalid_input', 'manage_stock=true 要給 initial_stock（0 以上；只在目前沒有管理庫存時用）。' );
			}
			$p = self::fresh_product( (int) ( $input['product_id'] ?? 0 ) );
			if ( $p && -1 !== (int) ( $p->stock_qty ?? -1 ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', '這個商品已經在管理庫存；改數量用 yscart-product-stock-update。' );
			}
			$changes['stock_qty'] = (int) $input['initial_stock'];
		}
		foreach ( (array) ( $input['fields'] ?? [] ) as $name => $value ) {
			$name = (string) $name;
			if ( ! in_array( $name, self::UPDATE_FIELDS, true ) ) {
				return new \WP_Error( 'ys_mcp_yscart_field_not_allowed', "「{$name}」不在 product-create／product-update 的 fields 白名單（只收：" . implode( '、', self::UPDATE_FIELDS ) . '）。價格用 yscart-product-price-update、規格用 yscart-product-variants-update、庫存用 yscart-product-stock-update、上下架用 yscart-product-status-update、圖片用 image／gallery 參數；訂閱、下載、稅別、贈品、加購、數位檔、add-on 等其他欄位請到 YS CART 後台修改。' );
			}
			if ( ! $update && in_array( $name, [ 'status', 'publish_at', 'unpublish_at', 'save_draft' ], true ) ) {
				return new \WP_Error( 'ys_mcp_yscart_field_not_allowed', '新增的商品一律是草稿；上架用 yscart-product-status-update。' );
			}
			$changes[ $name ] = $value;
		}
		// 修改時的舊值（描述與其他欄位的檢查都跟舊值比：原本就有的只警告）。
		$before = $update ? self::fresh_product( (int) ( $input['product_id'] ?? 0 ) ) : null;
		// 描述檢查放在合併 fields 之後：fields 裡的 description 也要過（不能繞過具名參數的檢查）。
		if ( isset( $changes['description'] ) ) {
			if ( ! is_scalar( $changes['description'] ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', 'description 要是字串。' );
			}
			$bad = YSCartWriteTools::description_violations( (string) $changes['description'] );
			if ( [] !== $bad ) {
				return new \WP_Error( 'ys_mcp_yscart_description_rejected', sprintf( /* translators: %s: 不收的內容代號 */ __( '描述裡有不收的內容：%s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $bad ) ) );
			}
			// 1.4.0：會讀資料的短代碼（jet_engine、acf…）：新出現的拒收（修改時原本描述裡就有的照收）。
			$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_document( (string) $changes['description'], $before ? (string) ( $before->description ?? '' ) : '', 'description' );
			if ( is_wp_error( $sc ) ) {
				return $sc;
			}
			$sc_warnings = array_values( array_map( 'strval', (array) $sc ) );
		}
		// 0.3.0-beta.9：描述以外的欄位（名稱、短描述、SEO、fields 裡的其他欄位）也跑不安全 HTML 檢查（YSHtmlGuard，一律嚴格）。
		// 0.3.0-beta.12：每個欄位（第 1 層）不管鍵名都看危險網址（url_depth 1），只有 TEXT_FIELDS 不看（依據見常數）。
		// 1.4.0 複審：修改時帶舊值（比照 YSCartWriteTools 的短描述）——舊短描述、SEO 本來就有 jet_engine 的商品，
		// 改別的欄位或批次上架重匯同樣的值不會整筆拒收；新出現的照擋。
		$rest   = array_diff_key( $changes, [ 'description' => true ] );
		$prev   = $before ? self::before_values( $before, array_keys( $rest ) ) : null;
		$unsafe = YSHtmlGuard::check_value( $rest, $prev, 'fields', false, 1, array_map( static fn( string $k ): array => [ $k ], self::TEXT_FIELDS ) );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		return [
			'changes'  => $changes,
			// 原本就有的會讀資料短代碼、不安全 HTML（照收並警告）。
			'warnings' => array_values( array_unique( array_merge( $sc_warnings ?? [], array_map( 'strval', (array) $unsafe ) ) ) ),
		];
	}

	/**
	 * 修改前的舊值，鍵是表單欄位名（給不安全 HTML／短代碼檢查比對「原本就有」）。
	 *
	 * YSProduct::find() 回 ys_ec_products 的整列：名稱、短描述、SEO、OG、SKU 這些欄位名和表單相同。
	 * 只有兩個多選欄位不同（依據：測試站 YS CART 3.0.2.1 YSProductAdmin 存檔）：表單 category_ids[] 存成 JSON 陣列欄 category_ids，
	 * robots_directives[] 存成逗號串接的 robots_directives（sanitize_robots_directives()）。對不到的欄位回 null（＝沒有舊值，照新值嚴格檢查）。
	 *
	 * @param object             $before 商品資料列。
	 * @param array<int, string> $fields 表單欄位名。
	 * @return array<string, mixed>
	 */
	private static function before_values( object $before, array $fields ): array {
		$out = [];
		foreach ( $fields as $field ) {
			if ( 'category_ids[]' === $field ) {
				$ids           = json_decode( (string) ( $before->category_ids ?? '' ), true );
				$out[ $field ] = is_array( $ids ) ? array_values( array_map( 'strval', $ids ) ) : [];
			} elseif ( 'robots_directives[]' === $field ) {
				$raw           = trim( (string) ( $before->robots_directives ?? '' ) );
				$out[ $field ] = '' === $raw ? [] : array_values( array_map( 'trim', explode( ',', $raw ) ) );
			} else {
				$out[ $field ] = property_exists( $before, $field ) ? $before->{$field} : null;
			}
		}
		return $out;
	}

	/**
	 * 規格修改計畫（驗證、預覽、執行共用；只讀；1.4.0 起公開給批次上架）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function plan_variants( array $input ) {
		$product = self::load_checked( $input );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		if ( 'variable' !== (string) $product->type ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '只有多規格（variable）商品有規格。單一規格商品的價格用 yscart-product-price-update。' );
		}
		$current = [];
		foreach ( self::variant_rows( (int) $product->id ) as $row ) {
			$current[ (int) $row->id ] = $row;
		}
		$update = [];
		foreach ( (array) ( $input['update'] ?? [] ) as $item ) {
			$vid = (int) ( $item['variant_id'] ?? 0 );
			if ( ! isset( $current[ $vid ] ) ) {
				return new \WP_Error( 'ys_mcp_yscart_not_found', "規格 #{$vid} 不屬於這個商品（或已停用）。" );
			}
			$fields = [];
			foreach ( [ 'price', 'sale_price', 'cost_price', 'sku', 'sale_price_from', 'sale_price_to', 'weight' ] as $k ) {
				if ( array_key_exists( $k, $item ) ) {
					$fields[ $k ] = $item[ $k ];
				}
			}
			if ( array_key_exists( 'expected_price', $item ) && ! YSCartWriteTools::same_money( $item['expected_price'], YSCartEnv::money( $current[ $vid ]->price ) ) ) {
				return new \WP_Error( 'ys_mcp_yscart_content_changed', "規格 #{$vid} 的價格已經不是 expected_price（現在 " . YSCartEnv::money( $current[ $vid ]->price ) . '）。請重讀。' );
			}
			foreach ( [ 'price', 'sale_price', 'cost_price' ] as $money ) {
				$bad = array_key_exists( $money, $fields ) ? self::money_input_error( $fields[ $money ], "規格 #{$vid} 的 {$money}", YSCartEnv::money_decimals() ) : null;
				if ( null !== $bad ) {
					return $bad;
				}
				if ( array_key_exists( $money, $fields ) ) {
					// 檢查過位數後送正規化的值。
					$fields[ $money ] = self::money_form_value( $fields[ $money ], YSCartEnv::money_decimals() );
				}
			}
			if ( '' === ( $fields['price'] ?? null ) ) {
				return new \WP_Error( 'ys_mcp_yscart_price_required', "規格 #{$vid} 的價格不能清空（YS CART 會存成 0 元）。真的要 0 元請寫明 0。" ); // 1.4.8。
			}
			if ( [] === $fields ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "規格 #{$vid} 沒有要改的欄位（可改 price、sale_price、cost_price、sku、sale_price_from、sale_price_to、weight；庫存用 yscart-product-stock-update）。" );
			}
			$bad = YSCartSalePeriod::problem( $fields, "規格 #{$vid}「{$current[ $vid ]->label}」的", (array) $current[ $vid ] );
			if ( null !== $bad ) {
				return $bad;
			}
			// 0.3.0-beta.10：修改的規格欄位（sku 這類前台與信件看得到）也跑不安全 HTML 檢查，跟這個規格原本的值比。
			$old = [];
			foreach ( array_keys( $fields ) as $k ) {
				if ( property_exists( $current[ $vid ], $k ) ) {
					$old[ $k ] = $current[ $vid ]->{$k};
				}
			}
			// 0.3.0-beta.12：每個欄位不管鍵名都看危險網址（price、sku 這些鍵本來就不是純文字鍵，行為不變；寫明層數）。
			$unsafe = YSHtmlGuard::check_value( $fields, $old, "update[{$vid}]", false, 1 );
			if ( is_wp_error( $unsafe ) ) {
				return $unsafe;
			}
			$update[ $vid ] = $fields;
		}
		$delete = array_values( array_unique( array_map( 'intval', (array) ( $input['delete'] ?? [] ) ) ) );
		foreach ( $delete as $vid ) {
			if ( ! isset( $current[ $vid ] ) ) {
				return new \WP_Error( 'ys_mcp_yscart_not_found', "要刪的規格 #{$vid} 不屬於這個商品。" );
			}
			if ( isset( $update[ $vid ] ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "規格 #{$vid} 不能同時修改又刪除。" );
			}
		}
		$attrs = self::product_attributes( (int) $product->id );
		$base  = self::money_form_value( $product->price ?? null, YSCartEnv::money_decimals() );
		$add   = [];
		$same  = []; // 沒有給價格、用商品價格的是 add 的第幾個（預覽要寫出來）。
		foreach ( (array) ( $input['add'] ?? [] ) as $item ) {
			$map = (array) ( $item['attributes'] ?? [] );
			if ( [] === $map ) {
				return new \WP_Error( 'ys_mcp_invalid_input', '新增的規格要給 attributes（屬性名 → 值）。' );
			}
			foreach ( array_keys( $map ) as $name ) {
				if ( ! array_key_exists( (string) $name, $attrs ) ) {
					return new \WP_Error( 'ys_mcp_invalid_input', "這個商品沒有「{$name}」這個屬性（現有：" . implode( '、', array_keys( $attrs ) ) . '）。新增屬性請到後台編輯頁。' );
				}
			}
			if ( count( $map ) !== count( $attrs ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', '新增的規格要為每個屬性都給值：' . implode( '、', array_keys( $attrs ) ) . '。' );
			}
			// 新增規格的金額在計畫裡就檢查並正規化，核准畫面顯示的就是會送出的值。
			foreach ( [ 'price', 'sale_price', 'cost_price' ] as $money ) {
				if ( ! array_key_exists( $money, $item ) ) {
					continue;
				}
				$bad = self::money_input_error( $item[ $money ], "新增規格的 {$money}", YSCartEnv::money_decimals() );
				if ( null !== $bad ) {
					return $bad;
				}
				$item[ $money ] = self::money_form_value( $item[ $money ], YSCartEnv::money_decimals() );
			}
			$price = self::new_variant_problem( $item, self::attr_text( $map ) ) ?? self::new_variant_price( $item['price'] ?? null, $base, (string) ( $item['sale_price'] ?? '' ), self::attr_text( $map ) );
			if ( is_wp_error( $price ) ) {
				return $price;
			}
			if ( '' === (string) ( $item['price'] ?? '' ) ) {
				$same[] = count( $add );
			}
			$item['price'] = $price;
			$add[]         = $item;
		}
		if ( [] === $update && [] === $add && [] === $delete ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '沒有要改的規格（update、add、delete 至少一個）。' );
		}
		if ( count( $current ) + count( $add ) > self::MAX_VARIANTS ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '規格太多（上限 ' . self::MAX_VARIANTS . '）。' );
		}
		return [
			'product'    => $product,
			'current'    => $current,
			'attrs'      => $attrs,
			'update'     => $update,
			'add'        => $add,
			'same_price' => $same,
			'delete'     => $delete,
		];
	}

	/**
	 * 把規格計畫套到編輯表單上（1.4.0 起公開給批次上架）。
	 *
	 * @param YSCartForm           $form 表單。
	 * @param array<string, mixed> $plan 計畫。
	 * @return true|\WP_Error
	 */
	public static function apply_variant_plan( YSCartForm $form, array $plan ) {
		// 找出每個既有規格在表單上的列索引。
		$index = [];
		$max   = -1;
		foreach ( $form->names() as $name ) {
			if ( 1 === preg_match( '/^variants\[(\d+)\]\[id\]$/', $name, $m ) ) {
				$index[ (int) $form->value( $name ) ] = (int) $m[1];
			}
			if ( 1 === preg_match( '/^variants\[(\d+)\]\[/', $name, $m ) ) {
				$max = max( $max, (int) $m[1] );
			}
		}
		foreach ( array_merge( array_keys( $plan['update'] ), $plan['delete'] ) as $vid ) {
			if ( ! isset( $index[ $vid ] ) ) {
				return new \WP_Error( 'ys_mcp_yscart_form_missing', "後台編輯頁上沒有規格 #{$vid} 的列。" );
			}
		}
		foreach ( $plan['update'] as $vid => $fields ) {
			foreach ( $fields as $k => $v ) {
				$ok = $form->set( 'variants[' . $index[ $vid ] . '][' . $k . ']', $v );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
			}
		}
		foreach ( $plan['delete'] as $vid ) {
			$form->remove( 'variants[' . $index[ $vid ] . '][', true );
		}
		if ( [] !== $plan['delete'] ) {
			$ok = $form->set( 'ys_ec_variants_deleted', implode( ',', $plan['delete'] ) );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		if ( [] !== $plan['add'] ) {
			// 新值補進屬性的值清單（逗號分隔）。
			$attr_rows = [];
			foreach ( $form->names() as $name ) {
				if ( 1 === preg_match( '/^attributes\[(\d+)\]\[name\]$/', $name, $m ) ) {
					$attr_rows[ (string) $form->value( $name ) ] = (int) $m[1];
				}
			}
			$attrs = [];
			foreach ( $plan['attrs'] as $name => $values ) {
				$attrs[] = [
					'name'   => $name,
					'values' => $values,
				];
			}
			$rows = self::new_variant_rows( $attrs, $plan['add'], $attr_rows, $max + 1, 0, $form );
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			foreach ( $rows['fields'] as $name => $value ) {
				$ok = $form->set( $name, $value );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
			}
		}
		return true;
	}

	/**
	 * 新屬性列與新規格列的表單欄位。
	 *
	 * @param array<int, array<string, mixed>> $attributes 屬性（name、values、display_type）。
	 * @param array<int, array<string, mixed>> $variants   規格（attributes、price…）。
	 * @param array<string, int>               $attr_rows  既有屬性在表單上的列索引（修改時用）。
	 * @param int                              $start      新規格列的起始索引。
	 * @param int                              $attr_start 新屬性列的起始索引。
	 * @param YSCartForm|null                  $form       既有表單（修改時補屬性值）。
	 * @param string                           $base       商品的價格（money_form_value() 的結果；規格沒有給價格時用，見 new_variant_price()；1.4.8）。
	 * @return array{fields: array<string, mixed>, variants: array<int, mixed>}|\WP_Error
	 */
	private static function new_variant_rows( array $attributes, array $variants, array $attr_rows, int $start, int $attr_start, ?YSCartForm $form = null, string $base = '' ) {
		// 0.3.0-beta.9：規格屬性名稱、值與規格的欄位會顯示在前台的規格選擇器：跑不安全 HTML 檢查（一律嚴格）。
		// 0.3.0-beta.12：到規格的欄位值為止（根 0 → attributes／variants 1 → 第幾個 2 → 欄位 3 → 屬性值 4）不管鍵名都看危險網址
		// （url_depth 4），只有 VARIANT_TEXT_PATHS 不看。
		$unsafe = YSHtmlGuard::check_value(
			[
				'attributes' => $attributes,
				'variants'   => $variants,
			],
			null,
			'variants',
			false,
			4,
			self::VARIANT_TEXT_PATHS
		);
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$fields = [];
		$known  = [];
		$i      = $attr_start;
		foreach ( $attributes as $attr ) {
			$name   = trim( (string) ( $attr['name'] ?? '' ) );
			$values = array_values( array_filter( array_map( static fn( $v ) => trim( (string) $v ), (array) ( $attr['values'] ?? [] ) ), 'strlen' ) );
			if ( '' === $name || [] === $values ) {
				return new \WP_Error( 'ys_mcp_invalid_input', '每個屬性要有 name 與至少一個 values。' );
			}
			foreach ( $values as $v ) {
				if ( false !== strpos( $v, ',' ) ) {
					return new \WP_Error( 'ys_mcp_invalid_input', "屬性值不能有逗號（{$v}）。" );
				}
			}
			$known[ $name ] = $values;
			if ( null === $form ) {
				$fields[ "attributes[{$i}][name]" ]         = $name;
				$fields[ "attributes[{$i}][display_type]" ] = (string) ( $attr['display_type'] ?? 'pill' );
				$fields[ "attributes[{$i}][values]" ]       = implode( ',', $values );
				++$i;
			}
		}
		$rows = [];
		$j    = $start;
		$seen = [];
		foreach ( $variants as $v ) {
			$map = [];
			foreach ( (array) ( $v['attributes'] ?? [] ) as $k => $val ) {
				$map[ (string) $k ] = trim( (string) $val );
			}
			if ( [] !== array_diff( array_map( 'strval', array_keys( $known ) ), array_map( 'strval', array_keys( $map ) ) ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', '每個規格都要為所有屬性給值：' . implode( '、', array_keys( $known ) ) . '。' );
			}
			foreach ( $map as $k => $val ) {
				if ( ! isset( $known[ $k ] ) ) {
					return new \WP_Error( 'ys_mcp_invalid_input', "規格用了不存在的屬性「{$k}」。" );
				}
				if ( '' === $val || false !== strpos( $val, ',' ) ) {
					return new \WP_Error( 'ys_mcp_invalid_input', "屬性「{$k}」的值不正確。" );
				}
				if ( ! in_array( $val, $known[ $k ], true ) ) {
					if ( null === $form ) {
						return new \WP_Error( 'ys_mcp_invalid_input', "屬性「{$k}」沒有「{$val}」這個值（attributes 裡要列出）。" );
					}
					// 修改時：把新值補進表單上的屬性值清單。
					if ( ! isset( $attr_rows[ $k ] ) ) {
						return new \WP_Error( 'ys_mcp_yscart_form_missing', "後台編輯頁上沒有屬性「{$k}」。" );
					}
					$field              = 'attributes[' . $attr_rows[ $k ] . '][values]';
					$known[ $k ][]      = $val;
					$fields[ $field ]   = implode( ',', $known[ $k ] );
				}
			}
			$key = (string) wp_json_encode( $map, JSON_UNESCAPED_UNICODE );
			if ( isset( $seen[ $key ] ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', '有兩個規格的屬性組合一樣：' . self::attr_text( $map ) . '。' );
			}
			$seen[ $key ] = true;
			foreach ( [ 'price', 'sale_price', 'cost_price' ] as $money ) {
				$bad = self::money_input_error( $v[ $money ] ?? null, "規格的 {$money}", YSCartEnv::money_decimals() );
				if ( null !== $bad ) {
					return $bad;
				}
			}
			$price = self::new_variant_problem( $v, self::attr_text( $map ) ) ?? self::new_variant_price( $v['price'] ?? null, $base, (string) ( $v['sale_price'] ?? '' ), self::attr_text( $map ) );
			if ( is_wp_error( $price ) ) {
				return $price;
			}
			$fields[ "variants[{$j}][attributes]" ]               = $key;
			$fields[ "variants[{$j}][variant_fulfillment_mode]" ] = 'inherit';
			// 金額送正規化後的值（上面已檢查過位數），不送原始字串。
			$fields[ "variants[{$j}][price]" ]                    = $price;
			$fields[ "variants[{$j}][sale_price]" ]               = self::money_form_value( $v['sale_price'] ?? null, YSCartEnv::money_decimals() );
			$fields[ "variants[{$j}][sku]" ]                      = (string) ( $v['sku'] ?? '' );
			$fields[ "variants[{$j}][stock_qty]" ]                = isset( $v['stock_qty'] ) ? (string) (int) $v['stock_qty'] : '-1';
			// 1.6.0：檔案匯入的新規格把特價期間、重量、成本跟特價一起送（YS CART 建立規格的那一次存檔就收）；分兩次存，中間那段時間特價會馬上生效。
			foreach ( [ 'sale_price_from', 'sale_price_to', 'weight' ] as $k ) {
				if ( '' !== (string) ( $v[ $k ] ?? '' ) ) {
					$fields[ "variants[{$j}][{$k}]" ] = (string) $v[ $k ];
				}
			}
			if ( '' !== (string) ( $v['cost_price'] ?? '' ) ) {
				$fields[ "variants[{$j}][cost_price]" ] = self::money_form_value( $v['cost_price'], YSCartEnv::money_decimals() );
			}
			$rows[] = $map;
			++$j;
		}
		return [
			'fields'   => $fields,
			'variants' => $rows,
		];
	}

	/* ───────────── 內部：圖片 ───────────── */

	/**
	 * 圖片輸入 → 網址（先下載進媒體庫；1.4.0 起公開給批次上架）。
	 *
	 * 1.4.0：給了截止時間（批次上架的時間預算）時，每張要從外部網址下載的圖片之前先看時間：已經過了就不下載這張與之後的，
	 * 回 ys_mcp_yscart_time_budget。出錯時 WP_Error 的 data['done'] 是已經處理好的圖片（同 media_report() 的形狀），
	 * 呼叫端照實回報（已下載進媒體庫的圖片重送時可以直接用 attachment_id）。
	 *
	 * @param array<string, mixed> $input    輸入。
	 * @param float|null           $deadline 截止時間（microtime(true)）；null＝不檢查（單件工具）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function resolve_media( array $input, ?float $deadline = null ) {
		$out  = [];
		$one  = static function ( $item, string $label ) use ( &$out, $deadline ) {
			if ( null !== $deadline && microtime( true ) >= $deadline && YSCartMedia::needs_download( $item ) ) {
				return new \WP_Error( 'ys_mcp_yscart_time_budget', "{$label}：這次執行的時間預算用完了，這張與之後的圖片沒有下載。", [ 'done' => $out ] );
			}
			$img = YSCartMedia::resolve( $item, $label );
			return is_wp_error( $img ) ? new \WP_Error( $img->get_error_code(), $img->get_error_message(), [ 'done' => $out ] ) : $img;
		};
		if ( array_key_exists( 'image', $input ) ) {
			if ( null === $input['image'] || '' === $input['image'] ) {
				$out['image'] = null;
			} else {
				$img = $one( $input['image'], '主圖' );
				if ( is_wp_error( $img ) ) {
					return $img;
				}
				$out['image'] = $img;
			}
		}
		if ( array_key_exists( 'gallery', $input ) ) {
			$list = (array) $input['gallery'];
			if ( count( $list ) > self::MAX_GALLERY ) {
				return new \WP_Error( 'ys_mcp_invalid_input', '圖庫最多 ' . self::MAX_GALLERY . ' 張。' );
			}
			$out['gallery'] = [];
			foreach ( array_values( $list ) as $k => $item ) {
				$img = $one( $item, '圖庫第 ' . ( $k + 1 ) . ' 張' );
				if ( is_wp_error( $img ) ) {
					return $img;
				}
				$out['gallery'][] = $img;
			}
		}
		return $out;
	}

	/**
	 * 把圖片網址填進表單（image_url、gallery_urls[]；1.4.0 起公開給批次上架）。
	 *
	 * @param YSCartForm           $form  表單。
	 * @param array<string, mixed> $media 圖片。
	 * @return true|\WP_Error
	 */
	public static function apply_media( YSCartForm $form, array $media ) {
		if ( array_key_exists( 'image', $media ) ) {
			if ( ! $form->has( 'image_url' ) ) {
				return new \WP_Error( 'ys_mcp_yscart_field_missing', '後台商品表單上沒有主圖欄位（image_url）。' );
			}
			$form->set( 'image_url', null === $media['image'] ? '' : $media['image']['url'] );
		}
		if ( array_key_exists( 'gallery', $media ) ) {
			$form->remove( 'gallery_urls[]' );
			foreach ( $media['gallery'] as $img ) {
				$form->add( 'gallery_urls[]', $img['url'] );
			}
		}
		return true;
	}

	/**
	 * 圖片處理結果（回給 AI；1.4.0 起公開給批次上架）。
	 *
	 * @param array<string, mixed> $media 圖片。
	 * @return array<string, mixed>
	 */
	public static function media_report( array $media ): array {
		$out = [];
		if ( array_key_exists( 'image', $media ) ) {
			$out['image'] = $media['image'];
		}
		if ( array_key_exists( 'gallery', $media ) ) {
			$out['gallery'] = $media['gallery'];
		}
		return $out;
	}

	/* ───────────── 內部：其他 ───────────── */

	/**
	 * 讀商品並比對 hash（yscart-product-get 的 hash）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return object|\WP_Error
	 */
	private static function load_checked( array $input ) {
		$id      = (int) ( $input['product_id'] ?? 0 );
		$product = self::fresh_product( $id );
		if ( ! $product ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個商品。' );
		}
		if ( 'trash' === (string) ( $product->status ?? '' ) ) {
			return new \WP_Error( 'ys_mcp_yscart_trashed', '這個商品在垃圾桶裡，不能修改；先用 yscart-product-restore 還原。' );
		}
		$expected = (string) ( $input['expected_hash'] ?? '' );
		if ( '' === $expected || ! hash_equals( YSCartEnv::product_hash( $product ), $expected ) ) {
			return new \WP_Error( 'ys_mcp_yscart_content_changed', '商品在讀取之後被改過（hash 不符）。請先用 yscart-product-get 重讀，用新的 hash 送出。' );
		}
		return $product;
	}

	/**
	 * 重新讀商品（清掉 YS CART 的請求內快取）。
	 *
	 * @param int $id 商品 ID。
	 * @return object|null
	 */
	public static function fresh_product( int $id ): ?object {
		if ( $id <= 0 ) {
			return null;
		}
		if ( method_exists( YSProduct::class, 'forget' ) ) {
			YSProduct::forget( $id );
		}
		wp_cache_delete( $id, 'ys_ec_products' );
		$p = YSProduct::find( $id );
		return is_object( $p ) ? $p : null;
	}

	/**
	 * 規格列（唯讀 SELECT；啟用中的；1.4.0 起公開給批次上架）。
	 *
	 * @param int $product_id 商品 ID。
	 * @return array<int, object>
	 */
	public static function variant_rows( int $product_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'ys_ec_product_variants';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀、表名來自前綴
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, label, sku, price, sale_price, cost_price, sale_price_from, sale_price_to, weight, stock_qty, attributes FROM {$table} WHERE product_id = %d AND is_active = 1 ORDER BY sort_order ASC, id ASC", $product_id ) );
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * 規格庫存（不屬於這個商品回 null）。
	 *
	 * @param int $product_id 商品 ID。
	 * @param int $variant_id 規格 ID。
	 */
	private static function variant_stock( int $product_id, int $variant_id ): ?int {
		global $wpdb;
		$table = $wpdb->prefix . 'ys_ec_product_variants';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT stock_qty FROM {$table} WHERE id = %d AND product_id = %d", $variant_id, $product_id ) );
		return null === $v ? null : (int) $v;
	}

	/**
	 * 這個商品或規格現在還能賣幾件（只讀；規則跟 YS CART 一樣：-1＝不管理庫存，回 null；其他要扣掉保留中的數量）。
	 *
	 * @param int $product_id 商品 ID。
	 * @param int $variant_id 規格 ID（沒有規格給 0）。
	 */
	public static function available( int $product_id, int $variant_id ): ?int {
		global $wpdb;
		$table = $wpdb->prefix . ( $variant_id > 0 ? 'ys_ec_product_variants' : 'ys_ec_products' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $variant_id > 0 ? $variant_id : $product_id ) );
		$qty = (int) ( $row->stock_qty ?? 0 );
		return -1 === $qty ? null : max( 0, $qty - (int) ( $row->stock_reserved ?? 0 ) );
	}

	/**
	 * 商品的屬性與值（唯讀）：從規格的 attributes 欄彙整（與後台表單同一份資料來源）。
	 *
	 * @param int $product_id 商品 ID。
	 * @return array<string, string[]>
	 */
	private static function product_attributes( int $product_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'ys_ec_product_attributes';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT attribute_name, attribute_values FROM {$table} WHERE product_id = %d ORDER BY sort_order ASC, id ASC", $product_id ) );
		$out  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$name = (string) ( $row->attribute_name ?? '' );
			$raw  = $row->attribute_values ?? '[]';
			$vals = json_decode( (string) $raw, true );
			$list = [];
			foreach ( is_array( $vals ) ? $vals : [] as $v ) {
				$list[] = is_array( $v ) ? (string) ( $v['value'] ?? '' ) : (string) $v;
			}
			if ( '' !== $name ) {
				$out[ $name ] = array_values( array_filter( $list, 'strlen' ) );
			}
		}
		return $out;
	}

	/**
	 * 寫入之後重讀商品（1.4.8）：資料庫沒有正常回覆時回結果待確認，不當成沒有改到，也不當成已經刪掉。
	 *
	 * @param int                                        $id      商品 ID。
	 * @param string                                     $what    做了什麼（例：還原商品 #5）。
	 * @param array<int, array{tone:string,text:string}> $notices 送出後才出現的提示。
	 * @return object|\WP_Error|null 商品；沒有這件商品回 null。
	 */
	private static function reread( int $id, string $what, array $notices ) {
		global $wpdb;
		$wpdb->last_error = '';
		$row              = self::fresh_product( $id );
		if ( null === $row && '' !== (string) $wpdb->last_error ) {
			return YSCartFormOps::unread_error( $what, $notices, '讀商品的資料表時資料庫沒有正常回覆。', '請先用 yscart-product-get（product_id=' . $id . '）看現在的狀態：已經是要的就不用再送；還是原來的再送一次。' );
		}
		return $row;
	}

	/**
	 * 後台頁上的 nonce 連結：開頁、找連結、跟過去。
	 *
	 * @param string                $page 頁面。
	 * @param array<string, string> $args 連結要符合的參數。
	 * @return array{final_url:string, notices:array<int, array{tone:string,text:string}>}|\WP_Error
	 */
	private static function follow_link( string $page, array $args ) {
		return YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $page, $args ) {
				$res = $s->get_follow( YSCartAdminSession::admin_url( $page ) );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$bad = YSCartAdmin::access_problem( $res );
				if ( null !== $bad ) {
					return $bad;
				}
				$before = YSCartAdmin::notices( $res['body'] );
				$link   = YSCartAdmin::find_link( $res['body'], $res['final_url'], $args );
				if ( '' === $link ) {
					return new \WP_Error( 'ys_mcp_yscart_form_missing', 'YS CART 後台頁面上找不到這個動作的連結（可能是這個商品不能做這個動作）。' );
				}
				$next = $s->press( $link );
				if ( is_wp_error( $next ) ) {
					return $next;
				}
				$bad = YSCartAdmin::access_problem( $next, true );
				if ( null !== $bad ) {
					return $bad;
				}
				$final = $link;
				$html  = $next['body'];
				$loc   = $next['location'];
				if ( '' === $loc && 200 === $next['code'] ) {
					$loc = YSCartAdmin::script_redirect( $html, $link );
				}
				if ( '' !== $loc ) {
					$after = $s->get_follow( $loc );
					if ( is_wp_error( $after ) ) {
						$final = $loc; // 導到的頁面打不開：結果照網址帶的參數與讀回看（1.4.8）。
						$html  = '';
					} else {
						$final = $after['final_url'];
						$html  = $after['body'];
					}
				}
				return [
					'final_url' => $final,
					'notices'   => YSCartFormOps::new_notices( $before, YSCartAdmin::notices( $html ) ),
				];
			}
		);
	}

	/**
	 * 垃圾桶列表（用 SKU 或標題搜尋，讓這個商品出現在第一頁）。
	 *
	 * @param object $p 商品。
	 */
	private static function trash_path( object $p ): string {
		$s = '' !== (string) ( $p->sku ?? '' ) ? (string) $p->sku : mb_substr( (string) ( $p->title ?? '' ), 0, 40 );
		return 'admin.php?page=' . YSCartEnv::PAGE_PRODUCTS . '&status=trash&s=' . rawurlencode( $s );
	}

	/**
	 * 新增商品後的導回網址算不算存好（純函式）。YS CART 3.0.2 起新增商品導回 created=1（修改仍是 updated=1）；
	 * 3.0.0／3.0.1 新增也是 updated=1。兩種都收，否則 3.0.2 上商品明明建好了卻回失敗，AI 重送就會多建一件。
	 *
	 * @param array<string, string> $query 導回網址的參數。
	 */
	public static function created_ok( array $query ): bool {
		return '1' === ( $query['created'] ?? '' ) || '1' === ( $query['updated'] ?? '' );
	}

	/**
	 * 1.4.0 複審 D2 L5-7：商品表單送出後沒有回到「已儲存」（沒有 updated=1／created=1），但 YS CART 說商品可能已經存了（純函式）：
	 * 子項目沒存好（導回帶 ys_ec_children_failed，不帶 updated）、「商品已儲存，但…」（頁籤等可能只寫了一部分、無法載入編輯頁）、
	 * 「提交結果待確認」這類停在半路的提示。這些不能當成拒絕（AI 看到拒絕會直接重送）：呼叫端先讀回再檢查，再回 halt_error()。
	 *
	 * @param array<string, mixed> $result YSCartFormOps::submit_form() 的結果（query、notices）。
	 * @return array{saved: bool, part: string, text: string}|null saved＝商品本體（名稱、描述等主欄位）已存；part＝沒存好或可能只寫了一部分的部分；
	 *                                                              null＝YS CART 沒說可能已寫入（照拒絕處理）。
	 */
	public static function form_halt( array $result ): ?array {
		$children = sanitize_key( (string) ( $result['query']['ys_ec_children_failed'] ?? '' ) );
		$saved    = '' !== $children;
		$part     = '' !== $children ? ( self::CHILD_LABELS[ $children ] ?? $children ) : '';
		$text     = '';
		foreach ( (array) ( $result['notices'] ?? [] ) as $n ) {
			$t = (string) ( $n['text'] ?? '' );
			if ( false !== strpos( $t, '已儲存，但' ) ) {
				$saved = true;
				if ( '' === $part && 1 === preg_match( '/已儲存，但(.{1,12}?)(?:的寫入結果|沒有存好)/u', $t, $m ) ) {
					$part = $m[1];
				}
			} elseif ( ! YSCartFormOps::is_uncertain_text( $t ) ) {
				continue;
			}
			if ( '' === $text ) {
				$text = $t;
			}
		}
		if ( ! $saved && '' === $text ) {
			return null;
		}
		return [
			'saved' => $saved,
			'part'  => $part,
			'text'  => '' !== $text ? $text : '導回網址帶 ys_ec_children_failed=' . $children,
		];
	}

	/** ys_ec_children_failed 的代碼（YS CART 轉址只帶這幾個）。 */
	private const CHILD_LABELS = [
		'attributes' => '屬性',
		'variants'   => '規格',
		'digital'    => '數位檔案',
		'tabs'       => '頁籤',
	];

	/**
	 * 1.4.0 複審 D2 L5-7：form_halt() 的情況回 ys_mcp_yscart_uncertain（純函式）：說清楚哪些已經存了、哪部分可能只寫了一部分、先重讀不要直接重送。
	 *
	 * @param array{saved: bool, part: string, text: string} $halt   form_halt()。
	 * @param string                                          $what   做什麼（新增商品、修改商品、修改規格、修改商品頁籤）。
	 * @param string                                          $reread 重讀用的工具（例：yscart-product-get）。
	 * @param string                                          $more   接在後面的說明（YSCartProductForm::submit() 的 short）。
	 */
	public static function halt_error( array $halt, string $what, string $reread, string $more = '' ): \WP_Error {
		$head = $halt['saved']
			? 'YS CART 回報這次' . $what . '時商品本體（名稱、描述等主欄位）已儲存，但' . ( '' !== $halt['part'] ? $halt['part'] : '後面的部分' ) . '沒有存好，或停在半路沒有寫完'
			: 'YS CART 回報這次' . $what . '的結果待確認（可能已經寫入，也可能沒有）';
		return new \WP_Error( 'ys_mcp_yscart_uncertain', $head . '（YS CART：' . mb_substr( $halt['text'], 0, 160 ) . '）。請先用 ' . $reread . ' 重讀核對，不要直接再送一次。' . $more );
	}

	/**
	 * 沒有這個商品（1.5.0；YSCartRecordTools::gone() 的商品版，垃圾桶裡的算有，資料庫讀取失敗不算沒有）。
	 *
	 * @param int $id 商品 ID；0＝新增表單，不檢查。
	 */
	public static function gone( int $id ): ?\WP_Error {
		global $wpdb;
		return $id <= 0 || YSProduct::find( $id ) || '' !== (string) $wpdb->last_error ? null : new \WP_Error( 'ys_mcp_yscart_not_found', "找不到商品 #{$id}。" );
	}

	/**
	 * 編輯頁。
	 *
	 * @param int $id 商品 ID。
	 */
	public static function edit_path( int $id ): string {
		return 'admin.php?page=' . YSCartEnv::PAGE_PRODUCTS . '&action=edit&id=' . $id;
	}

	/**
	 * 表單金額欄的位數檢查（純函式）：YS CART 3.0.2 後台存檔時，新台幣四捨五入成整數、美元超過兩位往 0 捨去，
	 * 都不會告訴送出的人；所以這裡先照商店幣別位數擋（YSCartWriteTools::parse_amount()），核准的人看到的就是會存的值。
	 * 空字串、null＝清空（特價、成本可以清空），不檢查。
	 *
	 * @param mixed  $value    輸入。
	 * @param string $label    欄位名（訊息用）。
	 * @param int    $decimals 位數（YSCartEnv::money_decimals()）。
	 */
	public static function money_input_error( $value, string $label, int $decimals ): ?\WP_Error {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$ok = YSCartWriteTools::parse_amount( $value, $label, $decimals );
		return is_wp_error( $ok ) ? $ok : null;
	}

	/**
	 * 新增的規格要送的價格（1.4.8）：沒有給或空白用商品的價格，沒有商品的價格可以用就擋下。
	 * YS CART 的商品表單收到空白的規格價格會存成 0 元（顧客不用付錢就能買），所以不照空白送；要 0 元，輸入要寫明 0。
	 *
	 * @param mixed  $given 輸入的價格（已經過 money_input_error()）。
	 * @param string $base  商品的價格（money_form_value() 的結果；空字串、0＝沒有）。
	 * @param string $sale  這個規格的特價（已經過 money_input_error()）；空字串＝沒有。
	 * @param string $name  規格名稱（訊息用）。
	 * @return string|\WP_Error
	 */
	private static function new_variant_price( $given, string $base, string $sale, string $name ) {
		$price = self::money_form_value( $given, YSCartEnv::money_decimals() );
		if ( '' !== $price ) {
			return $price;
		}
		if ( (float) $base <= 0 ) {
			return new \WP_Error( 'ys_mcp_yscart_price_required', sprintf( /* translators: %s: 規格名稱 */ __( '規格「%s」沒有給 price，也沒有商品的價格可以用（商品沒有價格、是 0，或小數位數不合這個商店的幣別）；照空白送出，YS CART 會存成 0 元。請給 price（真的要 0 元請寫明 0）。', 'ys-mcp' ), $name ) );
		}
		if ( '' !== $sale && (float) $sale > (float) $base ) {
			return new \WP_Error( 'ys_mcp_yscart_price_required', sprintf( /* translators: 1: 規格名稱 2: 特價 3: 商品的價格 */ __( '規格「%1$s」的特價 %2$s 比商品的價格 %3$s 高，又沒有給 price。請一起給 price。', 'ys-mcp' ), $name, $sale, $base ) );
		}
		return $base;
	}

	/**
	 * 新增的規格帶的特價期間、重量、成本有沒有寫錯：開核准單之前就要擋。
	 *
	 * @param array<string, mixed> $v    規格。
	 * @param string               $name 規格名稱（訊息用）。
	 */
	private static function new_variant_problem( array $v, string $name ): ?\WP_Error {
		$bad = YSCartSalePeriod::problem( $v, "規格「{$name}」的" );
		if ( null !== $bad ) {
			return $bad;
		}
		$given = array_filter( array_intersect_key( $v, array_flip( [ 'weight', 'cost_price' ] ) ), static fn( $x ): bool => null !== $x && '' !== $x );
		if ( isset( $given['weight'] ) && ( ! is_numeric( $given['weight'] ) || (float) $given['weight'] < 0 ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "規格「{$name}」的重量（weight）「" . YSCartForm::scalar( $given['weight'] ) . '」要是 0 以上的數字。請改好再送。' );
		}
		if ( isset( $given['cost_price'] ) && ! YSCartImportSite::costs() ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "規格「{$name}」帶了成本（cost_price），這個網站沒有開成本功能，商品頁沒有這一欄，存不進去。請拿掉 cost_price，或先到 YS CART 後台開啟成本功能。" );
		}
		return null;
	}

	/**
	 * 表單金額欄要送的值（純函式）：位數檢查過後，送正規化的十進位字串，不送原始字串
	 * （1e1、 12、0012 這類寫法核准畫面與 YS CART 後台解讀可能不同）。
	 * 整數幣別送整數（10），有小數位的幣別送兩位（12.50）；空字串、null＝清空，送空字串。
	 * 呼叫前要先過 money_input_error()；這裡遇到不合法的值也送空字串，不會把原始字串送出去。
	 *
	 * @param mixed $value    輸入。
	 * @param int   $decimals 位數（YSCartEnv::money_decimals()）。
	 */
	public static function money_form_value( $value, int $decimals ): string {
		if ( null === $value || '' === $value ) {
			return '';
		}
		$ok = YSCartWriteTools::parse_amount( $value, '金額', $decimals );
		if ( is_wp_error( $ok ) ) {
			return '';
		}
		return $decimals <= 0 ? (string) (int) round( (float) $ok ) : $ok;
	}

	/**
	 * 存檔轉址上的附帶訊息（子資料沒存成、數位檔案、add-on 錯誤）。
	 *
	 * @param array<string, string> $query 查詢參數。
	 * @return string[]
	 */
	public static function redirect_warnings( array $query ): array {
		$out = [];
		if ( ! empty( $query['ys_ec_children_failed'] ) ) {
			$out[] = '商品本體已存，但 YS CART 回報這部分沒有存成：' . $query['ys_ec_children_failed'] . '（attributes＝屬性、variants＝規格、digital＝數位檔案、tabs＝頁籤）。請到後台確認。';
		}
		if ( ! empty( $query['ys_ec_variants_retained'] ) ) {
			$out[] = '有 ' . (int) $query['ys_ec_variants_retained'] . ' 個規格被訂閱引用，YS CART 改成停用保留、沒有刪除。';
		}
		if ( ! empty( $query['ys_ec_product_hook_error'] ) ) {
			$out[] = '商品已存，但有外掛在存檔後的處理出錯（ys_ec_product_hook_error）。';
		}
		if ( ! empty( $query['ys_ec_digital_no_file'] ) ) {
			$out[] = '數位商品還沒有可下載的檔案。';
		}
		if ( ! empty( $query['ys_mt_notice'] ) ) {
			$out[] = '多溫層外掛的提示：' . $query['ys_mt_notice'];
		}
		return $out;
	}

	/**
	 * 這次要設的商品庫存有沒有套用（純函式）。
	 *
	 * YS CART 3.0.5 起，後台存檔改成條件式寫入庫存：開表單之後庫存被訂單或其他人改過，就不蓋掉、其他欄位照存，
	 * 轉址帶 ys_ec_stock_conflict（表單沒有開表單時的庫存時帶 ys_ec_stock_unapplied），編輯頁出 data-ys-ec-stock-conflict 的紅字。
	 * 這次有要設庫存、看得到上面任何一個訊號、而且現在的庫存不是要設的值，才算「沒有套用」，回現在的庫存與下一步；
	 * 其他情況回 null，照原本的讀回比對（舊版沒有這些訊號，行為不變）。
	 * 轉址上的規格代碼（ys_ec_variant_stock_*）不算訊號；但 YS CART 的規格紅字跟商品紅字用同一個 data-ys-ec-stock-conflict 屬性，
	 * 所以編輯頁有規格紅字時也會收進 yscart_notes、也算訊號（判斷仍以商品本身現在的庫存是不是要設的值為準）。
	 * 商品修改送回的規格庫存跟載入值相同，YS CART 不會寫、也不會出規格紅字，實際上碰不到這個情況。
	 * message 只講庫存；其他欄位存了沒有由 stock_message() 照讀回結果補在前面。
	 * 只回報、不重送：自動重送會蓋掉存檔期間的訂單扣量，要不要再設由呼叫端依最新的值決定。
	 *
	 * @param array<string, mixed>  $changes 這次送出的欄位。
	 * @param array<string, string> $query   存檔後轉址的參數。
	 * @param string                $html    轉址後的編輯頁。
	 * @param int|null              $current 現在的庫存（讀不到給 null）。
	 * @return array{applied:bool, requested:int, current:int|null, message:string, next_step:string, yscart_notes:string[]}|null
	 */
	public static function stock_unapplied( array $changes, array $query, string $html, ?int $current ): ?array {
		if ( ! array_key_exists( 'stock_qty', $changes ) ) {
			return null;
		}
		$requested = (int) $changes['stock_qty'];
		$notes     = YSCartAdmin::stock_notes( $html );
		$signal    = '' !== (string) ( $query['ys_ec_stock_conflict'] ?? '' ) || '' !== (string) ( $query['ys_ec_stock_unapplied'] ?? '' ) || [] !== $notes;
		if ( ! $signal || $current === $requested ) {
			return null;
		}
		$now = null === $current ? '讀不到現在的庫存' : "現在的庫存是 {$current}";
		return [
			'applied'      => false,
			'requested'    => $requested,
			'current'      => $current,
			'message'      => "庫存沒有套用。YS CART 為了不蓋掉存檔期間被訂單或其他人改過的庫存，保留了現在的值：{$now}（這次要設的是 {$requested}）。",
			'next_step'    => self::stock_next_step( $requested, $current ),
			'yscart_notes' => $notes,
		];
	}

	/**
	 * 庫存沒有套用時的完整說明（純函式）：先照讀回結果講其他欄位，再接庫存那一句。
	 *
	 * 扣掉庫存之後沒有送其他欄位、也沒有圖片，就只講庫存。讀回一致才說已存；有不一致時列出沒存進去的欄位；
	 * 讀回失敗或沒有讀回結果時，照事實說還沒讀回，接著給下一步（用 yscart-admin-form-get 讀後台表單比對）；
	 * 讀回失敗的原文留在 readback.differs，不放進這句。圖片不在讀回比對裡，只說已送出。
	 *
	 * @param string               $stock_text stock_unapplied() 的 message（只講庫存）。
	 * @param string[]             $fields     這次送出、扣掉 stock_qty 之後的欄位。
	 * @param string[]             $media      這次送出的圖片（image、gallery）。
	 * @param array<string, mixed> $readback   扣掉庫存之後的讀回結果。
	 */
	public static function stock_message( string $stock_text, array $fields, array $media, array $readback ): string {
		if ( [] === $fields && [] === $media ) {
			return $stock_text;
		}
		$next    = '請用 yscart-admin-form-get（kind=product、id＝這次的 product_id）讀一次這個商品的後台表單，比對要改的欄位。';
		$differs = array_map( 'strval', (array) ( $readback['differs'] ?? [] ) );
		foreach ( $differs as $d ) {
			if ( 0 === strpos( $d, '讀回失敗' ) ) {
				return '這次存檔後讀不到商品編輯頁，其他欄位的結果還沒讀回（原因在 readback.differs）。' . $next . $stock_text;
			}
		}
		if ( [] !== $differs ) {
			return '其他欄位有沒存進去的：' . implode( '、', $differs ) . '（讀回跟送出的不一樣）；' . $stock_text;
		}
		if ( true !== ( $readback['verified'] ?? null ) ) {
			return '其他欄位已送出，這次沒有讀回結果。' . $next . $stock_text;
		}
		$parts = [];
		if ( [] !== $fields ) {
			$parts[] = '其他欄位已存（讀回一致）';
		}
		if ( [] !== $media ) {
			$parts[] = '圖片已送出（讀回不比對圖片）';
		}
		return implode( '，', $parts ) . '；' . $stock_text;
	}

	/**
	 * 庫存沒有套用時的下一步：用最新的庫存值重新送一次（純函式）。
	 *
	 * 只建議 product-update、product-stock-update 參數範圍內的值；超出範圍時請到 YS CART 後台改。
	 *
	 * @param int      $requested 這次要設的值（-1＝不管理庫存）。
	 * @param int|null $current   現在的庫存（讀不到是 null）。
	 */
	private static function stock_next_step( int $requested, ?int $current ): string {
		if ( null === $current ) {
			return '先用 yscart-product-get 重讀現在的庫存；還是要改的話，再依最新的值重新送一次。';
		}
		if ( -1 === $requested ) {
			return '還是要停止管理庫存的話：先用 yscart-product-get 重讀（拿新的 expected_hash），再用 yscart-product-update（manage_stock=false）重新送一次。';
		}
		if ( -1 === $current ) {
			return "還是要開始管理庫存的話：先用 yscart-product-get 重讀（拿新的 expected_hash），再用 yscart-product-update（manage_stock=true、initial_stock={$requested}）重新送一次。";
		}
		if ( $current < -1 ) {
			$delta = $requested - $current;
			if ( $delta > self::STOCK_DELTA_MAX ) {
				return "庫存現在是負數（{$current}），要設成 {$requested} 得加 {$delta}，超過 yscart-product-stock-update 一次最多加減 " . self::STOCK_DELTA_MAX . ' 的範圍；還是要改的話，請到 YS CART 後台的商品編輯頁改庫存。';
			}
			return "庫存現在是負數（{$current}）；還是要設成 {$requested} 的話，用 yscart-product-stock-update（mode=adjust、delta={$delta}）以最新的庫存重新送一次（mode=set 的 expected_stock 不收負數）。";
		}
		if ( $requested > self::STOCK_QUANTITY_MAX ) {
			return "庫存已經在管理中；要設的 {$requested} 超過 yscart-product-stock-update 能設的上限 " . self::STOCK_QUANTITY_MAX . '；還是要改的話，請到 YS CART 後台的商品編輯頁改庫存。';
		}
		return "庫存已經在管理中；還是要設成 {$requested} 的話，用 yscart-product-stock-update（mode=set、quantity={$requested}、expected_stock={$current}）以最新的庫存重新送一次。";
	}

	/**
	 * 讀回結果拿掉庫存那一欄的不一致（庫存沒有套用時另外在 stock 回報）；其他欄位照原本的比對。
	 *
	 * @param array{verified:bool, stored:array<string, mixed>, differs:string[]} $readback 讀回結果。
	 * @return array{verified:bool, stored:array<string, mixed>, differs:string[]}
	 */
	private static function readback_without_stock( array $readback ): array {
		$readback['differs']  = array_values( array_diff( $readback['differs'], [ 'stock_qty' ] ) );
		$readback['verified'] = [] === $readback['differs'];
		return $readback;
	}

	/**
	 * 寫完回傳的商品資料。
	 *
	 * @param int $id 商品 ID。
	 * @return array<string, mixed>
	 */
	private static function payload( int $id ): array {
		$p = self::fresh_product( $id );
		return $p ? YSCartReadTools::product_payload( $p, false ) : [ 'id' => $id ];
	}

	/**
	 * 規格欄位的顯示名稱（1.8.0 起是目前畫面的語言）。
	 *
	 * @param string $k 欄位。
	 */
	private static function variant_label( string $k ): string {
		$map = [
			'price'           => __( '價格', 'ys-mcp' ),
			'sale_price'      => __( '特價', 'ys-mcp' ),
			'cost_price'      => __( '成本', 'ys-mcp' ),
			'sku'             => 'SKU',
			'sale_price_from' => __( '特價開始', 'ys-mcp' ),
			'sale_price_to'   => __( '特價結束', 'ys-mcp' ),
			'weight'          => __( '重量', 'ys-mcp' ),
		];
		return $map[ $k ] ?? $k;
	}

	/**
	 * 屬性組合文字。
	 *
	 * @param array<string, mixed> $map 屬性。
	 */
	private static function attr_text( array $map ): string {
		$parts = [];
		foreach ( $map as $k => $v ) {
			$parts[] = $k . YSI18n::colon() . YSCartForm::scalar( $v );
		}
		return implode( __( '／', 'ys-mcp' ), $parts );
	}

	/**
	 * YS CART 系統日誌。
	 *
	 * @param int                  $id   商品 ID。
	 * @param string               $what 做了什麼。
	 * @param array<string, mixed> $ctx  內容。
	 */
	private static function log( int $id, string $what, array $ctx ): void {
		YSCartFormOps::log( "YS MCP {$what}：商品 #{$id}", array_merge( [ 'product_id' => $id ], $ctx ) );
	}
}
