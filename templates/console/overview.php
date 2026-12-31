<?php
/**
 * MCP 主控台：總覽
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSConsolePage::data_for( 'overview' )。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConsolePage;

defined( 'ABSPATH' ) || exit;

// 0.4.0-beta.5：四個數字；標題不是連結，後方一個箭頭連結（中央按鈕元件 ysca-btn--ghost ysca-btn--icon-sm），
// aria-label 寫要去哪；「啟用中」「被拒」寫在數字下面，六個數字都還在。
// 1.7.2：數字和「查看待核准的核准單」排在最前面，手機一打開就看得到有沒有單要處理；提示詞在後面。
$ys_mcp_kpis = [
	[ __( '連線總數', 'ys-mcp' ), (int) $ys_mcp['total'], YSConsolePage::url( 'connections' ), __( '查看全部連線', 'ys-mcp' ), sprintf( /* translators: %s: 連線數 */ __( '啟用中 %s', 'ys-mcp' ), number_format_i18n( (int) $ys_mcp['active'] ) ) ],
	[ __( '7 天內到期', 'ys-mcp' ), (int) $ys_mcp['expiring_count'], YSConsolePage::url( 'connections', [ 'status' => 'expiring' ] ), __( '查看 7 天內到期的連線', 'ys-mcp' ), '' ],
	[ __( '待核准', 'ys-mcp' ), (int) $ys_mcp['pending'], YSConsolePage::url( 'approvals' ), __( '查看待核准的核准單', 'ys-mcp' ), '' ],
	[ __( '最近 7 天的工具呼叫', 'ys-mcp' ), (int) $ys_mcp['calls_7d'], YSConsolePage::url( 'logs' ), __( '查看最近的使用紀錄', 'ys-mcp' ), sprintf( /* translators: %s: 次數 */ __( '被拒 %s', 'ys-mcp' ), number_format_i18n( (int) $ys_mcp['denied_7d'] ) ) ],
];
?>
<div class="ysca-kpi-grid ys-mcp-kpis">
	<?php foreach ( $ys_mcp_kpis as [ $ys_mcp_label, $ys_mcp_value, $ys_mcp_link, $ys_mcp_aria, $ys_mcp_sub ] ) : ?>
		<div class="ysca-kpi-card">
			<div class="ysca-kpi-card__label"><?php echo esc_html( $ys_mcp_label ); ?></div>
			<a class="ysca-btn ysca-btn--ghost ysca-btn--icon-sm" href="<?php echo esc_url( $ys_mcp_link ); ?>" aria-label="<?php echo esc_attr( $ys_mcp_aria ); ?>"><span aria-hidden="true">→</span></a>
			<div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( $ys_mcp_value ) ); ?></div>
			<?php if ( '' !== $ys_mcp_sub ) : ?>
				<div class="ysca-kpi-card__label"><?php echo esc_html( $ys_mcp_sub ); ?></div>
			<?php endif; ?>
		</div>
	<?php endforeach; ?>
</div>

<div class="ys-admin-actions ys-mcp-shortcuts">
	<?php if ( (int) $ys_mcp['pending'] > 0 ) : ?>
		<a class="ysca-btn ysca-btn--primary" href="<?php echo esc_url( YSConsolePage::url( 'approvals' ) ); ?>"><?php esc_html_e( '查看待核准的核准單', 'ys-mcp' ); ?></a>
	<?php endif; ?>
	<a class="ysca-btn" href="<?php echo esc_url( YSConsolePage::url( 'connections' ) ); ?>"><?php esc_html_e( '全部連線', 'ys-mcp' ); ?></a>
	<a class="ysca-btn" href="<?php echo esc_url( YSConsolePage::url( 'logs' ) ); ?>"><?php esc_html_e( '使用紀錄', 'ys-mcp' ); ?></a>
</div>

<?php YSAdminMenu::include_template( 'partials/starter-prompt.php', [ 'id' => 'ys-mcp-starter-console' ] ); ?>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '7 天內到期的連線', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '到期後金鑰失效，AI 客戶端會連不上。要延長請連線的擁有者在「連線 AI 助理」改到期日，或由網站管理員在「MCP 系統設定」改。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['expiring'] ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '沒有 7 天內到期的連線。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-phrase">
					<thead><tr><th scope="col"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( '綁定帳號', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( '到期', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( '最後使用', 'ys-mcp' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $ys_mcp['expiring'] as $ys_mcp_row ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( YSConsolePage::url( 'connections', [ 'agent' => (int) $ys_mcp_row['id'] ] ) ); ?>"><strong><?php echo esc_html( (string) $ys_mcp_row['name'] ); ?></strong></a></td>
							<td><?php echo esc_html( YSAdminMenu::user_label( (int) $ys_mcp_row['user_id'] ) ); ?></td>
							<td><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['expires_at'] ) ); ?></td>
							<td><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['last_used_at'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '最近使用的連線', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '最後一次用金鑰或 OAuth 連進來的時間與來源 IP。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['recent'] ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '還沒有連線被使用過。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-phrase">
					<thead><tr><th scope="col"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( '綁定帳號', 'ys-mcp' ); ?></th><th scope="col" data-ys-mcp-side><?php esc_html_e( '狀態', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( '最後使用', 'ys-mcp' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $ys_mcp['recent'] as $ys_mcp_row ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( YSConsolePage::url( 'connections', [ 'agent' => (int) $ys_mcp_row['id'] ] ) ); ?>"><strong><?php echo esc_html( (string) $ys_mcp_row['name'] ); ?></strong></a></td>
							<td><?php echo esc_html( YSAdminMenu::user_label( (int) $ys_mcp_row['user_id'] ) ); ?></td>
							<td><?php echo YSAdminMenu::agent_status_badge( $ys_mcp_row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?></td>
							<td><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['last_used_at'] ) ); ?><br><small><?php echo esc_html( (string) $ys_mcp_row['last_used_ip'] ); ?></small></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>
</section>
