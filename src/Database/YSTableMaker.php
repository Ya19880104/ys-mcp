<?php
/**
 * 資料表建立與版本管理
 *
 * 版本號存在設定表 {prefix}ys_mcp_settings 的 _db_version 列（v8 起；之前是 wp_options 的 ys_mcp_db_version）。
 * 資料表還沒建好時讀不到這一列（查詢錯誤不印出來、當成空字串），就等於「要建表」，所以不需要先放在 wp_options。
 * 版本跟著資料表走：表被刪掉或換成舊備份時，下一次載入會自己重建，不會被留在 wp_options 的舊版本號騙過。
 * 代價是每個請求多一個主鍵查詢（設定表很小）；本外掛從此不在 wp_options 留任何列。
 * 每天檢查一次表在不在（sec030）：版本號那一列還在、但別的表被單獨刪掉時（例：只刪了快取表），
 * 設定表 _tables_checked_at 超過一天就用一個 SHOW TABLES 查，缺的話重跑建表；版本列與檢查時間用同一個查詢讀，
 * 平常請求還是只有一個查詢。重建失敗也記下檢查時間（一天最多試一次，錯誤寫進 PHP 錯誤紀錄）。
 * 每一版把完整的 CREATE TABLE 交給 dbDelta()：新增欄位、索引或新表只要把 DB_VERSION 加一、
 * 在 table_sql() 補上該版的語句即可，dbDelta 會只補差異（不刪欄位、不動既有資料）。
 * dbDelta 不回報 ALTER 失敗，所以寫版本號前用 SHOW COLUMNS 確認 table_sql() 的每個欄位都在（missing_columns()）。
 *
 * 版本：1＝P1（settings、agents、grants、approvals、audit）；2＝P2 OAuth（clients、codes、tokens）；
 * 3＝核准單加人看得懂的預覽（approvals.preview_summary、preview_alert、human_preview）；
 * 4＝授權加 resource_type（ability／rest_route：受控 REST 通道的路由授權也存在 grants，v0.2）；
 * 5＝表結構不變，用來觸發存取政策遷移（YSPolicyMigration，0.2.0-beta.2）：遷移失敗就不寫版本，下次載入再試。
 * 6＝grants.set_by（admin／self：授權是誰設的，執行時的核准鎖用）、agents.disabled_by（誰停用的；管理員停用的本人不能重新啟用）。
 *   舊資料 set_by 一律是 self、disabled_by 是 0（＝不是本人停用），只會更嚴。
 * 7＝backups（結構化內容 content-update／content-restore 寫入前的備份，0.3.0-beta.1）。
 * 8＝cache（YSCacheStore：模組掃描、後台頁快照、SKILLS 索引、元件掃描，取代 transient 與 wp_options，0.3.0-beta.1）；
 *   版本號改存設定表；升級時刪掉舊的 wp_options 列（YSLegacyStorageMigration）。
 * 9＝approvals.backup_state、backup_job、backup_note、backup_at（破壞性操作核准後、執行前先用 UpdraftPlus 備份資料庫，1.1.0）。
 *   舊單 backup_state 是空字串＝不用備份。
 * 10＝jobs（商品匯入的背景工作：工作紀錄、進度、每段的列與結果、圖片物件，值是 JSON，1.4.0）。不是快取：
 *   每日清理只刪完成超過 7 天、或建立超過 30 天的工作（YSImportJobs::cleanup）。
 *   從 10 以前升上來時另跑一次 YSBlocksyPublishMigration：Blocksy 發布的既有授權由「要核准」改成「自動」。
 *
 * MySQL 與 MariaDB 都要能建：InnoDB、utf8mb4、ROW_FORMAT=DYNAMIC；有索引的字串欄位最長 191
 * （utf8mb4 191 字 = 764 bytes，舊版 InnoDB 單欄索引上限 767 bytes）。
 * 時間欄位一律存 UTC（gmdate），必填的 DATETIME 不給預設值（嚴格模式不收 0000-00-00），寫入時一定給值。
 *
 * @package YangSheep\MCP\Database
 */

namespace YangSheep\MCP\Database;

use YangSheep\MCP\Audit\YSAuditCleanup;

defined( 'ABSPATH' ) || exit;

final class YSTableMaker {

	/** 目前的資料表版本（10＝匯入的背景工作表 jobs，1.4.0）。 */
	public const DB_VERSION = '10';

