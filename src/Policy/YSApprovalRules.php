<?php
/**
 * 核准規則：依角色決定「本人可以核准自己的 AI 送來的單」或「只有管理員能核准」（設計稿 §4）
 *
 * 存在設定表的 approval_rules：{ <角色>: "self" | "admin" }，沒列的角色＝admin。預設 administrator＝self。
 * - 使用者任一角色是 self，就能在「連線 AI 助理 → 我的核准單」核准綁自己的單。
 * - 管理員在「MCP 系統設定 → 核准佇列」仍可核准全站的單（沿用 YSAgentRepository::can_manage）。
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

	/** 顯示文字。 */
	public const LABELS = [
		self::SELF  => '本人可以核准自己的 AI 送來的單',
		self::ADMIN => '只有管理員能核准',
	];

	/** 預設規則。 */
	public const DEFAULT_RULES = [ 'administrator' => self::SELF ];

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
	 * @param array<string, mixed> $rules 角色 => self／admin。
	 */
	public static function save( array $rules ): bool {
		return YSSettings::set( 'approval_rules', self::normalize( $rules ) );
	}

	/**
	 * 清理：角色鍵格式同存取政策；值不認得一律當 admin（只會更嚴）。最多 200 筆。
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
			$out[ $role ] = self::SELF === $rule ? self::SELF : self::ADMIN;
			if ( count( $out ) >= YSAccessPolicy::MAX_ENTRIES ) {
				break;
			}
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * 某個角色的規則（沒列＝admin）。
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
	 * 我的核准單、MCP 主控台、核准列表、AI 收到的訊息都用這個判斷；系統設定的核准佇列（網站管理員）與 WP-CLI（有主機權限的人）照舊可以核准。
	 *
	 * @param array<string, mixed> $row 核准單（整列或列表的列，至少 id、ability）。
	 */
	public static function admin_only_why( array $row ): string {
		if ( self::admin_only_ability( (string) ( $row['ability'] ?? '' ) ) ) {
			return '這個工具在「永遠要核准」清單裡';
		}
		$reason = YSApprovalPreview::escalation( $row );
		return '' !== $reason ? '這張單依輸入算破壞性操作（' . $reason . '）' : '';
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
	 * 這個帳號能不能核准自己的 AI 送來的單（任一角色是 self；多站超級管理員一律可以）。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function can_self_approve( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( is_multisite() && is_super_admin( $user_id ) ) {
			return true;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		$rules = self::rules();
		foreach ( (array) $user->roles as $role ) {
			if ( self::SELF === ( $rules[ (string) $role ] ?? self::ADMIN ) ) {
				return true;
			}
		}
		return false;
	}
}
