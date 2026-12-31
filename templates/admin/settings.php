<?php
/**
 * 後台：設定
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp
 */

use YangSheep\MCP\Admin\YSAdminUi;

defined( 'ABSPATH' ) || exit;

$ys_mcp_s = $ys_mcp['settings'];
// OAuth 回呼主機與動態註冊只有完整權限的管理員能改；其他人唯讀、不送出（伺服器端也會擋）。
$ys_mcp_oauth_ok = \YangSheep\MCP\Database\YSSettings::can_change_protected( get_current_user_id() );
?>
<form data-ys-mcp-form="ys_mcp_settings_save">
	<section class="ysca-card">
		<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '紀錄與核准', 'ys-mcp' ); ?></h3></div></div>
		<div class="ysca-card__body ys-mcp-rows">
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-retention"><?php esc_html_e( '稽核紀錄保留天數', 'ys-mcp' ); ?></label>
				<input class="ysca-input" type="number" id="ys-mcp-retention" name="audit_retention_days" min="1" max="3650" value="<?php echo esc_attr( (string) (int) $ys_mcp_s['audit_retention_days'] ); ?>">
				<p class="ysca-field__hint"><?php esc_html_e( '1～3650 天。每天清一次超過天數的稽核紀錄與已結束的核准單。', 'ys-mcp' ); ?></p>
			</div>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-ttl"><?php esc_html_e( '核准單有效時數', 'ys-mcp' ); ?></label>
				<input class="ysca-input" type="number" id="ys-mcp-ttl" name="approval_ttl_hours" min="1" max="168" value="<?php echo esc_attr( (string) (int) $ys_mcp_s['approval_ttl_hours'] ); ?>">
				<p class="ysca-field__hint"><?php esc_html_e( '1～168 小時。建單後這段時間內沒核准就過期；核准後重新計時，這段時間內沒被使用也過期。', 'ys-mcp' ); ?></p>
			</div>
		</div>
	</section>

	<?php $ys_mcp_updraft = \YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftEnv::state(); ?>
	<section class="ysca-card">
		<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '破壞性操作前先備份（UpdraftPlus）', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( 'AI 要做刪除、清空這類破壞性操作時，人按核准之後、真正執行之前，先用 UpdraftPlus 備份一次資料庫（只有資料庫），備份完成才執行；備份失敗或逾時就不執行，核准單會寫原因，可以按「重試備份」。遠端上傳照 UpdraftPlus 的設定。', 'ys-mcp' ); ?></p></div></div>
		<div class="ysca-card__body ys-mcp-rows">
			<?php if ( 'active' === $ys_mcp_updraft ) : ?>
				<?php
				$ys_mcp_remote   = \YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftEnv::configured_storage();
				$ys_mcp_writable = \YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftEnv::dir_writable();
				?>
				<div class="ys-admin-note <?php echo esc_attr( $ys_mcp_writable ? 'ys-admin-note--info' : 'ys-admin-note--warning' ); ?>">
					<p><?php
					echo esc_html(
						sprintf(
							$ys_mcp_writable
								? /* translators: 1: 版本 2: 遠端儲存的名稱 3: 保留份數 */ __( 'UpdraftPlus %1$s 已啟用。備份目錄可以寫入；遠端儲存：%2$s；資料庫備份保留 %3$s 份。', 'ys-mcp' )
								: /* translators: 1: 版本 2: 遠端儲存的名稱 3: 保留份數 */ __( 'UpdraftPlus %1$s 已啟用。備份目錄不能寫入：現在備份會失敗，請檢查 UpdraftPlus 設定的備份目錄權限；遠端儲存：%2$s；資料庫備份保留 %3$s 份。', 'ys-mcp' ),
							\YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftEnv::version(),
							[] !== $ys_mcp_remote ? implode( __( '、', 'ys-mcp' ), $ys_mcp_remote ) : __( '沒有設定（只存本機）', 'ys-mcp' ),
							number_format_i18n( \YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftEnv::db_retain() )
						)
					);
					?></p>
				</div>
				<?php
				$ys_mcp_backup_notices = array_filter(
					[
						\YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftEnv::retain_notice( \YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftEnv::db_retain() ),
						\YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftJobs::cron_notice( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, \YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftJobs::start_grace() ),
					]
				);
				foreach ( $ys_mcp_backup_notices as $ys_mcp_backup_notice ) :
					?>
					<div class="ys-admin-note ys-admin-note--warning"><p><?php echo esc_html( $ys_mcp_backup_notice ); ?></p></div>
				<?php endforeach; ?>
			<?php elseif ( 'inactive' === $ys_mcp_updraft ) : ?>
				<div class="ys-admin-note ys-admin-note--warning">
					<p><?php esc_html_e( 'UpdraftPlus 已安裝但沒有啟用，這個選項現在不會作用；破壞性操作的核准單會提醒「建議核准前先備份資料庫。」。到「外掛」頁啟用 UpdraftPlus 後就會照下面的設定備份。', 'ys-mcp' ); ?></p>
				</div>
			<?php else : ?>
				<div class="ys-admin-note ys-admin-note--warning">
					<p><?php echo YSAdminUi::html( __( '<strong>UpdraftPlus 未安裝。</strong>這個選項現在不會作用；破壞性操作的核准單會提醒「建議核准前先備份資料庫。」。可以到「外掛 → 安裝外掛」搜尋 UpdraftPlus 安裝並啟用（免費版就可以），裝好後就會照下面的設定備份，AI 也能用 updraftplus 工具包看備份、觸發資料庫備份。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
				</div>
			<?php endif; ?>
			<input type="hidden" name="updraft_pre_backup" value="0">
			<label class="ys-admin-onoff ys-mcp-row ys-mcp-row--switch">
				<span class="ys-admin-onoff__name"><?php esc_html_e( '執行破壞性操作前，先用 UpdraftPlus 備份資料庫', 'ys-mcp' ); ?></span>
				<span class="ysca-toggle"><input type="checkbox" name="updraft_pre_backup" value="1" <?php checked( (int) $ys_mcp_s['updraft_pre_backup'], 1 ); ?>><span class="slider"></span></span>
				<span class="ys-admin-onoff__state" aria-hidden="true"><span class="ys-admin-onoff__on"><?php esc_html_e( '開啟', 'ys-mcp' ); ?></span><span class="ys-admin-onoff__off"><?php esc_html_e( '關閉', 'ys-mcp' ); ?></span></span>
				<span class="ysca-field__hint"><?php esc_html_e( '只對要核准的破壞性工具（含「永遠要核准」的工具）作用；授權設成自動、不用核准的不會先備份。核准規則是「不用核准（直接執行）」的帳號，本來要核准的破壞性操作由系統代為核准，一樣先備份、完成才執行。核准單預覽會寫「核准後會先備份資料庫（UpdraftPlus），完成後才執行。」，稽核紀錄會記下備份的工作 ID。', 'ys-mcp' ); ?></span>
			</label>
			<input type="hidden" name="updraft_pre_backup_always" value="0">
			<label class="ys-admin-onoff ys-mcp-row ys-mcp-row--switch">
				<span class="ys-admin-onoff__name"><?php esc_html_e( '永遠要核准、但不是破壞性的操作，也先備份', 'ys-mcp' ); ?></span>
				<span class="ysca-toggle"><input type="checkbox" name="updraft_pre_backup_always" value="1" <?php checked( (int) $ys_mcp_s['updraft_pre_backup_always'], 1 ); ?>><span class="slider"></span></span>
				<span class="ys-admin-onoff__state" aria-hidden="true"><span class="ys-admin-onoff__on"><?php esc_html_e( '開啟', 'ys-mcp' ); ?></span><span class="ys-admin-onoff__off"><?php esc_html_e( '關閉', 'ys-mcp' ); ?></span></span>
				<span class="ysca-field__hint"><?php esc_html_e( '上面那個打開時才作用：關掉後，這些操作（例如建立使用者、寄重設密碼信、改網站設定）核准了就執行，不等備份；刪除、清空這類破壞性操作照樣先備份。', 'ys-mcp' ); ?></span>
			</label>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-updraft-reuse"><?php esc_html_e( '幾分鐘內不重複備份', 'ys-mcp' ); ?></label>
				<input class="ysca-input" type="number" id="ys-mcp-updraft-reuse" name="updraft_reuse_minutes" min="0" max="1440" value="<?php echo esc_attr( (string) (int) $ys_mcp_s['updraft_reuse_minutes'] ); ?>">
				<p class="ysca-field__hint"><?php esc_html_e( '0～1440 分鐘。這段時間內已經有成功的資料庫備份（不管是誰觸發的）就引用那一次，核准單會寫明引用哪一次；這段時間裡的變動不在那份備份裡。執行時再從當下往回算一次，引用的備份超過這段時間就重新備份。0＝每次都重新備份。', 'ys-mcp' ); ?></p>
			</div>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-updraft-timeout"><?php esc_html_e( '備份逾時（分鐘）', 'ys-mcp' ); ?></label>
				<input class="ysca-input" type="number" id="ys-mcp-updraft-timeout" name="updraft_backup_timeout_minutes" min="5" max="240" value="<?php echo esc_attr( (string) (int) $ys_mcp_s['updraft_backup_timeout_minutes'] ); ?>">
				<p class="ysca-field__hint"><?php esc_html_e( '5～240 分鐘。備份超過這個時間還沒完成就算失敗、不執行；排隊等網站排程開始也最多等這麼久（至少 5 分鐘）。每次備份都會算進 UpdraftPlus 的保留份數，太舊的備份會被輪替掉。', 'ys-mcp' ); ?></p>
			</div>
		</div>
	</section>

	<section class="ysca-card">
		<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '允許的來源（Origin）', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '桌面版與命令列的 AI 客戶端不會帶 Origin，不受影響。瀏覽器裡的客戶端會帶 Origin：預設只接受本站，其他網站的頁面不能用訪客的瀏覽器打這個端點（防 DNS rebinding）。', 'ys-mcp' ); ?></p></div></div>
		<div class="ysca-card__body ys-mcp-rows">
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-origins"><?php esc_html_e( '額外允許的來源', 'ys-mcp' ); ?></label>
				<textarea class="ysca-textarea" id="ys-mcp-origins" name="allowed_origins" rows="3" placeholder="https://example.com"><?php echo esc_textarea( (string) $ys_mcp_s['allowed_origins'] ); ?></textarea>
				<p class="ysca-field__hint"><?php esc_html_e( '一行一個，只填 scheme://網域[:埠]，其他部分會被拿掉。', 'ys-mcp' ); ?></p>
			</div>
		</div>
	</section>

	<section class="ysca-card">
		<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( 'OAuth 連線（claude.ai、ChatGPT）', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( 'claude.ai 連接器與 ChatGPT 會先自動登記一個客戶端（動態註冊），再讓你登入、選代理後取得權杖。只接受 PKCE（S256）與 https 回呼網址（本機的 http://localhost、127.0.0.1 例外）。', 'ys-mcp' ); ?></p></div></div>
		<div class="ysca-card__body ys-mcp-rows">
			<?php if ( ! $ys_mcp_oauth_ok ) : ?>
				<div class="ys-admin-note ys-admin-note--warning">
					<p><?php echo esc_html( is_multisite() ? __( '這兩項只有超級管理員能改：放寬回呼主機或打開動態註冊，等於讓外部網站能來要權杖。你的帳號只能看。', 'ys-mcp' ) : sprintf( /* translators: %s: 權限代碼清單 */ __( '這兩項只有具備完整管理員權限（%s）的帳號能改：放寬回呼主機或打開動態註冊，等於讓外部網站能來要權杖。你的帳號只能看。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), \YangSheep\MCP\Database\YSSettings::PROTECTED_CAPS ) ) ); ?></p>
				</div>
			<?php else : ?>
				<input type="hidden" name="oauth_dcr_enabled" value="0">
			<?php endif; ?>
			<label class="ys-admin-onoff ys-mcp-row ys-mcp-row--switch">
				<span class="ys-admin-onoff__name"><?php esc_html_e( '允許 AI 客戶端自動登記（動態客戶端註冊）', 'ys-mcp' ); ?></span>
				<span class="ysca-toggle"><input type="checkbox" name="oauth_dcr_enabled" value="1" <?php checked( (int) $ys_mcp_s['oauth_dcr_enabled'], 1 ); ?><?php disabled( ! $ys_mcp_oauth_ok ); ?>><span class="slider"></span></span>
				<span class="ys-admin-onoff__state" aria-hidden="true"><span class="ys-admin-onoff__on"><?php esc_html_e( '開啟', 'ys-mcp' ); ?></span><span class="ys-admin-onoff__off"><?php esc_html_e( '關閉', 'ys-mcp' ); ?></span></span>
				<span class="ysca-field__hint"><?php esc_html_e( '關掉後新的客戶端無法登記，claude.ai 與 ChatGPT 就不能新增連線；已經連上的不受影響（要中斷請到代理頁撤銷）。只用代理金鑰的網站可以關掉。', 'ys-mcp' ); ?></span>
			</label>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-redirect-hosts"><?php esc_html_e( '允許的回呼主機', 'ys-mcp' ); ?></label>
				<textarea class="ysca-textarea" id="ys-mcp-redirect-hosts" name="oauth_redirect_hosts" rows="3" placeholder="claude.ai&#10;chatgpt.com"<?php disabled( ! $ys_mcp_oauth_ok ); ?>><?php echo esc_textarea( (string) $ys_mcp_s['oauth_redirect_hosts'] ); ?></textarea>
				<p class="ysca-field__hint"><?php echo YSAdminUi::html( __( '一行一個主機（例如 claude.ai），<code>*.example.com</code> 代表它底下的子網域（不含 example.com 本身）；貼整個網址也可以，只會留主機。有填時，清單以外的回呼主機不能登記、也不能授權；空白＝不限制。不管有沒有填，回呼主機不是 claude.ai、chatgpt.com、chat.openai.com 或本機（localhost、127.0.0.1、[::1]）時，同意頁都會顯示紅色警告，要使用者勾選「我確認信任這個網站」才能允許。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			</div>
			<div class="ys-admin-note ys-admin-note--info">
				<p><?php echo YSAdminUi::html( sprintf( /* translators: 1: 數量 2: IP */ __( '<strong>動態註冊的來源限制與 CDN。</strong>同一個來源 IP 一小時最多登記 %1$s 個客戶端；取不到 IP 時全部算同一個「unknown」來源，一樣限制。IP 預設只看 <code>REMOTE_ADDR</code>，不信任 <code>X-Forwarded-For</code> 這類別人能偽造的標頭。目前這個頁面看到的來源 IP：<code>%2$s</code>。', 'ys-mcp' ), esc_html( number_format_i18n( \YangSheep\MCP\OAuth\YSClientRepository::MAX_PER_IP_PER_HOUR ) ), esc_html( '' !== \YangSheep\MCP\Auth\YSIpMatcher::client_ip() ? \YangSheep\MCP\Auth\YSIpMatcher::client_ip() : __( '（取不到）', 'ys-mcp' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
				<p><?php echo YSAdminUi::html( __( '如果網站在 Cloudflare 之類的 CDN 或反向代理後面，上面看到的會是 CDN 的位址，所有人共用同一個限制。建議在主機的網頁伺服器設定真實 IP（例如 nginx 的 <code>set_real_ip_from</code>＋<code>real_ip_header CF-Connecting-IP</code>，只信任 CDN 的 IP 範圍），讓 <code>REMOTE_ADDR</code> 變成訪客的 IP；或在 mu-plugin 用 <code>ys_mcp_client_ip</code> filter 回傳可信的 IP（只在確定請求一定經過 CDN 時才讀 CDN 的標頭，否則別人可以偽造）。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			</div>
		</div>
	</section>

	<section class="ysca-card">
		<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '媒體上傳', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( 'AI 用 media-upload（直接傳檔案）或 media-sideload（從網址下載）加進媒體庫的檔案。只收 WordPress 允許的檔案類型，並依檔案內容判斷類型（副檔名和內容不符就拒收）。', 'ys-mcp' ); ?></p></div></div>
		<div class="ysca-card__body ys-mcp-rows">
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-media-max"><?php esc_html_e( '檔案大小上限（MB）', 'ys-mcp' ); ?></label>
				<input class="ysca-input" type="number" id="ys-mcp-media-max" name="media_max_mb" min="1" max="1024" value="<?php echo esc_attr( (string) (int) $ys_mcp_s['media_max_mb'] ); ?>">
				<p class="ysca-field__hint"><?php echo esc_html( sprintf( /* translators: %s: 檔案大小 */ __( '1～1024；實際上限取這裡和伺服器上傳上限（目前 %s）較小的那個。直接傳檔案還受 MCP 請求 1 MB 的限制（base64 後約 750 KB），大檔請用網址下載。', 'ys-mcp' ), size_format( wp_max_upload_size() ) ) ); ?></p>
			</div>
			<input type="hidden" name="media_allow_svg" value="0">
			<label class="ys-admin-onoff ys-mcp-row ys-mcp-row--switch">
				<span class="ys-admin-onoff__name"><?php esc_html_e( '允許 AI 上傳 SVG', 'ys-mcp' ); ?></span>
				<span class="ysca-toggle"><input type="checkbox" name="media_allow_svg" value="1" <?php checked( (int) $ys_mcp_s['media_allow_svg'], 1 ); ?>><span class="slider"></span></span>
				<span class="ys-admin-onoff__state" aria-hidden="true"><span class="ys-admin-onoff__on"><?php esc_html_e( '開啟', 'ys-mcp' ); ?></span><span class="ys-admin-onoff__off"><?php esc_html_e( '關閉', 'ys-mcp' ); ?></span></span>
				<span class="ysca-field__hint"><?php esc_html_e( 'SVG 可以夾帶程式碼，預設拒收。打開後每個 SVG 都先淨化（只留白名單裡的元素與屬性，拿掉 script、事件屬性、外部連結與外部載入），淨化不了的拒收。', 'ys-mcp' ); ?></span>
			</label>
		</div>
	</section>

	<section class="ysca-card">
		<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '寫入內容的 HTML', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( 'AI 經 MCP 寫進文章、區塊、選單、說明等前台內容時，一律不收會執行程式或把訪客帶走的 HTML：on 開頭的事件屬性（onclick、onerror…）、script、iframe、object、embed、base、meta http-equiv、送到外站的表單，以及 javascript:、vbscript:、data:text/html 網址。不管綁定的帳號有沒有 unfiltered_html（不受 HTML 過濾的權限）都一樣；內容裡原本就有、這次沒動到的只提醒、不擋。', 'ys-mcp' ); ?></p></div></div>
		<div class="ysca-card__body ys-mcp-rows">
			<?php if ( ! $ys_mcp_oauth_ok ) : ?>
				<div class="ys-admin-note ys-admin-note--warning">
					<p><?php echo esc_html( is_multisite() ? __( '這一項只有超級管理員能改。你的帳號只能看。', 'ys-mcp' ) : sprintf( /* translators: %s: 權限代碼清單 */ __( '這一項只有具備完整管理員權限（%s）的帳號能改。你的帳號只能看。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), \YangSheep\MCP\Database\YSSettings::PROTECTED_CAPS ) ) ); ?></p>
				</div>
			<?php else : ?>
				<input type="hidden" name="allow_raw_html" value="0">
			<?php endif; ?>
			<label class="ys-admin-onoff ys-mcp-row ys-mcp-row--switch">
				<span class="ys-admin-onoff__name"><?php esc_html_e( '允許有 unfiltered_html 的帳號經 MCP 寫入原始 HTML', 'ys-mcp' ); ?></span>
				<span class="ysca-toggle"><input type="checkbox" name="allow_raw_html" value="1" <?php checked( (int) $ys_mcp_s['allow_raw_html'], 1 ); ?><?php disabled( ! $ys_mcp_oauth_ok ); ?>><span class="slider"></span></span>
				<span class="ys-admin-onoff__state" aria-hidden="true"><span class="ys-admin-onoff__on"><?php esc_html_e( '開啟', 'ys-mcp' ); ?></span><span class="ys-admin-onoff__off"><?php esc_html_e( '關閉', 'ys-mcp' ); ?></span></span>
				<span class="ysca-field__hint"><?php esc_html_e( '預設關閉。打開後，綁定帳號有 unfiltered_html 時，post-create、post-update、block-insert、block-update 才收上面這類 HTML，而且每一次都要管理員核准（自動授權也一樣），核准單會用紅色列出不安全的地方。其他工具照樣拒收。', 'ys-mcp' ); ?></span>
			</label>
			<div class="ys-admin-note ys-admin-note--warning">
				<p><?php echo YSAdminUi::html( __( '<strong>打開之前請想清楚。</strong>AI 讀到的網頁、文件或留言可能藏著指示，誘導它把追蹤程式或釣魚表單寫進你的網站。只有在你要 AI 幫忙放自己的追蹤碼、嵌入碼，而且每次都會看核准單時才打開，用完建議關掉。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			</div>
		</div>
	</section>

	<section class="ysca-card">
		<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '自建模組', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( 'YS MCP 會自動找出這個站自己寫的模組：代稱 ys- 開頭、作者是 YANGSHEEP、網址指向本站或自家網域（不是 WordPress.org 的外掛），以及子主題。產品型外掛（YS CART、YS MENU、從 Hub 發佈的外掛）不算。這裡只是補充或排除，不用每站設定。', 'ys-mcp' ); ?></p></div></div>
		<div class="ysca-card__body ys-mcp-rows">
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-module-allow"><?php esc_html_e( '模組白名單', 'ys-mcp' ); ?></label>
				<textarea class="ysca-textarea" id="ys-mcp-module-allow" name="module_allowlist" rows="2" placeholder="acme-site-blocks"><?php echo esc_textarea( (string) $ys_mcp_s['module_allowlist'] ); ?></textarea>
				<p class="ysca-field__hint"><?php echo YSAdminUi::html( __( '一行一個外掛代稱（資料夾名）；佈景寫 <code>theme-佈景資料夾名</code>。沒被自動找到、但其實是這個站自己寫的外掛放這裡（可以蓋過產品型排除）。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			</div>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-module-block"><?php esc_html_e( '模組黑名單', 'ys-mcp' ); ?></label>
				<textarea class="ysca-textarea" id="ys-mcp-module-block" name="module_blocklist" rows="2"><?php echo esc_textarea( (string) $ys_mcp_s['module_blocklist'] ); ?></textarea>
				<p class="ysca-field__hint"><?php esc_html_e( '一行一個代稱。被誤判成模組、不想讓 AI 讀它的設定與資料表時放這裡。', 'ys-mcp' ); ?></p>
			</div>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-module-domains"><?php esc_html_e( '自家網域', 'ys-mcp' ); ?></label>
				<textarea class="ysca-textarea" id="ys-mcp-module-domains" name="module_domains" rows="2" placeholder="example.com"><?php echo esc_textarea( (string) $ys_mcp_s['module_domains'] ); ?></textarea>
				<p class="ysca-field__hint"><?php esc_html_e( '一行一個主機（含子網域）。本站網址與 yangsheep.com.tw、yangsheep.art 已內建。', 'ys-mcp' ); ?></p>
			</div>
			<div class="ysca-field">
				<label class="ysca-field__label" for="ys-mcp-module-authors"><?php esc_html_e( '模組作者', 'ys-mcp' ); ?></label>
				<textarea class="ysca-textarea" id="ys-mcp-module-authors" name="module_authors" rows="2"><?php echo esc_textarea( (string) $ys_mcp_s['module_authors'] ); ?></textarea>
				<p class="ysca-field__hint"><?php esc_html_e( '一行一個；外掛標頭的 Author 完全相同就算自建模組。含 YANGSHEEP 的作者已內建。', 'ys-mcp' ); ?></p>
			</div>
		</div>
	</section>

	<section class="ysca-card">
		<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '快速建立與精靈', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '「快速建立」分頁可以一鍵建立最高權限或指定權限的 MCP，也可以用精靈建立只給 MCP 用的專用帳號（AI 助理）。不想讓其他管理員這樣做時關掉。', 'ys-mcp' ); ?></p></div></div>
		<div class="ysca-card__body ys-mcp-rows">
			<input type="hidden" name="quick_create_enabled" value="0">
			<label class="ys-admin-onoff ys-mcp-row ys-mcp-row--switch">
				<span class="ys-admin-onoff__name"><?php esc_html_e( '開放快速建立與專用帳號精靈', 'ys-mcp' ); ?></span>
				<span class="ysca-toggle"><input type="checkbox" name="quick_create_enabled" value="1" <?php checked( (int) $ys_mcp_s['quick_create_enabled'], 1 ); ?>><span class="slider"></span></span>
				<span class="ys-admin-onoff__state" aria-hidden="true"><span class="ys-admin-onoff__on"><?php esc_html_e( '開啟', 'ys-mcp' ); ?></span><span class="ys-admin-onoff__off"><?php esc_html_e( '關閉', 'ys-mcp' ); ?></span></span>
				<span class="ysca-field__hint"><?php esc_html_e( '關掉後「快速建立」分頁不出現，送出的請求也會被拒絕。已經建立的代理與專用帳號不受影響。', 'ys-mcp' ); ?></span>
			</label>
		</div>
	</section>

	<section class="ysca-card">
		<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '單一入口模式', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '外掛自己的 MCP 端點（例：Elementor 4.4 起的 /elementor/mcp）與 WordPress 能力 API 的執行端點，都能讓 AI 直接改網站，不經過 YS MCP 的逐工具授權、核准與稽核。打開後只留 YS MCP 一個入口；這些能力照樣可以在「授權」分頁授權給代理，經 YS MCP 使用。', 'ys-mcp' ); ?></p></div></div>
		<div class="ysca-card__body ys-mcp-rows">
			<input type="hidden" name="single_entry" value="0">
			<label class="ys-admin-onoff ys-mcp-row ys-mcp-row--switch">
				<span class="ys-admin-onoff__name"><?php esc_html_e( '只允許經 YS MCP 使用網站的能力', 'ys-mcp' ); ?></span>
				<span class="ysca-toggle"><input type="checkbox" name="single_entry" value="1" <?php checked( (int) $ys_mcp_s['single_entry'], 1 ); ?>><span class="slider"></span></span>
				<span class="ys-admin-onoff__state" aria-hidden="true"><span class="ys-admin-onoff__on"><?php esc_html_e( '開啟', 'ys-mcp' ); ?></span><span class="ys-admin-onoff__off"><?php esc_html_e( '關閉', 'ys-mcp' ); ?></span></span>
				<span class="ysca-field__hint"><?php esc_html_e( '預設關閉。打開後擋掉：其他 MCP 伺服器的端點（路徑有一段是 mcp，例：/elementor/mcp、/mcp/mcp-adapter-default-server）、MCP 代理（mcp-proxy、mcp-media-upload），以及 /wp-abilities/v1/abilities/…/run。能力清單與說明照常可讀，Elementor 的 MCP 開關不用關（關了 YS MCP 也拿不到 Elementor 的能力）。', 'ys-mcp' ); ?></span>
			</label>
			<div class="ys-admin-note ys-admin-note--warning">
				<p><?php echo YSAdminUi::html( __( '<strong>打開後這些功能可能不能用：</strong>Elementor 編輯器裡的 Angie 與其他瀏覽器 AI 助理（它們經 mcp-proxy 或 /run 執行）；用 request-media-upload 上傳圖片（要改用 upload-media 給圖片網址，或 YS MCP 的媒體工具）；其他直接呼叫 /wp-abilities/…/run 的外掛或程式。另外由 WP-CLI 在主機上跑的 MCP（STDIO）不受這個開關影響。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></p>
			</div>
		</div>
	</section>

	<section class="ysca-card">
		<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '刪除外掛時', 'ys-mcp' ); ?></h3></div></div>
		<div class="ysca-card__body ys-mcp-rows">
			<input type="hidden" name="purge_on_uninstall" value="0">
			<label class="ys-admin-onoff ys-mcp-row ys-mcp-row--switch">
				<span class="ys-admin-onoff__name"><?php esc_html_e( '刪除外掛時一併刪除所有資料', 'ys-mcp' ); ?></span>
				<span class="ysca-toggle"><input type="checkbox" name="purge_on_uninstall" value="1" <?php checked( (int) $ys_mcp_s['purge_on_uninstall'], 1 ); ?>><span class="slider"></span></span>
				<span class="ys-admin-onoff__state" aria-hidden="true"><span class="ys-admin-onoff__on"><?php esc_html_e( '開啟', 'ys-mcp' ); ?></span><span class="ys-admin-onoff__off"><?php esc_html_e( '關閉', 'ys-mcp' ); ?></span></span>
				<span class="ysca-field__hint"><?php esc_html_e( '代理、授權、核准單、稽核紀錄、OAuth 客戶端與權杖、設定全部刪除，無法復原。沒打開時資料表保留，重新安裝後可以繼續用（外掛刪除後端點不存在，金鑰也就無法使用）。', 'ys-mcp' ); ?></span>
			</label>
		</div>
	</section>

	<div class="ys-admin-savebar">
		<button type="submit" class="ysca-btn ysca-btn--primary"><?php esc_html_e( '儲存設定', 'ys-mcp' ); ?></button>
		<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
	</div>
</form>