	/** 設定表裡存版本號的鍵（底線開頭，不在 YSSettings::DEFAULTS 裡：設定頁與 YSSettings::set() 都碰不到）。 */
	public const VERSION_KEY = '_db_version';

	/**
	 * 設定表裡記「上次確認全部資料表都在」的時間（sec030，JSON 整數 Unix 時間）。版本相同時每天最多抽查一次：
	 * 只有某一張表（例如快取表）被刪掉、設定表還在的時候，版本號騙不過去也會重建。跟版本號同一個查詢讀回，平常請求不多查。
	 */
	public const CHECKED_KEY = '_tables_checked_at';

	/** 抽查間隔。 */
	public const CHECK_INTERVAL = DAY_IN_SECONDS;

	/** v7 以前存版本號的 option（升級時刪掉）。 */
	public const LEGACY_VERSION_OPTION = 'ys_mcp_db_version';

	/** 資料表短名（不含前綴）。 */
	public const TABLES = [ 'settings', 'agents', 'grants', 'approvals', 'audit', 'clients', 'codes', 'tokens', 'backups', 'cache', 'jobs' ];

	/**
	 * 完整表名。
	 *
	 * @param string $short settings／agents／grants／approvals／audit／clients／codes／tokens／backups／cache／jobs。
	 */
	public static function table( string $short ): string {
		global $wpdb;
		return $wpdb->prefix . 'ys_mcp_' . $short;
	}

	/** 啟用：建表、排每日清理。 */
	public static function activate(): void {
		self::create_tables();
		YSAuditCleanup::schedule();
	}

	/** 停用：只拿掉排程，資料留著（解除安裝時再看設定決定要不要刪）。 */
	public static function deactivate(): void {
		YSAuditCleanup::unschedule();
		// 1.1.0：還在排隊的 UpdraftPlus 備份工作（已經開始的由 UpdraftPlus 自己跑完）。
		wp_unschedule_hook( 'ys_mcp_updraft_run' );
	}

	/**
	 * plugins_loaded：版本不同才建表（多站網路啟用時，各站第一次載入時補建）。
	 * 版本相同時每天抽查一次全部表都在（sec030）：少了就重建；抽查（不論重建成不成功）記下時間，一天最多試一次。
	 */
	public static function maybe_upgrade(): void {
		$state = self::stored_state();
		if ( self::DB_VERSION !== $state['version'] ) {
			self::create_tables();
			YSAuditCleanup::schedule();
			return;
		}
		if ( $state['checked'] > time() - self::CHECK_INTERVAL && $state['checked'] <= time() + HOUR_IN_SECONDS ) {
			return;
		}
		$missing = self::missing_tables();
		if ( [] !== $missing ) {
			error_log( 'YS MCP：資料表抽查發現少了 ' . implode( '、', $missing ) . '，重建。' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			self::create_tables();
		}
		self::store_checked();
	}

	/**
	 * 設定表裡的資料表版本；設定表不存在（還沒建、被刪）或沒有這一列時回空字串。查詢錯誤不印出來。
	 */
	public static function stored_version(): string {
		return self::stored_state()['version'];
	}

	/**
	 * 設定表裡的資料表版本與上次抽查時間（一個查詢）。讀不到版本回空字串、讀不到時間回 0。
	 *
	 * @return array{version: string, checked: int}
	 */
	public static function stored_state(): array {
		global $wpdb;
		$table = self::table( 'settings' );
		$prev  = $wpdb->suppress_errors( true );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT setting_key, setting_value FROM {$table} WHERE setting_key IN (%s, %s)", self::VERSION_KEY, self::CHECKED_KEY ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定（前綴＋常數）
		$wpdb->suppress_errors( $prev );
		$out = [
			'version' => '',
			'checked' => 0,
		];
		foreach ( (array) $rows as $row ) {
			$value = json_decode( (string) ( $row['setting_value'] ?? '' ), true );
			if ( self::VERSION_KEY === ( $row['setting_key'] ?? '' ) && is_string( $value ) ) {
				$out['version'] = $value;
			} elseif ( self::CHECKED_KEY === ( $row['setting_key'] ?? '' ) && is_int( $value ) ) {
				$out['checked'] = $value;
			}
		}
		return $out;
	}

	/**
	 * 少了哪些資料表（短名；一個 SHOW TABLES 查詢）。
	 *
	 * @return string[]
	 */
	public static function missing_tables(): array {
		global $wpdb;
		$prev  = $wpdb->suppress_errors( true );
		$found = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'ys_mcp_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $prev );
		// lower_case_table_names=1（Windows、macOS 與部分代管主機）時 SHOW TABLES 回小寫，前綴有大寫（WP_）也一樣：比對前兩邊轉小寫（last030）。
		$found = array_map( static fn( $name ): string => strtolower( (string) $name ), $found );
		$out   = [];
		foreach ( self::TABLES as $short ) {
			if ( ! in_array( strtolower( self::table( $short ) ), $found, true ) ) {
				$out[] = $short;
			}
		}
		return $out;
	}

	/**
	 * 兩個資料表名稱是不是同一張（不分大小寫；last030）。lower_case_table_names=1 時資料庫回的名稱是小寫，
	 * 前綴有大寫的站（WP_）直接比會永遠對不上。代價：大小寫敏感的主機上只差大小寫的兩張表會被當成同一張（同一個資料庫裡用 wp_ 與 WP_ 兩套前綴才會發生）。
	 * 「表在不在」一律用這個比（tail030）：改密碼收回存取權（YSPasswordWatcher）、刪帳號停用代理（YSUserCleanup）、
	 * 解除安裝刪表（YSUninstallCleaner，自己 require 這個檔）、註冊的資料表（YSModuleRegistrations）、module-table 工具找表（YSModuleTableTools）。
	 *
	 * @param string $a 名稱。
	 * @param string $b 名稱。
	 */
	public static function same_table_name( string $a, string $b ): bool {
		return '' !== $a && strtolower( $a ) === strtolower( $b );
	}

	/**
	 * 記下「剛確認全部資料表都在（或剛試過重建）」的時間。
	 */
	public static function store_checked(): bool {
		global $wpdb;
		$prev = $wpdb->suppress_errors( true );
		$ok   = false !== $wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table( 'settings' ),
			[
				'setting_key'   => self::CHECKED_KEY,
				'setting_value' => (string) wp_json_encode( time() ),
				'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
			],
			[ '%s', '%s', '%s' ]
		);
		$wpdb->suppress_errors( $prev );
		return $ok;
	}

