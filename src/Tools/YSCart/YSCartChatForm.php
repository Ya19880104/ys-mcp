<?php
/**
 * 聊天按鈕（1.5.0；附加外掛 ys-chat-widgets 的設定頁）
 *
 * 欄位只有 id（ysch-size-outer），聯絡方式的清單由 JS 照 ysChatAdmin.settings.apps 畫出來；儲存時把全部設定包成一份 JSON 送到
 * admin-ajax（action=ys_chat_widgets_save）。那支處理會把沒有送的欄位當成關閉或預設值，所以這裡先拿現在的全部設定，只換改到的。
 * LINE、電話等內容由外掛自己整理成標準寫法（例如 LINE ID 會變成網址）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartChatForm {

	/** 聯絡方式最多幾個（YSChatAjaxHandler::sanitize_settings()）。 */
	private const MAX_APPS = 20;

	/** 聯絡方式每一列的欄位。 */
	private const CELLS = [ 'key', 'value', 'title', 'icon' ];

	/**
	 * 表單。
	 *
	 * @param array{html: string, url: string} $page 頁面。
	 * @param array<string, mixed>             $sec  區塊。
	 */
	public static function form( array $page, array $sec ): ?YSCartForm {
		$data = self::data( $page['html'] );
		if ( null === $data ) {
			return null;
		}
		$kinds = [];
		foreach ( (array) ( $data['apps'] ?? [] ) as $key => $one ) {
			$kinds[ $key ] = [
				'label' => (string) ( $one['title'] ?? $key ),
				'info'  => trim( (string) ( $one['desc'] ?? '' ) . ( isset( $one['placeholder'] ) ? ' 例：' . $one['placeholder'] : '' ) ),
			];
		}
		$rows = '';
		foreach ( array_values( (array) ( $data['settings']['apps'] ?? [] ) ) as $i => $app ) {
			$rows .= YSCartAppForms::section( ( $kinds[ $app['key'] ?? '' ]['label'] ?? '聯絡方式' ) . ' ' . ( $i + 1 ), self::row( (string) $i, (array) $app, $kinds ) );
		}
		return YSCartAppForms::wrap(
			$page,
			'//*[contains(concat(" ", normalize-space(@class), " "), " ysch-admin-wrap ")]',
			static function ( \DOMElement $el ): string {
				$id = 'radio' === $el->getAttribute( 'type' ) ? $el->getAttribute( 'name' ) : $el->getAttribute( 'id' );
				if ( 0 !== strpos( $id, 'ysch-' ) || in_array( strtolower( $el->tagName ), [ 'button' ], true ) ) {
					return '';
				}
				return str_replace( '-', '_', substr( $id, 5 ) ) . ( $el->hasAttribute( 'multiple' ) ? '[]' : '' );
			},
			$rows . '<template>' . YSCartAppForms::section( '聯絡方式', self::row( '__i__', [], $kinds ) ) . '</template>'
		);
	}

	/**
	 * 一個聯絡方式。
	 *
	 * @param string                                             $i     第幾個（樣板是 __i__）。
	 * @param array<string, mixed>                               $app   資料。
	 * @param array<string, array{label: string, info: string}>  $kinds 可以選的種類。
	 */
	private static function row( string $i, array $app, array $kinds ): string {
		$at = static fn( string $cell ): string => "apps[{$i}][{$cell}]";
		$of = static fn( string $cell ): string => YSCartForm::scalar( $app[ $cell ] ?? '' );
		return YSCartAppForms::pick( $at( 'key' ), '哪一種', $kinds, '' !== $of( 'key' ) ? $of( 'key' ) : (string) array_key_first( $kinds ) )
			. YSCartAppForms::text( $at( 'value' ), 'ID、號碼或網址', $of( 'value' ), [ 'required' => true ], '每一種怎麼填看選項的 info；存檔後會整理成標準寫法。' )
			. YSCartAppForms::text( $at( 'title' ), '自訂名稱', $of( 'title' ), [], '空白＝用原來的名稱。' )
			. YSCartAppForms::text( $at( 'icon' ), '自訂圖示網址', $of( 'icon' ), [ 'type' => 'url' ], '空白＝用內建圖示。' );
	}

	/**
	 * 頁面腳本裡的資料（純函式）：{ ajax_url, nonce, apps, settings }。
	 *
	 * @param string $html 頁面。
	 * @return array<string, mixed>|null
	 */
	private static function data( string $html ): ?array {
		$data = 1 === preg_match( '/var ysChatAdmin = (\{.*\});/', $html, $hit ) ? json_decode( $hit[1], true ) : null;
		return is_array( $data ) && is_array( $data['settings'] ?? null ) && isset( $data['ajax_url'], $data['nonce'] ) ? $data : null;
	}

	/**
	 * 聯絡方式最多幾個。
	 *
	 * @param array<string, mixed> $changes 要改的欄位。
	 * @param array<string, mixed> $memo    { fields }。
	 */
	public static function error( array $changes, array $memo ): ?string {
		$count = count( YSCartAppForms::by_row( $changes + (array) ( $memo['fields'] ?? [] ), 'apps' ) );
		return $count > self::MAX_APPS ? '聯絡方式最多 ' . self::MAX_APPS . " 個，這樣會有 {$count} 個。" : null;
	}

	/**
	 * 存。
	 *
	 * @param YSCartAdminSession   $s       工作階段。
	 * @param array<string, mixed> $sec     區塊。
	 * @param array<string, mixed> $page    { form, html, url }。
	 * @param array<string, mixed> $after   每個欄位現在的值。
	 * @param array<string, mixed> $changed 改到的。
	 * @return array<int, array{tone: string, text: string}>|\WP_Error
	 */
	public static function save( YSCartAdminSession $s, array $sec, array $page, array $after, array $changed ) {
		$data = self::data( $page['html'] );
		if ( null === $data ) {
			return new \WP_Error( 'ys_mcp_yscart_form_missing', '聊天按鈕那一頁讀不到現在的設定，沒有送出。' );
		}
		$res = $s->post(
			(string) $data['ajax_url'],
			[
				[ 'action', 'ys_chat_widgets_save' ],
				[ 'nonce', (string) $data['nonce'] ],
				[ 'settings', (string) wp_json_encode( self::settings( (array) $data['settings'], $after, $changed ) ) ],
			],
			$page['url']
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return YSCartAdmin::json_notice( $res['body'] ) ?? ( YSCartAdmin::access_problem( $res, true ) ?? new \WP_Error( 'ys_mcp_yscart_uncertain', '聊天按鈕的設定送出了，但回應看不懂（HTTP ' . $res['code'] . '），不知道有沒有存好。請重讀一次再決定。' ) );
	}

	/**
	 * 要送出的全部設定（純函式）：現在的設定，換掉改到的。
	 *
	 * @param array<string, mixed> $now     現在的設定。
	 * @param array<string, mixed> $after   每個欄位現在的值。
	 * @param array<string, mixed> $changed 改到的。
	 * @return array<string, mixed>
	 */
	public static function settings( array $now, array $after, array $changed ): array {
		foreach ( $changed as $name => $value ) {
			if ( 0 !== strpos( (string) $name, 'apps[' ) ) {
				$now[ rtrim( (string) $name, '[]' ) ] = is_array( $value ) ? array_map( 'intval', $value ) : ( is_bool( $value ) ? (int) $value : $value );
			}
		}
		$old         = array_values( (array) ( $now['apps'] ?? [] ) );
		$now['apps'] = [];
		foreach ( YSCartAppForms::by_row( $after, 'apps' ) as $i => $row ) {
			$now['apps'][] = array_merge( (array) ( $old[ $i ] ?? [] ), array_intersect_key( $row, array_flip( self::CELLS ) ) );
		}
		return $now;
	}
}
