<?php
/**
 * yscart add-on 工具（v0.2 W2）：addon-read（唯讀）、addon-write（白名單動作，永遠核准）
 *
 * 全部走 add-on 自己的後台 REST（namespace ys-ecommerce-headless/v1，經 YSCartRest 以綁定帳號身分 rest_do_request，
 * add-on 的權限回呼、驗證、鎖照常跑）。偵測到 add-on 才開放對應動作。
 *
 * 不提供（動錢或打外部服務）：分潤佣金核可／駁回、撥款核可／標記已付／駁回；智慧搜尋清除搜尋紀錄；
 * 多溫層 Webhook 設定與測試（含秘密、會打外部網址）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartAddonTools {

	/** 唯讀動作：action => [ add-on 常數, 路由（{id}、{key} 會被換掉）, 說明 ]。 */
	public const READ = [
		'affiliate.overview'          => [ 'YS_AFF_VERSION', '/admin/affiliate/overview', '分潤總覽' ],
		'affiliate.settings'          => [ 'YS_AFF_VERSION', '/admin/affiliate/settings', '分潤設定' ],
		'affiliate.affiliates'        => [ 'YS_AFF_VERSION', '/admin/affiliate/affiliates', '分潤主列表' ],
		'affiliate.affiliate'         => [ 'YS_AFF_VERSION', '/admin/affiliate/affiliates/{id}', '一位分潤主' ],
		'affiliate.commissions'       => [ 'YS_AFF_VERSION', '/admin/affiliate/commissions', '佣金列表（唯讀）' ],
		'affiliate.payouts'           => [ 'YS_AFF_VERSION', '/admin/affiliate/payouts', '撥款列表（唯讀）' ],
		'affiliate.rules'             => [ 'YS_AFF_VERSION', '/admin/affiliate/rules', '分潤規則' ],
		'affiliate.onepage_stores'    => [ 'YS_AFF_VERSION', '/admin/affiliate/onepage-stores', '一頁商店列表' ],
		'affiliate.onepage_store'     => [ 'YS_AFF_VERSION', '/admin/affiliate/onepage-stores/{id}', '一個一頁商店' ],
		'affiliate.onepage_report'    => [ 'YS_AFF_VERSION', '/admin/affiliate/onepage-stores/{id}/report', '一頁商店報表' ],
		'affiliate.landings'          => [ 'YS_AFF_VERSION', '/admin/affiliate/landings', '導購頁列表' ],
		'affiliate.landing'           => [ 'YS_AFF_VERSION', '/admin/affiliate/landings/{id}', '一個導購頁' ],
		'affiliate.landing_report'    => [ 'YS_AFF_VERSION', '/admin/affiliate/landings/{id}/report', '導購頁報表' ],
		'smart_search.overview'       => [ 'YS_SMART_SEARCH_VERSION', '/admin/smart-search/overview', '智慧搜尋總覽' ],
		'smart_search.keywords'       => [ 'YS_SMART_SEARCH_VERSION', '/admin/smart-search/keywords', '熱門關鍵字' ],
		'smart_search.settings'       => [ 'YS_SMART_SEARCH_VERSION', '/admin/smart-search/settings', '智慧搜尋設定' ],
		'content_access.packages'     => [ 'YS_CA_VERSION', '/admin/content-access/packages', '內容權限方案' ],
		'content_access.product_maps' => [ 'YS_CA_VERSION', '/admin/content-access/product-maps', '方案與商品對應' ],
		'content_access.rules'        => [ 'YS_CA_VERSION', '/admin/content-access/rules', '內容權限規則' ],
		'content_access.grants'       => [ 'YS_CA_VERSION', '/admin/content-access/grants', '已授權列表' ],
		'mt.layers'                   => [ 'YS_MT_VERSION', '/admin/multi-temperature/layers', '溫層列表' ],
		'mt.category_preview'         => [ 'YS_MT_VERSION', '/admin/multi-temperature/categories/{id}/preview', '分類指派溫層前的影響預覽' ],
	];

	/** 寫入動作：action => [ add-on 常數, 方法, 路由, 說明, 讀現值的路由（預覽用，可空）]。 */
	public const WRITE = [
		'affiliate.settings_update'          => [ 'YS_AFF_VERSION', 'PATCH', '/admin/affiliate/settings', '改分潤設定', '/admin/affiliate/settings' ],
		'affiliate.affiliate_create'         => [ 'YS_AFF_VERSION', 'POST', '/admin/affiliate/affiliates', '新增分潤主', '' ],
		'affiliate.affiliate_update'         => [ 'YS_AFF_VERSION', 'PATCH', '/admin/affiliate/affiliates/{id}', '改分潤主', '/admin/affiliate/affiliates/{id}' ],
		'affiliate.affiliate_delete'         => [ 'YS_AFF_VERSION', 'DELETE', '/admin/affiliate/affiliates/{id}', '刪除分潤主', '/admin/affiliate/affiliates/{id}' ],
		'affiliate.rule_create'              => [ 'YS_AFF_VERSION', 'POST', '/admin/affiliate/rules', '新增分潤規則', '' ],
		'affiliate.rule_update'              => [ 'YS_AFF_VERSION', 'PATCH', '/admin/affiliate/rules/{id}', '改分潤規則', '' ],
		'affiliate.rule_delete'              => [ 'YS_AFF_VERSION', 'DELETE', '/admin/affiliate/rules/{id}', '刪除分潤規則', '' ],
		'affiliate.onepage_create'           => [ 'YS_AFF_VERSION', 'POST', '/admin/affiliate/onepage-stores', '新增一頁商店', '' ],
		'affiliate.onepage_update'           => [ 'YS_AFF_VERSION', 'PATCH', '/admin/affiliate/onepage-stores/{id}', '改一頁商店', '/admin/affiliate/onepage-stores/{id}' ],
		'affiliate.onepage_delete'           => [ 'YS_AFF_VERSION', 'DELETE', '/admin/affiliate/onepage-stores/{id}', '刪除一頁商店', '/admin/affiliate/onepage-stores/{id}' ],
		'affiliate.onepage_products'         => [ 'YS_AFF_VERSION', 'POST', '/admin/affiliate/onepage-stores/{id}/products', '設定一頁商店的商品', '/admin/affiliate/onepage-stores/{id}' ],
		'affiliate.landing_create'           => [ 'YS_AFF_VERSION', 'POST', '/admin/affiliate/landings', '新增導購頁', '' ],
		'affiliate.landing_update'           => [ 'YS_AFF_VERSION', 'PATCH', '/admin/affiliate/landings/{id}', '改導購頁', '/admin/affiliate/landings/{id}' ],
		'affiliate.landing_delete'           => [ 'YS_AFF_VERSION', 'DELETE', '/admin/affiliate/landings/{id}', '刪除導購頁', '/admin/affiliate/landings/{id}' ],
		'affiliate.landing_products'         => [ 'YS_AFF_VERSION', 'POST', '/admin/affiliate/landings/{id}/products', '設定導購頁的商品', '/admin/affiliate/landings/{id}' ],
		'smart_search.settings_update'       => [ 'YS_SMART_SEARCH_VERSION', 'POST', '/admin/smart-search/settings', '改智慧搜尋設定', '/admin/smart-search/settings' ],
		'smart_search.keyword_create'        => [ 'YS_SMART_SEARCH_VERSION', 'POST', '/admin/smart-search/keywords', '新增熱門關鍵字', '' ],
		'smart_search.keyword_update'        => [ 'YS_SMART_SEARCH_VERSION', 'POST', '/admin/smart-search/keywords/{id}', '改熱門關鍵字', '' ],
		'smart_search.keyword_delete'        => [ 'YS_SMART_SEARCH_VERSION', 'DELETE', '/admin/smart-search/keywords/{id}', '刪除熱門關鍵字', '' ],
		'content_access.package_create'      => [ 'YS_CA_VERSION', 'POST', '/admin/content-access/packages', '新增內容權限方案', '' ],
		'content_access.package_update'      => [ 'YS_CA_VERSION', 'PUT', '/admin/content-access/packages/{id}', '改內容權限方案', '' ],
		'content_access.package_delete'      => [ 'YS_CA_VERSION', 'DELETE', '/admin/content-access/packages/{id}', '刪除內容權限方案', '' ],
		'content_access.product_map_create'  => [ 'YS_CA_VERSION', 'POST', '/admin/content-access/product-maps', '新增方案與商品對應', '' ],
		'content_access.product_map_update'  => [ 'YS_CA_VERSION', 'PUT', '/admin/content-access/product-maps/{id}', '改方案與商品對應', '' ],
		'content_access.product_map_delete'  => [ 'YS_CA_VERSION', 'DELETE', '/admin/content-access/product-maps/{id}', '刪除方案與商品對應', '' ],
		'content_access.rules_update'        => [ 'YS_CA_VERSION', 'POST', '/admin/content-access/rules', '改內容權限規則', '/admin/content-access/rules' ],
		'content_access.grant_create'        => [ 'YS_CA_VERSION', 'POST', '/admin/content-access/grants', '手動授權', '' ],
		'content_access.grant_revoke'        => [ 'YS_CA_VERSION', 'POST', '/admin/content-access/grants/{id}/revoke', '撤銷授權', '' ],
		'mt.layer_create'                    => [ 'YS_MT_VERSION', 'POST', '/admin/multi-temperature/layers', '新增溫層', '' ],
		'mt.layer_update'                    => [ 'YS_MT_VERSION', 'POST', '/admin/multi-temperature/layers/{key}', '改溫層（付款、運送方式）', '' ],
		'mt.category_assign'                 => [ 'YS_MT_VERSION', 'POST', '/admin/multi-temperature/categories/{id}/assignment', '把分類指派到溫層', '/admin/multi-temperature/categories/{id}/preview' ],
	];

	/** 個資欄位（預設遮蔽）。 */
	private const PII = '/(^|_)(email|phone|mobile|tel|address|address_1|address_2|recipient|real_name|full_name|display_name|first_name|last_name|billing_name|shipping_name|bank_account|account_no|account_name|id_number|national_id)$/i';

	/** 秘密欄位（一律遮蔽、不能寫）；1.5.0 起分潤主的收款帳號（payout_method 與請款單上的 payment_method_snapshot）也算。 */
	private const SECRET = '/(secret|password|passwd|token|api_?key|private_key|hash_key|hash_iv|sign_key|webhook_url|^payout_method$|^payment_method_snapshot$)/i';

	/** 本文最大長度（JSON 字元）。 */
	private const MAX_BODY = 20000;

	/* ───────────── 可用動作 ───────────── */

	/**
	 * 目前網站可用的唯讀動作。
	 *
	 * @return string[]
	 */
	public static function read_actions(): array {
		return array_keys( array_filter( self::READ, static fn( $d ) => defined( $d[0] ) ) );
	}

	/**
	 * 目前網站可用的寫入動作。
	 *
	 * @return string[]
	 */
	public static function write_actions(): array {
		return array_keys( array_filter( self::WRITE, static fn( $d ) => defined( $d[0] ) ) );
	}

	/**
	 * 權限（manage_options；add-on 自己的 REST 權限回呼另外照跑）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can( $input = null ) {
		unset( $input );
		return YSCartEnv::can( '', '使用 YS CART add-on 功能' );
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * 唯讀動作。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function read( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$action = (string) ( $input['action'] ?? '' );
		$def    = self::READ[ $action ] ?? null;
		if ( null === $def || ! defined( $def[0] ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '沒有這個動作，或對應的 add-on 沒有啟用。可用：' . implode( '、', self::read_actions() ) . '。' );
		}
		$route = self::route( $def[1], $input );
		if ( is_wp_error( $route ) ) {
			return $route;
		}
		$params = is_array( $input['params'] ?? null ) ? self::scalar_params( $input['params'] ) : [];
		$res    = YSCartRest::call( 'GET', $route, $params );
		if ( ! $res['ok'] ) {
			return YSCartRest::error( $res, '讀取' . $def[2] );
		}
		return [
			'action'  => $action,
			'data'    => self::clean( $res['data'], ! empty( $input['include_pii'] ) ),
			'message' => $res['message'],
			'note'    => empty( $input['include_pii'] ) ? '個資欄位（姓名、Email、電話、地址、帳號）已遮蔽；include_pii=true 才回完整。秘密欄位一律遮蔽。' : '秘密欄位一律遮蔽。',
		];
	}

	/* ───────────── 寫（永遠核准） ───────────── */

	/**
	 * 寫入的驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_write( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 寫入的預覽：動作、對象、送出的內容；有讀取路由時列出現值。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_write( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$what = self::action_name( $plan['label'] );
		$rows = [
			[ 'label' => __( '動作', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 動作 2: 路由 */ __( '%1$s（%2$s）', 'ys-mcp' ), $what, $plan['method'] . ' ' . $plan['route'] ), 'tone' => 'DELETE' === $plan['method'] ? 'danger' : 'warning' ],
		];
		$current = null;
		if ( '' !== $plan['read_route'] ) {
			$res = YSCartRest::call( 'GET', $plan['read_route'] );
			if ( $res['ok'] ) {
				$current = self::clean( $res['data'], false );
			}
		}
		if ( 'DELETE' !== $plan['method'] ) {
			foreach ( array_slice( $plan['body'], 0, 30, true ) as $key => $value ) {
				$before = is_array( $current ) && array_key_exists( $key, $current ) ? YSCartFormOps::show( self::flat( $current[ $key ] ) ) . ' → ' : '';
				$rows[] = [
					'label' => (string) $key,
					'value' => $before . YSCartFormOps::show( self::flat( $value ) ),
				];
			}
		} elseif ( is_array( $current ) ) {
			$rows[] = [ 'label' => __( '要刪除的資料', 'ys-mcp' ), 'value' => mb_substr( (string) wp_json_encode( $current, JSON_UNESCAPED_UNICODE ), 0, 600 ), 'tone' => 'danger' ];
		}
		$warnings = [];
		if ( null === $current && '' !== $plan['read_route'] ) {
			$warnings[] = __( '讀不到現值（預覽只能唯讀），核准前請自己確認。', 'ys-mcp' );
		}
		if ( 0 === strpos( $plan['action'], 'affiliate.' ) ) {
			$warnings[] = __( '分潤設定與規則會影響之後訂單的佣金計算（已產生的佣金不受影響）。', 'ys-mcp' );
		}
		if ( 'mt.category_assign' === $plan['action'] ) {
			$warnings[] = __( '指派溫層會改變這個分類底下商品可用的付款與運送方式。', 'ys-mcp' );
		}
		return [
			'summary'  => $what . ( isset( $plan['id'] ) ? ' #' . $plan['id'] : '' ),
			'rows'     => $rows,
			'warnings' => $warnings,
		];
	}

	/**
	 * 寫入動作的名稱，目前畫面的語言（核准單用，1.8.0；WRITE 的說明加一個或改一個，這裡也要跟著改）。
	 *
	 * @param string $label WRITE 的說明。
	 */
	private static function action_name( string $label ): string {
		return [
			'改分潤設定' => __( '改分潤設定', 'ys-mcp' ),
			'新增分潤主' => __( '新增分潤主', 'ys-mcp' ),
			'改分潤主' => __( '改分潤主', 'ys-mcp' ),
			'刪除分潤主' => __( '刪除分潤主', 'ys-mcp' ),
			'新增分潤規則' => __( '新增分潤規則', 'ys-mcp' ),
			'改分潤規則' => __( '改分潤規則', 'ys-mcp' ),
			'刪除分潤規則' => __( '刪除分潤規則', 'ys-mcp' ),
			'新增一頁商店' => __( '新增一頁商店', 'ys-mcp' ),
			'改一頁商店' => __( '改一頁商店', 'ys-mcp' ),
			'刪除一頁商店' => __( '刪除一頁商店', 'ys-mcp' ),
			'設定一頁商店的商品' => __( '設定一頁商店的商品', 'ys-mcp' ),
			'新增導購頁' => __( '新增導購頁', 'ys-mcp' ),
			'改導購頁' => __( '改導購頁', 'ys-mcp' ),
			'刪除導購頁' => __( '刪除導購頁', 'ys-mcp' ),
			'設定導購頁的商品' => __( '設定導購頁的商品', 'ys-mcp' ),
			'改智慧搜尋設定' => __( '改智慧搜尋設定', 'ys-mcp' ),
			'新增熱門關鍵字' => __( '新增熱門關鍵字', 'ys-mcp' ),
			'改熱門關鍵字' => __( '改熱門關鍵字', 'ys-mcp' ),
			'刪除熱門關鍵字' => __( '刪除熱門關鍵字', 'ys-mcp' ),
			'新增內容權限方案' => __( '新增內容權限方案', 'ys-mcp' ),
			'改內容權限方案' => __( '改內容權限方案', 'ys-mcp' ),
			'刪除內容權限方案' => __( '刪除內容權限方案', 'ys-mcp' ),
			'新增方案與商品對應' => __( '新增方案與商品對應', 'ys-mcp' ),
			'改方案與商品對應' => __( '改方案與商品對應', 'ys-mcp' ),
			'刪除方案與商品對應' => __( '刪除方案與商品對應', 'ys-mcp' ),
			'改內容權限規則' => __( '改內容權限規則', 'ys-mcp' ),
			'手動授權' => __( '手動授權', 'ys-mcp' ),
			'撤銷授權' => __( '撤銷授權', 'ys-mcp' ),
			'新增溫層' => __( '新增溫層', 'ys-mcp' ),
			'改溫層（付款、運送方式）' => __( '改溫層（付款、運送方式）', 'ys-mcp' ),
			'把分類指派到溫層' => __( '把分類指派到溫層', 'ys-mcp' ),
		][ $label ] ?? $label;
	}

	/**
	 * 寫入。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function write( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$res = YSCartRest::call( $plan['method'], $plan['route'], $plan['body'] );
		if ( ! $res['ok'] ) {
			return YSCartRest::error( $res, $plan['label'] );
		}
		YSCartFormOps::log( 'YS MCP add-on 動作：' . $plan['label'], [ 'action' => $plan['action'], 'route' => $plan['route'], 'fields' => array_keys( $plan['body'] ) ] );
		YSCartPageCache::site( sprintf( /* translators: %s: 動作 */ __( 'add-on：%s', 'ys-mcp' ), self::action_name( $plan['label'] ) ) );
		return [
			'action'  => $plan['action'],
			'data'    => self::clean( $res['data'], false ),
			'message' => $res['message'],
		];
	}

	/* ───────────── 共用：遮蔽 ───────────── */

	/**
	 * 遮蔽回傳資料：秘密一律遮蔽，個資預設遮蔽（遞迴，最多 6 層）。
	 *
	 * @param mixed $data  資料。
	 * @param bool  $pii   true＝個資照回。
	 * @param int   $depth 深度。
	 * @return mixed
	 */
	public static function clean( $data, bool $pii, int $depth = 0 ) {
		if ( is_object( $data ) ) {
			$data = get_object_vars( $data );
		}
		if ( ! is_array( $data ) ) {
			return $data;
		}
		if ( $depth > 6 ) {
			return __( '（太深，省略）', 'ys-mcp' );
		}
		$out = [];
		foreach ( $data as $key => $value ) {
			$k = (string) $key;
			if ( ! is_int( $key ) && 1 === preg_match( self::SECRET, $k ) ) {
				$out[ $key ] = ( null === $value || '' === $value ) ? __( '（未設定）', 'ys-mcp' ) : __( '（已設定，不回傳）', 'ys-mcp' );
				continue;
			}
			if ( ! $pii && ! is_int( $key ) && 1 === preg_match( self::PII, $k ) && ( is_scalar( $value ) ) ) {
				$out[ $key ] = self::mask_pii( $k, (string) $value );
				continue;
			}
			$out[ $key ] = ( is_array( $value ) || is_object( $value ) ) ? self::clean( $value, $pii, $depth + 1 ) : $value;
		}
		return $out;
	}

	/**
	 * 依欄位種類遮蔽一個個資值。
	 *
	 * @param string $key   欄位名。
	 * @param string $value 值。
	 */
	private static function mask_pii( string $key, string $value ): string {
		if ( false !== stripos( $key, 'email' ) || false !== stripos( $key, 'recipient' ) ) {
			return YSCartEnv::mask_email( $value );
		}
		if ( 1 === preg_match( '/(phone|mobile|tel)$/i', $key ) ) {
			return YSCartEnv::mask_phone( $value );
		}
		if ( 1 === preg_match( '/(name)$/i', $key ) ) {
			return YSCartEnv::mask_name( $value );
		}
		return YSCartFormOps::mask_tail( $value );
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 寫入計畫（只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan( array $input ) {
		$action = (string) ( $input['action'] ?? '' );
		$def    = self::WRITE[ $action ] ?? null;
		if ( null === $def || ! defined( $def[0] ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '沒有這個寫入動作，或對應的 add-on 沒有啟用。可用：' . implode( '、', self::write_actions() ) . '。佣金核可駁回、撥款、清除搜尋紀錄、Webhook 不提供。' );
		}
		$route = self::route( $def[2], $input );
		if ( is_wp_error( $route ) ) {
			return $route;
		}
		$body = $input['body'] ?? [];
		if ( ! is_array( $body ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'body 要是物件（照 add-on 後台送出的欄位；先用 yscart-addon-read 看現有資料的欄位）。' );
		}
		if ( 'DELETE' !== $def[1] && [] === $body && ! in_array( $action, [ 'content_access.grant_revoke' ], true ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '這個動作要給 body（要送出的欄位）。' );
		}
		$json = (string) wp_json_encode( $body );
		if ( strlen( $json ) > self::MAX_BODY ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'body 太大（上限 ' . self::MAX_BODY . ' 字元）。' );
		}
		$bad = self::secret_key_in( $body );
		if ( '' !== $bad ) {
			return new \WP_Error( 'ys_mcp_yscart_secret_field', "body 裡的「{$bad}」是金鑰、密碼或收款帳號，不能經 MCP 寫入；請到後台自己填。" );
		}
		// 0.3.0-beta.9：add-on 的資料（溫層名稱、分潤規則說明、內容權限訊息…）會輸出到前台：跑不安全 HTML 檢查（一律嚴格）。
		// 0.3.0-beta.12：body 每個欄位（第 1 層）不管鍵名都看危險網址（url_depth 1）；YSCartFormOps::TEXT_FIELDS 列的名稱、標題、說明不看
		// （依據同 TEXT_FIELDS：DEV 上 ys-cart-affiliate 1.1.8、content-access 1.0.9、smart-search 1.5.8、multi-temperature 1.3.0 都沒把它們放進網址）。
		$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_value( $body, null, 'body', false, 1, YSCartFormOps::text_paths() );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$plan = [
			'action'     => $action,
			'label'      => $def[3],
			'method'     => $def[1],
			'route'      => $route,
			'read_route' => '' !== $def[4] ? self::route( $def[4], $input ) : '',
			'body'       => $body,
		];
		if ( is_wp_error( $plan['read_route'] ) ) {
			$plan['read_route'] = '';
		}
		if ( isset( $input['id'] ) ) {
			$plan['id'] = (int) $input['id'];
		}
		return $plan;
	}

	/**
	 * 代入路由參數。
	 *
	 * @param string               $route 路由。
	 * @param array<string, mixed> $input 輸入。
	 * @return string|\WP_Error
	 */
	private static function route( string $route, array $input ) {
		if ( false !== strpos( $route, '{id}' ) ) {
			$id = (int) ( $input['id'] ?? 0 );
			if ( $id <= 0 ) {
				return new \WP_Error( 'ys_mcp_invalid_input', '這個動作要給 id。' );
			}
			$route = str_replace( '{id}', (string) $id, $route );
		}
		if ( false !== strpos( $route, '{key}' ) ) {
			$key = (string) ( $input['key'] ?? '' );
			if ( 1 !== preg_match( '/\A(default|mtl_[a-z0-9_]{1,22})\z/', $key ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', '這個動作要給 key（溫層代碼：default 或 mtl_…，用 action=mt.layers 查）。' );
			}
			$route = str_replace( '{key}', $key, $route );
		}
		return $route;
	}

	/**
	 * 查詢參數只收純量（分頁、篩選）。
	 *
	 * @param array<string, mixed> $params 參數。
	 * @return array<string, scalar>
	 */
	private static function scalar_params( array $params ): array {
		$out = [];
		foreach ( array_slice( $params, 0, 20, true ) as $k => $v ) {
			if ( is_string( $k ) && is_scalar( $v ) && 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/', $k ) ) {
				$out[ $k ] = is_string( $v ) ? mb_substr( $v, 0, 200 ) : $v;
			}
		}
		return $out;
	}

	/**
	 * 本文裡第一個秘密欄位名（遞迴）。
	 *
	 * @param array<mixed> $body  本文。
	 * @param int          $depth 深度。
	 */
	private static function secret_key_in( array $body, int $depth = 0 ): string {
		foreach ( $body as $k => $v ) {
			if ( is_string( $k ) && 1 === preg_match( self::SECRET, $k ) ) {
				return $k;
			}
			if ( is_array( $v ) && $depth < 6 ) {
				$inner = self::secret_key_in( $v, $depth + 1 );
				if ( '' !== $inner ) {
					return $inner;
				}
			}
		}
		return '';
	}

	/**
	 * 預覽顯示用：巢狀值轉成短字串。
	 *
	 * @param mixed $v 值。
	 * @return mixed
	 */
	private static function flat( $v ) {
		if ( is_array( $v ) && [] !== $v && array_keys( $v ) !== range( 0, count( $v ) - 1 ) ) {
			return mb_substr( (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE ), 0, 300 );
		}
		if ( is_array( $v ) ) {
			return array_map( static fn( $x ) => is_scalar( $x ) || null === $x ? $x : (string) wp_json_encode( $x, JSON_UNESCAPED_UNICODE ), $v );
		}
		return $v;
	}
}
