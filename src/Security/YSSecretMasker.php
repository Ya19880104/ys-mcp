<?php
/**
 * 秘密遮蔽
 *
 * 讀 option／meta、寫稽核摘要、核准單預覽、回傳工具結果時，鍵名看起來是密碼、金鑰、token 的值一律換成遮蔽字串。
 * 參考 vibe-ai 的做法（GPL）：鍵名（option 名稱或值裡面的鍵）含 SECRET_NAME_PARTS 任一段就遮蔽；
 * 描述秘密「設定」的名稱（token_ttl、password_reset_page、max_tokens…）不遮蔽；
 * 陣列、物件、JSON 字串、PHP 序列化字串都往下走；走太深或節點太多時剩下的一律遮蔽（fail closed）。
 *
 * 遮蔽字串只寫長度、不留任何原文字元；遮蔽字串不准被寫回（holds_mask() 給寫入工具檢查）。
 *
 * @package YangSheep\MCP\Security
 */

namespace YangSheep\MCP\Security;

defined( 'ABSPATH' ) || exit;

final class YSSecretMasker {

	/** 遮蔽字串的開頭；寫入時含有這段就拒絕。 */
	public const MARK = '[ys-mcp-masked';

	/** 整個值都是秘密的 option（不管值長怎樣都遮）。結尾 * 表示前綴。 */
	public const SECRET_OPTIONS = [
		'auth_key',
		'secure_auth_key',
		'logged_in_key',
		'nonce_key',
		'auth_salt',
		'secure_auth_salt',
		'logged_in_salt',
		'nonce_salt',
		'secret_key',
		'wordpress_api_key',
		'mailserver_pass',
		'connectors_*',
	];

	/**
	 * 名稱裡出現就視為秘密的片段（小寫、`-` 當 `_`）。不含單獨的 key：cache_key、meta_key 不是秘密。
	 * 台灣金流常見的 HashKey／HashIV、merchant／partner key 也算。
	 */
	public const SECRET_NAME_PARTS = [
		'password',
		'passwd',
		'secret',
		'token',
		'api_key',
		'apikey',
		'private_key',
		'privatekey',
		'access_key',
		'accesskey',
		'api_signature',
		'license_key',
		'licence_key',
		'licensekey',
		'licencekey',
		'hash_key',
		'hashkey',
		'hash_iv',
		'hashiv',
		'merchant_key',
		'partner_key',
		'credential',
		'passphrase',
		'encryption_key',
		'signing_key',
		'hmac',
		'auth_key',
		'nonce_key',
		'logged_in_key',
	];

	/** 描述秘密「設定」而不是秘密本身的名稱（vibe-ai 同一套規則）。 */
	private const SETTING_NAME = '/^(max|min)_|_(endpoint|page|page_id|slug|url|uri|label|text|title|type|mode|method|field|length|len|strength|policy|ttl|expires|expiry|expiration|lifetime|timeout|interval|count|limit|id|enabled|required|min|max|at|time|issued|reset|rule|rules|placeholder|message|hint)$/';

	/** 最深走幾層。 */
	private const MAX_DEPTH = 32;

	/** 一次最多走幾個節點；超過的一律遮蔽。 */
	private const MAX_NODES = 20000;

	/** @var int 本次遮蔽已走的節點數。 */
	private static int $nodes = 0;

	/** @var bool 本次遮蔽是否走不完（太深或節點太多，剩下的整段遮蔽）。核准單預覽用來標示「不完整」。 */
	private static bool $cut = false;

