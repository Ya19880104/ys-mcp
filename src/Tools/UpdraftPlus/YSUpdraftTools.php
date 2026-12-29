<?php
/**
 * updraftplus 工具包的實作（1.1.0）：看備份狀態、觸發只備份資料庫、查工作進度
 *
 * 不提供還原、刪除備份、改 UpdraftPlus 設定的工具：還原會蓋掉整個網站、刪備份拿掉退路、設定裡有遠端儲存的憑證，
 * 這些都要人在 UpdraftPlus 自己的畫面上做。
 * 回傳一律不含 nonce、檔名、備份目錄路徑與任何遠端儲存的設定；遠端只給類型名稱（例如「Amazon S3」）。
 *
 * @package YangSheep\MCP\Tools\UpdraftPlus
 */

namespace YangSheep\MCP\Tools\UpdraftPlus;

use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSUpdraftTools {

	/**
	 * 三個工具共用的權限：manage_options＋UpdraftPlus 啟用中。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_use( $input = null ) {
		unset( $input );
		$cap = YSPermission::cap( 'manage_options', '使用 UpdraftPlus 備份' );
		if ( true !== $cap ) {
			return $cap;
		}
		if ( ! YSUpdraftEnv::active() ) {
			return new \WP_Error( 'ys_mcp_updraft_inactive', '這個網站沒有啟用 UpdraftPlus。' );
		}
		return true;
	}

	/**
	 * updraftplus-status：最近幾次備份、遠端儲存類型、正在跑的工作、核准前備份的設定。
	 *
	 * @param mixed $input 輸入（limit）。
	 * @return array<string, mixed>
	 */
	public static function status( $input = null ): array {
		$limit   = max( 1, min( 20, (int) ( is_array( $input ) ? ( $input['limit'] ?? 5 ) : 5 ) ) );
		$recent  = [];
		foreach ( YSUpdraftEnv::history() as $time => $entry ) {
			$nonce = (string) ( $entry['nonce'] ?? '' );
			if ( ! preg_match( YSUpdraftEnv::NONCE_PATTERN, $nonce ) ) {
				continue;
			}
			$id       = YSUpdraftEnv::public_id( $nonce );
			$size     = YSUpdraftEnv::size( $entry );
			$storage  = YSUpdraftEnv::storage_labels( $entry['service'] ?? [] );
			$row      = [
				'job_id'       => $id,
				'started_at'   => YSUpdraftJobs::local( (int) $time ),
				'contents'     => YSUpdraftEnv::contents( $entry ),
				'size_bytes'   => $size,
				'size'         => size_format( $size ),
				'stored_in'    => [] !== $storage ? $storage : [ '只存本機' ],
				'triggered_by' => null !== YSUpdraftJobs::find( $id ) ? 'YS MCP' : 'UpdraftPlus（排程或手動）',
			];
			$label = isset( $entry['label'] ) && is_string( $entry['label'] ) ? trim( $entry['label'] ) : '';
			if ( '' !== $label ) {
				$row['label'] = mb_substr( $label, 0, 100 );
			}
			$recent[] = $row;
			if ( count( $recent ) >= $limit ) {
				break;
			}
		}
		$running = [];
		foreach ( YSUpdraftEnv::running_jobs() as $job ) {
			$id        = YSUpdraftEnv::public_id( $job['nonce'] );
			$running[] = [
				'job_id'       => $id,
				'started_at'   => YSUpdraftJobs::local( $job['started'] ),
				'type'         => 'database' === $job['type'] ? '只有資料庫' : ( 'files' === $job['type'] ? '只有檔案' : '檔案＋資料庫' ),
				'progress'     => YSUpdraftEnv::status_label( $job['status'] ),
				'triggered_by' => null !== YSUpdraftJobs::find( $id ) ? 'YS MCP' : 'UpdraftPlus（排程或手動）',
			];
		}
		$remote = YSUpdraftEnv::configured_storage();
		return [
			'updraftplus_version'   => YSUpdraftEnv::version(),
			'backup_dir_writable'   => YSUpdraftEnv::dir_writable(),
			'remote_storage'        => [] !== $remote ? $remote : [ '沒有設定（只存本機）' ],
			'schedule'              => [
				'files'    => self::schedule_label( get_option( 'updraft_interval', 'manual' ) ),
				'database' => self::schedule_label( get_option( 'updraft_interval_database', 'manual' ) ),
			],
			'running'               => $running,
			'recent'                => $recent,
			'pre_destructive_backup' => [
				'enabled'         => 1 === (int) YSSettings::get( 'updraft_pre_backup' ),
				'always_approval' => 1 === (int) YSSettings::get( 'updraft_pre_backup_always' ), // 1.7.0：永遠要核准、但不是破壞性的也先備份。
				'reuse_minutes'   => (int) YSSettings::get( 'updraft_reuse_minutes' ),
				'timeout_minutes' => (int) YSSettings::get( 'updraft_backup_timeout_minutes' ),
			],
			'not_available'         => '這個工具包不提供還原、刪除備份、改 UpdraftPlus 設定；要做這些請使用者到 UpdraftPlus 的設定頁自己操作。',
		];
	}

	/**
	 * updraftplus-backup-db：派一個只備份資料庫的工作，馬上回傳工作 ID（備份在背景跑）。
	 *
	 * @param mixed $input 輸入（nocloud、label）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function backup_db( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$nocloud = ! empty( $input['nocloud'] );
		$label   = isset( $input['label'] ) && is_string( $input['label'] ) ? sanitize_text_field( $input['label'] ) : '';
		$sc      = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $label, null, 'label' );
		if ( is_wp_error( $sc ) ) {
			return $sc; // 1.4.0 第五次審查 F1：備份標籤也不收會讀資料的短代碼。
		}
		$running = YSUpdraftEnv::running_jobs();
		foreach ( $running as $job ) {
			if ( 'files' !== $job['type'] ) {
				$id = YSUpdraftEnv::public_id( $job['nonce'] );
				return new \WP_Error( 'ys_mcp_updraft_busy', '已經有一個包含資料庫的 UpdraftPlus 備份正在跑（工作 ' . $id . '）。請用 updraftplus-job-status 查它，跑完再決定要不要再備份一次。' );
			}
		}
		$rec = YSUpdraftJobs::dispatch(
			[
				'nocloud' => $nocloud,
				'label'   => '' !== $label ? 'YS MCP：' . $label : 'YS MCP',
				'source'  => 'tool',
			]
		);
		if ( is_wp_error( $rec ) ) {
			return $rec;
		}
		$rec['next_step'] = '備份在背景跑（只備份資料庫）。用 updraftplus-job-status 帶 job_id 查進度，state 變成 done 才算完成；資料庫大的網站可能要幾分鐘。';
		return $rec;
	}

	/**
	 * updraftplus-job-status：查工作進度與結果。本外掛派的工作看工作紀錄；其他的（UpdraftPlus 排程或手動）看備份紀錄。
	 *
	 * @param mixed $input 輸入（job_id）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function job_status( $input = null ) {
		$id = is_array( $input ) && isset( $input['job_id'] ) && is_string( $input['job_id'] ) ? strtolower( trim( $input['job_id'] ) ) : '';
		if ( ! preg_match( YSUpdraftEnv::ID_PATTERN, $id ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'job_id 的格式是 ud- 加 16 個英數字（updraftplus-backup-db 或 updraftplus-status 回傳的那個）。' );
		}
		$rec = YSUpdraftJobs::refresh( $id );
		if ( null !== $rec ) {
			$out = YSUpdraftJobs::public_view( $rec );
			if ( YSUpdraftJobs::STATE_DONE === $rec['state'] ) {
				$entry = YSUpdraftEnv::entry_for_nonce( (string) $rec['nonce'], true );
				if ( null !== $entry ) {
					$storage          = YSUpdraftEnv::storage_labels( $entry['service'] ?? [] );
					$out['stored_in'] = [] !== $storage ? $storage : [ '只存本機' ];
					$job              = YSUpdraftEnv::jobdata( (string) $rec['nonce'], true );
					if ( [] !== $job && 'finished' !== ( $job['jobstatus'] ?? '' ) ) {
						$out['upload_progress'] = YSUpdraftEnv::status_label( (string) ( $job['jobstatus'] ?? '' ) ) . '（資料庫檔已經在本機備好）';
					}
				}
			}
			return $out;
		}
		// 不是本外掛派的：從備份紀錄找。
		foreach ( YSUpdraftEnv::history( true ) as $time => $entry ) {
			$nonce = (string) ( $entry['nonce'] ?? '' );
			if ( preg_match( YSUpdraftEnv::NONCE_PATTERN, $nonce ) && hash_equals( YSUpdraftEnv::public_id( $nonce ), $id ) ) {
				$entry['_time'] = $time;
				$job            = YSUpdraftEnv::jobdata( $nonce, true );
				$storage        = YSUpdraftEnv::storage_labels( $entry['service'] ?? [] );
				return [
					'job_id'       => $id,
					'state'        => [] === $job || 'finished' === ( $job['jobstatus'] ?? '' ) ? 'finished' : 'running',
					'progress'     => YSUpdraftEnv::status_label( (string) ( $job['jobstatus'] ?? 'finished' ) ),
					'started_at'   => YSUpdraftJobs::local( (int) $time ),
					'contents'     => YSUpdraftEnv::contents( $entry ),
					'database'     => YSUpdraftEnv::db_ready( $entry, $job ),
					'size'         => size_format( YSUpdraftEnv::size( $entry ) ),
					'stored_in'    => [] !== $storage ? $storage : [ '只存本機' ],
					'triggered_by' => 'UpdraftPlus（排程或手動）',
				];
			}
		}
		foreach ( YSUpdraftEnv::running_jobs() as $job ) {
			if ( hash_equals( YSUpdraftEnv::public_id( $job['nonce'] ), $id ) ) {
				return [
					'job_id'       => $id,
					'state'        => 'running',
					'progress'     => YSUpdraftEnv::status_label( $job['status'] ),
					'started_at'   => YSUpdraftJobs::local( $job['started'] ),
					'triggered_by' => 'UpdraftPlus（排程或手動）',
				];
			}
		}
		return new \WP_Error( 'ys_mcp_not_found', '找不到工作 ' . $id . '（工作紀錄保留 7 天；備份被 UpdraftPlus 輪替刪掉後也查不到）。' );
	}

	/**
	 * 排程的中文。
	 *
	 * @param mixed $value updraft_interval／updraft_interval_database。
	 */
	private static function schedule_label( $value ): string {
		$map = [
			'manual'      => '手動（不排程）',
			'everyhour'   => '每小時',
			'every2hours' => '每 2 小時',
			'every4hours' => '每 4 小時',
			'every8hours' => '每 8 小時',
			'twicedaily'  => '每 12 小時',
			'daily'       => '每天',
			'weekly'      => '每週',
			'fortnightly' => '每兩週',
			'monthly'     => '每月',
		];
		$value = is_string( $value ) && '' !== $value ? $value : 'manual';
		return $map[ $value ] ?? $value;
	}
}
