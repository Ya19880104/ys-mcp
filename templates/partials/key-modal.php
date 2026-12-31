<?php
/**
 * 共用：金鑰視窗（重新產生金鑰、產生金鑰；系統設定的建立代理、快速建立、專用帳號精靈）
 *
 * 中央彈窗元件（.ysca-modal-backdrop > .ysca-modal）。由 JS 在 AJAX 回應拿到金鑰後打開：填入訊息、金鑰、帶金鑰的設定範例，
 * 分頁只留用金鑰的用戶端（Claude 頁只露 Claude Code 段、Codex 頁只露「也可以用金鑰」段）。關窗會清掉金鑰（換回預留字）；
 * 還沒確認存好就關（Esc、右上 ×、下一步連結）會先在同一個視窗確認。有 next（新代理的設定頁）時顯示連結。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp guide（YSAdminMenu::guide_data()）、next_label（選填）。
 */

use YangSheep\MCP\Admin\YSAdminMenu;

defined( 'ABSPATH' ) || exit;
?>
<div class="ysca-modal-backdrop ys-mcp-modal" data-ys-mcp-modal="key" hidden>
	<div class="ysca-modal ysca-modal--lg" role="dialog" aria-modal="true" aria-labelledby="ys-mcp-km-title">
		<div class="ysca-modal__head">
			<h2 class="ysca-modal__title" id="ys-mcp-km-title" data-ys-mcp-modal-title><?php esc_html_e( '連線資訊', 'ys-mcp' ); ?></h2>
			<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" data-ys-mcp-modal-close aria-label="<?php esc_attr_e( '關閉視窗', 'ys-mcp' ); ?>"><span aria-hidden="true">×</span></button>
		</div>
		<div class="ysca-modal__body">
			<?php
			YSAdminMenu::include_template(
				'partials/connection-info.php',
				[
					'guide'      => $ys_mcp['guide'],
					'id'         => 'ys-mcp-km',
					'next_label' => $ys_mcp['next_label'] ?? '',
				]
			);
			?>
		</div>
	</div>
</div>
