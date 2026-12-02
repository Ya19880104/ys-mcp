<?php
/**
 * 系統設定：核准規則（每個角色：自己核准，或只有管理員能核准）
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp roles、rules、policy。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Policy\YSApprovalRules;

defined( 'ABSPATH' ) || exit;

$ys_mcp_policy = $ys_mcp['policy'];
?>
<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title">核准規則</h3><p class="ysca-card__sub">AI 用到「要核准」的工具時會先建核准單。這裡決定各角色的核准單由誰核准：「自己核准」＝本人在「連線 AI 助理 → 我的核准單」就能核准；「只有管理員能核准」＝本人只能拒絕，核准要由管理員在「核准佇列」處理，而且這些人的破壞性工具不能改成自動。一個人有多個角色時，任一角色是「自己核准」就算自己核准。</p></div></div>
	<div class="ysca-card__body">
		<form data-ys-mcp-form="ys_mcp_rules_save">
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact">
					<thead>
						<tr>
							<th scope="col">角色</th>
							<th scope="col">存取政策</th>
							<th scope="col">核准單由誰核准</th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp['roles'] as $ys_mcp_role => $ys_mcp_label ) : ?>
						<?php $ys_mcp_rule = YSApprovalRules::rule_for_role( (string) $ys_mcp_role ); ?>
						<tr>
							<th scope="row"><label for="<?php echo esc_attr( 'ys-mcp-rule-' . $ys_mcp_role ); ?>"><?php echo esc_html( (string) $ys_mcp_label ); ?></label></th>
							<td><?php echo YSAdminMenu::policy_badge( isset( $ys_mcp_policy['roles'][ $ys_mcp_role ] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?></td>
							<td>
								<select class="ysca-select ysca-select--sm" id="<?php echo esc_attr( 'ys-mcp-rule-' . $ys_mcp_role ); ?>" name="rules[<?php echo esc_attr( (string) $ys_mcp_role ); ?>]">
									<?php foreach ( YSApprovalRules::LABELS as $ys_mcp_value => $ys_mcp_text ) : ?>
										<option value="<?php echo esc_attr( (string) $ys_mcp_value ); ?>" <?php selected( $ys_mcp_rule, $ys_mcp_value ); ?>><?php echo esc_html( (string) $ys_mcp_text ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<div class="ys-admin-note">
				<ul class="ys-mcp-notes">
					<li>預設：管理員自己核准，其他角色只有管理員能核准。</li>
					<li>不在存取政策裡的角色設了也不會生效，等加入政策後才套用。</li>
					<li>「永遠要核准」的工具（例如改網站設定、AI 翻譯整篇文章）不管規則如何都要核准。</li>
				</ul>
			</div>
			<div class="ys-admin-savebar">
				<button type="submit" class="ysca-btn ysca-btn--primary">儲存核准規則</button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
	</div>
</section>
