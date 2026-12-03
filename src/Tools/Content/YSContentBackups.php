<?php
/**
 * 結構化內容的寫前備份（YS MCP 自己的資料表 {prefix}ys_mcp_backups，0.3.0-beta.1）
 *
 * 為什麼不用修訂版本：內容在 post meta，WordPress 的修訂版本只存 post_content（meta 要外掛自己註冊才會跟著存），
 * 而且像 ys_product 這類類型根本沒開修訂版本。也不放 wp_options（開發準則：備份不准留在 options）。
 *
 * - 每次 content-update／content-restore 寫入前存一列：文章、模型、meta 名稱、寫入前的原始字串（meta_value 原樣）、
 *   原本有沒有這個 meta、誰（代理、帳號）、哪個工具。
 * - 每篇每個模型最多留 KEEP_PER_POST 份，另外刪掉超過 KEEP_DAYS 天的。清舊備份只在寫入成功之後做（prune，由呼叫端在成功後呼叫）；
 *   新增備份時不清，寫入失敗時原有的備份一份都不少。content-restore 清的時候不刪正在還原的那份。
 * - 寫入失敗已還原時，那一份備份跟現在的內容一樣，直接刪掉（discard）。
 *
 * @package YangSheep\MCP\Tools\Content
 */

namespace YangSheep\MCP\Tools\Content;

use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;

defined( 'ABSPATH' ) || exit;

final class YSContentBackups {

	/** 每篇每個模型最多留幾份。 */
	public const KEEP_PER_POST = 20;

	/** 最多留幾天。 */
	public const KEEP_DAYS = 90;

	/** 單份備份的大小上限（bytes；超過就不寫入，避免把資料表撐爆）。 */
	public const MAX_BYTES = 4194304;

	/**
	 * 表名。
	 */
	public static function table(): string {
		return YSTableMaker::table( 'backups' );
	}

	/**
	 * 存一份備份。
	 *
	 * @param int    $post_id  文章 ID。
	 * @param string $model    模型代稱。
	 * @param string $meta_key meta 名稱。
	 * @param bool   $exists   原本有沒有這個 meta。
	 * @param string $raw      寫入前的原始字串。
	 * @param string $ability  哪個工具。
	 * @return int|\WP_Error 備份 ID。
	 */
	public static function create( int $post_id, string $model, string $meta_key, bool $exists, string $raw, string $ability ) {
		global $wpdb;
		if ( strlen( $raw ) > self::MAX_BYTES ) {
			return new \WP_Error( 'ys_mcp_content_backup_too_large', '目前的內容超過 ' . (int) ( self::MAX_BYTES / 1048576 ) . ' MB，無法先存備份，所以不寫入。' );
		}
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			[
				'post_id'     => $post_id,
				'model'       => mb_substr( $model, 0, 64 ),
				'meta_key'    => mb_substr( $meta_key, 0, 191 ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- 自己的資料表
				'had_value'   => $exists ? 1 : 0,
				'raw_value'   => $raw,
				'value_hash'  => md5( $raw ),
				'agent_id'    => YSRequestContext::agent_id(),
				'user_id'     => get_current_user_id(),
				'ability'     => mb_substr( $ability, 0, 191 ),
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			],
			[ '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%s', '%s' ]
		);
		if ( ! $ok ) {
			return new \WP_Error( 'ys_mcp_content_backup_failed', '寫入前的備份存不進去（YS MCP 的資料表可能還沒升級，請到後台重新載入一次），所以不寫入。' );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * 取一份備份（要屬於這篇、這個模型）。
	 *
	 * @param int    $id      備份 ID。
	 * @param int    $post_id 文章 ID。
	 * @param string $model   模型代稱。
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id, int $post_id, string $model ): ?array {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND post_id = %d AND model = %s", $id, $post_id, $model ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		return is_array( $row ) ? $row : null;
	}

	/**
	 * 這篇這個模型最新的一份備份。
	 *
	 * @param int    $post_id 文章 ID。
	 * @param string $model   模型代稱。
	 * @return array<string, mixed>|null
	 */
	public static function latest( int $post_id, string $model ): ?array {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d AND model = %s ORDER BY id DESC LIMIT 1", $post_id, $model ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $row ) ? $row : null;
	}

	/**
	 * 這篇這個模型的備份清單（新到舊，不含內容）。
	 *
	 * @param int    $post_id 文章 ID。
	 * @param string $model   模型代稱。
	 * @param int    $limit   筆數。
	 * @return array<int, array<string, mixed>>
	 */
	public static function list_for( int $post_id, string $model, int $limit = 5 ): array {
		global $wpdb;
		$table = self::table();
		$wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, had_value, value_hash, LENGTH(raw_value) AS bytes, agent_id, user_id, ability, created_at, restored_at FROM {$table} WHERE post_id = %d AND model = %s ORDER BY id DESC LIMIT %d", $post_id, $model, max( 1, min( 50, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( false );
		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$user  = get_userdata( (int) $row['user_id'] );
			$out[] = [
				'backup_id'   => (int) $row['id'],
				'created_at'  => get_date_from_gmt( (string) $row['created_at'], 'Y-m-d H:i:s' ),
				'by'          => $user instanceof \WP_User ? (string) $user->display_name : '',
				'tool'        => (string) $row['ability'],
				'had_content' => 1 === (int) $row['had_value'],
				'bytes'       => (int) $row['bytes'],
				'restored_at' => null === $row['restored_at'] ? null : get_date_from_gmt( (string) $row['restored_at'], 'Y-m-d H:i:s' ),
			];
		}
		return $out;
	}

