<?php
/**
 * 代理資料表存取
 *
 * 狀態：active（啟用）、disabled（停用，可再啟用）、revoked（撤銷，金鑰雜湊清掉、不能再啟用）。
 * OAuth 連線（P2）：停用、撤銷、改綁使用者時，這個代理已發出的 OAuth 權杖全部撤銷；刪除時連權杖列一起刪。
 *
 * 綁定權限（sec1）：建立、改綁、重新產生金鑰時都要過 can_bind()——操作者要能管理對方帳號（edit_user），
 * 對方是超級管理員時操作者也要是，對方有操作者沒有的能力時拒絕。避免次級管理員拿到比自己大的帳號的金鑰。
 * 改綁使用者或帳號改密碼時，金鑰作廢（key_hash 清空），要重新產生；還有效的核准單一律關閉。
 * 停用、撤銷時也關閉還有效的核准單；綁定帳號被刪除時代理一律停用、金鑰作廢（disable_for_user()）。
 *
 * @package YangSheep\MCP\Agents
 */

namespace YangSheep\MCP\Agents;

use YangSheep\MCP\Auth\YSAgentKey;
use YangSheep\MCP\Auth\YSIpMatcher;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\OAuth\YSTokenRepository;

defined( 'ABSPATH' ) || exit;

final class YSAgentRepository {

	public const STATUS_ACTIVE   = 'active';
	public const STATUS_DISABLED = 'disabled';
	public const STATUS_REVOKED  = 'revoked';

	/** 最後使用時間多久才寫一次（秒），避免每個請求都寫資料庫。 */
	private const TOUCH_INTERVAL = 60;

	/** 比對能力時優先列出的敏感能力（錯誤訊息先講這些）。 */
	private const SENSITIVE_CAPS = [
		'unfiltered_html',
		'edit_users',
		'promote_users',
		'create_users',
		'delete_users',
		'manage_options',
		'activate_plugins',
		'install_plugins',
		'edit_plugins',
		'edit_themes',
		'edit_theme_options',
		'unfiltered_upload',
		'manage_network',
		'manage_network_users',
	];

	private static function table(): string {
		return YSTableMaker::table( 'agents' );
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * 依 ID 取一個代理。
	 *
	 * @param int $id 代理 ID。
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名固定
		return is_array( $row ) ? $row : null;
	}

