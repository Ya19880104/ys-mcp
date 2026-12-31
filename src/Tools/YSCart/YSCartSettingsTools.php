<?php
/**
 * YS CART 設定讀寫（v0.2 W2；1.5.0 起支援全部設定頁）
 *
 * 讀寫都走 YS CART 自己的後台頁：開同一頁、送出同一張表單，YS CART 的檢查、正規化、快取清除照常跑；欄位以那一頁印出來的表單為準。
 * - 有哪些區塊、哪些欄位不開放：YSCartSettingsMap；網址與表單：YSCartSettingsLocator；欄位說明：YSCartSettingsFields；
 *   送出與讀回：YSCartSettingsForm；核准單：YSCartSettingsCard、YSCartSettingsImpact。
 * - 一張表單一個開關的（供應商、通知信）有自己的讀寫方式：YSCartProviderTools、YSCartEmailTools。
 * - 修改一律永遠核准（這是結帳與金流的設定，不適用一般「寫入自動」模式）。
 * - 金鑰、密碼不回傳，只說填了沒有；商店代號、收款帳號只留後 4 碼。都不能改。
 * - 改之前要先讀過那個區塊（YSCartFormMemo）：核准前的檢查與核准單在唯讀防護下產生，看不到後台表單。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Approvals\YSApprovalPreview;

defined( 'ABSPATH' ) || exit;

final class YSCartSettingsTools {

	/** 有自己讀寫方式的區塊。 */
	private const OWN = [ YSCartProviderTools::class, YSCartEmailTools::class ];

	/** 沒有放進設定工具的設定頁與原因。 */
	private const NOT_OPEN = '權限設置、API 金鑰的建立與撤銷、外掛授權、安裝精靈、多溫層啟用精靈（會暫停結帳）、銀行轉帳的收款帳戶，以及退款、請款、撥款、作廢，都不能經 MCP 做，請到後台。';

	/** 表單讀取工具支援的種類（不含 record 種類，那些由 YSCartRecordTools::KINDS 提供）。 */
	private const FORM_KINDS = [ 'product', 'order', 'member' ];

	/** 訂單詳情頁的各張表單（觸發欄位）。 */
	private const ORDER_FORMS = [
		'status'        => 'change_status_order_id',
		'note'          => 'admin_note_order_id',
		'shipping'      => 'manual_shipping_order_id',
		'address'       => 'update_address_order_id',
		'customer_info' => 'update_customer_info_order_id',
	];

	/* ───────────── 權限 ───────────── */

	/**
	 * 設定權限：看得到那一個後台頁才能讀寫。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$own   = self::own( $input );
		$sec   = null !== $own ? $own::SECTIONS[ self::key( $input ) ] : YSCartSettingsLocator::find( $input );
		return YSCartEnv::can( is_array( $sec ) ? (string) $sec['page'] : YSCartSettingsMap::STORE_PAGE, '管理 YS CART 設定' );
	}

	/**
	 * 區塊代碼。
	 *
	 * @param array<string, mixed> $input 輸入。
	 */
	private static function key( array $input ): string {
		return sanitize_key( (string) ( $input['section'] ?? '' ) );
	}

	/**
	 * 有自己讀寫方式的區塊由哪個類別管；不是這種區塊回 null。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return class-string<YSCartProviderTools>|class-string<YSCartEmailTools>|null
	 */
	private static function own( array $input ): ?string {
		foreach ( self::OWN as $class ) {
			if ( isset( $class::SECTIONS[ self::key( $input ) ] ) ) {
				return $class;
			}
		}
		return null;
	}

	/**
	 * 表單讀取權限。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_form( $input = null ) {
		$kind = is_array( $input ) ? (string) ( $input['kind'] ?? '' ) : '';
		$page = [
			'product' => YSCartEnv::PAGE_PRODUCTS,
			'order'   => YSCartEnv::PAGE_ORDERS,
			'member'  => YSCartEnv::PAGE_MEMBERS,
		][ $kind ] ?? ( YSCartRecordTools::KINDS[ $kind ]['page'] ?? '' );
		return YSCartEnv::can( $page, '讀取 YS CART 後台表單' );
	}

	/* ───────────── 區塊列表 ───────────── */

	/**
	 * 這個網站有的設定區塊。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function sections( $input = null ) {
		unset( $input );
		$out = [];
		foreach ( self::OWN as $class ) {
			foreach ( $class::available() ? $class::SECTIONS : [] as $key => $def ) {
				$out[] = [
					'section' => $key,
					'label'   => $def['label'],
					'group'   => $def['group'],
				];
			}
		}
		foreach ( YSCartSettingsLocator::store_tabs() as $slug => $label ) {
			$out[] = self::section_row(
				'store_' . $slug,
				[
					'label' => '商店設定：' . $label,
					'group' => YSCartSettingsLocator::store_group( (string) $slug ),
				] + (array) YSCartSettingsMap::rule( 'store_' . $slug )
			);
		}
		foreach ( YSCartSettingsMap::sections() as $key => $def ) {
			$out[] = self::section_row( $key, $def );
		}
		return [
			'sections' => $out,
			'rules'    => '每個區塊就是一個後台設定頁，頁面上看得到的欄位都可以改，一律要管理員核准。金鑰、密碼只看得到填了沒有，商店代號、收款帳號只看得到後 4 碼，都不能經 MCP 填；請把 settings-get 回傳的 page_url 給使用者，請他到後台自己填。',
			'other'    => '商品頁籤用 yscart-global-tabs-get／update（全站）與 yscart-product-tabs-get／update（單件商品）；自訂物流用 yscart-custom-shipping-list／update；附加外掛裝了哪些、開著沒有看 yscart-status 的 addons，啟用停用用 plugin-activate／plugin-deactivate；API 金鑰只能用 yscart-api-keys-list 看。',
			'not_open' => self::NOT_OPEN,
		];
	}

	/**
	 * 列表的一筆。
	 *
	 * @param string               $key 區塊代碼。
	 * @param array<string, mixed> $def 定義。
	 * @return array<string, mixed>
	 */
	private static function section_row( string $key, array $def ): array {
		$row = [
			'section' => $key,
			'label'   => (string) $def['label'],
			'group'   => (string) $def['group'],
		];
		if ( ! empty( $def['tabs'] ) ) {
			$row['tabs'] = true;
		}
		if ( isset( $def['item'] ) ) {
			$row['item'] = $def['item']['label'];
		}
		if ( isset( $def['read'] ) ) {
			$row['note'] = '只能讀：' . $def['read'];
		}
		$provider = isset( $def['page'] ) ? YSCartEnv::provider_for_page( (string) $def['page'] ) : null;
		if ( null !== $provider ) {
			$row['available'] = $provider['enabled'];
			if ( ! $provider['enabled'] ) {
				$row['note'] = YSCartSettingsLocator::provider_off( $provider, $row['group'] );
			}
		}
		return $row;
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * 讀一個設定區塊。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$own   = self::own( $input );
		if ( null !== $own ) {
			return $own::get( self::key( $input ), YSCartSettingsMap::by_page() );
		}
		$sec = YSCartSettingsLocator::find( $input );
		if ( is_wp_error( $sec ) ) {
			return $sec;
		}
		return $sec['choose'] ? self::items( $sec ) : self::read( $sec, (int) ( $input['max_choices'] ?? 60 ) );
	}

	/**
	 * 有很多筆的區塊沒說是哪一筆：列出有哪些。
	 *
	 * @param array<string, mixed> $sec YSCartSettingsLocator::find() 的結果。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function items( array $sec ) {
		$def  = (array) YSCartSettingsMap::rule( $sec['key'] );
		$rule = $def['item'];
		$note = '這個區塊有很多筆，要帶 item（' . $rule['label'] . '）。';
		$out  = [
			'section' => $sec['key'],
			'label'   => $sec['label'],
			'group'   => $sec['group'],
		];
		if ( isset( $rule['list'] ) ) {
			$items = YSCartAdminSession::with( static fn( YSCartAdminSession $s ) => YSCartSettingsLocator::items( $s, $sec ) );
			if ( is_wp_error( $items ) ) {
				return $items;
			}
			$out['items'] = $items;
			$note        .= [] === $items ? '現在一筆都沒有。' : '';
		} else {
			$note .= YSCartSettingsLocator::item_hint( $rule );
		}
		$out['note'] = $note . ( isset( $def['note'] ) ? ' ' . $def['note'] : '' );
		return $out;
	}

	/**
	 * 讀一張設定表單。
	 *
	 * @param array<string, mixed> $sec YSCartSettingsLocator::find() 的結果。
	 * @param int                  $max 每個欄位最多列幾個選項。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function read( array $sec, int $max ) {
		$page = YSCartAdminSession::with( static fn( YSCartAdminSession $s ) => YSCartSettingsForm::load( $s, $sec ) );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$tabs = $sec['tabs'] ? YSCartSettingsLocator::tabs_in( $page['html'], $sec['page'] ) : [];
		if ( '' !== $sec['tab'] && [] !== $tabs && ! in_array( $sec['tab'], $tabs, true ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "「{$sec['label']}」沒有「{$sec['tab']}」這個分頁。有的是：" . implode( '、', $tabs ) . '。' );
		}
		$kept = YSCartFormMemo::remember( $sec, $page );
		$rows = [];
		foreach ( $page['rows'] as $row => $content ) {
			$rows[] = [
				'row'     => $row,
				'content' => $content,
			];
		}
		$rule = (array) YSCartSettingsMap::rule( $sec['key'] );
		$add  = YSCartSettingsFields::can_add( $page['form'], $sec['key'], $max );
		$note = isset( $rule['read'] ) ? '只能讀：' . $rule['read'] : '要改：要改的欄位放進 yscart-settings-update 的 changes（開關用 true／false，多選與清單用陣列，選項給 value 不是 label），並把這裡讀到的 value 原樣放進 expected。';
		if ( [] !== $add ) {
			$note .= '新增一列：照 can_add 的欄位名，把 __…__ 換成 new1（第二列 new2），不用 expected。';
		}
		if ( [] !== $rows ) {
			$note .= '刪掉一列：remove_rows 放 { row, content }，照 rows 抄。刪掉後，後面的列號碼會往前移，所以同一個區塊要刪又要改的放在同一次送。';
		}
		if ( isset( $rule['closes'] ) && false === ( $page['meta'][ $rule['enable'] ]['value'] ?? null ) ) {
			$note .= "「{$page['meta'][ $rule['enable'] ]['label']}」（{$rule['enable']}）現在是關的：只改別的欄位時，YS CART 儲存後會把這一家整個關掉；要讓它繼續開著，這一格要一起改成 true。";
		}
		if ( ! $kept && ! isset( $rule['read'] ) ) {
			$note = '這次讀到的內容沒有存進 YS MCP 的資料表（內容太大，或資料庫寫不進去），所以現在只能看、不能改這個區塊；請使用者到後台改。';
		}
		$text  = static fn( array $n ): string => mb_substr( $n['text'], 0, 200 );
		$extra = [
			'item'          => $sec['item'],
			'item_title'    => YSCartFormMemo::title( $sec, $page ),
			'tab'           => $sec['tab'],
			'tabs'          => $tabs,
			'rows'          => $rows,
			'can_add'       => $add,
			'variables'     => 'email_template' === $sec['key'] ? YSCartEmailTools::variables( $sec['item'] ) : [],
			'not_filled'    => YSCartSettingsFields::not_filled( $page['meta'] ),
			'page_messages' => array_map( $text, array_slice( YSCartAdmin::notices( $page['html'] ), 0, 5 ) ),
			'callback_urls' => YSCartSettingsLocator::callbacks_in( $page['html'], (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ),
		];
		return [
			'section'  => $sec['key'],
			'label'    => $sec['label'],
			'group'    => $sec['group'],
			'page_url' => YSCartAdminSession::admin_url( $sec['path'] ),
			'fields'   => YSCartSettingsFields::rows( $page['meta'], $max ),
		] + array_filter( $extra, static fn( $one ): bool => '' !== $one && [] !== $one ) + [
			'hash' => YSCartFormOps::hash( $page['form'] ),
			'note' => $note . ( isset( $rule['note'] ) ? ' ' . $rule['note'] : '' ),
		];
	}

	/* ───────────── 改（永遠核准） ───────────── */

	/**
	 * 改設定的驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 改設定的核准單。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_update( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = self::plan( $input );
		$own   = self::own( $input );
		if ( is_wp_error( $plan ) || null !== $own ) {
			return is_wp_error( $plan ) ? $plan : $own::preview( self::key( $input ), $plan );
		}
		$marks = YSCartRowMarks::wanted( $plan );
		return YSCartSettingsCard::build( $plan ) + ( [] !== $marks ? [ YSApprovalPreview::STATE_KEY => [ 'rows' => $marks ] ] : [] );
	}

	/**
	 * 改設定。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = self::plan( $input );
		$own   = self::own( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( null !== $own ) {
			return $own::update( self::key( $input ), $plan, YSCartSettingsMap::by_page() );
		}
		$sec    = $plan['section'];
		$plan  += [ 'marks' => YSCartRowMarks::approved( $plan ) ];
		$result = YSCartAdminSession::with( static fn( YSCartAdminSession $s ) => YSCartSettingsForm::save( $s, $sec, $plan ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$where = 'section=' . $sec['key'] . ( '' !== $sec['tab'] ? '，tab=' . $sec['tab'] : '' ) . ( ! in_array( $sec['item'], [ '', 'new' ], true ) ? '，item=' . $sec['item'] : '' );
		$what  = ( 'new' === $sec['item'] ? '新增一筆「' : '儲存「' ) . $sec['label'] . '」';
		$next  = "請先用 yscart-settings-get（{$where}）讀一次目前的值，比對這次要改的欄位：已經是要的就不用再送；還沒改到的，expected 換成讀到的值再送一次。";
		$read  = YSCartFormOps::read_error( $result['readback'] );
		if ( '' !== $read ) {
			return YSCartFormOps::unread_error( $what, $result['notices'], $read, $next ); // 讀回本身失敗：不是被拒的證據，也沒有證明寫進去了。
		}
		$done = YSCartFormOps::settled( $result, $result['changes'], $result['expected'], $what, $next );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		YSCartFormOps::log( 'YS MCP 修改設定「' . $sec['key'] . '」', [ 'section' => $sec['key'], 'tab' => $sec['tab'], 'item' => $sec['item'], 'fields' => array_values( array_diff( array_map( 'strval', array_keys( $result['changes'] ) ), $done['kept'] ) ) ] );
		YSCartPageCache::site( __( '設定|清快取', 'ys-mcp' ) );
		return array_filter(
			[
				'section'  => $sec['key'],
				'updated'  => true,
				'item'     => $result['created'] ?? $sec['item'],
				'readback' => YSCartFormOps::result( $result['readback'], $done['verified'] ),
				'notices'  => $result['notices'],
				'warnings' => $done['warnings'],
				'note'     => isset( $result['closed'] ) ? YSCartSettingsLocator::provider_off( (array) YSCartEnv::provider_for_page( $sec['page'] ), $sec['group'] ) : '',
			],
			static fn( $one, string $key ): bool => 'notices' === $key || ( '' !== $one && [] !== $one ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/* ───────────── 計畫 ───────────── */

	/**
	 * 改設定的計畫（只讀；驗證、核准單、執行共用）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error 有自己讀寫方式的區塊回那個類別的 plan()；其他回 { section, changes, expected, remove, memo }。
	 */
	private static function plan( array $input ) {
		$changes  = $input['changes'] ?? [];
		$expected = $input['expected'] ?? [];
		$remove   = $input['remove_rows'] ?? [];
		// 0.3.0-beta.12：設定頁的欄位第 1 層一律看危險網址（不給純文字欄位：設定頁的欄位很多、沒有逐欄核過前台怎麼輸出）。
		$ok = [] === $changes && [] !== $remove ? true : YSCartFormOps::check_input( $changes, $expected );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$changes  = (array) $changes;
		$expected = (array) $expected;
		$own      = self::own( $input );
		if ( null !== $own ) {
			return $own::plan( self::key( $input ), $changes, $expected );
		}
		$sec = YSCartSettingsLocator::find( $input );
		if ( is_wp_error( $sec ) ) {
			return $sec;
		}
		$rule = (array) YSCartSettingsMap::rule( $sec['key'] );
		if ( $sec['choose'] ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "「{$sec['label']}」有很多筆，要帶 item（{$rule['item']['label']}）。" );
		}
		if ( isset( $rule['read'] ) ) {
			return new \WP_Error( 'ys_mcp_yscart_field_not_allowed', (string) $rule['read'] );
		}
		$memo = YSCartFormMemo::recall( $sec );
		if ( null === $memo ) {
			return new \WP_Error( 'ys_mcp_yscart_read_first', '這個區塊要先讀過才能改：先用 yscart-settings-get（帶一樣的 section、tab、item）讀一次，再送同樣的內容；已經核准的不用重新核准。' );
		}
		$plan = YSCartSettingsPlan::make( $sec['key'], 'new' === $sec['item'], $changes, $expected, (array) $remove, $memo, YSCartSettingsGuard::hosts() );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( 'advanced_ui' === $sec['key'] ) {
			$why = YSCartSettingsGuard::toggle_scope_error( YSCartEnv::setting( 'admin_shell_wp_chrome_toggle_scope', 'admins' ) );
			if ( null !== $why ) {
				return new \WP_Error( 'ys_mcp_yscart_field_not_allowed', $why );
			}
		}
		return [ 'section' => $sec ] + $plan + [ 'memo' => $memo ];
	}

	/* ───────────── 通用表單讀取 ───────────── */

	/**
	 * 讀一張 YS CART 後台表單的全部欄位（給 AI 看有哪些欄位可改；秘密與憑證遮蔽）。
	 * 1.7.0：訂單與會員表單的顧客個資預設遮蔽，include_pii=true 才回（跟 yscart-order-get 同一套，YSCartFormPii）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function form_get( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$kind  = (string) ( $input['kind'] ?? '' );
		$id    = (int) ( $input['id'] ?? 0 );
		$gone  = 'product' === $kind ? YSCartProductTools::gone( $id ) : ( isset( YSCartRecordTools::KINDS[ $kind ] ) ? YSCartRecordTools::gone( $kind, $id ) : null );
		if ( null !== $gone ) {
			return $gone;
		}
		if ( isset( YSCartRecordTools::KINDS[ $kind ] ) ) {
			$path  = YSCartRecordTools::form_path( $kind, $id, $input );
			$match = [ 'id' => YSCartRecordTools::KINDS[ $kind ]['form'] ];
			$use   = $id > 0 ? 'yscart-promotion-update（或分類、品牌的 save 工具）' : 'yscart-promotion-create（或分類、品牌的 save 工具）';
		} elseif ( 'product' === $kind ) {
			$path  = $id > 0 ? YSCartProductTools::edit_path( $id ) : 'admin.php?page=' . YSCartEnv::PAGE_PRODUCTS . '&action=new';
			$match = YSCartProductTools::MATCH;
			$use   = 'yscart-product-update 的 fields（價格、庫存、狀態、規格有專用工具）';
		} elseif ( 'order' === $kind ) {
			$section = (string) ( $input['section'] ?? 'status' );
			if ( $id <= 0 || ! isset( self::ORDER_FORMS[ $section ] ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', 'kind=order 要給 id（訂單 ID）與 section（' . implode( '、', array_keys( self::ORDER_FORMS ) ) . '）。' );
			}
			$path  = 'admin.php?page=' . YSCartEnv::PAGE_ORDERS . '&action=view&id=' . $id;
			$match = [ 'has_field' => self::ORDER_FORMS[ $section ] ];
			$use   = 'yscart-order-* 工具';
		} elseif ( 'member' === $kind ) {
			if ( $id <= 0 ) {
				return new \WP_Error( 'ys_mcp_invalid_input', 'kind=member 要給 id（會員 ID）。' );
			}
			$path  = 'admin.php?page=' . YSCartEnv::PAGE_MEMBERS . '&action=detail&id=' . $id;
			$match = [ 'has_field' => 'birthday_reason' ];
			$use   = 'yscart-customer-birthday-update';
		} else {
			return new \WP_Error( 'ys_mcp_invalid_input', 'kind 只能是 ' . implode( '、', array_merge( self::FORM_KINDS, array_keys( YSCartRecordTools::KINDS ) ) ) . '。' );
		}
		$res = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $path, $match ) {
				return YSCartAdmin::load_form( $s, $path, $match );
			}
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$form = $res['form'];
		$promo = YSCartPromotionMap::has( $kind );
		if ( $promo ) {
			$kept = YSCartRecordTools::remember( $kind, max( 0, $id ), $res ); // 1.6.0：核准單上的名稱、選項從這裡來。
		} else {
			$kept = $id <= 0 || ! isset( YSCartRecordTools::KINDS[ $kind ] ) || YSCartFormMemo::remember_rows( YSCartRecordTools::section( $kind, $id ), $form );
		}
		$templates = [];
		foreach ( $form->row_templates as $proto ) {
			$templates[] = $proto['name'];
		}
		$fields = YSCartFormOps::fields( $form, null, (int) ( $input['max_choices'] ?? 60 ) );
		$shown  = true === ( $input['include_pii'] ?? false ) ? $fields : YSCartFormPii::mask( $kind, $section ?? '', $fields );
		$hash   = [ 'hash' => YSCartFormOps::hash( $form ) ];
		$note   = '這是 YS CART 後台表單的現況（checkbox 是 true／false，name[] 與多選是陣列）。要改用 ' . $use . '，並把這裡的 value 原樣放進 expected。';
		if ( $shown !== $fields ) {
			$hash = []; // 生日、電話這種短的內容可以從雜湊一個一個試出來。
			$note = '這是 YS CART 後台表單的現況。顧客資料已遮蔽（有 masked 的欄位），遮過的字不是真正的內容，不能寫回去，也不能放進 expected。使用者需要看或要比對現值時，再帶 include_pii=true 重讀（會把個資送給 AI 服務）。要改用 ' . $use . '，不改的欄位不用帶。';
		}
		return [
			'kind'          => $kind,
			'id'            => $id,
			'fields'        => $shown,
		] + $hash + [
			'row_templates' => array_slice( $templates, 0, 80 ),
			'note'          => $note . 'row_templates 是可以新增的列（__i__ 等佔位字換成新索引，例如 new1）。' . ( $kept ? '' : '這次讀到的沒有記下來（資料庫沒有寫進去），' . ( $promo ? '送核准之前要再讀一次。' : '用第幾列當編號的欄位（例如 rules[0] 開頭的）要再讀一次才能改。' ) ),
		];
	}
}
