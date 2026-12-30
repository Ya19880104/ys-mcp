<?php
/**
 * 稽核紀錄（系統設定：全站；連線 AI 助理的「我的使用紀錄」：只有自己名下代理的紀錄；MCP 主控台的「使用紀錄」：全站）
 *
 * 工具名稱、說明、參數用 YSApprovalPreview::esc_literal() 逐字顯示（內容裡的 &#92; 這類實體不會被瀏覽器解碼）。
 * ctx＝console（0.4.0-beta.1）：多「帳號」篩選與 CSV 匯出；參數只給看得到的人（YSConsoleAccess::can_see_content），其他顯示「權限不足」。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Policy\YSConsoleAccess;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

$ys_mcp_own     = 'connect' === ( $ys_mcp['ctx'] ?? '' );
$ys_mcp_console = 'console' === ( $ys_mcp['ctx'] ?? '' );
$ys_mcp_slug    = $ys_mcp_own ? YSConnectPage::PAGE_SLUG : ( $ys_mcp_console ? YSConsolePage::PAGE_SLUG : YSAdminMenu::PAGE_SLUG );
$ys_mcp_tab     = $ys_mcp_own ? 'activity' : ( $ys_mcp_console ? 'logs' : 'audit' );
$ys_mcp_f       = $ys_mcp['filters'];
$ys_mcp_rows    = $ys_mcp['result']['rows'];
$ys_mcp_seen    = []; // 主控台：每個帳號的參數看不看得到（同一帳號只算一次）。
$ys_mcp_viewer  = get_current_user_id();
?>
<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php echo esc_html( $ys_mcp_own ? '我的使用紀錄' : ( $ys_mcp_console ? '使用紀錄' : '稽核紀錄' ) ); ?></h3><p class="ysca-card__sub"><?php echo esc_html( $ys_mcp_own ? '你名下的連線做過的事。' : ( $ys_mcp_console ? '全站連線做過的事。' : '' ) ); ?>每一次工具呼叫（成功、被拒、待核准、錯誤）都會記一筆；參數裡的密碼、金鑰會先遮蔽。代理（連線）的建立、改設定、授權、重新產生金鑰、停用／啟用、撤銷、刪除也各記一筆，寫明是誰（管理員、本人、WP-CLI 或主控台）做的，不記金鑰。保留 <?php echo esc_html( (string) (int) YSSettings::get( 'audit_retention_days' ) ); ?> 天<?php echo esc_html( $ys_mcp_own || $ys_mcp_console ? '' : '（在「OAuth 與進階設定」調整）' ); ?>。金鑰錯誤的請求不記錄（避免被掃描灌爆），金鑰正確但被拒（停用、到期、IP 不符）會記。</p></div></div>
	<div class="ysca-card__body">
		<form method="get" class="ys-mcp-filterbar" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( $ys_mcp_slug ); ?>">
			<input type="hidden" name="tab" value="<?php echo esc_attr( $ys_mcp_tab ); ?>">
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-f-ability">工具</label>
				<input class="ysca-input" type="search" id="ys-mcp-f-ability" name="ability" value="<?php echo esc_attr( $ys_mcp_f['ability'] ); ?>" placeholder="例：post-update">
			</div>
			<button type="button" class="ys-mcp-more ys-mcp-filterbar__toggle" data-ys-mcp-filter-toggle aria-expanded="false" aria-controls="ys-mcp-f-more">更多篩選條件</button>
			<div class="ys-mcp-filterbar__more" id="ys-mcp-f-more">
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-f-agent"><?php echo esc_html( $ys_mcp_own || $ys_mcp_console ? '連線' : '代理' ); ?></label>
					<select class="ysca-select" id="ys-mcp-f-agent" name="agent_id">
						<option value="0">全部</option>
						<?php foreach ( $ys_mcp['agents'] as $ys_mcp_aid => $ys_mcp_aname ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_aid ); ?>" <?php selected( (int) $ys_mcp_f['agent_id'], (int) $ys_mcp_aid ); ?>><?php echo esc_html( $ys_mcp_aname ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<?php if ( isset( $ys_mcp['users'] ) && $ys_mcp_console ) : ?>
					<div class="ysca-field">
						<label class="ysca-field__label" for="ys-mcp-f-user">帳號</label>
						<select class="ysca-select" id="ys-mcp-f-user" name="user_id">
							<option value="0">全部</option>
							<?php foreach ( $ys_mcp['users'] as $ys_mcp_uid => $ys_mcp_ulabel ) : ?>
								<option value="<?php echo esc_attr( (string) $ys_mcp_uid ); ?>" <?php selected( (int) $ys_mcp_f['user_id'], (int) $ys_mcp_uid ); ?>><?php echo esc_html( (string) $ys_mcp_ulabel ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				<?php endif; ?>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-f-result">結果</label>
					<select class="ysca-select" id="ys-mcp-f-result" name="result">
						<option value="">全部</option>
						<?php foreach ( YSAuditRepository::RESULTS as $ys_mcp_key => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( $ys_mcp_key ); ?>" <?php selected( $ys_mcp_f['result'], $ys_mcp_key ); ?>><?php echo esc_html( $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-f-from">從</label>
					<input class="ysca-input" type="date" id="ys-mcp-f-from" name="from" value="<?php echo esc_attr( $ys_mcp_f['from'] ); ?>">
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-f-to">到</label>
					<input class="ysca-input" type="date" id="ys-mcp-f-to" name="to" value="<?php echo esc_attr( $ys_mcp_f['to'] ); ?>">
				</div>
			</div>
			<div class="ys-admin-actions">
				<button type="submit" class="ysca-btn">篩選</button>
				<a class="ysca-btn ysca-btn--ghost" href="<?php echo esc_url( YSAdminMenu::url( $ys_mcp_tab, [], $ys_mcp_slug ) ); ?>">清除</a>
				<?php if ( ! empty( $ys_mcp['csv_url'] ) ) : ?>
					<a class="ysca-btn ysca-btn--ghost" href="<?php echo esc_url( (string) $ys_mcp['csv_url'] ); ?>">匯出 CSV</a>
				<?php endif; ?>
			</div>
		</form>
		<?php if ( ! empty( $ys_mcp['csv_url'] ) ) : ?>
			<p class="ysca-field__hint">CSV 照目前的篩選匯出（最多 <?php echo esc_html( number_format_i18n( YSConsolePage::CSV_MAX ) ); ?> 筆），只有表格上的欄位，不含參數內容。</p>
		<?php endif; ?>

		<?php if ( [] === $ys_mcp_rows ) : ?>
			<p class="ysca-field__hint">沒有符合的紀錄。</p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-audit ys-mcp-brief">
					<thead>
						<tr>
							<th scope="col" class="ys-mcp-nowrap">時間</th>
							<th scope="col">代理</th>
							<th scope="col" class="ys-mcp-col-tool" data-ys-mcp-keep>工具</th>
							<th scope="col" class="ys-mcp-nowrap" data-ys-mcp-side>結果</th>
							<th scope="col">說明</th>
							<th scope="col" class="ys-mcp-nowrap">參數</th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp_rows as $ys_mcp_row ) : ?>
						<?php $ys_mcp_user = get_userdata( (int) $ys_mcp_row['user_id'] ); ?>
						<tr>
							<td class="ys-mcp-nowrap"><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['created_at'] ) ); ?><br><small><?php echo esc_html( (string) $ys_mcp_row['ip'] ); ?><?php echo (int) $ys_mcp_row['duration_ms'] > 0 ? esc_html( ' · ' . (int) $ys_mcp_row['duration_ms'] . ' ms' ) : ''; ?></small></td>
							<td><?php echo esc_html( $ys_mcp['agents'][ (int) $ys_mcp_row['agent_id'] ] ?? '#' . (int) $ys_mcp_row['agent_id'] ); ?><br><small><?php echo esc_html( $ys_mcp_user ? $ys_mcp_user->user_login : '' ); ?></small></td>
							<td><code class="ys-mcp-toolname"><?php echo YSApprovalPreview::esc_literal( '' !== (string) $ys_mcp_row['ability'] ? YSAbilityPolicy::tool_name( (string) $ys_mcp_row['ability'] ) : '—' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape（逐字顯示） ?></code></td>
							<td>
								<?php echo YSAdminMenu::result_badge( (string) $ys_mcp_row['result'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
								<?php if ( '' !== (string) $ys_mcp_row['error_code'] ) : ?>
									<br><small><code class="ys-mcp-code-wrap"><?php echo esc_html( (string) $ys_mcp_row['error_code'] ); ?></code></small>
								<?php endif; ?>
								<?php if ( (int) $ys_mcp_row['approval_id'] > 0 ) : ?>
									<br><small>核准單 #<?php echo esc_html( (string) (int) $ys_mcp_row['approval_id'] ); ?></small>
								<?php endif; ?>
							</td>
							<td class="ys-mcp-audit__msg"><?php echo YSApprovalPreview::esc_literal( (string) $ys_mcp_row['message'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape（逐字顯示） ?></td>
							<?php
							$ys_mcp_ruid = (int) $ys_mcp_row['user_id'];
							if ( $ys_mcp_console && ! isset( $ys_mcp_seen[ $ys_mcp_ruid ] ) ) {
								$ys_mcp_seen[ $ys_mcp_ruid ] = YSConsoleAccess::can_see_content( $ys_mcp_viewer, $ys_mcp_ruid, 'audit' );
							}
							?>
							<td>
								<?php if ( '' !== (string) $ys_mcp_row['input_summary'] && $ys_mcp_console && ! $ys_mcp_seen[ $ys_mcp_ruid ] ) : ?>
									<span class="ysca-badge ysca-badge--neutral">權限不足</span>
								<?php elseif ( '' !== (string) $ys_mcp_row['input_summary'] ) : ?>
									<details class="ys-mcp-preview"><summary>查看</summary><pre class="ys-mcp-pre"><?php echo YSApprovalPreview::esc_literal( (string) $ys_mcp_row['input_summary'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape（逐字顯示） ?></pre></details>
								<?php else : ?>
									—
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php echo YSAdminMenu::pagination( (int) $ys_mcp['result']['total'], (int) $ys_mcp['page'], (int) $ys_mcp['per_page'], $ys_mcp_tab, $ys_mcp_f, $ys_mcp_slug ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
		<?php endif; ?>
	</div>
</section>
