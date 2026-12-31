<?php
/**
 * tools/call 的完整流程（設計稿 §3.3）
 *
 * 金鑰有效、代理啟用（YSAuthenticator 已檢查）
 * → 工具在授權清單、已註冊、工具包依賴還在
 * → 輸入驗證（ability 的 input_schema）；巢狀超過 YSCanonicalJson::MAX_DEPTH 層一律拒絕（不開核准單）
 * → WP 能力檢查兩道都要過：一般性的（meta.ys_capability，和 tools/list 用同一個判斷 user_can_list；
 *   第三方 ability 只看授權與 meta 宣告的 ys_capability，不用空輸入呼叫它的 permission_callback）
 *   與 ability 自己的 permission_callback（逐物件、用真實輸入：例如 edit_post 對那篇文章）
 *   1.2.0：Elementor 官方帶 post_id 的寫入再查 edit_post（YSElementorOfficial::post_permission），沒有就拒絕、不開單
 * → 核准前驗證（meta.ys_validate，選填）：不合規就回工具錯誤、不開核准單；核准後重送時照樣再驗一次
 *   （在唯讀防護下執行，YSReadOnlyGuard）
 * → 第三方的非唯讀 ability（0.3.0-beta.10）：整份輸入嚴格檢查不安全 HTML，不開單（foreign_html_check）
 * → 會寄給顧客的工具（meta.ys_customer_facing）：輸入有遮蔽值就拒絕，不開單（customer_content_check）
 * → 動態政策（meta.ys_dynamic_policy，只認本外掛）：逐次決定風險與模式（rest-request 依路由授權），失敗＝拒絕
 * → 1.2.0 依輸入升級風險（meta.ys_risk_when 或已知官方 ability 的內建規則，只升不降）：升到破壞性一定要核准
 * → 核准鎖（approval_locked）：綁定帳號依核准規則不能自己核准、工具是破壞性、這筆自動授權不是管理員設的 → 一律要核准
 * → 原始 HTML（0.3.0-beta.9，YSHtmlGuard）：整個呼叫先進「核准前」階段；核准前驗證記下了待核准的不安全 HTML
 *   （設定 allow_raw_html 打開、帳號有 unfiltered_html）→ 一律要核准，預覽最上面加紅色列；消耗核准單之後才在執行階段放行
 * → 1.4.0 核准規則「不用核准（直接執行）」（YSApprovalRules::rule_outcome）：綁定帳號的規則是 none 時，上面決定要核准的直接執行
 *   （稽核標「依核准規則不用核准」）；永遠要核准、依輸入判成破壞性、原始 HTML 照常開單；要先備份資料庫的由系統代為核准，備份完成才執行。
 *   條件核准的判斷出錯（回呼拋例外）一律 fail closed：照依輸入升級處理（算破壞性、只限網站管理員核准）。
 *   系統代為核准的單（YSApprovalPreview::BY_RULE_KEY）執行時重查規則，已經不是 none 就失效（rule_ticket_stale）
 * → 要核准的：沒帶 _ys_approval_id 就開單（或沿用同一張還有效的單）並回 isError 說明；
 *            開新單時附上工具包給的人看得懂的預覽（filter ys_mcp_approval_preview，失敗也照樣開單）；
 *            有帶就用條件式 UPDATE 一次性消耗，失敗就拒絕；
 *            1.1.0：要先備份資料庫的單（YSPreBackup），消耗前先確認 UpdraftPlus 的備份完成，還在跑或失敗就擋下、不消耗
 * → 執行（WP_Ability::execute 會再驗一次輸入與權限）→ 寫稽核（有執行前備份就附工作 ID）→ 清快取。
 *   1.2.0：結果頂層 status=error（預設只看 elementor/，filter ys_mcp_status_error_namespaces 可加）當成失敗：isError、稽核記 error。
 *
 * 拒絕、待核准、失敗都回「工具錯誤」（isError=true）而不是協定錯誤，讓 AI 讀到原因轉告使用者；
 * 0.3.0-beta.10 起一律經 YSProtocol::tool_error()：structuredContent 帶 code、message、details（有才帶）、approval_id（有才帶）；
 * 只有工具名稱根本不存在時回 JSON-RPC -32602。每一種結果都寫一筆稽核。
 *
 * @package YangSheep\MCP\Server
 */

namespace YangSheep\MCP\Server;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Approvals\YSPreBackup;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSErrorSanitizer;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Security\YSReadOnlyGuard;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Elementor\YSElementorOfficial;
use YangSheep\MCP\Tools\Skills\YSSkillHints;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSCart\YSCartMaskedInput;
use YangSheep\MCP\Tools\YSCart\YSCartPageCache;
use YangSheep\MCP\Tools\YSCart\YSCartReadWatch;

defined( 'ABSPATH' ) || exit;

final class YSToolCaller {

	/** 1.4.0：條件核准的判斷結果（conditional_check()）：照授權、要核准、判斷出錯。 */
	public const COND_NONE     = 'none';
	public const COND_APPROVAL = 'approval';
	public const COND_ERROR    = 'error';

	/** 1.4.0：條件核准判斷出錯時記在核准單的原因（照依輸入升級處理：算破壞性、只限網站管理員核准）。 */
	public const COND_ERROR_REASON = '工具出錯，看不出這次會改到什麼';

	/** @var string 1.1.0：這次消耗的核准單的執行前備份說明（稽核用）。 */
	private static string $backup_note = '';

	/** @var int 1.4.0：正在執行的工具消耗的核准單號（沒有核准＝0；只在 execute 期間有值）。 */
	private static int $executing_approval = 0;

	/**
	 * 1.4.0：正在執行的工具是用哪張核准單放行的（工具讀回核准單預覽時記的伺服器端紀錄，YSApprovalPreview::tool_state）。
	 * 不是經核准執行、或不在執行期間回 0。
	 */
	public static function executing_approval(): int {
		return self::$executing_approval;
	}

	/**
	 * 處理 tools/call。
	 *
	 * @param mixed                $id     JSON-RPC id。
	 * @param array<string, mixed> $params params。
	 * @return array<string, mixed> JSON-RPC 回應。
	 */
	public static function call( $id, array $params ): array {
		// 0.3.0-beta.9：不安全 HTML 檢查（YSHtmlGuard）分核准前與執行兩個階段，每次呼叫重來。
		YSHtmlGuard::begin_validate();
		try {
			return self::run( $id, $params );
		} finally {
			YSHtmlGuard::end();
		}
	}

