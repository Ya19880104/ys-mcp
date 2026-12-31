<?php
/**
 * 優惠「套用溫層」寫什麼（1.6.0）
 *
 * 裝了多溫層的店，折扣、優惠券、加價購、購物金活動可以只在幾個溫層套用（資料表 apply_layer_keys，沒有指定是 NULL）。
 * 存的是代號，名稱要問 YS CART 的溫層清單；沒有開多溫層、格式不對時，YS CART 一律不套用這個優惠，核准單要說。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionLayers {

	/** 後台表單的欄位名。 */
	public const FIELD = 'ys_layer_keys[]';

	/** YS CART 收的代號寫法（YSLayerTargetingGate::KEY_PATTERN）。 */
	private const KEY = '/^[a-z0-9_]{1,64}$/D';

	/**
	 * 資料表存的 → 代號清單：沒有指定是空的；格式不對的原樣放一個、前面加問號，才看得出有設、又不會當成代號。
	 *
	 * @param mixed $raw 資料表的值。
	 * @return string[]
	 */
	public static function keys( $raw ): array {
		if ( null === $raw ) {
			return [];
		}
		$ask  = [ '\YangSheep\Ecommerce\Services\Discount\YSLayerTargetingGate', 'decode' ];
		$keys = is_callable( $ask ) ? $ask( $raw ) : null;
		return is_array( $keys ) && [] !== $keys ? $keys : [ '?' . YSCartForm::scalar( $raw ) ];
	}

	/**
	 * 代號 => 名稱；停用的、移除的註明，格式不對的照實說。
	 *
	 * @param string[] $keys keys() 的結果。
	 * @return array<string, string>
	 */
	public static function names( array $keys ): array {
		$catalog = self::catalog();
		$all     = array_column( $catalog['partitions'], null, 'key' );
		$out     = [];
		foreach ( $keys as $key ) {
			$one = $all[ $key ] ?? null;
			if ( 1 !== preg_match( self::KEY, $key ) ) {
				$out[ $key ] = __( '（格式不對）', 'ys-mcp' );
			} elseif ( null !== $one ) {
				$out[ $key ] = empty( $one['enabled'] ) ? sprintf( /* translators: %s: 溫層的名稱 */ __( '%s（已停用）', 'ys-mcp' ), $one['title'] ) : $one['title'];
			} else {
				$out[ $key ] = ! empty( $catalog['authoritative'] ) ? sprintf( /* translators: %s: 溫層的代號 */ __( '%s（已移除）', 'ys-mcp' ), $key ) : $key;
			}
		}
		return $out;
	}

	/**
	 * 核准單上「套用溫層」那一列的內容；沒有指定回空字串。
	 *
	 * @param array<string, mixed> $m 欄位說明（YSCartPromotionRow::fields() 的）；沒有這一欄是空的。
	 */
	public static function text( array $m ): string {
		$keys = (array) ( $m['value'] ?? [] );
		if ( [] === $keys ) {
			return '';
		}
		if ( [] !== preg_grep( self::KEY, $keys, PREG_GREP_INVERT ) ) {
			return __( '指定溫層的資料格式不對，目前不會套用', 'ys-mcp' );
		}
		$catalog = self::catalog();
		$note    = 'off' === $catalog['state'] ? "\n" . __( '目前沒有開多溫層，指定了溫層的優惠不會套用', 'ys-mcp' ) : ( empty( $catalog['authoritative'] ) ? "\n" . __( '這次讀不到溫層的名稱，先寫代號', 'ys-mcp' ) : '' );
		$names   = implode( __( '、', 'ys-mcp' ), array_map( static fn( string $key ): string => (string) ( $m['names'][ $key ] ?? $key ), $keys ) );
		return sprintf( /* translators: %s: 溫層的名稱 */ __( '只在這些溫層套用：%s', 'ys-mcp' ), $names ) . $note;
	}

	/**
	 * YS CART 的溫層清單（唯讀）；問不到當成讀不到。
	 *
	 * @return array{state: string, authoritative: bool, partitions: array<int, array<string, mixed>>}
	 */
	private static function catalog(): array {
		$ask = [ '\YangSheep\Ecommerce\Services\Cart\YSConfiguredPartitionCatalog', 'read' ];
		return ( is_callable( $ask ) ? (array) $ask() : [] ) + [ 'state' => 'unavailable', 'authoritative' => false, 'partitions' => [] ];
	}
}
