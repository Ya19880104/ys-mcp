<?php
/**
 * 商品匯入：圖片（images 與變體的 image）。
 *
 * 每張 { url | attachment_id, alt, title }；第一張是主圖、其餘是相簿（變體只有一張）。給了 images 就整份取代。
 * - attachment_id：要是媒體庫裡、綁定帳號讀得到（read_post）的圖片，直接掛；沒有替代文字時，帳號能編輯那個附件（edit_post）
 *   才補上 alt，這一列失敗時拿掉。
 * - url：同網址下載過、帳號讀得到的直接重用；其他的排背景下載（YSImportImageJob，SSRF 安全抓取），商品先存、圖片下載完再照原本的順序掛上。
 *   已上架的商品換圖時，舊圖先留著，全部下載結束而且有成功的才換（全部失敗保留舊圖）；新商品與草稿下載一張掛一張。
 * - 驗證只看網址字面（http／https、標準埠、沒有帳密）；真正下載時才查 DNS 與位址。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Import\YSImportImageFetcher;
use YangSheep\MCP\Import\YSImportImageJob;

defined( 'ABSPATH' ) || exit;

final class YSWooImportImages {

	public const MAX_IMAGES = 20;

	/**
	 * 規劃（唯讀）。
	 *
	 * @param mixed    $images images（陣列）或變體的 image（物件，$single=true）。
	 * @param string   $label  訊息前綴。
	 * @param bool     $single 變體：只有一張。
	 * @param string[] $errors （傳址）。
	 * @return array<int, array<string, mixed>> slots：url、alt、title、attachment_id、state（done／pending）。
	 */
	public static function plan( $images, string $label, bool $single, array &$errors ): array {
		if ( $single ) {
			if ( null === $images || [] === $images ) {
				return [];
			}
			$images = [ $images ];
		}
		if ( ! is_array( $images ) ) {
			$errors[] = sprintf( /* translators: %s: 位置 */ __( '%s 要是陣列。', 'ys-mcp' ), $label );
			return [];
		}
		if ( count( $images ) > self::MAX_IMAGES ) {
			$errors[] = sprintf( /* translators: 1: 位置 2: 上限 */ __( '%1$s 最多 %2$s 張。', 'ys-mcp' ), $label, self::MAX_IMAGES );
			return [];
		}
		$slots = [];
		$seen  = [];
		foreach ( array_values( $images ) as $i => $img ) {
			$where = $single ? $label : "{$label}[{$i}]";
			if ( is_string( $img ) ) {
				$img = [ 'url' => $img ];
			}
			if ( ! is_array( $img ) ) {
				$errors[] = sprintf( /* translators: %s: 位置 */ __( '%s 要是 { url 或 attachment_id, alt, title }。', 'ys-mcp' ), $where );
				continue;
			}
			$url = is_string( $img['url'] ?? null ) ? trim( $img['url'] ) : '';
			$aid = isset( $img['attachment_id'] ) && is_numeric( $img['attachment_id'] ) ? (int) $img['attachment_id'] : 0;
			$alt = is_scalar( $img['alt'] ?? null ) ? mb_substr( sanitize_text_field( (string) $img['alt'] ), 0, 300 ) : '';
			$tit = is_scalar( $img['title'] ?? null ) ? mb_substr( sanitize_text_field( (string) $img['title'] ), 0, 200 ) : '';
			// 1.4.0 第五次審查 F1：替代文字與標題也不收會讀資料的短代碼（存進附件，會被動態標籤、巨集接出去；給 attachment_id 時跟媒體目前的替代文字比）。
			$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_value(
				[
					'alt'   => $alt,
					'title' => $tit,
				],
				$aid > 0 && metadata_exists( 'post', $aid, '_wp_attachment_image_alt' ) ? [ 'alt' => (string) get_post_meta( $aid, '_wp_attachment_image_alt', true ) ] : null,
				$where
			);
			if ( is_wp_error( $sc ) ) {
				$errors[] = $sc->get_error_message();
				continue;
			}
			if ( ( '' === $url ) === ( $aid <= 0 ) ) {
				$errors[] = sprintf( /* translators: %s: 位置 */ __( '%s：url 與 attachment_id 要給一個（只能一個）。', 'ys-mcp' ), $where );
				continue;
			}
			if ( $aid > 0 ) {
				if ( 'attachment' !== get_post_type( $aid ) || ! wp_attachment_is_image( $aid ) ) {
					$errors[] = sprintf( /* translators: 1: 位置 2: ID */ __( '%1$s：媒體 #%2$s 不存在或不是圖片。', 'ys-mcp' ), $where, $aid );
					continue;
				}
				if ( ! current_user_can( 'read_post', $aid ) ) {
					$errors[] = sprintf( /* translators: 1: 位置 2: ID */ __( '%1$s：綁定的 WordPress 帳號不能讀取媒體 #%2$s（私人的媒體不能掛到商品）。', 'ys-mcp' ), $where, $aid );
					continue;
				}
				$key = 'id:' . $aid;
				$slot = [
					'url'           => '',
					'alt'           => $alt,
					'title'         => $tit,
					'attachment_id' => $aid,
					'state'         => 'done',
				];
			} else {
				$ok = YSImportImageFetcher::literal_ok( $url );
				if ( is_wp_error( $ok ) ) {
					$errors[] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), $where, $ok->get_error_message() );
					continue;
				}
				$key   = 'url:' . YSImportImageFetcher::hash( $url );
				$reuse = YSImportImageFetcher::find_existing( $url );
				$slot  = [
					'url'           => esc_url_raw( $url ),
					'alt'           => $alt,
					'title'         => $tit,
					'attachment_id' => $reuse,
					'state'         => $reuse > 0 ? 'done' : 'pending',
				];
			}
			if ( isset( $seen[ $key ] ) ) {
				continue; // 同一張圖給兩次：只留第一次。
			}
			$seen[ $key ] = true;
			$slots[]      = $slot;
		}
		return $slots;
	}

	/**
	 * 要下載的張數。
	 *
	 * @param array<int, array<string, mixed>> $slots slots。
	 */
	public static function pending( array $slots ): int {
		return count( array_filter( $slots, static fn( array $s ): bool => 'pending' === ( $s['state'] ?? '' ) ) );
	}

	/**
	 * 存檔前：把現在就有附件的圖掛到商品物件上（已上架而且還有要下載的：先不動，等下載完一起換）。
	 * 現有的附件（attachment_id 或同網址重用的）沒有替代文字時，帳號能編輯那個附件才補上（審查 11），
	 * 補了哪些記在 $alts（附件 id => 補上的字），這一列失敗時 undo_alts() 拿掉。
	 *
	 * @param \WC_Product                      $product  商品或變體。
	 * @param array<int, array<string, mixed>> $slots    slots。
	 * @param bool                             $keep_old 已上架。
	 * @param array<int, string>               $alts     （傳址）補上的替代文字。
	 */
	public static function set_now( \WC_Product $product, array $slots, bool $keep_old, array &$alts = [] ): void {
		if ( $keep_old && self::pending( $slots ) > 0 ) {
			return;
		}
		$ids = YSImportImageJob::resolved_ids( [ 'slots' => $slots ] );
		foreach ( $slots as $s ) {
			$aid = (int) $s['attachment_id'];
			if ( $aid <= 0 || '' === (string) $s['alt'] || ! current_user_can( 'edit_post', $aid ) || '' !== (string) get_post_meta( $aid, '_wp_attachment_image_alt', true ) ) {
				continue;
			}
			YSImportImageFetcher::maybe_alt( $aid, (string) $s['alt'] );
			$alts[ $aid ] = (string) get_post_meta( $aid, '_wp_attachment_image_alt', true );
		}
		$product->set_image_id( $ids[0] ?? '' );
		if ( ! $product->is_type( 'variation' ) ) {
			$product->set_gallery_image_ids( array_slice( $ids, 1 ) );
		}
	}

	/**
	 * 失敗還原：拿掉這一列補上的替代文字（之後被別人改過的不動）。
	 *
	 * @param array<int, string> $alts set_now() 記的。
	 */
	public static function undo_alts( array $alts ): void {
		foreach ( $alts as $aid => $alt ) {
			if ( (string) get_post_meta( (int) $aid, '_wp_attachment_image_alt', true ) === (string) $alt ) {
				delete_post_meta( (int) $aid, '_wp_attachment_image_alt' );
			}
		}
	}

	/**
	 * 存檔後：有要下載的就寫圖片計畫（之前的計畫被取代）；沒有就清掉舊計畫（舊工作之後會放棄這個商品）。
	 * 呼叫端要拿著這個物件的圖片鎖。
	 *
	 * @param int                              $object_id 商品或變體。
	 * @param array<int, array<string, mixed>> $slots     slots。
	 * @param string                           $job_id    工作 id（有要下載的才用）。
	 * @param bool                             $keep_old  已上架。
	 * @return bool 有沒有要下載的。
	 */
	public static function store_plan( int $object_id, array $slots, string $job_id, bool $keep_old ): bool {
		if ( self::pending( $slots ) <= 0 || '' === $job_id ) {
			delete_post_meta( $object_id, YSImportImageJob::META_PLAN );
			return false;
		}
		update_post_meta( $object_id, YSImportImageJob::META_PLAN, YSImportImageJob::plan( $job_id, $slots, $keep_old ) );
		return true;
	}

	/**
	 * 顯示用：每張一行。
	 *
	 * @param array<int, array<string, mixed>> $slots slots。
	 */
	public static function describe( array $slots ): string {
		$out = [];
		foreach ( $slots as $i => $s ) {
			if ( (int) $s['attachment_id'] > 0 ) {
				$one = '' !== (string) $s['url'] ? sprintf( /* translators: 1: 媒體 ID 2: 網址 */ __( '#%1$s（重用 %2$s）', 'ys-mcp' ), (int) $s['attachment_id'], $s['url'] ) : '#' . (int) $s['attachment_id'];
			} else {
				$one = sprintf( /* translators: %s: 網址 */ __( '下載 %s', 'ys-mcp' ), $s['url'] );
			}
			$out[] = 0 === $i ? sprintf( /* translators: %s: 圖片 */ __( '主圖 %s', 'ys-mcp' ), $one ) : $one;
		}
		return implode( __( '；', 'ys-mcp' ), $out );
	}
}
