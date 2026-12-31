<?php
/**
 * updraftplus 工具包（1.1.0）：UpdraftPlus 啟用時才註冊
 *
 * - updraftplus-status（唯讀）：最近幾次備份、遠端儲存類型、正在跑的工作。
 * - updraftplus-backup-db（寫入，預設要核准）：觸發一次只備份資料庫；遠端上傳照網站設定，可選 nocloud。回傳工作 ID。
 * - updraftplus-job-status（唯讀）：查工作 ID 的進度與結果。
 * 不提供還原、刪除備份、改 UpdraftPlus 設定。破壞性操作前自動備份由 YSPreBackup 處理（MCP 系統設定的開關）。
 *
 * @package YangSheep\MCP\Tools\UpdraftPlus
 */

namespace YangSheep\MCP\Tools\UpdraftPlus;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSUpdraftPack extends YSAbstractPack {

	public function slug(): string {
		return 'updraftplus';
	}

	public function label(): string {
		return 'UpdraftPlus 備份';
	}

	public function description(): string {
		return 'UpdraftPlus 備份：看最近的備份、觸發只備份資料庫、查備份進度。不提供還原、刪除備份、改 UpdraftPlus 設定（這些請在 UpdraftPlus 自己的畫面操作）。';
	}

	public function dependency(): bool {
		return YSUpdraftEnv::active();
	}

	public function guides(): array {
		return [ 'updraftplus' ];
	}

	public function guide_meta(): array {
		return [
			'updraftplus' => [ 'UpdraftPlus 備份', '觸發只備份資料庫、查進度；破壞性操作核准後先備份的流程。' ],
		];
	}

	public function abilities(): array {
		$empty = [
			'type'                 => 'object',
			'properties'           => [],
			'additionalProperties' => false,
			'default'              => [],
		];
		return [
			'status'     => [
				'label'        => 'UpdraftPlus 備份狀態',
				'description'  => '回傳 UpdraftPlus 版本、備份目錄能不能寫、遠端儲存類型（只有名稱，不含任何帳號或金鑰）、排程、正在跑的備份，以及最近幾次備份的時間、內容（資料庫／外掛／主題／上傳檔案…）、大小、存到哪裡，與每次備份的工作 ID。也回傳「破壞性操作前先備份」的設定。只讀；不提供還原、刪除備份或改設定。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 5, 'description' => '列幾次最近的備份（1～20，預設 5）。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSUpdraftTools::class, 'status' ],
				'permission'   => [ YSUpdraftTools::class, 'can_use' ],
			],
			'backup-db'  => [
				'label'            => '觸發 UpdraftPlus 資料庫備份',
				'description'      => '用 UpdraftPlus 備份一次資料庫（只有資料庫，不含檔案）。遠端上傳照網站的 UpdraftPlus 設定；nocloud=true 只存本機。馬上回傳 job_id，備份在背景跑，用 updraftplus-job-status 查到 state=done 才算完成。做大量或破壞性修改前先叫這個。已經有資料庫備份在跑時會拒絕。備份會算進 UpdraftPlus 的保留份數（太舊的會被輪替掉）。預設要核准。',
				'risk'             => YSAbilityPolicy::RISK_WRITE,
				'capability'       => 'manage_options',
				'default_approval' => true,
				'input_schema'     => [
					'type'                 => 'object',
					'properties'           => [
						'nocloud' => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝只存本機、不上傳遠端儲存。' ],
						'label'   => [ 'type' => 'string', 'maxLength' => 40, 'description' => '備份標籤（選填，會顯示在 UpdraftPlus 的備份清單，前面自動加「YS MCP：」）。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'          => [ YSUpdraftTools::class, 'backup_db' ],
				'permission'       => [ YSUpdraftTools::class, 'can_use' ],
				'preview'          => [ self::class, 'preview_backup' ],
			],
			'job-status' => [
				'label'        => '查 UpdraftPlus 備份進度',
				'description'  => '帶 job_id（updraftplus-backup-db 或 updraftplus-status 回傳的）查備份進度與結果：state 是 queued（排隊）、running（備份中）、done（資料庫備份完成）或 failed（error 寫原因）；UpdraftPlus 自己排程或手動的備份回 running／finished。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'job_id' => [ 'type' => 'string', 'pattern' => '^ud-[0-9a-f]{16}$', 'description' => '工作 ID（ud- 開頭）。' ],
					],
					'required'             => [ 'job_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSUpdraftTools::class, 'job_status' ],
				'permission'   => [ YSUpdraftTools::class, 'can_use' ],
			],
		];
	}

	/**
	 * backup-db 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview_backup( $input ): array {
		$input   = is_array( $input ) ? $input : [];
		$remote  = YSUpdraftEnv::configured_storage();
		$nocloud = ! empty( $input['nocloud'] );
		return [
			'summary' => $nocloud ? __( '用 UpdraftPlus 備份一次資料庫（只存本機）', 'ys-mcp' ) : __( '用 UpdraftPlus 備份一次資料庫', 'ys-mcp' ),
			'rows'    => [
				[ 'label' => __( '內容', 'ys-mcp' ), 'value' => __( '只有資料庫（不含檔案）', 'ys-mcp' ) ],
				[ 'label' => __( '存到', 'ys-mcp' ), 'value' => $nocloud || [] === $remote ? __( '只存本機', 'ys-mcp' ) : sprintf( /* translators: %s: 遠端儲存的名稱 */ __( '本機＋%s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $remote ) ) ],
				[ 'label' => YSAdminUi::pick( __( '標籤|備份', 'ys-mcp' ) ), 'value' => 'YS MCP' . ( isset( $input['label'] ) && '' !== (string) $input['label'] ? '：' . (string) $input['label'] : '' ) ],
			],
			'warnings' => [],
		];
	}
}