	/**
	 * 這個名稱（option 名或值裡的鍵）是否代表秘密。
	 *
	 * @param string $name 名稱。
	 */
	public static function is_secret_name( string $name ): bool {
		$name = str_replace( '-', '_', strtolower( trim( $name ) ) );
		if ( '' === $name ) {
			return false;
		}
		if ( 'pass' === $name || '_pass' === substr( $name, -5 ) || 'pwd' === $name || '_pwd' === substr( $name, -4 ) ) {
			return true;
		}
		// WordPress 的 salt（auth_salt、nonce_salt…）與各外掛的 *_salt。salt_rounds 這類設定值不算。
		if ( 'salt' === $name || '_salt' === substr( $name, -5 ) ) {
			return true;
		}
		if ( preg_match( self::SETTING_NAME, $name ) ) {
			return false;
		}
		foreach ( self::SECRET_NAME_PARTS as $part ) {
			if ( false !== strpos( $name, $part ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 整個值都是秘密的 option。
	 *
	 * @param string $option option 名稱。
	 */
	public static function is_secret_option( string $option ): bool {
		$option = strtolower( trim( $option ) );
		foreach ( self::SECRET_OPTIONS as $pattern ) {
			if ( '*' === substr( $pattern, -1 ) ) {
				if ( 0 === strpos( $option, substr( $pattern, 0, -1 ) ) ) {
					return true;
				}
			} elseif ( $option === $pattern ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 依名稱遮蔽一個值（option 讀取用）。
	 *
	 * @param string $name  option（或 meta）名稱。
	 * @param mixed  $value 存的值。
	 * @return mixed 沒東西要遮時原樣回傳。
	 */
	public static function mask( string $name, $value ) {
		self::$nodes = 0;
		self::$cut   = false;
		if ( self::is_secret_option( $name ) ) {
			return self::mask_string( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) );
		}
		return self::walk( $value, self::is_secret_name( $name ), 0 );
	}

	/**
	 * 沒有名稱時（工具輸入、工具結果）：只依值裡面的鍵名遮蔽。
	 *
	 * @param mixed $value 值。
	 * @return mixed
	 */
	public static function mask_value( $value ) {
		self::$nodes = 0;
		self::$cut   = false;
		return self::walk( $value, false, 0 );
	}

	/**
	 * 上一次 mask()／mask_value() 是否走不完（有部分內容因為太深或太多而整段遮蔽，不是因為它是秘密）。
	 */
	public static function last_walk_incomplete(): bool {
		return self::$cut;
	}

	/**
	 * 字串裡包著的結構化資料：JSON（物件或陣列，開頭是 { 或 [）或 PHP 序列化值。
	 * 遮蔽（walk）、寫回檢查（holds_mask）、option 寫入的秘密欄位比對都用這一套，
	 * JSON 的跳脫寫法（例如把 [ 寫成 u005b 跳脫序列）在這裡解開，不能拿來繞過檢查。
	 *
	 * @param string $value 字串。
	 * @return array{0: string, 1: mixed} [種類, 解出來的值]；種類：json、serialized、broken（看起來是序列化但解不開）、空字串（都不是）。
	 */
	public static function decode_embedded( string $value ): array {
		$text = trim( $value );
		if ( '' === $text ) {
			return [ '', null ];
		}
		if ( '{' === $text[0] || '[' === $text[0] ) {
			$decoded = json_decode( $text, true, 512 );
			return is_array( $decoded ) ? [ 'json', $decoded ] : [ '', null ];
		}
		if ( is_serialized( $text ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- 不建立任何類別；壞掉的字串回 broken。
			$decoded = @unserialize( $text, [ 'allowed_classes' => false ] );
			if ( false === $decoded && 'b:0;' !== $text ) {
				return [ 'broken', null ];
			}
			return [ 'serialized', $decoded ];
		}
		return [ '', null ];
	}

	/**
	 * 遮蔽字串：只寫長度。
	 *
	 * @param string $value 原值。
	 */
	public static function mask_string( string $value ): string {
		return sprintf( '%s: %d chars]', self::MARK, strlen( $value ) );
	}

	/** 自由文字（記錄行、外掛文件）裡的遮蔽標記。 */
	public const TEXT_MASK = '[遮蔽]';

	/**
	 * 遮蔽自由文字裡的秘密（debug.log 的行、外掛的 .md／.txt 文件）：
	 * Authorization／Bearer、JWT、PEM 私鑰區塊、秘密欄位的 key=value／"key":"value"／key => value、
	 * 32 字以上的十六進位、40 字以上含數字的 base64 樣式字串、卡號樣式數字。email 與路徑不在這裡處理。
	 *
	 * @param string $text 文字。
	 */
	public static function mask_text( string $text ): string {
		$mask = self::TEXT_MASK;
		// PEM 私鑰：整塊換掉（BEGIN … END 之間可能跨行）。
		$text = (string) preg_replace( '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?(?:-----END [A-Z0-9 ]*PRIVATE KEY-----|$)/s', $mask, $text );
		// Authorization／Bearer、JWT。
		$text = (string) preg_replace( '/\b(Bearer|Basic|Token)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 ' . $mask, $text );
		$text = (string) preg_replace( '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]*/', $mask, $text );
		// 秘密欄位：key=value、"key":"value"、key => value（名稱前後可有其他字，例：db_password、accessToken；passed 這種一般字不算）。
		$text = (string) preg_replace(
			'/(?<![\w-])([\w-]*?(?:pass(?:word|wd|phrase)?|pwd|secret|token|api[_-]?key|apikey|auth[_-]?key|access[_-]?key|private[_-]?key|merchant[_-]?key|partner[_-]?key|hash[_-]?(?:key|iv)|authorization|cookie|signature|salt|nonce|card[_-]?(?:no|num(?:ber)?)|cvv|cvc)(?-i:(?![a-z]))[\w-]*)(["\']?\s*(?:=>|=|:)\s*["\']?)([^"\'\s,;&}\]]+)/i',
			'$1$2' . $mask,
			$text
		);
		// 長的十六進位（32 字以上）與 base64 樣式（40 字以上、含數字，不含 / 以免吃掉檔案路徑）字串：多半是金鑰或權杖。
		$text = (string) preg_replace( '/\b[a-f0-9]{32,}\b/i', $mask, $text );
		$text = (string) preg_replace( '/(?<![\w.+-])(?=[A-Za-z_+-]*\d)[A-Za-z0-9+_-]{40,}={0,2}/', $mask, $text );
		// 卡號樣式：13～19 位數字（可有空白或 -）。
		return (string) preg_replace( '/\b(?:\d[ -]?){12,18}\d\b/', $mask, $text );
	}

	/**
	 * 是不是遮蔽字串。
	 *
	 * @param string $value 字串。
	 */
	public static function is_mask( string $value ): bool {
		return false !== strpos( $value, self::MARK );
	}

	/**
	 * 整個字串剛好是一個遮蔽字串（已遮過，不再遮一次）。
	 *
	 * @param string $value 字串。
	 */
	private static function is_exact_mask( string $value ): bool {
		return 1 === preg_match( '/^\[ys-mcp-masked: \d+ chars\]$/', $value );
	}

	/**
	 * 「名稱／值」成對的陣列（{name|option|option_name|key|meta_key: 秘密名稱, value: …}）。
	 * option-update 的輸入、核准單預覽、稽核摘要都長這樣：值本身的鍵叫 value，光看鍵名看不出是秘密。
	 *
	 * @param array<mixed> $value 陣列。
	 */
	private static function pair_is_secret( array $value ): bool {
		if ( ! array_key_exists( 'value', $value ) ) {
			return false;
		}
		foreach ( [ 'name', 'option', 'option_name', 'key', 'meta_key' ] as $field ) {
			if ( isset( $value[ $field ] ) && is_string( $value[ $field ] ) && ( self::is_secret_option( $value[ $field ] ) || self::is_secret_name( $value[ $field ] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 值裡面（任何深度）有沒有遮蔽字串。寫入工具拿來拒絕把遮蔽值寫回去。
	 *
	 * @param mixed $value 值。
	 * @param int   $depth 目前深度。
	 */
	public static function holds_mask( $value, int $depth = 0 ): bool {
		if ( $depth > 64 ) {
			return true; // 太深無法確認，當作有（寫入會被拒絕）。
		}
		if ( is_string( $value ) ) {
			if ( self::is_mask( $value ) ) {
				return true;
			}
			// 字串裡的 JSON／序列化值也要解開看（跳脫寫法藏得住遮蔽字串）。
			[ $kind, $decoded ] = self::decode_embedded( $value );
			return ( 'json' === $kind || 'serialized' === $kind ) && self::holds_mask( $decoded, $depth + 1 );
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( (array) $value as $key => $item ) {
				if ( ( is_string( $key ) && self::is_mask( $key ) ) || self::holds_mask( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * 往下走並遮蔽。
	 *
	 * @param mixed $value  值。
	 * @param bool  $secret 上層名稱已判定是秘密。
	 * @param int   $depth  深度。
	 * @return mixed
	 */
	private static function walk( $value, bool $secret, int $depth ) {
		++self::$nodes;
		if ( self::$nodes > self::MAX_NODES || $depth > self::MAX_DEPTH ) {
			// 走不完：沒辦法逐欄確認，整段遮蔽。
			self::$cut = true;
			return self::mask_string( is_scalar( $value ) ? (string) $value : '' );
		}

		if ( is_array( $value ) ) {
			$out         = $value;
			$pair_secret = ! $secret && self::pair_is_secret( $value );
			foreach ( $value as $key => $item ) {
				$child_secret = $secret || ( is_string( $key ) && self::is_secret_name( $key ) );
				if ( $pair_secret && 'value' === $key ) {
					// {name: 秘密的 option, value: …}：整個 value 都是秘密（陣列也整段遮）。
					$out[ $key ] = is_string( $item ) && self::is_exact_mask( $item ) ? $item : self::mask_string( is_scalar( $item ) ? (string) $item : (string) wp_json_encode( $item ) );
					continue;
				}
				$out[ $key ] = self::walk( $item, $child_secret, $depth + 1 );
			}
			return $out;
		}

		if ( is_object( $value ) ) {
			$vars   = $value instanceof \__PHP_Incomplete_Class ? (array) $value : get_object_vars( $value );
			$walked = self::walk( $vars, $secret, $depth + 1 );
			if ( ! is_array( $walked ) ) {
				return $walked;
			}
			unset( $walked['__PHP_Incomplete_Class_Name'] );
			// stdClass 維持物件：JSON 的 {} 不能變成 []（區塊屬性、REST 回應的空物件）。
			return $value instanceof \stdClass ? (object) $walked : $walked;
		}

		if ( ! is_string( $value ) ) {
			// 秘密名稱下的數字（數字 PIN、金鑰）也遮；布林、null、0、1 是開關。
			if ( $secret && ( is_int( $value ) || is_float( $value ) ) && 0 !== $value && 1 !== $value ) {
				return self::mask_string( (string) $value );
			}
			return $value;
		}

		if ( $secret ) {
			if ( self::is_exact_mask( $value ) || in_array( strtolower( trim( $value ) ), [ '', 'yes', 'no', 'on', 'off', 'true', 'false', '0', '1' ], true ) ) {
				return $value;
			}
			return self::mask_string( $value );
		}

		[ $kind, $decoded ] = self::decode_embedded( $value );
		if ( 'broken' === $kind ) {
			// 看起來是序列化字串但解不開：沒辦法逐欄檢查，整段不顯示。
			return self::mask_string( $value );
		}
		if ( 'json' === $kind || 'serialized' === $kind ) {
			$walked = self::walk( $decoded, false, $depth + 1 );
			return $walked === $decoded ? $value : (string) wp_json_encode( $walked, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		return $value;
	}
}
