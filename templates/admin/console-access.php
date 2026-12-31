<?php
/**
 * 系統設定：主控台存取（誰能開「MCP 主控台」，檢視與管理兩級；0.4.0-beta.1）
 *
 * 做法同 YS ADMIN MENU 的權限設定：角色用勾選標籤、個別使用者用搜尋加入（ys_mcp_user_search）；
 * 有 manage_options 的角色與帳號一律是「管理」，不能拿掉。儲存走 ys_mcp_console_access_save（只有 manage_options）。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSConsolePage::access_settings_data()。
 */

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Policy\YSConsoleAccess;

defined( 'ABSPATH' ) || exit;

$ys_mcp_levels = [
	YSConsoleAccess::VIEW   => [ __( '檢視', 'ys-mcp' ), __( '只能看：全部連線、帳號、使用紀錄、核准單。', 'ys-mcp' ) ],
	YSConsoleAccess::MANAGE => [ __( '管理', 'ys-mcp' ), __( '檢視的全部，再加上：停用、啟用、撤銷別人的連線，核准、拒絕核准單。', 'ys-mcp' ) ],
];
?>
<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '誰可以用 MCP 主控台', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '勾角色、或搜尋帳號加進來。兩級都列到的人算「管理」；各看得到什麼寫在最下面。拿掉後立即生效（選單消失、頁面與動作都擋下）。只有網站管理員能改這裡。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<form class="ys-admin-stack" data-ys-mcp-form="ys_mcp_console_access_save" data-ys-mcp-reload>
			<?php foreach ( $ys_mcp_levels as $ys_mcp_level => [ $ys_mcp_title, $ys_mcp_desc ] ) : ?>
				<?php $ys_mcp_cfg = $ys_mcp['config'][ $ys_mcp_level ]; ?>
				<div class="ys-mcp-subhead">
					<h4 class="ysca-card__title"><?php echo esc_html( $ys_mcp_title ); ?></h4>
					<p class="ysca-field__hint"><?php echo esc_html( $ys_mcp_desc ); ?></p>
				</div>
				<div class="ys-mcp-rows">
					<div class="ys-mcp-row" role="group" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 權限級別（檢視、管理） */ __( '%s：角色', 'ys-mcp' ), $ys_mcp_title ) ); ?>">
						<span class="ys-mcp-row__label"><?php esc_html_e( '角色', 'ys-mcp' ); ?></span>
						<div class="ys-admin-chips">
							<?php foreach ( $ys_mcp['roles'] as $ys_mcp_role => $ys_mcp_label ) : ?>
								<?php $ys_mcp_fixed = in_array( (string) $ys_mcp_role, $ys_mcp['admin_roles'], true ); ?>
								<label class="ys-admin-chip">
									<?php if ( $ys_mcp_fixed ) : ?>
										<input type="checkbox" checked disabled>
									<?php else : ?>
										<input type="checkbox" name="<?php echo esc_attr( $ys_mcp_level . '_roles[]' ); ?>" value="<?php echo esc_attr( (string) $ys_mcp_role ); ?>" <?php checked( in_array( (string) $ys_mcp_role, $ys_mcp_cfg['roles'], true ) ); ?>>
									<?php endif; ?>
									<span><?php echo esc_html( (string) $ys_mcp_label ); ?> <small><?php echo esc_html( $ys_mcp_fixed ? __( '（網站管理員，一律是管理）', 'ys-mcp' ) : sprintf( /* translators: %s: 人數 */ __( '（%s 人）', 'ys-mcp' ), number_format_i18n( (int) ( $ys_mcp['role_counts'][ $ys_mcp_role ] ?? 0 ) ) ) ); ?></small></span>
								</label>
							<?php endforeach; ?>
						</div>
						<p class="ysca-field__hint"><?php esc_html_e( '可複選', 'ys-mcp' ); ?></p>
					</div>
					<div class="ys-mcp-row" role="group" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 權限級別（檢視、管理） */ __( '%s：指定使用者', 'ys-mcp' ), $ys_mcp_title ) ); ?>" data-ys-mcp-userpick data-ys-mcp-userpick-name="<?php echo esc_attr( $ys_mcp_level . '_users[]' ); ?>">
						<span class="ys-mcp-row__label"><?php esc_html_e( '指定使用者', 'ys-mcp' ); ?></span>
						<div class="ys-admin-chips" data-ys-mcp-userpick-chips>
							<?php foreach ( $ys_mcp['users'][ $ys_mcp_level ] as $ys_mcp_uid => $ys_mcp_label ) : ?>
								<label class="ys-admin-chip">
									<input type="checkbox" name="<?php echo esc_attr( $ys_mcp_level . '_users[]' ); ?>" value="<?php echo esc_attr( (string) $ys_mcp_uid ); ?>" checked>
									<span><?php echo esc_html( (string) $ys_mcp_label ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
						<p class="ysca-field__hint" data-ys-mcp-userpick-empty <?php echo [] === $ys_mcp['users'][ $ys_mcp_level ] ? '' : 'hidden'; ?>><?php esc_html_e( '還沒有指定使用者。', 'ys-mcp' ); ?></p>
						<p class="ysca-field__hint"><?php esc_html_e( '角色以外再加的人', 'ys-mcp' ); ?></p>
						<div class="ys-mcp-picker">
							<label class="ysca-field__label" for="<?php echo esc_attr( 'ys-mcp-console-' . $ys_mcp_level . '-q' ); ?>"><?php esc_html_e( '加入使用者', 'ys-mcp' ); ?></label>
							<input type="search" id="<?php echo esc_attr( 'ys-mcp-console-' . $ys_mcp_level . '-q' ); ?>" class="ysca-input" placeholder="<?php esc_attr_e( '輸入登入名、顯示名稱或信箱', 'ys-mcp' ); ?>" autocomplete="off" data-ys-mcp-userpick-q>
							<ul class="ys-mcp-picker__results" data-ys-mcp-userpick-results role="listbox" aria-label="<?php esc_attr_e( '搜尋結果', 'ys-mcp' ); ?>" hidden></ul>
						</div>
					</div>
				</div>
			<?php endforeach; ?>
			<div class="ys-admin-savebar">
				<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '儲存主控台存取', 'ys-mcp' ); ?></button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '被指定的人會看到什麼', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php echo YSAdminUi::html( sprintf( /* translators: %s: 主控台網址 */ __( '「<a href="%s">MCP 主控台</a>」（在側欄「連線 AI 助理」下面；有待核准的單時選單旁顯示數字）是全站 MCP 的總表。網站管理員（有 manage_options 的帳號）一律可以用；其他人要在上面指定。', 'ys-mcp' ), esc_url( YSConsolePage::url() ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p></div></div>
	<div class="ysca-card__body ys-admin-stack">
		<div class="ys-mcp-rows">
			<div class="ys-mcp-row ys-mcp-row--text">
				<span class="ys-mcp-row__label"><?php esc_html_e( '檢視與管理兩級都看得到', 'ys-mcp' ); ?></span>
				<ul class="ys-mcp-notes">
					<li><?php esc_html_e( '每一個連線的名稱、說明、建立者、狀態、到期日、IP 白名單、最後使用時間與來源 IP、授權了哪些工具、OAuth 客戶端名稱。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '連線綁定的帳號（顯示名稱、登入名、角色）、權限上限從存取政策的哪一筆來、核准規則。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '每一次工具呼叫的紀錄（時間、IP、工具、結果、說明），以及全站的核准單；可以把使用紀錄匯出成 CSV（不含參數內容）。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '工具參數與核准單的內容：只看得到「權限不比自己高」的帳號的（對方有的 WordPress 權限自己都有）；參數裡的密碼、金鑰照舊先遮蔽。', 'ys-mcp' ); ?></li>
				</ul>
			</div>
			<div class="ys-mcp-row ys-mcp-row--text">
				<span class="ys-mcp-row__label"><?php esc_html_e( '看不到', 'ys-mcp' ); ?></span>
				<p><?php esc_html_e( '金鑰、金鑰前綴、OAuth 權杖。', 'ys-mcp' ); ?></p>
			</div>
			<div class="ys-mcp-row ys-mcp-row--text">
				<span class="ys-mcp-row__label"><?php esc_html_e( '管理級另外可以', 'ys-mcp' ); ?></span>
				<p><?php esc_html_e( '停用、啟用、撤銷別人的連線，核准、拒絕核准單；每一次都記在稽核紀錄，寫明是誰做的。', 'ys-mcp' ); ?></p>
				<ul class="ys-mcp-notes">
					<li><?php esc_html_e( '綁定帳號的權限比自己高的連線與核准單不能動；網站管理員停用的連線只有網站管理員能重新啟用。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '「永遠要核准」的工具只有網站管理員能核准；自己的單照自己角色的核准規則，不能在主控台繞過。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '刪除連線、重新產生金鑰、改授權與設定：只有網站管理員能在這個「MCP 系統設定」做，主控台沒有這些功能。', 'ys-mcp' ); ?></li>
				</ul>
			</div>
		</div>
		<?php if ( is_multisite() ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '多站網路：每個網站各自設定；不是這個網站成員的帳號一律不能用這個網站的主控台。', 'ys-mcp' ); ?></p>
		<?php endif; ?>
	</div>
</section>
