<?php
/**
 * JetEngine 工具包：安全檢查（CCT、選項頁、meta box 共用）。
 *
 * - HTML：wysiwyg 交給 YS MCP 的 YSHtmlGuard（跟舊值比，新的不安全 HTML 拒收、舊的只警告；見 YSJetFields::prepare_text）；
 *   其他文字欄位不收 <。
 * - 網址：先解 HTML 實體、去掉控制字元與空白，再判斷協定（擋 javascript:、vbscript:、data: 這類），另外再過 YSHtmlGuard::bad_url。
 * - option 名稱：用 YS MCP 的 YSOptionGuard（網站核心、WooCommerce、金流物流、所有 ys_ 設定）與 YSSecretMasker 的秘密名稱判斷。
 * - 欄位名稱：像秘密的（password、secret、token、key…）讀取遮蔽、不給寫；像個資的（email、電話、地址、姓名…）標 pii
 *  （YSModulePii 的判斷再加 JetEngine 欄位常見的寫法）。
 * - filter ys_mcp_jetengine_readable_fields：網站可以限制哪些欄位能讀（讀不到的也不給寫）。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Tools\JetEngine;

use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Security\YSOptionGuard;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Modules\YSModulePii;

defined( 'ABSPATH' ) || exit;

/**
 * 安全檢查。
 */
final class YSJetGuard {

	/** 名稱裡出現就算秘密的片段（另外用 YSSecretMasker 的判斷）。 */
	private const SECRET_PARTS = [ 'password', 'passwd', 'secret', 'token', 'apikey', 'api_key', 'private_key', 'access_key', 'credential', 'passphrase', 'hash_key', 'hashkey', 'hash_iv', 'hashiv' ];

	/** 名稱分段完全等於這些就算秘密（例：map_key、license-key）。 */
	private const SECRET_SEGMENTS = [ 'key', 'keys', 'pass', 'pwd', 'salt', 'secret', 'token' ];

	/** 名稱分段完全等於這些就算個資。 */
	private const PII_SEGMENTS = [ 'email', 'mail', 'phone', 'tel', 'telephone', 'mobile', 'cell', 'cellphone', 'fax', 'address', 'addr', 'street', 'zipcode', 'postcode', 'birthday', 'birthdate', 'idno', 'idcard', 'passport' ];

	/** 名稱分段是 name、前面是這些時算個資（first_name、customer_name…）；單獨的 name 也算。 */
	private const PERSON_PREFIXES = [ 'first', 'last', 'full', 'real', 'nick', 'sur', 'given', 'family', 'customer', 'contact', 'user', 'member', 'buyer', 'recipient', 'receiver', 'sender', 'applicant', 'guest', 'patient', 'student', 'parent', 'owner', 'person', 'billing', 'shipping' ];

	/** 標題含這些字算個資。 */
	private const PII_WORDS = [ '姓名', '手機', '電話', '地址', '住址', '信箱', '電子郵件', '身分證', '身份證', '生日', '聯絡人', 'email', 'e-mail', 'phone' ];

	/* ───────────── HTML 與網址 ───────────── */

	/**
	 * 屬性值裡有沒有藏 javascript:、vbscript:、data:text/html（先解實體、去控制字元與空白再找，任何位置）。
	 *
	 * @param string $text 屬性值。
	 */
	public static function has_script_url( string $text ): bool {
		return 1 === preg_match( '/(?:java|vb|live)script:|data:text\/html/', self::flatten( $text ) );
	}

