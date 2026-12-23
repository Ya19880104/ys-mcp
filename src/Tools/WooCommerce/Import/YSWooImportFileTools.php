<?php
/**
 * 工具：woocommerce-products-import-file（寫）、woocommerce-import-job-get（讀）、woocommerce-import-job-cancel（寫）。
 *
 * 檔案匯入流程：先 dry_run（不寫、不用核准）→ 回前 20 列的解析與規劃、總列數、檔案雜湊 →
 * 正式執行帶 expected_rows 與 file_hash（同一個檔案）→ 一律要核准、而且算破壞性（risk_when），只有網站管理員能核准
 *（不用 always_approval：那是整個工具一律要核准，連 dry_run 都要）→ 建立背景工作（Action Scheduler 分段跑，每段有時間預算）→
 * 用 woocommerce-import-job-get 查進度與每列結果（錯誤用游標分頁）。
 * 核准單：整個檔案的比對結果（建立／更新／略過、幾列會上架或改到已上架商品）＋前 20 列的前 → 後；其餘的列在背景逐列驗證，不合格的略過並記在結果裡。
 * 核准單也記下整個檔案每列的比對指紋（YSWooImportApproval）：背景逐列執行時重新比對，跟核准時不同的那一列標失敗、不寫。
 * import-job-get 只讀（工作狀態由背景程序與看門狗改）。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Import\YSImportImageJob;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;
use YangSheep\MCP\Tools\WooCommerce\YSWooPermission;

defined( 'ABSPATH' ) || exit;

final class YSWooImportFileTools {

	/** dry_run 與核准單完整規劃的列數。 */
	public const PREVIEW_ROWS = 20;

	/** job-get 每頁最多幾列。 */
	public const MAX_PAGE = 100;

	/** job-get 一次最多掃幾段結果。 */
	private const MAX_SCAN_CHUNKS = 40;

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$job_id = [ 'type' => 'string', 'pattern' => YSImportJobs::ID_PATTERN, 'description' => '工作 ID（products-import 的 image_job_id 或 products-import-file 的 job_id）。' ];
		return [
			'products-import-file' => [
				'label'         => '從 CSV 檔匯入商品',
				'description'   => '從 CSV 檔（媒體庫的 attachment_id 或網址）批次建立或更新商品，取代 WooCommerce／WebToffee 的 CSV 匯入。format：woocommerce（WooCommerce 內建匯出）、webtoffee（post_title、tax:、meta:、attribute: 欄）、custom（mapping 指定欄名對應）。'
					. '先用 dry_run: true（不寫、不用核准）看前 20 列的解析與結果、總列數與 file_hash；正式執行帶 expected_rows 與 file_hash，一律算破壞性操作、要核准，而且只有網站管理員能核准（「我的核准單」不能核准），核准後在背景分段執行（最多 ' . YSWooImportCsv::MAX_FILE_ROWS . ' 列），回 job_id，用 woocommerce-import-job-get 查進度與每列結果。'
					. '背景執行時每列重新比對，比對到的商品跟核准時不同的那一列標失敗、不寫。'
					. '比對與更新選項同 woocommerce-products-import（match_by、on_existing、update_fields…）。空白儲存格預設不改（empty_cells: clear 才清掉）。',
				'risk'          => YSAbilityPolicy::RISK_WRITE,
				'capability'    => 'edit_products',
				'idempotent'    => false,
				'input_schema'  => YSWooImportSchema::object(
					array_merge(
						[
							'attachment_id'  => [ 'type' => 'integer', 'minimum' => 1, 'description' => '媒體庫裡的 CSV 檔（.csv、.txt、.tsv）。' ],
							'url'            => [ 'type' => 'string', 'maxLength' => 2048, 'description' => 'CSV 檔的 http／https 網址（安全下載：只收公開網址）。' ],
							'format'         => [ 'type' => 'string', 'enum' => YSWooImportCsv::FORMATS, 'default' => 'woocommerce' ],
							'mapping'        => [
								'type'                 => 'object',
								'maxProperties'        => 200,
								'additionalProperties' => [ 'type' => 'string', 'maxLength' => 200 ],
								'description'          => 'format=custom：{ CSV 欄名: 列格式欄位 }。欄位：' . implode( '、', array_keys( YSWooImportCsv::TARGETS ) ) . '、fields.欄位名稱、rank_math.鍵、attribute.屬性名稱（商品列＝選項清單，變體列＝值）。有 parent（父商品 SKU 或 id:ID）的列是變體。',
							],
							'list_separator' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 3, 'default' => '|', 'description' => 'format=custom 的清單分隔符號（分類、標籤、圖片…；預設 |）。' ],
							'encoding'       => [ 'type' => 'string', 'enum' => [ 'auto', 'utf-8', 'big5' ], 'default' => 'auto', 'description' => '檔案編碼（auto：UTF-8，不是就當 Big5）。' ],
							'empty_cells'    => [ 'type' => 'string', 'enum' => [ 'skip', 'clear' ], 'default' => 'skip', 'description' => 'skip（預設）＝空白儲存格不改；clear＝清掉。' ],
							'dry_run'        => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝只解析與預覽前 20 列，不寫、不用核准。' ],
							'expected_rows'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => YSWooImportCsv::MAX_FILE_ROWS, 'description' => '正式執行必填：dry_run 回的 total_rows（變體併進父商品之後的商品數）。' ],
							'file_hash'      => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => '正式執行必填：dry_run 回的 file_hash（確認是同一個檔案）。' ],
						],
						YSWooImportSchema::options()
					)
				),
				'execute'       => [ self::class, 'import_file' ],
				'permission'    => [ YSWooImportTools::class, 'permission' ],
				'validate'      => [ self::class, 'validate' ],
				'preview'       => [ self::class, 'approval_preview' ],
				'approval_when' => [ self::class, 'approval_when' ],
				'risk_when'     => [ self::class, 'risk_when' ],
			],
			'import-job-get'       => [
				'label'        => '查匯入工作',
				'description'  => '查商品匯入的背景工作：狀態、進度（建立／更新／略過／失敗）、圖片下載進度與失敗原因、每列結果。結果用 cursor 分頁（預設只列有錯誤或警告的列；only: all 列全部）；next_cursor 是 null 就到底了。只看得到自己建立的工作（有 manage_woocommerce 的帳號看得到全部）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_products',
				'input_schema' => YSWooImportSchema::object(
					[
						'job_id'       => $job_id,
						'cursor'       => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => '上一頁回的 next_cursor（第一頁 0）。' ],
						'limit'        => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE, 'default' => 50 ],
						'only'         => [ 'type' => 'string', 'enum' => [ 'problems', 'errors', 'all' ], 'default' => 'problems', 'description' => 'problems（預設）＝有錯誤或警告的列；errors＝只有失敗的列；all＝全部。' ],
						'image_offset' => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => '圖片下載失敗清單從第幾筆開始。' ],
					],
					[ 'job_id' ]
				),
				'execute'      => [ self::class, 'job_get' ],
				'permission'   => [ self::class, 'job_permission' ],
			],
			'import-job-cancel'    => [
				'label'        => '取消匯入工作',
				'description'  => '取消商品匯入的背景工作：還沒跑的列不再匯入、還沒下載的圖片不再下載；已經寫好的商品與圖片留著（不會退回）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_products',
				'idempotent'   => true,
				'input_schema' => YSWooImportSchema::object( [ 'job_id' => $job_id ], [ 'job_id' ] ),
				'execute'      => [ self::class, 'job_cancel' ],
				'permission'   => [ self::class, 'job_permission' ],
			],
		];
	}

	/* ───────────── 檔案匯入 ───────────── */

	/**
	 * 只有正式執行要核准（dry_run 不寫）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function approval_when( $input = null ): bool {
		return ! self::dry( $input );
	}

	/**
	 * 正式執行一律算破壞性（只有網站管理員能核准）；dry_run 是寫入工具本身的風險（不寫、不用核准）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function risk_when( $input = null ): string {
		return self::dry( $input ) ? YSAbilityPolicy::RISK_WRITE : YSAbilityPolicy::RISK_DESTRUCTIVE;
	}

	/**
	 * 驗證：檔案讀得到、解析得了；正式執行要 expected_rows、file_hash 對得上。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$loaded = YSWooImportCsv::load( $input );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}
		if ( self::dry( $input ) ) {
			return true;
		}
		if ( ! isset( $input['expected_rows'], $input['file_hash'] ) ) {
			return new \WP_Error( 'ys_mcp_import_file_confirm', '正式執行要帶 expected_rows 與 file_hash（先用 dry_run: true 看結果，再把回傳的 total_rows、file_hash 帶回來）。' );
		}
		if ( (int) $input['expected_rows'] !== $loaded['total'] ) {
			return new \WP_Error( 'ys_mcp_import_file_rows', "expected_rows 是 {$input['expected_rows']}，檔案現在是 {$loaded['total']} 個商品（檔案可能換過）；請重新 dry_run。" );
		}
		if ( ! hash_equals( $loaded['hash'], (string) $input['file_hash'] ) ) {
			return new \WP_Error( 'ys_mcp_import_file_changed', '檔案內容跟 dry_run 時不同（file_hash 對不上）；請重新 dry_run。' );
		}
		return true;
	}

	/**
	 * 核准單：整個檔案的比對結果＋前 20 列的前 → 後。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function approval_preview( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$a     = self::analyze( $input );
		if ( is_wp_error( $a ) ) {
			return $a;
		}
		$m    = $a['match'];
		$rows = [
			[ 'label' => '檔案', 'value' => self::source_label( $input ) . '；格式 ' . ( $input['format'] ?? 'woocommerce' ) . '；' . $a['loaded']['total'] . ' 個商品（CSV ' . $a['loaded']['csv_rows'] . ' 列）；file_hash ' . substr( $a['loaded']['hash'], 0, 12 ) . '…' ],
			[ 'label' => '比對結果（整個檔案）', 'value' => "建立 {$m['counts']['create']}、更新 {$m['counts']['update']}、略過 {$m['counts']['skip']}、對不到或重複 {$m['counts']['error']}", 'tone' => $m['counts']['error'] > 0 ? 'warning' : 'normal' ],
			[ 'label' => '會上架或改到已上架的商品', 'value' => (string) $m['live'], 'tone' => $m['live'] > 0 ? 'warning' : 'normal' ],
		];
		$rows = array_merge( $rows, YSWooImportTools::price_rule_row( $input ) );
		foreach ( array_slice( $a['plan']['rows'], 0, 40 ) as $p ) {
			$rows[] = YSWooImportTools::approval_row( $p );
		}
		if ( $a['loaded']['total'] > self::PREVIEW_ROWS ) {
			$rows[] = [ 'label' => '其餘的列', 'value' => '其餘 ' . ( $a['loaded']['total'] - self::PREVIEW_ROWS ) . ' 個商品在背景執行時逐列驗證；不合格的列略過，記在工作結果裡（woocommerce-import-job-get）。' ];
		}
		$warnings = array_slice( $a['loaded']['warnings'], 0, 10 );
		if ( [] !== $a['loaded']['columns']['ignored'] ) {
			$warnings[] = '不認得、會略過的欄：' . implode( '、', array_slice( $a['loaded']['columns']['ignored'], 0, 20 ) ) . '。';
		}
		return [
			'summary'  => '從 CSV 匯入 ' . $a['loaded']['total'] . " 個商品：建立 {$m['counts']['create']}、更新 {$m['counts']['update']}、略過 {$m['counts']['skip']}；其中 {$m['live']} 個會上架或改到已上架的商品。背景執行。",
			'rows'     => array_slice( $rows, 0, 60 ),
			'warnings' => array_slice( $warnings, 0, 20 ),
			// 伺服器端紀錄（不顯示）：整個檔案每列的比對指紋，背景逐列執行時再比（YSWooImportApproval）。
			YSApprovalPreview::STATE_KEY => YSWooImportApproval::state( $m['fp'] ),
		];
	}

	/**
	 * products-import-file。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function import_file( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		if ( self::dry( $input ) ) {
			return self::dry_run( $input );
		}
		$check = self::validate( $input );
		if ( true !== $check ) {
			return $check;
		}
		$loaded = YSWooImportCsv::load( $input );
		YSWooImportCsv::forget();
		// 經核准執行：核准單記的每列比對指紋放進每列，背景執行時逐列比（審查 3）。
		$approval = YSWooImportApproval::approval_id();
		$expect   = null;
		if ( $approval > 0 ) {
			$expect = YSWooImportApproval::fingerprints( $approval );
			if ( null === $expect || count( $expect ) !== count( $loaded['items'] ) ) {
				return new \WP_Error( 'ys_mcp_import_state_missing', '核准單沒有記下（或對不上）整個檔案的比對結果，沒有建立工作；請重新 dry_run 再送出，開一張新的核准單。' );
			}
		}
		$opts  = YSWooImportPlanner::options( $input );
		$skus  = [];
		$rows  = [];
		$dups  = YSWooImportPlanner::match_only( array_column( $loaded['items'], 'row' ), $opts );
		foreach ( $loaded['items'] as $i => $it ) {
			$error = (string) $it['error'];
			$dup   = (string) ( $dups['errors'][ $i ] ?? '' );
			if ( '' === $error && ( false !== strpos( $dup, '跟第 ' ) || false !== strpos( $dup, '出現不只一次' ) ) ) {
				// 整個檔案裡重複的比對值或 SKU（每列在背景各自規劃，這裡先標出來）：列索引換成檔案行號。
				$error = (string) preg_replace_callback(
					'/跟第 (\d+) 列/u',
					static fn( array $m ): string => '跟第 ' . (int) ( $loaded['items'][ (int) $m[1] - 1 ]['line'] ?? 0 ) . ' 行',
					$dup
				);
			}
			$item = [
				'line'   => (int) $it['line'],
				'vlines' => array_map( 'intval', (array) $it['vlines'] ),
				'row'    => $it['row'],
				'error'  => $error,
			];
			if ( null !== $expect ) {
				$item['expect'] = (string) $expect[ $i ];
			}
			$rows[] = $item;
			if ( is_string( $it['row']['sku'] ?? null ) && '' !== trim( $it['row']['sku'] ) ) {
				$skus[ trim( $it['row']['sku'] ) ] = true;
			}
		}
		$job = YSImportJobs::create(
			YSImportJobs::TYPE_FILE,
			[
				'runner'  => 'woocommerce-products',
				'source'  => self::source_label( $input ),
				'format'  => (string) ( $input['format'] ?? 'woocommerce' ),
				'hash'    => $loaded['hash'],
				'total'   => count( $rows ),
				'options' => $opts,
				'chunk'   => YSWooImportFileRunner::CHUNK,
			]
		);
		$ok = '' !== $job;
		foreach ( $ok ? array_chunk( $rows, YSWooImportFileRunner::CHUNK ) : [] as $n => $chunk ) {
			$ok = $ok && YSImportJobs::set_part( $job, 'c' . $n, $chunk );
		}
		// 整個檔案的 SKU 另存一份（延後關聯用；不跟著進度每次重寫，審查 7）。
		$ok = $ok && YSImportJobs::set_part( $job, 'k', $skus );
		$ok = $ok && YSImportJobs::set_part(
			$job,
			's',
			[
				'cursor'    => 0,
				'runs'      => 0,
				'counts'    => [
					'created' => 0,
					'updated' => 0,
					'skipped' => 0,
					'failed'  => 0,
				],
				'rows_done' => false,
				'deferred'  => [],
			]
		);
		if ( ! $ok ) {
			if ( '' !== $job ) {
				YSImportJobs::delete( $job );
			}
			return new \WP_Error( 'ys_mcp_import_job_write', '工作資料寫不進資料庫（資料表 ' . YSImportJobs::table() . '），沒有建立工作。請再送一次；一直出現請網站管理員檢查資料庫（這張資料表要能寫入）。' );
		}
		YSImportJobs::enqueue( YSImportJobs::HOOK_RUN, [ $job, 0 ] );
		YSImportJobs::schedule_watch( $job );
		return [
			'job_id'     => $job,
			'status'     => YSImportJobs::STATUS_QUEUED,
			'total_rows' => count( $rows ),
			'message'    => '已排進背景執行（' . count( $rows ) . ' 個商品，每段約 ' . YSWooImportFileRunner::TIME_BUDGET . ' 秒）。用 woocommerce-import-job-get 查 job_id 的進度與每列結果；要停用 woocommerce-import-job-cancel。',
		];
	}

	/**
	 * dry_run：解析、前 20 列完整規劃、整個檔案的比對結果。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function dry_run( array $input ) {
		$a = self::analyze( $input );
		if ( is_wp_error( $a ) ) {
			return $a;
		}
		$loaded = $a['loaded'];
		$rows   = [];
		foreach ( $a['plan']['rows'] as $k => $p ) {
			$summary           = YSWooImportTools::row_summary( $p, true );
			$summary['parsed'] = self::shorten( $loaded['items'][ $k ]['row'] );
			if ( [] !== $loaded['items'][ $k ]['vlines'] ) {
				$summary['variation_lines'] = $loaded['items'][ $k ]['vlines'];
			}
			$rows[] = $summary;
		}
		return [
			'total_rows' => $loaded['total'],
			'csv_rows'   => $loaded['csv_rows'],
			'file_hash'  => $loaded['hash'],
			'encoding'   => $loaded['encoding'],
			'delimiter'  => $loaded['delimiter'],
			'columns'    => [
				'used'    => $loaded['columns']['used'],
				'ignored' => array_values( array_unique( $loaded['columns']['ignored'] ) ),
			],
			'estimate'   => [
				'create'         => $a['match']['counts']['create'],
				'update'         => $a['match']['counts']['update'],
				'skip'           => $a['match']['counts']['skip'],
				'match_errors'   => $a['match']['counts']['error'],
				'needs_approval' => $a['match']['live'],
			] + ( $a['plan']['price_conflicts'] > 0 ? [ 'price_conflicts_in_preview' => $a['plan']['price_conflicts'] ] : [] ),
			'rows'       => $rows,
			'warnings'   => $loaded['warnings'],
			'next'       => '確認沒問題後，同樣的參數拿掉 dry_run、加上 expected_rows: ' . $loaded['total'] . ' 與 file_hash 正式執行（要網站管理員核准）。前 ' . self::PREVIEW_ROWS . ' 列以外的列在執行時才逐列驗證。',
		];
	}

	/**
	 * 解析＋整個檔案比對＋前 20 列規劃（唯讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{loaded: array<string, mixed>, match: array<string, mixed>, plan: array<string, mixed>}|\WP_Error
	 */
	private static function analyze( array $input ) {
		$loaded = YSWooImportCsv::load( $input );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}
		$opts  = YSWooImportPlanner::options( $input );
		$rows  = array_column( $loaded['items'], 'row' );
		$match = YSWooImportPlanner::match_only( $rows, $opts );
		$head  = array_slice( $loaded['items'], 0, self::PREVIEW_ROWS );
		$skus  = [];
		foreach ( $rows as $r ) {
			if ( is_string( $r['sku'] ?? null ) && '' !== trim( $r['sku'] ) ) {
				$skus[ trim( $r['sku'] ) ] = true;
			}
		}
		$plan = YSWooImportPlanner::plan(
			array_column( $head, 'row' ),
			$opts,
			[
				'lines'          => array_column( $head, 'line' ),
				'file_skus'      => $skus,
				'no_total_limit' => true,
			]
		);
		foreach ( $head as $k => $it ) {
			if ( '' !== (string) $it['error'] ) {
				array_unshift( $plan['rows'][ $k ]['errors'], (string) $it['error'] );
				$plan['rows'][ $k ]['action'] = 'error';
				$plan['rows'][ $k ]['live']   = false;
			}
		}
		return [
			'loaded' => $loaded,
			'match'  => $match,
			'plan'   => $plan,
		];
	}

	/* ───────────── 工作 ───────────── */

	/**
	 * 工作工具的權限：工作要存在、是自己建立的（或有 manage_woocommerce）；不透露別人的工作存不存在。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function job_permission( $input = null ) {
		$cap = YSPermission::cap( YSWooPermission::type_cap( 'edit_posts', 'product' ), '查看匯入工作' );
		if ( true !== $cap ) {
			return $cap;
		}
		$id  = is_array( $input ) && is_string( $input['job_id'] ?? null ) ? $input['job_id'] : '';
		$job = YSImportJobs::get( $id );
		if ( null === $job || ! YSImportJobs::owner_ok( $job ) ) {
			return new \WP_Error( 'ys_mcp_import_job_not_found', '找不到這個匯入工作（可能已經過期清掉，或不是這個帳號建立的）。', [ 'status' => 404 ] );
		}
		return true;
	}

	/**
	 * import-job-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function job_get( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$id    = (string) ( $input['job_id'] ?? '' );
		$job   = YSImportJobs::get( $id );
		if ( null === $job ) {
			return new \WP_Error( 'ys_mcp_import_job_not_found', '找不到這個匯入工作。' );
		}
		// 只讀（審查 9）：工作狀態由背景程序與看門狗改；這裡做完了但還沒標記時，回報「收尾中」。
		$images = YSImportImageJob::report( $id, max( 0, (int) ( $input['image_offset'] ?? 0 ) ), 50 );
		$out    = [
			'job_id'   => $id,
			'type'     => $job['type'],
			'status'   => $job['status'],
			'created'  => self::local_time( (string) $job['created_gmt'] ),
			'finished' => '' !== (string) $job['finished'] ? self::local_time( (string) $job['finished'] ) : null,
			'images'   => $images,
		];
		if ( isset( $job['note'] ) ) {
			$out['note'] = (string) $job['note'];
		}
		if ( YSImportJobs::TYPE_FILE === $job['type'] ) {
			$state           = YSImportJobs::part( $id, 's' );
			$state           = is_array( $state ) ? $state : [];
			$out['source']   = (string) ( $job['source'] ?? '' );
			$out['progress'] = [
				'total'     => (int) ( $job['total'] ?? 0 ),
				'processed' => (int) ( $state['cursor'] ?? 0 ),
				'rows_done' => ! empty( $state['rows_done'] ),
			] + (array) ( $state['counts'] ?? [] );
			$page            = self::results( $id, (int) ( $job['chunk'] ?? YSWooImportFileRunner::CHUNK ), (int) ( $state['cursor'] ?? 0 ), max( 0, (int) ( $input['cursor'] ?? 0 ) ), min( self::MAX_PAGE, max( 1, (int) ( $input['limit'] ?? 50 ) ) ), (string) ( $input['only'] ?? 'problems' ) );
			$out['rows']        = $page['rows'];
			$out['next_cursor'] = $page['next'];
		}
		if ( '' === (string) $job['finished'] && YSImportJobs::complete( $job ) ) {
			$out['next'] = '列與圖片都處理完了，背景程序收尾中（狀態稍後會變成 done）。';
			return $out;
		}
		$out['next'] = '' === (string) $job['finished']
			? '工作還在跑，稍後再查。'
			: ( YSImportJobs::STATUS_CANCELLED === $job['status'] ? '工作已取消。' : '工作已結束。' );
		return $out;
	}

	/**
	 * 每列結果分頁。
	 *
	 * @param string $id        工作 id。
	 * @param int    $chunk     每段幾列。
	 * @param int    $processed 已處理幾列。
	 * @param int    $cursor    從第幾列開始。
	 * @param int    $limit     最多幾列。
	 * @param string $only      problems、errors、all。
	 * @return array{rows: array<int, array<string, mixed>>, next: int|null}
	 */
	private static function results( string $id, int $chunk, int $processed, int $cursor, int $limit, string $only ): array {
		$chunk = max( 1, $chunk );
		$rows  = [];
		$i     = $cursor;
		$scan  = 0;
		while ( $i < $processed && count( $rows ) < $limit && $scan < self::MAX_SCAN_CHUNKS ) {
			$n    = intdiv( $i, $chunk );
			$part = YSImportJobs::part( $id, 'r' . $n );
			$part = is_array( $part ) ? $part : [];
			++$scan;
			for ( ; $i < min( $processed, ( $n + 1 ) * $chunk ) && count( $rows ) < $limit; $i++ ) {
				$r = $part[ $i - $n * $chunk ] ?? null;
				if ( ! is_array( $r ) ) {
					continue;
				}
				$failed  = 'failed' === ( $r['action'] ?? '' );
				$problem = $failed || [] !== (array) ( $r['errors'] ?? [] ) || [] !== (array) ( $r['warnings'] ?? [] );
				if ( ( 'errors' === $only && ! $failed ) || ( 'problems' === $only && ! $problem ) ) {
					continue;
				}
				$rows[] = $r;
			}
		}
		return [
			'rows' => $rows,
			'next' => $i < $processed ? $i : null,
		];
	}

	/**
	 * import-job-cancel。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function job_cancel( $input = null ): array {
		$id   = is_array( $input ) ? (string) ( $input['job_id'] ?? '' ) : '';
		$done = YSImportJobs::cancel( $id );
		$job  = (array) YSImportJobs::get( $id );
		return [
			'job_id'    => $id,
			'cancelled' => $done,
			'status'    => (string) ( $job['status'] ?? '' ),
			'message'   => $done ? '已取消：還沒跑的列與還沒下載的圖片不再處理；已經寫好的商品留著。' : '這個工作已經結束（' . ( $job['status'] ?? '' ) . '），不用取消。',
		];
	}

	/* ───────────── 小工具 ───────────── */

	/**
	 * 是不是 dry_run。
	 *
	 * @param mixed $input 輸入。
	 */
	private static function dry( $input ): bool {
		return is_array( $input ) && true === ( $input['dry_run'] ?? false );
	}

	/**
	 * 來源的說明。
	 *
	 * @param array<string, mixed> $input 輸入。
	 */
	private static function source_label( array $input ): string {
		if ( (int) ( $input['attachment_id'] ?? 0 ) > 0 ) {
			return '附件 #' . (int) $input['attachment_id'];
		}
		$url = (string) ( $input['url'] ?? '' );
		return '網址 ' . mb_substr( (string) preg_replace( '/[?#].*$/', '', $url ), 0, 120 );
	}

	/**
	 * 顯示用：長字串截短。
	 *
	 * @param mixed $v 值。
	 * @return mixed
	 */
	private static function shorten( $v ) {
		if ( is_string( $v ) ) {
			return mb_strlen( $v ) > 200 ? mb_substr( $v, 0, 200 ) . '…' : $v;
		}
		if ( is_array( $v ) ) {
			return array_map( [ self::class, 'shorten' ], $v );
		}
		return $v;
	}

	/**
	 * GMT 時間轉網站時間。
	 *
	 * @param string $gmt Y-m-d H:i:s。
	 */
	private static function local_time( string $gmt ): string {
		return '' === $gmt ? '' : (string) get_date_from_gmt( $gmt, 'Y-m-d H:i:s' );
	}
}
