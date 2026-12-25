<?php
/**
 * core：網站設定（option）讀寫
 *
 * 讀：一律經 YSSecretMasker 遮蔽（整個是秘密的 option、值裡秘密名稱的欄位）。
 * 寫（較安全的取捨，回報時列出）：
 * - option-update 永遠要管理員核准（YSAbilityPolicy::ALWAYS_APPROVAL）。下面的檢查寫在 can_update()，
 *   當 ability 的 permission_callback：開核准單之前就擋，執行時（update_option）再檢查一次。
 * - 封鎖清單（YSOptionGuard）裡的不能寫；名稱只收 ASCII。
 * - 名稱本身像秘密（*_api_key、*_secret、*_token…）的不能寫。
 * - 值裡有遮蔽字串的不能寫（不能把 [ys-mcp-masked…] 寫回去蓋掉真值；JSON／序列化字串裡的也算）。
 * - 綁定帳號沒有 unfiltered_html 時，值裡（含巢狀陣列、陣列鍵、JSON／序列化字串裡）的字串過 wp_kses_post，
 *   會被改動就拒絕（不能靠 option 塞 <script>、事件屬性給前台輸出）。
 * - 陣列裡秘密名稱的欄位不能新增、修改或刪除（AI 看不到真值，也不該替換金鑰）；JSON／序列化字串會先解開比對
 *   （跳脫寫法改不掉）。這類設定請到後台改。
 * - 原值裡有 PHP 物件的不能寫（整份換成陣列會弄壞外掛）。
 * - 序列化後超過 256 KB 的不能寫。
 * - 新建的 option 不自動載入（autoload=off）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Security\YSOptionGuard;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSOptionTools {

	/** 寫入大小上限（序列化後）。 */
	public const MAX_BYTES = 262144;

	/** 名稱格式（讀寫共用）。 */
	private const NAME_PATTERN = '/^[A-Za-z0-9_\-\.:]{1,191}$/';

	/**
	 * 取名稱；格式不對回 WP_Error。
	 *
	 * @param mixed $input 輸入。
	 * @return string|\WP_Error
	 */
	private static function name( $input ) {
		$name = is_array( $input ) && isset( $input['name'] ) && is_string( $input['name'] ) ? $input['name'] : '';
		if ( ! preg_match( self::NAME_PATTERN, $name ) ) {
			return new \WP_Error( 'ys_mcp_bad_option_name', 'option 名稱只能是英數字與 _-.:，最長 191 字元。' );
		}
		return $name;
	}

	/**
	 * option-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_option( $input = null ) {
		$name = self::name( $input );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		$missing = new \stdClass();
		$value   = get_option( $name, $missing );
		if ( $value === $missing ) {
			return [
				'name'   => $name,
				'exists' => false,
				'value'  => null,
			];
		}
		$masked = YSSecretMasker::mask( $name, $value );
		return [
			'name'        => $name,
			'exists'      => true,
			'value'       => $masked,
			'masked'      => YSSecretMasker::holds_mask( $masked ),
			'writable'    => ! YSOptionGuard::is_write_blocked( $name ) && ! self::is_secret_option_name( $name ) && ! ( is_string( $masked ) && 0 === strpos( $masked, YSSecretMasker::MARK ) ),
			'has_objects' => self::has_objects( $value ),
		];
	}

	/**
	 * option-update 的權限與寫入前檢查。是 ability 的 permission_callback（開核准單之前就擋），
	 * update_option() 執行時再跑一次（核准到執行之間 option 可能被改過）。
	 *
	 * @param mixed $input 輸入（name、value）。
	 * @return true|\WP_Error
	 */
	public static function can_update( $input = null ) {
		return self::check_update( $input, false );
	}

	/**
	 * module-option-patch 用（v0.2 int2）：呼叫端已確認 option 屬於偵測到的自建模組、不是產品型外掛
	 * （YSModuleOptionGuard），封鎖清單改用模組模式（只放行裸 ys_ 前綴）；秘密、遮蔽值、kses、大小、PHP 物件檢查照舊。
	 * 刻意和 can_update 分成兩個方法：ability 回呼只會呼叫 can_update，不會誤帶模組模式。
	 *
	 * @param array<string, mixed> $input 輸入（name、value）。
	 * @return true|\WP_Error
	 */
	public static function can_update_module_owned( array $input ) {
		return self::check_update( $input, true );
	}

	/**
	 * 寫入前檢查本體。
	 *
	 * @param mixed $input        輸入（name、value）。
	 * @param bool  $module_owned 模組模式。
	 * @return true|\WP_Error
	 */
	private static function check_update( $input, bool $module_owned ) {
		$cap = YSPermission::cap( 'manage_options', '修改網站設定' );
		if ( true !== $cap ) {
			return $cap;
		}
		$name = self::name( $input );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		if ( YSOptionGuard::is_write_blocked( $name, $module_owned ) ) {
			return new \WP_Error( 'ys_mcp_option_blocked', '「' . $name . '」在 YS MCP 的保護清單裡（網站網址、管理員信箱、註冊與角色、外掛與主題啟用、小工具、主題設定、排程、密鑰、暫存、WooCommerce、金流與物流、YS 外掛設定…），不能用 MCP 修改，請到後台處理。' );
		}
		if ( self::is_secret_option_name( $name ) ) {
			return new \WP_Error( 'ys_mcp_option_secret', '「' . $name . '」看起來是密碼、金鑰或 token 類的設定，不能用 MCP 修改，請到後台處理。' );
		}
		if ( ! is_array( $input ) || ! array_key_exists( 'value', $input ) ) {
			return new \WP_Error( 'ys_mcp_missing_value', '缺少 value。' );
		}
		$value = $input['value'];

		if ( YSSecretMasker::holds_mask( $value ) ) {
			return new \WP_Error( 'ys_mcp_masked_value', '值裡有遮蔽字串（[ys-mcp-masked…]）。遮蔽字串不是真正的值，不能寫回去；請只送要改的設定，含秘密欄位的設定請到後台改。' );
		}
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$bad = self::kses_violation( $value );
			if ( null !== $bad ) {
				// 訊息會經過 YSErrorSanitizer 去標籤，角括號換成 ‹ › 才看得到是哪一段。
				return new \WP_Error( 'ys_mcp_option_kses', '綁定的帳號沒有 unfiltered_html 權限，值裡不能有會被 WordPress 過濾掉的 HTML（例如 script 標籤、onerror 這類事件屬性、javascript: 連結）。有問題的內容（角括號以 ‹ › 顯示）：' . str_replace( [ '<', '>' ], [ '‹', '›' ], $bad ) );
			}
		}
		if ( strlen( (string) maybe_serialize( $value ) ) > self::MAX_BYTES ) {
			return new \WP_Error( 'ys_mcp_value_too_large', '值太大（上限 256 KB）。' );
		}

		$missing = new \stdClass();
		$old     = get_option( $name, $missing );
		$exists  = $old !== $missing;
		if ( $exists && self::has_objects( $old ) ) {
			return new \WP_Error( 'ys_mcp_option_has_objects', '「' . $name . '」存的是 PHP 物件，整份換掉會弄壞外掛，不能用 MCP 修改。' );
		}
		$licence     = YSSecretMasker::is_licence_name( $name );
		$old_secrets = $exists ? self::secret_paths( $old, '', 0, $licence ) : [];
		$new_secrets = self::secret_paths( $value, '', 0, $licence );
		if ( $old_secrets != $new_secrets ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- 陣列比對鍵值（順序不同不算改）
			return new \WP_Error( 'ys_mcp_option_secret_fields', '這次修改會新增、改動或刪掉「' . $name . '」裡的密碼／金鑰類欄位（' . implode( '、', array_slice( array_unique( array_merge( array_keys( $old_secrets ), array_keys( $new_secrets ) ) ), 0, 5 ) ) . '），不能用 MCP 修改，請到後台處理。' );
		}
		// 0.3.0-beta.9：不安全 HTML（YSHtmlGuard，不看 unfiltered_html）：設定常被外掛或佈景原樣輸出到前台。跟原值比，原本就有的照收。
		// 0.3.0-beta.11：option 的值本身（第 0 層）不管鍵名都看危險網址（外掛常把設定值當連結輸出）。
		$unsafe = YSHtmlGuard::check_value( $value, $exists ? $old : null, 'value', false, 0 );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		return true;
	}

	/**
	 * option-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_option( $input = null ) {
		$ok = self::can_update( $input );
		if ( true !== $ok ) {
			return $ok;
		}
		$name    = (string) $input['name'];
		$value   = $input['value'];
		$missing = new \stdClass();
		$exists  = get_option( $name, $missing ) !== $missing;

		$changed = $exists ? update_option( $name, $value ) : add_option( $name, $value, '', false );
		return [
			'name'    => $name,
			'created' => ! $exists && $changed,
			'changed' => (bool) $changed,
			'message' => $changed
				? ( $exists ? '已修改「' . $name . '」。' : '已新增「' . $name . '」（不自動載入）。' )
				: '「' . $name . '」的值跟原本一樣，沒有變更。',
			'value'   => YSSecretMasker::mask( $name, get_option( $name ) ),
		];
	}

	/**
	 * 名稱本身代表秘密（整個 option 都是秘密，或名稱像 *_api_key）。
	 *
	 * @param string $name option 名稱。
	 */
	private static function is_secret_option_name( string $name ): bool {
		return YSSecretMasker::is_secret_option( $name ) || YSSecretMasker::is_secret_name( $name );
	}

	/**
	 * 值裡有沒有 PHP 物件（任何深度）。
	 *
	 * @param mixed $value 值。
	 * @param int   $depth 深度。
	 */
	private static function has_objects( $value, int $depth = 0 ): bool {
		if ( is_object( $value ) ) {
			return true;
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		if ( $depth > 64 ) {
			return true; // 太深就當作有（不給寫）。
		}
		foreach ( $value as $item ) {
			if ( self::has_objects( $item, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 沒有 unfiltered_html 的帳號：值裡（任何深度，含陣列鍵與 JSON／序列化字串裡）有沒有會被 wp_kses_post 改掉的字串。
	 * 比對時兩邊都先正規化實體並解碼，單純的 & 或 > 不算；標籤、屬性、協定被拿掉才算。
	 *
	 * @param mixed $value 值。
	 * @param int   $depth 深度。
	 * @return string|null 有問題的片段（最多 80 字）；沒問題回 null。
	 */
	private static function kses_violation( $value, int $depth = 0 ): ?string {
		if ( $depth > 64 ) {
			return '（巢狀太深，無法檢查）';
		}
		if ( is_string( $value ) ) {
			$flags = ENT_QUOTES | ENT_HTML5;
			$clean = html_entity_decode( wp_kses_post( $value ), $flags, 'UTF-8' );
			$plain = html_entity_decode( wp_kses_normalize_entities( $value ), $flags, 'UTF-8' );
			if ( $clean !== $plain ) {
				return mb_substr( $value, 0, 80 );
			}
			[ $kind, $decoded ] = YSSecretMasker::decode_embedded( $value );
			if ( 'json' === $kind || 'serialized' === $kind ) {
				return self::kses_violation( $decoded, $depth + 1 );
			}
			return null;
		}
		if ( is_object( $value ) ) {
			$value = $value instanceof \__PHP_Incomplete_Class ? (array) $value : get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$bad = ( is_string( $key ) ? self::kses_violation( $key, $depth + 1 ) : null ) ?? self::kses_violation( $item, $depth + 1 );
				if ( null !== $bad ) {
					return $bad;
				}
			}
		}
		return null;
	}

	/**
	 * 值裡秘密欄位的路徑 => 值的雜湊。哪些算秘密跟讀取時的遮蔽一致：名稱、一看格式就是金鑰的值、授權資料裡的授權碼。
	 * 字串裡的 JSON／序列化值先解開再找（路徑標上 [json]／[serialized]），跳脫寫法（例如鍵名用 u005f 跳脫序列）改不掉。
	 * 太深或序列化字串解不開時放一個無法對上的值（fail closed）。
	 *
	 * @param mixed  $value   值。
	 * @param string $path    目前路徑。
	 * @param int    $depth   深度。
	 * @param bool   $licence 在授權資料裡。
	 * @return array<string, string>
	 */
	private static function secret_paths( $value, string $path = '', int $depth = 0, bool $licence = false ): array {
		if ( $depth > 64 ) {
			return [ $path . '#too-deep' => bin2hex( random_bytes( 8 ) ) ]; // 每次都不同：前後一定對不上，拒絕寫入。
		}
		if ( is_string( $value ) ) {
			if ( YSSecretMasker::is_secret_value( $value, $licence ) ) {
				return [ '' === $path ? '整個值' : $path => hash( 'sha256', $value ) ];
			}
			[ $kind, $decoded ] = YSSecretMasker::decode_embedded( $value );
			if ( 'json' === $kind || 'serialized' === $kind ) {
				return self::secret_paths( $decoded, $path . '[' . $kind . ']', $depth + 1, $licence );
			}
			if ( 'broken' === $kind ) {
				return [ $path . '[broken]' => hash( 'sha256', $value ) ]; // 解不開就整串比對：沒改可以，改了就拒絕。
			}
			return [];
		}
		if ( is_object( $value ) ) {
			$value = $value instanceof \__PHP_Incomplete_Class ? (array) $value : get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return [];
		}
		$out = [];
		foreach ( $value as $key => $item ) {
			$code = is_string( $key ) && YSSecretMasker::is_secret_value( $key, $licence ); // 金鑰、授權碼自己就是鍵：訊息裡不能印出來。
			$here = ( '' === $path ? '' : $path . '.' ) . ( $code ? YSSecretMasker::mask_string( $key ) . ' ' . substr( hash( 'sha256', $key ), 0, 8 ) : $key );
			if ( $code || ( is_string( $key ) && YSSecretMasker::is_secret_name( $key ) ) || YSSecretMasker::is_stored_key( $key, $item ) ) {
				$out[ $here ] = hash( 'sha256', (string) maybe_serialize( $item ) );
				continue;
			}
			$out += self::secret_paths( $item, $here, $depth + 1, $licence || ( is_string( $key ) && YSSecretMasker::is_licence_name( $key ) ) );
		}
		ksort( $out );
		return $out;
	}
}
