<?php
/**
 * 核准單資料表存取
 *
 * 狀態：pending（待核准）→ approved（已核准、等 AI 重送）→ consumed（已用掉）；
 *       pending／approved → rejected（拒絕）或 expired（過期）。
 *
 * 一次性使用：consume() 用「條件式 UPDATE」把 approved 改成 consumed，條件包含同代理、同綁定使用者、同工具、
 * 同輸入雜湊、未過期，以及執行前備份已經好了（backup_state 是 CONSUMABLE_BACKUP_STATES 之一，1.1.0）；
 * 只有影響列數剛好 1 才算成功。兩個請求同時重送，只會有一個成功。
 * 備份狀態寫在同一個 UPDATE 的條件裡，是為了擋這個時序：YSPreBackup::gate() 讀到「待核准」就放行 → 人剛好按下核准
 * （備份狀態變成 required／running）→ consume()；只看 status 的話這時會沒備份就執行。
 * 代理改綁使用者時，還有效的單一律關閉（close_for_agent）；user_id 條件是第二道防線。
 *
 * input_preview 存完整的輸入（經秘密遮蔽、不截斷；端點已限制請求 1 MB）。遮蔽器走不完（太深、太多節點）
 * 的部分會被整段遮蔽，這時預覽開頭加 PREVIEW_INCOMPLETE 標記，後台核准頁醒目提示。預覽裡有任何遮蔽值時再加
 * PREVIEW_MASKED 標記（「內容有遮蔽」，同樣紅色提示）。
 * human_preview 是工具包給的人看得懂的預覽（YSApprovalPreview 的 JSON），preview_summary／preview_alert 給列表用。
 * 列表（paginate）只取摘要欄位，不讀 input_preview 與 human_preview 的全文；完整內容由後台點開時用 AJAX 讀（find）。
 *
 * @package YangSheep\MCP\Approvals
 */

namespace YangSheep\MCP\Approvals;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Database\YSTableMaker;

defined( 'ABSPATH' ) || exit;

final class YSApprovalRepository {

	public const STATUS_PENDING  = 'pending';
	public const STATUS_APPROVED = 'approved';
	public const STATUS_REJECTED = 'rejected';
	public const STATUS_CONSUMED = 'consumed';
	public const STATUS_EXPIRED  = 'expired';

	/** 每個代理同時最多幾張待核准單（防止 AI 洗版）。 */
	public const MAX_PENDING_PER_AGENT = 50;

	/** 預覽不完整時放在第一行的標記。 */
	public const PREVIEW_INCOMPLETE = '[ys-mcp-preview-incomplete]';

	/**
	 * 預覽裡有遮蔽值（秘密、解不開的序列化字串、AI 送來的遮蔽字串）時的標記：放在第一行（不完整時放第二行）。
	 * 管理員看不到被遮蔽的那段，核准頁要和「不完整」一樣醒目提示。
	 */
	public const PREVIEW_MASKED = '[ys-mcp-preview-masked]';

	/** 舊版（截斷到 64 KB）的結尾標記。 */
	private const LEGACY_TRUNCATED = '…（太長，已截斷）';

	/**
	 * 列表要的欄位（不含 input_preview、human_preview 全文）。
	 * 1.2.0：ys_admin_only＝依輸入判成破壞性、只限網站管理員核准的單（human_preview 裡有 "ys_admin_only":true，YSApprovalPreview::with_escalation）。
	 * JSON 字串值裡的雙引號一定跳脫成 \"，這段只會對到 YS MCP 自己加的鍵；對錯了也只會更嚴。
	 */
	private const LIST_COLUMNS = 'id, agent_id, user_id, ability, risk, status, note, created_at, expires_at, decided_at, decided_by, consumed_at, preview_summary, preview_alert, backup_state, backup_job, backup_note, backup_at, LENGTH(input_preview) AS preview_bytes, LEFT(input_preview, 64) AS preview_head, RIGHT(input_preview, 16) AS preview_tail, (INSTR(human_preview, \'"ys_admin_only":true\') > 0) AS ys_admin_only';

