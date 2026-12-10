<?php
/**
 * elementor 工具包：Elementor 官方 update-page-settings 的頁面設定檢查（1.4.0 審查 E10）
 *
 * Elementor 官方的 elementor/update-page-settings 把 settings 整包合併進文件的頁面設定（_elementor_page_settings），
 * 本外掛的 Elementor 元素規則管不到。JetEngine listing 範本（文章類型 jet-engine）的頁面設定決定範本列什麼資料，
 * 「整個項目可點」的連結設定（listing_link_custom_url、listing_link_url_anchor）在前台會跑短代碼與 JetEngine 巨集，
 * listing_link_query_args 會跑巨集，連結來源可以是任意 meta、選項頁、物件欄位。
 *
 * 做法：用 WordPress 的 wp_register_ability_args 在那個 ability 的 meta 掛上 ys_validate（核准前驗證，YSToolCaller::pre_validate
 * 在唯讀防護下呼叫；第三方 ability 也認）。驗證只看這次有改的鍵（跟資料庫裡的比，原本就有的照收）：
 * - 任何文件：頁面設定的動態標籤（__dynamic__）不收（官方工具寫的動態標籤不會經過本外掛的標籤規則）。
 * - listing 範本：來源鍵、連結鍵走 YSElementorDataSources::listing_settings_errors（跟 Listing Grid、Dynamic Link 同一套）。
 * 短代碼另外由第三方輸入的共用檢查（YSHtmlGuard → YSShortcodeGuard）擋。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

defined( 'ABSPATH' ) || exit;

final class YSElementorListingSettings {

	/** 要掛驗證的 Elementor 官方 ability。 */
	public const ABILITY = 'elementor/update-page-settings';

	/** listing 範本的文章類型。 */
	private const LISTING_TYPE = 'jet-engine';

	/** @var callable|null 這個 ability 原本宣告的 ys_validate（有的話先跑它）。 */
	private static $previous = null;

	/**
	 * wp_register_ability_args：替 elementor/update-page-settings 掛上 ys_validate。
	 * 用類別方法陣列（不用閉包）：ability 的 meta 可能被序列化或經 REST 列出。
	 *
	 * @param mixed  $args ability 參數。
	 * @param string $name ability 名稱。
	 * @return mixed
	 */
	public static function ability_args( $args, $name = '' ) {
		if ( self::ABILITY !== $name || ! is_array( $args ) ) {
			return $args;
		}
		$meta = is_array( $args['meta'] ?? null ) ? $args['meta'] : [];
		$mine = [ self::class, 'validate' ];
		$prev = $meta['ys_validate'] ?? null;
		if ( null !== $prev && $mine !== $prev && is_callable( $prev ) ) {
			self::$previous = $prev;
		}
		$meta['ys_validate'] = $mine;
		$args['meta']        = $meta;
		return $args;
	}

	/**
	 * 核准前驗證（輸入 { post_id, settings }）：沒問題回 true，有問題回 WP_Error（沒有寫入、不開核准單）。
	 * post_id、settings 格式不對的交給 Elementor 自己回錯。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input ) {
		if ( null !== self::$previous ) {
			$first = call_user_func( self::$previous, $input );
			if ( true !== $first ) {
				return is_wp_error( $first ) ? $first : new \WP_Error( 'invalid_input', '輸入沒有通過檢查。' );
			}
		}
		$input    = is_array( $input ) ? $input : [];
		$id       = absint( $input['post_id'] ?? 0 );
		$settings = $input['settings'] ?? null;
		if ( $id <= 0 || ! is_array( $settings ) || [] === $settings ) {
			return true;
		}
		// 傳修訂版（自動儲存）的 ID 時，Elementor 改的是它的主文章。
		$parent = wp_is_post_revision( $id );
		$post   = get_post( false !== $parent ? (int) $parent : $id );
		if ( ! $post instanceof \WP_Post ) {
			return true;
		}
		$errors = [];
		$old    = get_post_meta( $post->ID, '_elementor_page_settings', true );
		$old    = is_array( $old ) ? $old : [];
		if ( array_key_exists( YSElementorDynamic::KEY, $settings ) && ( $old[ YSElementorDynamic::KEY ] ?? null ) !== $settings[ YSElementorDynamic::KEY ] ) {
			$errors[] = [
				'id'      => '',
				'path'    => YSElementorDynamic::KEY,
				'code'    => 'datasource_denied',
				'message' => '頁面設定的動態標籤（__dynamic__）不開放用這個工具改：這裡寫的動態標籤不會經過動態標籤的規則（群組、欄位、個資）。請拿掉 __dynamic__，或請使用者在 Elementor 編輯器修改。',
			];
		}
		if ( self::LISTING_TYPE === $post->post_type ) {
			$errors = array_merge( $errors, YSElementorDataSources::listing_settings_errors( $post, $settings ) );
		}
		if ( [] === $errors ) {
			return true;
		}
		$lines = [];
		foreach ( array_slice( $errors, 0, 10 ) as $e ) {
			$lines[] = '[' . $e['code'] . '] ' . $e['path'] . '：' . $e['message'];
		}
		$more = count( $errors ) > 10 ? '（另有 ' . ( count( $errors ) - 10 ) . ' 個）' : '';
		return new \WP_Error( (string) $errors[0]['code'], '文章 #' . $post->ID . ' 的頁面設定沒有通過檢查，沒有寫入' . $more . "：\n" . implode( "\n", $lines ) );
	}
}
