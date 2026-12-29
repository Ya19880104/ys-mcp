<?php
/**
 * YS MCP 發布前最後修正（fix3）自我測試（在 WordPress 內執行）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-fix3.php
 * 涵蓋（編號對應修正項目）：
 * 1. yscart-product-update 的 fields 改白名單：價格、特價、庫存、訂閱週期、試用、下載限制、稅別、贈品、加購、數位檔、可升級商品、
 *    樣板列（規格、屬性、頁籤）、hidden 欄位、沒列的欄位一律拒絕；有開單前驗證（不開核准單）；fields 裡的描述也要過描述檢查。
 *    另讀這個站的 YS CART 原始碼（有的話）與 3.0.2 的欄位清單交叉比對：白名單以外的欄位全部拒絕。
 * 2. ys-paynow-payment、ys-payuni-agent 與所有發布到 Hub／GitHub 的自家外掛算產品；Update URI 指向 YANGSHEEP、
 *    Hub 已知清單（hub client 的更新快取）也算產品；白名單蓋過排除時仍標成產品；黑名單設定照常生效。
 * 3. 鍵值型資料表：同一列有欄位值像秘密名稱（key、secret、token、hash、password、iv、salt…）就遮蔽同列其他文字欄位；
 *    個資判斷看欄位註解；mc_id、ubn、統編、身分證一律是個資；鍵值表的值欄位不能比對內容、不能排序；show_pii 時 JSON 裡的秘密照遮。
 * 4. yscart-promotion-set-active 預覽列出折扣類型與值、門檻、期間、使用次數、適用範圍；100% 折扣、大金額、發放型規則加 danger。
 * 5. REST：/wc-admin/options 與任何以 /options、/settings 為路徑段的路由全部方法封鎖；寫入封鎖字加 option；POST /wc-admin 不能授權。
 * 6. 模組白名單蓋過產品排除時：設定、REST 寫入、資料表查詢一致擋下。
 * 7. HIGH_CAPS 用 YS CART 實際的 manage_ys_ecommerce。
 * 8. 未付款訂單改收件人、email、電話也要核准，預覽列出改前改後。
 * 9. README 寫了模組設定與資料表的保護、會寄給顧客的工具的遮蔽值規則。
 *
 * 只對本輪自己建立的東西寫入或刪除（名稱一律 ysmcpfix3 開頭：REST 測試路由只在這次請求、YS MCP 自己的模組設定測完還原）。
 * 任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Core\YSRestRoutes;
use YangSheep\MCP\Tools\Core\YSUserTools;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModulePii;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Modules\YSModuleTableQuery;
use YangSheep\MCP\Tools\Modules\YSModuleTableTools;
use YangSheep\MCP\Tools\YSCart\YSCartOrderTools;
use YangSheep\MCP\Tools\YSCart\YSCartPack;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;
use YangSheep\MCP\Tools\YSCart\YSCartPromotionRow;
use YangSheep\MCP\Tools\YSCart\YSCartRecordTools;
use YangSheep\MCP\Database\YSTableMaker;

$ys_f3_fail  = 0;
$ys_f3_pass  = 0;
$ys_f3_check = static function ( string $label, bool $ok ) use ( &$ys_f3_fail, &$ys_f3_pass ): void {
	if ( $ok ) {
		++$ys_f3_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_f3_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_f3_try = static function ( string $label, callable $fn ) use ( $ys_f3_check ): void {
	try {
		$ys_f3_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_f3_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 160 ) . '）', false );
	}
};
$ys_f3_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';
$ys_f3_say  = static function ( string $text ): void {
	echo '      ' . $text . "\n";
};
$ys_f3_text = static fn( array $rows ): string => implode( ' | ', array_map( static fn( $r ) => ( $r['label'] ?? '' ) . '：' . ( $r['value'] ?? '' ) . ( isset( $r['tone'] ) ? '［' . $r['tone'] . '］' : '' ), $rows ) );

// 清理清單（最後一定跑）。
$ys_f3_cleanup = [];

// ═══════════════ 1. product-update 的 fields 白名單 ═══════════════

$ys_f3_plan = static function ( array $input, bool $update = true ) {
	$m = new \ReflectionMethod( YSCartProductTools::class, 'plan_common' );
	$m->setAccessible( true );
	return $m->invoke( null, $input, $update );
};

// 必須擋下的欄位（逐條列）＋樣板列、hidden、沒列的。
$ys_f3_blocked_fields = [
	// 價格、特價（另有核准工具）
	'price', 'sale_price', 'sale_price_from', 'sale_price_to', 'cost_price',
	// 庫存（另有工具）
	'stock_qty', 'low_stock_threshold',
	// 訂閱、下載、稅別、贈品、加購
	'billing_period', 'billing_interval', 'trial_days', 'subscription_skip_policy',
	'download_limit', 'download_expiry_days', 'access_type', 'tax_type', 'is_gift', 'is_addon',
	// 數位檔、可升級商品
	'ys_ec_product_digital_files', 'ys_ec_product_digital_files[0][url]', 'ys_ec_product_digital_files[new_1][label]', 'ys_ec_product_digital_file_ids[]',
	'upgrade_to_products[]', 'upgrade_to_products[0]',
	// 狀態、類型、系統欄位
	'status', 'publish_at', 'unpublish_at', 'type', 'product_id', 'save_draft', 'ys_ec_variants_deleted', 'ys_ec_enable_downloads', 'ys_ec_form_complete',
	// 樣板列與 hidden（規格、屬性、頁籤、圖片網址直填）
	'variants[0][price]', 'variants[__INDEX__][sale_price]', 'attributes[0][values]', 'ys_ec_tabs[__K__][title]', 'ys_ec_tabs_globals[3][mode]', 'ys_ec_tabs_present',
	'image_url', 'gallery_urls[]', 'description_gallery[]',
	// 物流、樣式、add-on（拿不準一律不開放）
	'allowed_shipping_methods[]', 'custom_css', 'ys_cw_enabled_files[]', 'ys_cw_product_watermark_present', 'ys_mt_layer', 'ys_mt_layer_present',
	// 虛擬、優惠資格（有具名參數，fields 不收）與沒列的欄位
	'is_virtual', 'no_coupon', 'no_discount', 'no_credit', 'ysmcpfix3_unknown_field',
];

$ys_f3_try( '[1] fields 帶價格、庫存、訂閱、試用、下載、稅別、贈品、加購、數位檔、可升級商品、樣板列、hidden、沒列的欄位：一律 ys_mcp_yscart_field_not_allowed', static function () use ( $ys_f3_plan, $ys_f3_blocked_fields, $ys_f3_code, $ys_f3_say ): bool {
	$bad = [];
	foreach ( $ys_f3_blocked_fields as $field ) {
		$r = $ys_f3_plan( [ 'product_id' => 1, 'fields' => [ $field => '1' ] ] );
		if ( 'ys_mcp_yscart_field_not_allowed' !== $ys_f3_code( $r ) ) {
			$bad[] = $field . '＝' . ( is_wp_error( $r ) ? $ys_f3_code( $r ) : '放行' );
		}
	}
	if ( [] !== $bad ) {
		$ys_f3_say( '沒擋：' . implode( '、', $bad ) );
	}
	return [] === $bad;
} );

$ys_f3_try( '[1b] product-create 也套同一份白名單：fields 帶訂閱、試用、下載、贈品、數位檔一律擋；type 只收 simple／variable', static function () use ( $ys_f3_code, $ys_f3_say ): bool {
	$bad = [];
	foreach ( [ 'billing_period', 'billing_interval', 'trial_days', 'download_limit', 'is_gift', 'ys_ec_product_digital_files[0][url]', 'ysmcpfix3_unknown_field' ] as $field ) {
		$r = YSCartProductTools::create( [ 'title' => 'ysmcpfix3 新增', 'fields' => [ $field => '1' ] ] );
		if ( 'ys_mcp_yscart_field_not_allowed' !== $ys_f3_code( $r ) ) {
			$bad[] = $field;
		}
	}
	foreach ( [ 'subscription', 'digital', 'gift' ] as $type ) {
		$r = YSCartProductTools::create( [ 'title' => 'ysmcpfix3 新增', 'type' => $type ] );
		if ( 'ys_mcp_yscart_field_not_allowed' !== $ys_f3_code( $r ) ) {
			$bad[] = 'type=' . $type;
		}
	}
	if ( [] !== $bad ) {
		$ys_f3_say( '沒擋：' . implode( '、', $bad ) );
	}
	return [] === $bad;
} );

$ys_f3_try( '[1] 白名單常數存在，而且不含任何被擋欄位', static function () use ( $ys_f3_blocked_fields, $ys_f3_say ): bool {
	$allow = YSCartProductTools::UPDATE_FIELDS;
	$clash = array_values( array_intersect( $allow, $ys_f3_blocked_fields ) );
	$ys_f3_say( '白名單：' . implode( '、', $allow ) );
	return is_array( $allow ) && [] !== $allow && [] === $clash;
} );

$ys_f3_try( '[1] 白名單內的內容與顯示欄位照常放行（名稱、網址代稱、描述、短描述、SKU、重量尺寸、分類、SEO、精選、排序）', static function () use ( $ys_f3_plan, $ys_f3_say ): bool {
	$ok = [
		'title'               => 'ysmcpfix3 名稱',
		'slug'                => 'ysmcpfix3-slug',
		'description'         => '<p>ysmcpfix3 描述</p>',
		'short_description'   => 'ysmcpfix3 短描述',
		'sku'                 => 'YSMCPFIX3-SKU',
		'weight'              => '1.5',
		'length'              => '10',
		'width'               => '20',
		'height'              => '30',
		'category_ids[]'      => [ '1' ],
		'seo_title'           => 'ysmcpfix3 SEO',
		'seo_description'     => 'ysmcpfix3 SEO 描述',
		'og_title'            => 'ysmcpfix3 OG',
		'og_description'      => 'ysmcpfix3 OG 描述',
		'og_image_url'        => 'https://example.com/ysmcpfix3.jpg',
		'robots_directives[]' => [ 'noindex' ],
		'is_featured'         => true,
		'sort_order'          => '3',
	];
	foreach ( $ok as $field => $value ) {
		$r = $ys_f3_plan( [ 'product_id' => 1, 'fields' => [ $field => $value ] ] );
		if ( is_wp_error( $r ) ) {
			$ys_f3_say( "被擋：{$field}（" . $r->get_error_code() . '）' );
			return false;
		}
	}
	return true;
} );

$ys_f3_try( '[1] fields 裡的 description 也要過描述檢查（<script> 拒收，不能繞過具名參數的檢查）', static function () use ( $ys_f3_plan, $ys_f3_code ): bool {
	$r = $ys_f3_plan( [ 'product_id' => 1, 'fields' => [ 'description' => '<p>x</p><script>alert(1)</script>' ] ] );
	return 'ys_mcp_yscart_description_rejected' === $ys_f3_code( $r );
} );

$ys_f3_try( '[1] YS CART 3.0.2 商品表單送出的全部欄位：白名單以外的一律拒絕（YSProductAdmin::handle_save 與頁籤區塊）', static function () use ( $ys_f3_plan, $ys_f3_code, $ys_f3_say ): bool {
	// 來源：worktrees/wt-3021-int-dryrun-1124（a1fdf5d0）src/Admin/YSProductAdmin.php、YSProductTabsEditorSection.php 的 $_POST 鍵與欄位常數。
	$source = [ 'access_type', 'allowed_shipping_methods', 'attributes', 'billing_interval', 'billing_period', 'category_ids', 'cost_price', 'custom_css', 'description', 'description_gallery', 'download_expiry_days', 'download_limit', 'gallery_urls', 'height', 'image_url', 'is_addon', 'is_featured', 'is_gift', 'is_virtual', 'length', 'low_stock_threshold', 'no_coupon', 'no_credit', 'no_discount', 'og_description', 'og_image_url', 'og_title', 'price', 'product_id', 'product_ids', 'publish_at', 'robots_directives', 'sale_price', 'sale_price_from', 'sale_price_to', 'save_draft', 'seo_description', 'seo_title', 'short_description', 'sku', 'slug', 'sort_order', 'status', 'stock_qty', 'subscription_skip_policy', 'tax_type', 'title', 'trial_days', 'type', 'unpublish_at', 'upgrade_to_products', 'variants', 'weight', 'width', 'ys_ec_product_bulk_action', 'ys_ec_product_digital_files', '_ys_ec_product_nonce', 'ys_ec_form_complete', 'ys_ec_variants_deleted', 'ys_ec_tabs_present', 'ys_ec_tabs_baseline', 'ys_ec_tabs', 'ys_ec_tabs_globals', 'ys_ec_tabs_description_active' ];
	$allow  = YSCartProductTools::UPDATE_FIELDS;
	$bad    = [];
	$opened = 0;
	foreach ( $source as $key ) {
		foreach ( [ $key, $key . '[]', $key . '[0]' ] as $name ) {
			$r = $ys_f3_plan( [ 'product_id' => 1, 'fields' => [ $name => '1' ] ] );
			if ( in_array( $name, $allow, true ) ) {
				++$opened;
				if ( is_wp_error( $r ) ) {
					$bad[] = $name . '（白名單卻被擋）';
				}
				continue;
			}
			if ( 'ys_mcp_yscart_field_not_allowed' !== $ys_f3_code( $r ) ) {
				$bad[] = $name;
			}
		}
	}
	$ys_f3_say( '3.0.2 欄位 ' . count( $source ) . ' 個；開放 ' . $opened . ' 個名稱' );
	if ( [] !== $bad ) {
		$ys_f3_say( '不符：' . implode( '、', $bad ) );
	}
	return [] === $bad && $opened > 0;
} );

$ys_f3_try( '[1] 這個站的 YS CART 原始碼（有的話）：表單送出的欄位，白名單以外的一律拒絕', static function () use ( $ys_f3_plan, $ys_f3_code, $ys_f3_say ): bool {
	$file = WP_PLUGIN_DIR . '/ys-cart/src/Admin/YSProductAdmin.php';
	if ( ! is_readable( $file ) ) {
		$ys_f3_say( '這個站沒有 YS CART 原始碼，略過（3.0.2 的清單上一項已比對）' );
		return true;
	}
	preg_match_all( '/\$_POST\[\s*\'([A-Za-z0-9_]+)\'/', (string) file_get_contents( $file ), $m ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$keys = array_values( array_unique( $m[1] ) );
	$bad  = [];
	foreach ( $keys as $key ) {
		if ( in_array( $key, YSCartProductTools::UPDATE_FIELDS, true ) || in_array( $key . '[]', YSCartProductTools::UPDATE_FIELDS, true ) ) {
			continue;
		}
		if ( 'ys_mcp_yscart_field_not_allowed' !== $ys_f3_code( $ys_f3_plan( [ 'product_id' => 1, 'fields' => [ $key => '1' ] ] ) ) ) {
			$bad[] = $key;
		}
	}
	$ys_f3_say( '站上 YS CART 的 $_POST 鍵 ' . count( $keys ) . ' 個' );
	if ( [] !== $bad ) {
		$ys_f3_say( '沒擋：' . implode( '、', $bad ) );
	}
	return [] === $bad && [] !== $keys;
} );

$ys_f3_try( '[1] product-update 有開單前驗證：被擋欄位在核准關卡之前就拒絕（不開核准單、核准表筆數不變）', static function () use ( $ys_f3_blocked_fields, $ys_f3_code, $ys_f3_say ): bool {
	global $wpdb;
	$def = ( new YSCartPack() )->abilities()['product-update'] ?? [];
	if ( ! is_callable( $def['validate'] ?? null ) ) {
		$ys_f3_say( 'product-update 沒有 validate' );
		return false;
	}
	$ability = new \WP_Ability(
		'ys-mcp/ysmcpfix3-product-update',
		[
			'label'               => 'ysmcpfix3 驗證測試',
			'description'         => 'ysmcpfix3',
			'category'            => 'site',
			'execute_callback'    => '__return_true',
			'permission_callback' => '__return_true',
			'meta'                => [ 'ys_validate' => $def['validate'] ],
		]
	);
	$table  = YSTableMaker::table( 'approvals' );
	$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$bad    = [];
	foreach ( $ys_f3_blocked_fields as $field ) {
		$r = YSToolCaller::pre_validate( $ability, [ 'product_id' => 1, 'expected_hash' => str_repeat( '0', 32 ), 'fields' => [ $field => '1' ] ] );
		if ( 'ys_mcp_yscart_field_not_allowed' !== $ys_f3_code( $r ) ) {
			$bad[] = $field . '＝' . ( true === $r ? '通過' : $ys_f3_code( $r ) );
		}
	}
	$after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( [] !== $bad ) {
		$ys_f3_say( '開單前沒擋：' . implode( '、', $bad ) );
	}
	$ok = YSToolCaller::pre_validate( $ability, [ 'product_id' => 1, 'expected_hash' => str_repeat( '0', 32 ), 'fields' => [ 'seo_title' => 'ysmcpfix3' ] ] );
	return [] === $bad && $before === $after && true === $ok;
} );

$ys_f3_try( '[1] product-update 說明不再叫 AI 用 fields 改 add-on 欄位，並寫明 fields 只收白名單', static function (): bool {
	$desc = (string) ( ( new YSCartPack() )->abilities()['product-update']['description'] ?? '' );
	return false === strpos( $desc, 'ys_cw_' ) && false !== strpos( $desc, '白名單' );
} );

// ═══════════════ 2. 產品型外掛判斷 ═══════════════

$ys_f3_ctx = [
	'kind'      => 'plugin',
	'wporg'     => false,
	'own_hosts' => [ 'yangsheep.com.tw', 'yangsheep.art' ],
	'authors'   => [],
	'allowlist' => [],
	'blocklist' => [],
];
$ys_f3_head = [
	'name'        => 'x',
	'author'      => 'YANGSHEEP DESIGN',
	'author_uri'  => 'https://yangsheep.com.tw',
	'plugin_uri'  => '',
	'update_uri'  => '',
	'text_domain' => '',
];

$ys_f3_try( '[2] ys-paynow-payment、ys-payuni-agent 是產品（excluded＝product），不再被當成自建模組', static function () use ( $ys_f3_ctx, $ys_f3_head, $ys_f3_say ): bool {
	foreach ( [ 'ys-paynow-payment', 'ys-payuni-agent' ] as $slug ) {
		$r = YSModuleDetector::classify( $slug, $ys_f3_head, $ys_f3_ctx );
		if ( 'product' !== $r['excluded'] || '' === (string) ( $r['product'] ?? '' ) ) {
			$ys_f3_say( "{$slug}：excluded=" . $r['excluded'] . ' product=' . (string) ( $r['product'] ?? '（沒有）' ) );
			return false;
		}
	}
	return true;
} );

$ys_f3_try( '[2] 發布到 Hub 或 GitHub 的自家外掛全部算產品', static function () use ( $ys_f3_say ): bool {
	// 自家外掛裡內嵌 Hub Client 或從 GitHub 發布的 ys-*、yangsheep-*，加兩個金流外掛（ys-paynow-payment、ys-payuni-agent）。
	$products = [
		'ys-admin-cache', 'ys-admin-menu', 'ys-aitranslate-via-translatepress', 'ys-cart', 'ys-cart-affiliate', 'ys-cart-audiobooks',
		'ys-cart-blocksy', 'ys-cart-content-access', 'ys-cart-ecpay', 'ys-cart-giveme-einvoice', 'ys-cart-hct', 'ys-cart-jkopay',
		'ys-cart-multi-temperature', 'ys-cart-newebpay', 'ys-cart-paynow', 'ys-cart-quickbuy', 'ys-cart-shipping-date',
		'ys-cart-smart-search', 'ys-cart-smilepay-einvoice', 'ys-cart-tcat', 'ys-cart-watermark', 'ys-cart-woocommerce-import',
		'ys-chat-widgets', 'ys-editor-scope-wrapper', 'ys-enhance-couse', 'ys-enhance-hosting', 'ys-fluentcart-order-statuses',
		'ys-fluentcart-price-calculator', 'ys-fluentcart-store-credit', 'ys-fluentcart-blocksy', 'ys-helcim-gateway', 'ys-helcim-via-fluentcart',
		'ys-loco-ai-gemini', 'ys-mcp', 'ys-paynow-payment', 'ys-paynow-shipping', 'ys-payuni-agent', 'ys-plugin-hub', 'ys-plugin-hub-client',
		'ys-plugin-products', 'ys-product-builder', 'ys-raq-addons', 'ys-shopline-via-woocommerce', 'ys-starter-plugin',
		'ys-translatepress-addons', 'ys-webp-tools', 'yangsheep-checkout-optimizer', 'yangsheep-hide-category',
	];
	$miss = array_values( array_filter( $products, static fn( $s ) => ! YSModuleDetector::is_product( $s ) ) );
	if ( [] !== $miss ) {
		$ys_f3_say( '不是產品：' . implode( '、', $miss ) );
	}
	return [] === $miss;
} );

$ys_f3_try( '[2] 站台自建模組（ys-novaexplore-site、ys-acmecorp、ys-ac-blocks）不算產品', static function (): bool {
	foreach ( [ 'ys-novaexplore-site', 'ys-acmecorp', 'ys-ac-blocks' ] as $slug ) {
		if ( YSModuleDetector::is_product( $slug ) ) {
			return false;
		}
	}
	return true;
} );

$ys_f3_try( '[2] 通用規則：Update URI 指向 yangsheep.com.tw（含子網域）＝產品；長得像但不是的主機不算', static function () use ( $ys_f3_ctx, $ys_f3_head, $ys_f3_say ): bool {
	$cases = [
		'https://yangsheep.com.tw/wp-json/ys-hub/v1/plugin/acme' => true,
		'https://hub.yangsheep.com.tw/acme'                     => true,
		'yangsheep.com.tw'                                       => true,
		'https://evil-yangsheep.com.tw/acme'                     => false,
		'https://yangsheep.com.tw.evil.example/acme'             => false,
		'https://wordpress.org/plugins/acme/'                    => false,
		''                                                       => false,
	];
	foreach ( $cases as $uri => $want ) {
		$r   = YSModuleDetector::classify( 'acme-ysmcpfix3', [ 'update_uri' => $uri ] + $ys_f3_head, $ys_f3_ctx );
		$got = '' !== (string) ( $r['product'] ?? '' ) && '' !== $r['excluded'];
		if ( $got !== $want ) {
			$ys_f3_say( "Update URI「{$uri}」：excluded=" . $r['excluded'] . ' product=' . (string) ( $r['product'] ?? '' ) );
			return false;
		}
	}
	return true;
} );

$ys_f3_try( '[2] 通用規則：在 Hub 已知清單（hub client 的更新快取）＝產品；快取解析只收字串鍵', static function () use ( $ys_f3_ctx, $ys_f3_head ): bool {
	$r     = YSModuleDetector::classify( 'acme-ysmcpfix3', $ys_f3_head, [ 'hub_known' => true ] + $ys_f3_ctx );
	$plain = YSModuleDetector::classify( 'acme-ysmcpfix3', $ys_f3_head, $ys_f3_ctx );
	$known = YSModuleDetector::hub_known_from( [ 'acme-ysmcpfix3' => [ 'version' => '1.0' ], 0 => [ 'slug' => 'x' ], 'Bad Slug!' => [] ] );
	return '' !== $r['excluded'] && '' !== (string) ( $r['product'] ?? '' )
		&& '' === $plain['excluded'] && '' === (string) ( $plain['product'] ?? '' )
		&& [ 'acme-ysmcpfix3' ] === $known && [] === YSModuleDetector::hub_known_from( false );
} );

$ys_f3_try( '[2] 這個站的 Hub 已知清單照實讀（hub client 快取的鍵）', static function () use ( $ys_f3_say ): bool {
	$cached = get_site_transient( 'ys_hub_update_data' );
	$known  = YSModuleDetector::hub_known_slugs();
	$ys_f3_say( 'Hub 已知：' . ( [] === $known ? '（沒有快取）' : implode( '、', array_slice( $known, 0, 20 ) ) ) );
	return YSModuleDetector::hub_known_from( $cached ) === $known;
} );

$ys_f3_try( '[2] 白名單可以蓋過產品排除（excluded 空），但 product 標記保留；黑名單照樣最優先', static function () use ( $ys_f3_ctx, $ys_f3_head ): bool {
	$allowed = YSModuleDetector::classify( 'ys-paynow-payment', $ys_f3_head, [ 'allowlist' => [ 'ys-paynow-payment' ] ] + $ys_f3_ctx );
	$both    = YSModuleDetector::classify( 'ys-paynow-payment', $ys_f3_head, [ 'allowlist' => [ 'ys-paynow-payment' ], 'blocklist' => [ 'ys-paynow-payment' ] ] + $ys_f3_ctx );
	$module  = YSModuleDetector::classify( 'ys-ysmcpfix3-mod', $ys_f3_head, [ 'blocklist' => [ 'ys-ysmcpfix3-mod' ] ] + $ys_f3_ctx );
	return '' === $allowed['excluded'] && '' !== (string) ( $allowed['product'] ?? '' )
		&& 'blocklist' === $both['excluded'] && 'blocklist' === $module['excluded'];
} );

// 設定（YS MCP 自己的模組白名單／黑名單）：測完還原。
$ys_f3_saved_allow = YSSettings::get( 'module_allowlist' );
$ys_f3_saved_block = YSSettings::get( 'module_blocklist' );
$ys_f3_cleanup[]   = static function () use ( $ys_f3_saved_allow, $ys_f3_saved_block ): void {
	YSSettings::set( 'module_allowlist', (string) $ys_f3_saved_allow );
	YSSettings::set( 'module_blocklist', (string) $ys_f3_saved_block );
	YSModuleRegistry::reset();
	YSModuleOptionGuard::reset();
};
$ys_f3_reset = static function (): void {
	YSModuleRegistry::reset();
	YSModuleOptionGuard::reset();
	YSRestRoutes::reset();
};

// 找一個這個站啟用中的產品型外掛（內嵌 Hub Client 或在產品清單）來測白名單與黑名單設定。
// 優先挑內嵌 Hub Client、namespace 不在既有「自家產品只准 GET」清單的（ys-webp-tools、ys-raq-addons）：修之前白名單會讓它的 REST 可寫。
$ys_f3_product_slug = '';
$ys_f3_found        = [];
foreach ( YSModuleDetector::candidates() as $ys_f3_slug => $ys_f3_info ) {
	if ( 'plugin' === ( $ys_f3_info['kind'] ?? '' ) && 'ys-mcp' !== $ys_f3_slug && in_array( (string) ( $ys_f3_info['excluded'] ?? '' ), [ 'product', 'hub_client', 'hub_update', 'hub_known' ], true ) && 0 === strpos( (string) $ys_f3_slug, 'ys-' ) ) {
		$ys_f3_found[] = (string) $ys_f3_slug;
	}
}
foreach ( [ 'ys-webp-tools', 'ys-raq-addons' ] as $ys_f3_pref ) {
	if ( in_array( $ys_f3_pref, $ys_f3_found, true ) ) {
		$ys_f3_product_slug = $ys_f3_pref;
		break;
	}
}
if ( '' === $ys_f3_product_slug && [] !== $ys_f3_found ) {
	$ys_f3_product_slug = $ys_f3_found[0];
}
$ys_f3_say( '用來測設定的產品型外掛：' . ( '' !== $ys_f3_product_slug ? $ys_f3_product_slug : '（這個站沒有，設定相關測項略過）' ) );

$ys_f3_try( '[2] 這個站啟用中的 ys-*／yangsheep-* 外掛：沒註冊的一個都不被當成自建模組（產品全部排除）；用註冊點註冊的產品型外掛會列出、但保留產品標記', static function () use ( $ys_f3_say ): bool {
	YSModuleRegistry::reset();
	$leak = [];
	$mark = [];
	foreach ( YSModuleDetector::modules() as $slug => $info ) {
		if ( 'plugin' !== ( $info['kind'] ?? '' ) || ( 0 !== strpos( (string) $slug, 'ys-' ) && 0 !== strpos( (string) $slug, 'yangsheep-' ) ) ) {
			continue;
		}
		// 0.3.0-beta.1 註冊點：產品型外掛自己註冊時出現在模組清單（設定一律唯讀、資料表不開放、REST 寫入照擋），產品標記要留著。
		if ( in_array( 'registered', (array) ( $info['reasons'] ?? [] ), true ) ) {
			if ( YSModuleDetector::is_product( (string) $slug ) && '' === (string) ( $info['product'] ?? '' ) ) {
				$mark[] = $slug;
			}
			continue;
		}
		$leak[] = $slug;
	}
	$ys_f3_say( '偵測到的模組：' . implode( '、', array_keys( YSModuleDetector::modules() ) ) );
	if ( [] !== $leak ) {
		$ys_f3_say( '沒註冊卻被當成自建模組：' . implode( '、', $leak ) );
	}
	if ( [] !== $mark ) {
		$ys_f3_say( '有註冊但產品標記不見：' . implode( '、', $mark ) );
	}
	return [] === $leak && [] === $mark;
} );

if ( '' !== $ys_f3_product_slug ) {
	$ys_f3_try( '[2] 黑名單設定（YS MCP 設定頁存的 module_blocklist）照常生效：連白名單一起設也是黑名單優先', static function () use ( $ys_f3_product_slug, $ys_f3_reset ): bool {
		YSSettings::set( 'module_allowlist', $ys_f3_product_slug );
		YSSettings::set( 'module_blocklist', $ys_f3_product_slug . "\nysmcpfix3-other" );
		$ys_f3_reset();
		$info = YSModuleDetector::candidates()[ $ys_f3_product_slug ] ?? [];
		$set  = YSModuleDetector::settings();
		$ok   = 'blocklist' === ( $info['excluded'] ?? '' ) && in_array( 'ysmcpfix3-other', $set['blocklist'], true ) && ! isset( YSModuleDetector::modules()[ $ys_f3_product_slug ] );
		YSSettings::set( 'module_blocklist', '' );
		$ys_f3_reset();
		return $ok;
	} );
}

// ═══════════════ 3. 鍵值型資料表、欄位註解、個資名稱 ═══════════════

$ys_f3_kv_cols = [
	'id'            => 'bigint(20) unsigned',
	'setting_key'   => 'varchar(191)',
	'setting_value' => 'varchar(255)',
	'note'          => 'varchar(100)',
	'updated_at'    => 'datetime',
	'kind'          => "enum('a','b')",
];

$ys_f3_try( '[3] 同一列有欄位值像秘密名稱（hash_key、HashIV、api_secret、MerchantKey、token、password、salt、iv、key）：同列其他文字欄位遮蔽，名稱欄與數字欄保留', static function () use ( $ys_f3_kv_cols, $ys_f3_say ): bool {
	foreach ( [ 'hash_key', 'HashIV', 'api_secret', 'MerchantKey', 'token', 'password', 'salt', 'iv', 'key', 'sign_key', 'aes-key', 'client.secret' ] as $name ) {
		foreach ( [ false, true ] as $show ) {
			$r   = YSModulePii::mask_row( [ 'id' => '7', 'setting_key' => $name, 'setting_value' => 'ysmcpfix3-PLAIN-VALUE', 'note' => 'ysmcpfix3-note', 'updated_at' => '2026-11-25 10:00:00', 'kind' => 'a' ], $ys_f3_kv_cols, $show );
			$row = $r['row'];
			if ( false !== strpos( (string) $row['setting_value'], 'ysmcpfix3-PLAIN-VALUE' ) || false !== strpos( (string) $row['note'], 'ysmcpfix3-note' ) || $name !== $row['setting_key'] || '7' !== (string) $row['id'] ) {
				$ys_f3_say( "沒遮好：{$name}（show_pii=" . ( $show ? 'true' : 'false' ) . '）→ ' . wp_json_encode( $row, JSON_UNESCAPED_UNICODE ) );
				return false;
			}
		}
	}
	return true;
} );

$ys_f3_try( '[3] 值不像秘密名稱的列照常顯示（color／red、shipping_fee／60、monkey、keyboard_layout）', static function () use ( $ys_f3_kv_cols, $ys_f3_say ): bool {
	foreach ( [ 'color', 'shipping_fee', 'monkey', 'keyboard_layout', '顏色' ] as $name ) {
		$r = YSModulePii::mask_row( [ 'id' => '1', 'setting_key' => $name, 'setting_value' => 'ysmcpfix3-visible', 'note' => 'n', 'updated_at' => '2026-11-25 10:00:00', 'kind' => 'b' ], $ys_f3_kv_cols, false );
		if ( 'ysmcpfix3-visible' !== $r['row']['setting_value'] ) {
			$ys_f3_say( "誤遮：{$name}" );
			return false;
		}
	}
	return true;
} );

$ys_f3_try( '[3] 判斷值像不像秘密名稱：識別字形狀才算（句子、長文字、JSON 不算）', static function (): bool {
	return YSModulePii::looks_like_secret_name( 'HashKey' ) && YSModulePii::looks_like_secret_name( 'payuni_hash_iv' ) && YSModulePii::looks_like_secret_name( 'ACCESS_TOKEN' )
		&& ! YSModulePii::looks_like_secret_name( 'please enter your key here' ) && ! YSModulePii::looks_like_secret_name( 'monkey' )
		&& ! YSModulePii::looks_like_secret_name( '{"key":"x"}' ) && ! YSModulePii::looks_like_secret_name( str_repeat( 'key_', 30 ) );
} );

$ys_f3_try( '[3] 個資判斷看欄位註解：註解寫身分證、email、電話、統一編號的欄位是個資', static function (): bool {
	$cols = [
		'c1' => 'varchar(20)',
		'c2' => 'varchar(100)',
		'c3' => 'varchar(20)',
		'c4' => 'varchar(20)',
		'c5' => 'varchar(20)',
	];
	$info = YSModulePii::classify( $cols, [ 'c1' => '身分證字號', 'c2' => 'customer email', 'c3' => '聯絡電話', 'c4' => '統一編號', 'c5' => '排序' ] );
	return 'pii' === $info['kinds']['c1'] && 'pii' === $info['kinds']['c2'] && 'pii' === $info['kinds']['c3'] && 'pii' === $info['kinds']['c4']
		&& '' === $info['kinds']['c5'] && true === $info['pii_table'];
} );

$ys_f3_try( '[3] 註解寫密碼、金鑰的欄位是秘密（永遠遮蔽）', static function (): bool {
	$info = YSModulePii::classify( [ 'c1' => 'varchar(100)', 'c2' => 'varchar(100)' ], [ 'c1' => 'API secret key', 'c2' => '商店顯示名稱' ] );
	return 'secret' === $info['kinds']['c1'] && '' === $info['kinds']['c2'];
} );

$ys_f3_try( '[3] mc_id、ubn、buyer_ubn、統編、身分證、tax_id、carrier_id 這類名稱一律是個資', static function () use ( $ys_f3_say ): bool {
	foreach ( [ 'mc_id', 'ubn', 'buyer_ubn', 'company_ubn', '統編', '身分證', 'tax_id', 'vat_number', 'carrier_id', 'carrier_num', 'id_number', 'national_id' ] as $name ) {
		if ( ! YSModulePii::is_pii_name( $name ) ) {
			$ys_f3_say( "不是個資：{$name}" );
			return false;
		}
	}
	return true;
} );

$ys_f3_try( '[3] 鍵值表（有 key 類與 value 類欄位）：value 欄位不能比對內容、不能排序（只准 is_null／not_null），key 欄位照常可篩選', static function () use ( $ys_f3_kv_cols, $ys_f3_code, $ys_f3_say ): bool {
	$meta = [];
	foreach ( $ys_f3_kv_cols as $name => $type ) {
		$meta[ $name ] = [
			'type' => $type,
			'kind' => '',
		];
	}
	$t   = 'wp_ysmcpfix3_kv';
	$bad = [];
	foreach ( [ 'eq', 'ne', 'starts_with', 'contains', 'gt', 'in', 'between' ] as $op ) {
		$cond = [ 'column' => 'setting_value', 'op' => $op ];
		if ( in_array( $op, [ 'in', 'between' ], true ) ) {
			$cond['values'] = [ 'a', 'b' ];
		} else {
			$cond['value'] = 'a';
		}
		if ( 'ys_mcp_table_kv_value' !== $ys_f3_code( YSModuleTableQuery::build( $t, $meta, [ 'where' => [ $cond ] ], true ) ) ) {
			$bad[] = $op;
		}
	}
	if ( 'ys_mcp_table_kv_value' !== $ys_f3_code( YSModuleTableQuery::build( $t, $meta, [ 'order_by' => [ 'setting_value' ] ], true ) ) ) {
		$bad[] = '排序';
	}
	if ( [] !== $bad ) {
		$ys_f3_say( 'value 欄位沒擋：' . implode( '、', $bad ) );
	}
	return [] === $bad
		&& ! is_wp_error( YSModuleTableQuery::build( $t, $meta, [ 'where' => [ [ 'column' => 'setting_value', 'op' => 'not_null' ] ] ], false ) )
		&& ! is_wp_error( YSModuleTableQuery::build( $t, $meta, [ 'where' => [ [ 'column' => 'setting_key', 'op' => 'eq', 'value' => 'color' ] ] ], false ) )
		&& ! is_wp_error( YSModuleTableQuery::build( 'wp_ysmcpfix3_plain', [ 'id' => [ 'type' => 'int', 'kind' => '' ], 'title' => [ 'type' => 'varchar(20)', 'kind' => '' ] ], [ 'where' => [ [ 'column' => 'title', 'op' => 'contains', 'value' => 'x' ] ] ], false ) );
} );

$ys_f3_try( '[3] show_pii=true 時，JSON 格子裡的秘密鍵（與 key／value 配對）照樣遮蔽', static function () use ( $ys_f3_say ): bool {
	$cols = [
		'id'   => 'int',
		'data' => 'longtext',
	];
	$json = (string) wp_json_encode(
		[
			'api_secret' => 'ysmcpfix3-S1',
			'title'      => 'ysmcpfix3-ok',
			'pairs'      => [ [ 'key' => 'hash_iv', 'value' => 'ysmcpfix3-S2' ] ],
		]
	);
	$r   = YSModulePii::mask_row( [ 'id' => '1', 'data' => $json ], $cols, true );
	$out = (string) $r['row']['data'];
	$ys_f3_say( $out );
	return false === strpos( $out, 'ysmcpfix3-S1' ) && false === strpos( $out, 'ysmcpfix3-S2' ) && false !== strpos( $out, 'ysmcpfix3-ok' );
} );

// ═══════════════ 4. 促銷啟用預覽 ═══════════════

$ys_f3_try( '[4] 優惠券啟用預覽：列出折扣類型與值、門檻、上限、期間、使用次數、適用範圍', static function () use ( $ys_f3_text, $ys_f3_say ): bool {
	$row = [ 'id' => '5', 'code' => 'YSMCPFIX3', 'discount_type' => 'percent', 'discount_value' => '15', 'min_amount' => '1000', 'max_discount' => '300', 'max_uses' => '50', 'used_count' => '3', 'valid_from' => '2026-12-01 00:00:00', 'valid_to' => '2026-12-31 23:59:59', 'is_active' => '0', 'first_purchase_only' => '1' ];
	$p   = YSCartRecordTools::promotion_preview( 'coupon', $row, true );
	$t   = $ys_f3_text( $p['rows'] );
	$ys_f3_say( $t );
	foreach ( [ '15%', '1,000', '300', '2026-12-01', '2026-12-31', '3', '50', '初次消費' ] as $need ) {
		if ( false === strpos( $t, $need ) ) {
			$ys_f3_say( "少了：{$need}" );
			return false;
		}
	}
	return [] === $p['danger'];
} );

$ys_f3_try( '[4] danger：100% 折扣、固定金額大於等於門檻或 1,000 元以上、註冊送購物金等發放型規則', static function () use ( $ys_f3_text, $ys_f3_say ): bool {
	$cases = [
		[ 'coupon', [ 'id' => '1', 'code' => 'YSMCPFIX3-FREE', 'discount_type' => 'percent', 'discount_value' => '100', 'min_amount' => '0', 'max_uses' => '0', 'used_count' => '0' ] ],
		[ 'coupon', [ 'id' => '2', 'code' => 'YSMCPFIX3-BIG', 'discount_type' => 'fixed', 'discount_value' => '1500', 'min_amount' => '3000' ] ],
		[ 'coupon', [ 'id' => '3', 'code' => 'YSMCPFIX3-OVER', 'discount_type' => 'fixed', 'discount_value' => '500', 'min_amount' => '400' ] ],
		[ 'discount', [ 'id' => '4', 'title' => 'ysmcpfix3 全館免費', 'type' => 'order_amount', 'discount_method' => 'percent', 'discount_value' => '100', 'apply_scope' => 'all' ] ],
		[ 'credit_rule', [ 'id' => '5', 'rule_name' => 'ysmcpfix3 註冊送', 'rule_type' => 'register', 'fixed_amount' => '100', 'expire_days' => '30' ] ],
		[ 'credit_campaign', [ 'id' => '6', 'campaign_name' => 'ysmcpfix3 雙倍', 'campaign_type' => 'multiplier', 'multiplier' => '2', 'min_order_amount' => '0' ] ],
		[ 'member_tier', [ 'id' => '7', 'name' => 'ysmcpfix3 VIP', 'default_discount_percent' => '0', 'birthday_credit' => '200', 'order_credit_percent' => '0' ] ],
	];
	foreach ( $cases as [ $kind, $row ] ) {
		$p = YSCartRecordTools::promotion_preview( $kind, $row, true );
		$has_tone = [] !== array_filter( $p['rows'], static fn( $r ) => 'danger' === ( $r['tone'] ?? '' ) );
		if ( 'member_tier' === $kind && YSCartPromotionRow::credit_off() ) {
			// 1.7.0：商店沒有開購物金時，會員等級一啟用 YS CART 就清掉生日購物金，不會發放，改說會清掉。
			if ( [] !== $p['danger'] || $has_tone || false === strpos( $ys_f3_text( $p['rows'] ), '生日購物金的金額 $200 → 沒有' ) ) {
				$ys_f3_say( '購物金沒有開，應該說會清掉：' . $ys_f3_text( $p['rows'] ) );
				return false;
			}
			continue;
		}
		if ( [] === $p['danger'] || ! $has_tone ) {
			$ys_f3_say( "沒有 danger：{$kind} " . $ys_f3_text( $p['rows'] ) );
			return false;
		}
	}
	return true;
} );

$ys_f3_try( '[4] 一般活動不加 danger；停用時不加 danger', static function () use ( $ys_f3_text, $ys_f3_say ): bool {
	$normal = YSCartRecordTools::promotion_preview( 'discount', [ 'id' => '1', 'title' => 'ysmcpfix3 滿千折百', 'type' => 'order_amount', 'discount_method' => 'fixed', 'discount_value' => '100', 'min_amount' => '1000', 'apply_scope' => 'all', 'start_at' => '2026-12-01 00:00:00', 'end_at' => '2026-12-31 23:59:59', 'max_uses' => '0', 'used_count' => '0' ], true );
	$off    = YSCartRecordTools::promotion_preview( 'coupon', [ 'id' => '2', 'code' => 'YSMCPFIX3-FREE', 'discount_type' => 'percent', 'discount_value' => '100' ], false );
	$ys_f3_say( $ys_f3_text( $normal['rows'] ) );
	return [] === $normal['danger'] && [] === $off['danger'] && false !== strpos( $ys_f3_text( $normal['rows'] ), '全部商品' );
} );

$ys_f3_try( '[4] promotion-set-active 的預覽回呼用這套列（工具定義仍永遠核准）', static function (): bool {
	$def = ( new YSCartPack() )->abilities()['promotion-set-active'] ?? [];
	$src = (string) file_get_contents( ( new \ReflectionMethod( YSCartRecordTools::class, 'preview_set_active' ) )->getFileName() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	return ! empty( $def['always_approval'] ) && is_callable( $def['preview'] ?? null ) && false !== strpos( $src, 'self::promotion_preview(' );
} );

// ═══════════════ 5. REST：options／settings ═══════════════

YSRestRoutes::reset();
$ys_f3_try( '[5] /wc-admin/options 連 GET 都封鎖；任何 */options、*/settings 路徑全部方法封鎖', static function () use ( $ys_f3_say ): bool {
	$paths = [ '/wc-admin/options', '/wc-admin/options/x', '/wc/v3/settings', '/wc/v3/settings/general', '/wc/v3/settings/general/woocommerce_store_address', '/acme/v1/options', '/acme/v1/settings', '/acme/v1/things/settings', '/ys-ecommerce/v1/admin/settings', '/jetpack/v4/settings', '/elementor/v1/settings' ];
	foreach ( $paths as $path ) {
		foreach ( [ 'GET', 'POST', 'DELETE' ] as $method ) {
			if ( '' === YSRestRoutes::blocked( $path, $method ) ) {
				$ys_f3_say( "沒封鎖：{$method} {$path}" );
				return false;
			}
		}
	}
	return true;
} );

