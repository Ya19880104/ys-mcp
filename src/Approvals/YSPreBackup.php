<?php
/**
 * 破壞性操作的執行前備份（1.1.0）：核准後、真正執行前，先用 UpdraftPlus 備份資料庫，完成了才執行
 *
 * 哪些單要備份（needs()）：MCP 系統設定「執行破壞性操作前，先用 UpdraftPlus 備份資料庫」打開、UpdraftPlus 啟用，
 * 而且工具這一次是破壞性（destructive）或在「永遠要核准」清單裡。「永遠要核准」但不是破壞性的，1.7.0 起可以另外關掉
 * （設定「永遠要核准、但不是破壞性的操作，也先備份」，預設打開）；破壞性的不看這個設定。建單時 backup_state 記 required，核准單預覽加一列
 * 「核准後會先備份資料庫（UpdraftPlus），完成後才執行。」；沒有 UpdraftPlus 的破壞性操作改寫「建議核准前先備份資料庫。」，
 * 改設定這種寫得出原來的值、改得回去的（工具定義的 reversible）不寫（1.5.0）。
 *
 * 時間策略（為什麼這樣排）：
 * 1. 人按核准時（ys_mcp_approval_approved）就開始：同一段時間內已經有成功的資料庫備份（引用時間，預設 10 分鐘）就引用它，
 *    有本外掛派的備份正在跑就等它，UpdraftPlus 自己有含資料庫的備份正在跑就追蹤那一個，都沒有才派新的。
 *    備份在背景的 WP-Cron 行程裡跑（YSUpdraftJobs），不佔核准的請求。
 *    人核准到 AI 重送通常有一段時間，備份在這段時間裡跑，AI 重送時多半已經好了。
 *    開始備份要先拿一把資料庫鎖（同一時間只有一個請求在決定要不要派工）；拿不到就回目前的狀態、不派工，下次重送再試。
 * 2. AI 帶核准單號重送時（YSToolCaller 在消耗核准單之前叫 gate()）：備份好了就放行，稽核寫工作 ID；
 *    還在跑就在這個請求裡每 2 秒看一次、最多等 20 秒（ys_mcp_pre_backup_wait_seconds 可調 0～25，留給客戶端的逾時），
 *    還沒好就回 approval_backup_running，核准單不消耗，AI 稍後用同樣參數重送。
 *    gate() 讀核准單前先叫讀寫分離的 drop-in 走主庫（YSDbLock::route_to_primary），不讀到副本上延遲的狀態。
 *    gate() 讀到的是「待核准」時不擋（交給 consume() 說明），但 consume() 的條件含備份狀態：讀完之後人才按核准的話，
 *    備份狀態已經是 required／running，消耗不了，blocked() 回 approval_backup_running，不會沒備份就執行。
 * 3. 備份失敗或逾時（設定的分鐘數）就不執行：核准單標 failed、寫原因，AI 重送會拿到 approval_backup_failed；
 *    人在核准單按「重試備份」重新開始。重試時如果失敗的那次其實後來完成了，會被當成「最近的備份」引用。
 * 4. 執行時再看一次備份還算不算數（still_valid）：引用來的（reused）要在設定的引用時間內，從執行當下往回算，0＝一律重新備份；
 *    為這張單新做的（done）在 max(引用時間, 60 分鐘) 內都算。不算數就重新備份一次。
 * 5. 沒走核准 action 的單（例如資料直接改成 approved）在重送時才開始；UpdraftPlus 中途被停用就標失敗並說明；
 *    設定被關掉就不再備份（稽核記「設定已關閉」），讓卡住的單可以照常執行。
 * 6. 升級到 1.1.0 之前就建立的核准單沒有備份狀態（backup_state 是空的），升級後才核准也不會先備份。
 * 7. 1.4.0：核准規則「不用核准（直接執行）」的帳號不開單給人核准，但要先備份的呼叫照樣備份：YSToolCaller 建一張 required 的單、
 *    由系統代為核准（decided_by＝本人，照樣觸發 ys_mcp_approval_approved 開始備份），接著走上面第 2 步（gate() 最多等 20 秒），
 *    備份還沒好就回 approval_backup_running 與單號，AI 稍後重送。
 *
 * @package YangSheep\MCP\Approvals
 */

namespace YangSheep\MCP\Approvals;

