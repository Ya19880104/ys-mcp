<?php
/**
 * MCP 主控台：全部連線（篩選、搜尋、排序、分頁；點名稱看單一連線）
 *
 * 不顯示金鑰的任何部分（資料已經過 YSConsolePage::safe_agent）。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSConsolePage::data_for( 'connections' )。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConsolePage;

defined( 'ABSPATH' ) || exit;

$ys_mcp_f    = $ys_mcp['filters'];
$ys_mcp_rows = $ys_mcp['rows'];
?>
<?php if ( ! empty( $ys_mcp['missing'] ) ) : ?>
	<div class="ys-admin-note ys-admin-note--warning"><p><?php esc_html_e( '找不到這個連線（可能已經被刪除）。', 'ys-mcp' ); ?></p></div>
<?php endif; ?>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '全部連線', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '這個網站上每一個 MCP 連線（代理）：誰建立的、綁哪個帳號、狀態、到期日、最後使用、可用工具數與 IP 限制。點名稱看授權明細與最近紀錄。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<form method="get" class="ys-mcp-filterbar" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( YSConsolePage::PAGE_SLUG ); ?>">
			<input type="hidden" name="tab" value="connections">
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-c-q"><?php esc_html_e( '搜尋', 'ys-mcp' ); ?></label>
				<input class="ysca-input" type="search" id="ys-mcp-c-q" name="q" value="<?php echo esc_attr( (string) $ys_mcp_f['q'] ); ?>" placeholder="<?php esc_attr_e( '名稱、說明、帳號', 'ys-mcp' ); ?>">
			</div>
			<button type="button" class="ys-mcp-more ys-mcp-filterbar__toggle" data-ys-mcp-filter-toggle aria-expanded="false" aria-controls="ys-mcp-c-more"><?php esc_html_e( '狀態、帳號與排序', 'ys-mcp' ); ?></button>
			<div class="ys-mcp-filterbar__more" id="ys-mcp-c-more">
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-c-status"><?php esc_html_e( '狀態', 'ys-mcp' ); ?></label>
					<select class="ysca-select" id="ys-mcp-c-status" name="status">
						<?php foreach ( YSConsolePage::status_filters() as $ys_mcp_key => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( $ys_mcp_key ); ?>" <?php selected( $ys_mcp_f['status'], $ys_mcp_key ); ?>><?php echo esc_html( $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-c-user"><?php esc_html_e( '綁定帳號', 'ys-mcp' ); ?></label>
					<select class="ysca-select" id="ys-mcp-c-user" name="user_id">
						<option value="0"><?php esc_html_e( '全部', 'ys-mcp' ); ?></option>
						<?php foreach ( $ys_mcp['users'] as $ys_mcp_uid => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_uid ); ?>" <?php selected( (int) $ys_mcp_f['user_id'], (int) $ys_mcp_uid ); ?>><?php echo esc_html( $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-c-sort"><?php esc_html_e( '排序', 'ys-mcp' ); ?></label>
					<select class="ysca-select" id="ys-mcp-c-sort" name="sort">
						<?php foreach ( YSConsolePage::sort_labels() as $ys_mcp_key => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( $ys_mcp_key ); ?>" <?php selected( $ys_mcp_f['sort'], $ys_mcp_key ); ?>><?php echo esc_html( $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-c-order"><?php esc_html_e( '順序', 'ys-mcp' ); ?></label>
					<select class="ysca-select" id="ys-mcp-c-order" name="order">
						<option value="desc" <?php selected( $ys_mcp_f['order'], 'desc' ); ?>><?php esc_html_e( '由大到小／新到舊', 'ys-mcp' ); ?></option>
						<option value="asc" <?php selected( $ys_mcp_f['order'], 'asc' ); ?>><?php esc_html_e( '由小到大／舊到新', 'ys-mcp' ); ?></option>
					</select>
				</div>
			</div>
			<div class="ys-admin-actions">
				<button type="submit" class="ysca-btn"><?php esc_html_e( '套用', 'ys-mcp' ); ?></button>
				<a class="ysca-btn ysca-btn--ghost" href="<?php echo esc_url( YSConsolePage::url( 'connections' ) ); ?>"><?php esc_html_e( '清除', 'ys-mcp' ); ?></a>
			</div>
		</form>

		<?php if ( [] === $ys_mcp_rows ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '沒有符合的連線。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-brief ys-mcp-phrase">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '建立者', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '綁定帳號', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap" data-ys-mcp-side><?php esc_html_e( '狀態', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '到期', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '最後使用', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '可用工具', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'IP 限制', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp_rows as $ys_mcp_row ) : ?>
						<tr>
							<td>
								<a href="<?php echo esc_url( YSConsolePage::url( 'connections', [ 'agent' => (int) $ys_mcp_row['id'] ] ) ); ?>"><strong><?php echo esc_html( (string) $ys_mcp_row['name'] ); ?></strong></a>
								<?php if ( '' !== (string) $ys_mcp_row['description'] ) : ?>
									<br><small><?php echo esc_html( mb_substr( (string) $ys_mcp_row['description'], 0, 80 ) ); ?></small>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( (string) $ys_mcp_row['creator_label'] ); ?></td>
							<td><?php echo esc_html( (string) $ys_mcp_row['user_label'] ); ?></td>
							<td>
								<?php echo YSAdminMenu::agent_status_badge( $ys_mcp_row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
								<?php if ( ! empty( $ys_mcp_row['expiring'] ) ) : ?>
									<br><span class="ysca-badge ysca-badge--warning"><?php esc_html_e( '快到期', 'ys-mcp' ); ?></span>
								<?php endif; ?>
								<?php if ( 'void' === $ys_mcp_row['key_state'] ) : ?>
									<br><span class="ysca-badge ysca-badge--neutral"><?php esc_html_e( '金鑰已作廢', 'ys-mcp' ); ?></span>
								<?php endif; ?>
							</td>
							<td class="ys-mcp-nowrap"><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['expires_at'] ) ); ?></td>
							<td><span class="ys-mcp-nowrap"><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['last_used_at'] ) ); ?></span><?php if ( '' !== (string) $ys_mcp_row['last_used_ip'] ) : ?><br><small><?php echo esc_html( (string) $ys_mcp_row['last_used_ip'] ); ?></small><?php endif; ?></td>
							<td><?php echo esc_html( sprintf( /* translators: 1: 可用工具數 2: 授權的工具數 */ __( '%1$s／%2$s', 'ys-mcp' ), (int) $ys_mcp_row['effective'], (int) $ys_mcp_row['grants'] ) ); ?><?php if ( (int) ( $ys_mcp_row['gone'] ?? 0 ) > 0 ) : ?><br><small><?php echo esc_html( sprintf( /* translators: %s: 工具數 */ __( '另 %s 個已不存在', 'ys-mcp' ), (int) $ys_mcp_row['gone'] ) ); ?></small><?php endif; ?><?php if ( (int) $ys_mcp_row['oauth'] > 0 ) : ?><br><small class="ys-mcp-nowrap"><?php echo esc_html( sprintf( /* translators: %s: 幾條 OAuth 連線 */ __( 'OAuth %s 條', 'ys-mcp' ), (int) $ys_mcp_row['oauth'] ) ); ?></small><?php endif; ?></td>
							<td>
								<?php if ( [] === $ys_mcp_row['ips'] ) : ?>
									<?php esc_html_e( '不限', 'ys-mcp' ); ?>
								<?php else : ?>
									<?php echo esc_html( (string) $ys_mcp_row['ips'][0] ); ?><?php echo count( $ys_mcp_row['ips'] ) > 1 ? '<br><small>' . esc_html( sprintf( /* translators: %s: 幾筆 IP */ __( '另 %s 筆', 'ys-mcp' ), count( $ys_mcp_row['ips'] ) - 1 ) ) . '</small>' : ''; ?>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<p class="ysca-field__hint"><?php esc_html_e( '可用工具＝在綁定帳號的權限上限內的授權數／還在的工具裡的授權數（跟連線詳情相同）；授權了但工具已經不在（外掛停用、工具拿掉或封鎖）的另外寫「已不存在」。', 'ys-mcp' ); ?></p>
			<?php echo YSAdminMenu::pagination( (int) $ys_mcp['total'], (int) $ys_mcp['page'], (int) $ys_mcp['per_page'], 'connections', $ys_mcp_f, YSConsolePage::PAGE_SLUG ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
		<?php endif; ?>
	</div>
</section>
