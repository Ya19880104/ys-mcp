<?php
/**
 * 受控 REST 通道：路由表、封鎖清單、授權比對（v0.2）
 *
 * - 路由表來自 rest_get_server()->get_routes()，每條路由的正則轉成好讀的樣板（/wp/v2/posts/(?P<id>[\d]+) → /wp/v2/posts/{id}）。
 * - 授權以「方法類別＋路由前綴」為單位（GET／POST／DELETE；POST 代表 POST、PUT、PATCH），前綴只認 / 分段：
 *   /wp/v2/posts 涵蓋 /wp/v2/posts/{id}，但 /wp/v2/post 不涵蓋 /wp/v2/posts。多個授權都涵蓋時取最長的那個。
 * - 封鎖清單（永遠不能授權，呼叫時也拒絕）寫死在這裡；filter ys_mcp_rest_route_blocked 只能加、不能解除。
 * - 呼叫時的路由解析照 WP_REST_Server::match_request_to_handler 的順序，授權檢查的路由就是實際分派的路由。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;

defined( 'ABSPATH' ) || exit;

final class YSRestRoutes {

	/** 全部方法都封鎖的前綴（以 / 分段比對）。 */
	public const BLOCKED_PREFIXES = [
		'/ys-mcp'                         => 'YS MCP 自己的端點（代理、授權、核准）。',
		'/wp-abilities'                   => 'WordPress Abilities API：會繞過代理的工具授權。',
		'/mcp'                            => '其他 MCP 伺服器的端點。',
		'/mosmcp'                         => '其他 MCP 伺服器的端點。',
		'/batch'                          => '批次請求：一次做很多事、稽核只記一筆。',
		'/oembed'                         => '嵌入內容代理，沒有代理用途。',
		'/wp/v2/settings'                 => '全站設定（含管理員信箱、註冊、預設角色），請用 site-* 工具。',
		'/jwt-auth'                       => '登入權杖。',
		'/simple-jwt-login'               => '登入權杖。',
		'/wp-block-editor/v1/url-details' => '編輯器的網址預覽：會讓伺服器去抓任意網址（等於代抓跳板），連 GET 都不開。',
		'/ys-ecommerce-headless/v1/admin/api-keys'  => 'YS CART 3.0.2.1 的 API 金鑰管理（建立、輪替會回 secret）：連讀都不經 REST 通道，請用 yscart-api-keys-list（只回中繼資料）。',
		'/ys-ecommerce-headless/v1/admin/site-lock' => 'YS CART 3.0.2.1 的站台鎖（重新鎖定、確認複製站）：只能由網站管理員在後台操作。',
		// 路由名照 YS CART 3.0.2（eff23c61）src/Api/Admin/* 實際註冊的。
		'/ys-ecommerce-headless/v1/admin/reauth'                   => 'YS CART 後台再驗證身分（送管理員密碼、換 5 分鐘敏感操作窗）：只能由管理員本人在後台操作。',
		'/ys-ecommerce-headless/v1/admin/import-export'            => 'YS CART 匯出入（整批匯出顧客、訂單個資與下載檔）：請到後台操作。',
		'/ys-ecommerce-headless/v1/admin/export-jobs'              => 'YS CART 背景匯出工作（下載檔含顧客個資）：請到後台操作。',
		'/ys-ecommerce-headless/v1/admin/members/export.csv'       => 'YS CART 會員匯出（整批會員個資）：請到後台操作。',
		'/ys-ecommerce-headless/v1/admin/orders/export'            => 'YS CART 訂單匯出（整批訂單與收件人個資）：請到後台操作。',
		'/ys-ecommerce-headless/v1/admin/subscriptions/export'     => 'YS CART 訂閱匯出（整批訂閱與顧客個資）：請到後台操作。',
		'/ys-ecommerce-headless/v1/admin/mt-wizard/support-export' => 'YS CART 多溫層精靈的支援匯出（站台設定與環境資料）：請到後台操作。',
		'/ys-ecommerce-headless/v1/admin/server/info'              => 'YS CART 主機資訊（PHP、資料庫、路徑等環境細節）：不經 REST 通道給 AI。',
		'/ys-ecommerce-headless/v1/admin/webhook-deliveries'       => 'YS CART Webhook 外送紀錄（含送出的訂單內容）與重送：請到後台操作。',
		'/ys-ecommerce-headless/v1/admin/permissions'              => 'YS CART 後台選單權限設定與列舉：只能由網站管理員在後台操作。',
		// YS CART 3.0.2 src/Api/Admin/YSReportsAdminController.php:18 的 ROUTE。
		'/ys-ecommerce-headless/v1/admin/reports/export.csv'       => 'YS CART 報表 CSV 匯出（整批下載檔）：不經 REST 通道給 AI；報表資料請用 yscart-reports-get（顧客個資預設遮蔽），匯出檔請到後台下載。',
	];

	/**
	 * 全部方法都封鎖的路由正則（比對小寫的樣板或實際路徑）。
	 * 卡片路由中間有 ID 段，前綴比對不到，所以另列：YS CART 3.0.2 的
	 * /admin/customers/(?P<id>\d+)/cards 與 /admin/subscriptions/(?P<id>\d+)/card（src/Api/Admin/YSSubscriptionsAdminController.php:305、:189）。
	 */
	public const BLOCKED_PATTERNS = [
		'#^/ys-ecommerce-headless/v1/admin/customers/(\d+|\{id\})/cards(/|$)#'    => 'YS CART 顧客的已存卡片（綁卡資料）：不經 REST 通道給 AI，請到後台操作。',
		'#^/ys-ecommerce-headless/v1/admin/subscriptions/(\d+|\{id\})/card(/|$)#' => 'YS CART 訂閱的扣款卡片（換卡、讀卡片資料）：不經 REST 通道給 AI，請到後台操作。',
	];

	/**
	 * 1.2.0：路徑裡任何一段等於 mcp 或以 mcp- 開頭（例：/elementor/mcp、/elementor/v1/mcp-proxy、/elementor/v1/mcp-media-upload），
	 * 全部方法都封鎖。這類端點是其他 MCP 伺服器或 MCP 代理，一條路由就能執行任一 ability，經 REST 通道呼叫等於繞過逐工具的授權與核准。
	 */
	public const MCP_SEGMENT_REASON = '其他 MCP 伺服器的端點或 MCP 代理（路徑有一段是 mcp 或 mcp- 開頭）：一條路由就能執行任一能力，經 REST 通道呼叫會繞過逐工具的授權與核准。';

	/**
	 * 自家產品外掛的 namespace（路徑第一段）：REST 通道只准 GET，寫入一律走專用工具（有核准、預覽、稽核）。
	 * 鍵＝第一段完全相同，或第一段以「鍵-」開頭（涵蓋 ys-ecommerce-headless／-erp／-pos、ys-cart-wc-import 這類同家族）。
	 * 名稱照實際註冊的（YS CART 核心 src/Api/*：ys-ecommerce/v1、ys-ecommerce-headless/v1、ys-ecommerce-erp/v1、
	 * ys-ecommerce-pos/v1、ys-shopline/v1；add-on 多掛在核心 namespace 下，自己的有 ys-audiobooks/v1、ys-cart-wc-import/v1；
	 * YS MENU ys-admin-menu/v1；YS Hub ys-hub/v1；Hub client 不註冊 REST）。YS MCP 自己的 /ys-mcp 在 BLOCKED_PREFIXES 連 GET 都封鎖。
	 */
	public const PRODUCT_READ_ONLY_NAMESPACES = [
		'ys-ecommerce'  => 'YS CART（含 headless、ERP、POS 與掛在核心 namespace 下的 add-on）',
		'ys-cart'       => 'YS CART add-on',
		'ys-shopline'   => 'YS CART SHOPLINE 金流',
		'ys-audiobooks' => 'YS CART 有聲書 add-on',
		'ys-admin-menu' => 'YS MENU',
		'ys-hub'        => 'YS Hub',
		'ys-plugin-hub' => 'YS Hub',
		'ys-mcp'        => 'YS MCP',
	];

	/**
	 * 其他 ys- 開頭的 namespace（fin）：第一段以 ys- 或 ys_ 開頭、又不屬於 W3 偵測到的自建模組 → 只准 GET。
	 * 涵蓋 WooCommerce 那邊的 YS 金流物流外掛（ys-paynow-shipping、ys-shopline、ys-helcim、ys-paynow、ys-payuni-agent…）
	 * 與其他沒列在 PRODUCT_READ_ONLY_NAMESPACES 的自家外掛。自建模組的 REST 照舊依授權走。
	 */
	public const YS_NAMESPACE_PATTERN = '/^ys[-_]/';

	/**
	 * 路徑裡出現這些分段（分段開頭比對）就全部方法封鎖。
	 * options、settings（fix3）：WooCommerce Admin 的 /wc-admin/options 能讀寫任意 wp_options（GET 會讀到金鑰、POST 能改 siteurl、
	 * 預設角色）；其他外掛以 options、settings 為路徑段的端點也多半直通 option 或外掛設定。設定一律走有核准與保護清單的 option-*、
	 * module-option-patch 或各工具包的 settings 工具，REST 通道連讀都不開。
	 */
	public const BLOCKED_SEGMENTS = [
		'application-passwords' => '應用程式密碼。',
		'autosaves'             => '自動儲存（編輯器內部用）。',
		'batch'                 => '批次請求：一次做很多事、稽核只記一筆。',
		'options'               => '設定值端點（例 /wc-admin/options 能讀寫任意 wp_options），請用 option-* 或各工具包的設定工具（有保護清單與核准）。',
		'settings'              => '設定端點（全站或外掛設定），請用 option-*、module-option-patch 或各工具包的設定工具（有保護清單與核准）。',
	];

	/** 只准 GET 的前綴。 */
	public const READ_ONLY_PREFIXES = [
		'/wp/v2/plugins'          => '安裝、啟用外掛等於執行任意程式，請用 plugin-* 工具（要核准）。',
		'/wp/v2/themes'           => '安裝、切換主題等於執行任意程式，請用 theme-* 工具（要核准）。',
		'/wp/v2/users'            => '建立帳號、改角色、改資料、刪帳號都不能走 REST，請用 user-* 工具（要核准）。',
		'/wp/v2/font-collections' => '字型集合只讀。',
		// 1.1.0：小工具的寫入（新增、改、移、刪）一律走小工具工具：區塊內容跑跟 block-update 一樣的完整檢查（模組規則、保留前綴、
		// 屬性型別）再加上小工具的規則，發布前存快照、可以從快照還原。REST 的小工具端點只檢查得到不安全 HTML，會繞過這些規則。
		'/wp/v2/widgets'          => '小工具的新增、修改、移動、刪除不經 REST 通道：讀用 widgets-list，改用 widgets-changeset-draft 建草稿（區塊內容跑完整的區塊檢查），再用 blocksy-changeset-publish 發布（依授權設定，預設自動；發布前存快照，可用 blocksy-restore 還原；沒有 Blocksy 的站請人打開草稿的預覽網址按發布）。',
		'/wp/v2/sidebars'         => '小工具區的寫入（擺放、順序）不經 REST 通道：讀用 widgets-list，改用 widgets-changeset-draft 建草稿（move、delete），再用 blocksy-changeset-publish 發布（依授權設定，預設自動；發布前存快照，可用 blocksy-restore 還原；沒有 Blocksy 的站請人打開草稿的預覽網址按發布）。',
		'/wc-admin'               => 'WooCommerce Admin 的寫入端點（options、onboarding、外掛安裝、行銷、通知）會改設定或裝外掛，只准讀；訂單、商品請用 woocommerce 工具包。',
	];

	/** 路徑含這些字時，寫入方法（POST／PUT／PATCH／DELETE）一律封鎖。 */
	public const WRITE_BLOCKED_WORDS = [
		'install'    => '安裝軟體',
		'uninstall'  => '移除軟體',
		'activate'   => '啟用軟體',
		'deactivate' => '停用軟體',
		'blueprint'  => '套用網站藍圖（會安裝外掛、主題）',
		'refund'     => '金流退款',
		'capture'    => '金流請款',
		'charge'     => '金流扣款',
		'payout'     => '金流撥款',
		'void'       => '作廢（發票、交易）',
		'invoice'    => '電子發票',
		'credit'     => '購物金、信用卡',
		'subscri'    => '訂閱與續訂',
		'shipment'   => '物流託運單',
		'commission' => '分潤佣金',
		'point'      => '點數',
		'payment'    => '金流設定或付款',
		'checkout'   => '結帳（會建立訂單、扣款）',
		'password'   => '密碼',
		'token'      => '權杖',
		'secret'     => '秘密',
		'api-key'    => 'API 金鑰',
		'apikey'     => 'API 金鑰',
		'credential' => '憑證',
		'option'     => '設定值（option）',
	];

	/** 授權前要多想一下的前綴（後台顯示提醒，不封鎖）。 */
	public const SENSITIVE_PREFIXES = [
		'/wp/v2/users'           => '會讀到所有使用者的資料（含 email）。',
		'/wp/v2/plugins'         => '會讀到已安裝的外掛清單。',
		'/wp/v2/themes'          => '會讀到已安裝的主題清單。',
		'/wc'                    => 'WooCommerce 訂單、顧客資料。',
		'/ys-ecommerce'          => 'YS CART 訂單、顧客、會員資料。',
		'/ys-ecommerce-headless' => 'YS CART 前台 API（購物車、會員、訂單）。',
		'/ys-ecommerce-erp'      => 'YS CART ERP 對接（訂單、庫存）。',
		'/ys-ecommerce-pos'      => 'YS CART POS（門市銷售、會員）。',
		'/ys-cart-wc-import'     => 'WooCommerce 匯入（顧客、訂單）。',
	];

	/** 方法類別。 */
	public const CATEGORIES = [ 'GET', 'POST', 'DELETE' ];

	/** 同一請求內的路由表快取。 */
	private static ?array $table = null;

	/**
	 * 方法 → 方法類別（不支援的回空字串）。
	 *
	 * @param string $method HTTP 方法。
	 */
	public static function category( string $method ): string {
		$method = strtoupper( $method );
		if ( 'GET' === $method ) {
			return 'GET';
		}
		if ( in_array( $method, [ 'POST', 'PUT', 'PATCH' ], true ) ) {
			return 'POST';
		}
		return 'DELETE' === $method ? 'DELETE' : '';
	}

	/**
	 * 路由正則 → 樣板。用括號深度走字串（核心有巢狀群組，例：(?P<plugin>[^.\/]+(?:\/[^.\/]+)?)）。
	 *
	 * @param string $pattern 路由正則。
	 */
	public static function to_template( string $pattern ): string {
		$out    = '';
		$length = strlen( $pattern );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $pattern[ $i ];
			if ( '\\' === $char ) {
				++$i;
				$out .= $pattern[ $i ] ?? '';
				continue;
			}
			if ( '(' !== $char ) {
				$out .= $char;
				continue;
			}
			$depth = 0;
			$end   = $i;
			for ( ; $end < $length; $end++ ) {
				if ( '\\' === $pattern[ $end ] ) {
					++$end;
					continue;
				}
				if ( '(' === $pattern[ $end ] ) {
					++$depth;
				} elseif ( ')' === $pattern[ $end ] ) {
					--$depth;
					if ( 0 === $depth ) {
						break;
					}
				}
			}
			$group = substr( $pattern, $i, $end - $i + 1 );
			$out  .= preg_match( '/^\(\?P?<(\w+)>/', $group, $m ) ? '{' . $m[1] . '}' : '';
			$i     = $end;
		}
		$out = (string) preg_replace( '#[^A-Za-z0-9._~{}/-]#', '', $out );
		$out = (string) preg_replace( '#/{2,}#', '/', $out );
		$out = '/' . trim( $out, '/' );
		return $out;
	}

	/**
	 * 前綴（以 / 分段）是否涵蓋路徑或樣板。
	 *
	 * @param string $prefix 前綴。
	 * @param string $path   路徑或樣板。
	 */
	public static function covers( string $prefix, string $path ): bool {
		$prefix = rtrim( $prefix, '/' );
		if ( '' === $prefix ) {
			return false;
		}
		return 0 === strcasecmp( $prefix, $path ) || 0 === stripos( $path, $prefix . '/' );
	}

	/**
	 * 路徑的第一段是不是自家產品外掛的 namespace；是的話回產品名稱，不是回空字串。
	 *
	 * @param string $lower 小寫的樣板或路徑。
	 */
	public static function product_namespace( string $lower ): string {
		$first = (string) strtok( ltrim( $lower, '/' ), '/' );
		if ( '' === $first ) {
			return '';
		}
		foreach ( self::PRODUCT_READ_ONLY_NAMESPACES as $ns => $label ) {
			if ( $first === $ns || 0 === strpos( $first, $ns . '-' ) ) {
				return $label;
			}
		}
		return '';
	}

	/**
	 * 路徑的第一段以 ys- 或 ys_ 開頭、又不屬於這個站偵測到的自建模組 → 回第一段；其他回空字串。
	 * 歸屬照 YSModuleRegistry::owns_rest_namespace()（和模組側寫列 REST 路由同一套：名稱對得上，或路由回呼都在模組裡）；
	 * 判斷不了（類別不在、丟例外）一律當不屬於，只會更嚴。
	 *
	 * @param string $lower 小寫的樣板或路徑。
	 */
	public static function foreign_ys_namespace( string $lower ): string {
		$first = strtolower( (string) strtok( ltrim( $lower, '/' ), '/' ) );
		if ( '' === $first || 1 !== preg_match( self::YS_NAMESPACE_PATTERN, $first ) ) {
			return '';
		}
		try {
			$owned = class_exists( YSModuleRegistry::class ) && YSModuleRegistry::owns_rest_namespace( $first );
		} catch ( \Throwable $e ) {
			$owned = false;
		}
		return $owned ? '' : $first;
	}

	/**
	 * 路徑的第一段屬於模組白名單放進來的產品型外掛（fix3）→ 回第一段；其他回空字串。判斷不了一律當不屬於（其他規則照常）。
	 *
	 * @param string $lower 小寫的樣板或路徑。
	 */
	public static function product_module_namespace( string $lower ): string {
		$first = strtolower( (string) strtok( ltrim( $lower, '/' ), '/' ) );
		if ( '' === $first ) {
			return '';
		}
		try {
			$product = class_exists( YSModuleRegistry::class ) && YSModuleRegistry::product_owns_rest_namespace( $first );
		} catch ( \Throwable $e ) {
			$product = false;
		}
		return $product ? $first : '';
	}

	/**
	 * 寫死的全方法封鎖（純函式，不需要 WordPress）：BLOCKED_PREFIXES、BLOCKED_PATTERNS 與 MCP 分段（1.2.0）；回原因，空字串＝都不符合。
	 *
	 * @param string $route 樣板或實際路徑。
	 */
	public static function hard_blocked( string $route ): string {
		$lower = strtolower( $route );
		foreach ( self::BLOCKED_PREFIXES as $prefix => $why ) {
			if ( self::covers( $prefix, $lower ) ) {
				return YSRestRouteTexts::of( $why );
			}
		}
		foreach ( self::BLOCKED_PATTERNS as $pattern => $why ) {
			if ( 1 === preg_match( $pattern, $lower ) ) {
				return YSRestRouteTexts::of( $why );
			}
		}
		return self::has_mcp_segment( $lower ) ? YSRestRouteTexts::of( self::MCP_SEGMENT_REASON ) : '';
	}

	/**
	 * 1.2.0：路徑有沒有一段等於 mcp 或以 mcp- 開頭（不分大小寫；/mcpx、xmcp 這種不算）。
	 *
	 * @param string $route 樣板或實際路徑。
	 */
	public static function has_mcp_segment( string $route ): bool {
		foreach ( explode( '/', strtolower( $route ) ) as $segment ) {
			if ( 'mcp' === $segment || 0 === strpos( $segment, 'mcp-' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 這個樣板（或路徑）用這個方法是不是被封鎖；回原因，空字串＝沒封鎖。
	 *
	 * @param string $route  樣板或實際路徑。
	 * @param string $method HTTP 方法或方法類別。
	 */
	public static function blocked( string $route, string $method ): string {
		$category = self::category( $method );
		if ( '' === $category ) {
			return sprintf( /* translators: %s: HTTP 方法 */ __( '不支援的方法 %s。', 'ys-mcp' ), strtoupper( $method ) );
		}
		$lower  = strtolower( $route );
		$reason = self::hard_blocked( $route );
		if ( '' === $reason ) {
			// 不公開的自訂類型（0.2.0-beta.3）：讀也不行（常是表單收到的姓名、電話、Email）。
			foreach ( YSPostTools::hidden_rest_prefixes() as $prefix => $type ) {
				if ( self::covers( $prefix, $lower ) ) {
					$reason = sprintf( /* translators: %s: 內容類型 */ __( '「%s」是不公開的自訂類型（前台看不到，常是表單收到的個資），預設不開放給 YS MCP；模組要開放請在 ys_mcp_module_profile 宣告 open_post_types。', 'ys-mcp' ), $type );
					break;
				}
			}
		}
		if ( '' === $reason ) {
			foreach ( self::BLOCKED_SEGMENTS as $segment => $why ) {
				if ( false !== strpos( $lower, '/' . $segment ) ) {
					$reason = YSRestRouteTexts::of( $why );
					break;
				}
			}
		}
		if ( '' === $reason && 'GET' !== $category ) {
			$product = self::product_namespace( $lower );
			if ( '' !== $product ) {
				$reason = sprintf( /* translators: %s: 產品名稱 */ __( '%s的 REST 端點經 YS MCP 只准讀（GET）；寫入請用對應的專用工具（有核准、預覽與稽核）。', 'ys-mcp' ), YSRestRouteTexts::of( $product ) );
			}
		}
		if ( '' === $reason && 'GET' !== $category ) {
			$foreign = self::foreign_ys_namespace( $lower );
			if ( '' !== $foreign ) {
				$reason = sprintf( /* translators: %s: 路徑第一段 */ __( '「%s」是 YS 外掛的 REST 端點，而且不是這個站偵測到的自建模組（例如 WooCommerce 那邊的 YS 金流、物流外掛），經 YS MCP 只准讀（GET）；寫入請到該外掛的後台操作。', 'ys-mcp' ), $foreign );
			}
		}
		if ( '' === $reason && 'GET' !== $category ) {
			$owner = self::product_module_namespace( $lower );
			if ( '' !== $owner ) {
				$reason = sprintf( /* translators: %s: 路徑第一段 */ __( '「%s」屬於產品型外掛（模組白名單蓋過了產品排除，但產品的設定、REST 寫入、資料表查詢一律不開放），經 YS MCP 只准讀（GET）；寫入請到該外掛的後台操作。', 'ys-mcp' ), $owner );
			}
		}
		if ( '' === $reason && 'GET' !== $category ) {
			foreach ( self::READ_ONLY_PREFIXES as $prefix => $why ) {
				if ( self::covers( $prefix, $lower ) ) {
					$reason = YSRestRouteTexts::of( $why );
					break;
				}
			}
		}
		if ( '' === $reason && 'GET' !== $category ) {
			foreach ( self::WRITE_BLOCKED_WORDS as $word => $why ) {
				if ( false !== strpos( $lower, $word ) ) {
					$reason = sprintf( /* translators: 1: 路徑裡的字、2: 原因 */ __( '路徑含「%1$s」（%2$s），不能用寫入方法。', 'ys-mcp' ), $word, YSRestRouteTexts::of( $why ) );
					break;
				}
			}
		}
		if ( '' !== $reason ) {
			return $reason;
		}
		/**
		 * 加封鎖：回傳非空字串＝封鎖並以它當原因。寫死的清單先判，所以這個 filter 只能加、不能解除。
		 *
		 * @param string $reason   空字串。
		 * @param string $route    樣板或路徑。
		 * @param string $category 方法類別。
		 */
		$filtered = apply_filters( 'ys_mcp_rest_route_blocked', '', $route, $category );
		return is_string( $filtered ) ? trim( $filtered ) : '';
	}

	/**
	 * 路由表：[ ['pattern','template','namespace','methods'=>[GET,POST,...]] ]，照註冊順序。
	 *
	 * @return array<int, array{pattern: string, template: string, namespace: string, methods: string[]}>
	 */
	public static function table(): array {
		if ( null !== self::$table ) {
			return self::$table;
		}
		$server = rest_get_server();
		$out    = [];
		foreach ( $server->get_routes() as $pattern => $handlers ) {
			$pattern = (string) $pattern;
			if ( '/' === $pattern ) {
				continue;
			}
			$methods = [];
			foreach ( (array) $handlers as $handler ) {
				foreach ( array_keys( (array) ( $handler['methods'] ?? [] ) ) as $method ) {
					$methods[ strtoupper( (string) $method ) ] = true;
				}
			}
			$options = $server->get_route_options( $pattern );
			$out[]   = [
				'pattern'   => $pattern,
				'template'  => self::to_template( $pattern ),
				'namespace' => is_array( $options ) && isset( $options['namespace'] ) ? '/' . trim( (string) $options['namespace'], '/' ) : '',
				'methods'   => array_keys( $methods ),
			];
		}
		self::$table = $out;
		return $out;
	}

	/** 清同一請求內的快取（測試用；連同自建模組的 namespace 歸屬快取，它依路由表算）。 */
	public static function reset(): void {
		self::$table = null;
		if ( class_exists( YSModuleRegistry::class ) ) {
			YSModuleRegistry::reset_rest_owned();
		}
	}

	/**
	 * 全部 namespace（/ 開頭）。
	 *
	 * @return string[]
	 */
	public static function namespaces(): array {
		$out = [];
		foreach ( rest_get_server()->get_namespaces() as $namespace ) {
			$out[] = '/' . trim( (string) $namespace, '/' );
		}
		sort( $out );
		return array_values( array_unique( $out ) );
	}

	/**
	 * 這個前綴＋方法類別能不能授權：格式對、是存在的樣板或 namespace 根（或某個樣板的上層分段）、沒被封鎖。
	 *
	 * @param string $category 方法類別 GET／POST／DELETE。
	 * @param string $prefix   前綴。
	 * @return true|\WP_Error
	 */
	public static function grantable( string $category, string $prefix ) {
		if ( ! in_array( $category, self::CATEGORIES, true ) ) {
			return new \WP_Error( 'ys_mcp_route_bad_method', __( '方法類別只能是 GET、POST、DELETE。', 'ys-mcp' ) );
		}
		$key = $category . ' ' . $prefix;
		if ( ! YSGrantRepository::is_route_key( $key ) ) {
			return new \WP_Error( 'ys_mcp_route_bad_key', sprintf( /* translators: %s: 路由 */ __( '路由前綴格式不對：%s。', 'ys-mcp' ), mb_substr( $prefix, 0, 120 ) ) );
		}
		$reason = self::blocked( $prefix, $category );
		if ( '' !== $reason ) {
			return new \WP_Error( 'ys_mcp_route_blocked', sprintf( /* translators: 1: 方法與路由、2: 原因 */ __( '%1$s 不能授權：%2$s', 'ys-mcp' ), $category . ' ' . $prefix, $reason ) );
		}
		$exists = in_array( $prefix, self::namespaces(), true );
		if ( ! $exists ) {
			foreach ( self::table() as $entry ) {
				if ( self::covers( $prefix, $entry['template'] ) ) {
					$exists = true;
					break;
				}
			}
		}
		if ( ! $exists ) {
			return new \WP_Error( 'ys_mcp_route_unknown', sprintf( /* translators: %s: 路由 */ __( '網站沒有這個路由：%s。', 'ys-mcp' ), $prefix ) );
		}
		return true;
	}

	/**
	 * 代理授權裡涵蓋這個樣板＋方法類別、最長的那一個：[鍵, 模式]；沒有回 null。
	 *
	 * @param array<string, string> $grants   路由鍵 => 模式。
	 * @param string                $category 方法類別。
	 * @param string                $template 樣板。
	 * @return array{0: string, 1: string}|null
	 */
	public static function match_grant( array $grants, string $category, string $template ): ?array {
		$best = null;
		$len  = -1;
		foreach ( $grants as $key => $mode ) {
			if ( ! preg_match( YSGrantRepository::ROUTE_KEY_PATTERN, (string) $key, $m ) || $m[1] !== $category ) {
				continue;
			}
			if ( self::covers( $m[2], $template ) && strlen( $m[2] ) > $len ) {
				$best = [ (string) $key, (string) $mode ];
				$len  = strlen( $m[2] );
			}
		}
		return $best;
	}

	/**
	 * 實際路徑 → 會被分派的路由（照 WP_REST_Server::match_request_to_handler 的順序：
	 * 先依 namespace 過濾、照註冊順序、正則比對、第一個有該方法 handler 的路由）。
	 *
	 * @param string $method HTTP 方法。
	 * @param string $path   實際路徑（/wp/v2/posts/12）。
	 * @return array{pattern: string, template: string, handler: array<string, mixed>, url_params: array<string, string>}|null
	 */
	public static function resolve( string $method, string $path ): ?array {
		$server = rest_get_server();
		$method = strtoupper( $method );
		$groups = [];
		foreach ( $server->get_namespaces() as $namespace ) {
			if ( 0 === strpos( trailingslashit( ltrim( $path, '/' ) ), (string) $namespace ) ) {
				$groups[] = $server->get_routes( (string) $namespace );
			}
		}
		$routes = [] !== $groups ? array_merge( ...$groups ) : $server->get_routes();
		foreach ( $routes as $pattern => $handlers ) {
			if ( ! preg_match( '@^' . $pattern . '$@i', $path, $matches ) ) {
				continue;
			}
			foreach ( (array) $handlers as $handler ) {
				if ( empty( $handler['methods'][ $method ] ) ) {
					continue;
				}
				$params = [];
				foreach ( $matches as $name => $value ) {
					if ( ! is_int( $name ) ) {
						$params[ (string) $name ] = (string) $value;
					}
				}
				return [
					'pattern'    => (string) $pattern,
					'template'   => self::to_template( (string) $pattern ),
					'handler'    => $handler,
					'url_params' => $params,
				];
			}
		}
		return null;
	}

	/**
	 * 後台「REST 路由授權」卡片的資料：依 namespace 分組，每組第一列是整組（namespace 根）。
	 * 每格：blocked（封鎖＋原因）、na（這條路由沒有這類方法）、或可選（目前模式、是否被上層前綴涵蓋）。
	 *
	 * @param array<string, string> $grants 這個代理的路由授權。
	 * @return array<string, array{granted: bool, rows: array<int, array<string, mixed>>}>
	 */
	public static function admin_groups( array $grants ): array {
		$groups = [];
		foreach ( self::namespaces() as $namespace ) {
			$groups[ $namespace ] = [
				'granted' => false,
				'rows'    => [ self::admin_row( $namespace, self::CATEGORIES, $grants, true ) ],
			];
		}
		foreach ( self::table() as $entry ) {
			$namespace = '' !== $entry['namespace'] ? $entry['namespace'] : '/' . explode( '/', ltrim( $entry['template'], '/' ) )[0];
			if ( ! isset( $groups[ $namespace ] ) ) {
				$groups[ $namespace ] = [
					'granted' => false,
					'rows'    => [ self::admin_row( $namespace, self::CATEGORIES, $grants, true ) ],
				];
			}
			if ( $entry['template'] === $namespace ) {
				continue; // namespace 的索引路由就是第一列。
			}
			$categories = [];
			foreach ( $entry['methods'] as $method ) {
				$category = self::category( $method );
				if ( '' !== $category ) {
					$categories[ $category ] = true;
				}
			}
			$groups[ $namespace ]['rows'][] = self::admin_row( $entry['template'], array_keys( $categories ), $grants, false );
		}
		foreach ( $groups as $namespace => $group ) {
			foreach ( $group['rows'] as $row ) {
				foreach ( $row['cells'] as $cell ) {
					if ( isset( $cell['mode'] ) && '' !== $cell['mode'] ) {
						$groups[ $namespace ]['granted'] = true;
						break 2;
					}
				}
			}
		}
		ksort( $groups );
		return $groups;
	}

	/**
	 * 後台一列。
	 *
	 * @param string                $prefix     前綴（樣板或 namespace）。
	 * @param string[]              $categories 這列有的方法類別。
	 * @param array<string, string> $grants     授權。
	 * @param bool                  $is_root    是不是 namespace 根。
	 * @return array<string, mixed>
	 */
	private static function admin_row( string $prefix, array $categories, array $grants, bool $is_root ): array {
		$cells = [];
		foreach ( self::CATEGORIES as $category ) {
			if ( ! in_array( $category, $categories, true ) ) {
				$cells[ $category ] = [ 'state' => 'na' ];
				continue;
			}
			$reason = self::blocked( $prefix, $category );
			if ( '' !== $reason ) {
				$cells[ $category ] = [
					'state'  => 'blocked',
					'reason' => $reason,
				];
				continue;
			}
			$key    = $category . ' ' . $prefix;
			$parent = self::match_grant( array_diff_key( $grants, [ $key => true ] ), $category, $prefix );
			$cells[ $category ] = [
				'state'     => YSGrantRepository::is_route_key( $key ) ? 'select' : 'na',
				'key'       => $key,
				'mode'      => $grants[ $key ] ?? '',
				'inherited' => null !== $parent ? $parent[0] : '',
			];
		}
		$sensitive = '';
		foreach ( self::SENSITIVE_PREFIXES as $sp => $why ) {
			if ( self::covers( $sp, $prefix ) || ( $is_root && self::covers( $prefix, $sp ) ) ) {
				$sensitive = YSRestRouteTexts::of( $why );
				break;
			}
		}
		return [
			'prefix'    => $prefix,
			'root'      => $is_root,
			'cells'     => $cells,
			'sensitive' => $sensitive,
		];
	}

	/**
	 * 某條路由的參數說明（rest-routes-list 給 route 時用）。
	 *
	 * @param string $template 樣板。
	 * @return array<string, mixed>|null
	 */
	public static function describe( string $template ): ?array {
		$server = rest_get_server();
		foreach ( self::table() as $entry ) {
			if ( $entry['template'] !== $template ) {
				continue;
			}
			$methods = [];
			foreach ( (array) ( $server->get_routes()[ $entry['pattern'] ] ?? [] ) as $handler ) {
				$args = [];
				foreach ( (array) ( $handler['args'] ?? [] ) as $name => $arg ) {
					if ( count( $args ) >= 60 ) {
						break;
					}
					$arg           = (array) $arg;
					$args[ $name ] = array_filter(
						[
							'type'        => $arg['type'] ?? null,
							'required'    => ! empty( $arg['required'] ) ? true : null,
							'description' => isset( $arg['description'] ) ? mb_substr( wp_strip_all_tags( (string) $arg['description'] ), 0, 200 ) : null,
							'enum'        => isset( $arg['enum'] ) && is_array( $arg['enum'] ) ? array_slice( array_values( $arg['enum'] ), 0, 30 ) : null,
							'default'     => isset( $arg['default'] ) && is_scalar( $arg['default'] ) ? $arg['default'] : null,
						],
						static fn( $v ) => null !== $v
					);
				}
				foreach ( array_keys( (array) ( $handler['methods'] ?? [] ) ) as $method ) {
					$methods[ strtoupper( (string) $method ) ] = $args;
				}
			}
			return [
				'route'     => $entry['template'],
				'namespace' => $entry['namespace'],
				'methods'   => $methods,
			];
		}
		return null;
	}
}
