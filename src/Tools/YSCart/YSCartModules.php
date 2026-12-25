<?php
/**
 * YS CART 的模組狀態（1.5.0，從 YSCartEnv 搬出來再補齊）：給 yscart-status 用，全部只讀
 *
 * - all()：這個網站裝了哪些 YS CART 附加外掛、有沒有啟用、版本、能不能更新、對應哪些設定區塊與工具。
 *   啟用、停用、更新用外掛工具（plugins-list、plugin-activate、plugin-deactivate、plugin-update）。
 * - license()：YS CART 的授權有沒有效（不回授權碼）。
 * - todos()：後台首頁上方的通知，也就是店家自己看得到的待處理事項（要處理的續約單、資料庫要整理…）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartModules {

	/** YS CART 後台首頁。 */
	private const HOME = 'admin.php?page=ys-cart';

	/**
	 * 附加外掛：外掛夾 => [ 啟用時才有的版本常數或類別（同 YSCartSettingsMap 的 needs）, 設定以外還有哪些工具, 說明, 商店設定裡的分頁 ]。
	 */
	private const ADDONS = [
		'ys-cart-affiliate'          => [ 'YS_AFF_VERSION', [ 'addon-read', 'addon-write' ], '佣金的核可與駁回、撥款不提供（動錢）。' ],
		'ys-cart-audiobooks'         => [ 'YS_AB_VERSION', [], '有聲書的系列、集數與檔案請到後台管理。' ],
		'ys-cart-blocksy'            => [ 'YS_CART_BLOCKSY_VERSION', [], '主題整合，設定在「外觀 → 自訂」。' ],
		'ys-cart-content-access'     => [ 'YS_CA_VERSION', [ 'content-access-packages-list', 'addon-read', 'addon-write' ], '' ],
		'ys-cart-ecpay'              => [ 'YS_CART_ECPAY_VERSION', [], '' ],
		'ys-cart-firstbank-twpay'    => [ 'YS_CART_FIRSTBANK_TWPAY_VERSION', [], '' ],
		'ys-cart-flavor-daily'       => [ '\YangSheep\YSCartFlavorDaily\ReportAdmin', [], '總表本身請到後台「報表」看。' ],
		'ys-cart-flavor-kit'         => [ '\YangSheep\YSCartFlavorKit\SettingsPage', [], '' ],
		'ys-cart-giveme-einvoice'    => [ 'YS_GIVEME_EINVOICE_VERSION', [ 'order-invoice-issue' ], '' ],
		'ys-cart-hct'                => [ 'YS_CART_HCT_VERSION', [], '出貨頁的取號、叫車不提供（會建立真的託運單）。' ],
		'ys-cart-jkopay'             => [ 'YS_CART_JKOPAY_VERSION', [], '' ],
		'ys-cart-linepay'            => [ 'YS_CART_LINEPAY_VERSION', [], '' ],
		'ys-cart-meian'              => [ 'YS_CART_MEIAN_VERSION', [], '', 'store_meian' ],
		'ys-cart-multi-temperature'  => [ 'YS_MT_VERSION', [ 'addon-read', 'addon-write' ], '' ],
		'ys-cart-newebpay'           => [ 'YS_CART_NEWEBPAY_VERSION', [], '' ],
		'ys-cart-paynow'             => [ 'YS_CART_PAYNOW_VERSION', [], '' ],
		'ys-cart-paynow-payment'     => [ 'YS_CART_PAYNOW_PAYMENT_VERSION', [], '' ],
		'ys-cart-preorder-custom'    => [ 'YS_CPOC_VERSION', [], '每個商品的預購與客製化欄位請到商品編輯頁設定。' ],
		'ys-cart-quickbuy'           => [ 'YS_QUICKBUY_VERSION', [], '拋單、補送、取消拋單請到後台操作。' ],
		'ys-cart-shipping-date'      => [ 'YS_CART_SHIPPING_DATE_VERSION', [], '' ],
		'ys-cart-smart-search'       => [ 'YS_SMART_SEARCH_VERSION', [ 'smart-search-stats', 'addon-read', 'addon-write' ], '清除搜尋紀錄不提供。' ],
		'ys-cart-smilepay-einvoice'  => [ 'YS_SMILEPAY_VERSION', [ 'order-invoice-issue' ], '' ],
		'ys-cart-tappay'             => [ 'YS_CART_TAPPAY_VERSION', [], '' ],
		'ys-cart-tcat'               => [ 'YS_CART_TCAT_VERSION', [], '' ],
		'ys-cart-watermark'          => [ 'YS_CW_VERSION', [], '每個商品要不要加浮水印，請到商品編輯頁設定。' ],
		'ys-cart-woocommerce-import' => [ 'YS_CWCI_VERSION', [], '匯入是一次性的動作，請到後台操作。' ],
		'ys-chat-widgets'            => [ 'YS_CHAT_WIDGETS_VERSION', [], '' ],
	];

	/**
	 * 裝在這個網站上的 YS CART 附加外掛（啟用的在前面）。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$new = get_site_transient( 'update_plugins' );
		$new = is_object( $new ) && isset( $new->response ) ? (array) $new->response : [];
		$out = [];
		foreach ( get_plugins() as $file => $data ) {
			$folder = dirname( (string) $file );
			if ( ! self::is_addon( $folder, (array) $data ) ) {
				continue;
			}
			$active = is_plugin_active( (string) $file );
			$known  = self::ADDONS[ $folder ] ?? null;
			$out[]  = array_filter(
				[
					'name'     => $folder,
					'title'    => (string) ( $data['Name'] ?? $folder ),
					'plugin'   => (string) $file,
					'version'  => (string) ( $data['Version'] ?? '' ),
					'active'   => $active,
					'update'   => (string) ( ( (array) ( $new[ $file ] ?? [] ) )['new_version'] ?? '' ),
					'settings' => $active && null !== $known ? self::settings( $known ) : [],
					'tools'    => $active && null !== $known ? array_map( static fn( string $tool ): string => 'yscart-' . $tool, $known[1] ) : [],
					'note'     => $active ? ( null === $known ? 'YS MCP 不認得這支附加外掛，它自己的設定頁請到後台操作。' : $known[2] ) : '沒有啟用；要用先用 plugin-activate 啟用。',
				],
				static fn( $one ): bool => '' !== $one && [] !== $one
			);
		}
		usort( $out, static fn( array $a, array $b ): int => [ ! $a['active'], $a['name'] ] <=> [ ! $b['active'], $b['name'] ] );
		return $out;
	}

	/**
	 * 是不是 YS CART 的附加外掛（純函式）：認得的、夾名是 ys-cart- 開頭的，或寫明需要 YS CART 的。
	 *
	 * @param string               $folder 外掛夾。
	 * @param array<string, mixed> $data   外掛標頭。
	 */
	public static function is_addon( string $folder, array $data ): bool {
		$needs = array_map( 'trim', explode( ',', (string) ( $data['RequiresPlugins'] ?? '' ) ) );
		return isset( self::ADDONS[ $folder ] ) || 0 === strpos( $folder, 'ys-cart-' ) || ( 'ys-cart' !== $folder && in_array( 'ys-cart', $needs, true ) );
	}

	/**
	 * 這支附加外掛的設定區塊（yscart-settings-get 的 section）。
	 *
	 * @param array<int, mixed> $known ADDONS 的一筆。
	 * @return string[]
	 */
	private static function settings( array $known ): array {
		$own = array_filter( YSCartSettingsMap::sections(), static fn( array $def ): bool => strtok( (string) ( $def['needs'] ?? '' ), '>' ) === $known[0] );
		return array_merge( array_map( 'strval', array_keys( $own ) ), isset( $known[3], YSCartSettingsLocator::store_tabs()[ substr( $known[3] ?? '', 6 ) ] ) ? [ $known[3] ] : [] );
	}

	/**
	 * YS CART 的授權：有沒有效、為什麼、什麼時候到期。授權碼不回；讀不到回 null。
	 *
	 * @return array<string, mixed>|null
	 */
	public static function license(): ?array {
		$state = '\YangSheep\Ecommerce\Access\YSAccessState';
		$guard = '\YangSheep\Ecommerce\Access\YSAccessGuard';
		try {
			if ( ! method_exists( $state, 'is_allowed' ) || ! method_exists( $state, 'get' ) ) {
				return null;
			}
			$now = (array) $state::get();
			$ok  = (bool) $state::is_allowed();
			$say = ! $ok && method_exists( $guard, 'reminder' ) ? (array) $guard::reminder() : [];
			return array_filter(
				[
					'ok'         => $ok,
					'status'     => $ok ? '' : (string) ( $say['label'] ?? ( $now['status'] ?? '' ) ),
					'message'    => (string) ( $say['page_text'] ?? '' ),
					'expires_at' => ! empty( $now['is_perpetual'] ) ? '' : (string) ( $now['expires_at'] ?? '' ),
					'page_url'   => $ok ? '' : admin_url( 'admin.php?page=ys-cart-license' ),
				],
				static fn( $one ): bool => '' !== $one
			);
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}
	}

	/**
	 * 待處理事項：後台首頁上方，YS CART 給這個帳號看的通知。讀不到（沒有權限、被轉回登入頁）時回原因，不能當成沒有事情。
	 *
	 * @return string[]|\WP_Error
	 */
	public static function todos() {
		$page = YSCartAdminSession::with( static fn( YSCartAdminSession $s ) => YSCartAdmin::open( $s, self::HOME ) );
		return is_wp_error( $page ) ? $page : YSCartAdmin::standing( $page['html'] );
	}
}
