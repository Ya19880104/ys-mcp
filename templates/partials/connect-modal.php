<?php
/**
 * 連線 AI 助理：建立／編輯連線的彈窗（中央 .ysca-modal＋.ysca-wizard）
 *
 * 建立：1 你要用哪個 AI → 2 基本資料（到期日、IP 收在「進階」）→ 3 選擇權限（共用權限元件）→ 按「建立連線」→ 4 連線資訊。
 *   名稱、說明、到期、IP、用戶端與權限一次送出 ys_mcp_connect_agent_create；ChatGPT、claude.ai、Codex 不產生金鑰。
 *   IP 白名單的提醒（data-ys-mcp-hosted-only）只在選了 hosted 的用戶端（ChatGPT、claude.ai：從它們自己的伺服器連過來）時顯示；
 *   Codex 從使用者自己的電腦連線，不提醒。
 * 編輯（列表的「編輯」）：只有 2 基本資料、3 選擇權限，兩步都能儲存；送 ys_mcp_connect_agent_update＋with_grants=1。
 * 權限選法跟建立一樣；不能勾的工具停用並寫原因。焦點鎖在彈窗內、Esc 關閉、關閉後焦點回到觸發的按鈕（assets/js/ys-mcp-admin.js）。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSConnectPage::data_for( 'connections' )：clients、grant_groups、lock、approval_rule（1.4.0）、summary、guide。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSApprovalRoute;
use YangSheep\MCP\Policy\YSApprovalRules;

defined( 'ABSPATH' ) || exit;

$ys_mcp_steps = [
	'client' => '選擇 AI',
	'basic'  => '基本資料',
	'grants' => '選擇權限',
	'done'   => '連線資訊',
];
$ys_mcp_n     = 0;
?>
<div class="ysca-modal-backdrop ys-mcp-modal" data-ys-mcp-modal="connect" hidden>
	<div class="ysca-modal ysca-modal--xl" role="dialog" aria-modal="true" aria-labelledby="ys-mcp-cm-title">
		<div class="ysca-modal__head">
			<h2 class="ysca-modal__title" id="ys-mcp-cm-title" data-ys-mcp-modal-title>建立連線</h2>
			<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" data-ys-mcp-modal-close aria-label="關閉視窗"><span aria-hidden="true">×</span></button>
		</div>
		<form class="ysca-modal__body" data-ys-mcp-connform novalidate>
			<input type="hidden" name="agent_id" value="">
			<div class="ysca-wizard">
				<div class="ysca-wizard__steps" role="list" aria-label="建立連線的步驟">
					<?php foreach ( $ys_mcp_steps as $ys_mcp_key => $ys_mcp_label ) : ?>
						<?php ++$ys_mcp_n; ?>
						<div role="listitem" class="ysca-wizard__step <?php echo 1 === $ys_mcp_n ? 'is-active' : 'is-pending'; ?>" data-ys-mcp-cstep="<?php echo esc_attr( $ys_mcp_key ); ?>">
							<span class="ysca-wizard__step-number" data-ys-mcp-cstep-no><?php echo esc_html( (string) $ys_mcp_n ); ?></span>
							<span class="ysca-wizard__step-label"><?php echo esc_html( $ys_mcp_label ); ?></span>
						</div>
					<?php endforeach; ?>
				</div>

				<div class="ysca-wizard__panel" data-ys-mcp-cpanel="client">
					<div class="ysca-wizard__panel-header">
						<h3 class="ysca-wizard__panel-title">你要用哪個 AI？</h3>
						<p class="ysca-wizard__panel-body">ChatGPT、Claude 網頁版（claude.ai）、Claude Desktop 和 Codex（桌面版 App、Codex CLI）是登入這個網站授權（OAuth），不會產生金鑰；Claude Code、Cursor 等用金鑰。</p>
					</div>
					<fieldset class="ys-admin-choice">
						<legend class="screen-reader-text">AI 用戶端</legend>
						<?php foreach ( (array) $ys_mcp['clients'] as $ys_mcp_slug => $ys_mcp_client ) : ?>
							<label>
								<input type="radio" name="client" value="<?php echo esc_attr( (string) $ys_mcp_slug ); ?>" data-ys-mcp-auth="<?php echo esc_attr( (string) $ys_mcp_client['auth'] ); ?>" data-ys-mcp-default-name="<?php echo esc_attr( (string) $ys_mcp_client['name'] ); ?>"<?php echo empty( $ys_mcp_client['hosted'] ) ? '' : ' data-ys-mcp-hosted="1"'; ?>>
								<span>
									<strong><?php echo esc_html( (string) $ys_mcp_client['label'] ); ?></strong>
									<span class="ysca-badge <?php echo 'oauth' === $ys_mcp_client['auth'] ? 'ysca-badge--info' : 'ysca-badge--neutral'; ?>"><?php echo esc_html( 'oauth' === $ys_mcp_client['auth'] ? 'OAuth，不用金鑰' : '用金鑰' ); ?></span><br>
									<span class="ysca-field__hint"><?php echo esc_html( (string) $ys_mcp_client['hint'] ); ?></span>
								</span>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<div class="ysca-wizard__panel-actions">
						<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
						<button type="button" class="ysca-btn" data-ys-mcp-modal-close>取消</button>
						<button type="button" class="ysca-btn ysca-btn--primary" data-ys-mcp-cnext>下一步</button>
					</div>
				</div>

				<div class="ysca-wizard__panel" data-ys-mcp-cpanel="basic" hidden>
					<div class="ysca-wizard__panel-header">
						<h3 class="ysca-wizard__panel-title">基本資料</h3>
						<p class="ysca-wizard__panel-body">名稱用來分辨不同的 AI（授權頁、列表、使用紀錄都看得到）。</p>
					</div>
					<div class="ysca-field">
						<label class="ysca-field__label ysca-field__label--required" for="ys-mcp-cm-name">名稱</label>
						<input class="ysca-input ys-admin-w-md" type="text" id="ys-mcp-cm-name" name="name" maxlength="191" required placeholder="例：Claude Code（辦公室電腦）">
					</div>
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-mcp-cm-desc">說明</label>
						<textarea class="ysca-textarea ys-admin-w-md" id="ys-mcp-cm-desc" name="description" rows="2"></textarea>
					</div>
					<details class="ysca-card ys-admin-details ys-mcp-cm-advanced" data-ys-mcp-advanced>
						<summary class="ysca-card__head"><div><h4 class="ysca-card__title">進階：到期日、IP 白名單</h4><p class="ysca-card__sub">不填＝不到期、不限 IP。</p></div></summary>
						<div class="ysca-card__body">
							<div class="ys-admin-note ys-admin-note--info" data-ys-mcp-tighten-note hidden><p>這個連線是網站管理員替你建立的：到期日與 IP 白名單只能收緊（提早到期、減少 IP），不能放寬。</p></div>
							<div class="ysca-field">
								<label class="ysca-field__label" for="ys-mcp-cm-exp">到期日</label>
								<input class="ysca-input ys-admin-w-sm" type="date" id="ys-mcp-cm-exp" name="expires_at">
								<p class="ysca-field__hint">當天 23:59（網站時區）後失效。留空＝不到期。</p>
							</div>
							<div class="ysca-field">
								<label class="ysca-field__label" for="ys-mcp-cm-ip">IP 白名單</label>
								<textarea class="ysca-textarea ys-admin-w-md" id="ys-mcp-cm-ip" name="ip_allowlist" rows="2" placeholder="一行一個，可填 IPv4、IPv6 或 CIDR（例 203.0.113.0/24）"></textarea>
								<p class="ysca-field__hint">留空＝不限 IP。<span data-ys-mcp-hosted-only hidden>ChatGPT、claude.ai 是從它們自己的伺服器連過來，設了白名單會連不上，請留空。</span></p>
							</div>
						</div>
					</details>
					<div class="ysca-wizard__panel-actions">
						<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
						<button type="button" class="ysca-btn" data-ys-mcp-cprev data-ys-mcp-create-only>上一步</button>
						<button type="button" class="ysca-btn" data-ys-mcp-csave data-ys-mcp-edit-only hidden>儲存</button>
						<button type="button" class="ysca-btn ysca-btn--primary" data-ys-mcp-cnext>下一步：選擇權限</button>
					</div>
				</div>

				<div class="ysca-wizard__panel" data-ys-mcp-cpanel="grants" hidden>
					<div class="ysca-wizard__panel-header">
						<h3 class="ysca-wizard__panel-title">選擇權限</h3>
						<p class="ysca-wizard__panel-body">
							AI 只能用你勾的工具。你的權限上限：<strong><?php echo esc_html( (string) $ys_mcp['summary'] ); ?></strong>；超出上限或你的帳號沒有權限的工具不能勾。
							「自動」＝直接執行；「要核准」＝先送核准單，<?php echo esc_html( YSApprovalRoute::lead( get_current_user_id() ) ); ?>核准後才執行。
							<?php echo ! empty( $ys_mcp['lock'] ) ? esc_html( '你的角色設定為「只有管理員能核准」：破壞性工具一律要核准，由網站管理員核准。' ) : ''; ?>
							<?php echo YSApprovalRules::NONE === ( $ys_mcp['approval_rule'] ?? '' ) ? esc_html( '依核准規則：' . YSApprovalRules::LABELS[ YSApprovalRules::NONE ] . '。你的 AI 呼叫不開核准單，「要核准」也直接執行；「永遠要核准」的工具與依輸入算破壞性的呼叫照樣要網站管理員核准。' ) : ''; ?>
						</p>
					</div>
					<?php
					YSAdminMenu::include_template(
						'partials/grants-table.php',
						[
							'ctx'          => 'connect',
							'grant_groups' => $ys_mcp['grant_groups'],
							'lock'         => $ys_mcp['lock'],
							'approval_rule' => $ys_mcp['approval_rule'] ?? '',
							'embed'        => true,
							'id'           => 'ys-mcp-cm-g',
						]
					);
					?>
					<div class="ysca-wizard__panel-actions">
						<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
						<button type="button" class="ysca-btn" data-ys-mcp-cprev>上一步</button>
						<button type="submit" class="ysca-btn ysca-btn--primary" data-ys-mcp-ccreate data-ys-mcp-create-only>建立連線</button>
						<button type="button" class="ysca-btn ysca-btn--primary" data-ys-mcp-csave data-ys-mcp-edit-only hidden>儲存</button>
					</div>
				</div>

				<div class="ysca-wizard__panel" data-ys-mcp-cpanel="done" hidden>
					<div class="ysca-wizard__panel-header">
						<h3 class="ysca-wizard__panel-title">連線資訊</h3>
					</div>
					<?php
					YSAdminMenu::include_template(
						'partials/connection-info.php',
						[
							'guide' => $ys_mcp['guide'],
							'id'    => 'ys-mcp-cm',
						]
					);
					?>
					<div class="ysca-wizard__panel-actions">
						<button type="button" class="ysca-btn ysca-btn--primary" data-ys-mcp-modal-close>完成</button>
					</div>
				</div>
			</div>
		</form>
	</div>
</div>
