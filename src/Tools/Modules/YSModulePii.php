<?php
/**
 * 自建模組資料表：個資與秘密欄位的判斷與遮蔽（純函式，方便測試）
 *
 * - 秘密欄位（名稱像密碼、權杖、金鑰，沿用 YSSecretMasker::is_secret_name）：永遠遮蔽，不能篩選、不能排序。
 * - 個資欄位（email、電話、地址、身分證、生日、血型、付款人姓名…，含常見中文欄名）：預設遮蔽，
 *   module-table-query 帶 show_pii=true（綁定帳號要 manage_options）才顯示；用它篩選或排序也要 show_pii（否則能用篩選反推內容）。
 * - 「個資表」（有任何個資欄位的表）：裡面單純叫 name 的欄位也當個資；JSON／序列化的格子整格遮蔽（fail closed，
 *   報名表單這類欄位常把身分證、生日塞在 JSON 裡，鍵名也可能是中文或 key／value 配對，逐鍵判斷擋不乾淨）。
 * - 不是個資表的 JSON／序列化格子：逐鍵走，鍵名是個資或秘密的值遮蔽，其他照原樣。
 * - 鍵值表：鍵欄位由欄名與表結構決定（kv_key_columns），鍵是秘密名稱的那一列，值欄位與其他文字欄位遮蔽（不看值長得像不像名稱）。
 *   鍵欄位只抓了前 65 字（查詢沒選它）而且開頭有空白時，名稱結尾可能被截掉，保守當成秘密名稱（last030）。
 *
 * 欄名判斷擋不到取名很怪的個資；設計稿 §8 已註明。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSModulePii {

	/** 欄名分段（以 _ 切開後）完全等於這些就是個資。 */
	private const PII_SEGMENTS = [
		'email', 'mail', 'e_mail', 'phone', 'mobile', 'tel', 'telephone', 'cell', 'cellphone', 'fax',
		'address', 'addr', 'street', 'zipcode', 'postcode', 'postal',
		'birthday', 'birthdate', 'dob', 'birth',
		'blood', 'passport', 'ssn', 'nric', 'idno', 'idcard',
		'recipient', 'emergency', 'guardian', 'line_id', 'lineid',
		'ip', 'ipaddr',
	];

	/** 欄名（去掉 _ 之後）含這些片段就是個資。 */
	private const PII_PARTS = [
		'email', 'phone', 'mobile', 'address', 'birthday', 'birthdate', 'passport', 'national_id', 'nationalid',
		'id_number', 'idnumber', 'id_no', 'identity', 'id_card', 'idcard', 'blood', 'emergency', 'guardian',
		'ip_address', 'ipaddress', 'user_ip', 'remote_ip',
	];

	/** 人名類：這些前綴加 name（first_name、payer_name…）。 */
	private const PERSON_PREFIXES = [
		'first', 'last', 'full', 'real', 'legal', 'given', 'family', 'middle', 'nick',
		'payer', 'buyer', 'customer', 'attendee', 'member', 'guest', 'contact', 'recipient', 'receiver',
		'billing', 'shipping', 'sender', 'emergency', 'guardian', 'parent', 'student', 'patient', 'applicant', 'user',
	];

	/** 中文欄名片段（欄位註解也用這份）。 */
	private const PII_ZH = [ '身分證', '身份證', '證號', '護照', '生日', '出生', '血型', '電話', '手機', '地址', '住址', '信箱', '郵件', '緊急聯絡', '姓名', '聯絡人', '統一編號', '統編', '載具', '卡號' ];

	/**
	 * 一律是個資的名稱樣式（fix3；以 _ 分段比對，不吃 tax_ids、company_id 這類一般欄位）：
	 * 會員卡號 mc_id、統編 ubn／buyer_ubn、稅籍 tax_id、VAT 號碼、發票載具 carrier_id／carrier_num、統一編號、卡號。
	 */
	private const PII_PATTERNS = [
		'/(^|_)mc_?id($|_)/',
		'/(^|_)ubn($|_)/',
		'/(^|_)tax_?(id|no|num|number)($|_)/',
		'/(^|_)vat_?(id|no|num|number)($|_)/',
		'/(^|_)carrier_?(id|no|num|number)($|_)/',
		'/(^|_)(business|uniform)_?(no|num|number)($|_)/',
		'/(^|_)card_?(no|num|number)($|_)/',
	];

	/** 欄位註解寫這些就是秘密欄位（中文）。 */
	private const SECRET_ZH = [ '密碼', '金鑰', '密鑰', '私鑰', '權杖', '通行碼' ];

	/**
	 * 值像秘密名稱（fix3，鍵值表用）：識別字拆段（底線、點、連字號、駝峰）後任何一段是這些字。
	 */
	private const SECRET_SEGMENTS = [
		'key', 'keys', 'secret', 'secrets', 'token', 'tokens', 'hash', 'password', 'passwd', 'pass', 'pwd', 'iv', 'salt',
		'credential', 'credentials', 'passphrase', 'hmac', 'signature', 'private', 'privkey', 'apikey', 'hashkey', 'hashiv',
		'cert', 'certificate', 'otp', 'nonce',
	];

	/** 描述「關於秘密的設定」的結尾（token_ttl、password_min_length…），值是這種名稱時不算秘密名稱（和 YSSecretMasker 的設定名稱規則一致）。 */
	private const SETTING_SUFFIX = '/^(max|min)_|_(endpoint|page|page_id|slug|url|uri|label|text|title|type|mode|method|field|length|len|strength|policy|ttl|expires|expiry|expiration|lifetime|timeout|interval|count|limit|enabled|required|min|max|at|time|issued|reset|rule|rules|placeholder|message|hint)$/';

	/** 值裡有 Email（圖檔名 logo@2x.png 不算）。 */
	private const EMAIL = '/[a-z0-9._%+\-]+@(?!\dx\.)(?:[a-z0-9\-]+\.)+[a-z]{2,}/i';

	/** 值裡有台灣的電話：手機、兩碼區碼的市話（可以沒有分隔）、三碼以上區碼的市話（要有分隔，不然跟日期分不開）。 */
	private const PHONES = [
		'/(?<!\d)(?<!\d[.\-\/])(?:\+?886[\s\-]?0?|0)9\d{2}[\s\-]?\d{3}[\s\-]?\d{3}(?!\d)/',
		'/(?<!\d)(?<!\d[.\-\/])(?:\+?886[\s\-]?|\(?0)[2-8]\)?[\s\-]?\d{3,4}[\s\-]?\d{4}(?!\d)/',
		'/(?<!\d)(?<!\d[.\-\/])(?:\+?886[\s\-]?|\(?0)(?:37|49|82|89|826|836)(?:\)[\s\-]?|[\s\-])\d{5,7}(?!\d)/',
	];

	/** 不算個資的常見欄名（避免 emailed_count、telemetry 被誤判）。 */
	private const NOT_PII = [ 'mail_sent', 'email_sent', 'emailed', 'emailed_at', 'email_count', 'notice_count', 'balance_notice_count' ];

	/** 鍵值表的鍵類欄名（setting_key、option_name、meta_key、name、k…）。 */
	private const KV_KEY_NAME = '/(^|_)(key|keys|name|option|setting|field|param|k)$/';

	/** 鍵值表的值類欄名（setting_value、option_value、val、v…）。 */
	private const KV_VALUE_NAME = '/(^|_)(value|values|val|v)$/';

	/**
	 * 欄名是不是個資。
	 *
	 * @param string $column 欄名。
	 */
	public static function is_pii_name( string $column ): bool {
		$raw  = trim( $column );
		$name = strtolower( str_replace( [ '-', ' ' ], '_', $raw ) );
		if ( '' === $name || in_array( $name, self::NOT_PII, true ) ) {
			return false;
		}
		foreach ( self::PII_ZH as $zh ) {
			if ( false !== mb_strpos( $raw, $zh ) ) {
				return true;
			}
		}
		$segments = array_values( array_filter( explode( '_', $name ), 'strlen' ) );
		if ( preg_match( '/(^|_)(count|counts|sent|at|verified|status|enabled|flag|template|subject)$/', $name ) ) {
			// emailed_at、email_verified、phone_status 這類是「關於」個資的狀態，不是個資本身。
			return false;
		}
		foreach ( $segments as $segment ) {
			if ( in_array( $segment, self::PII_SEGMENTS, true ) ) {
				return true;
			}
		}
		foreach ( self::PII_PATTERNS as $pattern ) {
			if ( 1 === preg_match( $pattern, $name ) ) {
				return true;
			}
		}
		foreach ( self::PII_PARTS as $part ) {
			if ( false !== strpos( $name, $part ) ) {
				return true;
			}
		}
		$count = count( $segments );
		if ( $count >= 2 && in_array( $segments[ $count - 1 ], [ 'name', 'names' ], true ) && in_array( $segments[ $count - 2 ], self::PERSON_PREFIXES, true ) ) {
			return true;
		}
		return in_array( $name, [ 'firstname', 'lastname', 'fullname', 'realname', 'nickname', 'surname' ], true );
	}

	/**
	 * 值裡有沒有 Email 或台灣的電話（沒有名稱可以判斷的值用）。
	 */
	public static function has_contact( string $value ): bool {
		foreach ( array_merge( [ self::EMAIL ], self::PHONES ) as $pattern ) {
			if ( 1 === preg_match( $pattern, $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 表裡有沒有個資欄位（決定是不是「個資表」）。
	 *
	 * @param string[] $columns 欄名。
	 */
	public static function table_has_pii( array $columns ): bool {
		foreach ( $columns as $column ) {
			if ( self::is_pii_name( (string) $column ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 欄位類別：secret、pii 或空字串。
	 *
	 * @param string $column    欄名。
	 * @param bool   $pii_table 是不是個資表。
	 */
	public static function column_kind( string $column, bool $pii_table ): string {
		if ( YSSecretMasker::is_secret_name( $column ) ) {
			return 'secret';
		}
		if ( self::is_pii_name( $column ) ) {
			return 'pii';
		}
		$name = strtolower( $column );
		if ( $pii_table && in_array( $name, [ 'name', 'names', 'display_name' ], true ) ) {
			return 'pii';
		}
		return '';
	}

	/**
	 * 一整表的欄位類別。欄位註解也看（fix3）：註解寫個資（身分證、email、電話、統一編號…）的欄位是個資、整表算個資表；
	 * 文字欄位的註解寫密碼、金鑰、權杖（API secret key…）的是秘密。
	 *
	 * @param array<string, string> $columns    欄名 => 型別。
	 * @param array<string, string> $comments   欄名 => 欄位註解（SHOW FULL COLUMNS 的 Comment；沒有可省略）。
	 * @param string[]              $forced_pii 模組註冊時宣告的個資欄位（0.3.0-beta.1；只加不減：秘密欄位仍是 secret，整表算個資表）。
	 * @return array{kinds: array<string, string>, pii_table: bool}
	 */
	public static function classify( array $columns, array $comments = [], array $forced_pii = [] ): array {
		$forced    = array_fill_keys( array_map( 'strval', $forced_pii ), true );
		$pii_table = self::table_has_pii( array_keys( $columns ) ) || [] !== array_intersect_key( $forced, $columns );
		$by_note   = [];
		foreach ( array_keys( $columns ) as $column ) {
			$by_note[ (string) $column ] = self::comment_kind( (string) ( $comments[ $column ] ?? '' ) );
			if ( 'pii' === $by_note[ (string) $column ] ) {
				$pii_table = true;
			}
		}
		$kinds = [];
		foreach ( $columns as $column => $type ) {
			$column = (string) $column;
			$kind   = self::column_kind( $column, $pii_table );
			if ( 'secret' !== $kind && 'secret' === $by_note[ $column ] && YSModuleTableQuery::is_string_type( (string) $type ) ) {
				$kind = 'secret';
			} elseif ( '' === $kind && 'pii' === $by_note[ $column ] ) {
				$kind = 'pii';
			}
			if ( '' === $kind && isset( $forced[ $column ] ) ) {
				$kind = 'pii';
			}
			$kinds[ $column ] = $kind;
		}
		return [
			'kinds'     => $kinds,
			'pii_table' => $pii_table,
		];
	}

	/**
	 * 欄位註解代表的類別：secret、pii 或空字串。
	 *
	 * @param string $comment 欄位註解。
	 */
	public static function comment_kind( string $comment ): string {
		$comment = trim( mb_substr( $comment, 0, 200 ) );
		if ( '' === $comment ) {
			return '';
		}
		foreach ( self::SECRET_ZH as $zh ) {
			if ( false !== mb_strpos( $comment, $zh ) ) {
				return 'secret';
			}
		}
		$snake = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $comment ) ), '_' );
		if ( '' !== $snake && YSSecretMasker::is_secret_name( $snake ) ) {
			return 'secret';
		}
		if ( self::is_pii_name( $comment ) || self::label_has_pii( $comment ) || ( '' !== $snake && self::is_pii_name( $snake ) ) ) {
			return 'pii';
		}
		return '';
	}

	/**
	 * 值看起來像秘密的名稱（fix3，鍵值型資料表：setting_key=hash_key、name=HashIV、option=api_secret…）。
	 * 只看識別字形狀的短字串（1～64 字、英數加 _ . -，不含空白）；拆段（底線、點、連字號、駝峰）後任何一段是 SECRET_SEGMENTS，
	 * 或整串符合 YSSecretMasker::is_secret_name。token_ttl、password_min_length 這類「關於秘密的設定」不算。
	 *
	 * @param mixed $value 格子的值。
	 */
	public static function looks_like_secret_name( $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$value = trim( $value );
		if ( '' === $value || strlen( $value ) > 64 || 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_.\-]*$/', $value ) ) {
			return false;
		}
		$split = (string) preg_replace( [ '/([A-Z]+)([A-Z][a-z])/', '/([a-z0-9])([A-Z])/' ], '$1_$2', $value );
		$snake = trim( (string) preg_replace( '/[._\-]+/', '_', strtolower( $split ) ), '_' );
		if ( '' === $snake || 1 === preg_match( self::SETTING_SUFFIX, $snake ) ) {
			return false;
		}
		if ( YSSecretMasker::is_secret_name( $snake ) ) {
			return true;
		}
		foreach ( explode( '_', $snake ) as $segment ) {
			if ( in_array( $segment, self::SECRET_SEGMENTS, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 遮蔽一列。
	 *
	 * - 秘密欄位永遠遮；個資欄位沒有 show_pii 時遮。
	 * - 鍵值型（fix3；last030 改成看欄名）：鍵欄位由欄名與表結構決定（kv_key_columns()，不看格子內容）。
	 *   同一列任何鍵欄位的值像秘密名稱（looks_like_secret_name）時，同列的值類欄位（kv_value_columns，不論型別）與其他文字欄位一律遮
	 *   （show_pii 也一樣）；鍵欄位本身、數字與日期欄位保留。值長得像名稱（my-secret-token-1）也照遮；
	 *   沒有鍵類欄位的表（非鍵值表）不因格子內容遮別的欄位。
	 * - 只抓前 YSModuleTableQuery::JUDGE_CHARS 字的鍵欄位（$cut，last030）：開頭有空白、剩下的到結尾都是識別字形狀時，
	 *   名稱的結尾可能被截掉（看不到全文），保守當成秘密名稱。
	 * - JSON／序列化格子：沒有 show_pii 時，個資表整格遮、其他逐鍵遮個資與秘密；有 show_pii 時逐鍵只遮秘密（含 key／value 配對）。
	 *   解不開的（broken）整格遮。
	 *
	 * @param array<string, mixed>  $row      一列（欄名 => 值）。
	 * @param array<string, string> $columns  欄名 => 型別（判斷個資表、鍵值表與文字欄位用；要給整張表的欄位）。
	 * @param bool                  $show_pii   是否顯示個資。
	 * @param array<string, string> $comments   欄名 => 欄位註解。
	 * @param string[]              $forced_pii 模組註冊時宣告的個資欄位（見 classify()）。
	 * @param array<string, bool>   $cut        只抓前 JUDGE_CHARS 字的欄位（欄名 => true；YSModuleTableQuery::build() 的 cut）。
	 * @return array{row: array<string, mixed>, masked: string[]}
	 */
	public static function mask_row( array $row, array $columns, bool $show_pii, array $comments = [], array $forced_pii = [], array $cut = [] ): array {
		$info   = self::classify( $columns, $comments, $forced_pii );
		$masked = [];
		// 鍵值表的鍵與值欄位只看欄名與型別（整張表的欄位，加上這一列有、但型別表沒列到的欄位）。
		$shape  = $columns + array_fill_keys( array_map( 'strval', array_keys( $row ) ), '' );
		$keys   = array_fill_keys( self::kv_key_columns( $shape ), true );
		$values = array_fill_keys( self::kv_value_columns( array_map( 'strval', array_keys( $shape ) ) ), true );
		$secret = false;
		foreach ( array_keys( $keys ) as $key_column ) {
			if ( ! array_key_exists( $key_column, $row ) ) {
				continue;
			}
			if ( self::looks_like_secret_name( $row[ $key_column ] ) || ( ! empty( $cut[ $key_column ] ) && self::cut_may_hide_secret_name( $row[ $key_column ] ) ) ) {
				$secret = true;
				break;
			}
		}
		foreach ( $row as $column => $value ) {
			$column = (string) $column;
			$kind   = $info['kinds'][ $column ] ?? self::column_kind( $column, $info['pii_table'] );
			if ( null === $value ) {
				continue;
			}
			if ( 'secret' === $kind || ( 'pii' === $kind && ! $show_pii ) ) {
				$row[ $column ] = YSSecretMasker::mask_string( is_scalar( $value ) ? (string) $value : '' );
				$masked[]       = $column;
				continue;
			}
			if ( $secret && ! isset( $keys[ $column ] ) && ( isset( $values[ $column ] ) || self::is_text_cell( $columns[ $column ] ?? null, $value ) ) ) {
				$row[ $column ] = YSSecretMasker::mask_string( is_scalar( $value ) ? (string) $value : '' );
				$masked[]       = $column;
				continue;
			}
			if ( ! is_string( $value ) ) {
				continue;
			}
			[ $type, $decoded ] = YSSecretMasker::decode_embedded( $value );
			if ( 'json' !== $type && 'serialized' !== $type && 'broken' !== $type ) {
				continue;
			}
			if ( 'broken' === $type || ( $info['pii_table'] && ! $show_pii ) ) {
				$row[ $column ] = YSSecretMasker::mask_string( $value );
				$masked[]       = $column;
				continue;
			}
			$walked = self::mask_structure( $decoded, 0, $show_pii );
			if ( $walked['changed'] ) {
				$row[ $column ] = 'json' === $type ? (string) wp_json_encode( $walked['value'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : maybe_serialize( $walked['value'] );
				$masked[]       = $column;
			}
		}
		return [
			'row'    => $row,
			'masked' => $masked,
		];
	}

	/**
	 * 鍵值型資料表的「值」欄位（fix3）：表裡同時有鍵類欄位（…key、…name、option、setting、field、param）與值類欄位
	 * （…value、…val、…values）時，值類欄位不能拿來比對內容或排序（值可能是被遮蔽的秘密，條件會反推內容）。
	 *
	 * @param string[] $columns 欄名。
	 * @return string[] 值類欄位。
	 */
	public static function kv_value_columns( array $columns ): array {
		$keys   = false;
		$values = [];
		foreach ( $columns as $column ) {
			$name = strtolower( (string) $column );
			if ( 1 === preg_match( self::KV_KEY_NAME, $name ) ) {
				$keys = true;
			}
			if ( 1 === preg_match( self::KV_VALUE_NAME, $name ) ) {
				$values[] = (string) $column;
			}
		}
		return $keys ? $values : [];
	}

	/**
	 * 鍵值型資料表的「鍵」欄位（last030，mask_row 判斷整列要不要遮用）：只看欄名與表結構，不看格子內容。
	 * - 欄名是鍵類（…key、…name、option、setting、field、param、k；跟 kv_value_columns 同一套）；
	 * - 不是秘密欄位（api_key、secret_key、hash_key 這類欄位存的是秘密本身，不是名稱；它們自己永遠遮）；
	 * - 型別知道的話要是文字、enum 或 set（數字、日期欄位存不了名稱）。
	 * 不要求一定有值類欄位：只有 name、data 這種表也算（fail closed，鍵是秘密名稱時同列其他文字欄位遮）。
	 *
	 * @param array<string, string> $columns 欄名 => 型別（型別空字串＝不知道）。
	 * @return string[] 鍵欄位。
	 */
	public static function kv_key_columns( array $columns ): array {
		$keys = [];
		foreach ( $columns as $column => $type ) {
			$column = (string) $column;
			if ( 1 !== preg_match( self::KV_KEY_NAME, strtolower( $column ) ) || YSSecretMasker::is_secret_name( $column ) ) {
				continue;
			}
			$type = trim( (string) $type );
			if ( '' !== $type && ! YSModuleTableQuery::is_string_type( $type ) && 1 !== preg_match( '/^(enum|set)\b/i', $type ) ) {
				continue;
			}
			$keys[] = $column;
		}
		return $keys;
	}

	/**
	 * 只抓了前 JUDGE_CHARS 字的格子，看不到全文時會不會是秘密名稱（last030，保守判斷）：
	 * 抓到滿 JUDGE_CHARS 位元組、開頭是空白（PHP trim 會去掉的字元），去掉開頭空白後到結尾都是識別字形狀
	 * （名稱可能延伸到截掉的部分，例如 10 個空白＋…_api_token 只抓到 …_api_t）→ 當成秘密名稱。
	 * 開頭沒空白的截斷值：看得到的部分已超過 64 字，全文也不可能是名稱；剩下的含空白或其他字元：全文也不是名稱。
	 *
	 * @param mixed $value 截斷後的格子。
	 */
	private static function cut_may_hide_secret_name( $value ): bool {
		if ( ! is_string( $value ) || strlen( $value ) < YSModuleTableQuery::JUDGE_CHARS || '' === $value || false === strpos( " \t\n\r\0\x0B", $value[0] ) ) {
			return false;
		}
		return 1 === preg_match( '/^[A-Za-z][A-Za-z0-9_.\-]*$/', ltrim( $value ) );
	}

	/**
	 * 這一格是不是文字（有欄位型別就看型別，沒有就看值）。
	 *
	 * @param string|null $type  欄位型別。
	 * @param mixed       $value 值。
	 */
	private static function is_text_cell( ?string $type, $value ): bool {
		if ( null !== $type && '' !== $type ) {
			return YSModuleTableQuery::is_string_type( $type );
		}
		return is_string( $value );
	}

	/**
	 * 逐鍵遮蔽結構裡的個資與秘密（JSON／序列化格子用）。
	 * key／value 配對（{"key":"phone","value":"…"}、{"name":"hash_iv","value":"…"}）也遮 value。
	 *
	 * @param mixed $value        值。
	 * @param int   $depth        深度。
	 * @param bool  $secrets_only 只遮秘密（show_pii 時）。
	 * @return array{value: mixed, changed: bool}
	 */
	private static function mask_structure( $value, int $depth, bool $secrets_only = false ): array {
		if ( ! is_array( $value ) ) {
			return [
				'value'   => $value,
				'changed' => false,
			];
		}
		if ( $depth > 16 ) {
			return [
				'value'   => YSSecretMasker::mask_string( 'too-deep' ),
				'changed' => true,
			];
		}
		$changed = false;
		$label   = '';
		foreach ( [ 'key', 'name', 'id', 'label', 'field' ] as $label_key ) {
			if ( isset( $value[ $label_key ] ) && is_string( $value[ $label_key ] ) ) {
				$label .= ' ' . $value[ $label_key ];
			}
		}
		$pair_pii    = ! $secrets_only && '' !== $label && ( self::is_pii_name( trim( $label ) ) || self::label_has_pii( $label ) );
		$pair_secret = '' !== $label && self::label_has_secret( $label );
		foreach ( $value as $key => $item ) {
			$is_key_pii = is_string( $key ) && ( YSSecretMasker::is_secret_name( $key ) || ( ! $secrets_only && self::is_pii_name( $key ) ) );
			if ( $is_key_pii || ( ( $pair_pii || $pair_secret ) && in_array( $key, [ 'value', 'val', 'answer' ], true ) ) ) {
				if ( null !== $item && '' !== $item ) {
					$value[ $key ] = YSSecretMasker::mask_string( is_scalar( $item ) ? (string) $item : 'structure' );
					$changed       = true;
				}
				continue;
			}
			$inner = self::mask_structure( $item, $depth + 1, $secrets_only );
			if ( $inner['changed'] ) {
				$value[ $key ] = $inner['value'];
				$changed       = true;
			}
		}
		return [
			'value'   => $value,
			'changed' => $changed,
		];
	}

	/**
	 * 配對的標籤（可能是「手機 phone」之類組合）裡任何一個字是個資。
	 *
	 * @param string $label 標籤。
	 */
	private static function label_has_pii( string $label ): bool {
		foreach ( preg_split( '/\s+/u', trim( $label ) ) ?: [] as $word ) {
			if ( '' !== $word && self::is_pii_name( $word ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 配對的標籤裡任何一個字是秘密名稱（key／value 配對的 value 要遮）。
	 *
	 * @param string $label 標籤。
	 */
	private static function label_has_secret( string $label ): bool {
		foreach ( preg_split( '/\s+/u', trim( $label ) ) ?: [] as $word ) {
			if ( '' !== $word && ( YSSecretMasker::is_secret_name( $word ) || self::looks_like_secret_name( $word ) ) ) {
				return true;
			}
		}
		return false;
	}
}