$ys_f3_try( '[5] 寫入封鎖字加 option（/acme/v1/optionz、/acme/v1/site-option 不能寫，GET 照常）', static function (): bool {
	return isset( YSRestRoutes::WRITE_BLOCKED_WORDS['option'] )
		&& '' !== YSRestRoutes::blocked( '/acme/v1/optionz', 'POST' ) && '' !== YSRestRoutes::blocked( '/acme/v1/site-option', 'DELETE' )
		&& '' === YSRestRoutes::blocked( '/acme/v1/optionz', 'GET' );
} );

$ys_f3_try( '[5] POST /wc-admin 不能授權（WooCommerce Admin 只准讀）；GET /wc-admin/options 也不能授權', static function () use ( $ys_f3_code, $ys_f3_say ): bool {
	if ( '' === YSRestRoutes::blocked( '/wc-admin', 'POST' ) || '' === YSRestRoutes::blocked( '/wc-admin/onboarding/profile', 'POST' ) ) {
		return false;
	}
	if ( ! in_array( '/wc-admin', YSRestRoutes::namespaces(), true ) ) {
		$ys_f3_say( '這個站沒有 /wc-admin namespace，只比對封鎖規則' );
		return true;
	}
	$post = YSRestRoutes::grantable( 'POST', '/wc-admin' );
	$opt  = YSRestRoutes::grantable( 'GET', '/wc-admin/options' );
	$ys_f3_say( 'POST /wc-admin＝' . ( true === $post ? '可授權' : $ys_f3_code( $post ) ) . '；GET /wc-admin/options＝' . ( true === $opt ? '可授權' : $ys_f3_code( $opt ) ) );
	return 'ys_mcp_route_blocked' === $ys_f3_code( $post ) && 'ys_mcp_route_blocked' === $ys_f3_code( $opt );
} );

