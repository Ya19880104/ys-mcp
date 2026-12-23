<?php
/**
 * yscart 工具包的共用環境：依賴偵測、權限判斷、個資遮蔽、金額與名稱格式
 *
 * YS CART 不是 WooCommerce：資料在 ys_ec_* 資料表，權限以 YS CART 自己的判斷為準
 * （YSAdminRestAuth 的 manage_options 下限與逐物件 filter、YSMenuRouter 的後台頁面可見性）。
 * 這裡的純函式（遮蔽、金額、雜湊、日期）給自我測試直接呼叫。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSCartEnv {

	/** 支援的最低 YS CART 版本（2.x 資料結構不同，不回追）。 */
	public const MIN_VERSION = '3.0.0';

	/** 後台頁面代稱（YS CART 的選單 slug）。 */
	public const PAGE_PRODUCTS = 'ys-ec-products';
	public const PAGE_ORDERS   = 'ys-ec-orders';
	public const PAGE_MEMBERS  = 'ys-ec-members';
	public const PAGE_INVOICES = 'ys-ec-invoices';

	/**
	 * 已知的 add-on：版本常數 => [ 名稱, 本包為它提供的工具, 沒有工具的原因 ]。
	 */
	private const ADDONS = [
		'YS_CA_VERSION'                 => [ 'ys-cart-content-access', [ 'content-access-packages-list', 'addon-read', 'addon-write', 'settings-get' ], '' ],
		'YS_SMART_SEARCH_VERSION'       => [ 'ys-cart-smart-search', [ 'smart-search-stats', 'addon-read', 'addon-write' ], '清除搜尋紀錄不提供' ],
		'YS_AFF_VERSION'                => [ 'ys-cart-affiliate', [ 'addon-read', 'addon-write' ], '佣金核可駁回、撥款核可已付駁回不提供（動錢）' ],
		'YS_AB_VERSION'                 => [ 'ys-cart-audiobooks', [], '這一版未提供' ],
		'YS_QUICKBUY_VERSION'           => [ 'ys-cart-quickbuy', [], '這一版未提供' ],
		'YS_CART_HCT_VERSION'           => [ 'ys-cart-hct', [ 'settings-get' ], '出貨頁的取號叫車不提供（會建真實託運單）；憑證不回傳不能改' ],
		'YS_MT_VERSION'                 => [ 'ys-cart-multi-temperature', [ 'addon-read', 'addon-write', 'settings-get' ], 'Webhook 設定與測試不提供（含秘密、打外部網址）' ],
		'YS_CART_SHIPPING_DATE_VERSION' => [ 'ys-cart-shipping-date', [ 'settings-get' ], '' ],
		'YS_CART_ECPAY_VERSION'         => [ 'ys-cart-ecpay', [ 'settings-get' ], '只開放非憑證設定；不動錢、不建物流單' ],
		'YS_CART_NEWEBPAY_VERSION'      => [ 'ys-cart-newebpay', [ 'settings-get' ], '只開放非憑證設定；不動錢' ],
		'YS_CART_JKOPAY_VERSION'        => [ 'ys-cart-jkopay', [ 'settings-get' ], '只開放非憑證設定；不動錢' ],
		'YS_CART_PAYNOW_VERSION'        => [ 'ys-cart-paynow', [ 'settings-get' ], '只開放非憑證設定；不動錢、不建物流單' ],
		'YS_GIVEME_EINVOICE_VERSION'    => [ 'ys-cart-giveme-einvoice', [ 'settings-get' ], '只開放非憑證設定；發票開立走 yscart-order-invoice-issue' ],
		'YS_SMILEPAY_VERSION'           => [ 'ys-cart-smilepay-einvoice', [], '這一版未提供設定工具；發票由 invoices-list 讀取' ],
		'YS_CART_BLOCKSY_VERSION'       => [ 'ys-cart-blocksy', [], '主題整合，設定在外觀自訂器' ],
		'YS_CW_VERSION'                 => [ 'ys-cart-watermark', [], '浮水印欄位不開放（product-update 的 fields 只收白名單，拿不準的一律不開放）；請到商品編輯頁設定' ],
		'YS_CWCI_VERSION'               => [ 'ys-cart-woocommerce-import', [], '匯入是一次性維運動作，不給 AI' ],
	];

	/* ───────────── 依賴 ───────────── */

	/** YS CART 3.x 是否在。 */
	public static function available(): bool {
		return defined( 'YS_ECOMMERCE_VERSION' )
			&& version_compare( (string) YS_ECOMMERCE_VERSION, self::MIN_VERSION, '>=' )
			&& class_exists( '\YangSheep\Ecommerce\Models\YSOrder' )
			&& class_exists( '\YangSheep\Ecommerce\Models\YSProduct' );
	}

	/** 內容權限 add-on 是否在。 */
	public static function content_access_available(): bool {
		return defined( 'YS_CA_VERSION' )
			&& class_exists( '\YangSheep\CartContentAccess\Repository\YSPackageRepository' )
			&& class_exists( '\YangSheep\CartContentAccess\Repository\YSProductMapRepository' );
	}

	/** 智慧搜尋 add-on 是否在。 */
	public static function smart_search_available(): bool {
		return defined( 'YS_SMART_SEARCH_VERSION' )
			&& class_exists( '\YangSheep\SmartSearch\Database\YSSsQueryRepository' )
			&& method_exists( '\YangSheep\SmartSearch\Database\YSSsQueryRepository', 'counts' );
	}

	/** 商品寫入（經 YS CART 的商品模型與目錄協調器）可不可以用。 */
	public static function product_writes_available(): bool {
		return method_exists( '\YangSheep\Ecommerce\Models\YSProduct', 'update' )
			&& method_exists( '\YangSheep\Ecommerce\Models\YSProduct', 'take_catalog_failure' )
			&& class_exists( '\YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain' );
	}

	/**
	 * 啟用中的 add-on。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function active_addons(): array {
		$out = [];
		foreach ( self::ADDONS as $constant => [ $name, $tools, $reason ] ) {
			if ( ! defined( $constant ) ) {
				continue;
			}
			$available = [];
			foreach ( $tools as $action ) {
				if ( 'content-access-packages-list' === $action && self::content_access_available() ) {
					$available[] = 'ys-mcp/yscart-' . $action;
				}
				if ( 'smart-search-stats' === $action && self::smart_search_available() ) {
					$available[] = 'ys-mcp/yscart-' . $action;
				}
				if ( ! in_array( $action, [ 'content-access-packages-list', 'smart-search-stats' ], true ) ) {
					$available[] = 'ys-mcp/yscart-' . $action;
				}
			}
			$row = [
				'name'      => $name,
				'version'   => (string) constant( $constant ),
				'mcp_tools' => $available,
			];
			if ( '' !== $reason ) {
				$row['note'] = $reason;
			}
			if ( 'YS_CART_HCT_VERSION' === $constant ) {
				$row['status'] = self::hct_status();
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * 新竹物流 add-on 的可用狀態（只讀它公開的判斷）。
	 *
	 * @return array<string, bool>|null
	 */
	private static function hct_status(): ?array {
		$class = '\YangSheep\YSCartHct\Support\Operability';
		if ( ! class_exists( $class ) ) {
			return null;
		}
		try {
			return [
				'provider_enabled'   => method_exists( $class, 'is_provider_enabled' ) ? (bool) $class::is_provider_enabled() : false,
				'capability_enabled' => method_exists( $class, 'is_capability_enabled' ) ? (bool) $class::is_capability_enabled() : false,
			];
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * 基本權限：manage_options（YS CART 後台 REST 的下限）＋該後台頁面可見性（有 YS MENU 時由它判斷）。
	 *
	 * @param string $page 後台頁面代稱；空字串＝只檢查 manage_options。
	 * @param string $what 做什麼（訊息用）。
	 * @return true|\WP_Error
	 */
	public static function can( string $page, string $what ) {
		$base = YSPermission::cap( 'manage_options', $what );
		if ( true !== $base ) {
			return $base;
		}
		if ( '' === $page ) {
			return true;
		}
		$router = '\YangSheep\Ecommerce\Permission\YSMenuRouter';
		try {
			$ok = class_exists( $router ) && method_exists( $router, 'current_user_can_access_admin_slug' )
				&& true === $router::current_user_can_access_admin_slug( $page );
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		if ( $ok ) {
			return true;
		}
		return new \WP_Error(
			'ys_mcp_forbidden',
			'綁定的 WordPress 帳號在 YS CART 後台看不到「' . self::page_label( $page ) . '」頁面，不能' . $what . '（後台選單權限由 YS CART／YS MENU 設定）。'
		);
	}

	/**
	 * 某個商品：基本權限＋YS CART 的逐商品判斷（filter ys_ec_ai_can_edit_product）。
	 *
	 * @param int    $product_id 商品 ID。
	 * @param string $what       做什麼。
	 * @return true|\WP_Error
	 */
	public static function can_product( int $product_id, string $what ) {
		$base = self::can( self::PAGE_PRODUCTS, $what );
		if ( true !== $base ) {
			return $base;
		}
		if ( $product_id <= 0 ) {
			return new \WP_Error( 'ys_mcp_forbidden', '缺少商品 ID（product_id 要是正整數）。' );
		}
		$auth = '\YangSheep\Ecommerce\Api\Admin\YSAdminRestAuth';
		try {
			$ok = class_exists( $auth ) && method_exists( $auth, 'can_edit_product' ) && true === $auth::can_edit_product( $product_id );
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		return $ok ? true : new \WP_Error( 'ys_mcp_forbidden', "YS CART 不允許綁定的帳號{$what}（商品 #{$product_id}）。" );
	}

	/**
	 * 某張訂單：基本權限＋YS CART 的逐訂單判斷（filter ys_ec_admin_can_edit_order）。
	 *
	 * @param int    $order_id 訂單 ID。
	 * @param string $what     做什麼。
	 * @return true|\WP_Error
	 */
	public static function can_order( int $order_id, string $what ) {
		$base = self::can( self::PAGE_ORDERS, $what );
		if ( true !== $base ) {
			return $base;
		}
		if ( $order_id <= 0 ) {
			return new \WP_Error( 'ys_mcp_forbidden', '缺少訂單 ID（order_id 要是正整數）。' );
		}
		$auth = '\YangSheep\Ecommerce\Api\Admin\YSAdminRestAuth';
		try {
			$ok = class_exists( $auth ) && method_exists( $auth, 'can_edit_order' ) && true === $auth::can_edit_order( $order_id );
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		return $ok ? true : new \WP_Error( 'ys_mcp_forbidden', "YS CART 不允許綁定的帳號{$what}（訂單 #{$order_id}）。" );
	}

	/**
	 * 後台頁面的中文名稱（訊息用）。
	 *
	 * @param string $page 頁面代稱。
	 */
	private static function page_label( string $page ): string {
		$labels = [
			self::PAGE_PRODUCTS => '商品',
			self::PAGE_ORDERS   => '訂單',
			self::PAGE_MEMBERS  => '會員',
			self::PAGE_INVOICES => '電子發票',
		];
		return $labels[ $page ] ?? $page;
	}

	/**
	 * 這個後台頁是不是金流、物流、發票供應商的設定頁，以及供應商有沒有在「金物流管理 → 供應商管理」啟用。
	 *
	 * YS CART 只替已啟用的供應商註冊設定頁（YSAdminMenu 依 YSProviderLifecycleRegistry::enabled_admin_pages()），
	 * 沒啟用時 add-on 雖然是啟用中的外掛，WordPress 打開 admin.php?page=… 仍回 403「沒有權限」。
	 * 唯讀：用 is_provider_enabled( id, manifest, fresh=true )，不觸發 YS CART 讀舊鍵時的一次性搬遷寫入。
	 *
	 * @param string $page 後台頁 slug。
	 * @return array{id: string, name: string, enabled: bool}|null 不是供應商頁（或 YS CART 沒有供應商生命週期）回 null。
	 */
	public static function provider_for_page( string $page ): ?array {
		$registry = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleRegistry';
		$state    = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState';
		if ( '' === $page || ! class_exists( $registry ) || ! class_exists( $state ) || ! method_exists( $registry, 'all' ) || ! method_exists( $state, 'is_provider_enabled' ) ) {
			return null;
		}
		try {
			foreach ( (array) $registry::all() as $id => $manifest ) {
				if ( ! is_array( $manifest ) || ! is_array( $manifest['admin_page'] ?? null ) || $page !== (string) ( $manifest['admin_page']['slug'] ?? '' ) ) {
					continue;
				}
				$id = (string) ( $manifest['id'] ?? $id );
				return [
					'id'      => $id,
					'name'    => (string) ( $manifest['name'] ?? $id ),
					'enabled' => true === (bool) $state::is_provider_enabled( $id, $manifest, true ),
				];
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return null;
	}

	/* ───────────── 個資遮蔽（純函式） ───────────── */

	/**
	 * 姓名留第一個字（與 YS CART 的 YSRedactor::mask_name 同一個寫法）。
	 *
	 * @param mixed $name 姓名。
	 */
	public static function mask_name( $name ): string {
		$name = is_scalar( $name ) ? trim( (string) $name ) : '';
		return '' === $name ? '' : mb_substr( $name, 0, 1, 'UTF-8' ) . '＊＊';
	}

	/**
	 * 電話留後 3 碼；數字不到 4 碼全遮。
	 *
	 * @param mixed $phone 電話。
	 */
	public static function mask_phone( $phone ): string {
		$phone = is_scalar( $phone ) ? trim( (string) $phone ) : '';
		if ( '' === $phone ) {
			return '';
		}
		$digits = (string) preg_replace( '/\D+/', '', $phone );
		return strlen( $digits ) < 4 ? '＊＊＊' : '＊＊＊' . substr( $digits, -3 );
	}

	/**
	 * Email 只留網域（小寫）。
	 *
	 * @param mixed $email Email。
	 */
	public static function mask_email( $email ): string {
		$email = is_scalar( $email ) ? trim( (string) $email ) : '';
		if ( '' === $email ) {
			return '';
		}
		$at = strrpos( $email, '@' );
		if ( false === $at || 0 === $at || $at === strlen( $email ) - 1 ) {
			return '＊＊＊';
		}
		return '＊＊＊@' . strtolower( substr( $email, $at + 1 ) );
	}

	/**
	 * 訪客輸入的搜尋字：Email 遮成網域、8 碼以上的數字串只留後 3 碼（可能是電話、訂單或卡號）。
	 *
	 * @param string $term 搜尋字。
	 */
	public static function mask_search_term( string $term ): string {
		$term = (string) preg_replace_callback(
			'/[A-Za-z0-9._%+\-]+@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})/u',
			static fn( array $m ): string => '＊＊＊@' . strtolower( $m[1] ),
			$term
		);
		return (string) preg_replace_callback(
			'/\d[\d\- ]{6,}\d/u',
			static function ( array $m ): string {
				$digits = (string) preg_replace( '/\D+/', '', $m[0] );
				return strlen( $digits ) >= 8 ? '＊＊＊' . substr( $digits, -3 ) : $m[0];
			},
			$term
		);
	}

	/* ───────────── 幣別（3.0.2） ───────────── */

	/** 商店幣別（YS CART 設定 currency；讀不到回 TWD）。 */
	public static function currency(): string {
		$class = '\YangSheep\Ecommerce\YSEcommerce';
		if ( class_exists( $class ) && method_exists( $class, 'get_instance' ) ) {
			try {
				$value = strtoupper( trim( (string) $class::get_instance()->get_setting( 'currency', 'TWD' ) ) );
				return 1 === preg_match( '/^[A-Z]{3}$/', $value ) ? $value : 'TWD';
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return 'TWD';
	}

	/**
	 * 讀一個 YS CART 設定值（只讀，不開後台連線；驗證與預覽也能用）。讀不到 YS CART 時回 $default。
	 *
	 * @param string $key     設定鍵。
	 * @param string $default 預設值。
	 */
	public static function setting( string $key, string $default = '' ): string {
		$class = '\YangSheep\Ecommerce\YSEcommerce';
		if ( class_exists( $class ) && method_exists( $class, 'get_instance' ) ) {
			try {
				$value = $class::get_instance()->get_setting( $key, $default );
				return is_scalar( $value ) ? (string) $value : $default;
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return $default;
	}

	/**
	 * 後台金額欄可以填到小數幾位（YS CART 3.0.2 YSPriceHelper::input_decimals()：新台幣 0、美元 2，上限 2）。
	 * 3.0.0／3.0.1 沒有這個方法，後台金額一律整數元，回 0。
	 */
	public static function money_decimals(): int {
		$class = '\YangSheep\Ecommerce\Utils\YSPriceHelper';
		if ( class_exists( $class ) && method_exists( $class, 'input_decimals' ) ) {
			try {
				return max( 0, min( 2, (int) $class::input_decimals() ) );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return 0;
	}

	/* ───────────── 格式（純函式） ───────────── */

	/**
	 * 金額一律回字串（DECIMAL 原樣、數字轉兩位小數）；null 或空字串回 null。
	 *
	 * @param mixed $value 金額。
	 */
	public static function money( $value ): ?string {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^-?\d+\.\d{2}$/', $value ) ) {
			return $value;
		}
		return number_format( (float) $value, 2, '.', '' );
	}

	/**
	 * YYYY-MM-DD 而且是真的日期。
	 *
	 * @param mixed $value 日期。
	 */
	public static function valid_date( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return false;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		return false !== $date && $date->format( 'Y-m-d' ) === $value;
	}

	/**
	 * 商品寫入工具的樂觀鎖：只看寫入工具會改、或會影響能不能改的欄位。
	 * 不含庫存與 updated_at：結帳扣庫存會改這兩個，放進來的話熱賣商品永遠寫不進去。
	 *
	 * @param object $product 商品列。
	 */
	public static function product_hash( object $product ): string {
		$money = static fn( $v ): string => null === self::money( $v ) ? '' : (string) self::money( $v );
		$parts = [
			(string) ( $product->type ?? '' ),
			(string) ( $product->description ?? '' ),
			(string) ( $product->short_description ?? '' ),
			$money( $product->price ?? null ),
			$money( $product->sale_price ?? null ),
			(string) ( $product->sale_price_from ?? '' ),
			(string) ( $product->sale_price_to ?? '' ),
		];
		return md5( (string) wp_json_encode( $parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * 付款方式的名稱（使用者 11-22 定案：一律說名稱，不說內部代碼）。
	 *
	 * @param string $id 付款方式代碼。
	 */
	public static function payment_name( string $id ): string {
		if ( '' === $id ) {
			return '';
		}
		$registry = '\YangSheep\Ecommerce\Gateways\YSGatewayRegistry';
		try {
			$gateway = class_exists( $registry ) ? $registry::get( $id ) : null;
			if ( is_object( $gateway ) && method_exists( $gateway, 'get_title' ) ) {
				$title = trim( wp_strip_all_tags( (string) $gateway->get_title() ) );
				if ( '' !== $title ) {
					return $title;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return '（這個付款方式目前沒有啟用，查不到名稱）';
	}

	/**
	 * 運送方式的名稱。
	 *
	 * @param string $id 運送方式代碼。
	 */
	public static function shipping_name( string $id ): string {
		if ( '' === $id ) {
			return '';
		}
		$registry = '\YangSheep\Ecommerce\Shipping\YSShippingRegistry';
		try {
			$method = class_exists( $registry ) ? $registry::get( $id ) : null;
			if ( is_object( $method ) && method_exists( $method, 'get_title' ) ) {
				$title = trim( wp_strip_all_tags( (string) $method->get_title() ) );
				if ( '' !== $title ) {
					return $title;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return '（這個運送方式目前沒有啟用，查不到名稱）';
	}

	/**
	 * 訂單狀態的中文標籤。
	 *
	 * @param string $status 狀態代碼。
	 */
	public static function status_label( string $status ): string {
		try {
			return (string) \YangSheep\Ecommerce\Models\YSOrder::get_status_label( $status );
		} catch ( \Throwable $e ) {
			return $status;
		}
	}

	/* ───────────── 貨到付款、門市自取付款：訂單成立就寫付款時間，錢要到取貨時才收（1.4.9） ───────────── */

	/** 取貨時才收錢的付款方式（YS CART 的 YSDeferredCollection::METHODS；沒有那個類別的版本用這份）。超商取貨付款也是 ys_ec_cod。 */
	private const DEFERRED_METHODS = [ 'ys_ec_cod', 'ys_ec_pickup_onsite' ];

	/** 這種付款方式在這些狀態時錢還沒收到；訂單完成才算收到。 */
	private const AWAITING_STATUSES = [ 'processing', 'awaiting_ship', 'shipped' ];

	/** 還沒收到錢時的字樣（跟 YS CART 後台一樣）。 */
	public const AWAITING_LABEL = '貨到付款，取貨時付款';

	/**
	 * 是不是取貨時才收錢的訂單（貨到付款、超商取貨付款、門市自取付款）。
	 *
	 * @param object $order 訂單。
	 */
	public static function is_deferred( object $order ): bool {
		$class = '\YangSheep\Ecommerce\Services\Payment\YSDeferredCollection';
		try {
			if ( class_exists( $class ) && is_callable( [ $class, 'method_of' ] ) ) {
				return null !== $class::method_of( $order );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return in_array( (string) ( $order->payment_method ?? '' ), self::DEFERRED_METHODS, true ) || in_array( (string) ( $order->gateway_id ?? '' ), self::DEFERRED_METHODS, true );
	}

	/**
	 * 取貨時才收錢、而且還沒收到（處理中、待出貨、已出貨）。
	 *
	 * @param object $order 訂單。
	 */
	public static function awaiting_collection( object $order ): bool {
		return in_array( (string) ( $order->status ?? '' ), self::AWAITING_STATUSES, true ) && self::is_deferred( $order );
	}

	/**
	 * 這張訂單的狀態字樣：貨到付款的「處理中」不寫成「已付款」（跟 YS CART 後台一樣）。
	 *
	 * @param object      $order  訂單。
	 * @param string|null $status 要顯示的狀態（預設訂單現在的狀態）。
	 */
	public static function order_status_label( object $order, ?string $status = null ): string {
		$status = $status ?? (string) ( $order->status ?? '' );
		return 'processing' === $status && self::is_deferred( $order ) ? self::AWAITING_LABEL : self::status_label( $status );
	}

	/**
	 * 付款時間要怎麼看（貨到付款還沒收到錢時才有字）。
	 *
	 * @param object $order 訂單。
	 */
	public static function payment_note( object $order ): string {
		return self::awaiting_collection( $order ) ? '取貨時才收錢的訂單，現在還沒收到錢；paid_at 是訂單成立的時間，不是收款時間。訂單完成才算收到。' : '';
	}

	/**
	 * 付款顯示狀態（「付款確認中」等，與後台列表同一個判斷）；載入不到就回 null。
	 *
	 * @param object        $order 訂單列。
	 * @param callable|null $probe 對帳器探針（列表迴圈共用一個）。
	 */
	public static function payment_display( object $order, ?callable $probe = null ): ?string {
		if ( self::awaiting_collection( $order ) ) {
			return self::AWAITING_LABEL; // 1.4.9。
		}
		$class = '\YangSheep\Ecommerce\Services\Payment\YSPaymentConfirmingState';
		if ( ! class_exists( $class ) || ! method_exists( $class, 'display_for_order' ) || ! method_exists( $class, 'admin_label' ) ) {
			return null;
		}
		try {
			return (string) $class::admin_label( $class::display_for_order( $order, $probe ), (string) ( $order->status ?? '' ) );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** 付款確認中判斷用的對帳器探針（列表用一個就好）。 */
	public static function payment_probe(): ?callable {
		$class = '\YangSheep\Ecommerce\Services\Payment\YSPaymentConfirmingState';
		try {
			return class_exists( $class ) && method_exists( $class, 'reconciler_probe' ) ? $class::reconciler_probe() : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * 分頁參數（預設 1／20、上限依工具）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @param int                  $max   每頁上限。
	 * @return array{0: int, 1: int}
	 */
	public static function paging( array $input, int $max ): array {
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		$per_page = (int) ( $input['per_page'] ?? 20 );
		$per_page = max( 1, min( $max, $per_page ) );
		return [ $page, $per_page ];
	}
}
