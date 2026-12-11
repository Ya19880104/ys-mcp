<?php
/**
 * elementor 工具包：檢查一個元件資料來源設定時用的小工具（1.4.0，YSElementorDataSources 用）
 *
 * 拿設定值（字串、清單、repeater 項目）、問元件自己的選單有沒有某個值、收集錯誤（{ id, path, code, message }）。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

defined( 'ABSPATH' ) || exit;

final class YSElementorDataSourceCheck {

	/** @var string 元件類型。 */
	private string $widget;

	/** @var array<string, mixed> 設定。 */
	private array $settings;

	/** @var string 元素 ID。 */
	private string $id;

	/** @var array<string, mixed> 元件的控制項。 */
	private array $controls;

	/** @var array<int, array<string, mixed>> 錯誤。 */
	private array $errors = [];

	/** @var array<string, array<string, string>> 攤平過的選單（設定 => 值 => 標籤）。 */
	private array $options = [];

	/**
	 * @param string               $widget   元件類型。
	 * @param array<string, mixed> $settings 設定。
	 * @param string               $id       元素 ID。
	 * @param array<string, mixed> $controls 元件的控制項（沒註冊時空陣列）。
	 */
	public function __construct( string $widget, array $settings, string $id, array $controls ) {
		$this->widget   = $widget;
		$this->settings = $settings;
		$this->id       = $id;
		$this->controls = $controls;
	}

	/**
	 * 原始值。
	 *
	 * @param string $key 設定。
	 * @return mixed
	 */
	public function get( string $key ) {
		return $this->settings[ $key ] ?? null;
	}

	/**
	 * 文字值（去頭尾空白）；沒有或空白時回 $default（JetEngine 沒設定時用元件預設值）。
	 *
	 * @param string $key     設定。
	 * @param string $default 預設值。
	 */
	public function text( string $key, string $default = '' ): string {
		$value = self::str( $this->settings[ $key ] ?? '' );
		return '' === $value ? $default : $value;
	}

	/**
	 * repeater 的項目（只留物件，索引從 0 起）。
	 *
	 * @param string $key 設定。
	 * @return array<int, array<string, mixed>>
	 */
	public function items( string $key ): array {
		$value = $this->settings[ $key ] ?? null;
		return is_array( $value ) ? array_values( array_filter( $value, 'is_array' ) ) : [];
	}

	/**
	 * 元件的這個選單有沒有選項。
	 *
	 * @param string $key 設定。
	 */
	public function has_options( string $key ): bool {
		return [] !== $this->options( $key );
	}

	/**
	 * 值在不在元件的這個選單裡。
	 *
	 * @param string $key   設定。
	 * @param string $value 值。
	 */
	public function in_options( string $key, string $value ): bool {
		return array_key_exists( $value, $this->options( $key ) );
	}

	/**
	 * 加一個錯誤。
	 *
	 * @param string $path    設定（repeater 的寫成 posts_query[0].meta_query_key）。
	 * @param string $code    錯誤代碼。
	 * @param string $message 說明。
	 */
	public function add( string $path, string $code, string $message ): void {
		$this->errors[] = [
			'id'      => $this->id,
			'path'    => $path,
			'code'    => $code,
			'message' => $this->widget . '：' . $message,
		];
	}

	/**
	 * 收集到的錯誤。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * 純量轉字串（去頭尾空白）；不是純量回空字串。
	 *
	 * @param mixed $value 值。
	 */
	public static function str( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * 字串或字串清單 → 非空字串清單。
	 *
	 * @param mixed $value 值。
	 * @return string[]
	 */
	public static function strs( $value ): array {
		$list = is_array( $value ) ? $value : [ $value ];
		return array_values( array_filter( array_map( [ self::class, 'str' ], $list ), static fn( string $s ): bool => '' !== $s ) );
	}

	/**
	 * 空值：null、空字串、空陣列，或裡面全是空值的陣列（repeater 項目的 _id 不算）。
	 *
	 * @param mixed $value 值。
	 * @param int   $depth 深度。
	 */
	public static function blank( $value, int $depth = 0 ): bool {
		if ( null === $value || ( is_scalar( $value ) && '' === trim( (string) $value ) ) ) {
			return true;
		}
		if ( ! is_array( $value ) || $depth > 8 ) {
			return false;
		}
		foreach ( $value as $key => $item ) {
			if ( '_id' !== $key && ! self::blank( $item, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 攤平過的選單。
	 *
	 * @param string $key 設定。
	 * @return array<string, string>
	 */
	private function options( string $key ): array {
		if ( ! isset( $this->options[ $key ] ) ) {
			$control               = $this->controls[ $key ] ?? null;
			$this->options[ $key ] = is_array( $control ) ? YSElementorDynamicFields::flatten_options( $control ) : [];
		}
		return $this->options[ $key ];
	}
}
