<?php
/**
 * 連線 AI 助理：我的連線（列表＋「建立連線」按鈕；一律綁自己）
 *
 * 建立與編輯都在彈窗（partials/connect-modal.php）：建立＝選 AI → 基本資料 → 選擇權限 → 建立 → 連線資訊；
 * 列表每列「編輯」開同一個彈窗改名稱、說明、到期、IP、權限。重新產生金鑰（或不用金鑰的連線「產生金鑰」）用金鑰視窗顯示。
 * 撤銷、刪除照舊；停用／啟用、OAuth 連線在單一連線頁（點名稱）。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSConnectPage::data_for( 'connections' )。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Policy\YSApprovalRules;

defined( 'ABSPATH' ) || exit;

$ys_mcp_live = count( array_filter( $ys_mcp['agents'], static fn( array $row ): bool => YSAgentRepository::STATUS_REVOKED !== (string) $row['status'] ) );
$ys_mcp_full = $ys_mcp_live >= (int) $ys_mcp['limit'];
?>
<?php if ( ! empty( $ys_mcp['missing'] ) ) : ?>
	<div class="ys-admin-note ys-admin-note--warning"><p><?php esc_html_e( '找不到這個連線，或它不是你的。', 'ys-mcp' ); ?></p></div>
<?php endif; ?>

<?php
if ( $ys_mcp_live > 0 ) { // 還沒有連線時先建立連線；建立完成的視窗也有這段。
	YSAdminMenu::include_template( 'partials/starter-prompt.php', [ 'id' => 'ys-mcp-starter-connections' ] );
}
?>

<div class="ys-admin-note ys-admin-note--info">
	<p><?php
	echo YSAdminUi::html( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 只留行內標籤，變數已 esc_html
		YSAdminUi::sentences(
			[
				sprintf( /* translators: 1: 工具範圍 2: 工具數 */ __( '你的權限上限：<strong>%1$s</strong>（可以勾的工具 %2$s 個）。', 'ys-mcp' ), esc_html( (string) $ys_mcp['summary'] ), (int) $ys_mcp['selectable'] ),
				YSApprovalRules::NONE === ( $ys_mcp['approval_rule'] ?? '' )
					? sprintf( /* translators: %s: 核准規則 */ __( '核准：依核准規則：%s。「永遠要核准」的工具與依輸入算破壞性的呼叫照樣要網站管理員核准。', 'ys-mcp' ), esc_html( YSApprovalRules::labels()[ YSApprovalRules::NONE ] ) )
					: ( $ys_mcp['self_approve'] ? __( '核准：你可以核准自己的 AI 送來的單。', 'ys-mcp' ) : __( '核准：破壞性工具的核准單要由網站管理員核准。', 'ys-mcp' ) ),
			]
		)
	);
	?></p>
</div>