	/**
	 * 一般文字被當成網址輸出時會不會變成 javascript: 這類網址：正規化後開頭是這些協定就算
	 *（瀏覽器解析網址時會去掉前後空白、控制字元與中間的 tab、換行；實體在屬性裡也會先解開）。
	 *
	 * @param string $text 文字。
	 */
	public static function starts_with_script_url( string $text ): bool {
		return 1 === preg_match( '/^(?:(?:java|vb|live)script:|data:text\/html)/', self::flatten( $text ) )
			|| '' !== YSHtmlGuard::bad_url( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * 網址的協定不安全：有協定而且不是 WordPress 允許的（wp_allowed_protocols；javascript:、data: 都不在裡面）。
	 * 沒有協定的（站內路徑、#錨點、?參數）算安全。
	 *
	 * @param string $url 網址。
	 */
	public static function unsafe_url( string $url ): bool {
		$flat = self::flatten( $url );
		if ( '' === $flat || 1 !== preg_match( '/^([a-z][a-z0-9+.\-]*):/', $flat, $m ) ) {
			return false;
		}
		return ! in_array( $m[1], array_map( 'strtolower', (array) wp_allowed_protocols() ), true );
	}

	/**
	 * 判斷用的正規化：HTML 實體解兩次（含 &colon; &Tab; 這類 HTML5 實體）、去掉 C0／C1 控制字元、所有空白與零寬字元、轉小寫。
	 *
	 * @param string $value 值。
	 */
	private static function flatten( string $value ): string {
		$value = html_entity_decode( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = (string) preg_replace( '/[\x{0000}-\x{0020}\x{007F}-\x{00A0}\x{00AD}\x{1680}\x{180E}\x{2000}-\x{200F}\x{2028}-\x{202F}\x{205F}-\x{206F}\x{3000}\x{FEFF}]+/u', '', $value );
		return strtolower( $value );
	}

	/* ───────────── option 名稱 ───────────── */

	/**
	 * 這個 option 不能寫的原因（空字串＝可以寫）。
	 *
	 * @param string $option option 名稱。
	 */
	public static function option_block_reason( string $option ): string {
		if ( YSOptionGuard::is_write_blocked( $option ) ) {
			return sprintf( '存放的 option「%s」受保護（網站核心、WooCommerce、金流物流或 YS 外掛的設定，同 YS MCP 的 option 保護），不能用這個工具改。', self::cut_name( $option ) );
		}
		if ( YSSecretMasker::is_secret_option( $option ) || self::is_secret_name( $option ) ) {
			return sprintf( '存放的 option「%s」名稱像密碼或金鑰，不能用這個工具改。', self::cut_name( $option ) );
		}
		return '';
	}
	/* ───────────── 欄位名稱：秘密與個資 ───────────── */

	/**
	 * 名稱像秘密（密碼、金鑰、權杖…）。
	 *
	 * @param string $name 名稱。
	 */
	public static function is_secret_name( string $name ): bool {
		if ( YSSecretMasker::is_secret_name( $name ) ) {
			return true;
		}
		$snake = self::snake( $name );
		if ( '' === $snake ) {
			return false;
		}
		foreach ( self::SECRET_PARTS as $part ) {
			if ( false !== strpos( $snake, $part ) ) {
				return true;
			}
		}
		return [] !== array_intersect( explode( '_', $snake ), self::SECRET_SEGMENTS );
	}

	/**
	 * 欄位是秘密：欄位名像秘密。
	 *
	 * @param array<string, mixed> $field 欄位。
	 */
	public static function is_secret_field( array $field ): bool {
		return self::is_secret_name( (string) ( $field['name'] ?? '' ) );
	}

	/**
	 * 欄位是個資：欄位名或標題像 email、電話、手機、地址、姓名…；文字欄位的輸入類型是 email、tel 也算。
	 *
	 * @param array<string, mixed> $field 欄位。
	 */
	public static function is_pii_field( array $field ): bool {
		$name  = (string) ( $field['name'] ?? '' );
		$title = YSJetFields::title( $field );
		if ( in_array( strtolower( (string) ( $field['input_type'] ?? '' ) ), [ 'email', 'tel' ], true ) ) {
			return true;
		}
		if ( YSModulePii::is_pii_name( $name ) || YSModulePii::is_pii_name( $title ) ) {
			return true;
		}
		foreach ( self::PII_WORDS as $word ) {
			if ( false !== mb_stripos( $title, $word ) ) {
				return true;
			}
		}
		$segments = explode( '_', self::snake( $name ) );
		if ( [] !== array_intersect( $segments, self::PII_SEGMENTS ) ) {
			return true;
		}
		$count = count( $segments );
		if ( 1 === $count && 'name' === $segments[0] ) {
			return true;
		}
		return $count >= 2 && 'name' === $segments[ $count - 1 ] && in_array( $segments[ $count - 2 ], self::PERSON_PREFIXES, true );
	}

	/**
	 * 遮蔽字串（同 YS MCP 的格式：只寫長度）。
	 *
	 * @param mixed $value 原值。
	 */
	public static function mask( $value ): string {
		$text = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
		return YSSecretMasker::mask_string( $text );
	}

	/**
	 * 欄位本身或 repeater 裡的子欄位名稱像秘密（有就整個欄位不給寫，免得把遮蔽字串寫回去）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param int                  $depth repeater 層數。
	 */
	public static function has_secret( array $field, int $depth = 0 ): bool {
		if ( self::is_secret_field( $field ) ) {
			return true;
		}
		if ( 'repeater' === (string) ( $field['type'] ?? '' ) && $depth < YSJetFields::MAX_DEPTH + 2 ) {
			foreach ( YSJetFields::children( $field ) as $child ) {
				if ( self::has_secret( $child, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * 欄位說明加上 secret（與 pii）標記，repeater 子欄位也加。
	 *
	 * @param array<string, mixed> $desc     YSJetFields::describe() 的結果。
	 * @param array<string, mixed> $field    欄位。
	 * @param bool                 $with_pii 要不要標 pii。
	 * @return array<string, mixed>
	 */
	public static function flag_described( array $desc, array $field, bool $with_pii ): array {
		if ( $with_pii ) {
			$desc['pii'] = self::is_pii_field( $field );
		}
		$desc['secret'] = self::is_secret_field( $field );
		if ( isset( $desc['fields'] ) && is_array( $desc['fields'] ) ) {
			$children = YSJetFields::children( $field );
			foreach ( $desc['fields'] as $i => $child_desc ) {
				$name = is_array( $child_desc ) ? (string) ( $child_desc['name'] ?? '' ) : '';
				if ( isset( $children[ $name ] ) ) {
					$desc['fields'][ $i ] = self::flag_described( $child_desc, $children[ $name ], $with_pii );
				}
			}
		}
		return $desc;
	}

	/**
	 * 給 AI 看的值：秘密一律遮；個資在 $show_pii 為 false 時遮；repeater 逐項逐子欄位遮。空值不遮。
	 *
	 * @param array<string, mixed> $field    欄位。
	 * @param mixed                $value    值。
	 * @param bool                 $show_pii 個資回原值。
	 * @param int                  $depth    repeater 層數。
	 * @return mixed
	 */
	public static function mask_value( array $field, $value, bool $show_pii, int $depth = 0 ) {
		if ( YSJetFields::is_empty( $value ) ) {
			return $value;
		}
		if ( self::hidden( $field, $show_pii ) ) {
			return self::mask( $value );
		}
		if ( 'repeater' === (string) ( $field['type'] ?? '' ) && is_array( $value ) && $depth < YSJetFields::MAX_DEPTH + 2 ) {
			$children = YSJetFields::children( $field );
			foreach ( $value as $key => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				foreach ( $item as $sub => $sub_value ) {
					if ( isset( $children[ (string) $sub ] ) ) {
						$value[ $key ][ $sub ] = self::mask_value( $children[ (string) $sub ], $sub_value, $show_pii, $depth + 1 );
					}
				}
			}
		}
		return $value;
	}

	/**
	 * 整個欄位的值要遮（秘密，或沒要求看個資時的個資）。
	 *
	 * @param array<string, mixed> $field    欄位。
	 * @param bool                 $show_pii 個資回原值。
	 */
	public static function hidden( array $field, bool $show_pii ): bool {
		return self::is_secret_field( $field ) || ( ! $show_pii && self::is_pii_field( $field ) );
	}

	/**
	 * 改動會不會丟資料（給 ys_risk_when）：原本有值被清空；repeater 項目變少，或某一項的子欄位被清空。
	 *
	 * @param array<string, mixed> $field  欄位。
	 * @param mixed                $before 原本的值。
	 * @param mixed                $after  寫入後的值。
	 * @param int                  $depth  repeater 層數。
	 */
	public static function loses_data( array $field, $before, $after, int $depth = 0 ): bool {
		if ( YSJetFields::is_empty( $before ) || YSJetFields::same( $before, $after ) ) {
			return false;
		}
		if ( YSJetFields::is_empty( $after ) ) {
			return true;
		}
		if ( 'repeater' !== (string) ( $field['type'] ?? '' ) || ! is_array( $before ) || ! is_array( $after ) || $depth >= YSJetFields::MAX_DEPTH + 2 ) {
			return false;
		}
		$old = array_values( $before );
		$new = array_values( $after );
		if ( count( $new ) < count( $old ) ) {
			return true;
		}
		$children = YSJetFields::children( $field );
		foreach ( $old as $i => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$next = is_array( $new[ $i ] ?? null ) ? $new[ $i ] : [];
			foreach ( $item as $sub => $sub_value ) {
				$child = $children[ (string) $sub ] ?? [ 'type' => 'text' ];
				if ( self::loses_data( $child, $sub_value, $next[ $sub ] ?? null, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * 網站允許讀的欄位（filter ys_mcp_jetengine_readable_fields 只能拿掉，不能加）。
	 *
	 * @param string             $kind  cct 或 options。
	 * @param string             $slug  CCT 或選項頁代稱。
	 * @param array<int, string> $names 全部資料欄位名。
	 * @return array<int, string>
	 */
	public static function readable_names( string $kind, string $slug, array $names ): array {
		/**
		 * 限制 AI 能讀的 JetEngine 欄位（讀不到的欄位也不給寫）。
		 *
		 * @param string[] $names 欄位名（預設全部）。
		 * @param string   $kind  cct（內容類型）或 options（選項頁）。
		 * @param string   $slug  代稱。
		 */
		$allowed = apply_filters( 'ys_mcp_jetengine_readable_fields', $names, $kind, $slug );
		if ( ! is_array( $allowed ) ) {
			return $names;
		}
		$allowed = array_map( 'strval', array_filter( $allowed, 'is_scalar' ) );
		return array_values( array_intersect( $names, $allowed ) );
	}

	/**
	 * 名稱轉成 snake（駝峰、-、空白、. 都當分隔）。
	 *
	 * @param string $name 名稱。
	 */
	private static function snake( string $name ): string {
		$name = (string) preg_replace( [ '/([A-Z]+)([A-Z][a-z])/', '/([a-z0-9])([A-Z])/' ], '$1_$2', trim( $name ) );
		return trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $name ) ), '_' );
	}

	/**
	 * 訊息裡的名稱（截短）。
	 *
	 * @param string $name 名稱。
	 */
	private static function cut_name( string $name ): string {
		return YSJetFields::cut( $name, 80 );
	}
}
