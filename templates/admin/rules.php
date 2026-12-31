<?php
/**
 * 系統設定：核准規則（每個角色：自己核准、只有管理員能核准，或 1.4.0 起的不用核准（直接執行））
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp roles、rules、policy。
 */

use YangSheep\MCP\Policy\YSApprovalRules;

defined( 'ABSPATH' ) || exit;

$ys_mcp_policy = $ys_mcp['policy'];
?>
<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '核准規則', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( 'AI 用到「要核准」的工具時會先建核准單。這裡決定各角色的核准單由誰核准。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<form data-ys-mcp-form="ys_mcp_rules_save">
			<div class="ys-mcp-rows">
				<?php foreach ( $ys_mcp['roles'] as $ys_mcp_role => $ys_mcp_label ) : ?>
					<?php $ys_mcp_rule = YSApprovalRules::rule_for_role( (string) $ys_mcp_role ); ?>
					<div class="ysca-field">
						<label class="ysca-field__label" for="<?php echo esc_attr( 'ys-mcp-rule-' . $ys_mcp_role ); ?>"><?php echo esc_html( (string) $ys_mcp_label ); ?></label>
						<select class="ysca-select" id="<?php echo esc_attr( 'ys-mcp-rule-' . $ys_mcp_role ); ?>" name="rules[<?php echo esc_attr( (string) $ys_mcp_role ); ?>]" data-ys-mcp-rule-select>
							<?php foreach ( YSApprovalRules::labels() as $ys_mcp_value => $ys_mcp_text ) : ?>
								<option value="<?php echo esc_attr( (string) $ys_mcp_value ); ?>" <?php selected( $ys_mcp_rule, $ys_mcp_value ); ?>><?php echo esc_html( (string) $ys_mcp_text ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="ysca-field__hint"><?php echo esc_html( isset( $ys_mcp_policy['roles'][ $ys_mcp_role ] ) ? __( '存取政策：已允許', 'ys-mcp' ) : __( '存取政策：不在政策，加入後才生效', 'ys-mcp' ) ); ?></p>
						<?php // 選「不用核准」時才顯示（ys-mcp-admin.js 依選單切換）。 ?>
						<p class="ysca-field__hint" data-ys-mcp-rule-none-hint<?php echo YSApprovalRules::NONE === $ys_mcp_rule ? '' : ' hidden'; ?>><?php esc_html_e( '帳號有多個角色時取最寬：這個角色的帳號其他角色的權限也一併不用核准。', 'ys-mcp' ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>
			<div class="ys-admin-note">
				<ul class="ys-mcp-notes">
					<li><?php esc_html_e( '「自己核准」：本人在「連線 AI 助理 → 我的核准單」就能核准。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '「只有管理員能核准」：本人只能拒絕，核准要由網站管理員在「MCP 主控台 → 核准單」處理，而且這些人的破壞性工具不能改成自動。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '「不用核准（直接執行）」：這個角色的 AI 呼叫直接執行、不開核准單（授權設「要核准」的與破壞性工具也一樣），每一筆照樣記在稽核紀錄，標「依核准規則不用核准」。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '一個人有多個角色時取最寬的：不用核准 ＞ 自己核准 ＞ 只有管理員能核准。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '預設：管理員自己核准，其他角色只有管理員能核准。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '不在存取政策裡的角色設了也不會生效，等加入政策後才套用。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '「永遠要核准」的工具（例如改網站設定、AI 翻譯整篇文章），以及依這次輸入算破壞性的呼叫（例如 Elementor 刪元素、改頁首），不管規則如何都要網站管理員核准，「不用核准」也一樣：這些可能動到金額或清掉資料，做了還原不了。工具判斷這一次要不要核准時出錯，也照這樣處理。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '設成「不用核准」時：寫入原始 HTML 的呼叫照樣開核准單，本人可以在「我的核准單」核准；要先備份資料庫的破壞性操作由系統代為核准，備份完成才執行。', 'ys-mcp' ); ?></li>
				</ul>
			</div>
			<div class="ys-admin-savebar">
				<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '儲存核准規則', 'ys-mcp' ); ?></button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
	</div>
</section>
