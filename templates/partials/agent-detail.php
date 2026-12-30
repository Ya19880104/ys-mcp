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
$ys_mcp_noun     = $ys_mcp_is_admin ? '代理' : '連線';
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
	'base'   => '基本資料',
	'grants' => '工具授權',
	'routes' => 'REST 路由授權',
	'oauth'  => 'OAuth 連線',
];
if ( ! $ys_mcp_is_admin ) {
	unset( $ys_mcp_parts['routes'] ); // 路由授權只有系統設定能改。
}

// 重新產生金鑰（或不用金鑰的「產生金鑰」）的結果用金鑰視窗顯示；金鑰只在 AJAX 回應裡，關掉視窗就清掉。
YSAdminMenu::include_template( 'partials/key-modal.php', [ 'guide' => $ys_mcp['guide'] ] );
?>
<p class="ys-mcp-back"><a href="<?php echo esc_url( $ys_mcp_list_url ); ?>">‹ 回到<?php echo esc_html( $ys_mcp_is_admin ? '全站連線' : '我的連線' ); ?></a></p>

<?php if ( ! $ys_mcp['allowed'] ) : ?>
	<div class="ys-admin-note ys-admin-note--error"><p><strong>綁定的帳號不在存取政策裡，這個代理目前一個工具都不能用。</strong>代理和授權都還在；到「<a href="<?php echo esc_url( YSAdminMenu::url( 'policy' ) ); ?>">存取政策</a>」把帳號或它的角色加回來就恢復。</p></div>
<?php endif; ?>

