<?php
/**
 * core：使用者（列、讀、建立、改角色、寄重設密碼信；v0.2）
 *
 * 個資：email 預設遮蔽（show_pii=true 才顯示；讀單一使用者時還要能 edit_user 對方）。
 * 建立、改角色、寄重設密碼信永遠要核准（YSAbilityPolicy::ALWAYS_APPROVAL）。
 * 防提權（同 can_bind 的精神）：只能指派「能力是綁定帳號的子集合、而且不含高權限能力」的角色；
 * 改角色不能改自己、對方有高權限能力或有綁定帳號沒有的能力就拒絕。刪除使用者不提供。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSUserTools {

	/** 高權限能力：新角色與被改角色的人都不准有（manage_network 開頭的一律也算，見 high_caps_in）。 */
	public const HIGH_CAPS = [
		'manage_options',
		'unfiltered_html',
		'edit_theme_options',
		'list_users',
		'edit_users',
		'promote_users',
		'create_users',
		'delete_users',
		'remove_users',
		'add_users',
		'activate_plugins',
		'install_plugins',
		'edit_plugins',
		'delete_plugins',
		'update_plugins',
		'install_themes',
		'edit_themes',
		'delete_themes',
		'switch_themes',
		'update_themes',
		'update_core',
		'manage_network',
		'manage_network_options',
		'manage_network_users',
		'manage_network_plugins',
		'manage_network_themes',
		'manage_sites',
		'unfiltered_upload',
		'edit_files',
		'import',
		'export',
		'manage_woocommerce',
		// YS CART 實際用的管理權限（核心與 add-on 只有這一個自訂能力；其他頁面用 manage_options／activate_plugins）。
		'manage_ys_ecommerce',
	];

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$user_id = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '使用者 ID。',
		];
		$cat     = 'ys-mcp-core-users';
		return [
			'users-list'               => [
				'label'        => '列出使用者',
				'description'  => '依角色、關鍵字列出使用者（ID、帳號、顯示名稱、角色、註冊時間）。email 預設遮蔽。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'list_users',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'role'     => [ 'type' => 'string' ],
						'search'   => [ 'type' => 'string', 'description' => '比對帳號、網址代稱、顯示名稱；show_pii=true（而且綁定帳號有 edit_users）才比對 email。' ],
						'show_pii' => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝顯示 email（個資，非必要不要開）。' ],
						'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ],
						'page'     => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_users' ],
				'permission'   => static fn() => YSPermission::cap( 'list_users', '列出使用者' ),
			],
			'user-get'                 => [
				'label'        => '讀取使用者',
				'description'  => '讀一個使用者（角色、能力摘要、註冊時間、文章數）。show_pii=true 而且綁定帳號能編輯對方時才顯示 email。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'list_users',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'user_id'  => $user_id,
						'show_pii' => [ 'type' => 'boolean', 'default' => false ],
					],
					'required'             => [ 'user_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'get_user' ],
				'permission'   => static fn() => YSPermission::cap( 'list_users', '讀取使用者' ),
			],
			'user-create'              => [
				'label'        => '建立使用者',
				'description'  => '建立新帳號（永遠要管理員核准）。只能指派能力不超過綁定帳號、而且不含網站管理能力的角色（例如 subscriber、contributor、author、editor）。不會回傳密碼；預設寄「設定密碼」信給對方。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'create_users',
				'category'     => $cat,
				'idempotent'   => false,
				'always_approval' => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'username'     => [ 'type' => 'string', 'minLength' => 3, 'maxLength' => 60 ],
						'email'        => [ 'type' => 'string', 'format' => 'email', 'maxLength' => 100 ],
						'role'         => [ 'type' => 'string', 'default' => 'subscriber' ],
						'first_name'   => [ 'type' => 'string', 'maxLength' => 100 ],
						'last_name'    => [ 'type' => 'string', 'maxLength' => 100 ],
						'display_name' => [ 'type' => 'string', 'maxLength' => 250 ],
						'send_email'   => [ 'type' => 'boolean', 'default' => true, 'description' => '寄「設定密碼」信給新使用者。' ],
					],
					'required'             => [ 'username', 'email' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'create' ],
				'permission'   => [ self::class, 'can_create' ],
				'validate'     => [ self::class, 'validate_create' ],
				'preview'      => [ self::class, 'preview_create' ],
			],
			'user-role-update'         => [
				'label'        => '變更使用者角色',
				'description'  => '把使用者改成另一個角色（永遠要管理員核准）。不能改自己；對方是管理員級帳號、或有綁定帳號沒有的能力就拒絕；新角色規則同 user-create。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'promote_users',
				'category'     => $cat,
				'idempotent'   => true,
				'always_approval' => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'user_id' => $user_id,
						'role'    => [ 'type' => 'string', 'minLength' => 1 ],
					],
					'required'             => [ 'user_id', 'role' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update_role' ],
				'permission'   => [ self::class, 'can_promote' ],
				'validate'     => [ self::class, 'validate_role_update' ],
				'preview'      => [ self::class, 'preview_role_update' ],
			],
			'user-password-reset-send' => [
				'label'        => '寄重設密碼信',
				'description'  => '寄 WordPress 的重設密碼信給使用者（永遠要管理員核准）。不會改掉目前的密碼，對方點信裡的連結才會改。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_users',
				'category'     => $cat,
				'idempotent'   => false,
				'always_approval' => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'user_id' => $user_id ],
					'required'             => [ 'user_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'send_reset' ],
				'permission'   => [ self::class, 'can_edit_user' ],
				'validate'     => [ self::class, 'validate_reset' ],
				'preview'      => [ self::class, 'preview_reset' ],
			],
		];
	}

	/* ───────────── 規則 ───────────── */

	/**
	 * email 遮蔽：a***@e***.com。
	 *
	 * @param string $email email。
	 */
	public static function mask_email( string $email ): string {
		if ( '' === $email ) {
			return '';
		}
		$at = strrpos( $email, '@' );
		if ( false === $at ) {
			return '[遮蔽]';
		}
		$local  = substr( $email, 0, $at );
		$domain = substr( $email, $at + 1 );
		$dot    = strrpos( $domain, '.' );
		$host   = false === $dot ? $domain : substr( $domain, 0, $dot );
		$tld    = false === $dot ? '' : substr( $domain, $dot );
		return mb_substr( $local, 0, 1 ) . '***@' . mb_substr( $host, 0, 1 ) . '***' . $tld;
	}

	/**
	 * 能力集合（只算 true 的）。
	 *
	 * @param array<string, mixed> $caps 能力。
	 * @return string[]
	 */
	private static function granted( array $caps ): array {
		return array_keys( array_filter( $caps, static fn( $v ) => true === $v || 1 === $v || '1' === $v ) );
	}

	/**
	 * 一組能力裡的高權限能力（HIGH_CAPS，加上 manage_network 開頭的全部）。
	 *
	 * @param string[] $caps 能力名稱。
	 * @return string[]
	 */
	public static function high_caps_in( array $caps ): array {
		$out = [];
		foreach ( $caps as $cap ) {
			$cap = (string) $cap;
			if ( in_array( $cap, self::HIGH_CAPS, true ) || 0 === strpos( $cap, 'manage_network' ) ) {
				$out[] = $cap;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * users-list 的 search 比對哪些欄位：沒帶 show_pii（或沒有 edit_users）不比對 email，免得拿搜尋一個一個猜 email。
	 *
	 * @param bool $with_email 是否比對 email。
	 * @return string[]
	 */
	public static function search_columns( bool $with_email ): array {
		$cols = [ 'user_login', 'user_nicename', 'display_name' ];
		if ( $with_email ) {
			$cols[] = 'user_email';
		}
		return $cols;
	}

	/**
	 * 這個角色能不能由綁定帳號指派：存在、在 editable_roles 裡、沒有高權限能力、能力是綁定帳號的子集合。
	 *
	 * @param string $role 角色。
	 * @return true|\WP_Error
	 */
	public static function can_assign_role( string $role ) {
		$object = get_role( $role );
		if ( ! $object instanceof \WP_Role ) {
			return new \WP_Error( 'ys_mcp_role_not_found', '沒有這個角色：' . mb_substr( $role, 0, 60 ) . '。' );
		}
		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		if ( ! array_key_exists( $role, get_editable_roles() ) ) {
			return new \WP_Error( 'ys_mcp_role_not_editable', '綁定帳號不能指派角色 ' . $role . '。' );
		}
		$role_caps = self::granted( (array) $object->capabilities );
		$high      = self::high_caps_in( $role_caps );
		if ( [] !== $high ) {
			return new \WP_Error( 'ys_mcp_role_too_high', '角色 ' . $role . ' 有網站管理能力（' . implode( '、', array_slice( $high, 0, 5 ) ) . '），不能用 YS MCP 指派。請管理員到後台處理。' );
		}
		$mine    = self::granted( (array) wp_get_current_user()->allcaps );
		$missing = array_values( array_diff( $role_caps, $mine ) );
		if ( [] !== $missing ) {
			return new \WP_Error( 'ys_mcp_role_exceeds', '角色 ' . $role . ' 有綁定帳號沒有的能力（' . implode( '、', array_slice( $missing, 0, 5 ) ) . '），不能指派。' );
		}
		return true;
	}

	/**
	 * 這個使用者能不能被綁定帳號改角色：不是自己、不是高權限、能力不超過綁定帳號。
	 *
	 * @param \WP_User $user 對象。
	 * @return true|\WP_Error
	 */
	public static function can_change_user( \WP_User $user ) {
		if ( (int) $user->ID === get_current_user_id() ) {
			return new \WP_Error( 'ys_mcp_user_self', '不能改綁定帳號自己的角色。' );
		}
		if ( is_multisite() && is_super_admin( (int) $user->ID ) ) {
			return new \WP_Error( 'ys_mcp_user_too_high', '對方是超級管理員，不能用 YS MCP 改。' );
		}
		$caps = self::granted( (array) $user->allcaps );
		$high = self::high_caps_in( $caps );
		if ( [] !== $high ) {
			return new \WP_Error( 'ys_mcp_user_too_high', '對方有網站管理能力（' . implode( '、', array_slice( $high, 0, 5 ) ) . '），不能用 YS MCP 改角色。請管理員到後台處理。' );
		}
		$mine    = self::granted( (array) wp_get_current_user()->allcaps );
		$missing = array_values( array_diff( $caps, $mine, array_map( 'strval', (array) $user->roles ) ) );
		if ( [] !== $missing ) {
			return new \WP_Error( 'ys_mcp_user_exceeds', '對方有綁定帳號沒有的能力（' . implode( '、', array_slice( $missing, 0, 5 ) ) . '），不能改。' );
		}
		return true;
	}

	/**
	 * 取使用者（要是這個站的成員）。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_User|\WP_Error
	 */
	private static function resolve( $input ) {
		$id   = YSPermission::int_arg( $input, 'user_id' );
		$user = $id > 0 ? get_userdata( $id ) : false;
		if ( ! $user instanceof \WP_User || ( is_multisite() && ! is_user_member_of_blog( $id ) ) ) {
			return new \WP_Error( 'ys_mcp_user_not_found', '找不到使用者 #' . $id . '。' );
		}
		return $user;
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * user-create：create_users。
	 *
	 * @return true|\WP_Error
	 */
	public static function can_create() {
		return YSPermission::cap( 'create_users', '建立使用者' );
	}

	/**
	 * user-role-update：promote_user 對方。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_promote( $input = null ) {
		$user = self::resolve( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		return YSPermission::object_cap( 'promote_user', (int) $user->ID, '變更這個使用者的角色' );
	}

	/**
	 * user-password-reset-send：edit_user 對方。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_edit_user( $input = null ) {
		$user = self::resolve( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		return YSPermission::object_cap( 'edit_user', (int) $user->ID, '管理這個使用者' );
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * users-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function list_users( $input = null ): array {
		$per_page = max( 1, min( 50, YSPermission::int_arg( $input, 'per_page' ) ?: 20 ) );
		$page     = max( 1, YSPermission::int_arg( $input, 'page' ) ?: 1 );
		$args     = [
			'number'      => $per_page,
			'paged'       => $page,
			'orderby'     => 'registered',
			'order'       => 'DESC',
			'count_total' => true,
		];
		$role     = YSPostTools::str_arg( $input, 'role' );
		if ( '' !== $role ) {
			$args['role'] = $role;
		}
		$show   = is_array( $input ) && true === ( $input['show_pii'] ?? false );
		$search = YSPostTools::str_arg( $input, 'search' );
		if ( '' !== $search ) {
			$args['search']         = '*' . mb_substr( $search, 0, 100 ) . '*';
			$args['search_columns'] = self::search_columns( $show && current_user_can( 'edit_users' ) );
		}
		$query = new \WP_User_Query( $args );
		$items = [];
		foreach ( (array) $query->get_results() as $user ) {
			if ( $user instanceof \WP_User ) {
				$items[] = self::data( $user, $show && current_user_can( 'edit_user', (int) $user->ID ) );
			}
		}
		return [
			'page'     => $page,
			'per_page' => $per_page,
			'total'    => (int) $query->get_total(),
			'pii'      => $show ? 'shown_where_editable' : 'masked',
			'items'    => $items,
		];
	}

	/**
	 * user-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_user( $input = null ) {
		$user = self::resolve( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$show = is_array( $input ) && true === ( $input['show_pii'] ?? false ) && current_user_can( 'edit_user', (int) $user->ID );
		$data = self::data( $user, $show ) + [
			'posts'          => (int) count_user_posts( (int) $user->ID ),
			'high_privilege' => [] !== self::high_caps_in( self::granted( (array) $user->allcaps ) ),
			'can_change'     => true === self::can_change_user( $user ),
		];
		return $data;
	}

	/* ───────────── 寫 ───────────── */

	/**
	 * user-create 的核准前驗證（核准後重送時也會再跑）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_create( $input = null ) {
		$username = YSPostTools::str_arg( $input, 'username' );
		$email    = YSPostTools::str_arg( $input, 'email' );
		if ( sanitize_user( $username, true ) !== $username || ! validate_username( $username ) ) {
			return new \WP_Error( 'ys_mcp_bad_username', '帳號只能用英數字與 _ . - @ 和空白：' . mb_substr( $username, 0, 60 ) . '。' );
		}
		if ( username_exists( $username ) ) {
			return new \WP_Error( 'ys_mcp_username_exists', '帳號 ' . $username . ' 已經有人用了。' );
		}
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'ys_mcp_bad_email', 'email 格式不對。' );
		}
		if ( email_exists( $email ) ) {
			return new \WP_Error( 'ys_mcp_email_exists', '這個 email 已經有帳號了。' );
		}
		// 1.4.0 第五次審查 F1：姓名與顯示名稱也不收會讀資料的短代碼（作者名會被巨集、動態標籤接進會執行短代碼的地方）。
		$names = [];
		foreach ( [ 'first_name', 'last_name', 'display_name' ] as $key ) {
			$names[ $key ] = sanitize_text_field( trim( YSPostTools::str_arg( $input, $key ) ) );
		}
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $names, null, 'user' );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}
		return self::can_assign_role( YSPostTools::str_arg( $input, 'role', 'subscriber' ) );
	}

	/**
	 * user-create 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_create( $input = null ) {
		$role   = YSPostTools::str_arg( $input, 'role', 'subscriber' );
		$object = get_role( $role );
		$names  = wp_roles()->get_names();
		return [
			'summary'  => sprintf( /* translators: 1: 帳號 2: 角色 */ __( '建立使用者 %1$s（%2$s）', 'ys-mcp' ), mb_substr( YSPostTools::str_arg( $input, 'username' ), 0, 60 ), ( $names[ $role ] ?? $role ) ),
			'rows'     => [
				[ 'label' => \YangSheep\MCP\Admin\YSAdminUi::pick( __( '帳號|登入名稱', 'ys-mcp' ) ), 'value' => YSPostTools::str_arg( $input, 'username' ) ],
				[ 'label' => 'email', 'value' => YSPostTools::str_arg( $input, 'email' ) ],
				[ 'label' => __( '角色', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 角色代稱 2: 角色名稱 3: 數量 */ __( '%1$s（%2$s，%3$s 項能力）', 'ys-mcp' ), $role, translate_user_role( (string) ( $names[ $role ] ?? $role ) ), $object instanceof \WP_Role ? count( self::granted( (array) $object->capabilities ) ) : 0 ), 'tone' => 'warning' ],
				[ 'label' => __( '寄設定密碼信', 'ys-mcp' ), 'value' => ( is_array( $input ) && false === ( $input['send_email'] ?? true ) ) ? __( '不寄', 'ys-mcp' ) : __( '寄', 'ys-mcp' ) ],
			],
			'warnings' => [ __( '核准後會建立一個可以登入網站的帳號。', 'ys-mcp' ) ],
		];
	}

	/**
	 * user-create。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create( $input = null ) {
		$checked = self::validate_create( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$role = YSPostTools::str_arg( $input, 'role', 'subscriber' );
		$data = [
			'user_login' => YSPostTools::str_arg( $input, 'username' ),
			'user_email' => YSPostTools::str_arg( $input, 'email' ),
			'user_pass'  => wp_generate_password( 32, true, true ),
			'role'       => $role,
		];
		foreach ( [ 'first_name', 'last_name', 'display_name' ] as $key ) {
			$value = trim( YSPostTools::str_arg( $input, $key ) );
			if ( '' !== $value ) {
				$data[ $key ] = sanitize_text_field( $value );
			}
		}
		$id = wp_insert_user( wp_slash( $data ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$sent = false;
		if ( ! ( is_array( $input ) && false === ( $input['send_email'] ?? true ) ) ) {
			wp_send_new_user_notifications( (int) $id, 'user' );
			$sent = true;
		}
		$user = get_userdata( (int) $id );
		return [
			'message' => '已建立使用者 #' . (int) $id . '（' . $data['user_login'] . '，' . $role . '）' . ( $sent ? '，已寄設定密碼信。' : '，沒有寄信（請對方用「忘記密碼」設定）。' ),
			'user'    => $user instanceof \WP_User ? self::data( $user, false ) : [ 'id' => (int) $id ],
		];
	}

	/**
	 * user-role-update 的核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_role_update( $input = null ) {
		$user = self::resolve( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$ok = self::can_change_user( $user );
		if ( true !== $ok ) {
			return $ok;
		}
		return self::can_assign_role( YSPostTools::str_arg( $input, 'role' ) );
	}

	/**
	 * user-role-update 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_role_update( $input = null ) {
		$user = self::resolve( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$role = YSPostTools::str_arg( $input, 'role' );
		return [
			'summary'  => sprintf( /* translators: 1: 帳號 2: 角色 */ __( '把 %1$s 的角色改成 %2$s', 'ys-mcp' ), $user->user_login, $role ),
			'rows'     => [
				[ 'label' => __( '使用者', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 編號 2: 帳號 3: 顯示名稱 */ __( '#%1$s %2$s（%3$s）', 'ys-mcp' ), (int) $user->ID, $user->user_login, $user->display_name ) ],
				[ 'label' => __( '角色', 'ys-mcp' ), 'value' => implode( __( '、', 'ys-mcp' ), (array) $user->roles ) . ' → ' . $role, 'tone' => 'warning' ],
			],
			'warnings' => [],
		];
	}

	/**
	 * user-role-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_role( $input = null ) {
		$checked = self::validate_role_update( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$user = self::resolve( $input );
		$old  = (array) $user->roles;
		$role = YSPostTools::str_arg( $input, 'role' );
		$user->set_role( $role );
		$fresh = get_userdata( (int) $user->ID );
		return [
			'message' => '已把 #' . (int) $user->ID . ' ' . $user->user_login . ' 的角色從 ' . implode( '、', $old ) . ' 改成 ' . $role . '。',
			'user'    => $fresh instanceof \WP_User ? self::data( $fresh, false ) : null,
		];
	}

	/**
	 * user-password-reset-send 的核准前驗證：對方不能是高權限帳號以外的限制只有存在與 edit_user（在權限檢查）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_reset( $input = null ) {
		$user = self::resolve( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		if ( '' === (string) $user->user_email ) {
			return new \WP_Error( 'ys_mcp_no_email', '這個使用者沒有 email，寄不了重設密碼信。' );
		}
		return true;
	}

	/**
	 * user-password-reset-send 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_reset( $input = null ) {
		$user = self::resolve( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		return [
			'summary'  => sprintf( /* translators: %s: 帳號 */ __( '寄重設密碼信給 %s', 'ys-mcp' ), $user->user_login ),
			'rows'     => [
				[ 'label' => __( '使用者', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 編號 2: 帳號 3: 角色 */ __( '#%1$s %2$s（%3$s）', 'ys-mcp' ), (int) $user->ID, $user->user_login, implode( __( '、', 'ys-mcp' ), (array) $user->roles ) ) ],
				[ 'label' => __( '寄到', 'ys-mcp' ), 'value' => self::mask_email( (string) $user->user_email ) ],
			],
			'warnings' => [ __( '信裡的連結可以重設對方的密碼；確認是對方要求的再核准。', 'ys-mcp' ) ],
		];
	}

	/**
	 * user-password-reset-send。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function send_reset( $input = null ) {
		$checked = self::validate_reset( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$user   = self::resolve( $input );
		$result = retrieve_password( $user->user_login );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return [
			'message' => '已寄重設密碼信給 #' . (int) $user->ID . ' ' . $user->user_login . '（' . self::mask_email( (string) $user->user_email ) . '）。',
			'user_id' => (int) $user->ID,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 使用者資料。
	 *
	 * @param \WP_User $user     使用者。
	 * @param bool     $show_pii 是否顯示 email。
	 * @return array<string, mixed>
	 */
	private static function data( \WP_User $user, bool $show_pii ): array {
		return [
			'id'           => (int) $user->ID,
			'username'     => $user->user_login,
			'display_name' => $user->display_name,
			'email'        => $show_pii ? $user->user_email : self::mask_email( (string) $user->user_email ),
			'roles'        => array_values( (array) $user->roles ),
			'registered'   => $user->user_registered,
		];
	}
}
