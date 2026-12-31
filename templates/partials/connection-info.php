<?php
/**
 * 共用：連線資訊（建立連線完成、產生或重新產生金鑰、系統設定建立代理後顯示）
 *
 * 1.8.0：最上面是保存區——網址、金鑰各一列，各自有複製按鈕和結果；金鑰預設遮住。複製過金鑰（或按過「顯示」）才能勾「已存放在安全的位置」，
 * 勾了才能按「完成」。沒勾就要離開（×、Esc、下一步連結）時，在同一個視窗換成離開確認（data-ys-mcp-leave）。
 * 不用金鑰的連線（OAuth）只有網址一列，直接可以完成；應該有金鑰、回應卻沒有時顯示錯誤（data-ys-mcp-keymissing）。
 * 下面是依用戶端分頁的教學（partials/client-guide.php）和開工提示詞（不含金鑰）。
 * 金鑰與帶金鑰的設定範例只由 JS 從 AJAX 回應填進來；關掉視窗時 JS 清空並換回預留字，頁面原始碼不會有金鑰。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp guide（YSAdminMenu::guide_data()）、id（元素 id 前綴）、next_label（選填：下一步連結的字）。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;

defined( 'ABSPATH' ) || exit;

$ys_mcp_cid  = (string) ( $ys_mcp['id'] ?? 'ys-mcp-info' );
$ys_mcp_next = (string) ( $ys_mcp['next_label'] ?? '' );
?>
<div class="ys-mcp-conninfo" data-ys-mcp-conninfo>
	<div class="ys-mcp-save__leave" data-ys-mcp-leave role="group" aria-labelledby="<?php echo esc_attr( $ys_mcp_cid . '-leave' ); ?>" aria-describedby="<?php echo esc_attr( $ys_mcp_cid . '-leave-text' ); ?>" hidden>
		<h3 class="ys-mcp-save__title" id="<?php echo esc_attr( $ys_mcp_cid . '-leave' ); ?>" data-ys-mcp-leave-title></h3>
		<p id="<?php echo esc_attr( $ys_mcp_cid . '-leave-text' ); ?>"><?php esc_html_e( '離開後就看不到這把金鑰，遺失只能重新產生。還沒存好的話，請回去把網址和金鑰存到安全的位置。', 'ys-mcp' ); ?></p>
		<div class="ys-mcp-save__actions">
			<button type="button" class="ysca-btn" data-ys-mcp-leave-go><?php esc_html_e( '仍要離開', 'ys-mcp' ); ?></button>
			<button type="button" class="ysca-btn ysca-btn--primary" data-ys-mcp-leave-back><?php esc_html_e( '繼續保存', 'ys-mcp' ); ?></button>
		</div>
	</div>

	<div class="ys-admin-stack" data-ys-mcp-savemain>
		<div class="ys-mcp-save" data-ys-mcp-save>
			<p data-ys-mcp-info-message></p>
			<div class="ys-admin-note ys-admin-note--error" data-ys-mcp-keymissing role="alert" hidden><p><?php esc_html_e( '無法取得金鑰。請先到連線清單確認是否已建立，再從清單產生金鑰，不要重複建立。', 'ys-mcp' ); ?></p></div>
			<div class="ys-admin-note ys-admin-note--warning" data-ys-mcp-keyblock hidden><p><?php echo YSAdminUi::html( __( '<strong>金鑰只顯示這一次。</strong>離開後就看不到了，遺失只能重新產生。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p></div>
			<div class="ys-admin-note ys-admin-note--info" data-ys-mcp-oauthblock hidden><p><?php echo YSAdminUi::html( __( '<strong>這個連線不用金鑰。</strong>照下面的步驟在 AI 那邊加上這個網站，授權頁「要連到哪個代理」選「<span data-ys-mcp-info-name></span>」。之後要用金鑰（例如 Claude Code）時，可以在列表按「產生金鑰」。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p></div>

			<div class="ys-mcp-save__item" data-ys-mcp-save-item="url">
				<p class="ys-mcp-save__head"><strong><?php esc_html_e( 'MCP 伺服器網址', 'ys-mcp' ); ?></strong> <span class="ys-mcp-save__state" data-ys-mcp-save-state></span></p>
				<div class="ys-mcp-save__value"><code id="<?php echo esc_attr( $ys_mcp_cid . '-endpoint' ); ?>" data-ys-mcp-save-url><?php echo esc_html( (string) $ys_mcp['guide']['endpoint'] ); ?></code></div>
				<button type="button" class="ysca-btn" data-ys-mcp-copy="#<?php echo esc_attr( $ys_mcp_cid . '-endpoint' ); ?>"><?php esc_html_e( '複製網址', 'ys-mcp' ); ?></button>
				<p class="ys-mcp-save__error" data-ys-mcp-save-error role="alert"></p>
			</div>

			<div class="ys-mcp-save__item" data-ys-mcp-save-item="key" hidden>
				<p class="ys-mcp-save__head"><strong><?php esc_html_e( '金鑰', 'ys-mcp' ); ?></strong> <span class="ys-mcp-save__state" data-ys-mcp-save-state></span></p>
				<div class="ys-mcp-save__value"><code class="ys-mcp-is-masked" id="<?php echo esc_attr( $ys_mcp_cid . '-key' ); ?>" data-ys-mcp-secret>—</code><button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" data-ys-mcp-save-reveal aria-controls="<?php echo esc_attr( $ys_mcp_cid . '-key' ); ?>"><?php echo esc_html( YSAdminUi::pick( __( '顯示|按鈕', 'ys-mcp' ) ) ); ?></button></div>
				<button type="button" class="ysca-btn" data-ys-mcp-copy="#<?php echo esc_attr( $ys_mcp_cid . '-key' ); ?>"><?php esc_html_e( '複製金鑰', 'ys-mcp' ); ?></button>
				<p class="ys-mcp-save__error" data-ys-mcp-save-error role="alert"></p>
			</div>

			<p class="ysca-field__hint" data-ys-mcp-save-clip role="status"></p>
			<p data-ys-mcp-save-notools hidden><?php esc_html_e( '還沒有可以用的工具。存好以後，請到設定頁勾選工具，AI 才能用。', 'ys-mcp' ); ?></p>

			<div class="ys-mcp-save__bottom">
				<div class="ys-mcp-save__ack" data-ys-mcp-save-ackrow hidden>
					<label><input type="checkbox" data-ys-mcp-save-ack aria-describedby="<?php echo esc_attr( $ys_mcp_cid . '-ack-hint' ); ?>" disabled><strong><?php esc_html_e( '我已將網址和金鑰存放在安全的位置', 'ys-mcp' ); ?></strong></label>
					<p class="ysca-field__hint" id="<?php echo esc_attr( $ys_mcp_cid . '-ack-hint' ); ?>" data-ys-mcp-save-ackhint></p>
				</div>
				<div class="ys-mcp-save__actions">
					<a class="ysca-btn" href="#" data-ys-mcp-info-next hidden><?php echo esc_html( '' !== $ys_mcp_next ? $ys_mcp_next : __( '看這個代理的設定', 'ys-mcp' ) ); ?></a>
					<button type="button" class="ysca-btn ysca-btn--primary" data-ys-mcp-modal-close data-ys-mcp-save-done><?php esc_html_e( '完成', 'ys-mcp' ); ?></button>
				</div>
			</div>
		</div>

		<div class="ys-admin-stack" data-ys-mcp-save-more>
			<p class="ysca-field__hint" data-ys-mcp-keyblock hidden><?php esc_html_e( '下面的設定範例已經帶入這把金鑰，畫面上先遮住；按「複製」會複製完整內容。', 'ys-mcp' ); ?></p>
			<?php
			YSAdminMenu::include_template(
				'partials/client-guide.php',
				[
					'guide' => $ys_mcp['guide'],
					'id'    => $ys_mcp_cid . '-guide',
				]
			);
			YSAdminMenu::include_template( 'partials/starter-prompt.php', [ 'id' => $ys_mcp_cid . '-starter' ] );
			?>
		</div>
	</div>
</div>