<section class="ysca-card">
	<div class="ysca-card__head">
		<div><h3 class="ysca-card__title"><?php esc_html_e( '我的連線', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '每個 AI（例如 ChatGPT、辦公室電腦的 Claude Code）建一個連線，各有自己的工具權限。AI 以你的帳號操作，新文章的作者會是你。', 'ys-mcp' ); ?></p></div>
		<?php if ( ! $ys_mcp_full ) : ?>
			<button type="button" class="ysca-btn ysca-btn--primary" data-ys-mcp-open="connect"><?php esc_html_e( '＋ 建立連線', 'ys-mcp' ); ?></button>
		<?php endif; ?>
	</div>
	<div class="ysca-card__body">
		<?php if ( $ys_mcp_full ) : ?>
			<div class="ys-admin-note ys-admin-note--warning"><p><?php echo esc_html( sprintf( /* translators: 1: 目前幾個 2: 上限 */ __( '你已經有 %1$s 個連線（上限 %2$s 個）。請先撤銷或刪除用不到的連線，才能再建立。', 'ys-mcp' ), $ys_mcp_live, (int) $ys_mcp['limit'] ) ); ?></p></div>
		<?php endif; ?>
		<?php if ( [] === $ys_mcp['agents'] ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '還沒有連線。按「建立連線」，選你要用的 AI、勾好可以用的工具就完成。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-brief ys-mcp-phrase">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></th>
							<th scope="col" data-ys-mcp-side><?php esc_html_e( '狀態', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '金鑰', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '可用工具', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( 'OAuth 連線', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '到期', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '最後使用', 'ys-mcp' ); ?></th>
							<th scope="col" data-ys-mcp-act><?php esc_html_e( '動作', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp['agents'] as $ys_mcp_row ) : ?>
						<?php
						$ys_mcp_id      = (int) $ys_mcp_row['id'];
						$ys_mcp_name    = (string) $ys_mcp_row['name'];
						$ys_mcp_revoked = YSAgentRepository::STATUS_REVOKED === (string) $ys_mcp_row['status'];
						[ $ys_mcp_kind, $ys_mcp_ktext ] = YSAdminMenu::key_state( $ys_mcp_row );
						?>
						<tr data-ys-mcp-agent-row="<?php echo esc_attr( (string) $ys_mcp_id ); ?>">
							<td><a href="<?php echo esc_url( YSConnectPage::url( 'connections', [ 'agent' => $ys_mcp_id ] ) ); ?>"><strong><?php echo esc_html( $ys_mcp_name ); ?></strong></a></td>
							<td><?php echo YSAdminMenu::agent_status_badge( $ys_mcp_row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?></td>
							<td>
								<?php if ( 'prefix' === $ys_mcp_kind ) : ?>
									<code><?php echo esc_html( $ys_mcp_ktext ); ?></code>
								<?php elseif ( 'keyless' === $ys_mcp_kind ) : ?>
									<span class="ysca-badge ysca-badge--info"><?php echo esc_html( $ys_mcp_ktext ); ?></span>
								<?php elseif ( 'void' === $ys_mcp_kind ) : ?>
									<span class="ysca-badge ysca-badge--warning"><?php echo esc_html( $ys_mcp_ktext ); ?></span>
								<?php else : ?>
									<?php echo esc_html( $ys_mcp_ktext ); ?>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( (string) (int) ( $ys_mcp['effective'][ $ys_mcp_id ] ?? 0 ) ); ?></td>
							<td><?php echo esc_html( (string) (int) ( $ys_mcp['oauth'][ $ys_mcp_id ] ?? 0 ) ); ?></td>
							<td class="ys-mcp-nowrap"><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['expires_at'] ) ); ?></td>
							<td class="ys-mcp-nowrap"><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['last_used_at'] ) ); ?></td>
							<td>
								<div class="ys-admin-actions ys-mcp-rowactions">
									<?php if ( ! $ys_mcp_revoked ) : ?>
										<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-edit="<?php echo esc_attr( (string) wp_json_encode( $ys_mcp['edit'][ $ys_mcp_id ] ?? [] ) ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 連線名稱 */ __( '編輯「%s」', 'ys-mcp' ), $ys_mcp_name ) ); ?>"><?php esc_html_e( '編輯', 'ys-mcp' ); ?></button>
										<?php if ( 'keyless' === $ys_mcp_kind ) : ?>
											<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-action="ys_mcp_connect_agent_rotate" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="<?php esc_attr_e( '替這個連線產生金鑰（給 Claude Code、Codex、Cursor 等用）？OAuth 連線不受影響。', 'ys-mcp' ); ?>" data-ys-mcp-keyaction aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 連線名稱 */ __( '替「%s」產生金鑰', 'ys-mcp' ), $ys_mcp_name ) ); ?>"><?php esc_html_e( '產生金鑰', 'ys-mcp' ); ?></button>
										<?php else : ?>
											<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-action="ys_mcp_connect_agent_rotate" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="<?php esc_attr_e( '舊金鑰會立刻失效，使用中的 AI 要換成新金鑰。確定重新產生？', 'ys-mcp' ); ?>" data-ys-mcp-keyaction aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 連線名稱 */ __( '重新產生「%s」的金鑰', 'ys-mcp' ), $ys_mcp_name ) ); ?>"><?php esc_html_e( '重新產生金鑰', 'ys-mcp' ); ?></button>
										<?php endif; ?>
										<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="ys_mcp_connect_agent_revoke" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="<?php esc_attr_e( '撤銷後金鑰與 OAuth 連線永久失效、不能再啟用。確定撤銷？', 'ys-mcp' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 連線名稱 */ __( '撤銷「%s」', 'ys-mcp' ), $ys_mcp_name ) ); ?>"><?php esc_html_e( '撤銷', 'ys-mcp' ); ?></button>
									<?php endif; ?>
									<?php if ( YSAgentRepository::STATUS_ACTIVE !== (string) $ys_mcp_row['status'] ) : ?>
										<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="ys_mcp_connect_agent_delete" data-agent_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-confirm="<?php esc_attr_e( '刪除這個連線與它的授權（使用紀錄保留）。確定刪除？', 'ys-mcp' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 連線名稱 */ __( '刪除「%s」', 'ys-mcp' ), $ys_mcp_name ) ); ?>"><?php esc_html_e( '刪除', 'ys-mcp' ); ?></button>
									<?php endif; ?>
									<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>
</section>

<?php
// 連線數到上限時不出「建立連線」按鈕，但「編輯」照樣用同一個彈窗，所以一律輸出。
YSAdminMenu::include_template( 'partials/connect-modal.php', $ys_mcp );
YSAdminMenu::include_template( 'partials/key-modal.php', [ 'guide' => $ys_mcp['guide'] ] );
