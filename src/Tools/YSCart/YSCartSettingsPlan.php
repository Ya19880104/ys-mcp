<?php
/**
 * 改設定的內容對不對（1.5.0）：送核准前先擋，核准的人看到的就是能存的
 *
 * 欄位在不在、能不能改、選項與範圍、清單有沒有整組給、要刪的列是不是讀到的那一列。
 * 核准前用 YSCartFormMemo（上次讀到的欄位說明）檢查，送出前 YSCartSettingsForm 用當下的表單再檢查一次（field_error() 共用）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartSettingsPlan {

	/** 一次最多刪幾列。 */
	private const MAX_REMOVE = 20;

	/**
	 * 整理成要送出的內容（純函式）：跟現在一樣的欄位拿掉。
	 *
	 * @param string               $key      區塊代碼。
	 * @param bool                 $blank    是不是新增一筆（空白表單，不用 expected）。
	 * @param array<string, mixed> $changes  欄位名 → 新值。
	 * @param array<string, mixed> $expected 欄位名 → 讀到的值。
	 * @param array<int, mixed>    $remove   要刪的列 { row, content }。
	 * @param array<string, mixed> $memo     YSCartFormMemo::recall() 的結果。
	 * @param string[]             $hosts    本站主機名稱（YSCartSettingsGuard::hosts()）。
	 * @return array{changes: array<string, mixed>, expected: array<string, mixed>, remove: array<int, array{row: string, content: string}>}|\WP_Error
	 */
	public static function make( string $key, bool $blank, array $changes, array $expected, array $remove, array $memo, array $hosts ) {
		$remove   = self::removals( $remove, $memo['rows'] );
		$expected = $blank ? [] : array_filter( $expected, static fn( $name ): bool => isset( $memo['fields'][ $name ] ) || null === YSCartSettingsFields::find( $memo['new'], (string) $name ), ARRAY_FILTER_USE_KEY );
		if ( is_wp_error( $remove ) ) {
			return $remove;
		}
		$unknown = array_diff_key( $expected, $memo['fields'] );
		$missing = [];
		$out     = [];
		foreach ( $changes as $name => $value ) {
			$name = (string) $name;
			$own  = $memo['fields'][ $name ] ?? null;
			$m    = $own ?? YSCartSettingsFields::find( $memo['new'], $name );
			if ( null === $m ) {
				$unknown[ $name ] = true;
				continue;
			}
			$value = YSCartSettingsFields::csv( $m, $value );
			$need  = null !== $own && ! $blank;
			if ( $need && ! isset( $m['why'] ) && ! array_key_exists( $name, $expected ) ) {
				$missing[] = $name;
				continue;
			}
			$old = $need ? ( $expected[ $name ] ?? null ) : null;
			$bad = self::field_error( $m, $value, $old ) ?? self::row_error( $name, null === $own, $remove );
			if ( null !== $bad ) {
				return $bad;
			}
			$why = YSCartSettingsGuard::error( $key, $name, $value, $hosts );
			if ( null !== $why ) {
				return new \WP_Error( 'ys_mcp_yscart_bad_value', $why );
			}
			if ( ! $need || ! YSCartSettingsFields::same( $m, $old, $value ) ) {
				$out[ $name ] = $value;
			}
		}
		if ( [] !== $unknown ) {
			return new \WP_Error( 'ys_mcp_yscart_field_missing', '這個區塊沒有這些欄位：' . implode( '、', array_slice( array_map( 'strval', array_keys( $unknown ) ), 0, 10 ) ) . '。欄位名用 yscart-settings-get 讀到的 name。' );
		}
		if ( [] !== $missing ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'expected 少了這些欄位的現值（從 yscart-settings-get 回傳的 value 抄過來）：' . implode( '、', array_slice( $missing, 0, 10 ) ) . '。' );
		}
		$less = self::not_given( $blank, $out, $memo );
		if ( [] !== $less ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '新增的這一筆還少了：' . implode( '、', $less ) . '。' );
		}
		$rule = (array) YSCartSettingsMap::rule( $key );
		$bad  = YSCartOnlyWhen::error( $key, $out, $memo['fields'] ) ?? YSCartGoesTogether::error( $key, $out, $memo['fields'], array_keys( $changes ) ) ?? YSCartAppForms::error( $key, $out, $memo ) ?? self::lists_error( (array) ( $rule['lists'] ?? [] ), $changes, $expected, $memo['fields'] ) ?? self::last_error( (array) ( $rule['last'] ?? [] ), $out, $memo['fields'] );
		if ( null !== $bad ) {
			return $bad;
		}
		return [] !== $out || [] !== $remove
			? [
				'changes'  => $out,
				'expected' => $expected,
				'remove'   => $remove,
			]
			: new \WP_Error( 'ys_mcp_invalid_input', '這些欄位現在就是這個值，不用改。' );
	}

	/**
	 * 一個欄位能不能改成這個值（純函式）；可以回 null。
	 *
	 * @param array<string, mixed> $m     欄位說明（YSCartFormMemo 或當下的表單）。
	 * @param mixed                $value 新值。
	 * @param mixed                $old   現在的值。
	 */
	public static function field_error( array $m, $value, $old ): ?\WP_Error {
		if ( isset( $m['why'] ) ) {
			$code = [
				YSCartSettingsFields::WHY_SECRET     => 'ys_mcp_yscart_secret_field',
				YSCartSettingsFields::WHY_CREDENTIAL => 'ys_mcp_yscart_credential_field',
			][ $m['why'] ] ?? 'ys_mcp_yscart_field_not_allowed';
			return new \WP_Error( $code, "「{$m['label']}」不能經 MCP 改。{$m['why']}" );
		}
		if ( 'order' === $m['kind'] && ( ! is_array( $value ) || ! YSCartForm::same_value( $old, $value ) ) ) {
			return new \WP_Error( 'ys_mcp_yscart_bad_value', "「{$m['label']}」要剛好是現在的這幾個，只換順序：" . implode( '、', (array) $old ) . '。' );
		}
		$why = YSCartFieldLimits::error( $m, $value, $old );
		return null === $why ? null : new \WP_Error( 'ys_mcp_yscart_bad_value', $why );
	}

	/**
	 * 新增時少給了哪些一定要填的欄位（純函式）：新的一筆、新的每一列；後台有預先填好的不算。
	 *
	 * @param bool                 $blank   是不是新增一筆。
	 * @param array<string, mixed> $changes 要送出的欄位。
	 * @param array<string, mixed> $memo    YSCartFormMemo::recall() 的結果。
	 * @return string[] 「名稱」（欄位名）。
	 */
	private static function not_given( bool $blank, array $changes, array $memo ): array {
		$empty = static fn( array $m ): bool => ! empty( $m['required'] ) && ! isset( $m['why'] ) && in_array( $m['value'] ?? '', [ '', null, [] ], true );
		$out   = [];
		foreach ( $blank ? array_diff_key( array_filter( $memo['fields'], $empty ), $changes ) : [] as $name => $m ) {
			$out[ $name ] = '「' . $m['label'] . '」（' . $name . '）';
		}
		foreach ( array_keys( $changes ) as $name ) {
			if ( isset( $memo['fields'][ $name ] ) || 1 !== preg_match( YSCartSettingsForm::NEW_ROW, (string) $name, $hit ) ) {
				continue;
			}
			foreach ( array_filter( $memo['new'], $empty ) as $m ) {
				if ( 1 === preg_match( '/^' . preg_quote( $hit[1], '/' ) . '\[__[^\[\]]+__\]((?:\[[^\[\]]*\])+)$/', (string) $m['name'], $cell ) && ! array_key_exists( $hit[0] . $cell[1], $changes ) ) {
					$out[ $hit[0] . $cell[1] ] = '「' . $m['label'] . '」（' . $hit[0] . $cell[1] . '）';
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * 一列一列的欄位（純函式）：新的一列編號要對；同一列不能又改又刪。
	 *
	 * @param string                                        $name   欄位名。
	 * @param bool                                          $new    是不是新的一列。
	 * @param array<int, array{row: string, content: string}> $remove 要刪的列。
	 */
	private static function row_error( string $name, bool $new, array $remove ): ?\WP_Error {
		if ( $new && 1 !== preg_match( YSCartSettingsForm::NEW_ROW, $name ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "「{$name}」現在沒有這一列。要新增一列，編號請寫 new1（第二列 new2）。" );
		}
		foreach ( $remove as $one ) {
			if ( 0 === strpos( $name, $one['row'] . '[' ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "「{$one['row']}」不能同時改又刪掉。" );
			}
		}
		return null;
	}

	/**
	 * 要刪的列（純函式）：一定要是讀到的那一列，內容也要一樣。
	 *
	 * @param array<int, mixed>     $remove 輸入。
	 * @param array<string, string> $rows   可以刪掉的列 => 內容的 md5。
	 * @return array<int, array{row: string, content: string}>|\WP_Error
	 */
	private static function removals( array $remove, array $rows ) {
		$out = [];
		foreach ( $remove as $one ) {
			$row  = is_array( $one ) ? trim( (string) ( $one['row'] ?? '' ) ) : '';
			$text = is_array( $one ) ? (string) ( $one['content'] ?? '' ) : '';
			if ( ! isset( $rows[ $row ] ) ) {
				return new \WP_Error( 'ys_mcp_yscart_field_missing', "沒有「{$row}」這一列可以刪" . ( [] === $rows ? '，這個區塊沒有可以刪的列。' : '。有的是：' . implode( '、', array_slice( array_keys( $rows ), 0, 20 ) ) . '。' ) );
			}
			if ( md5( $text ) !== $rows[ $row ] ) {
				return new \WP_Error( 'ys_mcp_yscart_content_changed', "要刪的「{$row}」，content 跟讀到的不同。請照 yscart-settings-get 回傳的 rows 原樣抄。" );
			}
			$out[ $row ] = [
				'row'     => $row,
				'content' => $text,
			];
		}
		return count( $out ) <= self::MAX_REMOVE ? array_values( $out ) : new \WP_Error( 'ys_mcp_invalid_input', '一次最多刪 ' . self::MAX_REMOVE . ' 列。' );
	}

	/**
	 * 第幾筆配第幾筆的清單（純函式）：同一組的筆數要一樣；加一筆、少一筆要整組一起給。
	 *
	 * @param array<int, string[]>                $groups   YSCartSettingsMap 的 lists。
	 * @param array<string, mixed>                $changes  新值。
	 * @param array<string, mixed>                $expected 現值。
	 * @param array<string, array<string, mixed>> $fields   欄位說明。
	 */
	private static function lists_error( array $groups, array $changes, array $expected, array $fields ): ?\WP_Error {
		foreach ( $groups as $group ) {
			$group = array_values( array_filter( $group, static fn( string $name ): bool => isset( $fields[ $name ] ) ) );
			$given = array_intersect_key( $changes, array_flip( $group ) );
			$label = static fn( array $names ): string => implode( '、', array_map( static fn( string $name ): string => '「' . $fields[ $name ]['label'] . '」（' . $name . '）', $names ) );
			$sizes = array_map( static fn( $value ): int => count( (array) $value ), $given );
			if ( count( array_unique( $sizes ) ) > 1 ) {
				return new \WP_Error( 'ys_mcp_yscart_bad_value', '這幾個清單是第幾筆配第幾筆，筆數要一樣：' . $label( array_keys( $given ) ) . '。' );
			}
			$first = array_key_first( $given );
			$less  = null !== $first && count( (array) ( $expected[ $first ] ?? [] ) ) !== $sizes[ $first ] ? array_diff( $group, array_keys( $given ) ) : [];
			if ( [] !== $less ) {
				return new \WP_Error( 'ys_mcp_yscart_bad_value', '加一筆或少一筆時，這一組要一起給，還少：' . $label( array_values( $less ) ) . '。' );
			}
		}
		return null;
	}

	/**
	 * 清單最後一筆填的數字不會生效時先擋下（純函式）：購物金階梯最後一階勾著「無限制」，YS CART 存檔不看那一階的上限，
	 * 核准單卻會寫成改成新的上限。反過來關掉「無限制」、上限還是 0，存好又會變回無限制。
	 *
	 * @param array<string, string>               $last    清單欄位 => 勾選欄位（YSCartSettingsMap 的 last）。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param array<string, array<string, mixed>> $fields  欄位說明（要有那個勾選欄位現在的值）。
	 */
	private static function last_error( array $last, array $changes, array $fields ): ?\WP_Error {
		foreach ( $last as $name => $switch ) {
			$list = array_values( (array) ( $changes[ $name ] ?? ( $fields[ $name ]['value'] ?? [] ) ) );
			$on   = YSCartFieldLimits::on_off( $changes[ $switch ] ?? ( $fields[ $switch ]['value'] ?? false ) );
			if ( isset( $changes[ $switch ] ) && false === $on && [] !== $list && (float) end( $list ) <= 0 ) {
				return new \WP_Error( 'ys_mcp_yscart_bad_value', "關掉「{$fields[ $switch ]['label']}」時，請在同一次把「{$fields[ $name ]['label']}」（{$name}）最後一筆填成大於 0 的數字：0 就是不限，存好又會變回「{$fields[ $switch ]['label']}」。" );
			}
			if ( isset( $changes[ $name ] ) && [] !== $list && true === $on && (float) end( $list ) > 0 ) {
				return new \WP_Error( 'ys_mcp_yscart_bad_value', "「{$fields[ $name ]['label']}」最後一筆勾著「{$fields[ $switch ]['label']}」，填的數字不會生效。要用這個數字，請在同一次把 {$switch} 改成 false；要維持「{$fields[ $switch ]['label']}」，最後一筆填 0。" );
			}
		}
		return null;
	}
}
