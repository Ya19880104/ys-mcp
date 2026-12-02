<?php
/**
 * 授權資料表存取：代理 × 工具 × 模式
 *
 * 模式只有 auto（直接執行）與 approval（先進核准佇列）。寫入時一律經 YSAbilityPolicy::sanitize_mode()：
 * 「永遠要核准」的工具不管送來什麼都存成 approval。
 *
 * v0.2（資料表版本 4）：resource_type 分 ability（工具）與 rest_route（受控 REST 通道的路由授權）。
 * rest_route 列的 ability 欄存「方法類別 路由前綴」（GET／POST／DELETE＋空白＋/namespace/...），
 * 路由能不能授權（封鎖清單、樣板存在）由 YSRestRoutes 判斷，這裡只驗格式。
 *
 * 資料表版本 6：set_by 記這筆授權是誰設的——admin（管理員在 MCP 系統設定、快速建立、WP-CLI）或 self（本人在「連線 AI 助理」）。
 * 執行時的核准鎖（YSToolCaller::approval_locked）只放過 admin 設的自動模式。規則：
 * - 新增的列：寫呼叫端給的 set_by；
 * - 模式有變：寫呼叫端給的 set_by；
 * - 模式沒變：admin 儲存時（stamped 名單內）改成 admin，本人儲存時保留原值（本人沒改的，管理員的決定留著）。
 * 舊資料沒有這欄時一律是 self（只會更嚴）。
 *
 * @package YangSheep\MCP\Agents
 */

namespace YangSheep\MCP\Agents;

