<?php
/**
 * 系統設定：快速建立（指定權限 MCP、最高權限 MCP、專用帳號精靈）
 *
 * 三種都在伺服器端再驗：快速建立有沒有被關、manage_options、綁定帳號能不能管（can_bind）、精靈要 create_users。
 * 可以在「OAuth 與進階設定 → 快速建立與精靈」整個關掉，關掉後這個分頁不顯示、AJAX 一律拒絕。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp presets、abilities、users、me、can_users。
 */

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Agents\YSAssistantAccount;

defined( 'ABSPATH' ) || exit;

$ys_mcp_me = (int) $ys_mcp['me'];
?>
<?php // 三種快速建立的金鑰都用同一個金鑰視窗顯示（金鑰只在 AJAX 回應裡，關掉視窗就清掉）。 ?>
<?php YSAdminMenu::include_template( 'partials/key-modal.php', [ 'guide' => $ys_mcp['guide'], 'next_label' => __( '看這個代理的設定', 'ys-mcp' ) ] ); ?>

<?php // 1.7.2：一次看一種；沒有 JavaScript 時三種都列出來。 ?>
<div class="ysca-segmented ys-mcp-parts" role="tablist" aria-label="<?php esc_attr_e( '建立方式', 'ys-mcp' ); ?>" data-ys-mcp-parts hidden>
	<?php foreach ( [ 'scoped' => __( '指定權限 MCP', 'ys-mcp' ), 'full' => __( '最高權限 MCP', 'ys-mcp' ), 'wizard' => __( '專用帳號精靈', 'ys-mcp' ) ] as $ys_mcp_part => $ys_mcp_label ) : ?>
		<button type="button" class="ysca-segmented__item" role="tab" id="<?php echo esc_attr( 'ys-mcp-tab-' . $ys_mcp_part ); ?>" aria-controls="<?php echo esc_attr( 'ys-mcp-part-' . $ys_mcp_part ); ?>" data-ys-mcp-part-tab="<?php echo esc_attr( $ys_mcp_part ); ?>"><?php echo esc_html( $ys_mcp_label ); ?></button>
	<?php endforeach; ?>
</div>

