<?php
/**
 * OAuth 客戶端資料表存取（{prefix}ys_mcp_clients）
 *
 * 只有 public client：沒有 client secret，安全靠 PKCE＋逐字比對的 redirect_uri。
 * 清理規則：註冊後一直沒換過 token 的（沒走完授權）、以及很久沒用且沒有有效權杖的客戶端會被刪掉。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

use YangSheep\MCP\Database\YSTableMaker;

defined( 'ABSPATH' ) || exit;

final class YSClientRepository {

	/** 客戶端總數上限（清理後仍超過就不再接受註冊）。 */
	public const MAX_CLIENTS = 200;

	/** 同一個 IP 一小時內最多註冊幾個。 */
	public const MAX_PER_IP_PER_HOUR = 20;

	/** 註冊後多久沒換過 token 就刪（秒）。數量到上限時，註冊端點會改用一小時再清一次。 */
	public const UNUSED_TTL = DAY_IN_SECONDS;

	/** 多久沒用、又沒有有效權杖的客戶端要刪（秒）。 */
	public const IDLE_TTL = 90 * DAY_IN_SECONDS;

	/** 最後使用時間多久才寫一次（秒）。 */
	private const TOUCH_INTERVAL = 300;

	private static function table(): string {
		return YSTableMaker::table( 'clients' );
	}

	private static function now( int $offset = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	/**
	 * 依 client_id 找客戶端。
	 *
	 * @param string $client_id client_id。
	 * @return array<string, mixed>|null
	 */
	public static function find( string $client_id ): ?array {
		global $wpdb;
		if ( ! YSOAuthCrypto::looks_like_client_id( $client_id ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE client_id = %s LIMIT 1', $client_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名固定
		if ( ! is_array( $row ) || ! hash_equals( (string) $row['client_id'], $client_id ) ) {
			return null;
		}
		$uris                 = json_decode( (string) $row['redirect_uris'], true );
		$row['redirect_list'] = is_array( $uris ) ? array_values( array_filter( $uris, 'is_string' ) ) : [];
		return $row;
	}

	/**
	 * redirect_uri 是否完全等於登錄值之一（逐字比對，不做任何正規化）。
	 *
	 * @param array<string, mixed> $client 客戶端資料列（find() 的結果）。
	 * @param string               $uri    請求帶的 redirect_uri。
	 */
	public static function has_redirect_uri( array $client, string $uri ): bool {
		if ( '' === $uri ) {
			return false;
		}
		foreach ( (array) ( $client['redirect_list'] ?? [] ) as $registered ) {
			if ( is_string( $registered ) && hash_equals( $registered, $uri ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 新增客戶端。
	 *
	 * @param string   $name          客戶端名稱。
	 * @param string[] $redirect_uris 已驗過的 redirect_uri。
	 * @param string[] $grant_types   已驗過的 grant_types。
	 * @param string   $ip            註冊來源 IP。
	 * @return string|null client_id；寫入失敗時 null。
	 */
	public static function create( string $name, array $redirect_uris, array $grant_types, string $ip ): ?string {
		global $wpdb;
		$client_id = YSOAuthCrypto::client_id();
		$ok        = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			[
				'client_id'       => $client_id,
				'client_name'     => $name,
				'redirect_uris'   => (string) wp_json_encode( array_values( $redirect_uris ), JSON_UNESCAPED_SLASHES ),
				'grant_types'     => implode( ' ', $grant_types ),
				'registration_ip' => mb_substr( $ip, 0, 45 ),
				'created_at'      => self::now(),
			],
			[ '%s', '%s', '%s', '%s', '%s', '%s' ]
		);
		return false === $ok ? null : $client_id;
	}

	/** 客戶端總數。 */
	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 這個 IP 最近一小時註冊了幾個。
	 *
	 * @param string $ip IP。
	 */
	public static function count_recent_from_ip( string $ip ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE registration_ip = %s AND created_at >= %s', $ip, self::now( -HOUR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 記下最後使用時間（五分鐘內只寫一次）。
	 *
	 * @param array<string, mixed> $client 客戶端資料列。
	 */
	public static function touch( array $client ): void {
		global $wpdb;
		$last = ! empty( $client['last_used_at'] ) ? strtotime( (string) $client['last_used_at'] . ' UTC' ) : 0;
		if ( $last && ( time() - $last ) < self::TOUCH_INTERVAL ) {
			return;
		}
		$wpdb->update( self::table(), [ 'last_used_at' => self::now() ], [ 'id' => (int) $client['id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 刪掉一個客戶端（連同它的授權碼與權杖）。
	 *
	 * @param string $client_id client_id。
	 */
	public static function delete( string $client_id ): void {
		global $wpdb;
		$wpdb->delete( YSTableMaker::table( 'tokens' ), [ 'client_id' => $client_id ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( YSTableMaker::table( 'codes' ), [ 'client_id' => $client_id ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::table(), [ 'client_id' => $client_id ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 清理：沒走完授權的（註冊超過 $unused_ttl 秒、從沒換過 token），
	 * 以及 IDLE_TTL 沒用過、也沒有有效權杖的。回傳刪掉的數量。
	 *
	 * @param int $unused_ttl 沒走完授權的客戶端保留幾秒。
	 */
	public static function purge_stale( int $unused_ttl = self::UNUSED_TTL ): int {
		global $wpdb;
		$tokens = YSTableMaker::table( 'tokens' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定、條件都是 placeholder
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT c.client_id FROM ' . self::table() . " c
				 WHERE ( c.last_used_at IS NULL AND c.created_at < %s )
				    OR ( c.last_used_at IS NOT NULL AND c.last_used_at < %s
				         AND NOT EXISTS ( SELECT 1 FROM {$tokens} t WHERE t.client_id = c.client_id AND t.status = 'active' AND t.refresh_expires_at > %s ) )
				 LIMIT 500",
				self::now( -$unused_ttl ),
				self::now( -self::IDLE_TTL ),
				self::now()
			)
		);
		// phpcs:enable
		$n = 0;
		foreach ( (array) $ids as $client_id ) {
			self::delete( (string) $client_id );
			++$n;
		}
		return $n;
	}

	/**
	 * 多個 client_id 的名稱（後台列表用）。
	 *
	 * @param string[] $client_ids client_id。
	 * @return array<string, array<string, mixed>> client_id => 資料列。
	 */
	public static function find_many( array $client_ids ): array {
		$out = [];
		foreach ( array_unique( $client_ids ) as $client_id ) {
			$row = self::find( (string) $client_id );
			if ( $row ) {
				$out[ (string) $client_id ] = $row;
			}
		}
		return $out;
	}
}
