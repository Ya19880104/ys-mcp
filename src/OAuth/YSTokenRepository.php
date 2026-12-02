<?php
/**
 * OAuth 權杖資料表存取（{prefix}ys_mcp_tokens）
 *
 * 一列＝一組 access＋refresh，兩個都只存 sha256。每組綁 client_id、agent_id、user_id、resource（RFC 8707）。
 * family_id＝同一次授權（同一個授權碼）之後輪替出來的所有組；撤銷一條連線＝撤銷整個 family。
 *
 * 狀態：
 * - active：access 未過期就能用，refresh 可以換新的一組。
 * - rotated：refresh 已經換過；successor_hash 記著接手那組的 refresh 雜湊（寬限期內的重試要用）。
 * - replaced：寬限期內的重試把它換掉了。這組的 refresh 之後再出現＝被偷用，撤銷整條鏈。
 * - revoked：撤銷（使用者、管理員、代理停用／改綁、重用偵測）。
 *
 * 所有搶占（換 refresh、接手重試）都是條件式 UPDATE，同時兩個請求只會有一個成功。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

use YangSheep\MCP\Database\YSTableMaker;

defined( 'ABSPATH' ) || exit;

final class YSTokenRepository {

	/** access token 有效秒數（1 小時）。 */
	public const ACCESS_TTL = HOUR_IN_SECONDS;

	/** refresh token 有效秒數（30 天；每次輪替重新計算）。 */
	public const REFRESH_TTL = 30 * DAY_IN_SECONDS;

	/** 換過的 refresh 在幾秒內再出現當成「回應沒收到的重試」，換發新的一組（超過就當重用，撤銷整條鏈）。 */
	public const REFRESH_GRACE = 30;

	public const STATUS_ACTIVE   = 'active';
	public const STATUS_ROTATED  = 'rotated';
	public const STATUS_REPLACED = 'replaced';
	public const STATUS_REVOKED  = 'revoked';

	/** 最後使用時間多久才寫一次（秒）。 */
	private const TOUCH_INTERVAL = 60;

	private static function table(): string {
		return YSTableMaker::table( 'tokens' );
	}

	private static function now( int $offset = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	/**
	 * 發一組 access＋refresh。
	 *
	 * @param array<string, mixed> $grant   family_id、parent_id、client_id、agent_id、user_id、scope、resource、last_used_at（選填）。
	 * @param string|null          $refresh 事先決定好的 refresh 明文（輪替時先記在舊的一組上），null＝新產生。
	 * @return array{id: int, access_token: string, refresh_token: string}|null 寫入失敗時 null。
	 */
	public static function issue( array $grant, ?string $refresh = null ): ?array {
		global $wpdb;
		$access  = YSOAuthCrypto::generate( YSOAuthCrypto::ACCESS_PREFIX );
		$refresh = $refresh ?? YSOAuthCrypto::generate( YSOAuthCrypto::REFRESH_PREFIX );
		$ok      = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			[
				'family_id'          => (string) $grant['family_id'],
				'parent_id'          => (int) ( $grant['parent_id'] ?? 0 ),
				'client_id'          => (string) $grant['client_id'],
				'agent_id'           => (int) $grant['agent_id'],
				'user_id'            => (int) $grant['user_id'],
				'scope'              => (string) $grant['scope'],
				'resource'           => (string) $grant['resource'],
				'access_hash'        => YSOAuthCrypto::hash( $access ),
				'access_expires_at'  => self::now( self::ACCESS_TTL ),
				'refresh_hash'       => YSOAuthCrypto::hash( $refresh ),
				'refresh_expires_at' => self::now( self::REFRESH_TTL ),
				'status'             => self::STATUS_ACTIVE,
				'created_at'         => self::now(),
				'last_used_at'       => isset( $grant['last_used_at'] ) && '' !== (string) $grant['last_used_at'] ? (string) $grant['last_used_at'] : null,
			],
			[ '%s', '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);
		if ( false === $ok ) {
			return null;
		}
		return [
			'id'            => (int) $wpdb->insert_id,
			'access_token'  => $access,
			'refresh_token' => $refresh,
		];
	}

	/**
	 * 依 access token 找（任何狀態；呼叫端判斷）。
	 *
	 * @param string $token access token 明文。
	 * @return array<string, mixed>|null
	 */
	public static function find_by_access( string $token ): ?array {
		if ( ! YSOAuthCrypto::looks_like( $token, YSOAuthCrypto::ACCESS_PREFIX ) ) {
			return null;
		}
		return self::find_by( 'access_hash', YSOAuthCrypto::hash( $token ) );
	}

	/**
	 * 依 refresh token 找（任何狀態）。
	 *
	 * @param string $token refresh token 明文。
	 * @return array<string, mixed>|null
	 */
	public static function find_by_refresh( string $token ): ?array {
		if ( ! YSOAuthCrypto::looks_like( $token, YSOAuthCrypto::REFRESH_PREFIX ) ) {
			return null;
		}
		return self::find_by( 'refresh_hash', YSOAuthCrypto::hash( $token ) );
	}

	/**
	 * 依雜湊欄位找，找到後再用 hash_equals 比一次。
	 *
	 * @param string $column access_hash／refresh_hash。
	 * @param string $hash   雜湊。
	 * @return array<string, mixed>|null
	 */
	private static function find_by( string $column, string $hash ): ?array {
		global $wpdb;
		if ( ! in_array( $column, [ 'access_hash', 'refresh_hash' ], true ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE {$column} = %s LIMIT 1", $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 欄位名來自白名單
		if ( ! is_array( $row ) || ! hash_equals( (string) $row[ $column ], $hash ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * 依 ID 找。
	 *
	 * @param int $id 列 ID。
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $row ) ? $row : null;
	}

	/**
	 * 換 refresh：搶下這一組（active → rotated），同時記下接手那組的 refresh 雜湊。
	 *
	 * @param int    $id             這一組的 ID。
	 * @param string $successor_hash 接手那組 refresh 的雜湊。
	 * @return int|false 1＝搶到；0＝已被別的請求換掉；false＝資料庫錯誤。
	 */
	public static function spend( int $id, string $successor_hash ) {
		global $wpdb;
		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s, rotated_at = %s, successor_hash = %s WHERE id = %d AND status = %s', self::STATUS_ROTATED, self::now(), $successor_hash, $id, self::STATUS_ACTIVE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return false === $changed ? false : ( $changed > 0 ? 1 : 0 );
	}

	/**
	 * 換發失敗時把搶下的那組還原（rotated → active），讓客戶端下次重試還能用。
	 *
	 * @param int $id 這一組的 ID。
	 */
	public static function unspend( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s, rotated_at = NULL, successor_hash = NULL WHERE id = %d AND status = %s', self::STATUS_ACTIVE, $id, self::STATUS_ROTATED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 寬限期內的重試：把接手者換成新的那組（successor_hash 仍是讀到的舊值才換）。
	 *
	 * @param int    $id       換過的那組 ID。
	 * @param string $previous 讀到的 successor_hash（空字串＝沒有）。
	 * @param string $new_hash 新接手那組 refresh 的雜湊。
	 * @return int|false 1＝接手成功；0＝別的重試搶先；false＝資料庫錯誤。
	 */
	public static function claim_retry( int $id, string $previous, string $new_hash ) {
		global $wpdb;
		$guard   = '' === $previous ? "(successor_hash IS NULL OR successor_hash = '')" : $wpdb->prepare( 'successor_hash = %s', $previous );
		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET successor_hash = %s WHERE id = %d AND status = %s AND {$guard}", $new_hash, $id, self::STATUS_ROTATED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $guard 已 prepare
		return false === $changed ? false : ( $changed > 0 ? 1 : 0 );
	}

	/**
	 * 目前記在這組上的接手者 refresh 雜湊。
	 *
	 * @param int $id 換過的那組 ID。
	 */
	public static function successor_hash( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT successor_hash FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 依 refresh 雜湊找接手的那一組。
	 *
	 * @param string $refresh_hash refresh 雜湊。
	 * @return array<string, mixed>|null
	 */
	public static function find_by_refresh_hash( string $refresh_hash ): ?array {
		return 64 === strlen( $refresh_hash ) ? self::find_by( 'refresh_hash', $refresh_hash ) : null;
	}

	/**
	 * 把一組標成 replaced（被寬限期內的重試換掉；只動 active 的）。
	 *
	 * @param string $refresh_hash 那組 refresh 的雜湊。
	 */
	public static function mark_replaced( string $refresh_hash ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s WHERE refresh_hash = %s AND status = %s', self::STATUS_REPLACED, $refresh_hash, self::STATUS_ACTIVE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 撤銷一組（只撤銷 active 的；換發中途失敗、或發完才發現被別人接手時用）。
	 *
	 * @param int $id 列 ID。
	 */
	public static function revoke_pair( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s WHERE id = %d', self::STATUS_REVOKED, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 撤銷整條鏈。回傳撤銷的列數。
	 *
	 * @param string $family_id 鏈識別碼。
	 */
	public static function revoke_family( string $family_id ): int {
		global $wpdb;
		if ( '' === $family_id ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s WHERE family_id = %s AND status <> %s', self::STATUS_REVOKED, $family_id, self::STATUS_REVOKED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 撤銷某代理底下的一條鏈（後台「撤銷連線」；family 必須屬於這個代理）。
	 *
	 * @param int    $agent_id  代理 ID。
	 * @param string $family_id 鏈識別碼。
	 */
	public static function revoke_family_for_agent( int $agent_id, string $family_id ): int {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $family_id ) ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s WHERE agent_id = %d AND family_id = %s AND status <> %s', self::STATUS_REVOKED, $agent_id, $family_id, self::STATUS_REVOKED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 撤銷某代理的所有權杖與未兌換的授權碼（代理停用、撤銷、改綁使用者、刪除時）。回傳撤銷的列數。
	 *
	 * @param int $agent_id 代理 ID。
	 */
	public static function revoke_for_agent( int $agent_id ): int {
		global $wpdb;
		YSCodeRepository::delete_for_agent( $agent_id );
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s WHERE agent_id = %d AND status <> %s', self::STATUS_REVOKED, $agent_id, self::STATUS_REVOKED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 撤銷某使用者的所有權杖與授權碼（使用者被刪、被移出本站、改密碼時）。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return int 這次改成撤銷的權杖列數。
	 */
	public static function revoke_for_user( $user_id ): int {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return 0;
		}
		YSCodeRepository::delete_for_user( $user_id );
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s WHERE user_id = %d AND status <> %s', self::STATUS_REVOKED, $user_id, self::STATUS_REVOKED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 刪掉某代理的所有權杖列（代理刪除時；稽核紀錄保留）。
	 *
	 * @param int $agent_id 代理 ID。
	 */
	public static function delete_for_agent( int $agent_id ): void {
		global $wpdb;
		YSCodeRepository::delete_for_agent( $agent_id );
		$wpdb->delete( self::table(), [ 'agent_id' => $agent_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 記下最後使用時間與 IP（一分鐘內只寫一次）。
	 *
	 * @param array<string, mixed> $row 權杖列。
	 * @param string               $ip  用戶端 IP。
	 */
	public static function touch( array $row, string $ip ): void {
		global $wpdb;
		$last = ! empty( $row['last_used_at'] ) ? strtotime( (string) $row['last_used_at'] . ' UTC' ) : 0;
		if ( $last && ( time() - $last ) < self::TOUCH_INTERVAL && (string) $row['last_used_ip'] === $ip ) {
			return;
		}
		$wpdb->update( self::table(), [ 'last_used_at' => self::now(), 'last_used_ip' => mb_substr( $ip, 0, 45 ) ], [ 'id' => (int) $row['id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 某代理目前有效的 OAuth 連線（每條鏈一筆：有 active、refresh 未過期的那組）。
	 *
	 * @param int $agent_id 代理 ID。
	 * @return array<int, array<string, mixed>> family_id、client_id、connected_at、last_used_at、last_used_ip。
	 */
	public static function connections_for_agent( int $agent_id ): array {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.family_id, a.client_id, a.last_used_at, a.last_used_ip,
				        ( SELECT MIN(f.created_at) FROM {$table} f WHERE f.family_id = a.family_id ) AS connected_at
				 FROM {$table} a
				 WHERE a.agent_id = %d AND a.status = %s AND a.refresh_expires_at > %s
				 ORDER BY a.id DESC LIMIT 100",
				$agent_id,
				self::STATUS_ACTIVE,
				self::now()
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * 某代理目前有效的連線數。
	 *
	 * @param int $agent_id 代理 ID。
	 */
	public static function count_connections( int $agent_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT family_id) FROM ' . self::table() . ' WHERE agent_id = %d AND status = %s AND refresh_expires_at > %s', $agent_id, self::STATUS_ACTIVE, self::now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 多個代理目前有效的連線數，一次查完（0.4.0-beta.5，主控台「全部連線」用）：代理 ID => 數目，條件與 count_connections() 相同。
	 *
	 * @param int[] $agent_ids 代理 ID。
	 * @return array<int, int>
	 */
	public static function count_connections_many( array $agent_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $agent_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$out = array_fill_keys( $ids, 0 );
		$now = self::now();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in   = implode( ',', $chunk ); // 已轉成正整數。
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT agent_id, COUNT(DISTINCT family_id) AS n FROM ' . self::table() . " WHERE agent_id IN ({$in}) AND status = %s AND refresh_expires_at > %s GROUP BY agent_id", self::STATUS_ACTIVE, $now ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $rows as $row ) {
				$out[ (int) $row['agent_id'] ] = (int) $row['n'];
			}
		}
		return $out;
	}

	/**
	 * 清理：refresh 過期超過一天的列（不論狀態）。
	 *
	 * @param int $limit 一次最多刪幾筆。
	 */
	public static function purge_expired( int $limit = 5000 ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE refresh_expires_at < %s LIMIT %d', self::now( -DAY_IN_SECONDS ), $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}
}
