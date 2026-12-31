<?php
/**
 * 欄位層：管理員開放的欄位，網站存的值與給 AI 的值互相轉換（1.6.0）。
 *
 * 這些 meta 是別的外掛寫的，寫回去要跟它原來的存法一樣，不然那個外掛認不得：
 * - 是／否：存法記在 format（例 yes|no、1|0、on|；左邊是「是」、右邊是「否」，右邊空白＝存空字串）。給 AI 的是 true、false。
 * - 日期：格式記在 format（PHP 日期格式）。給 AI 的是 YYYY-MM-DD。
 * - 數字：給 AI 的是數字，寫回去是字串；0 開頭、有逗號、太長這種轉了會走樣的，原樣給。
 * - 圖片：附件 ID。
 * - 認不得的現有值一律原樣給，不猜。
 * 陣列、物件、JSON、序列化（is_structure()）只能讀，不能寫；一般的欄位也不能寫成這些或金鑰（寫了之後會變成只能讀，改不回來）。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSOpenFieldValue {

	/** 管理員可以選的型別。 */
	public const TYPES = [
		'text'     => '文字',
		'textarea' => '多行文字',
		'wysiwyg'  => 'HTML',
		'number'   => '數字',
		'boolean'  => '是／否',
		'select'   => '單選',
		'date'     => '日期',
		'url'      => '網址',
		'image'    => '圖片',
	];

	/**
	 * 1.8.0：型別的顯示文字（目前畫面的語言）。
	 *
	 * @return array<string, string>
	 */
	public static function type_labels(): array {
		return [
			'text'     => __( '文字', 'ys-mcp' ),
			'textarea' => __( '多行文字', 'ys-mcp' ),
			'wysiwyg'  => 'HTML',
			'number'   => __( '數字', 'ys-mcp' ),
			'boolean'  => __( '是／否', 'ys-mcp' ),
			'select'   => __( '單選', 'ys-mcp' ),
			'date'     => __( '日期', 'ys-mcp' ),
			'url'      => __( '網址', 'ys-mcp' ),
			'image'    => __( '圖片', 'ys-mcp' ),
		];
	}

	/**
	 * 1.8.0：是／否存法的顯示文字（目前畫面的語言）。
	 *
	 * @return array<string, string>
	 */
	public static function boolean_labels(): array {
		return array_replace(
			self::BOOLEANS,
			[
				'yes|no'     => __( 'yes／no', 'ys-mcp' ),
				'1|0'        => __( '1／0', 'ys-mcp' ),
				'1|'         => __( '1／空白', 'ys-mcp' ),
				'on|off'     => __( 'on／off', 'ys-mcp' ),
				'on|'        => __( 'on／空白', 'ys-mcp' ),
				'yes|'       => __( 'yes／空白', 'ys-mcp' ),
				'true|false' => __( 'true／false', 'ys-mcp' ),
			]
		);
	}

	/**
	 * 1.8.0：日期格式的顯示文字（目前畫面的語言）。
	 *
	 * @return array<string, string>
	 */
	public static function date_labels(): array {
		return array_replace(
			self::DATES,
			[
				'd/m/Y' => __( '31/12/2026（日/月/年）', 'ys-mcp' ),
				'm/d/Y' => __( '12/31/2026（月/日/年）', 'ys-mcp' ),
				'd-m-Y' => __( '31-12-2026（日-月-年）', 'ys-mcp' ),
			]
		);
	}

	/** 陣列、JSON、序列化、同一個鍵有多筆：只能讀。 */
	public const STRUCTURE = 'json';

	/** 是／否的存法 => 給管理員看的寫法。 */
	public const BOOLEANS = [
		'yes|no'     => 'yes／no',
		'1|0'        => '1／0',
		'1|'         => '1／空白',
		'on|off'     => 'on／off',
		'on|'        => 'on／空白',
		'yes|'       => 'yes／空白',
		'true|false' => 'true／false',
	];

	/** 日期格式 => 給管理員看的寫法。 */
	public const DATES = [
		'Y-m-d' => '2026-12-31',
		'Ymd'   => '20261231',
		'Y/m/d' => '2026/12/31',
		'd/m/Y' => '31/12/2026（日/月/年）',
		'm/d/Y' => '12/31/2026（月/日/年）',
		'd-m-Y' => '31-12-2026（日-月-年）',
	];

	/** 看得懂的數字：沒有多餘的 0、最多 15 位整數。 */
	private const NUMBER = '/^-?(?:0|[1-9]\d{0,14})(?:\.\d{1,10})?$/D';

	/** 網址：跟 ACF 網址欄位同一套。 */
	private const URL = '#^(https?://[^\s]+|/[^\s]*|mailto:[^\s]+|tel:[^\s]+)$#iD';

	/**
	 * 這個型別的 format 對不對（是／否要選存法、日期要選格式，其他型別不用）。
	 */
	public static function format_ok( string $type, string $format ): bool {
		if ( 'boolean' === $type ) {
			return isset( self::BOOLEANS[ $format ] );
		}
		return 'date' !== $type || isset( self::DATES[ $format ] );
	}

	/**
	 * 是不是資料結構（陣列、物件、JSON、PHP 序列化；序列化壞掉的也算）。
	 *
	 * @param mixed $value 值。
	 * @param bool  $cut   值太長、只拿到開頭（解不開，看開頭判斷）。
	 */
	public static function is_structure( $value, bool $cut = false ): bool {
		if ( is_array( $value ) || is_object( $value ) ) {
			return true;
		}
		if ( ! is_string( $value ) ) {
			return false;
		}
		if ( '' !== YSSecretMasker::decode_embedded( $value )[0] ) {
			return true;
		}
		return $cut && 1 === preg_match( '/^\s*(?:[{\[]|[aOCEs]:\d+:)/', $value );
	}

	/**
	 * 現有的值是不是這個型別看得懂的（空字串算看得懂）。
	 *
	 * @param array<string, mixed> $field 一筆開放設定。
	 */
	public static function readable( array $field, string $value ): bool {
		if ( '' === $value ) {
			return true;
		}
		switch ( $field['type'] ) {
			case 'number':
				return is_numeric( trim( $value ) );
			case 'boolean':
				return in_array( $value, explode( '|', (string) $field['format'] ), true );
			case 'select':
				return in_array( $value, array_map( 'strval', array_keys( $field['options'] ) ), true );
			case 'date':
				return '' !== self::to_iso( $value, (string) $field['format'] );
			case 'url':
				return 1 === preg_match( self::URL, $value );
			case 'image':
				return ctype_digit( $value ) && (int) $value > 0;
		}
		return true;
	}

	/**
	 * 網站存的值 → 給 AI 看的值（還沒遮蔽）。
	 *
	 * @param array<string, mixed> $field 一筆開放設定。
	 * @param mixed                $value 存的值；null＝這個物件沒有這個欄位。
	 * @return mixed
	 */
	public static function to_ai( array $field, $value ) {
		if ( ! is_string( $value ) || self::is_structure( $value ) ) {
			return $value;
		}
		switch ( $field['type'] ) {
			case 'number':
				$number = 1 === preg_match( self::NUMBER, $value ) ? $value + 0 : $value;
				return is_string( $number ) || self::number_text( $number ) !== $value ? $value : $number;
			case 'boolean':
				[ $yes ] = explode( '|', (string) $field['format'] );
				return self::readable( $field, $value ) ? $yes === $value : $value;
			case 'date':
				$iso = self::to_iso( $value, (string) $field['format'] );
				return '' !== $iso ? $iso : $value;
			case 'image':
				return '' !== $value && self::readable( $field, $value ) ? (int) $value : $value;
		}
		return $value;
	}

	/**
	 * AI 給的值 → 網站的存法。
	 *
	 * @param array<string, mixed> $field 一筆開放設定。
	 * @param mixed                $value AI 給的值（不是 null）。
	 * @return string|\WP_Error
	 */
	public static function to_store( array $field, $value ) {
		$bad = static fn( string $why ): \WP_Error => new \WP_Error( 'ys_mcp_fields_invalid', '欄位 ' . $field['key'] . ' ' . $why );
		if ( 'boolean' === $field['type'] ) {
			$format = explode( '|', (string) $field['format'] );
			if ( in_array( $value, [ true, 1, '1', 'true' ], true ) || $format[0] === $value ) {
				return $format[0];
			}
			if ( in_array( $value, [ false, 0, '0', 'false' ], true ) || ( '' !== $value && ( $format[1] ?? '' ) === $value ) ) {
				return $format[1] ?? '';
			}
			return $bad( '要是 true 或 false。' );
		}
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return $bad( 'number' === $field['type'] ? '要是數字。' : '要是文字。' );
		}
		$text = is_string( $value ) ? $value : self::number_text( $value );
		if ( self::is_structure( $text ) || YSOpenFieldRules::is_secret( (string) $field['key'], $text ) ) {
			return $bad( '不能寫成陣列、JSON、序列化資料或金鑰。' );
		}
		switch ( $field['type'] ) {
			case 'text':
			case 'textarea':
			case 'wysiwyg':
				$max = (int) ( YSModuleFieldDecl::schema_for( $field['type'] )['maxLength'] ?? 0 );
				return mb_strlen( $text ) > $max ? $bad( '最多 ' . $max . ' 字。' ) : $text;
			case 'number':
				return '' === $text || 1 === preg_match( '/^-?\d+(?:\.\d+)?$/D', $text ) ? $text : $bad( '要是數字。' );
			case 'select':
				$keys = array_map( 'strval', array_keys( $field['options'] ) );
				return '' === $text || in_array( $text, $keys, true ) ? $text : $bad( '只能是 ' . implode( '、', array_slice( $keys, 0, 20 ) ) . ' 其中一個。' );
			case 'date':
				$date = '' === $text ? false : \DateTimeImmutable::createFromFormat( '!Y-m-d', $text );
				if ( '' !== $text && ( false === $date || $date->format( 'Y-m-d' ) !== $text ) ) {
					return $bad( '要是 YYYY-MM-DD 的日期。' );
				}
				return false === $date ? '' : $date->format( (string) $field['format'] );
			case 'url':
				return '' === $text || 1 === preg_match( self::URL, $text ) ? $text : $bad( '要是 http(s)://、/ 開頭的站內路徑、mailto: 或 tel:。' );
			case 'image':
				return '' === $text || ( ctype_digit( $text ) && (int) $text > 0 ) ? $text : $bad( '要是媒體庫的附件 ID（整數）。' );
		}
		return $bad( '現有的值是陣列或整包資料，只能讀。' );
	}

	/**
	 * 照 $format 存的日期 → YYYY-MM-DD；對不上回空字串。
	 */
	public static function to_iso( string $value, string $format ): string {
		if ( ! isset( self::DATES[ $format ] ) ) {
			return '';
		}
		$date = \DateTimeImmutable::createFromFormat( '!' . $format, $value );
		// 再轉回去比對：不存在的日子（02-30）、少一位數的寫法都不算。
		return false !== $date && $date->format( $format ) === $value ? $date->format( 'Y-m-d' ) : '';
	}

	/**
	 * 數字轉成字串（不用科學記號）。
	 *
	 * @param int|float $number 數字。
	 */
	private static function number_text( $number ): string {
		$text = (string) $number;
		return false === stripos( $text, 'e' ) ? $text : rtrim( rtrim( number_format( (float) $number, 10, '.', '' ), '0' ), '.' );
	}
}