<section class="ysca-card" id="ys-mcp-part-scoped" role="tabpanel" aria-labelledby="ys-mcp-tab-scoped" data-ys-mcp-part="scoped">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '指定權限 MCP', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '選預設組合或逐一勾工具，綁你自己或另一個帳號。綁定帳號本身沒有權限的工具不會授權（建立後會告訴你跳過幾個）。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<form class="ys-admin-stack ys-admin-stack--tight" data-ys-mcp-form="ys_mcp_quick_scoped" data-ys-mcp-keyform>
			<div class="ys-mcp-rows">
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-q-scoped-name"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></label>
					<input class="ysca-input" type="text" id="ys-mcp-q-scoped-name" name="name" maxlength="191" placeholder="<?php esc_attr_e( 'AI 助理（指定權限）', 'ys-mcp' ); ?>">
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label ysca-field__label--required" for="ys-mcp-q-scoped-user"><?php esc_html_e( '綁定的帳號', 'ys-mcp' ); ?></label>
					<select class="ysca-select" id="ys-mcp-q-scoped-user" name="user_id" required>
						<?php if ( ! isset( $ys_mcp['users'][ $ys_mcp_me ] ) ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_me ); ?>" selected><?php echo esc_html( sprintf( /* translators: %s: 帳號名稱 */ __( '%s（你）', 'ys-mcp' ), YSAdminMenu::user_label( $ys_mcp_me ) ) ); ?></option>
						<?php endif; ?>
						<?php foreach ( $ys_mcp['users'] as $ys_mcp_uid => $ys_mcp_label ) : ?>
							<option value="<?php echo esc_attr( (string) $ys_mcp_uid ); ?>" <?php selected( (int) $ys_mcp_uid, $ys_mcp_me ); ?>><?php echo esc_html( (int) $ys_mcp_uid === $ys_mcp_me ? sprintf( /* translators: %s: 帳號名稱 */ __( '%s（你）', 'ys-mcp' ), (string) $ys_mcp_label ) : (string) $ys_mcp_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="ysca-field__hint"><?php esc_html_e( '只能選權限不比你高的帳號。', 'ys-mcp' ); ?></p>
				</div>
			</div>
			<?php
			YSAdminMenu::include_template(
				'partials/scope-picker.php',
				[
					'picker' => [
						'id'        => 'ys-mcp-q-scoped',
						'presets'   => $ys_mcp['presets'],
						'scope'     => [ 'presets' => [ 'read' ] ],
						'abilities' => $ys_mcp['abilities'],
						'legend'    => __( '權限範圍', 'ys-mcp' ),
					],
				]
			);
			?>
			<div class="ys-mcp-rows">
				<input type="hidden" name="add_policy" value="0">
				<label class="ys-admin-onoff ys-mcp-row ys-mcp-row--switch">
					<span class="ys-admin-onoff__name"><?php esc_html_e( '把這個範圍加進綁定帳號的權限上限', 'ys-mcp' ); ?></span>
					<span class="ysca-toggle"><input type="checkbox" name="add_policy" value="1" checked><span class="slider"></span></span>
					<span class="ys-admin-onoff__state" aria-hidden="true"><span class="ys-admin-onoff__on"><?php esc_html_e( '開啟', 'ys-mcp' ); ?></span><span class="ys-admin-onoff__off"><?php esc_html_e( '關閉', 'ys-mcp' ); ?></span></span>
					<span class="ysca-field__hint"><?php esc_html_e( '綁定帳號不在存取政策裡、或上限比這個範圍小時，替他加一筆個人設定（和原本的取聯集）。不加的話，超出上限的工具代理看不到。', 'ys-mcp' ); ?></span>
				</label>
			</div>
			<div class="ys-admin-actions">
				<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '建立指定權限 MCP', 'ys-mcp' ); ?></button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
	</div>
</section>

<section class="ysca-card" id="ys-mcp-part-full" role="tabpanel" aria-labelledby="ys-mcp-tab-full" data-ys-mcp-part="full">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '最高權限 MCP', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '綁定你自己的帳號，勾選網站上所有的工具。適合站長自己用 Claude Code 管網站。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<form class="ys-admin-stack ys-admin-stack--tight" data-ys-mcp-form="ys_mcp_quick_full" data-ys-mcp-keyform>
			<div class="ys-admin-note">
				<p><strong><?php esc_html_e( '這個代理能用網站上所有的工具，權限等同你的管理員帳號。', 'ys-mcp' ); ?></strong></p>
				<ul class="ys-mcp-notes">
					<li><?php esc_html_e( '金鑰外洩等於管理員帳號外洩：請只放在你自己的電腦，不要貼到聊天室或共用文件。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '破壞性工具（刪除、改設定、退款等）預設要核准；可以在代理頁改成自動，但不建議。', 'ys-mcp' ); ?></li>
					<li><?php esc_html_e( '你的權限上限不是「全部」時，會替你加一筆個人設定「全部」。', 'ys-mcp' ); ?></li>
				</ul>
			</div>
			<div class="ys-mcp-rows">
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-q-full-name"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></label>
					<input class="ysca-input" type="text" id="ys-mcp-q-full-name" name="name" maxlength="191" placeholder="<?php esc_attr_e( 'AI 助理（最高權限）', 'ys-mcp' ); ?>">
				</div>
			</div>
			<label class="ys-admin-check">
				<input type="checkbox" name="confirm" value="1" required>
				<span><?php esc_html_e( '我了解這個代理能用網站上所有的工具，金鑰要當管理員密碼保管。', 'ys-mcp' ); ?></span>
			</label>
			<div class="ys-admin-actions">
				<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '建立最高權限 MCP', 'ys-mcp' ); ?></button>
				<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
			</div>
		</form>
	</div>
</section>

