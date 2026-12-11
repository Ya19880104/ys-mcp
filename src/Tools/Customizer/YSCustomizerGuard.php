<?php
/**
 * 自訂器防護（1.1.0）：YS MCP 的草稿只能用 MCP 發布（blocksy-changeset-publish）
 *
 * YS 草稿是一般的 customize_changeset（status draft），WordPress 的自訂器本來會：
 * 1. 「外觀 → 自訂」沒帶 changeset_uuid 時，自動接上站上最新的一份未發布草稿（establish_loaded_changeset），
 *    人按「發布」就把 YS 草稿發布出去，跳過 MCP 的發布流程（授權、發布前快照、發布後逐鍵讀回）；
 * 2. 從 preview_url（帶 changeset_uuid）打開時，可以在自訂器裡直接發布、排程或存檔。
 *
 * 這裡做三件事：
 * - customize_changeset_branching：最新的未發布草稿是 YS 的時候回 true，自訂器改開一份新的，不接上 YS 草稿
 *   （別人在自訂器存的草稿照核心原本的行為）。
 * - wp_ajax_customize_save（priority 0，比核心早）：要存的草稿是 YS 草稿就拒收（ys_mcp_pending_draft，403），
 *   不論發布、排程、存草稿或自動存檔。這是伺服器端的攔截，不靠畫面。
 * - customize_controls_enqueue_scripts：打開的是 YS 草稿時，在自訂器顯示「這是 YS MCP 的外觀草稿，請用 MCP 發布」（NOTICE），
 *   停用「發布」按鈕與發布設定，攔下自訂器的存檔與自動存檔（不送出請求）。
 * 後兩項只在 MCP 有發布工具（blocksy-changeset-publish，Blocksy 啟用中，見 YSBlocksyPack::dependency()）時做：
 * 沒有 Blocksy 的站沒有發布工具，小工具草稿照說明由人打開 preview_url 在自訂器裡確認後按「發布」。
 *
 * @package YangSheep\MCP\Tools\Customizer
 */

namespace YangSheep\MCP\Tools\Customizer;

defined( 'ABSPATH' ) || exit;

final class YSCustomizerGuard {

	/** 拒收時的錯誤碼（自訂器畫面上的通知也用這個代號）。 */
	public const CODE = 'ys_mcp_pending_draft';

	/** 自訂器裡顯示的提示。 */
	public const NOTICE = '這是 YS MCP 的外觀草稿，請用 MCP 發布（blocksy-changeset-publish，發布前會存快照）。這裡不能發布、排程或存檔；要改內容請用 MCP 的草稿工具。';

	/**
	 * 掛上 hook（主檔載入時呼叫）。
	 */
	public static function register(): void {
		add_filter( 'customize_changeset_branching', [ self::class, 'branching' ], 99, 2 );
		add_action( 'wp_ajax_customize_save', [ self::class, 'block_save' ], 0 );
		add_action( 'customize_controls_enqueue_scripts', [ self::class, 'enqueue_notice' ], 20 );
	}

	/**
	 * MCP 有沒有發布工具（blocksy 工具包的條件：Blocksy 或它的子主題啟用中）。沒有的話 YS 的小工具草稿只能在自訂器發布，不能擋。
	 */
	public static function mcp_publishes(): bool {
		return 'blocksy' === get_template();
	}

	/**
	 * 這份草稿要不要攔（YS 草稿、而且 MCP 有發布工具）。
	 *
	 * @param int $post_id changeset 文章 ID。
	 */
	private static function guarded( int $post_id ): bool {
		return $post_id > 0 && self::mcp_publishes() && YSChangesetStore::is_ys( $post_id );
	}

