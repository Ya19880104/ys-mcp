<?php
/**
 * 共用：權限範圍選擇器（預設組合＋逐一勾選的工具）
 *
 * 送出 presets[] 與 tools[]。勾了預設組合時，組合包含的工具由 JS 標成已勾、不能取消（伺服器端以組合規則判斷，不靠畫面）。
 * 存取政策的「編輯上限」、快速建立的「指定權限 MCP」、專用帳號精靈第二步都用這個。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp picker：id（欄位 id 前綴）、presets（可選的組合）、scope（目前的範圍）、abilities（類別 => 工具）、legend（選填）。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

defined( 'ABSPATH' ) || exit;

$ys_mcp_p      = (array) $ys_mcp['picker'];
$ys_mcp_pid    = (string) $ys_mcp_p['id'];
$ys_mcp_scope  = YSToolScope::normalize_scope( $ys_mcp_p['scope'] ?? [] );
$ys_mcp_groups = (array) ( $ys_mcp_p['abilities'] ?? [] );
$ys_mcp_total  = 0;
$ys_mcp_hints  = YSToolScope::preset_hints();
foreach ( $ys_mcp_groups as $ys_mcp_list ) {
	$ys_mcp_total += count( (array) $ys_mcp_list );
}
?>
<div class="ys-mcp-picker-scope" data-ys-mcp-scope>
	<fieldset class="ys-admin-chipset">
		<legend class="ys-admin-chipset__legend"><?php echo esc_html( (string) ( $ys_mcp_p['legend'] ?? __( '預設組合', 'ys-mcp' ) ) ); ?> <span class="ys-admin-chipset__count"><?php esc_html_e( '可複選，取聯集', 'ys-mcp' ); ?></span></legend>
		<div class="ys-admin-chips">
			<?php foreach ( (array) $ys_mcp_p['presets'] as $ys_mcp_slug => $ys_mcp_label ) : ?>
				<label class="ys-admin-chip" title="<?php echo esc_attr( $ys_mcp_hints[ $ys_mcp_slug ] ?? '' ); ?>">
					<input type="checkbox" name="presets[]" value="<?php echo esc_attr( (string) $ys_mcp_slug ); ?>" data-ys-mcp-preset <?php checked( in_array( (string) $ys_mcp_slug, $ys_mcp_scope['presets'], true ) ); ?>>
					<span><strong><?php echo esc_html( (string) $ys_mcp_label ); ?></strong></span>
				</label>
			<?php endforeach; ?>
		</div>
		<ul class="ys-mcp-notes ysca-field__hint">
			<?php foreach ( (array) $ys_mcp_p['presets'] as $ys_mcp_slug => $ys_mcp_label ) : ?>
				<li><strong><?php echo esc_html( (string) $ys_mcp_label ); ?></strong><?php echo esc_html( YSI18n::colon() . ( $ys_mcp_hints[ $ys_mcp_slug ] ?? '' ) ); ?></li>
			<?php endforeach; ?>
		</ul>
	</fieldset>

	<fieldset class="ys-admin-chipset">
		<legend class="ys-admin-chipset__legend"><?php esc_html_e( '逐一勾選的工具', 'ys-mcp' ); ?> <span class="ys-admin-chipset__count"><?php echo YSAdminUi::html( sprintf( /* translators: 1: 工具總數 2: 已勾的數量 */ __( '共 %1$s 個，已勾 <span data-ys-mcp-tool-count>%2$s</span> 個', 'ys-mcp' ), esc_html( number_format_i18n( $ys_mcp_total ) ), count( $ys_mcp_scope['tools'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></span></legend>
		<p class="ysca-field__hint"><?php esc_html_e( '預設組合已經包含的工具會自動勾起來。另外要加的工具在這裡勾；「永遠要核准」的工具照樣要核准。', 'ys-mcp' ); ?></p>
		<label class="screen-reader-text" for="<?php echo esc_attr( $ys_mcp_pid . '-q' ); ?>"><?php esc_html_e( '搜尋工具', 'ys-mcp' ); ?></label>
		<input type="search" id="<?php echo esc_attr( $ys_mcp_pid . '-q' ); ?>" class="ysca-input ys-admin-chipset__q ys-mcp-search" placeholder="<?php esc_attr_e( '搜尋工具，例：post-update、選單', 'ys-mcp' ); ?>" data-ys-mcp-tool-search autocomplete="off">
		<?php foreach ( $ys_mcp_groups as $ys_mcp_cat => $ys_mcp_list ) : ?>
			<details class="ys-mcp-fold" data-ys-mcp-tool-group>
				<summary><?php echo esc_html( YSPackRegistry::category_label( (string) $ys_mcp_cat ) ); ?> <small><?php echo esc_html( sprintf( /* translators: %s: 工具數量 */ __( '（%s 個）', 'ys-mcp' ), number_format_i18n( count( (array) $ys_mcp_list ) ) ) ); ?></small></summary>
				<div class="ys-admin-chips">
					<?php foreach ( (array) $ys_mcp_list as $ys_mcp_ability ) : ?>
						<?php
						$ys_mcp_name    = $ys_mcp_ability->get_name();
						$ys_mcp_covered = [];
						foreach ( array_keys( YSToolScope::PRESETS ) as $ys_mcp_slug ) {
							if ( YSToolScope::preset_matches( $ys_mcp_slug, $ys_mcp_ability ) ) {
								$ys_mcp_covered[] = $ys_mcp_slug;
							}
						}
						$ys_mcp_risk = YSAbilityPolicy::risk( $ys_mcp_ability );
						?>
						<label class="ys-admin-chip" data-ys-mcp-tool-row data-ys-mcp-tool="<?php echo esc_attr( strtolower( $ys_mcp_name . ' ' . $ys_mcp_ability->get_label() ) ); ?>" data-ys-mcp-presets="<?php echo esc_attr( implode( ' ', $ys_mcp_covered ) ); ?>" title="<?php echo esc_attr( YSAbilityPolicy::tool_name( $ys_mcp_name ) . YSI18n::colon() . YSAdminMenu::description_excerpt( (string) $ys_mcp_ability->get_description() )['text'] ); ?>">
							<input type="checkbox" name="tools[]" value="<?php echo esc_attr( $ys_mcp_name ); ?>" data-ys-mcp-tool <?php checked( in_array( $ys_mcp_name, $ys_mcp_scope['tools'], true ) ); ?>>
							<span><?php echo esc_html( (string) $ys_mcp_ability->get_label() ); ?> <small><?php echo esc_html( sprintf( /* translators: %s: 風險（讀取、寫入、破壞性） */ __( '（%s）', 'ys-mcp' ), YSAbilityPolicy::risk_label( $ys_mcp_risk ) ) ); ?></small></span>
						</label>
					<?php endforeach; ?>
				</div>
			</details>
		<?php endforeach; ?>
	</fieldset>
</div>