	/**
	 * tools/call 的本體（call() 包著 YSHtmlGuard 的階段）。
	 *
	 * @param mixed                $id     JSON-RPC id。
	 * @param array<string, mixed> $params params。
	 * @return array<string, mixed> JSON-RPC 回應。
	 */
	private static function run( $id, array $params ): array {
		$tool_name = isset( $params['name'] ) && is_string( $params['name'] ) ? $params['name'] : '';
		$arguments = $params['arguments'] ?? [];
		if ( '' === $tool_name ) {
			return YSProtocol::error( $id, YSProtocol::INVALID_PARAMS, 'tools/call 缺少工具名稱（name）。' );
		}
		if ( ! is_array( $arguments ) ) {
			return YSProtocol::error( $id, YSProtocol::INVALID_PARAMS, 'tools/call 的 arguments 必須是物件。' );
		}

		$entry = YSToolCatalog::find_granted( $tool_name );
		if ( null === $entry ) {
			return self::not_granted( $id, $tool_name, $arguments );
		}

		/** @var \WP_Ability $ability */
		$ability = $entry['ability'];
		$name    = $ability->get_name();
		$risk    = $entry['risk'];
		$mode    = $entry['mode'];

		// 輸入：轉成 ability 的格式、套 schema 預設值、驗證。
		$input = YSToolCatalog::build_input( $ability, $arguments );
		$input = $ability->normalize_input( $input );
		if ( is_wp_error( $input ) ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, $input->get_error_code(), sprintf( /* translators: %s: 錯誤訊息 */ __( '輸入無法處理：%s', 'ys-mcp' ), $input->get_error_message() ) );
		}
		$valid = $ability->validate_input( $input );
		if ( is_wp_error( $valid ) ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, 'invalid_input', $valid->get_error_message() );
		}
		// 太深的輸入算不出可靠的雜湊（核准單比對會撞），一律拒絕，也不開核准單。
		if ( ! YSCanonicalJson::depth_ok( $input ) ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, 'input_too_deep', self::too_deep_message() );
		}
		// 1.2.0 審查 B1：Elementor 官方非唯讀工具的整數 ID 欄位只收正整數（或純數字字串）。schema 驗證放行 "12.0"、" 12"、-12 這類值，
		// Elementor 執行時轉成別的數字，後面的全站區塊判斷、edit_post 預檢就對不上它實際改的那篇。
		$id_error = YSElementorOfficial::id_format_error( $name, $risk, $input, $ability->get_input_schema() );
		if ( null !== $id_error ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, 'invalid_input', $id_error->get_error_message() );
		}

		// WP 能力（一般性）：和 tools/list 同一個判斷，沒列出來的工具也不能靠直接呼叫名稱執行。
		$general = self::general_permission( $ability );
		if ( true !== $general ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_DENIED, 'forbidden', $general->get_error_message() );
		}

		// WP 能力（逐物件）。
		try {
			$allowed = $ability->check_permissions( $input );
		} catch ( \Throwable $e ) {
			$allowed = new \WP_Error( 'permission_check_failed', __( '權限檢查失敗。', 'ys-mcp' ) );
		}
		if ( true !== $allowed ) {
			$message = is_wp_error( $allowed ) && '' !== $allowed->get_error_message()
				? $allowed->get_error_message()
				: __( '綁定的 WordPress 帳號沒有執行這個動作的權限。', 'ys-mcp' );
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_DENIED, 'forbidden', $message );
		}
		// 1.2.0：Elementor 官方帶 post_id 的寫入，它的 permission_callback 只看 edit_posts、逐篇的檢查在執行裡面；
		// 先查 edit_post，沒有（或文章不存在）就拒絕，不開注定失敗的核准單。
		$post_ok = YSElementorOfficial::post_permission( $name, $risk, $input );
		if ( true !== $post_ok ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_DENIED, 'forbidden', $post_ok->get_error_message() );
		}
		// 1.2.0 審查 S3：publish-document 會用綁定帳號的自動儲存整份蓋掉正式版、不比時間；自動儲存比正式版舊就拒絕。
		// 在核准關卡前面，開單前與核准後重送時都會檢查。
		$stale = YSElementorOfficial::stale_autosave( $name, $input );
		if ( true !== $stale ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, (string) $stale->get_error_code(), $stale->get_error_message() );
		}

		// 1.5.0：遮蔽字樣不是真正的內容，不能寫進 YS CART（其他工具包在自己的驗證裡擋）。
		$masked = YSCartMaskedInput::check( $name, $input );
		if ( true !== $masked ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, (string) $masked->get_error_code(), $masked->get_error_message(), 0, $masked );
		}

		// 核准前驗證：輸入不合規就不開單（核准後重送時一樣會跑到這裡再驗一次）。
		$checked = self::pre_validate( $ability, $input );
		if ( true !== $checked ) {
			$code = (string) $checked->get_error_code();
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, '' !== $code ? $code : 'invalid_input', $checked->get_error_message(), 0, $checked );
		}

		// 0.3.0-beta.10：第三方的非唯讀 ability（我們不知道它把哪個參數寫到哪裡）：整份輸入嚴格檢查不安全 HTML（沒有舊值、
		// 不吃允許原始 HTML），不開單、不執行。一般文字（Women's Tower 社區、Don't miss…）不受影響。
		$foreign = self::foreign_html_check( $name, $risk, $input );
		if ( true !== $foreign ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, (string) $foreign->get_error_code(), $foreign->get_error_message(), 0, $foreign );
		}

		// 會寄給顧客的內容：有遮蔽值就拒絕（不開單、不執行；自動模式也一樣）。
		$customer = self::customer_content_check( $ability, $input );
		if ( true !== $customer ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_DENIED, (string) $customer->get_error_code(), $customer->get_error_message() );
		}

		// 動態政策（只認本外掛的 ability，例：rest-request 依路由授權決定這一次的風險與模式）。
		$dynamic = self::dynamic_policy( $ability, $input );
		if ( is_wp_error( $dynamic ) ) {
			$code = (string) $dynamic->get_error_code();
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_DENIED, '' !== $code ? $code : 'forbidden', $dynamic->get_error_message(), 0, $dynamic );
		}
		if ( null !== $dynamic ) {
			$risk = $dynamic['risk'];
			$mode = $dynamic['mode'];
		}

		// 1.2.0：依輸入升級風險（meta.ys_risk_when，或已知官方 ability 的內建規則，例：Elementor 刪元素、替換子元素、改全站區塊）。
		// 只升不降；這一次判成破壞性就一定要核准（授權設自動也一樣），核准單記破壞性（執行前備份照破壞性），
		// 而且只有網站管理員能核准（審查 S4：原因寫進核准單預覽的警示，YSApprovalRules::admin_only_why 讀回）。
		$escalation = '';
		if ( null === $dynamic ) {
			$raise = self::input_escalation( $ability, $input, $risk );
			$risk  = $raise['risk'];
			if ( '' !== $raise['reason'] ) {
				$escalation = $raise['reason'];
				$mode       = YSAbilityPolicy::MODE_APPROVAL;
			}
		}

		// 條件核准：工具說這一次一定要核准（例：商品上架、已付款訂單改收件資料），授權設自動也一樣開單。
		// 1.4.0：判斷本身出錯（回呼拋例外）一律 fail closed：開單，而且照依輸入升級處理（算破壞性、只限網站管理員核准），
		// 核准規則「不用核准」也一樣；所以授權已經是要核准的也照跑判斷（出錯才不會被規則改成直接執行）。
		$none_rule = YSApprovalRules::skips_approval( YSRequestContext::user_id() );
		$cond      = self::conditional_check( $ability, $input );
		if ( self::COND_ERROR === $cond ) {
			$mode = YSAbilityPolicy::MODE_APPROVAL;
			$risk = YSAbilityPolicy::RISK_DESTRUCTIVE;
			if ( '' === $escalation ) {
				$escalation = __( '工具出錯，看不出這次會改到什麼', 'ys-mcp' ); // COND_ERROR_REASON
			}
		} elseif ( self::COND_APPROVAL === $cond ) {
			$mode = YSAbilityPolicy::MODE_APPROVAL;
		}

		// 核准鎖（執行時）：個人頁儲存時已經把破壞性工具鎖在要核准，這裡再擋一次——核准規則改過之後留下的舊自動授權、
		// 不經個人頁寫進去的授權都算。動態政策決定的模式（rest-request 的路由授權只有管理員設得到）不在這裡改。
		if ( YSAbilityPolicy::MODE_APPROVAL !== $mode && null === $dynamic && self::approval_locked( $name, $risk ) ) {
			$mode = YSAbilityPolicy::MODE_APPROVAL;
		}

		// 0.3.0-beta.9：核准前驗證記下了要寫入的不安全 HTML（允許原始 HTML 已開、帳號有 unfiltered_html）→ 一定要核准，
		// 動態政策、自動授權都一樣；核准預覽會加紅色列（YSApprovalPreview）。
		if ( YSAbilityPolicy::MODE_APPROVAL !== $mode && [] !== YSHtmlGuard::pending() ) {
			$mode = YSAbilityPolicy::MODE_APPROVAL;
		}

		// 1.6.0：只預覽、什麼都不寫的呼叫（例：檔案匯入的 dry_run）：授權設「每次核准」也直接回結果，在唯讀防護下執行；
		// 真的要寫的那一次照樣核准。工具說這次要核准、依輸入算破壞性、永遠要核准、有不安全的 HTML 都不算。
		$preview = YSAbilityPolicy::MODE_APPROVAL === $mode && null === $dynamic && '' === $escalation && self::COND_NONE === $cond
			&& [] === YSHtmlGuard::pending() && self::preview_only( $ability, $input );
		if ( $preview ) {
			$mode = YSAbilityPolicy::MODE_AUTO;
		}

		// 1.4.0：核准規則「不用核准（直接執行）」：上面決定要核准的（授權設要核准、破壞性、條件核准、動態政策、核准鎖）直接執行，
		// 稽核標 NONE_NOTE。永遠要核准、依輸入判成破壞性、寫入原始 HTML 照常開單；要先備份資料庫的由系統代為核准、備份完成才執行。
		$rule_note = '';
		$by_rule   = false;
		if ( YSAbilityPolicy::MODE_APPROVAL === $mode && $none_rule ) {
			$always  = YSAbilityPolicy::is_always_approval( $ability );
			$outcome = YSApprovalRules::rule_outcome(
				true,
				$always,
				'' !== $escalation,
				[] !== YSHtmlGuard::pending(),
				! $always && YSPreBackup::plan( $ability, $risk )['required']
			);
			if ( YSApprovalRules::OUTCOME_DIRECT === $outcome ) {
				$mode      = YSAbilityPolicy::MODE_AUTO;
				$rule_note = YSApprovalRules::none_note();
			} elseif ( YSApprovalRules::OUTCOME_BACKUP === $outcome ) {
				$by_rule   = true;
				$rule_note = YSApprovalRules::none_note();
			}
		}

		// 核准。
		$approval_id = 0;
		if ( YSAbilityPolicy::MODE_APPROVAL === $mode ) {
			$gate = self::approval_gate( $id, $ability, $risk, $input, $arguments, $escalation, $by_rule );
			if ( is_array( $gate ) ) {
				return $gate; // 開單或拒絕，已寫稽核
			}
			$approval_id = (int) $gate;
		}

		// 執行。消耗了核准單，核准前記下的原始 HTML 才放行（YSHtmlGuard），而且只放行核准單裡記的那些。
		$raw_keys = [];
		if ( $approval_id > 0 && [] !== YSHtmlGuard::pending() ) {
			$approved_row = YSApprovalRepository::find( $approval_id );
			$raw_keys     = YSApprovalPreview::raw_html_keys( is_array( $approved_row ) ? (string) ( $approved_row['human_preview'] ?? '' ) : '' );
		}
		YSHtmlGuard::begin_execute( $approval_id > 0, $raw_keys );
		$writes = YSAbilityPolicy::RISK_READ !== $risk;
		if ( $writes ) {
			YSCachePurger::begin( YSAbilityPolicy::option_scope( $ability, $input ) );
		}
		$start                    = microtime( true );
		self::$executing_approval = $approval_id;
		try {
			// 只預覽的呼叫什麼都不寫，YS CART 讀取失敗也要說（跟讀取工具一樣）。
			$result = self::run_watched(
				$ability->get_name(),
				$writes && ! $preview,
				static fn() => $preview ? YSReadOnlyGuard::run( [ $ability, 'execute' ], $input )['result'] : $ability->execute( $input )
			);
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：工具 ' . $name . ' 拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$result = new \WP_Error( 'tool_exception', __( '工具執行時發生未預期的錯誤。', 'ys-mcp' ) );
		} finally {
			self::$executing_approval = 0;
		}
		$duration = (int) round( ( microtime( true ) - $start ) * 1000 );
		// 1.2.0：工具回「成功」但結果頂層 status=error（Elementor 把整批失敗包在成功的結果裡）：當成失敗。
		if ( ! is_wp_error( $result ) ) {
			$reported = self::reported_failure( $name, $result );
			if ( null !== $reported ) {
				$result = $reported;
			}
		}
		// 1.1.0：清快取的範圍（單頁幾個網址或整站）寫在名稱後面；改清整站時附原因。1.4.7：工具回錯誤、但已經改到東西時也清，也寫進稽核。
		// 1.4.8：YS CART 的寫入結果待確認時，照這個工具改的東西清（訂單、會員、發票不影響公開頁面，不清）。
		$unsure     = static fn(): bool => YSCartPageCache::unsure( $ability->get_name(), $input );
		$purged     = $writes ? YSCachePurger::end( ! is_wp_error( $result ), is_wp_error( $result ) ? (string) $result->get_error_code() : '', $unsure ) : [];
		$purge_why  = [] !== $purged ? (string) ( YSCachePurger::last()['reason'] ?? '' ) : '';
		$purge_note = [] !== $purged ? ( '' !== $purge_why
			? sprintf( /* translators: 1: 清了哪些 2: 原因 */ __( '已清快取：%1$s；原因：%2$s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $purged ), $purge_why )
			: sprintf( /* translators: %s: 清了哪些 */ __( '已清快取：%s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $purged ) ) ) : '';
		if ( '' === $purge_note && $writes && '' !== YSCachePurger::held() ) {
			$purge_note = sprintf( /* translators: %s: 原因 */ __( '沒有清快取：%s', 'ys-mcp' ), YSCachePurger::held() ); // 1.4.9：網站關掉「自動清除」。
		}

		// 1.1.0：執行前備份的說明（工作 ID）寫進稽核。
		$backup_note       = $approval_id > 0 ? self::$backup_note : '';
		self::$backup_note = '';
		// 1.4.0：依核准規則直接執行（或系統代為核准）的，稽核訊息開頭標出來。
		$rule_prefix = '' !== $rule_note ? $rule_note . __( '；', 'ys-mcp' ) : '';

		if ( is_wp_error( $result ) ) {
			$message = YSErrorSanitizer::clean( $result->get_error_message() );
			$note    = '' !== $purge_note ? sprintf( /* translators: %s: 補充說明 */ __( '（%s）', 'ys-mcp' ), $purge_note ) : '';
			YSAuditRepository::record( self::audit_base( $name, $arguments ) + [
				'result'      => YSAuditRepository::RESULT_ERROR,
				'error_code'  => (string) $result->get_error_code(),
				// 稽核訊息最多 500 字：錯誤訊息太長時截短，留位置寫清了哪些快取。
				'message'     => mb_substr( $rule_prefix . ( '' !== $backup_note ? sprintf( /* translators: 1: 說明 2: 補充 */ __( '%1$s（%2$s）', 'ys-mcp' ), $message, $backup_note ) : $message ), 0, max( 0, 500 - mb_strlen( $note ) ) ) . $note,
				'duration_ms' => $duration,
				'approval_id' => $approval_id,
			] );
			return YSProtocol::result( $id, YSProtocol::tool_error( $message, (string) $result->get_error_code(), self::error_details( $result ), [ 'approval_id' => $approval_id ] ) );
		}

		$success = $purge_note;
		if ( '' !== $backup_note ) {
			$success = $backup_note . ( '' !== $success ? ' ' . $success : '' );
		}
		// 1.2.0：部分失敗（status=partial_error：有些已經存了）照舊算成功，稽核註明。
		if ( 'partial_error' === ( self::as_array( $result )['status'] ?? null ) && self::status_error_applies( $name ) ) {
			$success = __( '工具回報部分失敗（status: partial_error，其餘已套用）', 'ys-mcp' ) . ( '' !== $success ? __( '；', 'ys-mcp' ) . $success : '' );
		}
		if ( '' !== $rule_note ) {
			$success = $rule_note . ( '' !== $success ? __( '；', 'ys-mcp' ) . $success : '' );
		}
		YSAuditRepository::record( self::audit_base( $name, $arguments ) + [
			'result'      => YSAuditRepository::RESULT_SUCCESS,
			'message'     => $success,
			'duration_ms' => $duration,
			'approval_id' => $approval_id,
		] );

		// SKILLS（0.3.0-beta.1）：區塊與 GreenShift、Blocksy 相關工具附 related_skills（只有名稱；有 skill-get 授權才附）。
		$result = YSSkillHints::attach( $name, $input, $result );

		// 回傳前再遮蔽一次秘密（第三方工具的結果也算）。
		$safe = YSSecretMasker::mask_value( $result );
		$text = is_string( $safe ) ? $safe : (string) wp_json_encode( $safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return YSProtocol::result( $id, YSProtocol::tool_result( $text, false, $safe ) );
	}

	/**
	 * 核准鎖：三個條件都成立就強制要核准——
	 * 1. 工具是破壞性；2. 綁定帳號依目前的核准規則不能自己核准（YSApprovalRules）；
	 * 3. 這筆授權不是管理員設的（grants.set_by 不是 admin；舊資料一律當 self）。
	 * 沒有代理情境（不該發生）時一律鎖住。
	 *
	 * @param string $name ability 名稱。
	 * @param string $risk 這一次的風險。
	 */
	public static function approval_locked( string $name, string $risk ): bool {
		if ( YSAbilityPolicy::RISK_DESTRUCTIVE !== $risk ) {
			return false;
		}
		$agent = YSRequestContext::agent();
		if ( ! is_array( $agent ) || (int) ( $agent['id'] ?? 0 ) <= 0 ) {
			return true;
		}
		if ( YSApprovalRules::can_self_approve( (int) $agent['user_id'] ) ) {
			return false;
		}
		return YSGrantRepository::SET_BY_ADMIN !== YSGrantRepository::set_by( (int) $agent['id'], $name );
	}

	/**
	 * 跑 ability 的動態政策（沒有就回 null）。回呼拋例外或回傳不對＝拒絕。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param mixed       $input   已驗證的輸入。
	 * @return array{risk:string,mode:string}|\WP_Error|null
	 */
	public static function dynamic_policy( \WP_Ability $ability, $input ) {
		$callback = YSAbilityPolicy::dynamic_policy( $ability );
		if ( null === $callback ) {
			return null;
		}
		try {
			$run = YSReadOnlyGuard::run( $callback, $input );
			$raw = $run['result'];
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：工具 ' . $ability->get_name() . ' 的授權判斷拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return new \WP_Error( 'policy_failed', __( '這個工具的授權判斷失敗，已拒絕。', 'ys-mcp' ) );
		}
		return YSAbilityPolicy::normalize_policy( $raw );
	}

	/**
	 * 1.2.0 審查 S4：重送時這次的輸入算破壞性（只限網站管理員核准），帶來的核准單卻不是只限網站管理員的單、核准的人也不是網站管理員
	 *（例：開單時目標是一般頁面、本人在「我的核准單」核准，之後目標變成全站區塊）：回拒絕的說明；沒問題回空字串。
	 * 只看這個代理、這個帳號、同一個工具與同一份輸入、已核准的單；其他情況交給 consume()／explain_failure() 照舊處理。
	 *
	 * @param int    $approval_id 核准單號。
	 * @param int    $agent_id    代理。
	 * @param int    $user_id     綁定帳號。
	 * @param string $name        ability 名稱。
	 * @param string $hash        輸入雜湊。
	 * @param string $escalation  這次判成破壞性的原因。
	 */
	private static function escalation_unapproved( int $approval_id, int $agent_id, int $user_id, string $name, string $hash, string $escalation ): string {
		$row = YSApprovalRepository::find( $approval_id );
		if ( ! is_array( $row ) || YSApprovalRepository::STATUS_APPROVED !== ( $row['status'] ?? '' )
			|| (int) ( $row['agent_id'] ?? 0 ) !== $agent_id || (int) ( $row['user_id'] ?? 0 ) !== $user_id
			|| (string) ( $row['ability'] ?? '' ) !== $name || ! hash_equals( (string) ( $row['input_hash'] ?? '' ), $hash ) ) {
			return '';
		}
		// 1.4.0 第四次審查 C：系統依「不用核准」代為核准的單（核准者記成綁定帳號本人）不能拿來執行升級成破壞性的呼叫，
		// 不管綁定帳號是不是網站管理員：升級的呼叫一定要有網站管理員親自核准。
		if ( YSApprovalPreview::by_rule( $row ) ) {
			return sprintf(
				/* translators: 1: 核准單號 2: 原因 3: 參數名稱 */
				__( '核准單 #%1$s 是系統依核准規則「不用核准」代為核准的，但這次要網站管理員親自核准（原因：%2$s），所以沒有執行、核准單也沒有消耗。請不帶 %3$s 用同樣的參數再呼叫一次開新的核准單，請網站管理員到 WordPress 後台「MCP 主控台 → 核准單」核准。', 'ys-mcp' ),
				$approval_id,
				$escalation,
				YSToolCatalog::APPROVAL_ARG
			);
		}
		if ( YSApprovalRules::admin_only_row( $row ) ) {
			return '';
		}
		$by = (int) ( $row['decided_by'] ?? 0 );
		if ( $by > 0 && user_can( $by, 'manage_options' ) ) {
			return '';
		}
		return sprintf(
			/* translators: 1: 核准單號 2: 原因 3: 參數名稱 */
			__( '核准單 #%1$s 開的時候不是只限網站管理員核准的單，但這次要網站管理員核准（原因：%2$s），所以沒有執行、核准單也沒有消耗。請不帶 %3$s 用同樣的參數再呼叫一次開新的核准單，請網站管理員到 WordPress 後台「MCP 主控台 → 核准單」核准。', 'ys-mcp' ),
			$approval_id,
			$escalation,
			YSToolCatalog::APPROVAL_ARG
		);
	}

	/**
	 * 1.2.0：依輸入升級後的風險（YSAbilityPolicy::risk_when）。唯讀防護下跑；回呼拋例外＝破壞性（只會更嚴）。
	 * 沒宣告回原本的風險。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param mixed       $input   已驗證的輸入。
	 * @param string      $risk    目前的風險。
	 */
	public static function raised_risk( \WP_Ability $ability, $input, string $risk ): string {
		return self::input_escalation( $ability, $input, $risk )['risk'];
	}

	/**
	 * 1.2.0：依輸入升級（YSAbilityPolicy::risk_when）：回升級後的風險，與這一次被判成破壞性的原因（沒有判成破壞性回空字串）。
	 * 原因不是空字串時這一次一定要核准，而且只有網站管理員能核准（審查 S4；本來就是破壞性的工具也一樣，例：改頁首的 update-page-settings）。
	 * 原因：Elementor 官方工具用內建規則的說明（例「operations 第 2 項是 delete（刪除元素）」「post_id 的目標 #12 是全站區塊（…header）」），
	 * 其他用工具宣告的 ys_risk_reason（1.6.0，沒有宣告用一般說法）。核准單會原樣給店家看，不寫程式裡的名稱。
	 * 唯讀防護下跑；回呼拋例外＝破壞性。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param mixed       $input   已驗證的輸入。
	 * @param string      $risk    目前的風險。
	 * @return array{risk: string, reason: string}
	 */
	public static function input_escalation( \WP_Ability $ability, $input, string $risk ): array {
		$callback = YSAbilityPolicy::risk_when( $ability );
		if ( null === $callback ) {
			return [ 'risk' => $risk, 'reason' => '' ];
		}
		$name = $ability->get_name();
		try {
			$run = YSReadOnlyGuard::run( $callback, $input );
			$raw = $run['result'];
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：工具 ' . $name . ' 的風險判斷拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return [ 'risk' => YSAbilityPolicy::RISK_DESTRUCTIVE, 'reason' => __( '沒辦法判斷這次會影響什麼', 'ys-mcp' ) ];
		}
		if ( YSAbilityPolicy::RISK_DESTRUCTIVE !== YSAbilityPolicy::strictest_risk( [ $raw ] ) ) {
			return [ 'risk' => YSAbilityPolicy::stricter_risk( $risk, $raw ), 'reason' => '' ];
		}
		$reason = YSElementorOfficial::is_official( $name ) && is_array( $input ) ? YSElementorOfficial::destructive_reason( $name, $input ) : $ability->get_meta_item( 'ys_risk_reason', '' );
		return [
			'risk'   => YSAbilityPolicy::RISK_DESTRUCTIVE,
			'reason' => is_string( $reason ) && '' !== trim( $reason ) ? trim( $reason ) : YSApprovalPreview::escalated(),
		];
	}

	/**
	 * 1.2.0：這個 ability 的結果要不要看頂層 status（error＝失敗、partial_error＝部分失敗）。
	 * 預設只看 elementor/（Elementor 把整批失敗包在成功的結果裡，見 Elementor 的 Bulk_Operations_Result）；
	 * 其他提供者的 status 可能是資料本身（例：工作狀態），不猜。filter ys_mcp_status_error_namespaces 可以加命名空間
	 * （以 / 結尾），只能加；本外掛自己的工具失敗一律回 WP_Error，不套這條。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function status_error_applies( string $name ): bool {
		if ( YSAbilityPolicy::is_own( $name ) ) {
			return false;
		}
		/**
		 * 結果頂層 status=error 要當成失敗的命名空間（以 / 結尾，例：acme/）。只能加，內建的 elementor/ 拿不掉。
		 *
		 * @param string[] $namespaces 命名空間清單。
		 */
		$list = array_merge( [ YSElementorOfficial::NS ], (array) apply_filters( 'ys_mcp_status_error_namespaces', [ YSElementorOfficial::NS ] ) );
		foreach ( $list as $ns ) {
			if ( is_string( $ns ) && '' !== $ns && '/' === substr( $ns, -1 ) && 0 === strpos( $name, $ns ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 1.2.0：工具回「成功」、但結果頂層 status=error：轉成 WP_Error（代碼 tool_reported_error），
	 * 訊息列出失敗的項目，details 帶每一項的 index、action、code、message。不適用或不是失敗回 null。
	 *
	 * @param string $name   ability 名稱。
	 * @param mixed  $result 工具的結果。
	 */
	public static function reported_failure( string $name, $result ): ?\WP_Error {
		// 審查 M4：結果是物件（stdClass、JsonSerializable）時一樣看頂層 status。
		$result = self::as_array( $result );
		if ( null === $result || 'error' !== ( $result['status'] ?? null ) || ! self::status_error_applies( $name ) ) {
			return null;
		}
		$details = [];
		$lines   = [];
		$rows    = self::as_array( $result['results'] ?? null );
		foreach ( null !== $rows ? array_values( $rows ) : [] as $row ) {
			$row = self::as_array( $row );
			if ( null === $row || 'ok' === ( $row['status'] ?? null ) ) {
				continue;
			}
			$item = [ 'kind' => 'tool_result' ];
			foreach ( [ 'index', 'action', 'code', 'message' ] as $key ) {
				if ( isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) ) {
					$item[ $key ] = is_string( $row[ $key ] ) ? mb_substr( $row[ $key ], 0, 300 ) : $row[ $key ];
				}
			}
			$details[] = $item;
			if ( count( $lines ) < 5 ) {
				$which = isset( $item['index'] ) ? sprintf( /* translators: %s: 第幾項 */ __( '第 %s 項', 'ys-mcp' ), (int) $item['index'] + 1 ) : __( '一項', 'ys-mcp' );
				if ( isset( $item['action'] ) ) {
					$which = sprintf( /* translators: 1: 第幾項 2: 做什麼 */ __( '%1$s（%2$s）', 'ys-mcp' ), $which, $item['action'] );
				}
				$lines[] = $which . YSI18n::colon() . ( isset( $item['code'] ) ? '[' . $item['code'] . '] ' : '' ) . (string) ( $item['message'] ?? '' );
			}
		}
		if ( count( $details ) > count( $lines ) ) {
			$lines[] = sprintf( /* translators: %s: 還有幾項 */ __( '還有 %s 項', 'ys-mcp' ), count( $details ) - count( $lines ) );
		}
		$message = YSAdminUi::sentences(
			[
				__( '工具回報這次的操作失敗（status: error），沒有成功套用任何變更。', 'ys-mcp' ),
				[] !== $lines ? sprintf( /* translators: %s: 失敗的項目 */ __( '%s。', 'ys-mcp' ), implode( __( '；', 'ys-mcp' ), $lines ) ) : '',
				__( '請照錯誤修正參數後再試；不要當成已經成功。', 'ys-mcp' ),
			]
		);
		return new \WP_Error( 'tool_reported_error', $message, [ 'details' => array_slice( $details, 0, 20 ) ] );
	}

	/**
	 * 結果（或其中一段）→ 陣列：陣列原樣、JsonSerializable 用 jsonSerialize()、其他物件取公開屬性；其他型別回 null。
	 *
	 * @param mixed $value 值。
	 * @return array<mixed>|null
	 */
	private static function as_array( $value ): ?array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( $value instanceof \JsonSerializable ) {
			try {
				$value = $value->jsonSerialize();
			} catch ( \Throwable $e ) {
				return null;
			}
			if ( is_array( $value ) ) {
				return $value;
			}
		}
		return is_object( $value ) ? get_object_vars( $value ) : null;
	}

	/**
	 * 條件核准（meta.ys_approval_when）：這一次是不是一定要核准。唯讀防護下跑；
	 * 回呼拋例外或回傳不是 false＝要核准（只會更嚴）。沒宣告回 false。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param mixed       $input   已驗證的輸入。
	 */
	public static function conditional_approval( \WP_Ability $ability, $input ): bool {
		return self::COND_NONE !== self::conditional_check( $ability, $input );
	}

	/**
	 * 1.4.0：條件核准的判斷結果分三種：COND_NONE（沒宣告或回 false：照授權）、COND_APPROVAL（回 false 以外：要核准）、
	 * COND_ERROR（回呼拋例外：判斷不出來，呼叫端 fail closed，照依輸入升級處理）。唯讀防護下跑。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param mixed       $input   已驗證的輸入。
	 */
	public static function conditional_check( \WP_Ability $ability, $input ): string {
		$callback = YSAbilityPolicy::approval_when( $ability );
		if ( null === $callback ) {
			return self::COND_NONE;
		}
		try {
			$run = YSReadOnlyGuard::run( $callback, $input );
			return false !== $run['result'] ? self::COND_APPROVAL : self::COND_NONE;
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：工具 ' . $ability->get_name() . ' 的核准條件判斷拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return self::COND_ERROR;
		}
	}

	/**
	 * 1.6.0：這次呼叫是不是只預覽、什麼都不寫（工具宣告 ys_preview_when）。永遠要核准的工具不算；判斷出錯當作不是。唯讀防護下跑。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param mixed       $input   已驗證的輸入。
	 */
	private static function preview_only( \WP_Ability $ability, $input ): bool {
		$callback = YSAbilityPolicy::is_always_approval( $ability ) ? null : YSAbilityPolicy::preview_when( $ability );
		if ( null === $callback ) {
			return false;
		}
		try {
			return true === YSReadOnlyGuard::run( $callback, $input )['result'];
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：工具 ' . $ability->get_name() . ' 判斷是不是只預覽時拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}
	}

	/**
	 * 核准關卡。回傳 int＝可以執行（消耗掉的核准單號）；回傳陣列＝已經回應（開單或拒絕）。
	 *
	 * @param mixed                $id        JSON-RPC id。
	 * @param \WP_Ability          $ability   ability。
	 * @param string               $risk      風險。
	 * @param mixed                $input      已正規化的輸入。
	 * @param array<string, mixed> $arguments  原始 arguments（稽核用）。
	 * @param string               $escalation 1.2.0：依輸入判成破壞性的原因（input_escalation()；空字串＝沒有）。有的話這張單只限網站管理員核准。
	 * @param bool                 $by_rule    1.4.0：核准規則「不用核准」而這一次要先備份：沒帶核准單號時由系統代為核准（rule_ticket()），
	 *                                         接著照帶了單號的流程（等備份、消耗）。
	 * @return int|array<string, mixed>
	 */
	private static function approval_gate( $id, \WP_Ability $ability, string $risk, $input, array $arguments, string $escalation = '', bool $by_rule = false ) {
		$name     = $ability->get_name();
		$agent_id = YSRequestContext::agent_id();
		$user_id  = YSRequestContext::user_id();
		try {
			$hash = YSCanonicalJson::hash( $input );
		} catch ( \LengthException $e ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, 'input_too_deep', self::too_deep_message() );
		}
		$raw_id = $arguments[ YSToolCatalog::APPROVAL_ARG ] ?? null;
		// 1.4.0：依核准規則「不用核准」走系統代為核准的這一路，開單失敗、備份還在跑或失敗的稽核也標出來。
		$rule_prefix = $by_rule ? YSApprovalRules::none_note() . __( '；', 'ys-mcp' ) : '';

		if ( $by_rule && ( null === $raw_id || '' === $raw_id ) ) {
			$ticket = self::rule_ticket( $ability, $risk, $input, $hash, $agent_id, $user_id );
			if ( is_wp_error( $ticket ) ) {
				return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, (string) $ticket->get_error_code(), $ticket->get_error_message(), 0, null, $rule_prefix );
			}
			$raw_id = $ticket;
		}

		if ( null !== $raw_id && '' !== $raw_id ) {
			$approval_id = ( is_int( $raw_id ) || ( is_string( $raw_id ) && ctype_digit( $raw_id ) ) ) ? (int) $raw_id : 0;
			// 1.4.0：系統代為核准的單（核准規則「不用核准」時開的），核准規則已經不是 none：這張單失效（拒絕掉），不消耗、不執行。
			$stale = $approval_id > 0 ? self::rule_ticket_stale( $approval_id, $agent_id, $user_id ) : '';
			if ( '' !== $stale ) {
				return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_DENIED, 'approval_invalid', $stale, $approval_id );
			}
			// 1.2.0 審查 S4：這次的輸入算破壞性，但核准單開的時候不是（例：開單後目標變成全站區塊），又不是網站管理員核准的：不消耗、不執行。
			$unlocked = $approval_id > 0 && '' !== $escalation ? self::escalation_unapproved( $approval_id, $agent_id, $user_id, $name, $hash, $escalation ) : '';
			if ( '' !== $unlocked ) {
				return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_DENIED, 'approval_invalid', $unlocked, $approval_id );
			}
			// 1.1.0：核准後要先備份資料庫的單，備份完成才消耗、執行（YSPreBackup；還在跑或失敗就擋下，核准單不消耗）。
			self::$backup_note = '';
			if ( $approval_id > 0 ) {
				$backup = YSPreBackup::gate( $approval_id, $agent_id, $user_id, $name, $hash );
				if ( is_wp_error( $backup ) ) {
					$running = 'approval_backup_running' === $backup->get_error_code();
					return self::fail( $id, $name, $arguments, $running ? YSAuditRepository::RESULT_PENDING : YSAuditRepository::RESULT_ERROR, (string) $backup->get_error_code(), $backup->get_error_message(), $approval_id, null, $rule_prefix );
				}
				self::$backup_note = $backup;
			}
			if ( $approval_id > 0 && YSApprovalRepository::consume( $approval_id, $agent_id, $user_id, $name, $hash ) ) {
				if ( '' === self::$backup_note ) {
					// gate() 讀到的還不是要備份的狀態（例如讀完才核准、核准時引用了最近的備份）：稽核照樣附上備份說明。
					self::$backup_note = YSPreBackup::audit_note( $approval_id );
				}
				return $approval_id;
			}
			self::$backup_note = '';
			// consume() 的條件含備份狀態：gate() 讀完之後才核准、備份還沒好或失敗的單在這裡說明，核准單不消耗。
			$blocked = $approval_id > 0 ? YSPreBackup::blocked( $approval_id, $agent_id, $user_id, $name, $hash ) : null;
			if ( null !== $blocked ) {
				$running = 'approval_backup_running' === $blocked->get_error_code();
				return self::fail( $id, $name, $arguments, $running ? YSAuditRepository::RESULT_PENDING : YSAuditRepository::RESULT_ERROR, (string) $blocked->get_error_code(), $blocked->get_error_message(), $approval_id, null, $rule_prefix );
			}
			$why = $approval_id > 0
				? YSApprovalRepository::explain_failure( $approval_id, $agent_id, $user_id, $name, $hash )
				: sprintf( /* translators: %s: 參數名稱 */ __( '%s 必須是核准單號（正整數）。', 'ys-mcp' ), YSToolCatalog::APPROVAL_ARG );
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_DENIED, 'approval_invalid', $why, $approval_id, null, $rule_prefix );
		}

		// 同一個請求還有效的單就沿用，不重複開。1.2.0：這次的輸入算破壞性、那張單開的時候不是（只限網站管理員的標記不在）就不沿用，開新的。
		$open = YSApprovalRepository::find_open( $agent_id, $user_id, $name, $hash );
		if ( $open && '' !== $escalation && ! YSApprovalRules::admin_only_row( $open ) ) {
			$open = null;
		}
		// 1.4.0：系統代為核准的單，核准規則已經不是 none：拒絕掉、不沿用，照現在的規則開新的。
		if ( $open && '' !== self::rule_ticket_stale( (int) $open['id'], $agent_id, $user_id ) ) {
			$open = null;
		}
		if ( $open ) {
			$open_id = (int) $open['id'];
			$text    = YSApprovalRepository::STATUS_APPROVED === $open['status']
				? sprintf( /* translators: 1: 核准單號 2: 參數名稱 */ __( '核准單 #%1$s 已經核准了。請用完全相同的參數再呼叫一次，並加上 %2$s: %1$s。', 'ys-mcp' ), $open_id, YSToolCatalog::APPROVAL_ARG )
				: sprintf( /* translators: 1: 核准單號 2: 有效到什麼時候 3: 參數名稱 */ __( '同樣的請求已經有核准單 #%1$s 在等管理員核准（%2$s 前有效）。核准後用完全相同的參數再呼叫一次，並加上 %3$s: %1$s。', 'ys-mcp' ), $open_id, self::local_time( (string) $open['expires_at'] ), YSToolCatalog::APPROVAL_ARG );
			YSAuditRepository::record( self::audit_base( $name, $arguments ) + [
				'result'      => YSAuditRepository::RESULT_PENDING,
				'error_code'  => 'approval_open',
				'message'     => $text,
				'approval_id' => $open_id,
			] );
			return YSProtocol::result( $id, YSProtocol::tool_error( $text, 'approval_open', [], [ 'approval_id' => $open_id ] ) );
		}

		if ( YSApprovalRepository::count_pending_for_agent( $agent_id ) >= YSApprovalRepository::MAX_PENDING_PER_AGENT ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_DENIED, 'approval_queue_full', sprintf( /* translators: %s: 上限幾張 */ __( '這個代理待核准的單太多了（上限 %s 張），請管理員先到「MCP 主控台 → 核准單」處理。', 'ys-mcp' ), YSApprovalRepository::MAX_PENDING_PER_AGENT ) );
		}

		// 核准頁要看得到完整內容（遮蔽過秘密、不截斷；請求本身已限制 1 MB）。
		$preview = self::approval_preview( $input );
		if ( '' === $preview['text'] ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, 'approval_preview_failed', __( '無法產生核准單的內容預覽（輸入裡可能有無法轉成 JSON 的資料），沒有建立核准單。', 'ys-mcp' ) );
		}
		// 人看得懂的預覽（工具包提供；只准讀，失敗也照樣開單）。1.1.0：破壞性操作加一列資料庫備份的說明。
		$plan   = YSPreBackup::plan( $ability, $risk );
		$human  = YSApprovalPreview::build( $ability, $input, $plan['note'], $escalation );
		if ( isset( $human['stop'] ) ) { // 1.6.0：工具寫不出核准的人看得懂的內容（還沒讀過表單）：不開單，請 AI 先做完那一步。
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, (string) $human['stop']->get_error_code(), $human['stop']->get_error_message() );
		}
		$ttl    = (int) YSSettings::get( 'approval_ttl_hours' );
		$new_id = YSApprovalRepository::create(
			[
				'agent_id'        => $agent_id,
				'user_id'         => $user_id,
				'ability'         => $name,
				'risk'            => $risk,
				'input_hash'      => $hash,
				'input_preview'   => $preview['text'],
				'preview_summary' => $human['summary'],
				'preview_alert'   => $human['alert'],
				'human_preview'   => $human['json'],
				'backup_state'    => $plan['required'] ? YSApprovalRepository::BACKUP_REQUIRED : '',
			],
			$ttl
		);
		if ( $new_id <= 0 ) {
			return self::fail( $id, $name, $arguments, YSAuditRepository::RESULT_ERROR, 'approval_create_failed', __( '核准單寫入資料庫失敗，這次沒有建單、也沒有執行。再送一次同樣的呼叫會重新建立核准單。', 'ys-mcp' ) );
		}
		$row  = YSApprovalRepository::find( $new_id );
		$text = YSAdminUi::sentences(
			[
				sprintf( /* translators: 1: 核准單號 2: 有效到什麼時候 */ __( '這個操作需要核准，已送出核准單 #%1$s（%2$s 前有效）。', 'ys-mcp' ), $new_id, self::local_time( (string) ( $row['expires_at'] ?? '' ) ) ),
				'' !== $escalation ? sprintf( /* translators: %s: 原因 */ __( '原因：%s。', 'ys-mcp' ), $escalation ) : '',
				'' === $escalation && YSApprovalRules::can_self_approve_ability( (int) $user_id, (string) $name )
					? sprintf( /* translators: %s: 核准的地方（含引號） */ __( '請告訴使用者：到 WordPress 後台%s核准。', 'ys-mcp' ), \YangSheep\MCP\Admin\YSApprovalRoute::place( (int) $user_id ) )
					: __( '這張單只有網站管理員能核准，請告訴使用者：請網站管理員到 WordPress 後台「MCP 主控台 → 核准單」核准（不是網站管理員的人在「我的核准單」只能拒絕）。', 'ys-mcp' ),
				sprintf( /* translators: 1: 參數名稱 2: 核准單號 */ __( '核准後用完全相同的參數再呼叫一次，並加上 %1$s: %2$s。', 'ys-mcp' ), YSToolCatalog::APPROVAL_ARG, $new_id ),
				$plan['required'] ? __( '核准後網站會先用 UpdraftPlus 備份資料庫，備份完成才執行；重送時備份還在跑會回 approval_backup_running，稍等再用同樣參數重送。', 'ys-mcp' ) : '',
			]
		);
		YSAuditRepository::record( self::audit_base( $name, $arguments ) + [
			'result'      => YSAuditRepository::RESULT_PENDING,
			'error_code'  => 'approval_required',
			'message'     => sprintf( /* translators: %s: 核准單號 */ __( '已建立核准單 #%s', 'ys-mcp' ), $new_id ),
			'approval_id' => $new_id,
		] );
		return YSProtocol::result( $id, YSProtocol::tool_error( $text, 'approval_required', [], [ 'approval_id' => $new_id ] ) );
	}

	/**
	 * 1.4.0：核准規則「不用核准（直接執行）」、這一次又要先備份資料庫：由系統代為核准一張單（decided_by＝綁定帳號），
	 * 核准會觸發 ys_mcp_approval_approved 開始備份（YSPreBackup::on_approved）。回核准單號，呼叫端接著等備份、消耗。
	 * 同一個請求已經有核准過的單就沿用；有待核准、要備份的單（例如規則改成不用核准之前開的）就代為核准它；其他情況開新的。
	 * 只限網站管理員的單（永遠要核准、依輸入判成破壞性）不會走到這裡（rule_outcome() 已經排除），這裡再擋一次。
	 *
	 * @param \WP_Ability $ability  ability。
	 * @param string      $risk     這一次的風險。
	 * @param mixed       $input    已正規化的輸入。
	 * @param string      $hash     輸入雜湊。
	 * @param int         $agent_id 代理。
	 * @param int         $user_id  綁定帳號。
	 * @return int|\WP_Error
	 */
	private static function rule_ticket( \WP_Ability $ability, string $risk, $input, string $hash, int $agent_id, int $user_id ) {
		$name = $ability->get_name();
		$ttl  = (int) YSSettings::get( 'approval_ttl_hours' );
		$open = YSApprovalRepository::find_open( $agent_id, $user_id, $name, $hash );
		if ( $open && ! YSApprovalRules::admin_only_row( $open ) ) {
			$open_id = (int) $open['id'];
			if ( YSApprovalRepository::STATUS_APPROVED === (string) $open['status'] ) {
				return $open_id;
			}
			// 待核准、要備份的單（規則改成不用核准之前開的）：先標成系統代為核准（規則改掉就失效，rule_ticket_stale()），再核准。
			// 記號寫不進去就不核准（代核單在記號寫進去之前絕不核准，也就不會執行）；核准失敗就把記號拿掉（之後由人親自核准的照一般單處理）。
			if ( YSApprovalRepository::BACKUP_REQUIRED === (string) ( $open['backup_state'] ?? '' ) ) {
				if ( ! YSApprovalRepository::mark_by_rule( $open_id ) ) {
					return new \WP_Error( 'approval_create_failed', self::mark_failed( $open_id ) );
				}
				if ( YSApprovalRepository::approve( $open_id, $user_id, $ttl ) ) {
					return $open_id;
				}
				YSApprovalRepository::unmark_by_rule( $open_id );
				return new \WP_Error( 'approval_create_failed', self::approve_failed( $open_id ) );
			}
		}
		if ( YSApprovalRepository::count_pending_for_agent( $agent_id ) >= YSApprovalRepository::MAX_PENDING_PER_AGENT ) {
			return new \WP_Error( 'approval_queue_full', sprintf( /* translators: %s: 上限幾張 */ __( '這個代理待核准的單太多了（上限 %s 張），請先處理核准單。', 'ys-mcp' ), YSApprovalRepository::MAX_PENDING_PER_AGENT ) );
		}
		$preview = self::approval_preview( $input );
		if ( '' === $preview['text'] ) {
			return new \WP_Error( 'approval_preview_failed', __( '無法產生核准單的內容預覽（輸入裡可能有無法轉成 JSON 的資料），沒有先備份、也沒有執行。', 'ys-mcp' ) );
		}
		$human  = YSApprovalPreview::build( $ability, $input, YSPreBackup::NOTE_BY_RULE );
		if ( isset( $human['stop'] ) ) {
			return $human['stop'];
		}
		$new_id = YSApprovalRepository::create(
			[
				'agent_id'        => $agent_id,
				'user_id'         => $user_id,
				'ability'         => $name,
				'risk'            => $risk,
				'input_hash'      => $hash,
				'input_preview'   => $preview['text'],
				'preview_summary' => $human['summary'],
				'preview_alert'   => $human['alert'],
				'human_preview'   => YSApprovalPreview::with_by_rule( $human['json'] ),
				'backup_state'    => YSApprovalRepository::BACKUP_REQUIRED,
			],
			$ttl
		);
		if ( $new_id <= 0 ) {
			return new \WP_Error( 'approval_create_failed', __( '要先備份資料庫，但建立核准單時寫不進資料庫，沒有建單、也沒有執行。再送一次同樣的呼叫會重新建立核准單。', 'ys-mcp' ) );
		}
		// 讀回確認記號在才核准（代核單在記號寫進去之前絕不核准）；核准失敗就把記號拿掉，單留著待核准（由人親自核准的照一般單處理）。
		$created = YSApprovalRepository::find( $new_id );
		if ( ! is_array( $created ) || ! YSApprovalPreview::by_rule( $created ) ) {
			return new \WP_Error( 'approval_create_failed', self::mark_failed( $new_id ) );
		}
		if ( ! YSApprovalRepository::approve( $new_id, $user_id, $ttl ) ) {
			YSApprovalRepository::unmark_by_rule( $new_id );
			return new \WP_Error( 'approval_create_failed', self::approve_failed( $new_id ) );
		}
		return $new_id;
	}

	/**
	 * 代核單的記號寫不進資料庫時回給 AI 的訊息。
	 *
	 * @param int $approval_id 核准單號。
	 */
	private static function mark_failed( int $approval_id ): string {
		/* translators: %s: 核准單號 */
		return sprintf( __( '要先備份資料庫，但核准單 #%s 標不上「系統依核准規則代為核准」（記號寫不進資料庫），沒有核准、也沒有執行。再送一次同樣的呼叫會再標一次；一直標不上請網站管理員檢查資料庫，或到核准頁親自核准這張單。', 'ys-mcp' ), $approval_id );
	}

	/**
	 * 系統代為核准寫不進資料庫時回給 AI 的訊息。
	 *
	 * @param int $approval_id 核准單號。
	 */
	private static function approve_failed( int $approval_id ): string {
		/* translators: %s: 核准單號 */
		return sprintf( __( '要先備份資料庫，但系統代為核准核准單 #%s 時寫不進資料庫，沒有執行，這張單還在等核准。再送一次同樣的呼叫會再核准一次；一直失敗請網站管理員檢查資料庫，或到核准頁親自核准這張單。', 'ys-mcp' ), $approval_id );
	}

	/**
	 * 1.4.0：系統代為核准的單（rule_ticket() 開的、標了 YSApprovalPreview::BY_RULE_KEY）只在綁定帳號的核准規則仍是 none 時有效。
	 * 規則改掉了：還沒用的這張單拒絕掉（失效、之後不會被沿用），回給 AI 的說明；其他情況（不是系統代核的、規則仍是 none、
	 * 不是這個代理的單、已經用過或過期）回空字串，照原本的流程處理。
	 *
	 * @param int $approval_id 核准單號。
	 * @param int $agent_id    這次呼叫的代理。
	 * @param int $user_id     這次呼叫的綁定帳號。
	 */
	private static function rule_ticket_stale( int $approval_id, int $agent_id, int $user_id ): string {
		$row = YSApprovalRepository::find( $approval_id );
		if ( ! is_array( $row ) || (int) $row['agent_id'] !== $agent_id || ! YSApprovalPreview::by_rule( $row ) ) {
			return '';
		}
		if ( YSApprovalRepository::STATUS_APPROVED !== (string) $row['status'] || YSApprovalRules::skips_approval( $user_id ) ) {
			return '';
		}
		YSApprovalRepository::reject( $approval_id, 0, __( '核准規則已經不是「不用核准」，系統代為核准的單失效', 'ys-mcp' ) );
		return sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 是依核准規則「不用核准」由系統代為核准的；這個帳號的核准規則已經改了，這張單失效、沒有執行。請用同樣的參數重新呼叫（照現在的規則處理，需要核准時會開新的核准單）。', 'ys-mcp' ), $approval_id );
	}

	/**
	 * 核准單的內容預覽：完整輸入、秘密遮蔽、不截斷。
	 * 遮蔽器走不完（太深、節點太多）的部分會整段遮蔽，這時 complete=false，文字開頭加 PREVIEW_INCOMPLETE 標記，
	 * 後台核准頁看到標記會醒目提示「內容不完整」。
	 * 預覽裡只要有任何遮蔽值（秘密、看起來是序列化但解不開的字串、AI 自己送來的遮蔽字串），masked=true，
	 * 再加 PREVIEW_MASKED 標記，核准頁同樣紅色提示「內容有遮蔽」。轉 JSON 失敗回空字串（呼叫端不開單）。
	 *
	 * @param mixed $input 已正規化的輸入。
	 * @return array{text:string,complete:bool,masked:bool}
	 */
	public static function approval_preview( $input ): array {
		$masked_value = YSSecretMasker::mask_value( $input );
		$complete     = ! YSSecretMasker::last_walk_incomplete();
		$masked       = YSSecretMasker::holds_mask( $masked_value );
		$json         = wp_json_encode( $masked_value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( ! is_string( $json ) || '' === $json ) {
			return [ 'text' => '', 'complete' => false, 'masked' => $masked ];
		}
		$head = ( $complete ? '' : YSApprovalRepository::PREVIEW_INCOMPLETE . "\n" ) . ( $masked ? YSApprovalRepository::PREVIEW_MASKED . "\n" : '' );
		return [
			'text'     => $head . $json,
			'complete' => $complete,
			'masked'   => $masked,
		];
	}

	/**
	 * 內容會送到顧客手上（寄信或顧客看得到）的工具：輸入裡有任何遮蔽值就拒絕，不開單也不執行。
	 * 遮蔽的那段管理員在核准頁看不到，不能讓看不到的內容寄給顧客。
	 * 工具在 meta 宣告 ys_customer_facing=true（本外掛工具包用定義的 customer_facing）。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param mixed       $input   已正規化的輸入。
	 * @return true|\WP_Error
	 */
	public static function customer_content_check( \WP_Ability $ability, $input ) {
		if ( ! YSAbilityPolicy::is_customer_facing( $ability ) ) {
			return true;
		}
		$preview = self::approval_preview( $input );
		if ( ! $preview['masked'] ) {
			return true;
		}
		return new \WP_Error(
			'masked_customer_content',
			__( '這個工具的內容會寄給顧客或讓顧客看到，但輸入裡有會被遮蔽的部分（像密碼、金鑰、權杖的欄位，看起來是序列化資料卻解不開的字串，或遮蔽字串本身），管理員核准時看不到，所以不收、沒有建立核准單。請改成純文字、不要放秘密再送。', 'ys-mcp' )
		);
	}

	/**
	 * 一般性的能力檢查（不帶物件）：和 tools/list 同一個判斷（YSAbilityPolicy::user_can_list）。
	 * 本外掛的工具看 meta.ys_capability；第三方的只看 meta 有宣告的 ys_capability（沒宣告就放行），
	 * 不用空輸入呼叫它的 permission_callback（逐物件的檢查在後面用真實輸入做）。
	 *
	 * @param \WP_Ability $ability ability。
	 * @return true|\WP_Error
	 */
	public static function general_permission( \WP_Ability $ability ) {
		if ( YSAbilityPolicy::user_can_list( $ability ) ) {
			return true;
		}
		$cap = YSAbilityPolicy::general_capability( $ability );
		return new \WP_Error(
			'forbidden',
			'' !== $cap
				? sprintf( /* translators: %s: 權限代碼 */ __( '綁定的 WordPress 帳號沒有使用這個工具需要的權限（%s）。', 'ys-mcp' ), $cap )
				: __( '綁定的 WordPress 帳號沒有使用這個工具的權限。', 'ys-mcp' )
		);
	}

	/**
	 * 1.6.0：執行工具；YS CART 的讀取工具中間有查詢失敗時，結果多一個說明（YSCartReadWatch）。其他工具照原樣執行。
	 *
	 * @param string   $name   ability 名稱。
	 * @param bool     $writes 這一次會不會寫入。
	 * @param callable $run    執行。
	 * @return mixed 工具的結果。
	 */
	public static function run_watched( string $name, bool $writes, callable $run ) {
		return ! $writes && YSCartReadWatch::covers( $name ) ? YSCartReadWatch::run( $run ) : $run();
	}

	/**
	 * 核准前驗證：呼叫 ability 宣告的驗證回呼（meta.ys_validate）。沒宣告回 true。
	 * 在唯讀防護下執行（寫入的 SQL 一律被擋）；回呼丟例外時一律當成不通過（不開單、不執行）。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param mixed       $input   已正規化、驗證過 schema 的輸入。
	 * @return true|\WP_Error
	 */
	public static function pre_validate( \WP_Ability $ability, $input ) {
		$callback = YSAbilityPolicy::validator( $ability );
		if ( null === $callback ) {
			return true;
		}
		try {
			$run    = YSReadOnlyGuard::run( $callback, $input );
			$result = $run['result'];
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：工具 ' . $ability->get_name() . ' 的核准前驗證拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return new \WP_Error( 'validation_exception', __( '檢查輸入時發生未預期的錯誤，沒有執行。', 'ys-mcp' ) );
		}
		if ( true === $result ) {
			return true;
		}
		if ( is_wp_error( $result ) ) {
			return '' !== $result->get_error_message() ? $result : new \WP_Error( $result->get_error_code(), __( '輸入沒有通過檢查。', 'ys-mcp' ) );
		}
		return new \WP_Error( 'invalid_input', __( '輸入沒有通過檢查。', 'ys-mcp' ) );
	}

	/**
	 * 0.3.0-beta.10：第三方非唯讀 ability 的輸入嚴格檢查（YSHtmlGuard::check_value，沒有舊值、不吃允許原始 HTML）。
	 * 本外掛的工具各自在驗證回呼裡跟舊值比；唯讀的工具不寫入，不查。
	 * 0.3.0-beta.12：最外層的參數（第 1 層）不管鍵名都看危險網址（url_depth 1）：不知道第三方 ability 怎麼用 title、label 這類參數
	 * （可能存成 meta 被區塊綁定放進網址），沒有純文字路徑；更裡層照舊用純文字鍵排除。
	 *
	 * @param string $name  ability 名稱。
	 * @param string $risk  風險。
	 * @param mixed  $input 已正規化的輸入。
	 * @return true|\WP_Error
	 */
	public static function foreign_html_check( string $name, string $risk, $input ) {
		if ( YSAbilityPolicy::is_own( $name ) || YSAbilityPolicy::RISK_READ === $risk || null === $input ) {
			return true;
		}
		$check = YSHtmlGuard::check_value( $input, null, 'arguments', false, 1 );
		return is_wp_error( $check ) ? $check : true;
	}

	/** 輸入太深時給 AI 的訊息。 */
	private static function too_deep_message(): string {
		return sprintf( /* translators: %s: 幾層 */ __( '輸入的巢狀層數超過 %s 層，無法安全比對核准內容，已拒絕（沒有建立核准單）。請把參數攤平或拆成幾次呼叫。', 'ys-mcp' ), YSCanonicalJson::MAX_DEPTH );
	}

	/**
	 * 工具不在授權清單（或沒註冊）。存在但沒授權→工具錯誤；完全不存在→-32602。都寫稽核。
	 *
	 * @param mixed                $id        JSON-RPC id。
	 * @param string               $tool_name MCP 工具名。
	 * @param array<string, mixed> $arguments arguments。
	 * @return array<string, mixed>
	 */
	private static function not_granted( $id, string $tool_name, array $arguments ): array {
		$guess   = (string) preg_replace( '/__/', '/', $tool_name, 1 );
		$ability = function_exists( 'wp_get_ability' ) && preg_match( '/^[a-z0-9-]+\/[a-z0-9-]+$/', $guess ) ? wp_get_ability( $guess ) : null;
		if ( $ability instanceof \WP_Ability ) {
			// 0.4.0-beta.1：封鎖的（mcp-adapter/…）講清楚是封鎖，不叫人去改存取政策或勾授權（改了也用不了）；授權表裡的舊授權照樣叫不到。
			if ( YSAbilityPolicy::is_blocked( $guess ) ) {
				$message = YSAbilityPolicy::is_mcp_private( $guess )
					// 0.4.0-beta.1：提供者宣告不給 MCP 用（meta.mcp.public=false），照宣告不列、不能授權；已存的授權也叫不到。
					? sprintf( /* translators: %s: 工具名稱 */ __( '工具 %s 的提供者宣告不開放給 MCP 使用（meta.mcp.public=false），YS MCP 照宣告不列出、也不能授權。請改用 tools/list 列出的工具。', 'ys-mcp' ), $tool_name )
					: sprintf( /* translators: %s: 工具名稱 */ __( '工具 %s 已被 YS MCP 封鎖，不能使用、也不能授權（例如 mcp-adapter/ 開頭的工具能代為執行任何 ability，會繞過 YS MCP 逐工具的授權與核准）。請改用 tools/list 列出的工具。', 'ys-mcp' ), $tool_name );
				return self::fail( $id, $guess, $arguments, YSAuditRepository::RESULT_DENIED, 'not_granted', $message );
			}
			// 有授權、但被存取政策拿掉（0.2.0-beta.2）：帳號不在政策，或工具超出權限上限。代理與授權都還在，政策放寬就恢復。
			if ( isset( YSRequestContext::raw_grants()[ $guess ] ) ) {
				$code = YSAccessPolicy::deny_code( YSRequestContext::user_id(), $guess );
				if ( YSAccessPolicy::DENY_USER === $code ) {
					$message = sprintf( /* translators: %s: 代理名稱 */ __( '這個連線（代理「%s」）綁定的 WordPress 帳號目前不在 MCP 存取政策裡，暫時不能用任何工具。請告訴使用者：網站管理員可以在 WordPress 後台「YS 工具箱 → MCP 系統設定 → 存取政策」允許這個帳號或他的角色。', 'ys-mcp' ), YSRequestContext::agent_name() );
					return self::fail( $id, $guess, $arguments, YSAuditRepository::RESULT_DENIED, $code, $message );
				}
				if ( YSAccessPolicy::DENY_TOOL === $code ) {
					$message = sprintf( /* translators: %s: 工具名稱 */ __( '工具 %s 超出這個連線綁定帳號的權限上限，已拒絕。請告訴使用者：網站管理員可以在 WordPress 後台「YS 工具箱 → MCP 系統設定 → 存取政策」調整這個帳號或角色的權限上限。', 'ys-mcp' ), $tool_name );
					return self::fail( $id, $guess, $arguments, YSAuditRepository::RESULT_DENIED, $code, $message );
				}
			}
			$message = sprintf( /* translators: 1: 代理名稱 2: 工具名稱 */ __( '這個連線（代理「%1$s」）沒有被授權使用工具 %2$s。請告訴使用者：可以在 WordPress 後台「連線 AI 助理 → 我的連線」（或管理員在「YS 工具箱 → MCP 系統設定 → 全站連線」）替這個代理勾選授權。', 'ys-mcp' ), YSRequestContext::agent_name(), $tool_name );
			return self::fail( $id, $guess, $arguments, YSAuditRepository::RESULT_DENIED, 'not_granted', $message );
		}
		YSAuditRepository::record( self::audit_base( mb_substr( $tool_name, 0, 191 ), $arguments ) + [
			'result'     => YSAuditRepository::RESULT_DENIED,
			'error_code' => 'unknown_tool',
			'message'    => __( '工具不存在', 'ys-mcp' ),
		] );
		return YSProtocol::error( $id, YSProtocol::INVALID_PARAMS, "沒有這個工具：{$tool_name}。請先用 tools/list 取得這個連線可以用的工具。" );
	}

	/**
	 * 回工具錯誤並寫稽核。
	 *
	 * @param mixed                $id          JSON-RPC id。
	 * @param string               $ability     ability 名稱。
	 * @param array<string, mixed> $arguments   arguments。
	 * @param string               $result      稽核結果。
	 * @param string               $code        錯誤代碼。
	 * @param string               $message     給 AI 的訊息。
	 * @param int                  $approval_id 相關核准單。
	 * @param mixed                $details      WP_Error 或 details 來源（error_details()）。
	 * @param string               $audit_prefix 1.4.0：只加在稽核訊息前面的說明（例：依核准規則不用核准；給 AI 的訊息不變）。
	 * @return array<string, mixed>
	 */
	private static function fail( $id, string $ability, array $arguments, string $result, string $code, string $message, int $approval_id = 0, $details = null, string $audit_prefix = '' ): array {
		$message = YSErrorSanitizer::clean( $message );
		YSAuditRepository::record( self::audit_base( $ability, $arguments ) + [
			'result'      => $result,
			'error_code'  => $code,
			'message'     => $audit_prefix . $message,
			'approval_id' => $approval_id,
		] );
		return YSProtocol::result( $id, YSProtocol::tool_error( $message, $code, self::error_details( $details ), [ 'approval_id' => $approval_id ] ) );
	}

	/**
	 * 0.3.0-beta.10：從 WP_Error 的 data 取出 details（錯誤回應的 structuredContent.details）並清理。
	 *
	 * 只認 data['details'] 是清單、每項是物件；每項只留鍵名是小寫英數底線（最多 32 字）的純量值，最多 8 個鍵，
	 * 字串過 YSErrorSanitizer（拿掉 HTML、資料庫錯誤、主機路徑）並截到 200 字，再整個遮蔽秘密；最多 20 項。
	 * 第三方工具的 WP_Error data 也一樣處理（其他鍵不回傳）。
	 *
	 * @param mixed $source WP_Error、data 陣列或 null。
	 * @return array<int, array<string, mixed>>
	 */
	public static function error_details( $source ): array {
		$data = $source instanceof \WP_Error ? $source->get_error_data() : $source;
		if ( ! is_array( $data ) || ! isset( $data['details'] ) || ! is_array( $data['details'] ) ) {
			return [];
		}
		$out = [];
		foreach ( array_values( $data['details'] ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$clean = [];
			foreach ( $item as $k => $v ) {
				if ( ! is_string( $k ) || ! preg_match( '/^[a-z][a-z0-9_]{0,31}$/', $k ) ) {
					continue;
				}
				if ( is_string( $v ) ) {
					$clean[ $k ] = mb_substr( YSErrorSanitizer::clean( $v ), 0, 200 );
				} elseif ( is_int( $v ) || is_float( $v ) || is_bool( $v ) ) {
					$clean[ $k ] = $v;
				}
				if ( count( $clean ) >= 8 ) {
					break;
				}
			}
			if ( [] !== $clean ) {
				$out[] = $clean;
			}
			if ( count( $out ) >= 20 ) {
				break;
			}
		}
		$masked = YSSecretMasker::mask_value( $out );
		return is_array( $masked ) ? array_values( $masked ) : [];
	}

	/**
	 * 稽核共同欄位。
	 *
	 * @param string               $ability   ability 名稱。
	 * @param array<string, mixed> $arguments arguments（會被遮蔽後存摘要）。
	 * @return array<string, mixed>
	 */
	private static function audit_base( string $ability, array $arguments ): array {
		return [
			'agent_id' => YSRequestContext::agent_id(),
			'user_id'  => YSRequestContext::user_id(),
			'ability'  => $ability,
			'ip'       => YSRequestContext::ip(),
			'input'    => $arguments,
		];
	}

	/**
	 * UTC 時間轉成網站時區的顯示字串。
	 *
	 * @param string $utc UTC 時間。
	 */
	private static function local_time( string $utc ): string {
		if ( '' === $utc ) {
			return '';
		}
		return get_date_from_gmt( $utc, 'Y-m-d H:i' );
	}
}
