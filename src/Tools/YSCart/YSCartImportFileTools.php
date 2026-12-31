<?php
/**
 * YS CART 用檔案匯入商品（1.6.0）：yscart-products-import-file（寫）、yscart-import-job-get（讀）、yscart-import-job-cancel（寫）。
 *
 * 流程跟 woocommerce-products-import-file 一樣：先 dry_run（不寫、不用核准）看整個檔案會改什麼 → 正式執行帶 expected_rows 與 file_hash，
 * 一律要核准、算破壞性，只有網站管理員能核准 → 建立背景工作 → 用 yscart-import-job-get 查進度與每件結果。
 * 核准單記下每一件比對結果的指紋：建立工作時再比一次，核准之後被改過的那一件不寫；背景寫到那一件時再比一次（YSCartImportFileRunner）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Import\YSImportApproval;
use YangSheep\MCP\Import\YSImportFileJob;
use YangSheep\MCP\Import\YSImportFileSource;
use YangSheep\MCP\Import\YSImportJobReport;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSCartImportFileTools {

	/** dry_run 最多列出幾件不合格的（總數在 estimate.error）。 */
	private const MAX_PROBLEMS = 50;

	/** 核准單最多列出幾件不合格的。 */
	private const APPROVAL_PROBLEMS = 15;

	/** 行號最多列幾個，其餘寫「等 N 件」。 */
	private const MAX_LINES = 30;

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$job_id = [ 'type' => 'string', 'pattern' => YSImportJobs::ID_PATTERN, 'description' => '工作 ID（yscart-products-import-file 回的 job_id）。' ];
		$object = static function ( array $props, array $need = [] ): array {
			return [
				'type'                 => 'object',
				'properties'           => $props,
				'additionalProperties' => false,
			] + ( [] === $need ? [] : [ 'required' => $need ] );
		};
		return [
			'products-import-file' => [
				'label'         => '從檔案匯入 YS CART 商品',
				'description'   => '從 Excel（.xlsx）或 CSV 檔（媒體庫的 attachment_id 或網址）批次新增或更新 YS CART 商品，一次最多 ' . YSCartImportSheet::MAX_ITEMS . ' 件（規格算在那一件裡）。format：yscart（後台「匯出」的商品檔，改好直接匯回來，另存成 .xlsx 也可以）、custom（自己的表格，用 mapping 指定每一欄是什麼；先用 spreadsheet-read 看檔案的欄名與內容）。'
					. '只寫跟網站上不一樣的格子，整件都一樣就略過；庫存跟「匯出時的庫存」一樣＝沒有改過，不寫。後台匯出的檔案沒有「匯出時的庫存」這一欄時，既有商品的庫存預設不寫（overwrite_stock）。'
					. '先用 dry_run: true（不寫、不用核准）看會新增、更新、略過、不合格各幾件、前 ' . YSCartImportFilePlan::PREVIEW . ' 件的改前→改後與不合格的原因；正式執行帶 dry_run 回的 total_rows（expected_rows）與 file_hash，一律要核准，而且只有網站管理員能核准（「我的核准單」不能核准）。不合格的那幾件不寫，其他照寫。'
					. '核准後在背景分段執行，回 job_id，用 yscart-import-job-get 查進度與每件結果；核准之後商品被別人改過，那一件不寫。新增的商品一定要有貨號。不能刪除商品。',
				'risk'          => YSAbilityPolicy::RISK_WRITE,
				'capability'    => 'manage_options',
				'idempotent'    => false,
				'input_schema'  => $object(
					[
						'attachment_id'  => [ 'type' => 'integer', 'minimum' => 1, 'description' => '媒體庫裡的檔案（.xlsx、.csv、.txt、.tsv）。' ],
						'url'            => [ 'type' => 'string', 'maxLength' => 2048, 'description' => '檔案的 http／https 網址（安全下載：只收公開網址）。' ],
						'sheet'          => [ 'type' => 'string', 'maxLength' => 100, 'description' => '.xlsx 的工作表名稱（沒給＝第一張看得到的）。' ],
						'header_row'     => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 1048576, 'description' => '欄名在第幾列（Excel 左邊的列號）。沒給時 .xlsx 自動找，CSV 用第 1 列。' ],
						'format'         => [ 'type' => 'string', 'enum' => YSCartImportSheet::FORMATS, 'default' => 'yscart', 'description' => 'yscart（預設）＝後台匯出的商品檔；custom＝自己的表格，要給 mapping。' ],
						'mapping'        => [
							'type'                 => 'object',
							'maxProperties'        => 200,
							'additionalProperties' => [ 'type' => 'string', 'maxLength' => 200 ],
							'description'          => 'format=custom：{ 檔案的欄名: 欄位 }。欄位：' . YSCartImportColumns::targets() . '。多規格商品一個規格一列，填 parent（父商品的貨號或 id:ID）與每個屬性的值；沒有 parent 欄時，貨號（沒有貨號就看名稱）相同的列併成一件。',
						],
						'list_separator' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 3, 'default' => '|', 'description' => '一格放好幾項時的分隔符號（分類、圖庫、屬性選項；預設 |）。' ],
						'encoding'       => [ 'type' => 'string', 'enum' => [ 'auto', 'utf-8', 'big5' ], 'default' => 'auto', 'description' => 'CSV 的編碼（auto：UTF-8，不是就當 Big5）。' ],
						'empty_cells'    => [ 'type' => 'string', 'enum' => [ 'skip', 'clear' ], 'default' => 'skip', 'description' => 'skip（預設）＝空白的格子不改；clear＝清掉（名稱、貨號、售價、庫存這些不能清空的欄照樣不改）。' ],
						'match_by'       => [ 'type' => 'string', 'enum' => [ 'id', 'sku' ], 'description' => '用什麼對網站上的商品：id＝商品 ID；sku＝貨號。預設：yscart 用 id、custom 用 sku。別的網站匯出的檔案要用 sku。' ],
						'on_existing'    => [ 'type' => 'string', 'enum' => [ 'update', 'skip' ], 'default' => 'update', 'description' => '網站上已經有的商品：update（預設）＝更新；skip＝不改，只新增沒有的。' ],
						'overwrite_stock' => [ 'type' => 'boolean', 'default' => false, 'description' => '只有 format=yscart、而且檔案沒有「匯出時的庫存」這一欄時有作用：false（預設）＝既有商品的庫存不寫（分不出是店家改的，還是匯出之後賣掉的）；true＝跟網站不同就改成檔案裡的數字。新增的商品、自己的表格一律照檔案。' ],
						'dry_run'        => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝只比對、預覽，不寫、不用核准。' ],
						'expected_rows'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => YSCartImportSheet::MAX_ITEMS, 'description' => '正式執行必填：dry_run 回的 total_rows（規格併進商品之後的件數）。' ],
						'file_hash'      => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => '正式執行必填：dry_run 回的 file_hash（確認是同一個檔案）。' ],
					]
				),
				'execute'       => [ self::class, 'import_file' ],
				'permission'    => [ self::class, 'permission' ],
				'validate'      => [ self::class, 'validate' ],
				'preview'       => [ self::class, 'approval_preview' ],
				'approval_when' => [ self::class, 'approval_when' ],
				'risk_when'     => [ self::class, 'risk_when' ],
				'risk_reason'   => '會一次匯入整個檔案的商品',
				'preview_when'  => [ self::class, 'dry' ],
			],
			'import-job-get'       => [
				'label'        => '查 YS CART 匯入工作',
				'description'  => '查從檔案匯入商品的背景工作：狀態、進度（created、updated、skipped、partial、uncertain、failed 各幾件）與每件結果。結果用 cursor 分頁（預設只列有錯誤或提醒的；only: all 全部列）；next_cursor 是 null 就到底了。uncertain＝可能已經寫入，先用 yscart-product-get 核對，不要直接再匯入。只看得到自己建立的工作（網站管理員看得到全部）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => $object(
					[
						'job_id' => $job_id,
						'cursor' => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => '上一頁回的 next_cursor（第一頁 0）。' ],
						'limit'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => YSImportJobReport::MAX_PAGE, 'default' => 50 ],
						'only'   => [ 'type' => 'string', 'enum' => [ 'problems', 'errors', 'all' ], 'default' => 'problems', 'description' => 'problems（預設）＝有錯誤或提醒的；errors＝只有沒寫好的；all＝全部。' ],
					],
					[ 'job_id' ]
				),
				'execute'      => [ YSImportJobReport::class, 'get' ],
				'permission'   => [ self::class, 'job_permission' ],
			],
			'import-job-cancel'    => [
				'label'        => '取消 YS CART 匯入工作',
				'description'  => '取消從檔案匯入商品的背景工作：還沒處理的商品不再匯入；已經寫好的留著（不會退回）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'manage_options',
				'idempotent'   => true,
				'input_schema' => $object( [ 'job_id' => $job_id ], [ 'job_id' ] ),
				'execute'      => [ YSImportJobReport::class, 'cancel' ],
				'permission'   => [ self::class, 'job_permission' ],
			],
		];
	}

	/* ───────────── 權限與核准 ───────────── */

	/**
	 * 商品頁看得到才能用；每一件能不能改，寫入前逐件再看（YSCartImportPlanner）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function permission( $input = null ) {
		unset( $input );
		return YSCartEnv::can( YSCartEnv::PAGE_PRODUCTS, '從檔案匯入商品' );
	}

	/**
	 * 工作工具：只看得到自己建立的（網站管理員看得到全部），而且只管 YS CART 的匯入工作。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function job_permission( $input = null ) {
		$can = YSCartEnv::can( YSCartEnv::PAGE_PRODUCTS, '查看匯入工作' );
		return true === $can ? YSImportJobReport::permission( $input, 'manage_options', YSCartImportFileRunner::KEY ) : $can;
	}

	/**
	 * 只有正式執行要核准（dry_run 不寫）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function approval_when( $input = null ): bool {
		return ! self::dry( $input );
	}

	/**
	 * 正式執行一律算破壞性：只有網站管理員能核准。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function risk_when( $input = null ): string {
		return self::dry( $input ) ? YSAbilityPolicy::RISK_WRITE : YSAbilityPolicy::RISK_DESTRUCTIVE;
	}

	/**
	 * 驗證（只讀）：檔案讀得到、對得起來；正式執行要跟 dry_run 時是同一個檔案，而且真的有東西要寫。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = YSCartImportFilePlan::make( $input );
		if ( is_wp_error( $plan ) || self::dry( $input ) ) {
			return is_wp_error( $plan ) ? $plan : true;
		}
		if ( ! isset( $input['expected_rows'], $input['file_hash'] ) ) {
			return new \WP_Error( 'ys_mcp_import_file_confirm', '正式執行要帶 expected_rows 與 file_hash（先用 dry_run: true 看結果，再把回傳的 total_rows、file_hash 帶回來）。' );
		}
		if ( (int) $input['expected_rows'] !== $plan['total'] ) {
			return new \WP_Error( 'ys_mcp_import_file_rows', "expected_rows 是 {$input['expected_rows']}，檔案現在是 {$plan['total']} 件商品（檔案可能換過）；請重新 dry_run。" );
		}
		if ( ! hash_equals( $plan['hash'], (string) $input['file_hash'] ) ) {
			return new \WP_Error( 'ys_mcp_import_file_changed', '檔案內容跟 dry_run 時不同（file_hash 對不上）；請重新 dry_run。' );
		}
		if ( 0 === $plan['counts']['create'] + $plan['counts']['update'] ) {
			return new \WP_Error( 'ys_mcp_import_nothing', "檔案裡沒有要寫的：{$plan['counts']['skip']} 件沒有要改的、{$plan['counts']['error']} 件不合格。" . ( $plan['counts']['error'] > 0 ? '不合格的原因用 dry_run: true 看 problems。' : '' ) . implode( '', self::marked( $plan ) ) );
		}
		return true;
	}

	/**
	 * 核准單：整個檔案各幾件、會改價格與上架的幾件、前幾件的改前 → 改後、不合格的。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function approval_preview( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$plan  = YSCartImportFilePlan::make( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$n    = $plan['counts'];
		$free = self::lines( $plan, 'free' );
		$says = self::mark_texts();
		$rows = [
			[ 'label' => YSAdminUi::pick( __( '檔案|匯入', 'ys-mcp' ) ), 'value' => sprintf( /* translators: 1: 檔案名稱 2: 幾件商品 3: 檔案有幾列 */ __( '%1$s，%2$s 件商品（%3$s）', 'ys-mcp' ), YSImportFileSource::label( $input ), $plan['total'], YSImportFileSource::rows_label( $plan['about'], $plan['csv_rows'] ) ) ],
			[ 'label' => __( '整個檔案', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 新增幾件 2: 更新幾件 3: 略過幾件 4: 不合格幾件 */ __( '新增 %1$s 件、更新 %2$s 件、略過 %3$s 件（沒有要改的）、不合格 %4$s 件（不會寫）', 'ys-mcp' ), $n['create'], $n['update'], $n['skip'], $n['error'] ), 'tone' => $n['error'] > 0 ? 'warning' : 'normal' ],
		];
		if ( '' !== $free ) {
			$rows[] = [ 'label' => $says['free'][0], 'value' => sprintf( /* translators: 1: 一句 2: 接著的一句 */ __( '%1$s。%2$s', 'ys-mcp' ), $free, $says['free'][1] ), 'tone' => 'danger' ];
		}
		$rows[] = [ 'label' => __( '會改價格', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 幾件商品 */ __( '%s 件', 'ys-mcp' ), $n['price'] ), 'tone' => $n['price'] > 0 ? 'danger' : 'normal' ];
		$rows[] = [ 'label' => __( '會上架', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 幾件商品 */ __( '%s 件', 'ys-mcp' ), $n['publish'] ), 'tone' => $n['publish'] > 0 ? 'danger' : 'normal' ];
		$rows[] = [ 'label' => __( '會改庫存', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 幾件商品 */ __( '%s 件', 'ys-mcp' ), $n['stock'] ), 'tone' => $n['stock'] > 0 ? 'warning' : 'normal' ];
		foreach ( array_diff_key( $says, [ 'free' => 1 ] ) as $mark => [ $label, $text ] ) {
			if ( isset( $plan['marks'][ $mark ] ) ) {
				$rows[] = [ 'label' => $label, 'value' => sprintf( /* translators: 1: 一句 2: 接著的一句 */ __( '%1$s。%2$s', 'ys-mcp' ), self::lines( $plan, $mark ), $text ), 'tone' => 'warning' ];
			}
		}
		$shown = 0;
		$bad   = [];
		foreach ( $plan['items'] as $item ) {
			if ( 'error' === $item['action'] ) {
				if ( count( $bad ) < self::APPROVAL_PROBLEMS ) {
					$bad[] = sprintf( /* translators: 1: 行號 2: 商品名稱 3: 原因 */ __( '第 %1$s 行「%2$s」：%3$s', 'ys-mcp' ), $item['line'], self::name( $item ), implode( __( '；', 'ys-mcp' ), array_slice( $item['errors'], 0, 3 ) ) );
				}
			} elseif ( [] !== $item['changes'] ) {
				++$shown;
				$rows[] = [
					'label' => 'create' === $item['action']
						/* translators: %s: 名稱 */
						? sprintf( __( '新增「%s」', 'ys-mcp' ), self::name( $item ) )
						/* translators: 1: 商品 ID 2: 商品名稱 */
						: sprintf( __( '更新 #%1$s「%2$s」', 'ys-mcp' ), $item['id'], self::name( $item ) ),
					'value' => mb_substr( implode( "\n", array_merge( $item['changes'], array_map( static fn( string $note ): string => sprintf( /* translators: %s: 提醒的一句話 */ __( '※ %s', 'ys-mcp' ), $note ), $item['notes'] ) ) ), 0, 3800 ),
					'tone'  => $item['price'] || $item['publish'] ? 'danger' : 'warning',
				];
			}
		}
		$rest = $n['create'] + $n['update'] - $shown;
		if ( $rest > 0 ) {
			$rows[] = [ 'label' => __( '其他', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 幾件 */ __( '還有 %s 件會寫入，沒有逐件列出。每一件寫入前會再檢查一次，不合格的不寫，記在工作結果裡（yscart-import-job-get）。', 'ys-mcp' ), $rest ) ];
		}
		if ( [] !== $bad ) {
			$rows[] = [ 'label' => __( '不合格（不會寫）', 'ys-mcp' ), 'value' => mb_substr( implode( "\n", $bad ), 0, 3800 ) . ( $n['error'] > count( $bad ) ? "\n" . sprintf( /* translators: %s: 幾件 */ __( '…共 %s 件', 'ys-mcp' ), $n['error'] ) : '' ), 'tone' => 'warning' ];
		}
		$warnings = [ __( '核准後在背景逐件寫入：一件失敗不影響其他件，已經寫好的不會退回。核准之後商品被別人改過，那一件不寫。', 'ys-mcp' ) ];
		if ( $n['price'] > 0 || $n['publish'] > 0 ) {
			$warnings[] = __( '改價格和上架會馬上影響顧客看到的商品與結帳金額，請先確認上面的數字。', 'ys-mcp' );
		}
		return [
			'summary'  => '' === $free
				/* translators: 1: 總共幾件 2: 新增 3: 更新 4: 略過 5: 不合格 6: 會改價格幾件 7: 會上架幾件 */
				? sprintf( __( '從檔案匯入 YS CART 商品 %1$s 件：新增 %2$s、更新 %3$s、略過 %4$s、不合格 %5$s；%6$s 件會改價格、%7$s 件會上架', 'ys-mcp' ), $plan['total'], $n['create'], $n['update'], $n['skip'], $n['error'], $n['price'], $n['publish'] )
				/* translators: 1: 總共幾件 2: 新增 3: 更新 4: 略過 5: 不合格 6: 會變成 0 元幾件 7: 會改價格幾件 8: 會上架幾件 */
				: sprintf( __( '從檔案匯入 YS CART 商品 %1$s 件：新增 %2$s、更新 %3$s、略過 %4$s、不合格 %5$s；會變成 0 元 %6$s 件、%7$s 件會改價格、%8$s 件會上架', 'ys-mcp' ), $plan['total'], $n['create'], $n['update'], $n['skip'], $n['error'], count( $plan['marks']['free'] ), $n['price'], $n['publish'] ),
			'rows'     => $rows,
			'warnings' => array_slice( array_merge( $warnings, $plan['warnings'] ), 0, 20 ),
			// 伺服器端紀錄（不顯示）：每一件的指紋，核准後建立工作時再比。
			YSApprovalPreview::STATE_KEY => YSImportApproval::state( array_map( [ YSCartImportFilePlan::class, 'fingerprint' ], $plan['items'] ) ),
		];
	}

	/* ───────────── 執行 ───────────── */

	/**
	 * yscart-products-import-file。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function import_file( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$check = self::validate( $input );
		if ( true !== $check ) {
			return $check;
		}
		$plan = YSCartImportFilePlan::make( $input );
		YSCartImportFilePlan::forget();
		if ( self::dry( $input ) ) {
			return self::dry_run( $plan );
		}
		$approval = YSImportApproval::approval_id();
		$expect   = $approval > 0 ? YSImportApproval::fingerprints( $approval ) : [];
		if ( null === $expect || ( $approval > 0 && count( $expect ) !== $plan['total'] ) ) {
			return new \WP_Error( 'ys_mcp_import_state_missing', '核准單沒有記下（或對不上）整個檔案的比對結果，沒有建立工作；請重新 dry_run 再送出，開一張新的核准單。' );
		}
		$rows = [];
		foreach ( $plan['items'] as $i => $item ) {
			unset( $plan['items'][ $i ] );
			// 核准時跟現在比：不一樣＝核准之後商品被改過，那一件不寫；現在已經沒有要改的照略過。
			if ( isset( $expect[ $i ] ) && in_array( $item['action'], [ 'create', 'update' ], true ) && ! hash_equals( $expect[ $i ], YSCartImportFilePlan::fingerprint( $item ) ) ) {
				$item = [
					'action' => 'error',
					'row'    => [],
					'was'    => [],
					'errors' => [ YSCartImportFileRunner::CHANGED ],
				] + $item;
			}
			$rows[] = array_intersect_key( $item, array_flip( [ 'line', 'action', 'id', 'sku', 'name', 'hash', 'row', 'was', 'why', 'errors', 'notes' ] ) );
		}
		$job = YSImportFileJob::create(
			[
				'runner' => YSCartImportFileRunner::KEY,
				'source' => YSImportFileSource::label( $input ) . ( isset( $plan['about']['sheet'] ) ? "，工作表「{$plan['about']['sheet']}」" : '' ),
				'format' => (string) ( $input['format'] ?? 'yscart' ),
				'hash'   => $plan['hash'],
			],
			$rows,
			null,
			YSCartImportFileRunner::ACTIONS
		);
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		return [
			'job_id'     => $job,
			'status'     => YSImportJobs::STATUS_QUEUED,
			'total_rows' => count( $rows ),
			'message'    => '已排進背景執行（' . count( $rows ) . ' 件，其中 ' . ( $plan['counts']['create'] + $plan['counts']['update'] ) . ' 件要寫）。用 yscart-import-job-get 查 job_id 的進度與每件結果；要停用 yscart-import-job-cancel。執行期間不能同時用 yscart-products-import。',
		];
	}

	/**
	 * dry_run 的結果。
	 *
	 * @param array<string, mixed> $plan YSCartImportFilePlan::make()。
	 * @return array<string, mixed>
	 */
	private static function dry_run( array $plan ): array {
		$rows     = [];
		$skipped  = [];
		$problems = [];
		foreach ( $plan['items'] as $item ) {
			$one = [
				'row'        => $item['line'],
				'product_id' => $item['id'] > 0 ? $item['id'] : null,
				'sku'        => $item['sku'],
				'name'       => $item['name'],
			];
			if ( 'error' === $item['action'] ) {
				if ( count( $problems ) < self::MAX_PROBLEMS ) {
					$problems[] = $one + [ 'errors' => $item['errors'] ];
				}
			} elseif ( [] !== $item['changes'] ) {
				$rows[] = $one + [
					'action'  => $item['action'],
					'changes' => $item['changes'],
					'notes'   => $item['notes'],
				];
			} elseif ( 'skip' === $item['action'] && ( [] !== $item['notes'] || YSCartImportFilePlan::SAME !== $item['why'] ) && count( $skipped ) < self::MAX_PROBLEMS ) {
				$skipped[] = $one + [
					'why'   => $item['why'],
					'notes' => $item['notes'],
				];
			}
		}
		$n     = $plan['counts'];
		$write = $n['create'] + $n['update'];
		return [
			'total_rows' => $plan['total'],
			'csv_rows'   => $plan['csv_rows'],
			'file_hash'  => $plan['hash'],
		] + $plan['about'] + [
			'match_by'    => $plan['match_by'],
			'on_existing' => $plan['on_existing'],
			'columns'     => $plan['columns'],
			'estimate'    => [
				'create'        => $n['create'],
				'update'        => $n['update'],
				'skip'          => $n['skip'],
				'error'         => $n['error'],
				'price_changes' => $n['price'],
				'publish'       => $n['publish'],
				'stock_changes' => $n['stock'],
				'zero_price'    => count( $plan['marks']['free'] ?? [] ),
			],
			'rows'        => $rows,
			'problems'    => $problems,
			'skipped'     => $skipped,
			'warnings'    => array_merge( self::marked( $plan ), $plan['warnings'] ),
			'next'        => 0 === $write
				? ( $n['error'] > 0 ? '沒有可以寫的。請照 problems 修正檔案再試一次。' : ( isset( $plan['marks']['stock_kept'] ) ? '沒有可以寫的，只有庫存跟網站不同（看 warnings）。' : '整個檔案都跟網站上一樣，沒有要改的，不用匯入。' ) )
				: '確認沒問題後，同樣的參數拿掉 dry_run、加上 expected_rows: ' . $plan['total'] . ' 與 file_hash 正式執行（要網站管理員核准）。' . ( $n['error'] > 0 ? "不合格的 {$n['error']} 件不會寫，其他照寫；要一起寫請先修正檔案。" : '' ),
		];
	}

	/* ───────────── 小工具 ───────────── */

	/**
	 * 核准單單獨一列、dry_run 的 warnings 也要說的（YSCartImportFilePlan::make() 的 marks）=> 名稱、說明（1.8.0：目前畫面的語言）。
	 * free 是會讓顧客不用付錢的，核准單放在「會改價格」前面、用紅色。
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function mark_texts(): array {
		return [
			'free'       => [ __( '會變成 0 元', 'ys-mcp' ), __( '寫完之後顧客不用付錢就能買。', 'ys-mcp' ) ],
			'same_sale'  => [ __( '特價跟售價一樣，當成沒有特價', 'ys-mcp' ), __( '網站上原本有特價的會清掉，特價期間也一起清掉。', 'ys-mcp' ) ],
			'same_sku'   => [ __( '改成別件已經在用的貨號', 'ys-mcp' ), __( '會寫入，但之後用貨號匯入會對到好幾件。', 'ys-mcp' ) ],
			'unpriced'   => [ __( '沒有售價，先存成草稿', 'ys-mcp' ), __( '補上售價之後再上架。', 'ys-mcp' ) ],
			'stock_kept' => [ __( '庫存跟網站不同，沒有寫', 'ys-mcp' ), __( '檔案沒有「匯出時的庫存」，分不出是你改的，還是匯出之後賣掉的。要以檔案為準，帶 overwrite_stock: true。', 'ys-mcp' ) ],
		];
	}

	/**
	 * 是不是 dry_run（preview_when：只預覽、什麼都不寫，不用核准）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function dry( $input = null ): bool {
		return is_array( $input ) && true === ( $input['dry_run'] ?? false );
	}

	/**
	 * 每一種要單獨說的一句話（dry_run 的 warnings）。
	 *
	 * @param array<string, mixed> $plan YSCartImportFilePlan::make()。
	 * @return string[]
	 */
	private static function marked( array $plan ): array {
		$out = [];
		foreach ( self::mark_texts() as $mark => [ $label, $text ] ) {
			if ( isset( $plan['marks'][ $mark ] ) ) {
				$out[] = sprintf( /* translators: 1: 一句 2: 接著的一句 */ __( '%1$s。%2$s', 'ys-mcp' ), $label . ' ' . self::lines( $plan, $mark ), $text );
			}
		}
		return $out;
	}

	/**
	 * 幾件、第幾行；沒有回空字串。
	 *
	 * @param array<string, mixed> $plan YSCartImportFilePlan::make()。
	 * @param string               $mark mark_texts() 的鍵。
	 */
	private static function lines( array $plan, string $mark ): string {
		$lines = $plan['marks'][ $mark ] ?? [];
		$n     = count( $lines );
		if ( 0 === $n ) {
			return '';
		}
		$list = implode( __( '、', 'ys-mcp' ), array_slice( $lines, 0, self::MAX_LINES ) );
		return $n > self::MAX_LINES
			/* translators: 1: 幾件商品 2: 前幾件的行號 */
			? sprintf( __( '%1$s 件（第 %2$s 行等 %1$s 件）', 'ys-mcp' ), $n, $list )
			/* translators: 1: 幾件商品 2: 行號 */
			: sprintf( __( '%1$s 件（第 %2$s 行）', 'ys-mcp' ), $n, $list );
	}

	/**
	 * 一件的稱呼：名稱，沒有就貨號。
	 *
	 * @param array<string, mixed> $item 一件。
	 */
	private static function name( array $item ): string {
		return mb_substr( '' !== $item['name'] ? $item['name'] : $item['sku'], 0, 60 );
	}
}
