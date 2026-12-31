<?php
/**
 * 工具（ability）的風險、模式與 MCP 表示法
 *
 * 風險三級：read／write／destructive。
 * - 本外掛自己的 ability（ys-mcp/…）：採用 meta.ys_risk。
 * - 第三方 ability：只看 annotations，不信它自己寫的 ys_risk（只會更嚴不會更鬆）：
 *   readonly=true → read；destructive=true → destructive；destructive=false → write；其他（沒寫）→ destructive。
 * - 1.2.0：annotations 跟工具說明對不上的已知 ability（RISK_OVERRIDES）照說明調嚴（只升不降）。
 *
 * 模式：auto（直接執行）、approval（先進核准佇列）。「永遠要核准」的工具不管授權存什麼都是 approval。
 *
 * @package YangSheep\MCP\Tools
 */

namespace YangSheep\MCP\Tools;

use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

final class YSAbilityPolicy {

	public const RISK_READ        = 'read';
	public const RISK_WRITE       = 'write';
	public const RISK_DESTRUCTIVE = 'destructive';

	public const MODE_AUTO     = 'auto';
	public const MODE_APPROVAL = 'approval';

	/** 本外掛的 ability 命名空間。 */
	public const OWN_NAMESPACE = 'ys-mcp/';

	/**
	 * 「永遠要核准」：刪使用者、改使用者角色、改網站網址、批次刪除（設計稿 §3.3）。
	 * P1 還沒有這些工具，名稱先保留，之後的工具包照這個名字註冊就自動套用；也可在 meta 設 ys_always_approval=true。
	 */
	public const ALWAYS_APPROVAL = [
		'ys-mcp/users-delete',
		'ys-mcp/user-delete',
		'ys-mcp/users-set-role',
		'ys-mcp/user-role-update',
		'ys-mcp/site-url-update',
		'ys-mcp/posts-bulk-delete',
		'ys-mcp/posts-bulk-trash',
		'ys-mcp/terms-bulk-delete',
		'ys-mcp/media-bulk-delete',
		'ys-mcp/comments-bulk-delete',
		// 1.4.0：blocksy-changeset-publish（寫入，預設自動）與 greenshift-class-upsert（破壞性，預設要核准）不在清單：
		// 站主自己維護全站外觀，管理員可以在授權裡設自動或要核准。還原快照會整份換回設定，照樣永遠要核准。
		'ys-mcp/blocksy-restore',
		'ys-mcp/multilingual-ai-translate-post', // 花 API 費用
		'ys-mcp/option-update', // 改全站設定（sec1）。
		'ys-mcp/woocommerce-order-refund-create',
		'ys-mcp/woocommerce-order-status-update',
		// v0.2 W1：帳號、外掛與主題、排程事件（ability 定義另外也帶 always_approval）。
		'ys-mcp/user-create',
		'ys-mcp/user-password-reset-send',
		'ys-mcp/plugin-activate',
		'ys-mcp/plugin-deactivate',
		'ys-mcp/plugin-update',
		'ys-mcp/theme-activate',
		'ys-mcp/theme-update',
		'ys-mcp/cron-event-run',
		'ys-mcp/yscart-order-status-update', // v0.2 W2：寄信、庫存、購物金連動。
		'ys-mcp/yscart-product-delete',
		'ys-mcp/yscart-settings-update', // 含金流物流設定。
		'ys-mcp/yscart-addon-write',
		'ys-mcp/yscart-promotion-set-active',
		'ys-mcp/yscart-global-tabs-update', // v0.4：改所有商品頁。
		'ys-mcp/yscart-custom-shipping-update', // v0.4：運費＝改價。
		'ys-mcp/module-option-patch', // v0.2 int2：自建模組自己的 ys_* 設定也改得到（定義另外也帶 always_approval）。
		// 0.4.0-beta.1：WooCommerce 10.9 起的官方 ability，比照 ys-mcp/woocommerce-order-status-update（寄信、庫存、外部串接）。
		'woocommerce/order-update-status',
		// 1.2.0：Elementor 官方 ability（Elementor 4.4 起開 MCP 時註冊）。改全站樣式與設定、發布、還原修訂版、上傳媒體、
		// 開匿名預覽連結、讀主機與外掛資訊（含管理員 email）：一律要網站管理員核准。
		'elementor/manage-classes',
		'elementor/manage-global-variable',
		'elementor/manage-default-styles',
		'elementor/manage-component',
		'elementor/manage-experiments',
		'elementor/clear-cache',
		'elementor/publish-document',
		'elementor/manage-revisions',
		'elementor/upload-media',
		'elementor/request-media-upload',
		'elementor/enable-agent-ready',
		'elementor/create-preview-link',
		'elementor/get-system-info',
		// 1.2.0 審查：改全域類別的優先順序（全站樣式）；annotations 寫 readonly、但會刪頁首頁尾與表單資料的兩支（見 RISK_OVERRIDES）。
		'elementor/reorder-classes',
		'elementor/manage-site-parts',
		'elementor/manage-form-submissions',
	];

