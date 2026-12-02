<?php
/**
 * 授權碼資料表存取（{prefix}ys_mcp_codes）
 *
 * - 只存 sha256；有效 5 分鐘；一次性。
 * - 兌換時用條件式 UPDATE（issued → used）搶：同一個碼不管成功或失敗都只能兌換一次。
 * - 已用過的碼又被拿來兌換＝重用：標成 reused，呼叫端撤銷這次授權發出的整條權杖鏈（RFC 6749 §4.1.2、OAuth 2.1）。
 * - 用過的碼保留到過期後一小時（偵測重用要看得到），之後由清理刪掉。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

use YangSheep\MCP\Database\YSTableMaker;

defined( 'ABSPATH' ) || exit;

final class YSCodeRepository {

	/** 授權碼有效秒數。 */
	public const TTL = 300;

	public const STATUS_ISSUED = 'issued';
	public const STATUS_USED   = 'used';
	public const STATUS_REUSED = 'reused';

	private static function table(): string {
		return YSTableMaker::table( 'codes' );
	}

	private static function now( int $offset = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	/**
	 * 發一個授權碼。回傳明文（只在轉回客戶端的網址裡出現一次）；寫入失敗時 null。
	 *
	 * @param array<string, mixed> $data client_id、agent_id、user_id、redirect_uri、code_challenge、scope、resource。
	 */
	public static function issue( array $data ): ?string {
		global $wpdb;
		$code = YSOAuthCrypto::generate( YSOAuthCrypto::CODE_PREFIX );
		$ok   = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			[
				'code_hash'      => YSOAuthCrypto::hash( $code ),
				'client_id'      => (string) $data['client_id'],
				'agent_id'       => (int) $data['agent_id'],
				'user_id'        => (int) $data['user_id'],
				'family_id'      => YSOAuthCrypto::family_id(),
				'redirect_uri'   => (string) $data['redirect_uri'],
				'code_challenge' => (string) $data['code_challenge'],
				'scope'          => (string) $data['scope'],
				'resource'       => (string) $data['resource'],
				'status'         => self::STATUS_ISSUED,
				'created_at'     => self::now(),
				'expires_at'     => self::now( self::TTL ),
			],
			[ '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);
		return false === $ok ? null : $code;
	}

	/**
	 * 兌換：搶下這個碼（issued → used）。
	 *
	 * @param string $code 授權碼明文。
	 * @return array{0: string, 1: array<string, mixed>|null} [結果, 資料列]；結果：claimed（搶到）、reused（已用過）、unknown（不存在）。
	 */
	public static function claim( string $code ): array {
		global $wpdb;
		if ( ! YSOAuthCrypto::looks_like( $code, YSOAuthCrypto::CODE_PREFIX ) ) {
			return [ 'unknown', null ];
		}
		$hash    = YSOAuthCrypto::hash( $code );
		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s, used_at = %s WHERE code_hash = %s AND status = %s', self::STATUS_USED, self::now(), $hash, self::STATUS_ISSUED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$row     = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE code_hash = %s LIMIT 1', $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( ! is_array( $row ) || ! hash_equals( (string) $row['code_hash'], $hash ) ) {
			return [ 'unknown', null ];
		}
		if ( 1 === (int) $changed ) {
			return [ 'claimed', $row ];
		}
		// 已經被用過（或正在被另一個請求兌換）：標成 reused，讓兌換中的那一方發完後也能察覺。
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s WHERE id = %d', self::STATUS_REUSED, (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return [ 'reused', $row ];
	}

	/**
	 * 這個碼是否已被標成重用（兌換方發完權杖後再確認一次，避免和重用偵測同時發生時留下活的權杖）。
	 *
	 * @param int $id 授權碼列 ID。
	 */
	public static function is_reused( int $id ): bool {
		global $wpdb;
		return self::STATUS_REUSED === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 清理：過期超過一小時的碼。
	 *
	 * @param int $limit 一次最多刪幾筆。
	 */
	public static function purge_expired( int $limit = 5000 ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE expires_at < %s LIMIT %d', self::now( -HOUR_IN_SECONDS ), $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 刪掉某代理的碼（代理刪除、撤銷時）。
	 *
	 * @param int $agent_id 代理 ID。
	 */
	public static function delete_for_agent( int $agent_id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'agent_id' => $agent_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 刪掉某使用者的碼（使用者被刪時）。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function delete_for_user( int $user_id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'user_id' => $user_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
