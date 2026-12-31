<?php
/**
 * 共用：單一代理頁（系統設定的「全站連線」與個人頁「我的連線」共用）
 *
 * ctx＝admin：可以改綁帳號、看存取政策狀態、設定 REST 路由授權，動作走 ys_mcp_*。
 * ctx＝connect：一律綁自己、只能勾上限內的工具，動作走 ys_mcp_connect_*（伺服器端再驗是不是自己的）。
 *
 * 1.7.2：內容分成幾塊（data-ys-mcp-part），上面一排按鈕切換，一次看一塊；各塊照舊各存各的。沒有 JavaScript 時按鈕不出現、全部列出來。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSAdminMenu::agent_detail_data()。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Admin\YSApprovalRoute;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSAssistantAccount;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSToolScope;

defined( 'ABSPATH' ) || exit;

$ys_mcp_agent    = $ys_mcp['agent'];
$ys_mcp_is_admin = 'admin' === $ys_mcp['ctx'];
$ys_mcp_pre      = $ys_mcp_is_admin ? 'ys_mcp_' : 'ys_mcp_connect_';
$ys_mcp_id       = (int) $ys_mcp_agent['id'];
$ys_mcp_revoked  = YSAgentRepository::STATUS_REVOKED === $ys_mcp_agent['status'];
$ys_mcp_uid      = (int) $ys_mcp_agent['user_id'];
$ys_mcp_user     = get_userdata( $ys_mcp_uid );
$ys_mcp_list_url = $ys_mcp_is_admin ? YSAdminMenu::url( 'connections' ) : YSConnectPage::url( 'connections' );
$ys_mcp_granted  = count( $ys_mcp['grants'] );
$ys_mcp_ceiling  = $ys_mcp['ceiling'];
$ys_mcp_keyless  = YSAgentRepository::is_keyless( $ys_mcp_agent );
[ $ys_mcp_kind, $ys_mcp_ktext ] = YSAdminMenu::key_state( $ys_mcp_agent );
$ys_mcp_parts    = [
	'base'   => __( '基本資料', 'ys-mcp' ),
	'grants' => __( '工具授權', 'ys-mcp' ),
	'routes' => __( 'REST 路由授權', 'ys-mcp' ),
	'oauth'  => __( 'OAuth 連線', 'ys-mcp' ),
];
if ( ! $ys_mcp_is_admin ) {
	unset( $ys_mcp_parts['routes'] ); // 路由授權只有系統設定能改。
}

// 重新產生金鑰（或不用金鑰的「產生金鑰」）的結果用金鑰視窗顯示；金鑰只在 AJAX 回應裡，關掉視窗就清掉。
YSAdminMenu::include_template( 'partials/key-modal.php', [ 'guide' => $ys_mcp['guide'] ] );
?>
<p class="ys-mcp-back"><a href="<?php echo esc_url( $ys_mcp_list_url ); ?>"><?php echo esc_html( $ys_mcp_is_admin ? __( '‹ 回到全站連線', 'ys-mcp' ) : __( '‹ 回到我的連線', 'ys-mcp' ) ); ?></a></p>

<?php if ( ! $ys_mcp['allowed'] ) : ?>
	<div class="ys-admin-note ys-admin-note--error"><p><?php echo YSAdminUi::html( sprintf( /* translators: %s: 存取政策網址 */ __( '<strong>綁定的帳號不在存取政策裡，這個代理目前一個工具都不能用。</strong>代理和授權都還在；到「<a href="%s">存取政策</a>」把帳號或它的角色加回來就恢復。', 'ys-mcp' ), esc_url( YSAdminMenu::url( 'policy' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p></div>
<?php endif; ?>

<section class="ysca-card">
	<div class="ysca-card__head"><div>
		<h3 class="ysca-card__title"><?php echo esc_html( (string) $ys_mcp_agent['name'] ); ?> <?php echo YSAdminMenu::agent_status_badge( $ys_mcp_agent ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
			<?php if ( $ys_mcp_is_admin && YSAssistantAccount::is_assistant( $ys_mcp_uid ) ) : ?>
				<span class="ysca-badge ysca-badge--info"><?php esc_html_e( '專用帳號', 'ys-mcp' ); ?></span>
			<?php endif; ?>
		</h3>
		<p class="ysca-card__sub">
			<?php if ( $ys_mcp_is_admin ) : ?>
				<?php echo esc_html( sprintf( /* translators: %s: 帳號 */ __( '綁定 %s；', 'ys-mcp' ), $ys_mcp_user ? YSAdminMenu::account_name( (string) $ys_mcp_user->display_name, (string) $ys_mcp_user->user_login ) : __( '（帳號已刪除）', 'ys-mcp' ) ) ); ?>
			<?php endif; ?>
			<?php if ( 'keyless' === $ys_mcp_kind ) : ?>
				<?php echo YSAdminUi::html( __( '金鑰：<span class="ysca-badge ysca-badge--info">不用金鑰（OAuth）</span>；', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?>
			<?php else : ?>
				<?php echo YSAdminUi::html( sprintf( /* translators: 1: 金鑰開頭 2: 時間 */ __( '金鑰 <code>%1$s</code>，產生於 %2$s；', 'ys-mcp' ), esc_html( 'prefix' === $ys_mcp_kind ? $ys_mcp_ktext : ( $ys_mcp_revoked ? __( '（已撤銷）', 'ys-mcp' ) : __( '（已作廢）', 'ys-mcp' ) ) ), esc_html( YSAdminMenu::local_time( $ys_mcp_agent['key_created_at'] ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?>
			<?php endif; ?>
			<?php echo esc_html( sprintf( /* translators: %s: 時間 */ __( '最後使用 %s', 'ys-mcp' ), YSAdminMenu::local_time( $ys_mcp_agent['last_used_at'] ) ) ); ?>
			<?php if ( '' !== (string) $ys_mcp_agent['last_used_ip'] ) : ?>
				<?php echo esc_html( sprintf( /* translators: %s: IP */ __( '（%s）', 'ys-mcp' ), (string) $ys_mcp_agent['last_used_ip'] ) ); ?>
			<?php endif; ?>
		</p>
	</div></div>
	<div class="ysca-card__body">
		<?php if ( $ys_mcp_revoked ) : ?>
			<div class="ys-admin-note ys-admin-note--error"><p><?php echo esc_html( $ys_mcp_is_admin ? __( '這個代理已撤銷，金鑰永久失效。需要的話請建立新的；可以刪除這個代理（稽核紀錄保留）。', 'ys-mcp' ) : __( '這個連線已撤銷，金鑰永久失效。需要的話請建立新的；可以刪除這個連線（使用紀錄保留）。', 'ys-mcp' ) ); ?></p></div>
		<?php else : ?>
			<?php if ( 'void' === $ys_mcp_kind ) : ?>
				<div class="ys-admin-note ys-admin-note--warning"><p><?php echo YSAdminUi::html( $ys_mcp_is_admin ? __( '<strong>金鑰已作廢，請重新產生。</strong>代理改綁了使用者，或綁定帳號改過密碼，舊金鑰已經不能用；按下方「重新產生金鑰」後把新金鑰交給 AI。', 'ys-mcp' ) : __( '<strong>金鑰已作廢，請重新產生。</strong>你的帳號改過密碼，舊金鑰已經不能用；按下方「重新產生金鑰」後把新金鑰交給 AI。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p></div>
			<?php endif; ?>
			<div class="ysca-segmented ys-mcp-parts" role="tablist" aria-label="<?php echo esc_attr( $ys_mcp_is_admin ? __( '代理設定', 'ys-mcp' ) : __( '連線設定', 'ys-mcp' ) ); ?>" data-ys-mcp-parts hidden>
				<?php foreach ( $ys_mcp_parts as $ys_mcp_part => $ys_mcp_label ) : ?>
					<button type="button" class="ysca-segmented__item" role="tab" id="<?php echo esc_attr( 'ys-mcp-tab-' . $ys_mcp_part ); ?>" aria-controls="<?php echo esc_attr( 'ys-mcp-part-' . $ys_mcp_part ); ?>" data-ys-mcp-part-tab="<?php echo esc_attr( $ys_mcp_part ); ?>"><?php echo esc_html( $ys_mcp_label ); ?></button>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	</div>
</section>

<?php if ( ! $ys_mcp_revoked ) : ?>
<div class="ys-admin-stack" id="ys-mcp-part-base" role="tabpanel" aria-labelledby="ys-mcp-tab-base" data-ys-mcp-part="base">
<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '基本資料', 'ys-mcp' ); ?></h3></div></div>
	<div class="ysca-card__body">
		<form class="ys-mcp-rows" data-ys-mcp-form="<?php echo esc_attr( $ys_mcp_pre . 'agent_update' ); ?>">
			<input type="hidden" name="agent_id" value="<?php echo esc_attr( (string) $ys_mcp_id ); ?>">
			<div class="ysca-field">
				<label class="ysca-field__label ysca-field__label--required" for="ys-mcp-name"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></label>
				<input class="ysca-input ys-admin-w-md" type="text" id="ys-mcp-name" name="name" maxlength="191" required value="<?php echo esc_attr( (string) $ys_mcp_agent['name'] ); ?>">
			</div>
			<?php if ( $ys_mcp_is_admin ) : ?>
				<div class="ysca-field">
					<label class="ysca-field__label ysca-field__label--required" for="ys-mcp-user"><?php esc_html_e( '綁定的 WordPress 帳號', 'ys-mcp' ); ?></label>
					<select class="ysca-select ys-admin-w-md" id="ys-mcp-user" name="user_id" required>
						<?php if ( ! isset( $ys_mcp['users'][ $ys_mcp_uid ] ) ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_uid ); ?>" selected><?php echo esc_html( $ys_mcp_user ? YSAdminMenu::account_name( (string) $ys_mcp_user->display_name, (string) $ys_mcp_user->user_login ) : __( '（帳號已刪除）', 'ys-mcp' ) ); ?></option>
						<?php endif; ?>
						<?php foreach ( $ys_mcp['users'] as $ys_mcp_opt => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_opt ); ?>" <?php selected( $ys_mcp_uid, (int) $ys_mcp_opt ); ?>><?php echo esc_html( $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="ysca-field__hint"><?php esc_html_e( '改綁帳號會讓舊金鑰作廢、OAuth 連線撤銷。新帳號也要在存取政策裡，代理才能用工具。', 'ys-mcp' ); ?></p>
				</div>
			<?php endif; ?>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-desc"><?php esc_html_e( '說明', 'ys-mcp' ); ?></label>
				<textarea class="ysca-textarea ys-admin-w-md" id="ys-mcp-desc" name="description" rows="2"><?php echo esc_textarea( (string) $ys_mcp_agent['description'] ); ?></textarea>
			</div>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-exp"><?php esc_html_e( '到期日', 'ys-mcp' ); ?></label>
				<input class="ysca-input ys-admin-w-sm" type="date" id="ys-mcp-exp" name="expires_at" value="<?php echo esc_attr( YSAdminMenu::local_date( $ys_mcp_agent['expires_at'] ) ); ?>">
				<p class="ysca-field__hint"><?php esc_html_e( '當天 23:59（網站時區）後失效。留空＝不到期。', 'ys-mcp' ); ?></p>
			</div>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-ip"><?php esc_html_e( 'IP 白名單', 'ys-mcp' ); ?></label>
				<textarea class="ysca-textarea ys-admin-w-md" id="ys-mcp-ip" name="ip_allowlist" rows="2"><?php echo esc_textarea( (string) $ys_mcp_agent['ip_allowlist'] ); ?></textarea>
			</div>
			<div class="ys-admin-actions">
				<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '儲存', 'ys-mcp' ); ?></button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
	</div>
</section>
<?php endif; ?>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php echo esc_html( $ys_mcp_is_admin ? __( '管理代理', 'ys-mcp' ) : __( '管理連線', 'ys-mcp' ) ); ?></h3></div></div>
	<div class="ysca-card__body">
		<div class="ys-admin-actions">
			<?php if ( ! $ys_mcp_revoked ) : ?>
				<?php if ( YSAgentRepository::STATUS_ACTIVE === $ys_mcp_agent['status'] ) : ?>
					<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_status' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-status="disabled" data-confirm="<?php esc_attr_e( '停用後金鑰暫時不能用，OAuth 連線會被撤銷（重新啟用後要重新授權）。確定？', 'ys-mcp' ); ?>"><?php esc_html_e( '停用', 'ys-mcp' ); ?></button>
				<?php elseif ( YSAgentRepository::bound_user_missing( $ys_mcp_agent ) ) : ?>
					<?php // 綁定的帳號已經不在：不給「啟用」（伺服器端也會拒絕），改綁或刪除。 ?>
					<span class="ysca-field__hint" data-ys-mcp-enable-blocked><?php echo esc_html( $ys_mcp_is_admin ? __( '綁定的帳號已不在，不能啟用；請在上方改綁其他帳號，或刪除這個代理。', 'ys-mcp' ) : __( '綁定的帳號已不在，不能啟用；請在上方改綁其他帳號，或刪除這個連線。', 'ys-mcp' ) ); ?></span>
				<?php else : ?>
					<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_status' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-status="active"><?php esc_html_e( '啟用', 'ys-mcp' ); ?></button>
				<?php endif; ?>
				<?php if ( $ys_mcp_keyless ) : ?>
					<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_rotate' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="<?php echo esc_attr( $ys_mcp_is_admin ? __( '替這個代理產生金鑰（給 Claude Code、Codex、Cursor 等用）？OAuth 連線不受影響。', 'ys-mcp' ) : __( '替這個連線產生金鑰（給 Claude Code、Codex、Cursor 等用）？OAuth 連線不受影響。', 'ys-mcp' ) ); ?>" data-ys-mcp-keyaction><?php esc_html_e( '產生金鑰', 'ys-mcp' ); ?></button>
				<?php else : ?>
					<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_rotate' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="<?php esc_attr_e( '舊金鑰會立刻失效，使用中的客戶端要換成新金鑰。確定重新產生？', 'ys-mcp' ); ?>" data-ys-mcp-keyaction><?php esc_html_e( '重新產生金鑰', 'ys-mcp' ); ?></button>
				<?php endif; ?>
				<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_revoke' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="<?php esc_attr_e( '撤銷後金鑰與 OAuth 連線永久失效、不能再啟用。確定撤銷？', 'ys-mcp' ); ?>"><?php esc_html_e( '撤銷', 'ys-mcp' ); ?></button>
			<?php endif; ?>
			<?php if ( YSAgentRepository::STATUS_ACTIVE !== $ys_mcp_agent['status'] ) : ?>
				<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_delete' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="<?php echo esc_attr( $ys_mcp_is_admin ? __( '刪除這個代理與它的授權（紀錄保留）。確定刪除？', 'ys-mcp' ) : __( '刪除這個連線與它的授權（紀錄保留）。確定刪除？', 'ys-mcp' ) ); ?>"><?php echo esc_html( $ys_mcp_is_admin ? __( '刪除代理', 'ys-mcp' ) : __( '刪除連線', 'ys-mcp' ) ); ?></button>
			<?php endif; ?>
			<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
		</div>
	</div>
</section>

<?php if ( ! $ys_mcp_revoked ) : ?>
</div>

<section class="ysca-card" id="ys-mcp-part-grants" role="tabpanel" aria-labelledby="ys-mcp-tab-grants" data-ys-mcp-part="grants">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '可以用的工具', 'ys-mcp' ); ?></h3><p class="ysca-card__sub">
		<?php if ( $ys_mcp_is_admin ) : ?>
			<?php esc_html_e( '沒勾的工具這個代理看不到也叫不到。「自動」＝直接執行；「要核准」＝先建核准單，核准後 AI 重送才執行。破壞性工具預設要核准；鎖住的工具永遠要核准。勾了但超出綁定帳號的權限上限、或帳號沒有對應權限的工具一樣會被拒絕。', 'ys-mcp' ); ?>

		<?php else : ?>
			<?php echo esc_html( YSAdminUi::sentences( [ __( '你可以勾權限上限內、你的帳號也有權限的工具；其他工具列出來但不能勾，並寫原因。', 'ys-mcp' ), __( '「自動」＝直接執行；', 'ys-mcp' ), YSApprovalRoute::sentence( get_current_user_id(), 'detail' ), __( '破壞性工具預設要核准。', 'ys-mcp' ) ] ) ); ?>

		<?php endif; ?>
		<?php if ( YSApprovalRules::NONE === ( $ys_mcp['approval_rule'] ?? '' ) ) : ?>
			<?php echo esc_html( sprintf( /* translators: %s: 核准規則的名稱 */ __( '依核准規則：%s，「要核准」目前也直接執行（鎖住的工具除外）。', 'ys-mcp' ), YSApprovalRules::labels()[ YSApprovalRules::NONE ] ) ); ?>
		<?php endif; ?>
	</p></div></div>
	<div class="ysca-card__body">
		<?php if ( $ys_mcp['allowed'] ) : ?>
			<div class="ys-admin-note ys-admin-note--info">
				<p>
					<?php echo YSAdminUi::html( sprintf( /* translators: %s: 權限上限 */ __( '權限上限：<strong>%s</strong>。', 'ys-mcp' ), esc_html( YSToolScope::summary( (array) $ys_mcp_ceiling ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?>					<?php echo YSAdminUi::html( sprintf( /* translators: 1: 勾了的數量 2: 在上限內的數量 */ __( '勾了 %1$s 個工具，其中 <strong>%2$s</strong> 個在上限內、AI 看得到。', 'ys-mcp' ), esc_html( number_format_i18n( $ys_mcp_granted ) ), esc_html( number_format_i18n( (int) $ys_mcp['effective'] ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?>					<?php if ( $ys_mcp_granted > (int) $ys_mcp['effective'] ) : ?>
						<?php echo esc_html( $ys_mcp_is_admin ? __( '標「超出權限上限」的工具保留在授權裡但不能用，要用的話到「存取政策」放寬上限。', 'ys-mcp' ) : __( '標「超出權限上限」的工具保留在授權裡但不能用，要用的話請網站管理員放寬你的上限。', 'ys-mcp' ) ); ?>

					<?php endif; ?>
				</p>
				<?php if ( ! empty( $ys_mcp['lock'] ) ) : ?>
					<p><?php esc_html_e( '你的角色設定為「只有管理員能核准」：破壞性工具一律要核准，核准單由網站管理員在「MCP 主控台 → 核准單」處理。', 'ys-mcp' ); ?></p>
				<?php endif; ?>
				<?php if ( YSApprovalRules::NONE === ( $ys_mcp['approval_rule'] ?? '' ) ) : ?>
					<p><?php echo esc_html( sprintf( $ys_mcp_is_admin ? /* translators: %s: 核准規則的名稱 */ __( '綁定帳號的核准規則是「%s」：工具設「要核准」也直接執行、不開核准單（每一筆記在稽核紀錄）；「永遠要核准」的工具與依輸入算破壞性的呼叫照樣要網站管理員核准。', 'ys-mcp' ) : /* translators: %s: 核准規則的名稱 */ __( '你的核准規則是「%s」：工具設「要核准」也直接執行、不開核准單（每一筆記在稽核紀錄）；「永遠要核准」的工具與依輸入算破壞性的呼叫照樣要網站管理員核准。', 'ys-mcp' ), YSApprovalRules::labels()[ YSApprovalRules::NONE ] ) ); ?></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<?php if ( [] === $ys_mcp['grant_groups'] ) : ?>
			<p class="ysca-field__hint"><?php echo esc_html( $ys_mcp_is_admin ? __( '目前沒有任何已註冊的工具。', 'ys-mcp' ) : __( '目前沒有你可以勾的工具。請網站管理員確認你的權限上限。', 'ys-mcp' ) ); ?></p>
		<?php else : ?>
			<?php YSAdminMenu::include_template( 'partials/grants-table.php', $ys_mcp ); ?>
		<?php endif; ?>
	</div>
</section>

<?php if ( $ys_mcp_is_admin ) : ?>
<section class="ysca-card" id="ys-mcp-part-routes" role="tabpanel" aria-labelledby="ys-mcp-tab-routes" data-ys-mcp-part="routes">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( 'REST 路由授權', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '給「呼叫 REST 路由」（rest-request）工具用：預設什麼路由都不能叫，這裡逐條（或整個 namespace）授權。GET＝讀、寫入＝POST／PUT／PATCH、刪除＝DELETE；授權上層前綴會涵蓋底下所有路由。代理還要先在「工具授權」勾選 rest-request 工具，而且這個工具要在綁定帳號的權限上限內。標「封鎖」的永遠不能授權（YS MCP 自己、登入權杖、外掛安裝、金流退款請款…）。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['route_groups'] ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '網站沒有可列出的 REST 路由。', 'ys-mcp' ); ?></p>
		<?php else : ?>
		<form data-ys-mcp-form="ys_mcp_route_grants_save" data-ys-mcp-skip-empty>
			<input type="hidden" name="agent_id" value="<?php echo esc_attr( (string) $ys_mcp_id ); ?>">
			<p class="ysca-field ys-mcp-search">
				<label class="screen-reader-text" for="ys-mcp-route-search"><?php esc_html_e( '搜尋路由', 'ys-mcp' ); ?></label>
				<input type="search" id="ys-mcp-route-search" class="ysca-input" placeholder="<?php esc_attr_e( '搜尋路由，例：/wp/v2/posts', 'ys-mcp' ); ?>" data-ys-mcp-route-search autocomplete="off">
			</p>
			<?php foreach ( $ys_mcp['route_groups'] as $ys_mcp_ns => $ys_mcp_group ) : ?>
				<details class="ys-mcp-routes" data-ys-mcp-route-group <?php echo $ys_mcp_group['granted'] ? 'open' : ''; ?>>
					<summary><code><?php echo esc_html( (string) $ys_mcp_ns ); ?></code> <small><?php echo esc_html( sprintf( /* translators: %s: 路由數量 */ __( '（%s 條）', 'ys-mcp' ), number_format_i18n( count( $ys_mcp_group['rows'] ) ) ) ); ?></small>
						<?php if ( $ys_mcp_group['granted'] ) : ?><span class="ysca-badge ysca-badge--success"><?php esc_html_e( '已授權', 'ys-mcp' ); ?></span><?php endif; ?>
					</summary>
					<div class="ys-admin-table-frame">
						<table class="ysca-table ys-admin-table--compact">
							<thead><tr><th scope="col"><?php esc_html_e( '路由', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( 'GET（讀）', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( '寫入', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( '刪除', 'ys-mcp' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( $ys_mcp_group['rows'] as $ys_mcp_row ) : ?>
								<tr data-ys-mcp-route="<?php echo esc_attr( strtolower( (string) $ys_mcp_row['prefix'] ) ); ?>">
									<td>
										<code class="ys-mcp-toolname"><?php echo esc_html( (string) $ys_mcp_row['prefix'] ); ?></code>
										<?php if ( $ys_mcp_row['root'] ) : ?><span class="ysca-badge ysca-badge--neutral"><?php esc_html_e( '整組', 'ys-mcp' ); ?></span><?php endif; ?>
										<?php if ( '' !== $ys_mcp_row['sensitive'] ) : ?><p class="ysca-field__hint"><?php echo esc_html( sprintf( /* translators: %s: 提醒 */ __( '注意：%s', 'ys-mcp' ), (string) $ys_mcp_row['sensitive'] ) ); ?></p><?php endif; ?>
									</td>
									<?php foreach ( $ys_mcp_row['cells'] as $ys_mcp_cell ) : ?>
										<td>
											<?php if ( 'blocked' === $ys_mcp_cell['state'] ) : ?>
												<span class="ysca-badge ysca-badge--danger" title="<?php echo esc_attr( (string) $ys_mcp_cell['reason'] ); ?>"><?php esc_html_e( '封鎖', 'ys-mcp' ); ?></span>
											<?php elseif ( 'na' === $ys_mcp_cell['state'] ) : ?>
												<span aria-label="<?php esc_attr_e( '沒有這類方法', 'ys-mcp' ); ?>">—</span>
											<?php else : ?>
												<select class="ysca-select ysca-select--sm" name="routes[<?php echo esc_attr( (string) $ys_mcp_cell['key'] ); ?>]" aria-label="<?php echo esc_attr( (string) $ys_mcp_cell['key'] ); ?>">
													<option value="" <?php selected( $ys_mcp_cell['mode'], '' ); ?>><?php esc_html_e( '不授權', 'ys-mcp' ); ?></option>
													<option value="auto" <?php selected( $ys_mcp_cell['mode'], 'auto' ); ?>><?php esc_html_e( '自動', 'ys-mcp' ); ?></option>
													<option value="approval" <?php selected( $ys_mcp_cell['mode'], 'approval' ); ?>><?php esc_html_e( '要核准', 'ys-mcp' ); ?></option>
												</select>
												<?php if ( '' !== $ys_mcp_cell['inherited'] ) : ?><small class="ysca-field__hint"><?php echo esc_html( sprintf( /* translators: %s: 上層的路由 */ __( '上層已授權（%s）', 'ys-mcp' ), (string) $ys_mcp_cell['inherited'] ) ); ?></small><?php endif; ?>
											<?php endif; ?>
										</td>
									<?php endforeach; ?>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</details>
			<?php endforeach; ?>
			<div class="ys-admin-savebar">
				<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '儲存路由授權', 'ys-mcp' ); ?></button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
		<?php endif; ?>
	</div>
</section>
<?php endif; ?>

<section class="ysca-card" id="ys-mcp-part-oauth" role="tabpanel" aria-labelledby="ys-mcp-tab-oauth" data-ys-mcp-part="oauth">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( 'OAuth 連線', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php echo esc_html( $ys_mcp_is_admin ? __( 'claude.ai、ChatGPT 等網頁版 AI 經由 OAuth 授權連到這個代理後會列在這裡，權限和金鑰一樣。撤銷後客戶端要重新授權；停用、改綁帳號也會撤銷全部連線。', 'ys-mcp' ) : __( 'claude.ai、ChatGPT 等網頁版 AI 經由 OAuth 授權連到這個連線後會列在這裡，權限和金鑰一樣。撤銷後客戶端要重新授權；停用、改綁帳號也會撤銷全部連線。', 'ys-mcp' ) ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['connections'] ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '目前沒有 OAuth 連線。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( '客戶端', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '回呼主機', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '授權時間', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '最後使用', 'ys-mcp' ); ?></th>
							<th scope="col" data-ys-mcp-act><?php esc_html_e( '動作', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp['connections'] as $ys_mcp_conn ) : ?>
						<?php
						$ys_mcp_client = $ys_mcp['oauth_clients'][ (string) $ys_mcp_conn['client_id'] ] ?? null;
						$ys_mcp_cname  = $ys_mcp_client && '' !== (string) $ys_mcp_client['client_name'] ? (string) $ys_mcp_client['client_name'] : __( '未命名客戶端', 'ys-mcp' );
						?>
						<tr>
							<td><strong><?php echo esc_html( $ys_mcp_cname ); ?></strong><br><code class="ys-mcp-toolname"><?php echo esc_html( (string) $ys_mcp_conn['client_id'] ); ?></code></td>
							<td><?php echo esc_html( YSAdminMenu::redirect_hosts( $ys_mcp_client ) ); ?></td>
							<td><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_conn['connected_at'] ) ); ?></td>
							<td>
								<?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_conn['last_used_at'] ) ); ?>
								<?php if ( '' !== (string) $ys_mcp_conn['last_used_ip'] ) : ?>
									<br><small><?php echo esc_html( (string) $ys_mcp_conn['last_used_ip'] ); ?></small>
								<?php endif; ?>
							</td>
							<td>
								<div class="ys-admin-actions">
									<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'oauth_revoke' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-family="<?php echo esc_attr( (string) $ys_mcp_conn['family_id'] ); ?>" data-confirm="<?php esc_attr_e( '撤銷後這個客戶端要重新授權才能再連線。確定撤銷？', 'ys-mcp' ); ?>"><?php esc_html_e( '撤銷', 'ys-mcp' ); ?></button>
									<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<div class="ys-admin-actions">
				<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'oauth_revoke' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-family="all" data-confirm="<?php echo esc_attr( $ys_mcp_is_admin ? __( '撤銷這個代理的全部 OAuth 連線？客戶端都要重新授權。', 'ys-mcp' ) : __( '撤銷這個連線的全部 OAuth 連線？客戶端都要重新授權。', 'ys-mcp' ) ); ?>"><?php esc_html_e( '全部撤銷', 'ys-mcp' ); ?></button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		<?php endif; ?>
	</div>
</section>
<?php endif; ?>
