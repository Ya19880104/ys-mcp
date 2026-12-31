<?php
/**
 * 核准單在哪裡核准（1.4.3）：統一在「MCP 主控台 → 核准單」操作。
 *
 * - MCP 系統設定不再有「核准佇列」分頁；舊網址（?page=ys-mcp&tab=approvals）轉到主控台的核准單分頁。
 * - 連線 AI 助理的「我的核准單」只給開不了主控台核准的人（YSConsoleAccess::can_manage 不成立）：
 *   網站管理員與主控台「管理」級的人沒有這個分頁，舊網址轉到主控台。
 * - place()：AI 回的訊息、頁面說明寫「去哪裡核准」用同一個判斷。sentence()（1.8.0，原本的 lead()）：依核准規則不能自己核准的人，
 *   頁面說明寫由網站管理員核准；整句一起給，翻譯才有正確的語序。
 *
 * @package YangSheep\MCP\Admin
 */

namespace YangSheep\MCP\Admin;

use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSConsoleAccess;

defined( 'ABSPATH' ) || exit;

final class YSApprovalRoute {

	/** 主控台核准單分頁的說法（原文；畫面用 place()）。 */
	public const CONSOLE_PLACE = '「MCP 主控台 → 核准單」';

	/** 我的核准單的說法（原文；畫面用 place()）。 */
	public const MINE_PLACE = '「連線 AI 助理 → 我的核准單」';

	/**
	 * 這個人在哪裡核准自己的單：開得了主控台核准的人在主控台，其他人在「我的核准單」。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function uses_console( int $user_id ): bool {
		return $user_id > 0 && YSConsoleAccess::can_manage( $user_id );
	}

	/**
	 * 這個人核准自己的單的地方（含「」）。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function place( int $user_id ): string {
		return self::uses_console( $user_id ) ? __( '「MCP 主控台 → 核准單」', 'ys-mcp' ) : __( '「連線 AI 助理 → 我的核准單」', 'ys-mcp' );
	}

	/**
	 * 這個人的 AI 送來的單，他自己能不能核准（1.7.0）：網站管理員什麼單都能；其他人照核准規則。
	 * 「永遠要核准」的工具與依輸入算破壞性的呼叫不看這個，一律由網站管理員核准（YSApprovalRules::admin_only_why()）。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function decides_own( int $user_id ): bool {
		return YSConsoleAccess::is_site_admin( $user_id ) || YSApprovalRules::can_self_approve( $user_id );
	}

	/**
	 * 頁面說明裡講「要核准」怎麼走的整句（1.8.0；1.7.0 起能自己核准的寫去哪裡，不能的寫列在哪裡、由誰核准）。
	 *
	 * @param int    $user_id 使用者 ID。
	 * @param string $where   guide（連線說明）、modal（建立連線的彈窗）、detail（單一連線頁）。
	 */
	public static function sentence( int $user_id, string $where ): string {
		$own = self::decides_own( $user_id );
		switch ( $where ) {
			case 'guide':
				$text = $own
					/* translators: %s: 核准的地方（含引號） */
					? __( '標「要核准」的工具，AI 會先送核准單，到%s看內容再決定；核准後 AI 重送才會執行。', 'ys-mcp' )
					/* translators: %s: 核准單列在哪裡（含引號） */
					: __( '標「要核准」的工具，AI 會先送核准單，列在%s，由網站管理員看內容再決定；核准後 AI 重送才會執行。', 'ys-mcp' );
				break;
			case 'modal':
				$text = $own
					/* translators: %s: 核准的地方（含引號） */
					? __( '「要核准」＝先送核准單，到%s核准後才執行。', 'ys-mcp' )
					/* translators: %s: 核准單列在哪裡（含引號） */
					: __( '「要核准」＝先送核准單，列在%s，由網站管理員核准後才執行。', 'ys-mcp' );
				break;
			default:
				$text = $own
					/* translators: %s: 核准的地方（含引號） */
					? __( '「要核准」＝先建核准單，到%s核准後 AI 重送才執行。', 'ys-mcp' )
					/* translators: %s: 核准單列在哪裡（含引號） */
					: __( '「要核准」＝先建核准單，列在%s，由網站管理員核准後 AI 重送才執行。', 'ys-mcp' );
		}
		return sprintf( $text, self::place( $user_id ) );
	}

	/**
	 * admin_init：舊的核准佇列網址、主控台管理者的「我的核准單」轉到主控台核准單分頁（保留狀態篩選與頁碼）。
	 */
	public static function redirect_old_tabs(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 只讀頁面參數、只轉址
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( 'approvals' !== $tab || ( YSAdminMenu::PAGE_SLUG !== $page && YSConnectPage::PAGE_SLUG !== $page ) ) {
			return;
		}
		$me = get_current_user_id();
		if ( YSAdminMenu::PAGE_SLUG === $page ? ! YSConsoleAccess::can_view( $me ) : ! self::uses_console( $me ) ) {
			return;
		}
		$args = [];
		foreach ( [ 'status', 'paged' ] as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) && '' !== $_GET[ $key ] ) {
				$args[ $key ] = sanitize_key( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable
		wp_safe_redirect( YSConsolePage::url( 'approvals', $args ) );
		exit;
	}
}