$ys_f3_try( '[5] 不誤傷：/wp/v2/posts 讀寫、/acme/v1/things 寫、/wc/v3/products 讀、/wc-admin/reports 讀', static function (): bool {
	return '' === YSRestRoutes::blocked( '/wp/v2/posts', 'GET' ) && '' === YSRestRoutes::blocked( '/wp/v2/posts/1', 'POST' )
		&& '' === YSRestRoutes::blocked( '/acme/v1/things', 'POST' ) && '' === YSRestRoutes::blocked( '/wc/v3/products', 'GET' )
		&& '' === YSRestRoutes::blocked( '/wc-admin/reports/revenue/stats', 'GET' );
} );

// ═══════════════ 6. 白名單蓋過產品排除：設定、REST 寫入、資料表查詢一致 ═══════════════

if ( '' !== $ys_f3_product_slug ) {
	$ys_f3_ns    = $ys_f3_product_slug . '/v1';
	$ys_f3_route = '/ysmcpfix3-st';
	$ys_f3_reg   = static function () use ( $ys_f3_ns, $ys_f3_route ): void {
		register_rest_route(
			$ys_f3_ns,
			$ys_f3_route,
			[
				[
					'methods'             => 'GET',
					'callback'            => static fn() => [ 'ok' => true ],
					'permission_callback' => '__return_true',
				],
				[
					'methods'             => 'POST',
					'callback'            => static fn() => [ 'ok' => true ],
					'permission_callback' => '__return_true',
				],
			]
		);
	};
	if ( did_action( 'rest_api_init' ) ) {
		$ys_f3_reg();
	} else {
		add_action( 'rest_api_init', $ys_f3_reg );
	}
	rest_get_server();

	$ys_f3_try( '[6] 產品型外掛放進模組白名單：會出現在模組清單，但設定、REST 寫入、資料表查詢都擋下', static function () use ( $ys_f3_product_slug, $ys_f3_ns, $ys_f3_route, $ys_f3_reset, $ys_f3_code, $ys_f3_say ): bool {
		YSSettings::set( 'module_allowlist', $ys_f3_product_slug );
		YSSettings::set( 'module_blocklist', '' );
		$ys_f3_reset();
		$listed  = isset( YSModuleDetector::modules()[ $ys_f3_product_slug ] );
		$product = YSModuleOptionGuard::is_product_module( $ys_f3_product_slug );
		$option  = YSModuleOptionGuard::blocked_reason( str_replace( '-', '_', $ys_f3_product_slug ) . '_ysmcpfix3', $ys_f3_product_slug );
		$path    = '/' . $ys_f3_ns . $ys_f3_route;
		$owns    = YSModuleRegistry::owns_rest_namespace( $ys_f3_product_slug );
		$rest    = YSRestRoutes::blocked( $path, 'POST' );
		$rest_g  = YSRestRoutes::blocked( $path, 'GET' );
		$grant   = YSRestRoutes::grantable( 'POST', $path );
		$table   = YSModuleTableTools::query(
			[
				'module' => $ys_f3_product_slug,
				'table'  => 'ysmcpfix3_none',
			]
		);
		$desc    = YSModuleTableTools::describe(
			[
				'module' => $ys_f3_product_slug,
				'table'  => 'ysmcpfix3_none',
			]
		);
		$ys_f3_say( '模組清單＝' . ( $listed ? '有' : '沒有' ) . '；產品＝' . ( $product ? '是' : '否' ) . '；設定＝' . ( '' !== $option ? '擋' : '放行' ) . '；REST 歸屬＝' . ( $owns ? '模組' : '不屬於' ) . '；POST＝' . ( '' !== $rest ? '擋' : '放行' ) . '；GET＝' . ( '' !== $rest_g ? '擋' : '放行' ) . '；授權 POST＝' . ( true === $grant ? '可' : $ys_f3_code( $grant ) ) . '；table-query＝' . $ys_f3_code( $table ) . '；describe＝' . $ys_f3_code( $desc ) );
		return $listed && $product && '' !== $option && ! $owns && '' !== $rest && '' === $rest_g && 'ys_mcp_route_blocked' === $ys_f3_code( $grant )
			&& 'ys_mcp_module_product' === $ys_f3_code( $table ) && 'ys_mcp_module_product' === $ys_f3_code( $desc );
	} );
}

