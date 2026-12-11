<?php
/**
 * YS MCP 1.1.0 自我測試（B 件）：UpdraftPlus 備份整合。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-110b.php --user=<管理員>
 * 站上要裝好並啟用 UpdraftPlus（免費版即可，遠端儲存不設）；沒有 UpdraftPlus 時只跑不需要它的測項，其他記 SKIP。
 * 涵蓋：
 * 1 設定：三個新鍵的預設值與清理範圍（存在 ys_mcp_settings，不寫 wp_options）。
 * 2 資料表版本 9：approvals 的 backup_state、backup_job、backup_note、backup_at。
 * 3 純函式：要不要備份、核准單預覽文字（含沒有 UpdraftPlus 時）、工作 ID、備份內容／大小／遠端名稱、資料庫備份好了沒。
 * 4 工具包：三個工具、風險、預設模式（backup-db 預設要核准但可以改自動）、說明寫不提供還原／刪除／改設定；initialize 指引。
 * 5 工具：backup-db 回工作 ID、背景工作跑完 done、job-status、status 不洩漏 nonce／檔名／路徑；已有資料庫備份在跑時拒絕。
 * 6 工作的時間判斷：排隊超過寬限時間（備份逾時，至少 5 分鐘）、執行超過逾時都標失敗並寫原因。
 * 7 破壞性流程（引用時間 0）：建單 required＋預覽文字 → 核准就派工 → 重送時還在跑回 approval_backup_running、核准單不消耗、沒執行
 *   → 工作跑完 → 重送才執行，稽核寫工作 ID。
 * 8 10 分鐘內第二次：引用剛才那次、核准單寫明、不派新工作，重送直接執行。
 * 9 備份失敗（備份目錄不可寫）：核准單標 failed 寫原因、重送回 approval_backup_failed、沒執行；列表出「重試備份」；
 *   修好後重試 → 跑完 → 重送才執行。
 * 10 設定關閉：破壞性工具的核准單寫「這是破壞性操作，建議先備份資料庫。」、不備份。
 * V 版本 1.1.0、CHANGELOG 最上面是 1.1.0、guides/updraftplus.md。
 * 自建資料一律 ysmcp03-110b 前綴（文章、代理）；設定表的三個新鍵與 approval_ttl_hours 先備份原始列，結束逐列還原。
 * 這個測試觸發的 UpdraftPlus 備份，結束時連檔案、備份紀錄、工作資料一起刪掉。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Approvals\YSPreBackup;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Server\YSMcpServer;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftEnv;
use YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftJobs;
use YangSheep\MCP\Tools\YSAbilityPolicy;

global $wpdb;

$u_fail  = 0;
$u_pass  = 0;
$u_skip  = 0;
$u_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$u_fail, &$u_pass ): void {
	if ( $ok ) {
		++$u_pass;
		echo "PASS  {$label}\n";
	} else {
		++$u_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$u_try = static function ( string $label, callable $fn ) use ( $u_check ): void {
	try {
		$r = $fn();
		$u_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$u_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$u_skipped = static function ( string $label, string $why ) use ( &$u_skip ): void {
	++$u_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$u_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$u_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

$u_admin = get_current_user_id();
if ( ! user_can( $u_admin, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

$u_settings = YSTableMaker::table( 'settings' );
$u_keys     = [ 'updraft_pre_backup', 'updraft_reuse_minutes', 'updraft_backup_timeout_minutes', 'approval_ttl_hours' ];
$u_backup   = [];
foreach ( $u_keys as $u_k ) {
	$u_backup[ $u_k ] = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$u_settings} WHERE setting_key = %s", $u_k ), ARRAY_A ); // phpcs:ignore WordPress.DB
}
$u_class_ok = class_exists( YSPreBackup::class ) && class_exists( YSUpdraftJobs::class ) && class_exists( YSUpdraftEnv::class );
$u_active   = $u_class_ok && YSUpdraftEnv::active();
$u_jobs     = []; // 這個測試派的工作 ID（結束時刪掉備份）。
$u_posts    = [];
$u_agent    = 0;
// 重送時不等（測試自己決定什麼時候跑工作）；不叫 WP-Cron（工作由測試在本行程跑）。
add_filter( 'ys_mcp_pre_backup_wait_seconds', static fn() => 0 );
add_filter( 'ys_mcp_updraft_spawn_cron', '__return_false' );

$u_wait_job = static function ( string $id, int $timeout = 600 ) use ( &$u_jobs ): ?array {
	$u_jobs[ $id ] = true;
	YSUpdraftJobs::run( $id ); // 排隊中就在這裡跑；系統排程先拿走時這裡不做事，下面等它。
	$end = time() + $timeout;
	do {
		$rec = YSUpdraftJobs::refresh( $id );
		if ( null === $rec || ! in_array( $rec['state'], [ YSUpdraftJobs::STATE_QUEUED, YSUpdraftJobs::STATE_RUNNING ], true ) ) {
			return $rec;
		}
		sleep( 3 );
	} while ( time() < $end );
	return YSUpdraftJobs::find( $id );
};
$u_rpc = static function ( int $rpc, string $tool, array $args ): array {
	$res = YSToolCaller::call( $rpc, [ 'name' => $tool, 'arguments' => $args ] );
	$r   = (array) ( $res['result'] ?? [] );
	return [
		'error' => true === ( $r['isError'] ?? null ),
		'text'  => (string) ( $r['content'][0]['text'] ?? '' ),
		'sc'    => is_array( $r['structuredContent'] ?? null ) ? $r['structuredContent'] : null,
	];
};
$u_mkpost = static function ( string $title ) use ( &$u_posts ): int {
	$id = wp_insert_post( [ 'post_title' => $title, 'post_status' => 'draft', 'post_type' => 'post', 'post_content' => 'ysmcp03-110b' ], true );
	if ( is_wp_error( $id ) ) {
		return 0;
	}
	$u_posts[] = (int) $id;
	return (int) $id;
};
$u_audit_msg = static function ( int $approval_id ) use ( $wpdb ): string {
	$t = YSTableMaker::table( 'audit' );
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT message FROM {$t} WHERE approval_id = %d AND result = %s ORDER BY id DESC LIMIT 1", $approval_id, 'success' ) ); // phpcs:ignore WordPress.DB
};

try {
	/* ───── 1 設定 ───── */
	$u_try(
		'[1] 設定預設值：updraft_pre_backup=1、updraft_reuse_minutes=10、updraft_backup_timeout_minutes=30',
		static function () use ( $u_json ) {
			$d = YSSettings::DEFAULTS;
			return 1 === ( $d['updraft_pre_backup'] ?? null ) && 10 === ( $d['updraft_reuse_minutes'] ?? null ) && 30 === ( $d['updraft_backup_timeout_minutes'] ?? null )
				? true : $u_json( array_intersect_key( $d, array_flip( [ 'updraft_pre_backup', 'updraft_reuse_minutes', 'updraft_backup_timeout_minutes' ] ) ) );
		}
	);
	$u_try(
		'[1] 清理：開關 0/1、引用時間 0～1440、逾時 5～240；不是數字時回預設',
		static function () use ( $u_json ) {
			$got = [
				YSSettings::sanitize( 'updraft_pre_backup', '7' ),
				YSSettings::sanitize( 'updraft_pre_backup', 0 ),
				YSSettings::sanitize( 'updraft_reuse_minutes', -3 ),
				YSSettings::sanitize( 'updraft_reuse_minutes', 99999 ),
				YSSettings::sanitize( 'updraft_reuse_minutes', 'abc' ),
				YSSettings::sanitize( 'updraft_backup_timeout_minutes', 1 ),
				YSSettings::sanitize( 'updraft_backup_timeout_minutes', 999 ),
			];
			return [ 1, 0, 0, 1440, 10, 5, 240 ] === $got ? true : $u_json( $got );
		}
	);
	$u_try(
		'[1] 存進 ys_mcp_settings，wp_options 沒有 updraft_pre_backup 之類的列',
		static function () use ( $wpdb, $u_settings ) {
			YSSettings::set( 'updraft_reuse_minutes', 12 );
			$row = $wpdb->get_var( $wpdb->prepare( "SELECT setting_value FROM {$u_settings} WHERE setting_key = %s", 'updraft_reuse_minutes' ) ); // phpcs:ignore WordPress.DB
			$opt = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%updraft_pre_backup%' OR option_name LIKE '%updraft_reuse_minutes%' OR option_name LIKE 'ys_mcp_%'" ); // phpcs:ignore WordPress.DB
			return '12' === (string) $row && 12 === (int) YSSettings::get( 'updraft_reuse_minutes' ) && 0 === $opt ? true : "row={$row} opt={$opt}";
		}
	);

	/* ───── 2 資料表 ───── */
	$u_try(
		'[2] 資料表版本 9 以上（1.4.0 加 jobs 表升到 10），approvals 有 backup_state、backup_job、backup_note、backup_at',
		static function () use ( $wpdb ) {
			$cols = $wpdb->get_col( 'SHOW COLUMNS FROM ' . YSTableMaker::table( 'approvals' ) ); // phpcs:ignore WordPress.DB
			$miss = array_diff( [ 'backup_state', 'backup_job', 'backup_note', 'backup_at' ], (array) $cols );
			return (int) YSTableMaker::DB_VERSION >= 9 && YSTableMaker::DB_VERSION === YSTableMaker::stored_version() && [] === $miss ? true : 'version=' . YSTableMaker::DB_VERSION . '/' . YSTableMaker::stored_version() . ' miss=' . implode( ',', $miss );
		}
	);

	/* ───── 3 純函式 ───── */
	$u_try(
		'[3] needs()：破壞性或永遠要核准，而且設定開、UpdraftPlus 啟用才備份',
		static function () use ( $u_class_ok ) {
			if ( ! $u_class_ok ) {
				return 'YSPreBackup 不存在';
			}
			$d = YSAbilityPolicy::RISK_DESTRUCTIVE;
			$w = YSAbilityPolicy::RISK_WRITE;
			return YSPreBackup::needs( $d, false, true, true ) && YSPreBackup::needs( $w, true, true, true ) && ! YSPreBackup::needs( $w, false, true, true )
				&& ! YSPreBackup::needs( $d, false, false, true ) && ! YSPreBackup::needs( $d, false, true, false ) && ! YSPreBackup::needs( YSAbilityPolicy::RISK_READ, false, true, true ) ? true : 'truth table';
		}
	);
	$u_try(
		'[3] 預覽文字：會備份＝「核准後會先備份資料庫（UpdraftPlus），完成後才執行。」；沒有 UpdraftPlus 或設定關＝「這是破壞性操作，建議先備份資料庫。」；寫入＝空',
		static function () use ( $u_class_ok, $u_json ) {
			if ( ! $u_class_ok ) {
				return 'YSPreBackup 不存在';
			}
			$d   = YSAbilityPolicy::RISK_DESTRUCTIVE;
			$got = [
				YSPreBackup::preview_note( $d, false, true, true ),
				YSPreBackup::preview_note( $d, false, true, false ),
				YSPreBackup::preview_note( $d, false, false, true ),
				YSPreBackup::preview_note( YSAbilityPolicy::RISK_WRITE, false, true, true ),
			];
			return [ '核准後會先備份資料庫（UpdraftPlus），完成後才執行。', '這是破壞性操作，建議先備份資料庫。', '這是破壞性操作，建議先備份資料庫。', '' ] === $got ? true : $u_json( $got );
		}
	);
	$u_try(
		'[3] 預覽加在第一列（黃色），工具沒有預覽也補一份；不加成「要注意」',
		static function () use ( $u_json ) {
			if ( ! method_exists( YSApprovalPreview::class, 'with_backup_note' ) ) {
				return 'with_backup_note 不存在';
			}
			$a = YSApprovalPreview::with_backup_note( null, YSPreBackup::NOTE_WILL_BACKUP );
			$b = YSApprovalPreview::with_backup_note( [ 'summary' => 's', 'rows' => [ [ 'label' => 'x', 'value' => 'y', 'tone' => 'normal' ] ], 'warnings' => [], 'error' => '', 'notes' => [] ], YSPreBackup::NOTE_SUGGEST );
			$c = YSApprovalPreview::with_backup_note( null, '' );
			$ok = is_array( $a ) && '資料庫備份' === $a['rows'][0]['label'] && 'warning' === $a['rows'][0]['tone'] && YSPreBackup::NOTE_WILL_BACKUP === $a['rows'][0]['value']
				&& YSPreBackup::NOTE_SUGGEST === $b['rows'][0]['value'] && 'x' === $b['rows'][1]['label'] && null === $c && ! YSApprovalPreview::is_alert( $b );
			return $ok ? true : $u_json( [ $a, $b, $c ] );
		}
	);
	$u_try(
		'[3] 工作 ID：ud-＋16 個十六進位、同一個 nonce 一樣、不含 nonce；nonce 是 12 個十六進位',
		static function () use ( $u_class_ok ) {
			if ( ! $u_class_ok ) {
				return 'YSUpdraftEnv 不存在';
			}
			$n  = YSUpdraftEnv::new_nonce();
			$id = YSUpdraftEnv::public_id( $n );
			return 1 === preg_match( '/^[0-9a-f]{12}$/', $n ) && 1 === preg_match( '/^ud-[0-9a-f]{16}$/', $id ) && YSUpdraftEnv::public_id( $n ) === $id && false === strpos( $id, $n ) && YSUpdraftEnv::public_id( 'abcdefabcdef' ) !== $id ? true : "{$n} {$id}";
		}
	);
	$u_try(
		'[3] 備份紀錄的整理：內容中文、大小加總、遠端只給名稱（none＝只存本機）、資料庫好了沒',
		static function () use ( $u_class_ok, $u_json ) {
			if ( ! $u_class_ok ) {
				return 'YSUpdraftEnv 不存在';
			}
			$e = [ 'db' => 'x-db.gz', 'db-size' => 100, 'plugins' => [ 'p.zip' ], 'plugins-size' => 50, 'nonce' => 'abcdefabcdef', 'service' => [ 'none', 's3' ] ];
			$ok = [ '資料庫', '外掛' ] === YSUpdraftEnv::contents( $e ) && 150 === YSUpdraftEnv::size( $e )
				&& [ 'Amazon S3' ] === YSUpdraftEnv::storage_labels( $e['service'], [ 's3' => 'Amazon S3' ] ) && [] === YSUpdraftEnv::storage_labels( 'none', [] )
				&& YSUpdraftEnv::db_ready( $e, [] ) && ! YSUpdraftEnv::db_ready( [ 'db' => 'x' ], [ 'jobstatus' => 'dbcreating' ] ) && YSUpdraftEnv::db_ready( [ 'db' => 'x' ], [ 'jobstatus' => 'finished' ] )
				&& ! YSUpdraftEnv::db_ready( [ 'plugins' => 'x' ], [] ) && ! YSUpdraftEnv::db_ready( null, [] );
			return $ok ? true : $u_json( [ YSUpdraftEnv::contents( $e ), YSUpdraftEnv::size( $e ) ] );
		}
	);

	/* ───── V 版本與文件 ───── */
	$u_try(
		'[V] 版本不早於 1.1.0（外掛標頭、常數、README 一致）、CHANGELOG 最上面是目前版本且有 1.1.0 段、guides/updraftplus.md 寫明不提供還原與刪除',
		static function () use ( $u_read ) {
			$main   = $u_read( 'ys-mcp.php' );
			$readme = $u_read( 'README.md' );
			$log    = $u_read( 'CHANGELOG.md' );
			$guide  = $u_read( 'guides/updraftplus.md' );
			preg_match( '/^## (\S+)/m', $log, $m );
			// 1.2.0：功能分支不升版號，最上面可以先有一節「X（未發布）」（X 比目前版本新），這時看下一節。發布時 X 等於版本就不算。
			if ( 1 === preg_match( '/^(\d+(?:\.\d+)*)（未發布）$/u', (string) ( $m[1] ?? '' ), $um ) && version_compare( $um[1], YS_MCP_VERSION, '>' ) ) {
				$m = preg_match_all( '/^## (\S+)/m', $log, $all ) && isset( $all[1][1] ) ? [ 1 => $all[1][1] ] : [];
			}
			$ok = version_compare( YS_MCP_VERSION, '1.1.0', '>=' ) && 1 === preg_match( '/\*\s*Version:\s*' . preg_quote( YS_MCP_VERSION, '/' ) . '\s*$/m', $main ) && false !== strpos( $readme, '版本：' . YS_MCP_VERSION )
				&& 0 === strpos( (string) ( $m[1] ?? '' ), YS_MCP_VERSION . '（' ) && false !== strpos( $log, '## 1.1.0（' ) && false !== strpos( $guide, '不提供' ) && false !== strpos( $guide, '還原' ) && false !== strpos( $guide, '刪除備份' )
				&& false !== strpos( $readme, 'updraftplus' );
			return $ok ? true : 'version=' . YS_MCP_VERSION . ' changelog=' . ( $m[1] ?? '' );
		}
	);

	if ( ! $u_active ) {
		$u_skipped( '[4]～[10] UpdraftPlus 相關測項', $u_class_ok ? '站上沒有啟用 UpdraftPlus' : '新類別不存在（還沒實作）' );
		if ( ! $u_class_ok ) {
			$u_check( '[4] updraftplus 工具包存在', false, '類別不存在' );
		}
	} else {
		/* ───── 4 工具包 ───── */
		$u_try(
			'[4] 工具包：status／job-status 唯讀、backup-db 寫入；三個都要 manage_options；backup-db 預設要核准、可以存成自動、不是永遠要核准',
			static function () use ( $u_json ) {
				$s = wp_get_ability( 'ys-mcp/updraftplus-status' );
				$b = wp_get_ability( 'ys-mcp/updraftplus-backup-db' );
				$j = wp_get_ability( 'ys-mcp/updraftplus-job-status' );
				if ( ! $s || ! $b || ! $j ) {
					return 'ability 沒註冊';
				}
				$ok = YSAbilityPolicy::RISK_READ === YSAbilityPolicy::risk( $s ) && YSAbilityPolicy::RISK_WRITE === YSAbilityPolicy::risk( $b ) && YSAbilityPolicy::RISK_READ === YSAbilityPolicy::risk( $j )
					&& 'manage_options' === $s->get_meta_item( 'ys_capability' ) && 'manage_options' === $b->get_meta_item( 'ys_capability' ) && 'manage_options' === $j->get_meta_item( 'ys_capability' )
					&& YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::default_mode_for( $b ) && YSAbilityPolicy::MODE_AUTO === YSAbilityPolicy::default_mode_for( $s )
					&& YSAbilityPolicy::MODE_AUTO === YSAbilityPolicy::sanitize_mode( 'ys-mcp/updraftplus-backup-db', 'auto' ) && ! YSAbilityPolicy::is_always_approval( $b );
				return $ok ? true : $u_json( [ YSAbilityPolicy::risk( $b ), YSAbilityPolicy::default_mode_for( $b ) ] );
			}
		);
		$u_try(
			'[4] 說明寫不提供還原、刪除備份、改設定；沒有 restore／delete 之類的工具',
			static function () {
				$names = array_map( static fn( $a ) => $a->get_name(), wp_get_abilities() );
				$bad   = array_filter( $names, static fn( $n ) => 0 === strpos( $n, 'ys-mcp/updraftplus-' ) && ! in_array( $n, [ 'ys-mcp/updraftplus-status', 'ys-mcp/updraftplus-backup-db', 'ys-mcp/updraftplus-job-status' ], true ) );
				$desc  = wp_get_ability( 'ys-mcp/updraftplus-status' )->get_description();
				return [] === $bad && false !== strpos( $desc, '不提供還原、刪除備份或改設定' ) ? true : implode( ',', $bad ) . ' ' . $desc;
			}
		);
		$u_try(
			'[4] initialize 指引提到 ys-mcp__updraftplus-backup-db',
			static function () {
				$m = new \ReflectionMethod( YSMcpServer::class, 'backup_instructions' );
				$m->setAccessible( true );
				$t = (string) $m->invoke( null );
				return false !== strpos( $t, 'ys-mcp__updraftplus-backup-db' ) && false !== strpos( $t, '破壞性' ) ? true : $t;
			}
		);

		// 代理：綁目前的管理員；post-trash 要核准、UpdraftPlus 三個自動。
		$u_made = YSAgentRepository::create( [ 'name' => 'ysmcp03-110b-agent', 'user_id' => $u_admin ], $u_admin );
		if ( is_wp_error( $u_made ) ) {
			$u_check( '[5] 建立測試代理', false, $u_made->get_error_message() );
		} else {
			$u_agent = (int) $u_made[0];
			YSGrantRepository::replace(
				$u_agent,
				[
					'ys-mcp/post-trash'             => 'approval',
					'ys-mcp/updraftplus-status'     => 'auto',
					'ys-mcp/updraftplus-backup-db'  => 'auto',
					'ys-mcp/updraftplus-job-status' => 'auto',
				]
			);
			YSRequestContext::set( YSAgentRepository::find( $u_agent ), '127.0.0.1' );
			YSSettings::set( 'updraft_pre_backup', 1 );
			YSSettings::set( 'updraft_reuse_minutes', 0 );
			YSSettings::set( 'updraft_backup_timeout_minutes', 30 );
			YSSettings::set( 'approval_ttl_hours', 24 );

			/* ───── 5 工具 ───── */
			$u_job1 = '';
			$u_try(
				'[5] backup-db 回 job_id（ud-…）、state=queued；背景工作跑完是 done，job-status 回 done 與資料庫大小',
				static function () use ( $u_rpc, $u_wait_job, &$u_job1, $u_json ) {
					$r = $u_rpc( 1101, 'ys-mcp__updraftplus-backup-db', [ 'nocloud' => true, 'label' => 'ysmcp03-110b' ] );
					$id = (string) ( $r['sc']['job_id'] ?? '' );
					if ( $r['error'] || ! preg_match( '/^ud-[0-9a-f]{16}$/', $id ) || 'queued' !== ( $r['sc']['state'] ?? '' ) ) {
						return $u_json( $r );
					}
					$u_job1 = $id;
					$rec    = $u_wait_job( $id );
					$s      = $u_rpc( 1102, 'ys-mcp__updraftplus-job-status', [ 'job_id' => $id ] );
					$ok     = null !== $rec && 'done' === $rec['state'] && ! $s['error'] && 'done' === ( $s['sc']['state'] ?? '' ) && '' !== (string) ( $s['sc']['database_size'] ?? '' );
					return $ok ? true : $u_json( [ $rec['state'] ?? null, $rec['error'] ?? null, $s ] );
				}
			);
			$u_try(
				'[5] status：最近備份有這次（工作 ID、內容含資料庫、只存本機、YS MCP 觸發）；回傳不含 nonce、檔名、備份目錄',
				static function () use ( $u_rpc, &$u_job1, $u_json ) {
					$r   = $u_rpc( 1103, 'ys-mcp__updraftplus-status', [ 'limit' => 5 ] );
					$row = null;
					foreach ( (array) ( $r['sc']['recent'] ?? [] ) as $x ) {
						if ( ( $x['job_id'] ?? '' ) === $u_job1 ) {
							$row = $x;
						}
					}
					$rec  = YSUpdraftJobs::find( $u_job1 );
					$text = $r['text'];
					$leak = ( null !== $rec && false !== strpos( $text, (string) $rec['nonce'] ) ) || false !== strpos( $text, '.gz' ) || false !== strpos( $text, YSUpdraftEnv::backup_dir() ) || false !== strpos( $text, 'backup_20' );
					$ok   = ! $r['error'] && null !== $row && in_array( '資料庫', (array) $row['contents'], true ) && [ '只存本機' ] === $row['stored_in'] && 'YS MCP' === $row['triggered_by'] && ! $leak;
					return $ok ? true : $u_json( [ 'row' => $row, 'leak' => $leak ] );
				}
			);
			$u_try(
				'[5] job-status 格式不對回錯誤；找不到回 not_found',
				static function () use ( $u_rpc, $u_json ) {
					$a = $u_rpc( 1104, 'ys-mcp__updraftplus-job-status', [ 'job_id' => 'ud-0000000000000000' ] );
					return $a['error'] && 'ys_mcp_not_found' === ( $a['sc']['code'] ?? '' ) ? true : $u_json( $a );
				}
			);
			$u_try(
				'[5] 已有資料庫備份在跑（UpdraftPlus 的工作資料）時 backup-db 拒絕，並給那個工作 ID',
				static function () use ( $u_rpc, $u_json ) {
					$fake = 'fedcba987654';
					update_site_option( 'updraft_jobdata_' . $fake, [ 'jobstatus' => 'dbcreating', 'job_type' => 'backup', 'backup_time' => time(), 'backup_database' => [ 'wp' => 'begun' ], 'backup_files' => 'no' ] );
					try {
						$r = $u_rpc( 1105, 'ys-mcp__updraftplus-backup-db', [ 'nocloud' => true ] );
					} finally {
						delete_site_option( 'updraft_jobdata_' . $fake );
					}
					return $r['error'] && 'ys_mcp_updraft_busy' === ( $r['sc']['code'] ?? '' ) && false !== strpos( $r['text'], YSUpdraftEnv::public_id( $fake ) ) && false === strpos( $r['text'], $fake ) ? true : $u_json( $r );
				}
			);

			/* ───── 6 時間判斷 ───── */
			$u_try(
				'[6] 排隊超過寬限時間（備份逾時，至少 5 分鐘）→ failed（寫排程原因與分鐘數）；執行超過逾時 → failed（寫逾時）',
				static function () use ( &$u_jobs, $u_json ) {
					$n1    = YSUpdraftEnv::new_nonce();
					$n2    = YSUpdraftEnv::new_nonce();
					$i1    = YSUpdraftEnv::public_id( $n1 );
					$i2    = YSUpdraftEnv::public_id( $n2 );
					$grace = YSUpdraftJobs::start_grace();
					$base  = [ 'nocloud' => true, 'label' => 'x', 'source' => 'tool', 'approval_id' => 0, 'finished_at' => 0, 'db_ready_at' => 0, 'db_size' => 0, 'error' => '' ];
					YSCacheStore::set( YSUpdraftJobs::KEY_PREFIX . $i1, $base + [ 'id' => $i1, 'nonce' => $n1, 'state' => 'queued', 'created_at' => time() - $grace - 100, 'started_at' => 0 ], 3600 );
					YSCacheStore::set( YSUpdraftJobs::KEY_PREFIX . $i2, $base + [ 'id' => $i2, 'nonce' => $n2, 'state' => 'running', 'created_at' => time() - 3000, 'started_at' => time() - 31 * 60 ], 3600 );
					$u_jobs[ $i1 ] = true;
					$u_jobs[ $i2 ] = true;
					$a = YSUpdraftJobs::refresh( $i1 );
					$b = YSUpdraftJobs::refresh( $i2 );
					$ok = 'failed' === ( $a['state'] ?? '' ) && false !== strpos( (string) $a['error'], (int) floor( $grace / 60 ) . ' 分鐘' ) && 'failed' === ( $b['state'] ?? '' ) && false !== strpos( (string) $b['error'], '逾時' );
					return $ok ? true : $u_json( [ $a, $b ] );
				}
			);

			/* ───── 7 破壞性流程 ───── */
			$u_p1 = $u_mkpost( 'ysmcp03-110b 刪除測試一' );
			$u_t1 = 0;
			$u_j7 = '';
			$u_try(
				'[7] 開單：backup_state=required、預覽第一列寫「核准後會先備份資料庫（UpdraftPlus），完成後才執行。」、回覆提醒會先備份',
				static function () use ( $u_rpc, $u_p1, &$u_t1, $u_json ) {
					$r     = $u_rpc( 1201, 'ys-mcp__post-trash', [ 'post_id' => $u_p1 ] );
					$u_t1  = (int) ( $r['sc']['approval_id'] ?? 0 );
					$row   = $u_t1 > 0 ? YSApprovalRepository::find( $u_t1 ) : null;
					$prev  = null !== $row ? YSApprovalPreview::decode( (string) $row['human_preview'] ) : null;
					$ok    = $r['error'] && 'approval_required' === ( $r['sc']['code'] ?? '' ) && null !== $row && 'required' === $row['backup_state']
						&& is_array( $prev ) && '資料庫備份' === ( $prev['rows'][0]['label'] ?? '' ) && YSPreBackup::NOTE_WILL_BACKUP === ( $prev['rows'][0]['value'] ?? '' )
						&& false !== strpos( $r['text'], 'UpdraftPlus' );
					return $ok ? true : $u_json( [ $r, $row['backup_state'] ?? null, $prev ] );
				}
			);
			$u_try(
				'[7] 核准（引用時間 0）→ 馬上派工：backup_state=running、backup_job 是 ud-…；核准訊息說會先備份',
				static function () use ( &$u_t1, &$u_j7, &$u_jobs, $u_admin, $u_json ) {
					$ok  = YSApprovalRepository::approve( $u_t1, $u_admin, 24 );
					$row = YSApprovalRepository::find( $u_t1 );
					$u_j7 = (string) ( $row['backup_job'] ?? '' );
					if ( '' !== $u_j7 ) {
						$u_jobs[ $u_j7 ] = true;
					}
					$msg = YSPreBackup::approved_message( $u_t1 );
					return $ok && 'running' === $row['backup_state'] && 1 === preg_match( '/^ud-[0-9a-f]{16}$/', $u_j7 ) && false !== strpos( $msg, '先備份資料庫' ) ? true : $u_json( [ $ok, $row['backup_state'] ?? null, $u_j7, $msg ] );
				}
			);
			$u_try(
				'[7] 備份還沒跑完就重送 → approval_backup_running、核准單還是 approved（沒消耗）、文章沒進垃圾桶',
				static function () use ( $u_rpc, $u_p1, &$u_t1, $u_json ) {
					$r   = $u_rpc( 1202, 'ys-mcp__post-trash', [ 'post_id' => $u_p1, '_ys_approval_id' => $u_t1 ] );
					$row = YSApprovalRepository::find( $u_t1 );
					return $r['error'] && 'approval_backup_running' === ( $r['sc']['code'] ?? '' ) && 'approved' === $row['status'] && 'draft' === get_post_status( $u_p1 ) ? true : $u_json( [ $r, $row['status'] ] );
				}
			);
			$u_try(
				'[7] 工作跑完 → 重送就執行（進垃圾桶）、核准單 consumed、backup_state=done；稽核成功那筆寫工作 ID',
				static function () use ( $u_rpc, $u_wait_job, $u_p1, &$u_t1, &$u_j7, $u_audit_msg, $u_json ) {
					$rec = $u_wait_job( $u_j7 );
					if ( null === $rec || 'done' !== $rec['state'] ) {
						return '工作沒完成：' . $u_json( $rec );
					}
					$r   = $u_rpc( 1203, 'ys-mcp__post-trash', [ 'post_id' => $u_p1, '_ys_approval_id' => $u_t1 ] );
					$row = YSApprovalRepository::find( $u_t1 );
					$msg = $u_audit_msg( $u_t1 );
					$ok  = ! $r['error'] && 'trash' === get_post_status( $u_p1 ) && 'consumed' === $row['status'] && 'done' === $row['backup_state'] && false !== strpos( $msg, $u_j7 );
					return $ok ? true : $u_json( [ $r, $row['status'], $row['backup_state'], $msg ] );
				}
			);

			/* ───── 8 10 分鐘內第二次 ───── */
			$u_try(
				'[8] 引用時間 10 分鐘：第二張單核准時引用剛才的備份（reused、寫明引用、同一個工作 ID、沒有派新工作），重送直接執行、稽核寫工作 ID',
				static function () use ( $u_rpc, $u_mkpost, $u_admin, &$u_j7, $u_audit_msg, $u_json, $wpdb ) {
					YSSettings::set( 'updraft_reuse_minutes', 10 );
					$p   = $u_mkpost( 'ysmcp03-110b 刪除測試二' );
					$r   = $u_rpc( 1301, 'ys-mcp__post-trash', [ 'post_id' => $p ] );
					$t   = (int) ( $r['sc']['approval_id'] ?? 0 );
					$cnt = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSCacheStore::table() . ' WHERE cache_key LIKE %s', 'updraft\_job:%' ) ); // phpcs:ignore WordPress.DB
					YSApprovalRepository::approve( $t, $u_admin, 24 );
					$cnt2 = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSCacheStore::table() . ' WHERE cache_key LIKE %s', 'updraft\_job:%' ) ); // phpcs:ignore WordPress.DB
					$row = YSApprovalRepository::find( $t );
					$r2  = $u_rpc( 1302, 'ys-mcp__post-trash', [ 'post_id' => $p, '_ys_approval_id' => $t ] );
					$msg = $u_audit_msg( $t );
					$ok  = 'reused' === $row['backup_state'] && false !== strpos( (string) $row['backup_note'], '引用' ) && false !== strpos( (string) $row['backup_note'], '10 分鐘內不重複備份' )
						&& $row['backup_job'] === $u_j7 && $cnt === $cnt2 && ! $r2['error'] && 'trash' === get_post_status( $p ) && false !== strpos( $msg, $u_j7 );
					return $ok ? true : $u_json( [ $row['backup_state'], $row['backup_job'], $u_j7, $row['backup_note'], $cnt, $cnt2, $r2, $msg ] );
				}
			);

			/* ───── 9 備份失敗 ───── */
			$u_dir = YSUpdraftEnv::backup_dir();
			$u_try(
				'[9] 備份目錄不可寫：核准後工作失敗、核准單 failed 寫原因；重送回 approval_backup_failed、沒執行、核准單沒消耗；列表出「重試備份」',
				static function () use ( $u_rpc, $u_mkpost, $u_admin, $u_wait_job, $u_dir, $u_json ) {
					YSSettings::set( 'updraft_reuse_minutes', 0 );
					$p = $u_mkpost( 'ysmcp03-110b 刪除測試三' );
					$r = $u_rpc( 1401, 'ys-mcp__post-trash', [ 'post_id' => $p ] );
					$t = (int) ( $r['sc']['approval_id'] ?? 0 );
					$GLOBALS['ysmcp03_110b_t9'] = [ $t, $p ];
					$mode = fileperms( $u_dir ) & 0777;
					chmod( $u_dir, 0555 );
					clearstatcache();
					try {
						YSApprovalRepository::approve( $t, $u_admin, 24 );
						$job = (string) YSApprovalRepository::find( $t )['backup_job'];
						$rec = $u_wait_job( $job, 60 );
						$r2  = $u_rpc( 1402, 'ys-mcp__post-trash', [ 'post_id' => $p, '_ys_approval_id' => $t ] );
					} finally {
						chmod( $u_dir, $mode );
						clearstatcache();
					}
					$row  = YSApprovalRepository::find( $t );
					$disp = YSPreBackup::display( $row );
					$ok   = 'failed' === ( $rec['state'] ?? '' ) && false !== strpos( (string) $rec['error'], '不能寫入' ) && 'failed' === $row['backup_state'] && false !== strpos( (string) $row['backup_note'], '不能寫入' )
						&& $r2['error'] && 'approval_backup_failed' === ( $r2['sc']['code'] ?? '' ) && false !== strpos( $r2['text'], '重試備份' ) && 'approved' === $row['status'] && 'draft' === get_post_status( $p )
						&& true === $disp['retry'] && 'danger' === $disp['tone'];
					return $ok ? true : $u_json( [ $rec, $row['backup_state'], $row['backup_note'], $r2, $row['status'], get_post_status( $p ), $disp ] );
				}
			);
			$u_try(
				'[9] 修好後「重試備份」→ running → 工作跑完 → 重送才執行、稽核寫新的工作 ID',
				static function () use ( $u_rpc, $u_wait_job, $u_audit_msg, $u_json ) {
					[ $t, $p ] = $GLOBALS['ysmcp03_110b_t9'] ?? [ 0, 0 ];
					$res = YSPreBackup::retry( $t );
					if ( is_wp_error( $res ) || 'running' !== $res['state'] ) {
						return $u_json( $res );
					}
					$rec = $u_wait_job( $res['job'] );
					$r   = $u_rpc( 1403, 'ys-mcp__post-trash', [ 'post_id' => $p, '_ys_approval_id' => $t ] );
					$msg = $u_audit_msg( $t );
					$ok  = 'done' === ( $rec['state'] ?? '' ) && ! $r['error'] && 'trash' === get_post_status( $p ) && false !== strpos( $msg, $res['job'] );
					return $ok ? true : $u_json( [ $rec, $r, $msg ] );
				}
			);
			$u_try(
				'[9] 不是「已核准、備份失敗」的單不能重試',
				static function () {
					[ $t ] = $GLOBALS['ysmcp03_110b_t9'] ?? [ 0 ];
					$r = YSPreBackup::retry( $t );
					return is_wp_error( $r ) && 'ys_mcp_backup_retry_state' === $r->get_error_code() ? true : 'not error';
				}
			);

			/* ───── 10 設定關閉 ───── */
			$u_try(
				'[10] 設定關閉：破壞性工具的核准單寫「這是破壞性操作，建議先備份資料庫。」、backup_state 是空的、核准不派工',
				static function () use ( $u_rpc, $u_mkpost, $u_admin, $u_json ) {
					YSSettings::set( 'updraft_pre_backup', 0 );
					$p    = $u_mkpost( 'ysmcp03-110b 刪除測試四' );
					$r    = $u_rpc( 1501, 'ys-mcp__post-trash', [ 'post_id' => $p ] );
					$t    = (int) ( $r['sc']['approval_id'] ?? 0 );
					$row  = YSApprovalRepository::find( $t );
					$prev = YSApprovalPreview::decode( (string) $row['human_preview'] );
					YSApprovalRepository::approve( $t, $u_admin, 24 );
					$row2 = YSApprovalRepository::find( $t );
					YSApprovalRepository::reject( $t, $u_admin, 'ysmcp03-110b 測完' );
					$ok   = '' === $row['backup_state'] && YSPreBackup::NOTE_SUGGEST === ( $prev['rows'][0]['value'] ?? '' ) && '' === $row2['backup_state'] && '' === $row2['backup_job'];
					return $ok ? true : $u_json( [ $row['backup_state'], $prev, $row2['backup_state'] ] );
				}
			);
		}
	}
} finally {
	/* ───── 清理 ───── */
	YSRequestContext::clear();
	// 這個測試派的工作：刪 UpdraftPlus 的備份檔、備份紀錄、工作資料、記錄檔，再刪工作紀錄。
	$u_dir     = $u_class_ok && YSUpdraftEnv::active() ? YSUpdraftEnv::backup_dir() : '';
	$u_history = get_option( 'updraft_backup_history', [] );
	$u_changed = false;
	foreach ( array_keys( $u_jobs ) as $u_id ) {
		$u_rec = $u_class_ok ? YSUpdraftJobs::find( (string) $u_id ) : null;
		if ( null !== $u_rec ) {
			$u_nonce = (string) $u_rec['nonce'];
			if ( '' !== $u_dir && preg_match( '/^[0-9a-f]{12}$/', $u_nonce ) ) {
				foreach ( (array) glob( $u_dir . '/*' . $u_nonce . '*' ) as $u_file ) {
					if ( is_file( $u_file ) ) {
						wp_delete_file( $u_file );
					}
				}
			}
			if ( is_array( $u_history ) ) {
				foreach ( $u_history as $u_time => $u_entry ) {
					if ( is_array( $u_entry ) && ( $u_entry['nonce'] ?? '' ) === $u_nonce ) {
						unset( $u_history[ $u_time ] );
						$u_changed = true;
					}
				}
			}
			delete_site_option( 'updraft_jobdata_' . $u_nonce );
			wp_clear_scheduled_hook( 'ys_mcp_updraft_run', [ (string) $u_id ] );
		}
		YSCacheStore::delete( YSUpdraftJobs::KEY_PREFIX . $u_id );
	}
	if ( $u_changed ) {
		update_option( 'updraft_backup_history', $u_history, false );
	}
	foreach ( $u_posts as $u_pid ) {
		$u_post = get_post( $u_pid );
		if ( $u_post && 0 === strpos( (string) $u_post->post_title, 'ysmcp03-110b' ) ) {
			wp_delete_post( $u_pid, true );
		}
	}
	if ( $u_agent > 0 ) {
		$u_ag = YSAgentRepository::find( $u_agent );
		if ( is_array( $u_ag ) && 'ysmcp03-110b-agent' === $u_ag['name'] ) {
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $u_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $u_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			YSAgentRepository::revoke( $u_agent );
			YSAgentRepository::delete( $u_agent );
		}
	}
	foreach ( $u_backup as $u_k => $u_row ) {
		if ( is_array( $u_row ) ) {
			$wpdb->replace( $u_settings, $u_row ); // phpcs:ignore WordPress.DB
		} else {
			$wpdb->delete( $u_settings, [ 'setting_key' => $u_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		}
	}
	// 讀回：沒有殘留。
	$u_left_posts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 'ysmcp03-110b%'" ); // phpcs:ignore WordPress.DB
	$u_left_jobs  = 0;
	foreach ( array_keys( $u_jobs ) as $u_id ) {
		$u_left_jobs += null !== YSCacheStore::get( YSUpdraftJobs::KEY_PREFIX . $u_id ) ? 1 : 0;
	}
	$u_left_files = 0;
	if ( '' !== $u_dir ) {
		foreach ( (array) glob( $u_dir . '/backup_*' ) as $u_file ) {
			$u_left_files += false !== strpos( (string) $u_file, 'ysmcp03' ) ? 1 : 0;
		}
	}
	$u_check( '[清理] 測試文章、工作紀錄、測試備份檔都刪掉了', 0 === $u_left_posts && 0 === $u_left_jobs && 0 === $u_left_files, "posts={$u_left_posts} jobs={$u_left_jobs} files={$u_left_files}" );
}

echo "\n合計：PASS {$u_pass}、FAIL {$u_fail}、SKIP {$u_skip}\n";
exit( $u_fail > 0 ? 1 : 0 );
