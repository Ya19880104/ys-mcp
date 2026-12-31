<?php
/**
 * MCP 主控台的存取設定與權限規則（0.4.0-beta.1）
 *
 * 設定存在設定表的 console_access：{ view: { roles: [], users: [] }, manage: { roles: [], users: [] } }。
 * - 有 manage_options 的帳號一律是「管理」級（不能拿掉，同 YS ADMIN MENU 的管理員下限）；其他人照設定：
 *   指定角色或指定使用者，兩級都列到的算「管理」。多站：每個網站各自一份設定，不是本站成員的帳號一律沒有權限。
 * - 動態能力 ys_mcp_console_view／ys_mcp_console_manage：user_has_cap 只在被問到時依設定回答，不寫進角色資料庫。
 * - 檢視：看全部連線、帳號、使用紀錄、核准單（唯讀）。
 * - 管理：再加上停用、啟用、撤銷別人的連線，核准、拒絕核准單。刪除連線、重新產生金鑰、改授權不在主控台（只有 manage_options，在系統設定）。
 *
 * 管理動作的規則（check_*）：
 * - 操作者有 manage_options：和系統設定相同（YSAgentRepository::can_manage）。
 * - 其他管理級：對方帳號的能力自己都要有（covers；同系統設定「低權限管理員不能動高權限帳號」）。綁定帳號已經不在的連線，停用、撤銷、拒絕放行。
 *   重新啟用：只能重新啟用自己涵蓋的人停用的連線（管理員、WP-CLI、系統停用的只有管理員能重新啟用）。
 *   核准：「永遠要核准」的工具一律只有管理員能核准；自己的單照核准規則（YSApprovalRules），不能用主控台繞過。
 * - 內容（核准單參數、稽核參數）：管理員照系統設定；其他人只看自己或涵蓋的帳號。CSV 一律不含參數。
 *
 * @package YangSheep\MCP\Policy
 */

namespace YangSheep\MCP\Policy;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Database\YSSettings;

defined( 'ABSPATH' ) || exit;

final class YSConsoleAccess {

	/** 看得到主控台。 */
	public const CAP_VIEW = 'ys_mcp_console_view';

	/** 主控台的管理動作。 */
	public const CAP_MANAGE = 'ys_mcp_console_manage';

	/** 等級：檢視。 */
	public const VIEW = 'view';

	/** 等級：管理。 */
	public const MANAGE = 'manage';

	/** 等級的顯示文字。 */
	public const LEVEL_LABELS = [
		self::VIEW   => '檢視',
		self::MANAGE => '管理',
	];

	/**
	 * 1.8.0：等級的顯示文字（目前畫面的語言）。
	 *
	 * @return array<string, string>
	 */
	public static function level_labels(): array {
		return [
			self::VIEW   => __( '檢視', 'ys-mcp' ),
			self::MANAGE => __( '管理', 'ys-mcp' ),
		];
	}

	/** 設定鍵（ys_mcp_settings）。 */
	public const SETTING = 'console_access';

	/** 角色或使用者每一級最多幾筆。 */
	public const MAX_ENTRIES = 200;

	/** 預設：兩級都沒有指定（只有 manage_options 的帳號能用）。 */
	public const DEFAULT_CONFIG = [
		self::VIEW   => [
			'roles' => [],
			'users' => [],
		],
		self::MANAGE => [
			'roles' => [],
			'users' => [],
		],
	];

	/** @var array<string, array{roles: string[], users: int[]}>|null 同一請求內的快取。 */
	private static ?array $cache = null;

	/**
	 * 目前的設定（已清理）。
	 *
	 * @return array<string, array{roles: string[], users: int[]}>
	 */
	public static function config(): array {
		if ( null === self::$cache ) {
			self::$cache = self::normalize( YSSettings::get( self::SETTING ) );
		}
		return self::$cache;
	}

