<?php
/**
 * 存取政策：哪些角色、哪些使用者可以用 MCP，以及各自的權限上限（設計稿 §4）
 *
 * 資料存在設定表的 access_policy：{ roles: { <角色>: 範圍 }, users: { <使用者 ID>: 範圍 } }，範圍見 YSToolScope。
 * - 允許：使用者有個人設定，或任一角色在政策裡。多站的超級管理員一律允許、上限＝全部。
 * - 權限上限：符合的角色與個人設定取聯集。有效工具＝代理授權 ∩ 上限 ∩ 綁定帳號的 WP 能力。
 * - ys_mcp_connect：user_has_cap 只在被問到這個能力時動態給「允許的人」，不寫進角色資料庫，政策一改立即生效。
 *
 * 閘門（tools/list、tools/call）經 YSRequestContext::grants() 呼叫 filter_grants()；被擋的原因用 deny_code() 判斷。
 *
 * @package YangSheep\MCP\Policy
 */

namespace YangSheep\MCP\Policy;

use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSAccessPolicy {

	/** 「連線 AI 助理」選單與個人 AJAX 用的動態能力。 */
	public const CAP = 'ys_mcp_connect';

	/** 稽核拒絕碼：綁定帳號不在政策裡。 */
	public const DENY_USER = 'policy_user_denied';

	/** 稽核拒絕碼：工具超出綁定帳號的權限上限。 */
	public const DENY_TOOL = 'policy_tool_denied';

	/** 角色或使用者各最多幾筆。 */
	public const MAX_ENTRIES = 200;

	/** 每筆最多逐一勾選幾個工具。 */
	public const MAX_TOOLS = 500;

	/** 新加入政策的角色或使用者的預設上限。 */
	public const NEW_ENTRY_SCOPE = [
		'presets' => [ 'read' ],
		'tools'   => [],
	];

	/** 預設政策：只有管理員、上限全部（等於升級前的行為）。 */
	public const DEFAULT_POLICY = [
		'roles' => [
			'administrator' => [
				'presets' => [ 'all' ],
				'tools'   => [],
			],
		],
		'users' => [],
	];

	/** @var array{roles: array<string, array>, users: array<int, array>}|null 同一請求內的快取。 */
	private static ?array $cache = null;

	/**
	 * 目前的政策（已清理）。
	 *
	 * @return array{roles: array<string, array{presets: string[], tools: string[]}>, users: array<int, array{presets: string[], tools: string[]}>}
	 */
	public static function policy(): array {
		if ( null === self::$cache ) {
			self::$cache = self::normalize_policy( YSSettings::get( 'access_policy' ) );
		}
		return self::$cache;
	}

	/**
	 * 存政策（先清理）。存完之後，原本被允許、現在不被允許的代理持有人（set_allowed、remove_entry 等讓他失去資格）：
	 * 名下代理的待核准與已核准未使用的核准單關閉、OAuth 權杖撤銷（代理與授權保留，金鑰由閘門擋；政策加回來時重新授權 OAuth）。
	 *
	 * @param array<string, mixed> $policy 政策。
	 */
	public static function save( array $policy ): bool {
		$owners = \YangSheep\MCP\Agents\YSAgentRepository::owner_ids();
		$before = array_values( array_filter( $owners, [ self::class, 'user_allowed' ] ) );
		$ok     = YSSettings::set( 'access_policy', self::normalize_policy( $policy ) );
		self::flush();
		if ( $ok ) {
			foreach ( $before as $user_id ) {
				if ( ! self::user_allowed( (int) $user_id ) ) {
					self::revoke_for_user( (int) $user_id );
				}
			}
		}
		return $ok;
	}

	/**
	 * 帳號失去使用 MCP 的資格時：名下每個代理的核准單關閉、OAuth 權杖撤銷。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return int 處理的代理數。
	 */
	public static function revoke_for_user( int $user_id ): int {
		$ids = \YangSheep\MCP\Agents\YSAgentRepository::ids_for_user( $user_id );
		foreach ( $ids as $agent_id ) {
			\YangSheep\MCP\OAuth\YSTokenRepository::revoke_for_agent( $agent_id );
			\YangSheep\MCP\Approvals\YSApprovalRepository::close_for_agent( $agent_id, __( '存取政策已收回', 'ys-mcp' ) );
		}
		return count( $ids );
	}

	/** 清快取（存檔後、測試還原後）。 */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * 政策的清理（YSSettings::sanitize 也用這個）：角色鍵 ^[a-z0-9_-]{1,64}$、使用者鍵是正整數，各最多 MAX_ENTRIES 筆。
	 *
	 * @param mixed $raw 原始值。
	 * @return array{roles: array<string, array{presets: string[], tools: string[]}>, users: array<int, array{presets: string[], tools: string[]}>}
	 */
	public static function normalize_policy( $raw ): array {
		$raw   = is_array( $raw ) ? $raw : [];
		$roles = [];
		foreach ( (array) ( $raw['roles'] ?? [] ) as $role => $scope ) {
			$role = (string) $role;
			if ( ! preg_match( '/^[a-z0-9_-]{1,64}$/', $role ) ) {
				continue;
			}
			$roles[ $role ] = YSToolScope::normalize_scope( $scope );
			if ( count( $roles ) >= self::MAX_ENTRIES ) {
				break;
			}
		}
		$users = [];
		foreach ( (array) ( $raw['users'] ?? [] ) as $user_id => $scope ) {
			$key = (string) $user_id;
			if ( ! preg_match( '/^[1-9][0-9]{0,19}$/', $key ) ) {
				continue;
			}
			$users[ (int) $key ] = YSToolScope::normalize_scope( $scope );
			if ( count( $users ) >= self::MAX_ENTRIES ) {
				break;
			}
		}
		ksort( $roles, SORT_STRING );
		ksort( $users, SORT_NUMERIC );
		return [
			'roles' => $roles,
			'users' => $users,
		];
	}

	/**
	 * 這個帳號可不可以用 MCP。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function user_allowed( int $user_id ): bool {
		return null !== self::ceiling( $user_id );
	}

	/**
	 * 權限上限：符合的角色與個人設定取聯集；不被允許時回 null。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return array{presets: string[], tools: string[]}|null
	 */
	public static function ceiling( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}
		if ( is_multisite() && is_super_admin( $user_id ) ) {
			return [
				'presets' => [ 'all' ],
				'tools'   => [],
			];
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return null;
		}
		$policy = self::policy();
		$found  = false;
		$scope  = [
			'presets' => [],
			'tools'   => [],
		];
		foreach ( (array) $user->roles as $role ) {
			if ( isset( $policy['roles'][ (string) $role ] ) ) {
				$found = true;
				$scope = YSToolScope::merge( $scope, $policy['roles'][ (string) $role ] );
			}
		}
		if ( isset( $policy['users'][ $user_id ] ) ) {
			$found = true;
			$scope = YSToolScope::merge( $scope, $policy['users'][ $user_id ] );
		}
		return $found ? $scope : null;
	}

	/**
	 * 上限包不包含這個工具。
	 *
	 * @param int    $user_id 使用者 ID。
	 * @param string $name    ability 名稱。
	 */
	public static function covers( int $user_id, string $name ): bool {
		$ceiling = self::ceiling( $user_id );
		return null !== $ceiling && YSToolScope::covers( $ceiling, $name );
	}

	/**
	 * 閘門：代理授權只留上限內的（帳號不被允許時是空的）。
	 *
	 * @param int                   $user_id 綁定帳號。
	 * @param array<string, string> $grants  ability => mode。
	 * @return array<string, string>
	 */
	public static function filter_grants( int $user_id, array $grants ): array {
		$ceiling = self::ceiling( $user_id );
		if ( null === $ceiling ) {
			return [];
		}
		$out = [];
		foreach ( $grants as $name => $mode ) {
			if ( YSToolScope::covers( $ceiling, (string) $name ) ) {
				$out[ (string) $name ] = (string) $mode;
			}
		}
		return $out;
	}

	/**
	 * 被政策擋下的原因：帳號不在政策＝DENY_USER；工具超出上限＝DENY_TOOL；沒被擋＝空字串。
	 *
	 * @param int    $user_id 綁定帳號。
	 * @param string $name    ability 名稱。
	 */
	public static function deny_code( int $user_id, string $name ): string {
		$ceiling = self::ceiling( $user_id );
		if ( null === $ceiling ) {
			return self::DENY_USER;
		}
		return YSToolScope::covers( $ceiling, $name ) ? '' : self::DENY_TOOL;
	}

	/**
	 * 這個帳號自己有沒有工具要的一般能力（同 YSAbilityPolicy::user_can_list，但指定帳號）。
	 *
	 * @param int         $user_id 使用者 ID。
	 * @param \WP_Ability $ability ability。
	 */
	public static function user_can_use( int $user_id, \WP_Ability $ability ): bool {
		$cap = YSAbilityPolicy::general_capability( $ability );
		if ( YSAbilityPolicy::is_own( $ability->get_name() ) ) {
			return '' !== $cap && user_can( $user_id, $cap );
		}
		return '' === $cap || user_can( $user_id, $cap );
	}

	/**
	 * 這個帳號在個人頁可以勾的工具：上限 ∩ 自己的一般能力。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return array<string, \WP_Ability>
	 */
	public static function selectable_tools( int $user_id ): array {
		$ceiling = self::ceiling( $user_id );
		if ( null === $ceiling || ! function_exists( 'wp_get_abilities' ) ) {
			return [];
		}
		$out = [];
		foreach ( wp_get_abilities() as $ability ) {
			if ( YSToolScope::covers( $ceiling, $ability->get_name() ) && self::user_can_use( $user_id, $ability ) ) {
				$out[ $ability->get_name() ] = $ability;
			}
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * 設定可用的角色與使用者（存取政策分頁的「可用 MCP」）：留著的保留原上限，新加的上限＝唯讀，沒列的拿掉。
	 * 角色要真的存在、使用者要真的存在（之後被刪的使用者由 forget_user() 拿掉）。
	 *
	 * @param string[] $roles 角色。
	 * @param int[]    $users 使用者 ID。
	 */
	public static function set_allowed( array $roles, array $users ): bool {
		$policy = self::policy();
		$next   = [
			'roles' => [],
			'users' => [],
		];
		$wp_roles = wp_roles();
		foreach ( $roles as $role ) {
			$role = (string) $role;
			if ( ! $wp_roles->is_role( $role ) ) {
				continue;
			}
			$next['roles'][ $role ] = $policy['roles'][ $role ] ?? self::NEW_ENTRY_SCOPE;
		}
		foreach ( $users as $user_id ) {
			$user_id = (int) $user_id;
			if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
				continue;
			}
			$next['users'][ $user_id ] = $policy['users'][ $user_id ] ?? self::NEW_ENTRY_SCOPE;
		}
		return self::save( $next );
	}

	/**
	 * 設定一筆的上限（存取政策分頁的「編輯上限」）。這筆不存在時一併加入。
	 *
	 * @param string               $type  role／user。
	 * @param string               $key   角色或使用者 ID。
	 * @param array<string, mixed> $scope 範圍。
	 */
	public static function set_entry( string $type, string $key, array $scope ): bool {
		$policy = self::policy();
		if ( 'role' === $type ) {
			$policy['roles'][ $key ] = YSToolScope::normalize_scope( $scope );
		} elseif ( 'user' === $type && (int) $key > 0 ) {
			$policy['users'][ (int) $key ] = YSToolScope::normalize_scope( $scope );
		} else {
			return false;
		}
		return self::save( $policy );
	}

	/**
	 * 拿掉一筆。
	 *
	 * @param string $type role／user。
	 * @param string $key  角色或使用者 ID。
	 */
	public static function remove_entry( string $type, string $key ): bool {
		$policy = self::policy();
		if ( 'role' === $type ) {
			unset( $policy['roles'][ $key ] );
		} elseif ( 'user' === $type ) {
			unset( $policy['users'][ (int) $key ] );
		} else {
			return false;
		}
		return self::save( $policy );
	}

	/**
	 * 把範圍加進某個使用者的個人設定（和原本的取聯集；沒有就新增）。快速建立與精靈用。
	 *
	 * @param int                  $user_id 使用者 ID。
	 * @param array<string, mixed> $scope   範圍。
	 */
	public static function add_user_scope( int $user_id, array $scope ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$policy                       = self::policy();
		$policy['users'][ $user_id ] = YSToolScope::merge( $policy['users'][ $user_id ] ?? [], $scope );
		return self::save( $policy );
	}

	/**
	 * deleted_user：帳號被刪時拿掉他的個人設定（帳號 ID 不會再用，但不留垃圾）。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function forget_user( $user_id ): void {
		$user_id = (int) $user_id;
		$policy  = self::policy();
		if ( $user_id > 0 && isset( $policy['users'][ $user_id ] ) ) {
			unset( $policy['users'][ $user_id ] );
			self::save( $policy );
		}
	}

	/**
	 * remove_user_from_blog（0.4.0-beta.1）：多站把帳號移出某個站時，從那個站的存取政策拿掉他的個人設定
	 * （同 YSConsoleAccess::on_user_removed_from_blog：沒切到那個站就自己切，前後清快取，一定切回原站）。
	 *
	 * @param int $user_id 使用者 ID。
	 * @param int $blog_id 站台 ID。
	 */
	public static function on_user_removed_from_blog( $user_id, $blog_id = 0 ): void {
		$blog_id  = (int) $blog_id;
		$switched = is_multisite() && $blog_id > 0 && get_current_blog_id() !== $blog_id;
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}
		YSSettings::flush_cache();
		self::flush();
		try {
			self::forget_user( $user_id );
		} finally {
			YSSettings::flush_cache();
			self::flush();
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * user_has_cap：只在被問到 ys_mcp_connect 時依政策回答（不寫進角色資料庫）。
	 *
	 * @param array<string, bool> $allcaps 帳號的全部能力。
	 * @param string[]            $caps    這次要檢查的基本能力。
	 * @param array<int, mixed>   $args    [ 原始能力, 使用者 ID, ... ]。
	 * @param \WP_User|null       $user    帳號。
	 * @return array<string, bool>
	 */
	public static function filter_user_has_cap( $allcaps, $caps, $args, $user = null ): array {
		$allcaps = is_array( $allcaps ) ? $allcaps : [];
		if ( ! is_array( $caps ) || ! in_array( self::CAP, $caps, true ) ) {
			return $allcaps;
		}
		$user_id                = $user instanceof \WP_User ? (int) $user->ID : (int) ( $args[1] ?? 0 );
		$allcaps[ self::CAP ] = self::user_allowed( $user_id );
		return $allcaps;
	}
}
