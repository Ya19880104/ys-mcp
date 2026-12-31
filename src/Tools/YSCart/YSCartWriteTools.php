<?php
/**
 * yscart 寫入工具（規格 §6.3 #11、#14）
 *
 * 只經 YS CART 的商品模型 YSProduct::update()（內部走 YSCatalogMutationCoordinator 的交易與讀回）寫入，
 * 只送這次要改的欄位（協調器只更新送來的欄位，其他欄位不動）。
 *
 * 同時編輯的防護（YS CART 沒有比對後寫入的商品介面，見規格 §6.5）：
 * - 讀取工具回 hash（描述、短描述、價格、特價、特價期間、類型；不含庫存與 updated_at，結帳扣庫存不會讓它失效）。
 * - 寫入前重讀，hash 與 expected_hash 不同就拒絕；價格工具另外要帶 expected_price、expected_sale_price
 *   （核准單預覽看得到改之前的值）。核准後重送時同樣重驗，核准期間被改過就拒絕。
 * - 重讀與寫入之間仍有毫秒級空窗（協調器不收前置條件）；這段空窗只會和另一個人同時存同一個商品重疊。
 * - 寫完讀回比對；不符只回警告不還原（還原會蓋掉別人剛存的內容）。
 *
 * YSCatalogMutationUncertain（無法證明有沒有寫進去）一律停下，不重送。
 * 商品修訂紀錄（YSProductRevision）的快照組裝是 YS CART 私有方法，這裡寫不進去；改把前後值寫進
 * YS CART 系統日誌（channel mcp），再加上 YS MCP 稽核紀錄的輸入摘要。
 *
 * 不提供：改庫存（要 YS CART 的庫存 CAS）、規格寫入、狀態、類型、SKU、刪除。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\Ecommerce\Models\YSProduct;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSCartWriteTools {

	/** 描述長度上限（字元）。 */
	public const MAX_DESCRIPTION = 100000;

	/** 短描述長度上限（字元）。 */
	public const MAX_SHORT_DESCRIPTION = 5000;

	/** 金額上限（DECIMAL(12,2) 的安全範圍內）。 */
	public const MAX_AMOUNT = 99999999;

	/** 系統日誌每個欄位最多記多少字。 */
	private const LOG_EXCERPT = 2000;

	/* ───────────── 權限 ───────────── */

	/**
	 * 改商品：manage_options＋商品頁可見＋YS CART 逐商品判斷。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_update_product( $input = null ) {
		return YSCartEnv::can_product( YSPermission::int_arg( $input, 'product_id' ), '修改這個商品' );
	}

	/* ───────────── 驗證（公開給自我測試） ───────────── */

	/**
	 * 描述 HTML 裡不收的東西（回違規代碼清單；空陣列＝可以）。
	 * 一般排版（含 style 屬性）照 YS CART 後台的 wp_kses_post 規則，不另外擋。
	 *
	 * @param string $html 描述。
	 * @return string[]
	 */
	public static function description_violations( string $html ): array {
		$out = [];
		if ( 1 === preg_match( '/<\s*script\b/i', $html ) ) {
			$out[] = 'script';
		}
		if ( 1 === preg_match( '/<\s*style\b/i', $html ) ) {
			$out[] = 'style_tag';
		}
		if ( 1 === preg_match( '/<\s*iframe\b/i', $html ) ) {
			$out[] = 'iframe';
		}
		if ( 1 === preg_match( '/<\s*(object|embed|applet|form|meta|link|base)\b/i', $html ) ) {
			$out[] = 'embedded_object';
		}
		if ( 1 === preg_match( '/<[a-z][^>]*[\s\/"\']on[a-z]+\s*=/i', $html ) ) {
			$out[] = 'event_attribute';
		}
		if ( 1 === preg_match( '/(?:href|src|action|formaction|xlink:href)\s*=\s*["\']?\s*(?:javascript|vbscript|data)\s*:/i', $html ) ) {
			$out[] = 'javascript_url';
		}
		// 0.3.0-beta.9：照 HTML 規格再掃一次（YSHtmlGuard：實體編碼的 javascript:、斜線分隔的事件屬性這類正則看不到的寫法）。
		if ( [] === $out && [] !== \YangSheep\MCP\Security\YSHtmlGuard::scan_document( $html ) ) {
			$out[] = 'unsafe_html';
		}
		return $out;
	}

	/**
	 * 兩個金額是不是同一個值（null 與空字串相同；1200 與 1200.00 相同）。
	 *
	 * @param mixed $a 金額。
	 * @param mixed $b 金額。
	 */
	public static function same_money( $a, $b ): bool {
		return YSCartEnv::money( $a ) === YSCartEnv::money( $b );
	}

	/**
	 * 價格輸入 → 要寫入的欄位與警告。
	 *
	 * 規則：只收單一規格商品；金額是 0 以上、位數不超過商店幣別的數字（新台幣整數元；YS CART 3.0.2 起美元可到分）；特價 0 不收（YS CART 視為沒有特價，
	 * 取消特價要傳 null）；特價不得高於原價（以改完後的原價、特價比較）；特價期間 YYYY-MM-DD，起日存 00:00:00、迄日存 23:59:59
	 * （與後台存檔同一個規則），起日不得晚於迄日（YSCartSalePeriod；這次沒有送日期的不看）。
	 *
	 * @param array<string, mixed> $input   輸入（只看 price、sale_price、sale_price_from、sale_price_to 有沒有送）。
	 * @param object               $product 目前的商品列。
	 * @return array{data: array<string, ?string>, warnings: string[]}|\WP_Error
	 */
	public static function normalize_price_input( array $input, object $product ) {
		if ( YSProduct::is_variant_managed_type( (string) ( $product->type ?? '' ) ) ) {
			return new \WP_Error( 'ys_mcp_yscart_variant_managed', '多規格與訂閱商品的價格在各規格上，YS CART 還沒有提供規格的寫入介面；請使用者到後台的商品編輯頁改。' );
		}
		$data     = [];
		$warnings = [];

		if ( array_key_exists( 'price', $input ) ) {
			if ( null === $input['price'] ) {
				return new \WP_Error( 'ys_mcp_yscart_price_required', '原價不能清空。' );
			}
			$amount = self::amount( $input['price'], __( '原價', 'ys-mcp' ) );
			if ( is_wp_error( $amount ) ) {
				return $amount;
			}
			$data['price'] = $amount;
		}
		if ( array_key_exists( 'sale_price', $input ) ) {
			if ( null === $input['sale_price'] ) {
				$data['sale_price'] = null;
			} else {
				$amount = self::amount( $input['sale_price'], __( '特價', 'ys-mcp' ) );
				if ( is_wp_error( $amount ) ) {
					return $amount;
				}
				if ( 0.0 === (float) $amount ) {
					return new \WP_Error( 'ys_mcp_yscart_sale_zero', '特價不能是 0（YS CART 把 0 當成沒有特價）。要取消特價請傳 sale_price: null。' );
				}
				$data['sale_price'] = $amount;
			}
		}
		$bad = YSCartSalePeriod::problem( $input, '商品的', (array) $product );
		if ( null !== $bad ) {
			return $bad;
		}
		foreach ( [ 'sale_price_from' => ' 00:00:00', 'sale_price_to' => ' 23:59:59' ] as $key => $time ) {
			if ( array_key_exists( $key, $input ) ) {
				$data[ $key ] = null === $input[ $key ] || '' === $input[ $key ] ? null : $input[ $key ] . $time;
			}
		}
		if ( [] === $data ) {
			return new \WP_Error( 'ys_mcp_yscart_nothing_to_change', '沒有要改的欄位：至少給 price、sale_price、sale_price_from、sale_price_to 其中一個。' );
		}

		$price = array_key_exists( 'price', $data ) ? $data['price'] : YSCartEnv::money( $product->price ?? null );
		$sale  = array_key_exists( 'sale_price', $data ) ? $data['sale_price'] : YSCartEnv::money( $product->sale_price ?? null );
		if ( null !== $sale && (float) $sale > 0 && null !== $price && (float) $sale > (float) $price ) {
			return new \WP_Error( 'ys_mcp_yscart_sale_above_price', "特價（{$sale}）不能高於原價（{$price}）。" );
		}
		$from = array_key_exists( 'sale_price_from', $data ) ? $data['sale_price_from'] : ( $product->sale_price_from ?? null );
		$to   = array_key_exists( 'sale_price_to', $data ) ? $data['sale_price_to'] : ( $product->sale_price_to ?? null );

		if ( null !== $price && 0.0 === (float) $price ) {
			$warnings[] = __( '原價是 0 元：沒有特價時顧客可以免費購買。', 'ys-mcp' );
		}
		if ( null !== $sale && null !== $price && (float) $sale === (float) $price ) {
			$warnings[] = __( '特價等於原價，顧客看不到折扣。', 'ys-mcp' );
		}
		if ( ( null === $sale || (float) $sale <= 0 ) && ( ( is_string( $from ) && '' !== $from ) || ( is_string( $to ) && '' !== $to ) ) ) {
			$warnings[] = __( '有特價期間但沒有特價，期間不會生效。', 'ys-mcp' );
		}
		return [
			'data'     => $data,
			'warnings' => $warnings,
		];
	}

	/**
	 * 金額輸入 → DECIMAL 字串（商店幣別的位數，見 YSCartEnv::money_decimals()）。
	 *
	 * @param mixed  $value 輸入。
	 * @param string $label 欄位名（訊息用）。
	 * @return string|\WP_Error
	 */
	private static function amount( $value, string $label ) {
		return self::parse_amount( $value, $label, YSCartEnv::money_decimals() );
	}

	/**
	 * 金額輸入 → DECIMAL(12,2) 字串（純函式，公開給自我測試與其他工具）。
	 * YS CART 3.0.2 起，美元等有小數位的幣別後台金額可填到分；新台幣仍是整數元（$decimals 0）。
	 * 位數超過 $decimals 一律拒絕（不幫忙四捨五入，免得核准的人看到的和實際存的不同）。
	 *
	 * @param mixed  $value    輸入（數字或數字字串）。
	 * @param string $label    欄位名（訊息用）。
	 * @param int    $decimals 可以到小數幾位（0～2）。
	 * @return string|\WP_Error
	 */
	public static function parse_amount( $value, string $label, int $decimals ) {
		$decimals = max( 0, min( 2, $decimals ) );
		if ( is_bool( $value ) || ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
			return new \WP_Error( 'ys_mcp_yscart_price_invalid', sprintf( /* translators: %s: 欄位名稱 */ __( '%s要是數字。', 'ys-mcp' ), $label ) );
		}
		$number = (float) $value;
		if ( $number < 0 ) {
			return new \WP_Error( 'ys_mcp_yscart_price_negative', sprintf( /* translators: %s: 欄位名稱 */ __( '%s不能是負數。', 'ys-mcp' ), $label ) );
		}
		if ( $number > self::MAX_AMOUNT ) {
			return new \WP_Error( 'ys_mcp_yscart_price_too_large', sprintf( /* translators: %s: 欄位名稱 */ __( '%s太大了。', 'ys-mcp' ), $label ) );
		}
		// 用字串判斷小數位數（12.50 算 2 位）。浮點數與不是「數字.數字」寫法的字串（1.555e0、+12.555、.555）
		// 先轉成十進位表示再判斷（金額上限 8 位整數，%.6F 不會因浮點誤差多出位數）。
		$text = is_string( $value ) ? trim( $value ) : '';
		if ( 1 !== preg_match( '/^\d+(\.\d+)?$/', $text ) ) {
			$text = rtrim( rtrim( sprintf( '%.6F', $number ), '0' ), '.' );
		}
		$frac = '';
		if ( 1 === preg_match( '/^\d+\.(\d+)$/', $text, $m ) ) {
			$frac = rtrim( $m[1], '0' );
		}
		if ( strlen( $frac ) > $decimals ) {
			return 0 === $decimals
				? new \WP_Error( 'ys_mcp_yscart_price_not_integer', sprintf( /* translators: %s: 欄位名稱 */ __( '%s要是整數（這個商店的幣別在 YS CART 後台以元為單位）。', 'ys-mcp' ), $label ) )
				: new \WP_Error( 'ys_mcp_yscart_price_too_precise', sprintf( /* translators: 1: 欄位名稱 2: 小數位數 */ __( '%1$s最多到小數 %2$s 位（這個商店的幣別在 YS CART 後台最小到分）。', 'ys-mcp' ), $label, $decimals ) );
		}
		return number_format( round( $number, $decimals ), 2, '.', '' );
	}

	/* ───────────── 11. product-content-update ───────────── */

	/**
	 * 改商品描述、短描述。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_content( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$product = self::load_checked( $input );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$has_desc  = array_key_exists( 'description', $input );
		$has_short = array_key_exists( 'short_description', $input );
		if ( ! $has_desc && ! $has_short ) {
			return new \WP_Error( 'ys_mcp_yscart_nothing_to_change', '沒有要改的欄位：至少給 description 或 short_description。' );
		}

		$data     = [];
		$warnings = [];
		if ( $has_desc ) {
			$html = (string) $input['description'];
			if ( mb_strlen( $html ) > self::MAX_DESCRIPTION ) {
				return new \WP_Error( 'ys_mcp_yscart_too_long', '描述太長了（上限 ' . self::MAX_DESCRIPTION . ' 字）。' );
			}
			$bad = self::description_violations( $html );
			if ( [] !== $bad ) {
				return new \WP_Error( 'ys_mcp_yscart_html_rejected', '描述含有不收的 HTML（' . implode( '、', $bad ) . '）：不能有 script、style 標籤、iframe 等嵌入、事件屬性（onclick…）或 javascript: 網址。排版用一般標籤與 style 屬性即可。' );
			}
			// 1.4.0：會讀資料的短代碼（jet_engine、acf…）：新出現的拒收，原本描述裡就有的照收並警告。
			$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_document( $html, (string) ( $product->description ?? '' ), 'description' );
			if ( is_wp_error( $sc ) ) {
				return $sc;
			}
			$warnings = array_merge( $warnings, $sc );
			$clean = wp_kses_post( $html );
			if ( ! \YangSheep\MCP\Security\YSHtmlEquivalence::same( $html, $clean ) ) { // 只差寫法（屬性順序、自閉合斜線…）不警告。
				$warnings[] = '描述裡有部分 HTML 被 WordPress 的安全過濾調整過（與 YS CART 後台存檔的規則相同），請用 yscart-product-get 確認結果。';
			}
			$data['description'] = $clean;
		}
		if ( $has_short ) {
			$text = (string) $input['short_description'];
			if ( mb_strlen( $text ) > self::MAX_SHORT_DESCRIPTION ) {
				return new \WP_Error( 'ys_mcp_yscart_too_long', '短描述太長了（上限 ' . self::MAX_SHORT_DESCRIPTION . ' 字）。' );
			}
			// 0.3.0-beta.9：不安全的 HTML 拒收（不靠 sanitize_textarea_field 拿掉；一般標籤照舊拿掉、給警告）。
			$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_document( $text, (string) ( $product->short_description ?? '' ), 'short_description' );
			if ( is_wp_error( $unsafe ) ) {
				return $unsafe;
			}
			$clean = sanitize_textarea_field( $text );
			if ( $clean !== $text ) {
				// 1.4.0：sanitize_textarea_field 也會刪掉 %XX 編碼（網址裡的 %5B、%20…），一併告訴 AI，免得以為網址照原樣存。
				$warnings[] = preg_match( '/%[0-9a-f]{2}/i', $text )
					? '短描述是純文字（與 YS CART 後台相同），HTML 標籤、多餘空白與 %XX 編碼（例如網址裡的 %5B、%20）已移除；要放網址請寫在描述或改用沒有 %XX 的網址。'
					: '短描述是純文字（與 YS CART 後台相同），HTML 標籤與多餘空白已移除。';
			}
			$data['short_description'] = $clean;
		}

		$before = [];
		foreach ( array_keys( $data ) as $field ) {
			$before[ $field ] = (string) ( $product->{$field} ?? '' );
		}
		if ( $before === $data ) {
			return [
				'product_id' => (int) $product->id,
				'changed'    => false,
				'message'    => '內容和目前一樣，沒有寫入。',
				'hash'       => YSCartEnv::product_hash( $product ),
				'warnings'   => $warnings,
			];
		}

		$saved = self::save( (int) $product->id, $data );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		YSCartPageCache::product( (int) $product->id ); // 1.4.7：存了就標記，下面回錯誤時也清。
		// 1.4.0 複審 D1：實際存下的描述、短描述再檢查一次會讀資料的短代碼（YS CART 存檔與其他外掛的過濾之後才拼出來的；
		// 以前讀回不符只警告）。基準：寫入前的值與送出的原文；有新的就換回寫入前的值（讀回核對）並清商品頁的頁面快取。
		$intended = array_intersect_key( $input, $data );
		$recheck  = self::recheck_saved( (int) $product->id, $before, $intended, '商品 #' . (int) $product->id );
		if ( null !== $recheck ) {
			return $recheck;
		}
		$after = YSProduct::find( (int) $product->id );
		if ( ! $after ) {
			return self::reread_failed( array_keys( $data ), 'yscart-product-content-update' );
		}
		foreach ( $data as $field => $value ) {
			if ( (string) ( $after->{$field} ?? '' ) !== $value ) {
				$warnings[] = "寫入後讀回的 {$field} 和送出的不同（可能有人同時修改了這個商品），請重讀確認。";
			}
		}
		self::log_change(
			(int) $product->id,
			'描述',
			array_map( static fn( $v ) => self::excerpt( $v ), $before ),
			array_map( static fn( $v ) => self::excerpt( $v ), array_intersect_key( (array) $after, $data ) )
		);
		return [
			'product_id' => (int) $product->id,
			'changed'    => true,
			'updated'    => array_keys( $data ),
			'hash'       => YSCartEnv::product_hash( $after ),
			'updated_at' => (string) ( $after->updated_at ?? '' ),
			'warnings'   => $warnings,
			'note'       => '修改前的內容記在 YS CART 系統日誌（mcp）與 YS MCP 稽核紀錄；YS CART 的商品修訂紀錄目前不會出現這次修改。',
		];
	}

	/* ───────────── 1.4.0 複審 D1：存完讀回再檢查 ───────────── */

	/** 存完讀回再檢查的欄位（會輸出到前台、可能跑短代碼的文字欄位）。 */
	public const RECHECK_FIELDS = [ 'description', 'short_description' ];

	/**
	 * 1.4.0 複審 D1：商品的描述、短描述存完讀回實際存的值，再檢查一次會讀資料的短代碼（YSShortcodeGuard::recheck_stored）。
	 * 基準是寫入前的值與送出的原文（原本就有的、送出時已經檢查過的不算）。有新的：修改的換回寫入前的值（存完之後又被別人改過就不動，
	 * 如實回報），讀回核對，清商品頁的頁面快取；新建的（草稿）整筆刪掉，刪不掉就清空描述、短描述。
	 * product-content-update、product-create、product-update 共用。
	 *
	 * @param int                        $id       商品 ID。
	 * @param array<string, string>|null $before   寫入前的值（欄位 => 值；新建 null）。
	 * @param array<string, mixed>       $intended 送出的原文（欄位 => 值；只看 RECHECK_FIELDS）。
	 * @param string                     $label    訊息用的名稱。
	 */
	public static function recheck_saved( int $id, ?array $before, array $intended, string $label, bool $may_delete = true ): ?\WP_Error {
		$intended = array_intersect_key( $intended, array_flip( self::RECHECK_FIELDS ) );
		if ( [] === $intended ) {
			return null;
		}
		$row = YSProduct::find( $id );
		if ( ! $row ) {
			return null;
		}
		$stored = [];
		foreach ( array_keys( $intended ) as $field ) {
			$stored[ $field ] = (string) ( $row->{$field} ?? '' );
		}
		$old   = null === $before ? null : array_map( 'strval', array_intersect_key( $before, $stored ) );
		// 1.4.0 複審 D2 L7：短描述跟描述分開比（舊短代碼從短描述搬到描述不算照收過）。
		$error = \YangSheep\MCP\Security\YSShortcodeGuard::recheck_stored( $stored, $old, array_map( static fn( $v ) => is_scalar( $v ) ? (string) $v : '', $intended ), $label, \YangSheep\MCP\Security\YSShortcodeGuard::run_groups( [ 'short_description' ] ) );
		if ( null === $error ) {
			return null;
		}
		$undo = null === $old ? ( $may_delete ? self::drop_new( $id, $stored, $row ) : self::blank_found( $id, $stored, $row ) ) : self::undo_saved( $id, $old, $stored, $row );
		return \YangSheep\MCP\Security\YSShortcodeGuard::with_outcome( $error, $undo );
	}

	/**
	 * 換回寫入前的值（條件：資料庫裡還是這次存的值），讀回核對，清商品頁快取。
	 *
	 * @param int                   $id     商品 ID。
	 * @param array<string, string> $before 寫入前的值。
	 * @param array<string, string> $stored 這次存完讀回的值。
	 * @param object                $row    這次存完讀回的商品列。
	 * @return string 給 AI 的說明。
	 */
	private static function undo_saved( int $id, array $before, array $stored, object $row ): string {
		// 1.4.0 複審 D2 A-3：沒有換回的說明也帶欄位名（描述、短描述），放在最前面（訊息截斷時也看得到）。
		$labels = self::field_labels( array_keys( $before ) );
		$now    = YSProduct::find( $id );
		if ( ! $now ) {
			return '沒有換回' . $labels . '：讀不回這個商品，請立刻到 YS CART 後台確認' . $labels . '。';
		}
		foreach ( $stored as $field => $value ) {
			if ( (string) ( $now->{$field} ?? '' ) !== $value ) {
				return '沒有換回' . $labels . '：存完之後這個商品又被改過（可能有人同時在改），為了不蓋掉別人的修改沒有動。請立刻用 yscart-product-get 重讀確認' . $labels . '，必要時到 YS CART 後台處理。';
			}
		}
		$saved = self::save( $id, $before );
		$after = YSProduct::find( $id );
		$bad   = [];
		foreach ( $before as $field => $value ) {
			if ( ! $after || (string) ( $after->{$field} ?? '' ) !== $value ) {
				$bad[] = $field;
			}
		}
		$purge = self::purge_product( $after ? $after : $row );
		if ( is_wp_error( $saved ) || [] !== $bad ) {
			return '換回寫入前的值沒有成功（' . ( is_wp_error( $saved ) ? $saved->get_error_message() : self::field_labels( $bad ) . '讀回跟寫入前不同' ) . '），請立刻到 YS CART 後台把' . self::field_labels( array_keys( $before ) ) . '改回去。' . $purge;
		}
		return '已換回寫入前的' . self::field_labels( array_keys( $before ) ) . '（讀回核對過）。' . $purge;
	}

	/**
	 * 欄位鍵換成給 AI 看的中文名。
	 *
	 * @param array<int, string> $fields 欄位鍵。
	 */
	private static function field_labels( array $fields ): string {
		$names = [ 'description' => '描述', 'short_description' => '短描述' ];
		return implode( '、', array_map( static fn( $f ): string => $names[ $f ] ?? (string) $f, $fields ) );
	}

	/**
	 * 新建的商品（草稿）整筆刪掉；刪不掉就清空描述、短描述。讀回核對。批次上架的頁籤再檢查不過時也用。
	 *
	 * @param int                   $id     商品 ID。
	 * @param array<string, string> $stored 這次存完讀回的值（刪不掉時清空這些欄位）。
	 * @param object                $row    這次存完讀回的商品列。
	 * @return string 給 AI 的說明。
	 */
	public static function drop_new( int $id, array $stored, object $row ): string {
		try {
			YSProduct::force_delete( $id );
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：刪除剛建立的 YS CART 商品失敗 ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		YSCartPageCache::product( $id ); // 1.4.8：刪掉草稿會換商品目錄的版本，不能因此清整站。
		if ( ! YSProduct::find( $id ) ) {
			return '剛建立的商品 #' . $id . ' 已刪除。';
		}
		[ $ok, $purge ] = self::blank_fields( $id, $stored, $row );
		return $ok
			? '剛建立的商品 #' . $id . ' 刪不掉，已清空' . self::field_labels( array_keys( $stored ) ) . '（仍是草稿），請到 YS CART 後台刪除。' . $purge
			: '剛建立的商品 #' . $id . ' 刪不掉、也清不掉內容，請立刻到 YS CART 後台刪除。' . $purge;
	}

	/**
	 * 1.4.0 審查：送出沒有正常完成、事後用 SKU／名稱找到的商品（不一定是這次建立的：同一時間別人可能建了同 SKU、同名稱的商品），
	 * 再檢查不過時不整筆刪掉，只清空描述、短描述（保持草稿），讀回核對，訊息照實說明。
	 *
	 * @param int                   $id     找到的商品 ID。
	 * @param array<string, string> $stored 存完讀回的值（清空這些欄位）。
	 * @param object                $row    讀回的商品列。
	 * @return string 給 AI 的說明。
	 */
	public static function blank_found( int $id, array $stored, object $row ): string {
		[ $ok, $purge ] = self::blank_fields( $id, $stored, $row );
		return '商品 #' . $id . ' 是送出後用 SKU／名稱找到的，不一定是這次建立的，所以沒有刪除；'
			. ( $ok ? '已清空' . self::field_labels( array_keys( $stored ) ) . '（狀態沒動），' : '清不掉' . self::field_labels( array_keys( $stored ) ) . '，' )
			. '請立刻到 YS CART 後台核對這件商品：是這次建立的就刪掉；不是的話，它原本的內容已被清空，請建立的人補回。' . $purge;
	}

	/**
	 * 清空商品的指定欄位，讀回核對，清商品頁快取。
	 *
	 * @param int                   $id     商品 ID。
	 * @param array<string, string> $stored 要清空的欄位。
	 * @param object                $row    讀回的商品列。
	 * @return array{0: bool, 1: string} 是否清空、清快取的說明。
	 */
	private static function blank_fields( int $id, array $stored, object $row ): array {
		$blank = array_map( static fn(): string => '', $stored );
		$saved = self::save( $id, $blank );
		$after = YSProduct::find( $id );
		$ok    = ! is_wp_error( $saved ) && $after;
		foreach ( array_keys( $blank ) as $field ) {
			$ok = $ok && '' === (string) ( $after->{$field} ?? '' );
		}
		return [ (bool) $ok, self::purge_product( $after ? $after : $row ) ];
	}

	/**
	 * 還原之後標記商品要清的頁面快取，工具結束時由 YSCachePurger::end() 清（1.4.7 起回錯誤時也清）。
	 * 1.4.8 以前在這裡直接清一個網址：網址代稱是中文的商品連到商店頁加 ?product=，那種網址清不到；沒有人看得到的草稿也寫成已清。
	 *
	 * @param object $row       商品列。
	 * @param bool   $page_only 只影響商品頁自己的變更（頁籤）。
	 * @return string 給 AI 的說明；沒有人看得到的商品回空字串。
	 */
	public static function purge_product( object $row, bool $page_only = false ): string {
		$id = (int) ( $row->id ?? 0 );
		$page_only ? YSCartPageCache::product_page( $id ) : YSCartPageCache::product( $id );
		return YSCartPageCache::is_visible( $row ) ? '商品頁的頁面快取會一起清掉。' : '';
	}

	/* ───────────── 14. product-price-update ───────────── */

	/**
	 * 改單一規格商品的原價、特價、特價期間。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_price( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = self::plan_price( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$product  = $plan['product'];
		$data     = $plan['data'];
		$warnings = $plan['warnings'];
		$before   = $plan['before'];
		if ( $plan['same'] ) {
			return [
				'product_id' => (int) $product->id,
				'changed'    => false,
				'message'    => '價格和目前一樣，沒有寫入。',
				'hash'       => YSCartEnv::product_hash( $product ),
				'warnings'   => $warnings,
			];
		}

		$saved = self::save( (int) $product->id, $data );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		YSCartPageCache::product( (int) $product->id ); // 1.4.7：存了就標記，下面回錯誤時也清。
		$after_row = YSProduct::find( (int) $product->id );
		if ( ! $after_row ) {
			return self::reread_failed( array_keys( $data ), 'yscart-product-price-update' );
		}
		$after = [];
		foreach ( $data as $field => $value ) {
			$now             = $after_row->{$field} ?? null;
			$after[ $field ] = in_array( $field, [ 'price', 'sale_price' ], true ) ? YSCartEnv::money( $now ) : ( '' === (string) $now ? null : (string) $now );
			if ( $after[ $field ] !== $value ) {
				$warnings[] = "寫入後讀回的 {$field} 和送出的不同（可能有人同時修改了這個商品），請重讀確認。";
			}
		}
		self::log_change( (int) $product->id, '價格', $before, $after );
		return [
			'product_id'    => (int) $product->id,
			'changed'       => true,
			'before'        => $before,
			'after'         => $after,
			'current_price' => YSCartEnv::money( YSProduct::get_current_price( $after_row ) ),
			'is_on_sale'    => YSProduct::is_on_sale( $after_row ),
			'hash'          => YSCartEnv::product_hash( $after_row ),
			'updated_at'    => (string) ( $after_row->updated_at ?? '' ),
			'warnings'      => $warnings,
			'note'          => '修改前後的價格記在 YS CART 系統日誌（mcp）與 YS MCP 稽核紀錄；YS CART 的商品修訂紀錄目前不會出現這次修改。',
		];
	}

	/**
	 * product-price-update 的核准前驗證（核心在開核准單之前與每次執行前呼叫）：商品存在、不在垃圾桶、hash 與
	 * expected_price／expected_sale_price 相符、價格輸入合規。執行時 update_price() 自己會再驗一次。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_price( $input = null ) {
		$plan = self::plan_price( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * product-price-update 的核准單預覽：商品名稱、改之前與改之後的原價、特價、特價期間（唯讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_price( $input = null ) {
		$plan = self::plan_price( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$product = $plan['product'];
		$labels  = [
			'price'           => __( '原價', 'ys-mcp' ),
			'sale_price'      => __( '特價', 'ys-mcp' ),
			'sale_price_from' => __( '特價開始', 'ys-mcp' ),
			'sale_price_to'   => __( '特價結束', 'ys-mcp' ),
		];
		$show    = static fn( $v ): string => null === $v || '' === $v ? __( '（未設定）', 'ys-mcp' ) : (string) $v;
		$rows    = [
			[ 'label' => __( '商品', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 商品 ID 2: 商品名稱 3: 商品類型 */ __( '#%1$s「%2$s」（%3$s）', 'ys-mcp' ), (int) $product->id, (string) ( $product->title ?? '' ), (string) ( $product->type ?? '' ) ) ],
		];
		$parts   = [];
		foreach ( $plan['data'] as $field => $value ) {
			$from   = $plan['before'][ $field ] ?? null;
			$rows[] = [
				'label' => $labels[ $field ] ?? $field,
				'value' => $show( $from ) . ' → ' . $show( $value ),
				'tone'  => $from === $value ? 'normal' : 'warning',
			];
			if ( $from !== $value ) {
				$parts[] = ( $labels[ $field ] ?? $field ) . ' ' . $show( $from ) . ' → ' . $show( $value );
			}
		}
		return [
			'summary'  => sprintf( /* translators: 1: 商品 ID 2: 改了什麼 */ __( '商品 #%1$s：%2$s', 'ys-mcp' ), (int) $product->id, [] !== $parts ? implode( __( '；', 'ys-mcp' ), $parts ) : __( '價格和目前一樣（不會寫入）', 'ys-mcp' ) ),
			'rows'     => $rows,
			'warnings' => $plan['warnings'],
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * product-price-update 的檢查與要寫的欄位（驗證、預覽、執行共用；只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{product: object, data: array<string, ?string>, warnings: string[], before: array<string, ?string>, same: bool}|\WP_Error
	 */
	private static function plan_price( array $input ) {
		$product = self::load_checked( $input );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$current_price = YSCartEnv::money( $product->price ?? null );
		$current_sale  = YSCartEnv::money( $product->sale_price ?? null );
		if ( ! array_key_exists( 'expected_price', $input ) || ! array_key_exists( 'expected_sale_price', $input )
			|| ! self::same_money( $input['expected_price'], $current_price ) || ! self::same_money( $input['expected_sale_price'], $current_sale ) ) {
			return new \WP_Error(
				'ys_mcp_yscart_content_changed',
				'目前的價格和 expected_price／expected_sale_price 不同（現在原價 ' . ( $current_price ?? '未設定' ) . '、特價 ' . ( $current_sale ?? '未設定' ) . '）。商品可能剛被改過，請先用 yscart-product-get 重讀再決定。'
			);
		}
		$normalized = self::normalize_price_input( $input, $product );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}
		$before = [];
		$same   = true;
		foreach ( $normalized['data'] as $field => $value ) {
			$old              = $product->{$field} ?? null;
			$before[ $field ] = in_array( $field, [ 'price', 'sale_price' ], true ) ? YSCartEnv::money( $old ) : ( '' === (string) $old ? null : (string) $old );
			if ( $before[ $field ] !== $value ) {
				$same = false;
			}
		}
		return [
			'product'  => $product,
			'data'     => $normalized['data'],
			'warnings' => $normalized['warnings'],
			'before'   => $before,
			'same'     => $same,
		];
	}

	/**
	 * 讀商品並比對樂觀鎖。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return object|\WP_Error
	 */
	private static function load_checked( array $input ) {
		$id      = (int) ( $input['product_id'] ?? 0 );
		$product = $id > 0 ? YSProduct::find( $id ) : null;
		if ( ! $product ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個商品。' );
		}
		if ( 'trash' === (string) ( $product->status ?? '' ) ) {
			return new \WP_Error( 'ys_mcp_yscart_trashed', '這個商品在垃圾桶裡，不能修改；請使用者先到後台還原。' );
		}
		$expected = (string) ( $input['expected_hash'] ?? '' );
		if ( '' === $expected || ! hash_equals( YSCartEnv::product_hash( $product ), $expected ) ) {
			return new \WP_Error( 'ys_mcp_yscart_content_changed', '商品內容在讀取之後被改過（hash 不符）。請先用 yscart-product-get 重讀，確認後再用新的 hash 送出。' );
		}
		return $product;
	}

	/**
	 * 寫入回報成功、寫完再讀這個商品卻讀不到：照事實寫送了哪些欄位、讀不到，下一步讀一次比對。
	 *
	 * @param string[] $fields 這次寫入的欄位。
	 * @param string   $tool   要再送時用的工具。
	 */
	public static function reread_failed( array $fields, string $tool ): \WP_Error {
		return new \WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 回報 ' . implode( '、', $fields ) . ' 已寫入，但寫完再讀這個商品時讀不到資料，還沒比對存進去的內容。請用 yscart-product-get 讀一次這個商品，比對這些欄位：已經是這次送的值就不用再送；不是的話用新的 hash 再用 ' . $tool . ' 送一次。' );
	}

	/**
	 * 經 YSProduct::update() 寫入。
	 *
	 * YS CART 丟 YSCatalogMutationUncertain 時，這個請求裡 YS CART 已停止處理商品資料（核心後台同樣不在同一個請求裡重讀），
	 * 所以這裡不讀回，照事實寫送了哪些欄位，請呼叫端下一次用 yscart-product-get 讀。
	 * 同一個例外也用在寫入前就停下的情況（資料庫連線不在可以寫入商品的狀態；YS CART 各版的訊息都是 Catalog operation unavailable 開頭）：
	 * 那時還沒有寫，照事實說這次沒有寫入。
	 *
	 * @param int                   $id   商品 ID。
	 * @param array<string, ?string> $data 欄位。
	 * @return true|\WP_Error
	 */
	public static function save( int $id, array $data ) {
		$uncertain = '\YangSheep\Ecommerce\Services\Projection\YSCatalogMutationUncertain';
		try {
			$ok = YSProduct::update( $id, $data );
		} catch ( \Throwable $e ) {
			if ( $e instanceof $uncertain && 0 === strpos( $e->getMessage(), 'Catalog operation unavailable' ) ) {
				return new \WP_Error( 'ys_mcp_yscart_write_refused', 'YS CART 這次沒有寫入商品資料：資料庫連線不在可以寫入商品的狀態，寫入前就停下了（這次要寫的欄位：' . implode( '、', array_keys( $data ) ) . '），商品沒有被修改。請網站管理員確認資料庫連線；恢復後用 yscart-product-get 重讀、拿新的 hash 再送一次。' );
			}
			if ( $e instanceof $uncertain ) {
				return new \WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 寫入商品資料時資料庫沒有正常回覆，已停止處理（這次送出的欄位：' . implode( '、', array_keys( $data ) ) . '）。請用 yscart-product-get 讀一次這個商品，比對這些欄位：已經是這次送的值就不用再送；不是的話用新的 hash 再送一次。' );
			}
			error_log( 'YS MCP：yscart 商品寫入例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return new \WP_Error( 'ys_mcp_yscart_write_failed', 'YS CART 寫入時發生錯誤，商品可能沒有被修改。請先重讀確認。' );
		}
		if ( true === $ok ) {
			return true;
		}
		$failure = YSProduct::take_catalog_failure();
		$reason  = is_array( $failure ) ? (string) ( $failure['reason'] ?? '' ) : '';
		return new \WP_Error( 'ys_mcp_yscart_write_refused', 'YS CART 拒絕了這次寫入' . ( '' !== $reason ? "（{$reason}）" : '' ) . '，商品沒有被修改。' );
	}

	/**
	 * 寫一筆 YS CART 系統日誌（channel mcp）。寫不進去不影響結果。
	 *
	 * @param int                  $product_id 商品 ID。
	 * @param string               $what       改了什麼。
	 * @param array<string, mixed> $before     改之前。
	 * @param array<string, mixed> $after      改之後。
	 */
	private static function log_change( int $product_id, string $what, array $before, array $after ): void {
		$logger = '\YangSheep\Ecommerce\Utils\YSLogger';
		if ( ! class_exists( $logger ) || ! method_exists( $logger, 'info' ) ) {
			return;
		}
		try {
			$logger::info(
				'mcp',
				"YS MCP 修改商品 #{$product_id} 的{$what}（代理 #" . YSRequestContext::agent_id() . '）',
				[
					'product_id' => $product_id,
					'agent_id'   => YSRequestContext::agent_id(),
					'agent'      => YSRequestContext::agent_name(),
					'before'     => $before,
					'after'      => $after,
				]
			);
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * 日誌用的摘錄：太長只留開頭，附長度與 md5。
	 *
	 * @param mixed $value 值。
	 * @return string|array<string, mixed>
	 */
	private static function excerpt( $value ) {
		$value = (string) $value;
		if ( mb_strlen( $value ) <= self::LOG_EXCERPT ) {
			return $value;
		}
		return [
			'excerpt' => mb_substr( $value, 0, self::LOG_EXCERPT ),
			'length'  => mb_strlen( $value ),
			'md5'     => md5( $value ),
		];
	}
}