	/** 1.1.0：執行前備份的狀態（backup_state；空字串＝不用備份）。 */
	public const BACKUP_REQUIRED = 'required';
	public const BACKUP_RUNNING  = 'running';
	public const BACKUP_DONE     = 'done';
	public const BACKUP_REUSED   = 'reused';
	public const BACKUP_FAILED   = 'failed';
	public const BACKUP_SKIPPED  = 'skipped';

	/** 1.1.0：可以消耗的備份狀態（不用備份、備份好了、引用了最近的備份、設定關閉不備份）。 */
	public const CONSUMABLE_BACKUP_STATES = [ '', self::BACKUP_DONE, self::BACKUP_REUSED, self::BACKUP_SKIPPED ];

	/** 1.1.0：核准成功後觸發的 action（參數：核准單 ID）。執行前備份（YSPreBackup）掛在這裡。 */
	public const APPROVED_ACTION = 'ys_mcp_approval_approved';

	private static function table(): string {
		return YSTableMaker::table( 'approvals' );
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * 依 ID 取一張核准單。
	 *
	 * @param int $id 核准單 ID。
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $row ) ? $row : null;
	}

	/**
	 * 同代理、同工具、同輸入、還有效（待核准或已核准未用）的單。AI 沒帶 approval_id 重送時沿用，不重複開單。
	 *
	 * @param int    $agent_id   代理 ID。
	 * @param int    $user_id    代理目前綁定的使用者。
	 * @param string $ability    ability 名稱。
	 * @param string $input_hash 輸入雜湊。
	 * @return array<string, mixed>|null
	 */
	public static function find_open( int $agent_id, int $user_id, string $ability, string $input_hash ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE agent_id = %d AND user_id = %d AND ability = %s AND input_hash = %s AND status IN (%s, %s) AND expires_at > %s ORDER BY id DESC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$agent_id,
				$user_id,
				$ability,
				$input_hash,
				self::STATUS_PENDING,
				self::STATUS_APPROVED,
				self::now()
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * 代理目前的待核准數。
	 *
	 * @param int $agent_id 代理 ID。
	 */
	public static function count_pending_for_agent( int $agent_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE agent_id = %d AND status = %s AND expires_at > %s', $agent_id, self::STATUS_PENDING, self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/** 全站待核准數（後台徽章）。 */
	public static function count_pending(): int {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE status = %s AND expires_at > %s', self::STATUS_PENDING, self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( false );
		return $n;
	}

	/**
	 * 開一張核准單。
	 *
	 * @param array<string, mixed> $data agent_id、user_id、ability、risk、input_hash、input_preview；
	 *                                   選填 preview_summary、preview_alert、human_preview（YSApprovalPreview::build 的結果）。
	 * @param int                  $ttl_hours 有效時數。
	 * @return int 新單 ID；失敗 0。
	 */
	public static function create( array $data, int $ttl_hours ): int {
		global $wpdb;
		$human = (string) ( $data['human_preview'] ?? '' );
		$row   = [
			'agent_id'        => (int) $data['agent_id'],
			'user_id'         => (int) $data['user_id'],
			'ability'         => (string) $data['ability'],
			'risk'            => (string) $data['risk'],
			'input_hash'      => (string) $data['input_hash'],
			'input_preview'   => (string) $data['input_preview'],
			'preview_summary' => mb_substr( (string) ( $data['preview_summary'] ?? '' ), 0, 255 ),
			'preview_alert'   => empty( $data['preview_alert'] ) ? 0 : 1,
			'status'          => self::STATUS_PENDING,
			'created_at'      => self::now(),
			'expires_at'      => gmdate( 'Y-m-d H:i:s', time() + max( 1, $ttl_hours ) * HOUR_IN_SECONDS ),
		];
		$formats = [ '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' ];
		if ( '' !== $human ) {
			$row['human_preview'] = $human;
			$formats[]            = '%s';
		}
		// 1.1.0：核准後要先備份資料庫的單（YSPreBackup::required()）。
		if ( self::BACKUP_REQUIRED === ( $data['backup_state'] ?? '' ) ) {
			$row['backup_state'] = self::BACKUP_REQUIRED;
			$formats[]           = '%s';
		}
		$ok = $wpdb->insert( self::table(), $row, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * 核准（只有待核准、未過期的單）。核准後重新計算有效期限。
	 *
	 * @param int $id        核准單 ID。
	 * @param int $by        核准者 user ID。
	 * @param int $ttl_hours 核准後的有效時數。
	 */
	public static function approve( int $id, int $by, int $ttl_hours ): bool {
		global $wpdb;
		$now = self::now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . ' SET status = %s, decided_at = %s, decided_by = %d, expires_at = %s WHERE id = %d AND status = %s AND expires_at > %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::STATUS_APPROVED,
				$now,
				$by,
				gmdate( 'Y-m-d H:i:s', time() + max( 1, $ttl_hours ) * HOUR_IN_SECONDS ),
				$id,
				self::STATUS_PENDING,
				$now
			)
		);
		if ( 1 !== (int) $rows ) {
			return false;
		}
		/**
		 * 核准單剛核准（1.1.0）。所有核准路徑（系統設定、我的核准單、主控台、WP-CLI）都會觸發。
		 *
		 * @param int $id 核准單 ID。
		 * @param int $by 核准者 user ID。
		 */
		do_action( self::APPROVED_ACTION, $id, $by );
		return true;
	}

	/**
	 * 1.4.0：待核准的單標成「系統依核准規則代為核准」（human_preview 加 YSApprovalPreview::BY_RULE_KEY），
	 * 接著由 YSToolCaller::rule_ticket() 核准；規則改掉後執行時就失效。只改待核准的單；讀回確認有標記才回 true。
	 *
	 * @param int $id 核准單 ID。
	 */
	public static function mark_by_rule( int $id ): bool {
		global $wpdb;
		$row = self::find( $id );
		if ( ! is_array( $row ) || self::STATUS_PENDING !== (string) $row['status'] ) {
			return false;
		}
		$json = YSApprovalPreview::with_by_rule( (string) ( $row['human_preview'] ?? '' ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET human_preview = %s WHERE id = %d AND status = %s', $json, $id, self::STATUS_PENDING ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名固定、值都是 placeholder
		$back = self::find( $id );
		return is_array( $back ) && YSApprovalPreview::by_rule( $back );
	}

	/**
	 * 1.4.0：拿掉「系統依核准規則代為核准」的標記（YSToolCaller::rule_ticket() 標了記號、核准卻失敗時用）。
	 * 只改還在待核准的單：已經被核准了（同時有別的請求代核，或管理員剛好核准）就留著記號——分不出是誰核准的，留著只會更嚴。
	 * 回 true＝讀回已經沒有標記。
	 *
	 * @param int $id 核准單 ID。
	 */
	public static function unmark_by_rule( int $id ): bool {
		global $wpdb;
		$row = self::find( $id );
		if ( ! is_array( $row ) || self::STATUS_PENDING !== (string) $row['status'] ) {
			return false;
		}
		$json = YSApprovalPreview::without_by_rule( (string) ( $row['human_preview'] ?? '' ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET human_preview = %s WHERE id = %d AND status = %s', $json, $id, self::STATUS_PENDING ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名固定、值都是 placeholder
		$back = self::find( $id );
		return is_array( $back ) && ! YSApprovalPreview::by_rule( $back );
	}

	/**
	 * 1.1.0：寫執行前備份的狀態。$only_from 有給時，目前狀態在清單裡才寫（條件式 UPDATE，避免兩個請求互蓋）。
	 *
	 * @param int      $id        核准單 ID。
	 * @param string   $state     新狀態（BACKUP_*）。
	 * @param string   $job       UpdraftPlus 工作 ID（ud- 開頭；沒有給空字串）。
	 * @param string   $note      說明（引用哪一次、失敗原因；限 255 字）。
	 * @param string[] $only_from 只從這些狀態改（空陣列＝不限）。
	 * @return bool 有沒有改到。
	 */
	public static function set_backup( int $id, string $state, string $job, string $note, array $only_from = [] ): bool {
		global $wpdb;
		$sql  = 'UPDATE ' . self::table() . ' SET backup_state = %s, backup_job = %s, backup_note = %s, backup_at = %s WHERE id = %d';
		$args = [ $state, mb_substr( $job, 0, 32 ), mb_substr( $note, 0, 255 ), self::now(), $id ];
		if ( [] !== $only_from ) {
			$sql .= ' AND backup_state IN (' . implode( ', ', array_fill( 0, count( $only_from ), '%s' ) ) . ')';
			$args = array_merge( $args, array_values( array_map( 'strval', $only_from ) ) );
		}
		$rows = $wpdb->query( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名固定、值都是 placeholder
		return 1 === (int) $rows;
	}

	/**
	 * 拒絕（待核准或已核准未使用的單）。
	 *
	 * @param int    $id   核准單 ID。
	 * @param int    $by   拒絕者 user ID。
	 * @param string $note 備註。
	 */
	public static function reject( int $id, int $by, string $note = '' ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . ' SET status = %s, decided_at = %s, decided_by = %d, note = %s WHERE id = %d AND status IN (%s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::STATUS_REJECTED,
				self::now(),
				$by,
				mb_substr( sanitize_text_field( $note ), 0, 255 ),
				$id,
				self::STATUS_PENDING,
				self::STATUS_APPROVED
			)
		);
		return 1 === (int) $rows;
	}

	/**
	 * 一次性消耗：approved → consumed。條件全部符合（含執行前備份已經好了）且影響 1 列才回 true。
	 * 備份還沒好（required、running）或失敗（failed）的單消耗不了，呼叫端用 YSPreBackup::blocked() 告訴 AI 原因。
	 *
	 * @param int    $id         核准單 ID（AI 帶來的 _ys_approval_id）。
	 * @param int    $agent_id   這次呼叫的代理。
	 * @param int    $user_id    這次呼叫的綁定使用者（建單時的使用者必須相同）。
	 * @param string $ability    這次呼叫的工具。
	 * @param string $input_hash 這次呼叫的輸入雜湊。
	 */
	public static function consume( int $id, int $agent_id, int $user_id, string $ability, string $input_hash ): bool {
		global $wpdb;
		$now    = self::now();
		$states = self::CONSUMABLE_BACKUP_STATES;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . ' SET status = %s, consumed_at = %s WHERE id = %d AND agent_id = %d AND user_id = %d AND ability = %s AND input_hash = %s AND status = %s AND expires_at > %s AND backup_state IN (' . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::STATUS_CONSUMED,
				$now,
				$id,
				$agent_id,
				$user_id,
				$ability,
				$input_hash,
				self::STATUS_APPROVED,
				$now,
				...$states
			)
		);
		return 1 === (int) $rows;
	}

	/**
	 * consume() 失敗時，告訴 AI 是哪一個條件不符（不洩漏別的代理的單）。
	 *
	 * @param int    $id         核准單 ID。
	 * @param int    $agent_id   代理 ID。
	 * @param int    $user_id    代理目前綁定的使用者。
	 * @param string $ability    工具。
	 * @param string $input_hash 輸入雜湊。
	 */
	public static function explain_failure( int $id, int $agent_id, int $user_id, string $ability, string $input_hash ): string {
		$row = self::find( $id );
		if ( ! $row || (int) $row['agent_id'] !== $agent_id ) {
			return sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 不存在。', 'ys-mcp' ), $id );
		}
		if ( (int) $row['user_id'] !== $user_id ) {
			return sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 是代理綁定其他帳號時建立的，不能用；請重新送出申請。', 'ys-mcp' ), $id );
		}
		if ( (string) $row['ability'] !== $ability ) {
			return sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 是給另一個工具的，不能用在這次呼叫。', 'ys-mcp' ), $id );
		}
		if ( ! hash_equals( (string) $row['input_hash'], $input_hash ) ) {
			return sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 核准的參數跟這次送來的不一樣；參數必須和申請時完全相同（_ys_approval_id 以外）。', 'ys-mcp' ), $id );
		}
		switch ( (string) $row['status'] ) {
			case self::STATUS_PENDING:
				return sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 還在等管理員核准，這次沒有執行。管理員核准後，用完全相同的參數加上 _ys_approval_id 再送一次。', 'ys-mcp' ), $id );
			case self::STATUS_CONSUMED:
				return sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 已經用過了，一張核准單只能執行一次。需要再做一次請重新送出申請。', 'ys-mcp' ), $id );
			case self::STATUS_REJECTED:
				// 拒絕鈕寫「AI 重送時會看到」：有寫原因就帶上（reject() 存時已 sanitize_text_field、限 255 字）。
				$note = trim( (string) ( $row['note'] ?? '' ) );
				return YSAdminUi::sentences(
					[
						sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 已被管理員拒絕。', 'ys-mcp' ), $id ),
						'' !== $note ? sprintf( /* translators: %s: 原因 */ __( '拒絕原因：%s', 'ys-mcp' ), $note ) : '',
					]
				);
		}
		return sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 已過期，請重新送出申請。', 'ys-mcp' ), $id );
	}

	/**
	 * 分頁列出（只取摘要欄位：preview_bytes＝input_preview 的位元組數，preview_head／preview_tail＝頭尾片段，
	 * 用 preview_complete_parts() 判斷完整；不讀全文）。
	 *
	 * @param string $status   狀態（空字串＝全部）。
	 * @param int    $page     頁碼（1 起）。
	 * @param int    $per_page 每頁筆數。
	 * @param int    $user_id  只列綁這個帳號的單（0＝全部；「連線 AI 助理 → 我的核准單」用，0.2.0-beta.2）。
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function paginate( string $status, int $page, int $per_page, int $user_id = 0 ): array {
		global $wpdb;
		$where = '1=1';
		$args  = [];
		if ( '' !== $status ) {
			$where .= ' AND status = %s';
			$args[] = $status;
		}
		if ( $user_id > 0 ) {
			$where .= ' AND user_id = %d';
			$args[] = $user_id;
		}
		$offset = max( 0, ( $page - 1 ) * $per_page );
		$count  = 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . $where;
		$list   = 'SELECT ' . self::LIST_COLUMNS . ' FROM ' . self::table() . ' WHERE ' . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名固定、條件都是 placeholder
		$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count, ...$args ) ) : $wpdb->get_var( $count ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( $list, ...array_merge( $args, [ $per_page, $offset ] ) ), ARRAY_A );
		// phpcs:enable
		return [
			'rows'  => is_array( $rows ) ? $rows : [],
			'total' => $total,
		];
	}

	/**
	 * 1.4.1：核准列表直接列出提醒（human_preview 的 warnings）。只讀傳進來、有「要注意」標示的單。
	 *
	 * @param int[] $ids 這一頁的核准單 ID。
	 * @return array<int, string[]> 核准單 ID → 提醒（全部，畫面自己決定顯示幾則）。
	 */
	public static function list_warnings( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( [] === $ids ) {
			return [];
		}
		$in   = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, human_preview FROM ' . self::table() . ' WHERE preview_alert = 1 AND id IN (' . $in . ')', ...$ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 表名固定、ID 都是 placeholder
		$out  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$preview = YSApprovalPreview::decode( (string) $row['human_preview'] );
			if ( null !== $preview && [] !== $preview['warnings'] ) {
				$out[ (int) $row['id'] ] = array_values( array_map( 'strval', $preview['warnings'] ) );
			}
		}
		return $out;
	}

	/** 把過期還沒處理的單標成 expired。 */
	public static function expire_stale(): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s WHERE status IN (%s, %s) AND expires_at <= %s', self::STATUS_EXPIRED, self::STATUS_PENDING, self::STATUS_APPROVED, self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 代理被刪除或改綁使用者時，還有效的單（待核准、已核准未使用）一律改成拒絕。
	 *
	 * @param int    $agent_id 代理 ID。
	 * @param string $note     備註（顯示在核准頁，AI 重送時也看得到）；空字串＝代理已刪除。
	 * @return int 關閉的張數。
	 */
	public static function close_for_agent( int $agent_id, string $note = '' ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s, note = %s, decided_at = %s WHERE agent_id = %d AND status IN (%s, %s)', self::STATUS_REJECTED, mb_substr( '' !== $note ? $note : __( '代理已刪除', 'ys-mcp' ), 0, 255 ), self::now(), $agent_id, self::STATUS_PENDING, self::STATUS_APPROVED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 預覽是否完整（沒有被截斷、沒有因為太深或太多而整段遮蔽的部分）。後台核准頁據此醒目提示。
	 *
	 * @param string $preview input_preview。
	 */
	public static function preview_complete( string $preview ): bool {
		if ( 0 === strpos( $preview, self::PREVIEW_INCOMPLETE ) ) {
			return false;
		}
		$tail = strlen( self::LEGACY_TRUNCATED );
		return ! ( strlen( $preview ) >= $tail && substr( $preview, -$tail ) === self::LEGACY_TRUNCATED );
	}

	/**
	 * 預覽裡有沒有遮蔽值（PREVIEW_MASKED 標記）。只看開頭，列表的 preview_head（前 64 字）也能用。
	 *
	 * @param string $head input_preview 或它的開頭。
	 */
	public static function preview_masked( string $head ): bool {
		if ( 0 === strpos( $head, self::PREVIEW_INCOMPLETE ) ) {
			$head = ltrim( substr( $head, strlen( self::PREVIEW_INCOMPLETE ) ) );
		}
		return 0 === strpos( $head, self::PREVIEW_MASKED );
	}

	/**
	 * 去掉開頭的標記，剩下完整參數的 JSON（後台顯示用）。
	 *
	 * @param string $preview input_preview。
	 */
	public static function strip_markers( string $preview ): string {
		foreach ( [ self::PREVIEW_INCOMPLETE, self::PREVIEW_MASKED ] as $marker ) {
			if ( 0 === strpos( $preview, $marker ) ) {
				$preview = ltrim( substr( $preview, strlen( $marker ) ) );
			}
		}
		return $preview;
	}

	/**
	 * 只有頭尾片段時的 preview_complete()（列表用 paginate() 的 preview_head、preview_tail）。
	 *
	 * @param string $head 開頭（至少 PREVIEW_INCOMPLETE 的長度）。
	 * @param string $tail 結尾（至少 LEGACY_TRUNCATED 的長度）。
	 */
	public static function preview_complete_parts( string $head, string $tail ): bool {
		if ( 0 === strpos( $head, self::PREVIEW_INCOMPLETE ) ) {
			return false;
		}
		$len = strlen( self::LEGACY_TRUNCATED );
		return ! ( strlen( $tail ) >= $len && substr( $tail, -$len ) === self::LEGACY_TRUNCATED );
	}

	/**
	 * 刪掉某時間以前建立、已結束的單（保留天數清理）。
	 *
	 * @param string $before UTC 時間。
	 * @param int    $limit  一次最多刪幾筆。
	 */
	public static function delete_finished_before( string $before, int $limit = 5000 ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s AND status NOT IN (%s, %s) LIMIT %d', $before, self::STATUS_PENDING, self::STATUS_APPROVED, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}
}