	/** 清快取（存檔後、測試還原後）。 */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * 設定的清理（YSSettings::sanitize 也用這個）：只留 view、manage 兩級；角色名 ^[a-z0-9_-]{1,64}$、使用者是正整數；
	 * 去重、排序、每級各最多 MAX_ENTRIES 筆；兩級都列到的只留在「管理」。
	 *
	 * @param mixed $raw 原始值。
	 * @return array<string, array{roles: string[], users: int[]}>
	 */
	public static function normalize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : [];
		$out = self::DEFAULT_CONFIG;
		foreach ( [ self::MANAGE, self::VIEW ] as $level ) {
			$entry = isset( $raw[ $level ] ) && is_array( $raw[ $level ] ) ? $raw[ $level ] : [];
			$roles = [];
			foreach ( (array) ( $entry['roles'] ?? [] ) as $role ) {
				$role = is_scalar( $role ) ? (string) $role : '';
				if ( preg_match( '/^[a-z0-9_-]{1,64}$/', $role ) ) {
					$roles[ $role ] = true;
				}
			}
			$users = [];
			foreach ( (array) ( $entry['users'] ?? [] ) as $user_id ) {
				$key = is_scalar( $user_id ) ? (string) $user_id : '';
				if ( preg_match( '/^[1-9][0-9]{0,19}$/', $key ) ) {
					$users[ (int) $key ] = true;
				}
			}
			$roles = array_keys( $roles );
			$users = array_map( 'intval', array_keys( $users ) );
			if ( self::VIEW === $level ) {
				$roles = array_values( array_diff( $roles, $out[ self::MANAGE ]['roles'] ) );
				$users = array_values( array_diff( $users, $out[ self::MANAGE ]['users'] ) );
			}
			sort( $roles, SORT_STRING );
			sort( $users, SORT_NUMERIC );
			$out[ $level ] = [
				'roles' => array_slice( $roles, 0, self::MAX_ENTRIES ),
				'users' => array_slice( $users, 0, self::MAX_ENTRIES ),
			];
		}
		return $out;
	}

	/**
	 * 存設定：角色要真的存在，使用者要真的存在（多站還要是本站成員）。呼叫端負責檢查操作者是 manage_options。
	 *
	 * @param array<string, mixed> $config 設定。
	 */
	public static function save( array $config ): bool {
		$clean    = self::normalize( $config );
		$wp_roles = wp_roles();
		foreach ( $clean as $level => $entry ) {
			$clean[ $level ]['roles'] = array_values( array_filter( $entry['roles'], static fn( string $role ): bool => $wp_roles->is_role( $role ) ) );
			$clean[ $level ]['users'] = array_values(
				array_filter(
					$entry['users'],
					static fn( int $user_id ): bool => (bool) get_userdata( $user_id ) && ( ! is_multisite() || is_user_member_of_blog( $user_id ) )
				)
			);
		}
		$ok = YSSettings::set( self::SETTING, $clean );
		self::flush();
		return $ok;
	}

	/**
	 * deleted_user：帳號被刪時從兩級拿掉（不留垃圾）。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function forget_user( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		$config  = self::config();
		$changed = false;
		foreach ( $config as $level => $entry ) {
			if ( in_array( $user_id, $entry['users'], true ) ) {
				$config[ $level ]['users'] = array_values( array_diff( $entry['users'], [ $user_id ] ) );
				$changed                   = true;
			}
		}
		if ( $changed ) {
			YSSettings::set( self::SETTING, $config );
			self::flush();
		}
	}

	/**
	 * remove_user_from_blog（0.4.0-beta.1）：多站把帳號移出某個站（含網路刪帳號時逐站移出）時，從那個站的設定拿掉。
	 * WordPress 觸發這個 hook 前已經切到那個站；萬一沒切（$blog_id 跟目前的站不同）自己切。
	 * 設定表與這裡的快取都是「目前這個站」的：讀之前、處理完都清快取，不讓別的站的值留在同一個請求裡。
	 * 站上沒有本外掛的設定表時讀到預設值（兩級都空），什麼都不寫。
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
	 * 是不是網站管理員（manage_options；多站超級管理員也算）。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function is_site_admin( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'manage_options' );
	}

	/**
	 * 主控台等級：manage／view／空字串（沒有權限）。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function level( int $user_id ): string {
		return self::level_for( $user_id, self::is_site_admin( $user_id ) );
	}

	/**
	 * level() 的本體（user_has_cap 裡已經知道是不是管理員，不再問一次）。
	 *
	 * @param int  $user_id 使用者 ID。
	 * @param bool $admin   是不是 manage_options。
	 */
	private static function level_for( int $user_id, bool $admin ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		if ( $admin ) {
			return self::MANAGE;
		}
		$user = get_userdata( $user_id );
		if ( ! $user || ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) ) {
			return '';
		}
		$config = self::config();
		$roles  = array_map( 'strval', (array) $user->roles );
		foreach ( [ self::MANAGE, self::VIEW ] as $level ) {
			if ( in_array( $user_id, $config[ $level ]['users'], true ) || [] !== array_intersect( $roles, $config[ $level ]['roles'] ) ) {
				return $level;
			}
		}
		return '';
	}

	/**
	 * 看得到主控台。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function can_view( int $user_id ): bool {
		return '' !== self::level( $user_id );
	}

	/**
	 * 可以在主控台做管理動作。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function can_manage( int $user_id ): bool {
		return self::MANAGE === self::level( $user_id );
	}

	/**
	 * 這個帳號為什麼有主控台權限（設定頁與帳號分頁的說明）。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return string[]
	 */
	public static function sources( int $user_id ): array {
		if ( self::is_site_admin( $user_id ) ) {
			return [ __( '網站管理員（manage_options）：一律是管理', 'ys-mcp' ) ];
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return [];
		}
		$config = self::config();
		$names  = wp_roles()->get_names();
		$out    = [];
		foreach ( [ self::MANAGE, self::VIEW ] as $level ) {
			foreach ( (array) $user->roles as $role ) {
				if ( in_array( (string) $role, $config[ $level ]['roles'], true ) ) {
					$out[] = sprintf( /* translators: 1: 角色 2: 檢視或管理 */ __( '角色「%1$s」：%2$s', 'ys-mcp' ), translate_user_role( (string) ( $names[ $role ] ?? $role ) ), self::level_labels()[ $level ] );
				}
			}
			if ( in_array( $user_id, $config[ $level ]['users'], true ) ) {
				$out[] = sprintf( /* translators: %s: 檢視或管理 */ __( '指定使用者：%s', 'ys-mcp' ), self::level_labels()[ $level ] );
			}
		}
		return $out;
	}

	/**
	 * 操作者涵不涵蓋對方：對方是自己；或對方擁有的能力自己都有（角色名稱不算能力），對方是多站超級管理員時自己也要是。
	 * 對方帳號不存在時回 false（要不要放行由呼叫端決定）。
	 *
	 * @param int $actor  操作者。
	 * @param int $target 對方。
	 */
	public static function covers( int $actor, int $target ): bool {
		if ( $actor <= 0 || $target <= 0 ) {
			return false;
		}
		if ( $actor === $target ) {
			return true;
		}
		$user = get_userdata( $target );
		if ( ! $user ) {
			return false;
		}
		if ( is_multisite() && is_super_admin( $target ) && ! is_super_admin( $actor ) ) {
			return false;
		}
		$roles = wp_roles();
		foreach ( array_keys( array_filter( (array) $user->allcaps ) ) as $cap ) {
			$cap = (string) $cap;
			if ( '' === $cap || $roles->is_role( $cap ) ) {
				continue; // allcaps 裡也有角色名稱，不是能力。
			}
			if ( user_can( $target, $cap ) && ! user_can( $actor, $cap ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 綁定帳號已經不在（刪除、多站移出本站）。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	private static function missing( int $user_id ): bool {
		return $user_id <= 0 || ! get_userdata( $user_id ) || ( is_multisite() && ! is_user_member_of_blog( $user_id ) );
	}

	/**
	 * 錯誤。
	 *
	 * @param string $message 訊息。
	 */
	private static function deny( string $message ): \WP_Error {
		return new \WP_Error( 'ys_mcp_console_denied', $message );
	}

	/**
	 * 管理級的共同關卡：等級、對方帳號（不在時看 $allow_missing）。
	 *
	 * @param int  $actor         操作者。
	 * @param int  $target        對方。
	 * @param bool $allow_missing 對方帳號已經不在時放行。
	 * @return true|\WP_Error
	 */
	private static function check_target( int $actor, int $target, bool $allow_missing ) {
		if ( ! self::can_manage( $actor ) ) {
			return self::deny( __( '你的主控台權限是「檢視」，只能看，不能操作。', 'ys-mcp' ) );
		}
		if ( self::is_site_admin( $actor ) ) {
			return YSAgentRepository::can_manage( $actor, $target );
		}
		if ( self::missing( $target ) ) {
			return $allow_missing ? true : self::deny( __( '綁定的帳號已經不在了，請網站管理員處理。', 'ys-mcp' ) );
		}
		if ( ! self::covers( $actor, $target ) ) {
			return self::deny( __( '綁定的帳號有你沒有的權限，這筆要由網站管理員處理。', 'ys-mcp' ) );
		}
		return true;
	}

	/**
	 * 停用或啟用連線。
	 *
	 * @param int                  $actor  操作者。
	 * @param array<string, mixed> $agent  連線（代理）。
	 * @param string               $status active／disabled。
	 * @return true|\WP_Error
	 */
	public static function check_status( int $actor, array $agent, string $status ) {
		if ( ! in_array( $status, [ YSAgentRepository::STATUS_ACTIVE, YSAgentRepository::STATUS_DISABLED ], true ) ) {
			return new \WP_Error( 'ys_mcp_bad_status', __( '狀態不正確。', 'ys-mcp' ) );
		}
		$can = self::check_target( $actor, (int) $agent['user_id'], YSAgentRepository::STATUS_DISABLED === $status );
		if ( true !== $can || self::is_site_admin( $actor ) ) {
			return $can;
		}
		if ( YSAgentRepository::STATUS_ACTIVE === $status && YSAgentRepository::STATUS_DISABLED === (string) $agent['status'] ) {
			$by = (int) ( $agent['disabled_by'] ?? 0 );
			if ( $by <= 0 || ! get_userdata( $by ) || self::is_site_admin( $by ) || ! self::covers( $actor, $by ) ) {
				return self::deny( __( '這個連線是網站管理員（或 WP-CLI、系統）停用的，只有網站管理員能重新啟用。', 'ys-mcp' ) );
			}
		}
		return true;
	}

	/**
	 * 撤銷連線。
	 *
	 * @param int                  $actor 操作者。
	 * @param array<string, mixed> $agent 連線（代理）。
	 * @return true|\WP_Error
	 */
	public static function check_revoke( int $actor, array $agent ) {
		return self::check_target( $actor, (int) $agent['user_id'], true );
	}

	/**
	 * 核准。管理員照系統設定（含「永遠要核准」）；其他管理級：永遠要核准的不行、自己的單照核准規則、別人的要涵蓋。
	 *
	 * @param int                  $actor    操作者。
	 * @param array<string, mixed> $approval 核准單（至少 user_id、ability）。
	 * @return true|\WP_Error
	 */
	public static function check_approve( int $actor, array $approval ) {
		$owner   = (int) ( $approval['user_id'] ?? 0 );
		$ability = (string) ( $approval['ability'] ?? '' );
		if ( ! self::can_manage( $actor ) ) {
			return self::deny( __( '你的主控台權限是「檢視」，只能看，不能核准。', 'ys-mcp' ) );
		}
		if ( self::is_site_admin( $actor ) ) {
			return YSAgentRepository::can_manage( $actor, $owner );
		}
		// 1.2.0：工具在「永遠要核准」清單，或這張單依輸入算破壞性（例：Elementor 刪元素、改頁首）：只有網站管理員能核准。
		$admin_only = YSApprovalRules::admin_only_why( $approval );
		if ( '' !== $admin_only ) {
			return self::deny( sprintf( /* translators: %s: 原因 */ __( '%s，一律由網站管理員核准。', 'ys-mcp' ), $admin_only ) );
		}
		if ( $owner === $actor ) {
			return YSApprovalRules::can_self_approve_ability( $actor, $ability )
				? true
				: self::deny( __( '你的角色設定為「只有管理員能核准」，自己的單要請網站管理員核准。', 'ys-mcp' ) );
		}
		// 核准規則優先：綁定帳號的角色設定為「只有管理員能核准」時，主控台管理者不能代替管理員核准
		//（否則同權限的兩人可以互相核准，核准規則形同無效）。
		if ( ! YSApprovalRules::can_self_approve_ability( $owner, $ability ) ) {
			return self::deny( __( '綁定帳號的角色設定為「只有管理員能核准」，要由網站管理員核准。', 'ys-mcp' ) );
		}
		return self::check_target( $actor, $owner, false );
	}

	/**
	 * 拒絕。自己的單一律可以拒絕。
	 *
	 * @param int                  $actor    操作者。
	 * @param array<string, mixed> $approval 核准單（至少 user_id）。
	 * @return true|\WP_Error
	 */
	public static function check_reject( int $actor, array $approval ) {
		$owner = (int) ( $approval['user_id'] ?? 0 );
		if ( $owner === $actor && self::can_manage( $actor ) ) {
			return true;
		}
		return self::check_target( $actor, $owner, true );
	}

	/**
	 * 看不看得到內容（核准單參數 approval、稽核參數 audit）。
	 *
	 * @param int    $viewer  看的人。
	 * @param int    $owner   核准單或紀錄的帳號。
	 * @param string $surface approval／audit。
	 */
	public static function can_see_content( int $viewer, int $owner, string $surface ): bool {
		if ( ! self::can_view( $viewer ) ) {
			return false;
		}
		if ( self::is_site_admin( $viewer ) ) {
			return 'audit' === $surface || true === YSAgentRepository::can_manage( $viewer, $owner );
		}
		return $owner > 0 && self::covers( $viewer, $owner );
	}

	/**
	 * user_has_cap：只在被問到主控台的兩個能力時依設定回答（不寫進角色資料庫）。
	 *
	 * @param array<string, bool> $allcaps 帳號的全部能力。
	 * @param string[]            $caps    這次要檢查的基本能力。
	 * @param array<int, mixed>   $args    [ 原始能力, 使用者 ID, ... ]。
	 * @param \WP_User|null       $user    帳號。
	 * @return array<string, bool>
	 */
	public static function filter_user_has_cap( $allcaps, $caps, $args, $user = null ): array {
		$allcaps = is_array( $allcaps ) ? $allcaps : [];
		if ( ! is_array( $caps ) ) {
			return $allcaps;
		}
		$view   = in_array( self::CAP_VIEW, $caps, true );
		$manage = in_array( self::CAP_MANAGE, $caps, true );
		if ( ! $view && ! $manage ) {
			return $allcaps;
		}
		$user_id = $user instanceof \WP_User ? (int) $user->ID : (int) ( $args[1] ?? 0 );
		$level   = self::level_for( $user_id, ! empty( $allcaps['manage_options'] ) );
		if ( $view ) {
			$allcaps[ self::CAP_VIEW ] = '' !== $level;
		}
		if ( $manage ) {
			$allcaps[ self::CAP_MANAGE ] = self::MANAGE === $level;
		}
		return $allcaps;
	}
}
