<?php
/**
 * 系統設定：存取政策（誰可以用 MCP、各自的權限上限）
 *
 * ?edit=role:<角色> 或 ?edit=user:<ID> 時顯示該筆的上限編輯器。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp 見 YSAdminMenu::policy_data()。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSToolScope;

defined( 'ABSPATH' ) || exit;

$ys_mcp_policy = $ys_mcp['policy'];
$ys_mcp_edit   = $ys_mcp['edit'];
?>
<?php if ( null !== $ys_mcp_edit ) : ?>
	<p class="ys-mcp-back"><a href="<?php echo esc_url( YSAdminMenu::url( 'policy' ) ); ?>"><?php esc_html_e( '‹ 回到存取政策', 'ys-mcp' ); ?></a></p>
	<section class="ysca-card">
		<div class="ysca-card__head"><div>
			<h3 class="ysca-card__title"><?php echo esc_html( sprintf( 'role' === $ys_mcp_edit['type'] ? /* translators: %s: 角色名稱 */ __( '權限上限：角色 %s', 'ys-mcp' ) : /* translators: %s: 使用者 */ __( '權限上限：使用者 %s', 'ys-mcp' ), $ys_mcp_edit['label'] ) ); ?></h3>
			<p class="ysca-card__sub"><?php echo esc_html( 'role' === $ys_mcp_edit['type'] ? __( '這個角色的人建立的連線最多能用哪些工具。一個人同時符合多筆（多個角色、或另有個人設定）時取聯集；不管上限多大，都不會超過帳號本身的 WordPress 權限。存檔後下一個請求就生效，超出上限的工具代理立即看不到（授權保留）。', 'ys-mcp' ) : __( '這位使用者建立的連線最多能用哪些工具。一個人同時符合多筆（多個角色、或另有個人設定）時取聯集；不管上限多大，都不會超過帳號本身的 WordPress 權限。存檔後下一個請求就生效，超出上限的工具代理立即看不到（授權保留）。', 'ys-mcp' ) ); ?></p>
		</div></div>
		<div class="ysca-card__body ys-admin-stack">
			<div class="ys-admin-note ys-admin-note--info"><p><?php echo esc_html( 'role' === $ys_mcp_edit['type'] ? __( '模組（「模組註冊」接上的自建外掛）的寫入工具只有「全部」或逐一勾選才涵蓋；要讓這個角色用，請在下面的工具清單勾選那幾支工具，否則呼叫會回「超出這個連線綁定帳號的權限上限」。', 'ys-mcp' ) : __( '模組（「模組註冊」接上的自建外掛）的寫入工具只有「全部」或逐一勾選才涵蓋；要讓這個使用者用，請在下面的工具清單勾選那幾支工具，否則呼叫會回「超出這個連線綁定帳號的權限上限」。', 'ys-mcp' ) ); ?></p></div>
			<form data-ys-mcp-form="ys_mcp_policy_entry_save" data-ys-mcp-redirect>
				<input type="hidden" name="type" value="<?php echo esc_attr( (string) $ys_mcp_edit['type'] ); ?>">
				<input type="hidden" name="key" value="<?php echo esc_attr( (string) $ys_mcp_edit['key'] ); ?>">
				<?php
				YSAdminMenu::include_template(
					'partials/scope-picker.php',
					[
						'picker' => [
							'id'        => 'ys-mcp-policy-scope',
							'presets'   => $ys_mcp_edit['presets'],
							'scope'     => $ys_mcp_edit['scope'],
							'abilities' => $ys_mcp_edit['abilities'],
						],
					]
				);
				?>
				<div class="ys-admin-savebar">
					<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '儲存權限上限', 'ys-mcp' ); ?></button>
					<a class="ysca-btn ysca-btn--ghost" href="<?php echo esc_url( YSAdminMenu::url( 'policy' ) ); ?>"><?php esc_html_e( '取消', 'ys-mcp' ); ?></a>
					<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
				</div>
			</form>
		</div>
	</section>
