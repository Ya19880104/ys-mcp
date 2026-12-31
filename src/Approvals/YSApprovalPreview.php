<?php
/**
 * 核准單的「人看得懂的預覽」
 *
 * 開核准單時呼叫 filter `ys_mcp_approval_preview`，讓工具包補上改之前與改之後、會刪掉什麼、會寄哪些信等說明：
 *
 *     add_filter( 'ys_mcp_approval_preview', function ( $preview, string $ability_name, $input, \WP_Ability $ability ) {
 *         if ( 'my-plugin/do-thing' !== $ability_name ) {
 *             return $preview;
 *         }
 *         return [
 *             'summary'  => '一行摘要（列表直接顯示）',
 *             'rows'     => [ [ 'label' => '原價', 'value' => '1,200 → 990', 'tone' => 'normal' ] ],
 *             'warnings' => [ '會寄信給顧客' ],
 *             'notes'    => [ '選填：表格下面的灰字說明，不算警示（1.5.0）' ],
 *         ];
 *     }, 10, 4 );
 *
 * 本外掛的工具包在 ability 定義寫 `preview` 回呼（存在 meta.ys_preview），由 YSPackRegistry 掛在同一個 filter 上。
 *
 * 規則：
 * - 預覽只准讀：整段在 YSReadOnlyGuard 底下跑，寫入的 SQL 一律被擋（次數記在預覽裡）。
 * - 失敗（例外、回 WP_Error、格式不對）也照樣開單，預覽裡寫「預覽產生失敗」與原因，核准頁照樣顯示完整參數。
 * - 長度有上限（摘要 200 字、最多 60 列、每列值 4,000 字、最多 20 則警示、10 則灰字說明），超過的截斷並標示。
 * - 存成 JSON（approvals.human_preview）；摘要另存 preview_summary，有警示或紅色列時 preview_alert=1（列表醒目標示）。
 *
 * @package YangSheep\MCP\Approvals
 */

namespace YangSheep\MCP\Approvals;

use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Security\YSErrorSanitizer;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Security\YSReadOnlyGuard;

defined( 'ABSPATH' ) || exit;

final class YSApprovalPreview {

	/** filter 名稱。 */
	public const FILTER = 'ys_mcp_approval_preview';

	public const MAX_SUMMARY  = 200;
	public const MAX_ROWS     = 60;
	public const MAX_LABEL    = 80;
	public const MAX_VALUE    = 4000;
	public const MAX_WARNINGS = 20;
	public const MAX_WARNING  = 500;
	public const MAX_REASON   = 300;
	public const MAX_NOTES    = 10;

	/**
	 * 1.8.0：同一句話的英文最長約是中文的 7.6 倍（日文 3.2 倍）。英文、日文的摘要、警告、說明、原因照這個倍數放寬字數上限，
	 * 中文放得下的內容換了語言也不會被截掉（tests/selftest-180-i18n.php 第 8 段逐句核對）。中文的上限不變。
	 */
	private const ROOM = 8;

	/** 1.8.0：列表用的摘要最多幾個字（資料表 preview_summary 是 varchar(255)；完整的摘要在 human_preview）。 */
	private const LIST_SUMMARY = 255;

	/** 列的語氣。 */
	public const TONES = [ 'normal', 'warning', 'danger' ];

	/**
	 * 1.2.0：存檔 JSON 裡「這張單只限網站管理員核准」的鍵（依輸入判成破壞性的單；值 true）與原因的鍵。
	 * 只由 YS MCP 在 normalize() 之後加（工具包的預覽經 normalize() 重建，帶不進這兩個鍵）；讀回看 escalation()。
	 */
	public const ADMIN_ONLY_KEY = 'ys_admin_only';
	public const REASON_KEY     = 'ys_escalation';

	/** 只有網站管理員能核准、而工具沒有寫原因時的說法（1.6.0）。 */
	public const ESCALATED = '這次改的內容影響比較大';

	/** ESCALATED 的翻譯（1.8.0）。 */
	public static function escalated(): string {
		return __( '這次改的內容影響比較大', 'ys-mcp' );
	}

