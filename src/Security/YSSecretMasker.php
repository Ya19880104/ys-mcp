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
		// 1.5.0：光看名稱認不出來的鑰匙：復原模式與未公開商店的連結、網站搬家與遠端管理的連線金鑰、外掛自己的加密鑰匙、授權碼。
		'recovery_keys',
		'woocommerce_share_key',
		'updraft_*_localkeys',
		'updraft_encryptionphrase',
		'updraft_azure',
		'updraft_backblaze',
		'updraft_pcloud',
		'updraft_sftp',
		'updraft_webdav',
		'mainwp_child_auth',
		'mainwp_child_nossl_key',
		'mainwp_child_uniqueid',
		'wpmdb_settings',
		'ai1wm*_plugin_key',
		'acp_subscription*_key',
		'elementor_connect_site_key',
		'wp_mail_smtp_mail_key',
		'fm_key',
		'frm_form_state_key',
		'rg_gforms_key',
		'revslider_code',
		'woofunnels_plugins_info',
		'pm*_plugin_options', // WP All Import、WP All Export 與它們的附加外掛：內部鑰匙的欄位名只叫 key。
		'wpcf7', // Contact Form 7：驗證碼服務的私鑰是用公開金鑰當鍵名存的。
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

	/**
	 * 整個詞才算秘密的名稱（1.5.0；小寫、`-` 當 `_`，前後要是底線或頭尾）。用片段比對會誤傷 whatsapp_keyword、design_key 這類一般名稱。
	 * 電子發票的 APP KEY 與驗證碼、金流的 Sign／Client Key 與檢查碼、銀行的押碼、物流的 API 密碼、AI 與翻譯服務的金鑰、更新憑證、外掛的啟用碼與購買碼、
	 * 加密用的鑰匙，以及加密後存的值。
	 * 網站所有權驗證碼（site_verification_code）本來就印在網頁上，不算。新增設定頁或附加元件時，tests/selftest-150.php 會逐欄核對。
	 */
	private const SECRET_WORDS = '/(?:^|_)(?:(?:app|sign|client|verify|consumer|translate|privacy|ai|secure|priv|lic|activation|cron|cron_job|cloudflare|enc|encrypt|crypt|cipher|mac|aes)_?key|aes_?iv|sk_b64|(?:openai|claude|gemini|deepseek)api|(?:api|check|purchase)_?code|(?:s?ftp|smtp|ssh|db|mail|imap|pop3?|proxy)_?pass|pswd|access_certificate|certificate_enc|github_pat)(?:_|$)|(?:^|(?<!site)_)verification_?code(?:_|$)|_sealed$/';

	/**
	 * 名稱裡有 token、credential，確定是一般設定的欄位（完全相同才算，1.5.0）：YS CART 限流的次數與秒數、黑貓與郵局用哪一組商店設定。
	 * YS CART 的後台表單（YSCartFormOps）用同一份：設定頁說可以改的，讀到的就不能是遮蔽字樣。
	 */
	public const PLAIN_NAMES = [ 'ys_ec_rl_max[token_auth]', 'ys_ec_rl_window[token_auth]', 'ys_ec_ecpay_home_credential_family' ];

	/**
	 * 一看格式就知道是金鑰的值（1.5.0；整個值都符合才算，文章裡提到的不算）。名稱清單補不完，外掛把金鑰存在看不出來的鍵裡時靠這個遮：
	 * OpenAI／Anthropic／DeepSeek／Groq／xAI／Hugging Face、Stripe、GitHub／GitLab、Slack、Google（含 Gemini）、SendGrid、Brevo、Meta 的金鑰，
	 * JWT 與 PEM 私鑰，帶著帳號密碼的網址。
	 * 開頭一樣的商品網址代稱（sk-ii-…、xoxo-…）不能算進來：那種是小寫的字用 - 隔開。
	 */
	private const SECRET_VALUE = '/^(?:sk-(?:(?=[A-Za-z]*\d)[A-Za-z0-9]{28,}|(?:proj|svcacct|admin|ant-[a-z]+\d\d)-(?=[\w-]*\d)(?=[\w-]*[A-Z])[\w-]{20,}|or-v\d-[a-f0-9]{32,})|[sr]k_(?:live|test)_\w{16,}|whsec_[\w+\/=]{16,}|gsk_[A-Za-z0-9]{40,}|xai-[A-Za-z0-9]{40,}|hf_[A-Za-z0-9]{30,}|gh[oprsu]_\w{30,}|github_pat_\w{30,}|glpat-(?=[\w-]*\d)[\w-]{20,}(?:\.[\w.]+)?|ya29\.[\w.-]{20,}|xox[abcdeprs]-(?=[\w-]*\d)[\w-]{20,}|GOCSPX-[\w-]{20,}|AIza[\w-]{30,}|SG\.[\w-]{16,}\.[\w-]{16,}|x(?:keysib|smtpsib)-[\w-]{20,}|EAA\w{80,}|eyJ[\w-]{10,}\.[\w-]{10,}\.[\w-]*|-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*|[a-z][a-z\d+.-]*:\/\/[^\s\/?#:@]*:[^\s\/?#@]+@\S+)$/Ds';

	/** 存起來的資料（選項、自訂欄位）裡，名稱只叫 key 的長亂碼（1.5.0）：24 字以上、英文數字都有。用 - 或 _ 隔開的是代號，不算。 */
	private const STORED_KEY = '/^(?=\D*\d)(?=[^A-Za-z]*[A-Za-z])[A-Za-z\d+\/=]{24,}$/D';

	/** 授權資料裡長得像授權碼的字（1.5.0）：19 字以上、英文數字都有、中間沒有空白，而且不是 LICENCE_PLAIN。 */
	private const LICENCE_CODE = '/^(?=\D*\d)(?=[^A-Za-z]*[A-Za-z])[\w+\/=.:-]{19,}$/D';

	/**
	 * 授權資料裡常見的一般字，長得像授權碼也不算（1.5.0）：日期、網址、網域、檔名，
	 * 以及整串由單字和少少幾個數字組成的代號（annual_plan_5_sites_2026、GPL-2.0-or-later；至少一個五個字母以上的小寫單字，大寫的授權碼不會中）。
	 */
	private const LICENCE_PLAIN = '/^(?:\d{4}[-\/.]\d\d[-\/.]\d\d|\d{8}T\d{4}|https?:|(?:\/\/)?(?:[a-z\d-]+\.)+[a-z]{2,12}(?::\d+)?(?:\/|$)|.*\.(?:jpe?g|png|gif|webp|avif|svg|pdf|docx?|xlsx?|csv|txt|zip|php|html?)$|(?!(?:\D*+\d){9})(?=.*(?<![a-z\d])(?-i:[A-Za-z][a-z]{4,})(?![a-z\d]))(?:(?:[a-z]++|\d++|v\d++)(?![a-z\d])|[-_.:\/])++$)/iD';

	/** 描述秘密「設定」而不是秘密本身的名稱（vibe-ai 同一套規則）。 */
	private const SETTING_NAME = '/^(max|min)_|_(endpoint|page|page_id|slug|url|uri|label|text|title|type|mode|method|field|length|len|strength|policy|ttl|expires|expiry|expiration|lifetime|timeout|interval|count|limit|id|enabled|required|min|max|at|time|issued|reset|rule|rules|placeholder|message|hint)$/';

	/** 最深走幾層。 */
	private const MAX_DEPTH = 32;

	/** 一次最多走幾個節點；超過的一律遮蔽。 */
	private const MAX_NODES = 20000;

	/** @var bool 這次遮的是存起來的資料（mask() 有給名稱），不是工具的輸入或結果。 */
	private static bool $stored = false;

	/** @var string SECRET_OPTIONS 合成的一條正規式（用到才組）。 */
	private static string $options = '';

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
		$name = trim( $name );
		if ( in_array( $name, self::PLAIN_NAMES, true ) ) {
			return false;
		}
		if ( self::name_is_secret( $name ) ) {
			return true;
		}
		// 駝峰寫法（amegoAppKey、linePaySignKey）拆成底線再看一次；只會多遮，不會少遮。
		$snake = (string) preg_replace( '/(?<=[a-z0-9])(?=[A-Z])/', '_', $name );
		return $snake !== $name && self::name_is_secret( $snake );
	}

	/**
	 * 一個名稱照原樣判斷。
	 *
	 * @param string $name 名稱。
	 */
	private static function name_is_secret( string $name ): bool {
		$name = str_replace( '-', '_', strtolower( $name ) );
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
		// 要跟金鑰成對使用的帳號（api_id）；放在前面，因為 _id 結尾的名稱下面會當成一般設定。
		if ( 'api_id' === $name ) {
			return true;
		}
		if ( preg_match( self::SETTING_NAME, $name ) ) {
			return false;
		}
		if ( preg_match( self::SECRET_WORDS, $name ) ) {
			return true;
		}
		// 後台表單的欄位名（x[line][app_key]）：方括號當底線再看一次。
		if ( false !== strpos( $name, '[' ) ) {
			$flat = rtrim( strtr( $name, '[]', '__' ), '_' );
			if ( preg_match( self::SECRET_WORDS, $flat ) && ! preg_match( self::SETTING_NAME, $flat ) ) {
				return true;
			}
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
		if ( '' === self::$options ) {
			self::$options = '/^(?:' . implode( '|', array_map( static fn( string $one ): string => str_replace( '\*', '.*', preg_quote( $one, '/' ) ), self::SECRET_OPTIONS ) ) . ')$/Ds';
		}
		return 1 === preg_match( self::$options, str_replace( '-', '_', strtolower( trim( $option ) ) ) );
	}

	/**
	 * 是不是授權資料（1.5.0）：外掛的授權碼常放在 key、license 這種看不出來的鍵裡，或自己就是陣列的鍵。
	 * 狀態、到期日照樣看得到，只遮裡面長得像授權碼的字。
	 *
	 * @param string $name option 名稱或值裡的鍵。
	 */
	public static function is_licence_name( string $name ): bool {
		return 1 === preg_match( '/licen[cs]e/i', $name );
	}

	/**
	 * 只看值要不要遮（1.5.0）：格式一看就是金鑰；在授權資料裡，長得像授權碼的也算。
	 *
	 * @param string $value   值（或陣列的鍵：有的外掛拿金鑰、授權碼當鍵）。前後的空白與換行不算。
	 * @param bool   $licence 是不是在授權資料裡。
	 */
	public static function is_secret_value( string $value, bool $licence = false ): bool {
		$value = trim( $value );
		if ( 1 === preg_match( self::SECRET_VALUE, $value ) ) {
			return true;
		}
		// 一般字只看 300 字以內的：更長的是簽章、整包資料，照授權碼遮。
		return $licence && 1 === preg_match( self::LICENCE_CODE, $value ) && ( strlen( $value ) > 300 || 1 !== preg_match( self::LICENCE_PLAIN, $value ) );
	}

	/**
	 * 存起來的資料裡，這一格是不是名稱只叫 key 的鑰匙（1.5.0）。有的外掛把備份空間、匯入服務的鑰匙存在 key；
	 * 工具的結果不看這條：購物車項目、欄位定義的代號也叫 key。
	 *
	 * @param int|string $name  鍵。
	 * @param mixed      $value 值。
	 */
	public static function is_stored_key( $name, $value ): bool {
		return is_string( $name ) && 'key' === strtolower( $name ) && is_string( $value ) && 1 === preg_match( self::STORED_KEY, trim( $value ) );
	}

	/**
	 * 依名稱遮蔽一個值（option 讀取用）。
	 *
	 * @param string $name  option（或 meta）名稱。
	 * @param mixed  $value 存的值。
	 * @return mixed 沒東西要遮時原樣回傳。
	 */
	public static function mask( string $name, $value ) {
		self::$nodes  = 0;
		self::$cut    = false;
		self::$stored = '' !== $name;
		if ( self::is_secret_option( $name ) ) {
			return self::mask_string( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) );
		}
		return self::walk( $value, self::is_secret_name( $name ), 0, self::is_licence_name( $name ) );
	}

	/**
	 * 沒有名稱時（工具輸入、工具結果）：只依值裡面的鍵名遮蔽。
	 *
	 * @param mixed $value 值。
	 * @return mixed
	 */
	public static function mask_value( $value ) {
		self::$nodes  = 0;
		self::$cut    = false;
		self::$stored = false;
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
			'/(?<![\w-])([\w-]*?(?:pass(?:word|wd|phrase)?|pwd|secret|token|api[_-]?key|apikey|auth[_-]?key|access[_-]?key|private[_-]?key|merchant[_-]?key|partner[_-]?key|(?<![a-z])(?:app|sign|client|verify|consumer|secure|priv|lic|licen[cs]e|activation)[_-]?key|(?<![a-z])(?:openai|claude|gemini|deepseek)api|(?<![a-z])(?:api|check|verification|purchase)[_-]?code|hash[_-]?(?:key|iv)|authorization|cookie|signature|salt|nonce|card[_-]?(?:no|num(?:ber)?)|cvv|cvc)(?-i:(?![a-z]))[\w-]*)(["\']?\s*(?:=>|=|:)\s*["\']?)([^"\'\s,;&}\]]+)/i',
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
	 * 「名稱／值」成對的陣列：哪一格是哪些名稱的值。值本身的鍵叫 value、changes，光看鍵名看不出是秘密。
	 * - {name|option|option_name|key|meta_key|id: 名稱, value: …}：option-update 的輸入、核准單預覽、稽核摘要；
	 * - {path: [名稱, …], value: …}：module-option-patch 的一筆修改，路徑的每一段都是名稱（授權碼自己也可能是其中一段）；
	 * - {option: 名稱, changes: […]}：module-option-patch 的整份輸入。
	 *
	 * @param array<mixed> $value 陣列。
	 * @return array<string, string[]> 哪一格 => 名稱。
	 */
	private static function pair_names( array $value ): array {
		$out  = [];
		$path = is_array( $value['path'] ?? null ) ? array_values( array_filter( $value['path'], 'is_string' ) ) : [];
		if ( [] !== $path ) {
			$out['path'] = $path;
		}
		if ( array_key_exists( 'value', $value ) ) {
			$out['value'] = array_merge( $path, array_values( array_filter( array_intersect_key( $value, array_flip( [ 'name', 'option', 'option_name', 'key', 'meta_key', 'id' ] ) ), 'is_string' ) ) );
		}
		if ( is_string( $value['option'] ?? null ) && is_array( $value['changes'] ?? null ) ) {
			$out['changes'] = [ $value['option'] ];
		}
		return $out;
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
	 * @param mixed $value   值。
	 * @param bool  $secret  上層名稱已判定是秘密。
	 * @param int   $depth   深度。
	 * @param bool  $licence 在授權資料裡（is_licence_name）。
	 * @return mixed
	 */
	private static function walk( $value, bool $secret, int $depth, bool $licence = false ) {
		++self::$nodes;
		if ( self::$nodes > self::MAX_NODES || $depth > self::MAX_DEPTH ) {
			// 走不完：沒辦法逐欄確認，整段遮蔽。
			self::$cut = true;
			return self::mask_string( is_scalar( $value ) ? (string) $value : '' );
		}

		if ( is_array( $value ) ) {
			$out   = [];
			$pairs = self::pair_names( $value );
			foreach ( $value as $key => $item ) {
				$name  = $key;
				$text  = is_string( $key );
				$names = $pairs[ $key ] ?? [];
				$hush  = [] !== $names && ! $secret && 'path' !== $key && [] !== array_filter( $names, static fn( string $one ): bool => self::is_secret_option( $one ) || self::is_secret_name( $one ) );
				if ( $text && strlen( $key ) > 18 && self::is_secret_value( $key, $licence ) ) {
					$name = self::mask_string( $key ); // 金鑰、授權碼自己就是鍵。
					$name = isset( $out[ $name ] ) ? $name . ' ' . count( $out ) : $name;
				}
				if ( $hush && 'value' === $key && ( is_array( $item ) || is_object( $item ) ) ) {
					// {name: 秘密的 option, value: …}：整個 value 都是秘密，陣列也整段遮；開關與沒有值照下面的規則看得到。
					$out[ $name ] = self::mask_string( (string) wp_json_encode( $item ) );
					continue;
				}
				$hide = $secret || $hush || ( $text && self::is_secret_name( $key ) ) || ( self::$stored && self::is_stored_key( $key, $item ) );
				if ( 'value' === $key && isset( $pairs['path'] ) && self::is_stored_key( end( $pairs['path'] ), $item ) ) {
					$hide = true; // {path: [..., key], value: 長亂碼}：改的是存起來的資料裡的 key。
				}
				$paid         = $licence || ( $text && self::is_licence_name( $key ) ) || ( [] !== $names && [] !== array_filter( $names, [ self::class, 'is_licence_name' ] ) );
				$out[ $name ] = self::walk( $item, $hide, $depth + 1, $paid );
			}
			return $out;
		}

		if ( is_object( $value ) ) {
			$vars   = $value instanceof \__PHP_Incomplete_Class ? (array) $value : get_object_vars( $value );
			$walked = self::walk( $vars, $secret, $depth + 1, $licence );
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
		if ( self::is_secret_value( $value, $licence ) ) {
			return self::mask_string( $value );
		}

		[ $kind, $decoded ] = self::decode_embedded( $value );
		if ( 'broken' === $kind ) {
			// 看起來是序列化字串但解不開：沒辦法逐欄檢查，整段不顯示。
			return self::mask_string( $value );
		}
		if ( 'json' === $kind || 'serialized' === $kind ) {
			$walked = self::walk( $decoded, false, $depth + 1, $licence );
			return $walked === $decoded ? $value : (string) wp_json_encode( $walked, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		return $value;
	}
}