use YangSheep\MCP\Database\YSDbLock;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftEnv;
use YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftJobs;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSPreBackup {

	/** 核准單預覽：會先備份。 */
	public const NOTE_WILL_BACKUP = '核准後會先備份資料庫（UpdraftPlus），完成後才執行。';

	/** 核准單預覽：沒有 UpdraftPlus（或設定關閉）的破壞性操作。 */
	public const NOTE_SUGGEST = '建議核准前先備份資料庫。';

	/**
	 * 1.4.0：核准規則「不用核准（直接執行）」的帳號，這一次要先備份：系統代為核准（核准就開始備份），備份完成才執行
	 *（YSToolCaller::rule_ticket）。這張單的預覽寫這句。
	 */
	public const NOTE_BY_RULE = '依核准規則不用核准：系統已代為核准，先備份資料庫（UpdraftPlus），完成後才執行。';

	/** 預覽列的標題。 */
	public const ROW_LABEL = '資料庫備份';

	/** ROW_LABEL 的翻譯（1.8.0）。 */
	public static function row_label(): string {
		return __( '資料庫備份', 'ys-mcp' );
	}

	/**
	 * 1.8.0：NOTE_* 的翻譯（寫進預覽時用；程式裡比對一律用常數）。不是 NOTE_* 的原樣回傳。
	 *
	 * @param string $note NOTE_* 常數。
	 */
	public static function note_label( string $note ): string {
		switch ( $note ) {
			case self::NOTE_WILL_BACKUP:
				return __( '核准後會先備份資料庫（UpdraftPlus），完成後才執行。', 'ys-mcp' );
			case self::NOTE_SUGGEST:
				return __( '建議核准前先備份資料庫。', 'ys-mcp' );
			case self::NOTE_BY_RULE:
				return __( '依核准規則不用核准：系統已代為核准，先備份資料庫（UpdraftPlus），完成後才執行。', 'ys-mcp' );
		}
		return $note;
	}

	/** 重送時最多等幾秒（預設；filter ys_mcp_pre_backup_wait_seconds，0～MAX_WAIT）。 */
	public const DEFAULT_WAIT = 20;

	/** 重送時等待秒數的上限（留給 AI 客戶端的請求逾時）。 */
	public const MAX_WAIT = 25;

	/** 等待時多久看一次（秒）。 */
	public const POLL_INTERVAL = 2;

	/** 為這張單新做的備份（done）至少這麼多分鐘內都算數（引用時間設得更長時以設定為準）。引用來的（reused）只看引用時間。 */
	public const MIN_VALID_MINUTES = 60;

	/** 設定打開了沒。 */
	public static function enabled(): bool {
		return 1 === (int) YSSettings::get( 'updraft_pre_backup' );
	}

	/** 「永遠要核准」但不是破壞性的操作，也要先備份（1.7.0；預設要）。 */
	public static function always_enabled(): bool {
		return 1 === (int) YSSettings::get( 'updraft_pre_backup_always' );
	}

	/** AI 重送時，備份還在跑最多等幾秒（filter ys_mcp_pre_backup_wait_seconds，限 0～MAX_WAIT）。 */
	public static function wait_seconds(): int {
		/**
		 * AI 重送時，備份還在跑最多等幾秒（0～25；預設 20）。
		 *
		 * @param int $seconds 秒數。
		 */
		return max( 0, min( self::MAX_WAIT, (int) apply_filters( 'ys_mcp_pre_backup_wait_seconds', self::DEFAULT_WAIT ) ) );
	}

	/**
	 * 要不要在執行前備份。純函式。
	 *
	 * @param string $risk    這一次的風險。
	 * @param bool   $always  工具在「永遠要核准」清單裡。
	 * @param bool   $enabled 設定打開。
	 * @param bool   $active  UpdraftPlus 啟用。
	 * @param bool   $also    不是破壞性、只是「永遠要核准」的也要備份（1.7.0；always_enabled()）。
	 */
	public static function needs( string $risk, bool $always, bool $enabled, bool $active, bool $also = true ): bool {
		return $enabled && $active && ( YSAbilityPolicy::RISK_DESTRUCTIVE === $risk || ( $always && $also ) );
	}

	/**
	 * 核准單預覽要加的說明（空字串＝不加）。純函式。
	 *
	 * @param string $risk    這一次的風險。
	 * @param bool   $always  工具在「永遠要核准」清單裡。
	 * @param bool   $enabled 設定打開。
	 * @param bool   $active  UpdraftPlus 啟用。
	 * @param bool   $also    見 needs()。
	 */
	public static function preview_note( string $risk, bool $always, bool $enabled, bool $active, bool $also = true ): string {
		if ( self::needs( $risk, $always, $enabled, $active, $also ) ) {
			return self::NOTE_WILL_BACKUP;
		}
		return YSAbilityPolicy::RISK_DESTRUCTIVE === $risk ? self::NOTE_SUGGEST : '';
	}

	/**
	 * 建單時用：要不要備份、預覽寫什麼。
	 *
	 * @param \WP_Ability $ability ability。
	 * @param string      $risk    這一次的風險。
	 * @return array{required: bool, note: string}
	 */
	public static function plan( \WP_Ability $ability, string $risk ): array {
		$always  = YSAbilityPolicy::is_always_approval( $ability );
		$enabled = self::enabled();
		$active  = YSUpdraftEnv::active();
		$also    = self::always_enabled();
		$note    = self::preview_note( $risk, $always, $enabled, $active, $also );
		return [
			'required' => self::needs( $risk, $always, $enabled, $active, $also ),
			'note'     => self::NOTE_SUGGEST === $note && YSAbilityPolicy::is_reversible( $ability ) ? '' : $note, // 1.5.0：改設定的核准單寫得出原來的值，不用叫人先備份。
		];
	}

	/**
	 * action ys_mcp_approval_approved：要備份的單一核准就開始（或引用）。
	 *
	 * @param mixed $id 核准單 ID。
	 */
	public static function on_approved( $id ): void {
		try {
			$row = YSApprovalRepository::find( (int) $id );
			if ( null !== $row && YSApprovalRepository::BACKUP_REQUIRED === (string) ( $row['backup_state'] ?? '' ) ) {
				self::ensure( $row, [ YSApprovalRepository::BACKUP_REQUIRED ] );
			}
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：核准後開始備份失敗 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * 開始這張單的備份：引用最近的、等本外掛正在跑的、追蹤 UpdraftPlus 自己正在跑的，或派新的。結果寫回核准單。
	 * 先拿開始備份的鎖；拿不到（別的請求正在決定，或資料庫出錯）就回這張單目前的狀態，不派工（下次重送或重試時再開始）。
	 *
	 * @param array<string, mixed> $row       核准單。
	 * @param string[]             $only_from 只從這些狀態開始（避免兩個請求同時開始）。
	 * @return array{state: string, job: string, note: string}
	 */
	public static function ensure( array $row, array $only_from ): array {
		global $wpdb;
		$id   = (int) $row['id'];
		$lock = 'ys_mcp_ubk_start_' . substr( md5( DB_NAME . '|' . $wpdb->base_prefix ), 0, 12 ) . '_' . get_current_blog_id();
		$got  = YSDbLock::get( $lock, 10 );
		if ( '1' !== $got ) {
			$current = YSApprovalRepository::find( $id );
			return self::state_of( null !== $current ? $current : $row );
		}
		try {
			$fresh = YSApprovalRepository::find( $id );
			if ( null === $fresh || ! in_array( (string) $fresh['backup_state'], $only_from, true ) ) {
				// 別的請求已經開始了：照它的結果。
				return self::state_of( null !== $fresh ? $fresh : $row );
			}
			if ( ! self::still_wanted( $fresh ) ) {
				return self::write( $id, YSApprovalRepository::BACKUP_SKIPPED, '', __( '執行前備份的設定已關閉，沒有備份。', 'ys-mcp' ), $only_from );
			}
			if ( ! YSUpdraftEnv::active() ) {
				return self::write( $id, YSApprovalRepository::BACKUP_FAILED, '', __( 'UpdraftPlus 沒有啟用，無法先備份資料庫。要不備份直接執行，請到 MCP 系統設定關掉「執行破壞性操作前，先用 UpdraftPlus 備份資料庫」。', 'ys-mcp' ), $only_from );
			}
			$minutes = (int) YSSettings::get( 'updraft_reuse_minutes' );
			$reuse   = YSUpdraftJobs::reusable( $minutes );
			if ( null !== $reuse ) {
				$ago = max( 0, (int) floor( ( time() - $reuse['completed_at'] ) / MINUTE_IN_SECONDS ) );
				return self::write( $id, YSApprovalRepository::BACKUP_REUSED, $reuse['id'], sprintf( /* translators: 1: 幾分鐘前 2: 工作編號 3: 設定的分鐘數 */ __( '引用 %1$s 分鐘前完成的資料庫備份（UpdraftPlus 工作 %2$s，%3$s 分鐘內不重複備份），沒有重新備份。', 'ys-mcp' ), $ago, $reuse['id'], $minutes ), $only_from );
			}
			$flight = YSUpdraftJobs::in_flight();
			if ( null !== $flight ) {
				return self::write( $id, YSApprovalRepository::BACKUP_RUNNING, (string) $flight['id'], sprintf( /* translators: %s: 工作編號 */ __( '等正在跑的資料庫備份（UpdraftPlus 工作 %s）完成。', 'ys-mcp' ), $flight['id'] ), $only_from );
			}
			// UpdraftPlus 自己已經在備份資料庫（排程或別人按的）：等那一個，不再疊一個。
			$theirs = YSUpdraftJobs::follow_running( $id );
			if ( null !== $theirs ) {
				return self::write( $id, YSApprovalRepository::BACKUP_RUNNING, (string) $theirs['id'], sprintf( /* translators: %s: 工作編號 */ __( 'UpdraftPlus 已經有資料庫備份在跑，等它完成（UpdraftPlus 工作 %s），不另外備份。', 'ys-mcp' ), $theirs['id'] ), $only_from );
			}
			$job = YSUpdraftJobs::dispatch(
				[
					'nocloud'     => false,
					'label'       => 'YS MCP #' . $id,
					'source'      => 'approval',
					'approval_id' => $id,
				]
			);
			if ( is_wp_error( $job ) ) {
				return self::write( $id, YSApprovalRepository::BACKUP_FAILED, '', sprintf( /* translators: %s: 原因 */ __( '沒有開始備份：%s', 'ys-mcp' ), $job->get_error_message() ), $only_from );
			}
			return self::write( $id, YSApprovalRepository::BACKUP_RUNNING, (string) $job['job_id'], sprintf( /* translators: %s: 工作編號 */ __( '已開始備份資料庫（UpdraftPlus 工作 %s）。', 'ys-mcp' ), $job['job_id'] ), $only_from );
		} finally {
			YSDbLock::release( $lock );
		}
	}

	/**
	 * 執行前關卡（YSToolCaller 消耗核准單之前叫）。
	 * 回字串＝可以執行（稽核要附的說明，不用備份時是空字串）；回 WP_Error＝擋下（核准單不消耗）。
	 * 核准單和這次呼叫對不上（別的代理、參數不同、還沒核准、過期）時回空字串，交給 consume() 說明。
	 *
	 * @param int    $approval_id 核准單 ID。
	 * @param int    $agent_id    代理。
	 * @param int    $user_id     綁定帳號。
	 * @param string $ability     工具。
	 * @param string $hash        輸入雜湊。
	 * @return string|\WP_Error
	 */
	public static function gate( int $approval_id, int $agent_id, int $user_id, string $ability, string $hash ) {
		// 讀寫分離時讀主庫：副本延遲會讓這裡讀到舊的核准或備份狀態。
		YSDbLock::route_to_primary();
		$row = YSApprovalRepository::find( $approval_id );
		if ( null === $row || (int) $row['agent_id'] !== $agent_id || (int) $row['user_id'] !== $user_id || (string) $row['ability'] !== $ability
			|| ! hash_equals( (string) $row['input_hash'], $hash ) || YSApprovalRepository::STATUS_APPROVED !== (string) $row['status']
			|| strtotime( (string) $row['expires_at'] . ' UTC' ) <= time() ) {
			return '';
		}
		$state = (string) ( $row['backup_state'] ?? '' );
		if ( '' === $state ) {
			return '';
		}
		if ( YSApprovalRepository::BACKUP_SKIPPED === $state ) {
			return (string) $row['backup_note'];
		}
		$wanted = self::still_wanted( $row );
		if ( ! $wanted && YSApprovalRepository::BACKUP_FAILED !== $state ) {
			$done = self::write( $approval_id, YSApprovalRepository::BACKUP_SKIPPED, (string) $row['backup_job'], __( '執行前備份的設定已關閉，沒有等備份。', 'ys-mcp' ), [] );
			return $done['note'];
		}
		if ( ! $wanted ) {
			// 失敗後管理員把設定關掉：照設定，不備份直接執行。
			$done = self::write( $approval_id, YSApprovalRepository::BACKUP_SKIPPED, '', __( '執行前備份失敗後，管理員關掉了設定，沒有備份。', 'ys-mcp' ), [] );
			return $done['note'];
		}
		if ( YSApprovalRepository::BACKUP_FAILED === $state ) {
			return self::failed_error( $approval_id, (string) $row['backup_note'] );
		}
		if ( in_array( $state, [ YSApprovalRepository::BACKUP_DONE, YSApprovalRepository::BACKUP_REUSED ], true ) ) {
			if ( self::still_valid( (string) $row['backup_job'], $state ) ) {
				return (string) $row['backup_note'];
			}
			// 好了但太舊（引用的超過引用時間，或核准後隔很久才重送）：重新備份一次。
			self::ensure( $row, [ $state ] );
		} elseif ( YSApprovalRepository::BACKUP_REQUIRED === $state ) {
			self::ensure( $row, [ YSApprovalRepository::BACKUP_REQUIRED ] );
		}
		return self::wait( $approval_id );
	}

	/**
	 * consume() 失敗後（YSToolCaller 叫）：是不是因為執行前備份還沒好或失敗。
	 * gate() 讀完之後人才按核准的時序會走到這裡：這時備份狀態是 required／running，回 approval_backup_running；
	 * failed 回 approval_backup_failed。其他原因（別的代理、參數不同、還沒核准、已用過、過期）回 null，交給 explain_failure()。
	 *
	 * @param int    $approval_id 核准單 ID。
	 * @param int    $agent_id    代理。
	 * @param int    $user_id     綁定帳號。
	 * @param string $ability     工具。
	 * @param string $hash        輸入雜湊。
	 */
	public static function blocked( int $approval_id, int $agent_id, int $user_id, string $ability, string $hash ): ?\WP_Error {
		YSDbLock::route_to_primary();
		$row = YSApprovalRepository::find( $approval_id );
		if ( null === $row || (int) $row['agent_id'] !== $agent_id || (int) $row['user_id'] !== $user_id || (string) $row['ability'] !== $ability
			|| ! hash_equals( (string) $row['input_hash'], $hash ) || YSApprovalRepository::STATUS_APPROVED !== (string) $row['status']
			|| strtotime( (string) $row['expires_at'] . ' UTC' ) <= time() ) {
			return null;
		}
		$state = (string) ( $row['backup_state'] ?? '' );
		if ( in_array( $state, [ YSApprovalRepository::BACKUP_REQUIRED, YSApprovalRepository::BACKUP_RUNNING ], true ) ) {
			return self::running_error( $approval_id, (string) $row['backup_job'] );
		}
		if ( YSApprovalRepository::BACKUP_FAILED === $state ) {
			return self::failed_error( $approval_id, (string) $row['backup_note'] );
		}
		return null;
	}

	/**
	 * 消耗成功後，稽核要附的備份說明（gate() 沒給時用；不用備份的單回空字串）。
	 *
	 * @param int $approval_id 核准單 ID。
	 */
	public static function audit_note( int $approval_id ): string {
		$row = YSApprovalRepository::find( $approval_id );
		if ( null === $row || '' === (string) ( $row['backup_state'] ?? '' ) ) {
			return '';
		}
		return (string) $row['backup_note'];
	}

	/**
	 * 等這張單的備份（最多 wait_seconds() 秒）。
	 *
	 * @param int $approval_id 核准單 ID。
	 * @return string|\WP_Error
	 */
	private static function wait( int $approval_id ) {
		$deadline = time() + self::wait_seconds();
		$ok       = [ YSApprovalRepository::BACKUP_DONE, YSApprovalRepository::BACKUP_REUSED, YSApprovalRepository::BACKUP_SKIPPED ];
		while ( true ) {
			$row = YSApprovalRepository::find( $approval_id );
			if ( null === $row ) {
				return self::failed_error( $approval_id, __( '找不到核准單。', 'ys-mcp' ) );
			}
			$state = self::sync( $row );
			if ( YSApprovalRepository::BACKUP_REQUIRED === $state['state'] ) {
				// 還沒開始（例如派工那次寫不進去）：再試一次開始。
				$state = self::ensure( $row, [ YSApprovalRepository::BACKUP_REQUIRED ] );
			}
			if ( in_array( $state['state'], $ok, true ) ) {
				return $state['note'];
			}
			if ( YSApprovalRepository::BACKUP_RUNNING !== $state['state'] ) {
				return self::failed_error( $approval_id, '' !== $state['note'] ? $state['note'] : __( '沒有辦法開始備份。', 'ys-mcp' ) );
			}
			if ( time() >= $deadline ) {
				break;
			}
			YSUpdraftJobs::kick();
			sleep( self::POLL_INTERVAL );
		}
		return self::running_error( $approval_id, $state['job'] );
	}

	/**
	 * 備份還沒好時回給 AI 的錯誤（核准單不消耗，稍後重送）。
	 *
	 * @param int    $approval_id 核准單 ID。
	 * @param string $job_id      工作 ID（還沒開始是空字串）。
	 */
	private static function running_error( int $approval_id, string $job_id ): \WP_Error {
		$job  = '' !== $job_id ? YSUpdraftJobs::find( $job_id ) : null;
		$secs = null !== $job && (int) $job['started_at'] > 0 ? time() - (int) $job['started_at'] : 0;
		if ( '' === $job_id ) {
			$what = __( '還沒開始', 'ys-mcp' );
		} else {
			$what = $secs > 0
				? sprintf( /* translators: 1: 工作編號 2: 秒數 */ __( 'UpdraftPlus 工作 %1$s，已跑 %2$s 秒', 'ys-mcp' ), $job_id, $secs )
				: sprintf( /* translators: %s: 工作編號 */ __( 'UpdraftPlus 工作 %s，排隊中', 'ys-mcp' ), $job_id );
		}
		return new \WP_Error(
			'approval_backup_running',
			sprintf( /* translators: 1: 核准單號 2: 備份的進度 */ __( '核准單 #%1$s 已核准，正在先備份資料庫（%2$s）。備份完成後才會執行；請等 30 秒到幾分鐘，再用完全相同的參數（含 _ys_approval_id）重送。核准單還有效，不用重新申請。', 'ys-mcp' ), $approval_id, $what )
		);
	}

	/**
	 * 執行中的單：看工作有沒有結束，結束了寫回核准單。其他狀態原樣回傳。
	 *
	 * @param array<string, mixed> $row 核准單。
	 * @return array{state: string, job: string, note: string}
	 */
	public static function sync( array $row ): array {
		$current = self::state_of( $row );
		if ( YSApprovalRepository::BACKUP_RUNNING !== $current['state'] ) {
			return $current;
		}
		$id  = (int) $row['id'];
		$rec = '' !== $current['job'] ? YSUpdraftJobs::refresh( $current['job'] ) : null;
		if ( null === $rec ) {
			return self::write( $id, YSApprovalRepository::BACKUP_FAILED, $current['job'], __( '找不到備份工作的紀錄（可能已過期），請按「重試備份」。', 'ys-mcp' ), [ YSApprovalRepository::BACKUP_RUNNING ] );
		}
		if ( YSUpdraftJobs::STATE_DONE === $rec['state'] ) {
			return self::write( $id, YSApprovalRepository::BACKUP_DONE, $current['job'], sprintf( /* translators: 1: 工作編號 2: 資料庫大小 3: 完成時間 */ __( '執行前已備份資料庫（UpdraftPlus 工作 %1$s，資料庫 %2$s，%3$s 完成）。', 'ys-mcp' ), $current['job'], size_format( (int) $rec['db_size'] ), YSUpdraftJobs::local( (int) $rec['db_ready_at'] ) ), [ YSApprovalRepository::BACKUP_RUNNING ] );
		}
		if ( YSUpdraftJobs::STATE_FAILED === $rec['state'] ) {
			return self::write( $id, YSApprovalRepository::BACKUP_FAILED, $current['job'], sprintf( /* translators: 1: 工作編號 2: 原因 */ __( '資料庫備份失敗（UpdraftPlus 工作 %1$s）：%2$s', 'ys-mcp' ), $current['job'], (string) $rec['error'] ), [ YSApprovalRepository::BACKUP_RUNNING ] );
		}
		return $current;
	}

	/**
	 * 「重試備份」：已核准、備份失敗的單重新開始。
	 *
	 * @param int $id 核准單 ID。
	 * @return array{state: string, job: string, note: string}|\WP_Error
	 */
	public static function retry( int $id ) {
		$row = YSApprovalRepository::find( $id );
		if ( null === $row || YSApprovalRepository::STATUS_APPROVED !== (string) $row['status'] || YSApprovalRepository::BACKUP_FAILED !== (string) $row['backup_state'] ) {
			return new \WP_Error( 'ys_mcp_backup_retry_state', sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 不是「已核准、備份失敗」的狀態，不用重試。', 'ys-mcp' ), $id ) );
		}
		if ( strtotime( (string) $row['expires_at'] . ' UTC' ) <= time() ) {
			return new \WP_Error( 'ys_mcp_backup_retry_state', sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 已過期，請 AI 重新送出申請。', 'ys-mcp' ), $id ) );
		}
		return self::ensure( $row, [ YSApprovalRepository::BACKUP_FAILED ] );
	}

	/**
	 * 核准成功後要接在訊息後面的說明（沒有要說的回空字串）。
	 *
	 * @param int $id 核准單 ID。
	 */
	public static function approved_message( int $id ): string {
		$row = YSApprovalRepository::find( $id );
		if ( null === $row ) {
			return '';
		}
		$state = self::state_of( $row );
		switch ( $state['state'] ) {
			case YSApprovalRepository::BACKUP_RUNNING:
				return sprintf( /* translators: %s: 備份的說明（一整句） */ __( '執行前會先備份資料庫：%s備份完成後 AI 重送才會執行。', 'ys-mcp' ), $state['note'] );
			case YSApprovalRepository::BACKUP_REUSED:
				return sprintf( /* translators: %s: 備份的說明（一整句） */ __( '執行前的資料庫備份：%s', 'ys-mcp' ), $state['note'] );
			case YSApprovalRepository::BACKUP_FAILED:
				return sprintf( /* translators: %s: 備份的說明（一整句） */ __( '但執行前的資料庫備份沒有開始：%s可以在核准單按「重試備份」。', 'ys-mcp' ), $state['note'] );
		}
		return '';
	}

	/**
	 * 核准單列表顯示用：文字、語氣、要不要出「重試備份」鈕。執行中的單先同步一次（不等待）。
	 *
	 * @param array<string, mixed> $row 核准單（列表欄位即可）。
	 * @return array{text: string, tone: string, retry: bool}
	 */
	public static function display( array $row ): array {
		$state = (string) ( $row['backup_state'] ?? '' );
		if ( '' === $state ) {
			return [ 'text' => '', 'tone' => '', 'retry' => false ];
		}
		$approved = YSApprovalRepository::STATUS_APPROVED === (string) ( $row['status'] ?? '' );
		if ( $approved && YSApprovalRepository::BACKUP_RUNNING === $state ) {
			$synced = self::sync( $row );
			$state  = $synced['state'];
			$row['backup_note'] = $synced['note'];
		}
		$note = (string) ( $row['backup_note'] ?? '' );
		switch ( $state ) {
			case YSApprovalRepository::BACKUP_REQUIRED:
				return [ 'text' => __( '核准後會先備份資料庫（UpdraftPlus）', 'ys-mcp' ), 'tone' => 'info', 'retry' => false ];
			case YSApprovalRepository::BACKUP_RUNNING:
				return [ 'text' => sprintf( /* translators: %s: 備份的說明（一整句） */ __( '備份資料庫中：%s', 'ys-mcp' ), $note ), 'tone' => 'warning', 'retry' => false ];
			case YSApprovalRepository::BACKUP_DONE:
			case YSApprovalRepository::BACKUP_REUSED:
				return [ 'text' => $note, 'tone' => 'success', 'retry' => false ];
			case YSApprovalRepository::BACKUP_FAILED:
				return [ 'text' => sprintf( /* translators: %s: 備份的說明（一整句） */ __( '備份失敗，沒有執行：%s', 'ys-mcp' ), $note ), 'tone' => 'danger', 'retry' => $approved ];
			case YSApprovalRepository::BACKUP_SKIPPED:
				return [ 'text' => $note, 'tone' => 'neutral', 'retry' => false ];
		}
		return [ 'text' => $note, 'tone' => 'neutral', 'retry' => false ];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 開單時要備份的這張單，照現在的設定還要不要（1.7.0）：總開關關掉就不要；不是破壞性的（只因為「永遠要核准」才備份）再看另一個設定。
	 * 核准單上看不出風險時當成破壞性。
	 *
	 * @param array<string, mixed> $row 核准單。
	 */
	private static function still_wanted( array $row ): bool {
		$risk = (string) ( $row['risk'] ?? '' );
		return self::enabled() && ( '' === $risk || YSAbilityPolicy::RISK_DESTRUCTIVE === $risk || self::always_enabled() );
	}

	/**
	 * 已經好的備份在執行當下還算不算數（工作紀錄或備份紀錄裡的完成時間，從現在往回算）：
	 * - 引用來的（reused）：在設定的引用時間內；設定 0＝不引用，一律重新備份（跟設定頁的說明一致）。
	 * - 為這張單新做的（done）：在 max(引用時間, 60 分鐘) 內（核准後隔太久才重送就重新備份）。
	 *
	 * @param string $job   工作 ID。
	 * @param string $state 核准單的備份狀態（BACKUP_DONE 或 BACKUP_REUSED）。
	 */
	private static function still_valid( string $job, string $state ): bool {
		if ( ! preg_match( YSUpdraftEnv::ID_PATTERN, $job ) ) {
			return false;
		}
		$setting = max( 0, (int) YSSettings::get( 'updraft_reuse_minutes' ) );
		$minutes = YSApprovalRepository::BACKUP_REUSED === $state ? $setting : max( self::MIN_VALID_MINUTES, $setting );
		if ( $minutes <= 0 ) {
			return false;
		}
		$since = time() - $minutes * MINUTE_IN_SECONDS;
		$rec     = YSUpdraftJobs::find( $job );
		if ( null !== $rec && YSUpdraftJobs::STATE_DONE === $rec['state'] ) {
			return (int) $rec['db_ready_at'] >= $since;
		}
		foreach ( YSUpdraftEnv::history( true ) as $time => $entry ) {
			$nonce = (string) ( $entry['nonce'] ?? '' );
			if ( preg_match( YSUpdraftEnv::NONCE_PATTERN, $nonce ) && hash_equals( YSUpdraftEnv::public_id( $nonce ), $job ) ) {
				$entry['_time'] = $time;
				return YSUpdraftEnv::db_ready( $entry, YSUpdraftEnv::jobdata( $nonce, true ) ) && YSUpdraftEnv::db_completed_at( $entry ) >= $since;
			}
		}
		return false;
	}

	/**
	 * 失敗時回給 AI 的錯誤。
	 *
	 * @param int    $id   核准單 ID。
	 * @param string $note 失敗原因。
	 */
	private static function failed_error( int $id, string $note ): \WP_Error {
		return new \WP_Error(
			'approval_backup_failed',
			sprintf( /* translators: 1: 核准單號 2: 原因（一整句） */ __( '核准單 #%1$s 執行前的資料庫備份失敗，所以沒有執行：%2$s 請告訴使用者：到核准單按「重試備份」，備份完成後再用完全相同的參數（含 _ys_approval_id）重送。', 'ys-mcp' ), $id, $note )
		);
	}

	/**
	 * 寫回核准單並回傳狀態。
	 *
	 * @param int      $id        核准單 ID。
	 * @param string   $state     狀態。
	 * @param string   $job       工作 ID。
	 * @param string   $note      說明。
	 * @param string[] $only_from 條件。
	 * @return array{state: string, job: string, note: string}
	 */
	private static function write( int $id, string $state, string $job, string $note, array $only_from ): array {
		YSApprovalRepository::set_backup( $id, $state, $job, $note, $only_from );
		$row = YSApprovalRepository::find( $id );
		return null !== $row ? self::state_of( $row ) : [ 'state' => $state, 'job' => $job, 'note' => $note ];
	}

	/**
	 * 核准單上的備份狀態。
	 *
	 * @param array<string, mixed> $row 核准單。
	 * @return array{state: string, job: string, note: string}
	 */
	private static function state_of( array $row ): array {
		return [
			'state' => (string) ( $row['backup_state'] ?? '' ),
			'job'   => (string) ( $row['backup_job'] ?? '' ),
			'note'  => (string) ( $row['backup_note'] ?? '' ),
		];
	}
}
