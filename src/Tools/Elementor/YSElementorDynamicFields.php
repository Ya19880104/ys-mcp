<?php
/**
 * elementor 工具包：動態標籤裡「指到欄位」的設定（1.4.0）
 *
 * 這些設定決定標籤讀哪個欄位，送來的欄位要真的存在才寫：
 * - ACF 標籤（Elementor Pro，群組 acf）的 key：寫成「field_key:欄位名稱」，ACF 要找得到這個欄位、名稱對得上、欄位類型是這個標籤支援的。
 * - JetEngine 文章欄位標籤的 meta_field／img_field／gallery_field：要是 JetEngine 文章類型或分類 meta box 裡的欄位
 *  （使用者 meta box 的欄位是個資，不開放），而且在標籤自己的選項裡（標籤依欄位類型篩過，例：圖片標籤只列媒體欄位）。
 * - 文字輸入的 meta 鍵（Pro 的 post-custom-field 的 key、JetEngine 分類標籤的 meta_field）：不能是私有鍵（底線開頭）、
 *   看起來是秘密或個資的鍵，而且站上要真的有這個鍵。
 * - JetEngine 選項頁標籤的 option_field：要在標籤自己的選項裡，綁定帳號要有那個選項頁的能力（YSElementorFieldAccess，同 jetengine-options-get）。
 * - ACF：欄位所在群組的位置規則有使用者（user_form、user_role）的不開放（同 JetEngine 使用者 meta box）；選項頁欄位要有選項頁的能力。
 * - JetEngine Repeater Field Data 標籤的 repeater_field／repeater_subfield：repeater 要是文章或分類 meta box 的（使用者的不開放），
 *   子欄位要存在（YSElementorRepeaterFields，跟 Dynamic Field 的 repeater 來源同一套）。
 * - 不管哪一種，欄位名稱看起來是秘密或個資（secret_or_pii：密碼、金鑰、token、Email、電話、地址…）的一律不開放（綁到頁面上就是公開顯示），
 *   跟文字 meta 鍵、JetEngine 資料元件同一個標準。
 * 子類別標籤沿用父類別的欄位設定（YSElementorDynamic::rule_name）。
 * 列標籤的工具也從這裡拿各欄位設定可選的值（ACF、JetEngine 直接問外掛，跟 Elementor 編輯器看到的一樣；不開放的不列）。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSElementorDynamicFields {

	public const KIND_ACF      = 'acf';
	public const KIND_JET      = 'jet_meta';
	public const KIND_POSTMETA = 'postmeta';
	public const KIND_TERMMETA = 'termmeta';
	public const KIND_OPTION   = 'jet_option';
	public const KIND_REPEATER = 'jet_repeater';
	public const KIND_SUBFIELD = 'repeater_sub';

	/** 標籤 => { 設定: 欄位種類 }（ACF 群組的標籤一律是 key => acf）。 */
	private const FIELD_CONTROLS = [
		'jet-repeater-field-data' => [
			'repeater_field'    => self::KIND_REPEATER,
			'repeater_subfield' => self::KIND_SUBFIELD,
		],
		'jet-post-custom-field'   => [ 'meta_field' => self::KIND_JET ],
		'jet-post-custom-image'   => [
			'img_field'      => self::KIND_JET,
			'tax_thumb_meta' => self::KIND_TERMMETA,
		],
		'jet-post-custom-gallery' => [ 'gallery_field' => self::KIND_JET ],
		'jet-term-field'          => [ 'meta_field' => self::KIND_TERMMETA ],
		'jet-term-image'          => [ 'meta_field' => self::KIND_TERMMETA ],
		'post-custom-field'       => [ 'key' => self::KIND_POSTMETA ],
		'jet-options-page'        => [ 'option_field' => self::KIND_OPTION ],
		'jet-options-image'       => [ 'option_field' => self::KIND_OPTION ],
		'jet-options-gallery'     => [ 'option_field' => self::KIND_OPTION ],
	];

	/** 一定要給的欄位設定（ACF 的 key、jet-post-custom-image、jet-term-field 另外判斷）。 */
	private const REQUIRED = [
		'jet-post-custom-field'   => 'meta_field',
		'jet-post-custom-gallery' => 'gallery_field',
		'jet-term-image'          => 'meta_field',
		'post-custom-field'       => 'key',
		'jet-options-page'        => 'option_field',
		'jet-options-image'       => 'option_field',
		'jet-options-gallery'     => 'option_field',
		'jet-repeater-field-data' => 'repeater_subfield',
	];

	/** JetEngine 圖片標籤不是 meta 欄位的特殊選項（文章的精選圖片）。 */
	private const JET_SPECIAL = [ 'post_thumbnail' ];

	/** 看起來是個資的 meta 鍵（秘密另外用 YSSecretMasker::is_secret_name 判斷）。 */
	private const PII_KEY = '/(e-?mail|phone|mobile|address|birth|passport|national|id_?number|ip_?addr|password|passwd)/i';

	/** 列可選欄位時最多幾個。 */
	public const MAX_CHOICES = 200;

	/**
	 * 這個標籤哪些設定是欄位（設定 => 種類）。
	 *
	 * @param string $tag_name 標籤名稱。
	 * @param string $group    標籤群組。
	 * @return array<string, string>
	 */
	public static function field_controls( string $tag_name, string $group ): array {
		if ( 'acf' === $group ) {
			return [ 'key' => self::KIND_ACF ];
		}
		return self::FIELD_CONTROLS[ $tag_name ] ?? [];
	}

	/**
	 * 這個標籤名稱有沒有欄位設定（子類別標籤找父類別規則用）。
	 *
	 * @param string $tag_name 標籤名稱。
	 */
	public static function has_field_controls( string $tag_name ): bool {
		return isset( self::FIELD_CONTROLS[ $tag_name ] );
	}

	/**
	 * 這個欄位設定是不是一定要給。
	 *
	 * @param string               $tag_name 標籤名稱。
	 * @param string               $key      設定名稱。
	 * @param string               $kind     欄位種類。
	 * @param array<string, mixed> $settings 已檢查過的設定。
	 */
	public static function required( string $tag_name, string $key, string $kind, array $settings ): bool {
		if ( self::KIND_ACF === $kind ) {
			return true;
		}
		if ( 'jet-post-custom-image' === $tag_name ) {
			return 'img_field' === $key && ! isset( $settings['tax_thumb_meta'] );
		}
		if ( 'jet-term-field' === $tag_name ) {
			return 'meta_field' === $key && 'meta_field' === ( $settings['term_field'] ?? null );
		}
		return ( self::REQUIRED[ $tag_name ] ?? '' ) === $key;
	}

	/**
	 * 選單控制項的選項攤平（值 => 標籤）：options 與 groups（[{ label, options }]，最外層也可能夾單一選項）。
	 *
	 * @param array<string, mixed> $control 控制項定義。
	 * @return array<string, string>
	 */
	public static function flatten_options( array $control ): array {
		$out   = [];
		$label = static fn( $v ): string => wp_strip_all_tags( is_array( $v ) ? (string) ( $v['title'] ?? $v['label'] ?? '' ) : (string) $v );
		foreach ( is_array( $control['options'] ?? null ) ? $control['options'] : [] as $value => $text ) {
			if ( is_array( $text ) && isset( $text['options'] ) && is_array( $text['options'] ) ) {
				foreach ( $text['options'] as $v2 => $t2 ) {
					$out[ (string) $v2 ] = $label( $t2 );
				}
				continue;
			}
			$out[ (string) $value ] = $label( $text );
		}
		foreach ( is_array( $control['groups'] ?? null ) ? $control['groups'] : [] as $value => $group ) {
			if ( is_array( $group ) && isset( $group['options'] ) && is_array( $group['options'] ) ) {
				foreach ( $group['options'] as $v2 => $t2 ) {
					$out[ (string) $v2 ] = $label( $t2 );
				}
			} elseif ( is_scalar( $group ) ) {
				$out[ (string) $value ] = $label( $group );
			}
		}
		return $out;
	}

	/**
	 * 檢查一個欄位設定。
	 *
	 * @param string               $kind     欄位種類。
	 * @param string               $tag_name 標籤名稱。
	 * @param string               $key      設定名稱。
	 * @param array<string, mixed> $control  設定的控制項定義。
	 * @param mixed                $value    值。
	 * @param string               $where    訊息開頭（哪個控制項）。
	 * @return string|\WP_Error
	 */
	public static function validate( string $kind, string $tag_name, string $key, array $control, $value, string $where ) {
		$at = $where . '：標籤「' . $tag_name . '」的 ' . $key;
		if ( ! is_string( $value ) || '' === trim( $value ) || strlen( $value ) > 255 ) {
			return new \WP_Error( 'dynamic_setting_invalid', $at . '要是欄位名稱（文字）。' );
		}
		$value = trim( $value );
		// 欄位名稱看起來是秘密或個資的一律不開放：綁到頁面上就是公開顯示（跟 meta 鍵、JetEngine 資料元件同一個標準）。
		$name = (string) preg_replace( '/^.*(?:::|:)/', '', $value );
		if ( self::secret_or_pii( $name ) ) {
			return new \WP_Error( 'dynamic_field_denied', $at . '：「' . $value . '」看起來是秘密或個資（密碼、金鑰、token、Email、電話、地址…），不開放顯示在頁面上。' );
		}
		switch ( $kind ) {
			case self::KIND_ACF:
				return self::acf( $tag_name, $control, $value, $at );
			case self::KIND_JET:
				return self::jet( $tag_name, $control, $value, $at );
			case self::KIND_OPTION:
				if ( ! array_key_exists( $value, self::flatten_options( $control ) ) ) {
					return new \WP_Error( 'dynamic_field_not_found', $at . '：JetEngine 選項頁沒有欄位「' . $value . '」（格式是「選項頁代稱::欄位名稱」，用 elementor-dynamic-tags-list 帶 tag 查）。' );
				}
				return self::access( YSElementorFieldAccess::jet_option( $value ), $value, $at );
			case self::KIND_REPEATER:
				$repeater = YSElementorRepeaterFields::resolve( $value );
				if ( is_wp_error( $repeater ) ) {
					return new \WP_Error( $repeater->get_error_code(), $at . '：' . $repeater->get_error_message() );
				}
				return array_key_exists( $value, self::flatten_options( $control ) )
					? $value
					: new \WP_Error( 'dynamic_field_not_found', $at . '：「' . $value . '」不在標籤的 repeater 欄位選項裡（用 elementor-dynamic-tags-list 帶 tag 查）。' );
			case self::KIND_SUBFIELD:
				// 格式與秘密個資在這裡看；存不存在要看同一份設定的 context 與 repeater_field，由 finish 檢查。
				return in_array( $value, YSElementorRepeaterFields::SPECIAL, true ) || 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9_\-]{0,190}$/', $value )
					? $value
					: new \WP_Error( 'dynamic_field_not_found', $at . '：子欄位名稱「' . $value . '」格式不對（只收英數字、底線、連字號，不能底線開頭）。' );
			case self::KIND_POSTMETA:
			case self::KIND_TERMMETA:
				return self::meta_key( self::KIND_POSTMETA === $kind ? 'post' : 'term', $value, $at );
		}
		return new \WP_Error( 'dynamic_setting_unsupported', $at . '的欄位種類不支援。' );
	}

	/**
	 * 欄位權限的結果：可以回值，不行回加上開頭的錯誤。
	 *
	 * @param true|\WP_Error $ok    YSElementorFieldAccess 的結果。
	 * @param string         $value 值。
	 * @param string         $at    訊息開頭。
	 * @return string|\WP_Error
	 */
	private static function access( $ok, string $value, string $at ) {
		return is_wp_error( $ok ) ? new \WP_Error( $ok->get_error_code(), $at . '：' . $ok->get_error_message() ) : $value;
	}

	/**
	 * 整份設定檢查完之後、跨設定的檢查（目前只有 Repeater Field Data：子欄位要是選的 repeater 的，
	 * 「目前 repeater 項目」情境要是站上開放的 repeater 的子欄位）。沒問題回 null。
	 *
	 * @param string               $rule     規則用的標籤名稱（YSElementorDynamic::rule_name）。
	 * @param array<string, mixed> $settings 檢查過的設定。
	 * @param string               $tag_name 標籤名稱（訊息用）。
	 * @param string               $where    訊息開頭（哪個控制項）。
	 */
	public static function finish( string $rule, array $settings, string $tag_name, string $where ): ?\WP_Error {
		if ( 'jet-repeater-field-data' !== $rule ) {
			return null;
		}
		$at       = $where . '：標籤「' . $tag_name . '」';
		$context  = is_string( $settings['context'] ?? null ) && '' !== $settings['context'] ? $settings['context'] : 'repeater_item';
		$repeater = null;
		if ( is_string( $settings['repeater_field'] ?? null ) && '' !== $settings['repeater_field'] ) {
			$repeater = YSElementorRepeaterFields::resolve( $settings['repeater_field'] );
			if ( is_wp_error( $repeater ) ) {
				return new \WP_Error( $repeater->get_error_code(), $at . '的 repeater_field：' . $repeater->get_error_message() );
			}
		}
		if ( 'repeater_item' !== $context && null === $repeater ) {
			return new \WP_Error( 'dynamic_field_required', $at . '的 context 是 ' . $context . '，要指定 repeater_field（文章或分類的 JetEngine repeater 欄位）。' );
		}
		$sub = is_string( $settings['repeater_subfield'] ?? null ) ? $settings['repeater_subfield'] : '';
		if ( '' === $sub ) {
			return null;
		}
		$ok = YSElementorRepeaterFields::sub( $sub, 'repeater_item' === $context ? null : $repeater );
		return is_wp_error( $ok ) ? new \WP_Error( $ok->get_error_code(), $at . '的 repeater_subfield：' . $ok->get_error_message() ) : null;
	}

	/**
	 * ACF 的 key：「field_key:欄位名稱」（選項頁的是「options:欄位名稱」，要在標籤的選項裡）。
	 *
	 * @param string               $tag_name 標籤名稱。
	 * @param array<string, mixed> $control  控制項定義。
	 * @param string               $value    值。
	 * @param string               $at       訊息開頭。
	 * @return string|\WP_Error
	 */
	private static function acf( string $tag_name, array $control, string $value, string $at ) {
		if ( 1 !== preg_match( '/^(field_[A-Za-z0-9_]+|options):([^:]{1,190})$/', $value, $m ) ) {
			return new \WP_Error( 'dynamic_field_not_found', $at . '要寫成「field_key:欄位名稱」（例 field_abc123:price）；可選的值用 elementor-dynamic-tags-list 帶 tag 查。' );
		}
		if ( ! function_exists( 'acf_get_field' ) ) {
			return new \WP_Error( 'dynamic_field_not_found', $at . '：ACF 沒有啟用。' );
		}
		if ( 'options' === $m[1] ) {
			if ( ! array_key_exists( $value, self::flatten_options( $control ) ) ) {
				return new \WP_Error( 'dynamic_field_not_found', $at . '：ACF 選項頁沒有欄位「' . $m[2] . '」。' );
			}
			return self::access( YSElementorFieldAccess::acf( $value ), $value, $at );
		}
		$field = acf_get_field( $m[1] );
		if ( ! is_array( $field ) || (string) ( $field['name'] ?? '' ) !== $m[2] ) {
			return new \WP_Error( 'dynamic_field_not_found', $at . '：ACF 沒有欄位 ' . $m[1] . '（或欄位名稱不是「' . $m[2] . '」）。' );
		}
		$supported = self::acf_supported( $tag_name );
		if ( null !== $supported && ! in_array( (string) ( $field['type'] ?? '' ), $supported, true ) ) {
			return new \WP_Error( 'dynamic_setting_invalid', $at . '：ACF 欄位「' . $m[2] . '」是 ' . (string) ( $field['type'] ?? '' ) . ' 類型，這個標籤只收 ' . implode( '、', $supported ) . '。' );
		}
		// 使用者群組的欄位不開放（同 JetEngine 使用者 meta box）。
		return self::access( YSElementorFieldAccess::acf( $value ), $value, $at );
	}

	/**
	 * ACF 標籤支援的欄位類型（標籤沒宣告回 null）。
	 *
	 * @param string $tag_name 標籤名稱。
	 * @return string[]|null
	 */
	private static function acf_supported( string $tag_name ): ?array {
		$tag = YSElementorDynamic::tag( $tag_name );
		if ( ! is_object( $tag ) || ! method_exists( $tag, 'get_supported_fields' ) ) {
			return null;
		}
		try {
			return array_values( array_map( 'strval', (array) $tag->get_supported_fields() ) );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * JetEngine 的文章欄位：文章類型或分類 meta box 裡的欄位，而且在標籤自己的選項裡。
	 *
	 * @param string               $tag_name 標籤名稱。
	 * @param array<string, mixed> $control  控制項定義。
	 * @param string               $value    值。
	 * @param string               $at       訊息開頭。
	 * @return string|\WP_Error
	 */
	private static function jet( string $tag_name, array $control, string $value, string $at ) {
		$options = self::flatten_options( $control );
		if ( in_array( $value, self::JET_SPECIAL, true ) && array_key_exists( $value, $options ) ) {
			return $value;
		}
		if ( ! isset( self::jet_fields()[ $value ] ) ) {
			return new \WP_Error( 'dynamic_field_not_found', $at . '：JetEngine 的文章類型與分類 meta box 沒有欄位「' . $value . '」（使用者 meta box 的欄位是個資，不開放）。' );
		}
		if ( [] !== $options && ! array_key_exists( $value, $options ) ) {
			return new \WP_Error( 'dynamic_setting_invalid', $at . '：欄位「' . $value . '」的類型不能用在標籤「' . $tag_name . '」（例：圖片標籤只收媒體欄位）。' );
		}
		return $value;
	}

	/**
	 * JetEngine 文章類型與分類 meta box 的欄位（名稱 => { object, type, title }）；沒有 JetEngine 回空陣列。
	 *
	 * @return array<string, array{object: string, type: string, title: string}>
	 */
	public static function jet_fields(): array {
		if ( ! function_exists( 'jet_engine' ) ) {
			return [];
		}
		$boxes = jet_engine()->meta_boxes ?? null;
		if ( ! is_object( $boxes ) || ! method_exists( $boxes, 'get_registered_fields' ) ) {
			return [];
		}
		$out = [];
		foreach ( (array) $boxes->get_registered_fields() as $object => $fields ) {
			$object = (string) $object;
			if ( ! post_type_exists( $object ) && ! taxonomy_exists( $object ) ) {
				continue; // 使用者 meta box（含 JetEngine 預設的使用者欄位）不開放。
			}
			foreach ( (array) $fields as $field ) {
				if ( ! is_array( $field ) || '' === (string) ( $field['name'] ?? '' ) || 'html' === ( $field['type'] ?? '' ) ) {
					continue;
				}
				if ( ! empty( $field['object_type'] ) && 'field' !== $field['object_type'] ) {
					continue;
				}
				$out[ (string) $field['name'] ] = [
					'object' => $object,
					'type'   => (string) ( $field['type'] ?? '' ),
					'title'  => wp_strip_all_tags( (string) ( $field['title'] ?? $field['name'] ) ),
				];
			}
		}
		return $out;
	}

	/**
	 * 文字輸入的 meta 鍵：不是私有鍵、不像秘密或個資，站上真的有這個鍵。
	 *
	 * @param string $type  post 或 term。
	 * @param string $key   meta 鍵。
	 * @param string $at    訊息開頭。
	 * @return string|\WP_Error
	 */
	private static function meta_key( string $type, string $key, string $at ) {
		return self::meta_key_in( [ $type ], $key, $at );
	}

	/**
	 * 文字輸入的 meta 鍵（可以是文章或分類其中一種，例：JetEngine 元件的目前物件可能是文章也可能是分類）。
	 * 1.4.0：JetEngine 資料元件（YSElementorDataSources）共用同一套檢查。
	 *
	 * 1.4.0 審查 E2：Maps Listing 的地址欄位名稱本來就像個資（address），值只拿去地理編碼、不印在頁面上，可以放行個資名稱（秘密名稱照擋）。
	 *
	 * @param string[] $types     post、term 其中幾種（有一種表裡有這個鍵就算存在）。
	 * @param string   $key       meta 鍵。
	 * @param string   $at        訊息開頭。
	 * @param bool     $allow_pii 放行像個資的名稱（秘密名稱照擋）。
	 * @return string|\WP_Error
	 */
	public static function meta_key_in( array $types, string $key, string $at, bool $allow_pii = false ) {
		$types = array_values( array_intersect( [ 'post', 'term' ], $types ) );
		if ( [] === $types ) {
			return new \WP_Error( 'dynamic_setting_unsupported', $at . '的欄位種類不支援。' );
		}
		$private = false;
		foreach ( $types as $type ) {
			$private = $private || is_protected_meta( $key, $type );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9_\-]{0,190}$/', $key ) || $private ) {
			return new \WP_Error( 'dynamic_field_not_found', $at . '：「' . $key . '」不能用（底線開頭的私有鍵與格式不對的鍵不開放；只收英數字、底線、連字號）。' );
		}
		if ( $allow_pii ? YSSecretMasker::is_secret_name( $key ) : self::secret_or_pii( $key ) ) {
			return new \WP_Error( 'dynamic_field_denied', $at . '：「' . $key . '」看起來是秘密或個資，不開放顯示在頁面上。' );
		}
		global $wpdb;
		foreach ( $types as $type ) {
			$table = 'post' === $type ? $wpdb->postmeta : $wpdb->termmeta;
			$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE meta_key = %s LIMIT 1", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名來自 $wpdb
			if ( null !== $found ) {
				return $key;
			}
		}
		$where = [ 'post' => '文章', 'term' => '分類' ];
		return new \WP_Error( 'dynamic_field_not_found', $at . '：站上沒有任何' . implode( '或', array_map( static fn( string $t ): string => $where[ $t ], $types ) ) . '有 meta 鍵「' . $key . '」。' );
	}

	/**
	 * 名稱看起來是秘密（密碼、金鑰、token）或個資（Email、電話、地址、生日、證件、IP）。
	 *
	 * @param string $name 欄位或 meta 名稱。
	 */
	public static function secret_or_pii( string $name ): bool {
		return YSSecretMasker::is_secret_name( $name ) || 1 === preg_match( self::PII_KEY, $name );
	}

	/**
	 * 列標籤用：一個欄位設定可選的值（choices: [{ value, label, type? }]），或填法說明（hint）。
	 *
	 * @param string               $kind     欄位種類。
	 * @param string               $tag_name 標籤名稱。
	 * @param array<string, mixed> $control  控制項定義。
	 * @return array<string, mixed>
	 */
	public static function choices( string $kind, string $tag_name, array $control ): array {
		$list = [];
		if ( self::KIND_ACF === $kind ) {
			$supported = self::acf_supported( $tag_name );
			if ( function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) ) {
				foreach ( (array) acf_get_field_groups() as $group ) {
					foreach ( (array) acf_get_fields( $group ) as $field ) {
						if ( ! is_array( $field ) || ( null !== $supported && ! in_array( (string) ( $field['type'] ?? '' ), $supported, true ) ) || ! YSElementorFieldAccess::acf_listable( $field, (array) $group ) ) {
							continue;
						}
						$list[] = [
							'value' => (string) $field['key'] . ':' . (string) $field['name'],
							'label' => wp_strip_all_tags( (string) ( $group['title'] ?? '' ) ) . ' › ' . wp_strip_all_tags( (string) ( $field['label'] ?? $field['name'] ) ),
							'type'  => (string) ( $field['type'] ?? '' ),
						];
					}
				}
			}
			foreach ( self::flatten_options( $control ) as $value => $label ) {
				if ( 0 === strpos( (string) $value, 'options:' ) && YSElementorFieldAccess::option_listable( (string) $value ) ) {
					$list[] = [
						'value' => (string) $value,
						'label' => $label,
					];
				}
			}
			$hint = 'ACF 欄位寫成「field_key:欄位名稱」；只列這個標籤支援的欄位類型' . ( null !== $supported ? '（' . implode( '、', $supported ) . '）' : '' ) . '。使用者群組的欄位、秘密或個資、沒權限的選項頁不列。';
		} elseif ( self::KIND_JET === $kind ) {
			$options = self::flatten_options( $control );
			foreach ( self::JET_SPECIAL as $special ) {
				if ( array_key_exists( $special, $options ) ) {
					$list[] = [
						'value' => $special,
						'label' => $options[ $special ],
					];
				}
			}
			foreach ( self::jet_fields() as $name => $field ) {
				if ( ( [] === $options || array_key_exists( $name, $options ) ) && ! self::secret_or_pii( $name ) ) {
					$list[] = [
						'value' => $name,
						'label' => $field['object'] . ' › ' . $field['title'],
						'type'  => $field['type'],
					];
				}
			}
			$hint = 'JetEngine 文章類型與分類 meta box 的欄位名稱（使用者欄位不開放）。';
		} elseif ( self::KIND_OPTION === $kind ) {
			foreach ( self::flatten_options( $control ) as $value => $label ) {
				if ( '' !== (string) $value && YSElementorFieldAccess::option_listable( (string) $value ) ) {
					$list[] = [
						'value' => (string) $value,
						'label' => $label,
					];
				}
			}
			$hint = 'JetEngine 選項頁的欄位（「選項頁代稱::欄位名稱」）；看起來是秘密或個資的欄位、綁定帳號沒有權限的選項頁不開放。';
		} elseif ( self::KIND_REPEATER === $kind ) {
			$roots = YSElementorRepeaterFields::jet_roots();
			foreach ( self::flatten_options( $control ) as $value => $label ) {
				$root = (string) strtok( (string) $value, '.' );
				if ( isset( $roots[ $root ] ) && ! self::secret_or_pii( (string) $value ) && ! is_wp_error( YSElementorRepeaterFields::resolve( (string) $value ) ) ) {
					$list[] = [
						'value' => (string) $value,
						'label' => $label,
					];
				}
			}
			$hint = 'JetEngine 文章類型或分類 meta box 的 repeater 欄位（巢狀的寫「外層.內層」）；使用者 meta box 的不開放。';
		} elseif ( self::KIND_SUBFIELD === $kind ) {
			$hint = 'repeater 的子欄位名稱：有指定 repeater_field 的要是它的子欄位；context 是 repeater_item（目前 repeater 項目）的，要是站上開放的 repeater 的子欄位，或 _index、_item_ID。看起來是秘密或個資的不開放。';
		} else {
			$hint = '填' . ( self::KIND_POSTMETA === $kind ? '文章' : '分類' ) . '的 meta 鍵（不能底線開頭、不能是秘密或個資）；伺服器會檢查站上真的有這個鍵。';
		}
		return array_filter(
			[
				'choices'           => array_slice( $list, 0, self::MAX_CHOICES ),
				'choices_truncated' => count( $list ) > self::MAX_CHOICES ? true : null,
				'hint'              => $hint,
			],
			static fn( $v ): bool => null !== $v && [] !== $v
		);
	}
}
