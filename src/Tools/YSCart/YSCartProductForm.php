<?php
/**
 * 送出後台的商品表單（新增、編輯）：所有會存一件商品的工具都從這裡送。
 *
 * - 送出前比對狀態：YS CART 匯入商品會存 archived、active 這些狀態，商品表單的下拉沒有，送出去會變成第一個選項（已發佈），商品就開始賣。
 * - 存完把簡短描述的格式保住（YSCartShortDescription）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\Ecommerce\Models\YSProduct;

defined( 'ABSPATH' ) || exit;

final class YSCartProductForm {

	/**
	 * 送出商品表單。
	 *
	 * @param YSCartAdminSession   $session 工作階段。
	 * @param int                  $id      商品 ID；0＝新增（存成草稿）。
	 * @param array<string, mixed> $sent    這次要改的表單欄位（只看有沒有簡短描述、狀態）。
	 * @param callable             $mutate  function ( YSCartForm $form ): true|\WP_Error。
	 * @return array<string, mixed>|\WP_Error YSCartFormOps::submit_form() 的結果，多一個 short：簡短描述沒有保住的說明（空字串＝沒事）。
	 */
	public static function submit( YSCartAdminSession $session, int $id, array $sent, callable $mutate ) {
		// 要改簡短描述的，確定存好了才補寫；沒有要改的，不管回什麼都看一次（內容沒變就什麼都不做）。
		$asked  = isset( $sent[ YSCartShortDescription::FIELD ] );
		$before = null;
		$res    = YSCartFormOps::submit_form(
			$session,
			$id > 0 ? YSCartProductTools::edit_path( $id ) : 'admin.php?page=' . YSCartEnv::PAGE_PRODUCTS . '&action=new',
			YSCartProductTools::MATCH,
			static function ( YSCartForm $form ) use ( $id, $sent, $mutate, &$before ) {
				// 表單開好之後才讀原文：讀到的就是這次會被存回去的那一份。
				$now = $id > 0 ? YSCartProductTools::fresh_product( $id ) : null;
				$bad = null === $now || isset( $sent['status'] ) ? null : self::status_changed( $id, (string) ( $now->status ?? '' ), $form );
				if ( null !== $bad ) {
					return $bad;
				}
				$before = $now;
				return $mutate( $form );
			},
			$id > 0 ? null : [ 'save_draft', '1' ]
		);
		if ( is_wp_error( $res ) ) {
			// 送出後連線中斷也可能已經存了。
			$lost = null === $before || $asked ? '' : YSCartShortDescription::keep( $id, $before, [] );
			return '' === $lost ? $res : new \WP_Error( $res->get_error_code(), $res->get_error_message() . $lost, $res->get_error_data() );
		}
		$res['short'] = $asked && ! YSCartProductTools::created_ok( $res['query'] ) ? '' : YSCartShortDescription::keep( $id > 0 ? $id : (int) ( $res['query']['id'] ?? 0 ), $before, $sent );
		return $res;
	}

	/**
	 * 後台商品表單的狀態下拉有沒有這個狀態；沒有的，表單存一次就變成已發佈。
	 *
	 * @param string $status 網站上的狀態。
	 */
	public static function has_status( string $status ): bool {
		return ! is_callable( [ YSProduct::class, 'get_status_labels' ] ) || ( 'trash' !== $status && isset( YSProduct::get_status_labels()[ $status ] ) );
	}

	/**
	 * 說明為什麼不能存（後面由呼叫端接怎麼辦）。
	 *
	 * @param string $status 網站上的狀態。
	 */
	public static function status_text( string $status ): string {
		return sprintf( /* translators: %s: 商品狀態代碼 */ __( '狀態是「%s」，YS CART 的商品表單沒有這個選項，存檔會變成已發佈（顧客就買得到），所以沒有存。', 'ys-mcp' ), $status );
	}

	/**
	 * 開核准單之前先看：這件商品的狀態商品表單有沒有（垃圾桶裡的由各工具自己說明）。
	 *
	 * @param int $id 商品 ID。
	 */
	public static function status_problem( int $id ): ?\WP_Error {
		$status = (string) ( YSCartProductTools::fresh_product( $id )->status ?? '' );
		return in_array( $status, [ '', 'trash' ], true ) || self::has_status( $status )
			? null
			: new \WP_Error( 'ys_mcp_yscart_status_unknown', "商品 #{$id} 的" . self::status_text( $status ) . '請先用 yscart-product-status-update 改成草稿或已發佈，再改這件商品。' );
	}

	/**
	 * 表單上的狀態跟資料庫不同：送出去就會改到狀態。
	 *
	 * @param int        $id     商品 ID。
	 * @param string     $status 資料庫裡的狀態。
	 * @param YSCartForm $form   剛開好、還沒改的表單。
	 */
	private static function status_changed( int $id, string $status, YSCartForm $form ): ?\WP_Error {
		if ( ! $form->has( 'status' ) || $status === (string) $form->value( 'status' ) ) {
			return null;
		}
		return self::status_problem( $id )
			?? new \WP_Error( 'ys_mcp_yscart_content_changed', "商品 #{$id} 的狀態剛剛被改成「{$status}」，後台打開的商品表單還是改之前的，送出去會把它換回來，所以沒有存。請用 yscart-product-get 重讀後再送。" );
	}
}
