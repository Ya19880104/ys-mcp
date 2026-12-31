<?php
/**
 * 1.4.0：Blocksy 發布的既有授權改成自動（資料表升到 10 時跑一次）
 *
 * 1.4.0 起 ys-mcp/blocksy-changeset-publish 不再是「永遠要核准」，風險改成寫入、新授權預設自動。
 * 舊版這支工具一律被存成「要核准」（不是誰選的，舊版存不進自動），升級後若照舊，已經在用的連線還是每次發布都開核准單，
 * 所以從資料表版本 10 以前升上來時，把所有連線這支工具的授權由「要核准」改成「自動」：
 *
 * 1. 只在從 < 10 升上來時跑（設定表的 _db_version 是 1～9 的整數）；新裝（讀不到版本）與已是 10 以上的不跑。
 * 2. 只改這一支（resource_type＝ability、mode＝approval）；已是自動的不動，set_by 不動。
 *    greenshift-class-upsert 不動：它維持破壞性、預設要核准。
 * 3. 冪等：先改授權、讀回確認沒有剩下「要核准」的列，最後才在設定表記「已跑過」（讀回確認）。
 *    改授權或讀回失敗回 false（呼叫端不寫資料表版本，下次載入再試）；改成自動本身冪等，中途中斷時記號不在，下次照樣重跑。
 *    授權改好之後記號寫不進去：記錯誤、照樣回 true，呼叫端寫資料表版本 10，之後從 10 升不再跑——不回 false，
 *    否則每次載入都重跑、把這之間管理員改回「要核准」的授權又改掉。記號是版本號也寫不進去時的備援：記號在就不再跑，
 *    所以版本號寫入失敗重跑時不會重複寫稽核，也不會把之後有人改回「要核准」的授權再改掉。
 * 4. 稽核寫一筆系統紀錄（ability 空白、error_code＝EVENT），說明這次改了幾個連線；只在這次真的改了授權、
 *    或第一次完成（記號這次寫成）時寫，數字照實。
 *
 * 只用資料表（在 plugins_loaded 跑，那時工具還沒註冊，不能用 YSGrantRepository::set() 的 sanitize_mode）。
 *
 * @package YangSheep\MCP\Policy
 */

namespace YangSheep\MCP\Policy;

use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Database\YSDbLock;
use YangSheep\MCP\Database\YSTableMaker;

defined( 'ABSPATH' ) || exit;

final class YSBlocksyPublishMigration {

	/** 改的工具。 */
	public const ABILITY = 'ys-mcp/blocksy-changeset-publish';

	/** 從這個資料表版本以前升上來才跑（10＝1.4.0）。 */
	public const SINCE = 10;

	/** 設定表裡「已跑過」的記號（底線開頭，不在 YSSettings::DEFAULTS 裡：設定頁與 YSSettings::set() 都碰不到）。 */
	public const DONE_KEY = '_blocksy_publish_auto_done';

	/** 稽核的事件代碼。 */
	public const EVENT = 'system_publish_default_auto';

	/** 稽核訊息開頭。 */
	public const MESSAGE = '1.4.0：Blocksy 發布改為預設自動（依使用者要求）';

