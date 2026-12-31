<?php
/**
 * 專用帳號（AI 助理）：精靈建立的 WordPress 使用者，只給 MCP 用（設計稿 §6）
 *
 * - 角色 ys_mcp_assistant（顯示「AI 助理」）只有 read；範圍需要的能力加在帳號上（使用者層級能力），
 *   同一個角色的不同帳號可以有不同範圍。YSToolScope::FORBIDDEN_CAPS 角色與帳號都不准有。
 * - 不能登入：authenticate 優先序 100 回錯誤（擋 wp-login、XML-RPC、應用程式密碼）、不提供應用程式密碼、不能重設密碼；
 *   密碼是不顯示的 64 字隨機字串；信箱用保留網域 ys-mcp-assistant.invalid（寄不出去）。
 * - 繞過 authenticate 的登入（一次性登入連結、SSO 這類直接發 cookie 或直接認人的外掛）也擋（0.2.0-beta.2 強化）：
 *   1. send_auth_cookies：不發專用帳號的登入 cookie，剛建的工作階段銷毀；
 *   2. wp_login：登入流程走到這裡就登出（銷毀工作階段、清 cookie）並回 403；
 *   3. determine_current_user（最後一個）：認出來是專用帳號時身分一律不成立——唯一例外是 YS CART 後台迴路請求
 *      （YSCartAdminSession 建的工作階段帶 LOOPBACK_MARK 標記，用 attach_session_information 加上，客戶端偽造不了）；
 *   4. init（優先序 0）：上一步擋下的請求，非 MCP 端點一律登出並回 403；MCP 端點只丟掉 cookie 身分，代理金鑰與 OAuth
 *      照常驗（YSAuthenticator 直接 wp_set_current_user，不經 determine_current_user）；
 *   5. xmlrpc_call：XML-RPC 登入後的呼叫一律拒絕。
 *   「登出」＝銷毀這次 cookie 的工作階段、清 cookie、目前使用者設成訪客；沒有迴路工作階段在跑時把全部工作階段銷毀。
 *   不觸發 wp_logout 動作（避免其他外掛在登出時轉址，蓋掉 403）。
 * - 標記：user meta _ys_mcp_assistant＝1。
 * - 刪除：操作者要有 delete_users 且能管理這個帳號；內容轉給操作者（不刪文章）；deleted_user 觸發既有邏輯停用代理；
 *   政策裡的個人設定一併拿掉；沒有專用帳號了就移除角色。
 *
 * @package YangSheep\MCP\Agents
 */

namespace YangSheep\MCP\Agents;

use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Import\YSImportLock;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Server\YSOutputGuard;

defined( 'ABSPATH' ) || exit;

final class YSAssistantAccount {

	/** 角色代稱。 */
	public const ROLE = 'ys_mcp_assistant';

	/** 角色顯示名稱。 */
	public const ROLE_LABEL = 'AI 助理';

	/** 1.8.0：角色的顯示名稱（目前畫面的語言；存進角色表的是 ROLE_LABEL）。 */
	public static function role_label(): string {
		return __( 'AI 助理', 'ys-mcp' );
	}

	/**
	 * 1.8.0：角色表存的是中文名稱，WordPress 自己的畫面（使用者列表、角色選單）經 translate_user_role() 顯示時換成目前語言。
	 *
	 * @param string $translated 譯文。
	 * @param string $text       原文。
	 * @param string $context    情境。
	 */
	public static function translate_role( $translated, $text = '', $context = '' ) {
		return 'User role' === $context && self::ROLE_LABEL === $text ? self::role_label() : $translated;
	}

	/** 標記用的 user meta。 */
	public const META = '_ys_mcp_assistant';

	/** 信箱網域（RFC 2606 保留的 .invalid，寄不出去）。 */
	public const EMAIL_DOMAIN = 'ys-mcp-assistant.invalid';

	/** 迴路工作階段的標記（存在工作階段資料裡，伺服器端才有）。 */
	public const LOOPBACK_MARK = 'ys_mcp_loopback';

	/** 迴路工作階段上寫的是哪一個 AI 代理（1.4.9；給 YS Admin Menu 的操作歷史看，純文字，輸出時要跳脫）。 */
	public const SESSION_AGENT_ID   = 'ys_mcp_agent_id';
	public const SESSION_AGENT_NAME = 'ys_mcp_agent_name';