// 不是 ys- 開頭的產品（yangsheep-*）：fin 的「ys- namespace 只准 GET」管不到，要靠 fix3 的產品 namespace 規則。
$ys_f3_y_slug = '';
foreach ( YSModuleDetector::candidates() as $ys_f3_slug => $ys_f3_info ) {
	if ( 'plugin' === ( $ys_f3_info['kind'] ?? '' ) && 0 === strpos( (string) $ys_f3_slug, 'yangsheep-' ) ) {
		$ys_f3_y_slug = (string) $ys_f3_slug;
		break;
	}
}
if ( '' !== $ys_f3_y_slug ) {
	$ys_f3_y_ns  = $ys_f3_y_slug . '/v1';
	$ys_f3_y_reg = static function () use ( $ys_f3_y_ns ): void {
		register_rest_route(
			$ys_f3_y_ns,
			'/ysmcpfix3-st',
			[
				[
					'methods'             => 'GET',
					'callback'            => static fn() => [ 'ok' => true ],
					'permission_callback' => '__return_true',
				],
				[
					'methods'             => 'POST',
					'callback'            => static fn() => [ 'ok' => true ],
					'permission_callback' => '__return_true',
				],
			]
		);
	};
	if ( did_action( 'rest_api_init' ) ) {
		$ys_f3_y_reg();
	} else {
		add_action( 'rest_api_init', $ys_f3_y_reg );
	}
	rest_get_server();

	$ys_f3_try( '[6] 不是 ys- 開頭的產品（' . $ys_f3_y_slug . '）放進模組白名單：它的 REST namespace 寫入也擋下（GET 照常），不算自建模組', static function () use ( $ys_f3_y_slug, $ys_f3_y_ns, $ys_f3_reset, $ys_f3_code, $ys_f3_say ): bool {
		YSSettings::set( 'module_allowlist', $ys_f3_y_slug );
		YSSettings::set( 'module_blocklist', '' );
		$ys_f3_reset();
		$path  = '/' . $ys_f3_y_ns . '/ysmcpfix3-st';
		$post  = YSRestRoutes::blocked( $path, 'POST' );
		$get   = YSRestRoutes::blocked( $path, 'GET' );
		$grant = YSRestRoutes::grantable( 'POST', $path );
		$ys_f3_say( '模組清單＝' . ( isset( YSModuleDetector::modules()[ $ys_f3_y_slug ] ) ? '有' : '沒有' ) . '；產品 namespace＝' . YSRestRoutes::product_module_namespace( $path ) . '；POST＝' . ( '' !== $post ? '擋' : '放行' ) . '；GET＝' . ( '' !== $get ? '擋' : '放行' ) . '；授權 POST＝' . ( true === $grant ? '可' : $ys_f3_code( $grant ) ) );
		$ok = isset( YSModuleDetector::modules()[ $ys_f3_y_slug ] ) && ! YSModuleRegistry::owns_rest_namespace( $ys_f3_y_slug ) && YSModuleRegistry::product_owns_rest_namespace( $ys_f3_y_slug )
			&& '' !== $post && '' === $get && 'ys_mcp_route_blocked' === $ys_f3_code( $grant );
		YSSettings::set( 'module_allowlist', '' );
		$ys_f3_reset();
		return $ok;
	} );
}