	/**
	 * 改寫一份備份的內容（外觀快照在發布或還原之後補記「寫完當下」每個鍵的雜湊，用同一列，不另開欄位）。
	 *
	 * @param int    $id  備份 ID。
	 * @param string $raw 新的內容。
	 * @return bool 有寫進去。
	 */
	public static function replace_raw( int $id, string $raw ): bool {
		global $wpdb;
		if ( $id <= 0 || strlen( $raw ) > self::MAX_BYTES ) {
			return false;
		}
		$ok = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			[
				'raw_value'  => $raw,
				'value_hash' => md5( $raw ),
			],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
		return false !== $ok;
	}

	/**
	 * 標記已用來還原過。
	 *
	 * @param int $id 備份 ID。
	 */
	public static function mark_restored( int $id ): void {
		global $wpdb;
		$wpdb->update( self::table(), [ 'restored_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $id ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 丟掉一份備份（寫入失敗已還原時，那份備份跟現在一樣，留著只是雜訊）。
	 *
	 * @param int $id 備份 ID。
	 */
	public static function discard( int $id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 清舊備份：這篇這個模型只留最新 KEEP_PER_POST 份；全表刪掉超過 KEEP_DAYS 天的。
	 * 只在寫入成功之後呼叫（寫入失敗時不清，原有的備份一份都不少）。$keep 是不能刪的那份（content-restore 正在還原的備份）。
	 *
	 * @param int    $post_id 文章 ID。
	 * @param string $model   模型代稱。
	 * @param int    $keep    不刪的備份 ID（0＝沒有）。
	 */
	public static function prune( int $post_id, string $model, int $keep = 0 ): void {
		global $wpdb;
		$table = self::table();
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE post_id = %d AND model = %s ORDER BY id DESC LIMIT 1000 OFFSET %d", $post_id, $model, self::KEEP_PER_POST ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids   = array_values( array_diff( array_map( 'intval', (array) $ids ), [ $keep ] ) );
		if ( [] !== $ids ) {
			$wpdb->query( "DELETE FROM {$table} WHERE id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- 都是整數
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s AND id <> %d", gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ), $keep ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
