<?php
/**
 * 特價期間有沒有寫錯：所有會寫特價期間的工具（改價、改規格、新增商品、批次、檔案匯入）都用這一個檢查，開核准單之前就擋。
 *
 * YS CART 看不懂的日期會當成沒有填：開始日寫錯，特價就立刻生效；結束日寫錯，特價就不會結束。
 * 這次沒有送日期的不看：網站上原本的日期再奇怪，改別的欄位都要照常能改。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartSalePeriod {

	/** 欄位 => [ 名稱, 寫錯會怎樣 ]。 */
	private const FIELDS = [
		'sale_price_from' => [ '特價開始', '特價就會立刻生效' ],
		'sale_price_to'   => [ '特價結束', '特價就不會結束' ],
	];

	/**
	 * 工具送的日期有沒有問題：寫法、先後。
	 *
	 * @param array<string, mixed> $set   這次送的（null、空字串＝清掉那個日期；沒送的鍵不要放）。
	 * @param string               $whose 誰的（接在訊息前面，例如「商品的」）。
	 * @param array<string, mixed> $now   網站上的（更新時給）。
	 */
	public static function problem( array $set, string $whose, array $now = [] ): ?\WP_Error {
		foreach ( self::FIELDS as $key => [ $label, $then ] ) {
			$day = $set[ $key ] ?? '';
			if ( '' !== $day && ! YSCartEnv::valid_date( $day ) ) {
				return new \WP_Error( 'ys_mcp_yscart_sale_dates', "{$whose}{$label}（{$key}）「" . YSCartForm::scalar( $day ) . "」不是 YYYY-MM-DD 的日期（例如 2027-02-01）。YS CART 看不懂的日期會當成沒有填，{$then}。請改好再送；不要這個日期就給 null。" );
			}
		}
		$late = self::reversed( $set, $now );
		return '' === $late ? null : new \WP_Error( 'ys_mcp_yscart_sale_dates', "{$whose}{$late}。請兩個日期都給再送；不要其中一個就給 null。" );
	}

	/**
	 * 開始比結束晚的說明；沒有問題回空字串。只送一邊時，拿網站上的另一邊來比（網站上的不是日期就不比）。
	 *
	 * @param array<string, mixed> $set 這次要寫的。
	 * @param array<string, mixed> $now 網站上的（更新時給）。
	 */
	public static function reversed( array $set, array $now = [] ): string {
		$days = [];
		$sent = false;
		foreach ( array_keys( self::FIELDS ) as $key ) {
			$mine = array_key_exists( $key, $set );
			$day  = substr( YSCartForm::scalar( $mine ? $set[ $key ] : $now[ $key ] ?? '' ), 0, 10 );
			if ( YSCartEnv::valid_date( $day ) ) {
				$sent   = $sent || $mine;
				$days[] = [ $day, $mine ];
			}
		}
		if ( ! $sent || 2 !== count( $days ) || $days[0][0] <= $days[1][0] ) {
			return '';
		}
		if ( ! $days[0][1] ) {
			$text = /* translators: 1: 開始日期 2: 結束日期 */ __( '網站上原本的特價開始 %1$s 比特價結束 %2$s 晚，特價不會生效', 'ys-mcp' );
		} elseif ( ! $days[1][1] ) {
			$text = /* translators: 1: 開始日期 2: 結束日期 */ __( '特價開始 %1$s 比網站上原本的特價結束 %2$s 晚，特價不會生效', 'ys-mcp' );
		} else {
			$text = /* translators: 1: 開始日期 2: 結束日期 */ __( '特價開始 %1$s 比特價結束 %2$s 晚，特價不會生效', 'ys-mcp' );
		}
		return sprintf( $text, $days[0][0], $days[1][0] );
	}
}