$ys_f3_try( '[6] 產品判斷與白名單無關：Update URI 指向 YANGSHEEP 的外掛放進白名單，product 標記照樣在', static function () use ( $ys_f3_ctx, $ys_f3_head ): bool {
	$r = YSModuleDetector::classify( 'acme-ysmcpfix3', [ 'update_uri' => 'https://yangsheep.com.tw/x' ] + $ys_f3_head, [ 'allowlist' => [ 'acme-ysmcpfix3' ] ] + $ys_f3_ctx );
	return '' === $r['excluded'] && '' !== (string) ( $r['product'] ?? '' );
} );

// ═══════════════ 7. 高權限能力 ═══════════════

$ys_f3_try( '[7] HIGH_CAPS 用 YS CART 實際的 manage_ys_ecommerce（不再是不存在的 manage_ys_cart）', static function (): bool {
	return in_array( 'manage_ys_ecommerce', YSUserTools::HIGH_CAPS, true ) && ! in_array( 'manage_ys_cart', YSUserTools::HIGH_CAPS, true )
		&& [ 'manage_ys_ecommerce' ] === YSUserTools::high_caps_in( [ 'read', 'manage_ys_ecommerce' ] );
} );

// ═══════════════ 8. 未付款訂單改收件人、email、電話 ═══════════════