	/** 改登入紀錄前最多等別的請求幾秒（別人只會拿著幾毫秒）。 */
	private const SESSION_WAIT = 5.0;

	/** 被擋下的請求回的錯誤代碼。 */
	public const SESSION_ERROR = 'ys_mcp_assistant_session';

	/** @var int 這次請求 determine_current_user 擋下的專用帳號（init 時登出並拒絕）。 */
	private static int $blocked = 0;

	/** @var bool determine_current_user 判斷中（重入時一律不給身分）。 */
	private static bool $resolving = false;

	/** @var bool 正在建迴路工作階段（attach_session_information 加標記）。 */
	private static bool $loopback_pending = false;

	/** 確保角色存在，而且只有 read（有人另外加了能力就拿掉）。 */
	public static function ensure_role(): void {
		$role = get_role( self::ROLE );
		if ( ! $role ) {
			add_role( self::ROLE, self::ROLE_LABEL, [ 'read' => true ] );
			return;
		}
		foreach ( array_keys( (array) $role->capabilities ) as $cap ) {
			if ( 'read' !== $cap ) {
				$role->remove_cap( (string) $cap );
			}
		}
		if ( empty( $role->capabilities['read'] ) ) {
			$role->add_cap( 'read' );
		}
	}

	/**
	 * 建立專用帳號。
	 *
	 * @param string   $login        登入名（英數、底線、點、連字號，3～60 字）。
	 * @param string   $display_name 顯示名稱（空白＝登入名）。
	 * @param string[] $caps         要給的能力（YSToolScope::caps_for() 的結果；禁用能力一律不給）。
	 * @return int|\WP_Error 使用者 ID。
	 */
	public static function create( string $login, string $display_name, array $caps ) {
		$clean = sanitize_user( $login, true );
		if ( '' === $clean || $clean !== $login || ! preg_match( '/^[A-Za-z0-9_.\-]{3,60}$/', $login ) ) {
			return new \WP_Error( 'ys_mcp_assistant_login', __( '登入名只能用英文字母、數字、底線、點、連字號，3～60 字。', 'ys-mcp' ) );
		}
		if ( username_exists( $login ) ) {
			return new \WP_Error( 'ys_mcp_assistant_exists', sprintf( /* translators: %s: 登入名 */ __( '登入名「%s」已經有人用了，請換一個。', 'ys-mcp' ), $login ) );
		}
		$email = strtolower( (string) preg_replace( '/[^A-Za-z0-9_.\-]/', '-', $login ) ) . '@' . self::EMAIL_DOMAIN;
		if ( email_exists( $email ) ) {
			$email = strtolower( $login ) . '-' . wp_generate_password( 6, false, false ) . '@' . self::EMAIL_DOMAIN;
		}
		self::ensure_role();
		$display = sanitize_text_field( $display_name );
		$user_id = wp_insert_user(
			[
				'user_login'           => $login,
				'user_pass'            => wp_generate_password( 64, true, true ),
				'user_email'           => $email,
				'display_name'         => '' !== $display ? mb_substr( $display, 0, 100 ) : $login,
				'nickname'             => '' !== $display ? mb_substr( $display, 0, 100 ) : $login,
				'role'                 => self::ROLE,
				'show_admin_bar_front' => 'false',
				'description'          => __( 'YS MCP 專用帳號（AI 助理），只能透過 MCP 使用，不能登入。', 'ys-mcp' ),
			]
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		update_user_meta( (int) $user_id, self::META, '1' );
		self::set_caps( (int) $user_id, $caps );
		return (int) $user_id;
	}

	/**
	 * 換掉帳號層級的能力（角色帶的不動）。禁用能力一律不給。
	 *
	 * @param int      $user_id 使用者 ID。
	 * @param string[] $caps    能力。
	 */
	public static function set_caps( int $user_id, array $caps ): void {
		$user = get_userdata( $user_id );
		if ( ! $user || ! self::is_assistant( $user_id ) ) {
			return;
		}
		$wp_roles = wp_roles();
		foreach ( array_keys( (array) $user->caps ) as $cap ) {
			if ( self::ROLE !== (string) $cap && ! $wp_roles->is_role( (string) $cap ) ) {
				$user->remove_cap( (string) $cap );
			}
		}
		foreach ( $caps as $cap ) {
			$cap = (string) $cap;
			if ( '' === $cap || 'read' === $cap || YSToolScope::is_forbidden_cap( $cap ) || $wp_roles->is_role( $cap ) || ! preg_match( '/^[a-z0-9_]{1,100}$/', $cap ) ) {
				continue;
			}
			$user->add_cap( $cap );
		}
		// read 也放在帳號上：角色若被其他外掛暫時移除（YS CART 每次請求會重建角色），帳號仍保有 read。
		$user->add_cap( 'read' );
	}

	/**
	 * 是不是專用帳號。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function is_assistant( int $user_id ): bool {
		return $user_id > 0 && '1' === (string) get_user_meta( $user_id, self::META, true );
	}

	/**
	 * 全部專用帳號。
	 *
	 * @return \WP_User[]
	 */
	public static function all(): array {
		return get_users(
			[
				'meta_key'   => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'    => 'ID',
				'order'      => 'DESC',
				'number'     => 500,
			]
		);
	}

	/**
	 * filter authenticate（優先序 100）：專用帳號一律不能登入（帳密、XML-RPC、應用程式密碼都擋）。
	 *
	 * @param \WP_User|\WP_Error|null $user     前面的驗證結果。
	 * @param string                  $username 登入名。
	 * @param string                  $password 密碼。
	 * @return \WP_User|\WP_Error|null
	 */
	public static function block_login( $user, $username = '', $password = '' ) {
		unset( $username, $password );
		if ( $user instanceof \WP_User && self::is_assistant( (int) $user->ID ) ) {
			return new \WP_Error( 'ys_mcp_assistant_login', __( '這是 AI 助理專用帳號，只能透過 MCP 使用，不能登入。', 'ys-mcp' ) );
		}
		return $user;
	}

	/**
	 * filter wp_is_application_passwords_available_for_user：專用帳號不提供應用程式密碼。
	 *
	 * @param bool          $available 原本的判斷。
	 * @param \WP_User|null $user      帳號。
	 */
	public static function app_passwords( $available, $user = null ): bool {
		if ( $user instanceof \WP_User && self::is_assistant( (int) $user->ID ) ) {
			return false;
		}
		return (bool) $available;
	}

	/**
	 * filter allow_password_reset：專用帳號不能重設密碼。
	 *
	 * @param bool|\WP_Error $allow   原本的判斷。
	 * @param int            $user_id 使用者 ID。
	 * @return bool|\WP_Error
	 */
	public static function allow_password_reset( $allow, $user_id = 0 ) {
		return self::is_assistant( (int) $user_id ) ? false : $allow;
	}

	/**
	 * 替 YS CART 後台迴路請求建工作階段（帶 LOOPBACK_MARK）。只有 YSCartAdminSession 用。
	 *
	 * @param int $user_id    使用者。
	 * @param int $expiration 到期時間（Unix 時間）。
	 */
	public static function create_loopback_session( int $user_id, int $expiration ): string {
		$token = self::change_sessions(
			$user_id,
			static function ( $manager ) use ( $expiration ) {
				self::$loopback_pending = true;
				try {
					return $manager->create( $expiration );
				} finally {
					self::$loopback_pending = false;
				}
			}
		);
		return is_string( $token ) ? $token : '';
	}

	/**
	 * 銷毀迴路工作階段（1.5.0）。只有 YSCartAdminSession 用。
	 *
	 * @param int    $user_id 使用者。
	 * @param string $token   工作階段權杖。
	 */
	public static function destroy_loopback_session( int $user_id, string $token ): void {
		self::change_sessions(
			$user_id,
			static function ( $manager ) use ( $token ) {
				$manager->destroy( $token );
				return null;
			}
		);
	}

	/**
	 * 改一個帳號的登入紀錄（1.5.0）：先排隊，再重讀資料庫，然後才改。
	 *
	 * WordPress 把一個帳號的全部登入存成一筆使用者資料，改的時候是整包讀出、改完、整包寫回，沒有鎖，
	 * 而且讀到的可能是這次請求一開始就放在記憶體裡的舊資料。同一個帳號同時有兩個請求在改，後寫的會把先建的登入蓋掉：
	 * AI 平行呼叫工具時後台會把前一個轉回登入頁；綁的是一般管理員帳號時，那個人剛登入的也會不見。
	 * 鎖用匯入的那一種（同一個程序可能正拿著匯入的鎖，舊版資料庫再拿一把會放掉前一把，那邊有處理）；等不到就不排隊，照樣重讀再改。
	 *
	 * @param int      $user_id 使用者。
	 * @param callable $change  function( WP_Session_Tokens $manager ): mixed。
	 * @return mixed $change 的回傳值。
	 */
	private static function change_sessions( int $user_id, callable $change ) {
		$name = 'sessions_' . $user_id;
		$lock = YSImportLock::wait( $name, 0, self::SESSION_WAIT );
		try {
			wp_cache_delete( $user_id, 'user_meta' );
			return $change( \WP_Session_Tokens::get_instance( $user_id ) );
		} finally {
			YSImportLock::release( $name, $lock );
		}
	}

	/**
	 * filter attach_session_information：建迴路工作階段時加標記，並寫上是哪一個 AI 代理（1.4.9）。
	 *
	 * @param mixed $session 工作階段資料。
	 * @param int   $user_id 使用者。
	 * @return mixed
	 */
	public static function mark_loopback_session( $session, $user_id = 0 ) {
		unset( $user_id );
		if ( self::$loopback_pending && is_array( $session ) ) {
			$session[ self::LOOPBACK_MARK ] = 1;
			if ( YSRequestContext::agent_id() > 0 ) {
				$session[ self::SESSION_AGENT_ID ]   = YSRequestContext::agent_id();
				$session[ self::SESSION_AGENT_NAME ] = mb_substr( sanitize_text_field( YSRequestContext::agent_name() ), 0, 100 );
			}
		}
		return $session;
	}

	/**
	 * filter ys_admin_menu_history_origin（YS Admin Menu 的操作歷史；1.4.9）：AI 做的事填上是哪一個代理。
	 * MCP 請求看這次請求的代理；YS CART 後台表單走迴路，在另一個行程，看工作階段上寫的名稱。別人已經填了就不動。
	 *
	 * @param mixed $origin type、label。
	 * @return mixed
	 */
	public static function history_origin( $origin ) {
		if ( ! is_array( $origin ) || 'ai' !== ( $origin['type'] ?? '' ) || '' !== (string) ( $origin['label'] ?? '' ) ) {
			return $origin;
		}
		$name = YSRequestContext::agent_name();
		if ( '' === $name && get_current_user_id() > 0 ) {
			$session = \WP_Session_Tokens::get_instance( get_current_user_id() )->get( wp_get_session_token() );
			$name    = is_array( $session ) && ! empty( $session[ self::LOOPBACK_MARK ] ) ? (string) ( $session[ self::SESSION_AGENT_NAME ] ?? '' ) : '';
		}
		$name = sanitize_text_field( $name );
		return '' !== $name ? array_merge( $origin, [ 'label' => $name ] ) : $origin;
	}

	/**
	 * 標記檢查（不經 get_user_meta 的 filter：determine_current_user 裡用，避免其他外掛的 meta filter 回頭問目前使用者）。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	private static function marked( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$meta = wp_cache_get( $user_id, 'user_meta' );
		if ( ! is_array( $meta ) ) {
			$all  = update_meta_cache( 'user', [ $user_id ] );
			$meta = is_array( $all ) && isset( $all[ $user_id ] ) && is_array( $all[ $user_id ] ) ? $all[ $user_id ] : [];
		}
		return isset( $meta[ self::META ][0] ) && '1' === (string) $meta[ self::META ][0];
	}

	/**
	 * 這次請求帶的登入 cookie 裡、屬於這個帳號的工作階段權杖（auth／secure_auth 與 logged_in）。
	 *
	 * @param \WP_User $user 帳號。
	 * @return string[]
	 */
	private static function cookie_tokens( \WP_User $user ): array {
		$tokens = [];
		foreach ( [ '', 'logged_in' ] as $scheme ) {
			$parsed = wp_parse_auth_cookie( '', $scheme );
			if ( is_array( $parsed ) && '' !== (string) ( $parsed['token'] ?? '' ) && hash_equals( (string) $user->user_login, (string) ( $parsed['username'] ?? '' ) ) ) {
				$tokens[ (string) $parsed['token'] ] = true;
			}
		}
		return array_keys( $tokens );
	}

	/**
	 * 這次請求的 cookie 是不是迴路工作階段（權杖還有效、帶 LOOPBACK_MARK）。
	 *
	 * @param \WP_User $user 帳號。
	 */
	private static function is_loopback_cookie( \WP_User $user ): bool {
		$manager = \WP_Session_Tokens::get_instance( (int) $user->ID );
		foreach ( self::cookie_tokens( $user ) as $token ) {
			$session = $manager->get( $token );
			if ( is_array( $session ) && ! empty( $session[ self::LOOPBACK_MARK ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * filter determine_current_user（PHP_INT_MAX，最後一個）：專用帳號的身分一律不成立（cookie、應用程式密碼、
	 * 其他外掛認出來的都一樣），記下來給 init 登出並拒絕。迴路工作階段的 cookie 例外。
	 *
	 * @param int|false $user_id 前面認出的使用者。
	 * @return int|false
	 */
	public static function strip_identity( $user_id ) {
		if ( self::$resolving ) {
			return false; // 判斷中被重入（其他外掛的 filter 回頭問目前使用者）：判斷完成前不給任何身分。
		}
		$id = is_int( $user_id ) || ( is_string( $user_id ) && ctype_digit( $user_id ) ) ? (int) $user_id : 0;
		if ( $id <= 0 ) {
			return $user_id;
		}
		self::$resolving = true;
		try {
			if ( ! self::marked( $id ) ) {
				return $user_id;
			}
			$user = get_userdata( $id );
			if ( $user instanceof \WP_User && self::is_loopback_cookie( $user ) ) {
				return $user_id;
			}
		} finally {
			self::$resolving = false;
		}
		self::$blocked = $id;
		return false;
	}

	/** 這次請求被擋下、還沒處理的專用帳號（0＝沒有）。 */
	public static function blocked_user(): int {
		return self::$blocked;
	}

	/**
	 * action init（優先序 0）：determine_current_user 擋下專用帳號時，登出；非 MCP 端點再回 403。
	 * 核心在 init 之前（WP::init）就決定了目前使用者，所以到這裡標記一定已經記下。
	 */
	public static function enforce_session_block(): void {
		$user_id = self::$blocked;
		if ( $user_id <= 0 ) {
			return;
		}
		self::$blocked = 0;
		self::logout( $user_id );
		if ( YSOutputGuard::is_own_rest_request() ) {
			return; // MCP 端點：cookie 身分已丟掉，照常用代理金鑰或 OAuth 驗證。
		}
		self::deny();
	}

	/**
	 * filter send_auth_cookies（PHP_INT_MAX）：不發專用帳號的登入 cookie（一次性登入連結、SSO 外掛直接呼叫 wp_set_auth_cookie 的情況），
	 * 剛建的工作階段一併銷毀。
	 *
	 * @param bool   $send       是否送出。
	 * @param int    $expire     cookie 到期。
	 * @param int    $expiration 驗證到期。
	 * @param int    $user_id    使用者 ID（清 cookie 時是 0）。
	 * @param string $scheme     auth／secure_auth。
	 * @param string $token      工作階段權杖。
	 * @return bool
	 */
	public static function refuse_auth_cookies( $send, $expire = 0, $expiration = 0, $user_id = 0, $scheme = '', $token = '' ) {
		unset( $expire, $expiration, $scheme );
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! self::marked( $user_id ) ) {
			return $send;
		}
		if ( is_string( $token ) && '' !== $token ) {
			\WP_Session_Tokens::get_instance( $user_id )->destroy( $token );
		}
		return false;
	}

	/**
	 * action wp_login（優先序 0）：不管哪個外掛讓專用帳號走到登入完成，一律登出並回 403。
	 *
	 * @param string        $user_login 登入名。
	 * @param \WP_User|null $user       帳號。
	 */
	public static function on_wp_login( $user_login = '', $user = null ): void {
		unset( $user_login );
		if ( ! $user instanceof \WP_User || ! self::marked( (int) $user->ID ) ) {
			return;
		}
		self::logout( (int) $user->ID );
		self::deny();
	}

	/**
	 * action xmlrpc_call（優先序 0）：XML-RPC 登入後的呼叫，目前使用者是專用帳號就登出並回 XML-RPC 403 錯誤。
	 *
	 * @param string           $name   方法名稱。
	 * @param mixed            $args   參數。
	 * @param \IXR_Server|null $server XML-RPC 伺服器。
	 */
	public static function block_xmlrpc_call( $name = '', $args = null, $server = null ): void {
		unset( $name, $args );
		$user_id = get_current_user_id();
		if ( ! self::marked( $user_id ) ) {
			return;
		}
		self::logout( $user_id );
		$message = __( '這是 AI 助理專用帳號，只能透過 MCP 使用，不能用 XML-RPC。', 'ys-mcp' );
		if ( $server instanceof \IXR_Server ) {
			$server->error( new \IXR_Error( 403, $message ) );
			return;
		}
		wp_die( esc_html( $message ), '', [ 'response' => 403 ] );
	}

	/**
	 * 登出：銷毀這次 cookie 的工作階段、清 cookie、目前使用者設成訪客。沒有迴路工作階段在跑時，全部工作階段一起銷毀。
	 *
	 * @param int $user_id 專用帳號。
	 */
	private static function logout( int $user_id ): void {
		$user   = get_userdata( $user_id );
		$tokens = $user instanceof \WP_User ? self::cookie_tokens( $user ) : [];
		self::change_sessions(
			$user_id,
			static function ( $manager ) use ( $tokens ) {
				foreach ( $tokens as $token ) {
					$manager->destroy( $token );
				}
				foreach ( $manager->get_all() as $session ) {
					if ( is_array( $session ) && ! empty( $session[ self::LOOPBACK_MARK ] ) ) {
						return null;
					}
				}
				$manager->destroy_all();
				return null;
			}
		);
		if ( ! headers_sent() ) {
			wp_clear_auth_cookie();
		}
		wp_set_current_user( 0 );
	}

	/** 回 403（admin-ajax、JSON 請求由 wp_die 自己選格式）。 */
	private static function deny(): void {
		wp_die(
			esc_html__( '這是 AI 助理專用帳號，只能透過 MCP 使用，不能登入；這次的登入狀態已經登出。', 'ys-mcp' ),
			esc_html__( '不能登入', 'ys-mcp' ),
			[
				'response'  => 403,
				'code'      => self::SESSION_ERROR,
				'back_link' => false,
			]
		);
	}

	/**
	 * 刪除專用帳號。
	 *
	 * @param int $user_id 專用帳號。
	 * @param int $actor   操作者（內容轉給他）。
	 * @return true|\WP_Error
	 */
	public static function delete( int $user_id, int $actor ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new \WP_Error( 'ys_mcp_assistant_not_found', __( '找不到這個帳號。', 'ys-mcp' ) );
		}
		if ( ! self::is_assistant( $user_id ) ) {
			return new \WP_Error( 'ys_mcp_assistant_not_assistant', __( '這不是 YS MCP 建立的專用帳號，請到「使用者」頁面處理。', 'ys-mcp' ) );
		}
		if ( $actor <= 0 || $actor === $user_id || ! user_can( $actor, 'delete_users' ) ) {
			return new \WP_Error( 'ys_mcp_assistant_delete_denied', __( '你沒有刪除帳號的權限（delete_users）。', 'ys-mcp' ) );
		}
		$can = YSAgentRepository::can_manage( $actor, $user_id );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( ! wp_delete_user( $user_id, $actor ) ) {
			return new \WP_Error( 'ys_mcp_assistant_delete_failed', __( '帳號刪除失敗。', 'ys-mcp' ) );
		}
		// deleted_user 已觸發 YSUserCleanup（代理停用、金鑰作廢）與 YSAccessPolicy::forget_user；這裡再做一次不會有副作用。
		YSAccessPolicy::forget_user( $user_id );
		if ( [] === self::all() ) {
			remove_role( self::ROLE );
		}
		return true;
	}
}
