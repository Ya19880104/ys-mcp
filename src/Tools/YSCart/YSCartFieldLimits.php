<?php
/**
 * 後台表單欄位的限制（1.5.0）：選項、數字範圍、長度、格式。送出前先擋
 *
 * 這些限制寫在後台表單的 HTML 上（min、max、maxlength、type=email…），在後台填時由瀏覽器擋；直接送出不會擋，
 * YS CART 有的欄位存檔時也不再檢查（例如 PayUni 的繳費天數、分期手續費），所以在這裡擋，核准的人看到的就是會存的值。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartFieldLimits {

	/**
	 * 這個值合不合後台欄位的限制（純函式）。合的話回 null，不合回原因。
	 *
	 * @param array<string, mixed> $m     YSCartSettingsFields::meta() 或 YSCartFormMemo 的一筆：label、kind、names（選項值 => 名稱）、locked、min、max、step、maxlength、input、required。
	 * @param mixed                $value 新值。
	 * @param mixed                $old   現在的值（被鎖住的選項本來就勾著的不擋）。
	 */
	public static function error( array $m, $value, $old = null ): ?string {
		$label = '「' . $m['label'] . '」';
		$names = (array) ( $m['names'] ?? [] );
		switch ( $m['kind'] ) {
			case 'checkbox':
				return null === self::on_off( $value ) ? $label . '要是 true（開）或 false（關）。' : null;
			case 'checkbox_group':
			case 'select_multiple':
				return self::many_error( $m, $label, (array) $value, array_map( [ YSCartForm::class, 'scalar' ], (array) $old ) );
			case 'list':
			case 'select_list':
				$list = array_values( (array) $value );
				foreach ( $list as $i => $one ) {
					$why = self::one_error( $m, $label . '第 ' . ( $i + 1 ) . ' 筆', $one, 'select_list' === $m['kind'], $names );
					if ( null !== $why ) {
						return $why;
					}
				}
				return [] === $list ? $label . '至少要有一筆。' : null;
			case 'select':
			case 'radio':
				return is_array( $value ) ? $label . '只能選一個。' : ( self::one_error( $m, $label, $value, true, $names ) ?? self::locked_error( $m, YSCartForm::scalar( $value ), [ YSCartForm::scalar( $old ) ], '選' ) );
		}
		return is_array( $value ) ? null : self::one_error( $m, $label, $value, false, $names );
	}

	/**
	 * 勾選清單與多選（純函式）：每一個都要在選項裡；被鎖住的不能新勾（本來就勾著的不擋）。
	 *
	 * @param array<string, mixed> $m     一筆。
	 * @param string               $label 「名稱」。
	 * @param array<int, mixed>    $value 要勾的值。
	 * @param string[]             $old   現在勾著的值。
	 */
	private static function many_error( array $m, string $label, array $value, array $old ): ?string {
		$names = (array) ( $m['names'] ?? [] );
		if ( [] === $value && ! empty( $m['required'] ) ) {
			return $label . '至少要選一個。';
		}
		foreach ( array_map( [ YSCartForm::class, 'scalar' ], $value ) as $one ) {
			if ( [] !== $names && ! isset( $names[ $one ] ) ) {
				return $label . '沒有「' . $one . '」這個選項。可以選的：' . self::listed( $names ) . '。';
			}
			$why = self::locked_error( $m, $one, $old, '打開' );
			if ( null !== $why ) {
				return $why;
			}
		}
		return null;
	}

	/**
	 * 這個選項在後台是不能選的狀態嗎（純函式）；本來就選著的不擋。
	 *
	 * @param array<string, mixed> $m    一筆。
	 * @param string               $one  選項值。
	 * @param string[]             $old  現在選著的值。
	 * @param string               $verb 打開｜選。
	 */
	private static function locked_error( array $m, string $one, array $old, string $verb ): ?string {
		$why = in_array( $one, $old, true ) ? null : ( $m['locked'][ $one ] ?? null );
		return null === $why ? null : '「' . ( $m['names'][ $one ] ?? $one ) . '」現在不能' . $verb . ( '' !== $why ? '：' . rtrim( $why, '。' ) : '' ) . '。';
	}

	/**
	 * 一個值（純函式）。
	 *
	 * @param array<string, mixed>  $m      一筆。
	 * @param string                $label  「名稱」。
	 * @param mixed                 $value  值。
	 * @param bool                  $choice 是不是要從選項裡選。
	 * @param array<string, string> $names  選項值 => 名稱。
	 */
	private static function one_error( array $m, string $label, $value, bool $choice, array $names ): ?string {
		$text = YSCartForm::scalar( $value );
		if ( $choice ) {
			return [] !== $names && ! isset( $names[ $text ] ) ? $label . '沒有「' . $text . '」這個選項。可以選的：' . self::listed( $names ) . '。' : null;
		}
		return self::text_error( $m, $label, trim( $text ) );
	}

	/**
	 * 文字、數字、日期、網址類欄位的限制（純函式）。
	 *
	 * @param array<string, mixed> $m     一筆。
	 * @param string               $label 「名稱」。
	 * @param string               $text  新值。
	 */
	private static function text_error( array $m, string $label, string $text ): ?string {
		if ( '' === $text ) {
			return empty( $m['required'] ) ? null : $label . '不能空白。';
		}
		if ( isset( $m['maxlength'] ) && mb_strlen( $text ) > (int) $m['maxlength'] ) {
			return $label . '最多 ' . (int) $m['maxlength'] . ' 個字，收到 ' . mb_strlen( $text ) . ' 個字。';
		}
		// 後台欄位的 pattern 是 JS 的正則；PCRE 看不懂的寫法 preg_match() 回 false，不擋，交給 YS CART 檢查。
		if ( isset( $m['pattern'] ) && 0 === @preg_match( '~^(?:' . str_replace( '~', '\~', (string) $m['pattern'] ) . ')$~uD', $text ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$rule = 1 === preg_match( '/^\^?(?:\\\\d|\[0-9\])\{(\d+)\}\$?$/', (string) $m['pattern'], $n ) ? "，要是 {$n[1]} 個數字" : '，要符合 ' . $m['pattern'];
			return $label . '格式不對' . ( isset( $m['format'] ) ? '：' . rtrim( (string) $m['format'], '。' ) : $rule ) . '。';
		}
		$input = (string) ( $m['input'] ?? '' );
		if ( 'number' === $input ) {
			return self::number_error( $m, $label, $text );
		}
		$form = [
			'email'          => [ '/^[^\s@]+@[^\s@]+\.[^\s@]+$/D', '電子信箱' ],
			'url'            => [ '#^https?://[^\s"\'<>]+$#iD', '完整網址（http:// 或 https:// 開頭）' ],
			'color'          => [ '/^#[0-9a-f]{6}$/iD', '六碼色碼（例如 #112233）' ],
			'time'           => [ '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/D', '時間（例如 16:30）' ],
			'date'           => [ '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/D', '日期（例如 2027-01-31）' ],
			'datetime-local' => [ '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])T([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/D', '日期加時間（例如 2027-01-31T16:30）' ],
		][ $input ] ?? null;
		$ok = null === $form || ( 1 === preg_match( $form[0], $text ) && ( 'email' !== $input || false !== is_email( $text ) ) ); // YS CART 存信箱前會過濾，寫錯的會變成空白。
		return $ok ? null : $label . '要是' . $form[1] . '。';
	}

	/**
	 * 數字欄位的限制（純函式）。
	 *
	 * @param array<string, mixed> $m     一筆。
	 * @param string               $label 「名稱」。
	 * @param string               $text  新值。
	 */
	private static function number_error( array $m, string $label, string $text ): ?string {
		if ( 1 !== preg_match( '/^-?(\d{1,18}(\.\d{1,10})?|\.\d{1,10})$/D', $text ) ) {
			return $label . '要是數字。';
		}
		$n   = (float) $text;
		$min = is_numeric( $m['min'] ?? null ) ? (float) $m['min'] : null;
		$max = is_numeric( $m['max'] ?? null ) ? (float) $m['max'] : null;
		if ( ( null !== $min && $n < $min ) || ( null !== $max && $n > $max ) ) {
			$say = static fn( float $v ): string => YSCartForm::scalar( $v );
			return $label . '要' . ( null === $max || $max > 1e12 ? '在 ' . $say( (float) $min ) . ' 以上' : ( null === $min ? '在 ' . $say( $max ) . ' 以下' : '在 ' . $say( $min ) . '～' . $say( $max ) . ' 之間' ) ) . '。';
		}
		$step = strtolower( (string) ( $m['step'] ?? '1' ) );
		if ( 'any' !== $step && is_numeric( $step ) && (float) $step > 0 ) {
			$times = ( $n - (float) $min ) / (float) $step;
			if ( abs( $times - round( $times ) ) > 1e-6 ) {
				return $label . ( 1.0 === (float) $step ? '要是整數。' : '的間隔是 ' . $step . '。' );
			}
		}
		return null;
	}

	/**
	 * 開或關（純函式）；看不懂的值回 null，不當成關。
	 *
	 * @param mixed $value 值。
	 */
	public static function on_off( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		$text = is_int( $value ) || is_string( $value ) ? strtolower( trim( (string) $value ) ) : '';
		return in_array( $text, [ '1', 'true', 'yes', 'on' ], true ) ? true : ( in_array( $text, [ '0', 'false', 'no', 'off' ], true ) ? false : null );
	}

	/**
	 * 選項列成一句（最多 20 個）。
	 *
	 * @param array<string, string> $names 選項值 => 名稱。
	 */
	private static function listed( array $names ): string {
		$out = [];
		foreach ( array_slice( $names, 0, 20, true ) as $value => $label ) {
			$out[] = '' === (string) $label || (string) $value === $label ? (string) $value : $value . '（' . $label . '）';
		}
		return implode( '、', $out ) . ( count( $names ) > 20 ? '…共 ' . count( $names ) . ' 個' : '' );
	}
}