<section class="ysca-card">
	<div class="ysca-card__head"><div>
		<h3 class="ysca-card__title"><?php echo esc_html( (string) $ys_mcp_agent['name'] ); ?> <?php echo YSAdminMenu::agent_status_badge( $ys_mcp_agent ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
			<?php if ( $ys_mcp_is_admin && YSAssistantAccount::is_assistant( $ys_mcp_uid ) ) : ?>
				<span class="ysca-badge ysca-badge--info">專用帳號</span>
			<?php endif; ?>
		</h3>
		<p class="ysca-card__sub">
			<?php if ( $ys_mcp_is_admin ) : ?>
				綁定 <?php echo esc_html( $ys_mcp_user ? $ys_mcp_user->display_name . '（' . $ys_mcp_user->user_login . '）' : '（帳號已刪除）' ); ?>；
			<?php endif; ?>
			<?php if ( 'keyless' === $ys_mcp_kind ) : ?>
				金鑰：<span class="ysca-badge ysca-badge--info">不用金鑰（OAuth）</span>；
			<?php else : ?>
				金鑰 <code><?php echo esc_html( 'prefix' === $ys_mcp_kind ? $ys_mcp_ktext : ( $ys_mcp_revoked ? '（已撤銷）' : '（已作廢）' ) ); ?></code>，產生於 <?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_agent['key_created_at'] ) ); ?>；
			<?php endif; ?>
			最後使用 <?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_agent['last_used_at'] ) ); ?>
			<?php if ( '' !== (string) $ys_mcp_agent['last_used_ip'] ) : ?>
				（<?php echo esc_html( (string) $ys_mcp_agent['last_used_ip'] ); ?>）
			<?php endif; ?>
		</p>
	</div></div>
	<div class="ysca-card__body">
		<?php if ( $ys_mcp_revoked ) : ?>
			<div class="ys-admin-note ys-admin-note--error"><p>這個<?php echo esc_html( $ys_mcp_noun ); ?>已撤銷，金鑰永久失效。需要的話請建立新的；可以刪除這個<?php echo esc_html( $ys_mcp_noun ); ?>（<?php echo esc_html( $ys_mcp_is_admin ? '稽核紀錄' : '使用紀錄' ); ?>保留）。</p></div>
		<?php else : ?>
			<?php if ( 'void' === $ys_mcp_kind ) : ?>
				<div class="ys-admin-note ys-admin-note--warning"><p><strong>金鑰已作廢，請重新產生。</strong><?php echo esc_html( $ys_mcp_is_admin ? '代理改綁了使用者，或綁定帳號改過密碼' : '你的帳號改過密碼' ); ?>，舊金鑰已經不能用；按下方「重新產生金鑰」後把新金鑰交給 AI。</p></div>
			<?php endif; ?>
			<div class="ysca-segmented ys-mcp-parts" role="tablist" aria-label="<?php echo esc_attr( $ys_mcp_noun . '設定' ); ?>" data-ys-mcp-parts hidden>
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
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">基本資料</h3></div></div>
	<div class="ysca-card__body">
		<form class="ys-mcp-rows" data-ys-mcp-form="<?php echo esc_attr( $ys_mcp_pre . 'agent_update' ); ?>">
			<input type="hidden" name="agent_id" value="<?php echo esc_attr( (string) $ys_mcp_id ); ?>">
			<div class="ysca-field">
				<label class="ysca-field__label ysca-field__label--required" for="ys-mcp-name">名稱</label>
				<input class="ysca-input ys-admin-w-md" type="text" id="ys-mcp-name" name="name" maxlength="191" required value="<?php echo esc_attr( (string) $ys_mcp_agent['name'] ); ?>">
			</div>
			<?php if ( $ys_mcp_is_admin ) : ?>
				<div class="ysca-field">
					<label class="ysca-field__label ysca-field__label--required" for="ys-mcp-user">綁定的 WordPress 帳號</label>
					<select class="ysca-select ys-admin-w-md" id="ys-mcp-user" name="user_id" required>
						<?php if ( ! isset( $ys_mcp['users'][ $ys_mcp_uid ] ) ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_uid ); ?>" selected><?php echo esc_html( $ys_mcp_user ? $ys_mcp_user->display_name . '（' . $ys_mcp_user->user_login . '）' : '（帳號已刪除）' ); ?></option>
						<?php endif; ?>
						<?php foreach ( $ys_mcp['users'] as $ys_mcp_opt => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_opt ); ?>" <?php selected( $ys_mcp_uid, (int) $ys_mcp_opt ); ?>><?php echo esc_html( $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="ysca-field__hint">改綁帳號會讓舊金鑰作廢、OAuth 連線撤銷。新帳號也要在存取政策裡，代理才能用工具。</p>
				</div>
			<?php endif; ?>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-desc">說明</label>
				<textarea class="ysca-textarea ys-admin-w-md" id="ys-mcp-desc" name="description" rows="2"><?php echo esc_textarea( (string) $ys_mcp_agent['description'] ); ?></textarea>
			</div>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-exp">到期日</label>
				<input class="ysca-input ys-admin-w-sm" type="date" id="ys-mcp-exp" name="expires_at" value="<?php echo esc_attr( YSAdminMenu::local_date( $ys_mcp_agent['expires_at'] ) ); ?>">
				<p class="ysca-field__hint">當天 23:59（網站時區）後失效。留空＝不到期。</p>
			</div>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-ip">IP 白名單</label>
				<textarea class="ysca-textarea ys-admin-w-md" id="ys-mcp-ip" name="ip_allowlist" rows="2"><?php echo esc_textarea( (string) $ys_mcp_agent['ip_allowlist'] ); ?></textarea>
			</div>
			<div class="ys-admin-actions">
				<button type="submit" class="ysca-btn ysca-btn--primary">儲存</button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
	</div>