<?php else : ?>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '可以用 MCP 的角色與使用者', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '勾選的角色、指定的使用者才看得到「連線 AI 助理」選單、能建立自己的連線，綁給他們的代理才能用工具。拿掉後立即生效：選單消失、名下代理暫時一個工具都不能用（代理與授權保留，加回來就恢復）。新加入的預設上限是「唯讀」。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<form data-ys-mcp-form="ys_mcp_policy_allowed_save" data-ys-mcp-reload>
			<div class="ys-mcp-rows">
				<div class="ys-mcp-row" role="group" aria-labelledby="ys-mcp-policy-roles">
					<span class="ys-mcp-row__label" id="ys-mcp-policy-roles"><?php esc_html_e( '角色', 'ys-mcp' ); ?></span>
					<div class="ys-admin-chips">
						<?php foreach ( $ys_mcp['roles'] as $ys_mcp_role => $ys_mcp_label ) : ?>
							<label class="ys-admin-chip">
								<input type="checkbox" name="roles[]" value="<?php echo esc_attr( (string) $ys_mcp_role ); ?>" <?php checked( isset( $ys_mcp_policy['roles'][ $ys_mcp_role ] ) ); ?>>
								<span><?php echo esc_html( (string) $ys_mcp_label ); ?> <small><?php echo esc_html( sprintf( /* translators: %s: 人數 */ __( '（%s 人）', 'ys-mcp' ), number_format_i18n( (int) ( $ys_mcp['role_counts'][ $ys_mcp_role ] ?? 0 ) ) ) ); ?></small></span>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="ysca-field__hint"><?php esc_html_e( '可複選', 'ys-mcp' ); ?></p>
				</div>
				<div class="ys-mcp-row" role="group" aria-labelledby="ys-mcp-policy-users" data-ys-mcp-userpick>
					<span class="ys-mcp-row__label" id="ys-mcp-policy-users"><?php esc_html_e( '指定使用者', 'ys-mcp' ); ?></span>
					<div class="ys-admin-chips" data-ys-mcp-userpick-chips>
						<?php foreach ( $ys_mcp['users'] as $ys_mcp_uid => $ys_mcp_label ) : ?>
							<label class="ys-admin-chip">
								<input type="checkbox" name="users[]" value="<?php echo esc_attr( (string) $ys_mcp_uid ); ?>" checked>
								<span><?php echo esc_html( (string) $ys_mcp_label ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="ysca-field__hint" data-ys-mcp-userpick-empty <?php echo [] === $ys_mcp['users'] ? '' : 'hidden'; ?>><?php esc_html_e( '還沒有指定使用者。', 'ys-mcp' ); ?></p>
					<p class="ysca-field__hint"><?php esc_html_e( '角色以外再加的人；可以給比角色更大或更小的上限', 'ys-mcp' ); ?></p>
					<div class="ys-mcp-picker">
						<label class="ysca-field__label" for="ys-mcp-user-q"><?php esc_html_e( '加入使用者', 'ys-mcp' ); ?></label>
						<input type="search" id="ys-mcp-user-q" class="ysca-input" placeholder="<?php esc_attr_e( '輸入登入名、顯示名稱或信箱', 'ys-mcp' ); ?>" autocomplete="off" data-ys-mcp-userpick-q>
						<ul class="ys-mcp-picker__results" data-ys-mcp-userpick-results role="listbox" aria-label="<?php esc_attr_e( '搜尋結果', 'ys-mcp' ); ?>" hidden></ul>
					</div>
				</div>
			</div>

			<div class="ys-admin-savebar">
				<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '儲存', 'ys-mcp' ); ?></button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '權限上限', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php echo esc_html( sprintf( /* translators: %s: 預設組合的名稱 */ __( '每個角色、每位指定使用者最多能用哪些工具。預設組合：%s；也可以逐一勾工具。核准規則（誰能自己核准）在「核准規則」分頁。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_values( YSToolScope::presets() ) ) ) ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp_policy['roles'] && [] === $ys_mcp_policy['users'] ) : ?>
			<div class="ys-admin-note ys-admin-note--warning"><p><?php esc_html_e( '目前沒有任何角色或使用者可以用 MCP，所有代理都不能用工具。', 'ys-mcp' ); ?></p></div>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact">
					<thead>
						<tr>
							<th scope="col"><?php echo esc_html( YSAdminUi::pick( __( '對象|政策', 'ys-mcp' ) ) ); ?></th>
							<th scope="col"><?php esc_html_e( '權限上限', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '核准規則', 'ys-mcp' ); ?></th>
							<th scope="col" data-ys-mcp-act><?php esc_html_e( '動作', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp_policy['roles'] as $ys_mcp_role => $ys_mcp_scope ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( sprintf( /* translators: %s: 角色名稱 */ __( '角色：%s', 'ys-mcp' ), (string) ( $ys_mcp['roles'][ $ys_mcp_role ] ?? $ys_mcp_role ) ) ); ?></th>
							<td><?php echo esc_html( YSToolScope::summary( $ys_mcp_scope ) ); ?></td>
							<td><?php echo esc_html( YSApprovalRules::labels()[ YSApprovalRules::rule_for_role( (string) $ys_mcp_role ) ] ?? '' ); ?></td>
							<td><a class="ysca-btn ysca-btn--sm" href="<?php echo esc_url( YSAdminMenu::url( 'policy', [ 'edit' => 'role:' . $ys_mcp_role ] ) ); ?>"><?php esc_html_e( '編輯上限', 'ys-mcp' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
					<?php foreach ( $ys_mcp_policy['users'] as $ys_mcp_uid => $ys_mcp_scope ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( sprintf( /* translators: %s: 使用者 */ __( '使用者：%s', 'ys-mcp' ), (string) ( $ys_mcp['users'][ $ys_mcp_uid ] ?? '#' . $ys_mcp_uid ) ) ); ?></th>
							<td><?php echo esc_html( YSToolScope::summary( $ys_mcp_scope ) ); ?></td>
							<td><?php esc_html_e( '依角色', 'ys-mcp' ); ?></td>
							<td><a class="ysca-btn ysca-btn--sm" href="<?php echo esc_url( YSAdminMenu::url( 'policy', [ 'edit' => 'user:' . $ys_mcp_uid ] ) ); ?>"><?php esc_html_e( '編輯上限', 'ys-mcp' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
		<div class="ys-admin-note">
			<ul class="ys-mcp-notes">
				<li><?php esc_html_e( '上限只會縮小、不會放大帳號本身的權限：例如「編輯」角色的上限勾了「全部」，也叫不到需要管理員權限的工具。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( 'YS CART 的工具都要管理員權限（manage_options），只有管理員帳號用得到。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '第三方外掛註冊的工具歸在「唯讀」（只讀的）或「全部」；要放到其他組合，請逐一勾選。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '新加入的角色與使用者，上限預設是「唯讀」。用「模組註冊」接上的自建模組，它的寫入工具不在唯讀、內容編輯、SEO、商店管理任何一個組合裡：要讓編輯等非管理員帳號用，請按「編輯上限」逐一勾選那幾支工具（或選「全部」）。沒加的話代理看不到這些工具，呼叫會回「超出這個連線綁定帳號的權限上限」。', 'ys-mcp' ); ?></li>
			</ul>
		</div>
	</div>
</section>
<?php endif; ?>
