<?php
/**
 * UpdraftPlus 環境（1.1.0）：有沒有啟用、備份目錄、備份紀錄、正在跑的工作、遠端儲存的名稱
 *
 * 只讀 UpdraftPlus 自己的資料，不改它的設定：
 * - 備份紀錄 updraft_backup_history（UpdraftPlus 的選項，以開始時間為鍵）；工作資料 updraft_jobdata_<nonce>（網路層選項）。
 *   輪詢時要讀到別的行程剛寫的值，所以 fresh=true 時直接查資料表（不走 get_option 的請求內快取）。
 * - 對外一律不給 nonce 與檔名（檔名裡有 nonce；nginx 不吃 .htaccess，知道檔名可能就下載得到）：
 *   每個備份用 public_id()（nonce 的 HMAC）當工作 ID。遠端儲存只給類型名稱，不給任何憑證。
 *
 * @package YangSheep\MCP\Tools\UpdraftPlus
 */

namespace YangSheep\MCP\Tools\UpdraftPlus;

use YangSheep\MCP\Security\YSErrorSanitizer;

defined( 'ABSPATH' ) || exit;

final class YSUpdraftEnv {

	/** UpdraftPlus 主檔（外掛代稱／檔名）。 */
	public const PLUGIN_FILE = 'updraftplus/updraftplus.php';

	/** 工作 ID 的格式。 */
	public const ID_PATTERN = '/^ud-[0-9a-f]{16}$/';

	/** UpdraftPlus 的 nonce 格式（12 個十六進位字元）。 */
	public const NONCE_PATTERN = '/^[0-9a-f]{12}$/';

	/** 備份內容的鍵 => 中文。 */
	public const ENTITIES = [
		'db'      => '資料庫',
		'plugins' => '外掛',
		'themes'  => '主題',
		'uploads' => '上傳檔案',
		'mu-plugins' => '必用外掛',
		'others'  => '其他 wp-content',
		'wpcore'  => 'WordPress 核心',
		'more'    => '其他目錄',
	];

	/** UpdraftPlus 有沒有啟用（類別與全域物件都在）。 */
	public static function active(): bool {
		return class_exists( 'UpdraftPlus' ) && isset( $GLOBALS['updraftplus'] ) && is_object( $GLOBALS['updraftplus'] );
	}

	/** 有沒有裝（不管啟用沒有）。 */
	public static function installed(): bool {
		if ( self::active() ) {
			return true;
		}
		return defined( 'WP_PLUGIN_DIR' ) && is_readable( WP_PLUGIN_DIR . '/' . self::PLUGIN_FILE );
	}

	/** 設定頁用的狀態：active／inactive（裝了沒啟用）／missing（沒裝）。 */
	public static function state(): string {
		if ( self::active() ) {
			return 'active';
		}
		return self::installed() ? 'inactive' : 'missing';
	}

	/** UpdraftPlus 版本（沒啟用回空字串）。 */
	public static function version(): string {
		if ( ! self::active() ) {
			return '';
		}
		$up = $GLOBALS['updraftplus'];
		return isset( $up->version ) && is_string( $up->version ) ? $up->version : '';
	}

	/** UpdraftPlus 物件（沒啟用回 null）。 */
	public static function plugin(): ?object {
		return self::active() ? $GLOBALS['updraftplus'] : null;
	}

