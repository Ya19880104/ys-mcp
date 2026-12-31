<?php
/**
 * 系統設定：全站連線（全部代理、全部 OAuth 連線、專用帳號、進階建立代理）
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSAssistantAccount;

defined( 'ABSPATH' ) || exit;

// 專用帳號名下的代理數（全部代理，不只這一頁）；全站已撤銷的代理數（「刪除全部已撤銷」用）。
$ys_mcp_assist_agents = [];
$ys_mcp_revoked_all   = 0;
foreach ( $ys_mcp['all_agents'] as $ys_mcp_row ) {
	$ys_mcp_assist_agents[ (int) $ys_mcp_row['user_id'] ] = ( $ys_mcp_assist_agents[ (int) $ys_mcp_row['user_id'] ] ?? 0 ) + 1;
	if ( YSAgentRepository::STATUS_REVOKED === (string) $ys_mcp_row['status'] ) {
		++$ys_mcp_revoked_all;
	}
}
$ys_mcp_assist_ids = array_map( static fn( $u ): int => (int) $u->ID, (array) $ys_mcp['assistants'] );
$ys_mcp_f          = $ys_mcp['filters'];
$ys_mcp_filtered   = '' !== $ys_mcp_f['q'] || $ys_mcp_f['user_id'] > 0 || '' !== $ys_mcp_f['status'];

// 建立代理、重新產生金鑰的結果用金鑰視窗顯示（金鑰只在 AJAX 回應裡，關掉視窗就清掉）。
YSAdminMenu::include_template( 'partials/key-modal.php', [ 'guide' => $ys_mcp['guide'] ] );
?>
<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '全站的代理', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php echo esc_html( YSAdminUi::sentences( [ __( '每個 AI 客戶端（或每個人）用一個代理，以綁定帳號的權限操作。AI 實際能用的工具＝代理勾選的 ∩ 綁定帳號的權限上限 ∩ 帳號本身的權限；綁定帳號不在存取政策裡時一個都不能用（代理與授權保留）。', 'ys-mcp' ), $ys_mcp['quick_enabled'] ? __( '要快速建一個，用「快速建立」分頁。', 'ys-mcp' ) : '' ] ) ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['all_agents'] ) : ?>
			<p class="ysca-field__hint"><?php echo esc_html( $ys_mcp['quick_enabled'] ? __( '還沒有代理。到「快速建立」分頁建立，或用下面的「建立代理（進階）」。', 'ys-mcp' ) : __( '還沒有代理。用下面的「建立代理（進階）」建立。', 'ys-mcp' ) ); ?></p>
		<?php else : ?>
			<nav class="ys-mcp-filters" aria-label="<?php esc_attr_e( '代理狀態', 'ys-mcp' ); ?>">
				<?php foreach ( YSAdminMenu::agent_status_filters() as $ys_mcp_key => $ys_mcp_label ) : ?>
					<?php $ys_mcp_on = $ys_mcp_f['status'] === $ys_mcp_key; ?>
					<a class="ysca-btn ysca-btn--sm<?php echo $ys_mcp_on ? ' ysca-btn--primary' : ' ysca-btn--ghost'; ?>" href="<?php echo esc_url( YSAdminMenu::url( 'connections', array_filter( [ 'status' => $ys_mcp_key, 'q' => $ys_mcp_f['q'], 'user_id' => $ys_mcp_f['user_id'] ] ) ) ); ?>"<?php echo $ys_mcp_on ? ' aria-current="page"' : ''; ?>><?php echo esc_html( sprintf( /* translators: 1: 狀態 2: 數量 */ __( '%1$s（%2$s）', 'ys-mcp' ), $ys_mcp_label, number_format_i18n( (int) ( $ys_mcp['status_counts'][ $ys_mcp_key ] ?? 0 ) ) ) ); ?></a>
				<?php endforeach; ?>
			</nav>
			<form method="get" class="ys-mcp-filterbar" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( YSAdminMenu::PAGE_SLUG ); ?>">
				<input type="hidden" name="tab" value="connections">
				<?php if ( '' !== $ys_mcp_f['status'] ) : ?>
					<input type="hidden" name="status" value="<?php echo esc_attr( $ys_mcp_f['status'] ); ?>">
				<?php endif; ?>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-a-q"><?php esc_html_e( '搜尋', 'ys-mcp' ); ?></label>
					<input class="ysca-input" type="search" id="ys-mcp-a-q" name="q" value="<?php echo esc_attr( $ys_mcp_f['q'] ); ?>" placeholder="<?php esc_attr_e( '名稱、說明、帳號', 'ys-mcp' ); ?>">
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-a-user"><?php esc_html_e( '綁定帳號', 'ys-mcp' ); ?></label>
					<select class="ysca-select" id="ys-mcp-a-user" name="user_id">
						<option value="0"><?php esc_html_e( '全部', 'ys-mcp' ); ?></option>
						<?php foreach ( $ys_mcp['owners'] as $ys_mcp_uid => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_uid ); ?>" <?php selected( (int) $ys_mcp_f['user_id'], (int) $ys_mcp_uid ); ?>><?php echo esc_html( $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="ys-admin-actions">
					<button type="submit" class="ysca-btn"><?php esc_html_e( '篩選', 'ys-mcp' ); ?></button>
					<?php if ( $ys_mcp_filtered ) : ?>
						<a class="ysca-btn ysca-btn--ghost" href="<?php echo esc_url( YSAdminMenu::url( 'connections' ) ); ?>"><?php esc_html_e( '清除', 'ys-mcp' ); ?></a>
					<?php endif; ?>
				</div>
			</form>

			<form class="ys-mcp-bulkbar" data-ys-mcp-bulk="ys_mcp_agent_bulk" data-ys-mcp-bulk-table="ys-mcp-agents-table">
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-bulk-op"><?php esc_html_e( '批次操作（勾選的代理）', 'ys-mcp' ); ?></label>
					<select class="ysca-select" id="ys-mcp-bulk-op" name="op">
						<option value=""><?php esc_html_e( '選擇操作', 'ys-mcp' ); ?></option>
						<option value="disable"><?php esc_html_e( '停用', 'ys-mcp' ); ?></option>
						<option value="enable"><?php esc_html_e( '啟用', 'ys-mcp' ); ?></option>
						<option value="revoke"><?php esc_html_e( '撤銷（永久失效）', 'ys-mcp' ); ?></option>
						<option value="delete"><?php esc_html_e( '刪除（要先停用或撤銷）', 'ys-mcp' ); ?></option>
					</select>
				</div>
				<div class="ys-admin-actions">
					<button type="submit" class="ysca-btn"><?php esc_html_e( '套用', 'ys-mcp' ); ?></button>
					<span class="ys-mcp-bulk-count" data-ys-mcp-bulk-count aria-live="polite"><?php echo esc_html( sprintf( /* translators: %s: 數量 */ __( '已勾選 %s 個', 'ys-mcp' ), 0 ) ); ?></span>
					<?php if ( $ys_mcp_revoked_all > 0 ) : ?>
						<button type="button" class="ysca-btn ysca-btn--danger" data-ys-mcp-action="ys_mcp_agent_bulk" data-op="purge_revoked" data-confirm="<?php echo esc_attr( sprintf( /* translators: %s: 數量 */ __( '刪除全站 %s 個已撤銷的代理與它們的授權？稽核紀錄保留。這個動作不能復原。', 'ys-mcp' ), number_format_i18n( $ys_mcp_revoked_all ) ) ); ?>"><?php echo esc_html( sprintf( /* translators: %s: 數量 */ __( '刪除全部已撤銷（%s）', 'ys-mcp' ), number_format_i18n( $ys_mcp_revoked_all ) ) ); ?></button>
					<?php endif; ?>
					<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
				</div>
			</form>

			<?php if ( [] === $ys_mcp['agents'] ) : ?>
				<p class="ysca-field__hint"><?php esc_html_e( '沒有符合的代理。', 'ys-mcp' ); ?></p>
			<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-brief" id="ys-mcp-agents-table">
					<thead>
						<tr>
							<th scope="col" class="ys-mcp-col-pick" data-ys-mcp-pick="<?php esc_attr_e( '全選這一頁', 'ys-mcp' ); ?>"><input type="checkbox" data-ys-mcp-bulk-all aria-label="<?php esc_attr_e( '勾選這一頁全部代理', 'ys-mcp' ); ?>"></th>
							<th scope="col" class="ys-mcp-col-name"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '綁定帳號', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '存取政策', 'ys-mcp' ); ?></th>
							<th scope="col" data-ys-mcp-side><?php esc_html_e( '狀態', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '金鑰', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-col-tools"><?php esc_html_e( '可用工具', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'OAuth 連線', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '到期', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '最後使用', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp['agents'] as $ys_mcp_row ) : ?>
						<?php
						$ys_mcp_id   = (int) $ys_mcp_row['id'];
						$ys_mcp_uid  = (int) $ys_mcp_row['user_id'];
						$ys_mcp_user = get_userdata( $ys_mcp_uid );
						$ys_mcp_raw  = (int) ( $ys_mcp['grant_count'][ $ys_mcp_id ] ?? 0 );
						$ys_mcp_eff  = (int) ( $ys_mcp['effective'][ $ys_mcp_id ] ?? 0 );
						?>
						<tr>
							<td class="ys-mcp-col-pick"><input type="checkbox" name="agent_ids[]" value="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-ys-mcp-bulk-item aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 代理名稱 */ __( '勾選「%s」', 'ys-mcp' ), (string) $ys_mcp_row['name'] ) ); ?>"></td>
							<td><a href="<?php echo esc_url( YSAdminMenu::url( 'connections', [ 'agent' => $ys_mcp_id ] ) ); ?>"><strong><?php echo esc_html( (string) $ys_mcp_row['name'] ); ?></strong></a></td>
							<td>
								<?php echo esc_html( $ys_mcp_user ? $ys_mcp_user->user_login : __( '（帳號已刪除）', 'ys-mcp' ) ); ?>
								<?php if ( in_array( $ys_mcp_uid, $ys_mcp_assist_ids, true ) ) : ?>
									<span class="ysca-badge ysca-badge--info"><?php esc_html_e( '專用帳號', 'ys-mcp' ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo YSAdminMenu::policy_badge( (bool) ( $ys_mcp['allowed'][ $ys_mcp_id ] ?? false ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?></td>
							<td><?php echo YSAdminMenu::agent_status_badge( $ys_mcp_row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?></td>
							<?php [ $ys_mcp_kind, $ys_mcp_ktext ] = YSAdminMenu::key_state( $ys_mcp_row ); ?>
						<td><?php if ( 'prefix' === $ys_mcp_kind ) : ?><code><?php echo esc_html( $ys_mcp_ktext ); ?></code><?php elseif ( 'keyless' === $ys_mcp_kind ) : ?><span class="ysca-badge ysca-badge--info"><?php echo esc_html( $ys_mcp_ktext ); ?></span><?php elseif ( 'void' === $ys_mcp_kind ) : ?><span class="ysca-badge ysca-badge--warning"><?php echo esc_html( $ys_mcp_ktext ); ?></span><?php else : ?>—<?php endif; ?></td>
							<td>
								<?php echo esc_html( (string) $ys_mcp_eff ); ?>
								<?php if ( $ys_mcp_raw !== $ys_mcp_eff ) : ?>
									<br><small><?php echo esc_html( sprintf( /* translators: 1: 勾選的工具數量 2: 超出上限的數量 */ __( '勾了 %1$s 個，%2$s 個超出上限', 'ys-mcp' ), number_format_i18n( $ys_mcp_raw ), number_format_i18n( $ys_mcp_raw - $ys_mcp_eff ) ) ); ?></small>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( (string) ( $ys_mcp['oauth_count'][ $ys_mcp_id ] ?? 0 ) ); ?></td>
							<td class="ys-mcp-nowrap"><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['expires_at'] ) ); ?></td>
							<td class="ys-mcp-nowrap">
								<?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_row['last_used_at'] ) ); ?>
								<?php if ( '' !== (string) $ys_mcp_row['last_used_ip'] ) : ?>
									<br><small><?php echo esc_html( (string) $ys_mcp_row['last_used_ip'] ); ?></small>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php echo YSAdminMenu::pagination( (int) $ys_mcp['total'], (int) $ys_mcp['page'], (int) $ys_mcp['per_page'], 'connections', $ys_mcp_f ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '全站的 OAuth 連線', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( 'claude.ai、ChatGPT 等網頁版 AI 授權後的連線。撤銷後客戶端要重新授權。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['connections'] ) : ?>
			<p class="ysca-field__hint"><?php esc_html_e( '目前沒有 OAuth 連線。', 'ys-mcp' ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( '客戶端', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '代理', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '回呼主機', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '授權時間', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '最後使用', 'ys-mcp' ); ?></th>
							<th scope="col" data-ys-mcp-act><?php esc_html_e( '動作', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp['connections'] as $ys_mcp_conn ) : ?>
						<?php
						$ys_mcp_client = $ys_mcp['oauth_clients'][ (string) $ys_mcp_conn['client_id'] ] ?? null;
						$ys_mcp_cname  = $ys_mcp_client && '' !== (string) $ys_mcp_client['client_name'] ? (string) $ys_mcp_client['client_name'] : __( '未命名客戶端', 'ys-mcp' );
						?>
						<tr>
							<td><strong><?php echo esc_html( $ys_mcp_cname ); ?></strong><br><code class="ys-mcp-toolname"><?php echo esc_html( (string) $ys_mcp_conn['client_id'] ); ?></code></td>
							<td><a href="<?php echo esc_url( YSAdminMenu::url( 'connections', [ 'agent' => (int) $ys_mcp_conn['agent_id'] ] ) ); ?>"><?php echo esc_html( (string) $ys_mcp_conn['agent_name'] ); ?></a></td>
							<td><?php echo esc_html( YSAdminMenu::redirect_hosts( $ys_mcp_client ) ); ?></td>
							<td class="ys-mcp-nowrap"><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_conn['connected_at'] ) ); ?></td>
							<td class="ys-mcp-nowrap"><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_conn['last_used_at'] ) ); ?></td>
							<td>
								<div class="ys-admin-actions">
									<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="ys_mcp_oauth_revoke" data-agent_id="<?php echo esc_attr( (string) (int) $ys_mcp_conn['agent_id'] ); ?>" data-family="<?php echo esc_attr( (string) $ys_mcp_conn['family_id'] ); ?>" data-confirm="<?php esc_attr_e( '撤銷後這個客戶端要重新授權才能再連線。確定撤銷？', 'ys-mcp' ); ?>"><?php esc_html_e( '撤銷', 'ys-mcp' ); ?></button>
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

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '專用帳號', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php echo esc_html( sprintf( /* translators: %s: 角色名稱 */ __( '用「專用帳號精靈」建立、只給 AI 用的帳號：角色「%s」、不能登入後台、不能重設密碼、沒有應用程式密碼。刪除時它寫的內容轉給你，名下代理停用、金鑰作廢。', 'ys-mcp' ), YSAssistantAccount::role_label() ) ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['assistants'] ) : ?>
			<p class="ysca-field__hint"><?php echo esc_html( $ys_mcp['quick_enabled'] ? __( '目前沒有專用帳號。到「快速建立」分頁用「專用帳號精靈」建立。', 'ys-mcp' ) : __( '目前沒有專用帳號。', 'ys-mcp' ) ); ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( '帳號', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '建立時間', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '名下代理', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '額外能力', 'ys-mcp' ); ?></th>
							<th scope="col" data-ys-mcp-act><?php esc_html_e( '動作', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp['assistants'] as $ys_mcp_user ) : ?>
						<?php
						$ys_mcp_caps = array_keys( array_filter( (array) $ys_mcp_user->caps, static fn( $v, $k ): bool => (bool) $v && ! wp_roles()->is_role( (string) $k ), ARRAY_FILTER_USE_BOTH ) );
						?>
						<tr>
							<td class="ys-mcp-nowrap"><strong><?php echo esc_html( $ys_mcp_user->display_name ); ?></strong><br><code class="ys-mcp-toolname"><?php echo esc_html( $ys_mcp_user->user_login ); ?></code></td>
							<td class="ys-mcp-nowrap"><?php echo esc_html( YSAdminMenu::local_time( (string) $ys_mcp_user->user_registered ) ); ?></td>
							<td><?php echo esc_html( (string) ( $ys_mcp_assist_agents[ (int) $ys_mcp_user->ID ] ?? 0 ) ); ?></td>
							<td><?php echo esc_html( [] === $ys_mcp_caps ? '—' : implode( __( '、', 'ys-mcp' ), $ys_mcp_caps ) ); ?></td>
							<td>
								<div class="ys-admin-actions">
									<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="ys_mcp_assistant_delete" data-user_id="<?php echo esc_attr( (string) (int) $ys_mcp_user->ID ); ?>" data-confirm="<?php echo esc_attr( sprintf( /* translators: %s: 登入名 */ __( '刪除專用帳號「%s」？它寫的內容會轉給你，名下代理停用、金鑰作廢。這個動作不能復原。', 'ys-mcp' ), $ys_mcp_user->user_login ) ); ?>"><?php esc_html_e( '刪除帳號', 'ys-mcp' ); ?></button>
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