<section class="ysca-card" id="ys-mcp-part-wizard" role="tabpanel" aria-labelledby="ys-mcp-tab-wizard" data-ys-mcp-part="wizard">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '專用帳號精靈', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '替 AI 建一個專用的 WordPress 帳號，只給它剛好夠用的權限，AI 寫的內容作者會是這個帳號，稽核也分得清楚。帳號不能登入後台、不能重設密碼。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( empty( $ys_mcp['can_users'] ) ) : ?>
			<div class="ys-admin-note ys-admin-note--warning"><p><?php esc_html_e( '你的帳號沒有建立使用者的權限（create_users），不能用精靈。', 'ys-mcp' ); ?></p></div>
		<?php else : ?>
		<form class="ysca-wizard" data-ys-mcp-wizard novalidate>
			<div class="ysca-wizard__steps" role="list" aria-label="<?php esc_attr_e( '精靈步驟', 'ys-mcp' ); ?>">
				<?php foreach ( [ 1 => __( '帳號名稱', 'ys-mcp' ), 2 => __( '權限範圍', 'ys-mcp' ), 3 => __( '確認能力', 'ys-mcp' ), 4 => __( '完成', 'ys-mcp' ) ] as $ys_mcp_n => $ys_mcp_step ) : ?>
					<div role="listitem" class="ysca-wizard__step <?php echo 1 === $ys_mcp_n ? 'is-active' : 'is-pending'; ?>" data-ys-mcp-wizard-step="<?php echo esc_attr( (string) $ys_mcp_n ); ?>"<?php echo 1 === $ys_mcp_n ? ' aria-current="step"' : ''; ?>>
						<span class="ysca-wizard__step-number"><?php echo esc_html( (string) $ys_mcp_n ); ?></span>
						<span class="ysca-wizard__step-label"><?php echo esc_html( $ys_mcp_step ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>

			<div class="ysca-wizard__panel" data-ys-mcp-wizard-panel="1">
				<div class="ysca-wizard__panel-header">
					<h4 class="ysca-wizard__panel-title"><?php esc_html_e( '1. 帳號名稱', 'ys-mcp' ); ?></h4>
					<p class="ysca-wizard__panel-body"><?php echo YSAdminUi::html( sprintf( /* translators: %s: 信箱網域 */ __( '登入名只用來辨識，這個帳號不能登入。信箱會自動設成不能收信的 <code>@%s</code>，密碼隨機產生、不會顯示。', 'ys-mcp' ), esc_html( YSAssistantAccount::EMAIL_DOMAIN ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label ysca-field__label--required" for="ys-mcp-w-login"><?php esc_html_e( '登入名', 'ys-mcp' ); ?></label>
					<input class="ysca-input ys-admin-w-md" type="text" id="ys-mcp-w-login" name="login" maxlength="60" required pattern="[A-Za-z0-9_.\-]{3,60}" placeholder="<?php esc_attr_e( '例：ai-content-bot', 'ys-mcp' ); ?>" autocomplete="off">
					<p class="ysca-field__hint"><?php esc_html_e( '英文字母、數字、底線、點、連字號，3～60 字。', 'ys-mcp' ); ?></p>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-w-display"><?php esc_html_e( '顯示名稱', 'ys-mcp' ); ?></label>
					<input class="ysca-input ys-admin-w-md" type="text" id="ys-mcp-w-display" name="display_name" maxlength="100" placeholder="<?php esc_attr_e( '例：AI 內容助理', 'ys-mcp' ); ?>">
					<p class="ysca-field__hint"><?php esc_html_e( '文章作者、稽核紀錄上看到的名字。留空＝用登入名。', 'ys-mcp' ); ?></p>
				</div>
				<div class="ysca-field">
					<label class="ysca-field__label" for="ys-mcp-w-agent"><?php esc_html_e( '代理名稱', 'ys-mcp' ); ?></label>
					<input class="ysca-input ys-admin-w-md" type="text" id="ys-mcp-w-agent" name="agent_name" maxlength="191" placeholder="<?php esc_attr_e( '例：Claude Code（內容助理）', 'ys-mcp' ); ?>">
				</div>
				<div class="ysca-wizard__panel-actions">
					<button type="button" class="ysca-btn ysca-btn--primary" data-ys-mcp-wizard-next><?php esc_html_e( '下一步', 'ys-mcp' ); ?></button>
				</div>
			</div>

			<div class="ysca-wizard__panel" data-ys-mcp-wizard-panel="2" hidden>
				<div class="ysca-wizard__panel-header">
					<h4 class="ysca-wizard__panel-title"><?php esc_html_e( '2. 權限範圍', 'ys-mcp' ); ?></h4>
					<p class="ysca-wizard__panel-body"><?php esc_html_e( 'AI 可以用哪些工具。下一步會依這個範圍算出帳號需要的最小權限。', 'ys-mcp' ); ?></p>
				</div>
				<?php
				YSAdminMenu::include_template(
					'partials/scope-picker.php',
					[
						'picker' => [
							'id'        => 'ys-mcp-w-scope',
							'presets'   => $ys_mcp['presets'],
							'scope'     => [ 'presets' => [ 'content' ] ],
							'abilities' => $ys_mcp['abilities'],
							'legend'    => __( '權限範圍', 'ys-mcp' ),
						],
					]
				);
				?>
				<div class="ysca-wizard__panel-actions">
					<button type="button" class="ysca-btn" data-ys-mcp-wizard-prev><?php esc_html_e( '上一步', 'ys-mcp' ); ?></button>
					<button type="button" class="ysca-btn ysca-btn--primary" data-ys-mcp-wizard-next data-ys-mcp-wizard-preview><?php esc_html_e( '下一步', 'ys-mcp' ); ?></button>
					<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
				</div>
			</div>

			<div class="ysca-wizard__panel" data-ys-mcp-wizard-panel="3" hidden>
				<div class="ysca-wizard__panel-header">
					<h4 class="ysca-wizard__panel-title"><?php esc_html_e( '3. 確認能力', 'ys-mcp' ); ?></h4>
					<p class="ysca-wizard__panel-body"><?php echo esc_html( sprintf( /* translators: %s: 角色名稱 */ __( '帳號的角色是「%s」（只有「閱讀」），下面的能力直接加在這個帳號上，不會改到任何角色。管理網站、管理使用者、安裝外掛、改檔案、不過濾 HTML 這類能力一律不給。', 'ys-mcp' ), YSAssistantAccount::role_label() ) ); ?></p>
				</div>
				<div data-ys-mcp-wizard-preview-body aria-live="polite">
					<p class="ysca-field__hint"><?php esc_html_e( '讀取中…', 'ys-mcp' ); ?></p>
				</div>
				<div class="ysca-wizard__panel-actions">
					<button type="button" class="ysca-btn" data-ys-mcp-wizard-prev><?php esc_html_e( '上一步', 'ys-mcp' ); ?></button>
					<button type="submit" class="ysca-btn ysca-btn--primary" data-ys-mcp-wizard-submit><?php esc_html_e( '建立帳號並產生金鑰', 'ys-mcp' ); ?></button>
					<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
				</div>
			</div>

			<div class="ysca-wizard__panel" data-ys-mcp-wizard-panel="4" hidden>
				<div class="ysca-wizard__panel-header">
					<h4 class="ysca-wizard__panel-title"><?php esc_html_e( '4. 完成', 'ys-mcp' ); ?></h4>
					<p class="ysca-wizard__panel-body"><?php esc_html_e( '帳號與代理已建立。要改設定或重新產生金鑰，請到「全站連線」。', 'ys-mcp' ); ?></p>
				</div>
				<div class="ysca-wizard__panel-actions">
					<a class="ysca-btn" href="<?php echo esc_url( YSAdminMenu::url( 'connections' ) ); ?>"><?php esc_html_e( '到全站連線', 'ys-mcp' ); ?></a>
				</div>
			</div>
		</form>
		<?php endif; ?>
	</div>
</section>
