<?php
/**
 * 共用：連線資訊（建立連線完成、重新產生金鑰、系統設定建立代理後顯示）
 *
 * 結果訊息、只顯示一次的金鑰（只有金鑰用戶端）、MCP 伺服器網址，以及依用戶端分頁的教學（partials/client-guide.php）。
 * 金鑰與帶金鑰的設定範例只由 JS 從 AJAX 回應填進來；關掉視窗時 JS 清空並換回預留字，頁面原始碼不會有金鑰。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp guide（YSAdminMenu::guide_data()）、id（元素 id 前綴）。
 */

use YangSheep\MCP\Admin\YSAdminMenu;

defined( 'ABSPATH' ) || exit;

$ys_mcp_cid = (string) ( $ys_mcp['id'] ?? 'ys-mcp-info' );
?>
<div class="ys-admin-stack ys-mcp-conninfo" data-ys-mcp-conninfo>
	<div class="ys-admin-note ys-admin-note--success"><p data-ys-mcp-info-message></p></div>
	<div class="ys-admin-note ys-admin-note--warning" data-ys-mcp-keyblock hidden>
		<p><strong>金鑰只顯示這一次。</strong>請現在複製保存；關掉這個視窗後就看不到了，只能重新產生。</p>
		<div class="ys-mcp-copyrow">
			<code class="ys-mcp-code ys-mcp-code--key" id="<?php echo esc_attr( $ys_mcp_cid . '-key' ); ?>" data-ys-mcp-secret>—</code>
			<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--primary" data-ys-mcp-copy="#<?php echo esc_attr( $ys_mcp_cid . '-key' ); ?>" data-ys-mcp-copy-key aria-label="複製金鑰">複製金鑰</button>
		</div>
	</div>
	<div class="ys-admin-note ys-admin-note--info" data-ys-mcp-oauthblock hidden>
		<p><strong>這個連線不用金鑰。</strong>照下面的步驟在 AI 那邊加上這個網站，授權頁「要連到哪個代理」選「<span data-ys-mcp-info-name></span>」。之後要用金鑰（例如 Claude Code）時，可以在列表按「產生金鑰」。</p>
	</div>
	<div>
		<p class="ysca-field__label">MCP 伺服器網址</p>
		<div class="ys-mcp-copyrow">
			<code class="ys-mcp-code" id="<?php echo esc_attr( $ys_mcp_cid . '-endpoint' ); ?>"><?php echo esc_html( (string) $ys_mcp['guide']['endpoint'] ); ?></code>
			<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-copy="#<?php echo esc_attr( $ys_mcp_cid . '-endpoint' ); ?>" aria-label="複製 MCP 伺服器網址">複製</button>
		</div>
	</div>
	<?php
	YSAdminMenu::include_template(
		'partials/client-guide.php',
		[
			'guide' => $ys_mcp['guide'],
			'id'    => $ys_mcp_cid . '-guide',
		]
	);
	YSAdminMenu::include_template( 'partials/starter-prompt.php', [ 'id' => $ys_mcp_cid . '-starter' ] );
	?>
</div>
