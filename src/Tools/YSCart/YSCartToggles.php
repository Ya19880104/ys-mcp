<?php
/**
 * 一個一個的開關（1.5.0）：供應商總開關、通知信開關共用
 *
 * YS CART 的這兩種開關都是「一列一張表單，按一下就反過來」，不是一起存的設定頁：
 * - 送出前先讀現在是開還是關，已經是要的就不按；送出後再讀一次確認。同一個開關不會送兩次。
 * - 一次切好幾個、切到一半失敗時，說清楚哪幾個已經切好。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartToggles {

	/**
	 * 要改的內容對不對（純函式；驗證、預覽、執行前共用）。跟現在一樣的不算。
	 *
	 * @param array<string, array<string, mixed>> $all      代號 => { name, enabled, … }。
	 * @param array<string, mixed>                $changes  代號 → 要變成開還是關。
	 * @param array<string, mixed>                $expected 代號 → 讀到的現值。
	 * @param int                                 $max      一次最多切幾個。
	 * @param string                              $what     這是什麼（供應商、通知信）。
	 * @param string                              $missing  沒有這個代號時的下一步。
	 * @return array<string, bool>|\WP_Error
	 */
	public static function plan( array $all, array $changes, array $expected, int $max, string $what, string $missing ) {
		if ( [] === $all ) {
			return new \WP_Error( 'ys_mcp_yscart_form_missing', "讀不到 YS CART 的{$what}清單，沒有送出。" );
		}
		if ( [] === $changes || count( $changes ) > $max ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "changes 要是「代號 → true／false」，一次 1～{$max} 個。" );
		}
		$out = [];
		foreach ( $changes as $id => $value ) {
			$id = (string) $id;
			if ( ! isset( $all[ $id ] ) ) {
				return new \WP_Error( 'ys_mcp_yscart_field_missing', "沒有「{$id}」這個{$what}。{$missing}" );
			}
			$want = YSCartFieldLimits::on_off( $value );
			$old  = YSCartFieldLimits::on_off( $expected[ $id ] ?? null );
			if ( null === $want || null === $old ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "「{$id}」的 changes 與 expected 都要是 true（開）或 false（關）。" );
			}
			if ( $old !== $all[ $id ]['enabled'] ) {
				return new \WP_Error( 'ys_mcp_yscart_content_changed', "「{$all[ $id ]['name']}」現在是" . ( $all[ $id ]['enabled'] ? '開著' : '關著' ) . '，跟 expected 不同，沒有送出。請重讀後再決定。' );
			}
			if ( $want !== $old ) {
				$out[ $id ] = $want;
			}
		}
		return [] !== $out ? $out : new \WP_Error( 'ys_mcp_invalid_input', '這些開關現在就是這樣，不用改。' );
	}

	/**
	 * 核准單的摘要與列（純函式）。
	 *
	 * @param array<string, array<string, mixed>> $all  代號 => { name, … }。
	 * @param array<string, bool>                 $plan plan() 的結果。
	 * @return array{summary: string, rows: array<int, array<string, string>>}
	 */
	public static function card( array $all, array $plan ): array {
		$rows  = [];
		$parts = [];
		foreach ( $plan as $id => $want ) {
			$rows[]  = [
				'label' => $all[ $id ]['name'],
				'value' => $want ? __( '關 → 開', 'ys-mcp' ) : __( '開 → 關', 'ys-mcp' ),
				'tone'  => 'warning',
			];
			$parts[] = sprintf( $want ? /* translators: %s: 開關的名稱 */ __( '打開「%s」', 'ys-mcp' ) : /* translators: %s: 開關的名稱 */ __( '關閉「%s」', 'ys-mcp' ), $all[ $id ]['name'] );
		}
		$list = implode( __( '、', 'ys-mcp' ), array_slice( $parts, 0, 5 ) );
		return [
			'summary' => count( $parts ) > 5 ? sprintf( /* translators: 1: 前幾個 2: 總共幾個 */ __( '%1$s 等 %2$d 個', 'ys-mcp' ), $list, count( $parts ) ) : $list,
			'rows'    => $rows,
		];
	}

	/**
	 * 一個一個切。
	 *
	 * @param array<string, array<string, mixed>> $all  代號 => { name, … }。
	 * @param array<string, bool>                 $plan plan() 的結果。
	 * @param callable                            $one  function( YSCartAdminSession $s, string $id, bool $want ): string[]|\WP_Error，切一個（press()）。
	 * @param string                              $log  系統日誌的說明。
	 * @return array<string, string[]>|\WP_Error 代號 => YS CART 說的話。
	 */
	public static function run( array $all, array $plan, callable $one, string $log ) {
		$result = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $plan, $one ) {
				$done = [];
				foreach ( $plan as $id => $want ) {
					$said = $one( $s, (string) $id, $want );
					if ( is_wp_error( $said ) ) {
						return [ $done, (string) $id, $said ];
					}
					$done[ $id ] = $said;
				}
				return [ $done, '', null ];
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		[ $done, $failed, $error ] = $result;
		$names                     = [];
		foreach ( array_keys( $done ) as $id ) {
			$names[ $plan[ $id ] ? 'on' : 'off' ][] = (string) $id;
		}
		if ( [] !== $done ) {
			YSCartFormOps::log( $log, $names );
			YSCartPageCache::site( __( '設定|清快取', 'ys-mcp' ) );
		}
		if ( null === $error || [] === $done ) {
			return $error ?? $done;
		}
		return new \WP_Error( $error->get_error_code(), '已經切好的：' . implode( '、', array_map( static fn( $id ): string => '「' . $all[ $id ]['name'] . '」（' . ( $plan[ $id ] ? '打開' : '關閉' ) . '）', array_keys( $done ) ) ) . '。「' . $all[ $failed ]['name'] . '」沒有切好：' . $error->get_error_message() );
	}

	/**
	 * 按一個開關。
	 *
	 * @param YSCartAdminSession   $s     工作階段。
	 * @param string               $path  後台頁。
	 * @param array<string, mixed> $match 這一列的表單。
	 * @param callable             $read  function(): ?bool，現在是開還是關（直接讀資料庫；讀不到回 null）。
	 * @param bool                 $want  要變成開還是關。
	 * @param string               $name  名稱。
	 * @return string[]|\WP_Error YS CART 說的話。
	 */
	public static function press( YSCartAdminSession $s, string $path, array $match, callable $read, bool $want, string $name ) {
		if ( $read() === $want ) {
			return [];
		}
		$res = YSCartFormOps::submit_form(
			$s,
			$path,
			$match,
			static function ( YSCartForm $form ) use ( $read, $want ) {
				$target = $form->value( 'ys_ec_provider_target' ); // YS CART 3.0.6 起，供應商的表單寫明要變成開還是關；其他的一按就反過來，所以送出前再讀一次。
				$ready  = null === $target ? $read() === ! $want : ( $want ? '1' : '0' ) === $target;
				return $ready ? true : new \WP_Error( 'ys_mcp_yscart_content_changed', '開關剛剛被別人切過，這次沒有送出。請重讀後再決定。' );
			}
		);
		$now = $read();
		if ( is_wp_error( $res ) ) {
			if ( 'ys_mcp_yscart_uncertain' === $res->get_error_code() && $now === $want ) {
				return [ '送出後沒有拿到 YS CART 的回應；重讀開關，已經' . ( $want ? '打開' : '關閉' ) . '。' ];
			}
			return 'ys_mcp_yscart_form_missing' === $res->get_error_code() ? new \WP_Error( 'ys_mcp_yscart_form_missing', '後台那一頁上沒有它的開關，不能在這裡切換。' ) : $res;
		}
		if ( null === $now ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', '已經送出，但重讀開關失敗。請先用 yscart-settings-get 讀一次，不要直接再送。' );
		}
		if ( $now !== $want ) {
			return YSCartFormOps::refused( $res['notices'], ( $want ? '打開' : '關閉' ) . '「' . $name . '」', 'YS CART 沒有存成。', '重讀開關，現在還是' . ( $now ? '開著' : '關著' ) . '。' );
		}
		return array_values( array_unique( array_column( array_filter( $res['notices'], static fn( array $n ): bool => 'neutral' !== $n['tone'] ), 'text' ) ) );
	}
}