	/**
	 * 依金鑰找代理：用雜湊查索引，再用 hash_equals 再比一次。
	 *
	 * @param string $key 金鑰明文。
	 * @return array<string, mixed>|null
	 */
	public static function find_by_key( string $key ): ?array {
		global $wpdb;
		if ( ! YSAgentKey::looks_valid( $key ) ) {
			return null;
		}
		$hash = YSAgentKey::hash( $key );
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE key_hash = %s LIMIT 1', $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( ! is_array( $row ) || ! YSAgentKey::matches( $key, (string) $row['key_hash'] ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * 列出代理。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * 綁定某使用者、啟用中的代理（OAuth 同意頁的選項）。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return array<int, array<string, mixed>>
	 */
	public static function active_for_user( int $user_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d AND status = %s ORDER BY name, id', $user_id, self::STATUS_ACTIVE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/** 啟用中的代理數。 */
	public static function count_active(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE status = %s', self::STATUS_ACTIVE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 操作者能不能把代理綁到（或替綁在）這個使用者身上。
	 *
	 * 規則：綁自己一律可以；綁別人時操作者要能 edit_user 對方；對方是超級管理員時操作者也要是；
	 * 對方擁有、操作者沒有的能力只要有一項就拒絕（例如對方有 unfiltered_html／edit_users、操作者沒有）。
	 * 操作者 0 只在 WP-CLI 沒帶 --user 時放行（能下 wp 指令的人已經是主機管理者）。
	 *
	 * @param int $actor  操作者 user ID。
	 * @param int $target 要綁定的使用者 ID。
	 * @return true|\WP_Error
	 */
	public static function can_bind( int $actor, int $target ) {
		return self::check_actor( $actor, $target, false );
	}

	/**
	 * 操作者能不能管理綁在這個使用者身上的代理或核准單：改授權、停用、撤銷、刪除、改設定、撤銷 OAuth 連線、核准／拒絕。
	 *
	 * 規則和 can_bind() 相同（edit_user、超級管理員、對方有的能力操作者都要有），
	 * 差別只在綁定的帳號已經不存在時放行（孤兒代理仍要能停用、撤銷、刪除）。
	 *
	 * @param int $actor  操作者 user ID。
	 * @param int $target 代理或核准單綁定的使用者 ID。
	 * @return true|\WP_Error
	 */
	public static function can_manage( int $actor, int $target ) {
		return self::check_actor( $actor, $target, true );
	}

	/**
	 * 操作者能不能管理這個代理（找不到代理時放行，由呼叫端回「找不到」）。
	 *
	 * @param int $actor    操作者 user ID。
	 * @param int $agent_id 代理 ID。
	 * @return true|\WP_Error
	 */
	public static function can_manage_agent( int $actor, int $agent_id ) {
		$agent = self::find( $agent_id );
		return $agent ? self::can_manage( $actor, (int) $agent['user_id'] ) : true;
	}

	/**
	 * can_bind()／can_manage() 共用的判斷。
	 *
	 * @param int  $actor  操作者 user ID。
	 * @param int  $target 對象使用者 ID。
	 * @param bool $manage true＝管理既有代理（對象不存在時放行）；false＝綁定。
	 * @return true|\WP_Error
	 */
	private static function check_actor( int $actor, int $target, bool $manage ) {
		$code = $manage ? 'ys_mcp_agent_manage_denied' : 'ys_mcp_agent_bind_denied';
		if ( $actor === $target && $actor > 0 ) {
			return true;
		}
		if ( 0 === $actor ) {
			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				return true;
			}
			return new \WP_Error( $code, $manage ? __( '要登入才能管理代理。', 'ys-mcp' ) : __( '要登入才能綁定代理。', 'ys-mcp' ) );
		}
		$target_user = $target ? get_userdata( $target ) : false;
		if ( ! $target_user ) {
			return $manage ? true : new \WP_Error( 'ys_mcp_agent_user', __( '綁定的 WordPress 使用者不存在。', 'ys-mcp' ) );
		}
		$label = $target_user->display_name ? $target_user->display_name : $target_user->user_login;
		if ( ! user_can( $actor, 'edit_user', $target ) ) {
			return new \WP_Error(
				$code,
				sprintf(
					/* translators: %s: 帳號名稱 */
					$manage ? __( '你沒有管理「%s」這個帳號的權限（edit_user），不能管理綁在他身上的代理與核准單。', 'ys-mcp' ) : __( '你沒有管理「%s」這個帳號的權限（edit_user），不能把代理綁給他。', 'ys-mcp' ),
					$label
				)
			);
		}
		if ( is_super_admin( $target ) && ! is_super_admin( $actor ) ) {
			return new \WP_Error(
				$code,
				sprintf(
					/* translators: %s: 帳號名稱 */
					$manage ? __( '「%s」是超級管理員，只有超級管理員能管理綁在他身上的代理與核准單。', 'ys-mcp' ) : __( '「%s」是超級管理員，只有超級管理員能把代理綁給他。', 'ys-mcp' ),
					$label
				)
			);
		}
		$missing = [];
		$caps    = array_keys( array_filter( (array) $target_user->allcaps ) );
		$ordered = array_merge( array_values( array_intersect( self::SENSITIVE_CAPS, $caps ) ), array_diff( $caps, self::SENSITIVE_CAPS ) );
		$roles   = wp_roles();
		foreach ( $ordered as $cap ) {
			$cap = (string) $cap;
			if ( '' === $cap || $roles->is_role( $cap ) ) {
				continue; // allcaps 裡也有角色名稱，不是能力。
			}
			if ( user_can( $target, $cap ) && ! user_can( $actor, $cap ) ) {
				$missing[] = $cap;
			}
		}
		if ( [] !== $missing ) {
			$shown = implode( __( '、', 'ys-mcp' ), array_slice( $missing, 0, 6 ) );
			$shown = count( $missing ) > 6 ? sprintf( /* translators: 1: 前幾項 2: 總共幾項 */ __( '%1$s 等 %2$s 項', 'ys-mcp' ), $shown, count( $missing ) ) : $shown;
			return new \WP_Error(
				$code,
				sprintf(
					/* translators: 1: 帳號名稱 2: 能力清單 */
					$manage ? __( '「%1$s」有你沒有的權限（%2$s），不能管理綁在他身上的代理與核准單；請權限更高的管理員處理。', 'ys-mcp' ) : __( '「%1$s」有你沒有的權限（%2$s），不能把代理綁給他；請權限更高的管理員處理。', 'ys-mcp' ),
					$label,
					$shown
				)
			);
		}
		return true;
	}

	/**
	 * 建立代理並產生金鑰。回傳 [代理 ID, 金鑰明文]；明文只在這裡出現一次。
	 * $with_key＝false：不產生金鑰（只走 OAuth 的連線），回傳 [代理 ID, '']。
	 *
	 * @param array<string, mixed> $data     name、description、user_id、expires_at（UTC 或空）、ip_allowlist。
	 * @param int                  $by       建立者 user ID（綁定權限照這個人檢查）。
	 * @param bool                 $with_key 產生金鑰。
	 * @return array{0:int,1:string}|\WP_Error
	 */
	public static function create( array $data, int $by, bool $with_key = true ) {
		global $wpdb;
		$clean = self::sanitize( $data );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$can = self::can_bind( $by, (int) $clean['user_id'] );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		// 不用金鑰（只走 OAuth 的用戶端，例如 ChatGPT、claude.ai）：key_hash／key_created_at 留 NULL、key_prefix 空，之後要用金鑰再按「產生金鑰」。
		$key = $with_key ? YSAgentKey::generate() : '';
		$now = self::now();
		$ok  = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			[
				'name'           => $clean['name'],
				'description'    => $clean['description'],
				'user_id'        => $clean['user_id'],
				'status'         => self::STATUS_ACTIVE,
				'key_hash'       => $with_key ? YSAgentKey::hash( $key ) : null,
				'key_prefix'     => $with_key ? YSAgentKey::display_prefix( $key ) : '',
				'key_created_at' => $with_key ? $now : null,
				'expires_at'     => $clean['expires_at'],
				'ip_allowlist'   => $clean['ip_allowlist'],
				'created_by'     => $by,
				'created_at'     => $now,
				'updated_at'     => $now,
			]
		);
		if ( false === $ok ) {
			return new \WP_Error( 'ys_mcp_agent_insert_failed', __( '代理建立失敗。', 'ys-mcp' ) );
		}
		return [ (int) $wpdb->insert_id, $key ];
	}

	/**
	 * 更新名稱、說明、綁定使用者、到期、IP 白名單（不含狀態與金鑰）。
	 *
	 * 操作者要能管理目前綁定的帳號（can_manage()）；改綁其他使用者時還要過 can_bind()；金鑰作廢（要重新產生）、還有效的核准單關閉、OAuth 連線撤銷。
	 *
	 * 本人在「連線 AI 助理」改的、而且代理不是本人建立的（created_by 不是綁定帳號）：IP 白名單與到期日只能收緊（$tighten_only）。
	 *
	 * @param int                  $id           代理 ID。
	 * @param array<string, mixed> $data         欄位。
	 * @param int                  $actor        操作者 user ID。
	 * @param bool                 $tighten_only IP 白名單與到期日只能收緊、不能放寬。
	 * @return true|\WP_Error
	 */
	public static function update( int $id, array $data, int $actor, bool $tighten_only = false ) {
		global $wpdb;
		$agent = self::find( $id );
		if ( ! $agent ) {
			return new \WP_Error( 'ys_mcp_agent_not_found', __( '找不到這個代理。', 'ys-mcp' ) );
		}
		// 改任何設定前，操作者要能管理目前綁定的帳號（低權限管理員不能改高權限帳號的代理）。
		$can = self::can_manage( $actor, (int) $agent['user_id'] );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		// 沒送 expires_at 時沿用資料庫裡的 UTC 值。
		$merged                   = array_merge( $agent, $data );
		$merged['expires_at_utc'] = ! array_key_exists( 'expires_at', $data );
		$clean                    = self::sanitize( $merged );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		if ( $tighten_only ) {
			$why = self::loosening( $agent, $clean );
			if ( '' !== $why ) {
				return new \WP_Error( 'ys_mcp_agent_tighten_only', $why );
			}
		}
		$rebind = (int) $agent['user_id'] !== (int) $clean['user_id'];
		if ( $rebind ) {
			$can = self::can_bind( $actor, (int) $clean['user_id'] );
			if ( is_wp_error( $can ) ) {
				return $can;
			}
		}
		$fields = [
			'name'         => $clean['name'],
			'description'  => $clean['description'],
			'user_id'      => $clean['user_id'],
			'expires_at'   => $clean['expires_at'],
			'ip_allowlist' => $clean['ip_allowlist'],
			'updated_at'   => self::now(),
		];
		if ( $rebind ) {
			$fields['key_hash'] = null; // 舊金鑰是給原使用者用的，改綁後作廢。
		}
		$wpdb->update( self::table(), $fields, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// 改綁其他使用者：原使用者授權的 OAuth 連線全部作廢（新使用者要自己重新授權），核准單也關閉。
		if ( $rebind ) {
			YSTokenRepository::revoke_for_agent( $id );
			\YangSheep\MCP\Approvals\YSApprovalRepository::close_for_agent( $id, __( '代理改綁使用者', 'ys-mcp' ) );
		}
		return true;
	}

	/**
	 * 停用某使用者名下所有代理的金鑰（改密碼時用）。狀態不變，管理員重新產生金鑰就能再用。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return int 作廢的金鑰數。
	 */
	public static function invalidate_keys_for_user( int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET key_hash = NULL, updated_at = %s WHERE user_id = %d AND key_hash IS NOT NULL', self::now(), $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 這次的修改有沒有放寬 IP 白名單或到期日（有就回說明，沒有回空字串）。
	 * - 到期日：原本沒有到期日時怎麼設都算收緊；原本有到期日時，新的也要有、而且不能比原本晚。
	 * - IP 白名單：原本是空的（不限制）時，填任何清單都算收緊；原本有清單時，新的不能是空的，
	 *   而且每一項要原樣在舊清單裡，或是舊清單允許的單一位址（新的 CIDR 不在舊清單裡一律當放寬）。
	 *
	 * @param array<string, mixed> $agent 原本的代理。
	 * @param array<string, mixed> $clean 清理過的新值。
	 */
	public static function loosening( array $agent, array $clean ): string {
		$old_exp = (string) ( $agent['expires_at'] ?? '' );
		$new_exp = (string) ( $clean['expires_at'] ?? '' );
		if ( '' !== $old_exp && ( '' === $new_exp || strtotime( $new_exp . ' UTC' ) > strtotime( $old_exp . ' UTC' ) ) ) {
			return __( '這個連線是管理員替你建立的，到期日只能提前、不能延後或取消。要延長請找網站管理員。', 'ys-mcp' );
		}
		$old_ips = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', (string) ( $agent['ip_allowlist'] ?? '' ) ) ?: [] ) ) );
		$new_ips = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', (string) ( $clean['ip_allowlist'] ?? '' ) ) ?: [] ) ) );
		if ( [] === $old_ips ) {
			return '';
		}
		$why = __( '這個連線是管理員替你建立的，IP 白名單只能刪減或縮小、不能清空或加入新的位址。要放寬請找網站管理員。', 'ys-mcp' );
		if ( [] === $new_ips ) {
			return $why;
		}
		$old_list = implode( "\n", $old_ips );
		foreach ( $new_ips as $entry ) {
			if ( in_array( $entry, $old_ips, true ) ) {
				continue;
			}
			if ( false === strpos( $entry, '/' ) && YSIpMatcher::allowed( $entry, $old_list ) ) {
				continue;
			}
			return $why;
		}
		return '';
	}

	/**
	 * 本人能不能在「連線 AI 助理」重新啟用這個代理：停用中的，只有本人自己停用的（disabled_by＝本人）才行。
	 * 管理員、WP-CLI、系統（帳號被刪等）停用的，以及升級前就停用的（disabled_by＝0），都要管理員重新啟用。
	 *
	 * @param array<string, mixed> $agent 代理。
	 * @param int                  $actor 本人。
	 */
	public static function owner_can_enable( array $agent, int $actor ): bool {
		if ( self::STATUS_DISABLED !== (string) ( $agent['status'] ?? '' ) ) {
			return true;
		}
		return $actor > 0 && (int) ( $agent['disabled_by'] ?? 0 ) === $actor && (int) $agent['user_id'] === $actor;
	}

	/**
	 * 本人在「連線 AI 助理」改 IP 白名單與到期日時，是不是只能收緊（代理不是本人建立的）。
	 *
	 * @param array<string, mixed> $agent 代理。
	 */
	public static function owner_tighten_only( array $agent ): bool {
		return (int) ( $agent['created_by'] ?? 0 ) !== (int) $agent['user_id'];
	}

	/**
	 * 這個代理從來沒有產生過金鑰（建立時選了只走 OAuth 的用戶端）。金鑰作廢（改綁、改密碼）的代理 key_created_at 還在，不算。
	 *
	 * @param array<string, mixed> $agent 代理。
	 */
	public static function is_keyless( array $agent ): bool {
		return null === ( $agent['key_hash'] ?? null ) && null === ( $agent['key_created_at'] ?? null );
	}

	/**
	 * 有代理（沒撤銷）的帳號 ID（存取政策收回時用）。
	 *
	 * @return int[]
	 */
	public static function owner_ids(): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM ' . self::table() . ' WHERE status <> %s AND user_id > 0', self::STATUS_REVOKED ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 某帳號名下的代理 ID（全部狀態）。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return int[]
	 */
	public static function ids_for_user( int $user_id ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE user_id = %d', $user_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 綁定的帳號是不是已經不在了（帳號被刪、多站時被移出本站）。這種代理不能啟用，只能改綁或刪除。
	 *
	 * @param array<string, mixed> $agent 代理。
	 */
	public static function bound_user_missing( array $agent ): bool {
		$user_id = (int) ( $agent['user_id'] ?? 0 );
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return true;
		}
		return is_multisite() && ! is_user_member_of_blog( $user_id );
	}

	/**
	 * 啟用或停用（撤銷過的不能再改）。停用時記下停用者（disabled_by；已經停用的不改，免得本人再按一次停用就把管理員的停用蓋成自己的），
	 * 啟用時清掉。本人能不能重新啟用由呼叫端先用 owner_can_enable() 判斷。
	 * 綁定的帳號已經不在時不能啟用（bound_user_missing()；畫面上也不顯示「啟用」）。
	 *
	 * @param int    $id     代理 ID。
	 * @param string $status active／disabled。
	 * @param int    $actor  操作者 user ID（WP-CLI 沒指定 --user 時是 0）。
	 * @return true|\WP_Error
	 */
	public static function set_status( int $id, string $status, int $actor = 0 ) {
		global $wpdb;
		if ( ! in_array( $status, [ self::STATUS_ACTIVE, self::STATUS_DISABLED ], true ) ) {
			return new \WP_Error( 'ys_mcp_bad_status', __( '狀態不正確。', 'ys-mcp' ) );
		}
		$agent = self::find( $id );
		if ( ! $agent ) {
			return new \WP_Error( 'ys_mcp_agent_not_found', __( '找不到這個代理。', 'ys-mcp' ) );
		}
		if ( self::STATUS_REVOKED === $agent['status'] ) {
			return new \WP_Error( 'ys_mcp_agent_revoked', __( '已撤銷的代理不能再啟用，請建立新的代理。', 'ys-mcp' ) );
		}
		if ( self::STATUS_ACTIVE === $status && self::bound_user_missing( $agent ) ) {
			return new \WP_Error( 'ys_mcp_agent_user_missing', __( '這個代理綁定的帳號已經不在了（已刪除或移出本站），不能啟用。請先改綁其他帳號（改綁後再重新產生金鑰），或直接刪除這個代理。', 'ys-mcp' ) );
		}
		$fields = [ 'status' => $status, 'updated_at' => self::now() ];
		if ( self::STATUS_ACTIVE === $status ) {
			$fields['disabled_by'] = 0;
		} elseif ( self::STATUS_DISABLED !== (string) $agent['status'] ) {
			$fields['disabled_by'] = max( 0, $actor );
		}
		$wpdb->update( self::table(), $fields, [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// 停用：OAuth 連線立即且永久失效（金鑰只是暫停，重新啟用就能用；OAuth 要重新授權）；
		// 待核准與已核准未使用的核准單一律關閉（重新啟用後要重新申請，不會讓停用前核准的單復活）。
		if ( self::STATUS_DISABLED === $status ) {
			YSTokenRepository::revoke_for_agent( $id );
			\YangSheep\MCP\Approvals\YSApprovalRepository::close_for_agent( $id, __( '代理已停用', 'ys-mcp' ) );
		}
		return true;
	}

	/**
	 * 綁定帳號被刪除（或移出本站）時：這個帳號名下的代理一律停用（已撤銷的維持撤銷）、金鑰作廢、
	 * OAuth 權杖撤銷、待核准與已核准未使用的核准單關閉。刪掉的帳號 ID 之後可能不會再出現，但代理列還在，
	 * 不能留著一把還能用的金鑰。
	 *
	 * @param int    $user_id 使用者 ID。
	 * @param string $note    核准單的關閉原因（空字串＝綁定的帳號已刪除）。
	 * @return int[] 處理到的代理 ID。
	 */
	public static function disable_for_user( int $user_id, string $note = '' ): array {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return [];
		}
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE user_id = %d', $user_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( [] === $ids ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . ' SET status = CASE WHEN status = %s THEN status ELSE %s END, disabled_by = 0, key_hash = NULL, updated_at = %s WHERE user_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::STATUS_REVOKED,
				self::STATUS_DISABLED,
				self::now(),
				$user_id
			)
		);
		foreach ( $ids as $id ) {
			YSTokenRepository::revoke_for_agent( $id );
			\YangSheep\MCP\Approvals\YSApprovalRepository::close_for_agent( $id, '' !== $note ? $note : __( '綁定的帳號已刪除', 'ys-mcp' ) );
		}
		return $ids;
	}

	/**
	 * 撤銷：清掉金鑰雜湊、狀態改 revoked，之後這把金鑰永遠無效。
	 *
	 * @param int $id 代理 ID。
	 * @return true|\WP_Error
	 */
	public static function revoke( int $id ) {
		global $wpdb;
		if ( ! self::find( $id ) ) {
			return new \WP_Error( 'ys_mcp_agent_not_found', __( '找不到這個代理。', 'ys-mcp' ) );
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			[
				'status'     => self::STATUS_REVOKED,
				'key_hash'   => null,
				'updated_at' => self::now(),
			],
			[ 'id' => $id ]
		);
		YSTokenRepository::revoke_for_agent( $id );
		\YangSheep\MCP\Approvals\YSApprovalRepository::close_for_agent( $id, __( '代理已撤銷', 'ys-mcp' ) );
		return true;
	}

	/**
	 * 重新產生金鑰（舊的立刻失效）。回傳新金鑰明文。
	 *
	 * 拿到明文就等於能用綁定帳號的身分操作，所以和建立一樣要過 can_bind()。
	 *
	 * @param int $id    代理 ID。
	 * @param int $actor 操作者 user ID。
	 * @return string|\WP_Error
	 */
	public static function rotate_key( int $id, int $actor ) {
		global $wpdb;
		$agent = self::find( $id );
		if ( ! $agent ) {
			return new \WP_Error( 'ys_mcp_agent_not_found', __( '找不到這個代理。', 'ys-mcp' ) );
		}
		if ( self::STATUS_REVOKED === $agent['status'] ) {
			return new \WP_Error( 'ys_mcp_agent_revoked', __( '已撤銷的代理不能重新產生金鑰。', 'ys-mcp' ) );
		}
		$can = self::can_bind( $actor, (int) $agent['user_id'] );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$key = YSAgentKey::generate();
		$now = self::now();
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			[
				'key_hash'       => YSAgentKey::hash( $key ),
				'key_prefix'     => YSAgentKey::display_prefix( $key ),
				'key_created_at' => $now,
				'updated_at'     => $now,
			],
			[ 'id' => $id ]
		);
		return $key;
	}

	/**
	 * 刪除代理（連同授權）。只能刪已撤銷或停用的；稽核紀錄保留。
	 *
	 * @param int $id 代理 ID。
	 * @return true|\WP_Error
	 */
	public static function delete( int $id ) {
		global $wpdb;
		$agent = self::find( $id );
		if ( ! $agent ) {
			return new \WP_Error( 'ys_mcp_agent_not_found', __( '找不到這個代理。', 'ys-mcp' ) );
		}
		if ( self::STATUS_ACTIVE === $agent['status'] ) {
			return new \WP_Error( 'ys_mcp_agent_active', __( '啟用中的代理不能直接刪除，請先停用或撤銷。', 'ys-mcp' ) );
		}
		YSGrantRepository::delete_for_agent( $id );
		YSTokenRepository::delete_for_agent( $id );
		\YangSheep\MCP\Approvals\YSApprovalRepository::close_for_agent( $id );
		$wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return true;
	}

	/**
	 * 記下最後使用時間與 IP（一分鐘內只寫一次）。
	 *
	 * @param array<string, mixed> $agent 代理資料列。
	 * @param string               $ip    用戶端 IP。
	 */
	public static function touch( array $agent, string $ip ): void {
		global $wpdb;
		$last = isset( $agent['last_used_at'] ) ? strtotime( (string) $agent['last_used_at'] . ' UTC' ) : 0;
		if ( $last && ( time() - $last ) < self::TOUCH_INTERVAL && (string) $agent['last_used_ip'] === $ip ) {
			return;
		}
		$wpdb->update( self::table(), [ 'last_used_at' => self::now(), 'last_used_ip' => $ip ], [ 'id' => (int) $agent['id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 清理欄位。
	 *
	 * @param array<string, mixed> $data 原始欄位。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function sanitize( array $data ) {
		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		if ( '' === $name ) {
			return new \WP_Error( 'ys_mcp_agent_name', __( '請填代理名稱。', 'ys-mcp' ) );
		}
		$user_id = absint( $data['user_id'] ?? 0 );
		$user    = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			return new \WP_Error( 'ys_mcp_agent_user', __( '綁定的 WordPress 使用者不存在。', 'ys-mcp' ) );
		}
		if ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) {
			return new \WP_Error( 'ys_mcp_agent_user', __( '綁定的使用者不是這個站的成員。', 'ys-mcp' ) );
		}

		// 到期：後台與 CLI 給的是網站時區的日期（當天 23:59:59 到期）；資料庫裡已存的值本來就是 UTC（帶 expires_at_utc 旗標）。
		$expires = null;
		$raw_exp = trim( (string) ( $data['expires_at'] ?? '' ) );
		if ( '' !== $raw_exp ) {
			if ( ! empty( $data['expires_at_utc'] ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $raw_exp ) ) {
				$expires = $raw_exp;
			} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw_exp ) && false !== strtotime( $raw_exp ) ) {
				$expires = get_gmt_from_date( $raw_exp . ' 23:59:59' );
			} else {
				return new \WP_Error( 'ys_mcp_agent_expires', __( '到期日格式不正確（YYYY-MM-DD）。', 'ys-mcp' ) );
			}
		}

		$ip_raw = (string) ( $data['ip_allowlist'] ?? '' );
		$ips    = YSIpMatcher::normalize( $ip_raw );
		if ( '' !== trim( $ip_raw ) && '' === $ips ) {
			return new \WP_Error( 'ys_mcp_agent_ip', __( 'IP 白名單沒有任何有效的位址（可填 IPv4、IPv6 或 CIDR）。', 'ys-mcp' ) );
		}

		return [
			'name'         => mb_substr( $name, 0, 191 ),
			'description'  => sanitize_textarea_field( (string) ( $data['description'] ?? '' ) ),
			'user_id'      => $user_id,
			'expires_at'   => $expires,
			'ip_allowlist' => $ips,
		];
	}
}
