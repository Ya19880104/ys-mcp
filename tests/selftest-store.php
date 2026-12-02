<?php
/**
 * YS MCP 自我測試：0.3.0-beta.1 資料存放（本外掛自己的資料不放 wp_options）
 *
 * 用法（DEV）：wp eval-file <外掛或原始碼目錄>/tests/selftest-store.php
 * 涵蓋：
 * 1 快取表 {prefix}ys_mcp_cache 的結構（主鍵、到期索引、InnoDB）與資料表版本 8。
 * 2 版本號存設定表的 _db_version 列，wp_options 沒有 ys_mcp_db_version；設定頁與 YSSettings::set() 碰不到這一列。
 * 3 YSCacheStore：CRUD、JSON（不是 PHP 序列化）、物件變陣列、鍵格式、null／負 TTL／超過上限不存、TTL 過期當沒有並順手刪、
 *   delete_prefix（_ 照字面）、purge_expired、每日清理有呼叫；有外部物件快取時另測快取層與失效。
 * 4 呼叫端：模組靜態掃描、後台頁快照、SKILLS 索引、元件掃描都進快取表（JSON 來回後完全相同），wp_options 沒有多出 ys_mcp 的列。
 * 5 AI 翻譯鎖：GET_LOCK（鎖名含站台雜湊、64 字內）、另一條連線拿著鎖時拿不到、同一請求重入也拿不到、放掉後可拿；不寫 wp_options。
 * 6 升級搬遷：放舊版的 transient、到期列、AI 鎖、ys_mcp_db_version、ys_mcp_module_admin_pages，跑 maybe_upgrade，
 *   確認全部刪掉、版本寫進設定表、名稱相近的對照列沒被刪。
 * 7 解除安裝：清理器的表清單與 YSTableMaker 一致、uninstall.php 呼叫 drop_tables()、drop_tables 真的刪表。
 * 9 sec030：快取寫入失敗時舊值刪掉；寫入語句上限看 max_allowed_packet；版本相同但只有快取表被刪時，每日抽查會重建
 *   （平常請求不多查）；讀寫分離 drop-in 的鎖先送主庫（假的 wpdb）。
 * 12 last030：lower_case_table_names=1＋前綴有大寫時不誤判少表（假的 wpdb，H）；AI 翻譯拿到鎖之後下一句就是 try（I）。
 *   這段會暫時刪掉快取表 {prefix}ys_mcp_cache（本外掛自己的、可重建的表）再由抽查重建，設定表多一列 _tables_checked_at。
 * 13 tail030：改密碼收回存取權（YSPasswordWatcher）、刪帳號停用代理（YSUserCleanup）、解除安裝刪表（YSUninstallCleaner）的
 *   「表在不在」也不分大小寫（假的 wpdb，只記查詢、不寫資料庫）。
 * 寫入範圍：快取表裡 ysmcp03_st_ 開頭的鍵、wp_options 裡 ysmcp03 開頭（或含 ysmcp03）的測試列、暫時的 {prefix}ys_mcp_ysmcp03st 表，結束前刪掉；
 * 升級測試會暫時拿掉設定表的版本列並放舊版的 ys_mcp_db_version（站上原本沒有才放），升級把版本寫回；
 * 模組後台頁快照測完寫回原值。自建模組、SKILLS、元件的掃描快取照常寫進快取表（本外掛自己的快取，解除安裝時連表刪）。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Database\YSLegacyStorageMigration;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Database\YSUninstallCleaner;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Multilingual\YSMultilingualAi;
use YangSheep\MCP\Tools\Skills\YSSkillRepository;
use YangSheep\MCP\Tools\YSComponents\YSComponentRegistry;

global $wpdb;

$st_fail  = 0;
$st_pass  = 0;
$st_skip  = 0;
$st_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$st_fail, &$st_pass ): void {
	if ( $ok ) {
		++$st_pass;
		echo "PASS  {$label}\n";
	} else {
		++$st_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? "  ({$extra})" : '' ) . "\n";
	}
};
$st_skipped = static function ( string $label, string $why ) use ( &$st_skip ): void {
	++$st_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
// 回 true＝通過；回字串＝失敗原因。
$st_try = static function ( string $label, callable $fn ) use ( $st_check ): void {
	try {
		$r = $fn();
		$st_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$st_check( $label, false, get_class( $e ) . '：' . $e->getMessage() );
	}
};
$st_src = static function ( string $rel ): string {
	$path = YS_MCP_PLUGIN_DIR . $rel;
	return is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
};
$st_options_like = static function ( string $like ): array {
	global $wpdb;
	return (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
};
$st_row = static function ( string $key ): ?array {
	global $wpdb;
	if ( ! class_exists( YSCacheStore::class ) ) {
		return null;
	}
	$table = YSCacheStore::table();
	$wpdb->suppress_errors( true );
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT cache_key, cache_value, expires_at, created_at FROM {$table} WHERE cache_key = %s", $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->suppress_errors( false );
	return is_array( $row ) ? $row : null;
};
$st_expire = static function ( string $key ): void {
	global $wpdb;
	$wpdb->update( YSCacheStore::table(), [ 'expires_at' => '2000-01-01 00:00:00' ], [ 'cache_key' => $key ], [ '%s' ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
};

$st_has_store = class_exists( YSCacheStore::class );
$st_has_mig   = class_exists( YSLegacyStorageMigration::class );
$st_check( '[0] YSCacheStore 類別存在', $st_has_store );
$st_check( '[0] YSLegacyStorageMigration 類別存在', $st_has_mig );
$st_check( '[0] YSTableMaker::stored_version()／store_version() 存在', method_exists( YSTableMaker::class, 'stored_version' ) && method_exists( YSTableMaker::class, 'store_version' ) );

// ═══════════════ 1. 資料表 ═══════════════
$st_cache_table = YSTableMaker::table( 'cache' );
$st_try(
	'[1] 資料表版本 8 以上、TABLES 含 cache、快取表存在、欄位齊（cache_key、cache_value、expires_at、created_at）',
	static function () use ( $st_cache_table ) {
		global $wpdb;
		if ( (int) YSTableMaker::DB_VERSION < 8 || ! in_array( 'cache', YSTableMaker::TABLES, true ) ) {
			return 'DB_VERSION=' . YSTableMaker::DB_VERSION;
		}
		if ( $st_cache_table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $st_cache_table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return '快取表不存在';
		}
		$cols = array_map( 'strtolower', (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$st_cache_table}`" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$miss = array_diff( [ 'cache_key', 'cache_value', 'expires_at', 'created_at' ], $cols );
		return [] === $miss && [] === YSTableMaker::missing_columns() ? true : '缺 ' . implode( ',', $miss ) . ' ' . implode( ',', YSTableMaker::missing_columns() );
	}
);
$st_try(
	'[1] 主鍵是 cache_key、expires_at 有索引、引擎 InnoDB、cache_value 是 longtext',
	static function () use ( $st_cache_table ) {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$idx    = (array) $wpdb->get_results( "SHOW INDEX FROM `{$st_cache_table}`", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$engine = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $st_cache_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$type   = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $st_cache_table, 'cache_value' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( false );
		$pk  = false;
		$exp = false;
		foreach ( $idx as $i ) {
			$pk  = $pk || ( 'PRIMARY' === $i['Key_name'] && 'cache_key' === $i['Column_name'] );
			$exp = $exp || ( 'PRIMARY' !== $i['Key_name'] && 'expires_at' === $i['Column_name'] );
		}
		return $pk && $exp && 'innodb' === strtolower( $engine ) && 'longtext' === strtolower( $type ) ? true : "pk={$pk} exp={$exp} engine={$engine} type={$type}";
	}
);

// ═══════════════ 2. 版本號 ═══════════════
$st_try(
	'[2] 版本號在設定表（_db_version 列＝DB_VERSION），wp_options 沒有 ys_mcp_db_version',
	static function () {
		global $wpdb;
		if ( ! method_exists( YSTableMaker::class, 'stored_version' ) ) {
			return '沒有 stored_version()';
		}
		$opt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", 'ys_mcp_db_version' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT setting_value FROM ' . YSTableMaker::table( 'settings' ) . ' WHERE setting_key = %s', '_db_version' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return YSTableMaker::DB_VERSION === YSTableMaker::stored_version() && 0 === $opt && YSTableMaker::DB_VERSION === json_decode( $row, true ) ? true : "stored=" . YSTableMaker::stored_version() . " option_rows={$opt} row={$row}";
	}
);
$st_try(
	'[2] 設定頁碰不到版本列：YSSettings::all() 沒有 _db_version、YSSettings::set( _db_version ) 回 false、版本不變',
	static function () {
		if ( ! method_exists( YSTableMaker::class, 'stored_version' ) ) {
			return '沒有 stored_version()';
		}
		YSSettings::flush_cache();
		$all = YSSettings::all();
		$set = YSSettings::set( '_db_version', '1' );
		return ! array_key_exists( '_db_version', $all ) && false === $set && YSTableMaker::DB_VERSION === YSTableMaker::stored_version();
	}
);

// ═══════════════ 3. YSCacheStore ═══════════════
if ( ! $st_has_store ) {
	$st_check( '[3] YSCacheStore 測項', false, '類別不存在' );
} else {
	$st_try(
		'[3] set／get：陣列（巢狀、中文與斜線、表情符號、1.0、false、null 元素）來回完全相同；存的是 JSON（不是 PHP 序列化）、整串純 ASCII',
		static function () use ( $st_row ) {
			$v = [
				'x' => 1,
				'y' => [ 1, 2, 3 ],
				'z' => '中文/斜線 "引號" 😀',
				'f' => 1.0,
				'b' => false,
				'n' => null,
				7   => 'int key',
				'm' => [ 'k' => [ 'deep' => true ] ],
			];
			if ( ! YSCacheStore::set( 'ysmcp03_st_a', $v ) ) {
				return 'set 回 false';
			}
			$got = YSCacheStore::get( 'ysmcp03_st_a' );
			$row = $st_row( 'ysmcp03_st_a' );
			if ( $got !== $v ) {
				return '讀回不同：' . wp_json_encode( $got );
			}
			if ( null === $row || 0 === strpos( $row['cache_value'], 'a:' ) || json_decode( $row['cache_value'], true ) !== $v || 1 === preg_match( '/[^\x20-\x7E]/', $row['cache_value'] ) || false === strpos( $row['cache_value'], '/' ) ) {
				return '資料表內容不對：' . ( $row['cache_value'] ?? 'null' );
			}
			return null === $row['expires_at'] && '' !== (string) $row['created_at'] ? true : 'expires_at／created_at 不對';
		}
	);
	$st_try(
		'[3] 覆蓋同鍵：讀到新值、資料表只有一列；字串與整數也能存',
		static function () {
			global $wpdb;
			YSCacheStore::set( 'ysmcp03_st_a', [ 'new' => 1 ] );
			$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSCacheStore::table() . ' WHERE cache_key = %s', 'ysmcp03_st_a' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			YSCacheStore::set( 'ysmcp03_st_s', 'hello' );
			YSCacheStore::set( 'ysmcp03_st_i', 42 );
			return [ 'new' => 1 ] === YSCacheStore::get( 'ysmcp03_st_a' ) && 1 === $n && 'hello' === YSCacheStore::get( 'ysmcp03_st_s' ) && 42 === YSCacheStore::get( 'ysmcp03_st_i' );
		}
	);
	$st_try(
		'[3] 物件照 JSON 變成陣列',
		static fn() => YSCacheStore::set( 'ysmcp03_st_obj', (object) [ 'a' => 1, 'b' => (object) [ 'c' => 2 ] ] ) && [ 'a' => 1, 'b' => [ 'c' => 2 ] ] === YSCacheStore::get( 'ysmcp03_st_obj' )
	);
	$st_try(
		'[3] 不收：null 值、負 TTL、大寫、空白、空字串、超過 191 字的鍵；讀不合格式的鍵與不存在的鍵都是 null',
		static function () {
			$bad = [
				YSCacheStore::set( 'ysmcp03_st_null', null ),
				YSCacheStore::set( 'ysmcp03_st_neg', 'x', -1 ),
				YSCacheStore::set( 'YSMCP03_st_upper', 'x' ),
				YSCacheStore::set( 'ysmcp03 st', 'x' ),
				YSCacheStore::set( '', 'x' ),
				YSCacheStore::set( 'ysmcp03_st_' . str_repeat( 'a', 181 ), 'x' ),
			];
			return [ false, false, false, false, false, false ] === $bad && null === YSCacheStore::get( 'YSMCP03_st_upper' ) && null === YSCacheStore::get( 'ysmcp03_st_nothing_here' ) && null === YSCacheStore::get( 'ysmcp03_st_null' );
		}
	);
	$st_try(
		'[3] 超過上限（MAX_BYTES）不存，同鍵的舊值一併刪掉',
		static function () use ( $st_row ) {
			YSCacheStore::set( 'ysmcp03_st_big', 'old' );
			$ok = YSCacheStore::set( 'ysmcp03_st_big', str_repeat( 'x', YSCacheStore::MAX_BYTES ) );
			return false === $ok && null === YSCacheStore::get( 'ysmcp03_st_big' ) && null === $st_row( 'ysmcp03_st_big' );
		}
	);
	$st_try(
		'[3] delete：刪掉後讀不到、資料表沒有這一列',
		static fn() => YSCacheStore::delete( 'ysmcp03_st_s' ) && null === YSCacheStore::get( 'ysmcp03_st_s' ) && null === $st_row( 'ysmcp03_st_s' )
	);

	// ── TTL ──
	$st_try(
		'[3] TTL：expires_at 是 UTC 的 現在＋TTL；過期的讀到當沒有、順手把那一列刪掉',
		static function () use ( $st_row, $st_expire ) {
			YSCacheStore::set( 'ysmcp03_st_ttl', 'v', 3600 );
			$row = $st_row( 'ysmcp03_st_ttl' );
			$exp = null === $row ? 0 : (int) strtotime( $row['expires_at'] . ' UTC' );
			if ( abs( $exp - ( time() + 3600 ) ) > 10 || 'v' !== YSCacheStore::get( 'ysmcp03_st_ttl' ) ) {
				return 'expires_at=' . ( $row['expires_at'] ?? 'null' );
			}
			$st_expire( 'ysmcp03_st_ttl' );
			YSCacheStore::invalidate_object_cache(); // 有外部物件快取時，直接改資料表後要讓快取層失效才讀得到表裡的到期時間。
			return null === YSCacheStore::get( 'ysmcp03_st_ttl' ) && null === $st_row( 'ysmcp03_st_ttl' ) ? true : '過期的沒有當沒有或沒刪';
		}
	);

	// ── delete_prefix ──
	$st_try(
		'[3] delete_prefix：只刪這個前綴（_ 照字面，ysmcp03_stxp_c 不受影響）、空前綴與不合格式回 0',
		static function () use ( $st_row ) {
			foreach ( [ 'ysmcp03_st_p_a', 'ysmcp03_st_p_b', 'ysmcp03_st_q', 'ysmcp03_stxp_c' ] as $k ) {
				YSCacheStore::set( $k, $k );
			}
			$n = YSCacheStore::delete_prefix( 'ysmcp03_st_p_' );
			$r = null === $st_row( 'ysmcp03_st_p_a' ) && null === $st_row( 'ysmcp03_st_p_b' ) && null !== $st_row( 'ysmcp03_st_q' ) && null !== $st_row( 'ysmcp03_stxp_c' );
			return 2 === $n && $r && 0 === YSCacheStore::delete_prefix( '' ) && 0 === YSCacheStore::delete_prefix( 'Bad Prefix' ) ? true : "n={$n}";
		}
	);

	// ── purge_expired ──
	$st_try(
		'[3] purge_expired：只刪過期的；有 TTL 但沒過期的、不過期的都留著',
		static function () use ( $st_row, $st_expire ) {
			YSCacheStore::set( 'ysmcp03_st_e1', 1, 3600 );
			YSCacheStore::set( 'ysmcp03_st_e2', 2, 3600 );
			YSCacheStore::set( 'ysmcp03_st_f', 3, 3600 );
			YSCacheStore::set( 'ysmcp03_st_g', 4 );
			$st_expire( 'ysmcp03_st_e1' );
			$st_expire( 'ysmcp03_st_e2' );
			$n = YSCacheStore::purge_expired();
			return $n >= 2 && null === $st_row( 'ysmcp03_st_e1' ) && null === $st_row( 'ysmcp03_st_e2' ) && null !== $st_row( 'ysmcp03_st_f' ) && null !== $st_row( 'ysmcp03_st_g' ) ? true : "n={$n}";
		}
	);
	$st_try(
		'[3] 每日清理（YSAuditCleanup::run）有呼叫 YSCacheStore::purge_expired',
		static fn() => false !== strpos( $st_src( 'src/Audit/YSAuditCleanup.php' ), 'YSCacheStore::purge_expired()' )
	);

	// ── 外部物件快取層 ──
	if ( wp_using_ext_object_cache() ) {
		$st_try(
			'[3] 外部物件快取：讀過一次後走物件快取；delete 兩邊都清；delete_prefix 讓群組失效',
			static function () {
				global $wpdb;
				YSCacheStore::set( 'ysmcp03_st_oc', 'first' );
				YSCacheStore::get( 'ysmcp03_st_oc' );
				$wpdb->update( YSCacheStore::table(), [ 'cache_value' => '"changed"' ], [ 'cache_key' => 'ysmcp03_st_oc' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$from_cache = YSCacheStore::get( 'ysmcp03_st_oc' );
				YSCacheStore::delete( 'ysmcp03_st_oc' );
				$after_delete = YSCacheStore::get( 'ysmcp03_st_oc' );
				YSCacheStore::set( 'ysmcp03_st_oc2', 'x' );
				YSCacheStore::get( 'ysmcp03_st_oc2' );
				YSCacheStore::delete_prefix( 'ysmcp03_st_oc' );
				return 'first' === $from_cache && null === $after_delete && null === YSCacheStore::get( 'ysmcp03_st_oc2' ) ? true : wp_json_encode( [ $from_cache, $after_delete ] );
			}
		);
	} else {
		$st_skipped( '[3] 外部物件快取層', '這個站沒有外部物件快取' );
	}
}

// ═══════════════ 4. 呼叫端改用快取表 ═══════════════
$st_opts_before = $st_options_like( '%ys\_mcp\_%' );
$st_try(
	'[4] 自建模組靜態掃描存進快取表（鍵＝CACHE_PREFIX＋簽章）、cache_state＝cached、JSON 來回後和這次請求算出來的完全相同',
	static function () use ( $st_has_store ) {
		if ( ! $st_has_store ) {
			return '沒有 YSCacheStore';
		}
		YSModuleRegistry::reset();
		YSModuleRegistry::refresh();
		YSModuleRegistry::profiles();
		$stored = YSCacheStore::get( YSModuleRegistry::CACHE_PREFIX . YSModuleRegistry::signature() );
		$prop   = new \ReflectionProperty( YSModuleRegistry::class, 'static' );
		$prop->setAccessible( true );
		$mem = $prop->getValue();
		if ( ! is_array( $stored ) || ! isset( $stored['modules'] ) ) {
			return '快取表沒有模組掃描';
		}
		return 'cached' === YSModuleRegistry::cache_state() && $stored['modules'] === $mem ? true : '內容不同或狀態 ' . YSModuleRegistry::cache_state() . '（模組數 ' . count( (array) $mem ) . '）';
	}
);
$st_try(
	'[4] 模組後台頁快照存進快取表（SNAPSHOT_KEY）、admin_pages_of 讀快照；測完寫回原值',
	static function () use ( $st_has_store ) {
		if ( ! $st_has_store || ! defined( YSModuleRegistry::class . '::SNAPSHOT_KEY' ) ) {
			return '沒有 YSCacheStore 或 SNAPSHOT_KEY';
		}
		$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
		if ( [] === $admins ) {
			return '站上沒有管理員';
		}
		$key  = YSModuleRegistry::SNAPSHOT_KEY;
		$prev = YSCacheStore::get( $key );
		$uid  = get_current_user_id();
		wp_set_current_user( (int) $admins[0] );
		try {
			YSCacheStore::delete( $key );
			YSModuleRegistry::snapshot_admin_pages();
			$snap  = YSCacheStore::get( $key );
			$slugs = array_keys( YSModuleRegistry::modules() );
			$src   = [] === $slugs ? 'snapshot' : YSModuleRegistry::admin_pages_of( (string) $slugs[0] )['source'];
		} finally {
			wp_set_current_user( $uid );
			if ( null === $prev ) {
				YSCacheStore::delete( $key );
			} else {
				YSCacheStore::set( $key, $prev );
			}
		}
		return is_array( $snap ) && isset( $snap['active'], $snap['owners'], $snap['ts'] ) && 'snapshot' === $src ? true : 'snap=' . wp_json_encode( $snap ) . " source={$src}";
	}
);
$st_try(
	'[4] SKILLS 索引存進快取表、JSON 來回後和這次請求的索引完全相同',
	static function () use ( $st_has_store ) {
		if ( ! $st_has_store ) {
			return '沒有 YSCacheStore';
		}
		YSSkillRepository::reset();
		$index = YSSkillRepository::index( true );
		$m     = new \ReflectionMethod( YSSkillRepository::class, 'cache_key' );
		$m->setAccessible( true );
		$stored = YSCacheStore::get( (string) $m->invoke( null, YSSkillRepository::roots() ) );
		return is_array( $stored ) && isset( $stored['index'], $stored['fingerprint'] ) && $stored['index'] === $index ? true : '快取表沒有或內容不同';
	}
);
$st_try(
	'[4] 工具元件掃描存進快取表（每個元件外掛一筆）',
	static function () use ( $st_has_store ) {
		if ( ! $st_has_store || ! method_exists( YSComponentRegistry::class, 'cache_key' ) ) {
			return '沒有 YSCacheStore 或 YSComponentRegistry::cache_key()';
		}
		$plugins = YSComponentRegistry::plugins();
		if ( [] === $plugins ) {
			echo "      （這個站沒有元件外掛，只確認不出錯）\n";
			return true;
		}
		foreach ( YSComponentRegistry::candidates() as $info ) {
			if ( is_array( $info ) && '' === (string) ( $info['excluded'] ?? '' ) ) {
				$c = YSCacheStore::get( YSComponentRegistry::cache_key( $info ) );
				if ( ! is_array( $c ) || ! isset( $c['block_files'], $c['types'], $c['taxonomies'] ) ) {
					return '沒有 ' . $info['slug'] . ' 的掃描快取';
				}
			}
		}
		return true;
	}
);
$st_try(
	'[4] 跑完模組、快照、SKILLS、元件之後，wp_options 沒有多出任何含 ys_mcp_ 的列',
	static function () use ( $st_opts_before, $st_options_like ) {
		$after = $st_options_like( '%ys\_mcp\_%' );
		$new   = array_diff( $after, $st_opts_before );
		return [] === $new ? true : '多了 ' . implode( ',', $new );
	}
);
$st_try(
	'[4] 原始碼：模組、SKILLS、元件、AI 翻譯、資料表版本不再呼叫 transient 與 add／update／delete_option，也不讀自己的 option',
	static function () use ( $st_src ) {
		$bad = [];
		foreach ( [ 'src/Tools/Modules/YSModuleRegistry.php', 'src/Tools/Skills/YSSkillRepository.php', 'src/Tools/YSComponents/YSComponentRegistry.php', 'src/Tools/Multilingual/YSMultilingualAi.php', 'src/Database/YSTableMaker.php' ] as $rel ) {
			$src = $st_src( $rel );
			if ( '' === $src ) {
				$bad[] = $rel . '（讀不到）';
				continue;
			}
			if ( preg_match( '/\b(?:set|get|delete)_(?:site_)?transient\s*\(|\b(?:add|update|delete)_option\s*\(|\bget_option\s*\(\s*self::|\bget_option\s*\(\s*[\'"]ys_mcp_/', $src, $m ) ) {
				$bad[] = $rel . '：' . $m[0];
			}
		}
		return [] === $bad ? true : implode( '；', $bad );
	}
);

// ═══════════════ 5. AI 翻譯鎖 ═══════════════
$st_try(
	'[5] AI 翻譯鎖用 GET_LOCK：鎖名含站台雜湊與 blog、64 字內（太長改 md5）；原始碼沒有 add_option',
	static function () use ( $st_src ) {
		global $wpdb;
		if ( ! method_exists( YSMultilingualAi::class, 'lock_name' ) ) {
			return '沒有 YSMultilingualAi::lock_name()';
		}
		$site = substr( md5( DB_NAME . '|' . $wpdb->base_prefix ), 0, 6 );
		$a    = YSMultilingualAi::lock_name( 12, 'zh_TW' );
		$b    = YSMultilingualAi::lock_name( 12, str_repeat( 'x', 80 ) );
		$src  = $st_src( 'src/Tools/Multilingual/YSMultilingualAi.php' );
		return false !== strpos( $a, $site ) && false !== strpos( $a, '_' . get_current_blog_id() . '_12_zh_tw' ) && strlen( $a ) <= 64 && strlen( $b ) <= 64 && $a !== $b
			&& false !== strpos( $src, 'GET_LOCK' ) && false === strpos( $src, 'add_option' ) ? true : "a={$a} b={$b}";
	}
);
$st_try(
	'[5] 互斥：另一條連線拿著鎖時拿不到；放掉後拿得到；同一請求再拿一次也拿不到；放掉後鎖是空的；全程不寫 wp_options',
	static function () use ( $st_options_like ) {
		if ( ! method_exists( YSMultilingualAi::class, 'lock_name' ) ) {
			return '沒有 YSMultilingualAi::lock_name()';
		}
		$acquire = new \ReflectionMethod( YSMultilingualAi::class, 'acquire_lock' );
		$release = new \ReflectionMethod( YSMultilingualAi::class, 'release_lock' );
		$acquire->setAccessible( true );
		$release->setAccessible( true );
		$name = YSMultilingualAi::lock_name( 990003, 'ysmcp03' );
		$db2  = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$db2->suppress_errors( true );
		$steps = [];
		try {
			$steps['db2_get']   = (string) $db2->get_var( $db2->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
			$steps['busy']      = $acquire->invoke( null, $name );
			$steps['db2_rel']   = (string) $db2->get_var( $db2->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$steps['mine']      = $acquire->invoke( null, $name );
			$steps['free_mine'] = (string) $db2->get_var( $db2->prepare( 'SELECT IS_FREE_LOCK(%s)', $name ) );
			$steps['reenter']   = $acquire->invoke( null, $name );
			$release->invoke( null, $name );
			$steps['free_end'] = (string) $db2->get_var( $db2->prepare( 'SELECT IS_FREE_LOCK(%s)', $name ) );
		} finally {
			$db2->get_var( $db2->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$db2->close();
		}
		$ok = '1' === $steps['db2_get'] && false === $steps['busy'] && '1' === $steps['db2_rel'] && true === $steps['mine'] && '0' === $steps['free_mine'] && false === $steps['reenter'] && '1' === $steps['free_end'];
		return $ok && [] === $st_options_like( '%ys\_mcp\_ml\_ai\_lock%' ) ? true : wp_json_encode( $steps );
	}
);

// ═══════════════ 6. 升級搬遷 ═══════════════
$st_try(
	'[6] 升級搬遷：舊 transient（模組、SKILLS、元件）與到期列、AI 鎖、ys_mcp_db_version、ys_mcp_module_admin_pages 全部刪掉，版本寫進設定表；名稱相近的對照列不刪',
	static function () use ( $st_has_mig, $st_options_like ) {
		global $wpdb;
		if ( ! $st_has_mig || ! method_exists( YSTableMaker::class, 'stored_version' ) ) {
			return '沒有 YSLegacyStorageMigration 或 stored_version()';
		}
		$planted = [];
		$plant   = static function ( string $name, string $value ) use ( &$planted ): void {
			global $wpdb;
			if ( null === $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->insert( $wpdb->options, [ 'option_name' => $name, 'option_value' => $value, 'autoload' => 'off' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$planted[] = $name;
			}
		};
		$future = (string) ( time() + 3600 );
		foreach ( [ 'ys_mcp_mod_', 'ys_mcp_skills_', 'ys_mcp_comp_' ] as $p ) {
			$plant( '_transient_' . $p . 'ysmcp03x', serialize( [ 'ysmcp03' => 1 ] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 模擬舊版的 transient
			$plant( '_transient_timeout_' . $p . 'ysmcp03x', $future );
		}
		$plant( 'ys_mcp_ml_ai_lock_ysmcp03_1_en', $future );
		// 對照列（名稱相近、不該被刪）：_ 照字面比對，modx 對不上 mod_。
		$plant( '_transient_ys_mcp_modxysmcp03', 'keep' );
		$plant( 'ysmcp03_st_keep', 'keep' );
		$had_ver  = null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", 'ys_mcp_db_version' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$had_snap = null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", 'ys_mcp_module_admin_pages' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$plant( 'ys_mcp_db_version', '7' );
		$plant( 'ys_mcp_module_admin_pages', serialize( [ 'active' => 'ysmcp03', 'owners' => [] ] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 模擬舊版的 option
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'ys_mcp_db_version', 'options' );

		$settings = YSTableMaker::table( 'settings' );
		$wpdb->delete( $settings, [ 'setting_key' => '_db_version' ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$before_ver = YSTableMaker::stored_version();
		$before_rem = YSLegacyStorageMigration::remaining();
		try {
			YSTableMaker::maybe_upgrade();
		} finally {
			if ( YSTableMaker::DB_VERSION !== YSTableMaker::stored_version() ) {
				YSTableMaker::create_tables();
			}
		}
		$after_rem = YSLegacyStorageMigration::remaining();
		$left      = $st_options_like( '%ysmcp03x%' );
		$lock_left = $st_options_like( 'ys\_mcp\_ml\_ai\_lock\_ysmcp03%' );
		$keep      = $st_options_like( '%ysmcp03\_st\_keep%' );
		$keep2     = $st_options_like( '\_transient\_ys\_mcp\_modxysmcp03' );
		// 對照列清掉（只刪這次放的）。
		foreach ( [ '_transient_ys_mcp_modxysmcp03', 'ysmcp03_st_keep' ] as $name ) {
			if ( in_array( $name, $planted, true ) ) {
				$wpdb->delete( $wpdb->options, [ 'option_name' => $name ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$detail = wp_json_encode(
			[
				'before_ver' => $before_ver,
				'before_rem' => $before_rem,
				'after_rem'  => $after_rem,
				'left'       => $left,
				'lock_left'  => $lock_left,
				'keep'       => count( $keep ) . '/' . count( $keep2 ),
				'had'        => [ $had_ver, $had_snap ],
				'ver'        => YSTableMaker::stored_version(),
				'opt'        => get_option( 'ys_mcp_db_version', 'none' ),
			]
		);
		echo '      ' . $detail . "\n";
		return '' === $before_ver && $before_rem >= 9 && 0 === $after_rem && [] === $left && [] === $lock_left && 1 === count( $keep ) && 1 === count( $keep2 )
			&& YSTableMaker::DB_VERSION === YSTableMaker::stored_version() && 'none' === get_option( 'ys_mcp_db_version', 'none' ) ? true : $detail;
	}
);

// ═══════════════ 7. 解除安裝 ═══════════════
$st_try(
	'[7] 解除安裝：YSUninstallCleaner::TABLES 和 YSTableMaker::TABLES 一致、uninstall.php 呼叫 drop_tables() 與 purge_site()',
	static function () use ( $st_src ) {
		if ( ! defined( YSUninstallCleaner::class . '::TABLES' ) || ! method_exists( YSUninstallCleaner::class, 'drop_tables' ) ) {
			return '沒有 YSUninstallCleaner::TABLES 或 drop_tables()';
		}
		$a = YSUninstallCleaner::TABLES;
		$b = YSTableMaker::TABLES;
		sort( $a );
		sort( $b );
		$src = $st_src( 'uninstall.php' );
		return $a === $b && false !== strpos( $src, 'YSUninstallCleaner::drop_tables()' ) && false !== strpos( $src, 'YSUninstallCleaner::purge_site()' ) ? true : implode( ',', $a );
	}
);
$st_try(
	'[7] drop_tables 真的刪表（用暫時的 ys_mcp_ysmcp03st 表測）',
	static function () {
		global $wpdb;
		if ( ! method_exists( YSUninstallCleaner::class, 'drop_tables' ) ) {
			return '沒有 drop_tables()';
		}
		$t = $wpdb->prefix . 'ys_mcp_ysmcp03st';
		$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$t}` ( id bigint(20) unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY  (id) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$made = $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n    = YSUninstallCleaner::drop_tables( [ 'ysmcp03st' ] );
		$gone = null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $made && 1 === $n && $gone ? true : "made={$made} n={$n} gone={$gone}";
	}
);

// ═══════════════ 9. sec030：快取寫入失敗、封包上限、只刪快取表、讀寫分離的鎖 ═══════════════
$st_try(
	'[9] 快取寫入失敗（資料庫拒收）：回 false，同鍵的舊值也刪掉（讀不到過時的結果）',
	static function () use ( $st_has_store ) {
		global $wpdb;
		if ( ! $st_has_store ) {
			return '沒有 YSCacheStore';
		}
		$key   = 'ysmcp03_st_sec_fail';
		$table = YSCacheStore::table();
		$first = YSCacheStore::set( $key, [ 'v' => 1 ] );
		// 只讓這一個鍵的 INSERT 變成語法錯誤（模擬資料庫拒收：封包太大、磁碟滿、權限…）。
		$break = static function ( $query ) use ( $table, $key ) {
			return is_string( $query ) && 0 === strpos( ltrim( $query ), 'INSERT INTO ' . $table ) && false !== strpos( $query, $key ) ? $query . ' ysmcp03_break_syntax' : $query;
		};
		add_filter( 'query', $break );
		try {
			$second = YSCacheStore::set( $key, [ 'v' => 2 ] );
		} finally {
			remove_filter( 'query', $break );
		}
		$after = YSCacheStore::get( $key );
		YSCacheStore::delete( $key );
		return true === $first && false === $second && null === $after ? true : wp_json_encode( [ $first, $second, $after ] );
	}
);
$st_try(
	'[9] 寫入語句上限看 max_allowed_packet（扣 64 KB）；超過的不送、舊值刪掉；1 MB 以下不查',
	static function () use ( $st_has_store ) {
		global $wpdb;
		if ( ! $st_has_store || ! method_exists( YSCacheStore::class, 'max_statement_bytes' ) ) {
			return '沒有 YSCacheStore::max_statement_bytes()';
		}
		YSCacheStore::reset_packet();
		$packet = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$limit  = YSCacheStore::max_statement_bytes();
		// 模擬 max_allowed_packet 很小的資料庫（MySQL 5.7 的 4 MB 以下）：1.1 MB 的值不送，舊值刪掉。
		$prop = new \ReflectionProperty( YSCacheStore::class, 'packet' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$key = 'ysmcp03_st_sec_packet';
		YSCacheStore::set( $key, [ 'v' => 'old' ] );
		$prop->setValue( null, 200000 );
		try {
			$small_limit = YSCacheStore::max_statement_bytes();
			$big         = YSCacheStore::set( $key, [ 'v' => str_repeat( 'y', 1100000 ) ] );
			$after       = YSCacheStore::get( $key );
			$small       = YSCacheStore::set( $key, [ 'v' => 'small' ] ); // 1 MB 以下照寫（不受模擬的小上限影響）。
			$after_small = YSCacheStore::get( $key );
		} finally {
			YSCacheStore::reset_packet();
			YSCacheStore::delete( $key );
		}
		$detail = wp_json_encode( [ 'packet' => $packet, 'limit' => $limit, 'small_limit' => $small_limit, 'big' => $big, 'after' => $after, 'small' => $small, 'after_small' => $after_small ] );
		echo '      ' . $detail . "\n";
		return $packet > 0 && $limit === $packet - YSCacheStore::PACKET_MARGIN && 200000 - YSCacheStore::PACKET_MARGIN === $small_limit && false === $big && null === $after && true === $small && [ 'v' => 'small' ] === $after_small ? true : $detail;
	}
);
$st_try(
	'[9] 版本相同、只有快取表被刪：每天一次的抽查會重建；抽查時間跟版本同一個查詢讀回，平常的請求只多 0 個查詢',
	static function () use ( $st_cache_table ) {
		global $wpdb;
		if ( ! method_exists( YSTableMaker::class, 'stored_state' ) || ! defined( YSTableMaker::class . '::CHECKED_KEY' ) ) {
			return '沒有 YSTableMaker::stored_state()／CHECKED_KEY';
		}
		$settings = YSTableMaker::table( 'settings' );
		// 平常的請求：剛抽查過 → maybe_upgrade 只有 1 個查詢（跟改之前一樣）。
		YSTableMaker::store_checked();
		$q0 = $wpdb->num_queries;
		YSTableMaker::maybe_upgrade();
		$normal = $wpdb->num_queries - $q0;
		// 只刪快取表（YS MCP 自己的、可以重建的表），抽查時間改成兩天前。
		$wpdb->query( "DROP TABLE IF EXISTS `{$st_cache_table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$dropped = null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $st_cache_table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->replace( $settings, [ 'setting_key' => YSTableMaker::CHECKED_KEY, 'setting_value' => (string) wp_json_encode( time() - 2 * DAY_IN_SECONDS ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ '%s', '%s', '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		try {
			YSTableMaker::maybe_upgrade();
		} finally {
			if ( null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $st_cache_table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				YSTableMaker::create_tables();
			}
		}
		$back    = $st_cache_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $st_cache_table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$checked = YSTableMaker::stored_state()['checked'];
		$detail  = wp_json_encode( [ 'normal_queries' => $normal, 'dropped' => $dropped, 'back' => $back, 'checked_age' => time() - $checked ] );
		echo '      ' . $detail . "\n";
		return 1 === $normal && $dropped && $back && time() - $checked < 300 && YSTableMaker::DB_VERSION === YSTableMaker::stored_version() ? true : $detail;
	}
);
$st_try(
	'[9] 讀寫分離的 db.php（HyperDB／LudicrousDB）：拿鎖、放鎖前先叫 send_reads_to_primaries／send_reads_to_masters（假的 wpdb，不靠真的讀寫分離）',
	static function () {
		global $wpdb;
		if ( ! class_exists( \YangSheep\MCP\Database\YSDbLock::class ) ) {
			return '沒有 YSDbLock';
		}
		$real = $wpdb;
		$make = static function ( bool $new_name ) use ( $real ) {
			return $new_name
				? new class( $real ) {
					/** @var array<int, string> */
					public array $calls = [];
					private $real;
					public function __construct( $real ) {
						$this->real = $real;
					}
					public function send_reads_to_primaries(): void {
						$this->calls[] = 'primary';
					}
					public function prepare( ...$args ) {
						return $this->real->prepare( ...$args );
					}
					public function get_var( $query = null ) {
						$this->calls[] = (string) $query;
						return '1';
					}
					public function __get( $name ) {
						return $this->real->$name;
					}
				}
				: new class( $real ) {
					/** @var array<int, string> */
					public array $calls = [];
					private $real;
					public function __construct( $real ) {
						$this->real = $real;
					}
					public function send_reads_to_masters(): void {
						$this->calls[] = 'primary';
					}
					public function prepare( ...$args ) {
						return $this->real->prepare( ...$args );
					}
					public function get_var( $query = null ) {
						$this->calls[] = (string) $query;
						return '1';
					}
					public function __get( $name ) {
						return $this->real->$name;
					}
				};
		};
		$ok_order = static function ( array $calls, string $sql_head ): bool {
			$at = null;
			foreach ( $calls as $i => $c ) {
				if ( 0 === strpos( $c, $sql_head ) ) {
					$at = $i;
					break;
				}
			}
			return null !== $at && $at > 0 && 'primary' === $calls[ $at - 1 ];
		};
		$results = [];
		$ml_acq  = new \ReflectionMethod( YSMultilingualAi::class, 'acquire_lock' );
		$ml_rel  = new \ReflectionMethod( YSMultilingualAi::class, 'release_lock' );
		$ct_acq  = new \ReflectionMethod( \YangSheep\MCP\Tools\Content\YSContentTools::class, 'acquire' );
		$ct_rel  = new \ReflectionMethod( \YangSheep\MCP\Tools\Content\YSContentTools::class, 'release' );
		foreach ( [ $ml_acq, $ml_rel, $ct_acq, $ct_rel ] as $m ) {
			if ( PHP_VERSION_ID < 80100 ) {
				$m->setAccessible( true );
			}
		}
		foreach ( [ true, false ] as $new_name ) {
			$fake            = $make( $new_name );
			$GLOBALS['wpdb'] = $fake; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 暫時換成假的 wpdb，finally 換回
			try {
				$got  = \YangSheep\MCP\Database\YSDbLock::get( 'ysmcp03_st_lock', 0 );
				\YangSheep\MCP\Database\YSDbLock::release( 'ysmcp03_st_lock' );
				$lib  = $fake->calls;
				$fake->calls = [];
				$name = YSMultilingualAi::lock_name( 990004, 'ysmcp03' );
				$ml   = $ml_acq->invoke( null, $name );
				$ml_rel->invoke( null, $name );
				$mlc  = $fake->calls;
				$fake->calls = [];
				$ct   = $ct_acq->invoke( null, 990004, 'ysmcp03-st' );
				if ( is_string( $ct ) ) {
					$ct_rel->invoke( null, $ct );
				}
				$ctc = $fake->calls;
			} finally {
				$GLOBALS['wpdb'] = $real; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
			$results[ $new_name ? 'primaries' : 'masters' ] = [
				'lib' => '1' === $got && $ok_order( $lib, 'SELECT GET_LOCK' ) && $ok_order( $lib, 'SELECT RELEASE_LOCK' ),
				'ml'  => true === $ml && $ok_order( $mlc, 'SELECT GET_LOCK' ) && $ok_order( $mlc, 'SELECT RELEASE_LOCK' ),
				'ct'  => is_string( $ct ) && $ok_order( $ctc, 'SELECT GET_LOCK' ) && $ok_order( $ctc, 'SELECT RELEASE_LOCK' ),
			];
		}
		$native = \YangSheep\MCP\Database\YSDbLock::route_to_primary(); // 原生 wpdb 沒有這兩個方法：不做事。
		$flat   = array_merge( array_values( $results['primaries'] ), array_values( $results['masters'] ) );
		return [] === array_filter( $flat, static fn( $v ) => true !== $v ) && '' === $native ? true : wp_json_encode( [ $results, $native ] );
	}
);