	/** 備份目錄（UpdraftPlus 自己算的；沒啟用回空字串）。只在伺服器端用，不回給 AI。 */
	public static function backup_dir(): string {
		$up = self::plugin();
		if ( null === $up || ! method_exists( $up, 'backups_dir_location' ) ) {
			return '';
		}
		try {
			return untrailingslashit( (string) $up->backups_dir_location( false ) );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/** 備份目錄能不能寫（目錄不在時看上一層能不能建）。 */
	public static function dir_writable(): bool {
		$dir = self::backup_dir();
		if ( '' === $dir ) {
			return false;
		}
		if ( class_exists( 'UpdraftPlus_Filesystem_Functions' ) && method_exists( 'UpdraftPlus_Filesystem_Functions', 'really_is_writable' ) && is_dir( $dir ) ) {
			try {
				return (bool) \UpdraftPlus_Filesystem_Functions::really_is_writable( $dir );
			} catch ( \Throwable $e ) {
				return false;
			}
		}
		return is_dir( $dir ) ? wp_is_writable( $dir ) : wp_is_writable( dirname( $dir ) );
	}

	/**
	 * 工作 ID：nonce 的 HMAC（站台金鑰），前面加 ud-。同一個 nonce 一定得到同一個 ID，從 ID 推不回 nonce。
	 *
	 * @param string $nonce UpdraftPlus 的 nonce。
	 */
	public static function public_id( string $nonce ): string {
		return 'ud-' . substr( hash_hmac( 'sha256', 'ys-mcp-updraft|' . $nonce, wp_salt( 'auth' ) ), 0, 16 );
	}

	/** 新的 nonce（和 UpdraftPlus 自己產生的格式一樣：12 個十六進位字元）。 */
	public static function new_nonce(): string {
		return bin2hex( random_bytes( 6 ) );
	}

	/**
	 * 讀一個選項。fresh＝true 時直接查資料表（輪詢時讀別的行程剛寫的值）。
	 *
	 * @param string $name    選項名稱。
	 * @param bool   $network 網路層選項（UpdraftPlus 的工作資料用 site option）。
	 * @param bool   $fresh   直接查資料表。
	 * @return mixed
	 */
	public static function option( string $name, bool $network = false, bool $fresh = false ) {
		if ( ! $fresh ) {
			return $network ? get_site_option( $name, null ) : get_option( $name, null );
		}
		global $wpdb;
		$prev = $wpdb->suppress_errors( true );
		if ( $network && is_multisite() ) {
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d LIMIT 1", $name, get_current_network_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$wpdb->suppress_errors( $prev );
		return null === $raw ? null : maybe_unserialize( $raw );
	}

	/**
	 * 備份紀錄（新的在前；以開始時間為鍵）。
	 *
	 * @param bool $fresh 直接查資料表。
	 * @return array<int, array<string, mixed>>
	 */
	public static function history( bool $fresh = false ): array {
		$raw = self::option( 'updraft_backup_history', false, $fresh );
		if ( ! is_array( $raw ) ) {
			return [];
		}
		$out = [];
		foreach ( $raw as $time => $entry ) {
			if ( is_numeric( $time ) && is_array( $entry ) ) {
				$out[ (int) $time ] = $entry;
			}
		}
		krsort( $out );
		return $out;
	}

	/**
	 * 某個 nonce 的備份紀錄（沒有回 null）。回傳的陣列多一個 _time（開始時間）。
	 *
	 * @param string $nonce nonce。
	 * @param bool   $fresh 直接查資料表。
	 * @return array<string, mixed>|null
	 */
	public static function entry_for_nonce( string $nonce, bool $fresh = false ): ?array {
		foreach ( self::history( $fresh ) as $time => $entry ) {
			if ( isset( $entry['nonce'] ) && (string) $entry['nonce'] === $nonce ) {
				$entry['_time'] = $time;
				return $entry;
			}
		}
		return null;
	}

	/**
	 * 工作資料（沒有回空陣列）。UpdraftPlus 成功結束後會刪掉。
	 *
	 * @param string $nonce nonce。
	 * @param bool   $fresh 直接查資料表。
	 * @return array<string, mixed>
	 */
	public static function jobdata( string $nonce, bool $fresh = false ): array {
		if ( ! preg_match( self::NONCE_PATTERN, $nonce ) ) {
			return [];
		}
		$raw = self::option( 'updraft_jobdata_' . $nonce, true, $fresh );
		return is_array( $raw ) ? $raw : [];
	}

	/**
	 * 這筆備份紀錄的資料庫備份好了沒（有資料庫檔、而且已經量到大小，或工作已經結束）。純函式。
	 *
	 * @param array<string, mixed>|null $entry   備份紀錄。
	 * @param array<string, mixed>      $jobdata 工作資料（沒有＝已結束）。
	 */
	public static function db_ready( ?array $entry, array $jobdata ): bool {
		if ( null === $entry || empty( $entry['db'] ) ) {
			return false;
		}
		if ( isset( $entry['db-size'] ) && (int) $entry['db-size'] > 0 ) {
			return true;
		}
		return [] === $jobdata || 'finished' === ( $jobdata['jobstatus'] ?? '' );
	}

	/**
	 * 資料庫備份完成的時間：本機檔案還在就用檔案的修改時間，不然用備份開始時間（保守）。
	 *
	 * @param array<string, mixed> $entry 備份紀錄（含 _time）。
	 */
	public static function db_completed_at( array $entry ): int {
		$start = (int) ( $entry['_time'] ?? 0 );
		$file  = $entry['db'] ?? '';
		if ( is_array( $file ) ) {
			$file = reset( $file );
		}
		$dir = self::backup_dir();
		if ( is_string( $file ) && '' !== $file && '' !== $dir && false === strpos( $file, '/' ) && false === strpos( $file, '\\' ) ) {
			$path = $dir . '/' . $file;
			if ( is_file( $path ) ) {
				$mtime = (int) filemtime( $path );
				if ( $mtime >= $start ) {
					return $mtime;
				}
			}
		}
		return $start;
	}

	/**
	 * 備份內容（中文清單）。純函式。
	 *
	 * @param array<string, mixed> $entry 備份紀錄。
	 * @return string[]
	 */
	public static function contents( array $entry ): array {
		$out = [];
		foreach ( self::ENTITIES as $key => $label ) {
			if ( ! empty( $entry[ $key ] ) ) {
				$out[] = $label;
			}
		}
		return $out;
	}

	/**
	 * 備份大小（位元組；各部分的 *-size 加總）。純函式。
	 *
	 * @param array<string, mixed> $entry 備份紀錄。
	 */
	public static function size( array $entry ): int {
		$total = 0;
		foreach ( $entry as $key => $value ) {
			if ( is_string( $key ) && '-size' === substr( $key, -5 ) && is_numeric( $value ) ) {
				$total += (int) $value;
			}
		}
		return $total;
	}

	/**
	 * 遠端儲存的類型名稱（只有名稱，不給設定）。none、空白＝只存本機。純函式（名稱表可傳入）。
	 *
	 * @param mixed                 $services 服務代稱（字串或陣列）。
	 * @param array<string, string> $labels   代稱 => 名稱（預設讀 UpdraftPlus 的 backup_methods）。
	 * @return string[]
	 */
	public static function storage_labels( $services, ?array $labels = null ): array {
		if ( null === $labels ) {
			$up     = self::plugin();
			$labels = null !== $up && isset( $up->backup_methods ) && is_array( $up->backup_methods ) ? $up->backup_methods : [];
		}
		$out = [];
		foreach ( (array) $services as $service ) {
			if ( ! is_string( $service ) || '' === $service || 'none' === $service ) {
				continue;
			}
			$name = isset( $labels[ $service ] ) ? (string) $labels[ $service ] : ( 'remotesend' === $service ? __( '傳到另一個網站', 'ys-mcp' ) : $service );
			$out[ $name ] = true;
		}
		return array_keys( $out );
	}

	/** 資料庫保留份數少於這個數字時，設定頁警告。 */
	public const RETAIN_WARN_BELOW = 3;

	/**
	 * UpdraftPlus 的資料庫備份保留份數（updraft_retain_db；沒設定時跟檔案的份數 updraft_retain 一樣，預設 2）。
	 * 讀法跟 UpdraftPlus 剪除舊備份時一樣；不是數字時它當 1。
	 */
	public static function db_retain(): int {
		$get   = static function ( string $name, $default ) {
			if ( class_exists( 'UpdraftPlus_Options' ) && method_exists( 'UpdraftPlus_Options', 'get_updraft_option' ) ) {
				return \UpdraftPlus_Options::get_updraft_option( $name, $default );
			}
			return get_option( $name, $default );
		};
		$files = $get( 'updraft_retain', 2 );
		$files = is_numeric( $files ) ? (int) $files : 1;
		$db    = $get( 'updraft_retain_db', $files );
		return is_numeric( $db ) ? (int) $db : 1;
	}

	/**
	 * 設定頁的警告：資料庫保留份數少於 3 份時，提醒執行前備份也算進份數、會把較舊的好備份輪替掉（3 份以上回空字串）。純函式。
	 *
	 * @param int $retain 資料庫保留份數。
	 */
	public static function retain_notice( int $retain ): string {
		if ( $retain >= self::RETAIN_WARN_BELOW ) {
			return '';
		}
		return sprintf( /* translators: 1: 目前的份數 2: 建議的最少份數 */ __( 'UpdraftPlus 的資料庫備份保留份數只有 %1$s 份。AI 的執行前備份也算進保留份數，做幾次就會把較舊的備份（包括排程或手動做的好備份）輪替掉。建議到 UpdraftPlus 設定把資料庫備份的保留份數調高（至少 %2$s 份）。', 'ys-mcp' ), $retain, self::RETAIN_WARN_BELOW );
	}

	/** 目前設定的遠端儲存（名稱）。 */
	public static function configured_storage(): array {
		return self::storage_labels( get_option( 'updraft_service', [] ) );
	}

	/**
	 * 正在跑（還沒結束）的 UpdraftPlus 工作：工作資料還在、狀態不是 finished、一小時內有活動。
	 *
	 * @return array<int, array{nonce: string, status: string, started: int, type: string}>
	 */
	public static function running_jobs(): array {
		global $wpdb;
		$like = $wpdb->esc_like( 'updraft_jobdata_' ) . '%';
		$prev = $wpdb->suppress_errors( true );
		if ( is_multisite() ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key AS k, meta_value AS v FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s AND site_id = %d LIMIT 50", $like, get_current_network_id() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name AS k, option_value AS v FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 50", $like ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$wpdb->suppress_errors( $prev );
		$out = [];
		foreach ( (array) $rows as $row ) {
			$nonce = substr( (string) $row['k'], strlen( 'updraft_jobdata_' ) );
			$data  = maybe_unserialize( (string) $row['v'] );
			if ( ! preg_match( self::NONCE_PATTERN, $nonce ) || ! is_array( $data ) ) {
				continue;
			}
			$status = (string) ( $data['jobstatus'] ?? '' );
			if ( 'finished' === $status || 'backup' !== ( $data['job_type'] ?? 'backup' ) ) {
				continue;
			}
			$started = (int) ( $data['backup_time'] ?? 0 );
			$runs    = is_array( $data['runs_started'] ?? null ) ? $data['runs_started'] : [];
			$last    = [] !== $runs ? (int) max( array_map( 'intval', $runs ) ) : $started;
			if ( $last > 0 && $last < time() - HOUR_IN_SECONDS ) {
				continue; // 一小時沒有動靜：多半是中斷留下的工作資料，不算在跑。
			}
			$files = ( $data['backup_files'] ?? 'no' ) !== 'no';
			$db    = ( $data['backup_database'] ?? 'no' ) !== 'no';
			$out[] = [
				'nonce'   => $nonce,
				'status'  => $status,
				'started' => $started,
				'type'    => $files && $db ? 'files+database' : ( $db ? 'database' : 'files' ),
			];
		}
		return $out;
	}

	/**
	 * UpdraftPlus 工作狀態的說法（1.8.0 起跟著目前語言）。
	 *
	 * @param string $status jobstatus。
	 */
	public static function status_label( string $status ): string {
		$map = [
			'begun'             => __( '開始', 'ys-mcp' ),
			'dbcreating'        => __( '正在匯出資料庫', 'ys-mcp' ),
			'dbcreated'         => __( '資料庫匯出完成', 'ys-mcp' ),
			'filescreating'     => __( '正在壓縮檔案', 'ys-mcp' ),
			'filescreated'      => __( '檔案壓縮完成', 'ys-mcp' ),
			'clouduploading'    => __( '正在上傳到遠端儲存', 'ys-mcp' ),
			'pruning'           => __( '清理舊備份', 'ys-mcp' ),
			'resumingforerrors' => __( '重試中（上次有錯誤）', 'ys-mcp' ),
			'finished'          => __( '完成', 'ys-mcp' ),
		];
		foreach ( $map as $prefix => $label ) {
			if ( 0 === strpos( $status, $prefix ) ) {
				return $label;
			}
		}
		return '' === $status ? __( '準備中', 'ys-mcp' ) : __( '進行中', 'ys-mcp' );
	}

	/**
	 * UpdraftPlus 這次執行記下的第一個錯誤（level=error），清掉路徑與 nonce。沒有回空字串。
	 *
	 * @param string $nonce 這次的 nonce（訊息裡出現就換成工作 ID）。
	 */
	public static function last_error( string $nonce = '' ): string {
		$up = self::plugin();
		if ( null === $up || ! isset( $up->errors ) || ! is_array( $up->errors ) ) {
			return '';
		}
		foreach ( $up->errors as $error ) {
			$level   = is_array( $error ) ? (string) ( $error['level'] ?? 'error' ) : 'error';
			$message = is_array( $error ) ? (string) ( $error['message'] ?? '' ) : ( is_string( $error ) ? $error : '' );
			if ( 'error' === $level && '' !== trim( $message ) ) {
				return self::clean( $message, $nonce );
			}
		}
		return '';
	}

	/**
	 * 給人與 AI 看的訊息：去路徑、去 nonce。
	 *
	 * @param string $message 原文。
	 * @param string $nonce   nonce（出現就換成工作 ID）。
	 */
	public static function clean( string $message, string $nonce = '' ): string {
		if ( '' !== $nonce ) {
			$message = str_replace( $nonce, self::public_id( $nonce ), $message );
		}
		return YSErrorSanitizer::clean( $message );
	}
}
