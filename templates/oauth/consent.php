<?php
/**
 * OAuth 同意頁（admin-post.php?action=ys_mcp_authorize 的 GET）
 *
 * 用 YS 後台中央樣式（ys-admin-ui）＋本外掛的 ys-mcp-consent.css（只放置中版面）。
 * 所有輸出一律 escape；客戶端名稱是客戶端自己報的，所以授權後回到的主機一定要顯示。
 * 回呼主機不是內建信任的（claude.ai、ChatGPT、本機）時顯示紅色警告，並要求勾選「我確認信任這個網站」才能送出。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp
 */

defined( 'ABSPATH' ) || exit;

$ys_mcp_p      = $ys_mcp['params'];
$ys_mcp_user   = $ys_mcp['user'];
$ys_mcp_agents = $ys_mcp['agents'];
$ys_mcp_first  = true;
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php echo esc_attr( (string) get_option( 'blog_charset' ) ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="referrer" content="no-referrer">
<title><?php echo esc_html( '授權 AI 客戶端連線 — ' . $ys_mcp['site_name'] ); ?></title>
<?php wp_print_styles( [ 'ys-mcp-consent' ] ); ?>
</head>
<body class="ys-admin-screen ys-mcp-consent-screen">
<main class="ys-mcp-consent">
	<section class="ysca-card">
		<div class="ysca-card__head"><div>
			<p class="ysca-card__kicker"><?php echo esc_html( $ys_mcp['site_name'] ); ?> · YS MCP</p>
			<h1 class="ysca-card__title">授權 AI 客戶端連線</h1>
			<p class="ysca-card__sub"><strong><?php echo esc_html( $ys_mcp['client_name'] ); ?></strong> 要用你的帳號連到這個網站的 MCP 伺服器。</p>
		</div></div>
		<div class="ysca-card__body">
			<dl class="ys-mcp-consent__facts">
				<dt>客戶端</dt>
				<dd><?php echo esc_html( $ys_mcp['client_name'] ); ?> <code><?php echo esc_html( (string) $ys_mcp['client']['client_id'] ); ?></code></dd>
				<dt>授權後回到</dt>
				<dd><strong><?php echo esc_html( $ys_mcp['host'] ); ?></strong><br><code class="ys-mcp-consent__uri"><?php echo esc_html( $ys_mcp_p['redirect_uri'] ); ?></code></dd>
				<dt>要求的權限範圍</dt>
				<dd><code><?php echo esc_html( $ys_mcp['scope'] ); ?></code><?php echo $ys_mcp['issued_scope'] !== $ys_mcp['scope'] ? '（只會發 <code>' . esc_html( $ys_mcp['issued_scope'] ) . '</code>）' : ''; ?>
					<?php if ( false !== strpos( ' ' . $ys_mcp['issued_scope'] . ' ', ' ' . YangSheep\MCP\OAuth\YSOAuthUrls::OFFLINE_SCOPE . ' ' ) ) : ?>
						<br><small><code><?php echo esc_html( YangSheep\MCP\OAuth\YSOAuthUrls::OFFLINE_SCOPE ); ?></code>＝權杖過期後客戶端可以自己換新的，保持連線；不再使用時到「我的連線」撤銷。能用哪些工具還是看你選的連線與帳號權限。</small>
					<?php endif; ?>
				</dd>
				<dt>你的帳號</dt>
				<dd><?php echo esc_html( $ys_mcp_user->display_name . '（' . $ys_mcp_user->user_login . '）' ); ?></dd>
			</dl>

			<?php if ( '' !== $ys_mcp['error'] ) : ?>
				<div class="ys-admin-note ys-admin-note--error" role="alert"><p><?php echo esc_html( $ys_mcp['error'] ); ?></p></div>
			<?php endif; ?>

			<?php if ( $ys_mcp['loopback'] ) : ?>
				<div class="ys-admin-note ys-admin-note--info"><p>授權後會回到你這台電腦上的程式（例如 Claude Code、Codex）。如果你沒有正在連線，請按拒絕。</p></div>
			<?php endif; ?>

			<?php if ( ! $ys_mcp['trusted'] ) : ?>
				<div class="ys-admin-note ys-admin-note--error ys-mcp-consent__untrusted">
					<p><strong>注意：授權後會把連線交給「<?php echo esc_html( $ys_mcp['host'] ); ?>」。</strong>這不是 Claude（claude.ai）、ChatGPT（chatgpt.com）或你自己電腦上的程式。任何人都能自己註冊客戶端、取任何名稱；如果你不認識這個網站、或不是你自己剛在 AI 客戶端按了連線，請按拒絕。</p>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( $ys_mcp['form_action'] ); ?>" class="ys-admin-stack">
				<input type="hidden" name="action" value="<?php echo esc_attr( $ys_mcp['action'] ); ?>">
				<?php foreach ( $ys_mcp_p as $ys_mcp_key => $ys_mcp_value ) : ?>
					<input type="hidden" name="<?php echo esc_attr( (string) $ys_mcp_key ); ?>" value="<?php echo esc_attr( (string) $ys_mcp_value ); ?>">
				<?php endforeach; ?>
				<?php wp_nonce_field( $ys_mcp['nonce_action'], $ys_mcp['nonce_field'], false ); ?>

				<?php if ( [] === $ys_mcp_agents && empty( $ys_mcp['policy_ok'] ) ) : ?>
					<div class="ys-admin-note ys-admin-note--warning">
						<p><strong>你的帳號目前不能使用 MCP。</strong>這個網站的 MCP 存取政策沒有允許你的帳號或角色。請網站管理員到後台「YS 工具箱 → MCP 系統設定 → 存取政策」允許你，再回到 AI 客戶端重新連線。</p>
					</div>
					<div class="ys-admin-actions">
						<button type="submit" name="decision" value="deny" class="ysca-btn">取消並回到客戶端</button>
					</div>
				<?php elseif ( [] === $ys_mcp_agents ) : ?>
					<div class="ys-admin-note ys-admin-note--warning">
						<p><strong>你的帳號沒有可以連線的代理。</strong>AI 必須透過「代理」操作網站：代理決定它能用哪些工具。請到後台「<a href="<?php echo esc_url( (string) ( $ys_mcp['connect_url'] ?? '' ) ); ?>">連線 AI 助理 → 我的連線</a>」建立一個代理、勾選工具，再回到 AI 客戶端重新連線。</p>
					</div>
					<div class="ys-admin-actions">
						<button type="submit" name="decision" value="deny" class="ysca-btn">取消並回到客戶端</button>
					</div>
				<?php else : ?>
					<fieldset class="ys-mcp-consent__agents">
						<legend class="ysca-field__label ysca-field__label--required">要連到哪個代理</legend>
						<?php foreach ( $ys_mcp_agents as $ys_mcp_agent_id => $ys_mcp_agent ) : ?>
							<label class="ys-mcp-consent__agent">
								<input type="radio" name="agent_id" value="<?php echo esc_attr( (string) (int) $ys_mcp_agent_id ); ?>" required<?php echo $ys_mcp_first ? ' checked' : ''; ?>>
								<span>
									<strong><?php echo esc_html( (string) $ys_mcp_agent['name'] ); ?></strong>
									<span class="ysca-badge ysca-badge--neutral"><?php echo esc_html( (string) (int) ( $ys_mcp['grant_counts'][ $ys_mcp_agent_id ] ?? 0 ) ); ?> 個可用工具</span>
									<?php if ( '' !== trim( (string) $ys_mcp_agent['ip_allowlist'] ) ) : ?>
										<span class="ysca-badge ysca-badge--warning">限制來源 IP</span>
									<?php endif; ?>
									<?php if ( '' !== trim( (string) $ys_mcp_agent['description'] ) ) : ?>
										<small><?php echo esc_html( (string) $ys_mcp_agent['description'] ); ?></small>
									<?php endif; ?>
								</span>
							</label>
							<?php $ys_mcp_first = false; ?>
						<?php endforeach; ?>
					</fieldset>
					<div class="ys-admin-note">
						<p>AI 只能用這個代理被授權的工具，不會超過網站給你的權限上限與你帳號本身的權限；破壞性操作仍要核准。你可以隨時在後台「連線 AI 助理 → 我的連線」撤銷這個連線，網站管理員也可以在「MCP 系統設定 → 全站連線」撤銷。</p>
					</div>
					<?php if ( ! $ys_mcp['trusted'] ) : ?>
						<label class="ys-mcp-consent__trust">
							<input type="checkbox" name="trust_site" value="1" required>
							<span>我確認信任這個網站（<?php echo esc_html( $ys_mcp['host'] ); ?>）</span>
						</label>
					<?php endif; ?>
					<div class="ys-admin-actions">
						<button type="submit" name="decision" value="approve" class="ysca-btn ysca-btn--primary">允許連線</button>
						<button type="submit" name="decision" value="deny" class="ysca-btn" formnovalidate>拒絕</button>
					</div>
				<?php endif; ?>
			</form>
		</div>
	</section>
</main>
</body>
</html>
