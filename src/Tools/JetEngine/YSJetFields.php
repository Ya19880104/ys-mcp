<?php
/**
 * JetEngine 工具包：欄位（CCT、選項頁、meta box 共用）。
 *
 * - 欄位定義整理給 AI 看（describe）。
 * - 寫入前驗證，並轉成「JetEngine 後台表單送出的格式」（prepare）：之後一律交給 JetEngine 自己的儲存流程
 *   （CCT：Item_Handler::update_item；選項頁：Jet_Engine_Options_Page_Factory::update_options），由它照欄位設定過濾與轉換。
 * - 讀取時附圖片網址（media_refs）、核准預覽的顯示（display）、讀回比對（same）。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Tools\JetEngine;

use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Security\YSShortcodeGuard;

defined( 'ABSPATH' ) || exit;

/**
 * 欄位工具。
 */
final class YSJetFields {

	/** CCT 的系統欄位：不能用 fields 寫（狀態用 status）。 */
	public const SERVICE_FIELDS = [ '_ID', 'cct_status', 'cct_author_id', 'cct_created', 'cct_modified', 'cct_single_post_id', 'cct_slug' ];

	/** 這個外掛能寫的欄位類型（其他類型唯讀，例：map、taxonomy）。 */
	public const WRITABLE_TYPES = [ 'text', 'textarea', 'wysiwyg', 'number', 'date', 'time', 'datetime-local', 'datetime', 'switcher', 'checkbox', 'checkbox-raw', 'radio', 'select', 'colorpicker', 'iconpicker', 'media', 'gallery', 'posts', 'repeater' ];

	/** repeater 最多幾項。 */
	public const MAX_REPEATER_ITEMS = 100;

	/** gallery 最多幾張。 */
	public const MAX_GALLERY = 50;

	/** 多選最多幾個值。 */
	public const MAX_MULTI = 100;

	/** repeater 最多幾層。 */
	public const MAX_DEPTH = 3;

	/** 欄位定義最多列幾個選項。 */
	public const MAX_OPTIONS_SHOWN = 100;

	/** @var array<string, string> 欄位路徑 => 目前存的 HTML（wysiwyg 給 YSHtmlGuard 比新舊；沒有就當全新內容）。 */
	private static array $html_old = [];

	/** @var array<string, mixed> 1.4.0 第五次審查 F1：欄位路徑 => 目前存的值（wysiwyg、repeater 以外的欄位；給短代碼檢查比新舊）。 */
	private static array $value_old = [];

	/** @var string[] 這次 prepare 收集到的 HTML 與短代碼警告（舊內容本來就有的，照收）。 */
	private static array $html_warnings = [];

	/**
	 * 開始一次寫入前驗證：記下目前存的值（給 wysiwyg 比新舊），清掉上次的警告。
	 *
	 * @param array<string, array<string, mixed>> $fields 欄位名 => 欄位設定。
	 * @param array<string, mixed>                $values 欄位名 => 目前存的值（JetEngine 的存法：repeater 是 item-N）。
	 */
	public static function html_begin( array $fields, array $values ): void {
		self::$html_old      = [];
		self::$value_old     = [];
		self::$html_warnings = [];
		foreach ( $fields as $name => $field ) {
			if ( array_key_exists( (string) $name, $values ) ) {
				self::collect_html( $field, $values[ (string) $name ], (string) $name, 0 );
			}
		}
	}

	/**
	 * 這次 prepare 收集到的 HTML 警告。
	 *
	 * @return string[]
	 */
	public static function html_warnings(): array {
		return array_values( array_unique( self::$html_warnings ) );
	}

	/**
	 * 把目前存的 wysiwyg 值照 prepare() 的路徑（name、name[0].child）記下來。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 目前存的值。
	 * @param string               $path  路徑。
	 * @param int                  $depth repeater 層數。
	 */
	private static function collect_html( array $field, $value, string $path, int $depth ): void {
		$type = (string) ( $field['type'] ?? '' );
		if ( 'wysiwyg' === $type && is_string( $value ) ) {
			self::$html_old[ $path ] = $value;
			return;
		}
		if ( 'repeater' !== $type ) {
			self::$value_old[ $path ] = $value;
			return;
		}
		if ( ! is_array( $value ) || $depth >= self::MAX_DEPTH ) {
			return;
		}
		$children = self::children( $field );
		foreach ( array_values( $value ) as $i => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			foreach ( $children as $name => $child ) {
				if ( array_key_exists( $name, $item ) ) {
					self::collect_html( $child, $item[ $name ], $path . '[' . $i . '].' . $name, $depth + 1 );
				}
			}
		}
	}

	/**
	 * 資料欄位（排除 tab／accordion／endpoint 版面元素、html、系統欄位）：欄位名 => 欄位設定。
	 *
	 * @param array<int|string, mixed> $raw JetEngine 存的欄位設定（CCT 的 Factory::$fields、選項頁的 $meta_box）。
	 * @return array<string, array<string, mixed>>
	 */
	public static function data_fields( array $raw ): array {
		$out = [];
		foreach ( $raw as $field ) {
			if ( ! is_array( $field ) || empty( $field['name'] ) || ! is_string( $field['name'] ) ) {
				continue;
			}
			$object_type = (string) ( $field['object_type'] ?? 'field' );
			if ( '' !== $object_type && 'field' !== $object_type ) {
				continue;
			}
			$type = (string) ( $field['type'] ?? '' );
			if ( '' === $type || 'html' === $type || in_array( $field['name'], self::SERVICE_FIELDS, true ) ) {
				continue;
			}
			$out[ $field['name'] ] = $field;
		}
		return $out;
	}

	/**
	 * repeater 的子欄位：欄位名 => 欄位設定（同 Jet_Engine_Repeater_Utils::get_child_fields，另外排除 html）。
	 *
	 * @param array<string, mixed> $field repeater 欄位。
	 * @return array<string, array<string, mixed>>
	 */
	public static function children( array $field ): array {
		$raw = [];
		if ( ! empty( $field['fields'] ) && is_array( $field['fields'] ) ) {
			$raw = $field['fields'];
		} elseif ( ! empty( $field['repeater-fields'] ) && is_array( $field['repeater-fields'] ) ) {
			$raw = $field['repeater-fields'];
		}
		$out = [];
		foreach ( $raw as $child ) {
			if ( ! is_array( $child ) || empty( $child['name'] ) || ! is_string( $child['name'] ) ) {
				continue;
			}
			if ( 'html' === (string) ( $child['type'] ?? '' ) ) {
				continue;
			}
			$out[ $child['name'] ] = $child;
		}
		return $out;
	}