	/**
	 * 1.4.0：工具預覽回的伺服器端紀錄（例：商品匯入每列預覽時的比對結果），鍵 ys_state、值是陣列。
	 * 不經 normalize()、不顯示（decode() 會丟掉），原樣存進核准單；執行時工具用 tool_state() 讀回比對。
	 */
	public const STATE_KEY = 'ys_state';

	/** 1.6.0：工具預覽回的 WP_Error，data 有這個鍵（true）＝寫不出核准的人看得懂的內容，這張單不開，錯誤直接回給 AI。 */
	public const NO_TICKET = 'ys_no_ticket';

	/**
	 * 1.4.0：系統依核准規則「不用核准」代為核准的單（YSToolCaller::rule_ticket）：存檔 JSON 標 ys_by_rule＝true。
	 * 只由 YS MCP 加（工具包的預覽經 normalize() 重建，帶不進這個鍵）；執行時綁定帳號的規則已經不是 none 就失效（by_rule() 讀回）。
	 */
	public const BY_RULE_KEY = 'ys_by_rule';

	/** 1.4.0：系統代核單沒有預覽時補的說明（with_by_rule()；without_by_rule() 拿掉）。 */
	public const BY_RULE_NOTE = '依核准規則不用核准，由系統代為核准。';

	/** 1.8.0：存檔時的說明可能是別的語言，補的那一句原文另存在這個鍵，without_by_rule() 照它拿掉。 */
	private const BY_RULE_NOTE_KEY = 'ys_by_rule_note';

	/** 1.8.0：備份列是「系統代為核准」那一句的記號（列的 mark；不看文字，換語言也認得）。 */
	private const MARK_BY_RULE = 'by_rule';

	/**
	 * 1.8.0：目前語言的字數上限：中文照原本的，英文、日文放寬。給預覽裡會自己先截一次的工具包用同一個算法。
	 *
	 * @param int $max 中文的上限。
	 */
	public static function room( int $max ): int {
		return 'zh' === YSI18n::current() ? $max : $max * self::ROOM;
	}

	/**
	 * 1.8.0：核准列表用的摘要（截到欄位放得下；完整的在展開的預覽裡）。
	 *
	 * @param string $summary 預覽的摘要。
	 */
	public static function list_summary( string $summary ): string {
		return self::cut( $summary, self::LIST_SUMMARY );
	}