	/**
	 * 最新的未發布草稿是 YS 的：開 branching（自訂器開一份新的，不接上它）。
	 * 查法照核心 establish_loaded_changeset()；這裡不能呼叫 manager 的方法（branching() 會再跑這個 filter）。
	 *
	 * @param mixed $branching 目前的值。
	 * @param mixed $manager   manager（沒用到）。
	 * @return bool
	 */
	public static function branching( $branching, $manager = null ): bool {
		unset( $manager );
		if ( $branching ) {
			return true;
		}
		$latest = get_posts(
			[
				'post_type'              => 'customize_changeset',
				'post_status'            => array_values( array_diff( get_post_stati(), [ 'auto-draft', 'publish', 'trash', 'inherit', 'private' ] ) ),
				'author'                 => 'any',
				'posts_per_page'         => 1,
				'order'                  => 'DESC',
				'orderby'                => 'date',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);
		return [] !== $latest && YSChangesetStore::is_ys( (int) $latest[0] );
	}

	/**
	 * 自訂器的存檔請求（admin-ajax customize_save）：要存的是 YS 草稿就拒收。
	 * 沒有自訂權限的請求交給核心處理（核心會拒絕），這裡不先回答，避免透露是不是 YS 草稿。
	 */
	public static function block_save(): void {
		global $wp_customize;
		if ( ! $wp_customize instanceof \WP_Customize_Manager || ! current_user_can( 'customize' ) ) {
			return;
		}
		if ( ! self::guarded( (int) $wp_customize->changeset_post_id() ) ) {
			return;
		}
		wp_send_json_error(
			[
				'code'    => self::CODE,
				'message' => self::NOTICE,
			],
			403
		);
	}

	/**
	 * 自訂器頁面：打開的是 YS 草稿時加上提示與攔截。
	 */
	public static function enqueue_notice(): void {
		global $wp_customize;
		if ( ! $wp_customize instanceof \WP_Customize_Manager ) {
			return;
		}
		$js = self::script_for( $wp_customize );
		if ( '' !== $js ) {
			wp_add_inline_script( 'customize-controls', $js );
		}
	}

	/**
	 * 給這個 manager 的自訂器腳本：不是 YS 草稿回空字串。
	 * - 一則不能關掉的警告通知；
	 * - api.previewer.save（「發布」按鈕）與 api.requestChangesetUpdate（自動存檔）改成不送請求、顯示錯誤；
	 * - 停用 #save 與 #publish-settings，狀態變動（核心會重設按鈕）後再停用一次。
	 * 伺服器端另有 block_save()，腳本被略過時存檔請求一樣會被拒收。
	 *
	 * @param \WP_Customize_Manager $manager 自訂器。
	 */
	public static function script_for( \WP_Customize_Manager $manager ): string {
		if ( ! self::guarded( (int) $manager->changeset_post_id() ) ) {
			return '';
		}
		$message = wp_json_encode( self::NOTICE, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$code    = wp_json_encode( self::CODE );
		return <<<JS
( function( api, $ ) {
	if ( ! api || ! $ ) {
		return;
	}
	var message = {$message};
	var code = {$code};
	var refuse = function() {
		api.notifications.add( new api.Notification( code + '_blocked', { type: 'error', message: message, dismissible: true } ) );
		return $.Deferred().reject( { code: code, message: message } ).promise();
	};
	var lock = function() {
		$( '#save, #publish-settings' ).each( function() {
			if ( ! this.disabled ) {
				this.disabled = true;
			}
			this.setAttribute( 'aria-disabled', 'true' );
			this.title = message;
		} );
	};
	api.bind( 'ready', function() {
		api.notifications.add( new api.Notification( code, { type: 'warning', message: message, dismissible: false } ) );
		if ( api.previewer ) {
			api.previewer.save = refuse;
		}
		api.requestChangesetUpdate = refuse;
		lock();
		// 核心的 ready 與狀態處理（比這裡晚綁）會重設按鈕：之後再停用一次，按鈕的 disabled 被改掉時也馬上改回來。
		setTimeout( lock, 0 );
		if ( window.MutationObserver ) {
			var watcher = new window.MutationObserver( lock );
			$( '#save, #publish-settings' ).each( function() {
				watcher.observe( this, { attributes: true, attributeFilter: [ 'disabled' ] } );
			} );
		}
		$.each( [ 'saved', 'saving', 'activated', 'processing', 'changesetStatus', 'selectedChangesetStatus', 'selectedChangesetDate' ], function( i, name ) {
			if ( api.state.has( name ) ) {
				api.state( name ).bind( function() {
					lock();
					setTimeout( lock, 0 );
				} );
			}
		} );
		$( document ).on( 'click keydown', '#save, #publish-settings', function( event ) {
			if ( 'keydown' === event.type && 13 !== event.which && 32 !== event.which ) {
				return;
			}
			event.preventDefault();
			event.stopImmediatePropagation();
			refuse();
		} );
	} );
} )( window.wp && window.wp.customize, window.jQuery );
JS;
	}
}
