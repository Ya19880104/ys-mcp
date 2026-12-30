<?php
/**
 * 共用權限元件：工具授權表（個人頁的建立／編輯彈窗、單一連線頁，系統設定的代理頁共用）
 *
 * - 工具列：預設組合（一鍵加入）、「全部」、「全部取消」，下面一行即時摘要「已選 N 支，其中 M 支要核准」（role=status）。
 * - 每個分類一組：分類標題列左邊有「全選」勾選框（三態，放在折疊框外，分類收起來也能勾），標題寫「已選 x／y」。
 * - 全選、「全部」、預設組合只勾 bulk 的列（可以勾、在權限上限內、帳號也有權限）；剛勾起來而且模式沒被手動改過的列設成預設模式
 *   （破壞性與規定要核准的維持要核准，其他自動），不能勾的列不動。JS 在 assets/js/ys-mcp-admin.js 的「權限元件」。
 * - 每列標出：超出綁定帳號的權限上限、綁定帳號沒有對應權限、鎖在要核准（永遠要核准，或核准規則是「只有管理員能核准」的破壞性工具）。
 *   個人頁列出全部工具：不能勾的停用並寫原因；原本就有、但現在不能勾的授權顯示成已勾＋停用（伺服器端保留，由閘門決定能不能用）。
 * - 1.7.2：分類上面有搜尋框（不帶欄位名稱，不會送出）；手機上每支工具先顯示名稱、風險、模式，說明按「工具說明」才列出來，
 *   「不能勾」的原因一律看得到。
 * - embed＝true（嵌在彈窗的表單裡）：不包 form、不出儲存列；否則包一個 grants_save 的表單。
 * 送出時 JS 只送有勾的列（grants[ability]=1、modes[ability]），工具上百個也不會碰到 max_input_vars。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp ctx（admin／connect）、grant_groups、lock、agent（不是 embed 時要有）、embed（選填）、id（選填，元素 id 前綴）、
 *                            approval_rule（選填，1.4.0：none 時加一行「依核准規則：不用核准（直接執行）」）。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

defined( 'ABSPATH' ) || exit;

$ys_mcp_is_admin = 'admin' === $ys_mcp['ctx'];
$ys_mcp_embed    = ! empty( $ys_mcp['embed'] );
$ys_mcp_pid      = (string) ( $ys_mcp['id'] ?? 'ys-mcp-g' );
$ys_mcp_picked   = 0;
$ys_mcp_approval = 0;
foreach ( (array) $ys_mcp['grant_groups'] as $ys_mcp_rows ) {
	foreach ( (array) $ys_mcp_rows as $ys_mcp_row ) {
		if ( ! empty( $ys_mcp_row['granted'] ) && ! empty( $ys_mcp_row['selectable'] ) ) {
			++$ys_mcp_picked;
			if ( YSAbilityPolicy::MODE_APPROVAL === $ys_mcp_row['mode'] ) {
				++$ys_mcp_approval;
			}
		}
	}
}
$ys_mcp_group_no = 0;
// 站上有自建模組時，「自建模組」那組標「建議勾」（0.4.0-beta.2）；出錯當作沒有，不影響授權表。
$ys_mcp_has_modules = false;
if ( isset( $ys_mcp['grant_groups']['ys-mcp-module'] ) ) {
	try {
		$ys_mcp_has_modules = [] !== YSModuleRegistry::summaries();
	} catch ( \Throwable $ys_mcp_e ) {
		$ys_mcp_has_modules = false;
	}
}
?>
<?php if ( ! $ys_mcp_embed ) : ?>
<form data-ys-mcp-form="<?php echo esc_attr( $ys_mcp_is_admin ? 'ys_mcp_grants_save' : 'ys_mcp_connect_grants_save' ); ?>">
	<input type="hidden" name="agent_id" value="<?php echo esc_attr( (string) (int) $ys_mcp['agent']['id'] ); ?>">
<?php endif; ?>
<div class="ys-mcp-grantpicker" data-ys-mcp-grant-picker>
	<div class="ys-admin-actions ys-mcp-grantpicker__bar" role="group" aria-label="快速選擇工具">
		<span class="ysca-field__label">快速選擇</span>
		<?php foreach ( YSAdminMenu::picker_presets() as $ys_mcp_slug => $ys_mcp_label ) : ?>
			<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--outline" data-ys-mcp-grant-preset="<?php echo esc_attr( (string) $ys_mcp_slug ); ?>" title="<?php echo esc_attr( YSToolScope::PRESET_HINTS[ $ys_mcp_slug ] ?? '' ); ?>" aria-label="<?php echo esc_attr( '加入預設組合「' . $ys_mcp_label . '」的工具' ); ?>">＋<?php echo esc_html( (string) $ys_mcp_label ); ?></button>
		<?php endforeach; ?>
		<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--secondary" data-ys-mcp-grant-all aria-label="勾選全部可以用的工具">全部</button>
		<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--ghost" data-ys-mcp-grant-none aria-label="取消全部勾選">全部取消</button>
	</div>
	<p class="ysca-field__hint">分類左邊的勾選框是「全選」。全選、「全部」與預設組合只勾<?php echo esc_html( $ys_mcp_is_admin ? '在綁定帳號權限上限內、帳號也有權限' : '你可以用' ); ?>的工具；破壞性與規定要核准的工具維持「要核准」，其他設成「自動」，你手動改過的模式不會被蓋掉。</p>
	<p class="ys-mcp-grantpicker__summary" data-ys-mcp-grant-summary role="status" aria-live="polite">已選 <?php echo esc_html( (string) $ys_mcp_picked ); ?> 支工具，其中 <?php echo esc_html( (string) $ys_mcp_approval ); ?> 支要核准。</p>
	<?php if ( YSApprovalRules::NONE === ( $ys_mcp['approval_rule'] ?? '' ) ) : ?>
		<p class="ysca-field__hint">依核准規則：<?php echo esc_html( YSApprovalRules::LABELS[ YSApprovalRules::NONE ] ); ?>。<?php echo esc_html( $ys_mcp_is_admin ? '綁定帳號' : '你' ); ?>的 AI 呼叫設「要核准」也直接執行；標「永遠要核准」的工具與依輸入算破壞性的呼叫照樣要網站管理員核准。</p>
	<?php endif; ?>
	<div class="ysca-field ys-mcp-search">
		<label class="screen-reader-text" for="<?php echo esc_attr( $ys_mcp_pid . '-search' ); ?>">搜尋工具</label>
		<input class="ysca-input" type="search" id="<?php echo esc_attr( $ys_mcp_pid . '-search' ); ?>" placeholder="搜尋工具，例：文章、post-update" data-ys-mcp-grant-search autocomplete="off">
	</div>
	<p class="ysca-field__hint" data-ys-mcp-grant-nomatch hidden>沒有符合的工具。</p>
	<?php foreach ( (array) $ys_mcp['grant_groups'] as $ys_mcp_cat => $ys_mcp_rows ) : ?>
		<?php
		++$ys_mcp_group_no;
		$ys_mcp_label   = YSPackRegistry::category_label( (string) $ys_mcp_cat );
		$ys_mcp_own     = 0 === strpos( (string) $ys_mcp_cat, 'ys-mcp-' );
		$ys_mcp_module  = 0 === strpos( (string) $ys_mcp_cat, YSPackRegistry::MODULE_GROUP_PREFIX );
		$ys_mcp_granted = count( array_filter( (array) $ys_mcp_rows, static fn( $r ) => ! empty( $r['granted'] ) ) );
		$ys_mcp_bulk    = count( array_filter( (array) $ys_mcp_rows, static fn( $r ) => ! empty( $r['bulk'] ) ) );
		?>
		<div class="ys-mcp-grantgroup" data-ys-mcp-grant-group>
			<?php // 「全選」放在折疊框外面：分類收起來也能勾；三態（全選／部分／未選）由 JS 依「可以勾的列」算。 ?>
			<input type="checkbox" class="ys-mcp-grantgroup__all" id="<?php echo esc_attr( $ys_mcp_pid . '-all-' . $ys_mcp_group_no ); ?>" data-ys-mcp-group-all aria-label="<?php echo esc_attr( '全選 ' . $ys_mcp_label ); ?>" <?php disabled( 0 === $ys_mcp_bulk ); ?>>
			<?php // 工具上百個：每個分類折起來，有授權的分類預設展開；折起來的勾選框照樣送出。 ?>
			<details class="ys-mcp-fold" <?php echo $ys_mcp_granted > 0 && ! $ys_mcp_embed ? 'open' : ''; ?>>
				<summary>
					<strong><?php echo esc_html( $ys_mcp_label ); ?></strong>
					<small>（已選 <span data-ys-mcp-group-count><?php echo esc_html( (string) $ys_mcp_granted ); ?></span>／<?php echo esc_html( (string) count( (array) $ys_mcp_rows ) ); ?>）</small>
					<?php if ( $ys_mcp_module ) : ?>
						<span class="ysca-badge ysca-badge--info">自建模組</span>
					<?php elseif ( ! $ys_mcp_own ) : ?>
						<span class="ysca-badge ysca-badge--neutral">第三方</span>
					<?php elseif ( 'ys-mcp-module' === (string) $ys_mcp_cat && $ys_mcp_has_modules ) : ?>
						<span class="ysca-badge ysca-badge--success">建議勾</span>
					<?php endif; ?>
				</summary>
				<?php if ( 'ys-mcp-module' === (string) $ys_mcp_cat && $ys_mcp_has_modules ) : ?>
					<p class="ysca-field__hint">這個網站有自己的元件模組。這組都是唯讀工具，勾了 AI 才看得到元件的寫法，能照網站的元件組頁；沒勾的話 AI 只會用 WordPress 內建區塊。</p>
				<?php endif; ?>
				<div class="ys-admin-table-frame">
					<table class="ysca-table ys-admin-table--compact ys-mcp-grants" data-ys-mcp-more="工具說明">
						<thead><tr><th scope="col" class="ys-mcp-grants__pick" data-ys-mcp-pick>授權</th><th scope="col">工具</th><th scope="col" class="ys-mcp-grants__risk" data-ys-mcp-side>風險</th><th scope="col" class="ys-mcp-grants__mode" data-ys-mcp-act>模式</th></tr></thead>
						<tbody>
						<?php foreach ( (array) $ys_mcp_rows as $ys_mcp_row ) : ?>
							<?php
							$ys_mcp_ability = $ys_mcp_row['ability'];
							$ys_mcp_name    = (string) $ys_mcp_row['name'];
							$ys_mcp_field   = $ys_mcp_pid . '-' . md5( $ys_mcp_name );
							$ys_mcp_edit    = (bool) $ys_mcp_row['selectable'];
							$ys_mcp_tlabel  = (string) $ys_mcp_ability->get_label();
							?>
							<tr data-ys-mcp-grant-row data-ys-mcp-ability="<?php echo esc_attr( $ys_mcp_name ); ?>" data-ys-mcp-default="<?php echo esc_attr( (string) $ys_mcp_row['default'] ); ?>" data-ys-mcp-presets="<?php echo esc_attr( implode( ' ', (array) $ys_mcp_row['presets'] ) ); ?>"<?php echo ! empty( $ys_mcp_row['bulk'] ) ? ' data-ys-mcp-bulk="1"' : ''; ?><?php echo $ys_mcp_row['locked'] ? ' data-ys-mcp-locked="1"' : ''; ?>>
								<td class="ys-mcp-grants__pick">
									<?php if ( $ys_mcp_edit ) : ?>
										<input type="checkbox" id="<?php echo esc_attr( $ys_mcp_field ); ?>" name="grants[<?php echo esc_attr( $ys_mcp_name ); ?>]" value="1" data-ys-mcp-grant <?php checked( $ys_mcp_row['granted'] ); ?>>
									<?php else : ?>
										<input type="checkbox" id="<?php echo esc_attr( $ys_mcp_field ); ?>" data-ys-mcp-grant disabled <?php checked( $ys_mcp_row['granted'] ); ?><?php echo '' !== (string) $ys_mcp_row['reason'] ? ' aria-describedby="' . esc_attr( $ys_mcp_field . '-why' ) . '"' : ''; ?>>
									<?php endif; ?>
								</td>
								<td>
									<label for="<?php echo esc_attr( $ys_mcp_field ); ?>"><strong><?php echo esc_html( $ys_mcp_tlabel ); ?></strong></label>
									<code class="ys-mcp-toolname"><?php echo esc_html( YSAbilityPolicy::tool_name( $ys_mcp_name ) ); ?></code>
									<?php if ( $ys_mcp_row['beyond'] ) : ?>
										<span class="ysca-badge ysca-badge--warning">超出權限上限</span>
									<?php endif; ?>
									<?php if ( $ys_mcp_row['no_cap'] ) : ?>
										<span class="ysca-badge ysca-badge--neutral">帳號沒有權限</span>
									<?php endif; ?>
									<?php if ( ! $ys_mcp_edit && '' !== (string) $ys_mcp_row['reason'] ) : ?>
										<p class="ysca-field__hint" id="<?php echo esc_attr( $ys_mcp_field . '-why' ); ?>">不能勾：<?php echo esc_html( (string) $ys_mcp_row['reason'] ); ?><?php echo $ys_mcp_row['granted'] ? '（原本的授權保留，但用不到）' : ''; ?></p>
									<?php endif; ?>
									<?php
									// 1.2.0：說明只顯示前幾行，長的（第三方 ability 可能上萬字）收在「看完整說明」裡（既有的 ys-mcp-preview）。
									$ys_mcp_desc    = (string) $ys_mcp_ability->get_description();
									$ys_mcp_excerpt = YSAdminMenu::description_excerpt( $ys_mcp_desc );
									?>
									<div class="ys-mcp-grants__desc">
										<p class="ysca-field__hint ys-mcp-pre-wrap"><?php echo esc_html( $ys_mcp_excerpt['text'] ); ?></p>
										<?php if ( $ys_mcp_excerpt['cut'] ) : ?>
											<details class="ys-mcp-preview">
												<summary><?php echo esc_html( '看完整說明（' . number_format_i18n( mb_strlen( $ys_mcp_desc ) ) . ' 字）' ); ?></summary>
												<pre class="ys-mcp-pre"><?php echo esc_html( $ys_mcp_desc ); ?></pre>
											</details>
										<?php endif; ?>
									</div>
								</td>
								<td class="ys-mcp-grants__risk"><?php echo YSAdminMenu::risk_badge( (string) $ys_mcp_row['risk'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape ?></td>
								<td class="ys-mcp-grants__mode">
									<?php if ( $ys_mcp_row['locked'] ) : ?>
										<?php if ( $ys_mcp_edit ) : ?>
											<input type="hidden" name="modes[<?php echo esc_attr( $ys_mcp_name ); ?>]" value="approval">
										<?php endif; ?>
										<span class="ysca-badge ysca-badge--warning"><?php echo esc_html( $ys_mcp_row['always'] ? '永遠要核准' : '要核准（管理員核准）' ); ?></span>
									<?php elseif ( ! $ys_mcp_edit ) : ?>
										<?php echo esc_html( YSAbilityPolicy::MODE_AUTO === $ys_mcp_row['mode'] ? '自動' : '要核准' ); ?>
									<?php else : ?>
										<select class="ysca-select ysca-select--sm" name="modes[<?php echo esc_attr( $ys_mcp_name ); ?>]" data-ys-mcp-mode aria-label="<?php echo esc_attr( $ys_mcp_tlabel . ' 的模式' ); ?>">
											<option value="auto" <?php selected( $ys_mcp_row['mode'], YSAbilityPolicy::MODE_AUTO ); ?>>自動</option>
											<option value="approval" <?php selected( $ys_mcp_row['mode'], YSAbilityPolicy::MODE_APPROVAL ); ?>>要核准</option>
										</select>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</details>
		</div>
	<?php endforeach; ?>
</div>
<?php if ( ! $ys_mcp_embed ) : ?>
	<div class="ys-admin-savebar">
		<button type="submit" class="ysca-btn ysca-btn--primary">儲存授權</button>
		<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
	</div>
</form>
<?php endif; ?>
