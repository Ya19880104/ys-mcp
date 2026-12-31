<?php
/**
 * 系統設定：自訂欄位（管理員把別的外掛寫的自訂欄位開放給 AI，1.6.0）
 *
 * 一列一個欄位；沒開放的列，名稱與型別停用（ys-mcp-admin.js 依「AI 可以」切換，停用的不會送出）。
 * 伺服器端重新檢查每一筆（YSFieldsPage::save()），畫面上擋不擋都一樣。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp YSFieldsPage::data()。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Admin\YSFieldsPage;
use YangSheep\MCP\Fields\YSOpenFieldRules;
use YangSheep\MCP\Fields\YSOpenFieldValue;

defined( 'ABSPATH' ) || exit;

if ( ! empty( $ys_mcp['failed'] ) ) :
	?>
	<section class="ysca-card">
		<div class="ysca-card__body"><p><?php esc_html_e( '讀不到欄位，原因寫在伺服器的錯誤紀錄，處理後重新整理這一頁。', 'ys-mcp' ); ?></p></div>
	</section>
	<?php
	return;
endif;
?>
<section class="ysca-card ys-mcp-fields">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '自訂欄位', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php echo esc_html( sprintf( /* translators: %s: 內容數量 */ __( '列出最近 %s 件實際有的欄位，開放後 AI 才能讀寫。', 'ys-mcp' ), number_format_i18n( (int) $ys_mcp['objects'] ) ) ); ?></p></div></div>
	<div class="ysca-card__body">
		<form method="get" class="ys-mcp-fields__find" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( YSAdminMenu::PAGE_SLUG ); ?>">
			<input type="hidden" name="tab" value="fields">
			<input class="ysca-input" type="search" name="s" value="<?php echo esc_attr( (string) $ys_mcp['search'] ); ?>" placeholder="<?php esc_attr_e( '搜尋欄位', 'ys-mcp' ); ?>" aria-label="<?php esc_attr_e( '搜尋欄位', 'ys-mcp' ); ?>">
			<select class="ysca-select" name="object" aria-label="<?php esc_attr_e( '內容類型', 'ys-mcp' ); ?>" data-ys-mcp-autosubmit>
				<?php foreach ( $ys_mcp['groups'] as $ys_mcp_group => $ys_mcp_list ) : ?>
					<optgroup label="<?php echo esc_attr( (string) $ys_mcp_group ); ?>">
						<?php foreach ( $ys_mcp_list as $ys_mcp_id => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" <?php selected( $ys_mcp['object'], $ys_mcp_id ); ?>><?php echo esc_html( (string) $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</optgroup>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="ysca-btn"><?php esc_html_e( '搜尋', 'ys-mcp' ); ?></button>
			<label class="ys-mcp-fields__internal"><input type="checkbox" name="internal" value="1" <?php checked( $ys_mcp['internal'] ); ?> data-ys-mcp-autosubmit> <span><?php esc_html_e( '也列出外掛內部用的欄位', 'ys-mcp' ); ?></span></label>
		</form>
		<?php if ( [] === $ys_mcp['rows'] ) : ?>
			<p><?php echo esc_html( '' !== $ys_mcp['search'] ? sprintf( /* translators: %s: 搜尋字 */ __( '沒有符合「%s」的欄位。', 'ys-mcp' ), $ys_mcp['search'] ) : __( '這種內容沒有自訂欄位。', 'ys-mcp' ) ); ?></p>
		<?php else : ?>
		<form data-ys-mcp-form="ys_mcp_fields_save" data-ys-mcp-reload>
			<input type="hidden" name="object_type" value="<?php echo esc_attr( (string) $ys_mcp['object_type'] ); ?>">
			<input type="hidden" name="subtype" value="<?php echo esc_attr( (string) $ys_mcp['subtype'] ); ?>">
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact ys-mcp-fields__table">
					<thead>
						<tr>
							<th scope="col"><?php echo esc_html( YSAdminUi::pick( __( '欄位|欄名', 'ys-mcp' ) ) ); ?></th>
							<th scope="col"><?php esc_html_e( '有幾件', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '範例', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'AI 可以', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '給 AI 看的名稱', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '型別', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp['rows'] as $ys_mcp_i => $ys_mcp_row ) : ?>
						<?php
						$ys_mcp_name = 'rows[' . (int) $ys_mcp_i . ']';
						$ys_mcp_key  = (string) $ys_mcp_row['key'];
						$ys_mcp_off  = 'off' === $ys_mcp_row['access'];
						$ys_mcp_can  = in_array( $ys_mcp_row['state'], [ 'open', 'free' ], true );
						?>
						<tr<?php echo $ys_mcp_can ? ' data-ys-mcp-field-row' : ''; ?>>
							<td class="ys-mcp-fields__key"><code><?php echo esc_html( $ys_mcp_key ); ?></code><?php echo $ys_mcp_row['pii'] ? ' <span class="ysca-badge ysca-badge--warning">' . esc_html__( '個資', 'ys-mcp' ) . '</span>' : ''; ?><?php echo $ys_mcp_can && $ys_mcp_row['code'] ? '<p class="ys-mcp-fields__note">' . esc_html__( '存的是程式碼，只能開只讀。', 'ys-mcp' ) . '</p>' : ''; ?></td>
							<td class="ys-mcp-fields__count" data-label="<?php esc_attr_e( '有幾件', 'ys-mcp' ); ?>"><?php echo esc_html( number_format_i18n( (int) $ys_mcp_row['count'] ) ); ?></td>
							<td class="ys-mcp-fields__sample" data-label="<?php esc_attr_e( '範例', 'ys-mcp' ); ?>"><?php echo '' !== $ys_mcp_row['sample'] ? esc_html( (string) $ys_mcp_row['sample'] ) : ( $ys_mcp_row['pii'] || 'blocked' === $ys_mcp_row['state'] ? esc_html__( '不顯示', 'ys-mcp' ) : esc_html__( '沒有值', 'ys-mcp' ) ); ?></td>
							<?php if ( ! $ys_mcp_can ) : ?>
								<td class="ys-mcp-fields__why" colspan="3" data-label="<?php esc_attr_e( 'AI 可以', 'ys-mcp' ); ?>"><?php echo esc_html( 'source' === $ys_mcp_row['state'] ? sprintf( /* translators: %s: 來源（ACF、JetEngine…） */ __( 'AI 本來就能用（%s）', 'ys-mcp' ), $ys_mcp_row['source'] ) : sprintf( /* translators: %s: 原因 */ __( '不能開放：%s', 'ys-mcp' ), $ys_mcp_row['why'] ) ); ?></td>
							<?php else : ?>
								<td data-label="<?php esc_attr_e( 'AI 可以', 'ys-mcp' ); ?>">
									<input type="hidden" name="<?php echo esc_attr( $ys_mcp_name ); ?>[key]" value="<?php echo esc_attr( $ys_mcp_key ); ?>">
									<select class="ysca-select" name="<?php echo esc_attr( $ys_mcp_name ); ?>[access]" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 欄位的鍵 */ __( '%s：AI 可以', 'ys-mcp' ), $ys_mcp_key ) ); ?>" data-ys-mcp-field-access>
										<option value="off"><?php esc_html_e( '不開放', 'ys-mcp' ); ?></option>
										<?php foreach ( YSOpenFieldRules::access_labels() as $ys_mcp_value => $ys_mcp_label ) : ?>
											<?php if ( 'read' === $ys_mcp_value || ! ( $ys_mcp_row['structure'] || $ys_mcp_row['code'] ) ) : ?>
												<option value="<?php echo esc_attr( $ys_mcp_value ); ?>" <?php selected( $ys_mcp_row['access'], $ys_mcp_value ); ?>><?php echo esc_html( $ys_mcp_label ); ?></option>
											<?php endif; ?>
										<?php endforeach; ?>
									</select>
								</td>
								<td data-label="<?php esc_attr_e( '給 AI 看的名稱', 'ys-mcp' ); ?>"><input class="ysca-input" type="text" name="<?php echo esc_attr( $ys_mcp_name ); ?>[label]" value="<?php echo esc_attr( (string) $ys_mcp_row['label'] ); ?>" placeholder="<?php echo esc_attr( $ys_mcp_key ); ?>" maxlength="60" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 欄位的鍵 */ __( '%s：給 AI 看的名稱', 'ys-mcp' ), $ys_mcp_key ) ); ?>" data-ys-mcp-field-set<?php disabled( $ys_mcp_off ); ?>></td>
								<td data-label="<?php esc_attr_e( '型別', 'ys-mcp' ); ?>">
									<?php if ( $ys_mcp_row['structure'] ) : ?>
										<?php esc_html_e( '陣列或整包資料', 'ys-mcp' ); ?>

									<?php else : ?>
										<div class="ys-mcp-fields__type">
											<select class="ysca-select" name="<?php echo esc_attr( $ys_mcp_name ); ?>[type]" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 欄位的鍵 */ __( '%s：型別', 'ys-mcp' ), $ys_mcp_key ) ); ?>" data-ys-mcp-field-type data-ys-mcp-field-set<?php disabled( $ys_mcp_off ); ?>>
												<?php foreach ( YSOpenFieldValue::type_labels() as $ys_mcp_value => $ys_mcp_label ) : ?>
													<option value="<?php echo esc_attr( $ys_mcp_value ); ?>" <?php selected( $ys_mcp_row['type'], $ys_mcp_value ); ?>><?php echo esc_html( $ys_mcp_label ); ?></option>
												<?php endforeach; ?>
											</select>
											<?php
											$ys_mcp_formats = [
												'boolean' => [ /* translators: %s: 欄位的鍵 */ __( '%s：是／否在網站上的存法', 'ys-mcp' ), __( '選存法', 'ys-mcp' ), YSOpenFieldValue::boolean_labels() ],
												'date'    => [ /* translators: %s: 欄位的鍵 */ __( '%s：日期在網站上的格式', 'ys-mcp' ), __( '選格式', 'ys-mcp' ), YSOpenFieldValue::date_labels() ],
											];
											foreach ( $ys_mcp_formats as $ys_mcp_for => [ $ys_mcp_aria, $ys_mcp_empty, $ys_mcp_list ] ) :
												?>
												<select class="ysca-select" name="<?php echo esc_attr( $ys_mcp_name . '[' . $ys_mcp_for . ']' ); ?>" aria-label="<?php echo esc_attr( sprintf( $ys_mcp_aria, $ys_mcp_key ) ); ?>" data-ys-mcp-field-for="<?php echo esc_attr( $ys_mcp_for ); ?>" data-ys-mcp-field-set<?php disabled( $ys_mcp_off ); ?><?php echo ! $ys_mcp_off && $ys_mcp_for === $ys_mcp_row['type'] ? '' : ' hidden'; ?>>
													<option value=""><?php echo esc_html( $ys_mcp_empty ); ?></option>
													<?php foreach ( $ys_mcp_list as $ys_mcp_value => $ys_mcp_label ) : ?>
														<option value="<?php echo esc_attr( $ys_mcp_value ); ?>" <?php selected( $ys_mcp_row['format'], $ys_mcp_value ); ?>><?php echo esc_html( $ys_mcp_label ); ?></option>
													<?php endforeach; ?>
												</select>
											<?php endforeach; ?>
											<textarea class="ysca-textarea" name="<?php echo esc_attr( $ys_mcp_name ); ?>[options]" rows="3" placeholder="<?php esc_attr_e( '一行一個選項，例：red|紅色', 'ys-mcp' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: 欄位的鍵 */ __( '%s：選項，一行一個', 'ys-mcp' ), $ys_mcp_key ) ); ?>" data-ys-mcp-field-for="select" data-ys-mcp-field-set<?php disabled( $ys_mcp_off ); ?><?php echo ! $ys_mcp_off && 'select' === $ys_mcp_row['type'] ? '' : ' hidden'; ?>><?php echo esc_textarea( (string) $ys_mcp_row['options'] ); ?></textarea>
										</div>
									<?php endif; ?>
								</td>
							<?php endif; ?>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php if ( [] !== array_intersect( [ 'open', 'free' ], array_column( $ys_mcp['rows'], 'state' ) ) ) : ?>
			<div class="ys-admin-savebar">
				<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '儲存', 'ys-mcp' ); ?></button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
			<?php endif; ?>
		</form>
			<?php
			echo YSAdminMenu::pagination( (int) $ys_mcp['total'], (int) $ys_mcp['page'], YSFieldsPage::PER_PAGE, 'fields', [ 'object' => $ys_mcp['object'], 's' => $ys_mcp['search'], 'internal' => $ys_mcp['internal'] ? '1' : '' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape
		endif;
		?>
	</div>
</section>
