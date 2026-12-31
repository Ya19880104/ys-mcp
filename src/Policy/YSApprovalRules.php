<?php
/**
 * 核准規則：依角色決定「本人可以核准自己的 AI 送來的單」「只有管理員能核准」或「不用核准（直接執行）」（設計稿 §4；1.4.0 加 none）
 *
 * 存在設定表的 approval_rules：{ <角色>: "self" | "admin" | "none" }，沒列的角色＝admin。預設 administrator＝self（1.4.0 不變）。
 * - 一個人有多個角色時取最寬的：none ＞ self ＞ admin（rule_for_user）。多站超級管理員至少是 self。
 * - 使用者的規則是 self 或 none，就能在「連線 AI 助理 → 我的核准單」核准綁自己的單。
 * - 1.4.0：規則是 none 的帳號，AI 的呼叫直接執行、不開核准單（授權設要核准的、破壞性的、條件核准、動態政策的路由核准、核准鎖都一樣；
 *   YSToolCaller 依 rule_outcome() 決定，稽核標 NONE_NOTE）。例外照樣開單：「永遠要核准」的工具與依輸入判成破壞性的呼叫
 *  （動到金額或清掉資料、做了還原不了，只限網站管理員核准），以及寫入原始 HTML 的呼叫（本人可以核准）。
 *   這一次要先備份資料庫（YSPreBackup）時，系統代為核准（核准單 decided_by＝本人），備份完成才執行。
 * - 網站管理員在「MCP 主控台 → 核准單」可核准全站的單（沿用 YSAgentRepository::can_manage；1.4.3 起系統設定沒有核准佇列）。
 * - 只有管理員能核准的人：個人頁的破壞性工具鎖在「要核准」，不能自己改成自動（YSConnectAjax）；
 *   執行時也再檢查一次（YSToolCaller::approval_locked：授權不是管理員設的就一律要核准）。
 * - 「永遠要核准」清單裡的工具（YSAbilityPolicy::is_always_approval）一律只有管理員能核准，本人一律不能核准（admin_only_ability）。
 * - 1.2.0：依輸入判成破壞性的單（例：Elementor 刪元素、改頁首）也一樣只有管理員能核准（admin_only_why／admin_only_row，看核准單）。
 *
 * @package YangSheep\MCP\Policy
 */

namespace YangSheep\MCP\Policy;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSApprovalRules {

	/** 本人可以核准自己的 AI 送來的單。 */
	public const SELF = 'self';

	/** 只有管理員能核准。 */
	public const ADMIN = 'admin';

	/** 1.4.0：不用核准（直接執行）。 */
	public const NONE = 'none';

	/** 顯示文字。 */
	public const LABELS = [
		self::SELF  => '本人可以核准自己的 AI 送來的單',
		self::ADMIN => '只有管理員能核准',
		self::NONE  => '不用核准（直接執行）',
	];

	/**
	 * 1.8.0：核准規則的顯示文字（目前畫面的語言）。
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return [
			self::SELF  => __( '本人可以核准自己的 AI 送來的單', 'ys-mcp' ),
			self::ADMIN => __( '只有管理員能核准', 'ys-mcp' ),
			self::NONE  => __( '不用核准（直接執行）', 'ys-mcp' ),
		];
	}

	/** 規則的寬鬆程度（多個角色取最大的）。 */
	private const RANK = [
		self::ADMIN => 0,
		self::SELF  => 1,
		self::NONE  => 2,
	];

	/** 預設規則。 */
	public const DEFAULT_RULES = [ 'administrator' => self::SELF ];

	/** 1.4.0：依核准規則直接執行時，稽核訊息的開頭。 */
	public const NONE_NOTE = '依核准規則不用核准';

	/** NONE_NOTE 的翻譯（1.8.0）。 */
	public static function none_note(): string {
		return __( '依核准規則不用核准', 'ys-mcp' );
	}

	/** rule_outcome()：照常走核准（開單或消耗核准單）。 */
	public const OUTCOME_APPROVAL = 'approval';

	/** rule_outcome()：直接執行、不開單。 */
	public const OUTCOME_DIRECT = 'direct';

	/** rule_outcome()：系統代為核准，先備份資料庫、完成才執行。 */
	public const OUTCOME_BACKUP = 'backup';

	/**
	 * 目前的規則（已清理）。
	 *
	 * @return array<string, string>
	 */
	public static function rules(): array {
		return self::normalize( YSSettings::get( 'approval_rules' ) );
	}

	/**
	 * 存規則。
	 *
	 * @param array<string, mixed> $rules 角色 => self／admin／none。
	 */
	public static function save( array $rules ): bool {
		return YSSettings::set( 'approval_rules', self::normalize( $rules ) );
	}

	/**
	 * 1.4.0：是不是認得的規則值（self、admin、none；後台儲存前用這個擋，不認得的整批拒收）。
	 *
	 * @param mixed $rule 值。
	 */
	public static function valid( $rule ): bool {
		return is_string( $rule ) && isset( self::LABELS[ $rule ] );
	}