	/**
	 * 1.2.0：annotations 跟工具說明對不上的已知 ability：風險照這裡寫的（只升不降，risk_from_meta()），why 寫在工具說明與文件。
	 * Elementor 4.4.2 這兩支標 readonly=true、destructive=false，說明卻寫會刪除或覆寫資料；YS MCP 照說明當破壞性，另外列在「永遠要核准」。
	 */
	public const RISK_OVERRIDES = [
		'elementor/manage-site-parts'       => [
			'risk' => self::RISK_DESTRUCTIVE,
			'why'  => 'Elementor 把這個工具標成唯讀（readonly），但說明寫它能 create、update、delete 頁首、頁尾、單篇與彙整範本、彈出視窗等全站區塊（裝了 Elementor Pro 時是真的會改）。annotations 跟說明對不上，YS MCP 照說明當成破壞性操作，一律要網站管理員核准。',
		],
		'elementor/manage-form-submissions' => [
			'risk' => self::RISK_DESTRUCTIVE,
			'why'  => 'Elementor 把這個工具標成唯讀（readonly），但說明寫它能把表單送出資料移到垃圾桶（trash）、覆寫顧客送出的欄位值（update_values）。annotations 跟說明對不上，YS MCP 照說明當成破壞性操作，一律要網站管理員核准。',
		],
	];

	/**
	 * 0.4.0-beta.1：封鎖的命名空間（不列、不能授權、預設組合不含、已存的授權也叫不到）。
	 * mcp-adapter/：官方 MCP Adapter 的 execute-ability 能執行任何已註冊的 ability，等於繞過 YS MCP 逐工具的授權、權限上限與核准。
	 */
	public const BLOCKED_NAMESPACES = [ 'mcp-adapter/' ];

	/**
	 * 0.4.0-beta.1：已知官方 ability 的條件核准說明（工具說明用；判斷在 known_approval_when()）。
	 * 比照本外掛同類工具：寄信給顧客、商品上架、改價、永久刪除要核准。
	 */
	public const KNOWN_APPROVAL_NOTES = [
		'woocommerce/order-add-note' => 'customer_note 為真（筆記寄給顧客）時一定要網站管理員核准。',
		'woocommerce/product-create' => '沒帶 status（WooCommerce 預設直接上架），或 status 不是 draft、pending、private 時，一定要網站管理員核准；要免核准請明確帶 status: "draft"。',
		'woocommerce/product-update' => '改 regular_price、sale_price（改價），或 status 改成 draft、pending、private 以外的狀態（上架）時一定要網站管理員核准。',
		'woocommerce/product-delete' => 'force 為真（永久刪除、不進垃圾桶）時一定要網站管理員核准。',
	];

	/**
	 * 1.2.0：已知官方 ability 依輸入升級風險的說明（工具說明用；判斷在 known_risk_when()）。
	 * 這幾種情況當成破壞性、一定要核准（授權設自動也一樣）。
	 */
	public const KNOWN_RISK_NOTES = [
		'elementor/manage-elements'   => 'operations 裡有 delete（刪除元素），或目標是全站區塊（Elementor 範本庫的頁首、頁尾、單篇與彙整範本、彈出視窗、Kit，以及元件、浮動按鈕；修訂版看它的原文）時，當成破壞性操作，一定要網站管理員核准（不是網站管理員的人在「我的核准單」不能核准）。',
		'elementor/build-composition' => 'mode 是 replace_children（先刪掉 parent_id 底下原有的元素），或目標是全站區塊（Elementor 範本庫的頁首、頁尾、單篇與彙整範本、彈出視窗、Kit，以及元件、浮動按鈕；修訂版看它的原文）時，當成破壞性操作，一定要網站管理員核准（不是網站管理員的人在「我的核准單」不能核准）。',
	];

	/**
	 * 1.2.0 審查：其他帶文章 ID 的 Elementor 官方寫入工具（update-page-settings、manage-site-parts…）的條件說明。
	 * 判斷在 known_risk_when()，哪些工具適用看 known_risk_applies()。
	 */
	public const ELEMENTOR_SITE_PART_NOTE = '指到的文章（post_id 這類參數）是全站區塊（Elementor 範本庫的頁首、頁尾、單篇與彙整範本、彈出視窗、Kit，以及元件、浮動按鈕；修訂版看它的原文）時，當成破壞性操作，一定要網站管理員核准（不是網站管理員的人在「我的核准單」不能核准）。';

	/** 風險顯示文字。 */
	public const RISK_LABELS = [
		self::RISK_READ        => '讀取',
		self::RISK_WRITE       => '寫入',
		self::RISK_DESTRUCTIVE => '破壞性',
	];