</section>
<?php endif; ?>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">管理<?php echo esc_html( $ys_mcp_noun ); ?></h3></div></div>
	<div class="ysca-card__body">
		<div class="ys-admin-actions">
			<?php if ( ! $ys_mcp_revoked ) : ?>
				<?php if ( YSAgentRepository::STATUS_ACTIVE === $ys_mcp_agent['status'] ) : ?>
					<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_status' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-status="disabled" data-confirm="停用後金鑰暫時不能用，OAuth 連線會被撤銷（重新啟用後要重新授權）。確定？">停用</button>
				<?php elseif ( YSAgentRepository::bound_user_missing( $ys_mcp_agent ) ) : ?>
					<?php // 綁定的帳號已經不在：不給「啟用」（伺服器端也會拒絕），改綁或刪除。 ?>
					<span class="ysca-field__hint" data-ys-mcp-enable-blocked>綁定的帳號已不在，不能啟用；請在上方改綁其他帳號，或刪除這個<?php echo esc_html( $ys_mcp_noun ); ?>。</span>
				<?php else : ?>
					<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_status' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-status="active">啟用</button>
				<?php endif; ?>
				<?php if ( $ys_mcp_keyless ) : ?>
					<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_rotate' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="替這個<?php echo esc_attr( $ys_mcp_noun ); ?>產生金鑰（給 Claude Code、Codex、Cursor 等用）？OAuth 連線不受影響。" data-ys-mcp-keyaction>產生金鑰</button>
				<?php else : ?>
					<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_rotate' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="舊金鑰會立刻失效，使用中的客戶端要換成新金鑰。確定重新產生？" data-ys-mcp-keyaction>重新產生金鑰</button>
				<?php endif; ?>
				<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_revoke' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="撤銷後金鑰與 OAuth 連線永久失效、不能再啟用。確定撤銷？">撤銷</button>
			<?php endif; ?>
			<?php if ( YSAgentRepository::STATUS_ACTIVE !== $ys_mcp_agent['status'] ) : ?>
				<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'agent_delete' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="刪除這個<?php echo esc_attr( $ys_mcp_noun ); ?>與它的授權（紀錄保留）。確定刪除？">刪除<?php echo esc_html( $ys_mcp_noun ); ?></button>
			<?php endif; ?>
			<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
		</div>
	</div>
</section>

<?php if ( ! $ys_mcp_revoked ) : ?>
</div>

<section class="ysca-card" id="ys-mcp-part-grants" role="tabpanel" aria-labelledby="ys-mcp-tab-grants" data-ys-mcp-part="grants">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">可以用的工具</h3><p class="ysca-card__sub">
		<?php if ( $ys_mcp_is_admin ) : ?>
			沒勾的工具這個代理看不到也叫不到。「自動」＝直接執行；「要核准」＝先建核准單，核准後 AI 重送才執行。破壞性工具預設要核准；鎖住的工具永遠要核准。勾了但超出綁定帳號的權限上限、或帳號沒有對應權限的工具一樣會被拒絕。
		<?php else : ?>
			你可以勾權限上限內、你的帳號也有權限的工具；其他工具列出來但不能勾，並寫原因。「自動」＝直接執行；「要核准」＝先建核准單，<?php echo esc_html( YSApprovalRoute::lead( get_current_user_id() ) ); ?>核准後 AI 重送才執行。破壞性工具預設要核准。
		<?php endif; ?>
		<?php if ( YSApprovalRules::NONE === ( $ys_mcp['approval_rule'] ?? '' ) ) : ?>
			<?php echo esc_html( '依核准規則：' . YSApprovalRules::LABELS[ YSApprovalRules::NONE ] . '，「要核准」目前也直接執行（鎖住的工具除外）。' ); ?>
		<?php endif; ?>
	</p></div></div>
	<div class="ysca-card__body">
		<?php if ( $ys_mcp['allowed'] ) : ?>
			<div class="ys-admin-note ys-admin-note--info">
				<p>
					權限上限：<strong><?php echo esc_html( YSToolScope::summary( (array) $ys_mcp_ceiling ) ); ?></strong>。
					勾了 <?php echo esc_html( (string) $ys_mcp_granted ); ?> 個工具，其中 <strong><?php echo esc_html( (string) (int) $ys_mcp['effective'] ); ?></strong> 個在上限內、AI 看得到。
					<?php if ( $ys_mcp_granted > (int) $ys_mcp['effective'] ) : ?>
						標「超出權限上限」的工具保留在授權裡但不能用，<?php echo esc_html( $ys_mcp_is_admin ? '要用的話到「存取政策」放寬上限。' : '要用的話請網站管理員放寬你的上限。' ); ?>
					<?php endif; ?>
				</p>
				<?php if ( ! empty( $ys_mcp['lock'] ) ) : ?>
					<p>你的角色設定為「只有管理員能核准」：破壞性工具一律要核准，核准單由網站管理員在「MCP 主控台 → 核准單」處理。</p>
				<?php endif; ?>
				<?php if ( YSApprovalRules::NONE === ( $ys_mcp['approval_rule'] ?? '' ) ) : ?>
					<p><?php echo esc_html( ( $ys_mcp_is_admin ? '綁定帳號' : '你' ) . '的核准規則是「' . YSApprovalRules::LABELS[ YSApprovalRules::NONE ] . '」：工具設「要核准」也直接執行、不開核准單（每一筆記在稽核紀錄）；「永遠要核准」的工具與依輸入算破壞性的呼叫照樣要網站管理員核准。' ); ?></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<?php if ( [] === $ys_mcp['grant_groups'] ) : ?>
			<p class="ysca-field__hint"><?php echo esc_html( $ys_mcp_is_admin ? '目前沒有任何已註冊的工具。' : '目前沒有你可以勾的工具。請網站管理員確認你的權限上限。' ); ?></p>
		<?php else : ?>
			<?php YSAdminMenu::include_template( 'partials/grants-table.php', $ys_mcp ); ?>
		<?php endif; ?>
	</div>
