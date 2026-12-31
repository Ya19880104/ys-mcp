<?php
/**
 * MCP 主控台：單一連線（唯讀明細；管理級多停用、啟用、撤銷）
 *
 * 金鑰只顯示狀態（有效／已作廢／已撤銷），不顯示前綴；OAuth 連線只顯示客戶端名稱、時間與 IP。
 * 刪除、重新產生金鑰、改授權不在這裡（只有網站管理員在「MCP 系統設定」）。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSConsolePage::data_for( 'connections' )（帶 agent）。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSConsoleAccess;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

$ys_mcp_agent = $ys_mcp['agent'];
$ys_mcp_id    = (int) $ys_mcp_agent['id'];
$ys_mcp_keys  = [
	'valid'   => __( '有效', 'ys-mcp' ),
	'keyless' => __( '不用金鑰（OAuth）', 'ys-mcp' ),
	'void'    => __( '已作廢（要重新產生）', 'ys-mcp' ),
	'revoked' => __( '已撤銷', 'ys-mcp' ),
];
?>
<p class="ys-mcp-back"><a href="<?php echo esc_url( YSConsolePage::url( 'connections' ) ); ?>"><?php esc_html_e( '‹ 回到全部連線', 'ys-mcp' ); ?></a></p>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php echo esc_html( (string) $ys_mcp_agent['name'] ); ?></h3><p class="ysca-card__sub"><?php echo esc_html( '' !== (string) $ys_mcp_agent['description'] ? (string) $ys_mcp_agent['description'] : sprintf( /* translators: %s: 連線編號 */ __( '連線 #%s', 'ys-mcp' ), $ys_mcp_id ) ); ?></p></div></div>
	<div class="ysca-card__body ys-admin-stack">
		<div class="ys-admin-table-frame">
			<table class="ysca-table ys-admin-table--compact ys-mcp-phrase">
				<tbody>
					<tr><th scope="row"><?php esc_html_e( '狀態', 'ys-mcp' ); ?></th><td>
						<?php echo YSAdminMenu::agent_status_badge( $ys_mcp_agent ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
						<?php if ( ! empty( $ys_mcp['expiring'] ) ) : ?><span class="ysca-badge ysca-badge--warning"><?php esc_html_e( '快到期', 'ys-mcp' ); ?></span><?php endif; ?>
						<?php if ( '' !== (string) $ys_mcp['disabled_by'] ) : ?><br><small><?php echo esc_html( sprintf( /* translators: %s: 誰停用的 */ __( '停用者：%s', 'ys-mcp' ), (string) $ys_mcp['disabled_by'] ) ); ?></small><?php endif; ?>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( '綁定帳號', 'ys-mcp' ); ?></th><td><?php echo esc_html( (string) $ys_mcp['user_label'] ); ?> <?php echo YSAdminMenu::policy_badge( (bool) $ys_mcp['allowed'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?><?php if ( ! empty( $ys_mcp['user_missing'] ) ) : ?> <span class="ysca-badge ysca-badge--danger"><?php esc_html_e( '帳號已不在', 'ys-mcp' ); ?></span><?php endif; ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( '建立者', 'ys-mcp' ); ?></th><td><?php echo esc_html( (string) $ys_mcp['creator_label'] . ' · ' . YSAdminMenu::local_time( $ys_mcp_agent['created_at'] ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( '金鑰', 'ys-mcp' ); ?></th><td><?php echo esc_html( in_array( $ys_mcp_agent['key_state'], [ 'revoked', 'keyless' ], true ) ? $ys_mcp_keys[ $ys_mcp_agent['key_state'] ] : sprintf( /* translators: 1: 金鑰狀態 2: 時間 */ __( '%1$s，產生於 %2$s', 'ys-mcp' ), $ys_mcp_keys[ $ys_mcp_agent['key_state'] ] ?? '—', YSAdminMenu::local_time( $ys_mcp_agent['key_created_at'] ) ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( '到期', 'ys-mcp' ); ?></th><td><?php echo esc_html( empty( $ys_mcp_agent['expires_at'] ) ? __( '不到期', 'ys-mcp' ) : YSAdminMenu::local_time( $ys_mcp_agent['expires_at'] ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( '最後使用', 'ys-mcp' ); ?></th><td><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_agent['last_used_at'] ) . ( '' !== (string) $ys_mcp_agent['last_used_ip'] ? ' · ' . (string) $ys_mcp_agent['last_used_ip'] : '' ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'IP 白名單', 'ys-mcp' ); ?></th><td>
						<?php if ( [] === $ys_mcp['ips'] ) : ?>
							<?php esc_html_e( '不限 IP', 'ys-mcp' ); ?>
						<?php else : ?>
							<?php foreach ( $ys_mcp['ips'] as $ys_mcp_ip ) : ?><code class="ys-mcp-code-wrap"><?php echo esc_html( (string) $ys_mcp_ip ); ?></code> <?php endforeach; ?>
						<?php endif; ?>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( '待核准', 'ys-mcp' ); ?></th><td><?php echo esc_html( sprintf( /* translators: %s: 幾張 */ __( '%s 張', 'ys-mcp' ), (int) $ys_mcp['pending'] ) ); ?></td></tr>
				</tbody>
			</table>
		</div>
		<?php if ( YSConsoleAccess::MANAGE === $ys_mcp['level'] ) : ?>
			<div class="ys-admin-actions">
				<?php if ( ! empty( $ys_mcp['can_toggle'] ) ) : ?>
					<?php if ( YSAgentRepository::STATUS_ACTIVE === $ys_mcp['toggle_to'] ) : ?>
						<button type="button" class="ysca-btn" data-ys-mcp-action="ys_mcp_console_agent_status" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-status="active" data-confirm="<?php esc_attr_e( '重新啟用這個連線？金鑰恢復可用；OAuth 客戶端要重新授權。', 'ys-mcp' ); ?>"><?php esc_html_e( '重新啟用', 'ys-mcp' ); ?></button>
					<?php else : ?>
						<button type="button" class="ysca-btn" data-ys-mcp-action="ys_mcp_console_agent_status" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-status="disabled" data-confirm="<?php esc_attr_e( '停用這個連線？金鑰暫停、OAuth 連線撤銷、還沒用掉的核准單關閉。停用會記在稽核紀錄。', 'ys-mcp' ); ?>"><?php esc_html_e( '停用', 'ys-mcp' ); ?></button>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( ! empty( $ys_mcp['can_revoke'] ) ) : ?>
					<button type="button" class="ysca-btn ysca-btn--danger" data-ys-mcp-action="ys_mcp_console_agent_revoke" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="<?php esc_attr_e( '撤銷後金鑰與 OAuth 連線永久失效，不能復原（要再用得建新的連線）。確定撤銷？', 'ys-mcp' ); ?>"><?php esc_html_e( '撤銷', 'ys-mcp' ); ?></button>
				<?php endif; ?>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
			<?php if ( empty( $ys_mcp['can_toggle'] ) && empty( $ys_mcp['can_revoke'] ) && 'revoked' !== $ys_mcp['state'] ) : ?>
				<p class="ysca-field__hint"><?php esc_html_e( '這個連線綁定的帳號有你沒有的權限，或是由網站管理員停用的，要由網站管理員處理。', 'ys-mcp' ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $ys_mcp['is_admin'] ) ) : ?>
				<p class="ysca-field__hint"><?php echo YSAdminUi::html( sprintf( /* translators: %s: 網址 */ __( '刪除、重新產生金鑰、改授權與設定：到 <a href="%s">MCP 系統設定 → 全站連線</a>。', 'ys-mcp' ), esc_url( YSAdminMenu::url( 'connections', [ 'agent' => $ys_mcp_id ] ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 只留行內標籤 ?></p>
			<?php else : ?>
				<p class="ysca-field__hint"><?php esc_html_e( '刪除連線、重新產生金鑰、改授權只有網站管理員能在「MCP 系統設定」做。', 'ys-mcp' ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '權限上限與核准', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( 'AI 實際能用的工具＝這個連線的授權 ∩ 綁定帳號在「存取政策」的權限上限 ∩ 帳號本身的 WordPress 權限。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body ys-admin-stack">
		<p><?php echo YSAdminUi::html( sprintf( /* translators: %s: 工具範圍 */ __( '權限上限：<strong>%s</strong>', 'ys-mcp' ), esc_html( '' !== (string) $ys_mcp['ceiling'] ? (string) $ys_mcp['ceiling'] : __( '（不在存取政策裡，一個工具都不能用）', 'ys-mcp' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 只留行內標籤 ?></p>
		<?php if ( [] !== $ys_mcp['sources'] ) : ?>
			<ul class="ys-mcp-notes">
				<?php foreach ( $ys_mcp['sources'] as $ys_mcp_src ) : ?>
					<li><?php echo esc_html( (string) $ys_mcp_src ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<p><?php
			echo esc_html(
				YSApprovalRules::NONE === ( $ys_mcp['approval_rule'] ?? '' )
					? sprintf( /* translators: %s: 核准規則 */ __( '核准：依核准規則：%s（「永遠要核准」的工具與依輸入算破壞性的呼叫照樣要網站管理員核准）。', 'ys-mcp' ), YSApprovalRules::labels()[ YSApprovalRules::NONE ] )
					: ( $ys_mcp['self_approve']
						? __( '核准：綁定帳號可以核准自己的單（「永遠要核准」的工具除外）。', 'ys-mcp' )
						: __( '核准：破壞性工具的單要由網站管理員核准。', 'ys-mcp' ) )
			);
			?></p>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '工具授權（唯讀）', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php
	echo esc_html(
		[] !== $ys_mcp['gone']
			? sprintf( /* translators: 1: 授權的工具數 2: 上限內的工具數 3: 已不存在的工具數 4: REST 路由數 */ __( '已授權 %1$s 個，其中在權限上限內 %2$s 個（另 %3$s 個已不存在）；REST 路由授權 %4$s 條。', 'ys-mcp' ), count( $ys_mcp['granted'] ), (int) $ys_mcp['effective'], count( $ys_mcp['gone'] ), (int) $ys_mcp['routes'] )
			: sprintf( /* translators: 1: 授權的工具數 2: 上限內的工具數 3: REST 路由數 */ __( '已授權 %1$s 個，其中在權限上限內 %2$s 個；REST 路由授權 %3$s 條。', 'ys-mcp' ), count( $ys_mcp['granted'] ), (int) $ys_mcp['effective'], (int) $ys_mcp['routes'] )
	);
	?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['granted'] && [] === $ys_mcp['gone'] ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '這個連線還沒有授權任何工具。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-phrase">
					<thead><tr><th scope="col"><?php esc_html_e( '工具', 'ys-mcp' ); ?></th><th scope="col"><?php echo esc_html( YSAdminUi::pick( __( '分類|工具', 'ys-mcp' ) ) ); ?></th><th scope="col" class="ys-mcp-nowrap" data-ys-mcp-side><?php esc_html_e( '風險', 'ys-mcp' ); ?></th><th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '模式', 'ys-mcp' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $ys_mcp['granted'] as $ys_mcp_row ) : ?>
						<tr>
							<td>
								<strong><?php echo esc_html( (string) $ys_mcp_row['ability']->get_label() ); ?></strong>
								<code class="ys-mcp-toolname"><?php echo esc_html( YSAbilityPolicy::tool_name( (string) $ys_mcp_row['name'] ) ); ?></code>
								<?php if ( $ys_mcp_row['beyond'] ) : ?><span class="ysca-badge ysca-badge--warning"><?php esc_html_e( '超出權限上限', 'ys-mcp' ); ?></span><?php endif; ?>
								<?php if ( $ys_mcp_row['no_cap'] ) : ?><span class="ysca-badge ysca-badge--neutral"><?php esc_html_e( '帳號沒有權限', 'ys-mcp' ); ?></span><?php endif; ?>
							</td>
							<td><?php echo esc_html( (string) $ys_mcp_row['category'] ); ?></td>
							<td><?php echo YSAdminMenu::risk_badge( (string) $ys_mcp_row['risk'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?></td>
							<td><?php echo esc_html( $ys_mcp_row['always'] ? __( '永遠要核准', 'ys-mcp' ) : ( YSAbilityPolicy::MODE_AUTO === $ys_mcp_row['mode'] ? __( '自動', 'ys-mcp' ) : __( '要核准', 'ys-mcp' ) ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					<?php foreach ( $ys_mcp['gone'] as $ys_mcp_name ) : ?>
						<tr>
							<td><code class="ys-mcp-toolname"><?php echo esc_html( YSAbilityPolicy::tool_name( (string) $ys_mcp_name ) ); ?></code> <span class="ysca-badge ysca-badge--neutral"><?php esc_html_e( '工具已不在', 'ys-mcp' ); ?></span></td>
							<td>—</td><td>—</td><td>—</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( 'OAuth 連線', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( 'claude.ai、ChatGPT 等經 OAuth 授權連上這個連線的客戶端。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['oauth'] ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '沒有有效的 OAuth 連線。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-phrase">
					<thead><tr><th scope="col"><?php esc_html_e( '客戶端', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( '連上時間', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( '最後使用', 'ys-mcp' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $ys_mcp['oauth'] as $ys_mcp_conn ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $ys_mcp_conn['client'] ); ?></td>
							<td><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_conn['connected_at'] ) ); ?></td>
							<td><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_conn['last_used_at'] ) ); ?><?php if ( '' !== (string) $ys_mcp_conn['last_used_ip'] ) : ?><br><small><?php echo esc_html( (string) $ys_mcp_conn['last_used_ip'] ); ?></small><?php endif; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '最近紀錄', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php echo YSAdminUi::html( sprintf( /* translators: %s: 網址 */ __( '最近 10 筆；參數與完整紀錄到 <a href="%s">使用紀錄</a>。', 'ys-mcp' ), esc_url( YSConsolePage::url( 'logs', [ 'agent_id' => $ys_mcp_id ] ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 只留行內標籤 ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['recent'] ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '還沒有紀錄。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-audit ys-mcp-phrase">
					<thead><tr><th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '時間', 'ys-mcp' ); ?></th><th scope="col" class="ys-mcp-col-tool"><?php esc_html_e( '工具', 'ys-mcp' ); ?></th><th scope="col" class="ys-mcp-nowrap" data-ys-mcp-side><?php esc_html_e( '結果', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( '說明', 'ys-mcp' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $ys_mcp['recent'] as $ys_mcp_row ) : ?>
						<tr>
							<td><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['created_at'] ) ); ?><br><small><?php echo esc_html( (string) $ys_mcp_row['ip'] ); ?></small></td>
							<td><code class="ys-mcp-toolname"><?php echo YSApprovalPreview::esc_literal( '' !== (string) $ys_mcp_row['ability'] ? YSAbilityPolicy::tool_name( (string) $ys_mcp_row['ability'] ) : '—' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape（逐字顯示） ?></code></td>
							<td><?php echo YSAdminMenu::result_badge( (string) $ys_mcp_row['result'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?><?php if ( '' !== (string) $ys_mcp_row['error_code'] ) : ?><br><small><code class="ys-mcp-code-wrap"><?php echo esc_html( (string) $ys_mcp_row['error_code'] ); ?></code></small><?php endif; ?></td>
							<td class="ys-mcp-audit__msg"><?php echo YSApprovalPreview::esc_literal( (string) $ys_mcp_row['message'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape（逐字顯示） ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>
</section>