	/**
	 * 1.8.0：風險的顯示文字（目前畫面的語言）。RISK_LABELS 只當原文與「認不認得」的判斷用。
	 *
	 * @return array<string, string>
	 */
	public static function risk_labels(): array {
		return [
			self::RISK_READ        => __( '讀取', 'ys-mcp' ),
			self::RISK_WRITE       => __( '寫入', 'ys-mcp' ),
			self::RISK_DESTRUCTIVE => __( '破壞性', 'ys-mcp' ),
		];
	}

	/**
	 * 1.8.0：一種風險的顯示文字（不認得的原樣）。
	 *
	 * @param string $risk 風險。
	 */
	public static function risk_label( string $risk ): string {
		return self::risk_labels()[ $risk ] ?? $risk;
	}

	/**
	 * 這個名稱是不是本外掛的 ability。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function is_own( string $name ): bool {
		return 0 === strpos( $name, self::OWN_NAMESPACE );
	}

	/**
	 * 0.4.0-beta.1：這個 ability 是否封鎖（BLOCKED_NAMESPACES；提供者宣告不給 MCP 用的，is_mcp_private()；
	 * 加上 filter 加的名稱或命名空間；filter 只能加不能減）。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function is_blocked( string $name ): bool {
		foreach ( self::BLOCKED_NAMESPACES as $ns ) {
			if ( 0 === strpos( $name, $ns ) ) {
				return true;
			}
		}
		if ( self::is_own( $name ) ) {
			return false;
		}
		if ( self::is_mcp_private( $name ) ) {
			return true;
		}
		/**
		 * 額外封鎖的 ability：完整名稱（ns/name），或以 / 結尾的整個命名空間（ns/）。只能加，內建的 mcp-adapter/ 拿不掉。
		 *
		 * @param string[] $extra 名稱或命名空間。
		 */
		$extra = (array) apply_filters( 'ys_mcp_blocked_abilities', [] );
		foreach ( $extra as $item ) {
			if ( ! is_string( $item ) || '' === $item ) {
				continue;
			}
			if ( $item === $name || ( '/' === substr( $item, -1 ) && 0 === strpos( $name, $item ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 1.2.0：封鎖的原因（給命令列等不經後台畫面的授權路徑說明；沒封鎖回空字串）。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function blocked_reason( string $name ): string {
		if ( ! self::is_blocked( $name ) ) {
			return '';
		}
		if ( self::is_mcp_private( $name ) ) {
			return "{$name} 的提供者宣告不開放給 MCP 使用（meta.mcp.public=false），YS MCP 照宣告不能授權。";
		}
		foreach ( self::BLOCKED_NAMESPACES as $ns ) {
			if ( 0 === strpos( $name, $ns ) ) {
				return "{$name} 已被 YS MCP 封鎖，不能授權：{$ns} 開頭的工具能代為執行任何 ability，會繞過 YS MCP 逐工具的授權與核准。";
			}
		}
		return "{$name} 已被 YS MCP 封鎖（filter ys_mcp_blocked_abilities），不能授權。";
	}

	/**
	 * 0.4.0-beta.1：第三方 ability 的提供者宣告不給 MCP 用（照 meta.mcp.public，見 is_mcp_private_meta()）。
	 * 本外掛自己的、沒註冊的回 false（沒註冊的本來就列不出、叫不到）。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function is_mcp_private( string $name ): bool {
		if ( self::is_own( $name ) || ! function_exists( 'wp_get_ability' ) ) {
			return false;
		}
		// 查不到時 wp_get_ability 會印 _doing_it_wrong，先用 wp_has_ability。
		if ( function_exists( 'wp_has_ability' ) && ! wp_has_ability( $name ) ) {
			return false;
		}
		$ability = wp_get_ability( $name );
		return $ability instanceof \WP_Ability && self::is_mcp_private_meta( (array) $ability->get_meta() );
	}

	/**
	 * meta 是否宣告不給 MCP 用（純函式）。照官方 MCP Adapter（WordPress/mcp-adapter，McpAbilityExposure）的規則：
	 * - meta.mcp 不是陣列（格式錯）：不公開（失敗即關閉）；
	 * - meta.mcp.public 有值：轉成布林，false＝不公開；
	 * - 沒寫 meta.mcp.public：不算宣告（照舊由管理員逐一勾選授權）。官方 Adapter 這時改看 meta.public（核心 7.1 預設 false），
	 *   YS MCP 不跟：核心預設 false 等於所有沒寫的 ability 都不公開，而 YS MCP 本來就是管理員逐一勾的白名單。
	 *
	 * @param array<string, mixed> $meta ability 的 meta。
	 */
	public static function is_mcp_private_meta( array $meta ): bool {
		if ( ! isset( $meta['mcp'] ) ) {
			return false;
		}
		if ( ! is_array( $meta['mcp'] ) ) {
			return true;
		}
		return isset( $meta['mcp']['public'] ) && ! (bool) $meta['mcp']['public'];
	}

	/**
	 * 0.4.0-beta.1：已知官方 ability 的條件核准（純函式）。不認得的名稱回 null；認得的回這一次要不要核准。
	 * 輸入不是陣列（不該發生）一律要核准（只會更嚴）。
	 *
	 * @param string $name  ability 名稱。
	 * @param mixed  $input 已驗證的輸入。
	 */
	public static function known_approval_when( string $name, $input ): ?bool {
		if ( ! isset( self::KNOWN_APPROVAL_NOTES[ $name ] ) ) {
			return null;
		}
		if ( ! is_array( $input ) ) {
			return true;
		}
		// 只有明確是不會公開的狀態才放行（寧可多擋）：WooCommerce 建商品時沒帶 status 預設就是 publish。
		$quiet    = [ 'draft', 'pending', 'private' ];
		$status   = $input['status'] ?? null;
		$has_stat = array_key_exists( 'status', $input );
		switch ( $name ) {
			case 'woocommerce/order-add-note':
				// 照 WooCommerce 實際用的 (bool) 轉型判斷："false"、"1"、1 在 Woo 那邊都會變 true。
				return (bool) ( $input['customer_note'] ?? false );
			case 'woocommerce/product-create':
				return ! in_array( $status, $quiet, true );
			case 'woocommerce/product-update':
				return ( $has_stat && ! in_array( $status, $quiet, true ) ) || array_key_exists( 'regular_price', $input ) || array_key_exists( 'sale_price', $input );
			case 'woocommerce/product-delete':
				return (bool) ( $input['force'] ?? false );
		}
		return true;
	}

	/**
	 * 0.4.0-beta.1：已知官方 ability 的條件核准說明（沒有回空字串）。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function known_approval_note( string $name ): string {
		return isset( self::KNOWN_APPROVAL_NOTES[ $name ] ) ? YSI18n::ai( self::KNOWN_APPROVAL_NOTES[ $name ] ) : '';
	}

	/**
	 * 名稱是否在「永遠要核准」清單（含 filter 加的；filter 只能加不能減）。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function is_always_approval_name( string $name ): bool {
		/**
		 * 額外的「永遠要核准」ability 名稱。只能加，內建清單不會被拿掉。
		 *
		 * @param string[] $extra 名稱清單。
		 */
		$extra = (array) apply_filters( 'ys_mcp_always_approval_abilities', [] );
		if ( in_array( $name, self::ALWAYS_APPROVAL, true ) || in_array( $name, array_filter( $extra, 'is_string' ), true ) ) {
			return true;
		}
		// 註冊點（0.3.0-beta.1）：模組認領自己的 ability 時宣告 approval=always（只能加嚴）。
		if ( self::is_own( $name ) ) {
			return false;
		}
		try {
			return \YangSheep\MCP\Tools\Modules\YSModuleRegistrations::always_approval( $name );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * 這個 ability 是否永遠要核准（名稱清單或 meta.ys_always_approval）。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function is_always_approval( \WP_Ability $ability ): bool {
		return self::is_always_approval_name( $ability->get_name() ) || true === $ability->get_meta_item( 'ys_always_approval', false );
	}

	/**
	 * 這個 ability 的輸入會不會送到顧客手上（寄信、顧客在「我的帳戶」看得到）：meta.ys_customer_facing=true。
	 * 是的話，輸入裡有遮蔽值就拒絕（YSToolCaller::customer_content_check）。第三方 ability 也可以宣告（只會更嚴）。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function is_customer_facing( \WP_Ability $ability ): bool {
		return true === $ability->get_meta_item( 'ys_customer_facing', false );
	}

	/**
	 * 1.5.0：改前的值都寫在核准單上、再改回去就好的工具（改設定）：meta.ys_reversible=true。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function is_reversible( \WP_Ability $ability ): bool {
		return true === $ability->get_meta_item( 'ys_reversible', false );
	}

	/**
	 * 1.4.7：這個 ability 執行期間的 option 變更，清頁面快取時怎麼算（YSCachePurger::begin() 的參數）：
	 * - meta.ys_changes_options=true（本外掛的工具包寫 changes_options）：直接改設定，每個 option 都算，清整站。
	 * - 第三方明講 meta.ys_changes_options=false、本外掛其他的寫入工具：只算每一頁都會用到的設定，別的外掛順帶寫的不算。
	 * - 沒宣告的第三方 ability、cron-event-run（跑別的外掛的排程）、rest-request 的設定路由與外掛路由：不知道會改什麼，
	 *   這次沒有改到公開的內容才每個都算。rest-request 的 WordPress 內容路由（/wp/v2/ 的文章、媒體、分類…）照改內容的工具算。
	 *
	 * @param \WP_Ability $ability 能力。
	 * @param mixed       $input   這次的輸入（rest-request 看路徑）。
	 */
	public static function option_scope( \WP_Ability $ability, $input = null ): string {
		$declared = $ability->get_meta_item( 'ys_changes_options', null );
		if ( true === $declared ) {
			return YSCachePurger::OPTIONS_ALL;
		}
		$name = $ability->get_name();
		if ( self::OWN_NAMESPACE . 'rest-request' === $name ) {
			$path  = is_array( $input ) && is_string( $input['path'] ?? null ) ? $input['path'] : '';
			$known = 1 === preg_match( '#^/+wp/v2/(?!settings(?:/|$))#i', $path );
		} elseif ( self::is_own( $name ) ) {
			// 本外掛的工具包沒寫 changes_options 也會註冊成 false（YSPackRegistry），不能當成明講。
			$known = self::OWN_NAMESPACE . 'cron-event-run' !== $name;
		} else {
			$known = false === $declared;
		}
		return $known ? YSCachePurger::OPTIONS_GLOBAL : YSCachePurger::OPTIONS_ALONE;
	}

	/**
	 * 依名稱與 meta 判斷風險（純函式，方便測試）。
	 *
	 * @param string               $name ability 名稱。
	 * @param array<string, mixed> $meta ability meta。
	 */
	public static function risk_from_meta( string $name, array $meta ): string {
		if ( self::is_own( $name ) ) {
			$declared = (string) ( $meta['ys_risk'] ?? '' );
			if ( isset( self::RISK_LABELS[ $declared ] ) ) {
				return $declared;
			}
		}
		$risk = self::risk_from_annotations( $name, $meta );
		// 1.2.0：annotations 跟說明對不上的已知 ability（RISK_OVERRIDES）照說明調嚴，只升不降。
		if ( isset( self::RISK_OVERRIDES[ $name ] ) ) {
			$risk = self::stricter_risk( $risk, self::RISK_OVERRIDES[ $name ]['risk'] );
		}
		return $risk;
	}

	/**
	 * annotations（與 elementor/ 的資源宣告）→ 風險。
	 *
	 * @param string               $name ability 名稱。
	 * @param array<string, mixed> $meta ability meta。
	 */
	private static function risk_from_annotations( string $name, array $meta ): string {
		$ann = is_array( $meta['annotations'] ?? null ) ? $meta['annotations'] : [];
		if ( true === ( $ann['destructive'] ?? null ) ) {
			return self::RISK_DESTRUCTIVE;
		}
		if ( true === ( $ann['readonly'] ?? null ) ) {
			return self::RISK_READ;
		}
		if ( false === ( $ann['destructive'] ?? null ) ) {
			return self::RISK_WRITE;
		}
		// 1.2.0：沒寫 readonly、destructive，但宣告成 MCP 資源（meta.mcp.type=resource）：MCP 規格的資源是唯讀的，當讀取。
		// 只認 elementor/（審查 M2）：資源宣告是提供者自己寫的、會把風險放鬆，YS MCP 只對核對過的提供者採用——Elementor 4.4.2 的
		// 7 支資源（global-classes-resource 等）都沒有輸入參數、只回資料。其他命名空間沒寫 annotations 的資源照舊當破壞性
		//（跟「第三方沒寫 annotations 當破壞性」一致）；要當讀取請提供者寫 readonly=true。readonly=false 這種有寫的照上面的規則。
		if ( \YangSheep\MCP\Tools\Elementor\YSElementorOfficial::is_official( $name ) && ( ! array_key_exists( 'readonly', $ann ) || null === $ann['readonly'] ) ) {
			$mcp = $meta['mcp'] ?? null;
			if ( is_array( $mcp ) && 'resource' === ( $mcp['type'] ?? null ) ) {
				return self::RISK_READ;
			}
		}
		return self::RISK_DESTRUCTIVE; // 沒寫 annotations：當成最危險的
	}

	/**
	 * 1.2.0：RISK_OVERRIDES 的原因（工具說明用；沒有回空字串）。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function risk_override_note( string $name ): string {
		return isset( self::RISK_OVERRIDES[ $name ] ) ? YSI18n::ai( self::RISK_OVERRIDES[ $name ]['why'] ) : '';
	}

	/**
	 * 風險的嚴重程度（read 0、write 1、destructive 2；不認得的當 destructive）。
	 *
	 * @param string $risk 風險。
	 */
	public static function risk_rank( string $risk ): int {
		if ( self::RISK_READ === $risk ) {
			return 0;
		}
		return self::RISK_WRITE === $risk ? 1 : 2;
	}

	/**
	 * 1.2.0：已知官方 ability 依輸入升級的風險（純判斷＋讀文章類型）。不升級回 null，升級回新的風險（目前只有 destructive）。
	 * 輸入不是陣列（不該發生）一律當破壞性（只會更嚴）。
	 *
	 * @param string $name  ability 名稱。
	 * @param mixed  $input 已驗證的輸入。
	 */
	public static function known_risk_when( string $name, $input ): ?string {
		if ( ! isset( self::KNOWN_RISK_NOTES[ $name ] ) && ! \YangSheep\MCP\Tools\Elementor\YSElementorOfficial::is_official( $name ) ) {
			return null;
		}
		if ( ! is_array( $input ) ) {
			return self::RISK_DESTRUCTIVE;
		}
		return '' !== \YangSheep\MCP\Tools\Elementor\YSElementorOfficial::destructive_reason( $name, $input ) ? self::RISK_DESTRUCTIVE : null;
	}

	/**
	 * 1.2.0：這個 ability 套不套內建的依輸入升級規則：KNOWN_RISK_NOTES 的兩支，以及其他 Elementor 官方的非唯讀工具裡
	 * input_schema 有指到文章參數的（審查 S2：update-page-settings、manage-site-parts、manage-revisions、manage-component、
	 * create-preview-link…，目標是全站區塊就升級）。唯讀的不套（讀頁首不用核准）。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function known_risk_applies( \WP_Ability $ability ): bool {
		$name = $ability->get_name();
		if ( isset( self::KNOWN_RISK_NOTES[ $name ] ) ) {
			return true;
		}
		return \YangSheep\MCP\Tools\Elementor\YSElementorOfficial::is_official( $name )
			&& self::RISK_READ !== self::risk( $ability )
			&& \YangSheep\MCP\Tools\Elementor\YSElementorOfficial::targets_posts( $ability->get_input_schema() );
	}

	/**
	 * 1.2.0：依輸入升級風險的回呼（meta.ys_risk_when：callable( mixed $input ): string|null，回 read／write／destructive，
	 * null 或空字串＝不改）。只會升不會降，所以第三方宣告了也照用。內建規則（known_risk_applies()）也適用時兩邊都跑、取較嚴的
	 *（審查 M3：宣告不能把內建規則判成破壞性的降回去）。動態政策的工具（本外掛的 rest-request）由動態政策決定，不套這個。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function risk_when( \WP_Ability $ability ): ?callable {
		$declared = $ability->get_meta_item( 'ys_risk_when', null );
		$declared = null !== $declared && is_callable( $declared ) ? $declared : null;
		if ( ! self::known_risk_applies( $ability ) ) {
			return $declared;
		}
		$name = $ability->get_name();
		if ( null === $declared ) {
			return static fn( $input ): ?string => self::known_risk_when( $name, $input );
		}
		return static fn( $input ): ?string => self::strictest_risk( [ self::known_risk_when( $name, $input ), call_user_func( $declared, $input ) ] );
	}

	/**
	 * 1.6.0：判斷這次呼叫是不是只預覽、什麼都不寫的回呼（meta.ys_preview_when：callable( mixed $input ): bool，例：檔案匯入的
	 * dry_run）。會放寬核准，所以只認本外掛的工具，別的外掛宣告了不算。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function preview_when( \WP_Ability $ability ): ?callable {
		$declared = self::is_own( $ability->get_name() ) ? $ability->get_meta_item( 'ys_preview_when', null ) : null;
		return null !== $declared && is_callable( $declared ) ? $declared : null;
	}

	/**
	 * 1.2.0：幾個依輸入升級的結果取最嚴的（null、空字串、false＝不改；不認得的值當破壞性）。全部都不改回 null。
	 *
	 * @param array<int, mixed> $values 各規則的回傳值。
	 */
	public static function strictest_risk( array $values ): ?string {
		$out = null;
		foreach ( $values as $raw ) {
			if ( null === $raw || '' === $raw || false === $raw ) {
				continue;
			}
			$risk = is_string( $raw ) && isset( self::RISK_LABELS[ $raw ] ) ? $raw : self::RISK_DESTRUCTIVE;
			if ( null === $out || self::risk_rank( $risk ) > self::risk_rank( $out ) ) {
				$out = $risk;
			}
		}
		return $out;
	}

	/**
	 * 1.2.0：依輸入升級風險的說明（工具說明用；沒有回空字串）。KNOWN_RISK_NOTES 以外的 Elementor 官方工具用全站區塊的說明
	 *（呼叫端只在 risk_when() 有回呼時才用，也就是 known_risk_applies() 成立或 ability 自己宣告了 ys_risk_when）。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function known_risk_note( string $name ): string {
		if ( isset( self::KNOWN_RISK_NOTES[ $name ] ) ) {
			return YSI18n::ai( self::KNOWN_RISK_NOTES[ $name ] );
		}
		return \YangSheep\MCP\Tools\Elementor\YSElementorOfficial::is_official( $name ) ? YSI18n::ai( self::ELEMENTOR_SITE_PART_NOTE ) : '';
	}

	/**
	 * 1.2.0：套用依輸入升級的結果：回傳值不認得（不是 null、空字串或三種風險）＝當破壞性；只取比目前嚴的。
	 *
	 * @param string $current 目前的風險。
	 * @param mixed  $raised  回呼的回傳值。
	 */
	public static function stricter_risk( string $current, $raised ): string {
		if ( null === $raised || '' === $raised || false === $raised ) {
			return $current;
		}
		$raised = is_string( $raised ) && isset( self::RISK_LABELS[ $raised ] ) ? $raised : self::RISK_DESTRUCTIVE;
		return self::risk_rank( $raised ) > self::risk_rank( $current ) ? $raised : $current;
	}

	/**
	 * ability 的風險。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function risk( \WP_Ability $ability ): string {
		return self::risk_from_meta( $ability->get_name(), $ability->get_meta() );
	}

	/**
	 * 剛授權時的預設模式：破壞性要核准，其他自動。
	 *
	 * @param string $risk 風險。
	 */
	public static function default_mode( string $risk ): string {
		return self::RISK_DESTRUCTIVE === $risk ? self::MODE_APPROVAL : self::MODE_AUTO;
	}

	/**
	 * 這個 ability 剛授權時的預設模式：永遠要核准的、模組註冊時宣告 approval（0.3.0-beta.1）的、
	 * 本外掛工具定義寫 default_approval（1.1.0）的是 approval，其他照風險。
	 * 模組宣告只能加嚴：破壞性的宣告 auto 在註冊時就拒收。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function default_mode_for( \WP_Ability $ability ): string {
		if ( self::is_always_approval( $ability ) ) {
			return self::MODE_APPROVAL;
		}
		// 1.1.0：本外掛工具宣告「預設要核准」（例：updraftplus-backup-db）；管理員之後可以改成自動。
		if ( self::is_own( $ability->get_name() ) && true === $ability->get_meta_item( 'ys_default_approval', false ) ) {
			return self::MODE_APPROVAL;
		}
		if ( ! self::is_own( $ability->get_name() ) ) {
			try {
				$declared = \YangSheep\MCP\Tools\Modules\YSModuleRegistrations::ability_approval( $ability->get_name() );
			} catch ( \Throwable $e ) {
				$declared = '';
			}
			if ( 'approval' === $declared ) {
				return self::MODE_APPROVAL;
			}
		}
		return self::default_mode( self::risk( $ability ) );
	}

	/**
	 * 實際生效的模式。
	 *
	 * @param string $risk            風險（保留給之後的規則用）。
	 * @param string $grant_mode      授權存的模式。
	 * @param bool   $always_approval 是否永遠要核准。
	 */
	public static function effective_mode( string $risk, string $grant_mode, bool $always_approval ): string {
		unset( $risk );
		if ( $always_approval ) {
			return self::MODE_APPROVAL;
		}
		return self::MODE_AUTO === $grant_mode ? self::MODE_AUTO : self::MODE_APPROVAL;
	}

	/**
	 * 存授權前清理模式：永遠要核准的一律 approval；不認得的值也當 approval。
	 *
	 * @param string $ability_name ability 名稱。
	 * @param string $mode         送來的模式。
	 */
	public static function sanitize_mode( string $ability_name, string $mode ): string {
		if ( self::is_always_approval_name( $ability_name ) ) {
			return self::MODE_APPROVAL;
		}
		if ( function_exists( 'wp_get_ability' ) ) {
			$ability = wp_get_ability( $ability_name );
			if ( $ability instanceof \WP_Ability && true === $ability->get_meta_item( 'ys_always_approval', false ) ) {
				return self::MODE_APPROVAL;
			}
			// 動態政策的工具（例：rest-request）：模式由每次呼叫算出來，授權本身一律存 auto。
			if ( $ability instanceof \WP_Ability && self::is_dynamic( $ability ) ) {
				return self::MODE_AUTO;
			}
		}
		return self::MODE_AUTO === $mode ? self::MODE_AUTO : self::MODE_APPROVAL;
	}

	/**
	 * MCP 工具名：/ 換成 __（例：ys-mcp/posts-list → ys-mcp__posts-list）。
	 *
	 * @param string $ability_name ability 名稱。
	 */
	public static function tool_name( string $ability_name ): string {
		return str_replace( '/', '__', $ability_name );
	}

	/**
	 * MCP 工具的 annotations（四個提示一律給布林值）。
	 *
	 * @param \WP_Ability $ability ability。
	 * @return array<string, mixed>
	 */
	public static function mcp_annotations( \WP_Ability $ability ): array {
		$risk = self::risk( $ability );
		$ann  = $ability->get_meta_item( 'annotations', [] );
		$ann  = is_array( $ann ) ? $ann : [];
		return [
			'title'           => $ability->get_label(),
			'readOnlyHint'    => self::RISK_READ === $risk,
			'destructiveHint' => self::RISK_DESTRUCTIVE === $risk,
			'idempotentHint'  => true === ( $ann['idempotent'] ?? null ),
			'openWorldHint'   => false,
		];
	}

	/**
	 * 列在 tools/list 前、tools/call 執行前的一般能力檢查（不帶物件）。
	 *
	 * - 本外掛的工具：meta.ys_capability（沒寫＝manage_options）。
	 * - 第三方的：只看 meta 有宣告的 ys_capability（沒宣告就放行；授權在 YSToolCatalog::granted() 已經過濾）。
	 *   不用空輸入呼叫它的 permission_callback：很多 ability 的權限要看輸入裡的物件（例如 edit_post 對某篇），
	 *   空輸入一律被拒，會把有權限的人也擋掉。逐物件的檢查由 tools/call 用真實輸入呼叫 check_permissions()。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function user_can_list( \WP_Ability $ability ): bool {
		$cap = self::general_capability( $ability );
		if ( self::is_own( $ability->get_name() ) ) {
			return '' !== $cap && current_user_can( $cap );
		}
		return '' === $cap || current_user_can( $cap );
	}

	/**
	 * 一般能力：本外掛的看 meta.ys_capability（預設 manage_options）；第三方的只看有宣告的 ys_capability（沒有回空字串）。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function general_capability( \WP_Ability $ability ): string {
		$cap = $ability->get_meta_item( 'ys_capability', self::is_own( $ability->get_name() ) ? 'manage_options' : '' );
		return is_string( $cap ) ? trim( $cap ) : '';
	}

	/**
	 * ability 宣告的核准前驗證回呼（meta.ys_validate）：callable( mixed $input ): true|\WP_Error。
	 * 核心在開核准單之前、以及每次執行前呼叫（唯讀防護下）；沒宣告或不能呼叫回 null。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function validator( \WP_Ability $ability ): ?callable {
		$callback = $ability->get_meta_item( 'ys_validate', null );
		return null !== $callback && is_callable( $callback ) ? $callback : null;
	}

	/**
	 * 本外掛 ability 宣告的動態政策（meta.ys_dynamic_policy）：callable( mixed $input ): array{risk:string,mode:string}|\WP_Error。
	 * 只認本外掛的 ability（第三方宣告了也不理，不能拿來放寬自己的風險或模式）。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function dynamic_policy( \WP_Ability $ability ): ?callable {
		if ( ! self::is_own( $ability->get_name() ) ) {
			return null;
		}
		$callback = $ability->get_meta_item( 'ys_dynamic_policy', null );
		return null !== $callback && is_callable( $callback ) ? $callback : null;
	}

	/**
	 * ability 宣告的條件核准（meta.ys_approval_when）：callable( mixed $input ): bool，回 true＝這一次一定要核准。
	 * 只會讓模式更嚴（自動 → 核准），所以第三方宣告了也照用。沒宣告時，已知的官方 ability（0.4.0-beta.1，KNOWN_APPROVAL_NOTES）
	 * 用內建規則；都沒有或不能呼叫回 null。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function approval_when( \WP_Ability $ability ): ?callable {
		$callback = $ability->get_meta_item( 'ys_approval_when', null );
		if ( null !== $callback && is_callable( $callback ) ) {
			return $callback;
		}
		$name = $ability->get_name();
		if ( isset( self::KNOWN_APPROVAL_NOTES[ $name ] ) ) {
			return static fn( $input ): bool => false !== self::known_approval_when( $name, $input );
		}
		return null;
	}

	/**
	 * 是否為動態政策的工具（風險與模式逐次計算）。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function is_dynamic( \WP_Ability $ability ): bool {
		return null !== self::dynamic_policy( $ability );
	}

	/**
	 * 動態政策回傳值的清理：風險不認得＝destructive、模式不認得＝approval（只會更嚴）。
	 *
	 * @param mixed $raw 回呼回傳值。
	 * @return array{risk:string,mode:string}|\WP_Error
	 */
	public static function normalize_policy( $raw ) {
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		if ( ! is_array( $raw ) ) {
			return new \WP_Error( 'policy_invalid', '這個工具的授權判斷沒有回傳結果，已拒絕。' );
		}
		$risk = (string) ( $raw['risk'] ?? '' );
		$mode = (string) ( $raw['mode'] ?? '' );
		return [
			'risk' => isset( self::RISK_LABELS[ $risk ] ) ? $risk : self::RISK_DESTRUCTIVE,
			'mode' => self::MODE_AUTO === $mode ? self::MODE_AUTO : self::MODE_APPROVAL,
		];
	}

	/**
	 * ability 宣告的核准單預覽回呼（meta.ys_preview）：callable( mixed $input ): array|\WP_Error|null。
	 * 由 YSPackRegistry::approval_preview() 經 filter ys_mcp_approval_preview 呼叫。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function previewer( \WP_Ability $ability ): ?callable {
		$callback = $ability->get_meta_item( 'ys_preview', null );
		return null !== $callback && is_callable( $callback ) ? $callback : null;
	}
}
