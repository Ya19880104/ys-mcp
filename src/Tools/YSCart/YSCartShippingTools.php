<?php
/**
 * yscart：自訂物流（物流設置 → 自訂物流）的讀取與整份更新（YS CART 3.0.x；3.0.2 起美元運費可到分）
 *
 * 讀：YSShippingAdmin::get_custom_shipping_methods()（後台列表看到的那份，已正規化）。
 * 寫：YS CART 後台 REST POST /admin/shipping/custom-methods（YSShippingAdminController::save_custom_methods，後台「儲存自訂物流」
 *     按鈕用的同一個端點）：整份清單取代，帶 id 的列保留身分，沒帶 id 的是新列（YS CART 配發 custom_* id）。
 *     id、金額由 YS CART 嚴格驗證（YSShippingAdmin::save_custom_shipping_methods）；這裡先照同一套規則擋一次，預覽才準。
 *
 * 安全規則：
 * - 運費與免運門檻會立刻改變結帳金額＝改價：永遠要管理員核准，預覽逐列列出改前改後。
 * - 樂觀鎖：expected_hash（custom-shipping-list 回傳）；執行時重讀，不同就拒絕。
 * - 每個現有的物流方式都要出現在 methods（以 id）或明列在 delete；不認得的 id、重複的 id 一律拒絕，避免整份取代時誤刪。
 * - 後台列表看不到的列（已知事項：美元商店設過小數運費、切回新台幣後那一列會從後台列表消失）：整份送出會把它刪掉，一律擋下，
 *   請店家照 YS CART 說明處理後再改。
 * - 金額位數照商店幣別（YSCartEnv::money_decimals()）：新台幣整數元、美元到分。
 * - 這裡只改自訂物流；啟用哪些運送方式、內建物流的運費在 settings-update 的 shipping_enabled 區塊。
 * - 名稱與說明（0.4.0 合併主線 0.3.0-beta.12）：先跑主線 YSHtmlGuard::check_value()（不靠 sanitize_text_field 默默拿掉）：
 *   HTML、事件屬性、逃出引號的寫法拒收（ys_mcp_unsafe_html，錯誤帶 details），現有那一列本來就有的只警告（舊值＝同一個 id 現在的值，新列沒有）。
 *   兩欄是純文字（TEXT_PATHS，不看危險網址），依據見常數。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Security\YSHtmlGuard;

defined( 'ABSPATH' ) || exit;

final class YSCartShippingTools {

	/** 物流設置頁。 */
	public const PAGE = 'ys-ec-shipping';

	/** 一次最多幾筆自訂物流。 */
	public const MAX_METHODS = 50;

	/** 名稱與說明長度上限。 */
	private const MAX_NAME        = 100;
	private const MAX_DESCRIPTION = 500;

	/**
	 * 0.4.0 合併主線：名稱與說明是純文字（YSHtmlGuard::check_value 的純文字路徑：不看危險網址，HTML、事件屬性、逃出引號照查）。
	 * 依據（測試站，YS CART 3.0.2）：YSPaymentShippingBootstrap 註冊自訂物流時兩欄都過 sanitize_text_field()；
	 * 結帳頁 templates/checkout/shipping-cards.php:165、:169 用 esc_html() 輸出名稱與說明；前台 SDK
	 * assets/js/frontend/ys-ec-storefront-sdk.js:1893、:2049 用 escapeHtml()。沒有放進網址（href、src）的地方。
	 */
	private const TEXT_PATHS = [ [ 'name' ], [ 'description' ] ];

	/** YS CART 的自訂物流 id 規則（YSShippingAdmin::normalize_custom_shipping_id）。 */
	private const ID_PATTERN = '/^custom_(?:[a-z0-9_-]|%[0-9a-f]{2})+$/D';

	/** 這個站的 YS CART 有沒有自訂物流的讀寫介面。 */
	public static function available(): bool {
		$admin = '\YangSheep\Ecommerce\Admin\YSShippingAdmin';
		return class_exists( $admin ) && method_exists( $admin, 'get_custom_shipping_methods' ) && method_exists( $admin, 'save_custom_shipping_methods' );
	}

	/**
	 * 權限：manage_options＋物流設置頁看得到。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can( $input = null ) {
		unset( $input );
		return YSCartEnv::can( self::PAGE, '管理自訂物流' );
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * 列出自訂物流。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_custom( $input = null ) {
		unset( $input );
		$current = self::current();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$out = [
			'methods'  => array_map( [ self::class, 'show_row' ], $current['methods'] ),
			'currency' => YSCartEnv::currency(),
			'decimals' => YSCartEnv::money_decimals(),
			'hash'     => self::hash( $current['methods'] ),
			'note'     => '要改用 yscart-custom-shipping-update：methods 是改完後的整份清單（照這裡的順序；現有的列帶 id，只放要改的欄位，其他照舊），刪除要把 id 放進 delete，新的列不帶 id；expected_hash 放這裡的 hash。運費與免運門檻 0＝免運費／不設門檻。',
		];
		$hidden = self::hidden_count( $current['raw'], $current['methods'] );
		if ( $hidden > 0 ) {
			$out['warning'] = self::hidden_text( $hidden );
		}
		return $out;
	}

	/* ───────────── 寫（永遠核准） ───────────── */

	/**
	 * 驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_custom_update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 預覽：逐列改前 → 改後、新增、刪除。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_custom_update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$rows    = [];
		$before  = [];
		$changed = 0;
		foreach ( $plan['current'] as $row ) {
			$before[ (string) $row['id'] ] = self::show_row( $row );
		}
		foreach ( $plan['methods'] as $row ) {
			$now = self::show_row( $row );
			if ( ! isset( $row['id'] ) ) {
				$rows[] = [
					'label' => __( '新增', 'ys-mcp' ),
					'value' => self::row_text( $now ),
					'tone'  => 'warning',
				];
				++$changed;
				continue;
			}
			$old  = $before[ (string) $row['id'] ] ?? null;
			$same = null !== $old && self::row_text( $old ) === self::row_text( $now );
			$rows[] = [
				'label' => (string) $row['id'],
				'value' => $same ? sprintf( /* translators: %s: 內容 */ __( '%s（不變）', 'ys-mcp' ), self::row_text( $now ) ) : self::row_text( (array) $old ) . ' → ' . self::row_text( $now ),
				'tone'  => $same ? 'normal' : 'warning',
			];
			$changed += $same ? 0 : 1;
		}
		foreach ( $plan['deleted'] as $id ) {
			$rows[] = [
				'label' => __( '刪除', 'ys-mcp' ),
				'value' => isset( $before[ $id ] ) ? self::row_text( $before[ $id ] ) : $id,
				'tone'  => 'danger',
			];
			++$changed;
		}
		$currency = YSCartEnv::currency();
		return [
			'summary'  => sprintf( /* translators: 1: 幾筆有變 2: 總共幾筆 */ __( '修改自訂物流：%1$d 筆變動（共 %2$d 筆）', 'ys-mcp' ), $changed, count( $plan['methods'] ) ),
			'rows'     => $rows,
			'warnings' => array_merge(
				[
					sprintf( /* translators: %s: 幣別 */ __( '運費與免運門檻會立刻改變顧客結帳時付的金額（%s）。', 'ys-mcp' ), $currency ),
					__( 'YS CART 3.0.2 起非新台幣商店不列貨到付款；切換幣別前，自訂物流的運費與免運門檻請用整數（小數運費在切回新台幣後會從後台列表消失）。', 'ys-mcp' ),
				],
				(array) ( $plan['warnings'] ?? [] ),
				[ __( '執行時會重讀自訂物流，和 expected_hash 不同就不送出。', 'ys-mcp' ) ]
			),
		];
	}

	/**
	 * 整份更新。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function custom_update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$res = YSCartRest::call( 'POST', '/admin/shipping/custom-methods', [ 'methods' => $plan['methods'] ] );
		if ( ! $res['ok'] ) {
			return YSCartRest::error( $res, '儲存自訂物流' );
		}
		$after = self::current();
		if ( is_wp_error( $after ) ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 回報已儲存，但讀回自訂物流失敗：' . $after->get_error_message() . ' 請先用 yscart-custom-shipping-list 讀，比對：已經是要的就不用再送；不是的話用新的 hash 再送一次。' );
		}
		$warnings = array_values( (array) ( $plan['warnings'] ?? [] ) );
		if ( count( $after['methods'] ) !== count( $plan['methods'] ) ) {
			$warnings[] = '讀回的筆數（' . count( $after['methods'] ) . '）和送出的（' . count( $plan['methods'] ) . '）不同，請用 yscart-custom-shipping-list 確認。';
		}
		YSCartFormOps::log(
			'YS MCP 修改自訂物流',
			[
				'before'  => array_map( [ self::class, 'show_row' ], $plan['current'] ),
				'after'   => array_map( [ self::class, 'show_row' ], $after['methods'] ),
				'deleted' => $plan['deleted'],
			]
		);
		YSCartPageCache::site( __( '自訂物流|清快取', 'ys-mcp' ) );
		return [
			'updated'  => true,
			'methods'  => array_map( [ self::class, 'show_row' ], $after['methods'] ),
			'hash'     => self::hash( $after['methods'] ),
			'message'  => $res['message'],
			'warnings' => $warnings,
		];
	}

	/* ───────────── 純函式（公開給自我測試） ───────────── */

	/**
	 * 整份清單計畫。
	 *
	 * @param array<int, array<string, mixed>> $current  目前的列（get_custom_shipping_methods）。
	 * @param mixed                            $methods  改完後的整份清單（現有列帶 id，只放要改的欄位）。
	 * @param mixed                            $delete   要刪的 id。
	 * @param int                              $decimals 金額位數。
	 * @return array{methods: array<int, array<string, mixed>>, deleted: string[], warnings: string[]}|\WP_Error
	 */
	public static function plan_custom( array $current, $methods, $delete, int $decimals ) {
		if ( ! is_array( $methods ) || ! array_is_list( $methods ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'methods 要是陣列（改完後的整份自訂物流清單）。' );
		}
		if ( count( $methods ) > self::MAX_METHODS ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '自訂物流一次最多 ' . self::MAX_METHODS . ' 筆。' );
		}
		$delete = null === $delete ? [] : $delete;
		if ( ! is_array( $delete ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'delete 要是 id 陣列。' );
		}
		$by_id = [];
		foreach ( $current as $row ) {
			$by_id[ (string) ( $row['id'] ?? '' ) ] = $row;
		}
		$deleted = [];
		foreach ( $delete as $id ) {
			$id = is_string( $id ) ? $id : '';
			if ( ! isset( $by_id[ $id ] ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', 'delete 裡有不是現有自訂物流的 id：' . mb_substr( (string) $id, 0, 80 ) . '（用 yscart-custom-shipping-list 查）。' );
			}
			$deleted[ $id ] = true;
		}
		$out      = [];
		$seen     = [];
		$warnings = [];
		foreach ( $methods as $i => $m ) {
			$n = $i + 1;
			if ( ! is_array( $m ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "methods 第 {$n} 筆要是物件。" );
			}
			$extra = array_diff( array_keys( $m ), [ 'id', 'name', 'description', 'base_cost', 'free_threshold', 'enabled' ] );
			if ( [] !== $extra ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "methods 第 {$n} 筆有不認得的欄位：" . implode( '、', array_slice( array_map( 'strval', $extra ), 0, 5 ) ) . '（只收 id、name、description、base_cost、free_threshold、enabled）。' );
			}
			$base = [];
			if ( array_key_exists( 'id', $m ) && null !== $m['id'] && '' !== $m['id'] ) {
				$id = is_string( $m['id'] ) ? $m['id'] : '';
				if ( 1 !== preg_match( self::ID_PATTERN, $id ) || ! isset( $by_id[ $id ] ) ) {
					return new \WP_Error( 'ys_mcp_invalid_input', "methods 第 {$n} 筆的 id 不是現有的自訂物流：" . mb_substr( (string) $id, 0, 80 ) . '（新的列不要帶 id）。' );
				}
				if ( isset( $seen[ $id ] ) ) {
					return new \WP_Error( 'ys_mcp_invalid_input', "methods 裡 {$id} 出現了兩次。" );
				}
				if ( isset( $deleted[ $id ] ) ) {
					return new \WP_Error( 'ys_mcp_invalid_input', "{$id} 同時在 methods 和 delete 裡。" );
				}
				$seen[ $id ] = true;
				$base        = $by_id[ $id ];
			}
			// 0.4.0-beta.1：名稱、說明一定要是字串（陣列、null、數字經 (string) 會變成 "Array"、空字串或數字字串）。
			foreach ( [ 'name' => '名稱', 'description' => '說明' ] as $field => $label ) {
				if ( array_key_exists( $field, $m ) && ! is_string( $m[ $field ] ) ) {
					return new \WP_Error( 'ys_mcp_invalid_input', "methods 第 {$n} 筆的{$label}（{$field}）要是字串。" );
				}
			}
			// 0.4.0 合併主線：名稱、說明先跑 YSHtmlGuard（舊值＝同一個 id 現在的值；新列沒有舊值）。
			$texts = array_intersect_key( $m, [ 'name' => true, 'description' => true ] );
			if ( [] !== $texts ) {
				$olds  = [] === $base ? null : array_intersect_key( [ 'name' => (string) ( $base['name'] ?? '' ), 'description' => (string) ( $base['description'] ?? '' ) ], $texts );
				$guard = YSHtmlGuard::check_value( $texts, $olds, "methods 第 {$n} 筆", false, 1, self::TEXT_PATHS );
				if ( is_wp_error( $guard ) ) {
					return $guard;
				}
				$warnings = array_merge( $warnings, $guard );
			}
			$name = array_key_exists( 'name', $m ) ? sanitize_text_field( (string) $m['name'] ) : (string) ( $base['name'] ?? '' );
			if ( '' === $name ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "methods 第 {$n} 筆的名稱不能空白（新的列一定要給 name）。" );
			}
			if ( mb_strlen( $name ) > self::MAX_NAME ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "methods 第 {$n} 筆的名稱太長（上限 " . self::MAX_NAME . ' 字）。' );
			}
			$desc = array_key_exists( 'description', $m ) ? sanitize_text_field( (string) $m['description'] ) : (string) ( $base['description'] ?? '' );
			if ( mb_strlen( $desc ) > self::MAX_DESCRIPTION ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "methods 第 {$n} 筆的說明太長（上限 " . self::MAX_DESCRIPTION . ' 字）。' );
			}
			$row = [];
			if ( [] !== $base ) {
				$row['id'] = (string) $base['id'];
			}
			$row['name']        = $name;
			$row['description'] = $desc;
			foreach ( [ 'base_cost' => '運費', 'free_threshold' => '免運門檻' ] as $field => $label ) {
				$value = array_key_exists( $field, $m ) ? $m[ $field ] : ( $base[ $field ] ?? 0 );
				$money = YSCartWriteTools::parse_amount( $value, "第 {$n} 筆的{$label}", $decimals );
				if ( is_wp_error( $money ) ) {
					return $money;
				}
				$row[ $field ] = self::amount_text( $money, $decimals );
			}
			$row['enabled'] = array_key_exists( 'enabled', $m ) ? ( YSCartForm::truthy( $m['enabled'] ) ? 1 : 0 ) : ( ! empty( $base['enabled'] ) ? 1 : 0 );
			$out[]          = $row;
		}
		$missing = array_diff( array_keys( $by_id ), array_keys( $seen ), array_keys( $deleted ) );
		if ( [] !== $missing ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '這些現有的自訂物流沒有出現在 methods、也沒有列在 delete：' . implode( '、', array_slice( $missing, 0, 10 ) ) . '。整份取代時沒列到的會被刪掉，請明確放進 methods（保留）或 delete（刪除）。' );
		}
		return [
			'methods'  => $out,
			'deleted'  => array_keys( $deleted ),
			'warnings' => $warnings,
		];
	}

	/**
	 * 設定表裡存的列數，比後台列表看得到的多幾列（純函式）。
	 *
	 * @param array<int, mixed>                $raw        設定表原始 JSON 解出來的列。
	 * @param array<int, array<string, mixed>> $normalized 後台列表的列。
	 */
	public static function hidden_count( array $raw, array $normalized ): int {
		$named = array_filter( $raw, static fn( $r ) => is_array( $r ) && '' !== trim( (string) ( $r['name'] ?? $r['title'] ?? '' ) ) );
		return max( 0, count( $named ) - count( $normalized ) );
	}

	/**
	 * 有看不到的列就擋（純函式）。
	 *
	 * @param array<int, mixed>                $raw        原始列。
	 * @param array<int, array<string, mixed>> $normalized 後台列表的列。
	 */
	public static function check_hidden( array $raw, array $normalized ): ?\WP_Error {
		$hidden = self::hidden_count( $raw, $normalized );
		return $hidden > 0 ? new \WP_Error( 'ys_mcp_yscart_custom_shipping_hidden', self::hidden_text( $hidden ) ) : null;
	}

	/**
	 * 清單雜湊（樂觀鎖；純函式）。
	 *
	 * @param array<int, array<string, mixed>> $methods 列。
	 */
	public static function hash( array $methods ): string {
		$norm = [];
		foreach ( $methods as $m ) {
			$norm[] = [
				(string) ( $m['id'] ?? '' ),
				(string) ( $m['name'] ?? '' ),
				(string) ( $m['description'] ?? '' ),
				(string) ( YSCartEnv::money( $m['base_cost'] ?? 0 ) ?? '0.00' ),
				(string) ( YSCartEnv::money( $m['free_threshold'] ?? 0 ) ?? '0.00' ),
				! empty( $m['enabled'] ) ? 1 : 0,
			];
		}
		return md5( (string) wp_json_encode( $norm ) );
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 計畫（驗證、預覽、執行共用；只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan( array $input ) {
		$current = self::current();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$hidden = self::check_hidden( $current['raw'], $current['methods'] );
		if ( null !== $hidden ) {
			return $hidden;
		}
		$expected = (string) ( $input['expected_hash'] ?? '' );
		if ( '' === $expected ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '要帶 expected_hash（yscart-custom-shipping-list 回傳的 hash）。' );
		}
		if ( ! hash_equals( self::hash( $current['methods'] ), $expected ) ) {
			return new \WP_Error( 'ys_mcp_conflict', '自訂物流在讀取之後被改過（hash 不同），請重新用 yscart-custom-shipping-list 讀取後再改。' );
		}
		$plan = self::plan_custom( $current['methods'], $input['methods'] ?? null, $input['delete'] ?? [], YSCartEnv::money_decimals() );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$plan['current'] = $current['methods'];
		return $plan;
	}

	/**
	 * 讀自訂物流時 YS CART 丟出的例外：原始訊息可能帶表名、SQL 或資料內容，
	 * 只寫進伺服器的 error_log（和 YSCartRest 的 REST 例外同一種做法），回給 AI 的是固定文字。
	 *
	 * @param \Throwable $e 例外。
	 */
	public static function read_exception( \Throwable $e ): \WP_Error {
		return \YangSheep\MCP\Security\YSErrorSanitizer::from_exception( 'ys_mcp_yscart_uncertain', '讀取自訂物流時 YS CART 丟出例外，這次沒有讀到自訂物流（例外的內容記在伺服器的錯誤紀錄）。請再用 yscart-custom-shipping-list 讀一次；一直出現請網站管理員看伺服器的錯誤紀錄。', '讀取 YS CART 自訂物流', $e );
	}

	/**
	 * 設定表裡的自訂物流原始資料讀不到（資料庫回了錯誤）：看不到後台列表以外的列，整份取代就不送。
	 */
	public static function raw_read_failed(): \WP_Error {
		return new \WP_Error( 'ys_mcp_yscart_uncertain', '讀 YS CART 設定表裡的自訂物流原始資料時資料庫回了錯誤，看不到後台列表以外的列；整份取代要先知道這些列，讀不到時不送出修改。請再用 yscart-custom-shipping-list 讀一次；一直出現請網站管理員檢查資料庫。' );
	}

	/**
	 * 目前的自訂物流：後台列表那份（正規化後）與設定表原始列（找看不到的列）。
	 *
	 * @return array{methods: array<int, array<string, mixed>>, raw: array<int, mixed>}|\WP_Error
	 */
	private static function current() {
		if ( ! self::available() ) {
			return new \WP_Error( 'ys_mcp_yscart_unavailable', '這個站的 YS CART 沒有自訂物流的讀寫介面。' );
		}
		$admin = '\YangSheep\Ecommerce\Admin\YSShippingAdmin';
		try {
			$methods = array_values( (array) $admin::get_custom_shipping_methods() );
		} catch ( \Throwable $e ) {
			return self::read_exception( $e );
		}
		global $wpdb;
		$prefix = defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) ? (string) YS_ECOMMERCE_TABLE_PREFIX : 'ys_ec_';
		$table  = $wpdb->prefix . $prefix . 'settings';
		$json   = $wpdb->get_var( $wpdb->prepare( "SELECT setting_value FROM {$table} WHERE setting_key = %s", 'ys_ec_custom_shipping_methods' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( '' !== (string) $wpdb->last_error ) {
			return self::raw_read_failed();
		}
		$raw = null === $json ? [] : json_decode( (string) $json, true );
		return [
			'methods' => array_map( static fn( $m ) => (array) $m, $methods ),
			'raw'     => is_array( $raw ) ? array_values( $raw ) : [],
		];
	}

	/**
	 * 顯示用的一列。
	 *
	 * @param array<string, mixed> $row 列。
	 * @return array<string, mixed>
	 */
	private static function show_row( array $row ): array {
		$out = [];
		if ( isset( $row['id'] ) ) {
			$out['id'] = (string) $row['id'];
		}
		$out['name']           = (string) ( $row['name'] ?? '' );
		$out['description']    = (string) ( $row['description'] ?? '' );
		$out['base_cost']      = (string) ( YSCartEnv::money( $row['base_cost'] ?? 0 ) ?? '0.00' );
		$out['free_threshold'] = (string) ( YSCartEnv::money( $row['free_threshold'] ?? 0 ) ?? '0.00' );
		$out['enabled']        = ! empty( $row['enabled'] );
		return $out;
	}

	/**
	 * 預覽用的一行。
	 *
	 * @param array<string, mixed> $row show_row()。
	 */
	private static function row_text( array $row ): string {
		if ( [] === $row ) {
			return __( '（無）', 'ys-mcp' );
		}
		$on = ! empty( $row['enabled'] );
		if ( (float) ( $row['free_threshold'] ?? 0 ) > 0 ) {
			$text = $on ? /* translators: 1: 名稱 2: 運費 3: 免運門檻 */ __( '%1$s：運費 %2$s，滿 %3$s 免運，啟用', 'ys-mcp' ) : /* translators: 1: 名稱 2: 運費 3: 免運門檻 */ __( '%1$s：運費 %2$s，滿 %3$s 免運，停用', 'ys-mcp' );
		} else {
			$text = $on ? /* translators: 1: 名稱 2: 運費 */ __( '%1$s：運費 %2$s，不設免運門檻，啟用', 'ys-mcp' ) : /* translators: 1: 名稱 2: 運費 */ __( '%1$s：運費 %2$s，不設免運門檻，停用', 'ys-mcp' );
		}
		$text = sprintf( $text, (string) ( $row['name'] ?? '' ), $row['base_cost'] ?? '0.00', $row['free_threshold'] ?? '' );
		$note = mb_substr( (string) ( $row['description'] ?? '' ), 0, 60 );
		return '' !== $note ? sprintf( /* translators: 1: 名稱、運費 2: 說明 */ __( '%1$s，說明「%2$s」', 'ys-mcp' ), $text, $note ) : $text;
	}

	/**
	 * 送給 YS CART 的金額字串：新台幣送整數字串（YS CART 嚴格只收 0 或不帶前導 0 的整數），有小數位的幣別送兩位小數字串。
	 *
	 * @param string $money    parse_amount() 的 DECIMAL 字串。
	 * @param int    $decimals 位數。
	 */
	private static function amount_text( string $money, int $decimals ): string {
		if ( 0 === $decimals ) {
			return (string) (int) round( (float) $money );
		}
		return $money;
	}

	/**
	 * 看不到的列的說明。
	 *
	 * @param int $hidden 幾列。
	 */
	private static function hidden_text( int $hidden ): string {
		return 'YS CART 設定裡有 ' . $hidden . ' 筆自訂物流在後台列表看不到（已知事項：美元商店設過小數運費或免運門檻、切回新台幣後會消失）。整份送出會把它們刪掉，所以這次不處理。'
			. '請網站管理員照 YS CART 3.0.2 說明：在暫停接單時切回美元、刪除該物流方式並儲存，再切回新台幣；需要的話用整數運費重新建立。';
	}
}