	/**
	 * 跑遷移（YSTableMaker::create_tables() 在寫入新版本號之前呼叫）。不用跑、已跑過、授權改好了（記號寫不進去也算）回 true；
	 * 改授權或讀回失敗回 false。
	 *
	 * @param string $from_version 升級前的資料表版本（YSTableMaker::stored_version()；讀不到是空字串）。
	 */
	public static function migrate( string $from_version ): bool {
		if ( self::done() ) {
			return true;
		}
		if ( ! self::applies( $from_version ) ) {
			// 新裝或已是 1.4.0 以上：也記已跑過。不然降回 1.3.0（資料表版本寫回 9）再升回來時會被當成第一次升級，
			// 把管理員在 1.4.0 期間明確改成「要核准」的授權又改回自動。記號寫不進去只記錯誤，不擋啟用。
			if ( ! self::mark_done() ) {
				error_log( 'YS MCP：Blocksy 發布遷移的「已跑過」記號寫不進設定表（新裝或已是新版）；之後降版再升版時可能重跑。' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return true;
		}
		// 讀寫分離時讀主庫：讀回確認不能讀到副本還沒跟上的舊資料。
		YSDbLock::route_to_primary();
		// 先改授權、讀回確認，最後才記已跑過：中途中斷（程序被殺、資料庫斷線）時記號不在，下次載入照樣重跑。
		$changed = self::convert();
		if ( false === $changed || self::remaining() !== 0 ) {
			error_log( 'YS MCP：Blocksy 發布的授權沒有全部改成自動（資料庫寫入或讀回失敗），下次載入再試。' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}
		// 授權已經改好：記號寫不進去也回 true（呼叫端照樣寫資料表版本，之後不再跑），不讓下次載入重跑改掉管理員改回的「要核准」。
		$marked = self::mark_done();
		if ( ! $marked ) {
			error_log( 'YS MCP：Blocksy 發布的授權已改成自動，但「已跑過」的記號寫不進設定表；照樣更新資料表版本，之後不再改這些授權。' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		// 稽核只在這次真的改了授權、或第一次完成（記號這次寫成）時寫，數字照實。
		if ( 0 === $changed && ! $marked ) {
			return true;
		}
		YSAuditRepository::record(
			[
				'agent_id'   => 0,
				'user_id'    => 0,
				'ability'    => '',
				'result'     => YSAuditRepository::RESULT_SUCCESS,
				'error_code' => self::EVENT,
				'message'    => $changed > 0
					? sprintf( /* translators: 1: 幾個連線 2: 工具 */ __( '1.4.0：Blocksy 發布改為預設自動（依使用者要求）：%1$s 個連線的 %2$s 授權由「要核准」改成「自動」（要核准的話可以在授權表改回）。', 'ys-mcp' ), $changed, self::ABILITY )
					: sprintf( /* translators: %s: 工具 */ __( '1.4.0：Blocksy 發布改為預設自動（依使用者要求）：這個站沒有連線把 %s 設成要核准，沒有改任何授權。', 'ys-mcp' ), self::ABILITY ),
			]
		);
		return true;
	}

	/**
	 * 這次升級要不要跑：升級前的版本是 1～(SINCE-1) 的整數。
	 *
	 * @param string $from_version 升級前的資料表版本。
	 */
	public static function applies( string $from_version ): bool {
		return 1 === preg_match( '/^[0-9]{1,4}$/', $from_version ) && (int) $from_version >= 1 && (int) $from_version < self::SINCE;
	}

	/**
	 * 把「要核准」改成「自動」；回改了幾列，失敗回 false。
	 *
	 * @param int[]|null $agent_ids 只改這些代理（null＝全部；測具用來只動自己建的代理）。
	 * @return int|false
	 */
	public static function convert( ?array $agent_ids = null ) {
		global $wpdb;
		$table = YSTableMaker::table( 'grants' );
		$sql   = $wpdb->prepare( "UPDATE {$table} SET mode = %s, updated_at = %s WHERE resource_type = %s AND ability = %s AND mode = %s", 'auto', gmdate( 'Y-m-d H:i:s' ), 'ability', self::ABILITY, 'approval' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定（前綴＋常數）
		if ( null !== $agent_ids ) {
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $agent_ids ), static fn( int $id ): bool => $id > 0 ) ) );
			if ( [] === $ids ) {
				return 0;
			}
			$sql .= ' AND agent_id IN (' . implode( ',', $ids ) . ')'; // 已轉成正整數。
		}
		$wpdb->suppress_errors( true );
		$rows = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 上面已 prepare，代理 ID 已轉整數
		$wpdb->suppress_errors( false );
		return false === $rows ? false : (int) $rows;
	}

	/**
	 * 還有幾列是「要核准」（讀回確認用；查詢失敗回 -1）。
	 */
	public static function remaining(): int {
		global $wpdb;
		$table = YSTableMaker::table( 'grants' );
		$prev  = $wpdb->suppress_errors( true );
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE resource_type = %s AND ability = %s AND mode = %s", 'ability', self::ABILITY, 'approval' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定（前綴＋常數）
		$wpdb->suppress_errors( $prev );
		return null === $count ? -1 : (int) $count;
	}

	/** 已經跑過了嗎。 */
	public static function done(): bool {
		global $wpdb;
		$table = YSTableMaker::table( 'settings' );
		$prev  = $wpdb->suppress_errors( true );
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT setting_value FROM {$table} WHERE setting_key = %s", self::DONE_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定（前綴＋常數）
		$wpdb->suppress_errors( $prev );
		return null !== $value && '' !== (string) $value;
	}

	/** 記下已跑過（讀回確認）。 */
	private static function mark_done(): bool {
		global $wpdb;
		$prev = $wpdb->suppress_errors( true );
		$ok   = false !== $wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			YSTableMaker::table( 'settings' ),
			[
				'setting_key'   => self::DONE_KEY,
				'setting_value' => (string) wp_json_encode( gmdate( 'Y-m-d H:i:s' ) ),
				'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
			],
			[ '%s', '%s', '%s' ]
		);
		$wpdb->suppress_errors( $prev );
		return $ok && self::done();
	}
}
