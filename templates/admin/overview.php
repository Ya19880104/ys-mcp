<?php
/**
 * 後台：總覽
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Agents\YSQuickCreate;
use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

?>
<div class="ysca-kpi-grid ys-mcp-kpis">
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '啟用中的代理', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( (int) $ys_mcp['active_agents'] ) ); ?></div></div>
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '待核准', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( (int) $ys_mcp['pending'] ) ); ?></div></div>
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '最近 24 小時的工具呼叫', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( (int) $ys_mcp['calls_24h'] ) ); ?></div></div>
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '可以用 MCP 的角色／指定使用者', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( sprintf( /* translators: 1: 角色數量 2: 使用者數量 */ __( '%1$s ／ %2$s', 'ys-mcp' ), number_format_i18n( (int) $ys_mcp['policy_roles'] ), number_format_i18n( (int) $ys_mcp['policy_users'] ) ) ); ?></div></div>
</div>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( 'MCP 端點', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( 'AI 客戶端連這個網址（Streamable HTTP，只收 POST），用代理金鑰當 Bearer token，或經由 OAuth 授權（claude.ai、ChatGPT、Codex，見下方）。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body ys-admin-stack">
		<div class="ys-mcp-copyrow">
			<code class="ys-mcp-code" id="ys-mcp-endpoint"><?php echo esc_html( $ys_mcp['endpoint'] ); ?></code>
			<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-copy="#ys-mcp-endpoint"><?php esc_html_e( '複製', 'ys-mcp' ); ?></button>
		</div>
		<div class="ys-admin-actions ys-mcp-shortcuts">
			<?php if ( YSQuickCreate::enabled() ) : ?>
				<a class="ysca-btn ysca-btn--primary" href="<?php echo esc_url( YSAdminMenu::url( 'quick' ) ); ?>"><?php esc_html_e( '快速建立', 'ys-mcp' ); ?></a>
			<?php endif; ?>
			<a class="ysca-btn" href="<?php echo esc_url( YSAdminMenu::url( 'connections' ) ); ?>"><?php esc_html_e( '全站連線', 'ys-mcp' ); ?></a>
			<a class="ysca-btn" href="<?php echo esc_url( YSAdminMenu::url( 'policy' ) ); ?>"><?php esc_html_e( '存取政策', 'ys-mcp' ); ?></a>
			<a class="ysca-btn" href="<?php echo esc_url( YSConsolePage::url( 'approvals' ) ); ?>"><?php esc_html_e( '查看核准單', 'ys-mcp' ); ?></a>
		</div>
		<div class="ys-admin-note ys-admin-note--info">
			<p><strong><?php esc_html_e( '開始使用：', 'ys-mcp' ); ?></strong></p>
			<ol class="ys-mcp-notes ys-mcp-notes--steps">
				<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 存取政策網址 */ __( '在「<a href="%s">存取政策</a>」決定哪些角色、哪些人可以用 MCP，以及各自的權限上限（預設只有管理員、上限全部）。', 'ys-mcp' ), esc_url( YSAdminMenu::url( 'policy' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 連線 AI 助理網址 */ __( '被允許的人會在左側看到「<a href="%s">連線 AI 助理</a>」選單，自己建立連線、勾工具、核准自己的單。', 'ys-mcp' ), esc_url( YSConnectPage::url() ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				<li><?php esc_html_e( '站長要直接替自己或別人建一個，用「快速建立」：最高權限、指定權限，或替 AI 建專用帳號。', 'ys-mcp' ); ?></li>
			</ol>
		</div>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '用代理金鑰連線', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php echo YSAdminUi::html( sprintf( /* translators: %s: 金鑰的預留字 */ __( 'Claude Code、Codex、Cursor 等本機客戶端。把 <code>%s</code> 換成代理的金鑰。', 'ys-mcp' ), esc_html( YSAdminMenu::key_placeholder() ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p></div></div>
	<div class="ysca-card__body ys-admin-stack">
		<div class="ys-mcp-rows">
			<div class="ys-mcp-row ys-mcp-row--text">
				<p class="ysca-field__label">Claude Code</p>
				<div class="ys-mcp-copyrow">
					<pre class="ys-mcp-pre" id="ys-mcp-cmd-claude"><?php echo esc_html( YSAdminMenu::claude_command() ); ?></pre>
					<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-copy="#ys-mcp-cmd-claude"><?php esc_html_e( '複製', 'ys-mcp' ); ?></button>
				</div>
			</div>
			<div class="ys-mcp-row ys-mcp-row--text">
				<p class="ysca-field__label"><?php esc_html_e( '其他支援 HTTP 的 MCP 客戶端（Cursor、VS Code…）', 'ys-mcp' ); ?></p>
				<div class="ys-mcp-copyrow">
					<pre class="ys-mcp-pre" id="ys-mcp-cmd-json"><?php echo esc_html( YSAdminMenu::json_config() ); ?></pre>
					<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-copy="#ys-mcp-cmd-json"><?php esc_html_e( '複製', 'ys-mcp' ); ?></button>
				</div>
			</div>
		</div>
		<div class="ys-admin-note">
			<ul class="ys-mcp-notes">
				<li><?php esc_html_e( '金鑰等同綁定帳號的權限，請當密碼保管；外洩時到「全站連線」撤銷或重新產生。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '瀏覽器型的客戶端（會帶 Origin 標頭）只接受本站來源；需要其他來源時在「OAuth 與進階設定」加入。', 'ys-mcp' ); ?></li>
				<li><?php echo YSAdminUi::html( __( '網站有防火牆或安全外掛擋匿名 REST API 時，請放行 <code>/wp-json/ys-mcp/v1/mcp</code>。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
			</ul>
		</div>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( 'claude.ai、ChatGPT 與 Codex（OAuth）', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '不用貼金鑰：加上連接器（Codex 是加上伺服器再登入）後會跳到這個網站，由使用者登入、選一個綁定給自己的代理、按「允許連線」。權限和金鑰一樣，是該代理勾選的工具 ∩ 權限上限 ∩ 帳號的權限；不在存取政策裡的人不能授權。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body ys-admin-stack">
		<?php if ( empty( $ys_mcp['dcr_enabled'] ) ) : ?>
			<div class="ys-admin-note ys-admin-note--warning"><p><?php esc_html_e( '「OAuth 與進階設定」裡的「允許 AI 客戶端自動登記」目前關閉，claude.ai、ChatGPT 與 Codex 無法新增連線。要用的話請先打開。', 'ys-mcp' ); ?></p></div>
		<?php endif; ?>
		<div class="ys-mcp-rows">
			<div class="ys-mcp-row ys-mcp-row--text">
				<p class="ysca-field__label"><?php esc_html_e( 'MCP 伺服器網址（三邊都用這個）', 'ys-mcp' ); ?></p>
				<div class="ys-mcp-copyrow">
					<code class="ys-mcp-code" id="ys-mcp-endpoint-oauth"><?php echo esc_html( $ys_mcp['endpoint'] ); ?></code>
					<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-copy="#ys-mcp-endpoint-oauth"><?php esc_html_e( '複製', 'ys-mcp' ); ?></button>
				</div>
			</div>
			<div class="ys-mcp-row ys-mcp-row--text">
				<p class="ysca-field__label">claude.ai</p>
				<ol class="ys-mcp-notes ys-mcp-notes--steps">
					<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 連線 AI 助理網址 */ __( '先在「<a href="%s">連線 AI 助理</a>」建立一個連線，勾好可以用的工具。', 'ys-mcp' ), esc_url( YSConnectPage::url() ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
					<li><?php esc_html_e( 'claude.ai 的「設定 → 連接器」按「新增自訂連接器」，名稱自訂，網址貼上面的 MCP 伺服器網址，進階設定留空。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '按「連線」後會開到本站：登入、選代理、按「允許連線」，回到 claude.ai 就完成。', 'ys-mcp' ); ?></li>
				</ol>
			</div>
			<div class="ys-mcp-row ys-mcp-row--text">
				<p class="ysca-field__label">ChatGPT</p>
				<ol class="ys-mcp-notes ys-mcp-notes--steps">
					<li><?php esc_html_e( '同樣先在「連線 AI 助理」準備好一個連線。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( 'ChatGPT 的「設定 → 應用程式與連接器 → 進階設定」打開「開發者模式」，回到連接器按「建立」。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '填名稱、MCP 伺服器網址貼上面的網址、驗證方式選「OAuth」，建立後依畫面跳到本站登入、選代理、允許連線。', 'ys-mcp' ); ?></li>
				</ol>
			</div>
			<div class="ys-mcp-row ys-mcp-row--text">
				<p class="ysca-field__label"><?php esc_html_e( 'Codex（桌面版 App、Codex CLI）', 'ys-mcp' ); ?></p>
				<ol class="ys-mcp-notes ys-mcp-notes--steps">
					<li><?php esc_html_e( '同樣先在「連線 AI 助理」準備好一個連線（選 Codex）。', 'ys-mcp' ); ?></li>
					<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 連線說明網址 */ __( '照「<a href="%s">連線說明</a>」Codex 分頁的指令加上這個網站（<code>codex mcp add</code>，或寫進桌面版 App 與 CLI 共用的 <code>config.toml</code>），再執行 <code>codex mcp login</code>。', 'ys-mcp' ), esc_url( YSConnectPage::url( 'guide' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
					<li><?php esc_html_e( '瀏覽器會開到本站：登入、選代理、按「允許連線」，授權結果直接交回你電腦上的 Codex。', 'ys-mcp' ); ?></li>
				</ol>
			</div>
		</div>
		<div class="ys-admin-note">
			<ul class="ys-mcp-notes">
				<li><?php esc_html_e( '選單名稱以各服務當下的畫面為準；方案限制（例如團隊版要由管理員新增）請看各服務的說明。', 'ys-mcp' ); ?></li>
				<li><?php echo YSAdminUi::html( __( 'claude.ai 與 ChatGPT 是從它們的伺服器連過來，網站必須能從外部以 https 連到；只在內網或本機的網站請改用代理金鑰。Codex 從你的電腦連線，授權後回到本機的 <code>http://127.0.0.1</code>。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				<li><?php esc_html_e( '連上的客戶端會列在代理頁的「OAuth 連線」與「全站連線」，可以隨時撤銷。停用代理、改綁帳號或刪除帳號都會讓它的 OAuth 連線失效。', 'ys-mcp' ); ?></li>
				<li><?php echo YSAdminUi::html( __( '防火牆或安全外掛擋匿名請求時，除了 MCP 網址，也要放行 <code>/.well-known/oauth-protected-resource</code>、<code>/.well-known/oauth-authorization-server</code> 與 <code>/wp-json/ys-mcp/v1/oauth/</code>。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
			</ul>
		</div>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '工具包', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '依賴的外掛沒啟用時，該包的工具不會出現。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<div class="ys-admin-table-frame">
			<table class="ysca-table ys-admin-table--compact">
				<thead><tr><th scope="col"><?php esc_html_e( '工具包', 'ys-mcp' ); ?></th><th scope="col"><?php esc_html_e( '說明', 'ys-mcp' ); ?></th><th scope="col" data-ys-mcp-side><?php esc_html_e( '狀態', 'ys-mcp' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $ys_mcp['packs'] as $ys_mcp_pack ) : ?>
					<tr>
						<td><?php echo esc_html( YSI18n::label( $ys_mcp_pack->label() ) ); ?> <code><?php echo esc_html( $ys_mcp_pack->slug() ); ?></code></td>
						<td><?php echo esc_html( YSI18n::label( $ys_mcp_pack->description() ) ); ?></td>
						<td><?php echo $ys_mcp_pack->dependency() ? '<span class="ysca-badge ysca-badge--success">' . esc_html__( '可用', 'ys-mcp' ) . '</span>' : '<span class="ysca-badge ysca-badge--neutral">' . esc_html__( '依賴的外掛未啟用', 'ys-mcp' ) . '</span>'; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</div>
</section>