$ys_f3_order = static fn( array $extra = [] ): object => (object) ( $extra + [
	'id'               => 88,
	'order_number'     => 'YSMCPFIX3-88',
	'status'           => 'pending',
	'paid_at'          => null,
	'tracking_number'  => '',
	'billing_name'     => '王小明',
	'billing_email'    => 'old@example.com',
	'billing_phone'    => '0911000111',
	'shipping_name'    => '王小明',
	'shipping_phone'   => '0911000111',
	'shipping_address' => '舊地址一段1號',
] );

$ys_f3_try( '[8] 未付款訂單改收件人、email、電話：要核准；只改地址照授權（原規則不變）', static function () use ( $ys_f3_order, $ys_f3_say ): bool {
	$o    = $ys_f3_order();
	$need = [ 'shipping_name', 'billing_name', 'billing_email', 'billing_phone', 'shipping_phone' ];
	foreach ( $need as $field ) {
		if ( true !== YSCartOrderTools::customer_update_needs_approval( $o, [ $field => 'ysmcpfix3' ] ) ) {
			$ys_f3_say( "沒要求核准：{$field}" );
			return false;
		}
	}
	return false === YSCartOrderTools::customer_update_needs_approval( $o, [ 'shipping_address' => '新地址' ] )
		&& false === YSCartOrderTools::customer_update_needs_approval( $o )
		&& true === YSCartOrderTools::customer_update_needs_approval( $o, [ 'shipping_address' => '新地址', 'billing_email' => 'new@example.com' ] );
} );

