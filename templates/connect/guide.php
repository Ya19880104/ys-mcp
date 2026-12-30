<?php
/**
 * 連線 AI 助理：連線說明（依 AI 用戶端分頁：ChatGPT、Claude、Codex、Cursor、其他）
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp guide（YSAdminMenu::guide_data()）、approval_rule（1.4.0）。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSApprovalRoute;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Policy\YSApprovalRules;

defined( 'ABSPATH' ) || exit;

YSAdminMenu::include_template( 'partials/starter-prompt.php', [ 'id' => 'ys-mcp-starter-guide' ] );
?>
<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">MCP 伺服器網址</h3><p class="ysca-card__sub">所有 AI 用戶端都連這個網址。</p></div></div>
	<div class="ysca-card__body">
		<div class="ys-mcp-copyrow">
			<code class="ys-mcp-code" id="ys-mcp-guide-endpoint"><?php echo esc_html( (string) $ys_mcp['guide']['endpoint'] ); ?></code>
			<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-copy="#ys-mcp-guide-endpoint" aria-label="複製 MCP 伺服器網址">複製</button>
		</div>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">怎麼連</h3><p class="ysca-card__sub">選你要用的 AI，照那一頁的步驟做。先到「<a href="<?php echo esc_url( YSConnectPage::url( 'connections' ) ); ?>">我的連線</a>」按「建立連線」：ChatGPT、claude.ai、Codex 不會產生金鑰（Codex 之後也可以按「產生金鑰」改用金鑰）；Claude Code、Cursor 等會給你一把只顯示一次的金鑰。</p></div></div>
	<div class="ysca-card__body">
		<?php
		YSAdminMenu::include_template(
			'partials/client-guide.php',
			[
				'guide' => $ys_mcp['guide'],
				'id'    => 'ys-mcp-guide',
			]
		);
		?>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">AI 能做什麼</h3></div></div>
	<div class="ysca-card__body">
		<ul class="ys-mcp-notes">
			<li>只能用你在連線勾選的工具，而且不會超過網站管理員給你的權限上限、也不會超過你帳號本身的權限。</li>
			<?php if ( YSApprovalRules::NONE === ( $ys_mcp['approval_rule'] ?? '' ) ) : ?>
				<li>依核准規則：<?php echo esc_html( YSApprovalRules::LABELS[ YSApprovalRules::NONE ] ); ?>。標「要核准」的工具也直接執行；「永遠要核准」的工具與依輸入算破壞性的呼叫照樣要網站管理員核准。</li>
			<?php else : ?>
				<li>標「要核准」的工具，AI 會先送核准單，<?php echo esc_html( YSApprovalRoute::lead( get_current_user_id() ) ); ?>看內容再決定；核准後 AI 重送才會執行。</li>
			<?php endif; ?>
			<li>AI 做過的每件事都記在「我的使用紀錄」。連上的 OAuth 用戶端列在連線頁的「OAuth 連線」，可以隨時撤銷；停用連線也會讓 OAuth 連線失效。</li>
		</ul>
	</div>
</section>