<details class="ysca-card ys-admin-details">
	<summary class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '建立代理（進階）', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '自己選綁定帳號、建立後再逐一勾工具。一般情況用「快速建立」比較快。', 'ys-mcp' ); ?></p></div></summary>
	<div class="ysca-card__body">
		<form class="ys-admin-stack ys-admin-stack--tight" data-ys-mcp-form="ys_mcp_agent_create" data-ys-mcp-keyform>
			<div class="ys-mcp-rows">
				<div class="ysca-field">
					<label class="ysca-field__label ysca-field__label--required" for="ys-mcp-name"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></label>
					<input class="ysca-input" type="text" id="ys-mcp-name" name="name" maxlength="191" required placeholder="<?php esc_attr_e( '例：Claude Code（辦公室電腦）', 'ys-mcp' ); ?>">
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label ysca-field__label--required" for="ys-mcp-user"><?php esc_html_e( '綁定的 WordPress 帳號', 'ys-mcp' ); ?></label>
					<select class="ysca-select" id="ys-mcp-user" name="user_id" required>
						<option value=""><?php esc_html_e( '選擇帳號', 'ys-mcp' ); ?></option>
						<?php foreach ( $ys_mcp['users'] as $ys_mcp_uid => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_uid ); ?>"><?php echo esc_html( $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="ysca-field__hint"><?php esc_html_e( '代理做的每件事都以這個帳號的權限檢查，新文章的作者也會是這個帳號。帳號要在存取政策裡，代理才能用工具。', 'ys-mcp' ); ?></p>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-desc"><?php esc_html_e( '說明', 'ys-mcp' ); ?></label>
					<textarea class="ysca-textarea" id="ys-mcp-desc" name="description" rows="2"></textarea>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-exp"><?php esc_html_e( '到期日', 'ys-mcp' ); ?></label>
					<input class="ysca-input" type="date" id="ys-mcp-exp" name="expires_at">
					<p class="ysca-field__hint"><?php esc_html_e( '當天 23:59（網站時區）後金鑰失效。留空＝不到期。', 'ys-mcp' ); ?></p>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-ip"><?php esc_html_e( 'IP 白名單', 'ys-mcp' ); ?></label>
					<textarea class="ysca-textarea" id="ys-mcp-ip" name="ip_allowlist" rows="2" placeholder="<?php esc_attr_e( '一行一個，可填 IPv4、IPv6 或 CIDR（例 203.0.113.0/24）', 'ys-mcp' ); ?>"></textarea>
					<p class="ysca-field__hint"><?php esc_html_e( '留空＝不限 IP。網站在 CDN 或反向代理後面時，看到的可能是代理伺服器的 IP。', 'ys-mcp' ); ?></p>
				</div>
			</div>
			<div class="ys-admin-actions">
				<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '建立代理並產生金鑰', 'ys-mcp' ); ?></button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
	</div>
</details>