$ys_f3_try( '[8] 預覽列出改前改後；未付款的提醒說的是聯絡資料，不誤寫成已付款', static function () use ( $ys_f3_order, $ys_f3_text, $ys_f3_say ): bool {
	$o    = $ys_f3_order();
	$chg  = [ 'billing_email' => 'new@example.com', 'shipping_name' => '李大華' ];
	$rows = YSCartOrderTools::customer_preview_rows( $o, $chg );
	$warn = implode( ' ', YSCartOrderTools::customer_preview_warnings( $o, $chg ) );
	$t    = $ys_f3_text( $rows );
	$ys_f3_say( $t );
	$ys_f3_say( $warn );
	$paid_warn = implode( ' ', YSCartOrderTools::customer_preview_warnings( $ys_f3_order( [ 'paid_at' => '2026-11-01 10:00:00' ] ), [ 'shipping_address' => '新' ] ) );
	return false !== strpos( $t, 'old@example.com' ) && false !== strpos( $t, 'new@example.com' ) && false !== strpos( $t, '王小明' ) && false !== strpos( $t, '李大華' )
		&& false === strpos( $warn, '已付款或已出貨' ) && false !== strpos( $warn, '聯絡' )
		&& false !== strpos( $paid_warn, '已付款或已出貨' );
} );

