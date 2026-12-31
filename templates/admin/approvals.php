<?php
/**
 * 核准單列表（1.4.3：MCP 主控台的核准單＝全站；連線 AI 助理的「我的核准單」＝只有綁自己的單，給開不了主控台核准的人）
 *
 * ctx＝connect 時：網址用個人頁、動作走 ys_mcp_connect_*；核准要核准規則允許（自己核准），拒絕自己的單一律可以。
 * 列表只放摘要（工具包給的一行說明、要注意標記、參數大小）；完整參數與預覽表格在展開時用 AJAX（ys_mcp_approval_detail）讀。
 * 摘要逐字顯示；超過三行先收合、按「展開」看全部（YSApprovalPreview::clampable()，中央樣式 ysca-line-clamp-3）。
 * 綁定帳號的權限比操作者高的單（YSAgentRepository::can_manage() 不過）不顯示摘要、不能展開、不能核准或拒絕。
 * ctx＝console（MCP 主控台，0.4.0-beta.1）：動作走 ys_mcp_console_*；內容照 YSConsoleAccess::can_see_content，
 * 核准、拒絕按鈕照 YSConsoleAccess::check_approve／check_reject（檢視級沒有按鈕；「永遠要核准」只有管理員能核准）。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Approvals\YSPreBackup;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSConsoleAccess;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

$ys_mcp_own     = 'connect' === ( $ys_mcp['ctx'] ?? '' );
$ys_mcp_console = 'console' === ( $ys_mcp['ctx'] ?? '' );
$ys_mcp_slug    = $ys_mcp_own ? YSConnectPage::PAGE_SLUG : ( $ys_mcp_console ? YSConsolePage::PAGE_SLUG : YSAdminMenu::PAGE_SLUG );
$ys_mcp_pre     = $ys_mcp_own ? 'ys_mcp_connect_' : ( $ys_mcp_console ? 'ys_mcp_console_' : 'ys_mcp_' );
// 1.4.3：網站管理員在三個核准頁都能核准任何單；「我的核准單」只對其他人套核准規則與「只限網站管理員」。
$ys_mcp_admin   = $ys_mcp_own && YSConsoleAccess::is_site_admin( get_current_user_id() );
$ys_mcp_self    = ! $ys_mcp_own || $ys_mcp_admin || ! empty( $ys_mcp['self_approve'] );
$ys_mcp_filters = [
	YSApprovalRepository::STATUS_PENDING  => __( '待核准', 'ys-mcp' ),
	YSApprovalRepository::STATUS_APPROVED => __( '已核准、待使用', 'ys-mcp' ),
	YSApprovalRepository::STATUS_CONSUMED => __( '已使用', 'ys-mcp' ),
	YSApprovalRepository::STATUS_REJECTED => __( '已拒絕', 'ys-mcp' ),
	YSApprovalRepository::STATUS_EXPIRED  => __( '已過期', 'ys-mcp' ),
	'all'                                 => __( '全部', 'ys-mcp' ),
];
$ys_mcp_current = '' === $ys_mcp['status'] ? 'all' : $ys_mcp['status'];
$ys_mcp_rows    = $ys_mcp['result']['rows'];
// 1.4.1：有「要注意」標示的單，提醒直接列在摘要下面（最多三則），不用點「查看內容」。
$ys_mcp_warns = YSApprovalRepository::list_warnings( array_column( array_filter( $ys_mcp_rows, static fn( $r ) => ! empty( $r['preview_alert'] ) ), 'id' ) );
// 操作者能不能管理每張單綁定的帳號（同一個帳號只算一次）。
$ys_mcp_can   = [];
$ys_mcp_actor = get_current_user_id();
foreach ( $ys_mcp_rows as $ys_mcp_row ) {
	$ys_mcp_uid = (int) $ys_mcp_row['user_id'];
	if ( ! isset( $ys_mcp_can[ $ys_mcp_uid ] ) ) {
		// 個人頁只列綁自己的單（伺服器端 own_approval 再驗）；主控台照主控台的內容規則（伺服器端 approval_detail 再驗）。
		if ( $ys_mcp_console ) {
			$ys_mcp_can[ $ys_mcp_uid ] = YSConsoleAccess::can_see_content( $ys_mcp_actor, $ys_mcp_uid, 'approval' );
		} else {
			$ys_mcp_can[ $ys_mcp_uid ] = $ys_mcp_own ? $ys_mcp_uid === $ys_mcp_actor : true === YSAgentRepository::can_manage( $ys_mcp_actor, $ys_mcp_uid );
		}
	}
}
// 內容預覽不完整（舊版截斷，或太深、太多而整段遮蔽）的單：頁首醒目提示，該列標示。只看頭尾片段，不讀全文。
$ys_mcp_incomplete = [];
// 內容有遮蔽（秘密、解不開的序列化字串）的單：一樣頁首紅色提示、該列標示。
$ys_mcp_masked = [];
foreach ( $ys_mcp_rows as $ys_mcp_row ) {
	if ( ! $ys_mcp_can[ (int) $ys_mcp_row['user_id'] ] ) {
		continue;
	}
	if ( ! YSApprovalRepository::preview_complete_parts( (string) $ys_mcp_row['preview_head'], (string) $ys_mcp_row['preview_tail'] ) ) {
		$ys_mcp_incomplete[] = '#' . (int) $ys_mcp_row['id'];
	}
	if ( YSApprovalRepository::preview_masked( (string) $ys_mcp_row['preview_head'] ) ) {
		$ys_mcp_masked[] = '#' . (int) $ys_mcp_row['id'];
	}
}
?>
<?php if ( [] !== $ys_mcp_incomplete ) : ?>
	<div class="ys-admin-note ys-admin-note--error" role="alert">
		<p><?php echo YSAdminUi::html( sprintf( /* translators: %s: 核准單號 */ __( '<strong>注意：%s 的內容預覽不完整。</strong>參數太長、太深或太多，有部分內容沒辦法顯示（被截斷或整段遮蔽）。看不到完整內容就不要核准；可以拒絕，請 AI 拆成幾次較小的呼叫。', 'ys-mcp' ), esc_html( implode( __( '、', 'ys-mcp' ), $ys_mcp_incomplete ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
	</div>
<?php endif; ?>
<?php if ( [] !== $ys_mcp_masked ) : ?>
	<div class="ys-admin-note ys-admin-note--error" role="alert">
		<p><?php echo YSAdminUi::html( sprintf( /* translators: %s: 核准單號 */ __( '<strong>注意：%s 的內容有遮蔽。</strong>參數裡有像密碼、金鑰、權杖的欄位，或看起來是序列化資料卻解不開的字串，核准頁只顯示遮蔽字串、看不到原文。核准前先確認被遮蔽的是什麼值（例如問這張單綁定帳號的使用者）；確認不了就不要核准。', 'ys-mcp' ), esc_html( implode( __( '、', 'ys-mcp' ), $ys_mcp_masked ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
	</div>
<?php endif; ?>
<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php echo esc_html( $ys_mcp_own ? __( '我的核准單', 'ys-mcp' ) : __( '核准單', 'ys-mcp' ) ); ?></h3><p class="ysca-card__sub"><?php echo esc_html( $ys_mcp_own ? __( '你的 AI 呼叫「要核准」的工具時會在這裡建單。核准後 AI 要用完全相同的參數加上核准單號重送才會執行，每張單只能用一次；超過有效時間就失效。', 'ys-mcp' ) : __( 'AI 呼叫「要核准」的工具時會在這裡建單。核准後 AI 要用完全相同的參數加上核准單號重送才會執行，每張單只能用一次；超過有效時間就失效。', 'ys-mcp' ) ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( ! $ys_mcp_self ) : ?>
			<div class="ys-admin-note ys-admin-note--warning"><p><?php esc_html_e( '你的角色設定為「只有管理員能核准」：你可以看內容、拒絕自己的單；核准要請網站管理員在「MCP 主控台 → 核准單」處理。', 'ys-mcp' ); ?></p></div>
		<?php endif; ?>
		<?php if ( $ys_mcp_own && YSApprovalRules::NONE === ( $ys_mcp['approval_rule'] ?? '' ) ) : ?>
			<p class="ysca-field__hint"><?php echo esc_html( sprintf( /* translators: %s: 核准規則的名稱 */ __( '依核准規則：%s。你的 AI 呼叫大多直接執行、不會在這裡建單；這裡只會出現「永遠要核准」的工具與依輸入算破壞性的呼叫（要網站管理員核准）、寫入原始 HTML 的呼叫（你可以核准），以及系統為了先備份資料庫代為核准的單。', 'ys-mcp' ), YSApprovalRules::labels()[ YSApprovalRules::NONE ] ) ); ?></p>
		<?php endif; ?>
		<?php if ( $ys_mcp_console ) : ?>
			<p class="ysca-field__hint"><?php echo esc_html( YSConsoleAccess::MANAGE === ( $ys_mcp['level'] ?? '' ) ? __( '「永遠要核准」的工具只有網站管理員能核准；你自己的單照你的角色的核准規則；綁定帳號權限比你高的單要由網站管理員處理。', 'ys-mcp' ) : __( '你的主控台權限是「檢視」：可以看核准單，不能核准或拒絕。', 'ys-mcp' ) ); ?></p>
		<?php endif; ?>
		<nav class="ys-mcp-filters" aria-label="<?php esc_attr_e( '核准單狀態', 'ys-mcp' ); ?>">
			<?php foreach ( $ys_mcp_filters as $ys_mcp_key => $ys_mcp_label ) : ?>
				<a class="ysca-btn ysca-btn--sm<?php echo $ys_mcp_current === $ys_mcp_key ? ' ysca-btn--primary' : ' ysca-btn--ghost'; ?>" href="<?php echo esc_url( YSAdminMenu::url( 'approvals', [ 'status' => $ys_mcp_key ], $ys_mcp_slug ) ); ?>"<?php echo $ys_mcp_current === $ys_mcp_key ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $ys_mcp_label ); ?></a>
			<?php endforeach; ?>
		</nav>

		<?php if ( [] === $ys_mcp_rows ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '沒有符合的核准單。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-approvals ys-mcp-brief">
					<thead>
						<tr>
							<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '單號', 'ys-mcp' ); ?></th>
							<th scope="col"><?php echo esc_html( YSAdminUi::pick( __( '建立|時間', 'ys-mcp' ) ) ); ?></th>
							<th scope="col"><?php esc_html_e( '代理', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-col-tool" data-ys-mcp-keep><?php esc_html_e( '工具', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-col-content" data-ys-mcp-keep><?php echo esc_html( YSAdminUi::pick( __( '內容|核准單', 'ys-mcp' ) ) ); ?></th>
							<th scope="col" data-ys-mcp-side><?php esc_html_e( '狀態', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap" data-ys-mcp-act><?php esc_html_e( '動作', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp_rows as $ys_mcp_row ) : ?>
						<?php
						$ys_mcp_id      = (int) $ys_mcp_row['id'];
						$ys_mcp_pending = YSApprovalRepository::STATUS_PENDING === $ys_mcp_row['status'];
						$ys_mcp_user    = get_userdata( (int) $ys_mcp_row['user_id'] );
						$ys_mcp_manage  = $ys_mcp_can[ (int) $ys_mcp_row['user_id'] ];
						$ys_mcp_alert   = ! empty( $ys_mcp_row['preview_alert'] );
						$ys_mcp_bytes   = (int) $ys_mcp_row['preview_bytes'];
						?>
						<tr>
							<td class="ys-mcp-approval-id">#<?php echo esc_html( (string) $ys_mcp_id ); ?></td>
							<td data-label="<?php echo esc_attr( YSAdminUi::pick( __( '建立|時間', 'ys-mcp' ) ) ); ?>"><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['created_at'] ) ); ?><br><small><?php echo esc_html( sprintf( /* translators: %s: 時間 */ __( '有效到 %s', 'ys-mcp' ), YSAdminMenu::local_time( $ys_mcp_row['expires_at'] ) ) ); ?></small></td>
							<td data-label="<?php esc_attr_e( '代理', 'ys-mcp' ); ?>">
								<?php echo esc_html( $ys_mcp['agents'][ (int) $ys_mcp_row['agent_id'] ] ?? sprintf( /* translators: %s: 代理編號 */ __( '（已刪除的代理 #%s）', 'ys-mcp' ), (int) $ys_mcp_row['agent_id'] ) ); ?>
								<br><small><?php echo esc_html( $ys_mcp_user ? $ys_mcp_user->user_login : '' ); ?></small>
							</td>
							<td class="ys-mcp-approval-tool" data-label="<?php esc_attr_e( '工具', 'ys-mcp' ); ?>"><code class="ys-mcp-toolname"><?php echo esc_html( YSAbilityPolicy::tool_name( (string) $ys_mcp_row['ability'] ) ); ?></code><br><?php echo YSAdminMenu::risk_badge( (string) $ys_mcp_row['risk'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?></td>
							<?php
							$ys_mcp_complete  = YSApprovalRepository::preview_complete_parts( (string) $ys_mcp_row['preview_head'], (string) $ys_mcp_row['preview_tail'] );
							$ys_mcp_is_masked = YSApprovalRepository::preview_masked( (string) $ys_mcp_row['preview_head'] );
							?>
							<td class="ys-mcp-approval-content">
								<?php if ( ! $ys_mcp_manage ) : ?>
									<span class="ysca-badge ysca-badge--neutral"><?php esc_html_e( '權限不足', 'ys-mcp' ); ?></span>
									<br><small><?php esc_html_e( '綁定的帳號有你沒有的權限，內容與核准請由權限更高的管理員處理。', 'ys-mcp' ); ?></small>
								<?php else : ?>
									<?php if ( $ys_mcp_alert ) : ?>
										<span class="ysca-badge ysca-badge--danger"><?php esc_html_e( '要注意', 'ys-mcp' ); ?></span>
									<?php endif; ?>
									<?php if ( ! $ys_mcp_complete ) : ?>
										<span class="ysca-badge ysca-badge--danger"><?php esc_html_e( '內容不完整', 'ys-mcp' ); ?></span>
									<?php endif; ?>
									<?php if ( $ys_mcp_is_masked ) : ?>
										<span class="ysca-badge ysca-badge--danger"><?php esc_html_e( '內容有遮蔽', 'ys-mcp' ); ?></span>
									<?php endif; ?>
									<?php if ( '' !== (string) $ys_mcp_row['preview_summary'] ) : ?>
										<?php echo YSApprovalPreview::clampable( (string) $ys_mcp_row['preview_summary'], 'ys-mcp-approval-summary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape（逐字顯示） ?>
									<?php endif; ?>
									<?php $ys_mcp_warn = $ys_mcp_warns[ $ys_mcp_id ] ?? []; ?>
									<?php if ( [] !== $ys_mcp_warn ) : ?>
										<ul class="ys-mcp-approval-warnings">
											<?php foreach ( array_slice( $ys_mcp_warn, 0, 3 ) as $ys_mcp_w ) : ?>
												<li><?php echo YSApprovalPreview::esc_literal( $ys_mcp_w ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape（逐字顯示） ?></li>
											<?php endforeach; ?>
											<?php if ( count( $ys_mcp_warn ) > 3 ) : ?>
												<li class="ysca-field__hint"><?php echo esc_html( sprintf( /* translators: %s: 數量 */ __( '還有 %s 則提醒，在「查看內容」裡。', 'ys-mcp' ), number_format_i18n( count( $ys_mcp_warn ) - 3 ) ) ); ?></li>
											<?php endif; ?>
										</ul>
									<?php endif; ?>
									<?php // 1.2.2：展開的內容放在這列下面、橫跨整張表的一列（ys-mcp-detail-row），不擠在內容欄裡。 ?>
									<details class="ys-mcp-preview" data-ys-mcp-detail="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-ys-mcp-detail-action="<?php echo esc_attr( $ys_mcp_pre . 'approval_detail' ); ?>" data-ys-mcp-detail-row="<?php echo esc_attr( 'ys-mcp-detail-' . $ys_mcp_id ); ?>">
										<summary aria-controls="<?php echo esc_attr( 'ys-mcp-detail-' . $ys_mcp_id ); ?>"><?php echo esc_html( sprintf( /* translators: %s: 大小 */ __( '查看內容（%s）', 'ys-mcp' ), size_format( $ys_mcp_bytes, $ys_mcp_bytes >= KB_IN_BYTES ? 1 : 0 ) ) ); ?></summary>
									</details>
								<?php endif; ?>
							</td>
							<td class="ys-mcp-approval-state">
								<?php echo YSAdminMenu::approval_badge( (string) $ys_mcp_row['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
								<?php if ( ! empty( $ys_mcp_row['decided_at'] ) ) : ?>
									<?php $ys_mcp_by = get_userdata( (int) $ys_mcp_row['decided_by'] ); ?>
									<br><small><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['decided_at'] ) . ( $ys_mcp_by ? ' · ' . $ys_mcp_by->user_login : '' ) ); ?></small>
								<?php endif; ?>
								<?php if ( '' !== (string) $ys_mcp_row['note'] ) : ?>
									<br><small><?php echo esc_html( (string) $ys_mcp_row['note'] ); ?></small>
								<?php endif; ?>
								<?php
								// 1.1.0：執行前備份（UpdraftPlus）的狀態；執行中的單先同步一次。
								$ys_mcp_bk = YSPreBackup::display( $ys_mcp_row );
								?>
								<?php if ( '' !== $ys_mcp_bk['text'] ) : ?>
									<br><span class="ysca-badge ysca-badge--<?php echo esc_attr( $ys_mcp_bk['tone'] ); ?>"><?php esc_html_e( '資料庫備份', 'ys-mcp' ); ?></span>
									<small class="ys-mcp-pre-wrap"><?php echo esc_html( $ys_mcp_bk['text'] ); ?></small>
								<?php endif; ?>
							</td>
							<?php
							// 核准、拒絕按鈕：主控台照 YSConsoleAccess；系統設定與個人頁照原規則（個人頁「永遠要核准」的工具只能拒絕）。
							if ( $ys_mcp_console ) {
								$ys_mcp_ok_reject  = $ys_mcp_pending && true === YSConsoleAccess::check_reject( $ys_mcp_actor, $ys_mcp_row );
								$ys_mcp_ok_approve = $ys_mcp_pending && true === YSConsoleAccess::check_approve( $ys_mcp_actor, $ys_mcp_row );
								$ys_mcp_note       = $ys_mcp_ok_reject && ! $ys_mcp_ok_approve && YSApprovalRules::admin_only_row( $ys_mcp_row ) ? __( '這張單一律由網站管理員核准。', 'ys-mcp' ) : '';
								$ys_mcp_ok_retry   = $ys_mcp_bk['retry'] && true === YSConsoleAccess::check_approve( $ys_mcp_actor, $ys_mcp_row );
							} else {
								$ys_mcp_ok_reject  = $ys_mcp_pending && $ys_mcp_manage;
								// 1.2.0：「永遠要核准」的工具，或依輸入算破壞性的單（列表欄位 ys_admin_only），個人頁只能拒絕。
								$ys_mcp_admin_only = $ys_mcp_own && ! $ys_mcp_admin && YSApprovalRules::admin_only_row( $ys_mcp_row );
								$ys_mcp_ok_approve = $ys_mcp_ok_reject && $ys_mcp_self && ! $ys_mcp_admin_only;
								$ys_mcp_note       = $ys_mcp_ok_reject && $ys_mcp_self && $ys_mcp_admin_only ? __( '這張單一律由網站管理員核准。', 'ys-mcp' ) : '';
								$ys_mcp_ok_retry   = $ys_mcp_bk['retry'] && $ys_mcp_manage && $ys_mcp_self && ! $ys_mcp_admin_only;
							}
							?>
							<td class="ys-mcp-approval-act">
								<?php if ( $ys_mcp_ok_retry ) : ?>
									<div class="ys-mcp-decide">
										<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--primary" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'approval_decide' ); ?>" data-approval_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-decision="retry_backup" data-confirm="<?php echo esc_attr( sprintf( /* translators: %s: 核准單號 */ __( '重新用 UpdraftPlus 備份資料庫（#%s）？備份完成後 AI 重送才會執行。', 'ys-mcp' ), $ys_mcp_id ) ); ?>"><?php esc_html_e( '重試備份', 'ys-mcp' ); ?></button>
										<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'approval_decide' ); ?>" data-approval_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-decision="reject" data-ys-mcp-prompt="<?php esc_attr_e( '拒絕的原因（選填，AI 重送時會看到）', 'ys-mcp' ); ?>"><?php esc_html_e( '拒絕', 'ys-mcp' ); ?></button>
										<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
									</div>
								<?php elseif ( $ys_mcp_ok_reject || $ys_mcp_ok_approve ) : ?>
									<div class="ys-mcp-decide">
										<?php if ( '' !== $ys_mcp_note ) : ?><small><?php echo esc_html( $ys_mcp_note ); ?></small><?php endif; ?>
										<?php if ( $ys_mcp_ok_approve ) : ?><button type="button" class="ysca-btn ysca-btn--sm ysca-btn--primary" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'approval_decide' ); ?>" data-approval_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-decision="approve" data-confirm="<?php echo esc_attr( YSAdminUi::sentences( [ $ys_mcp_complete ? '' : __( '這張單的內容預覽不完整，你沒看到全部參數。', 'ys-mcp' ), $ys_mcp_is_masked ? __( '這張單的內容有遮蔽，有部分參數你看不到原文。', 'ys-mcp' ) : '', $ys_mcp_alert ? __( '這張單有要注意的項目（看內容欄的提醒，完整內容在「查看內容」）。', 'ys-mcp' ) : '', sprintf( /* translators: %s: 核准單號 */ __( '核准 #%s？核准後 AI 重送就會執行。', 'ys-mcp' ), $ys_mcp_id ) ] ) ); ?>"><?php esc_html_e( '核准', 'ys-mcp' ); ?></button><?php endif; ?>
										<?php if ( $ys_mcp_ok_reject ) : ?><button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="<?php echo esc_attr( $ys_mcp_pre . 'approval_decide' ); ?>" data-approval_id="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-decision="reject" data-ys-mcp-prompt="<?php esc_attr_e( '拒絕的原因（選填，AI 重送時會看到）', 'ys-mcp' ); ?>"><?php esc_html_e( '拒絕', 'ys-mcp' ); ?></button><?php endif; ?>
										<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
									</div>
								<?php else : ?>
									—
								<?php endif; ?>
							</td>
						</tr>
						<?php if ( $ys_mcp_manage ) : ?>
							<tr class="ys-mcp-detail-row" id="<?php echo esc_attr( 'ys-mcp-detail-' . $ys_mcp_id ); ?>" hidden>
								<td colspan="7">
									<div class="ys-mcp-detail-panel">
										<div class="ys-mcp-detail" data-ys-mcp-detail-body aria-live="polite"></div>
									</div>
								</td>
							</tr>
						<?php endif; ?>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php echo YSAdminMenu::pagination( (int) $ys_mcp['result']['total'], (int) $ys_mcp['page'], (int) $ys_mcp['per_page'], 'approvals', [ 'status' => $ys_mcp_current ], $ys_mcp_slug ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
		<?php endif; ?>
	</div>
</section>