	/**
	 * 這個欄位能不能用本外掛寫入。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param int                  $depth repeater 層數（最外層 0）。
	 */
	public static function writable( array $field, int $depth = 0 ): bool {
		$type = (string) ( $field['type'] ?? '' );
		if ( ! in_array( $type, self::WRITABLE_TYPES, true ) || self::timestamp_time( $field ) ) {
			return false;
		}
		if ( 'repeater' === $type ) {
			if ( $depth >= self::MAX_DEPTH - 1 ) {
				return false;
			}
			foreach ( self::children( $field ) as $child ) {
				if ( ! self::writable( $child, $depth + 1 ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * 欄位定義（給 AI 看）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param int                  $depth repeater 層數。
	 * @return array<string, mixed>
	 */
	public static function describe( array $field, int $depth = 0 ): array {
		$type = (string) ( $field['type'] ?? 'text' );
		$out  = [
			'name'     => (string) $field['name'],
			'title'    => self::title( $field ),
			'type'     => $type,
			'required' => self::truthy( $field['is_required'] ?? false ),
			'writable' => self::writable( $field, $depth ),
		];
		if ( ! empty( $field['description'] ) && is_string( $field['description'] ) ) {
			$out['description'] = mb_substr( wp_strip_all_tags( $field['description'] ), 0, 300 );
		}
		switch ( $type ) {
			case 'media':
			case 'gallery':
				$out['value_format'] = self::value_format( $field );
				$out['input']        = 'media' === $type ? '附件 ID（整數）' : '附件 ID 陣列';
				break;
			case 'select':
			case 'radio':
			case 'checkbox':
			case 'checkbox-raw':
				$options = self::options( $field );
				if ( null === $options ) {
					$out['options_note'] = '選項是動態來源，寫入時不檢查選項值。';
				} else {
					$list = [];
					foreach ( array_slice( $options, 0, self::MAX_OPTIONS_SHOWN, true ) as $key => $label ) {
						$list[] = [
							'key'   => (string) $key,
							'label' => (string) $label,
						];
					}
					$out['options'] = $list;
				}
				if ( 'select' === $type ) {
					$out['multiple'] = self::truthy( $field['is_multiple'] ?? false );
				}
				if ( 'select' !== $type ) {
					$out['allow_custom'] = self::truthy( $field['allow_custom'] ?? false );
				}
				break;
			case 'number':
				foreach ( [ 'min_value' => 'min', 'max_value' => 'max', 'step_value' => 'step' ] as $key => $as ) {
					if ( isset( $field[ $key ] ) && '' !== $field[ $key ] && is_numeric( $field[ $key ] ) ) {
						$out[ $as ] = $field[ $key ] + 0;
					}
				}
				break;
			case 'text':
			case 'textarea':
				if ( ! empty( $field['max_length'] ) ) {
					$out['max_length'] = absint( $field['max_length'] );
				}
				if ( 'text' === $type && self::is_url_field( $field ) ) {
					$out['url'] = true;
				}
				break;
			case 'date':
			case 'datetime':
			case 'datetime-local':
				$out['is_timestamp'] = self::truthy( $field['is_timestamp'] ?? false );
				break;
			case 'posts':
				$out['multiple']  = self::truthy( $field['is_multiple'] ?? false );
				$out['post_type'] = self::post_types( $field );
				break;
			case 'repeater':
				$children = [];
				foreach ( self::children( $field ) as $child ) {
					$children[] = self::describe( $child, $depth + 1 );
				}
				$out['fields'] = $children;
				break;
		}
		$format = self::input_hint( $field );
		if ( '' !== $format ) {
			$out['input'] = $format;
		}
		if ( ! $out['writable'] ) {
			$out['note'] = self::timestamp_time( $field )
				? self::TIMESTAMP_TIME_NOTE
				: '這個欄位類型不能用本外掛寫入，請到 JetEngine 後台改。';
		}
		return $out;
	}

	/** 存時間戳的時間欄位不能寫的說明。 */
	private const TIMESTAMP_TIME_NOTE = '時間欄位設成存時間戳（is_timestamp）：JetEngine 會把「HH:MM」轉成當天的時間戳，存進去的日期不可預期，不能用這個工具寫，請到 JetEngine 後台改。';

	/**
	 * 設成存時間戳的時間欄位（time + is_timestamp）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 */
	public static function timestamp_time( array $field ): bool {
		return 'time' === (string) ( $field['type'] ?? '' ) && self::truthy( $field['is_timestamp'] ?? false );
	}

	/**
	 * 寫入時要給的格式（給 AI 看的一句話）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 */
	private static function input_hint( array $field ): string {
		switch ( (string) ( $field['type'] ?? '' ) ) {
			case 'text':
				return self::is_url_field( $field ) ? '網址字串（http(s):// 開頭或 / 開頭的站內路徑；空字串＝清空）' : '字串';
			case 'textarea':
				return '純文字字串（不能有 <）';
			case 'wysiwyg':
				return 'HTML 字串（不收 on* 屬性、script、iframe、javascript: 網址這類不安全的 HTML）';
			case 'number':
				return '數字';
			case 'date':
				return "'YYYY-MM-DD'";
			case 'time':
				return "'HH:MM'";
			case 'datetime':
			case 'datetime-local':
				return "'YYYY-MM-DDTHH:MM'";
			case 'switcher':
				return 'true／false';
			case 'checkbox':
			case 'checkbox-raw':
				return '選中的 key 陣列';
			case 'select':
				return self::truthy( $field['is_multiple'] ?? false ) ? '選項 key 陣列' : '選項 key';
			case 'radio':
				return '選項 key';
			case 'colorpicker':
				return "'#RRGGBB' 或 rgba()";
			case 'iconpicker':
				return '圖示 class 字串';
			case 'posts':
				return self::truthy( $field['is_multiple'] ?? false ) ? '文章 ID 陣列' : '文章 ID';
			case 'repeater':
				return '物件陣列（整份取代；每個物件放子欄位）';
		}
		return '';
	}

	/**
	 * 欄位標題。
	 *
	 * @param array<string, mixed> $field 欄位。
	 */
	public static function title( array $field ): string {
		foreach ( [ 'title', 'label' ] as $key ) {
			if ( ! empty( $field[ $key ] ) && is_string( $field[ $key ] ) ) {
				return $field[ $key ];
			}
		}
		return (string) ( $field['name'] ?? '' );
	}

	/**
	 * media／gallery 的存法：id（預設）、url、both。
	 *
	 * @param array<string, mixed> $field 欄位。
	 */
	public static function value_format( array $field ): string {
		$format = (string) ( $field['value_format'] ?? '' );
		return in_array( $format, [ 'id', 'url', 'both' ], true ) ? $format : 'id';
	}

	/**
	 * 欄位的選項：key => 顯示文字。取不到（動態來源，例：詞彙表、Query）回 null＝寫入時不檢查選項值。
	 * 走 JetEngine 自己的選項來源 filter（jet-engine/meta-fields/field-options）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @return array<string, string>|null
	 */
	public static function options( array $field ): ?array {
		$raw = apply_filters( 'jet-engine/meta-fields/field-options', [], $field, null );
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$map = [];
		foreach ( $raw as $key => $option ) {
			if ( is_array( $option ) && array_key_exists( 'key', $option ) ) {
				$key   = $option['key'];
				$label = $option['value'] ?? $key;
			} elseif ( is_scalar( $option ) ) {
				$label = $option;
			} else {
				continue;
			}
			if ( ! is_scalar( $key ) || '' === (string) $key ) {
				continue;
			}
			$map[ (string) $key ] = is_scalar( $label ) ? (string) $label : (string) $key;
		}
		return [] === $map ? null : $map;
	}

	/**
	 * 這個文字欄位是不是網址（欄位名含 url、link、href、website，或標題含「網址」「連結」）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 */
	public static function is_url_field( array $field ): bool {
		$name  = (string) ( $field['name'] ?? '' );
		$title = self::title( $field );
		return 1 === preg_match( '/(^|[-_])(url|link|href|website)([-_]|$)/i', $name )
			|| 1 === preg_match( '/(網址|連結|链接|\burl\b|\blink\b)/iu', $title );
	}

	/**
	 * 寫入前驗證，並轉成 JetEngine 後台表單送出的格式。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value AI 給的值。
	 * @param string               $path  欄位路徑（錯誤訊息用），例：slide[0].slide-image。
	 * @param int                  $depth repeater 層數。
	 * @return mixed|\WP_Error
	 */
	public static function prepare( array $field, $value, string $path, int $depth = 0 ) {
		$out  = self::prepare_value( $field, $value, $path, $depth );
		$type = (string) ( $field['type'] ?? 'text' );
		if ( is_wp_error( $out ) || 'repeater' === $type || 'wysiwyg' === $type ) {
			// repeater 的子欄位各自經過這裡；wysiwyg 在 prepare_text() 交給 YSHtmlGuard（含短代碼檢查）。
			return $out;
		}
		// 1.4.0 第五次審查 F1：text、textarea 與其他存字串的欄位（iconpicker、可自訂值的 radio／checkbox、選項值…）也不收會讀資料的短代碼：
		// 選項頁、CCT 的值會被 JetEngine 動態欄位、巨集、Elementor 動態標籤原樣輸出，前台照樣執行短代碼。
		// 跟同一路徑目前存的值比（YSShortcodeGuard 的新舊規則）：新的拒收（ys_mcp_data_shortcode），舊的照收並警告。
		// checkbox 的值存成「選項 => 'true'」，可自訂值的選項本身就是顯示的文字：鍵也一起看。
		$checked = YSShortcodeGuard::check_value( self::scan_form( $out ), array_key_exists( $path, self::$value_old ) ? self::scan_form( self::$value_old[ $path ] ) : null, $path );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		foreach ( $checked as $warning ) {
			self::$html_warnings[] = (string) $warning;
		}
		return $out;
	}

	/**
	 * 短代碼檢查看的樣子：陣列連鍵一起（{ v: 值, k: [鍵…] }），其他原樣。
	 *
	 * @param mixed $value 值。
	 * @return mixed
	 */
	private static function scan_form( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		return [
			'v' => $value,
			'k' => array_map( 'strval', array_keys( $value ) ),
		];
	}

	/**
	 * 驗證並轉成後台表單送出的格式（不含短代碼檢查；見 prepare()）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value AI 給的值。
	 * @param string               $path  欄位路徑。
	 * @param int                  $depth repeater 層數。
	 * @return mixed|\WP_Error
	 */
	private static function prepare_value( array $field, $value, string $path, int $depth ) {
		$type = (string) ( $field['type'] ?? 'text' );
		if ( self::timestamp_time( $field ) ) {
			return new \WP_Error( 'ys_mcp_jet_field_unsupported', $path . '：' . self::TIMESTAMP_TIME_NOTE );
		}
		if ( ! self::writable( $field, $depth ) ) {
			return new \WP_Error( 'ys_mcp_jet_field_unsupported', sprintf( '%s：欄位類型「%s」不能用這個工具寫入（請到 JetEngine 後台改）。', $path, $type ) );
		}
		if ( 'switcher' === $type ) {
			return self::prepare_switcher( $value, $path );
		}
		if ( self::is_empty( $value ) ) {
			if ( self::truthy( $field['is_required'] ?? false ) ) {
				return new \WP_Error( 'ys_mcp_jet_required', sprintf( '%s：必填，不能是空的。', $path ) );
			}
			return self::empty_value( $field );
		}
		switch ( $type ) {
			case 'text':
			case 'textarea':
			case 'wysiwyg':
				return self::prepare_text( $field, $value, $path );
			case 'number':
				return self::prepare_number( $field, $value, $path );
			case 'date':
			case 'time':
			case 'datetime':
			case 'datetime-local':
				return self::prepare_date( $type, $value, $path );
			case 'checkbox':
			case 'checkbox-raw':
				return self::prepare_checkbox( $field, $value, $path );
			case 'radio':
				return self::prepare_choice( $field, $value, $path, self::truthy( $field['allow_custom'] ?? false ) );
			case 'select':
				if ( self::truthy( $field['is_multiple'] ?? false ) ) {
					return self::prepare_multi_choice( $field, $value, $path );
				}
				return self::prepare_choice( $field, $value, $path, false );
			case 'colorpicker':
				return self::prepare_color( $value, $path );
			case 'iconpicker':
				if ( ! is_string( $value ) || mb_strlen( $value ) > 200 || 1 === preg_match( '/[<>"]/', $value ) ) {
					return new \WP_Error( 'ys_mcp_jet_invalid_value', sprintf( '%s：要是圖示 class 字串（200 字內，不能有 < > "）。', $path ) );
				}
				return $value;
			case 'media':
				return self::prepare_media( $field, $value, $path );
			case 'gallery':
				return self::prepare_gallery( $field, $value, $path );
			case 'posts':
				return self::prepare_posts( $field, $value, $path );
			case 'repeater':
				return self::prepare_repeater( $field, $value, $path, $depth );
		}
		return new \WP_Error( 'ys_mcp_jet_field_unsupported', sprintf( '%s：欄位類型「%s」不能用這個工具寫入。', $path, $type ) );
	}

	/**
	 * 清空時送的值（跟後台清空欄位後按儲存送出的一樣）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @return mixed
	 */
	private static function empty_value( array $field ) {
		switch ( (string) ( $field['type'] ?? '' ) ) {
			case 'checkbox':
			case 'checkbox-raw':
				return self::checkbox_map( $field, [] );
			case 'repeater':
				return [];
			case 'select':
			case 'posts':
				return self::truthy( $field['is_multiple'] ?? false ) ? [] : '';
		}
		return '';
	}

	/**
	 * switcher：true／false（後台送 'true'／'false' 字串）。
	 *
	 * @param mixed  $value 值。
	 * @param string $path  路徑。
	 * @return string|\WP_Error
	 */
	private static function prepare_switcher( $value, string $path ) {
		if ( null === $value || '' === $value ) {
			return 'false';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( in_array( $value, [ 1, 0, '1', '0', 'true', 'false' ], true ) ) {
			return in_array( $value, [ 1, '1', 'true' ], true ) ? 'true' : 'false';
		}
		return new \WP_Error( 'ys_mcp_jet_invalid_value', sprintf( '%s：要給 true 或 false。', $path ) );
	}

	/**
	 * 文字欄位。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 值。
	 * @param string               $path  路徑。
	 * @return string|\WP_Error
	 */
	private static function prepare_text( array $field, $value, string $path ) {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：要是字串。', $path ) );
		}
		$text  = (string) $value;
		$type  = (string) ( $field['type'] ?? 'text' );
		$limit = ! empty( $field['max_length'] ) ? absint( $field['max_length'] ) : ( 'text' === $type ? 10000 : ( 'textarea' === $type ? 65535 : 200000 ) );
		if ( mb_strlen( $text ) > $limit ) {
			return new \WP_Error( 'ys_mcp_jet_too_long', sprintf( '%s：最多 %d 字（現在 %d 字）。', $path, $limit, mb_strlen( $text ) ) );
		}
		if ( 'wysiwyg' === $type ) {
			// 交給 YS MCP 的 YSHtmlGuard：跟同一路徑的舊值比，新的不安全 HTML 拒收（錯誤碼 ys_mcp_unsafe_html）、舊的只警告。
			$checked = YSHtmlGuard::check_document( $text, self::$html_old[ $path ] ?? '', $path );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
			foreach ( $checked as $warning ) {
				self::$html_warnings[] = (string) $warning;
			}
		} elseif ( false !== strpos( $text, '<' ) ) {
			return new \WP_Error( 'ys_mcp_jet_unsafe_html', sprintf( '%s：這個欄位只收純文字，不能有 <（不收 HTML，避免不安全的標籤）；要排版的內容請用 wysiwyg 欄位。', $path ) );
		} elseif ( YSJetGuard::starts_with_script_url( $text ) ) {
			return new \WP_Error( 'ys_mcp_jet_unsafe_html', sprintf( '%s：不能是 javascript:、vbscript:、data:text/html 這類不安全的網址（含實體編碼或夾空白的寫法）。', $path ) );
		}
		if ( 'text' === $type && self::is_url_field( $field ) && ! self::valid_url( $text ) ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_url', sprintf( '%s：要是完整網址（http:// 或 https:// 開頭）或 / 開頭的站內路徑，不能有空白。', $path ) );
		}
		return $text;
	}

	/**
	 * 數字欄位（照欄位的最小、最大、間隔；間隔是整數時只收整數，跟後台的數字輸入框一樣）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 值。
	 * @param string               $path  路徑。
	 * @return string|\WP_Error
	 */
	private static function prepare_number( array $field, $value, string $path ) {
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}
		if ( is_bool( $value ) || ! is_numeric( $value ) ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：要是數字。', $path ) );
		}
		$num = (float) $value;
		if ( ! is_finite( $num ) ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：要是數字。', $path ) );
		}
		if ( isset( $field['min_value'] ) && '' !== $field['min_value'] && is_numeric( $field['min_value'] ) && $num < (float) $field['min_value'] ) {
			return new \WP_Error( 'ys_mcp_jet_out_of_range', sprintf( '%s：不能小於 %s。', $path, (string) $field['min_value'] ) );
		}
		if ( isset( $field['max_value'] ) && '' !== $field['max_value'] && is_numeric( $field['max_value'] ) && $num > (float) $field['max_value'] ) {
			return new \WP_Error( 'ys_mcp_jet_out_of_range', sprintf( '%s：不能大於 %s。', $path, (string) $field['max_value'] ) );
		}
		$step = isset( $field['step_value'] ) && is_numeric( $field['step_value'] ) && (float) $field['step_value'] > 0 ? (float) $field['step_value'] : 1.0;
		$whole = floor( $step ) === $step;
		if ( $whole && floor( $num ) !== $num ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：要是整數。', $path ) );
		}
		if ( $whole && abs( $num ) < 9.0E15 ) {
			return (string) (int) $num;
		}
		return (string) ( $value + 0 );
	}

	/**
	 * 日期、時間。
	 *
	 * @param string $type  欄位類型。
	 * @param mixed  $value 值。
	 * @param string $path  路徑。
	 * @return string|\WP_Error
	 */
	private static function prepare_date( string $type, $value, string $path ) {
		$value = is_string( $value ) ? trim( $value ) : $value;
		if ( 'time' === $type ) {
			if ( is_string( $value ) && 1 === preg_match( '/^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/', $value ) ) {
				return $value;
			}
			return new \WP_Error( 'ys_mcp_jet_invalid_date', sprintf( "%s：時間格式要是 'HH:MM'（24 小時制）。", $path ) );
		}
		if ( 'date' === $type ) {
			if ( is_string( $value ) && 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				return $value;
			}
			return new \WP_Error( 'ys_mcp_jet_invalid_date', sprintf( "%s：日期格式要是 'YYYY-MM-DD'，而且是存在的日期。", $path ) );
		}
		if ( is_string( $value ) && 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})[T ]([01]\d|2[0-3]):([0-5]\d)$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return $m[1] . '-' . $m[2] . '-' . $m[3] . 'T' . $m[4] . ':' . $m[5];
		}
		return new \WP_Error( 'ys_mcp_jet_invalid_date', sprintf( "%s：日期時間格式要是 'YYYY-MM-DDTHH:MM'。", $path ) );
	}

	/**
	 * checkbox：給選中的 key 陣列，轉成後台送出的「每個選項 => 'true'／'false'」。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 值。
	 * @param string               $path  路徑。
	 * @return array<string, string>|\WP_Error
	 */
	private static function prepare_checkbox( array $field, $value, string $path ) {
		$list = self::scalar_list( $value, $path );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$options = self::options( $field );
		$custom  = self::truthy( $field['allow_custom'] ?? false );
		foreach ( $list as $key ) {
			$bad = self::choice_error( $options, $key, $path, $custom );
			if ( null !== $bad ) {
				return $bad;
			}
		}
		return self::checkbox_map( $field, $list );
	}

	/**
	 * checkbox 的送出格式：已知選項全部列出（沒選的 'false'），選中的 'true'。
	 *
	 * @param array<string, mixed> $field    欄位。
	 * @param array<int, string>   $selected 選中的 key。
	 * @return array<string, string>
	 */
	private static function checkbox_map( array $field, array $selected ): array {
		$map = [];
		foreach ( array_keys( (array) self::options( $field ) ) as $key ) {
			$map[ (string) $key ] = 'false';
		}
		foreach ( $selected as $key ) {
			$map[ $key ] = 'true';
		}
		return $map;
	}

	/**
	 * 單選（select、radio）。
	 *
	 * @param array<string, mixed> $field  欄位。
	 * @param mixed                $value  值。
	 * @param string               $path   路徑。
	 * @param bool                 $custom 允許自訂值。
	 * @return string|\WP_Error
	 */
	private static function prepare_choice( array $field, $value, string $path, bool $custom ) {
		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：要給一個選項的 key（字串）。', $path ) );
		}
		$key = (string) $value;
		$bad = self::choice_error( self::options( $field ), $key, $path, $custom );
		return null !== $bad ? $bad : $key;
	}

	/**
	 * 多選 select。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 值。
	 * @param string               $path  路徑。
	 * @return array<int, string>|\WP_Error
	 */
	private static function prepare_multi_choice( array $field, $value, string $path ) {
		$list = self::scalar_list( $value, $path );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$options = self::options( $field );
		foreach ( $list as $key ) {
			$bad = self::choice_error( $options, $key, $path, false );
			if ( null !== $bad ) {
				return $bad;
			}
		}
		return $list;
	}

	/**
	 * 選項值檢查。
	 *
	 * @param array<string, string>|null $options 選項（null＝不檢查）。
	 * @param string                     $key     值。
	 * @param string                     $path    路徑。
	 * @param bool                       $custom  允許自訂值。
	 */
	private static function choice_error( ?array $options, string $key, string $path, bool $custom ): ?\WP_Error {
		if ( mb_strlen( $key ) > 500 || 1 === preg_match( '/[<>]/', $key ) || YSJetGuard::starts_with_script_url( $key ) ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_option', sprintf( '%s：選項值「%s」不合法（500 字內，不能有 < >）。', $path, mb_substr( $key, 0, 50 ) ) );
		}
		if ( null === $options || $custom || array_key_exists( $key, $options ) ) {
			return null;
		}
		$keys = array_map( 'strval', array_slice( array_keys( $options ), 0, 30 ) );
		return new \WP_Error( 'ys_mcp_jet_invalid_option', sprintf( '%s：「%s」不是這個欄位的選項。可用的 key：%s', $path, mb_substr( $key, 0, 50 ), implode( '、', $keys ) ) );
	}

	/**
	 * 字串陣列（多選、checkbox 用）。
	 *
	 * @param mixed  $value 值。
	 * @param string $path  路徑。
	 * @return array<int, string>|\WP_Error
	 */
	private static function scalar_list( $value, string $path ) {
		$list = is_array( $value ) ? $value : [ $value ];
		if ( ! array_is_list( $list ) || count( $list ) > self::MAX_MULTI ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：要給 key 的陣列（最多 %d 個）。', $path, self::MAX_MULTI ) );
		}
		$out = [];
		foreach ( $list as $item ) {
			if ( ! is_scalar( $item ) || is_bool( $item ) ) {
				return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：陣列裡要是選項 key（字串）。', $path ) );
			}
			$out[] = (string) $item;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * 顏色。
	 *
	 * @param mixed  $value 值。
	 * @param string $path  路徑。
	 * @return string|\WP_Error
	 */
	private static function prepare_color( $value, string $path ) {
		if ( is_string( $value ) ) {
			$value = trim( $value );
			if ( 1 === preg_match( '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $value )
				|| 1 === preg_match( '/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(?:,\s*(?:0|1|0?\.\d+)\s*)?\)$/', $value ) ) {
				return $value;
			}
		}
		return new \WP_Error( 'ys_mcp_jet_invalid_value', sprintf( "%s：顏色要是 '#RRGGBB' 或 rgba(…)。", $path ) );
	}

	/**
	 * 單張圖片：給附件 ID，照欄位存法轉成 id、url 或 {id, url}。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 值。
	 * @param string               $path  路徑。
	 * @return string|array<string, mixed>|\WP_Error
	 */
	private static function prepare_media( array $field, $value, string $path ) {
		$id = self::attachment_id( $value, $path );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$ok = self::image_check( $id, $path );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		switch ( self::value_format( $field ) ) {
			case 'url':
				return (string) wp_get_attachment_url( $id );
			case 'both':
				return [
					'id'  => $id,
					'url' => (string) wp_get_attachment_url( $id ),
				];
		}
		return (string) $id;
	}

	/**
	 * 圖庫：附件 ID 陣列，照欄位存法轉成「1,2,3」、網址逗號串或 [{id, url}]（同後台送出的格式）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 值。
	 * @param string               $path  路徑。
	 * @return string|array<int, array<string, mixed>>|\WP_Error
	 */
	private static function prepare_gallery( array $field, $value, string $path ) {
		if ( is_string( $value ) && false !== strpos( $value, ',' ) ) {
			$value = array_map( 'trim', explode( ',', $value ) );
		}
		$list = is_array( $value ) ? $value : [ $value ];
		if ( ! array_is_list( $list ) || count( $list ) > self::MAX_GALLERY ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：要給附件 ID 陣列（最多 %d 張）。', $path, self::MAX_GALLERY ) );
		}
		$ids = [];
		foreach ( $list as $i => $item ) {
			$id = self::attachment_id( $item, $path . '[' . $i . ']' );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$ok = self::image_check( $id, $path . '[' . $i . ']' );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$ids[] = $id;
		}
		$ids = array_values( array_unique( $ids ) );
		switch ( self::value_format( $field ) ) {
			case 'url':
				return implode( ',', array_map( static fn( int $id ): string => (string) wp_get_attachment_url( $id ), $ids ) );
			case 'both':
				return array_map(
					static fn( int $id ): array => [
						'id'  => $id,
						'url' => (string) wp_get_attachment_url( $id ),
					],
					$ids
				);
		}
		return implode( ',', $ids );
	}

	/**
	 * 文章欄位：文章 ID（多選時陣列）；文章要存在，欄位限定文章類型時要符合。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 值。
	 * @param string               $path  路徑。
	 * @return string|array<int, string>|\WP_Error
	 */
	private static function prepare_posts( array $field, $value, string $path ) {
		$multiple = self::truthy( $field['is_multiple'] ?? false );
		$list     = is_array( $value ) ? $value : [ $value ];
		if ( ! array_is_list( $list ) || count( $list ) > self::MAX_MULTI || ( ! $multiple && count( $list ) > 1 ) ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：%s', $path, $multiple ? '要給文章 ID 陣列。' : '要給一個文章 ID。' ) );
		}
		$types = self::post_types( $field );
		$ids   = [];
		foreach ( $list as $item ) {
			$id   = is_int( $item ) || ( is_string( $item ) && 1 === preg_match( '/^\d+$/', $item ) ) ? (int) $item : 0;
			$post = $id > 0 ? get_post( $id ) : null;
			// 欄位沒限定文章類型時，只收前台看得到的類型（is_post_type_viewable：公開可查詢的類型，加上 page 這類公開的內建類型）。
			$usable = $post
				&& ! in_array( $post->post_status, [ 'trash', 'auto-draft' ], true )
				&& 'attachment' !== $post->post_type
				&& ( [] !== $types ? in_array( $post->post_type, $types, true ) : is_post_type_viewable( $post->post_type ) )
				&& current_user_can( 'read_post', $id );
			if ( ! $usable ) {
				// 不說是找不到、類型不對還是沒權限，免得被拿來探測。
				return new \WP_Error( 'ys_mcp_jet_post_unusable', sprintf( '%s：文章 #%s 不能用。%s', $path, is_scalar( $item ) ? mb_substr( (string) $item, 0, 20 ) : '?', [] !== $types ? sprintf( '這個欄位只收 %s 類型、你看得到的文章。', implode( '、', $types ) ) : '要給前台看得到、你也有權限讀的文章 ID。' ) );
			}
			$ids[] = (string) $id;
		}
		$ids = array_values( array_unique( $ids ) );
		return $multiple ? $ids : $ids[0];
	}

	/**
	 * 文章欄位限定的文章類型（空陣列＝不限）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @return array<int, string>
	 */
	private static function post_types( array $field ): array {
		$raw   = $field['search_post_type'] ?? [];
		$types = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
		$types = array_values( array_filter( array_map( static fn( $t ): string => is_scalar( $t ) ? trim( (string) $t ) : '', $types ) ) );
		return in_array( 'any', $types, true ) ? [] : $types;
	}

	/**
	 * repeater：物件陣列（或以 item-N 為鍵的物件），整份取代；轉成 JetEngine 的 item-0、item-1… 格式。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 值。
	 * @param string               $path  路徑。
	 * @param int                  $depth 層數。
	 * @return array<string, array<string, mixed>>|\WP_Error
	 */
	private static function prepare_repeater( array $field, $value, string $path, int $depth ) {
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：repeater 要給物件陣列，例：[{"子欄位":"值"}]。', $path ) );
		}
		if ( ! array_is_list( $value ) ) {
			// 物件形式一律照 item-N 的數字排序，不看鍵出現的順序：YS MCP 算核准雜湊時會把物件鍵排序，
			// 照出現順序寫入的話，核准後換個順序重送，雜湊一樣、寫進去的順序卻不同。
			$by_number = [];
			foreach ( $value as $key => $item ) {
				if ( 1 !== preg_match( '/^item-(\d{1,9})$/', (string) $key, $m ) ) {
					return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：repeater 要給物件陣列（或以 item-0、item-1… 為鍵的物件），「%s」不是項目鍵。', $path, mb_substr( (string) $key, 0, 40 ) ) );
				}
				$number = (int) $m[1];
				if ( array_key_exists( $number, $by_number ) ) {
					return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：項目鍵「%s」跟另一個鍵的數字重複（item-1 和 item-01 算同一個），順序不明確；請改用陣列，或每個數字只用一次。', $path, mb_substr( (string) $key, 0, 40 ) ) );
				}
				$by_number[ $number ] = $item;
			}
			ksort( $by_number, SORT_NUMERIC );
			$value = array_values( $by_number );
		}
		if ( count( $value ) > self::MAX_REPEATER_ITEMS ) {
			return new \WP_Error( 'ys_mcp_jet_too_many', sprintf( '%s：最多 %d 項。', $path, self::MAX_REPEATER_ITEMS ) );
		}
		$children = self::children( $field );
		$out      = [];
		foreach ( $value as $i => $item ) {
			$item_path = $path . '[' . $i . ']';
			if ( ! is_array( $item ) || ( [] !== $item && array_is_list( $item ) ) ) {
				return new \WP_Error( 'ys_mcp_jet_invalid_type', sprintf( '%s：每一項要是物件（子欄位名 => 值）。', $item_path ) );
			}
			foreach ( array_keys( $item ) as $key ) {
				if ( ! isset( $children[ (string) $key ] ) ) {
					return new \WP_Error( 'ys_mcp_jet_unknown_field', sprintf( '%s：「%s」不是子欄位。可用：%s', $item_path, mb_substr( (string) $key, 0, 40 ), implode( '、', array_keys( $children ) ) ) );
				}
			}
			$row = [];
			foreach ( $children as $name => $child ) {
				$prepared = self::prepare( $child, array_key_exists( $name, $item ) ? $item[ $name ] : null, $item_path . '.' . $name, $depth + 1 );
				if ( is_wp_error( $prepared ) ) {
					return $prepared;
				}
				$row[ $name ] = $prepared;
			}
			$out[ 'item-' . $i ] = $row;
		}
		return $out;
	}

	/**
	 * 附件 ID（也收讀取工具回的 {id, url}）。
	 *
	 * @param mixed  $value 值。
	 * @param string $path  路徑。
	 * @return int|\WP_Error
	 */
	private static function attachment_id( $value, string $path ) {
		if ( is_array( $value ) && array_key_exists( 'id', $value ) ) {
			$value = $value['id'];
		}
		if ( is_string( $value ) && 1 === preg_match( '/^\d+$/', trim( $value ) ) ) {
			$value = (int) trim( $value );
		}
		if ( ! is_int( $value ) || $value <= 0 ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_media', sprintf( '%s：圖片要給媒體庫的附件 ID（正整數）。新圖片先用 YS MCP 的 media-sideload（網址）或 media-upload 上傳拿到 ID；既有圖片用 media-list 找。', $path ) );
		}
		return $value;
	}

	/**
	 * 附件存在而且是圖片。
	 *
	 * @param int    $id   附件 ID。
	 * @param string $path 路徑。
	 * @return true|\WP_Error
	 */
	private static function image_check( int $id, string $path ) {
		$post = get_post( $id );
		// 找不到、不是附件、在回收桶、不是圖片、綁定帳號沒有讀取權限：一律只說「不能用」，不帶檔案類型或文章類型。
		if ( ! $post || 'attachment' !== $post->post_type || 'trash' === $post->post_status || ! wp_attachment_is_image( $id ) || ! current_user_can( 'read_post', $id ) ) {
			return new \WP_Error( 'ys_mcp_jet_media_unusable', sprintf( '%s：附件 #%d 不能用。要給媒體庫裡的圖片 ID（新圖先用 YS MCP 的 media-sideload 或 media-upload 上傳）。', $path, $id ) );
		}
		return true;
	}


	/**
	 * 網址：空字串、http(s) 完整網址、/ 開頭的站內路徑、# 錨點、mailto:、tel:。
	 *
	 * @param string $url 網址。
	 */
	public static function valid_url( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url ) {
			return true;
		}
		if ( strlen( $url ) > 2000 || 1 === preg_match( '/[\s<>"\'\\\\]/u', $url ) || YSJetGuard::unsafe_url( $url ) ) {
			return false;
		}
		if ( '#' === $url[0] ) {
			return true;
		}
		if ( '/' === $url[0] ) {
			return ! isset( $url[1] ) || '/' !== $url[1];
		}
		if ( 1 === preg_match( '/^(mailto|tel):[^\s]+$/i', $url ) ) {
			return true;
		}
		if ( 1 !== preg_match( '#^https?://#i', $url ) ) {
			return false;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) && 1 === preg_match( '/^[\p{L}\p{N}.-]+$/u', $host ) && false !== strpos( $host, '.' );
	}

	/**
	 * 圖片欄位的網址（讀取工具附在 media 裡）：每張一筆 {path, attachment_id, url, thumbnail_url}。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 存的值。
	 * @param string               $path  路徑，例：slide.item-0.slide-image。
	 * @param int                  $depth 層數。
	 * @return array<int, array<string, mixed>>
	 */
	public static function media_refs( array $field, $value, string $path, int $depth = 0 ): array {
		$type = (string) ( $field['type'] ?? '' );
		if ( 'repeater' === $type ) {
			if ( ! is_array( $value ) || $depth >= self::MAX_DEPTH ) {
				return [];
			}
			$out      = [];
			$children = self::children( $field );
			foreach ( $value as $key => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				foreach ( $children as $name => $child ) {
					if ( array_key_exists( $name, $item ) ) {
						$out = array_merge( $out, self::media_refs( $child, $item[ $name ], $path . '.' . $key . '.' . $name, $depth + 1 ) );
					}
				}
			}
			return $out;
		}
		if ( 'media' !== $type && 'gallery' !== $type ) {
			return [];
		}
		$refs = [];
		foreach ( self::media_values( $value ) as $i => $one ) {
			$ref         = self::media_ref( $one );
			$ref['path'] = 'gallery' === $type ? $path . '.' . $i : $path;
			$refs[]      = $ref;
		}
		return $refs;
	}

	/**
	 * 存的圖片值拆成一張一張（id、網址或 {id, url}）。
	 *
	 * @param mixed $value 存的值。
	 * @return array<int, mixed>
	 */
	private static function media_values( $value ): array {
		if ( self::is_empty( $value ) ) {
			return [];
		}
		if ( is_array( $value ) ) {
			if ( array_key_exists( 'id', $value ) || array_key_exists( 'url', $value ) ) {
				return [ $value ];
			}
			return array_values( array_filter( $value, static fn( $v ): bool => ! self::is_empty( $v ) ) );
		}
		if ( is_string( $value ) && false !== strpos( $value, ',' ) ) {
			return array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), static fn( $v ): bool => '' !== $v ) );
		}
		return [ $value ];
	}

	/**
	 * 一張圖片的資訊。
	 *
	 * @param mixed $one id、網址或 {id, url}。
	 * @return array<string, mixed>
	 */
	private static function media_ref( $one ): array {
		$id  = 0;
		$url = '';
		if ( is_array( $one ) ) {
			$id  = isset( $one['id'] ) && is_numeric( $one['id'] ) ? (int) $one['id'] : 0;
			$url = isset( $one['url'] ) && is_string( $one['url'] ) ? $one['url'] : '';
		} elseif ( is_numeric( $one ) ) {
			$id = (int) $one;
		} elseif ( is_string( $one ) ) {
			$url = $one;
			$id  = (int) attachment_url_to_postid( $one );
		}
		$exists = $id > 0 && 'attachment' === get_post_type( $id );
		if ( $exists && '' === $url ) {
			$url = (string) wp_get_attachment_url( $id );
		}
		$thumb = '';
		if ( $exists ) {
			$src   = wp_get_attachment_image_src( $id, 'thumbnail' );
			$thumb = is_array( $src ) && ! empty( $src[0] ) ? (string) $src[0] : $url;
		}
		return [
			'attachment_id' => $id,
			'url'           => $url,
			'thumbnail_url' => '' !== $thumb ? $thumb : $url,
			'exists'        => $exists,
		];
	}

	/**
	 * 核准預覽顯示用的文字。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 存的值（或預期存進去的值）。
	 * @param int                  $limit 最多幾字。
	 */
	public static function display( array $field, $value, int $limit = 1000 ): string {
		$type = (string) ( $field['type'] ?? '' );
		if ( self::is_empty( $value ) ) {
			return __( '（空）', 'ys-mcp' );
		}
		if ( 'media' === $type || 'gallery' === $type ) {
			$parts = [];
			foreach ( self::media_values( $value ) as $one ) {
				$ref     = self::media_ref( $one );
				$parts[] = ( $ref['attachment_id'] > 0 ? '#' . $ref['attachment_id'] . ' ' : '' ) . ( '' !== $ref['thumbnail_url'] ? $ref['thumbnail_url'] : __( '（找不到圖片）', 'ys-mcp' ) );
			}
			return self::cut( implode( __( '、', 'ys-mcp' ), $parts ), $limit );
		}
		if ( 'repeater' === $type && is_array( $value ) ) {
			$lines = [];
			$n     = 0;
			foreach ( $value as $item ) {
				++$n;
				$lines[] = sprintf( /* translators: 1: 第幾項 2: 內容 */ __( '第 %1$s 項：%2$s', 'ys-mcp' ), $n, self::display_item( $field, $item, 300 ) );
			}
			return self::cut( implode( "\n", $lines ), $limit );
		}
		if ( ( 'checkbox' === $type || 'checkbox-raw' === $type ) && is_array( $value ) ) {
			// 兩種存法：選中的 key 陣列（is_array），或「key => 'true'／'false'」。
			$on     = [];
			$is_map = [] === array_filter( $value, static fn( $v ): bool => ! in_array( $v, [ 'true', 'false', true, false ], true ) );
			foreach ( $value as $k => $v ) {
				if ( ! $is_map ) {
					$on[] = is_scalar( $v ) ? (string) $v : '';
				} elseif ( in_array( $v, [ 'true', true ], true ) ) {
					$on[] = (string) $k;
				}
			}
			return [] === $on ? __( '（都沒選）', 'ys-mcp' ) : self::cut( implode( __( '、', 'ys-mcp' ), $on ), $limit );
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			return self::cut( (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), $limit );
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		return self::cut( (string) $value, $limit );
	}

	/**
	 * repeater 一項的顯示：子欄位標題：值；…
	 *
	 * @param array<string, mixed> $field repeater 欄位。
	 * @param mixed                $item  一項的值。
	 * @param int                  $limit 每個子欄位最多幾字。
	 */
	public static function display_item( array $field, $item, int $limit = 300 ): string {
		if ( ! is_array( $item ) ) {
			return __( '（空）', 'ys-mcp' );
		}
		$parts = [];
		foreach ( self::children( $field ) as $name => $child ) {
			$parts[] = sprintf( /* translators: 1: 子欄位標題 2: 值 */ __( '%1$s：%2$s', 'ys-mcp' ), self::title( $child ), self::display( $child, $item[ $name ] ?? null, $limit ) );
		}
		return implode( __( '；', 'ys-mcp' ), $parts );
	}

	/**
	 * 比對用的正規化：純量一律轉字串（資料庫讀回是字串），null／false＝空字串，true＝'1'；陣列保留鍵與順序。
	 *
	 * @param mixed $value 值。
	 * @return mixed
	 */
	public static function canon( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			$out = [];
			foreach ( $value as $key => $item ) {
				$out[ (string) $key ] = self::canon( $item );
			}
			return $out;
		}
		if ( null === $value || false === $value ) {
			return '';
		}
		if ( true === $value ) {
			return '1';
		}
		if ( is_float( $value ) && floor( $value ) === $value && abs( $value ) < 9.0E15 ) {
			return (string) (int) $value;
		}
		return (string) $value;
	}

	/**
	 * 兩個值存起來是不是一樣。
	 *
	 * @param mixed $a 值。
	 * @param mixed $b 值。
	 */
	public static function same( $a, $b ): bool {
		return self::canon( $a ) === self::canon( $b );
	}

	/**
	 * 空值（null、''、空陣列）。
	 *
	 * @param mixed $value 值。
	 */
	public static function is_empty( $value ): bool {
		return null === $value || '' === $value || ( is_array( $value ) && [] === $value );
	}

	/**
	 * JetEngine 設定裡的布林（true、'true'、'1'…）。
	 *
	 * @param mixed $value 值。
	 */
	public static function truthy( $value ): bool {
		return is_bool( $value ) ? $value : filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * 截斷。
	 *
	 * @param string $text  文字。
	 * @param int    $limit 最多幾字。
	 */
	public static function cut( string $text, int $limit ): string {
		return mb_strlen( $text ) > $limit ? mb_substr( $text, 0, $limit - 1 ) . '…' : $text;
	}
}
