<?php
/**
 * yscart 後台「一筆一筆的設定資料」工具（v0.2 W2）：優惠券、折扣活動、加價購、購物金活動、會員等級、分類、品牌
 *
 * 全部走 YS CART 後台的新增／編輯表單與列表批次表單（路徑與行號見設計稿 §2.1、§2.4）。欄位名、型別、選項以後台表單為準
 * （select 只收表單上的選項、樣板列照樣板），其餘由 YS CART 自己的驗證把關。
 *
 * 購物金與折扣的陷阱（記憶 11-05）：建立一律停用；改金額或規則、啟用停用、刪除一律永遠核准；不碰任何會員的購物金餘額。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

final class YSCartRecordTools {

	/** 一次最多幾筆（啟用停用、刪除）。 */
	public const MAX_IDS = 20;

	/** YS CART 從這版起，新增存好才導回（導回的網址帶 saved=1 就是已確認寫進去）。 */
	private const SAVED_CONFIRMED_SINCE = '3.0.2';

	/**
	 * 種類定義。
	 * page：後台頁 slug；form：表單 id；new：新增頁參數；table／title：列表用的資料表與名稱欄；
	 * bulk：列表批次表單（nonce 欄、id 欄、動作欄）；link_delete：用 nonce 連結刪除；active：啟用欄。
	 * id_field：新增沒確認時 YS CART 重畫的表單上帶這次 ID 的欄位；title_field：名稱的表單欄位（沒有就跟 title 同名）。
	 * url_id_checked_since：YS CART 從這版起存檔才檢查有沒有寫進去；更早的版本新增後導回網址上的 ID 可能是舊的，要讀回那一筆核對名稱。
	 */
	public const KINDS = [
		'coupon'          => [ 'label' => '優惠券', 'page' => 'ys-ec-coupons', 'form' => 'ys-ec-coupon-form', 'new' => 'action=new', 'table' => 'ys_ec_coupons', 'title' => 'code', 'cols' => 'id, code, description, discount_type, discount_value, min_amount, max_discount, max_uses, used_count, valid_from, valid_to, is_active, first_purchase_only, created_at', 'bulk' => [ '_ys_ec_coupon_bulk_nonce', 'coupon_ids[]', 'ys_ec_coupon_bulk_action' ], 'promotion' => true ],
		'discount'        => [ 'label' => '折扣活動', 'page' => 'ys-ec-discounts', 'form' => 'ys-ec-discount-form', 'new' => 'action=new', 'table' => 'ys_ec_discounts', 'title' => 'title', 'cols' => 'id, title, type, discount_method, discount_value, min_amount, min_qty, max_discount, apply_scope, priority, exclusive, auto_apply, start_at, end_at, max_uses, used_count, is_active, updated_at', 'bulk' => [ '_ys_ec_discount_bulk_nonce', 'discount_ids[]', 'ys_ec_discount_bulk_action' ], 'promotion' => true ],
		'addon_campaign'  => [ 'label' => '加價購活動', 'page' => 'ys-ec-addon-campaigns', 'form' => 'ys-ec-addon-campaign-form', 'new' => 'action=new', 'table' => 'ys_ec_addon_campaigns', 'title' => 'title', 'cols' => 'id, title, trigger_type, trigger_amount, trigger_qty, max_per_order, start_at, end_at, sort_order, is_active, updated_at', 'bulk' => [ '_ys_ec_addon_campaign_bulk_nonce', 'campaign_ids[]', 'ys_ec_addon_campaign_bulk_action' ], 'promotion' => true ],
		'credit_campaign' => [ 'label' => '購物金活動', 'page' => 'ys-ec-credit-campaigns', 'form' => 'ys-ec-credit-campaign-form', 'new' => 'action=new', 'table' => 'ys_ec_credit_campaigns', 'title' => 'campaign_name', 'cols' => 'id, campaign_name, campaign_type, multiplier, bonus_amount, min_order_amount, start_at, end_at, is_active, created_at', 'link_delete' => 'ys_ec_delete_campaign_', 'promotion' => true, 'id_field' => 'campaign_id', 'url_id_checked_since' => '3.0.2' ],
		'credit_rule'     => [ 'label' => '購物金事件規則', 'page' => 'ys-ec-credit-campaigns', 'form' => 'ys-ec-credit-campaign-form', 'new' => 'action=new', 'source' => 'rule', 'table' => 'ys_ec_credit_rules', 'title' => 'rule_name', 'cols' => 'id, rule_name, rule_type, fixed_amount, expire_days, min_order_amount, valid_from, valid_to, priority, is_active, updated_at', 'link_delete' => 'ys_ec_delete_rule_', 'promotion' => true ],
		'member_tier'     => [ 'label' => '會員等級', 'page' => 'ys-ec-member-tiers', 'form' => 'ysca-tier-form', 'new' => 'action=new', 'table' => 'ys_ec_member_tiers', 'title' => 'name', 'cols' => 'id, name, level, upgrade_type, upgrade_amount, duration_type, default_discount_percent, birthday_credit, order_credit_percent, is_default, is_active, sort_order', 'promotion' => true ],
		'category'        => [ 'label' => '商品分類', 'page' => 'ys-ec-categories', 'form' => 'ys-ec-category-form', 'new' => 'action=new', 'table' => 'ys_ec_categories', 'title' => 'name', 'cols' => 'id, parent_id, name, slug, sort_order, is_active, is_hidden, hide_products, depth', 'link_delete' => 'ys_ec_delete_category_' ],
		'brand'           => [ 'label' => '品牌', 'page' => 'ys-ec-brands', 'form' => 'ys-ec-brand-form', 'new' => 'action=add', 'table' => 'ys_ec_brands', 'title' => 'name', 'cols' => 'id, name, slug, sort_order, is_active', 'link_delete' => 'ys_ec_brand_delete_', 'id_field' => 'brand_id', 'title_field' => 'brand_name' ],
	];

	/**
	 * 種類的名稱，目前畫面的語言（核准單用，1.8.0；要跟 KINDS 的 label 一致）。
	 *
	 * @param string $kind 種類。
	 */
	private static function kind_name( string $kind ): string {
		return [
			'coupon'          => __( '優惠券', 'ys-mcp' ),
			'discount'        => __( '折扣活動', 'ys-mcp' ),
			'addon_campaign'  => __( '加價購活動', 'ys-mcp' ),
			'credit_campaign' => __( '購物金活動', 'ys-mcp' ),
			'credit_rule'     => __( '購物金事件規則', 'ys-mcp' ),
			'member_tier'     => __( '會員等級', 'ys-mcp' ),
			'category'        => __( '商品分類', 'ys-mcp' ),
			'brand'           => __( '品牌', 'ys-mcp' ),
		][ $kind ] ?? self::KINDS[ $kind ]['label'];
	}

	/** 各種類「啟用」欄位名。 */
	private const ACTIVE_FIELD = [
		'brand' => 'brand_is_active',
	];

	/** 可以填值的 hidden 欄位（圖片網址、樣板列的資料欄）。 */
	private const HIDDEN_OK = [ '/^image_url$/', '/^brand_image_url$/', '/^icon_url$/', '/^addon_items\[[A-Za-z0-9_-]+\]\[is_active\]$/', '/^schedule_mode$/' ];

	/* ───────────── 權限 ───────────── */

	/**
	 * 依 kind 檢查後台頁權限。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can( $input = null ) {
		$kind = self::kind_of( $input, null );
		$page = is_wp_error( $kind ) ? '' : self::KINDS[ $kind ]['page'];
		return YSCartEnv::can( $page, '管理' . ( is_wp_error( $kind ) ? 'YS CART 設定資料' : self::KINDS[ $kind ]['label'] ) );
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * 列表（唯讀 SELECT，白名單欄位）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$kind  = self::kind_of( $input, null );
		if ( is_wp_error( $kind ) ) {
			return $kind;
		}
		global $wpdb;
		$def   = self::KINDS[ $kind ];
		$table = $wpdb->prefix . $def['table'];
		[ $page, $per ] = YSCartEnv::paging( $input, 100 );
		$offset         = ( $page - 1 ) * $per;
		$where = [ '1=1' ];
		$args  = [];
		if ( isset( $input['active'] ) && null !== $input['active'] ) {
			$where[] = 'is_active = %d';
			$args[]  = $input['active'] ? 1 : 0;
		}
		$search = trim( (string) ( $input['search'] ?? '' ) );
		if ( '' !== $search ) {
			$where[] = "{$def['title']} LIKE %s";
			$args[]  = '%' . $wpdb->esc_like( $search ) . '%';
		}
		$sql_where = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- 唯讀、欄位與表名是常數
		$total = (int) $wpdb->get_var( [] === $args ? "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}" : $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}", $args ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT {$def['cols']} FROM {$table} WHERE {$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $args, [ $per, $offset ] ) ), ARRAY_A );
		// phpcs:enable
		return [
			'kind'     => $kind,
			'label'    => $def['label'],
			'items'    => is_array( $rows ) ? $rows : [],
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per,
			'note'     => '要看或改全部欄位，用 yscart-admin-form-get（form=' . $kind . '，id）。',
		];
	}

	/**
	 * 一筆（唯讀）。
	 *
	 * @param string $kind 種類。
	 * @param int    $id   ID。
	 * @return array<string, mixed>|null
	 */
	public static function row( string $kind, int $id ): ?array {
		global $wpdb;
		$def   = self::KINDS[ $kind ];
		$table = $wpdb->prefix . $def['table'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$def['cols']} FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * 沒有這一筆（1.5.0）：後台給不存在的 ID 也照樣畫一張空白表單，看表單分不出來。有這一筆、或資料庫讀不到時回 null。
	 *
	 * @param string $kind 種類。
	 * @param int    $id   ID；0＝新增表單，不檢查。
	 */
	public static function gone( string $kind, int $id ): ?\WP_Error {
		return $id <= 0 || null !== self::row( $kind, $id ) || self::read_failed() ? null : new \WP_Error( 'ys_mcp_yscart_not_found', '找不到' . self::KINDS[ $kind ]['label'] . " #{$id}。" );
	}

	/** 剛才那次 row() 是不是讀取失敗（不是沒有這一筆，1.4.8）。 */
	private static function read_failed(): bool {
		global $wpdb;
		return '' !== (string) $wpdb->last_error;
	}

	/* ───────────── 建立 ───────────── */

	/**
	 * 1.6.0：建立優惠的檢查（只讀）。讀過空白表單的才看得出欄位、選項、用不用得到；沒讀過的送出時照當下的表單檢查。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_create( $input = null ) {
		$plan = self::plan_create( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$memo = self::memo( $plan['kind'], 0 );
		return null === $memo ? true : ( YSCartPromotionCheck::error( $plan['kind'], self::with_schedule_mode( $memo['fields'], $plan['changes'] ), [], $memo ) ?? true );
	}

	/**
	 * 1.6.0：建立優惠的核准單；沒讀過空白表單就不開（寫不出欄位叫什麼、沒給的會存成什麼）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_create( $input = null ) {
		$plan = self::plan_create( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$memo = self::memo( $plan['kind'], 0 );
		return null === $memo ? self::read_first( $plan['kind'], 0 ) : YSCartPromotionCard::create( $plan['kind'], self::kind_name( $plan['kind'] ), self::with_schedule_mode( $memo['fields'], $plan['changes'] ), $memo );
	}

	/**
	 * 建立計畫（只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{kind: string, changes: array<string, mixed>}|\WP_Error
	 */
	private static function plan_create( array $input ) {
		$kind = self::kind_of( $input, null );
		if ( is_wp_error( $kind ) ) {
			return $kind;
		}
		$changes = (array) ( $input['fields'] ?? [] );
		// 0.3.0-beta.12：名稱、標題、說明（YSCartFormOps::TEXT_FIELDS）不看危險網址，其他欄位第 1 層不管鍵名都看。
		$ok = YSCartFormOps::check_input( $changes, null, true );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$clash = YSCartPromotionSchedule::conflict( $changes );
		if ( null !== $clash ) {
			return $clash;
		}
		$active = self::ACTIVE_FIELD[ $kind ] ?? 'is_active';
		if ( ! empty( self::KINDS[ $kind ]['promotion'] ) ) {
			if ( array_key_exists( $active, $changes ) && YSCartForm::truthy( $changes[ $active ] ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', self::KINDS[ $kind ]['label'] . '建立時一律停用；確認內容後用 yscart-promotion-set-active 啟用（要核准）。' );
			}
			$changes[ $active ] = false;
		}
		return [
			'kind'    => $kind,
			'changes' => $changes,
		];
	}

	/**
	 * 建立（優惠、活動一律停用；分類、品牌照給的值）。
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
		$kind       = $plan['kind'];
		$changes    = $plan['changes'];
		$def        = self::KINDS[ $kind ];
		$max_before = self::max_id( $kind );
		$floor      = (int) $max_before;
		$path       = self::form_path( $kind, 0, $input );
		$result     = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $path, $def, $kind, $changes ) {
				return YSCartFormOps::submit_form(
					$s,
					$path,
					[ 'id' => $def['form'] ],
					static fn( YSCartForm $form ) => self::fill( $form, $kind, $changes, [], YSCartPromotionSeen::approved() ),
					null
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// 導到的頁面上有錯誤（例如列表讀不到資料）時先找新的那一筆，找到才不當成被拒（見 YSCartFormOps::redirected()）；
		// 沒有導頁、但同一頁也說已儲存的一樣（1.4.8）。
		$fail  = YSCartFormOps::failure( $result['notices'], '建立' . $def['label'] );
		$moved = YSCartFormOps::redirected( $result );
		if ( null !== $fail && ! $moved && ! YSCartAdmin::has_tone( $result['notices'], 'success' ) ) {
			// YS CART 說可能已經寫入（例：品牌「儲存結果尚未確認」）：先找這次建立的那一筆，免得呼叫端重複建立。
			return 'ys_mcp_yscart_uncertain' === $fail->get_error_code() ? self::create_unconfirmed( $kind, $max_before, $result, $changes ) : $fail;
		}
		// 不是紅字、但說可能已經寫入（例：3.0.2 購物金活動「未能確認儲存，可能已寫入」）：不是存好了，不回成功，同上先找這次建立的那一筆。
		if ( null === $fail && '' !== YSCartFormOps::unsure_text( $result['notices'] ) ) {
			return self::create_unconfirmed( $kind, $max_before, $result, $changes );
		}
		// 這次建立的是哪一筆：先用導回網址帶的 id，再看回應頁表單上這次的 ID（品牌 brand_id、購物金活動 campaign_id），都要比送出前的最大 ID 大。
		$id      = (int) ( $result['query']['id'] ?? 0 );
		$counted = false;
		if ( $id > $floor && self::url_id_unchecked( $kind ) && ! self::same_name( $kind, self::row( $kind, $id ), $changes ) ) {
			// 這版 YS CART 存檔不檢查有沒有寫進去，網址上的 id 可能是舊的：讀回那一筆對不上這次送的名稱就不採用；導到的編輯頁表單也是那一筆，一起不看。
			$id = 0;
		} elseif ( $id <= $floor ) {
			$id = self::form_id( $kind, $result );
		}
		if ( $id <= $floor ) {
			if ( null === $max_before ) {
				// 送出前讀最大 ID 失敗、網址和頁面上也沒有這次的 ID：不拿最大 ID 猜是哪一筆（送出期間別人建的也會是最大的那筆）。
				return self::create_without_id( $kind, $result, $fail, $changes, $floor, null );
			}
			$max = self::max_id( $kind );
			if ( null === $max ) {
				// 讀回本身失敗（讀資料表找新的那一筆時資料庫沒有正常回覆）：不是被拒的證據，回 uncertain。
				return YSCartFormOps::unread_error( '建立' . $def['label'], $result['notices'], '讀' . $def['label'] . '的資料表找新的那一筆時，資料庫沒有正常回覆。', self::find_next( $kind, self::sent_name( $kind, $changes ) ) );
			}
			if ( $max <= $max_before ) {
				return YSCartFormOps::refused( $result['notices'], '建立' . $def['label'], 'YS CART 沒有建立' . $def['label'] . '。' );
			}
			// YS CART 確認寫進去才導回 saved=1（見 saved_confirmed()）、比送出前新的剛好一筆：這次的那一筆一定比送出前新，新的又只有一筆，就是它。
			// 不比名稱：YS CART 存名稱前會整理（sanitize_text_field：壓連續空白、去前後空白、< 轉義），存的名稱跟送的不一定一樣；品牌不會被硬刪。
			if ( self::saved_confirmed( $result ) && 1 === self::new_count( $kind, $floor ) ) {
				$id      = $max;
				$counted = true;
			} else {
				// 有比送出前新的，但網址和頁面上都沒有這次的 ID：最大的那一筆可能是別人同時建的，只當線索（名稱要相符），不當成這次的。
				return self::create_without_id( $kind, $result, $fail, $changes, $floor, $max );
			}
		}
		YSCartFormOps::log( "YS MCP 建立{$def['label']} #{$id}", [ 'kind' => $kind, 'fields' => array_keys( $changes ) ] );
		if ( empty( $def['promotion'] ) ) {
			YSCartPageCache::site( self::kind_name( $kind ) ); // 優惠一律先建成停用，啟用時才清。
		}
		$out = [
			'kind'    => $kind,
			'id'      => $id,
			'created' => true,
			'record'  => self::row( $kind, $id ),
			'notices' => $result['notices'],
			'note'    => ! empty( $def['promotion'] ) ? '已建立為停用狀態；確認內容後用 yscart-promotion-set-active 啟用。' : '',
		];
		$warnings = null !== $fail ? [ YSCartFormOps::landed_note( $result['notices'], $moved, "{$def['label']} #{$id} 已經建立，但沒有逐欄比對，請用讀取工具讀一次 #{$id}，看有沒有哪一欄跟要的不同。" ) ] : [];
		if ( $counted ) {
			// 靠「新的剛好一筆」認定的那一筆：YS CART 存的名稱跟這次送的整理後（sent_name()）還是不一樣時，照實寫出存的名稱。
			$stored = is_array( $out['record'] ) ? ( $out['record'][ $def['title'] ] ?? null ) : null;
			if ( is_scalar( $stored ) && self::sent_name( $kind, $changes ) !== (string) $stored ) {
				$warnings[] = 'YS CART 存的名稱是『' . (string) $stored . '』';
			}
		}
		if ( [] !== $warnings ) {
			$out['warnings'] = $warnings;
		}
		return $out;
	}

	/* ───────────── 修改（永遠核准） ───────────── */

	/**
	 * 修改的驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input = null ) {
		$plan = self::plan_update( is_array( $input ) ? $input : [], true );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 修改的預覽：每個欄位改前改後（六種優惠寫後台畫面上的名稱，1.6.0）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_update( $input = null ) {
		$plan = self::plan_update( is_array( $input ) ? $input : [], true );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$head  = sprintf( /* translators: 1: 種類 2: 編號 3: 名稱 */ __( '%1$s #%2$d「%3$s」', 'ys-mcp' ), self::kind_name( $plan['kind'] ), $plan['id'], (string) ( $plan['row'][ self::KINDS[ $plan['kind'] ]['title'] ] ?? '' ) );
		$marks = YSCartRowMarks::wanted( $plan );
		$state = [] !== $marks ? [ YSApprovalPreview::STATE_KEY => [ 'rows' => $marks ] ] : [];
		if ( YSCartPromotionMap::has( $plan['kind'] ) ) {
			$full = self::full( $plan['kind'], $plan['id'] );
			return is_wp_error( $full ) ? $full : array_merge_recursive( YSCartPromotionCard::update( $plan, $head, YSCartPromotionRow::fields( $plan['kind'], ...$full ) ), $state );
		}
		$diff = YSCartFormOps::diff_rows( $plan['changes'], $plan['expected'] );
		return [
			'summary'  => [] !== $diff['parts'] ? sprintf( /* translators: 1: 哪一筆 2: 改哪幾個欄位 */ __( '%1$s：改 %2$s', 'ys-mcp' ), $head, implode( __( '、', 'ys-mcp' ), $diff['parts'] ) ) : sprintf( /* translators: %s: 哪一筆 */ __( '%s：改 （值都和現在一樣）', 'ys-mcp' ), $head ),
			'rows'     => array_merge( [ [ 'label' => __( '對象', 'ys-mcp' ), 'value' => sprintf( ! empty( $plan['row']['is_active'] ) ? /* translators: %s: 哪一筆 */ __( '%s（啟用中）', 'ys-mcp' ) : /* translators: %s: 哪一筆 */ __( '%s（停用中）', 'ys-mcp' ), $head ) ] ], $diff['rows'] ),
			'warnings' => [],
		] + $state;
	}

	/**
	 * 修改：開編輯表單、比對 expected、只改指定欄位、送出、讀回。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = self::plan_update( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$plan  += [ 'marks' => YSCartRowMarks::approved( $plan ) ];
		$kind   = $plan['kind'];
		$def    = self::KINDS[ $kind ];
		$path   = self::form_path( $kind, $plan['id'], $input );
		YSCartFormMemo::forget_rows( $plan['section'] );
		$result = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $path, $def, $kind, $plan ) {
				$res = YSCartFormOps::submit_form(
					$s,
					$path,
					[ 'id' => $def['form'] ],
					static function ( YSCartForm $form ) use ( $kind, $plan ) {
						// 1.5.0：樣板裡有、表單上沒有的欄位，expected 有值就不是新增一列，是那一列已經不見了。
						$ok = YSCartFormOps::check_expected( $form, $plan['expected'], array_keys( array_filter( $plan['changes'], static fn( $k ) => null !== $form->template_for( (string) $k ) && null === $form->field( (string) $k ) && self::blank( $plan['expected'][ $k ] ?? null ), ARRAY_FILTER_USE_KEY ) ) );
						if ( ! is_wp_error( $ok ) ) {
							$ok = YSCartRowMarks::error( $form, $plan['section'], $plan, [ 'meta' => array_fill_keys( $form->names(), true ), 'rows' => [] ] ); // 1.5.0：每一列的值都一樣時，只比要改的那一格看不出來換了一列。
						}
						$ok = is_wp_error( $ok ) ? $ok : ( YSCartPromotionSeen::turned( $kind, $plan['id'], YSCartRowMarks::state() ) ?? $ok ); // 存檔時會跟著變的，表單上看不出來。
						return is_wp_error( $ok ) ? $ok : self::fill( $form, $kind, $plan['changes'], $plan['expected'], YSCartPromotionSeen::approved() );
					},
					null
				);
				if ( ! is_wp_error( $res ) ) {
					// 1.6.0：存好後的表單重記一次（下一次修改不用再讀）；列的內容不記，要改列得重讀。
					$res['readback'] = YSCartFormOps::readback( $s, $path, [ 'id' => $def['form'] ], $plan['changes'], static fn( array $page ): bool => ! YSCartPromotionMap::has( $kind ) || self::remember( $kind, $plan['id'], $page, false ) );
				}
				return $res;
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$what = '修改' . $def['label'] . ' #' . $plan['id'] . ' 的內容';
		$next = self::update_next( $kind, $plan['id'] );
		$read = YSCartFormOps::read_error( $result['readback'] ?? null );
		if ( '' !== $read ) {
			// 讀回本身失敗（重開表單讀不到）：不是被拒的證據，也沒有證明寫進去了，回 uncertain。
			return YSCartFormOps::unread_error( $what, $result['notices'], $read, $next );
		}
		$done = YSCartFormOps::settled( $result, $plan['changes'], $plan['expected'], $what, $next );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		YSCartFormOps::log( "YS MCP 修改{$def['label']} #{$plan['id']}", [ 'kind' => $kind, 'fields' => array_values( array_diff( array_map( 'strval', array_keys( $plan['changes'] ) ), $done['kept'] ) ) ] );
		YSCartPageCache::site( self::kind_name( $kind ) );
		$out = [
			'kind'     => $kind,
			'id'       => $plan['id'],
			'updated'  => true,
			'readback' => YSCartFormOps::result( $result['readback'], $done['verified'] ),
			'record'   => self::row( $kind, $plan['id'] ),
			'notices'  => $result['notices'],
		];
		if ( [] !== $done['warnings'] ) {
			$out['warnings'] = $done['warnings'];
		}
		return $out;
	}

	/* ───────────── 啟用停用、刪除（永遠核准） ───────────── */

	/**
	 * 啟用停用與刪除的驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_bulk( $input = null ) {
		$plan = self::plan_bulk( is_array( $input ) ? $input : [], null );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 啟用停用的預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_set_active( $input = null ) {
		$plan = self::plan_bulk( is_array( $input ) ? $input : [], 'set_active' );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$kind   = $plan['kind'];
		$def    = self::KINDS[ $kind ];
		$to     = ! empty( $input['active'] );
		$cards  = [];
		$danger = [];
		$starts = [];
		$seen   = [];
		$turns  = [];
		$what   = self::kind_name( $kind );
		$word   = static fn( bool $on ): string => $on ? YSAdminUi::pick( __( '啟用|狀態', 'ys-mcp' ) ) : YSAdminUi::pick( __( '停用|狀態', 'ys-mcp' ) );
		foreach ( $plan['rows'] as $id => $row ) {
			$full = self::full( $kind, $id );
			if ( is_wp_error( $full ) ) {
				return $full;
			}
			$detail        = self::promotion_preview( $kind, $full[0], $to, $full[1] );
			$starts[ $id ] = $detail['starts'];
			$seen[ $id ]   = $detail['seen'];
			$turns[ $id ]  = $detail['turns'];
			$cards[ $id ]  = [
				[
					'label' => $what . ' #' . $id,
					'value' => sprintf( /* translators: 1: 名稱 2: 現在的狀態 3: 之後的狀態 */ __( '「%1$s」%2$s → %3$s', 'ys-mcp' ), (string) ( $row[ $def['title'] ] ?? '' ), $word( ! empty( $row['is_active'] ) ), $word( $to ) ),
					'tone'  => 'warning',
				],
			];
			foreach ( $detail['rows'] as $line ) {
				$cards[ $id ][] = [ 'label' => '　' . $line['label'] ] + $line;
			}
			foreach ( $detail['danger'] as $text ) {
				$danger[] = '#' . $id . YSI18n::colon() . $text;
			}
		}
		$state = array_filter( [ 'active' => $to ? $seen : [], 'turns' => array_filter( $turns ) ] ); // 送出前要再比一次：啟用的比內容（YSCartPromotionSame），存檔會跟著變的都比（YSCartPromotionSeen::turned()）。
		$text  = sprintf( $to ? /* translators: 1: 幾筆 2: 種類 */ __( '啟用 %1$d 筆%2$s', 'ys-mcp' ) : /* translators: 1: 幾筆 2: 種類 */ __( '停用 %1$d 筆%2$s', 'ys-mcp' ), count( $plan['rows'] ), $what );
		return [
			'summary'  => [] !== $danger ? sprintf( /* translators: 1: 啟用幾筆 2: 幾項 */ __( '%1$s（有 %2$d 項高風險，請逐條確認）', 'ys-mcp' ), $text, count( $danger ) ) : $text,
			'rows'     => YSCartPromotionActive::pack( $cards ),
			'warnings' => $to ? array_merge( $danger, YSCartPromotionActive::notes( $starts ) ) : [],
		] + ( [] === $state ? [] : [ YSApprovalPreview::STATE_KEY => $state ] );
	}

	/**
	 * 寫優惠的核准單要看的整列（YSCartPromotionRow::load()）；讀不到就不開單。
	 *
	 * @param string $kind 種類。
	 * @param int    $id   ID。
	 * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>}|\WP_Error
	 */
	private static function full( string $kind, int $id ) {
		$def = self::KINDS[ $kind ];
		return YSCartPromotionRow::load( $kind, $def['table'], $id ) ?? new \WP_Error( 'ys_mcp_yscart_uncertain', "讀{$def['label']} #{$id} 的內容時資料庫沒有正常回覆，寫不出核准單。這次沒有送出，請再試一次。", [ YSApprovalPreview::NO_TICKET => true ] );
	}

	/**
	 * 一筆優惠啟用、停用時的明細列與高風險（fix3；1.6.0 起跟修改、建立的核准單同一套寫法，看 YSCartPromotionActive）。
	 *
	 * @param string                           $kind 種類（KINDS 的鍵）。
	 * @param array<string, mixed>             $row  資料表的一列。
	 * @param bool                             $to   要啟用（true）或停用。
	 * @param array<int, array<string, mixed>> $rows 它的規則或加價購商品。
	 * @param string                           $now  現在的站台時間；空字串＝當下。
	 * @return array{rows: array<int, array{label: string, value: string, tone?: string}>, danger: string[], starts: string, seen: array<string, mixed>, turns: array<string, mixed>}
	 */
	public static function promotion_preview( string $kind, array $row, bool $to, array $rows = [], string $now = '' ): array {
		return YSCartPromotionActive::lines( $kind, $row, $to, $rows, '' !== $now ? $now : (string) current_time( 'mysql' ) );
	}

	/**
	 * 啟用或停用。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function set_active( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = self::plan_bulk( $input, 'set_active' );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$kind = $plan['kind'];
		$def  = self::KINDS[ $kind ];
		$to   = ! empty( $input['active'] );
		$held = YSCartRowMarks::state();
		$same = $to ? YSCartPromotionSame::error( $kind, array_keys( $plan['rows'] ), $held ) : null;
		if ( null !== $same ) {
			return $same; // 有一筆被改過，整批都不啟用。
		}
		foreach ( isset( $def['bulk'] ) ? [] : array_keys( $plan['rows'] ) as $id ) {
			// 沒有批次啟用的是打開編輯頁存一次：會跟著變的，要跟核准單上寫的一樣。
			$turned = YSCartPromotionSeen::turned( $kind, $id, null === $held ? null : [ 'turns' => $held['turns'][ $id ] ?? [] ] );
			if ( null !== $turned ) {
				return new \WP_Error( $turned->get_error_code(), "{$def['label']} #{$id}：" . $turned->get_error_message() );
			}
		}
		if ( isset( $def['bulk'] ) ) {
			$res = self::bulk_submit( $kind, array_keys( $plan['rows'] ), $to ? 'activate' : 'deactivate' );
		} else {
			$active = self::ACTIVE_FIELD[ $kind ] ?? 'is_active';
			$res    = YSCartAdminSession::with(
				static function ( YSCartAdminSession $s ) use ( $kind, $def, $plan, $to, $active, $input ) {
					$notices = [];
					foreach ( array_keys( $plan['rows'] ) as $id ) {
						$one = YSCartFormOps::submit_form( $s, self::form_path( $kind, $id, $input ), [ 'id' => $def['form'] ], static fn( YSCartForm $f ) => $f->set( $active, $to ), null );
						if ( is_wp_error( $one ) ) {
							return $one;
						}
						$notices = array_merge( $notices, self::about( $id, count( $plan['rows'] ), $one['notices'] ) );
					}
					return [ 'notices' => $notices ];
				}
			);
		}
		$wrong  = [];
		$moved  = [];
		$unread = [];
		foreach ( $plan['rows'] as $id => $was ) {
			$row = self::row( $kind, $id );
			if ( null === $row && self::read_failed() ) {
				$unread[] = $id; // 1.4.8：讀不到不等於沒有改到。
				continue;
			}
			$now = null === $row ? null : ! empty( $row['is_active'] );
			if ( $now !== $to ) {
				$wrong[] = $id;
			}
			if ( null !== $now && $now !== ! empty( $was['is_active'] ) ) {
				$moved[] = $id;
			}
		}
		if ( [] !== $moved ) {
			YSCartPageCache::site( self::kind_name( $kind ) ); // 1.4.8：只改好一部分就出錯的也要清。
		}
		$state = $to ? '啟用' : '停用';
		$tally = self::tally(
			[
				'已經' . $state . '的'   => $moved,
				'沒有' . $state . '的'   => $wrong,
				'讀不到、還沒確認的' => $unread,
			]
		);
		if ( is_wp_error( $res ) ) {
			return [] === $moved ? $res : new \WP_Error( $res->get_error_code(), $res->get_error_message() . '讀回時' . $tally, $res->get_error_data() );
		}
		if ( [] !== $unread ) {
			return YSCartFormOps::unread_error( '改' . $def['label'] . '狀態', $res['notices'], '讀' . $def['label'] . '的資料表時資料庫沒有正常回覆。' . $tally, '請先用列表工具看現在的狀態，還沒改到的再送。' );
		}
		if ( [] !== $wrong ) {
			return YSCartFormOps::refused( self::concerning( $res['notices'], $wrong ), $state . $def['label'], 'YS CART 沒有' . ( [] === $moved ? '' : '全部' ) . $state . '。', $tally );
		}
		YSCartFormOps::log( 'YS MCP ' . ( $to ? '啟用' : '停用' ) . $def['label'], [ 'kind' => $kind, 'ids' => array_keys( $plan['rows'] ) ] );
		return self::with_red(
			[
				'kind'   => $kind,
				'active' => $to,
				'ids'    => array_keys( $plan['rows'] ),
			],
			$res['notices']
		);
	}

	/**
	 * 刪除的預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_delete( $input = null ) {
		$plan = self::plan_bulk( is_array( $input ) ? $input : [], 'delete' );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$rows = [];
		$what = self::kind_name( $plan['kind'] );
		foreach ( $plan['rows'] as $id => $row ) {
			$rows[] = [
				'label' => $what . ' #' . $id,
				'value' => sprintf( ! empty( $row['is_active'] ) ? /* translators: %s: 名稱 */ __( '「%s」（啟用中）→ 刪除', 'ys-mcp' ) : /* translators: %s: 名稱 */ __( '「%s」（停用）→ 刪除', 'ys-mcp' ), (string) ( $row[ self::KINDS[ $plan['kind'] ]['title'] ] ?? '' ) ),
				'tone'  => 'danger',
			];
		}
		if ( 'brand' === $plan['kind'] ) {
			$warn = [ __( 'YS CART 的品牌刪除是停用保留：品牌改成停用，資料列留著。', 'ys-mcp' ) ];
		} elseif ( 'category' === $plan['kind'] ) {
			$warn = [ __( 'YS CART 的分類刪除是停用保留：分類改成停用，商品移出這個分類（商品不刪），子分類改掛到上一層。', 'ys-mcp' ) ];
		} elseif ( in_array( $plan['kind'], [ 'coupon', 'discount' ], true ) ) {
			$warn = [ __( '有使用紀錄的 YS CART 會改成停用、不刪除（保留訂單上的紀錄）。', 'ys-mcp' ) ];
		} else {
			$warn = [ __( '刪除後不能復原。', 'ys-mcp' ) ];
		}
		return [
			'summary'  => sprintf( /* translators: 1: 幾筆 2: 種類 */ __( '刪除 %1$d 筆%2$s', 'ys-mcp' ), count( $plan['rows'] ), $what ),
			'rows'     => $rows,
			'warnings' => $warn,
		];
	}

	/**
	 * 刪除後讀回的結果說法。品牌、分類是 YS CART 的軟刪除（一律停用保留；分類另把商品移出、子分類改掛上一層）；
	 * 優惠券、折扣等是有使用紀錄才保留並停用。
	 *
	 * @param string                    $kind 種類。
	 * @param array<string, mixed>|null $row  刪除後讀回的資料列（null＝已刪除）。
	 */
	public static function delete_outcome( string $kind, ?array $row ): string {
		if ( null === $row ) {
			return 'deleted';
		}
		if ( ! empty( $row['is_active'] ) ) {
			return 'kept';
		}
		if ( 'brand' === $kind ) {
			return 'deactivated（YS CART 的品牌刪除是停用保留）';
		}
		if ( 'category' === $kind ) {
			return 'deactivated（YS CART 的分類刪除是停用保留：商品移出這個分類、子分類改掛上一層）';
		}
		return 'deactivated（有使用紀錄，YS CART 保留並停用）';
	}

	/**
	 * 刪除。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = self::plan_bulk( $input, 'delete' );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$kind = $plan['kind'];
		$def  = self::KINDS[ $kind ];
		if ( isset( $def['bulk'] ) ) {
			$res = self::bulk_submit( $kind, array_keys( $plan['rows'] ), 'delete' );
		} else {
			$res = YSCartAdminSession::with(
				static function ( YSCartAdminSession $s ) use ( $kind, $def, $plan ) {
					$notices = [];
					foreach ( $plan['rows'] as $id => $row ) {
						$one = self::link_action( $s, self::list_path( $kind, $row ), [ 'action' => 'delete', 'id' => (string) $id ] );
						if ( is_wp_error( $one ) ) {
							return $one;
						}
						$notices = array_merge( $notices, self::about( $id, count( $plan['rows'] ), $one ) );
					}
					return [ 'notices' => $notices ];
				}
			);
		}
		$said   = is_wp_error( $res ) ? [] : $res['notices'];
		$out    = [];
		$moved  = [];
		$left   = [];
		$unread = [];
		foreach ( $plan['rows'] as $id => $was ) {
			$row = self::row( $kind, $id );
			if ( null === $row && self::read_failed() ) {
				$unread[] = $id; // 讀不到不等於刪掉了。
				continue;
			}
			$out[ $id ] = self::delete_outcome( $kind, $row );
			if ( null === $row || ( empty( $row['is_active'] ) && ! empty( $was['is_active'] ) ) ) {
				$moved[] = $id;
			} elseif ( 'kept' === $out[ $id ] || YSCartAdmin::has_tone( self::concerning( $said, [ $id ] ), 'danger' ) ) {
				$left[] = $id; // 1.4.8：本來就停用的，頁面上有錯誤時不能當成 YS CART 保留並停用。
			}
		}
		if ( [] !== $moved ) {
			YSCartPageCache::site( self::kind_name( $kind ) ); // 1.4.8：只刪掉一部分就出錯的也要清。
		}
		$tally = self::tally(
			[
				'已經刪除或停用的'   => $moved,
				'沒有刪除的'         => $left,
				'讀不到、還沒確認的' => $unread,
			]
		);
		if ( is_wp_error( $res ) ) {
			return [] === $moved ? $res : new \WP_Error( $res->get_error_code(), $res->get_error_message() . '讀回時' . $tally, $res->get_error_data() );
		}
		if ( [] !== $unread ) {
			return YSCartFormOps::unread_error( '刪除' . $def['label'], $res['notices'], '讀' . $def['label'] . '的資料表時資料庫沒有正常回覆。' . $tally, '請先用列表工具看還在不在，不要直接再刪一次。' );
		}
		if ( [] !== $left ) {
			return YSCartFormOps::refused( self::concerning( $res['notices'], $left ), '刪除' . $def['label'], 'YS CART 沒有' . ( [] === $moved ? '' : '全部' ) . '刪除。', $tally );
		}
		YSCartFormOps::log( "YS MCP 刪除{$def['label']}", [ 'kind' => $kind, 'result' => $out ] );
		return self::with_red(
			[
				'kind'   => $kind,
				'result' => $out,
			],
			$res['notices']
		);
	}

	/**
	 * 啟用、停用、刪除都讀回確認了，頁面上卻有紅字（例：活動已啟用，但通知信沒有寄出）：那幾句放進 notices 與 warnings，不能不見（1.4.8）。
	 *
	 * @param array<string, mixed>                               $out     回傳內容。
	 * @param array<int, array{tone:string,text:string,id?:int}> $notices 送出後才出現的提示。
	 * @return array<string, mixed>
	 */
	private static function with_red( array $out, array $notices ): array {
		if ( YSCartAdmin::has_tone( $notices, 'danger' ) ) {
			$out['notices']  = $notices;
			$out['warnings'] = [ YSCartFormOps::landed_note( $notices, false, '這次的每一筆都已經讀回確認；請把這則訊息告訴使用者，照它說的確認。' ) ];
		}
		return $out;
	}

	/**
	 * 一次處理好幾筆時，每一筆讀回的結果列成幾句（純函式，1.4.8）；沒有的那一種不寫。
	 *
	 * @param array<string, int[]> $groups 說法 → ID。
	 */
	private static function tally( array $groups ): string {
		$out = '';
		foreach ( $groups as $label => $ids ) {
			$out .= [] === $ids ? '' : $label . '：#' . implode( '、#', $ids ) . '。';
		}
		return $out;
	}

	/**
	 * 一筆一筆送出時，提示記下是哪一筆、前面標出編號（純函式，1.4.8）；只有一筆就不標。
	 *
	 * @param int                                        $id      ID。
	 * @param int                                        $total   這次一共幾筆。
	 * @param array<int, array{tone:string,text:string}> $notices 這一筆的提示。
	 * @return array<int, array{tone:string,text:string,id?:int}>
	 */
	private static function about( int $id, int $total, array $notices ): array {
		return $total < 2 ? $notices : array_map(
			static fn( array $n ): array => [
				'tone' => $n['tone'],
				'text' => "#{$id} {$n['text']}",
				'id'   => $id,
			],
			$notices
		);
	}

	/**
	 * 跟這幾筆有關的提示（純函式，1.4.8）：about() 標了別筆的不算，一次送出好幾筆、沒有標的都算。
	 *
	 * @param array<int, array{tone:string,text:string,id?:int}> $notices 提示。
	 * @param int[]                                              $ids     ID。
	 * @return array<int, array{tone:string,text:string,id?:int}>
	 */
	private static function concerning( array $notices, array $ids ): array {
		return array_values( array_filter( $notices, static fn( array $n ): bool => ! isset( $n['id'] ) || in_array( $n['id'], $ids, true ) ) );
	}

	/* ───────────── 分類、品牌（固定 kind 的工具） ───────────── */

	/**
	 * 分類、品牌：有 id 就修改（要 expected），沒有就新增。
	 *
	 * @param string $kind  種類。
	 * @param mixed  $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function save_fixed( string $kind, $input ) {
		$input         = is_array( $input ) ? $input : [];
		$input['kind'] = $kind;
		if ( ! empty( $input['id'] ) ) {
			$input['changes'] = $input['fields'] ?? [];
			return self::update( $input );
		}
		return self::create( $input );
	}

	/**
	 * 帶入固定 kind。
	 *
	 * @param string $kind  種類。
	 * @param mixed  $input 輸入。
	 * @return array<string, mixed>
	 */
	private static function fixed( string $kind, $input ): array {
		$input         = is_array( $input ) ? $input : [];
		$input['kind'] = $kind;
		return $input;
	}

	/** @param mixed $input 輸入。 */
	public static function can_category( $input = null ) {
		return self::can( self::fixed( 'category', $input ) );
	}

	/** @param mixed $input 輸入。 */
	public static function can_brand( $input = null ) {
		return self::can( self::fixed( 'brand', $input ) );
	}

	/** @param mixed $input 輸入。 */
	public static function list_categories( $input = null ) {
		return self::list( self::fixed( 'category', $input ) );
	}

	/** @param mixed $input 輸入。 */
	public static function list_brands( $input = null ) {
		return self::list( self::fixed( 'brand', $input ) );
	}

	/** @param mixed $input 輸入。 */
	public static function save_category( $input = null ) {
		return self::save_fixed( 'category', $input );
	}

	/** @param mixed $input 輸入。 */
	public static function save_brand( $input = null ) {
		return self::save_fixed( 'brand', $input );
	}

	/** @param mixed $input 輸入。 */
	public static function validate_delete_category( $input = null ) {
		return self::validate_bulk( self::fixed( 'category', $input ) );
	}

	/** @param mixed $input 輸入。 */
	public static function preview_delete_category( $input = null ) {
		return self::preview_delete( self::fixed( 'category', $input ) );
	}

	/** @param mixed $input 輸入。 */
	public static function delete_category( $input = null ) {
		return self::delete( self::fixed( 'category', $input ) );
	}

	/** @param mixed $input 輸入。 */
	public static function validate_delete_brand( $input = null ) {
		return self::validate_bulk( self::fixed( 'brand', $input ) );
	}

	/** @param mixed $input 輸入。 */
	public static function preview_delete_brand( $input = null ) {
		return self::preview_delete( self::fixed( 'brand', $input ) );
	}

	/** @param mixed $input 輸入。 */
	public static function delete_brand( $input = null ) {
		return self::delete( self::fixed( 'brand', $input ) );
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 排程模式跟後台藏起來的 schedule_mode 一起補好（YSCartPromotionSchedule::filled()）。
	 *
	 * @param array<string, array<string, mixed>> $fields  表單上的欄位說明（看排程模式有哪些選項）。
	 * @param array<string, mixed>                $changes 要改的欄位。
	 * @return array<string, mixed>
	 */
	private static function with_schedule_mode( array $fields, array $changes ): array {
		return YSCartPromotionSchedule::filled( $fields, $changes );
	}

	/**
	 * 把要改的填進表單（還沒送出）：優惠先看核准單靠的那幾欄有沒有變、值行不行（用不用得到、是不是數字、少了什麼），再把改了類型就會打開的那幾格打開。
	 *
	 * @param YSCartForm           $form    當下的表單。
	 * @param string               $kind    種類。
	 * @param array<string, mixed> $changes 要改的欄位。
	 * @param array<string, mixed> $was     原來的值（建立時沒有）。
	 * @param array<string, mixed> $seen    核准單靠的那幾欄當時的值（YSCartPromotionSeen::approved()）。
	 * @return true|\WP_Error
	 */
	public static function fill( YSCartForm $form, string $kind, array $changes, array $was, array $seen = [] ) {
		if ( YSCartPromotionMap::has( $kind ) ) {
			$parts   = YSCartPromotionForm::parts( $form, $kind );
			$changes = self::with_schedule_mode( $parts['meta'], $changes );
			$bad     = YSCartPromotionSeen::error( $seen, $parts['meta'] ) ?? YSCartPromotionCheck::values( $kind, $changes, $was, $parts['meta'], $parts['new'] );
			if ( null !== $bad ) {
				return $bad;
			}
			foreach ( array_intersect( YSCartPromotionMap::rule( $kind )['opens'] ?? [], array_map( 'strval', array_keys( $changes ) ) ) as $name ) {
				$form->enable( $name );
			}
		}
		return YSCartFormOps::apply( $form, $changes, null, self::HIDDEN_OK );
	}

	/**
	 * AI 讀過一次優惠的編輯表單：記下每一欄叫什麼、有哪些選項、每一列的內容（YSCartFormMemo）。
	 *
	 * @param string               $kind 種類。
	 * @param int                  $id   ID；0＝新增表單。
	 * @param array<string, mixed> $page YSCartAdmin::load_form() 的結果。
	 * @param bool                 $rows 要不要記每一列的內容（剛存完的不記）。
	 * @return bool 有沒有存起來。
	 */
	public static function remember( string $kind, int $id, array $page, bool $rows = true ): bool {
		return YSCartFormMemo::remember( self::section( $kind, $id ), $page + YSCartPromotionForm::parts( $page['form'], $kind ), $rows );
	}

	/**
	 * 上面記的那一份；不是優惠、沒讀過、太久以前讀的回 null。
	 *
	 * @param string $kind 種類。
	 * @param int    $id   ID；0＝新增表單。
	 * @return array<string, mixed>|null
	 */
	private static function memo( string $kind, int $id ): ?array {
		return YSCartPromotionMap::has( $kind ) ? YSCartFormMemo::recall( self::section( $kind, $id ) ) : null;
	}

	/**
	 * 要先讀過才能開核准單：核准單要寫欄位在後台叫什麼、選項是哪一個。
	 *
	 * @param string $kind 種類。
	 * @param int    $id   ID；0＝新增表單。
	 */
	private static function read_first( string $kind, int $id ): \WP_Error {
		return new \WP_Error( 'ys_mcp_yscart_read_first', ( $id > 0 ? '這一筆要先讀過才能改' : '建立優惠要核准時，要先讀過新增表單' ) . "：先用 yscart-admin-form-get（kind={$kind}，id={$id}）讀一次，再送同樣的內容；已經核准的不用重新核准。", [ YSApprovalPreview::NO_TICKET => true ] );
	}

	/**
	 * 修改計畫（只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @param bool                 $check 送核准前的檢查與核准單才給 true：優惠要讀過才行，並檢查欄位、選項、用不用得到（執行時看當下的表單）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan_update( array $input, bool $check = false ) {
		$kind = self::kind_of( $input, null );
		if ( is_wp_error( $kind ) ) {
			return $kind;
		}
		$id  = (int) ( $input['id'] ?? 0 );
		$row = $id > 0 ? self::row( $kind, $id ) : null;
		if ( null === $row ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這筆' . self::KINDS[ $kind ]['label'] . '。' );
		}
		$changes  = (array) ( $input['changes'] ?? [] );
		$expected = (array) ( $input['expected'] ?? [] );
		$ok       = YSCartFormOps::check_input( $changes, $expected, true ); // 0.3.0-beta.12：同 create()。
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$active = self::ACTIVE_FIELD[ $kind ] ?? 'is_active';
		if ( ! empty( self::KINDS[ $kind ]['promotion'] ) && array_key_exists( $active, $changes ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '啟用或停用請用 yscart-promotion-set-active。' );
		}
		$ok = YSCartPromotionSchedule::conflict( $changes ) ?? YSCartFormOps::require_expected( $changes, $expected, static fn( string $n ) => 1 === preg_match( '/\[(new|n)\d*\]/', $n ) );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		foreach ( array_keys( $changes ) as $name ) {
			if ( YSCartFormOps::is_secret( (string) $name ) || YSCartFormOps::is_credential( (string) $name ) ) {
				return new \WP_Error( 'ys_mcp_yscart_secret_field', "「{$name}」是秘密或憑證欄位，不能經 MCP 修改。" );
			}
		}
		$sec  = self::section( $kind, $id );
		$memo = $check ? self::memo( $kind, $id ) : null;
		if ( null === $memo && $check && YSCartPromotionMap::has( $kind ) ) {
			return self::read_first( $kind, $id );
		}
		$marks = YSCartFormMemo::rows( $sec );
		$names = array_map( 'strval', array_keys( $changes ) );
		if ( null === $marks && [] !== preg_grep( YSCartRowMarks::ROW, $names ) ) {
			return new \WP_Error( 'ys_mcp_yscart_read_first', "要改的欄位用第幾列當編號，前面刪掉一列號碼就會變，要先讀過才能改（每改過一次也要重讀）：先用 yscart-admin-form-get（kind={$kind}，id={$id}）讀一次，再送同樣的內容。" );
		}
		foreach ( $names as $name ) {
			if ( 1 === preg_match( YSCartRowMarks::ROW, $name, $hit ) && ! isset( $marks[ $hit[1] ] ) && ! self::blank( $expected[ $name ] ?? null ) ) {
				return new \WP_Error( 'ys_mcp_yscart_content_changed', "上次讀到的沒有「{$hit[1]}」這一列。要改原有的列，請用 yscart-admin-form-get 重讀，照讀到的號碼給；要新增一列，編號用 new1，不用給 expected。" );
			}
		}
		if ( null !== $memo ) {
			$changes = self::with_schedule_mode( $memo['fields'], $changes );
			$bad     = YSCartPromotionCheck::error( $kind, $changes, $expected, $memo );
			if ( null !== $bad ) {
				return $bad;
			}
		}
		return [
			'kind'     => $kind,
			'id'       => $id,
			'row'      => $row,
			'changes'  => $changes,
			'expected' => $expected,
			'section'  => $sec,
			'remove'   => [],
			'memo'     => [ 'marks' => (array) $marks ] + ( $memo ?? [ 'fields' => array_fill_keys( $names, true ) ] ),
		];
	}

	/**
	 * 沒有值（null 或空字串）：新增一列時 expected 沒有東西可以抄。
	 *
	 * @param mixed $value 值。
	 */
	private static function blank( $value ): bool {
		return null === $value || '' === $value;
	}

	/**
	 * 這一筆的編輯表單在 YSCartFormMemo、YSCartRowMarks 裡怎麼稱呼（跟設定的區塊同一種寫法）。
	 *
	 * @param string $kind 種類。
	 * @param int    $id   ID。
	 * @return array{key: string, tab: string, item: string}
	 */
	public static function section( string $kind, int $id ): array {
		return [
			'key'  => 'record_' . $kind,
			'tab'  => '',
			'item' => (string) $id,
		];
	}

	/**
	 * 啟用停用／刪除計畫（只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @param string|null          $op    set_active／delete。
	 * @return array{kind:string, rows: array<int, array<string, mixed>>}|\WP_Error
	 */
	private static function plan_bulk( array $input, ?string $op ) {
		$kind = self::kind_of( $input, null );
		if ( is_wp_error( $kind ) ) {
			return $kind;
		}
		$def = self::KINDS[ $kind ];
		if ( empty( $def['promotion'] ) && 'set_active' === $op ) {
			return new \WP_Error( 'ys_mcp_invalid_input', $def['label'] . '的啟用狀態用一般的修改工具改。' );
		}
		if ( 'delete' === $op && ! isset( $def['bulk'] ) && ! isset( $def['link_delete'] ) ) {
			return new \WP_Error( 'ys_mcp_yscart_unsupported', 'YS CART 後台沒有刪除' . $def['label'] . '的功能（可以停用）。' );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $input['ids'] ?? [] ) ) ) ) );
		if ( [] === $ids || count( $ids ) > self::MAX_IDS ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'ids 要給 1～' . self::MAX_IDS . ' 個 ID。' );
		}
		$rows = [];
		foreach ( $ids as $id ) {
			$row = self::row( $kind, $id );
			if ( null === $row ) {
				return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到' . $def['label'] . " #{$id}。" );
			}
			$rows[ $id ] = $row;
		}
		return [
			'kind' => $kind,
			'rows' => $rows,
		];
	}

	/**
	 * 列表批次表單送出（ID 直接放進表單，與勾選送出的欄位相同）。
	 *
	 * @param string $kind   種類。
	 * @param int[]  $ids    ID。
	 * @param string $action activate／deactivate／delete。
	 * @return array{notices: array<int, array{tone:string,text:string}>}|\WP_Error
	 */
	private static function bulk_submit( string $kind, array $ids, string $action ) {
		$def = self::KINDS[ $kind ];
		[ $nonce, $field, $select ] = $def['bulk'];
		return YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $def, $nonce, $field, $select, $ids, $action ) {
				$res = YSCartFormOps::submit_form(
					$s,
					'admin.php?page=' . $def['page'],
					[ 'has_field' => $nonce ],
					static function ( YSCartForm $form ) use ( $field, $select, $ids, $action ) {
						$form->remove( $field );
						foreach ( $ids as $id ) {
							$form->add( $field, (string) $id );
						}
						if ( ! $form->has( $select ) ) {
							$form->add( $select, $action );
							return true;
						}
						return $form->set( $select, $action );
					},
					null
				);
				return is_wp_error( $res ) ? $res : [ 'notices' => $res['notices'] ];
			}
		);
	}

	/**
	 * 列表頁上的 nonce 連結動作。
	 *
	 * @param YSCartAdminSession    $s    工作階段。
	 * @param string                $page 頁面。
	 * @param array<string, string> $args 連結參數。
	 * @return array<int, array{tone:string,text:string}>|\WP_Error 新提示。
	 */
	private static function link_action( YSCartAdminSession $s, string $page, array $args ) {
		$res = $s->get_follow( YSCartAdminSession::admin_url( $page ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$bad = YSCartAdmin::access_problem( $res );
		if ( null !== $bad ) {
			return $bad;
		}
		$link = YSCartAdmin::find_link( $res['body'], $res['final_url'], $args );
		if ( '' === $link ) {
			return new \WP_Error( 'ys_mcp_yscart_form_missing', 'YS CART 後台列表上找不到 #' . ( $args['id'] ?? '' ) . ' 的刪除連結。' );
		}
		$before = YSCartAdmin::notices( $res['body'] );
		$next   = $s->press( $link );
		if ( is_wp_error( $next ) ) {
			return $next;
		}
		$bad = YSCartAdmin::access_problem( $next, true );
		if ( null !== $bad ) {
			return $bad;
		}
		$html = $next['body'];
		$loc  = '' !== $next['location'] ? $next['location'] : ( 200 === $next['code'] ? YSCartAdmin::script_redirect( $html, $link ) : '' );
		if ( '' !== $loc ) {
			$after = $s->get_follow( $loc );
			if ( ! is_wp_error( $after ) ) {
				$html = $after['body'];
			}
		}
		return YSCartFormOps::new_notices( $before, YSCartAdmin::notices( $html ) );
	}

	/**
	 * 新增／編輯頁路徑。
	 *
	 * @param string               $kind  種類。
	 * @param int                  $id    ID（0＝新增）。
	 * @param array<string, mixed> $input 輸入。
	 */
	public static function form_path( string $kind, int $id, array $input = [] ): string {
		$def  = self::KINDS[ $kind ];
		$path = 'admin.php?page=' . $def['page'] . '&' . ( $id > 0 ? 'action=edit&id=' . $id : $def['new'] );
		if ( isset( $def['source'] ) ) {
			$path .= '&source=' . $def['source'];
		}
		unset( $input );
		return $path;
	}

	/**
	 * 列表頁（用名稱搜尋，讓這筆出現在第一頁）。
	 *
	 * @param string               $kind 種類。
	 * @param array<string, mixed> $row  資料列。
	 */
	private static function list_path( string $kind, array $row ): string {
		$def  = self::KINDS[ $kind ];
		$path = 'admin.php?page=' . $def['page'];
		if ( in_array( $kind, [ 'category', 'brand' ], true ) ) {
			$path .= '&s=' . rawurlencode( mb_substr( (string) ( $row[ $def['title'] ] ?? '' ), 0, 40 ) );
		}
		return $path;
	}

	/**
	 * 最大 ID（找新建的那筆）。空表回 0；讀資料表時資料庫回錯誤（$wpdb->last_error 有字）回 null。
	 *
	 * @param string $kind 種類。
	 */
	private static function max_id( string $kind ): ?int {
		global $wpdb;
		$table = $wpdb->prefix . self::KINDS[ $kind ]['table'];
		$max   = $wpdb->get_var( "SELECT MAX(id) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀
		return null === $max && '' !== (string) $wpdb->last_error ? null : (int) $max;
	}

	/**
	 * YS CART 說建立的結果要另外核對（例：品牌「儲存結果尚未確認」、3.0.2 購物金活動 warning 語氣的「未能確認儲存，可能已寫入」，
	 * 資料可能已經寫進去）時回的錯誤。
	 *
	 * 這次建立的是哪一筆，先看 YS CART 重畫的表單上的 ID 欄位（品牌是 brand_id：YSBrandAdmin 把這次拿到的新 ID 放回表單，沒有寫入時是 0；
	 * 購物金活動是 campaign_id）：
	 * 大於 0 就是這一筆，寫出 ID 與名稱、叫呼叫端先讀它、不要再建立一次，欄位不對用修改工具改這一筆。
	 * 表單上沒有這次的 ID 才拿最大 ID 當線索：送出前沒讀到最大 ID 就不比（不說「比送出前新的」）；有比送出前新的那一筆時，
	 * 名稱跟這次送的一樣才說可能是這次的（只叫呼叫端先讀它，不叫呼叫端改它，那一筆可能是別人同時建的），名稱不同照事實說。
	 * 其他情況都接「先用列表找」。
	 *
	 * @param string               $kind       種類。
	 * @param int|null             $max_before 送出前的最大 ID（讀資料表時資料庫沒有正常回覆：null）。
	 * @param array<string, mixed> $result     YSCartFormOps::submit_form() 的結果（notices、html、final_url）。
	 * @param array<string, mixed> $changes    這次送出的欄位。
	 */
	private static function create_unconfirmed( string $kind, ?int $max_before, array $result, array $changes ): \WP_Error {
		$def   = self::KINDS[ $kind ];
		$label = $def['label'];
		$said  = YSCartAdmin::first_text( (array) ( $result['notices'] ?? [] ), [ 'danger' ] );
		$head  = 'YS CART 回報這次建立' . $label . '的儲存結果還沒確認（YS CART：' . ( '' !== $said ? $said : YSCartFormOps::unsure_text( (array) ( $result['notices'] ?? [] ) ) ) . '）。';
		$id    = self::form_id( $kind, $result );
		$sent  = self::sent_name( $kind, $changes );
		if ( $id > 0 ) {
			$row = self::row( $kind, $id );
			return new \WP_Error(
				'ys_mcp_yscart_uncertain',
				$head . 'YS CART 重畫的表單上帶著這次建立的' . $label . ' #' . $id . ( null !== $row ? '「' . (string) ( $row[ $def['title'] ] ?? '' ) . '」' : '' )
					. '：請先用 yscart-admin-form-get（kind=' . $kind . '，id=' . $id . '）讀它，比對這次要的欄位。不要再建立一次；有欄位不對，用 ' . self::update_tool( $kind ) . '（id=' . $id . '）改這一筆。',
				[
					'kind'   => $kind,
					'id'     => $id,
					'record' => $row,
				]
			);
		}
		if ( null === $max_before ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', $head . '送出前讀' . $label . '的資料表時資料庫沒有正常回覆，沒有送出前的最大 ID，YS CART 重畫的表單上也沒有這次的 ID，沒辦法判斷資料表裡哪一筆是這次建立的。' . self::find_next( $kind, $sent ) );
		}
		$max = self::max_id( $kind );
		if ( null === $max ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', $head . '送出後讀' . $label . '的資料表找新的那一筆時，資料庫沒有正常回覆。' . self::find_next( $kind, $sent ) );
		}
		if ( $max <= $max_before ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', $head . '送出後資料表裡沒有比送出前新的' . $label . '。' . self::find_next( $kind, $sent ) );
		}
		$row   = self::row( $kind, $max );
		$title = trim( (string) ( $row[ $def['title'] ] ?? '' ) );
		$found = $head . '送出後資料表裡有一筆比送出前新的' . $label . ' #' . $max . '「' . $title . '」';
		if ( '' !== $sent && $sent === $title ) {
			return new \WP_Error(
				'ys_mcp_yscart_uncertain',
				$found . '，名稱跟這次送的一樣，可能就是這次建立的（YS CART 重畫的表單上沒有這次的 ID，也可能是別人同時建的）：請先用 yscart-admin-form-get（kind=' . $kind . '，id=' . $max . '）讀它，比對這次要的欄位；是這次的就不要再建立一次。',
				[
					'kind'      => $kind,
					'candidate' => $max,
					'record'    => $row,
				]
			);
		}
		return new \WP_Error( 'ys_mcp_yscart_uncertain', $found . ( '' === $sent ? '，這次送出的欄位裡沒有名稱，沒辦法比對是不是這次建立的。' : '，但名稱跟這次送的不同。' ) . self::find_next( $kind, $sent ) );
	}

	/**
	 * 新增沒確認時 YS CART 重畫的表單上帶的這次 ID（品牌：brand_id）。這一種沒有 ID 欄位、表單讀不到、不是正整數都回 0。
	 *
	 * @param string               $kind   種類。
	 * @param array<string, mixed> $result YSCartFormOps::submit_form() 的結果（html、final_url）。
	 */
	private static function form_id( string $kind, array $result ): int {
		$def   = self::KINDS[ $kind ];
		$field = (string) ( $def['id_field'] ?? '' );
		if ( '' === $field ) {
			return 0;
		}
		$form  = YSCartForm::from_html( (string) ( $result['html'] ?? '' ), (string) ( $result['final_url'] ?? '' ), [ 'id' => $def['form'] ] );
		$value = $form instanceof YSCartForm ? $form->value( $field ) : null;
		return is_string( $value ) && 1 === preg_match( '/\A[1-9][0-9]{0,9}\z/D', $value ) ? (int) $value : 0;
	}

	/**
	 * 這次送出的名稱（品牌是 brand_name，其他跟資料表的名稱欄同名；沒送或不是純量回空字串）。
	 * 跟 YS CART 存名稱的做法一樣先用 sanitize_text_field() 整理（壓連續空白、去前後空白、< 轉義、拿掉標籤），
	 * 拿來跟資料表的名稱比對、寫進給呼叫端的列表搜尋提示。
	 *
	 * @param string               $kind    種類。
	 * @param array<string, mixed> $changes 這次送出的欄位。
	 */
	private static function sent_name( string $kind, array $changes ): string {
		$def  = self::KINDS[ $kind ];
		$name = $changes[ $def['title_field'] ?? $def['title'] ] ?? '';
		return is_scalar( $name ) ? sanitize_text_field( (string) $name ) : '';
	}

	/**
	 * 這一筆的名稱是不是這次送的（沒送名稱、讀不到那一筆都不算；純函式）。
	 *
	 * @param string                    $kind    種類。
	 * @param array<string, mixed>|null $row     讀回的那一筆。
	 * @param array<string, mixed>      $changes 這次送出的欄位。
	 */
	private static function same_name( string $kind, ?array $row, array $changes ): bool {
		$name = self::sent_name( $kind, $changes );
		return null !== $row && '' !== $name && $name === trim( (string) ( $row[ self::KINDS[ $kind ]['title'] ] ?? '' ) );
	}

	/**
	 * 送出後用這次送的名稱讀資料表：ID 比 $after 大、名稱是這個的最大 ID。沒有回 0；讀資料表時資料庫回錯誤（$wpdb->last_error 有字）回 null。
	 *
	 * @param string $kind  種類。
	 * @param string $name  這次送的名稱。
	 * @param int    $after 送出前的最大 ID（不知道時 0）。
	 */
	private static function name_id( string $kind, string $name, int $after ): ?int {
		global $wpdb;
		$def   = self::KINDS[ $kind ];
		$table = $wpdb->prefix . $def['table'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀、欄位與表名是常數
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$table} WHERE id > %d AND {$def['title']} = %s", $after, $name ) );
		return null === $id && '' !== (string) $wpdb->last_error ? null : (int) $id;
	}

	/**
	 * 比 $after 新的有幾筆。讀資料表時資料庫回錯誤回 null。
	 *
	 * @param string $kind  種類。
	 * @param int    $after 送出前的最大 ID。
	 */
	private static function new_count( string $kind, int $after ): ?int {
		global $wpdb;
		$table = $wpdb->prefix . self::KINDS[ $kind ]['table'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀、表名是常數
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id > %d", $after ) );
		return null === $count ? null : (int) $count;
	}

	/**
	 * YS CART 是不是確認寫進去之後才導回這一頁：YS CART 3.0.2 起，新增存好才導回、沒存好在同一頁顯示錯誤，
	 * 所以導回的網址帶 saved=1、沒有帶 id（帶 id 卻沒採用是另一回事，照沒拿到編號處理）時算確認。讀不到 YS CART 版本時不算。
	 *
	 * @param array<string, mixed> $result YSCartFormOps::submit_form() 的結果（query）。
	 */
	private static function saved_confirmed( array $result ): bool {
		$query = (array) ( $result['query'] ?? [] );
		return '1' === (string) ( $query['saved'] ?? '' ) && ! array_key_exists( 'id', $query )
			&& defined( 'YS_ECOMMERCE_VERSION' ) && version_compare( (string) YS_ECOMMERCE_VERSION, self::SAVED_CONFIRMED_SINCE, '>=' );
	}

	/**
	 * 這一種新增後導回網址上的 ID 要不要讀回那一筆核對名稱：YS CART 早於 url_id_checked_since 的版本存檔不檢查有沒有寫進去，
	 * 直接把 $wpdb->insert_id 放進網址，寫入失敗時那是同一次請求裡之前別的寫入拿到的 ID。讀不到 YS CART 版本時照舊版處理。
	 *
	 * @param string $kind 種類。
	 */
	private static function url_id_unchecked( string $kind ): bool {
		$since = (string) ( self::KINDS[ $kind ]['url_id_checked_since'] ?? '' );
		return '' !== $since && ( ! defined( 'YS_ECOMMERCE_VERSION' ) || version_compare( (string) YS_ECOMMERCE_VERSION, $since, '<' ) );
	}

	/**
	 * 新增送出了、但導回網址和回應頁表單上都沒有這次的 ID 時的結果（所有種類的新增都走這裡）。
	 *
	 * 送出前讀最大 ID 失敗（$max 是 null）：沒辦法判斷資料表裡哪一筆是這次建立的，不拿最大 ID 猜。
	 * 送出前讀得到、資料表有比送出前新的（$max 是最大的那一筆）：那一筆可能是別人同時建的，只當線索。
	 * 名稱跟這次送的一樣才說「可能是這次建立的（也可能是別人同時建的）」、叫呼叫端先讀它（candidate），不給修改提示、不帶 id；
	 * 名稱不同或這次沒送名稱就不提那一筆。
	 *
	 * YS CART 說存好了（導到別的頁面、或同一頁出現成功提示，頁面上都沒有錯誤訊息），而且送出後用這次送的名稱讀得到比送出前新的那一筆：
	 * 照實回已建立、但沒有拿到新紀錄的編號（id、record 是 null），下一步請呼叫端用列表找。
	 * 有的 YS CART 版本存檔不檢查有沒有寫進去（3.0.2 以前的會員等級一律印「會員等級已儲存」），所以讀不到這個名稱、讀資料表失敗、
	 * 這次沒送名稱都不回已建立；YS CART 確認寫進去才導回的 saved=1（saved_confirmed()）不看這一道，照已建立、沒拿到編號回。
	 * 名稱都用整理後的（sent_name()）比對。這些情況，加上導到的頁面有錯誤訊息、導回的網址帶的 ID 不是這次的（YS CART 沒有拿到新的 ID，或讀回那一筆對不上名稱）、
	 * 沒有導頁也沒有成功提示：沒辦法確認有沒有建立，回 ys_mcp_yscart_uncertain。
	 *
	 * @param string               $kind    種類。
	 * @param array<string, mixed> $result  YSCartFormOps::submit_form() 的結果。
	 * @param \WP_Error|null       $fail    導到的頁面上的錯誤（YSCartFormOps::failure()；沒有是 null）。
	 * @param array<string, mixed> $changes 這次送出的欄位。
	 * @param int                  $floor   送出前的最大 ID（送出前讀最大 ID 失敗：0）。
	 * @param int|null             $max     送出後比送出前新的最大 ID（送出前讀最大 ID 失敗：null）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function create_without_id( string $kind, array $result, ?\WP_Error $fail, array $changes, int $floor, ?int $max ) {
		$def     = self::KINDS[ $kind ];
		$label   = $def['label'];
		$notices = (array) ( $result['notices'] ?? [] );
		$moved   = YSCartFormOps::redirected( $result );
		$where   = 'YS CART 回的網址和頁面上都沒有這次的 ID';
		$row     = null;
		// 送出後用這次送的名稱讀資料表（比送出前新的那幾筆；沒有送出前的最大 ID 時整張表）：回已建立之前要讀得到，最大那一筆的名稱比對也看它。
		$name  = self::sent_name( $kind, $changes );
		$named = '' !== $name ? self::name_id( $kind, $name, $floor ) : 0;
		$match = null !== $max && '' !== $name && $named === $max;
		if ( $match ) {
			$row  = self::row( $kind, $max );
			$base = $where . '。送出後資料表裡比送出前新的最大一筆是' . $label . ' #' . $max . '「' . trim( (string) ( $row[ $def['title'] ] ?? '' ) ) . '」，名稱跟這次送的一樣，可能是這次建立的（也可能是別人同時建的）';
		} else {
			$base = ( null === $max ? '送出前讀' . $label . '的資料表時資料庫沒有正常回覆，沒有送出前的最大 ID，' : '' ) . $where;
			if ( '' === $name ) {
				$base .= null === $max ? '，這次送出的欄位裡也沒有名稱' : '，這次送出的欄位裡也沒有名稱，沒辦法拿送出後資料表裡比送出前新的那一筆來比對';
			} elseif ( null === $named ) {
				$base .= '，送出後用這次的名稱讀' . $label . '的資料表時，資料庫' . ( null === $max ? '也' : '' ) . '沒有正常回覆';
			} elseif ( 0 === $named ) {
				$base .= null === $max ? '，送出後資料表裡也沒有名稱是「' . $name . '」的' . $label : '，送出後資料表裡比送出前新的' . $label . '沒有一筆名稱是「' . $name . '」（可能都是別人同時建的）';
			} elseif ( null !== $max ) {
				$base .= '，送出後資料表裡比送出前新的最大一筆名稱跟這次送的不同（可能是別人同時建的）';
			}
		}
		$read = $match ? '：請先用 yscart-admin-form-get（kind=' . $kind . '，id=' . $max . '）讀它，確認是不是這次的，是的話不要再建立一次；不是的話' : '';
		$sent = '這次建立' . $label . '已經送出，';
		$qid  = (int) ( $result['query']['id'] ?? 0 );
		if ( null !== $fail ) {
			$why = $sent . ( $moved ? '導到的頁面上' : '送出後的頁面上' ) . '有錯誤訊息（YS CART：' . YSCartAdmin::first_text( $notices, [ 'danger' ] ) . '）。';
		} elseif ( $moved && array_key_exists( 'id', (array) ( $result['query'] ?? [] ) ) ) {
			// 網址上的 ID 比送出前的最大 ID 大卻走到這裡：是讀回那一筆對不上名稱、沒有採用（見 url_id_unchecked()）。
			$why = $sent . 'YS CART 導回的網址上帶的 ID 是 ' . $qid . ( $qid > $floor
				? '，這版 YS CART 存檔不檢查有沒有寫進去，網址上的 ID 可能是舊的；' . ( '' === $name ? '這次送出的欄位裡沒有名稱，沒辦法核對那一筆' : '讀回那一筆，沒有對上這次送的名稱' ) . '，不當成這次建立的。'
				: '，不是新紀錄的編號。' );
		} elseif ( ! $moved && ! YSCartAdmin::has_tone( $notices, 'success' ) ) {
			$why = $sent . 'YS CART 沒有導到別的頁面，也沒有出現已儲存的提示' . YSCartFormOps::said( $notices ) . '。';
		} elseif ( ( null === $named || $named <= 0 ) && ! self::saved_confirmed( $result ) ) {
			// YS CART 說存好了，但有的版本存檔不檢查有沒有寫進去：用這次的名稱讀不到（或沒送名稱、讀資料表失敗）就不回已建立。
			// YS CART 確認寫進去才導回的 saved=1（見 saved_confirmed()）不看這一道。
			$why = $sent . 'YS CART ' . ( $moved ? '存好後導到別的頁面' : '回了已儲存的提示' ) . '，但讀回資料表確認不了這次的' . $label . '有寫進去（有的 YS CART 版本存檔不檢查有沒有寫進去）。';
		} else {
			$why = '';
		}
		if ( '' !== $why ) {
			return new \WP_Error(
				'ys_mcp_yscart_uncertain',
				$why . $base . ( $match ? $read : '：這次沒有拿到新紀錄的編號，沒辦法確認有沒有建立。' ) . self::find_next( $kind, $name ),
				$match ? [
					'kind'      => $kind,
					'candidate' => $max,
					'record'    => $row,
				] : ''
			);
		}
		YSCartFormOps::log( "YS MCP 建立{$label}（沒有拿到編號）", [ 'kind' => $kind, 'fields' => array_keys( $changes ), 'candidate' => $match ? $max : null ] );
		$out = [
			'kind'     => $kind,
			'id'       => null,
			'created'  => true,
			'record'   => null,
			'notices'  => $notices,
			'note'     => ! empty( $def['promotion'] ) ? '已建立為停用狀態；確認內容後用 yscart-promotion-set-active 啟用。' : '',
			'warnings' => [
				'已建立，但這次沒有拿到新紀錄的編號（YS CART ' . ( $moved ? '存好後導到別的頁面' : '回了已儲存的提示' ) . '）：' . $base
					. ( $match ? $read . '，' : '，沒辦法判斷資料表裡哪一筆是這次建立的。' ) . '請用 ' . self::list_tool( $kind, $name ) . '找出這次建立的那一筆和它的編號；不要再建立一次。',
			],
		];
		if ( $match ) {
			$out['candidate'] = $max;
		}
		return $out;
	}

	/**
	 * 找這次建立的那一筆用的列表工具（含參數說明）。search 寫出整理後的名稱（sent_name()，跟 YS CART 存的一樣），沒送名稱時說「這次的名稱」。
	 *
	 * @param string $kind 種類。
	 * @param string $name 整理後的名稱（sent_name()）。
	 */
	private static function list_tool( string $kind, string $name ): string {
		$list = ! empty( self::KINDS[ $kind ]['promotion'] ) ? 'yscart-promotions-list（kind=' . $kind . '，' : ( 'brand' === $kind ? 'yscart-brands-list（' : 'yscart-categories-list（' );
		return $list . 'search 帶' . ( '' !== $name ? '「' . $name . '」' : '這次的名稱' ) . '）';
	}

	/**
	 * 建立送出了、找不到新的那一筆時的下一步：先用列表找，免得重複建立。
	 *
	 * @param string $kind 種類。
	 * @param string $name 整理後的名稱（sent_name()）。
	 */
	private static function find_next( string $kind, string $name ): string {
		return '請先用 ' . self::list_tool( $kind, $name ) . '找一次：已經有這次建立的那一筆就不要再建立一次；沒有再送一次。';
	}

	/**
	 * 修改送出了、結果要另外核對時的下一步：先讀這一筆比對。
	 *
	 * @param string $kind 種類。
	 * @param int    $id   ID。
	 */
	private static function update_next( string $kind, int $id ): string {
		return '請先用 yscart-admin-form-get（kind=' . $kind . '，id=' . $id . '）讀一次目前的值，比對這次要改的欄位：已經是要的就不用再送；還沒改到的，expected 換成讀到的值再送一次。';
	}

	/**
	 * 改這一種資料的工具名。
	 *
	 * @param string $kind 種類。
	 */
	private static function update_tool( string $kind ): string {
		if ( ! empty( self::KINDS[ $kind ]['promotion'] ) ) {
			return 'yscart-promotion-update';
		}
		return 'brand' === $kind ? 'yscart-brand-save' : 'yscart-category-save';
	}

	/**
	 * 取 kind。
	 *
	 * @param mixed       $input 輸入。
	 * @param string|null $fixed 工具固定的 kind。
	 * @return string|\WP_Error
	 */
	private static function kind_of( $input, ?string $fixed ) {
		$kind = $fixed ?? ( is_array( $input ) ? (string) ( $input['kind'] ?? '' ) : '' );
		return isset( self::KINDS[ $kind ] ) ? $kind : new \WP_Error( 'ys_mcp_invalid_input', 'kind 只能是：' . implode( '、', array_keys( self::KINDS ) ) . '。' );
	}
}
