<?php
/**
 * MCP 主控台：帳號（有連線的帳號、連線數、角色、權限上限從哪來、核准規則、主控台權限）
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSConsolePage::data_for( 'accounts' )。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSConsoleAccess;

defined( 'ABSPATH' ) || exit;
?>
<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">有連線的帳號</h3><p class="ysca-card__sub">連線綁定的 WordPress 帳號。AI 以這個帳號的身分操作；能用的工具不會超過「存取政策」給這個帳號的權限上限（下面列出上限來自哪一筆）。</p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['rows'] ) : ?>
			<p class="ysca-field__hint">還沒有任何連線。</p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-brief">
					<thead>
						<tr>
							<th scope="col">帳號</th>
							<th scope="col">角色</th>
							<th scope="col" class="ys-mcp-nowrap" data-ys-mcp-keep>連線</th>
							<th scope="col" data-ys-mcp-keep>權限上限</th>
							<th scope="col">核准</th>
							<th scope="col">最後使用</th>
							<th scope="col" class="ys-mcp-nowrap">主控台</th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp['rows'] as $ys_mcp_row ) : ?>
						<?php $ys_mcp_uid = (int) $ys_mcp_row['user_id']; ?>
						<tr>
							<td>
								<strong><?php echo esc_html( (string) $ys_mcp_row['label'] ); ?></strong>
								<?php if ( ! $ys_mcp_row['exists'] ) : ?><br><span class="ysca-badge ysca-badge--danger">帳號已不在</span><?php endif; ?>
								<br><small><a href="<?php echo esc_url( YSConsolePage::url( 'connections', [ 'user_id' => $ys_mcp_uid ] ) ); ?>">看連線</a> · <a href="<?php echo esc_url( YSConsolePage::url( 'logs', [ 'user_id' => $ys_mcp_uid ] ) ); ?>">看紀錄</a></small>
							</td>
							<td><?php echo esc_html( [] === $ys_mcp_row['roles'] ? '—' : implode( '、', $ys_mcp_row['roles'] ) ); ?></td>
							<td><?php echo esc_html( (int) $ys_mcp_row['active'] . '／' . (int) $ys_mcp_row['total'] ); ?><br><small>啟用／全部</small></td>
							<td>
								<?php echo YSAdminMenu::policy_badge( (bool) $ys_mcp_row['allowed'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
								<?php if ( '' !== (string) $ys_mcp_row['ceiling'] ) : ?><br><strong><?php echo esc_html( (string) $ys_mcp_row['ceiling'] ); ?></strong><?php endif; ?>
								<?php foreach ( $ys_mcp_row['sources'] as $ys_mcp_src ) : ?>
									<br><small><?php echo esc_html( (string) $ys_mcp_src ); ?></small>
								<?php endforeach; ?>
							</td>
							<td><?php echo esc_html( YSApprovalRules::NONE === ( $ys_mcp_row['approval_rule'] ?? '' ) ? YSApprovalRules::LABELS[ YSApprovalRules::NONE ] : ( $ys_mcp_row['self_approve'] ? '可以核准自己的單' : '只有管理員能核准' ) ); ?></td>
							<td><?php echo esc_html( YSAdminMenu::local_time( '' !== (string) $ys_mcp_row['last_used'] ? (string) $ys_mcp_row['last_used'] : null ) ); ?></td>
							<td><?php echo esc_html( YSConsoleAccess::LEVEL_LABELS[ (string) $ys_mcp_row['console'] ] ?? '—' ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php echo YSAdminMenu::pagination( (int) $ys_mcp['total'], (int) $ys_mcp['page'], (int) $ys_mcp['per_page'], 'accounts', [], YSConsolePage::PAGE_SLUG ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
		<?php endif; ?>
	</div>
</section>