	/**
	 * 清理：角色鍵格式同存取政策；值不認得一律當 admin（只會更嚴；1.4.0 之前存的 self、admin 照讀）。最多 200 筆。
	 *
	 * @param mixed $raw 原始值。
	 * @return array<string, string>
	 */
	public static function normalize( $raw ): array {
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $role => $rule ) {
			$role = (string) $role;
			if ( ! preg_match( '/^[a-z0-9_-]{1,64}$/', $role ) ) {
				continue;
			}
			$out[ $role ] = self::valid( $rule ) ? (string) $rule : self::ADMIN;
			if ( count( $out ) >= YSAccessPolicy::MAX_ENTRIES ) {
				break;
			}
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * 某個角色的規則（沒列＝admin；self、admin、none）。
	 *
	 * @param string $role 角色。
	 */
	public static function rule_for_role( string $role ): string {
		return self::rules()[ $role ] ?? self::ADMIN;
	}

	/**
	 * 這個工具的單是不是一律只有管理員能核准（「永遠要核准」清單，含第三方用 meta ys_always_approval 宣告的）。
	 * 工具已經不在（外掛停用）時只看名稱清單。
	 *
	 * @param string $ability ability 名稱。
	 */
	public static function admin_only_ability( string $ability ): bool {
		$obj = function_exists( 'wp_get_ability' ) ? wp_get_ability( $ability ) : null;
		return $obj instanceof \WP_Ability ? YSAbilityPolicy::is_always_approval( $obj ) : YSAbilityPolicy::is_always_approval_name( $ability );
	}

	/**
	 * 本人能不能核准這張單（核准規則允許本人核准，而且工具不在「永遠要核准」清單）。
	 * 只看工具；依輸入判成破壞性的單另外看 admin_only_row()。
	 *
	 * @param int    $user_id 本人。
	 * @param string $ability ability 名稱。
	 */
	public static function can_self_approve_ability( int $user_id, string $ability ): bool {
		return self::can_self_approve( $user_id ) && ! self::admin_only_ability( $ability );
	}

	/**
	 * 1.2.0：這張單為什麼只有網站管理員能核准（不是的話回空字串）：工具在「永遠要核准」清單，或這次的輸入被判成破壞性
	 *（YSToolCaller::input_escalation，例：Elementor 刪元素、改頁首；原因存在核准單預覽，YSApprovalPreview::escalation）。
	 * 我的核准單、MCP 主控台、核准列表、AI 收到的訊息都用這個判斷；網站管理員（1.4.3 起在任何核准頁）與 WP-CLI（有主機權限的人）照舊可以核准。
	 *
	 * @param array<string, mixed> $row 核准單（整列或列表的列，至少 id、ability）。
	 */
	public static function admin_only_why( array $row ): string {
		if ( self::admin_only_ability( (string) ( $row['ability'] ?? '' ) ) ) {
			return __( '這個工具在「永遠要核准」清單裡', 'ys-mcp' );
		}
		return YSApprovalPreview::escalation( $row );
	}

	/**
	 * 1.2.0：這張單是不是只有網站管理員能核准（admin_only_why() 不是空字串）。
	 *
	 * @param array<string, mixed> $row 核准單（整列或列表的列）。
	 */
	public static function admin_only_row( array $row ): bool {
		return '' !== self::admin_only_why( $row );
	}

	/**
	 * 1.4.0：這個帳號的核准規則（各角色的規則取最寬：none ＞ self ＞ admin；沒列的角色＝admin；多站超級管理員至少 self）。
	 * 沒有帳號（0、已刪除）回 admin。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function rule_for_user( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return self::ADMIN;
		}
		$best = is_multisite() && is_super_admin( $user_id ) ? self::SELF : self::ADMIN;
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return $best;
		}
		$rules = self::rules();
		foreach ( (array) $user->roles as $role ) {
			$rule = $rules[ (string) $role ] ?? self::ADMIN;
			if ( self::RANK[ $rule ] > self::RANK[ $best ] ) {
				$best = $rule;
			}
		}
		return $best;
	}

	/**
	 * 這個帳號能不能核准自己的 AI 送來的單（規則是 self 或 none；多站超級管理員一律可以）。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function can_self_approve( int $user_id ): bool {
		return self::ADMIN !== self::rule_for_user( $user_id );
	}

	/**
	 * 1.4.0：這個帳號的 AI 呼叫是不是依核准規則不用核准（規則是 none）。例外見 rule_outcome()。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function skips_approval( int $user_id ): bool {
		return self::NONE === self::rule_for_user( $user_id );
	}

	/**
	 * 1.4.0：這一次本來要核准的呼叫，依核准規則怎麼處理。純函式。
	 * - 規則不是 none：照常核准（OUTCOME_APPROVAL）。
	 * - 永遠要核准的工具、依輸入判成破壞性的呼叫：照常核准，只限網站管理員（動到金額或清掉資料、做了還原不了，所以保留）。
	 * - 寫入原始 HTML（YSHtmlGuard 記下待核准的不安全 HTML）：照常核准（本人可以核准；核准單只放行單上記的內容）。
	 * - 這一次要先備份資料庫（YSPreBackup::plan()['required']）：系統代為核准、備份完成才執行（OUTCOME_BACKUP）。
	 * - 其他：直接執行（OUTCOME_DIRECT）。
	 *
	 * @param bool $none      綁定帳號的規則是 none。
	 * @param bool $always    工具在「永遠要核准」清單（含 filter、meta、模組宣告）。
	 * @param bool $escalated 這一次依輸入判成破壞性（YSToolCaller::input_escalation 有原因）。
	 * @param bool $raw_html  這一次有待核准的原始 HTML。
	 * @param bool $backup    這一次要先備份資料庫。
	 */
	public static function rule_outcome( bool $none, bool $always, bool $escalated, bool $raw_html, bool $backup ): string {
		if ( ! $none || $always || $escalated || $raw_html ) {
			return self::OUTCOME_APPROVAL;
		}
		return $backup ? self::OUTCOME_BACKUP : self::OUTCOME_DIRECT;
	}
}