	/**
	 * 產生預覽（不會丟例外）。
	 *
	 * @param \WP_Ability $ability     ability。
	 * @param mixed       $input       已驗證的輸入。
	 * @param string      $backup_note 1.1.0：執行前備份的說明（YSPreBackup::plan()；空字串＝不加）。
	 * @param string      $escalation  1.2.0：依輸入判成破壞性的原因（YSToolCaller::input_escalation()；空字串＝沒有）。
	 * @return array{summary: string, alert: bool, json: string, stop?: \WP_Error} stop：工具說不要開這張單（NO_TICKET）。
	 */
	public static function build( \WP_Ability $ability, $input, string $backup_note = '', string $escalation = '' ): array {
		$name = $ability->get_name();
		try {
			$run = YSReadOnlyGuard::run(
				static function () use ( $name, $input, $ability ) {
					/**
					 * 核准單的人看得懂的預覽。只准用唯讀查詢；回 null＝沒有預覽。
					 *
					 * @param array|\WP_Error|null $preview      目前的預覽（null＝還沒有人提供）。
					 * @param string               $ability_name ability 名稱。
					 * @param mixed                $input        已驗證、正規化的輸入（不含 _ys_approval_id）。
					 * @param \WP_Ability          $ability      ability。
					 */
					return apply_filters( self::FILTER, null, $name, $input, $ability );
				}
			);
			$raw     = $run['result'];
			$blocked = (int) $run['blocked'];
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：核准預覽 ' . $name . ' 拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$raw     = new \WP_Error( 'preview_exception', __( '產生預覽時發生未預期的錯誤。', 'ys-mcp' ) );
			$blocked = 0;
		}
		if ( self::no_ticket( $raw ) ) {
			return [ 'summary' => '', 'alert' => false, 'json' => '', 'stop' => $raw ];
		}
		$preview = self::with_escalation( self::with_backup_note( self::with_raw_html( self::normalize( $raw ), YSHtmlGuard::pending() ), $backup_note ), $escalation );
		if ( null === $preview ) {
			return [ 'summary' => '', 'alert' => false, 'json' => '' ];
		}
		// 要核准的不安全 HTML 的鍵存進核准單：執行時只放行這些（YSToolCaller 讀回，YSHtmlGuard::begin_execute）。後台不顯示這一欄。
		$keys = YSHtmlGuard::pending_keys();
		if ( [] !== $keys ) {
			$preview['raw_html_keys'] = $keys;
		}
		// 1.4.0：工具的伺服器端紀錄（STATE_KEY）原樣存，執行時 tool_state() 讀回。
		if ( is_array( $raw ) && is_array( $raw[ self::STATE_KEY ] ?? null ) ) {
			$preview[ self::STATE_KEY ] = $raw[ self::STATE_KEY ];
		}
		if ( $blocked > 0 ) {
			$preview['notes'][] = sprintf( /* translators: %s: 次數 */ __( '產生預覽時有 %s 個寫入被擋下（預覽只准讀，資料沒有變動）。', 'ys-mcp' ), $blocked );
		}
		$json = wp_json_encode( $preview, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( ! is_string( $json ) && '' !== trim( $escalation ) ) {
			// 預覽編不成 JSON 時，只限網站管理員的標記不能跟著不見：只存原因那一份。
			$preview = (array) self::with_escalation( null, $escalation );
			$json    = wp_json_encode( $preview, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		}
		return [
			'summary' => self::list_summary( (string) $preview['summary'] ),
			'alert'   => self::is_alert( $preview ),
			'json'    => is_string( $json ) ? $json : '',
		];
	}

	/**
	 * 1.6.0：工具的預覽是不是說「先不要開核准單」（NO_TICKET；純函式）。其他錯誤照舊開單，在單上寫沒有預覽。
	 *
	 * @param mixed $preview 工具回的預覽。
	 */
	public static function no_ticket( $preview ): bool {
		$data = is_wp_error( $preview ) ? $preview->get_error_data() : null;
		return is_array( $data ) && true === ( $data[ self::NO_TICKET ] ?? null );
	}

	/**
	 * 0.3.0-beta.9：這次要寫入不安全的 HTML（允許原始 HTML 已開，YSHtmlGuard::pending()）時，預覽最前面加一列紅色（danger）
	 * 與一條警告；工具沒有提供預覽時也補一份。純函式，方便測試。
	 *
	 * @param array<string, mixed>|null $preview normalize() 的結果。
	 * @param string[]                  $raw     要核准的不安全 HTML。
	 * @return array<string, mixed>|null
	 */
	public static function with_raw_html( ?array $preview, array $raw ): ?array {
		if ( [] === $raw ) {
			return $preview;
		}
		if ( null === $preview ) {
			$preview = [
				'summary'  => '',
				'rows'     => [],
				'warnings' => [],
				'error'    => '',
				'notes'    => [],
			];
		}
		$all  = array_values( array_unique( array_map( 'strval', $raw ) ) );
		$list = array_slice( $all, 0, 12 );
		array_unshift(
			$preview['rows'],
			[
				'label' => sprintf( /* translators: %s: 幾處 */ __( '不安全的 HTML（%s 處）', 'ys-mcp' ), count( $raw ) ),
				'value' => self::cut( implode( "\n", $list ) . ( count( $all ) > 12 ? "\n" . __( '…只列前 12 處，其他的請看下面的完整參數', 'ys-mcp' ) : '' ), 2000 ),
				'tone'  => 'danger',
			]
		);
		array_unshift( $preview['warnings'], __( '這次會寫入不安全的 HTML（事件屬性、script、外部嵌入或 javascript: 網址）：只有「允許原始 HTML」打開時才收。請確認是你自己要放的內容，不是 AI 被網頁或文件裡的指示誘導寫進去的。', 'ys-mcp' ) );
		if ( '' === (string) $preview['summary'] ) {
			$preview['summary'] = sprintf( /* translators: %s: 幾處 */ __( '寫入不安全的 HTML（%s 處）', 'ys-mcp' ), count( $raw ) );
		}
		return $preview;
	}

	/**
	 * 1.1.0：破壞性操作的資料庫備份說明（YSPreBackup）放在預覽最前面一列（黃色）。工具沒有提供預覽時也補一份。純函式。
	 *
	 * @param array<string, mixed>|null $preview 預覽。
	 * @param string                    $note    說明（空字串＝不加）。
	 * @return array<string, mixed>|null
	 */
	public static function with_backup_note( ?array $preview, string $note ): ?array {
		if ( '' === $note ) {
			return $preview;
		}
		if ( null === $preview ) {
			$preview = [
				'summary'  => '',
				'rows'     => [],
				'warnings' => [],
				'error'    => '',
				'notes'    => [],
			];
		}
		array_unshift(
			$preview['rows'],
			[
				'label' => YSPreBackup::row_label(),
				'value' => YSPreBackup::note_label( $note ),
				'tone'  => 'warning',
			] + ( YSPreBackup::NOTE_BY_RULE === $note ? [ 'mark' => self::MARK_BY_RULE ] : [] )
		);
		return $preview;
	}

	/**
	 * 1.2.0 審查 S4／M6：依輸入判成破壞性的單：警示最前面寫原因（例「operations 第 2 項是 delete」「目標是全站區塊（…header）」），
	 * 說明只限網站管理員核准；標 ys_admin_only＝true、ys_escalation＝原因（escalation() 讀回）。工具沒有提供預覽時也補一份。純函式。
	 *
	 * @param array<string, mixed>|null $preview 預覽。
	 * @param string                    $reason  原因（空字串＝不加）。
	 * @return array<string, mixed>|null
	 */
	public static function with_escalation( ?array $preview, string $reason ): ?array {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			return $preview;
		}
		if ( null === $preview ) {
			$preview = [
				'summary'  => '',
				'rows'     => [],
				'warnings' => [],
				'error'    => '',
				'notes'    => [],
			];
		}
		$reason = self::cut( self::one_line( $reason ), self::room( self::MAX_REASON ) );
		array_unshift( $preview['warnings'], sprintf( /* translators: %s: 原因 */ __( '%s。這張單只有網站管理員能核准。', 'ys-mcp' ), $reason ) );
		if ( '' === (string) $preview['summary'] ) {
			$preview['summary'] = self::cut( $reason, self::room( self::MAX_SUMMARY ) );
		}
		$preview[ self::ADMIN_ONLY_KEY ] = true;
		$preview[ self::REASON_KEY ]     = $reason;
		return $preview;
	}

	/**
	 * 1.2.0：這張單是不是依輸入判成破壞性（只限網站管理員核准）：是的話回原因，不是回空字串。
	 * 看 human_preview 全文（find() 讀的整列）；核准列表只讀摘要欄位，看 LIST_COLUMNS 算好的 ys_admin_only；
	 * 兩個都沒有又有單號時重讀整列。列表欄位沒有原因，回一般說明。
	 *
	 * @param array<string, mixed> $row 核准單（整列或列表的列）。
	 */
	public static function escalation( array $row ): string {
		if ( ! array_key_exists( 'human_preview', $row ) && ! array_key_exists( self::ADMIN_ONLY_KEY, $row ) && (int) ( $row['id'] ?? 0 ) > 0 ) {
			$full = YSApprovalRepository::find( (int) $row['id'] );
			$row  = is_array( $full ) ? $full : $row;
		}
		if ( array_key_exists( 'human_preview', $row ) ) {
			$json = (string) $row['human_preview'];
			$data = '' !== $json ? json_decode( $json, true ) : null;
			if ( ! is_array( $data ) || true !== ( $data[ self::ADMIN_ONLY_KEY ] ?? null ) ) {
				return '';
			}
			$reason = is_string( $data[ self::REASON_KEY ] ?? null ) ? trim( $data[ self::REASON_KEY ] ) : '';
			return '' !== $reason ? self::cut( self::one_line( $reason ), self::MAX_REASON * self::ROOM ) : self::escalated(); // 存檔時的語言可能和現在不同，讀回用最寬的。
		}
		return ! empty( $row[ self::ADMIN_ONLY_KEY ] ) ? self::escalated() : '';
	}

	/**
	 * 1.4.0：存檔 JSON 加上「系統依核准規則代為核准」的標記（BY_RULE_KEY）；沒有預覽（空字串、解不開）時補一份只有標記與說明的。純函式。
	 *
	 * @param string $json build() 的 json。
	 */
	public static function with_by_rule( string $json ): string {
		$data = '' !== $json ? json_decode( $json, true ) : null;
		$note = __( '依核准規則不用核准，由系統代為核准。', 'ys-mcp' );
		if ( ! is_array( $data ) ) {
			$data = [
				'summary'              => '',
				'rows'                 => [],
				'warnings'             => [],
				'error'                => '',
				'notes'                => [ $note ],
				self::BY_RULE_NOTE_KEY => $note,
			];
		}
		$data[ self::BY_RULE_KEY ] = true;
		$out                       = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		// 編不成 JSON 時只存標記與說明（標記不能跟著不見：沒有標記的代核單會被當成人親自核准的）。
		return is_string( $out ) ? $out : (string) wp_json_encode(
			[
				'summary'              => '',
				'rows'                 => [],
				'warnings'             => [],
				'error'                => '',
				'notes'                => [ $note ],
				self::BY_RULE_NOTE_KEY => $note,
				self::BY_RULE_KEY      => true,
			],
			JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * 1.4.0：拿掉「系統依核准規則代為核准」的標記（系統代核失敗、單還在待核准時用：之後由人親自核准的照一般單處理）。
	 * 預覽裡的代核說明一起改掉：備份列改回「核准後會先備份」、拿掉 with_by_rule() 補的說明。純函式；解不開回原字串。
	 *
	 * @param string $json 存檔的 human_preview。
	 */
	public static function without_by_rule( string $json ): string {
		$data = '' !== $json ? json_decode( $json, true ) : null;
		if ( ! is_array( $data ) ) {
			return $json;
		}
		unset( $data[ self::BY_RULE_KEY ] );
		if ( isset( $data['rows'] ) && is_array( $data['rows'] ) ) {
			foreach ( $data['rows'] as $i => $row ) {
				// 1.8.0 起看記號；之前開的單沒有記號，看原文。
				if ( is_array( $row ) && ( self::MARK_BY_RULE === ( $row['mark'] ?? null ) || YSPreBackup::NOTE_BY_RULE === ( $row['value'] ?? null ) ) ) {
					$data['rows'][ $i ]['value'] = YSPreBackup::note_label( YSPreBackup::NOTE_WILL_BACKUP );
					unset( $data['rows'][ $i ]['mark'] );
				}
			}
		}
		if ( isset( $data['notes'] ) && is_array( $data['notes'] ) ) {
			$ours          = [ self::BY_RULE_NOTE, $data[ self::BY_RULE_NOTE_KEY ] ?? self::BY_RULE_NOTE ];
			$data['notes'] = array_values( array_filter( $data['notes'], static fn( $note ): bool => ! in_array( $note, $ours, true ) ) );
		}
		unset( $data[ self::BY_RULE_NOTE_KEY ] );
		$out = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		return is_string( $out ) ? $out : $json;
	}

	/**
	 * 1.4.0：這張單是不是系統依核准規則「不用核准」代為核准的（human_preview 有 BY_RULE_KEY＝true）。
	 * 列表的列沒有 human_preview 時用單號重讀整列。
	 *
	 * @param array<string, mixed> $row 核准單。
	 */
	public static function by_rule( array $row ): bool {
		if ( ! array_key_exists( 'human_preview', $row ) && (int) ( $row['id'] ?? 0 ) > 0 ) {
			$full = YSApprovalRepository::find( (int) $row['id'] );
			$row  = is_array( $full ) ? $full : $row;
		}
		$json = (string) ( $row['human_preview'] ?? '' );
		$data = '' !== $json ? json_decode( $json, true ) : null;
		return is_array( $data ) && true === ( $data[ self::BY_RULE_KEY ] ?? null );
	}

	/**
	 * filter 的結果 → 存檔格式（純函式，方便測試）。null＝沒有預覽。
	 *
	 * @param mixed $raw    filter 回傳值。
	 * @param bool  $stored 1.8.0：是不是讀回存檔的（存檔時的語言可能和現在不同，字數上限用最寬的）。
	 * @return array{summary: string, rows: array<int, array{label: string, value: string, tone: string}>, warnings: string[], error: string, notes: string[]}|null
	 */
	public static function normalize( $raw, bool $stored = false ): ?array {
		$room = static fn( int $max ): int => $stored ? $max * self::ROOM : self::room( $max );
		$out = [
			'summary'  => '',
			'rows'     => [],
			'warnings' => [],
			'error'    => '',
			'notes'    => [],
		];
		if ( null === $raw || [] === $raw ) {
			return null;
		}
		if ( is_wp_error( $raw ) ) {
			$out['error'] = self::cut( YSErrorSanitizer::clean( $raw->get_error_message(), $room( self::MAX_WARNING ) ), $room( self::MAX_WARNING ) );
			if ( '' === $out['error'] ) {
				$out['error'] = __( '預覽產生失敗。', 'ys-mcp' );
			}
			$out['summary'] = __( '（預覽產生失敗）', 'ys-mcp' );
			return $out;
		}
		if ( ! is_array( $raw ) ) {
			$out['error']   = __( '工具包回傳的預覽格式不對。', 'ys-mcp' );
			$out['summary'] = __( '（預覽產生失敗）', 'ys-mcp' );
			return $out;
		}
		$out['summary'] = self::cut( self::one_line( self::text( $raw['summary'] ?? '' ) ), $room( self::MAX_SUMMARY ) );

		$rows = is_array( $raw['rows'] ?? null ) ? array_values( $raw['rows'] ) : [];
		foreach ( $rows as $i => $row ) {
			if ( $i >= self::MAX_ROWS ) {
				$out['notes'][] = sprintf( /* translators: %s: 列數 */ __( '還有 %s 列沒有顯示。', 'ys-mcp' ), count( $rows ) - self::MAX_ROWS );
				break;
			}
			if ( ! is_array( $row ) ) {
				continue;
			}
			$tone          = (string) ( $row['tone'] ?? 'normal' );
			$out['rows'][] = [
				'label' => self::cut( self::one_line( self::text( $row['label'] ?? '' ) ), $room( self::MAX_LABEL ) ),
				'value' => self::cut( self::text( $row['value'] ?? '' ), self::MAX_VALUE ),
				'tone'  => in_array( $tone, self::TONES, true ) ? $tone : 'normal',
			];
		}

		$warnings = is_array( $raw['warnings'] ?? null ) ? array_values( $raw['warnings'] ) : [];
		foreach ( $warnings as $i => $warning ) {
			if ( $i >= self::MAX_WARNINGS ) {
				$out['notes'][] = sprintf( /* translators: %s: 則數 */ __( '還有 %s 則警示沒有顯示。', 'ys-mcp' ), count( $warnings ) - self::MAX_WARNINGS );
				break;
			}
			$text = self::cut( self::text( $warning ), $room( self::MAX_WARNING ) );
			if ( '' !== trim( $text ) ) {
				$out['warnings'][] = $text;
			}
		}
		if ( '' === $out['summary'] && [] === $out['rows'] && [] === $out['warnings'] ) {
			return null;
		}
		$out['notes'] = array_slice( array_merge( $out['notes'], self::notes( $raw['notes'] ?? null, $room( self::MAX_WARNING ) ) ), 0, self::MAX_NOTES );
		return $out;
	}

	/**
	 * 灰字說明（1.5.0）：每則清成一行文字，空的不要。
	 *
	 * @param mixed $raw 工具或存檔給的 notes。
	 * @param int   $max 每則最多幾個字。
	 * @return string[]
	 */
	private static function notes( $raw, int $max ): array {
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $note ) {
			$text = self::cut( self::one_line( self::text( $note ) ), $max );
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}
		return $out;
	}

	/**
	 * 是否要在列表醒目標示（有警示、紅色列或預覽失敗）。
	 *
	 * @param array<string, mixed> $preview normalize() 的結果。
	 */
	public static function is_alert( array $preview ): bool {
		if ( [] !== ( $preview['warnings'] ?? [] ) || '' !== (string) ( $preview['error'] ?? '' ) ) {
			return true;
		}
		foreach ( (array) ( $preview['rows'] ?? [] ) as $row ) {
			if ( 'danger' === ( $row['tone'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 存檔的 JSON → 陣列（壞掉回 null）。
	 *
	 * @param string|null $json human_preview。
	 * @return array<string, mixed>|null
	 */
	public static function decode( ?string $json ): ?array {
		if ( null === $json || '' === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		return is_array( $data ) ? self::normalize_stored( $data ) : null;
	}

	/**
	 * 0.3.0-beta.9：核准單記的不安全 HTML 的鍵（build() 存的 raw_html_keys；沒有、壞掉回空陣列＝執行時一個都不放行）。
	 *
	 * @param string|null $json human_preview。
	 * @return string[]
	 */
	public static function raw_html_keys( ?string $json ): array {
		$data = null === $json || '' === $json ? null : json_decode( $json, true );
		$keys = is_array( $data ) && isset( $data['raw_html_keys'] ) && is_array( $data['raw_html_keys'] ) ? $data['raw_html_keys'] : [];
		return array_values( array_map( 'strval', array_filter( $keys, 'is_string' ) ) );
	}

	/**
	 * 1.4.0：核准單記的工具伺服器端紀錄（build() 存的 STATE_KEY；沒有或壞掉回 null）。
	 *
	 * @param string|null $json human_preview。
	 * @return array<mixed>|null
	 */
	public static function tool_state( ?string $json ): ?array {
		$data = null === $json || '' === $json ? null : json_decode( $json, true );
		return is_array( $data ) && is_array( $data[ self::STATE_KEY ] ?? null ) ? $data[ self::STATE_KEY ] : null;
	}

	/**
	 * 後台核准頁用的 HTML（全部 escape，逐字顯示）。
	 *
	 * 一般列（tone＝normal）的值包成可收合的框（clampable()）；警示、黃色／紅色列、錯誤一律整段顯示，不收合。
	 *
	 * @param array<string, mixed>|null $preview decode() 的結果。
	 */
	public static function render_html( ?array $preview ): string {
		if ( null === $preview ) {
			return '<p class="ysca-field__hint">' . esc_html__( '這個工具沒有提供預覽，請看下面的完整參數。', 'ys-mcp' ) . '</p>';
		}
		// 1.2.2：展開區塊一律一般文字（不用帶色的說明框、粗黑字），標題跟表格欄名同一種樣式（ys-mcp-detail__label）。
		$out = '<div class="ys-mcp-human-preview">';
		if ( '' !== $preview['summary'] ) {
			$out .= '<p class="ys-mcp-human-preview__summary">' . self::esc_literal( $preview['summary'] ) . '</p>';
		}
		if ( '' !== $preview['error'] ) {
			$out .= '<p class="ys-mcp-detail__note">' . sprintf( /* translators: %s: 原因 */ esc_html__( '預覽產生失敗：%s。請看下面的完整參數再決定。', 'ys-mcp' ), self::esc_literal( $preview['error'] ) ) . '</p>';
		}
		if ( [] !== $preview['warnings'] ) {
			$out .= '<p class="ys-mcp-detail__label">' . esc_html__( '注意', 'ys-mcp' ) . '</p><ul class="ys-mcp-human-preview__warnings">';
			foreach ( $preview['warnings'] as $warning ) {
				$out .= '<li>' . self::esc_literal( $warning ) . '</li>';
			}
			$out .= '</ul>';
		}
		if ( [] !== $preview['rows'] ) {
			$out .= '<table class="ysca-table ys-admin-table--compact ys-mcp-human-preview__rows"><tbody>';
			foreach ( $preview['rows'] as $row ) {
				$normal = 'normal' === $row['tone'];
				$tone   = $normal ? '' : ' class="is-' . esc_attr( $row['tone'] ) . '"';
				$value  = $normal ? self::clampable( $row['value'], 'ys-mcp-pre-wrap' ) : '<span class="ys-mcp-pre-wrap">' . self::esc_literal( $row['value'] ) . '</span>';
				$out   .= '<tr' . $tone . '><th scope="row">' . self::esc_literal( $row['label'] ) . '</th><td>' . $value . '</td></tr>';
			}
			$out .= '</tbody></table>';
		}
		foreach ( $preview['notes'] as $note ) {
			$out .= '<p class="ysca-field__hint">' . self::esc_literal( $note ) . '</p>';
		}
		return $out . '</div>';
	}

	/**
	 * 核准頁的跳脫：逐字顯示。
	 *
	 * esc_html() 不會重複編碼，內容裡已經是實體的 `&#92;`、`&amp;` 會原樣留著，瀏覽器顯示時又解成 `\`、`&`，
	 * 核准者看到的就不是原文。這裡連 `&` 一起跳脫，`&#92;` 顯示出來還是 `&#92;`。
	 * 沒有實體的一般文字，結果和 esc_html() 一樣（ENT_QUOTES：單引號是 &#039;）。
	 * 不合法的 UTF-8 換成 U+FFFD，不像 esc_html() 整段變空白。
	 *
	 * @param string $text 原文。
	 */
	public static function esc_literal( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
	}

	/**
	 * 可收合的長內容（核准單一般列的值、核准列表的摘要）。
	 *
	 * 伺服器端只輸出框與預設隱藏的「展開」按鈕；assets/js/ys-mcp-admin.js 量過內容真的超過三行，
	 * 才加中央樣式的 ysca-line-clamp-3 並顯示按鈕。量不到高度（或沒有 JS）時不收，內容照樣全部顯示。
	 *
	 * @param string $text  原文（這裡跳脫）。
	 * @param string $class 外框的 class（本外掛既有的 class）。
	 */
	public static function clampable( string $text, string $class ): string {
		return '<div class="' . esc_attr( $class ) . '" data-ys-mcp-clamp>' . self::esc_literal( $text ) . '</div>'
			. '<button type="button" class="ysca-btn ysca-btn--sm ysca-btn--outline" data-ys-mcp-clamp-toggle aria-expanded="false" hidden>' . esc_html__( '展開', 'ys-mcp' ) . '</button>';
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 讀回存檔資料時再走一次清理（存檔內容理論上已清理過，這裡防資料表被直接改）。
	 *
	 * @param array<string, mixed> $data 資料。
	 * @return array<string, mixed>
	 */
	private static function normalize_stored( array $data ): array {
		$clean = self::normalize( $data, true ) ?? [
			'summary'  => '',
			'rows'     => [],
			'warnings' => [],
			'error'    => '',
			'notes'    => array_slice( self::notes( $data['notes'] ?? null, self::MAX_WARNING * self::ROOM ), 0, self::MAX_NOTES ),
		];
		$clean['error'] = self::cut( self::text( $data['error'] ?? '' ), self::MAX_WARNING * self::ROOM );
		return $clean;
	}

	/**
	 * 任意值 → 字串（陣列與物件轉 JSON）。
	 *
	 * @param mixed $value 值。
	 */
	private static function text( $value ): string {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( null === $value ) {
			return '';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		$json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		return is_string( $json ) ? $json : '';
	}

	/**
	 * 換行換成空白。
	 *
	 * @param string $text 文字。
	 */
	private static function one_line( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * 截斷（字元數）。
	 *
	 * @param string $text 文字。
	 * @param int    $max  上限。
	 */
	private static function cut( string $text, int $max ): string {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$text = mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		}
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max - 1 ) . '…' : $text;
	}
}
