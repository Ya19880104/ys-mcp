<?php
/**
 * 共用：開工提示詞（1.7.2）。連上 AI 之後貼給它的第一段話，附複製按鈕。
 *
 * 自成一塊，不靠頁面其他部分：放到哪一頁都可以，同一頁放兩次時給不同的 id。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp id（元素 id）。
 */

use YangSheep\MCP\Admin\YSStarterPrompt;

defined( 'ABSPATH' ) || exit;

$ys_mcp_prompt_id = (string) ( $ys_mcp['id'] ?? 'ys-mcp-starter-prompt' );
?>
<section class="ysca-card ys-mcp-starter">
	<div class="ysca-card__head">
		<div><h3 class="ysca-card__title"><?php esc_html_e( '連上 AI 後，先貼這段話', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '每次開新對話都建議先貼一次。AI 會先讀這個網站的 SKILLS（做法說明），再開始幫你做內容與網頁。', 'ys-mcp' ); ?></p></div>
		<button type="button" class="ysca-btn ysca-btn--primary" data-ys-mcp-copy="#<?php echo esc_attr( $ys_mcp_prompt_id ); ?>"><?php esc_html_e( '複製提示詞', 'ys-mcp' ); ?></button>
	</div>
	<div class="ysca-card__body">
		<div class="ys-mcp-starter__text" id="<?php echo esc_attr( $ys_mcp_prompt_id ); ?>"><?php echo esc_html( YSStarterPrompt::text() ); ?></div>
	</div>
</section>