$ys_f3_try( '[8] approval_when 回呼看 fields：找不到訂單仍保守要求核准', static function (): bool {
	$def = ( new YSCartPack() )->abilities()['order-customer-update'] ?? [];
	$cb  = $def['approval_when'] ?? null;
	return is_callable( $cb ) && true === $cb( [ 'order_id' => 0, 'fields' => [ 'shipping_address' => 'x' ] ] );
} );

// ═══════════════ 9. 文件 ═══════════════

$ys_f3_try( '[9] README 寫了模組設定與資料表的保護（產品型外掛的設定不能改、鍵值表的秘密遮蔽）與會寄給顧客的工具的遮蔽值規則', static function () use ( $ys_f3_say ): bool {
	$sec = (string) file_get_contents( dirname( __DIR__ ) . '/README.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	foreach ( [ '產品型外掛的設定一律不能改', '鍵值表', '會寄給顧客的工具', 'module-option-patch' ] as $need ) {
		if ( false === strpos( $sec, $need ) ) {
			$ys_f3_say( "README 沒寫：{$need}" );
			return false;
		}
	}
	return true;
} );

// ═══════════════ 清理 ═══════════════

foreach ( array_reverse( $ys_f3_cleanup ) as $ys_f3_fn ) {
	try {
		$ys_f3_fn();
	} catch ( \Throwable $e ) {
		echo 'WARN  清理失敗：' . esc_html( $e->getMessage() ) . "\n";
	}
}
$ys_f3_check( '[清理] 模組白名單、黑名單設定還原', (string) YSSettings::get( 'module_allowlist' ) === (string) $ys_f3_saved_allow && (string) YSSettings::get( 'module_blocklist' ) === (string) $ys_f3_saved_block );

echo "\n結果：{$ys_f3_pass} PASS、{$ys_f3_fail} FAIL\n";
if ( $ys_f3_fail > 0 ) {
	exit( 1 );
}