</section>

<?php if ( $ys_mcp_is_admin ) : ?>
<section class="ysca-card" id="ys-mcp-part-routes" role="tabpanel" aria-labelledby="ys-mcp-tab-routes" data-ys-mcp-part="routes">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">REST 路由授權</h3><p class="ysca-card__sub">給「呼叫 REST 路由」（rest-request）工具用：預設什麼路由都不能叫，這裡逐條（或整個 namespace）授權。GET＝讀、寫入＝POST／PUT／PATCH、刪除＝DELETE；授權上層前綴會涵蓋底下所有路由。代理還要先在「工具授權」勾選 rest-request 工具，而且這個工具要在綁定帳號的權限上限內。標「封鎖」的永遠不能授權（YS MCP 自己、登入權杖、外掛安裝、金流退款請款…）。</p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['route_groups'] ) : ?>
			<p class="ysca-field__hint">網站沒有可列出的 REST 路由。</p>
		<?php else : ?>
		<form data-ys-mcp-form="ys_mcp_route_grants_save" data-ys-mcp-skip-empty>
			<input type="hidden" name="agent_id" value="<?php echo esc_attr( (string) $ys_mcp_id ); ?>">
			<p class="ysca-field ys-mcp-search">
				<label class="screen-reader-text" for="ys-mcp-route-search">搜尋路由</label>
				<input type="search" id="ys-mcp-route-search" class="ysca-input" placeholder="搜尋路由，例：/wp/v2/posts" data-ys-mcp-route-search autocomplete="off">
			</p>
			<?php foreach ( $ys_mcp['route_groups'] as $ys_mcp_ns => $ys_mcp_group ) : ?>
				<details class="ys-mcp-routes" data-ys-mcp-route-group <?php echo $ys_mcp_group['granted'] ? 'open' : ''; ?>>
					<summary><code><?php echo esc_html( (string) $ys_mcp_ns ); ?></code> <small>（<?php echo esc_html( (string) count( $ys_mcp_group['rows'] ) ); ?> 條）</small>
						<?php if ( $ys_mcp_group['granted'] ) : ?><span class="ysca-badge ysca-badge--success">已授權</span><?php endif; ?>
					</summary>
					<div class="ys-admin-table-frame">
						<table class="ysca-table ys-admin-table--compact">
							<thead><tr><th scope="col">路由</th><th scope="col">GET（讀）</th><th scope="col">寫入</th><th scope="col">刪除</th></tr></thead>
							<tbody>
							<?php foreach ( $ys_mcp_group['rows'] as $ys_mcp_row ) : ?>
								<tr data-ys-mcp-route="<?php echo esc_attr( strtolower( (string) $ys_mcp_row['prefix'] ) ); ?>">
									<td>
										<code class="ys-mcp-toolname"><?php echo esc_html( (string) $ys_mcp_row['prefix'] ); ?></code>
										<?php if ( $ys_mcp_row['root'] ) : ?><span class="ysca-badge ysca-badge--neutral">整組</span><?php endif; ?>
										<?php if ( '' !== $ys_mcp_row['sensitive'] ) : ?><p class="ysca-field__hint">注意：<?php echo esc_html( (string) $ys_mcp_row['sensitive'] ); ?></p><?php endif; ?>
									</td>
									<?php foreach ( $ys_mcp_row['cells'] as $ys_mcp_cell ) : ?>
										<td>
											<?php if ( 'blocked' === $ys_mcp_cell['state'] ) : ?>
												<span class="ysca-badge ysca-badge--danger" title="<?php echo esc_attr( (string) $ys_mcp_cell['reason'] ); ?>">封鎖</span>
											<?php elseif ( 'na' === $ys_mcp_cell['state'] ) : ?>
												<span aria-label="沒有這類方法">—</span>
											<?php else : ?>
												<select class="ysca-select ysca-select--sm" name="routes[<?php echo esc_attr( (string) $ys_mcp_cell['key'] ); ?>]" aria-label="<?php echo esc_attr( (string) $ys_mcp_cell['key'] ); ?>">
													<option value="" <?php selected( $ys_mcp_cell['mode'], '' ); ?>>不授權</option>
													<option value="auto" <?php selected( $ys_mcp_cell['mode'], 'auto' ); ?>>自動</option>
													<option value="approval" <?php selected( $ys_mcp_cell['mode'], 'approval' ); ?>>要核准</option>
												</select>
												<?php if ( '' !== $ys_mcp_cell['inherited'] ) : ?><small class="ysca-field__hint">上層已授權（<?php echo esc_html( (string) $ys_mcp_cell['inherited'] ); ?>）</small><?php endif; ?>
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
				<button type="submit" class="ysca-btn ysca-btn--primary">儲存路由授權</button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
		<?php endif; ?>
	</div>
