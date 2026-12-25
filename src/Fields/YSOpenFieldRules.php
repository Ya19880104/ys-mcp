<?php
/**
 * 欄位層：一個自訂欄位能不能開放給 AI、管理員填的一筆設定對不對（1.6.0）。
 *
 * 後台存檔、每次讀寫都用同一套（YSOpenFieldList::rows() 讀清單時也看 blocked()），不靠前端擋：
 * - 不能開：WordPress、WooCommerce 與其他外掛的內部欄位（YSFieldAccess::is_protected_key()）、金鑰與密碼、登入驗證與付款用的資料、
 *   鍵名有看不到的字元、別的來源（ACF、已註冊的 meta、模組…）已經開放的。
 * - 只能開只讀：現有的值是陣列、JSON、序列化，或同一個鍵有好幾筆（寫回去會把別人的資料弄壞）；存的是程式碼（YSOpenFieldCode）。
 * - 型別要跟現有的值對得上：一個都對不上就不收（例如現有的值都是文字，選成日期）。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSOpenFieldRules {

	/** 開放的程度 => 給管理員看的寫法。 */
	public const ACCESS = [
		'read'  => '只讀',
		'write' => '可讀可改',
	];

	/** 鍵名最長（資料庫欄位的索引長度）。 */
	private const KEY_MAX = 191;

	/** 給 AI 看的名稱、單選的選項：最多幾個字、最多幾個。 */
	private const LABEL_MAX = 60;
	private const OPTION_MAX = 100;
	private const OPTIONS_MAX = 100;

	/** 登入驗證與付款用的資料（snake() 拆開之後比）：從名稱看不出是金鑰，但讀得到就能登入別人的帳號、用別人的卡付款。 */
	private const LOGIN_KEYS = '/two_?factor|(?:^|_)(?:2fa|totp|otp|mfa)(?:_|$)|authenticator|(?:backup|recovery)_?codes?(?:_|$)|(?:reset|activation|login)_?(?:key|code|link|url)(?:_|$)|auto_?login|magic_?(?:link|login)|(?:one_?time|sms|verify|confirm|confirmation|two_step)_?code(?:_|$)|card_key(?:_|$)|^_new_email$/';

	/** 受保護的鍵（YSFieldAccess::is_protected_key()）是誰的：給管理員看的原因用；其他的寫 WordPress 或外掛。 */
	private const OWNERS = [
		'Rank Math'   => '/^_?rank_math_/',
		'Elementor'   => '/^_elementor_/',
		'YS MCP'      => '/^_?ys_mcp_/',
		'WooCommerce' => '/^(?:_wc_|_woocommerce_|_price$|_regular_price$|_sale_price$|_sku$|_stock$|_stock_status$|_manage_stock$|total_sales$)/',
	];

	/**
	 * 這個鍵不能開放的原因（給管理員看的一句話）；空字串＝可以。
	 *
	 * @param string $subtype 文章類型或分類法（商品變體另外擋 attribute_*：變體是哪個顏色、哪個尺寸）。
	 */
	public static function blocked( string $key, string $subtype = '' ): string {
		if ( '' === $key || trim( $key ) !== $key || strlen( $key ) > self::KEY_MAX || 1 !== preg_match( '/^[^\p{C}]+$/u', $key ) ) {
			return '鍵名是空的、太長，或有看不到的字元。';
		}
		if ( YSFieldAccess::is_protected_key( $key ) ) {
			$owner = array_keys( array_filter( self::OWNERS, static fn( string $pattern ): bool => 1 === preg_match( $pattern, strtolower( $key ) ) ) );
			return ( isset( $owner[0] ) ? $owner[0] . ' ' : 'WordPress 或外掛' ) . '內部用的資料。';
		}
		if ( 'product_variation' === $subtype && 0 === stripos( $key, 'attribute_' ) ) {
			return 'WooCommerce 內部用的資料。';
		}
		if ( YSSecretMasker::is_secret_name( $key ) || YSSecretMasker::is_secret_option( $key ) ) {
			return '鍵名看起來是密碼或金鑰。';
		}
		return 1 === preg_match( self::LOGIN_KEYS, self::snake( $key ) ) ? '登入驗證或付款用的資料。' : '';
	}

	/**
	 * 鍵名拆成用 _ 隔開的小寫字：customCSS → custom_css、page-css → page_css（2FA 不拆開）。
	 */
	public static function snake( string $key ): string {
		$split = (string) preg_replace( [ '/([A-Z])(?=[A-Z][a-z])/', '/([a-z0-9])(?=[A-Z])(?!(?<=2)FA)/' ], '$1_', $key );
		return strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '_', $split ) );
	}

	/**
	 * 一個值是不是金鑰（授權資料裡長得像授權碼的也算）。
	 */
	public static function is_secret( string $key, string $value ): bool {
		return YSSecretMasker::is_secret_value( $value, YSSecretMasker::is_licence_name( $key ) ) || YSSecretMasker::is_stored_key( $key, $value );
	}

	/**
	 * 這一個物件現有的值能不能改掉；空字串＝可以。
	 * 整體掃描看不到每一件：開成文字的欄位，某一件存的可能是陣列。
	 *
	 * @param array<int, mixed> $rows 這個鍵現有的每一筆（get_metadata 的 single=false）。
	 */
	public static function object_problem( string $key, array $rows ): string {
		if ( count( $rows ) > 1 ) {
			return '這一件的這個欄位有 ' . count( $rows ) . ' 筆值，改了會互相蓋掉。';
		}
		$value = [] === $rows ? '' : reset( $rows );
		if ( YSOpenFieldValue::is_structure( $value ) ) {
			return '這一件現有的值是陣列或整包資料，改了會弄壞。';
		}
		return is_string( $value ) && self::is_secret( $key, $value ) ? '這一件現有的值是金鑰。' : '';
	}

	/**
	 * 檢查管理員填的一筆，回可以存的設定。
	 *
	 * @param array<string, mixed>      $input   key、label、type、format、access、options。
	 * @param array<string, mixed>|null $found   YSFieldScanner 看到的（count、values、structure、multiple、secret、code）；null＝最近的內容裡沒有這個鍵。
	 * @param string                    $source  別的來源的名稱（已經由它開放）；空字串＝沒有。
	 * @param array<string, mixed>|null $current 現在的設定（已經開放過）；null＝還沒開放。
	 * @param string                    $subtype 文章類型或分類法。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function check( array $input, ?array $found, string $source, ?array $current, string $subtype = '' ) {
		$key = (string) ( $input['key'] ?? '' );
		$bad = static fn( string $why ): \WP_Error => new \WP_Error( 'ys_mcp_open_field_invalid', '欄位「' . $key . '」沒有存：' . $why );
		$why = self::blocked( $key, $subtype );
		if ( '' !== $why ) {
			return $bad( '不能開放，' . $why );
		}
		if ( '' !== $source ) {
			return $bad( '已經由' . $source . '開放，不用再開。' );
		}
		if ( null === $found && null === $current ) {
			return $bad( '最近 ' . YSFieldScanner::OBJECTS . ' 件內容裡沒有這個欄位，請重新整理頁面再選。' );
		}
		$access = (string) ( $input['access'] ?? '' );
		if ( ! isset( self::ACCESS[ $access ] ) ) {
			return $bad( '「AI 可以」只能選' . implode( '、', self::ACCESS ) . '。' );
		}
		if ( ! empty( $found['secret'] ) ) {
			return $bad( '不能開放，裡面存的是金鑰。' );
		}
		$label = mb_substr( trim( sanitize_text_field( (string) ( $input['label'] ?? '' ) ) ), 0, self::LABEL_MAX );
		$row   = [
			'key'     => $key,
			'label'   => '' !== $label ? $label : $key,
			'type'    => (string) ( $input['type'] ?? '' ),
			'format'  => '',
			'access'  => $access,
			'options' => [],
		];
		if ( ! empty( $found['structure'] ) || ! empty( $found['multiple'] ) || ( null === $found && YSOpenFieldValue::STRUCTURE === ( $current['type'] ?? '' ) ) ) {
			if ( 'read' !== $access ) {
				return $bad( empty( $found['multiple'] ) ? '現有的值是陣列或整包資料，只能開只讀。' : '同一件內容有好幾筆值，只能開只讀。' );
			}
			$row['type'] = YSOpenFieldValue::STRUCTURE;
			return $row;
		}
		if ( 'read' !== $access && ( YSOpenFieldCode::is_name( $key ) || ! empty( $found['code'] ) ) ) {
			return $bad( '存的是程式碼，只能開只讀。' );
		}
		if ( ! isset( YSOpenFieldValue::TYPES[ $row['type'] ] ) ) {
			return $bad( '請選型別。' );
		}
		$row['format']  = in_array( $row['type'], [ 'boolean', 'date' ], true ) ? (string) ( $input['format'] ?? '' ) : '';
		$row['options'] = 'select' === $row['type'] && is_array( $input['options'] ?? null ) ? self::clean_options( $input['options'] ) : [];
		if ( ! YSOpenFieldValue::format_ok( $row['type'], $row['format'] ) ) {
			return $bad( 'boolean' === $row['type'] ? '請選「是」和「否」在網站上存成什麼。' : '請選日期在網站上的格式。' );
		}
		if ( 'select' === $row['type'] && [] === $row['options'] ) {
			return $bad( '單選要填選項，一行一個。' );
		}
		$values = array_filter( array_map( 'strval', array_keys( (array) ( $found['values'] ?? [] ) ) ), 'strlen' );
		if ( [] !== $values && [] === array_filter( $values, static fn( string $value ): bool => YSOpenFieldValue::readable( $row, $value ) ) ) {
			return $bad( '現有的值（例如「' . mb_substr( (string) reset( $values ), 0, 20 ) . '」）跟選的' . YSOpenFieldValue::TYPES[ $row['type'] ] . '對不上。' );
		}
		return $row;
	}

	/**
	 * 選項文字 → 值 => 名稱。一行一個；有 | 時前面是網站存的值、後面是名稱。
	 *
	 * @return array<int|string, string>
	 */
	public static function parse_options( string $text ): array {
		$out = [];
		foreach ( preg_split( '/\R/u', $text ) ?: [] as $line ) {
			$part  = array_map( 'trim', preg_split( '/[|｜]/u', $line, 2 ) ?: [] );
			$value = (string) ( $part[0] ?? '' );
			if ( '' !== $value && ! isset( $out[ $value ] ) ) {
				$out[ $value ] = '' !== (string) ( $part[1] ?? '' ) ? $part[1] : $value;
			}
		}
		return self::clean_options( $out );
	}

	/**
	 * 選項 → 給管理員改的文字（parse_options() 的反向）。
	 *
	 * @param array<int|string, string> $options 選項。
	 */
	public static function options_text( array $options ): string {
		$lines = [];
		foreach ( $options as $value => $label ) {
			$lines[] = (string) $value === $label ? $label : $value . '|' . $label;
		}
		return implode( "\n", $lines );
	}

	/**
	 * 清理選項（數量、長度、只留文字）。
	 *
	 * @param array<int|string, mixed> $options 選項。
	 * @return array<int|string, string>
	 */
	public static function clean_options( array $options ): array {
		$out = [];
		foreach ( array_slice( $options, 0, self::OPTIONS_MAX, true ) as $value => $label ) {
			if ( '' !== (string) $value && mb_strlen( (string) $value ) <= self::OPTION_MAX && is_scalar( $label ) ) {
				$label         = sanitize_text_field( (string) $label );
				$out[ $value ] = '' !== $label ? mb_substr( $label, 0, self::OPTION_MAX ) : (string) $value;
			}
		}
		return $out;
	}
}
