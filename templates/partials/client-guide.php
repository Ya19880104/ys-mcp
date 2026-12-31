<?php
/**
 * 共用：依 AI 用戶端分頁的連線教學（「連線說明」分頁、建立連線完成、金鑰視窗共用）
 *
 * 分頁：ChatGPT｜Claude｜Codex｜Cursor｜其他。每頁只放那一家的內容（ChatGPT 頁不提 Claude、金鑰；Cursor 頁不提 ChatGPT、Claude…）。
 * 段落標 data-ys-mcp-guide-auth="oauth|key"：彈窗依用戶端只露需要的那段（例如選 Claude Code 只露 Claude 頁的金鑰段）。
 * Codex 頁（1.0.0）：主寫 OAuth（codex mcp add＋codex mcp login，或直接編輯桌面版 App 與 CLI 共用的 config.toml），另附「也可以用金鑰」
 * （金鑰放環境變數、config.toml 寫 bearer_token_env_var）。桌面版 App 的畫面沒有查證，不寫按鈕名稱，只附 OpenAI 的說明連結。
 * data-ys-mcp-snippet 的範例平時是預留字；建立連線或重新產生金鑰的 AJAX 回應才由 JS 換成帶金鑰的版本，關掉視窗就換回預留字。
 * data-ys-mcp-guide-prep 的「開始前先建立連線」與「範例的預留字要換成金鑰」在彈窗裡不顯示（已經建好、範例已帶好金鑰）。
 * OAuth 段在動態註冊關閉、或「允許的回呼主機」清單擋到該用戶端時，顯示提醒並寫出要開的設定（data-ys-mcp-oauth-warning）。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp guide（YSAdminMenu::guide_data()）、id（元素 id 前綴）。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;

defined( 'ABSPATH' ) || exit;

$ys_mcp_g     = (array) $ys_mcp['guide'];
$ys_mcp_gid   = (string) ( $ys_mcp['id'] ?? 'ys-mcp-guide' );
$ys_mcp_ep    = (string) $ys_mcp_g['endpoint'];
$ys_mcp_snips = (array) $ys_mcp_g['snippets'];
$ys_mcp_cx    = (array) ( $ys_mcp_g['codex'] ?? [] );
$ys_mcp_own   = ! empty( $ys_mcp_g['approvals_own'] ); // 看畫面的人能不能核准自己的單（1.7.0）。
$ys_mcp_tabs  = [
	'chatgpt' => 'ChatGPT',
	'claude'  => 'Claude',
	'codex'   => 'Codex',
	'cursor'  => 'Cursor',
	'other'   => __( '其他', 'ys-mcp' ),
];

// OAuth 提醒：動態註冊關閉、回呼主機被擋。$ys_mcp_who＝用戶端名稱（只寫那一家）。
$ys_mcp_warn = static function ( string $client, string $who ) use ( $ys_mcp_g ): void {
	$where = __( '「MCP 系統設定 → OAuth 與進階設定 → OAuth 連線」', 'ys-mcp' );
	$link  = '' !== (string) $ys_mcp_g['settings_url'] ? ' <a href="' . esc_url( (string) $ys_mcp_g['settings_url'] ) . '">' . esc_html__( '前往設定', 'ys-mcp' ) . '</a>' : '';
	if ( empty( $ys_mcp_g['dcr_enabled'] ) ) {
		echo '<div class="ys-admin-note ys-admin-note--warning" data-ys-mcp-oauth-warning><p>' . YSAdminUi::html( sprintf( /* translators: 1: 用戶端名稱 2: 設定的位置（含引號） */ __( '<strong>%1$s 目前加不上這個網站：</strong>網站關閉了「AI 客戶端自動登記」。請網站管理員到%2$s打開「允許 AI 客戶端自動登記（動態客戶端註冊）」。', 'ys-mcp' ), esc_html( $who ), esc_html( $where ) ) . $link ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses
	}
	if ( isset( $ys_mcp_g['redirect_blocked'][ $client ] ) ) {
		$host = (string) $ys_mcp_g['redirect_blocked'][ $client ];
		echo '<div class="ys-admin-note ys-admin-note--warning" data-ys-mcp-oauth-warning><p>' . YSAdminUi::html( sprintf( /* translators: 1: 用戶端名稱 2: 回呼主機 3: 設定的位置（含引號） */ __( '<strong>%1$s 的授權會被擋：</strong>網站的「允許的回呼主機」清單沒有 <code>%2$s</code>。請網站管理員到%3$s的「允許的回呼主機」加上 <code>%2$s</code>（或清空＝不限制）。', 'ys-mcp' ), esc_html( $who ), esc_html( $host ), esc_html( $where ) ) . $link ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses
	}
};
// 複製列。
$ys_mcp_copy = static function ( string $id, string $text, string $label, string $tag = 'code', string $snippet = '' ): void {
	$class = 'pre' === $tag ? 'ys-mcp-pre' : 'ys-mcp-code';
	echo '<div class="ys-mcp-copyrow"><' . $tag . ' class="' . esc_attr( $class ) . '" id="' . esc_attr( $id ) . '"' . ( '' !== $snippet ? ' data-ys-mcp-snippet="' . esc_attr( $snippet ) . '"' : '' ) . '>' . esc_html( $text ) . '</' . $tag . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 標籤名稱是固定值
	echo '<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-copy="#' . esc_attr( $id ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html__( '複製', 'ys-mcp' ) . '</button></div>';
};
// 說明圖（外掛內 assets/img/guide/；寬高從檔案讀）。
$ys_mcp_shot = static function ( string $file, string $alt, string $caption ): void {
	$path = YS_MCP_PLUGIN_DIR . 'assets/img/guide/' . $file;
	if ( ! is_readable( $path ) ) {
		return;
	}
	$size = (array) ( getimagesize( $path ) ?: [ 0, 0 ] );
	echo '<figure class="ys-mcp-shot"><img src="' . esc_url( YS_MCP_PLUGIN_URL . 'assets/img/guide/' . $file ) . '" alt="' . esc_attr( $alt ) . '" width="' . esc_attr( (string) (int) $size[0] ) . '" height="' . esc_attr( (string) (int) $size[1] ) . '" loading="lazy" decoding="async">';
	echo '<figcaption class="ysca-field__hint">' . esc_html( $caption ) . '</figcaption></figure>';
};
$ys_mcp_gpt_note  = __( '圖上橘色圓圈的數字是步驟編號。ChatGPT 畫面可能更新，以實際畫面為準。', 'ys-mcp' );
?>
<div class="ys-mcp-guide" data-ys-mcp-guide>
	<div class="ysca-segmented ys-mcp-guide__tabs" role="tablist" aria-label="<?php esc_attr_e( '選擇 AI 用戶端', 'ys-mcp' ); ?>" data-ys-mcp-guide-tabs>
		<?php $ys_mcp_first = true; ?>
		<?php foreach ( $ys_mcp_tabs as $ys_mcp_slug => $ys_mcp_label ) : ?>
			<button type="button" role="tab" class="ysca-segmented__item<?php echo $ys_mcp_first ? ' is-active' : ''; ?>" id="<?php echo esc_attr( $ys_mcp_gid . '-tab-' . $ys_mcp_slug ); ?>" aria-controls="<?php echo esc_attr( $ys_mcp_gid . '-panel-' . $ys_mcp_slug ); ?>" aria-selected="<?php echo $ys_mcp_first ? 'true' : 'false'; ?>" tabindex="<?php echo $ys_mcp_first ? '0' : '-1'; ?>" data-ys-mcp-guide-tab="<?php echo esc_attr( $ys_mcp_slug ); ?>"><?php echo esc_html( $ys_mcp_label ); ?></button>
			<?php $ys_mcp_first = false; ?>
		<?php endforeach; ?>
	</div>

	<p class="ysca-field__hint ys-mcp-guide__login" data-ys-mcp-guide-auth="oauth"><?php esc_html_e( '網站有隱藏登入網址的話，用登入授權（OAuth）連線前，請先在同一個瀏覽器登入這個網站的後台。連線時看到要你先登入的提示或找不到頁面，登入後重新整理那一頁；還是不行就回到 AI 用戶端再按一次連線。', 'ys-mcp' ); ?></p>

	<section class="ys-mcp-guide__panel" role="tabpanel" id="<?php echo esc_attr( $ys_mcp_gid . '-panel-chatgpt' ); ?>" aria-labelledby="<?php echo esc_attr( $ys_mcp_gid . '-tab-chatgpt' ); ?>" data-ys-mcp-guide-panel="chatgpt" tabindex="0">
		<div class="ys-admin-stack" data-ys-mcp-guide-auth="oauth">
			<h4 class="ysca-card__title"><?php esc_html_e( 'ChatGPT（OAuth，不用金鑰）', 'ys-mcp' ); ?></h4>
			<?php $ys_mcp_warn( 'chatgpt', 'ChatGPT' ); ?>
			<p data-ys-mcp-guide-prep><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '開始前：先到「<a href="%s">我的連線</a>」按「建立連線」，選「ChatGPT」、勾好可以用的工具（不會產生金鑰）。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			<ol class="ys-mcp-notes ys-mcp-notes--steps ys-mcp-guide__steps">
				<li>
					<?php echo YSAdminUi::html( __( '打開 chatgpt.com，到左側的「外掛程式」（Plugins），按右上角「新增」→「新增自訂 MCP 伺服器」。<br>', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?>
					<span class="ysca-field__hint"><?php esc_html_e( '還是舊介面的話：「設定 → 應用程式與連接器 → 進階」打開「開發者模式」，回到「應用程式與連接器」按「建立」。', 'ys-mcp' ); ?></span>
					<?php $ys_mcp_shot( 'chatgpt-add-custom-mcp.png', __( 'ChatGPT「新增自訂 MCP 伺服器」視窗：由上到下是圖示（選填）、名稱、說明（選填）、連線（伺服器 URL）、身分驗證選 OAuth、進階 OAuth 設定、「我已瞭解並希望繼續」勾選框，以及「建立為外掛程式」按鈕', 'ys-mcp' ), $ys_mcp_gpt_note ); ?>
				</li>
				<li><?php esc_html_e( '「名稱」自己取（例如網站名稱）；「說明」可以不填。', 'ys-mcp' ); ?></li>
				<li>
					<?php esc_html_e( '「連線」選「伺服器 URL」，貼上這個網站的 MCP 伺服器網址：', 'ys-mcp' ); ?>

					<?php $ys_mcp_copy( $ys_mcp_gid . '-ep-chatgpt', $ys_mcp_ep, __( '複製 MCP 伺服器網址', 'ys-mcp' ) ); ?>
				</li>
				<li><?php esc_html_e( '「身分驗證」選「OAuth」。ChatGPT 不能填金鑰，靠 OAuth 登入這個網站授權。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '「進階 OAuth 設定」通常不用動，ChatGPT 會自動偵測並登記。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '勾「我已瞭解並希望繼續」，按「建立為外掛程式」。', 'ys-mcp' ); ?></li>
				<li>
					<div class="ys-admin-note ys-admin-note--warning">
						<p><?php echo YSAdminUi::html( __( '<strong>建立後 ChatGPT 會跳出一個小視窗，一定要按「繼續 ＜你取的名稱＞」</strong>，才會開這個網站的授權頁。沒按的話不會跳轉，看起來像「沒反應」。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
					</div>
					<?php $ys_mcp_shot( 'chatgpt-continue.png', __( 'ChatGPT 建立外掛程式後跳出的小視窗，中間有一顆「繼續 ＜名稱＞」按鈕，要按它才會開網站的授權頁', 'ys-mcp' ), $ys_mcp_gpt_note ); ?>
				</li>
				<li>
					<?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '在這個網站登入，授權頁的「要連到哪個代理」選你在「<a href="%s">我的連線</a>」建立的連線，按「允許連線」，就會回到 ChatGPT。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?>
					<?php $ys_mcp_shot( 'consent-page.png', __( '這個網站的授權頁：上面列出客戶端、授權後回到的網址、要求的權限範圍與你的帳號；「要連到哪個代理」選你建立的連線，最下面按「允許連線」', 'ys-mcp' ), __( '授權頁示意：橘框是這一步要選、要按的地方（網站名稱、帳號與連線名稱依你的網站而定）。', 'ys-mcp' ) ); ?>
				</li>
			</ol>
			<div class="ys-admin-note">
				<ul class="ys-mcp-notes">
					<li><?php echo YSAdminUi::html( __( '方案：完整的 MCP（含寫入）主要開放給 Business、Enterprise、Edu，而且只有網頁版、由工作區管理員或擁有者建立；Plus、Pro 可能只能用唯讀。以 OpenAI 最新說明為準：<a href="https://help.openai.com/articles/12584461" target="_blank" rel="noopener noreferrer">https://help.openai.com/articles/12584461</a>。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
					<li><?php echo YSAdminUi::html( sprintf( $ys_mcp_own ? /* translators: 1: 核准頁網址 2: 核准頁名稱 */ __( 'ChatGPT 自己可能會在執行寫入動作前再問你一次；那是 ChatGPT 端的確認。這個網站設成「要核准」的工具，照樣要到「<a href="%1$s">%2$s</a>」核准後才會執行。', 'ys-mcp' ) : /* translators: 1: 核准頁網址 2: 核准頁名稱 */ __( 'ChatGPT 自己可能會在執行寫入動作前再問你一次；那是 ChatGPT 端的確認。這個網站設成「要核准」的工具，照樣要由網站管理員核准後才會執行（核准單列在「<a href="%1$s">%2$s</a>」）。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['approvals_url'] ), esc_html( (string) ( $ys_mcp_g['approvals_label'] ?? __( '我的核准單', 'ys-mcp' ) ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				</ul>
			</div>
			<h5 class="ysca-field__label"><?php esc_html_e( '怎麼確認連上了', 'ys-mcp' ); ?></h5>
			<ul class="ys-mcp-notes">
				<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '到「<a href="%s">我的連線</a>」看這個連線的「最後使用」時間有沒有更新、「OAuth 連線」有沒有變成 1。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				<li><?php esc_html_e( '在 ChatGPT 問「列出你可以用的工具」，列出來的應該跟你勾的一樣。', 'ys-mcp' ); ?></li>
			</ul>
		</div>
	</section>

	<section class="ys-mcp-guide__panel" role="tabpanel" id="<?php echo esc_attr( $ys_mcp_gid . '-panel-claude' ); ?>" aria-labelledby="<?php echo esc_attr( $ys_mcp_gid . '-tab-claude' ); ?>" data-ys-mcp-guide-panel="claude" tabindex="0" hidden>
		<div class="ys-admin-stack" data-ys-mcp-guide-auth="oauth">
			<h4 class="ysca-card__title"><?php esc_html_e( 'claude.ai 與 Claude Desktop（OAuth，不用金鑰）', 'ys-mcp' ); ?></h4>
			<?php $ys_mcp_warn( 'claude', 'Claude' ); ?>
			<p data-ys-mcp-guide-prep><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '開始前：先到「<a href="%s">我的連線</a>」按「建立連線」，選「Claude（claude.ai、Claude Desktop）」、勾好可以用的工具（不會產生金鑰）。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			<ol class="ys-mcp-notes ys-mcp-notes--steps ys-mcp-guide__steps">
				<li><?php esc_html_e( '在 claude.ai 或 Claude Desktop 打開「自訂」（Customize）→「連接器」（Connectors）→「新增」→「新增自訂連接器」（Add custom connector）。Team、Enterprise 方案由組織擁有者在組織設定的「連接器」新增。', 'ys-mcp' ); ?></li>
				<li>
					<?php esc_html_e( '名稱自己取；「遠端 MCP 伺服器 URL」貼上：', 'ys-mcp' ); ?>

					<?php $ys_mcp_copy( $ys_mcp_gid . '-ep-claude', $ys_mcp_ep, __( '複製 MCP 伺服器網址', 'ys-mcp' ) ); ?>
				</li>
				<li><?php esc_html_e( '「進階設定」的 OAuth Client ID、Client Secret 留空，Claude 會自動登記。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '按「新增」，再按「連線」（Connect）：會開到這個網站的授權頁，登入後「要連到哪個代理」選你的連線、按「允許連線」，回到 Claude 就完成。', 'ys-mcp' ); ?></li>
			</ol>
			<div class="ys-admin-note">
				<ul class="ys-mcp-notes">
					<li><?php esc_html_e( 'Claude Desktop 用同一個帳號的連接器設定，不用改 claude_desktop_config.json（那個檔只管本機程式）。', 'ys-mcp' ); ?></li>
					<li><?php echo YSAdminUi::html( __( '方案：免費版可以加 1 個自訂連接器，Pro、Max、Team、Enterprise 都可以加；選單名稱以 Claude 當下的畫面為準，詳見 <a href="https://support.claude.com/en/articles/11175166" target="_blank" rel="noopener noreferrer">Claude 的說明</a>。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
					<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '確認連上了：到「<a href="%s">我的連線</a>」看這個連線的「最後使用」時間有沒有更新。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				</ul>
			</div>
		</div>
		<div class="ys-admin-stack" data-ys-mcp-guide-auth="key">
			<h4 class="ysca-card__title"><?php esc_html_e( 'Claude Code（用金鑰）', 'ys-mcp' ); ?></h4>
			<p data-ys-mcp-guide-prep><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '開始前：先到「<a href="%s">我的連線</a>」按「建立連線」，選「Claude Code」、勾好可以用的工具，複製只顯示一次的金鑰。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			<ol class="ys-mcp-notes ys-mcp-notes--steps ys-mcp-guide__steps">
				<li>
					<?php echo YSAdminUi::html( sprintf( /* translators: %s: 金鑰的預留字 */ __( '在電腦的終端機貼上這行指令<span data-ys-mcp-guide-prep>（建立連線時畫面上的指令已經帶好金鑰；這裡的 <code>%s</code> 要換成你的金鑰）</span>：', 'ys-mcp' ), esc_html( YSAdminMenu::key_placeholder() ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?>
					<?php $ys_mcp_copy( $ys_mcp_gid . '-snip-claude-code', (string) $ys_mcp_snips['claude-code'], __( '複製 Claude Code 指令', 'ys-mcp' ), 'pre', 'claude-code' ); ?>
				</li>
				<li><?php echo YSAdminUi::html( __( '在 Claude Code 輸入 <code>/mcp</code>，看到這個伺服器顯示已連線就完成。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
			</ol>
			<details class="ys-mcp-fold">
				<summary><?php esc_html_e( '不想用金鑰？改用 OAuth', 'ys-mcp' ); ?></summary>
				<div class="ys-mcp-guide__more">
					<p><?php echo YSAdminUi::html( __( '用這行指令加入（不帶金鑰），加好後在 Claude Code 輸入 <code>/mcp</code>、選這個伺服器登入；會開到這個網站的授權頁，選連線、按「允許連線」。指令裡帶了金鑰標頭時不會走 OAuth。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
					<?php $ys_mcp_copy( $ys_mcp_gid . '-snip-claude-oauth', (string) $ys_mcp_g['oauth_command'], __( '複製 Claude Code OAuth 指令', 'ys-mcp' ), 'pre' ); ?>
				</div>
			</details>
			<div class="ys-admin-note">
				<ul class="ys-mcp-notes">
					<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '金鑰等同你的帳號權限，請當密碼保管；外洩時到「<a href="%s">我的連線</a>」撤銷或重新產生。改了帳號密碼，金鑰會作廢、要重新產生。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				</ul>
			</div>
		</div>
	</section>

	<section class="ys-mcp-guide__panel" role="tabpanel" id="<?php echo esc_attr( $ys_mcp_gid . '-panel-codex' ); ?>" aria-labelledby="<?php echo esc_attr( $ys_mcp_gid . '-tab-codex' ); ?>" data-ys-mcp-guide-panel="codex" tabindex="0" hidden>
		<div class="ys-admin-stack" data-ys-mcp-guide-auth="oauth">
			<h4 class="ysca-card__title"><?php esc_html_e( 'Codex 桌面版 App 與 Codex CLI（OAuth，不用金鑰）', 'ys-mcp' ); ?></h4>
			<?php $ys_mcp_warn( 'codex', 'Codex' ); ?>
			<p data-ys-mcp-guide-prep><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '開始前：先到「<a href="%s">我的連線</a>」按「建立連線」，選「Codex（桌面版 App、Codex CLI）」、勾好可以用的工具（不會產生金鑰）。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			<p><?php echo YSAdminUi::html( __( 'Codex 桌面版 App 與 Codex CLI 共用同一個設定檔 <code>config.toml</code>：Windows 在 <code>%USERPROFILE%\.codex\config.toml</code>，macOS／Linux 在 <code>~/.codex/config.toml</code>。在其中一邊加好，另一邊也讀得到。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			<ol class="ys-mcp-notes ys-mcp-notes--steps ys-mcp-guide__steps">
				<li>
					<?php esc_html_e( '加上這個網站。有裝 Codex CLI 的話，在終端機執行：', 'ys-mcp' ); ?>

					<?php $ys_mcp_copy( $ys_mcp_gid . '-cx-add', (string) ( $ys_mcp_cx['add'] ?? '' ), __( '複製 Codex 加入伺服器的指令', 'ys-mcp' ), 'pre' ); ?>
					<span class="ysca-field__hint"><?php echo YSAdminUi::html( __( '只用桌面版 App、沒有 CLI：用文字編輯器打開上面的 <code>config.toml</code>（沒有這個檔就新建），貼上這段後存檔。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></span>
					<?php $ys_mcp_copy( $ys_mcp_gid . '-cx-toml', (string) ( $ys_mcp_cx['toml'] ?? '' ), __( '複製 Codex config.toml 設定', 'ys-mcp' ), 'pre' ); ?>
				</li>
				<li>
					<?php esc_html_e( '登入授權：在終端機執行這行，Codex 會開瀏覽器到這個網站的授權頁。上一步執行完 Codex 已經自己開了授權頁的話，直接照那一頁做，不用再執行。', 'ys-mcp' ); ?>

					<?php $ys_mcp_copy( $ys_mcp_gid . '-cx-login', (string) ( $ys_mcp_cx['login'] ?? '' ), __( '複製 Codex 登入指令', 'ys-mcp' ), 'pre' ); ?>
				</li>
				<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '在授權頁登入這個網站，「要連到哪個代理」選你在「<a href="%s">我的連線</a>」建立的連線，按「允許連線」。授權結果會直接交回你電腦上的 Codex，終端機顯示 <code>Successfully logged in</code> 就完成。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				<li><?php echo YSAdminUi::html( __( '桌面版 App 要重新開啟才會讀到新的設定；在 CLI 登入過的話，App 也會用這份登入。只用 App 的話，重開後在 App 裡依畫面登入這個伺服器（App 的操作畫面見 <a href="https://learn.chatgpt.com/docs/extend/mcp" target="_blank" rel="noopener noreferrer">OpenAI 的 MCP 說明</a>）。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
			</ol>
			<div class="ys-admin-note">
				<ul class="ys-mcp-notes">
					<li><?php echo YSAdminUi::html( __( '登入時 Codex 會自動登記一個名為「Codex」的客戶端，授權頁也會顯示這個名稱；授權後回到的是你電腦上的 <code>http://127.0.0.1</code>（Codex 自己在本機接收）。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
					<li><?php esc_html_e( '新版的桌面版 App 在 Windows 開始功能表可能顯示為「ChatGPT」；OpenAI 的說明也寫明桌面版 App、Codex CLI 與 IDE 擴充功能共用這份設定。', 'ys-mcp' ); ?></li>
				</ul>
			</div>
			<h5 class="ysca-field__label"><?php esc_html_e( '怎麼確認連上了', 'ys-mcp' ); ?></h5>
			<ul class="ys-mcp-notes">
				<li><?php echo YSAdminUi::html( __( '在終端機執行 <code>codex mcp list</code>，這個伺服器的 Auth 欄顯示 <code>OAuth</code>。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '到「<a href="%s">我的連線</a>」看這個連線的「OAuth 連線」有沒有變成 1；讓 Codex 用過工具後，「最後使用」時間會更新。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
			</ul>
		</div>
		<div class="ys-admin-stack" data-ys-mcp-guide-auth="key">
			<h4 class="ysca-card__title"><?php esc_html_e( 'Codex 也可以用金鑰', 'ys-mcp' ); ?></h4>
			<p data-ys-mcp-guide-prep><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '要用金鑰時，到「<a href="%s">我的連線</a>」對這個連線按「產生金鑰」，複製只顯示一次的金鑰。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			<ol class="ys-mcp-notes ys-mcp-notes--steps ys-mcp-guide__steps">
				<li>
					<?php echo YSAdminUi::html( sprintf( /* translators: 1: 環境變數名稱 2: 金鑰的預留字 */ __( '把金鑰存成環境變數 <code>%1$s</code>，金鑰本身不寫進 <code>config.toml</code><span data-ys-mcp-guide-prep>（範例裡的 <code>%2$s</code> 要換成你的金鑰；按「產生金鑰」時畫面上的已經帶好）</span>。', 'ys-mcp' ), esc_html( (string) ( $ys_mcp_cx['env'] ?? '' ) ), esc_html( YSAdminMenu::key_placeholder() ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?>
					<?php // 小標是中央樣式的 inline-flex，各系統一組包成區塊，才不會接在上面那句後面。 ?>
					<div>
						<p class="ysca-field__label"><?php esc_html_e( 'Windows（PowerShell 或命令提示字元）', 'ys-mcp' ); ?></p>
						<?php $ys_mcp_copy( $ys_mcp_gid . '-snip-codex-setx', (string) ( $ys_mcp_snips['codex-setx'] ?? '' ), __( '複製 Windows 環境變數指令', 'ys-mcp' ), 'pre', 'codex-setx' ); ?>
						<span class="ysca-field__hint"><?php esc_html_e( '這行把金鑰寫進你的使用者環境變數；也可以在 Windows 搜尋「環境變數」，手動新增同名的使用者環境變數。', 'ys-mcp' ); ?></span>
					</div>
					<div>
						<p class="ysca-field__label"><?php echo YSAdminUi::html( __( 'macOS／Linux（加進 <code>~/.zshrc</code> 或 <code>~/.bashrc</code>）', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
						<?php $ys_mcp_copy( $ys_mcp_gid . '-snip-codex-export', (string) ( $ys_mcp_snips['codex-export'] ?? '' ), __( '複製 macOS／Linux 環境變數設定', 'ys-mcp' ), 'pre', 'codex-export' ); ?>
					</div>
				</li>
				<li>
					<?php echo YSAdminUi::html( __( '在 <code>config.toml</code> 加上這段（已經照上面的 OAuth 加過這個網站的話，在同一段補上 <code>bearer_token_env_var</code> 那一行就好）：', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?>
					<?php $ys_mcp_copy( $ys_mcp_gid . '-cx-key-toml', (string) ( $ys_mcp_cx['key_toml'] ?? '' ), __( '複製 Codex 金鑰用的 config.toml 設定', 'ys-mcp' ), 'pre' ); ?>
					<span class="ysca-field__hint"><?php esc_html_e( '或用 Codex CLI：', 'ys-mcp' ); ?></span>
					<?php $ys_mcp_copy( $ys_mcp_gid . '-cx-key-cli', (string) ( $ys_mcp_cx['key_cli'] ?? '' ), __( '複製 Codex 金鑰用的加入指令', 'ys-mcp' ), 'pre' ); ?>
				</li>
				<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 環境變數名稱 */ __( '設好環境變數後，要把 Codex 桌面版 App 完全關掉再重開、終端機也要開新的，才讀得到這個環境變數。<code>codex mcp list</code> 的 Bearer Token Env Var 欄會顯示 <code>%s</code>、Auth 欄顯示 <code>Bearer token</code>。Codex 讀不到這個環境變數時，這個伺服器會列不出任何工具；App 一直讀不到的話，改用上面的 OAuth。', 'ys-mcp' ), esc_html( (string) ( $ys_mcp_cx['env'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
			</ol>
			<div class="ys-admin-note">
				<ul class="ys-mcp-notes">
					<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '金鑰等同你的帳號權限，請當密碼保管；外洩時到「<a href="%s">我的連線</a>」撤銷或重新產生。改了帳號密碼，金鑰會作廢、要重新產生。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				</ul>
			</div>
		</div>
	</section>

	<section class="ys-mcp-guide__panel" role="tabpanel" id="<?php echo esc_attr( $ys_mcp_gid . '-panel-cursor' ); ?>" aria-labelledby="<?php echo esc_attr( $ys_mcp_gid . '-tab-cursor' ); ?>" data-ys-mcp-guide-panel="cursor" tabindex="0" hidden>
		<div class="ys-admin-stack" data-ys-mcp-guide-auth="key">
			<h4 class="ysca-card__title"><?php esc_html_e( 'Cursor（用金鑰）', 'ys-mcp' ); ?></h4>
			<p data-ys-mcp-guide-prep><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '開始前：先到「<a href="%s">我的連線</a>」按「建立連線」，選「Cursor」、勾好可以用的工具，複製只顯示一次的金鑰。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			<ol class="ys-mcp-notes ys-mcp-notes--steps ys-mcp-guide__steps">
				<li><?php echo YSAdminUi::html( __( '打開 Cursor 的設定 →「MCP」，按新增；或直接編輯 <code>~/.cursor/mcp.json</code>（所有專案都能用）或專案裡的 <code>.cursor/mcp.json</code>。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				<li>
					<?php echo YSAdminUi::html( sprintf( /* translators: %s: 金鑰的預留字 */ __( '貼上這段<span data-ys-mcp-guide-prep>（建立連線時畫面上的這段已經帶好金鑰；這裡的 <code>%s</code> 要換成你的金鑰）</span>。檔案裡已經有其他伺服器時，只把裡面那一項加進原本的 <code>mcpServers</code>：', 'ys-mcp' ), esc_html( YSAdminMenu::key_placeholder() ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?>
					<?php $ys_mcp_copy( $ys_mcp_gid . '-snip-cursor', (string) $ys_mcp_snips['cursor'], __( '複製 Cursor 設定', 'ys-mcp' ), 'pre', 'cursor' ); ?>
				</li>
				<li><?php esc_html_e( '存檔後回到 Cursor 的 MCP 設定，看到這個伺服器亮綠燈、列出工具就完成。', 'ys-mcp' ); ?></li>
			</ol>
			<div class="ys-admin-note">
				<ul class="ys-mcp-notes">
					<li><?php esc_html_e( 'Cursor 有時會跳出瀏覽器要你登入這個網站（OAuth）：照畫面登入、「要連到哪個代理」選這個連線、按「允許連線」也可以，這時金鑰用不到。', 'ys-mcp' ); ?></li>
					<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '金鑰等同你的帳號權限，請當密碼保管；外洩時到「<a href="%s">我的連線</a>」撤銷或重新產生。改了帳號密碼，金鑰會作廢、要重新產生。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				</ul>
			</div>
		</div>
	</section>

	<section class="ys-mcp-guide__panel" role="tabpanel" id="<?php echo esc_attr( $ys_mcp_gid . '-panel-other' ); ?>" aria-labelledby="<?php echo esc_attr( $ys_mcp_gid . '-tab-other' ); ?>" data-ys-mcp-guide-panel="other" tabindex="0" hidden>
		<div class="ys-admin-stack" data-ys-mcp-guide-auth="key">
			<h4 class="ysca-card__title"><?php esc_html_e( '其他 MCP 用戶端（用金鑰）', 'ys-mcp' ); ?></h4>
			<p data-ys-mcp-guide-prep><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '開始前：先到「<a href="%s">我的連線</a>」按「建立連線」，選「其他 MCP 用戶端」、勾好可以用的工具，複製只顯示一次的金鑰。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			<p class="ysca-field__label"><?php esc_html_e( '通用設定（大多數支援 HTTP 的 MCP 用戶端）', 'ys-mcp' ); ?></p>
			<?php $ys_mcp_copy( $ys_mcp_gid . '-snip-generic', (string) $ys_mcp_snips['generic'], __( '複製 通用設定', 'ys-mcp' ), 'pre', 'generic' ); ?>
			<p class="ysca-field__label"><?php echo YSAdminUi::html( __( 'VS Code（Copilot 的 <code>~/.copilot/mcp-config.json</code>）', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			<?php $ys_mcp_copy( $ys_mcp_gid . '-snip-vscode', (string) $ys_mcp_snips['vscode'], __( '複製 VS Code 設定', 'ys-mcp' ), 'pre', 'vscode' ); ?>
			<p class="ysca-field__hint"><?php echo YSAdminUi::html( sprintf( /* translators: %s: 金鑰的預留字 */ __( 'VS Code 的新格式用 <code>mcpServers</code>（<a href="https://code.visualstudio.com/docs/agents/reference/mcp-configuration" target="_blank" rel="noopener noreferrer">VS Code 官方說明</a>）；檔案裡已經有其他伺服器時，只把裡面那一項加進原本的 <code>mcpServers</code>。金鑰不要放進會分享給別人的專案檔（工作區根目錄的 <code>.mcp.json</code>）。<span data-ys-mcp-guide-prep>範例裡的 <code>%s</code> 要換成你的金鑰（建立連線時畫面上的已經帶好）。</span>', 'ys-mcp' ), esc_html( YSAdminMenu::key_placeholder() ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			<div class="ys-admin-note">
				<ul class="ys-mcp-notes">
					<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 端點網址 */ __( '只能填網址與標頭的用戶端：網址填 <code>%s</code>，標頭填 <code>Authorization: Bearer 你的金鑰</code>。', 'ys-mcp' ), esc_html( $ys_mcp_ep ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
					<li><?php esc_html_e( '只支援 OAuth 的用戶端：網址一樣填上面這個，驗證方式選 OAuth；會開到這個網站的授權頁，登入後選連線、按「允許連線」（建立連線時金鑰可以不存）。', 'ys-mcp' ); ?></li>
					<li><?php echo YSAdminUi::html( sprintf( /* translators: %s: 我的連線網址 */ __( '金鑰等同你的帳號權限，請當密碼保管；外洩時到「<a href="%s">我的連線</a>」撤銷或重新產生。改了帳號密碼，金鑰會作廢、要重新產生。', 'ys-mcp' ), esc_url( (string) $ys_mcp_g['connections_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				</ul>
			</div>
		</div>
	</section>
</div>
