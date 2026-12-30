<?php
/**
 * 系統設定：全站連線（全部代理、全部 OAuth 連線、專用帳號、進階建立代理）
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp
 */

use YangSheep\MCP\Admin\YSAdminMenu;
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
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">全站的代理</h3><p class="ysca-card__sub">每個 AI 客戶端（或每個人）用一個代理，以綁定帳號的權限操作。AI 實際能用的工具＝代理勾選的 ∩ 綁定帳號的權限上限 ∩ 帳號本身的權限；綁定帳號不在存取政策裡時一個都不能用（代理與授權保留）。<?php echo $ys_mcp['quick_enabled'] ? '要快速建一個，用「快速建立」分頁。' : ''; ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['all_agents'] ) : ?>
			<p class="ysca-field__hint">還沒有代理。<?php echo $ys_mcp['quick_enabled'] ? '到「快速建立」分頁建立，或用下面的「建立代理（進階）」。' : '用下面的「建立代理（進階）」建立。'; ?></p>
		<?php else : ?>
			<nav class="ys-mcp-filters" aria-label="代理狀態">
				<?php foreach ( YSAdminMenu::AGENT_STATUS_FILTERS as $ys_mcp_key => $ys_mcp_label ) : ?>
					<?php $ys_mcp_on = $ys_mcp_f['status'] === $ys_mcp_key; ?>
					<a class="ysca-btn ysca-btn--sm<?php echo $ys_mcp_on ? ' ysca-btn--primary' : ' ysca-btn--ghost'; ?>" href="<?php echo esc_url( YSAdminMenu::url( 'connections', array_filter( [ 'status' => $ys_mcp_key, 'q' => $ys_mcp_f['q'], 'user_id' => $ys_mcp_f['user_id'] ] ) ) ); ?>"<?php echo $ys_mcp_on ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $ys_mcp_label . '（' . (int) ( $ys_mcp['status_counts'][ $ys_mcp_key ] ?? 0 ) . '）' ); ?></a>
				<?php endforeach; ?>
			</nav>
			<form method="get" class="ys-mcp-filterbar" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( YSAdminMenu::PAGE_SLUG ); ?>">
				<input type="hidden" name="tab" value="connections">
				<?php if ( '' !== $ys_mcp_f['status'] ) : ?>
					<input type="hidden" name="status" value="<?php echo esc_attr( $ys_mcp_f['status'] ); ?>">
				<?php endif; ?>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-a-q">搜尋</label>
					<input class="ysca-input" type="search" id="ys-mcp-a-q" name="q" value="<?php echo esc_attr( $ys_mcp_f['q'] ); ?>" placeholder="名稱、說明、帳號">
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-a-user">綁定帳號</label>
					<select class="ysca-select" id="ys-mcp-a-user" name="user_id">
						<option value="0">全部</option>
						<?php foreach ( $ys_mcp['owners'] as $ys_mcp_uid => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_uid ); ?>" <?php selected( (int) $ys_mcp_f['user_id'], (int) $ys_mcp_uid ); ?>><?php echo esc_html( $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="ys-admin-actions">
					<button type="submit" class="ysca-btn">篩選</button>
					<?php if ( $ys_mcp_filtered ) : ?>
						<a class="ysca-btn ysca-btn--ghost" href="<?php echo esc_url( YSAdminMenu::url( 'connections' ) ); ?>">清除</a>
					<?php endif; ?>
				</div>
			</form>

			<form class="ys-mcp-bulkbar" data-ys-mcp-bulk="ys_mcp_agent_bulk" data-ys-mcp-bulk-table="ys-mcp-agents-table">
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-bulk-op">批次操作（勾選的代理）</label>
					<select class="ysca-select" id="ys-mcp-bulk-op" name="op">
						<option value="">選擇操作</option>
						<option value="disable">停用</option>
						<option value="enable">啟用</option>
						<option value="revoke">撤銷（永久失效）</option>
						<option value="delete">刪除（要先停用或撤銷）</option>
					</select>
				</div>
				<div class="ys-admin-actions">
					<button type="submit" class="ysca-btn">套用</button>
					<span class="ys-mcp-bulk-count" data-ys-mcp-bulk-count aria-live="polite">已勾選 0 個</span>
					<?php if ( $ys_mcp_revoked_all > 0 ) : ?>
						<button type="button" class="ysca-btn ysca-btn--danger" data-ys-mcp-action="ys_mcp_agent_bulk" data-op="purge_revoked" data-confirm="<?php echo esc_attr( '刪除全站 ' . $ys_mcp_revoked_all . ' 個已撤銷的代理與它們的授權？稽核紀錄保留。這個動作不能復原。' ); ?>"><?php echo esc_html( '刪除全部已撤銷（' . $ys_mcp_revoked_all . '）' ); ?></button>
					<?php endif; ?>
					<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
				</div>
			</form>

			<?php if ( [] === $ys_mcp['agents'] ) : ?>
				<p class="ysca-field__hint">沒有符合的代理。</p>
			<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-brief" id="ys-mcp-agents-table">
					<thead>
						<tr>
							<th scope="col" class="ys-mcp-col-pick" data-ys-mcp-pick><input type="checkbox" data-ys-mcp-bulk-all aria-label="勾選這一頁全部代理"></th>
							<th scope="col">名稱</th>
							<th scope="col">綁定帳號</th>
							<th scope="col">存取政策</th>
							<th scope="col" data-ys-mcp-side>狀態</th>
							<th scope="col">金鑰</th>
							<th scope="col">可用工具</th>
							<th scope="col">OAuth 連線</th>
							<th scope="col">到期</th>
							<th scope="col">最後使用</th>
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
							<td class="ys-mcp-col-pick"><input type="checkbox" name="agent_ids[]" value="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-ys-mcp-bulk-item aria-label="<?php echo esc_attr( '勾選「' . (string) $ys_mcp_row['name'] . '」' ); ?>"></td>
							<td><a href="<?php echo esc_url( YSAdminMenu::url( 'connections', [ 'agent' => $ys_mcp_id ] ) ); ?>"><strong><?php echo esc_html( (string) $ys_mcp_row['name'] ); ?></strong></a></td>
							<td>
								<?php echo esc_html( $ys_mcp_user ? $ys_mcp_user->user_login : '（帳號已刪除）' ); ?>
								<?php if ( in_array( $ys_mcp_uid, $ys_mcp_assist_ids, true ) ) : ?>
									<span class="ysca-badge ysca-badge--info">專用帳號</span>
								<?php endif; ?>
							</td>
							<td><?php echo YSAdminMenu::policy_badge( (bool) ( $ys_mcp['allowed'][ $ys_mcp_id ] ?? false ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?></td>
							<td><?php echo YSAdminMenu::agent_status_badge( $ys_mcp_row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?></td>
							<?php [ $ys_mcp_kind, $ys_mcp_ktext ] = YSAdminMenu::key_state( $ys_mcp_row ); ?>
						<td><?php if ( 'prefix' === $ys_mcp_kind ) : ?><code><?php echo esc_html( $ys_mcp_ktext ); ?></code><?php elseif ( 'keyless' === $ys_mcp_kind ) : ?><span class="ysca-badge ysca-badge--info"><?php echo esc_html( $ys_mcp_ktext ); ?></span><?php elseif ( 'void' === $ys_mcp_kind ) : ?><span class="ysca-badge ysca-badge--warning"><?php echo esc_html( $ys_mcp_ktext ); ?></span><?php else : ?>—<?php endif; ?></td>
							<td>
								<?php echo esc_html( (string) $ys_mcp_eff ); ?>
								<?php if ( $ys_mcp_raw !== $ys_mcp_eff ) : ?>
									<br><small>勾了 <?php echo esc_html( (string) $ys_mcp_raw ); ?> 個，<?php echo esc_html( (string) ( $ys_mcp_raw - $ys_mcp_eff ) ); ?> 個超出上限</small>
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
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">全站的 OAuth 連線</h3><p class="ysca-card__sub">claude.ai、ChatGPT 等網頁版 AI 授權後的連線。撤銷後客戶端要重新授權。</p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['connections'] ) : ?>
			<p class="ysca-field__hint">目前沒有 OAuth 連線。</p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact">
					<thead>
						<tr>
							<th scope="col">客戶端</th>
							<th scope="col">代理</th>
							<th scope="col">回呼主機</th>
							<th scope="col">授權時間</th>
							<th scope="col">最後使用</th>
							<th scope="col" data-ys-mcp-act>動作</th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp['connections'] as $ys_mcp_conn ) : ?>
						<?php
						$ys_mcp_client = $ys_mcp['oauth_clients'][ (string) $ys_mcp_conn['client_id'] ] ?? null;
						$ys_mcp_cname  = $ys_mcp_client && '' !== (string) $ys_mcp_client['client_name'] ? (string) $ys_mcp_client['client_name'] : '未命名客戶端';
						?>
						<tr>
							<td><strong><?php echo esc_html( $ys_mcp_cname ); ?></strong><br><code class="ys-mcp-toolname"><?php echo esc_html( (string) $ys_mcp_conn['client_id'] ); ?></code></td>
							<td><a href="<?php echo esc_url( YSAdminMenu::url( 'connections', [ 'agent' => (int) $ys_mcp_conn['agent_id'] ] ) ); ?>"><?php echo esc_html( (string) $ys_mcp_conn['agent_name'] ); ?></a></td>
							<td><?php echo esc_html( YSAdminMenu::redirect_hosts( $ys_mcp_client ) ); ?></td>
							<td class="ys-mcp-nowrap"><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_conn['connected_at'] ) ); ?></td>
							<td class="ys-mcp-nowrap"><?php echo esc_html( YSAdminMenu::local_time( $ys_mcp_conn['last_used_at'] ) ); ?></td>
							<td>
								<div class="ys-admin-actions">
									<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="ys_mcp_oauth_revoke" data-agent_id="<?php echo esc_attr( (string) (int) $ys_mcp_conn['agent_id'] ); ?>" data-family="<?php echo esc_attr( (string) $ys_mcp_conn['family_id'] ); ?>" data-confirm="撤銷後這個客戶端要重新授權才能再連線。確定撤銷？">撤銷</button>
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
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">專用帳號</h3><p class="ysca-card__sub">用「專用帳號精靈」建立、只給 AI 用的帳號：角色「<?php echo esc_html( YSAssistantAccount::ROLE_LABEL ); ?>」、不能登入後台、不能重設密碼、沒有應用程式密碼。刪除時它寫的內容轉給你，名下代理停用、金鑰作廢。</p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp['assistants'] ) : ?>
			<p class="ysca-field__hint">目前沒有專用帳號。<?php echo $ys_mcp['quick_enabled'] ? '到「快速建立」分頁用「專用帳號精靈」建立。' : ''; ?></p>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact">
					<thead>
						<tr>
							<th scope="col">帳號</th>
							<th scope="col">建立時間</th>
							<th scope="col" class="ys-mcp-nowrap">名下代理</th>
							<th scope="col">額外能力</th>
							<th scope="col" data-ys-mcp-act>動作</th>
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
							<td><?php echo esc_html( [] === $ys_mcp_caps ? '—' : implode( '、', $ys_mcp_caps ) ); ?></td>
							<td>
								<div class="ys-admin-actions">
									<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--danger" data-ys-mcp-action="ys_mcp_assistant_delete" data-user_id="<?php echo esc_attr( (string) (int) $ys_mcp_user->ID ); ?>" data-confirm="<?php echo esc_attr( '刪除專用帳號「' . $ys_mcp_user->user_login . '」？它寫的內容會轉給你，名下代理停用、金鑰作廢。這個動作不能復原。' ); ?>">刪除帳號</button>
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
	<summary class="ysca-card__head"><div><h3 class="ysca-card__title">建立代理（進階）</h3><p class="ysca-card__sub">自己選綁定帳號、建立後再逐一勾工具。一般情況用「快速建立」比較快。</p></div></summary>
	<div class="ysca-card__body">
		<form class="ys-admin-stack ys-admin-stack--tight" data-ys-mcp-form="ys_mcp_agent_create" data-ys-mcp-keyform>
			<div class="ys-mcp-rows">
				<div class="ysca-field">
					<label class="ysca-field__label ysca-field__label--required" for="ys-mcp-name">名稱</label>
					<input class="ysca-input" type="text" id="ys-mcp-name" name="name" maxlength="191" required placeholder="例：Claude Code（辦公室電腦）">
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label ysca-field__label--required" for="ys-mcp-user">綁定的 WordPress 帳號</label>
					<select class="ysca-select" id="ys-mcp-user" name="user_id" required>
						<option value="">選擇帳號</option>
						<?php foreach ( $ys_mcp['users'] as $ys_mcp_uid => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_uid ); ?>"><?php echo esc_html( $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="ysca-field__hint">代理做的每件事都以這個帳號的權限檢查，新文章的作者也會是這個帳號。帳號要在存取政策裡，代理才能用工具。</p>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-desc">說明</label>
					<textarea class="ysca-textarea" id="ys-mcp-desc" name="description" rows="2"></textarea>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-exp">到期日</label>
					<input class="ysca-input" type="date" id="ys-mcp-exp" name="expires_at">
					<p class="ysca-field__hint">當天 23:59（網站時區）後金鑰失效。留空＝不到期。</p>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-ip">IP 白名單</label>
					<textarea class="ysca-textarea" id="ys-mcp-ip" name="ip_allowlist" rows="2" placeholder="一行一個，可填 IPv4、IPv6 或 CIDR（例 203.0.113.0/24）"></textarea>
					<p class="ysca-field__hint">留空＝不限 IP。網站在 CDN 或反向代理後面時，看到的可能是代理伺服器的 IP。</p>
				</div>
			</div>
			<div class="ys-admin-actions">
				<button type="submit" class="ysca-btn ysca-btn--primary">建立代理並產生金鑰</button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
	</div>
</details>