use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSGrantRepository {

	/** 工具授權。 */
	public const TYPE_ABILITY = 'ability';

	/** REST 路由授權。 */
	public const TYPE_ROUTE = 'rest_route';

	/** 管理員設的（MCP 系統設定、快速建立、WP-CLI）。 */
	public const SET_BY_ADMIN = 'admin';

	/** 本人設的（連線 AI 助理）。 */
	public const SET_BY_SELF = 'self';

	/** 路由授權鍵：方法類別＋空白＋/ 開頭、以 / 分段的路由前綴（樣板參數寫成 {name}）。 */
	public const ROUTE_KEY_PATTERN = '#^(GET|POST|DELETE) (/[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~{}-]+)*)$#';

	private static function table(): string {
		return YSTableMaker::table( 'grants' );
	}

	/**
	 * 代理的全部工具授權：ability 名稱 => mode（不含路由授權）。
	 *
	 * @param int $agent_id 代理 ID。
	 * @return array<string, string>
	 */
	public static function for_agent( int $agent_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ability, mode FROM ' . self::table() . ' WHERE agent_id = %d AND resource_type = %s ORDER BY ability', $agent_id, self::TYPE_ABILITY ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$out  = [];
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['ability'] ] = (string) $row['mode'];
		}
		return $out;
	}

	/**
	 * 多個代理的工具授權，一次查完（0.4.0-beta.5，主控台「全部連線」用）：代理 ID => （ability 名稱 => mode），
	 * 每個代理的內容與順序跟 for_agent() 一樣；沒有授權的代理是空陣列。
	 *
	 * @param int[] $agent_ids 代理 ID。
	 * @return array<int, array<string, string>>
	 */
	public static function for_agents( array $agent_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $agent_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$out = array_fill_keys( $ids, [] );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in   = implode( ',', $chunk ); // 已轉成正整數。
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT agent_id, ability, mode FROM ' . self::table() . " WHERE agent_id IN ({$in}) AND resource_type = %s ORDER BY agent_id, ability", self::TYPE_ABILITY ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $rows as $row ) {
				$out[ (int) $row['agent_id'] ][ (string) $row['ability'] ] = (string) $row['mode'];
			}
		}
		return $out;
	}

	/**
	 * 代理的工具授權數（不含路由授權）。
	 *
	 * @param int $agent_id 代理 ID。
	 */
	public static function count_for_agent( int $agent_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE agent_id = %d AND resource_type = %s', $agent_id, self::TYPE_ABILITY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 這筆工具授權是誰設的（admin／self）；沒有這筆或不認得的值一律 self。
	 *
	 * @param int    $agent_id 代理 ID。
	 * @param string $ability  ability 名稱。
	 */
	public static function set_by( int $agent_id, string $ability ): string {
		global $wpdb;
		$value = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT set_by FROM ' . self::table() . ' WHERE agent_id = %d AND ability = %s AND resource_type = %s', $agent_id, $ability, self::TYPE_ABILITY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return self::SET_BY_ADMIN === $value ? self::SET_BY_ADMIN : self::SET_BY_SELF;
	}

	/**
	 * 授權（或改模式）一個工具。
	 *
	 * @param int    $agent_id 代理 ID。
	 * @param string $ability  ability 名稱。
	 * @param string $mode     auto／approval。
	 * @param string $set_by   admin／self（其他值當 self）。
	 */
	public static function set( int $agent_id, string $ability, string $mode, string $set_by = self::SET_BY_SELF ): bool {
		if ( ! preg_match( '/^[a-z0-9-]+\/[a-z0-9-]+$/', $ability ) || strlen( $ability ) > 191 ) {
			return false;
		}
		$mode = YSAbilityPolicy::sanitize_mode( $ability, $mode );
		return self::upsert( $agent_id, self::TYPE_ABILITY, $ability, $mode, $set_by, true );
	}

	/**
	 * 寫一列（先查再寫；不用 ON DUPLICATE KEY … VALUES()：MySQL 8.0.20 起已標為棄用；MariaDB 與 MySQL 都能跑）。
	 *
	 * @param int    $agent_id 代理 ID。
	 * @param string $type     resource_type。
	 * @param string $key      ability 名稱或路由鍵。
	 * @param string $mode     auto／approval（已清理）。
	 * @param string $set_by   admin／self（其他值當 self）。
	 * @param bool   $stamp    模式沒變時，admin 是否蓋成 admin（不在畫面上、只是保留的列傳 false）。
	 */
	private static function upsert( int $agent_id, string $type, string $key, string $mode, string $set_by = self::SET_BY_SELF, bool $stamp = true ): bool {
		global $wpdb;
		$set_by = self::SET_BY_ADMIN === $set_by ? self::SET_BY_ADMIN : self::SET_BY_SELF;
		$now    = gmdate( 'Y-m-d H:i:s' );
		$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT id, mode, set_by FROM ' . self::table() . ' WHERE agent_id = %d AND ability = %s AND resource_type = %s', $agent_id, $key, $type ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( is_array( $row ) && (int) $row['id'] > 0 ) {
			$fields = [ 'mode' => $mode, 'updated_at' => $now ];
			if ( (string) $row['mode'] !== $mode || ( self::SET_BY_ADMIN === $set_by && $stamp ) ) {
				$fields['set_by'] = $set_by;
			}
			return false !== $wpdb->update( self::table(), $fields, [ 'id' => (int) $row['id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return false !== $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			[
				'agent_id'      => $agent_id,
				'resource_type' => $type,
				'ability'       => $key,
				'mode'          => $mode,
				'set_by'        => $set_by,
				'created_at'    => $now,
				'updated_at'    => $now,
			],
			[ '%d', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);
	}

	/**
	 * 取消一個工具的授權。
	 *
	 * @param int    $agent_id 代理 ID。
	 * @param string $ability  ability 名稱。
	 */
	public static function remove( int $agent_id, string $ability ): void {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'agent_id' => $agent_id, 'ability' => $ability, 'resource_type' => self::TYPE_ABILITY ], [ '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 整批換成這份工具授權（後台「儲存授權」用；路由授權不受影響）。
	 *
	 * @param int                   $agent_id 代理 ID。
	 * @param array<string, string> $grants   ability => mode。
	 * @param string                $set_by   admin／self。
	 * @param string[]|null         $stamped  這次畫面上真的有、由操作者決定的 ability（null＝全部）；只是保留下來的列不蓋 set_by。
	 */
	public static function replace( int $agent_id, array $grants, string $set_by = self::SET_BY_SELF, ?array $stamped = null ): void {
		$current = self::for_agent( $agent_id );
		foreach ( array_keys( $current ) as $ability ) {
			if ( ! array_key_exists( $ability, $grants ) ) {
				self::remove( $agent_id, $ability );
			}
		}
		$stamp_set = null === $stamped ? null : array_fill_keys( array_map( 'strval', $stamped ), true );
		foreach ( $grants as $ability => $mode ) {
			$ability = (string) $ability;
			if ( ! preg_match( '/^[a-z0-9-]+\/[a-z0-9-]+$/', $ability ) || strlen( $ability ) > 191 ) {
				continue;
			}
			$stamp = null === $stamp_set || isset( $stamp_set[ $ability ] );
			self::upsert( $agent_id, self::TYPE_ABILITY, $ability, YSAbilityPolicy::sanitize_mode( $ability, (string) $mode ), $stamp ? $set_by : self::SET_BY_SELF, $stamp );
		}
	}

	/**
	 * 代理的 REST 路由授權：路由鍵（GET /wp/v2/posts）=> mode。
	 *
	 * @param int $agent_id 代理 ID。
	 * @return array<string, string>
	 */
	public static function routes_for_agent( int $agent_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ability, mode FROM ' . self::table() . ' WHERE agent_id = %d AND resource_type = %s ORDER BY ability', $agent_id, self::TYPE_ROUTE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$out  = [];
		foreach ( (array) $rows as $row ) {
			$key = (string) $row['ability'];
			if ( self::is_route_key( $key ) ) {
				$out[ $key ] = YSAbilityPolicy::MODE_AUTO === (string) $row['mode'] ? YSAbilityPolicy::MODE_AUTO : YSAbilityPolicy::MODE_APPROVAL;
			}
		}
		return $out;
	}

	/**
	 * 代理的路由授權數。
	 *
	 * @param int $agent_id 代理 ID。
	 */
	public static function count_routes_for_agent( int $agent_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE agent_id = %d AND resource_type = %s', $agent_id, self::TYPE_ROUTE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * 路由鍵格式是否正確（不判斷封鎖與樣板存在，那是 YSRestRoutes 的事）。
	 *
	 * @param string $key 路由鍵。
	 */
	public static function is_route_key( string $key ): bool {
		return strlen( $key ) <= 191 && 1 === preg_match( self::ROUTE_KEY_PATTERN, $key );
	}

	/**
	 * 授權（或改模式）一條路由。呼叫端要先用 YSRestRoutes::grantable() 確認可以授權。
	 *
	 * @param int    $agent_id 代理 ID。
	 * @param string $key      路由鍵。
	 * @param string $mode     auto／approval（其他值存成 approval）。
	 */
	public static function set_route( int $agent_id, string $key, string $mode ): bool {
		if ( ! self::is_route_key( $key ) ) {
			return false;
		}
		$mode = YSAbilityPolicy::MODE_AUTO === $mode ? YSAbilityPolicy::MODE_AUTO : YSAbilityPolicy::MODE_APPROVAL;
		// 路由授權只有管理員設得到（MCP 系統設定、WP-CLI；「連線 AI 助理」沒有路由授權）。
		return self::upsert( $agent_id, self::TYPE_ROUTE, $key, $mode, self::SET_BY_ADMIN, true );
	}

	/**
	 * 取消一條路由授權。
	 *
	 * @param int    $agent_id 代理 ID。
	 * @param string $key      路由鍵。
	 */
	public static function remove_route( int $agent_id, string $key ): void {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'agent_id' => $agent_id, 'ability' => $key, 'resource_type' => self::TYPE_ROUTE ], [ '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 整批換成這份路由授權（後台「儲存路由授權」用；呼叫端已逐條驗過可以授權）。
	 *
	 * @param int                   $agent_id 代理 ID。
	 * @param array<string, string> $routes   路由鍵 => mode。
	 */
	public static function replace_routes( int $agent_id, array $routes ): void {
		foreach ( array_keys( self::routes_for_agent( $agent_id ) ) as $key ) {
			if ( ! array_key_exists( $key, $routes ) ) {
				self::remove_route( $agent_id, $key );
			}
		}
		foreach ( $routes as $key => $mode ) {
			self::set_route( $agent_id, (string) $key, (string) $mode );
		}
	}

	/**
	 * 刪掉代理的全部授權（工具與路由）。
	 *
	 * @param int $agent_id 代理 ID。
	 */
	public static function delete_for_agent( int $agent_id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'agent_id' => $agent_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
