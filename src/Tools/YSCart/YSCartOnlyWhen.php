<?php
/**
 * 要另一個欄位選了什麼才會存的設定（1.5.0）
 *
 * YS CART 有些欄位只在旁邊的選擇是某個值時才存（購物金的階梯上限要「折抵條件」是最低金額、生日禮的提前天數要「生日前 N 天」），
 * 不是的話整格略過，也不會說。總表的 only 寫出是哪些欄位；讀取時就先說明，送核准前與送出前都先擋下。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartOnlyWhen {

	/**
	 * 這一欄（或這一列）要哪一欄選了什麼才會存；沒有這種限制回 null。
	 *
	 * @param string $key  區塊代碼。
	 * @param string $name 欄位名。
	 * @return array{0: string, 1: string, 2: string}|null [ 那一欄, 要選的值, 總表寫的是哪一欄或哪一種列 ]
	 */
	public static function rule( string $key, string $name ): ?array {
		foreach ( (array) ( ( (array) YSCartSettingsMap::rule( $key ) )['only'] ?? [] ) as $own => [ $field, $need ] ) {
			$hit = [];
			if ( '/' === $own[0] ? 1 === preg_match( $own, $name, $hit ) : ( $name === $own || 0 === strpos( $name, $own . '[' ) ) ) {
				return [ str_replace( '$1', (string) ( $hit[1] ?? '' ), $field ), $need, $own ];
			}
		}
		return null;
	}

	/**
	 * 決定存不存的是哪幾欄：送核准前的檢查要知道它們現在的值（YSCartFormMemo 記下來）。
	 *
	 * @param string   $key   區塊代碼。
	 * @param string[] $names 這一頁的欄位名。
	 * @return string[]
	 */
	public static function switches( string $key, array $names ): array {
		$out = array_column( (array) ( ( (array) YSCartSettingsMap::rule( $key ) )['only'] ?? [] ), 0 );
		foreach ( [] === $out ? [] : $names as $name ) {
			$out[] = (string) ( self::rule( $key, (string) $name )[0] ?? '' );
		}
		return array_values( array_unique( array_filter( $out ) ) );
	}

	/**
	 * 讀取時先說：現在這樣改了也不會存的欄位，加一句說明（純函式）。
	 *
	 * @param string                              $key  區塊代碼。
	 * @param array<string, array<string, mixed>> $meta YSCartSettingsFields::meta() 的資料。
	 * @return array<string, array<string, mixed>>
	 */
	public static function noted( string $key, array $meta ): array {
		foreach ( $meta as $name => $m ) {
			$why = self::missing( $key, (string) $name, [], $meta );
			if ( '' !== $why ) {
				$meta[ $name ]['note'] = ltrim( ( $m['note'] ?? '' ) . ' ' . $why );
			}
		}
		return $meta;
	}

	/**
	 * 要改的欄位裡，有沒有這樣送出去不會存的（純函式）；清空也一樣，YS CART 會略過、原來的值留著。
	 *
	 * @param string                              $key     區塊代碼。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param array<string, array<string, mixed>> $fields  欄位說明（要有決定存不存的那一欄現在的值）。
	 */
	public static function error( string $key, array $changes, array $fields ): ?\WP_Error {
		foreach ( array_keys( $changes ) as $name ) {
			$why = self::missing( $key, (string) $name, $changes, $fields );
			if ( '' === $why ) {
				continue;
			}
			[ $field, $need, $own ] = self::rule( $key, (string) $name );
			$row  = YSCartSettingsMap::row_names( $key )[ $own ] ?? '';
			$what = '' !== $row ? "「{$row}」的列" : '「' . ( $fields[ $name ]['label'] ?? $name ) . '」';
			$how  = [
				'checkbox'       => "把 {$field} 改成 true",
				'checkbox_group' => "把 {$need} 加進 {$field}",
			][ $fields[ $field ]['kind'] ?? '' ] ?? "把 {$field} 改成 {$need}";
			return new \WP_Error( 'ys_mcp_yscart_bad_value', "{$what}{$why}要用它，請在同一次{$how}；不是的話，這一欄就不要改。" );
		}
		return null;
	}

	/**
	 * 差在哪裡（純函式）；會存、或看不出來的回空字串。
	 *
	 * @param string                              $key     區塊代碼。
	 * @param string                              $name    欄位名。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 */
	private static function missing( string $key, string $name, array $changes, array $fields ): string {
		[ $field, $need ] = self::rule( $key, $name ) ?? [ '', '' ];
		$m                = $fields[ $field ] ?? null;
		$have             = $changes[ $field ] ?? ( $m['value'] ?? null );
		if ( null === $m || null === $have ) {
			return '';
		}
		$say = static fn( string $value ): string => '「' . ( $m['names'][ $value ] ?? $value ) . '」';
		$is  = array_key_exists( $field, $changes ) ? '這次送的' : '現在';
		if ( 'checkbox' === ( $m['kind'] ?? '' ) ) {
			return true === YSCartFieldLimits::on_off( $have ) ? '' : "要「{$m['label']}」打開才會存，{$is}是關的。";
		}
		if ( is_array( $have ) ) {
			return in_array( $need, array_map( 'strval', $have ), true ) ? '' : "要「{$m['label']}」勾了" . $say( $need ) . "才會存，{$is}沒有勾。";
		}
		return (string) $have === $need ? '' : "要「{$m['label']}」是" . $say( $need ) . "才會存，{$is}是" . $say( (string) $have ) . '。';
	}
}
