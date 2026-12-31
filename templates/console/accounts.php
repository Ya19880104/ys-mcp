<?php
/**
 * MCP 主控台：帳號（有連線的帳號、連線數、角色、權限上限從哪來、核准規則、主控台權限）
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSConsolePage::data_for( 'accounts' )。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSConsoleAccess;

defined( 'ABSPATH' ) || exit;
?>
<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '有連線的帳號', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '連線綁定的 WordPress 帳號。AI 以這個帳號的身分操作；能用的工具不會超過「存取政策」給這個帳號的權限上限（下面列出上限來自哪一筆）。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['rows'] ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '還沒有任何連線。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-brief ys-mcp-phrase">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( '帳號', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '角色', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap" data-ys-mcp-keep><?php echo esc_html( YSAdminUi::pick( __( '連線|數量', 'ys-mcp' ) ) ); ?></th>
							<th scope="col" data-ys-mcp-keep><?php esc_html_e( '權限上限', 'ys-mcp' ); ?></th>
							<th scope="col"><?php echo esc_html( YSAdminUi::pick( __( '核准|欄名', 'ys-mcp' ) ) ); ?></th>
							<th scope="col"><?php esc_html_e( '最後使用', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '主控台', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp['rows'] as $ys_mcp_row ) : ?>
						<?php $ys_mcp_uid = (int) $ys_mcp_row['user_id']; ?>
						<tr>
							<td>
								<strong><?php echo esc_html( (string) $ys_mcp_row['label'] ); ?></strong>
								<?php if ( ! $ys_mcp_row['exists'] ) : ?><br><span class="ysca-badge ysca-badge--danger"><?php esc_html_e( '帳號已不在', 'ys-mcp' ); ?></span><?php endif; ?>
								<br><small><a href="<?php echo esc_url( YSConsolePage::url( 'connections', [ 'user_id' => $ys_mcp_uid ] ) ); ?>"><?php esc_html_e( '看連線', 'ys-mcp' ); ?></a> · <a href="<?php echo esc_url( YSConsolePage::url( 'logs', [ 'user_id' => $ys_mcp_uid ] ) ); ?>"><?php esc_html_e( '看紀錄', 'ys-mcp' ); ?></a></small>
							</td>
							<td><?php echo esc_html( [] === $ys_mcp_row['roles'] ? '—' : implode( __( '、', 'ys-mcp' ), $ys_mcp_row['roles'] ) ); ?></td>
							<td><?php echo esc_html( sprintf( /* translators: 1: 啟用的連線數 2: 全部連線數 */ __( '%1$s／%2$s', 'ys-mcp' ), (int) $ys_mcp_row['active'], (int) $ys_mcp_row['total'] ) ); ?><br><small><?php esc_html_e( '啟用／全部', 'ys-mcp' ); ?></small></td>
							<td>
								<?php echo YSAdminMenu::policy_badge( (bool) $ys_mcp_row['allowed'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
								<?php if ( '' !== (string) $ys_mcp_row['ceiling'] ) : ?><br><strong><?php echo esc_html( (string) $ys_mcp_row['ceiling'] ); ?></strong><?php endif; ?>
								<?php foreach ( $ys_mcp_row['sources'] as $ys_mcp_src ) : ?>
									<br><small><?php echo esc_html( (string) $ys_mcp_src ); ?></small>
								<?php endforeach; ?>
							</td>
							<td><?php echo esc_html( YSApprovalRules::NONE === ( $ys_mcp_row['approval_rule'] ?? '' ) ? YSApprovalRules::labels()[ YSApprovalRules::NONE ] : ( $ys_mcp_row['self_approve'] ? __( '可以核准自己的單', 'ys-mcp' ) : __( '只有管理員能核准', 'ys-mcp' ) ) ); ?></td>
							<td><?php echo esc_html( YSAdminMenu::local_time( '' !== (string) $ys_mcp_row['last_used'] ? (string) $ys_mcp_row['last_used'] : null ) ); ?></td>
							<td><?php echo esc_html( YSConsoleAccess::level_labels()[ (string) $ys_mcp_row['console'] ] ?? '—' ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php echo YSAdminMenu::pagination( (int) $ys_mcp['total'], (int) $ys_mcp['page'], (int) $ys_mcp['per_page'], 'accounts', [], YSConsolePage::PAGE_SLUG ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
		<?php endif; ?>
	</div>
</section>