</section>
<?php endif; ?>

<section class="ysca-card" id="ys-mcp-part-oauth" role="tabpanel" aria-labelledby="ys-mcp-tab-oauth" data-ys-mcp-part="oauth">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">OAuth 連線</h3><p class="ysca-card__sub">claude.ai、ChatGPT 等網頁版 AI 經由 OAuth 授權連到這個<?php echo esc_html( $ys_mcp_noun ); ?>後會列在這裡，權限和金鑰一樣。撤銷後客戶端要重新授權；停用、改綁帳號也會撤銷全部連線。</p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['connections'] ) : ?>
			<p class="ysca-field__hint">目前沒有 OAuth 連線。</p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact">
					<thead>
						<tr>
							<th scope="col">客戶端</th>
							<th scope="col">回呼主機</th>
							<th scope="col">授權時間</th>
							<th scope="col">最後使用</th>
							<th scope="col" data-ys-mcp-act>動作</th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp['connections'] as $ys_mcp_conn ) : ?>
						<?php
						$ys_mcp_client = $ys_mcp['oauth_clients'][ (string) $ys_mcp_conn['client_id'] ] ?? null;
						$ys_mcp_cname  = $ys_mcp_client && '' !== (string) $ys_mcp_client['client_name'] ? (string) $ys_mcp_client['client_name'] : '未命名客戶端';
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
									<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'oauth_revoke' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-family="<?php echo esc_attr( (string) $ys_mcp_conn['family_id'] ); ?>" data-confirm="撤銷後這個客戶端要重新授權才能再連線。確定撤銷？">撤銷</button>
									<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<div class="ys-admin-actions">
				<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'oauth_revoke' ); ?>" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-family="all" data-confirm="撤銷這個<?php echo esc_attr( $ys_mcp_noun ); ?>的全部 OAuth 連線？客戶端都要重新授權。">全部撤銷</button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		<?php endif; ?>
	</div>
</section>
<?php endif; ?>
