<?php
/**
 * yscart：商品頁籤（YS CART 3.0.2）——全站頁籤順序與全域頁籤、單件商品自己的頁籤
 *
 * 全站（商店設定 → 商品與前台 → 商品頁籤，YSGlobalTabsSettingsPage）：
 * - 讀取、驗證、預覽（核准前不開工作階段）：YSProductTabRepository::global_rows() 照後台表單的輸出規則整理（rows_from_store()）；
 *   執行時才開後台那張表單（loopback，YSCartAdminSession），用表單上的列算雜湊並當成要送回的原值。兩邊是同一套規則，
 *   所以讀取時的 hash 和執行時表單的 hash 對得上；對不上就當成被改過而拒絕。範本、標題空白的壞列不在表單上，YS CART 存檔時照舊保留。
 * - 寫入是「整份順序」：tabs 照新順序列出每一列（d＝商品描述、p＝每件商品自己的頁籤、g{id}＝現有全域頁籤、new＝新增），
 *   刪除要把 id 放進 delete；每個現有的全域頁籤都要出現或明列刪除，固定項目不能刪、不能少、不能重複（YS CART 也這樣擋）。
 *   沒提到的欄位沿用表單原值，表單其他欄位（nonce、完整性標記）原樣送回；YS CART 的驗證、分類核對、交易照常跑。
 * - 會改變所有商品頁：永遠要管理員核准（ALWAYS_APPROVAL 雙保險）；樂觀鎖 expected_hash（global-tabs-get 回傳）。
 *
 * 單件商品（商品編輯頁的「商品頁籤」區塊，YSProductTabsEditorSection＋YSProductTabFormParser）：
 * - 讀：YSProductTabRepository 的兩張表＋YSProductTabState::admin_state()（後台編輯頁用的同一個函式），回 baseline。
 * - 寫：開商品編輯頁表單，核對表單上的 ys_ec_tabs_baseline 和 expected_baseline、現在的資料庫狀態三者相同才送；
 *   只換頁籤欄位（自訂頁籤 ys_ec_tabs[cN]、全域頁籤狀態 ys_ec_tabs_globals[gid]、描述開關），商品其他欄位原樣送回。
 *   送出後用 admin_state() 讀回，比對 MCP 算的基準值。
 * - 內容（兩邊都一樣；0.4.0 合併主線 0.3.0-beta.12 後）：
 *   1. 主線的 YSHtmlGuard::check_document()：新的或改動的不安全 HTML（事件屬性、script、iframe、object、embed、base、
 *      meta http-equiv、送到外站的表單、javascript:／vbscript:／data:text/html 網址，含實體編碼）拒收（ys_mcp_unsafe_html，錯誤帶 details）；
 *      舊內容本來就有、這次沒動到的只警告。舊值：全站頁籤是那一列現在的內容、新增列沒有；單件商品的自訂頁籤用 pair_custom() 對到原本的頁籤；
 *      全域頁籤覆寫是這件商品原本的覆寫內容（原本不是覆寫就沒有）。一律不吃「允許原始 HTML」：存檔前一律過 wp_kses_post，原始 HTML 也存不進去。
 *   2. YS CART 規則另外擋的（YSCartWriteTools::description_violations()：style 標籤、link、meta、form 這類 YSHtmlGuard 不管的）：
 *      同樣只擋新的（ys_mcp_yscart_html_rejected，帶 details），舊內容本來就有的只警告。
 *   3. 再過 wp_kses_post（和商品描述工具相同；即使綁定帳號有 unfiltered_html 也不放寬）。
 * - 標題：主線 YSHtmlGuard::check_value() 的純文字欄位（text_paths；不看危險網址，HTML、事件屬性、逃出引號照查，舊值同上），
 *   再過 sanitize_text_field，1～255 字。為什麼是純文字：YS CART 3.0.2 前台 templates/products/product-detail.php:459 用 esc_html() 輸出、
 *   分頁 id 用 sanitize_title()（YSProductDetailShortcode.php:331 的說明「原文，範本輸出時才 esc_html」）；後台表單放進 hidden 欄位時
 *   經 YSAdminFormPartial::hidden_input() 逸出、列上名稱用 esc_html／esc_attr。沒有放進網址（href、src）的地方。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSCartTabTools {

	/** 商店設定頁。 */
	public const SETTINGS_PAGE = 'ys-ec-settings';

	/** 全站頁籤的設定分頁。 */
	public const GLOBAL_PATH = 'admin.php?page=ys-ec-settings&tab=product_tabs';

	/** 商店設定的表單（每個分頁共用 id；是不是商品頁籤分頁另外核）。 */
	public const GLOBAL_MATCH = [ 'id' => 'ys-ec-settings-form' ];

	/** 全站頁籤送出後讀不到結果時的下一步：改既有的頁籤先讀再比；新增的頁籤先找剛建立的那一個，找到就不要再用 new 送。 */
	public const GLOBAL_NEXT = '請用 yscart-global-tabs-get 讀一次目前的設定（會拿到新的 hash），比對這次要改的頁籤：改既有的頁籤，已經是要的就不用再送；這次新增的頁籤（key: "new"），先看清單裡有沒有剛建立的那一個（同名），有就不要再用 new 送一次。還沒改到的，用新的 hash 再送一次。';

	/** YS CART 的上限（YSProductTabState）。 */
	public const MAX_GLOBAL = 30;

	/** 預覽「HTML 原文」列最多列幾個字（和 rest-request 的參數列一樣）。 */
	private const SOURCE_LIMIT = 600;

	/**
	 * 去向列（「連結與表單指向」「會自動載入」）最多列幾個網域：超過就改紅色、只列前面這些，
	 * 其餘請核准的人看完整參數。免得一長串誘餌網域把真正的外站擠到核准頁每列的字數上限之後。
	 */
	public const TARGET_LIST_MAX = 20;

	/** 去向列每一項最多幾個字：太長的名稱只留頭 40 字與尾巴（網域的尾巴才是真正的網站），20 項加起來也在每列上限之內。 */
	private const TARGET_ITEM_MAX = 120;

	/**
	 * 一次新增或改內容的頁籤最多幾個：每個會在預覽多 3 列（HTML 原文、連結、自動載入），全部排在最前面，
	 * 要在核准畫面的列數上限（YSApprovalPreview::MAX_ROWS = 60）之內，不能被擠到「還有 N 列沒有顯示」。
	 */
	public const MAX_CONTENT_CHANGES = 15;

	public const MAX_CUSTOM = 20;
	public const MAX_TITLE  = 255;

	/** YS CART 規則（YSCartWriteTools::description_violations）各代碼的說明（錯誤 details 的 message；角括號換成 ‹›，同 YSHtmlGuard）。 */
	private const RULE_TEXT = [
		'script'          => '‹script› 標籤',
		'style_tag'       => '‹style› 標籤（樣式請用 style 屬性）',
		'iframe'          => '‹iframe› 嵌入',
		'embedded_object' => '‹object›、‹embed›、‹applet›、‹form›、‹meta›、‹link›、‹base› 標籤',
		'event_attribute' => '事件屬性（onclick…）',
		'javascript_url'  => 'javascript:／vbscript:／data: 網址',
	];

	/** 頁籤內容長度上限（和商品描述相同）。 */
	public const MAX_CONTENT = YSCartWriteTools::MAX_DESCRIPTION;

	private const STATE      = '\YangSheep\Ecommerce\Services\ProductTabs\YSProductTabState';
	private const REPOSITORY = '\YangSheep\Ecommerce\Services\ProductTabs\YSProductTabRepository';
	private const PAGE_CLASS = '\YangSheep\Ecommerce\Admin\YSGlobalTabsSettingsPage';

	/** 表單上全域頁籤列的欄位名。 */
	private const ROW_FIELD = '/\Ays_ec_global_tabs\[([a-z0-9]{1,16})\]\[(id|type|title|content|apply_to|active|categories)\](\[\])?\z/D';

	/** 送出前要移到最後的完整性標記（瀏覽器送出時它們在表單最後）。 */
	private const TAIL_FIELDS = [ 'ys_ec_form_complete', 'ys_ec_form_end' ];

	/** 這個站有沒有 3.0.2 的商品頁籤。 */
	public static function available(): bool {
		return class_exists( self::STATE ) && class_exists( self::REPOSITORY ) && class_exists( self::PAGE_CLASS );
	}

	/**
	 * 權限（全站頁籤）：manage_options＋商店設定頁看得到。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_global( $input = null ) {
		unset( $input );
		return YSCartEnv::can( self::SETTINGS_PAGE, '管理全站商品頁籤' );
	}

	/**
	 * 權限（單件商品）：商品頁看得到＋YS CART 的逐商品判斷。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_product( $input = null ) {
		return YSCartEnv::can_product( YSPermission::int_arg( $input, 'product_id' ), '修改這個商品的頁籤' );
	}

	/* ═══════════════ 全站頁籤 ═══════════════ */

	/**
	 * 讀全站頁籤順序與全域頁籤。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function global_get( $input = null ) {
		unset( $input );
		$rows = self::store_rows();
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$names = self::category_names();
		$tabs  = 0;
		$out   = [];
		foreach ( $rows as $row ) {
			$out[] = self::show_global_row( $row, $names, true );
			$tabs += 'tab' === $row['type'] ? 1 : 0;
		}
		return [
			'tabs'       => $out,
			'hash'       => self::global_hash( $rows ),
			'count'      => $tabs,
			'max_global' => self::MAX_GLOBAL,
			'note'       => '照前台顯示順序。要改用 yscart-global-tabs-update：tabs 照新的順序列出每一列的 key（d＝商品描述、p＝每件商品自己的頁籤、g{id}＝全域頁籤），'
				. '只放要改的欄位（d 只能改 active；p 不能改；全域頁籤可改 title、content、apply_to（all／categories）、categories（分類 ID）、active），'
				. '新增用 key: "new" 並給 title；刪除把 id 放進 delete；expected_hash 放這裡的 hash。範本與標題空白的壞列不在這裡，YS CART 存檔時會保留。',
		];
	}

	/**
	 * 驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_global_update( $input = null ) {
		$plan = self::global_plan( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 預覽：順序、逐列改前改後、新增、刪除。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_global_update( $input = null ) {
		$plan = self::global_plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$names   = self::category_names();
		$before  = [];
		$rows    = [];
		$src     = [];
		$changed = 0;
		foreach ( $plan['current'] as $row ) {
			$before[ $row['key'] ] = $row;
		}
		$kept_old = array_values( array_filter( $plan['current'], static fn( $r ) => ! ( $r['id'] > 0 && in_array( $r['id'], $plan['deleted'], true ) ) ) );
		$kept_new = array_values( array_filter( $plan['rows'], static fn( $r ) => isset( $before[ $r['key'] ] ) ) );
		if ( array_column( $kept_old, 'key' ) !== array_column( $kept_new, 'key' ) ) {
			$rows[] = [
				'label' => __( '順序', 'ys-mcp' ),
				'value' => implode( __( '、', 'ys-mcp' ), array_map( [ self::class, 'row_label' ], $plan['current'] ) ) . ' → ' . implode( __( '、', 'ys-mcp' ), array_map( [ self::class, 'row_label' ], $plan['rows'] ) ),
				'tone'  => 'warning',
			];
			++$changed;
		}
		foreach ( $plan['rows'] as $row ) {
			$now = self::row_text( self::show_global_row( $row, $names, false ) );
			if ( ! isset( $before[ $row['key'] ] ) ) {
				$rows[] = [
					'label' => __( '新增', 'ys-mcp' ),
					'value' => $now . self::content_hint( $row['content'] ),
					'tone'  => 'warning',
				];
				$src = array_merge( $src, self::source_rows( sprintf( /* translators: %s: 頁籤名稱 */ __( '新增「%s」', 'ys-mcp' ), (string) $row['title'] ), (string) $row['content'] ) );
				++$changed;
				continue;
			}
			$old  = $before[ $row['key'] ];
			$was  = self::row_text( self::show_global_row( $old, $names, false ) );
			$same = $was === $now && $old['content'] === $row['content'];
			$rows[] = [
				'label' => sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), self::row_label( $old ), $row['key'] ),
				'value' => $same ? sprintf( /* translators: %s: 目前的設定 */ __( '%s（不變）', 'ys-mcp' ), $now ) : $was . ' → ' . $now . ( $old['content'] !== $row['content'] ? self::content_hint( $row['content'] ) : '' ),
				'tone'  => $same ? 'normal' : 'warning',
			];
			if ( $old['content'] !== $row['content'] ) {
				$src = array_merge( $src, self::source_rows( sprintf( /* translators: 1: 頁籤名稱 2: 頁籤代號 */ __( '%1$s（%2$s）新內容', 'ys-mcp' ), self::row_label( $old ), $row['key'] ), (string) $row['content'] ) );
			}
			$changed += $same ? 0 : 1;
		}
		foreach ( $plan['deleted'] as $id ) {
			$old = null;
			foreach ( $plan['current'] as $row ) {
				if ( $row['id'] === $id ) {
					$old = $row;
				}
			}
			$rows[] = [
				'label' => __( '刪除', 'ys-mcp' ),
				'value' => null !== $old ? self::row_text( self::show_global_row( $old, $names, false ) ) : '#' . $id,
				'tone'  => 'danger',
			];
			++$changed;
		}
		$warnings = array_merge(
			[ __( '全站頁籤會立刻改變所有商品頁（套用範圍內的每一件商品）；刪除的全域頁籤，覆寫過它的商品也不會再顯示。', 'ys-mcp' ) ],
			$plan['warnings'],
			self::unfiltered_warning( $plan['current'], $plan['rows'] ),
			[ __( '執行時會重開後台表單，和 expected_hash 不同就不送出。', 'ys-mcp' ) ]
		);
		return [
			'summary'  => sprintf( /* translators: 1: 變動項數 2: 全域頁籤總數 */ __( '修改全站商品頁籤：%1$s 項變動（全域頁籤共 %2$s 個）', 'ys-mcp' ), $changed, count( array_filter( $plan['rows'], static fn( $r ) => 'tab' === $r['type'] ) ) ),
			'rows'     => self::preview_rows( $src, $rows ),
			'warnings' => $warnings,
		];
	}

	/**
	 * 整份更新全站頁籤。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function global_update( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$used   = null;
		$prior  = self::store_rows(); // 1.4.0 複審 D1：存完讀回再檢查的基準（資料表裡寫入前的列）。
		$result = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $input, &$used ) {
				$res = YSCartFormOps::submit_form(
					$s,
					self::GLOBAL_PATH,
					self::GLOBAL_MATCH,
					static function ( YSCartForm $form ) use ( $input, &$used ) {
						$plan = self::global_plan_from_form( $input, $form );
						if ( is_wp_error( $plan ) ) {
							return $plan;
						}
						$used = $plan;
						self::apply_global( $form, $plan );
						return true;
					},
					null
				);
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$after = YSCartAdmin::load_form( $s, self::GLOBAL_PATH, self::GLOBAL_MATCH );
				// 重開的頁面讀不到設定（read_failed）或不是商品頁籤分頁：當成讀不到，不當成讀回 0 列。
				$problem      = is_wp_error( $after ) ? $after : self::global_form_problem( $after['form'] );
				$res['after'] = null !== $problem ? $problem : self::form_global_rows( $after['form'] );
				return $res;
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// 送出的回應頁本身讀不到頁籤設定（YS CART 同一個請求先存再畫頁，畫頁時讀不到全域表就只印一句錯誤、表單只剩 read_failed 標記）：
		// 那句說的是這一頁讀不到，不是這次被拒。不走 failure()，改看重開設定頁的讀回：一致照成功回、讀不到回 uncertain、
		// 沒有存檔成功的提示又讀回不同回沒存。
		$unreadable = self::page_unreadable( $result );
		$fail       = $unreadable ? null : YSCartFormOps::failure( $result['notices'], '儲存全站商品頁籤' );
		if ( null !== $fail ) {
			return $fail;
		}
		// 1.4.0 複審 D2 L5：可能已經寫入（YS CART 回報資料庫沒有正常回覆、或送出後讀不回表單）時，也先讀資料表再檢查一次，
		// 有新的就換回再回錯誤；沒有再照讀回寫結果。
		$prior = is_wp_error( $prior ) ? (array) ( $used['current'] ?? [] ) : $prior;
		// YS CART 回「儲存時資料庫沒有正常回覆」（store_unknown）：送出後已經重開設定頁，先比讀回再寫結果。
		$unconfirmed = self::has_unconfirmed( (string) ( $result['html'] ?? '' ), $result['notices'] );
		if ( is_wp_error( $result['after'] ) ) {
			$recheck = self::global_recheck( $prior, $used, $result['after'] );
			if ( null !== $recheck ) {
				return $recheck;
			}
			if ( $unconfirmed ) {
				return self::global_unconfirmed( $result['after'], null );
			}
			return new \WP_Error( 'ys_mcp_yscart_uncertain', '這次的全站頁籤設定已經送出，送出後重開設定頁讀不到：' . $result['after']->get_error_message() . ' ' . self::GLOBAL_NEXT );
		}
		$check   = self::verify_global( (array) $used['rows'], $result['after'] );
		$same    = $unconfirmed ? self::global_unconfirmed( $result['after'], $check ) : '';
		if ( is_wp_error( $same ) ) {
			return self::global_recheck( $prior, $used, $result['after'] ) ?? $same;
		}
		$success = YSCartAdmin::has_tone( $result['notices'], 'success' );
		if ( ! $check['verified'] && ! $success && ( $check['structural'] || $unreadable ) ) {
			return new \WP_Error( 'ys_mcp_yscart_write_refused', 'YS CART 沒有儲存這次修改（讀回的頁籤和送出的不同）' . YSCartFormOps::said( $result['notices'] ) . '。請用 yscart-global-tabs-get 重讀。' );
		}
		// 1.4.0 複審 D1：實際存下的頁籤標題、內容再檢查一次會讀資料的短代碼（YS CART 存檔依綁定帳號權限過濾之後才拼出來的）。
		// 基準：寫入前資料表裡的列與送出的列。有新的就換回寫入前的列（讀回核對）並清整站的頁面快取（全站頁籤出現在每個商品頁）。
		$recheck = self::global_recheck( $prior, $used, $result['after'] );
		if ( null !== $recheck ) {
			return $recheck;
		}
		YSCartFormOps::log(
			'YS MCP 修改全站商品頁籤',
			[
				'order'   => array_map( static fn( $r ) => $r['key'], $used['rows'] ),
				'deleted' => $used['deleted'],
				'new_ids' => $check['new_ids'],
			]
		);
		YSCartPageCache::site( __( '全站頁籤|清快取', 'ys-mcp' ) );
		$names = self::category_names();
		$out   = [
			'updated'  => true,
			'tabs'     => array_map( static fn( $r ) => self::show_global_row( $r, $names, false ), $result['after'] ),
			'hash'     => self::global_hash( $result['after'] ),
			'new_ids'  => $check['new_ids'],
			'deleted'  => $used['deleted'],
			'verified' => $check['verified'],
			'notices'  => $result['notices'],
			// 0.4.0 合併主線：計畫的警告（舊內容本來就有的不安全 HTML、被 WordPress 過濾調整過）也回給 AI。
			'warnings' => array_values( (array) ( $used['warnings'] ?? [] ) ),
		];
		if ( '' !== $same ) {
			$out['warnings'][] = $same;
		}
		if ( $unreadable ) {
			$out['warnings'][] = '送出後的回應頁讀不到頁籤設定（YS CART：' . YSCartAdmin::first_text( $result['notices'], [ 'danger' ] ) . '），這次的結果是照重開設定頁讀回的內容判斷的。';
		}
		if ( ! $check['verified'] ) {
			$out['warning'] = '讀回後有地方和送出的不同（YS CART 可能過濾或正規化了）：' . implode( '；', array_slice( $check['differs'], 0, 8 ) ) . '。';
		}
		return $out;
	}

	/* ═══════════════ 單件商品頁籤 ═══════════════ */

	/**
	 * 讀一件商品的頁籤。
	 *
	 * @param mixed $input 輸入（product_id）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function product_get( $input = null ) {
		$id   = YSPermission::int_arg( $input, 'product_id' );
		$read = self::product_read( $id );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		$state   = $read['state'];
		$state_g = $state['globals'];
		$names   = self::category_names();
		$globals = [];
		foreach ( $read['globals'] as $row ) {
			$gid  = (int) $row['id'];
			$mine = $state_g[ $gid ] ?? null;
			$one  = [
				'id'          => $gid,
				'title'       => (string) $row['tab_title'],
				'site_active' => 1 === (int) ( $row['is_active'] ?? 0 ) && in_array( (string) ( $row['apply_to'] ?? '' ), [ 'all', 'categories' ], true ),
				'apply_to'    => (string) ( $row['apply_to'] ?? '' ),
				'categories'  => self::show_categories( self::decode_ids( $row['apply_ids'] ?? null ), $names ),
				'mode'        => null === $mine ? 'show' : (string) $mine['mode'],
			];
			if ( 'override' === $one['mode'] ) {
				$one['override'] = [
					'title'   => (string) ( $mine['title'] ?? '' ),
					'content' => (string) ( $mine['content'] ?? '' ),
					'active'  => 1 === (int) ( $mine['active'] ?? 0 ),
				];
			}
			$globals[] = $one;
		}
		$orphans = count( array_filter( $state['custom'], static fn( $t ) => ! empty( $t['orphan'] ) ) );
		$out     = [
			'product_id'         => $id,
			'custom'             => array_map(
				static fn( $t ) => [
					'title'   => (string) $t['title'],
					'content' => (string) $t['content'],
					'active'  => 1 === (int) $t['active'],
					'orphan'  => ! empty( $t['orphan'] ),
				],
				$state['custom']
			),
			'globals'            => $globals,
			'description_active' => 1 === (int) $state['desc'],
			'baseline'           => (string) $state['baseline'],
			'max_custom'         => self::MAX_CUSTOM,
			'note'               => '要改用 yscart-product-tabs-update：custom 是這件商品自己的頁籤（整組取代、照順序，最多 ' . self::MAX_CUSTOM . ' 個）；'
				. 'globals 是全域頁籤 id → {mode: show（預設顯示）｜hide（這件不顯示）｜override（這件改用自己的標題與內容）}；description_active 是這件商品要不要顯示「商品描述」；'
				. 'expected_baseline 放這裡的 baseline。全域頁籤本身（標題、內容、套用範圍、順序）用 yscart-global-tabs-update 改。',
		];
		if ( $orphans > 0 ) {
			$out['warning'] = '有 ' . $orphans . ' 個自訂頁籤標了 orphan：原本覆寫的全域頁籤已經刪除，後台當成關閉的自訂頁籤顯示；下次儲存這件商品的頁籤時會變成一般自訂頁籤（YS CART 後台存檔也一樣）。';
		}
		return $out;
	}

	/**
	 * 驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_product_update( $input = null ) {
		$prep = self::product_plan_input( is_array( $input ) ? $input : [] );
		return is_wp_error( $prep ) ? $prep : ( YSCartProductForm::status_problem( (int) $prep['product_id'] ) ?? true );
	}

	/**
	 * 預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_product_update( $input = null ) {
		$prep = self::product_plan_input( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $prep ) ) {
			return $prep;
		}
		$parts = self::product_preview_parts( $prep );
		return [
			'summary'  => sprintf( /* translators: %s: 商品 ID */ __( '修改商品 #%s 的頁籤', 'ys-mcp' ), $prep['product_id'] ),
			'rows'     => self::preview_rows( $parts['source'], $parts['rows'] ),
			'warnings' => array_merge(
				$parts['warnings'],
				[ __( '用 YS CART 後台的商品編輯表單送出（商品其他欄位原樣送回）；執行時表單上的頁籤基準值和 expected_baseline 不同就不送出。', 'ys-mcp' ) ]
			),
		];
	}

	/**
	 * 單件商品頁籤的預覽內容（只讀；product-tabs-update 與 1.4.0 批次上架共用）：
	 * source＝新的或改過內容的頁籤的 HTML 原文與去向列（每段內容一組，key＝內容），rows＝其他變動列，warnings＝計畫的警告。
	 *
	 * @param array<string, mixed> $prep product_plan_input() 或 plan_new_product() 的結果。
	 * @return array{source: array<int, array<string, string>>, rows: array<int, array<string, string>>, warnings: string[], contents: array<int, array{label: string, html: string}>}
	 */
	public static function product_preview_parts( array $prep ): array {
		$state  = $prep['state'];
		$plan   = $prep['plan'];
		$titles = [];
		foreach ( $prep['globals'] as $row ) {
			$titles[ (int) $row['id'] ] = (string) $row['tab_title'];
		}
		$rows   = [];
		$src    = [];
		$html   = [];
		$old    = implode( __( '、', 'ys-mcp' ), array_map( [ self::class, 'custom_text' ], $state['custom'] ) );
		$new    = implode( __( '、', 'ys-mcp' ), array_map( [ self::class, 'custom_text' ], $plan['custom'] ) );
		$same_c = self::custom_list( $state['custom'] ) === self::custom_list( $plan['custom'] );
		$rows[] = [
			'label' => __( '這件商品自己的頁籤', 'ys-mcp' ),
			'value' => $same_c ? sprintf( __( '%s（不變）', 'ys-mcp' ), '' !== $new ? $new : __( '（無）', 'ys-mcp' ) ) : ( '' !== $old ? $old : __( '（無）', 'ys-mcp' ) ) . ' → ' . ( '' !== $new ? $new : __( '（無）', 'ys-mcp' ) ),
			'tone'  => $same_c ? 'normal' : 'warning',
		];
		// 新的或內容改過的自訂頁籤，列出會存進去的 HTML 原文與連結去向（排在預覽最前面）。
		foreach ( self::product_new_custom( $state, $plan ) as $tab ) {
			$src    = array_merge( $src, self::source_rows( sprintf( /* translators: %s: 頁籤名稱 */ __( '自訂頁籤「%s」', 'ys-mcp' ), (string) $tab['title'] ), (string) $tab['content'] ) );
			$html[] = [
				'label' => sprintf( /* translators: %s: 頁籤名稱 */ __( '自訂頁籤「%s」', 'ys-mcp' ), (string) $tab['title'] ),
				'html'  => (string) $tab['content'],
			];
		}
		$gids = array_unique( array_merge( array_keys( $state['globals'] ), array_keys( $plan['globals'] ) ) );
		sort( $gids, SORT_NUMERIC );
		foreach ( $gids as $gid ) {
			$was = self::global_state_text( $state['globals'][ $gid ] ?? null );
			$now = self::global_state_text( $plan['globals'][ $gid ] ?? null );
			if ( $was === $now ) {
				continue;
			}
			$rows[] = [
				'label' => sprintf( /* translators: 1: 全域頁籤名稱 2: 全域頁籤 ID */ __( '全域頁籤「%1$s」（#%2$s）', 'ys-mcp' ), $titles[ $gid ] ?? '#' . $gid, $gid ),
				'value' => $was . ' → ' . $now,
				'tone'  => 'warning',
			];
			if ( in_array( (int) $gid, self::product_changed_overrides( $state, $plan ), true ) ) {
				$src    = array_merge( $src, self::source_rows( sprintf( /* translators: %s: 全域頁籤 ID */ __( '全域頁籤 #%s 這件商品的覆寫內容', 'ys-mcp' ), $gid ), (string) $plan['globals'][ $gid ]['content'] ) );
				$html[] = [
					'label' => sprintf( /* translators: %s: 全域頁籤 ID */ __( '全域頁籤 #%s 這件商品的覆寫內容', 'ys-mcp' ), $gid ),
					'html'  => (string) $plan['globals'][ $gid ]['content'],
				];
			}
		}
		if ( (int) $state['desc'] !== (int) $plan['desc'] ) {
			$rows[] = [
				'label' => __( '商品描述', 'ys-mcp' ),
				'value' => ( 1 === (int) $state['desc'] ? __( '顯示', 'ys-mcp' ) : __( '不顯示', 'ys-mcp' ) ) . ' → ' . ( 1 === (int) $plan['desc'] ? __( '顯示', 'ys-mcp' ) : __( '不顯示', 'ys-mcp' ) ),
				'tone'  => 'warning',
			];
		}
		return [
			'source'   => $src,
			'rows'     => $rows,
			'warnings' => (array) $plan['warnings'],
			'contents' => $html,
		];
	}

	/**
	 * 改一件商品的頁籤。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function product_update( $input = null ) {
		$prep = self::product_plan_input( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $prep ) ) {
			return $prep;
		}
		$id       = (int) $prep['product_id'];
		$plan     = $prep['plan'];
		$baseline = (string) $prep['state']['baseline'];
		$result   = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $id, $plan, $baseline ) {
				return YSCartProductForm::submit(
					$s,
					$id,
					[],
					static function ( YSCartForm $form ) use ( $id, $plan, $baseline ) {
						if ( (string) $id !== (string) $form->value( 'product_id' ) ) {
							return new \WP_Error( 'ys_mcp_yscart_form_missing', '後台編輯頁開的不是這個商品。' );
						}
						if ( ! $form->has( 'ys_ec_tabs_present' ) ) {
							return new \WP_Error( 'ys_mcp_yscart_form_missing', '商品編輯頁上沒有頁籤區塊（YS CART 讀不到這件商品的頁籤資料時不顯示）。請到後台重新整理頁面確認。' );
						}
						if ( ! hash_equals( $baseline, (string) $form->value( 'ys_ec_tabs_baseline' ) ) ) {
							return new \WP_Error( 'ys_mcp_conflict', '這件商品的頁籤在讀取之後被改過（baseline 不同），請重新用 yscart-product-tabs-get 讀取後再改。' );
						}
						self::apply_product( $form, $plan );
						return true;
					}
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$query = $result['query'];
		$same = '';
		if ( '1' !== (string) ( $query['updated'] ?? '' ) || $id !== (int) ( $query['id'] ?? 0 ) ) {
			// 沒有回到存檔成功頁：先讀回再寫結果。YS CART 3.0.5 起中止處理的說明是紅字段落（不在提示框裡），一起給。
			$halt = YSCartProductTools::form_halt( $result );
			$seen = self::product_unsaved( $result['notices'], YSCartAdmin::danger_lines( (string) ( $result['html'] ?? '' ) ), $baseline, self::state_baseline( $plan ), self::product_read( $id ) );
			if ( null !== $halt ) {
				// 1.4.0 複審 D2 L5、L5-7：YS CART 停在半路（頁籤有未儲存的部分〔導回帶 ys_ec_children_failed〕、「商品已儲存，但…」、
				// 「提交結果待確認」）：頁籤可能已經寫了一部分。先讀回再檢查（有新的會讀資料的短代碼就換回），再回 ys_mcp_yscart_uncertain，
				// 不當成拒絕、也不照成功回。讀回跟送出前、跟這次要的都不同（或讀不到）時，照讀回的事實寫。
				$recheck = self::recheck_product_tabs( $id, $prep['state'], $plan );
				if ( null !== $recheck ) {
					return $recheck;
				}
				return is_wp_error( $seen ) && 'ys_mcp_yscart_uncertain' === $seen->get_error_code() ? $seen : YSCartProductTools::halt_error( $halt, '修改商品頁籤', 'yscart-product-tabs-get', $result['short'] );
			}
			// 讀回還是送出前的內容就是沒存（不用再檢查）；其他情況頁籤可能已經寫了，先照上面再檢查一次再回。
			$same = $seen;
			if ( is_wp_error( $same ) ) {
				return 'ys_mcp_yscart_write_refused' === $same->get_error_code() ? $same : ( self::recheck_product_tabs( $id, $prep['state'], $plan ) ?? $same );
			}
		}
		// 1.4.0 複審 D1：實際存下的頁籤再檢查一次會讀資料的短代碼，有就換回寫入前的頁籤。
		$recheck = self::recheck_product_tabs( $id, $prep['state'], $plan );
		if ( null !== $recheck ) {
			return $recheck;
		}
		$after    = self::product_read( $id );
		$want     = self::state_baseline( $plan );
		$verified = ! is_wp_error( $after ) && hash_equals( $want, (string) $after['state']['baseline'] );
		YSCartFormOps::log(
			'YS MCP 修改商品 #' . $id . ' 的頁籤',
			[
				'product_id' => $id,
				'custom'     => count( $plan['custom'] ),
				'globals'    => array_map( static fn( $g ) => (string) $g['mode'], $plan['globals'] ),
				'desc'       => (int) $plan['desc'],
			]
		);
		YSCartPageCache::product_page( $id );
		$out = [
			'updated'    => true,
			'product_id' => $id,
			'baseline'   => is_wp_error( $after ) ? null : (string) $after['state']['baseline'],
			'verified'   => $verified,
			// 0.4.0 合併主線：計畫的警告（舊內容本來就有的不安全 HTML、被 WordPress 過濾調整過）放在 YS CART 的提示前面。
			'warnings'   => array_values( array_merge( (array) ( $plan['warnings'] ?? [] ), YSCartProductTools::redirect_warnings( $query ), array_filter( [ $result['short'] ] ) ) ),
		];
		if ( '' !== $same ) {
			$out['warnings'][] = $same;
		}
		if ( ! $verified ) {
			$out['warning'] = is_wp_error( $after )
				? '已儲存，但讀回失敗：' . $after->get_error_message() . ' 請用 yscart-product-tabs-get 核對。'
				: '已儲存，但讀回的頁籤和送出的不同（YS CART 可能依綁定帳號的權限過濾了內容），請用 yscart-product-tabs-get 核對。';
		}
		return $out;
	}

	/* ═══════════════ 1.4.0 複審 D1：存完讀回再檢查與還原 ═══════════════ */

	/**
	 * 1.4.0 複審 D1：一件商品的頁籤存完讀回實際存的標題、內容，再檢查一次會讀資料的短代碼（YS CART 存檔依綁定帳號權限過濾之後
	 * 才拼出來的）。基準：寫入前的頁籤與送出的計畫。有新的：$restore 時用後台表單換回寫入前的頁籤（表單上的基準值要還是這次存完的，
	 * 讀回核對）並清商品頁的頁面快取；不換回（新建的商品由呼叫端整筆刪掉）就只回錯誤。product-tabs-update 與批次上架共用。
	 *
	 * @param int                  $id      商品 ID。
	 * @param array<string, mixed> $old     寫入前的 admin_state()（新建的商品是空的）。
	 * @param array<string, mixed> $plan    送出的計畫（custom、globals、desc）。
	 * @param bool                 $restore 有新的時要不要換回。
	 */
	public static function recheck_product_tabs( int $id, array $old, array $plan, bool $restore = true ): ?\WP_Error {
		$after = self::product_read( $id );
		if ( is_wp_error( $after ) ) {
			return null;
		}
		// 1.4.0 複審 D2 L7：頁籤標題跟內容分開比（舊短代碼從標題搬到內容不算照收過）。
		$recheck = \YangSheep\MCP\Security\YSShortcodeGuard::recheck_stored( self::product_texts( $after['state'] ), self::product_texts( $old ), self::product_texts( $plan ), '商品 #' . $id . ' 的頁籤', \YangSheep\MCP\Security\YSShortcodeGuard::run_groups( [ 'title' ] ) );
		if ( null === $recheck ) {
			return null;
		}
		$undo = $restore ? self::undo_product_tabs( $id, $old, (string) $after['state']['baseline'] ) : '';
		return \YangSheep\MCP\Security\YSShortcodeGuard::with_outcome( $recheck, $undo );
	}

	/**
	 * 1.4.0 複審 D2：全站頁籤存完讀回再檢查（資料表裡的列；也用在 YS CART 回報資料庫沒有正常回覆、送出後讀不回表單的時候）。
	 * 有新的會讀資料的短代碼就換回寫入前的列，回錯誤；沒有、或讀不到資料表回 null。
	 *
	 * @param array<int, array<string, mixed>>           $prior 寫入前的列。
	 * @param array<string, mixed>|null                  $used  送出的計畫（rows）。
	 * @param array<int, array<string, mixed>>|\WP_Error $after 送出後從表單讀回的列。
	 */
	private static function global_recheck( array $prior, ?array $used, $after ): ?\WP_Error {
		$stored = self::store_rows();
		if ( is_wp_error( $stored ) ) {
			return null;
		}
		$recheck = \YangSheep\MCP\Security\YSShortcodeGuard::recheck_stored( self::global_texts( $stored ), self::global_texts( $prior ), self::global_texts( (array) ( $used['rows'] ?? [] ) ), '全站商品頁籤', \YangSheep\MCP\Security\YSShortcodeGuard::run_groups( [ 'title' ] ) );
		if ( null === $recheck ) {
			return null;
		}
		$unread = false;
		$error  = \YangSheep\MCP\Security\YSShortcodeGuard::with_outcome( $recheck, self::undo_global( $prior, $after, $stored, $unread ) );
		// 1.4.0 複審 D2 低項：表單讀不回、沒有寫回時，寫進去的內容可能還在：回 ys_mcp_yscart_uncertain（訊息一樣把沒有換回放在最前面）。
		return $unread ? new \WP_Error( 'ys_mcp_yscart_uncertain', $error->get_error_message(), $error->get_error_data() ) : $error;
	}

	/**
	 * 單件商品頁籤會輸出到前台的文字（自訂頁籤、覆寫全域頁籤的標題與內容；純函式）。
	 * 1.4.0 複審 D2 L7：標題、內容用鍵分開（title、content），再檢查時分組比。
	 *
	 * @param array<string, mixed> $state admin_state() 或計畫（custom、globals）。
	 * @return array<string, array{title: string, content: string}>
	 */
	public static function product_texts( array $state ): array {
		$out = [];
		foreach ( array_values( (array) ( $state['custom'] ?? [] ) ) as $i => $tab ) {
			$out[ 'c' . ( $i + 1 ) ] = [
				'title'   => (string) ( $tab['title'] ?? '' ),
				'content' => (string) ( $tab['content'] ?? '' ),
			];
		}
		foreach ( (array) ( $state['globals'] ?? [] ) as $gid => $g ) {
			if ( 'override' === ( $g['mode'] ?? '' ) ) {
				$out[ 'g' . (int) $gid ] = [
					'title'   => (string) ( $g['title'] ?? '' ),
					'content' => (string) ( $g['content'] ?? '' ),
				];
			}
		}
		return $out;
	}

	/**
	 * 全站頁籤會輸出到前台的文字（一般全域頁籤的標題與內容；純函式）。
	 *
	 * @param array<int, array<string, mixed>> $rows 列。
	 * @return array<string, array{title: string, content: string}>
	 */
	public static function global_texts( array $rows ): array {
		$out = [];
		foreach ( array_values( $rows ) as $i => $row ) {
			if ( 'tab' === ( $row['type'] ?? '' ) ) {
				$out[ (string) ( $row['key'] ?? $i ) ] = [
					'title'   => (string) ( $row['title'] ?? '' ),
					'content' => (string) ( $row['content'] ?? '' ),
				];
			}
		}
		return $out;
	}

	/**
	 * 用後台表單把一件商品的頁籤換回寫入前的狀態（條件：表單上的基準值還是這次存完的），讀回核對，清商品頁快取。
	 *
	 * @param int                  $id       商品 ID。
	 * @param array<string, mixed> $old      寫入前的 admin_state()。
	 * @param string               $baseline 這次存完讀回的基準值。
	 * @return string 給 AI 的說明。
	 */
	private static function undo_product_tabs( int $id, array $old, string $baseline ): string {
		$plan = [
			'custom'  => array_values( (array) ( $old['custom'] ?? [] ) ),
			'globals' => (array) ( $old['globals'] ?? [] ),
			'desc'    => (int) ( $old['desc'] ?? 1 ),
		];
		$res  = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $id, $plan, $baseline ) {
				return YSCartProductForm::submit(
					$s,
					$id,
					[],
					static function ( YSCartForm $form ) use ( $id, $plan, $baseline ) {
						if ( (string) $id !== (string) $form->value( 'product_id' ) || ! $form->has( 'ys_ec_tabs_present' ) ) {
							return new \WP_Error( 'ys_mcp_yscart_form_missing', '後台編輯頁上找不到這件商品的頁籤區塊' );
						}
						if ( ! hash_equals( $baseline, (string) $form->value( 'ys_ec_tabs_baseline' ) ) ) {
							return new \WP_Error( 'ys_mcp_conflict', '存完之後頁籤又被改過' );
						}
						self::apply_product( $form, $plan );
						return true;
					}
				);
			}
		);
		$now   = self::product_read( $id );
		$ok    = ! is_wp_error( $now ) && hash_equals( (string) ( $old['baseline'] ?? '' ), (string) $now['state']['baseline'] );
		$row   = class_exists( '\YangSheep\Ecommerce\Models\YSProduct' ) ? \YangSheep\Ecommerce\Models\YSProduct::find( $id ) : null;
		$purge = ( is_wp_error( $res ) ? '' : $res['short'] ) . ( is_object( $row ) ? YSCartWriteTools::purge_product( $row, true ) : '' );
		if ( $ok ) {
			return '已換回寫入前的頁籤（讀回核對過）。' . $purge;
		}
		if ( is_wp_error( $res ) && 'ys_mcp_conflict' === $res->get_error_code() ) {
			return '沒有換回頁籤：存完之後這件商品的頁籤又被改過（可能有人同時在改），為了不蓋掉別人的修改沒有動。請立刻用 yscart-product-tabs-get 重讀確認，必要時到 YS CART 後台處理。' . $purge;
		}
		return '換回寫入前的頁籤沒有成功' . ( is_wp_error( $res ) ? '（' . $res->get_error_message() . '）' : '（讀回跟寫入前不同）' ) . '，請立刻用 yscart-product-tabs-get 核對，到 YS CART 後台改回去。' . $purge;
	}

	/**
	 * 用後台表單把全站頁籤換回寫入前的列（條件：表單上的列還是這次存完讀回的）：寫入前就有、還在的列照寫入前的標題、內容、範圍、
	 * 開關、順序；這次新增的列刪掉；這次刪掉的列沒辦法復原（id 已經沒了）。讀回核對，清整站的頁面快取。
	 *
	 * 1.4.0 複審 D2 低項：送出後讀不回表單（$after 是錯誤）時現在再讀一次，表單上的列跟存完從資料表讀到的一致，才當成這次存完的列
	 * 寫回寫入前的快照；不一致不動（可能有人同時在改）；再讀也讀不回就不寫，$unread 設 true（呼叫端回 ys_mcp_yscart_uncertain）。
	 *
	 * @param array<int, array<string, mixed>>           $prior  寫入前的列。
	 * @param array<int, array<string, mixed>>|\WP_Error $after  這次存完從表單讀回的列。
	 * @param array<int, array<string, mixed>>           $stored 這次存完從資料表讀回的列（store_rows()）。
	 * @param bool                                       $unread 回傳：表單讀不回、沒有寫回。
	 * @return string 給 AI 的說明。
	 */
	private static function undo_global( array $prior, $after, array $stored, bool &$unread = false ): string {
		$unread = false;
		if ( is_wp_error( $after ) ) {
			$page = YSCartAdminSession::with(
				static function ( YSCartAdminSession $s ) {
					return YSCartAdmin::load_form( $s, self::GLOBAL_PATH, self::GLOBAL_MATCH );
				}
			);
			if ( is_wp_error( $page ) ) {
				$unread = true;
				return '沒有換回全站頁籤：存完讀不回後台表單（' . $page->get_error_message() . '），確認不了表單上的列是不是這次存的，為了不蓋掉別人的修改沒有寫回；這次寫進去的內容可能還在。請立刻用 yscart-global-tabs-get 核對，到 YS CART 後台改回去。';
			}
			$rows = self::form_global_rows( $page['form'] );
			if ( ! hash_equals( self::global_hash( $stored ), self::global_hash( $rows ) ) ) {
				return '沒有換回全站頁籤：存完之後後台表單上的列跟資料表讀到的不同（可能有人同時在改），為了不蓋掉別人的修改沒有動。請立刻用 yscart-global-tabs-get 重讀確認，必要時到 YS CART 後台處理。';
			}
			$after = $rows;
		}
		$by_id = [];
		$kinds = [];
		foreach ( $after as $row ) {
			if ( 'tab' === $row['type'] ) {
				$by_id[ (int) $row['id'] ] = $row;
			} else {
				$kinds[ (string) $row['type'] ] = $row;
			}
		}
		$rows = [];
		$lost = [];
		$keep = [];
		foreach ( $prior as $row ) {
			if ( 'tab' !== $row['type'] ) {
				if ( isset( $kinds[ (string) $row['type'] ] ) ) {
					$rows[] = [ 'active' => (int) $row['active'] ] + $kinds[ (string) $row['type'] ];
				}
				continue;
			}
			$gid = (int) $row['id'];
			if ( ! isset( $by_id[ $gid ] ) ) {
				$lost[] = '「' . (string) $row['title'] . '」';
				continue;
			}
			$keep[ $gid ] = true;
			$rows[]       = [ 'key' => (string) $by_id[ $gid ]['key'] ] + $row;
		}
		$drop = array_values( array_diff( array_keys( $by_id ), array_keys( $keep ) ) );
		$want = self::global_hash( $after );
		$res  = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $rows, $drop, $want ) {
				return YSCartFormOps::submit_form(
					$s,
					self::GLOBAL_PATH,
					self::GLOBAL_MATCH,
					static function ( YSCartForm $form ) use ( $rows, $drop, $want ) {
						$problem = self::global_form_problem( $form );
						if ( null !== $problem ) {
							return $problem;
						}
						if ( ! hash_equals( $want, self::global_hash( self::form_global_rows( $form ) ) ) ) {
							return new \WP_Error( 'ys_mcp_conflict', '存完之後全站頁籤又被改過' );
						}
						self::apply_global(
							$form,
							[
								'rows'    => $rows,
								'deleted' => $drop,
							]
						);
						return true;
					},
					null
				);
			}
		);
		$now = self::store_rows();
		$ok  = ! is_wp_error( $now ) && self::global_texts( $now ) === self::global_texts( $rows ) && count( $now ) === count( $rows );
		try {
			\YangSheep\MCP\Tools\YSCachePurger::report( [], true );
			$purge = '已清整站的頁面快取。';
		} catch ( \Throwable $e ) {
			$purge = '清頁面快取時出錯，請手動清整站的快取。';
		}
		$note = [] === $lost ? '' : '這次刪掉的' . implode( '、', $lost ) . '沒辦法復原（YS CART 刪掉的列不能用原來的 id 加回去），要的話請到 YS CART 後台重建。';
		if ( $ok ) {
			return '已換回寫入前的全站頁籤（這次新增的列已刪掉，讀回核對過）。' . $note . $purge;
		}
		if ( is_wp_error( $res ) && 'ys_mcp_conflict' === $res->get_error_code() ) {
			return '沒有換回全站頁籤：存完之後全站頁籤又被改過（可能有人同時在改），為了不蓋掉別人的修改沒有動。請立刻用 yscart-global-tabs-get 重讀確認，必要時到 YS CART 後台處理。' . $purge;
		}
		return '換回寫入前的全站頁籤沒有成功' . ( is_wp_error( $res ) ? '（' . $res->get_error_message() . '）' : '（讀回跟寫入前不同）' ) . '，請立刻用 yscart-global-tabs-get 核對，到 YS CART 後台改回去。' . $note . $purge;
	}

	/* ═══════════════ 純函式（公開給自我測試） ═══════════════ */

	/**
	 * 從後台表單解析全站頁籤列（照表單順序；新增列範本不在 controls 裡，不算）。
	 *
	 * @param YSCartForm $form 商品頁籤分頁的表單。
	 * @return array<int, array{key:string,id:int,type:string,title:string,content:string,apply_to:string,active:int,categories:int[]}>
	 */
	public static function form_global_rows( YSCartForm $form ): array {
		$rows = [];
		foreach ( $form->pairs() as [ $name, $value ] ) {
			if ( 1 !== preg_match( self::ROW_FIELD, $name, $m ) ) {
				continue;
			}
			$key = $m[1];
			if ( ! isset( $rows[ $key ] ) ) {
				$rows[ $key ] = [
					'key'        => $key,
					'id'         => 0,
					'type'       => '',
					'title'      => '',
					'content'    => '',
					'apply_to'   => '',
					'active'     => 1,
					'categories' => [],
				];
			}
			switch ( $m[2] ) {
				case 'id':
					$rows[ $key ]['id'] = (int) $value;
					break;
				case 'active':
					$rows[ $key ]['active'] = '1' === $value ? 1 : 0;
					break;
				case 'categories':
					if ( 1 === preg_match( '/\A[1-9][0-9]{0,9}\z/D', $value ) ) {
						$rows[ $key ]['categories'][] = (int) $value;
					}
					break;
				default:
					$rows[ $key ][ $m[2] ] = $value;
			}
		}
		return array_values( $rows );
	}

	/**
	 * 整份順序計畫。
	 *
	 * @param array<int, array<string, mixed>> $rows   現有的列（form_global_rows）。
	 * @param mixed                            $tabs   新順序（每項 {key, …要改的欄位}；新增 key: "new"）。
	 * @param mixed                            $delete 要刪的全域頁籤 id。
	 * @return array{rows: array<int, array<string, mixed>>, deleted: int[], warnings: string[]}|\WP_Error
	 */
	public static function plan_global( array $rows, $tabs, $delete ) {
		if ( ! is_array( $tabs ) || [] === $tabs || ! array_is_list( $tabs ) ) {
			return self::invalid( 'tabs 要是陣列：照新的順序列出每一列（用 yscart-global-tabs-get 查 key）。' );
		}
		$delete = null === $delete ? [] : $delete;
		if ( ! is_array( $delete ) ) {
			return self::invalid( 'delete 要是全域頁籤 id 的陣列。' );
		}
		$by_key = [];
		$by_id  = [];
		foreach ( $rows as $row ) {
			$by_key[ $row['key'] ] = $row;
			if ( $row['id'] > 0 ) {
				$by_id[ $row['id'] ] = $row['key'];
			}
		}
		$deleted = [];
		foreach ( $delete as $id ) {
			$id = is_int( $id ) || ( is_string( $id ) && 1 === preg_match( '/\A[1-9][0-9]{0,9}\z/D', $id ) ) ? (int) $id : 0;
			if ( $id <= 0 || ! isset( $by_id[ $id ] ) ) {
				return self::invalid( 'delete 裡有不是現有全域頁籤的 id（用 yscart-global-tabs-get 查）。' );
			}
			if ( 'tab' !== $by_key[ $by_id[ $id ] ]['type'] ) {
				return self::invalid( '「商品描述」和「每件商品自己的頁籤」是固定項目，不能刪除（可以移動；商品描述可以關閉）。' );
			}
			$deleted[ $id ] = true;
		}

		$out      = [];
		$seen     = [];
		$warnings = [];
		$new_no   = 0;
		foreach ( $tabs as $i => $item ) {
			$n = $i + 1;
			if ( ! is_array( $item ) || ! isset( $item['key'] ) || ! is_string( $item['key'] ) ) {
				return self::invalid( "tabs 第 {$n} 項要是物件並帶 key。" );
			}
			$key    = $item['key'];
			$is_new = 'new' === $key;
			if ( $is_new ) {
				do {
					++$new_no;
					$nk = 'n' . $new_no;
				} while ( isset( $by_key[ $nk ] ) );
				$base = [
					'key'        => $nk,
					'id'         => 0,
					'type'       => 'tab',
					'title'      => '',
					'content'    => '',
					'apply_to'   => 'all',
					'active'     => 1,
					'categories' => [],
				];
				if ( ! array_key_exists( 'title', $item ) ) {
					return self::invalid( "tabs 第 {$n} 項是新增的全域頁籤，要給 title。" );
				}
			} else {
				if ( ! isset( $by_key[ $key ] ) ) {
					return self::invalid( "tabs 第 {$n} 項的 key「" . mb_substr( $key, 0, 20 ) . '」不是現有的列（新增用 key: "new"）。' );
				}
				if ( isset( $seen[ $key ] ) ) {
					return self::invalid( "tabs 裡「{$key}」出現了兩次。" );
				}
				$base = $by_key[ $key ];
				if ( $base['id'] > 0 && isset( $deleted[ $base['id'] ] ) ) {
					return self::invalid( "「{$key}」同時在 tabs 和 delete 裡。" );
				}
				$seen[ $key ] = true;
			}
			$allowed = 'description' === $base['type'] ? [ 'key', 'active' ] : ( 'product' === $base['type'] ? [ 'key' ] : [ 'key', 'title', 'content', 'apply_to', 'categories', 'active' ] );
			$extra   = array_diff( array_keys( $item ), $allowed );
			if ( [] !== $extra ) {
				return self::invalid( "tabs 第 {$n} 項（{$key}）不能改這些欄位：" . implode( '、', array_slice( array_map( 'strval', $extra ), 0, 5 ) ) . '（這一列只收 ' . implode( '、', $allowed ) . '）。' );
			}
			$row = $base;
			if ( array_key_exists( 'active', $item ) ) {
				$flag = self::flag( $item['active'] );
				if ( null === $flag ) {
					return self::invalid( "tabs 第 {$n} 項的 active 要是 true 或 false。" );
				}
				$row['active'] = $flag;
			}
			// 0.4.0 合併主線：舊值是這一列現在的標題與內容（新增的列沒有舊值，全部算新的）。
			if ( array_key_exists( 'title', $item ) ) {
				$title = self::title( $item['title'], sprintf( /* translators: %s: 第幾項；tabs 是參數名 */ __( 'tabs 第 %s 項', 'ys-mcp' ), $n ), $is_new ? null : (string) $base['title'], $warnings );
				if ( is_wp_error( $title ) ) {
					return $title;
				}
				$row['title'] = $title;
			}
			if ( array_key_exists( 'content', $item ) ) {
				$content = self::content( $item['content'], sprintf( /* translators: %s: 第幾項；tabs 是參數名 */ __( 'tabs 第 %s 項', 'ys-mcp' ), $n ), $is_new ? '' : (string) $base['content'], $warnings );
				if ( is_wp_error( $content ) ) {
					return $content;
				}
				$row['content'] = $content['html'];
				if ( $content['adjusted'] ) {
					$warnings[] = sprintf( /* translators: %s: 第幾項；tabs 是參數名 */ __( 'tabs 第 %s 項的內容有部分 HTML 被 WordPress 的安全過濾調整過（與 YS CART 後台存檔的規則相同）。', 'ys-mcp' ), $n );
				}
			}
			if ( array_key_exists( 'apply_to', $item ) ) {
				if ( ! in_array( $item['apply_to'], [ 'all', 'categories' ], true ) ) {
					return self::invalid( "tabs 第 {$n} 項的 apply_to 只能是 all（全部商品）或 categories（指定分類）。" );
				}
				$row['apply_to'] = $item['apply_to'];
				if ( 'all' === $item['apply_to'] ) {
					$row['categories'] = [];
				}
			}
			if ( array_key_exists( 'categories', $item ) ) {
				$cats = self::positive_ids( $item['categories'] );
				if ( null === $cats ) {
					return self::invalid( "tabs 第 {$n} 項的 categories 要是分類 ID（正整數）的陣列（yscart-categories-list 查）。" );
				}
				$row['categories'] = $cats;
				if ( [] !== $cats && ! array_key_exists( 'apply_to', $item ) ) {
					$row['apply_to'] = 'categories';
				}
			}
			if ( 'tab' === $row['type'] ) {
				if ( '' === $row['title'] ) {
					return self::invalid( "tabs 第 {$n} 項的名稱不能空白。" );
				}
				if ( 'categories' === $row['apply_to'] && [] === $row['categories'] ) {
					return self::invalid( "tabs 第 {$n} 項的套用範圍是指定分類，但沒有給 categories。" );
				}
				if ( 'categories' !== $row['apply_to'] ) {
					$row['categories'] = [];
				}
			}
			$out[] = $row;
		}
		$missing = [];
		foreach ( $rows as $row ) {
			if ( ! isset( $seen[ $row['key'] ] ) && ! ( $row['id'] > 0 && isset( $deleted[ $row['id'] ] ) ) ) {
				$missing[] = $row['key'];
			}
		}
		if ( [] !== $missing ) {
			return self::invalid( '這些現有的列沒有出現在 tabs、也沒有列在 delete：' . implode( '、', array_slice( $missing, 0, 10 ) ) . '。整份順序要列出每一列；要刪除的全域頁籤把 id 放進 delete（商品描述與每件商品自己的頁籤是固定項目，一定要在 tabs 裡）。' );
		}
		$count = count( array_filter( $out, static fn( $r ) => 'tab' === $r['type'] ) );
		if ( $count > self::MAX_GLOBAL ) {
			return self::invalid( '全域頁籤最多 ' . self::MAX_GLOBAL . ' 個（這次是 ' . $count . ' 個）。' );
		}
		$ids = array_keys( $deleted );
		sort( $ids, SORT_NUMERIC );
		return [
			'rows'     => $out,
			'deleted'  => $ids,
			'warnings' => $warnings,
		];
	}

	/**
	 * 送出的欄位（照順序；YS CART 依送出順序存 sort_order）。
	 *
	 * @param array<int, array<string, mixed>> $rows    plan_global 的 rows。
	 * @param int[]                            $deleted 要刪的 id。
	 * @return array<int, array{0:string,1:string}>
	 */
	public static function global_pairs( array $rows, array $deleted ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$p     = 'ys_ec_global_tabs[' . $row['key'] . ']';
			$out[] = [ $p . '[id]', (string) (int) $row['id'] ];
			$out[] = [ $p . '[type]', (string) $row['type'] ];
			if ( 'description' === $row['type'] ) {
				$out[] = [ $p . '[active]', 1 === (int) $row['active'] ? '1' : '0' ];
				continue;
			}
			if ( 'product' === $row['type'] ) {
				$out[] = [ $p . '[active]', '1' ];
				continue;
			}
			$out[] = [ $p . '[title]', (string) $row['title'] ];
			$out[] = [ $p . '[content]', (string) $row['content'] ];
			$out[] = [ $p . '[apply_to]', 'categories' === $row['apply_to'] ? 'categories' : 'all' ];
			$out[] = [ $p . '[active]', 1 === (int) $row['active'] ? '1' : '0' ];
			if ( 'categories' === $row['apply_to'] ) {
				foreach ( (array) $row['categories'] as $cat ) {
					$out[] = [ $p . '[categories][]', (string) (int) $cat ];
				}
			}
		}
		foreach ( $deleted as $id ) {
			$out[] = [ 'ys_ec_global_tabs_deleted[]', (string) (int) $id ];
		}
		return $out;
	}

	/**
	 * 全站頁籤雜湊（樂觀鎖；照順序；純函式）。
	 *
	 * @param array<int, array<string, mixed>> $rows 列。
	 */
	public static function global_hash( array $rows ): string {
		$norm = [];
		foreach ( $rows as $row ) {
			$cats = array_map( 'intval', (array) ( $row['categories'] ?? [] ) );
			sort( $cats, SORT_NUMERIC );
			$norm[] = [
				(string) ( $row['key'] ?? '' ),
				(int) ( $row['id'] ?? 0 ),
				(string) ( $row['type'] ?? '' ),
				(string) ( $row['title'] ?? '' ),
				(string) ( $row['content'] ?? '' ),
				(string) ( $row['apply_to'] ?? '' ),
				(int) ( $row['active'] ?? 0 ),
				$cats,
			];
		}
		return md5( (string) wp_json_encode( $norm ) );
	}

	/**
	 * 單件商品頁籤計畫。
	 *
	 * @param array<string, mixed> $state      admin_state() 的 custom、globals、desc。
	 * @param array<string, mixed> $input      custom（整組取代）、globals（gid → {mode, title, content, active}）、description_active。
	 * @param int[]                $global_ids 這個站的全域頁籤 id（一般與 apply_to 不認得的列）。
	 * @return array{custom: array<int, array{title:string,content:string,active:int}>, globals: array<int, array<string, mixed>>, desc: int, warnings: string[]}|\WP_Error
	 */
	public static function plan_product( array $state, array $input, array $global_ids ) {
		$extra = array_diff( array_keys( $input ), [ 'custom', 'globals', 'description_active', 'product_id', 'expected_baseline' ] );
		if ( [] !== $extra ) {
			return self::invalid( '不認得的欄位：' . implode( '、', array_slice( array_map( 'strval', $extra ), 0, 5 ) ) . '（只收 custom、globals、description_active）。' );
		}
		if ( ! array_key_exists( 'custom', $input ) && ! array_key_exists( 'globals', $input ) && ! array_key_exists( 'description_active', $input ) ) {
			return self::invalid( '沒有要改的：至少給 custom、globals 或 description_active。' );
		}
		$warnings = [];
		$custom   = [];
		foreach ( (array) ( $state['custom'] ?? [] ) as $tab ) {
			$custom[] = [
				'title'   => (string) ( $tab['title'] ?? '' ),
				'content' => (string) ( $tab['content'] ?? '' ),
				'active'  => 1 === (int) ( $tab['active'] ?? 0 ) ? 1 : 0,
			];
		}
		if ( array_key_exists( 'custom', $input ) ) {
			$list = $input['custom'];
			if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
				return self::invalid( 'custom 要是陣列（這件商品自己的頁籤，整組取代、照順序；空陣列＝全部刪除）。' );
			}
			if ( count( $list ) > self::MAX_CUSTOM ) {
				return self::invalid( '每件商品最多 ' . self::MAX_CUSTOM . ' 個自己的頁籤。' );
			}
			// 0.4.0 合併主線：整組取代，每個新頁籤先對到原本的哪一個（pair_custom），用它的標題與內容當舊值。
			$olds   = array_values( $custom );
			$pair   = self::pair_custom( $list, $olds );
			$custom = [];
			foreach ( $list as $i => $tab ) {
				$n = $i + 1;
				if ( ! is_array( $tab ) ) {
					return self::invalid( "custom 第 {$n} 項要是物件。" );
				}
				$bad = array_diff( array_keys( $tab ), [ 'title', 'content', 'active' ] );
				if ( [] !== $bad ) {
					return self::invalid( "custom 第 {$n} 項有不認得的欄位（只收 title、content、active）。" );
				}
				$old   = isset( $pair[ $i ] ) ? $olds[ $pair[ $i ] ] : null;
				$title = self::title( $tab['title'] ?? '', sprintf( /* translators: %s: 第幾項；custom 是參數名 */ __( 'custom 第 %s 項', 'ys-mcp' ), $n ), null === $old ? null : (string) $old['title'], $warnings );
				if ( is_wp_error( $title ) ) {
					return $title;
				}
				$content = self::content( $tab['content'] ?? '', sprintf( /* translators: %s: 第幾項；custom 是參數名 */ __( 'custom 第 %s 項', 'ys-mcp' ), $n ), null === $old ? '' : (string) $old['content'], $warnings );
				if ( is_wp_error( $content ) ) {
					return $content;
				}
				if ( $content['adjusted'] ) {
					$warnings[] = sprintf( /* translators: %s: 第幾項；custom 是參數名 */ __( 'custom 第 %s 項的內容有部分 HTML 被 WordPress 的安全過濾調整過（與 YS CART 後台存檔的規則相同）。', 'ys-mcp' ), $n );
				}
				$active = array_key_exists( 'active', $tab ) ? self::flag( $tab['active'] ) : 1;
				if ( null === $active ) {
					return self::invalid( "custom 第 {$n} 項的 active 要是 true 或 false。" );
				}
				$custom[] = [
					'title'   => $title,
					'content' => $content['html'],
					'active'  => $active,
				];
			}
		}

		$globals = [];
		foreach ( (array) ( $state['globals'] ?? [] ) as $gid => $g ) {
			$globals[ (int) $gid ] = (array) $g;
		}
		if ( array_key_exists( 'globals', $input ) ) {
			if ( ! is_array( $input['globals'] ) ) {
				return self::invalid( 'globals 要是「全域頁籤 id → {mode, …}」的物件。' );
			}
			$known = array_flip( array_map( 'intval', $global_ids ) );
			foreach ( $input['globals'] as $gid => $g ) {
				$id = is_int( $gid ) || ( is_string( $gid ) && 1 === preg_match( '/\A[1-9][0-9]{0,9}\z/D', $gid ) ) ? (int) $gid : 0;
				if ( $id <= 0 || ! isset( $known[ $id ] ) ) {
					return self::invalid( 'globals 的鍵要是這個站的全域頁籤 id（yscart-product-tabs-get 的 globals[].id）；收到 ' . mb_substr( (string) $gid, 0, 20 ) . '。' );
				}
				if ( ! is_array( $g ) || ! isset( $g['mode'] ) || ! in_array( $g['mode'], [ 'show', 'hide', 'override' ], true ) ) {
					return self::invalid( "globals[{$id}] 的 mode 只能是 show（預設顯示）、hide（這件不顯示）或 override（這件改用自己的標題與內容）。" );
				}
				$allowed = 'override' === $g['mode'] ? [ 'mode', 'title', 'content', 'active' ] : [ 'mode' ];
				if ( [] !== array_diff( array_keys( $g ), $allowed ) ) {
					return self::invalid( "globals[{$id}] 的 mode 是 {$g['mode']} 時只收 " . implode( '、', $allowed ) . '。' );
				}
				if ( 'show' === $g['mode'] ) {
					unset( $globals[ $id ] );
					continue;
				}
				if ( 'hide' === $g['mode'] ) {
					$globals[ $id ] = [
						'mode'   => 'hide',
						'active' => 0,
					];
					continue;
				}
				$prev = ( 'override' === ( $globals[ $id ]['mode'] ?? '' ) ) ? $globals[ $id ] : [];
				if ( ! array_key_exists( 'title', $g ) && ! isset( $prev['title'] ) ) {
					return self::invalid( "globals[{$id}] 改成 override 要給 title（這件商品顯示的頁籤名稱）。" );
				}
				// 0.4.0 合併主線：舊值是這件商品原本的覆寫（原本不是覆寫就沒有；全域頁籤本身的內容不算這件商品的舊值）。
				$title = array_key_exists( 'title', $g ) ? self::title( $g['title'], "globals[{$id}]", isset( $prev['title'] ) ? (string) $prev['title'] : null, $warnings ) : (string) $prev['title'];
				if ( is_wp_error( $title ) ) {
					return $title;
				}
				$html = (string) ( $prev['content'] ?? '' );
				if ( array_key_exists( 'content', $g ) ) {
					$content = self::content( $g['content'], "globals[{$id}]", (string) ( $prev['content'] ?? '' ), $warnings );
					if ( is_wp_error( $content ) ) {
						return $content;
					}
					$html = $content['html'];
					if ( $content['adjusted'] ) {
						$warnings[] = sprintf( /* translators: %s: 全域頁籤 ID；globals 是參數名 */ __( 'globals[%s] 的內容有部分 HTML 被 WordPress 的安全過濾調整過（與 YS CART 後台存檔的規則相同）。', 'ys-mcp' ), $id );
					}
				}
				$active = array_key_exists( 'active', $g ) ? self::flag( $g['active'] ) : ( isset( $prev['active'] ) ? ( 1 === (int) $prev['active'] ? 1 : 0 ) : 1 );
				if ( null === $active ) {
					return self::invalid( "globals[{$id}] 的 active 要是 true 或 false。" );
				}
				$globals[ $id ] = [
					'mode'    => 'override',
					'active'  => $active,
					'title'   => $title,
					'content' => $html,
				];
			}
		}
		ksort( $globals, SORT_NUMERIC );

		$desc = 1 === (int) ( $state['desc'] ?? 1 ) ? 1 : 0;
		if ( array_key_exists( 'description_active', $input ) ) {
			$flag = self::flag( $input['description_active'] );
			if ( null === $flag ) {
				return self::invalid( 'description_active 要是 true 或 false。' );
			}
			$desc = $flag;
		}
		return [
			'custom'   => $custom,
			'globals'  => $globals,
			'desc'     => $desc,
			'warnings' => $warnings,
		];
	}

	/**
	 * 商品編輯表單上要送的頁籤欄位（純函式）。
	 *
	 * @param array<string, mixed> $plan plan_product()。
	 * @return array<int, array{0:string,1:string}>
	 */
	public static function product_pairs( array $plan ): array {
		$out = [];
		foreach ( array_values( (array) $plan['custom'] ) as $i => $tab ) {
			$p     = 'ys_ec_tabs[c' . ( $i + 1 ) . ']';
			$out[] = [ $p . '[title]', (string) $tab['title'] ];
			$out[] = [ $p . '[content]', (string) $tab['content'] ];
			$out[] = [ $p . '[active]', 1 === (int) $tab['active'] ? '1' : '0' ];
		}
		foreach ( (array) $plan['globals'] as $gid => $g ) {
			$p = 'ys_ec_tabs_globals[' . (int) $gid . ']';
			if ( 'override' === ( $g['mode'] ?? '' ) ) {
				$out[] = [ $p . '[mode]', 'override' ];
				$out[] = [ $p . '[active]', 1 === (int) ( $g['active'] ?? 0 ) ? '1' : '0' ];
				$out[] = [ $p . '[title]', (string) ( $g['title'] ?? '' ) ];
				$out[] = [ $p . '[content]', (string) ( $g['content'] ?? '' ) ];
				continue;
			}
			$out[] = [ $p . '[mode]', 'show' ];
			$out[] = [ $p . '[active]', '0' ];
		}
		$out[] = [ 'ys_ec_tabs_description_active', 1 === (int) $plan['desc'] ? '1' : '0' ];
		return $out;
	}

	/**
	 * 計畫存好之後 YS CART 讀回的基準值（YSProductTabState::canonical()＋baseline() 同一套算法；純函式）。
	 *
	 * @param array<string, mixed> $plan plan_product()。
	 */
	public static function state_baseline( array $plan ): string {
		$tabs = [];
		foreach ( (array) $plan['custom'] as $tab ) {
			$tabs[] = [ self::text( (string) $tab['title'] ), self::text( (string) $tab['content'] ), 1 === (int) $tab['active'] ? 1 : 0 ];
		}
		$globals = [];
		foreach ( (array) $plan['globals'] as $gid => $g ) {
			$globals[ (int) $gid ] = 'override' === ( $g['mode'] ?? '' )
				? [
					'mode'    => 'override',
					'active'  => 1 === (int) ( $g['active'] ?? 0 ) ? 1 : 0,
					'title'   => self::text( (string) ( $g['title'] ?? '' ) ),
					'content' => self::text( (string) ( $g['content'] ?? '' ) ),
				]
				: [ 'mode' => 'hide' ];
		}
		$desc  = 1 === (int) $plan['desc'] ? 1 : 0;
		$state = self::STATE;
		if ( class_exists( $state ) && method_exists( $state, 'canonical' ) && method_exists( $state, 'baseline' ) ) {
			return (string) $state::baseline( (string) $state::canonical( $tabs, $globals, $desc ) );
		}
		ksort( $globals, SORT_NUMERIC );
		$list = [];
		foreach ( $globals as $gid => $g ) {
			$list[] = 'override' === $g['mode'] ? [ (int) $gid, 'override', $g['active'], $g['title'], $g['content'] ] : [ (int) $gid, 'hide' ];
		}
		$json = (string) json_encode(
			[ 'v' => 1, 'tabs' => $tabs, 'globals' => $list, 'desc' => $desc ],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
		);
		return 'ystb1:' . hash( 'sha256', $json );
	}

	/* ═══════════════ 內部 ═══════════════ */

	/**
	 * 全站頁籤列（讀取、驗證、預覽用；不開工作階段）：YSProductTabRepository::global_rows() 照後台表單的輸出規則整理。
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private static function store_rows() {
		if ( ! self::available() ) {
			return new \WP_Error( 'ys_mcp_yscart_unavailable', '這個站的 YS CART 沒有商品頁籤（3.0.2 起才有）。' );
		}
		$repo = self::REPOSITORY;
		try {
			$rows = $repo::global_rows();
		} catch ( \Throwable $e ) {
			$rows = null;
		}
		if ( null === $rows ) {
			return new \WP_Error( 'ys_mcp_yscart_not_ready', 'YS CART 暫時讀不到頁籤設定（後台這一頁也不能編輯）。請網站管理員重新整理頁面；一直出現時檢查資料庫。' );
		}
		return self::rows_from_store( $rows );
	}

	/**
	 * 全域表的列 → 後台表單會送出的列（純函式；照 YSGlobalTabsSettingsPage::render() 的規則）：
	 * 位置順序照 YSProductTabState::positions()；範本不列；標題空白的全域頁籤不列；沒有標記列時固定兩列的 id 是 0；
	 * 商品描述的 active 是全站開關；apply_to 不認得的列送 apply_to=all、active=0；標題與內容過 text()；分類由小到大、去重。
	 *
	 * @param array<int, array<string, mixed>> $global_rows YSProductTabRepository::global_rows()。
	 * @return array<int, array{key:string,id:int,type:string,title:string,content:string,apply_to:string,active:int,categories:int[]}>
	 */
	public static function rows_from_store( array $global_rows ): array {
		$state     = self::STATE;
		$positions = $state::positions( $global_rows );
		$desc_on   = $state::description_enabled( $positions );
		$blank     = [
			'title'      => '',
			'content'    => '',
			'apply_to'   => '',
			'categories' => [],
		];
		$out       = [];
		foreach ( $positions as $position ) {
			$row = is_array( $position['row'] ) ? $position['row'] : [];
			if ( 'description' === $position['type'] || 'product' === $position['type'] ) {
				$out[] = [
					'key'    => 'description' === $position['type'] ? 'd' : 'p',
					'id'     => (int) ( $row['id'] ?? 0 ),
					'type'   => $position['type'],
					'active' => 'product' === $position['type'] || $desc_on ? 1 : 0,
				] + $blank;
				continue;
			}
			$title = self::text( (string) ( $row['tab_title'] ?? '' ) );
			if ( '' === trim( $title ) ) {
				continue;
			}
			$known = 'tab' === $position['type'];
			$scope = $known && 'categories' === (string) ( $row['apply_to'] ?? '' ) ? 'categories' : 'all';
			$cats  = [];
			if ( 'categories' === $scope ) {
				$decoded = is_string( $row['apply_ids'] ?? null ) ? json_decode( (string) $row['apply_ids'], true ) : null;
				foreach ( is_array( $decoded ) ? $decoded : [] as $value ) {
					if ( ( is_int( $value ) && $value > 0 ) || ( is_string( $value ) && 1 === preg_match( '/\A[1-9][0-9]{0,9}\z/D', $value ) ) ) {
						$cats[ (int) $value ] = (int) $value;
					}
				}
				ksort( $cats, SORT_NUMERIC );
			}
			$out[] = [
				'key'        => 'g' . (int) ( $row['id'] ?? 0 ),
				'id'         => (int) ( $row['id'] ?? 0 ),
				'type'       => 'tab',
				'title'      => $title,
				'content'    => self::text( (string) ( $row['tab_content'] ?? '' ) ),
				'apply_to'   => $scope,
				'active'     => $known && 0 !== (int) ( $row['is_active'] ?? 0 ) ? 1 : 0,
				'categories' => array_values( $cats ),
			];
		}
		return $out;
	}

	/**
	 * 表單是不是可以用的商品頁籤分頁（純函式，公開給自我測試）。
	 * 除了 ys_ec_global_tabs_present=1，還要 ys_ec_tab=product_tabs（YS CART 的 handle_save 照 ys_ec_tab 分派存檔，
	 * 不是這個值就不是商品頁籤分頁的表單）。
	 *
	 * @param YSCartForm $form 表單。
	 */
	public static function global_form_problem( YSCartForm $form ): ?\WP_Error {
		if ( '1' === (string) $form->value( 'ys_ec_global_tabs_read_failed' ) ) {
			return new \WP_Error( 'ys_mcp_yscart_not_ready', 'YS CART 暫時讀不到頁籤設定（後台這一頁也不能編輯）。請網站管理員重新整理頁面；一直出現時檢查資料庫。' );
		}
		if ( '1' !== (string) $form->value( 'ys_ec_global_tabs_present' ) || 'product_tabs' !== (string) $form->value( 'ys_ec_tab' ) ) {
			return new \WP_Error( 'ys_mcp_yscart_form_missing', '商店設定裡找不到「商品頁籤」分頁（這個版本的 YS CART 介面不同，或分頁沒有開）。' );
		}
		return null;
	}

	/**
	 * 送出的回應頁本身讀不到頁籤設定（純函式）：回應頁的設定表單上有 ys_ec_global_tabs_read_failed=1。
	 * YS CART 存設定是同一個請求先存再畫頁，畫頁時讀不到全域表就只印一句錯誤（3.0.5 起是紅字段落，以前是提示框）。
	 *
	 * 回應頁上的表單本身解析不了（YSCartForm 回錯誤）時看不到標記，回 false，照一般流程走（讀回照樣會比）。
	 *
	 * @param array<string, mixed> $result submit_form() 的結果（html、final_url）。
	 */
	public static function page_unreadable( array $result ): bool {
		$form = YSCartForm::from_html( (string) ( $result['html'] ?? '' ), (string) ( $result['final_url'] ?? '' ), self::GLOBAL_MATCH );
		return $form instanceof YSCartForm && '1' === (string) $form->value( 'ys_ec_global_tabs_read_failed' );
	}

	/**
	 * 驗證、預覽用的計畫（核准前不開工作階段：讀資料表，照後台表單的規則整理）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function global_plan( array $input ) {
		$rows = self::store_rows();
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		return self::global_plan_rows( $input, $rows );
	}

	/**
	 * 執行時從後台表單算計畫（表單上的列就是要送回的原值）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @param YSCartForm           $form  表單。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function global_plan_from_form( array $input, YSCartForm $form ) {
		$problem = self::global_form_problem( $form );
		if ( null !== $problem ) {
			return $problem;
		}
		return self::global_plan_rows( $input, self::form_global_rows( $form ) );
	}

	/**
	 * 計畫（含樂觀鎖）。
	 *
	 * @param array<string, mixed>             $input 輸入。
	 * @param array<int, array<string, mixed>> $rows  現有的列。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function global_plan_rows( array $input, array $rows ) {
		$extra = array_diff( array_keys( $input ), [ 'tabs', 'delete', 'expected_hash' ] );
		if ( [] !== $extra ) {
			return self::invalid( '不認得的欄位：' . implode( '、', array_slice( array_map( 'strval', $extra ), 0, 5 ) ) . '（只收 tabs、delete、expected_hash）。' );
		}
		$expected = (string) ( $input['expected_hash'] ?? '' );
		if ( '' === $expected ) {
			return self::invalid( '要帶 expected_hash（yscart-global-tabs-get 回傳的 hash）。' );
		}
		if ( ! hash_equals( self::global_hash( $rows ), $expected ) ) {
			return new \WP_Error( 'ys_mcp_conflict', '全站商品頁籤在讀取之後被改過（hash 不同），請重新用 yscart-global-tabs-get 讀取後再改。' );
		}
		$plan = self::plan_global( $rows, $input['tabs'] ?? null, $input['delete'] ?? [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$many = self::content_changes_error( self::global_content_changes( $rows, (array) $plan['rows'] ) );
		if ( null !== $many ) {
			return $many;
		}
		$plan['current'] = $rows;
		return $plan;
	}

	/**
	 * 把計畫寫進表單：換掉所有列欄位與刪除清單，完整性標記移到最後。
	 *
	 * @param YSCartForm           $form 表單。
	 * @param array<string, mixed> $plan 計畫。
	 */
	private static function apply_global( YSCartForm $form, array $plan ): void {
		$form->remove( 'ys_ec_global_tabs[', true );
		$form->remove( 'ys_ec_global_tabs_deleted[]' );
		$tail = self::detach_tail( $form );
		foreach ( self::global_pairs( $plan['rows'], $plan['deleted'] ) as [ $name, $value ] ) {
			$form->add( $name, $value );
		}
		self::attach_tail( $form, $tail );
	}

	/**
	 * 把計畫寫進商品表單：換掉頁籤欄位，完整性標記移到最後。
	 *
	 * @param YSCartForm           $form 表單。
	 * @param array<string, mixed> $plan 計畫。
	 */
	public static function apply_product( YSCartForm $form, array $plan ): void {
		$form->remove( 'ys_ec_tabs[', true );
		$form->remove( 'ys_ec_tabs_globals[', true );
		$form->remove( 'ys_ec_tabs_description_active' );
		$tail = self::detach_tail( $form );
		foreach ( self::product_pairs( $plan ) as [ $name, $value ] ) {
			$form->add( $name, $value );
		}
		self::attach_tail( $form, $tail );
	}

	/**
	 * 拿下完整性標記（記住值）。
	 *
	 * @param YSCartForm $form 表單。
	 * @return array<int, array{0:string,1:string}>
	 */
	private static function detach_tail( YSCartForm $form ): array {
		$tail = [];
		foreach ( self::TAIL_FIELDS as $name ) {
			if ( ! $form->has( $name ) ) {
				continue;
			}
			foreach ( (array) $form->value( $name ) as $value ) {
				$tail[] = [ $name, (string) $value ];
			}
			$form->remove( $name );
		}
		return $tail;
	}

	/**
	 * 把完整性標記加回最後。
	 *
	 * @param YSCartForm                           $form 表單。
	 * @param array<int, array{0:string,1:string}> $tail 標記。
	 */
	private static function attach_tail( YSCartForm $form, array $tail ): void {
		foreach ( $tail as [ $name, $value ] ) {
			$form->add( $name, $value );
		}
	}

	/**
	 * 讀回比對全站頁籤。
	 *
	 * @param array<int, array<string, mixed>> $want  送出的列。
	 * @param array<int, array<string, mixed>> $after 讀回的列。
	 * @return array{verified:bool, structural:bool, differs:string[], new_ids:int[]}
	 */
	private static function verify_global( array $want, array $after ): array {
		$differs = [];
		$new_ids = [];
		if ( count( $want ) !== count( $after ) ) {
			return [
				'verified'   => false,
				'structural' => true,
				'differs'    => [ '讀回 ' . count( $after ) . ' 列、送出 ' . count( $want ) . ' 列' ],
				'new_ids'    => [],
			];
		}
		$structural = false;
		foreach ( array_values( $want ) as $i => $w ) {
			$a = $after[ $i ];
			if ( $w['type'] !== $a['type'] || ( $w['id'] > 0 && $w['id'] !== $a['id'] ) ) {
				$structural = true;
				$differs[]  = '第 ' . ( $i + 1 ) . ' 列的位置不同';
				continue;
			}
			if ( 0 === $w['id'] && $a['id'] > 0 ) {
				$new_ids[] = (int) $a['id'];
			}
			if ( 'description' === $w['type'] && $w['active'] !== $a['active'] ) {
				$differs[] = '商品描述的開關';
			}
			if ( 'tab' !== $w['type'] ) {
				continue;
			}
			$cw = array_map( 'intval', (array) $w['categories'] );
			$ca = array_map( 'intval', (array) $a['categories'] );
			sort( $cw, SORT_NUMERIC );
			sort( $ca, SORT_NUMERIC );
			if ( $w['title'] !== $a['title'] || $w['apply_to'] !== $a['apply_to'] || $w['active'] !== $a['active'] || $cw !== $ca ) {
				$differs[] = '「' . $w['title'] . '」的名稱、範圍或開關';
			}
			if ( self::text( (string) $w['content'] ) !== self::text( (string) $a['content'] ) ) {
				$differs[] = '「' . $w['title'] . '」的內容（YS CART 依綁定帳號的權限過濾過）';
			}
		}
		return [
			'verified'   => [] === $differs,
			'structural' => $structural,
			'differs'    => $differs,
			'new_ids'    => $new_ids,
		];
	}

	/** YS CART 全站頁籤存檔「資料庫沒有正常回覆」那則提示的元素 id（add_settings_error 的代碼 ys_ec_global_tabs_store_unknown；3.0.2 起都一樣）。 */
	public const UNCONFIRMED_NOTICE_ID = 'setting-error-ys_ec_global_tabs_store_unknown';

	/**
	 * 全站頁籤存檔時 YS CART 是不是回了「資料庫沒有正常回覆」（純函式）。
	 * 認提示的代碼（WordPress settings_errors() 輸出的元素 id），不靠句子；
	 * 提示被別的外掛重畫、拿掉 id 時，再認 YS CART 新舊兩版的句子（3.0.5 以前與 3.0.5 起）。
	 *
	 * @param string                                     $html    送出後的頁面。
	 * @param array<int, array{tone:string,text:string}> $notices 送出後才出現的提示。
	 */
	public static function has_unconfirmed( string $html, array $notices ): bool {
		if ( false !== strpos( $html, self::UNCONFIRMED_NOTICE_ID ) ) {
			$dom   = YSCartForm::dom( $html );
			$nodes = null !== $dom ? ( new \DOMXPath( $dom ) )->query( '//*[@id="' . self::UNCONFIRMED_NOTICE_ID . '"]' ) : false;
			if ( false !== $nodes && $nodes->length > 0 ) {
				return true;
			}
		}
		foreach ( $notices as $n ) {
			$text = (string) ( $n['text'] ?? '' );
			if ( false !== strpos( $text, '頁籤設定有沒有存好' ) || false !== strpos( $text, '儲存頁籤設定時資料庫沒有正常回覆' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 全站頁籤存檔時 YS CART 回「資料庫沒有正常回覆」，照送出後重開設定頁讀回的結果寫（純函式）。
	 * 重開設定頁是另一個請求，讀到的是資料庫裡已經存著的設定，所以讀回一致就是存好了。
	 *
	 * @param array<int, array<string, mixed>>|\WP_Error                              $after 讀回的列，或讀回失敗。
	 * @param array{verified:bool, structural:bool, differs:string[], new_ids:int[]}|null $check verify_global() 的結果（讀回失敗時 null）。
	 * @return \WP_Error|string 讀回一致：加進 warnings 的說明；其他：回給呼叫端的錯誤。
	 */
	public static function global_unconfirmed( $after, ?array $check ) {
		$head = 'YS CART 回報儲存頁籤設定時資料庫沒有正常回覆；';
		if ( is_wp_error( $after ) ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', $head . '送出後重開設定頁也讀不到：' . $after->get_error_message() . ' ' . self::GLOBAL_NEXT );
		}
		if ( null !== $check && true === $check['verified'] ) {
			return $head . '送出後重開設定頁讀回，全站頁籤跟這次送出的一致。';
		}
		$differs = null !== $check ? array_slice( (array) $check['differs'], 0, 8 ) : [];
		return new \WP_Error( 'ys_mcp_yscart_uncertain', $head . '送出後重開設定頁讀回，跟這次送出的不同：' . implode( '；', $differs ) . '。請用 yscart-global-tabs-get 讀目前的設定（會拿到新的 hash），確認後再把還要改的部分送一次。' );
	}

	/**
	 * 商品頁籤送出後沒有回到存檔成功頁（沒有 updated=1），照讀回的頁籤寫結果（純函式）。
	 * 不比對 YS CART 的句子：中止處理（例如寫入時資料庫沒有正常回覆）、一般拒絕都先看讀回。
	 * - 讀回還是送出前的內容：這次沒存進去（write_refused）。這次要的跟送出前一樣時也算這種。
	 * - 讀回已經是這次要的：回說明字串，照成功回、說明放進 warnings。
	 * - 讀回跟兩者都不同、或讀不到：照事實與下一步（uncertain）。
	 * YS CART 的說明：提示框（3.0.5 以前的中止處理、一般拒絕）優先，沒有才用紅字段落（3.0.5 起）。
	 *
	 * @param array<int, array{tone:string,text:string}> $notices 送出後才出現的提示。
	 * @param string[]                                   $lines   送出後頁面上的紅字段落（YSCartAdmin::danger_lines()）。
	 * @param string                                     $before  送出前的 baseline。
	 * @param string                                     $want    這次要的 baseline。
	 * @param array<string, mixed>|\WP_Error             $after   product_read() 的結果。
	 * @return \WP_Error|string
	 */
	public static function product_unsaved( array $notices, array $lines, string $before, string $want, $after ) {
		$text = YSCartAdmin::reason( $notices );
		if ( '' === $text ) {
			$text = implode( ' ', array_map( 'strval', $lines ) );
		}
		$said = '' !== $text ? '（YS CART：' . $text . '）' : '';
		if ( is_wp_error( $after ) ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 這次沒有回到存檔成功的頁面' . $said . '。存完再讀這件商品的頁籤時讀不到：' . $after->get_error_message() . ' 請用 yscart-product-tabs-get 讀一次，比對這次要改的頁籤：已經是要的就不用再送；不是的話用新的 baseline 再送一次。' );
		}
		$now = (string) ( $after['state']['baseline'] ?? '' );
		if ( hash_equals( $before, $now ) ) {
			return new \WP_Error( 'ys_mcp_yscart_write_refused', 'YS CART 沒有存進這次的頁籤修改' . $said . '。讀回這件商品的頁籤，還是送出前的內容；要再改請先用 yscart-product-tabs-get 重讀，拿新的 baseline。' );
		}
		if ( hash_equals( $want, $now ) ) {
			return 'YS CART 這次沒有回到存檔成功的頁面' . $said . '；讀回這件商品的頁籤，已經是這次送出的內容。';
		}
		return new \WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 這次沒有回到存檔成功的頁面' . $said . '。讀回這件商品的頁籤，跟送出前、跟這次要的都不同（可能有人同時在改這件商品）。請用 yscart-product-tabs-get 讀目前的頁籤，確認後再決定要不要再送。' );
	}

	/**
	 * 讀一件商品的頁籤狀態（資料庫，用 YS CART 自己的讀取與整理函式）。
	 *
	 * @param int $id 商品 ID。
	 * @return array{state: array<string, mixed>, globals: array<int, array<string, mixed>>, global_ids: int[]}|\WP_Error
	 */
	private static function product_read( int $id ) {
		if ( ! self::available() ) {
			return new \WP_Error( 'ys_mcp_yscart_unavailable', '這個站的 YS CART 沒有商品頁籤（3.0.2 起才有）。' );
		}
		$product = $id > 0 && class_exists( '\YangSheep\Ecommerce\Models\YSProduct' ) ? \YangSheep\Ecommerce\Models\YSProduct::find( $id ) : null;
		if ( ! is_object( $product ) ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個商品。' );
		}
		if ( 'trash' === (string) ( $product->status ?? '' ) ) {
			return new \WP_Error( 'ys_mcp_yscart_trashed', '這個商品在垃圾桶裡，不能修改；先用 yscart-product-restore 還原。' );
		}
		$repo = self::REPOSITORY;
		$ctx  = self::global_context();
		try {
			$product_rows = null === $ctx ? null : $repo::product_rows( $id );
		} catch ( \Throwable $e ) {
			$product_rows = null;
		}
		if ( null === $ctx || null === $product_rows ) {
			return new \WP_Error( 'ys_mcp_yscart_not_ready', 'YS CART 暫時讀不到這件商品的頁籤資料（後台編輯頁也不能編輯頁籤）。請網站管理員重新整理頁面；一直出現時檢查資料庫。' );
		}
		$state = self::STATE;
		return [
			'state'      => $state::admin_state( $product_rows, $ctx['global_rows'] ),
			'globals'    => $ctx['globals'],
			'global_ids' => $ctx['global_ids'],
		];
	}

	/**
	 * 全域頁籤表（讀不到回 null）：全部列、一般全域頁籤列（含不認得的 apply_to）與它們的 id，照位置順序。
	 *
	 * @return array{global_rows: array<int, array<string, mixed>>, globals: array<int, array<string, mixed>>, global_ids: int[]}|null
	 */
	private static function global_context(): ?array {
		$repo  = self::REPOSITORY;
		$state = self::STATE;
		try {
			$global_rows = $repo::global_rows();
		} catch ( \Throwable $e ) {
			$global_rows = null;
		}
		if ( null === $global_rows ) {
			return null;
		}
		$globals = [];
		$ids     = [];
		foreach ( $state::positions( $global_rows ) as $position ) {
			if ( ! in_array( $position['type'], [ 'tab', 'unknown' ], true ) || ! is_array( $position['row'] ) ) {
				continue;
			}
			$gid = (int) ( $position['row']['id'] ?? 0 );
			if ( $gid < 1 ) {
				continue;
			}
			$ids[]     = $gid;
			$globals[] = $position['row'];
		}
		return [
			'global_rows' => $global_rows,
			'globals'     => $globals,
			'global_ids'  => $ids,
		];
	}

	/**
	 * 1.4.0：新商品的頁籤狀態（還沒有自己的頁籤、全域頁籤照全站設定、顯示描述），和 YS CART 新增商品頁上的 baseline 相同。
	 * 批次上架建立新商品時，頁籤和商品欄位在新增頁同一次送出。
	 *
	 * @return array{state: array<string, mixed>, globals: array<int, array<string, mixed>>, global_ids: int[]}|\WP_Error
	 */
	public static function new_product_context() {
		if ( ! self::available() ) {
			return new \WP_Error( 'ys_mcp_yscart_unavailable', '這個站的 YS CART 沒有商品頁籤（3.0.2 起才有）。' );
		}
		$ctx = self::global_context();
		if ( null === $ctx ) {
			return new \WP_Error( 'ys_mcp_yscart_not_ready', 'YS CART 暫時讀不到全域頁籤資料（後台新增商品頁也不能編輯頁籤）。請網站管理員重新整理頁面；一直出現時檢查資料庫。' );
		}
		$state = self::STATE;
		return [
			'state'      => $state::admin_state( [], $ctx['global_rows'] ),
			'globals'    => $ctx['globals'],
			'global_ids' => $ctx['global_ids'],
		];
	}

	/**
	 * 1.4.0：新商品的頁籤計畫（只讀；規則和 product_plan_input() 相同，舊值是新商品的空狀態）。
	 *
	 * @param array<string, mixed> $input custom、globals、description_active。
	 * @return array{product_id: int, state: array<string, mixed>, globals: array<int, array<string, mixed>>, plan: array<string, mixed>}|\WP_Error
	 */
	public static function plan_new_product( array $input ) {
		$ctx = self::new_product_context();
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}
		$plan = self::plan_product( $ctx['state'], $input, $ctx['global_ids'] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$many = self::content_changes_error( count( self::product_new_custom( $ctx['state'], $plan ) ) + count( self::product_changed_overrides( $ctx['state'], $plan ) ) );
		if ( null !== $many ) {
			return $many;
		}
		return [
			'product_id' => 0,
			'state'      => $ctx['state'],
			'globals'    => $ctx['globals'],
			'plan'       => $plan,
		];
	}

	/**
	 * 單件商品：讀狀態、核 expected_baseline、算計畫（1.4.0 起公開給批次上架）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function product_plan_input( array $input ) {
		$id   = YSPermission::int_arg( $input, 'product_id' );
		$read = self::product_read( $id );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		$expected = (string) ( $input['expected_baseline'] ?? '' );
		if ( '' === $expected ) {
			return self::invalid( '要帶 expected_baseline（yscart-product-tabs-get 回傳的 baseline）。' );
		}
		if ( ! hash_equals( (string) $read['state']['baseline'], $expected ) ) {
			return new \WP_Error( 'ys_mcp_conflict', '這件商品的頁籤在讀取之後被改過（baseline 不同），請重新用 yscart-product-tabs-get 讀取後再改。' );
		}
		$plan = self::plan_product( $read['state'], $input, $read['global_ids'] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$many = self::content_changes_error( count( self::product_new_custom( $read['state'], $plan ) ) + count( self::product_changed_overrides( $read['state'], $plan ) ) );
		if ( null !== $many ) {
			return $many;
		}
		return [
			'product_id' => $id,
			'state'      => $read['state'],
			'globals'    => $read['globals'],
			'plan'       => $plan,
		];
	}

	/**
	 * 標題：主線 YSHtmlGuard 的純文字欄位檢查（舊值比對），再 sanitize_text_field、1～255 字。
	 * 純文字的依據見檔頭（前台 esc_html、分頁 id sanitize_title、後台 hidden 欄位逸出；沒有放進網址的地方）。
	 *
	 * @param mixed       $value    值。
	 * @param string      $where    哪一項。
	 * @param string|null $old      舊標題（沒有舊值給 null：全部算新的）。
	 * @param string[]    $warnings 警告（舊標題本來就有的不安全寫法加在這裡）。
	 * @return string|\WP_Error
	 */
	private static function title( $value, string $where, ?string $old, array &$warnings ) {
		if ( ! is_string( $value ) ) {
			return self::invalid( "{$where} 的 title 要是文字。" );
		}
		// 不靠 sanitize_text_field 拿掉標籤（主線 0.3.0-beta.9 起的規則：不安全的寫法拒收、不默默清掉）。
		$guard = YSHtmlGuard::check_value( [ 'title' => $value ], null === $old ? null : [ 'title' => $old ], $where, false, 1, [ [ 'title' ] ] );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$warnings = array_merge( $warnings, $guard );
		$title    = sanitize_text_field( $value );
		if ( '' === $title ) {
			return self::invalid( "{$where} 的名稱不能空白。" );
		}
		if ( mb_strlen( $title, 'UTF-8' ) > self::MAX_TITLE ) {
			return self::invalid( "{$where} 的名稱太長（上限 " . self::MAX_TITLE . ' 字）。' );
		}
		return $title;
	}

	/**
	 * 內容：主線 YSHtmlGuard（新的拒收、舊的警告）→ YS CART 規則另外擋的（同樣只擋新的）→ wp_kses_post。見檔頭。
	 *
	 * @param mixed    $value    值。
	 * @param string   $where    哪一項。
	 * @param string   $old      舊內容（沒有舊值給 ''：全部算新的）。
	 * @param string[] $warnings 警告（舊內容本來就有的加在這裡）。
	 * @return array{html:string, adjusted:bool}|\WP_Error
	 */
	private static function content( $value, string $where, string $old, array &$warnings ) {
		if ( ! is_string( $value ) ) {
			return self::invalid( "{$where} 的 content 要是文字（HTML）。" );
		}
		if ( mb_strlen( $value ) > self::MAX_CONTENT ) {
			return new \WP_Error( 'ys_mcp_yscart_too_long', "{$where} 的內容太長了（上限 " . self::MAX_CONTENT . ' 字）。' );
		}
		$field = sprintf( /* translators: %s: 哪一項，例：tabs 第 3 項；content 是參數名 */ __( '%s 的 content', 'ys-mcp' ), $where );
		// 一律不吃「允許原始 HTML」（raw_ok false）：頁籤內容存檔前一律過 wp_kses_post，原始 HTML 也存不進去。
		$guard = YSHtmlGuard::check_document( $value, $old, $field );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$warnings = array_merge( $warnings, $guard );
		// YS CART 規則另外擋的（unsafe_html 是 YSHtmlGuard 的結果，上面已經比過舊值，這裡不再算）。
		// 這組規則只回「有哪幾種」，所以照種類比：舊內容本來就有的那一種只警告（存檔前照樣過 wp_kses_post）。
		$now    = array_values( array_diff( YSCartWriteTools::description_violations( $value ), [ 'unsafe_html' ] ) );
		$before = '' === $old ? [] : YSCartWriteTools::description_violations( $old );
		$fresh  = array_values( array_diff( $now, $before ) );
		if ( [] !== $fresh ) {
			return new \WP_Error(
				'ys_mcp_yscart_html_rejected',
				"{$where} 的內容含有不收的 HTML（" . implode( '、', $fresh ) . '）：不能有 script、style 標籤、iframe 等嵌入、事件屬性（onclick…）或 javascript: 網址。',
				[ 'details' => array_map( static fn( string $rule ): array => [ 'kind' => 'yscart_html', 'field' => $field, 'rule' => $rule, 'message' => self::RULE_TEXT[ $rule ] ?? $rule ], $fresh ) ]
			);
		}
		$legacy = array_values( array_intersect( $now, $before ) );
		if ( [] !== $legacy ) {
			$warnings[] = sprintf( /* translators: 1: 哪個欄位 2: 規則代號 */ __( '%1$s：既有內容含 YS CART 不收的 HTML（%2$s），這種寫法原本就有，這次不擋；存檔前照樣過 WordPress 的安全過濾（wp_kses_post）。', 'ys-mcp' ), $field, implode( __( '、', 'ys-mcp' ), $legacy ) );
		}
		$clean = (string) wp_kses_post( $value );
		return [
			'html'     => $clean,
			'adjusted' => ! \YangSheep\MCP\Security\YSHtmlEquivalence::same( $value, $clean ), // 只差寫法（屬性順序、自閉合斜線…）不算調整。
		];
	}

	/**
	 * 0.4.0 合併主線：單件商品的自訂頁籤是整組取代，每個新頁籤對到原本的哪一個（「只擋新增或改動」的舊值；
	 * 做法同主線 YSModuleBlockRules::pair_items）：
	 * 1. 標題與內容（照 YS CART 的正規化）完全一樣的先對（多重集合，跟位置無關；原本有幾個就對幾個）。
	 * 2. 其他的對同一個位置、還沒被第 1 步用掉的原本頁籤（改了文字、沒換位置）。
	 * 對不到的沒有舊值（全部算新的）：複製一份不安全的頁籤、或把它搬到多出來的位置，多出來的那份會被擋。
	 *
	 * @param array<int, mixed>                $list 新的自訂頁籤（AI 送的，還沒驗證）。
	 * @param array<int, array<string, mixed>> $olds 原本的自訂頁籤（title、content）。
	 * @return array<int, int> 新的索引 → 原本的索引。
	 */
	private static function pair_custom( array $list, array $olds ): array {
		$canon = static function ( $tab ): string {
			if ( ! is_array( $tab ) || ! is_string( $tab['title'] ?? '' ) || ! is_string( $tab['content'] ?? '' ) ) {
				return '';
			}
			return (string) wp_json_encode( [ (string) ( $tab['title'] ?? '' ), self::text( (string) ( $tab['content'] ?? '' ) ) ] );
		};
		$pool = [];
		foreach ( array_values( $olds ) as $j => $old ) {
			$pool[ $canon( $old ) ][] = $j;
		}
		$pair = [];
		$used = [];
		foreach ( array_values( $list ) as $i => $tab ) {
			$c = $canon( $tab );
			if ( '' !== $c && ! empty( $pool[ $c ] ) ) {
				$j          = (int) array_shift( $pool[ $c ] );
				$pair[ $i ] = $j;
				$used[ $j ] = true;
			}
		}
		foreach ( array_keys( array_values( $list ) ) as $i ) {
			if ( ! isset( $pair[ $i ] ) && array_key_exists( $i, $olds ) && ! isset( $used[ $i ] ) ) {
				$pair[ $i ] = $i;
				$used[ $i ] = true;
			}
		}
		return $pair;
	}

	/**
	 * 開關（true／false、1／0）。
	 *
	 * @param mixed $value 值。
	 */
	private static function flag( $value ): ?int {
		if ( is_bool( $value ) ) {
			return $value ? 1 : 0;
		}
		if ( 1 === $value || '1' === $value ) {
			return 1;
		}
		if ( 0 === $value || '0' === $value ) {
			return 0;
		}
		return null;
	}

	/**
	 * 正整數 id 陣列（去重、由小到大）；不合格回 null。
	 *
	 * @param mixed $value 值。
	 * @return int[]|null
	 */
	private static function positive_ids( $value ): ?array {
		if ( ! is_array( $value ) || count( $value ) > 200 ) {
			return null;
		}
		$out = [];
		foreach ( $value as $v ) {
			if ( is_int( $v ) && $v > 0 ) {
				$out[ $v ] = true;
				continue;
			}
			if ( is_string( $v ) && 1 === preg_match( '/\A[1-9][0-9]{0,9}\z/D', $v ) ) {
				$out[ (int) $v ] = true;
				continue;
			}
			return null;
		}
		$ids = array_keys( $out );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * YS CART 的文字正規化（CRLF → LF、無效 UTF-8）。
	 *
	 * @param string $value 值。
	 */
	private static function text( string $value ): string {
		$state = self::STATE;
		if ( class_exists( $state ) && method_exists( $state, 'text' ) ) {
			return (string) $state::text( $value );
		}
		$value = str_replace( [ "\r\n", "\r" ], "\n", $value );
		return 1 === preg_match( '//u', $value ) ? $value : (string) mb_convert_encoding( $value, 'UTF-8', 'UTF-8' );
	}

	/**
	 * apply_ids JSON → id 陣列。
	 *
	 * @param mixed $raw 值。
	 * @return int[]
	 */
	private static function decode_ids( $raw ): array {
		$list = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $list ) ? array_values( array_filter( array_map( 'intval', $list ), static fn( $v ) => $v > 0 ) ) : [];
	}

	/**
	 * 分類 id → 名稱（讀不到就空陣列，只影響顯示）。
	 *
	 * @return array<int, string>
	 */
	private static function category_names(): array {
		$model = '\YangSheep\Ecommerce\Models\YSCategory';
		if ( ! class_exists( $model ) || ! method_exists( $model, 'get_all' ) ) {
			return [];
		}
		try {
			$out = [];
			foreach ( (array) $model::get_all( false ) as $c ) {
				if ( is_object( $c ) && isset( $c->id, $c->name ) ) {
					$out[ (int) $c->id ] = (string) $c->name;
				}
			}
			return $out;
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * 分類顯示。
	 *
	 * @param int[]              $ids   id。
	 * @param array<int, string> $names 名稱。
	 * @return array<int, array{id:int, name:string}>
	 */
	private static function show_categories( array $ids, array $names ): array {
		return array_map( static fn( $id ) => [ 'id' => (int) $id, 'name' => $names[ (int) $id ] ?? __( '（不存在或已停用）', 'ys-mcp' ) ], $ids );
	}

	/**
	 * 全站頁籤一列的顯示。
	 *
	 * @param array<string, mixed> $row          列。
	 * @param array<int, string>   $names        分類名稱。
	 * @param bool                 $with_content 要不要附內容原文。
	 * @return array<string, mixed>
	 */
	private static function show_global_row( array $row, array $names, bool $with_content ): array {
		$out = [
			'key'    => (string) $row['key'],
			'id'     => (int) $row['id'],
			'type'   => (string) $row['type'],
			'label'  => self::row_label( $row ),
			'active' => 1 === (int) $row['active'],
		];
		if ( 'tab' === $row['type'] ) {
			$out['apply_to']   = (string) $row['apply_to'];
			$out['categories'] = self::show_categories( (array) $row['categories'], $names );
			if ( $with_content ) {
				$out['content'] = (string) $row['content'];
			}
		}
		return $out;
	}

	/**
	 * 列的名稱。
	 *
	 * @param array<string, mixed> $row 列。
	 */
	private static function row_label( array $row ): string {
		if ( 'description' === $row['type'] ) {
			return __( '商品描述', 'ys-mcp' );
		}
		if ( 'product' === $row['type'] ) {
			return __( '每件商品自己的頁籤', 'ys-mcp' );
		}
		return (string) $row['title'];
	}

	/**
	 * 預覽用的一行。
	 *
	 * @param array<string, mixed> $shown show_global_row()。
	 */
	private static function row_text( array $shown ): string {
		if ( 'description' === $shown['type'] ) {
			return $shown['active'] ? __( '商品描述（全站顯示）', 'ys-mcp' ) : __( '商品描述（全站關閉）', 'ys-mcp' );
		}
		if ( 'product' === $shown['type'] ) {
			return __( '每件商品自己的頁籤', 'ys-mcp' );
		}
		$scope = 'categories' === ( $shown['apply_to'] ?? '' )
			? sprintf( /* translators: %s: 分類清單 */ __( '指定分類：%s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_map( static fn( $c ) => $c['name'] . '#' . $c['id'], (array) $shown['categories'] ) ) )
			: __( '全部商品', 'ys-mcp' );
		return sprintf(
			/* translators: 1: 頁籤名稱 2: 套用範圍 */
			$shown['active'] ? __( '「%1$s」：%2$s，顯示', 'ys-mcp' ) : __( '「%1$s」：%2$s，關閉', 'ys-mcp' ),
			$shown['label'],
			$scope
		);
	}

	/**
	 * 預覽的「HTML 原文」與「連結與表單指向」兩列：摘要只看得到純文字，核准的人另外要看到會原樣存進去的
	 * HTML（連結網址、表單送出位置、樣式）。原文截 600 字（和 rest-request 的參數列一樣）；核准頁顯示時由
	 * YSApprovalPreview::esc_literal() 跳脫，這裡不先跳脫（避免顯示成 &amp;lt;）。內容空白不加列。
	 * 去向兩列見 target_row()（寫網域總數，太多或名稱太長改紅色）。
	 *
	 * @param string $label 這段內容是哪個頁籤（列名的前半）。
	 * @param string $html  要存的內容（已過 wp_kses_post）。
	 * @return array<int, array{label: string, value: string, tone: string}>
	 */
	public static function source_rows( string $label, string $html ): array {
		if ( '' === trim( $html ) ) {
			return [];
		}
		$len  = mb_strlen( $html );
		$rows = [
			[
				'label' => sprintf( /* translators: %s: 哪一段內容 */ __( '%s：HTML 原文', 'ys-mcp' ), $label ),
				'value' => mb_substr( $html, 0, self::SOURCE_LIMIT ) . ( $len > self::SOURCE_LIMIT ? sprintf( /* translators: 1: 總字數 2: 列出的字數 */ __( '…（共 %1$s 字，只列前 %2$s 字）', 'ys-mcp' ), $len, self::SOURCE_LIMIT ) : '' ),
				'tone'  => 'normal',
			],
		];
		$targets = self::link_targets( $html );
		if ( [] !== $targets ) {
			$rows[] = self::target_row( sprintf( /* translators: %s: 哪一段內容 */ __( '%s：連結與表單指向', 'ys-mcp' ), $label ), $targets );
		}
		// 圖片、影音、style 的 url() 不用點，開頁就會向外載入（可以拿來追蹤看商品頁的顧客），另列一行。
		$auto = self::autoload_targets( $html );
		if ( [] !== $auto ) {
			$rows[] = self::target_row( sprintf( /* translators: %s: 哪一段內容 */ __( '%s：會自動載入', 'ys-mcp' ), $label ), $auto, __( '（開頁就會向這些地方載入：圖片、影音、樣式的 url()）', 'ys-mcp' ) );
		}
		return $rows;
	}

	/**
	 * 去向列（純函式）：開頭寫「共 N 個網域」（N＝不重複的去向數，本站、其他協定、看不懂的網址也各算一個）。
	 * - N 超過 TARGET_LIST_MAX：改 danger（列表會標「要注意」）、只列前 TARGET_LIST_MAX 個，註明其餘見完整參數。
	 * - 有一項超過 TARGET_ITEM_MAX 字：那一項只留頭尾，也改 danger。
	 * 其餘照舊是 warning、全部列出。整列最長約 2,500 字，在核准頁每列 4,000 字的上限之內，不會被截掉。
	 *
	 * @param string   $label   列名。
	 * @param string[] $targets link_targets() 或 autoload_targets() 的結果。
	 * @param string   $note    接在「共 N 個網域」後面的說明。
	 * @return array{label: string, value: string, tone: string}
	 */
	public static function target_row( string $label, array $targets, string $note = '' ): array {
		$total = count( $targets );
		$items = [];
		$long  = 0;
		foreach ( array_slice( $targets, 0, self::TARGET_LIST_MAX ) as $target ) {
			$target = (string) $target;
			if ( mb_strlen( $target ) > self::TARGET_ITEM_MAX ) {
				$target = mb_substr( $target, 0, 40 ) . '…' . mb_substr( $target, -( self::TARGET_ITEM_MAX - 41 ) );
				++$long;
			}
			$items[] = $target;
		}
		$head = sprintf( /* translators: %s: 網域數 */ __( '共 %s 個網域', 'ys-mcp' ), $total ) . $note;
		if ( $long > 0 ) {
			$head .= sprintf( /* translators: %s: 太長的個數 */ __( '（有 %s 個名稱太長，只留頭尾）', 'ys-mcp' ), $long );
		}
		if ( $total > self::TARGET_LIST_MAX ) {
			$head .= sprintf( /* translators: %s: 列出的個數 */ __( '，只列前 %s 個，其餘見完整參數', 'ys-mcp' ), self::TARGET_LIST_MAX );
		}
		return [
			'label' => $label,
			'value' => $head . YSI18n::colon() . implode( __( '、', 'ys-mcp' ), $items ),
			'tone'  => $total > self::TARGET_LIST_MAX || $long > 0 ? 'danger' : 'warning',
		];
	}

	/**
	 * HTML 裡 href、action、formaction 指向哪裡（純函式）：外站回主機名稱（小寫）；相對網址、#錨點、空白回「本站（相對網址）」；
	 * 其他協定回「協定:」（mailto:、tel:、javascript:…）。每個網址怎麼判見 url_target()。
	 *
	 * @param string $html 內容。
	 * @return string[] 不重複，照出現順序。
	 */
	public static function link_targets( string $html ): array {
		$out = [];
		foreach ( self::attr_values( $html, 'href|action|formaction' ) as $raw ) {
			$out[ self::url_target( $raw ) ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * HTML 裡開頁就會自動載入的網址指向哪裡（純函式）：src、poster、data、background 屬性，srcset 的每個候選，
	 * 以及 style 屬性裡的 url(…)。判法同 url_target()。
	 *
	 * @param string $html 內容。
	 * @return string[] 不重複。
	 */
	public static function autoload_targets( string $html ): array {
		$out = [];
		foreach ( self::attr_values( $html, 'src|poster|data|background' ) as $raw ) {
			$out[ self::url_target( $raw ) ] = true;
		}
		foreach ( self::attr_values( $html, 'srcset' ) as $raw ) {
			foreach ( explode( ',', html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) as $candidate ) {
				$url = (string) preg_split( '/[\x09\x0A\x0C\x0D\x20]+/', trim( $candidate ) )[0];
				if ( '' !== $url ) {
					$out[ self::url_target( $url ) ] = true;
				}
			}
		}
		foreach ( self::attr_values( $html, 'style' ) as $raw ) {
			$css = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( preg_match_all( '/\burl\s*\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)]*?))\s*\)/i', $css, $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $hit ) {
					$out[ self::url_target( (string) ( $hit[1] ?? '' ) . (string) ( $hit[2] ?? '' ) . (string) ( $hit[3] ?? '' ) ) ] = true;
				}
			}
		}
		return array_keys( $out );
	}

	/**
	 * HTML 裡某些屬性的原始值（純函式；還沒解實體）。屬性名用 \b 比對（data-src 這類也會算進去，寧可多列）。
	 *
	 * @param string $html  內容。
	 * @param string $names 屬性名（正則的選項，例如 href|action）。
	 * @return string[]
	 */
	private static function attr_values( string $html, string $names ): array {
		if ( ! preg_match_all( '/\b(?:' . $names . ')\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))?/i', $html, $m, PREG_SET_ORDER ) ) {
			return [];
		}
		$out = [];
		foreach ( $m as $hit ) {
			$raw = '';
			foreach ( [ 1, 2, 3 ] as $i ) {
				if ( isset( $hit[ $i ] ) && '' !== $hit[ $i ] ) {
					$raw = $hit[ $i ];
					break;
				}
			}
			$out[] = $raw;
		}
		return $out;
	}

	/**
	 * 一個網址實際會去哪裡（純函式；照瀏覽器在 http／https 頁面上的解析）：
	 * - 先解 HTML 實體、去掉空白與控制字元（瀏覽器會忽略 tab、換行），再把 \ 當成 /（瀏覽器在 http(s) 頁面就是這樣）。
	 * - 兩個以上的 / 開頭，或 http／https 後面接 /：主機是斜線後面到 / ? # 之前那段（多個斜線一樣），帶帳號（@）時取最後一個 @ 之後、
	 *   另外標成「含帳號的網址」；主機的百分比編碼先解開；拿不到主機回「（看不懂的網址）」。
	 * - http／https 後面沒有斜線（https:外站）：回「（看不懂的網址）」。其他協定回「協定:」；其餘（/路徑、?、#、空白）是本站。
	 *
	 * @param string $raw 屬性的原始值（還沒解實體）。
	 */
	public static function url_target( string $raw ): string {
		$url = (string) preg_replace( '/[\x00-\x20\x7f]+/', '', html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$url = strtr( $url, '\\', '/' );
		if ( 1 === preg_match( '#^/{2,}#', $url ) ) {
			return self::authority_target( ltrim( $url, '/' ) );
		}
		if ( 1 === preg_match( '/^([a-z][a-z0-9+.\-]*):(.*)$/is', $url, $s ) ) {
			$scheme = strtolower( $s[1] );
			if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
				return $scheme . ':';
			}
			return 0 === strpos( $s[2], '/' ) ? self::authority_target( ltrim( $s[2], '/' ) ) : __( '（看不懂的網址）', 'ys-mcp' );
		}
		return __( '本站（相對網址）', 'ys-mcp' );
	}

	/**
	 * 「//」之後那段的主機（純函式）：到第一個 / ? # 為止是授權段；有 @ 時取最後一個 @ 之後（瀏覽器的認法），標成含帳號；
	 * 去掉連接埠、解百分比編碼、轉小寫。
	 *
	 * @param string $rest 斜線之後的字串。
	 */
	private static function authority_target( string $rest ): string {
		$auth = (string) preg_split( '#[/?\#]#', $rest, 2 )[0];
		$at   = strrpos( $auth, '@' );
		$user = false !== $at;
		if ( $user ) {
			$auth = substr( $auth, $at + 1 );
		}
		$host = 1 === preg_match( '/^\[[^\]]*\]/', $auth, $v6 ) ? $v6[0] : (string) explode( ':', $auth, 2 )[0];
		$host = strtolower( rawurldecode( $host ) );
		if ( '' === $host ) {
			return __( '（看不懂的網址）', 'ys-mcp' );
		}
		return $user ? sprintf( /* translators: %s: 主機名稱 */ __( '（含帳號的網址，實際主機可能不同）%s', 'ys-mcp' ), $host ) : $host;
	}

	/**
	 * 全站頁籤這次新增或改了內容的列數（純函式）。
	 *
	 * @param array<int, array<string, mixed>> $current 現有列（key、type、content）。
	 * @param array<int, array<string, mixed>> $rows    要送的列。
	 */
	public static function global_content_changes( array $current, array $rows ): int {
		$before = [];
		foreach ( $current as $row ) {
			$before[ (string) $row['key'] ] = (string) ( $row['content'] ?? '' );
		}
		$n = 0;
		foreach ( $rows as $row ) {
			if ( 'tab' === ( $row['type'] ?? '' ) && ( ! isset( $before[ (string) $row['key'] ] ) || $before[ (string) $row['key'] ] !== (string) ( $row['content'] ?? '' ) ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * 單件商品：這次新的或內容改過的自訂頁籤（標題、內容、開關有一樣不同就算；和預覽列 HTML 原文的判法相同）。
	 *
	 * @param array<string, mixed> $state 現在的狀態（YSProductTabState::admin_state）。
	 * @param array<string, mixed> $plan  計畫（plan_product）。
	 * @return array<int, array<string, mixed>>
	 */
	private static function product_new_custom( array $state, array $plan ): array {
		$was = self::custom_list( (array) $state['custom'] );
		return array_values( array_filter( array_values( (array) $plan['custom'] ), static fn( $tab ) => ! in_array( self::custom_list( [ $tab ] )[0], $was, true ) ) );
	}

	/**
	 * 單件商品：這次改成覆寫、而且覆寫內容和現在不同的全域頁籤 ID。
	 *
	 * @param array<string, mixed> $state 現在的狀態。
	 * @param array<string, mixed> $plan  計畫。
	 * @return int[]
	 */
	private static function product_changed_overrides( array $state, array $plan ): array {
		$ids = [];
		foreach ( (array) $plan['globals'] as $gid => $after ) {
			if ( is_array( $after ) && 'override' === ( $after['mode'] ?? '' ) && (string) ( $after['content'] ?? '' ) !== (string) ( $state['globals'][ $gid ]['content'] ?? '' ) ) {
				$ids[] = (int) $gid;
			}
		}
		return $ids;
	}

	/**
	 * 新增或改內容的頁籤太多時的錯誤（純函式）；null＝可以。
	 *
	 * @param int $n 個數。
	 */
	public static function content_changes_error( int $n ): ?\WP_Error {
		if ( $n <= self::MAX_CONTENT_CHANGES ) {
			return null;
		}
		return self::invalid( '這次新增或改內容的頁籤有 ' . $n . ' 個，一次最多 ' . self::MAX_CONTENT_CHANGES . ' 個（核准畫面要逐一列出每個頁籤的 HTML 原文與連結去向），請分批送。' );
	}

	/**
	 * 預覽列的順序（純函式）：HTML 原文與連結去向排最前面，其他變動列在後面。
	 *
	 * @param array<int, array<string, string>> $source source_rows() 的列。
	 * @param array<int, array<string, string>> $rows   其他列。
	 * @return array<int, array<string, string>>
	 */
	public static function preview_rows( array $source, array $rows ): array {
		return array_merge( $source, $rows );
	}

	/**
	 * 內容摘要。
	 *
	 * @param string $html 內容。
	 */
	private static function content_hint( string $html ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $html ) ) );
		return sprintf( /* translators: %s: 內容摘要；接在前一句後面 */ __( '，內容：%s', 'ys-mcp' ), '' === $text ? __( '（空白；空白的頁籤前台不顯示）', 'ys-mcp' ) : mb_substr( $text, 0, 80 ) . ( mb_strlen( $text ) > 80 ? '…' : '' ) );
	}

	/**
	 * 綁定帳號沒有 unfiltered_html 時，送出的現有內容會被 YS CART 再過濾一次：列出會被改到的頁籤。
	 *
	 * @param array<int, array<string, mixed>> $current 現有列。
	 * @param array<int, array<string, mixed>> $rows    要送的列。
	 * @return string[]
	 */
	private static function unfiltered_warning( array $current, array $rows ): array {
		if ( current_user_can( 'unfiltered_html' ) ) {
			return [];
		}
		$keep = [];
		foreach ( $current as $row ) {
			$keep[ $row['key'] ] = $row['content'];
		}
		$hit = [];
		foreach ( $rows as $row ) {
			if ( 'tab' === $row['type'] && isset( $keep[ $row['key'] ] ) && $keep[ $row['key'] ] === $row['content'] && (string) wp_kses_post( (string) $row['content'] ) !== (string) $row['content'] ) {
				$hit[] = sprintf( __( '「%s」', 'ys-mcp' ), $row['title'] );
			}
		}
		return [] === $hit ? [] : [ sprintf( /* translators: %s: 頁籤名稱清單 */ __( '綁定的帳號沒有「不過濾 HTML」權限，YS CART 存檔時會把這些沒改的頁籤內容也過濾一次（和這個帳號在後台按儲存相同）：%s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_slice( $hit, 0, 10 ) ) ) ];
	}

	/**
	 * 自訂頁籤的顯示文字。
	 *
	 * @param array<string, mixed> $tab 頁籤。
	 */
	private static function custom_text( array $tab ): string {
		return sprintf( 1 === (int) $tab['active'] ? __( '「%s」', 'ys-mcp' ) : /* translators: %s: 頁籤名稱 */ __( '「%s」（關閉）', 'ys-mcp' ), (string) $tab['title'] );
	}

	/**
	 * 自訂頁籤比較用。
	 *
	 * @param array<int, array<string, mixed>> $list 頁籤。
	 * @return array<int, array{0:string,1:string,2:int}>
	 */
	private static function custom_list( array $list ): array {
		return array_map( static fn( $t ) => [ (string) $t['title'], self::text( (string) $t['content'] ), 1 === (int) $t['active'] ? 1 : 0 ], array_values( $list ) );
	}

	/**
	 * 全域頁籤狀態的顯示文字。
	 *
	 * @param array<string, mixed>|null $g 狀態。
	 */
	private static function global_state_text( ?array $g ): string {
		if ( null === $g ) {
			return __( '照全站設定顯示', 'ys-mcp' );
		}
		if ( 'hide' === ( $g['mode'] ?? '' ) ) {
			return __( '這件商品不顯示', 'ys-mcp' );
		}
		return sprintf( /* translators: %s: 頁籤名稱 */ 1 === (int) ( $g['active'] ?? 0 ) ? __( '覆寫成「%s」', 'ys-mcp' ) : __( '覆寫成「%s」（關閉）', 'ys-mcp' ), (string) ( $g['title'] ?? '' ) ) . self::content_hint( (string) ( $g['content'] ?? '' ) );
	}

	/**
	 * 輸入錯誤。
	 *
	 * @param string $message 訊息。
	 */
	private static function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'ys_mcp_invalid_input', $message );
	}
}
