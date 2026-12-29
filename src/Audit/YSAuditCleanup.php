<?php
/**
 * 每日清理：刪掉超過保留天數的稽核紀錄與已結束的核准單，把過期的核准單標成 expired；
 * 也清 OAuth 的過期授權碼、權杖與沒在用的客戶端（YSOAuthCleanup），以及快取表裡過期的列（YSCacheStore，0.3.0-beta.1）；
 * 1.1.0 起也丟棄放超過 7 天的 YS MCP 外觀草稿（YSChangesetStore::purge_expired）。
 * 1.7.0 起順便核對一次有註冊的自建模組，讓 YSModuleMemory 記到最近的宣告（平常是 AI 連線時才核對）。
 *
 * 一次最多刪 5000 筆、最多跑 20 輪，避免大表一次鎖太久；沒刪完的明天繼續。
 *
 * @package YangSheep\MCP\Audit
 */

namespace YangSheep\MCP\Audit;

use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;

defined( 'ABSPATH' ) || exit;

final class YSAuditCleanup {

	/** WP-Cron 事件名稱。 */
	public const CRON_HOOK = 'ys_mcp_daily_cleanup';

	/** 排每日清理（已排過就不動）。 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/** 拿掉排程。 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * 執行清理。回傳刪除與標記的筆數。
	 *
	 * @return array{audit: int, approvals: int, expired: int, oauth: array{codes: int, tokens: int, clients: int}, cache: int, changesets: int}
	 */
	public static function run(): array {
		$days   = (int) YSSettings::get( 'audit_retention_days' );
		$before = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );

		$expired = YSApprovalRepository::expire_stale();

		$audit = 0;
		for ( $i = 0; $i < 20; $i++ ) {
			$n      = YSAuditRepository::delete_before( $before );
			$audit += $n;
			if ( $n < 5000 ) {
				break;
			}
		}

		$approvals = 0;
		for ( $i = 0; $i < 20; $i++ ) {
			$n          = YSApprovalRepository::delete_finished_before( $before );
			$approvals += $n;
			if ( $n < 5000 ) {
				break;
			}
		}

		foreach ( array_keys( YSModuleRegistrations::registered() ) as $slug ) {
			YSModuleRegistrations::module( (string) $slug );
		}

		return [
			'audit'     => $audit,
			'approvals' => $approvals,
			'expired'   => $expired,
			'oauth'     => \YangSheep\MCP\OAuth\YSOAuthCleanup::run(),
			'cache'      => \YangSheep\MCP\Database\YSCacheStore::purge_expired(),
			// 1.1.0：放超過 7 天的 YS MCP 外觀草稿（只動有本外掛標記的）。
			'changesets' => \YangSheep\MCP\Tools\Customizer\YSChangesetStore::purge_expired(),
		];
	}
}