// ═══════════════ 12. last030 窄核修正 ═══════════════
$st_try(
	'[12-H] lower_case_table_names=1（SHOW TABLES 回小寫）＋資料表前綴有大寫（YSMCP03X_）：missing_tables() 不誤判少表、same_table_name() 不分大小寫（假的 wpdb）',
	static function () {
		global $wpdb;
		$real = $wpdb;
		$fake = new class( $real ) {
			/** @var string */
			public $prefix = 'YSMCP03X_';
			/** @var array<int, string> */
			public array $queries = [];
			private $real;
			public function __construct( $real ) {
				$this->real = $real;
			}
			public function prepare( ...$args ) {
				return $this->real->prepare( ...$args );
			}
			public function esc_like( $text ) {
				return $this->real->esc_like( $text );
			}
			public function suppress_errors( $flag = true ) {
				return false;
			}
			public function get_col( $query = null, $x = 0 ) {
				$this->queries[] = (string) $query;
				return array_map( static fn( string $s ): string => 'ysmcp03x_ys_mcp_' . $s, YSTableMaker::TABLES ); // 存成小寫（lower_case_table_names=1）。
			}
			public function __get( $name ) {
				return $this->real->$name;
			}
		};
		$GLOBALS['wpdb'] = $fake; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 暫時換成假的 wpdb，finally 換回
		try {
			$missing = YSTableMaker::missing_tables();
			$queries = $fake->queries;
		} finally {
			$GLOBALS['wpdb'] = $real; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		$same = method_exists( YSTableMaker::class, 'same_table_name' ) && YSTableMaker::same_table_name( 'ysmcp03x_ys_mcp_cache', 'YSMCP03X_ys_mcp_cache' ) && ! YSTableMaker::same_table_name( 'ysmcp03x_ys_mcp_cache', 'YSMCP03X_ys_mcp_codes' );
		return [] === $missing && 1 === count( $queries ) && $same ? true : wp_json_encode( [ 'missing' => $missing, 'queries' => $queries, 'same_table_name' => $same ] );
	}
);
$st_try(
	'[12-I] AI 翻譯 translate()：拿到執行鎖的 if 區塊之後下一句就是 try（中間沒有別的程式：例外時 finally 一定放鎖、清 $held），finally 放鎖',
	static function () use ( $st_src ) {
		$src = $st_src( 'src/Tools/Multilingual/YSMultilingualAi.php' );
		if ( ! preg_match( '/public static function translate\(.*?\n\t\}\n/s', $src, $m ) ) {
			return '找不到 translate()';
		}
		$body  = $m[0];
		// if 區塊與 try 之間只准有空白與 // 註解。
		$after = preg_match( '/if\s*\(\s*!\s*self::acquire_lock\(\s*\$lock\s*\)\s*\)\s*\{[^{}]*\}\s*(?:\/\/[^\n]*\n\s*)*try\s*\{/', $body );
		$fin   = preg_match( '/\}\s*finally\s*\{\s*self::release_lock\(\s*\$lock\s*\);\s*\}/', $body );
		return 1 === $after && 1 === $fin ? true : 'acquire 之後不是 try（' . $after . '）或 finally 沒放鎖（' . $fin . '）';
	}
);

// ═══════════════ 13. tail030：其他「表在不在」的比對也不分大小寫 ═══════════════
// lower_case_table_names=1（SHOW TABLES 回小寫）＋資料表前綴有大寫（YSMCP03X_）。假的 wpdb 只記查詢、不寫資料庫：
// 寫入類（query、insert、update、delete、replace）一律只記下來回 0。
$st_lc_wpdb = static function ( $real, array $tables ) {
	return new class( $real, $tables ) {
		/** @var string */
		public $prefix = 'YSMCP03X_';
		/** @var array<int, string> */
		public array $queries = [];
		private $real;
		/** @var string[] */
		private array $tables;
		public function __construct( $real, array $tables ) {
			$this->real   = $real;
			$this->tables = array_map( 'strtolower', $tables );
		}
		public function prepare( ...$args ) {
			return $this->real->prepare( ...$args );
		}
		public function esc_like( $text ) {
			return $this->real->esc_like( $text );
		}
		public function suppress_errors( $flag = true ) {
			return false;
		}
		public function get_var( $query = null, $x = 0, $y = 0 ) {
			$this->queries[] = (string) $query;
			if ( preg_match( "/^SHOW TABLES LIKE '(.*)'$/s", (string) $query, $m ) ) {
				$name = strtolower( str_replace( '\\', '', $m[1] ) );
				return in_array( $name, $this->tables, true ) ? $name : null; // 存成小寫、回小寫（lower_case_table_names=1）。
			}
			return null;
		}
		public function get_col( $query = null, $x = 0 ) {
			$this->queries[] = (string) $query;
			return [];
		}
		public function get_results( $query = null, $output = OBJECT ) {
			$this->queries[] = (string) $query;
			return [];
		}
		public function get_row( $query = null, $output = OBJECT, $y = 0 ) {
			$this->queries[] = (string) $query;
			return null;
		}
		public function query( $query ) {
			$this->queries[] = (string) $query;
			return 0;
		}
		public function insert( $table, ...$rest ) {
			$this->queries[] = 'INSERT ' . $table;
			return 0;
		}
		public function replace( $table, ...$rest ) {
			$this->queries[] = 'REPLACE ' . $table;
			return 0;
		}
		public function update( $table, ...$rest ) {
			$this->queries[] = 'UPDATE ' . $table;
			return 0;
		}
		public function delete( $table, ...$rest ) {
			$this->queries[] = 'DELETE ' . $table;
			return 0;
		}
		public function __call( $name, $args ) {
			$this->queries[] = $name . '()';
			return false;
		}
		public function __get( $name ) {
			return $this->real->$name;
		}
	};
};
// 跑一段程式時把全域 wpdb 換成假的，回傳假的 wpdb 記下的查詢。
$st_with_lc = static function ( array $tables, callable $fn ) use ( $st_lc_wpdb ): array {
	global $wpdb;
	$real = $wpdb;
	$fake = $st_lc_wpdb( $real, $tables );
	$GLOBALS['wpdb'] = $fake; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 暫時換成假的 wpdb，finally 換回
	try {
		$ret = $fn();
	} finally {
		$GLOBALS['wpdb'] = $real; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}
	return [ $ret, $fake->queries ];
};
$st_has_query = static fn( array $queries, string $needle ): bool => [] !== array_filter( $queries, static fn( string $q ): bool => false !== strpos( $q, $needle ) );
$st_try(
	'[13-1] 改密碼（YSPasswordWatcher）：代理表在（SHOW TABLES 回小寫）就照樣撤銷 OAuth 權杖、作廢代理金鑰，不會當成「這個站沒有本外掛的表」跳過（假的 wpdb）',
	static function () use ( $st_with_lc, $st_has_query ) {
		$method = new \ReflectionMethod( \YangSheep\MCP\Agents\YSPasswordWatcher::class, 'handle_current_site' );
		$method->setAccessible( true );
		[ , $queries ] = $st_with_lc( [ 'YSMCP03X_ys_mcp_agents' ], static fn() => $method->invoke( null, 990001, 'ysmcp03 測試' ) );
		$tokens = $st_has_query( $queries, 'UPDATE YSMCP03X_ys_mcp_tokens SET status' );
		$keys   = $st_has_query( $queries, 'UPDATE YSMCP03X_ys_mcp_agents SET key_hash = NULL' );
		return $tokens && $keys ? true : wp_json_encode( [ 'tokens' => $tokens, 'keys' => $keys, 'queries' => $queries ], JSON_UNESCAPED_UNICODE );
	}
);
$st_try(
	'[13-1] 刪帳號（YSUserCleanup）：代理表在（SHOW TABLES 回小寫）就照樣找出名下代理停用，不跳過（假的 wpdb）',
	static function () use ( $st_with_lc, $st_has_query ) {
		$method = new \ReflectionMethod( \YangSheep\MCP\Agents\YSUserCleanup::class, 'handle_current_site' );
		$method->setAccessible( true );
		[ , $queries ] = $st_with_lc( [ 'YSMCP03X_ys_mcp_agents' ], static fn() => $method->invoke( null, 990001, 'ysmcp03 測試' ) );
		return $st_has_query( $queries, 'SELECT id FROM YSMCP03X_ys_mcp_agents WHERE user_id' ) ? true : wp_json_encode( $queries, JSON_UNESCAPED_UNICODE );
	}
);
$st_try(
	'[13-1] 解除安裝（YSUninstallCleaner::drop_tables）：表在（SHOW TABLES 回小寫）就刪、算進刪掉的數量；不在的表不刪（假的 wpdb）',
	static function () use ( $st_with_lc, $st_has_query ) {
		[ $n, $queries ] = $st_with_lc( [ 'YSMCP03X_ys_mcp_ysmcp03st' ], static fn() => YSUninstallCleaner::drop_tables( [ 'ysmcp03st', 'ysmcp03none' ] ) );
		$drop = $st_has_query( $queries, 'DROP TABLE IF EXISTS `YSMCP03X_ys_mcp_ysmcp03st`' );
		$none = $st_has_query( $queries, 'DROP TABLE IF EXISTS `YSMCP03X_ys_mcp_ysmcp03none`' );
		return 1 === $n && $drop && ! $none ? true : wp_json_encode( [ 'n' => $n, 'queries' => $queries ], JSON_UNESCAPED_UNICODE );
	}
);
$st_try(
	'[13-1] 解除安裝時沒有自動載入：YSUninstallCleaner.php 自己載入 YSTableMaker.php（表名比對用同一個 same_table_name）',
	static function () use ( $st_src ) {
		$src = $st_src( 'src/Database/YSUninstallCleaner.php' );
		$req = preg_match( '/require_once\s+__DIR__\s*\.\s*\'\/YSTableMaker\.php\'\s*;/', $src );
		$use = false !== strpos( $src, 'YSTableMaker::same_table_name(' );
		return 1 === $req && $use ? true : 'require=' . $req . ' same_table_name=' . ( $use ? 'yes' : 'no' );
	}
);

// ═══════════════ 8. wp_options 總檢查 ═══════════════
$st_try(
	'[8] wp_options 裡沒有任何本外掛的列（option_name 含 ys_mcp_）',
	static function () use ( $st_options_like ) {
		$rows = $st_options_like( '%ys\_mcp\_%' );
		return [] === $rows ? true : implode( ',', $rows );
	}
);

// ═══════════════ 清理 ═══════════════
if ( $st_has_store ) {
	$st_left = YSCacheStore::delete_prefix( 'ysmcp03_st' );
	$wpdb->suppress_errors( true );
	$st_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSCacheStore::table() . ' WHERE cache_key LIKE %s', $wpdb->esc_like( 'ysmcp03' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->suppress_errors( false );
	$st_check( "[清理] 快取表裡 ysmcp03 開頭的測試鍵已刪（刪 {$st_left} 筆、剩 {$st_count} 筆）", 0 === $st_count );
}
$st_check( '[清理] wp_options 沒有留下 ysmcp03 測試列', [] === $st_options_like( '%ysmcp03%' ), implode( ',', $st_options_like( '%ysmcp03%' ) ) );

echo "\n合計：PASS {$st_pass}，FAIL {$st_fail}，SKIP {$st_skip}\n";
if ( $st_fail > 0 ) {
	exit( 1 );
}
