<?php
/**
 * YS MCP 1.1.0 自我測試（B 件審查修正）：執行前備份的競態與時間規則、頁面快取單頁清除的相關網址。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-110d.php --user=<管理員>
 * 站上要裝好並啟用 UpdraftPlus（免費版即可，遠端儲存不設）；沒有 UpdraftPlus 時只跑不需要它的測項，其他記 SKIP。
 * 涵蓋：
 * 1 競態：gate() 讀到「待核准」之後、consume() 之前人才按核准 → 工具不執行、核准單不消耗、回 approval_backup_running；
 *   gate() 讀核准單前先叫讀寫分離的 drop-in 走主庫；備份完成後重送照常執行。
 * 2 排隊寬限＝max(5 分鐘, 備份逾時)；關掉 WP-Cron 時設定卡提醒系統排程的間隔要短於寬限時間。
 * 3 執行中的工作：UpdraftPlus 在資料庫備份好之前被停用 → 失敗並寫原因；已經備好的照樣算完成。
 * 4 UpdraftPlus 的資料庫保留份數少於 3 時，設定卡警告執行前備份也算進保留份數；不使用 always_keep。
 * 5 只改文章的單頁清除：另外清首頁、所屬分類（含上層）與標籤的彙整頁、文章類型彙整頁、feed；移到垃圾桶也一樣；
 *   草稿不清；網址超過上限改清整站；cache-purge 的 post_id 單頁還是只清那一頁。
 *   5Y 站上有 YS CACHE 時：看 YS CACHE 的單頁世代，相關網址那幾頁換掉、全站世代與別篇文章不變。
 * 6 ensure() 拿不到開始備份的鎖：回目前狀態，不派新工作。
 * 7 UpdraftPlus 已經有含資料庫的工作在跑：追蹤那一個，不再疊一個。
 * 8 still_valid()：引用的備份用設定的引用時間（從執行當下往回算，0＝每次都重新備份）；為這張單新做的備份至少 60 分鐘。
 * 9 重送時等待秒數的 filter 上限 25 秒。
 * C CHANGELOG 寫明升級前建立的核准單不備份、保留份數的風險。
 * 自建資料一律 ysmcp03-110d 前綴（文章、分類、標籤、代理）；設定表的相關鍵先備份原始列，結束逐列還原。
 * 這個測試觸發的 UpdraftPlus 備份，結束時連檔案、備份紀錄、工作資料一起刪掉；改過的 UpdraftPlus 選項還原成原值。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Approvals\YSPreBackup;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftEnv;
use YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftJobs;
use YangSheep\MCP\Tools\YSCachePurger;

global $wpdb;

$d_fail  = 0;
$d_pass  = 0;
$d_skip  = 0;
$d_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$d_fail, &$d_pass ): void {
	if ( $ok ) {
		++$d_pass;
		echo "PASS  {$label}\n";
	} else {
		++$d_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$d_try = static function ( string $label, callable $fn ) use ( $d_check ): void {
	try {
		$r = $fn();
		$d_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$d_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$d_skipped = static function ( string $label, string $why ) use ( &$d_skip ): void {
	++$d_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$d_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$d_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

$d_admin = get_current_user_id();
if ( ! user_can( $d_admin, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

$d_settings = YSTableMaker::table( 'settings' );
$d_atable   = YSTableMaker::table( 'approvals' );
$d_keys     = [ 'updraft_pre_backup', 'updraft_reuse_minutes', 'updraft_backup_timeout_minutes', 'approval_ttl_hours' ];
$d_backup   = [];
foreach ( $d_keys as $d_k ) {
	$d_backup[ $d_k ] = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$d_settings} WHERE setting_key = %s", $d_k ), ARRAY_A ); // phpcs:ignore WordPress.DB
}
// UpdraftPlus 的選項：測試會暫時改，結束時還原成原始列。
$d_up_opts = [];
foreach ( [ 'updraft_backup_history', 'updraft_retain_db' ] as $d_k ) {
	$d_up_opts[ $d_k ] = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $d_k ), ARRAY_A ); // phpcs:ignore WordPress.DB
}
$d_active    = YSUpdraftEnv::active();
$d_jobs      = []; // 這個測試派或追蹤的工作 ID（結束時刪掉備份與紀錄）。
$d_fake_jobs = []; // 假的 UpdraftPlus 工作資料（nonce）。
$d_posts     = [];
$d_terms     = []; // [ term_id, taxonomy ]
$d_agent     = 0;
$d_home      = home_url( '/' );
// 重送時不等（測試自己決定什麼時候跑工作）；不叫 WP-Cron（工作由測試在本行程跑）。
$d_no_wait = static fn() => 0;
add_filter( 'ys_mcp_pre_backup_wait_seconds', $d_no_wait );
add_filter( 'ys_mcp_updraft_spawn_cron', '__return_false' );

$d_job_count = static function () use ( $wpdb ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSCacheStore::table() . ' WHERE cache_key LIKE %s', 'updraft\_job:%' ) ); // phpcs:ignore WordPress.DB
};
$d_wait_job = static function ( string $id, int $timeout = 600 ) use ( &$d_jobs ): ?array {
	$d_jobs[ $id ] = true;
	YSUpdraftJobs::run( $id );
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
$d_rpc = static function ( int $rpc, string $tool, array $args ): array {
	$res = YSToolCaller::call( $rpc, [ 'name' => $tool, 'arguments' => $args ] );
	$r   = (array) ( $res['result'] ?? [] );
	return [
		'error' => true === ( $r['isError'] ?? null ),
		'text'  => (string) ( $r['content'][0]['text'] ?? '' ),
		'sc'    => is_array( $r['structuredContent'] ?? null ) ? $r['structuredContent'] : null,
	];
};
$d_mkpost = static function ( string $title, string $status = 'draft' ) use ( &$d_posts ): int {
	$id = wp_insert_post( [ 'post_title' => $title, 'post_name' => sanitize_title( $title ), 'post_status' => $status, 'post_type' => 'post', 'post_content' => 'ysmcp03-110d' ], true );
	if ( is_wp_error( $id ) ) {
		return 0;
	}
	$d_posts[] = (int) $id;
	return (int) $id;
};
$d_mkterm = static function ( string $name, string $slug, string $tax, int $parent = 0 ) use ( &$d_terms ): int {
	$t = wp_insert_term( $name, $tax, [ 'slug' => $slug, 'parent' => $parent ] );
	if ( ! is_array( $t ) ) {
		return 0;
	}
	$d_terms[] = [ (int) $t['term_id'], $tax ];
	return (int) $t['term_id'];
};
// 開一張 post-trash 的核准單（經 YSToolCaller，雜湊跟重送時一樣），回 [核准單, 文章]；備份狀態固定成 required。
$d_open = static function ( int $rpc, string $title ) use ( $d_rpc, $d_mkpost, $wpdb, $d_atable ): array {
	$p = $d_mkpost( $title );
	$r = $d_rpc( $rpc, 'ys-mcp__post-trash', [ 'post_id' => $p ] );
	$t = (int) ( $r['sc']['approval_id'] ?? 0 );
	if ( $t > 0 ) {
		$wpdb->update( $d_atable, [ 'backup_state' => YSApprovalRepository::BACKUP_REQUIRED ], [ 'id' => $t ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	return [ $t, $p ];
};
// 只把狀態改成 approved（核准後的備份還沒開始的那一刻；不觸發 ys_mcp_approval_approved）。
$d_raw_approve = static function ( int $t ) use ( $wpdb, $d_atable, $d_admin ): void {
	$wpdb->query( $wpdb->prepare( "UPDATE {$d_atable} SET status = %s, decided_at = %s, decided_by = %d, expires_at = %s WHERE id = %d AND status = %s", 'approved', gmdate( 'Y-m-d H:i:s' ), $d_admin, gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), $t, 'pending' ) ); // phpcs:ignore WordPress.DB
};
// 暫時改 UpdraftPlus 的備份紀錄（結束時還原原始列）。
$d_history_add = static function ( string $nonce, int $time ): void {
	$h = get_option( 'updraft_backup_history', [] );
	$h = is_array( $h ) ? $h : [];
	$h[ $time ] = [ 'nonce' => $nonce, 'db' => 'backup_ysmcp03-110d_' . $nonce . '-db.gz', 'db-size' => 1234, 'service' => [ 'none' ] ];
	krsort( $h );
	update_option( 'updraft_backup_history', $h, false );
};
// 設定頁的 HTML（OAuth 與進階設定）。
$d_render_settings = static function (): string {
	$ys_mcp = [ 'settings' => YSSettings::all() ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
	ob_start();
	include YS_MCP_PLUGIN_DIR . 'templates/admin/settings.php';
	return (string) ob_get_clean();
};

try {
	$d_made = YSAgentRepository::create( [ 'name' => 'ysmcp03-110d-agent', 'user_id' => $d_admin ], $d_admin );
	if ( is_wp_error( $d_made ) ) {
		$d_check( '[0] 建立測試代理', false, $d_made->get_error_message() );
		throw new \RuntimeException( 'no agent' );
	}
	$d_agent = (int) $d_made[0];
	YSGrantRepository::replace( $d_agent, [ 'ys-mcp/post-trash' => 'approval' ] );
	YSRequestContext::set( YSAgentRepository::find( $d_agent ), '127.0.0.1' );
	YSSettings::set( 'updraft_pre_backup', 1 );
	YSSettings::set( 'updraft_reuse_minutes', 0 );
	YSSettings::set( 'updraft_backup_timeout_minutes', 30 );
	YSSettings::set( 'approval_ttl_hours', 24 );

	/* ───── 1 競態：gate 讀到待核准之後才核准 ───── */
	// 在 consume() 的 UPDATE 送出前（filter query）才核准：重現「gate 讀到待核准 → 人按核准 → consume」。
	$d_race = static function ( int $t, callable $approve ) use ( &$d_fired ) {
		$d_fired = false;
		$hook    = null;
		$hook    = static function ( $q ) use ( $t, $approve, &$hook, &$d_fired ) {
			if ( is_string( $q ) && false !== strpos( $q, "SET status = 'consumed'" ) && false !== strpos( $q, "WHERE id = {$t} AND" ) ) {
				remove_filter( 'query', $hook );
				$d_fired = true;
				$approve( $t );
			}
			return $q;
		};
		add_filter( 'query', $hook );
		return $hook;
	};
	$d_fired = false;
	$d_try(
		'[1] 競態（核准狀態剛改、核准後的備份還沒開始）：工具沒執行、核准單沒消耗、回 approval_backup_running',
		static function () use ( $d_open, $d_race, $d_raw_approve, $d_rpc, &$d_fired, $d_json ) {
			[ $t, $p ] = $d_open( 2101, 'ysmcp03-110d 競態一' );
			if ( $t <= 0 ) {
				return '沒開到核准單';
			}
			$hook = $d_race( $t, $d_raw_approve );
			$r    = $d_rpc( 2102, 'ys-mcp__post-trash', [ 'post_id' => $p, '_ys_approval_id' => $t ] );
			remove_filter( 'query', $hook );
			$row = YSApprovalRepository::find( $t );
			$ok  = $d_fired && $r['error'] && 'approval_backup_running' === ( $r['sc']['code'] ?? '' ) && 'approved' === $row['status'] && 'draft' === get_post_status( $p );
			return $ok ? true : $d_json( [ 'fired' => $d_fired, 'r' => $r, 'status' => $row['status'] ?? null, 'post' => get_post_status( $p ) ] );
		}
	);
	$d_t1b = 0;
	$d_p1b = 0;
	$d_try(
		'[1] 競態（核准並開始備份）：工具沒執行、核准單沒消耗；有 UpdraftPlus 回 approval_backup_running（沒有回 approval_backup_failed）',
		static function () use ( $d_open, $d_race, $d_rpc, $d_admin, $d_active, &$d_fired, &$d_jobs, &$d_t1b, &$d_p1b, $d_json ) {
			[ $t, $p ] = $d_open( 2103, 'ysmcp03-110d 競態二' );
			$d_t1b     = $t;
			$d_p1b     = $p;
			$hook      = $d_race( $t, static fn( int $id ) => YSApprovalRepository::approve( $id, $d_admin, 24 ) );
			$r         = $d_rpc( 2104, 'ys-mcp__post-trash', [ 'post_id' => $p, '_ys_approval_id' => $t ] );
			remove_filter( 'query', $hook );
			$row = YSApprovalRepository::find( $t );
			if ( '' !== (string) ( $row['backup_job'] ?? '' ) ) {
				$d_jobs[ (string) $row['backup_job'] ] = true;
			}
			$want = $d_active ? 'approval_backup_running' : 'approval_backup_failed';
			$ok   = $d_fired && $r['error'] && $want === ( $r['sc']['code'] ?? '' ) && 'approved' === $row['status'] && 'draft' === get_post_status( $p );
			return $ok ? true : $d_json( [ 'fired' => $d_fired, 'r' => $r, 'row' => [ $row['status'] ?? null, $row['backup_state'] ?? null ], 'post' => get_post_status( $p ) ] );
		}
	);
	if ( $d_active ) {
		$d_try(
			'[1] 上一張的備份跑完後重送：照常執行、核准單 consumed',
			static function () use ( &$d_t1b, &$d_p1b, $d_wait_job, $d_rpc, $d_json ) {
				$row = YSApprovalRepository::find( $d_t1b );
				$rec = $d_wait_job( (string) $row['backup_job'] );
				$r   = $d_rpc( 2105, 'ys-mcp__post-trash', [ 'post_id' => $d_p1b, '_ys_approval_id' => $d_t1b ] );
				$row = YSApprovalRepository::find( $d_t1b );
				$ok  = 'done' === ( $rec['state'] ?? '' ) && ! $r['error'] && 'consumed' === $row['status'] && 'trash' === get_post_status( $d_p1b );
				return $ok ? true : $d_json( [ $rec, $r, $row['status'], $row['backup_state'] ] );
			}
		);
	} else {
		$d_skipped( '[1] 備份跑完後重送照常執行', '站上沒有啟用 UpdraftPlus' );
	}
	$d_try(
		'[1] consume() 的條件含備份狀態：required／running／failed 的已核准單消耗不了，done／reused／skipped／空的可以',
		static function () use ( $d_open, $d_raw_approve, $wpdb, $d_atable, $d_agent, $d_admin, $d_json ) {
			[ $t ] = $d_open( 2106, 'ysmcp03-110d 消耗條件' );
			$d_raw_approve( $t );
			$row  = YSApprovalRepository::find( $t );
			$got  = [];
			foreach ( [ 'required', 'running', 'failed', 'done' ] as $state ) {
				$wpdb->update( $d_atable, [ 'backup_state' => $state, 'status' => 'approved' ], [ 'id' => $t ], [ '%s', '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB
				$got[ $state ] = YSApprovalRepository::consume( $t, $d_agent, $d_admin, (string) $row['ability'], (string) $row['input_hash'] );
			}
			return [ 'required' => false, 'running' => false, 'failed' => false, 'done' => true ] === $got ? true : $d_json( $got );
		}
	);
	$d_try(
		'[1] gate() 讀核准單之前先叫讀寫分離的 drop-in 把讀取送主庫',
		static function () use ( $d_agent, $d_admin ) {
			global $wpdb;
			$orig  = $wpdb;
			$probe = new class( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ) extends \wpdb {
				/** @var int 叫了幾次。 */
				public int $ysmcp03_primary = 0;
				/** 讀寫分離 drop-in 的方法（測試替身）。 */
				public function send_reads_to_primaries(): void {
					++$this->ysmcp03_primary;
				}
			};
			$probe->set_prefix( $orig->base_prefix );
			$GLOBALS['wpdb'] = $probe; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			try {
				YSPreBackup::gate( 999999999, $d_agent, $d_admin, 'ys-mcp/ysmcp03-110d-none', str_repeat( '0', 64 ) );
			} finally {
				$GLOBALS['wpdb'] = $orig; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$probe->close();
			}
			return $probe->ysmcp03_primary > 0 ? true : 'gate() 沒有叫 send_reads_to_primaries()';
		}
	);

	/* ───── 2 排隊寬限 ───── */
	$d_try(
		'[2] 排隊寬限＝max(5 分鐘, 備份逾時)：逾時 30 分鐘時排隊 400 秒還是 queued、超過 30 分鐘才 failed 並寫「30 分鐘」',
		static function () use ( &$d_jobs, $d_json ) {
			if ( ! method_exists( YSUpdraftJobs::class, 'start_grace' ) ) {
				return 'YSUpdraftJobs::start_grace() 不存在';
			}
			YSSettings::set( 'updraft_backup_timeout_minutes', 5 );
			$g5 = YSUpdraftJobs::start_grace();
			YSSettings::set( 'updraft_backup_timeout_minutes', 30 );
			$g30  = YSUpdraftJobs::start_grace();
			$base = [ 'nocloud' => true, 'label' => 'ysmcp03-110d', 'source' => 'tool', 'approval_id' => 0, 'started_at' => 0, 'finished_at' => 0, 'db_ready_at' => 0, 'db_size' => 0, 'error' => '' ];
			$out  = [];
			foreach ( [ 400, 1900 ] as $age ) {
				$n  = YSUpdraftEnv::new_nonce();
				$id = YSUpdraftEnv::public_id( $n );
				YSCacheStore::set( YSUpdraftJobs::KEY_PREFIX . $id, $base + [ 'id' => $id, 'nonce' => $n, 'state' => 'queued', 'created_at' => time() - $age ], 3600 );
				$d_jobs[ $id ] = true;
				$out[ $age ]   = YSUpdraftJobs::refresh( $id );
				// 馬上刪掉：留著的排隊中紀錄會被當成「正在跑的備份」。
				YSCacheStore::delete( YSUpdraftJobs::KEY_PREFIX . $id );
			}
			$ok = 300 === $g5 && 1800 === $g30 && 'queued' === ( $out[400]['state'] ?? '' ) && 'failed' === ( $out[1900]['state'] ?? '' ) && false !== strpos( (string) $out[1900]['error'], '30 分鐘' );
			return $ok ? true : $d_json( [ $g5, $g30, $out ] );
		}
	);
	$d_try(
		'[2] 關掉 WP-Cron 時的提醒：說明系統排程的間隔要短於寬限時間；沒關掉時不提醒；設定卡照實顯示',
		static function () use ( $d_active, $d_render_settings, $d_json ) {
			if ( ! method_exists( YSUpdraftJobs::class, 'cron_notice' ) ) {
				return 'YSUpdraftJobs::cron_notice() 不存在';
			}
			$on  = YSUpdraftJobs::cron_notice( true, 1800 );
			$off = YSUpdraftJobs::cron_notice( false, 1800 );
			$ok  = false !== strpos( $on, 'DISABLE_WP_CRON' ) && false !== strpos( $on, '系統排程' ) && false !== strpos( $on, '30 分鐘' ) && '' === $off;
			if ( $ok && $d_active ) {
				$want = YSUpdraftJobs::cron_notice( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, YSUpdraftJobs::start_grace() );
				$html = $d_render_settings();
				$ok   = '' === $want ? false === strpos( $html, '系統排程的間隔' ) : false !== strpos( $html, esc_html( $want ) );
			}
			return $ok ? true : $d_json( [ $on, $off ] );
		}
	);

	/* ───── 3 執行中被停用 ───── */
	$d_try(
		'[3] 執行中的工作：UpdraftPlus 在資料庫備份好之前被停用 → failed 寫「停用」；已經備好的照樣是 done',
		static function () use ( &$d_jobs, $d_history_add, $d_json ) {
			$base = [ 'nocloud' => true, 'label' => 'ysmcp03-110d', 'source' => 'tool', 'approval_id' => 0, 'finished_at' => 0, 'db_ready_at' => 0, 'db_size' => 0, 'error' => '' ];
			$n1   = YSUpdraftEnv::new_nonce();
			$n2   = YSUpdraftEnv::new_nonce();
			$i1   = YSUpdraftEnv::public_id( $n1 );
			$i2   = YSUpdraftEnv::public_id( $n2 );
			YSCacheStore::set( YSUpdraftJobs::KEY_PREFIX . $i1, $base + [ 'id' => $i1, 'nonce' => $n1, 'state' => 'running', 'created_at' => time() - 20, 'started_at' => time() - 10 ], 3600 );
			YSCacheStore::set( YSUpdraftJobs::KEY_PREFIX . $i2, $base + [ 'id' => $i2, 'nonce' => $n2, 'state' => 'running', 'created_at' => time() - 20, 'started_at' => time() - 10 ], 3600 );
			$d_jobs[ $i1 ] = true;
			$d_jobs[ $i2 ] = true;
			$d_history_add( $n2, time() - 10 );
			$saved = $GLOBALS['updraftplus'] ?? null;
			unset( $GLOBALS['updraftplus'] );
			try {
				$inactive = ! YSUpdraftEnv::active();
				$a        = YSUpdraftJobs::refresh( $i1 );
				$b        = YSUpdraftJobs::refresh( $i2 );
			} finally {
				if ( null !== $saved ) {
					$GLOBALS['updraftplus'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				}
				// 馬上刪掉：留著的執行中紀錄會被當成「正在跑的備份」。
				YSCacheStore::delete( YSUpdraftJobs::KEY_PREFIX . $i1 );
				YSCacheStore::delete( YSUpdraftJobs::KEY_PREFIX . $i2 );
			}
			$ok = $inactive && 'failed' === ( $a['state'] ?? '' ) && false !== strpos( (string) $a['error'], '停用' ) && 'done' === ( $b['state'] ?? '' );
			return $ok ? true : $d_json( [ $inactive, $a, $b ] );
		}
	);

	/* ───── 4 保留份數 ───── */
	$d_try(
		'[4] 資料庫保留份數少於 3 時警告（說明 AI 的執行前備份也算進保留份數、建議調高）；3 份以上不警告',
		static function () use ( $d_json ) {
			if ( ! method_exists( YSUpdraftEnv::class, 'retain_notice' ) || ! method_exists( YSUpdraftEnv::class, 'db_retain' ) ) {
				return 'YSUpdraftEnv::retain_notice()／db_retain() 不存在';
			}
			$a  = YSUpdraftEnv::retain_notice( 2 );
			$b  = YSUpdraftEnv::retain_notice( 1 );
			$c  = YSUpdraftEnv::retain_notice( 3 );
			$ok = false !== strpos( $a, '保留' ) && false !== strpos( $a, '2 份' ) && false !== strpos( $a, '執行前備份' ) && false !== strpos( $a, '調高' ) && '' !== $b && '' === $c;
			return $ok ? true : $d_json( [ $a, $b, $c ] );
		}
	);
	if ( $d_active ) {
		$d_try(
			'[4] 讀 UpdraftPlus 的資料庫保留份數（updraft_retain_db）；設定卡在少於 3 份時顯示警告、改成 5 份就不顯示',
			static function () use ( $d_render_settings, $d_json ) {
				if ( ! method_exists( YSUpdraftEnv::class, 'db_retain' ) ) {
					return 'YSUpdraftEnv::db_retain() 不存在';
				}
				update_option( 'updraft_retain_db', 2 );
				$n2 = YSUpdraftEnv::db_retain();
				$h2 = $d_render_settings();
				update_option( 'updraft_retain_db', 5 );
				$n5 = YSUpdraftEnv::db_retain();
				$h5 = $d_render_settings();
				$ok = 2 === $n2 && 5 === $n5 && false !== strpos( $h2, esc_html( YSUpdraftEnv::retain_notice( 2 ) ) ) && false === strpos( $h5, '保留份數只有' );
				return $ok ? true : $d_json( [ $n2, $n5 ] );
			}
		);
	} else {
		$d_skipped( '[4] 讀保留份數與設定卡', '站上沒有啟用 UpdraftPlus' );
	}
	$d_try(
		'[4] 不使用 UpdraftPlus 的 always_keep（那樣的備份仍算進保留份數，而且不會自動刪）',
		static function () use ( $d_read ) {
			$src = $d_read( 'src/Tools/UpdraftPlus/YSUpdraftJobs.php' ) . $d_read( 'src/Approvals/YSPreBackup.php' );
			return false === strpos( $src, "'always_keep' =>" ) ? true : '程式裡用了 always_keep';
		}
	);

	/* ───── 5 單頁清除的相關網址 ───── */
	$d_cat    = $d_mkterm( 'ysmcp03-110d 分類', 'ysmcp03-110d-cat', 'category' );
	$d_child  = $d_mkterm( 'ysmcp03-110d 子分類', 'ysmcp03-110d-cat-child', 'category', $d_cat );
	$d_tag    = $d_mkterm( 'ysmcp03-110d 標籤', 'ysmcp03-110d-tag', 'post_tag' );
	$d_pub    = $d_mkpost( 'ysmcp03-110d related', 'publish' );
	$d_draft  = $d_mkpost( 'ysmcp03-110d related-draft', 'draft' );
	foreach ( [ $d_pub, $d_draft ] as $d_pid ) {
		wp_set_object_terms( $d_pid, [ $d_child ], 'category' );
		wp_set_object_terms( $d_pid, [ $d_tag ], 'post_tag' );
	}
	// 先把分類階層的快取 option 建好（測試期間才建會被當成全站性變更）。
	_get_term_hierarchy( 'category' );
	// 這篇文章應該清的網址（不靠外掛的程式算）：文章、首頁、子分類、上層分類、標籤、文章類型彙整頁、feed，都要是本站網址。
	$d_expect = static function ( string $permalink ) use ( $d_cat, $d_child, $d_tag ): array {
		$raw = [ $permalink, home_url( '/' ), get_term_link( $d_child, 'category' ), get_term_link( $d_cat, 'category' ), get_term_link( $d_tag, 'post_tag' ), get_post_type_archive_link( 'post' ), get_feed_link() ];
		$out = [];
		foreach ( $raw as $u ) {
			$own = is_string( $u ) ? YSCachePurger::own_url( $u ) : null;
			if ( is_string( $own ) ) {
				$out[ $own ] = true;
			}
		}
		return array_keys( $out );
	};
	$d_try(
		'[5] 改已發佈的文章：單頁清除的網址含文章、首頁、子分類與上層分類、標籤、文章類型彙整頁、feed',
		static function () use ( $d_pub, $d_expect, $d_json ) {
			$want = $d_expect( (string) get_permalink( $d_pub ) );
			YSCachePurger::begin();
			wp_update_post( [ 'ID' => $d_pub, 'post_title' => 'ysmcp03-110d related edited' ] );
			YSCachePurger::end( true );
			$last = YSCachePurger::last();
			$miss = array_values( array_diff( $want, (array) ( $last['urls'] ?? [] ) ) );
			return count( $want ) >= 6 && 'page' === ( $last['scope'] ?? '' ) && [] === $miss ? true : $d_json( [ 'want' => $want, 'miss' => $miss, 'last' => $last ] );
		}
	);
	$d_try(
		'[5] 移到垃圾桶：清移之前的網址與相關網址（首頁、分類、標籤、feed），不含 __trashed',
		static function () use ( $d_mkpost, $d_child, $d_tag, $d_expect, $d_json ) {
			$p = $d_mkpost( 'ysmcp03-110d related-trash', 'publish' );
			wp_set_object_terms( $p, [ $d_child ], 'category' );
			wp_set_object_terms( $p, [ $d_tag ], 'post_tag' );
			$want = $d_expect( (string) get_permalink( $p ) );
			YSCachePurger::begin();
			wp_trash_post( $p );
			YSCachePurger::end( true );
			$last = YSCachePurger::last();
			$urls = (array) ( $last['urls'] ?? [] );
			$miss = array_values( array_diff( $want, $urls ) );
			$bad  = array_filter( $urls, static fn( $u ) => false !== strpos( (string) $u, '__trashed' ) );
			return 'page' === ( $last['scope'] ?? '' ) && [] === $miss && [] === $bad ? true : $d_json( [ 'miss' => $miss, 'bad' => $bad, 'last' => $last ] );
		}
	);
	$d_try(
		'[5] 只改草稿：沒有網址（不清首頁、分類這些）',
		static function () use ( $d_draft, $d_json ) {
			YSCachePurger::begin();
			wp_update_post( [ 'ID' => $d_draft, 'post_content' => 'ysmcp03-110d ' . time() ] );
			YSCachePurger::end( true );
			$last = YSCachePurger::last();
			return [] === (array) ( $last['urls'] ?? [] ) && 'site' !== ( $last['scope'] ?? '' ) ? true : $d_json( $last );
		}
	);
	$d_try(
		'[5] 加上相關網址後超過 100 個：照原規則改清整站',
		static function () use ( $d_pub, $d_home, $d_expect, $d_json ) {
			$n     = count( $d_expect( (string) get_permalink( $d_pub ) ) );
			$extra = 101 - $n;
			$add   = static function ( $urls ) use ( $extra, $d_home ) {
				for ( $i = 0; $i < $extra; $i++ ) {
					$urls[] = $d_home . 'ysmcp03-110d-extra-' . $i . '/';
				}
				return $urls;
			};
			add_filter( 'ys_mcp_purge_urls', $add );
			try {
				$r = YSCachePurger::report( [ $d_pub ], false );
			} finally {
				remove_filter( 'ys_mcp_purge_urls', $add );
			}
			return 'site' === $r['scope'] && false !== strpos( $r['reason'], '超過 100 個' ) ? true : $d_json( [ $n, $r['scope'], $r['reason'], count( $r['urls'] ) ] );
		}
	);
	$d_try(
		'[5] cache-purge 的 post_id 單頁（post_urls）還是只清那一頁，不加首頁與彙整頁',
		static function () use ( $d_pub, $d_home, $d_json ) {
			$urls = YSCachePurger::post_urls( $d_pub );
			$own  = YSCachePurger::own_url( (string) get_permalink( $d_pub ) );
			return in_array( $own, $urls, true ) && ! in_array( $d_home, $urls, true ) && ! in_array( YSCachePurger::own_url( get_feed_link() ), $urls, true ) ? true : $d_json( $urls );
		}
	);

	/* ───── 5Y 相關網址經 YS CACHE 逐頁清（看 YS CACHE 的單頁世代） ───── */
	$d_ys = class_exists( '\YangSheep\Cache\YSCache' ) && method_exists( '\YangSheep\Cache\YSCache', 'purgePage' ) && class_exists( '\YangSheep\Cache\Database\YSCacheSettingsRepo' );
	if ( ! $d_ys ) {
		$d_skipped( '[5Y] 相關網址經 YS CACHE 逐頁清', '站上沒有 YS CACHE（或沒有 purgePage()）' );
	} else {
		$d_try(
			'[5Y] YS CACHE：改文章 A 後 A、首頁、所屬分類（含上層）、標籤、feed 的單頁世代都換掉；全站世代、文章 B 與 B 的分類不變',
			static function () use ( $d_pub, $d_mkpost, $d_mkterm, $d_cat, $d_child, $d_tag, $d_json ) {
				$cat_b = $d_mkterm( 'ysmcp03-110d 分類B', 'ysmcp03-110d-cat-b', 'category' );
				$b     = $d_mkpost( 'ysmcp03-110d related-b', 'publish' );
				wp_set_object_terms( $b, [ $cat_b ], 'category' );
				_get_term_hierarchy( 'category' );
				$repo  = '\YangSheep\Cache\Database\YSCacheSettingsRepo';
				$path  = static fn( $url ): string => (string) wp_parse_url( (string) $url, PHP_URL_PATH );
				$pages = [
					'A'      => $path( get_permalink( $d_pub ) ),
					'home'   => $path( home_url( '/' ) ),
					'child'  => $path( get_term_link( $d_child, 'category' ) ),
					'parent' => $path( get_term_link( $d_cat, 'category' ) ),
					'tag'    => $path( get_term_link( $d_tag, 'post_tag' ) ),
					'feed'   => $path( get_feed_link() ),
					'B'      => $path( get_permalink( $b ) ),
					'cat_b'  => $path( get_term_link( $cat_b, 'category' ) ),
				];
				$gen    = static fn(): array => array_map( static fn( string $p ): string => (string) $repo::pageGenerations( $p )[1], $pages );
				// 頁面快取沒開時 YS CACHE 沒有東西可清、世代不會換：先打開，清完還原。
				$was = (array) $repo::get( true );
				$off = empty( $was['enabled'] );
				if ( $off && ! $repo::save( [ 'enabled' => true ] + $was ) ) {
					return '打不開 YS CACHE 的頁面快取';
				}
				try {
					$global = (string) $repo::generation();
					$before = $gen();
					YSCachePurger::begin();
					wp_update_post( [ 'ID' => $d_pub, 'post_content' => 'ysmcp03-110d ' . microtime( true ) ] );
					$names = YSCachePurger::end( true );
					$after = $gen();
				} finally {
					$off && $repo::save( $was );
				}
				$changed = array_keys( array_diff_assoc( $after, $before ) );
				sort( $changed );
				$want = [ 'A', 'child', 'feed', 'home', 'parent', 'tag' ];
				$n    = count( (array) ( YSCachePurger::last()['urls'] ?? [] ) );
				$ok   = $want === $changed && $global === (string) $repo::generation() && in_array( 'YS CACHE（單頁 ' . $n . ' 個網址）', $names, true );
				return $ok ? true : $d_json( [ 'changed' => $changed, 'names' => $names, 'global' => [ $global, (string) $repo::generation() ], 'pages' => $pages ] );
			}
		);
	}

	if ( ! $d_active ) {
		$d_skipped( '[6]～[7] 開始備份的鎖、追蹤 UpdraftPlus 正在跑的工作', '站上沒有啟用 UpdraftPlus' );
	} else {
		/* ───── 6 拿不到開始備份的鎖 ───── */
		$d_try(
			'[6] ensure() 拿不到開始備份的鎖：回目前狀態（required）、不派新工作',
			static function () use ( $d_open, $d_raw_approve, $d_job_count, &$d_jobs, $wpdb, $d_json ) {
				[ $t ] = $d_open( 2201, 'ysmcp03-110d 鎖' );
				$d_raw_approve( $t );
				$name = 'ys_mcp_ubk_start_' . substr( md5( DB_NAME . '|' . $wpdb->base_prefix ), 0, 12 ) . '_' . get_current_blog_id();
				$w2   = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
				$held = (string) $w2->get_var( $w2->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
				$c0   = $d_job_count();
				try {
					$res = YSPreBackup::ensure( YSApprovalRepository::find( $t ), [ YSApprovalRepository::BACKUP_REQUIRED ] );
				} finally {
					$w2->get_var( $w2->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
					$w2->close();
				}
				$row = YSApprovalRepository::find( $t );
				if ( '' !== (string) $row['backup_job'] ) {
					$d_jobs[ (string) $row['backup_job'] ] = true;
				}
				$ok = '1' === $held && 'required' === $res['state'] && '' === $res['job'] && 'required' === $row['backup_state'] && $c0 === $d_job_count();
				return $ok ? true : $d_json( [ $held, $res, $row['backup_state'], $c0, $d_job_count() ] );
			}
		);

		/* ───── 7 追蹤 UpdraftPlus 正在跑的工作 ───── */
		$d_try(
			'[7] UpdraftPlus 已經有含資料庫的工作在跑：核准單追蹤那一個（同一個工作 ID）、不派新工作；它備好後是 done',
			static function () use ( $d_open, $d_raw_approve, &$d_jobs, &$d_fake_jobs, $d_history_add, $d_json ) {
				$fake               = YSUpdraftEnv::new_nonce();
				$d_fake_jobs[]      = $fake;
				$fid                = YSUpdraftEnv::public_id( $fake );
				$d_jobs[ $fid ]     = true;
				update_site_option( 'updraft_jobdata_' . $fake, [ 'jobstatus' => 'dbcreating', 'job_type' => 'backup', 'backup_time' => time() - 30, 'runs_started' => [ time() - 30 ], 'backup_database' => [ 'wp' => 'begun' ], 'backup_files' => 'no' ] );
				[ $t ] = $d_open( 2301, 'ysmcp03-110d 追蹤' );
				$d_raw_approve( $t );
				$res = YSPreBackup::ensure( YSApprovalRepository::find( $t ), [ YSApprovalRepository::BACKUP_REQUIRED ] );
				if ( '' !== $res['job'] ) {
					$d_jobs[ $res['job'] ] = true;
				}
				$sched = false !== wp_next_scheduled( YSUpdraftJobs::CRON_HOOK, [ $res['job'] ] );
				$rec   = YSUpdraftJobs::find( $res['job'] );
				// 那個工作把資料庫備好了（備份紀錄有資料庫檔）。
				$d_history_add( $fake, time() - 30 );
				$after = YSPreBackup::sync( YSApprovalRepository::find( $t ) );
				$ok    = 'running' === $res['state'] && $fid === $res['job'] && ! $sched && null !== $rec && $fake === $rec['nonce'] && 'done' === $after['state'];
				return $ok ? true : $d_json( [ $res, $fid, $sched, $rec['state'] ?? null, $after ] );
			}
		);
	}

	/* ───── 8 still_valid ───── */
	$d_try(
		'[8] 引用的備份（reused）用設定的引用時間、從執行當下往回算（0＝每次重新備份）；這張單新做的（done）至少 60 分鐘',
		static function () use ( &$d_jobs, $d_json ) {
			$n  = YSUpdraftEnv::new_nonce();
			$id = YSUpdraftEnv::public_id( $n );
			YSCacheStore::set( YSUpdraftJobs::KEY_PREFIX . $id, [ 'id' => $id, 'nonce' => $n, 'state' => 'done', 'nocloud' => true, 'label' => 'ysmcp03-110d', 'source' => 'tool', 'approval_id' => 0, 'created_at' => time() - 1000, 'started_at' => time() - 990, 'finished_at' => time() - 900, 'db_ready_at' => time() - 900, 'db_size' => 1, 'error' => '' ], 3600 );
			$d_jobs[ $id ] = true;
			$m   = new \ReflectionMethod( YSPreBackup::class, 'still_valid' );
			$got = [];
			foreach ( [ 10, 20, 0 ] as $min ) {
				YSSettings::set( 'updraft_reuse_minutes', $min );
				$got[ "reused-{$min}" ] = (bool) $m->invoke( null, $id, YSApprovalRepository::BACKUP_REUSED );
				$got[ "done-{$min}" ]   = (bool) $m->invoke( null, $id, YSApprovalRepository::BACKUP_DONE );
			}
			YSSettings::set( 'updraft_reuse_minutes', 0 );
			$want = [ 'reused-10' => false, 'done-10' => true, 'reused-20' => true, 'done-20' => true, 'reused-0' => false, 'done-0' => true ];
			return $want === $got ? true : $d_json( $got );
		}
	);

	/* ───── 9 等待上限 ───── */
	$d_try(
		'[9] 等待秒數：filter 給 40 只等 25、給 15 等 15、負數當 0',
		static function () use ( $d_json ) {
			if ( ! method_exists( YSPreBackup::class, 'wait_seconds' ) ) {
				return 'YSPreBackup::wait_seconds() 不存在';
			}
			$got = [];
			foreach ( [ 40, 15, -3 ] as $v ) {
				$f = static fn() => $v;
				add_filter( 'ys_mcp_pre_backup_wait_seconds', $f, 99 );
				$got[] = YSPreBackup::wait_seconds();
				remove_filter( 'ys_mcp_pre_backup_wait_seconds', $f, 99 );
			}
			return [ 25, 15, 0 ] === $got ? true : $d_json( $got );
		}
	);

	/* ───── C 文件 ───── */
	$d_try(
		'[C] CHANGELOG 1.1.0：升級前建立的核准單不會先備份、執行前備份算進保留份數、不用 always_keep；README 與指引寫 25 秒上限',
		static function () use ( $d_read ) {
			$log  = $d_read( 'CHANGELOG.md' );
			$from = strpos( $log, '## 1.1.0' );
			$to   = strpos( $log, '## 1.0.0' );
			$sec  = false !== $from && false !== $to ? substr( $log, $from, $to - $from ) : '';
			$doc  = $d_read( 'README.md' ) . $d_read( 'guides/updraftplus.md' );
			$ok   = false !== strpos( $sec, '升級前就已建立、升級後才核准的破壞性核准單，不會先備份' ) && false !== strpos( $sec, '保留份數' ) && false !== strpos( $sec, 'always_keep' )
				&& false !== strpos( $sec, '0～25' ) && false === strpos( $sec . $doc, '0～50' );
			return $ok ? true : 'CHANGELOG／README 沒寫到';
		}
	);
} catch ( \RuntimeException $e ) {
	echo 'STOP  ' . $e->getMessage() . "\n";
} finally {
	/* ───── 清理 ───── */
	remove_filter( 'ys_mcp_pre_backup_wait_seconds', $d_no_wait );
	YSRequestContext::clear();
	// 這個測試派的工作：刪 UpdraftPlus 的備份檔、工作資料、排程，再刪工作紀錄。
	$d_dir = YSUpdraftEnv::active() ? YSUpdraftEnv::backup_dir() : '';
	$d_nonces = $d_fake_jobs;
	foreach ( array_keys( $d_jobs ) as $d_id ) {
		$d_rec = YSUpdraftJobs::find( (string) $d_id );
		if ( null !== $d_rec ) {
			$d_nonces[] = (string) $d_rec['nonce'];
		}
		wp_clear_scheduled_hook( YSUpdraftJobs::CRON_HOOK, [ (string) $d_id ] );
		YSCacheStore::delete( YSUpdraftJobs::KEY_PREFIX . $d_id );
	}
	foreach ( array_unique( $d_nonces ) as $d_nonce ) {
		if ( ! preg_match( '/^[0-9a-f]{12}$/', $d_nonce ) ) {
			continue;
		}
		if ( '' !== $d_dir ) {
			foreach ( (array) glob( $d_dir . '/*' . $d_nonce . '*' ) as $d_file ) {
				if ( is_file( $d_file ) ) {
					wp_delete_file( $d_file );
				}
			}
		}
		delete_site_option( 'updraft_jobdata_' . $d_nonce );
	}
	// UpdraftPlus 的選項還原成測試前的原始列（備份紀錄裡這個測試加的項目一併拿掉）。
	foreach ( $d_up_opts as $d_k => $d_row ) {
		if ( is_array( $d_row ) ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)", $d_k, $d_row['option_value'], $d_row['autoload'] ) ); // phpcs:ignore WordPress.DB
		} else {
			$wpdb->delete( $wpdb->options, [ 'option_name' => $d_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		}
		wp_cache_delete( $d_k, 'options' );
	}
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	foreach ( $d_posts as $d_pid ) {
		$d_post = get_post( $d_pid );
		if ( $d_post && 0 === strpos( (string) $d_post->post_title, 'ysmcp03-110d' ) ) {
			wp_delete_post( $d_pid, true );
		}
	}
	foreach ( array_reverse( $d_terms ) as [ $d_tid, $d_tax ] ) {
		$d_term = get_term( $d_tid, $d_tax );
		if ( $d_term instanceof \WP_Term && 0 === strpos( $d_term->slug, 'ysmcp03-110d' ) ) {
			wp_delete_term( $d_tid, $d_tax );
		}
	}
	if ( $d_agent > 0 ) {
		$d_ag = YSAgentRepository::find( $d_agent );
		if ( is_array( $d_ag ) && 'ysmcp03-110d-agent' === $d_ag['name'] ) {
			$wpdb->delete( $d_atable, [ 'agent_id' => $d_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $d_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			YSAgentRepository::revoke( $d_agent );
			YSAgentRepository::delete( $d_agent );
		}
	}
	foreach ( $d_backup as $d_k => $d_row ) {
		if ( is_array( $d_row ) ) {
			$wpdb->replace( $d_settings, $d_row ); // phpcs:ignore WordPress.DB
		} else {
			$wpdb->delete( $d_settings, [ 'setting_key' => $d_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		}
	}
	// 讀回：沒有殘留。
	$d_left_posts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 'ysmcp03-110d%'" ); // phpcs:ignore WordPress.DB
	$d_left_terms = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE slug LIKE 'ysmcp03-110d%'" ); // phpcs:ignore WordPress.DB
	$d_left_jobs  = 0;
	foreach ( array_keys( $d_jobs ) as $d_id ) {
		$d_left_jobs += null !== YSCacheStore::get( YSUpdraftJobs::KEY_PREFIX . $d_id ) ? 1 : 0;
	}
	$d_left_data = 0;
	foreach ( array_unique( $d_nonces ) as $d_nonce ) {
		$d_left_data += null !== get_site_option( 'updraft_jobdata_' . $d_nonce, null ) ? 1 : 0;
		if ( '' !== $d_dir ) {
			$d_left_data += count( (array) glob( $d_dir . '/*' . $d_nonce . '*' ) );
		}
	}
	$d_hist_now = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'updraft_backup_history' ) ); // phpcs:ignore WordPress.DB
	$d_hist_ok  = ( is_array( $d_up_opts['updraft_backup_history'] ) ? $d_up_opts['updraft_backup_history']['option_value'] : null ) === $d_hist_now;
	$d_check( '[清理] 測試文章、分類與標籤、工作紀錄、工作資料、備份檔都刪掉了；UpdraftPlus 的備份紀錄與保留份數還原', 0 === $d_left_posts && 0 === $d_left_terms && 0 === $d_left_jobs && 0 === $d_left_data && $d_hist_ok, "posts={$d_left_posts} terms={$d_left_terms} jobs={$d_left_jobs} data={$d_left_data} hist=" . ( $d_hist_ok ? 'ok' : 'changed' ) );
}

echo "\n合計：PASS {$d_pass}、FAIL {$d_fail}、SKIP {$d_skip}\n";
exit( $d_fail > 0 ? 1 : 0 );