	/**
	 * 寫入資料表版本（設定表的 _db_version 列，值和其他設定一樣存 JSON）。
	 *
	 * @param string $version 版本。
	 */
	public static function store_version( string $version ): bool {
		global $wpdb;
		$prev = $wpdb->suppress_errors( true );
		$ok   = false !== $wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table( 'settings' ),
			[
				'setting_key'   => self::VERSION_KEY,
				'setting_value' => (string) wp_json_encode( $version ),
				'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
			],
			[ '%s', '%s', '%s' ]
		);
		$wpdb->suppress_errors( $prev );
		return $ok && $version === self::stored_version();
	}

	/**
	 * 建立或更新所有資料表。全部表都存在、而且 table_sql() 裡的每個欄位都真的在了才寫入版本號；
	 * 少任何一個（例如 dbDelta 的 ALTER 被權限或鎖擋下）就不寫，下一次載入會再試。
	 */
	public static function create_tables(): bool {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$from = self::stored_version(); // 升級前的版本（1.4.0 的授權遷移要看；新裝是空字串）。

		foreach ( self::table_sql() as $statement ) {
			dbDelta( $statement );
		}

		foreach ( self::TABLES as $short ) {
			$name  = self::table( $short );
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! self::same_table_name( (string) $found, $name ) ) {
				return false; // 同 missing_tables()：lower_case_table_names=1＋大寫前綴時回的是小寫（last030）。
			}
		}

		$missing = self::missing_columns();
		if ( [] !== $missing ) {
			error_log( 'YS MCP：資料表升級後還缺欄位（' . implode( '、', $missing ) . '），沒有更新資料表版本，下次載入再試。' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}

		// 存取政策（0.2.0-beta.2）：既有代理的綁定帳號放進政策，升級後照常可用。已遷移過就直接回 true。
		if ( ! \YangSheep\MCP\Policy\YSPolicyMigration::migrate() ) {
			error_log( 'YS MCP：存取政策遷移沒有完成，沒有更新資料表版本，下次載入再試。' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}

		// v8：舊版放在 wp_options 的快取、快照、鎖與版本號（YSLegacyStorageMigration）。刪不掉就不寫版本，下次載入再試。
		if ( ! YSLegacyStorageMigration::migrate() ) {
			error_log( 'YS MCP：舊版留在 wp_options 的快取沒有清掉，沒有更新資料表版本，下次載入再試。' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}

		// v10（1.4.0）：從 10 以前升上來時，Blocksy 發布的既有授權由「要核准」改成「自動」（跑一次）。失敗就不寫版本，下次載入再試。
		// 同一個程序裡檔案被換成沒有這個類別的版本（例：wp-cli 以 --force 降版後啟用，記憶體裡還是這一版的程式）：
		// 不跑、也不寫版本，讓換上去的那一版下次載入時照它自己的規則處理（class_exists 走自動載入，檔案不在就回 false，不會致命錯誤）。
		if ( ! class_exists( \YangSheep\MCP\Policy\YSBlocksyPublishMigration::class ) ) {
			return false;
		}
		if ( ! \YangSheep\MCP\Policy\YSBlocksyPublishMigration::migrate( $from ) ) {
			return false;
		}

		// 版本號最後寫（等於「這一版的升級全部完成」）。
		if ( ! self::store_version( self::DB_VERSION ) ) {
			error_log( 'YS MCP：資料表版本寫不進設定表，下次載入再試。' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}
		self::store_checked(); // 剛確認過全部表都在（sec030 每日抽查從這裡起算）。
		return true;
	}

	/**
	 * 每張表應有的欄位（從 table_sql() 的 CREATE TABLE 解出來，加欄位時不用另外維護清單）。
	 *
	 * @return array<string, string[]> 短表名 => 欄位名。
	 */
	public static function expected_columns(): array {
		$names = [];
		foreach ( self::TABLES as $short ) {
			$names[ self::table( $short ) ] = $short;
		}
		$out = [];
		foreach ( self::table_sql() as $statement ) {
			if ( ! preg_match( '/CREATE TABLE\s+(\S+)\s*\(/i', $statement, $m ) || ! isset( $names[ $m[1] ] ) ) {
				continue;
			}
			$short   = $names[ $m[1] ];
			$columns = [];
			foreach ( preg_split( '/\R/', $statement ) as $line ) {
				$line = trim( (string) $line );
				if ( preg_match( '/^([a-z_][a-z0-9_]*)\s+(bigint|int|tinyint|smallint|varchar|char|text|longtext|mediumtext|datetime)\b/i', $line, $c ) && ! in_array( strtoupper( $c[1] ), [ 'PRIMARY', 'KEY', 'UNIQUE', 'INDEX' ], true ) ) {
					$columns[] = $c[1];
				}
			}
			$out[ $short ] = $columns;
		}
		return $out;
	}

	/**
	 * 實際資料表缺少的欄位（「表名.欄位」）。表不存在時整張表的欄位都算缺。
	 *
	 * @param array<string, string[]>|null $expected 短表名 => 欄位名（null＝expected_columns()）。
	 * @return string[]
	 */
	public static function missing_columns( ?array $expected = null ): array {
		global $wpdb;
		$missing = [];
		foreach ( $expected ?? self::expected_columns() as $short => $columns ) {
			$name = self::table( (string) $short );
			$wpdb->suppress_errors( true );
			$have = $wpdb->get_col( "SHOW COLUMNS FROM `{$name}`", 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定（前綴＋常數）
			$wpdb->suppress_errors( false );
			$have = array_map( 'strtolower', (array) $have );
			foreach ( $columns as $column ) {
				if ( ! in_array( strtolower( $column ), $have, true ) ) {
					$missing[] = $short . '.' . $column;
				}
			}
		}
		return $missing;
	}

	/**
	 * 每張表的 CREATE TABLE（dbDelta 格式：PRIMARY KEY 後兩個空白、每個欄位一行）。
	 *
	 * @return string[]
	 */
	public static function table_sql(): array {
		global $wpdb;

		$charset = $wpdb->get_charset_collate();
		$opts    = "ENGINE=InnoDB {$charset} ROW_FORMAT=DYNAMIC";

		$settings  = self::table( 'settings' );
		$agents    = self::table( 'agents' );
		$grants    = self::table( 'grants' );
		$approvals = self::table( 'approvals' );
		$audit     = self::table( 'audit' );
		$clients   = self::table( 'clients' );
		$codes     = self::table( 'codes' );
		$tokens    = self::table( 'tokens' );
		$backups   = self::table( 'backups' );
		$cache     = self::table( 'cache' );
		$jobs      = self::table( 'jobs' );

		$sql = [];

		// 設定（開發準則 §2.8：設定不放 wp_options）。
		$sql[] = "CREATE TABLE {$settings} (
			setting_key varchar(191) NOT NULL,
			setting_value longtext NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (setting_key)
		) {$opts};";

		// 代理：綁一個 WP 使用者；金鑰只存 sha256（key_hash），前 12 碼（key_prefix）只給後台辨認用。
		// created_by＝建立者（不是本人時，本人只能收緊 IP 白名單與到期日）；disabled_by＝停用者（不是本人時，本人不能重新啟用；v6）。
		$sql[] = "CREATE TABLE {$agents} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL DEFAULT '',
			description text NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'active',
			key_hash char(64) NULL DEFAULT NULL,
			key_prefix varchar(20) NOT NULL DEFAULT '',
			key_created_at datetime NULL DEFAULT NULL,
			expires_at datetime NULL DEFAULT NULL,
			ip_allowlist text NULL,
			last_used_at datetime NULL DEFAULT NULL,
			last_used_ip varchar(45) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			disabled_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY key_hash (key_hash),
			KEY user_id (user_id),
			KEY status (status)
		) {$opts};";

		// 授權：代理 × 工具（ability 名稱）× 模式（auto／approval）。沒有列在這裡的工具一律不能用。
		// resource_type＝rest_route 時 ability 欄存「方法 路由前綴」（例：GET /wp/v2/posts），給受控 REST 通道用（v4）。
		// set_by＝admin（管理員在 MCP 系統設定、快速建立、WP-CLI 設的）或 self（本人在「連線 AI 助理」設的；舊資料一律 self，v6）。
		$sql[] = "CREATE TABLE {$grants} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			agent_id bigint(20) unsigned NOT NULL,
			resource_type varchar(20) NOT NULL DEFAULT 'ability',
			ability varchar(191) NOT NULL,
			mode varchar(20) NOT NULL DEFAULT 'approval',
			set_by varchar(10) NOT NULL DEFAULT 'self',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY agent_ability (agent_id,ability),
			KEY ability (ability),
			KEY agent_type (agent_id,resource_type)
		) {$opts};";

		// 核准單：input_hash 是真實輸入的雜湊（重送比對用），input_preview 只存遮蔽過秘密的預覽。
		// human_preview 是工具包給的人看得懂的預覽（JSON，YSApprovalPreview）；preview_summary／preview_alert 給列表用，
		// 列表不讀 input_preview 與 human_preview（點開才用 AJAX 載入）。
		$sql[] = "CREATE TABLE {$approvals} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			agent_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ability varchar(191) NOT NULL,
			risk varchar(20) NOT NULL DEFAULT '',
			input_hash char(64) NOT NULL,
			input_preview longtext NULL,
			preview_summary varchar(255) NOT NULL DEFAULT '',
			preview_alert tinyint(1) unsigned NOT NULL DEFAULT 0,
			human_preview longtext NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			note varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			decided_at datetime NULL DEFAULT NULL,
			decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
			consumed_at datetime NULL DEFAULT NULL,
			backup_state varchar(20) NOT NULL DEFAULT '',
			backup_job varchar(32) NOT NULL DEFAULT '',
			backup_note varchar(255) NOT NULL DEFAULT '',
			backup_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY status_expires (status,expires_at),
			KEY agent_id (agent_id),
			KEY created_at (created_at)
		) {$opts};";

		// 稽核：每次 tools/call 一筆（允許、拒絕、待核准、錯誤）；輸入摘要經秘密遮蔽。
		$sql[] = "CREATE TABLE {$audit} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			agent_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ability varchar(191) NOT NULL DEFAULT '',
			result varchar(20) NOT NULL DEFAULT '',
			error_code varchar(100) NOT NULL DEFAULT '',
			message varchar(500) NOT NULL DEFAULT '',
			duration_ms int(10) unsigned NOT NULL DEFAULT 0,
			ip varchar(45) NOT NULL DEFAULT '',
			input_summary text NULL,
			approval_id bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY agent_created (agent_id,created_at),
			KEY ability (ability),
			KEY result (result)
		) {$opts};";

		// OAuth 客戶端（RFC 7591 動態註冊）：只有 public client（沒有 client secret）；client_id 是公開識別碼。
		// redirect_uris 是登錄時驗過的 JSON 陣列，授權時逐字比對。last_used_at 為空＝從沒換過 token（清理用）。
		$sql[] = "CREATE TABLE {$clients} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			client_id varchar(64) NOT NULL,
			client_name varchar(191) NOT NULL DEFAULT '',
			redirect_uris text NOT NULL,
			grant_types varchar(100) NOT NULL DEFAULT '',
			registration_ip varchar(45) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			last_used_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY client_id (client_id),
			KEY created_at (created_at),
			KEY registration_ip (registration_ip,created_at)
		) {$opts};";

		// 授權碼：只存 sha256（code_hash）；一次性（status issued → used；被重用時標 reused 並撤銷整條鏈）。
		// family_id＝這次授權之後發出的所有權杖共用的鏈識別碼。
		$sql[] = "CREATE TABLE {$codes} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			code_hash char(64) NOT NULL,
			client_id varchar(64) NOT NULL,
			agent_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			family_id char(32) NOT NULL,
			redirect_uri text NOT NULL,
			code_challenge varchar(128) NOT NULL,
			scope varchar(191) NOT NULL DEFAULT '',
			resource varchar(500) NOT NULL DEFAULT '',
			status varchar(10) NOT NULL DEFAULT 'issued',
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			used_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY code_hash (code_hash),
			KEY expires_at (expires_at)
		) {$opts};";

		// 權杖：一列＝一組 access＋refresh，兩個都只存 sha256。綁 agent_id、user_id、resource（RFC 8707）。
		// 輪替：舊的一組 status 改 rotated、記下接手那組的 refresh 雜湊（successor_hash），新的一組 parent_id 指回來。
		// status：active（可用）、rotated（refresh 已換過）、replaced（被寬限期內的重試換掉）、revoked（撤銷）。
		$sql[] = "CREATE TABLE {$tokens} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			family_id char(32) NOT NULL,
			parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
			client_id varchar(64) NOT NULL,
			agent_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			scope varchar(191) NOT NULL DEFAULT '',
			resource varchar(500) NOT NULL DEFAULT '',
			access_hash char(64) NOT NULL,
			access_expires_at datetime NOT NULL,
			refresh_hash char(64) NOT NULL,
			refresh_expires_at datetime NOT NULL,
			status varchar(10) NOT NULL DEFAULT 'active',
			rotated_at datetime NULL DEFAULT NULL,
			successor_hash char(64) NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			last_used_at datetime NULL DEFAULT NULL,
			last_used_ip varchar(45) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY access_hash (access_hash),
			UNIQUE KEY refresh_hash (refresh_hash),
			KEY family_id (family_id),
			KEY agent_status (agent_id,status),
			KEY user_id (user_id),
			KEY client_id (client_id),
			KEY refresh_expires_at (refresh_expires_at)
		) {$opts};";

		// 結構化內容的寫前備份（v7）：raw_value 是寫入前 meta_value 的原始字串（格式原樣），had_value＝原本有沒有這個 meta。
		// 每篇每個模型留最新 20 份、最多 90 天（YSContentBackups::prune）。
		$sql[] = "CREATE TABLE {$backups} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned NOT NULL,
			model varchar(64) NOT NULL DEFAULT '',
			meta_key varchar(191) NOT NULL DEFAULT '',
			had_value tinyint(1) unsigned NOT NULL DEFAULT 1,
			raw_value longtext NULL,
			value_hash char(32) NOT NULL DEFAULT '',
			agent_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ability varchar(191) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			restored_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY post_model (post_id,model),
			KEY created_at (created_at)
		) {$opts};";

		// 快取（v8，YSCacheStore）：可以重建的掃描結果與快照，值是 JSON。expires_at 為 NULL＝不過期；
		// 每日清理用 expires_at 索引刪過期的列。鍵只收小寫英數與 _ : . -（定序不分大小寫、比較忽略結尾空白）。
		$sql[] = "CREATE TABLE {$cache} (
			cache_key varchar(191) NOT NULL,
			cache_value longtext NOT NULL,
			expires_at datetime NULL DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (cache_key),
			KEY expires_at (expires_at)
		) {$opts};";

		// 匯入的背景工作（v10，YSImportJobs）：part 空字串＝工作紀錄本身，其他是附屬資料（進度、每段的列與結果、圖片物件、
		// 進行中那一列的紀錄），值是 JSON。不是快取：每日清理只刪完成超過 7 天、或建立超過 30 天的工作。
		$sql[] = "CREATE TABLE {$jobs} (
			job_id varchar(32) NOT NULL,
			part varchar(32) NOT NULL DEFAULT '',
			part_value longtext NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (job_id,part),
			KEY updated_at (updated_at)
		) {$opts};";

		return $sql;
	}
}
