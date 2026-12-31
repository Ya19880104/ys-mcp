<?php
/**
 * 工具：woocommerce-products-import-preview（讀）、woocommerce-products-import（寫）。
 *
 * - preview：最多 100 列，每列判斷建立／更新／略過、驗證、列出前 → 後，不寫。
 * - import：最多 50 列。任何一列會變成上架（publish、private）或更新已上架的商品 → 依輸入算破壞性（risk_when），
 *   一定要核准、而且只有網站管理員能核准；只建或改草稿、待審 → 自動。
 *   要核准時（或授權設成要核准）有任何一列不合格就不開單；不用核准時，不合格的列回錯誤、其他列照寫（每列各自成敗，失敗的整列退回）。
 *   核准單記下每列的比對指紋（YSWooImportApproval）：執行時重新規劃，比對到的商品跟核准時不同的那一列不寫。
 *   每列寫入時帶半成品標記（YSWooImportPartial，簽過、工作認領）：程序在寫到一半時被砍掉，下次匯入前核對通過的移到垃圾桶。
 *   圖片網址在背景下載（回 image_job_id，用 woocommerce-import-job-get 查）。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Import\YSImportImageJob;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;
use YangSheep\MCP\Tools\WooCommerce\YSWooPermission;

defined( 'ABSPATH' ) || exit;

final class YSWooImportTools {

	public const ABILITY = 'ys-mcp/woocommerce-products-import';

	/** 預覽每列最多列幾個前 → 後。 */
	private const MAX_CHANGES = 40;

	/** dry_run 一件商品最多列幾個變體的前 → 後。 */
	private const MAX_VARIATIONS = 20;

	/** @var array<string, array<string, mixed>> 同一個請求裡驗證、核准判斷、預覽共用的規劃（執行時一律重新規劃）。 */
	private static array $cache = [];

	/**
	 * 工具定義（YSWooCommercePack 合併）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$rows = static fn( int $max ): array => [
			'type'        => 'array',
			'minItems'    => 1,
			'maxItems'    => $max,
			'items'       => YSWooImportSchema::row(),
			'description' => "要匯入的商品（每列一個商品；可變商品的變體寫在該列的 variations），最多 {$max} 列。",
		];
		return [
			'products-import-preview' => [
				'label'        => '預覽商品匯入',
				'description'  => '匯入前先看結果（不寫）：每列會建立、更新或略過、比對到哪個商品、每個欄位改之前 → 改之後、要新增的分類、錯誤與警告、整批要不要核准。最多 100 列；格式同 woocommerce-products-import。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_products',
				'input_schema' => YSWooImportSchema::object( array_merge( [ 'rows' => $rows( YSWooImportPlanner::MAX_PREVIEW_ROWS ) ], YSWooImportSchema::options() ), [ 'rows' ] ),
				'execute'      => [ self::class, 'preview_tool' ],
				'permission'   => [ self::class, 'permission' ],
			],
			'products-import'         => [
				'label'          => '批次建立或更新商品',
				'description'    => '一次建立或更新最多 50 個商品（取代 CSV 匯入）：簡單、可變（含變體）、外部、組合商品；分類／標籤／品牌（id 或「父 > 子」路徑）、屬性、圖片網址（背景下載）、追加與交叉銷售、自訂欄位（fields）、Rank Math SEO（rank_math）。'
					. '用 match_by 比對既有商品（sku 預設、id、global_unique_id、import_key），update_fields 只改指定欄位群。新增的商品預設是草稿。'
					. '會上架（publish、private）或改到已上架的商品算破壞性操作：一定要核准，而且只有網站管理員能核准（「我的核准單」不能核准）；只建或改草稿、待審自動執行。要核准時有任何一列不合格就不開單。先用 woocommerce-products-import-preview 看結果。'
					. '核准後執行前會重新比對，比對到的商品跟核准時不同（被改過、刪掉或新增了同 SKU）的那一列不寫，要重新預覽。'
					. '每列各自成敗（失敗的列整列退回）；回傳每列結果與圖片背景工作的 image_job_id（用 woocommerce-import-job-get 查）。',
				'risk'           => YSAbilityPolicy::RISK_WRITE,
				'capability'     => 'edit_products',
				'idempotent'     => false, // 沒有比對值的列每次都新增。
				'input_schema'   => YSWooImportSchema::object( array_merge( [ 'rows' => $rows( YSWooImportPlanner::MAX_ROWS ) ], YSWooImportSchema::options() ), [ 'rows' ] ),
				'execute'        => [ self::class, 'import' ],
				'permission'     => [ self::class, 'permission' ],
				'validate'       => [ self::class, 'validate' ],
				'preview'        => [ self::class, 'approval_preview' ],
				'approval_when'  => [ self::class, 'approval_when' ],
				'risk_when'      => [ self::class, 'risk_when' ],
				'risk_reason'    => '會把商品上架，或改到已上架的商品',
			],
		];
	}

	/**
	 * 工具層權限：edit_products（逐個商品的 edit_product、上架的 publish_products、分類權限在規劃裡逐列檢查）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function permission( $input = null ) {
		unset( $input );
		return YSPermission::cap( YSWooPermission::type_cap( 'edit_posts', 'product' ), '匯入商品' );
	}

	/**
	 * 規劃（驗證、核准判斷、預覽共用快取）。
	 *
	 * @param mixed $input 輸入。
	 * @param bool  $fresh 不用快取。
	 * @return array<string, mixed>
	 */
	public static function plan( $input, bool $fresh = false ): array {
		$input = is_array( $input ) ? $input : [];
		$rows  = is_array( $input['rows'] ?? null ) ? $input['rows'] : [];
		$key   = md5( (string) wp_json_encode( $input ) . '|' . get_current_user_id() );
		if ( ! $fresh && isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$plan               = YSWooImportPlanner::plan( $rows, YSWooImportPlanner::options( $input ) );
		self::$cache        = [ $key => $plan ];
		return $plan;
	}

	/**
	 * 清掉規劃快取（測具與執行後用）。
	 */
	public static function forget(): void {
		self::$cache = [];
	}

	/**
	 * products-import-preview。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview_tool( $input = null ) {
		$plan = self::plan( $input, true );
		$out  = [
			'summary' => [
				'rows'               => count( $plan['rows'] ),
				'create'             => $plan['counts']['create'],
				'update'             => $plan['counts']['update'],
				'skip'               => $plan['counts']['skip'],
				'error'              => $plan['counts']['error'],
				'needs_approval'     => $plan['live'],
				'images_to_download' => $plan['image_pending'],
			],
			'rows'    => [],
		];
		if ( $plan['price_conflicts'] > 0 ) {
			$out['summary']['price_conflicts'] = $plan['price_conflicts'];
		}
		foreach ( $plan['rows'] as $p ) {
			$out['rows'][] = self::row_summary( $p, true );
		}
		$out['next'] = $plan['counts']['error'] > 0
			? '有 ' . $plan['counts']['error'] . ' 列不合格，修正後再預覽；' . ( $plan['live'] ? '這批要核准，有不合格的列時不會開單。' : '直接匯入時不合格的列會略過。' )
			: ( $plan['live'] ? '用 woocommerce-products-import 匯入（這批會上架或改到已上架商品，要網站管理員核准）。' : '用 woocommerce-products-import 匯入（只有草稿或待審，會直接執行）。' );
		return $out;
	}

	/**
	 * 核准前驗證：要核准（條件或授權）時任何一列不合格就不開單。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$plan = self::plan( $input );
		if ( $plan['invalid'] <= 0 ) {
			if ( 0 === $plan['counts']['create'] + $plan['counts']['update'] ) {
				return new \WP_Error( 'ys_mcp_import_nothing', '沒有要建立或更新的商品（全部略過）。' );
			}
			return true;
		}
		if ( ! $plan['live'] && ! self::configured_approval() ) {
			return true; // 不用核准：不合格的列在執行時回錯誤、其他照寫。
		}
		return new \WP_Error( 'ys_mcp_import_invalid_rows', '有 ' . $plan['invalid'] . ' 列不合格，這批要核准，所以整批不開單：' . self::error_text( $plan['rows'] ), [ 'details' => [ 'rows' => self::error_rows( $plan['rows'] ) ] ] );
	}

	/**
	 * 條件核准：任何一列會上架或改到已上架的商品。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function approval_when( $input = null ): bool {
		return (bool) self::plan( $input )['live'];
	}

	/**
	 * 依輸入升級風險：任何一列會上架或改到已上架的商品 → 破壞性（只有網站管理員能核准，YSToolCaller::input_escalation）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function risk_when( $input = null ): string {
		return self::plan( $input )['live'] ? YSAbilityPolicy::RISK_DESTRUCTIVE : YSAbilityPolicy::RISK_WRITE;
	}

	/**
	 * 核准單預覽：每列一行（動作、商品、主要的前 → 後）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function approval_preview( $input = null ): array {
		$plan = self::plan( $input );
		$c    = $plan['counts'];
		$rows = self::price_rule_row( $input );
		$warn = [];
		foreach ( array_slice( $plan['rows'], 0, 55 ) as $p ) {
			$rows[] = self::approval_row( $p );
			foreach ( array_slice( (array) $p['warnings'], 0, 2 ) as $w ) {
				$warn[] = sprintf( /* translators: 1: 列號 2: 原因 */ __( '第 %1$s 列：%2$s', 'ys-mcp' ), $p['line'], $w );
			}
		}
		if ( count( $plan['rows'] ) > 55 ) {
			$rows[] = [ 'label' => __( '其他', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '還有 %s 列沒有列出。', 'ys-mcp' ), count( $plan['rows'] ) - 55 ) ];
		}
		if ( $plan['image_pending'] > 0 ) {
			$warn[] = sprintf( /* translators: %s: 內容 */ __( '有 %s 張圖片要從網址背景下載；已上架商品的舊圖會留到新圖下載完才換。', 'ys-mcp' ), $plan['image_pending'] );
		}
		$live = count( array_filter( $plan['rows'], static fn( array $p ): bool => (bool) $p['live'] ) );
		return [
			'summary'  => $c['error'] > 0 ? sprintf( /* translators: 1: 內容 2: 內容 3: 內容 4: 內容 5: 內容 */ __( '商品匯入：建立 %1$s、更新 %2$s、略過 %3$s、不合格 %4$s；其中 %5$s 個會上架或改到已上架的商品。', 'ys-mcp' ), $c['create'], $c['update'], $c['skip'], $c['error'], $live ) : sprintf( /* translators: 1: 內容 2: 內容 3: 內容 4: 內容 */ __( '商品匯入：建立 %1$s、更新 %2$s、略過 %3$s；其中 %4$s 個會上架或改到已上架的商品。', 'ys-mcp' ), $c['create'], $c['update'], $c['skip'], $live ),
			'rows'     => $rows,
			'warnings' => array_slice( array_values( array_unique( $warn ) ), 0, 20 ),
			// 伺服器端紀錄（不顯示）：每列的比對指紋，執行時重新規劃再比（YSWooImportApproval）。
			YSApprovalPreview::STATE_KEY => YSWooImportApproval::state( array_map( static fn( array $p ): string => YSWooImportPlanner::fingerprint( $p ), $plan['rows'] ) ),
		];
	}

	/**
	 * products-import。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function import( $input = null ) {
		// 先清掉中斷留下的半成品（YSWooImportPartial），再重新規劃。
		YSWooImportPartial::clean();
		$plan = self::plan( $input, true );
		self::forget();
		// 經核准執行：每列跟核准時的比對指紋比，對不上的不寫（審查 3）。
		$approval = YSWooImportApproval::approval_id();
		if ( $approval > 0 ) {
			$expect = YSWooImportApproval::fingerprints( $approval );
			foreach ( $plan['rows'] as $k => $p ) {
				if ( 'error' === $p['action'] ) {
					continue;
				}
				$now  = YSWooImportPlanner::fingerprint( $p );
				$want = null !== $expect ? ( $expect[ (int) $p['index'] ] ?? null ) : null;
				if ( $want !== $now ) {
					$plan['rows'][ $k ]['errors'][] = null === $expect ? YSWooImportApproval::MISSING : YSWooImportApproval::mismatch( (string) $want, $now );
					$plan['rows'][ $k ]['action']   = 'error';
				}
			}
		}
		// 有要新建的商品或變體：另建一筆同步匯入的工作紀錄，半成品標記與認領掛在它下面（W1；結束時沒留下認領就刪掉）。
		$marks = '';
		if ( self::creates_objects( $plan['rows'] ) ) {
			$marks = YSWooImportPartial::sync_job();
			if ( '' === $marks ) {
				return new \WP_Error( 'ys_mcp_import_job_write', '工作資料寫不進資料庫（資料表 ' . YSImportJobs::table() . '），沒有寫入任何商品。請再送一次；一直出現請網站管理員檢查資料庫（這張資料表要能寫入）。' );
			}
		}
		$job       = '';
		$image_job = static function () use ( &$job ): string {
			if ( '' === $job ) {
				$job = YSImportJobs::create( YSImportJobs::TYPE_IMAGES, [ 'source' => 'woocommerce-products-import' ] );
			}
			return $job;
		};
		$results = [];
		$objects = [];
		try {
			foreach ( $plan['rows'] as $p ) {
				$res       = YSWooImportWriter::write( $p, $image_job, '' !== $marks ? YSWooImportPartial::job_tag( $marks, (int) $p['index'] ) : '' );
				$objects   = array_merge( $objects, $res['image_objects'] );
				$results[] = $res;
			}
		} finally {
			YSWooImportPartial::finish_sync( $marks );
		}
		// 延後的關聯（指到同一批後面才建的 SKU）。
		foreach ( $results as $k => $res ) {
			if ( in_array( $res['action'], [ 'created', 'updated' ], true ) && [] !== $res['deferred'] ) {
				$missing = YSWooImportLinks::apply_deferred( (int) $res['product_id'], $res['deferred'] );
				if ( [] !== $missing ) {
					$results[ $k ]['warnings'][] = '關聯商品找不到 ' . implode( '、', $missing ) . '（那幾列沒有寫成功），略過。';
				}
			}
		}
		if ( '' !== $job ) {
			if ( [] !== $objects ) {
				YSImportImageJob::start( $job, $objects );
			} else {
				YSImportJobs::mark_finished( $job, YSImportJobs::STATUS_DONE, '沒有要下載的圖片。' );
			}
		}
		$counts = [
			'created' => 0,
			'updated' => 0,
			'skipped' => 0,
			'failed'  => 0,
		];
		$rows   = [];
		foreach ( $results as $res ) {
			++$counts[ $res['action'] ];
			$rows[] = [
				'row'        => $res['row'],
				'action'     => $res['action'],
				'product_id' => $res['product_id'] > 0 ? $res['product_id'] : null,
				'sku'        => $res['sku'],
				'name'       => $res['name'],
				'errors'     => array_values( $res['errors'] ),
				'warnings'   => array_values( $res['warnings'] ),
			] + ( [] !== $res['notes'] ? [ 'notes' => array_values( $res['notes'] ) ] : [] );
		}
		if ( $plan['price_conflicts'] > 0 ) {
			$counts['price_conflicts'] = $plan['price_conflicts'];
		}
		$out = [
			'summary'        => $counts,
			'rows'           => $rows,
			'image_job_id'   => [] !== $objects ? $job : null,
			'images_pending' => [] !== $objects ? count( $objects ) : 0,
			'message'        => "建立 {$counts['created']}、更新 {$counts['updated']}、略過 {$counts['skipped']}、失敗 {$counts['failed']}。"
				. ( [] !== $objects ? '圖片在背景下載（' . count( $objects ) . ' 個商品或變體），用 woocommerce-import-job-get 查 image_job_id。' : '' ),
		];
		return $out;
	}

	/**
	 * 有沒有會寫入、而且要新建商品或變體的列。
	 *
	 * @param array<int, array<string, mixed>> $rows 規劃的列。
	 */
	private static function creates_objects( array $rows ): bool {
		foreach ( $rows as $p ) {
			if ( ! in_array( $p['action'] ?? '', [ 'create', 'update' ], true ) || [] !== (array) ( $p['errors'] ?? [] ) ) {
				continue;
			}
			if ( 'create' === $p['action'] ) {
				return true;
			}
			foreach ( (array) ( $p['variations'] ?? [] ) as $v ) {
				if ( (int) ( $v['id'] ?? 0 ) <= 0 ) {
					return true;
				}
			}
		}
		return false;
	}

	/* ───────────── 共用 ───────────── */

	/**
	 * 授權設成要核准（綁定的這個代理）。
	 */
	public static function configured_approval(): bool {
		if ( ! class_exists( YSToolCatalog::class ) ) {
			return false;
		}
		$entry = YSToolCatalog::find_granted( YSAbilityPolicy::tool_name( self::ABILITY ) );
		return is_array( $entry ) && YSAbilityPolicy::MODE_APPROVAL === ( $entry['mode'] ?? '' );
	}

	/**
	 * 一列的摘要（預覽工具、檔案匯入的 dry_run）。
	 *
	 * @param array<string, mixed> $p       規劃。
	 * @param bool                 $changes 附前 → 後。
	 * @return array<string, mixed>
	 */
	public static function row_summary( array $p, bool $changes ): array {
		$out = [
			'row'        => $p['line'],
			'action'     => $p['action'],
			'product_id' => $p['product_id'] > 0 ? $p['product_id'] : null,
			'type'       => $p['type'],
			'sku'        => $p['sku'],
			'name'       => $p['name'],
			'status'     => '' !== $p['status_before'] && $p['status_before'] !== $p['status_after'] ? $p['status_before'] . ' → ' . $p['status_after'] : $p['status_after'],
			'needs_approval' => (bool) $p['live'],
			'errors'     => array_values( $p['errors'] ),
			'warnings'   => array_values( $p['warnings'] ),
		];
		if ( [] !== (array) ( $p['notes'] ?? [] ) ) {
			$out['notes'] = array_values( $p['notes'] );
		}
		if ( [] !== $p['term_creates'] ) {
			$out['will_create_terms'] = $p['term_creates'];
		}
		if ( [] !== $p['variations'] ) {
			$out['variations'] = [
				'create' => count( array_filter( $p['variations'], static fn( array $v ): bool => 0 === (int) $v['id'] ) ),
				'update' => count( array_filter( $p['variations'], static fn( array $v ): bool => (int) $v['id'] > 0 ) ),
			];
		}
		if ( $p['image_pending'] > 0 ) {
			$out['images_to_download'] = $p['image_pending'];
		}
		if ( $changes && in_array( $p['action'], [ 'create', 'update' ], true ) ) {
			$out['changes'] = [];
			foreach ( array_slice( YSWooImportLabels::sort( $p['changes'] ), 0, self::MAX_CHANGES ) as [ $field, $before, $after ] ) {
				$out['changes'][] = [
					'field'  => $field,
					'before' => $before,
					'after'  => $after,
				];
			}
			if ( count( $p['changes'] ) > self::MAX_CHANGES ) {
				$out['changes_more'] = count( $p['changes'] ) - self::MAX_CHANGES;
			}
			$list = self::variation_changes( (array) $p['variations'] );
			if ( [] !== $list ) {
				$out['variations']['changes'] = array_slice( $list, 0, self::MAX_VARIATIONS );
				if ( count( $list ) > self::MAX_VARIATIONS ) {
					$out['variations']['changes_more'] = count( $list ) - self::MAX_VARIATIONS;
				}
			}
		}
		return $out;
	}

	/**
	 * 核准單：選了「價格不一樣時照哪邊」就在最前面寫一行（沒選不寫）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<int, array{label: string, value: string}>
	 */
	public static function price_rule_row( $input ): array {
		$rule = YSWooImportPlanner::options( $input )['on_price_conflict'];
		if ( 'error' === $rule ) {
			return [];
		}
		return [
			[
				'label' => __( '價格跟自訂欄位算出的不一樣時', 'ys-mcp' ),
				'value' => 'row' === $rule ? __( '照匯入資料給的原價、特價寫', 'ys-mcp' ) : __( '用自訂欄位算出的價格寫，匯入資料給的不用', 'ys-mcp' ),
			],
		];
	}

	/**
	 * 變體的價格、庫存、狀態、貨號前 → 後（dry_run 給 AI 看）；都不動的不列。
	 *
	 * @param array<int, array<string, mixed>> $list 規劃的變體。
	 * @return array<int, array<string, mixed>>
	 */
	private static function variation_changes( array $list ): array {
		$out = [];
		foreach ( $list as $v ) {
			$changes = YSWooImportLabels::variation_changes( $v );
			if ( [] === $changes ) {
				continue;
			}
			$out[] = [
				'id'      => (int) $v['id'] > 0 ? (int) $v['id'] : null,
				'name'    => $v['name'],
				'changes' => array_map(
					static fn( array $c ): array => [
						'field'  => $c[0],
						'before' => $c[1],
						'after'  => $c[2],
					],
					$changes
				),
			];
		}
		return $out;
	}

	/**
	 * 核准單的一行。
	 *
	 * @param array<string, mixed> $p 規劃。
	 * @return array{label: string, value: string, tone?: string}
	 */
	public static function approval_row( array $p ): array {
		$what = [
			'create' => YSAdminUi::pick( __( '建立|匯入', 'ys-mcp' ) ),
			'update' => sprintf( /* translators: %s: ID */ __( '更新 #%s', 'ys-mcp' ), $p['product_id'] ),
			'skip'   => __( '略過', 'ys-mcp' ),
			'error'  => __( '不合格', 'ys-mcp' ),
		][ $p['action'] ] ?? $p['action'];
		$parts = [];
		if ( 'error' === $p['action'] ) {
			$parts[] = implode( ' ', array_slice( (array) $p['errors'], 0, 3 ) );
		} else {
			foreach ( array_slice( YSWooImportLabels::sort( $p['changes'] ), 0, 25 ) as [ $field, $before, $after ] ) {
				$parts[] = YSWooImportLabels::line( $field, $before, $after, 'create' === $p['action'] );
				if ( 'variations' === $field ) {
					$parts = array_merge( $parts, YSWooImportLabels::variations( (array) $p['variations'] ) );
				}
			}
			if ( count( $p['changes'] ) > 25 ) {
				$parts[] = sprintf( /* translators: %s: 數量 */ __( '…還有 %s 項', 'ys-mcp' ), count( $p['changes'] ) - 25 );
			}
		}
		$tone = 'normal';
		if ( 'error' === $p['action'] ) {
			$tone = 'danger';
		} elseif ( $p['live'] ) {
			$tone = 'warning';
		}
		return [
			'label' => mb_substr( sprintf( /* translators: 1: 列號 2: 內容 3: 名稱 4: 內容 */ __( '第 %1$s 列 %2$s「%3$s」%4$s', 'ys-mcp' ), $p['line'], $what, $p['name'], '' !== $p['sku'] ? ' ' . $p['sku'] : '' ), 0, 80 ),
			'value' => mb_substr( implode( "\n", $parts ), 0, 3900 ),
			'tone'  => $tone,
		];
	}

	/**
	 * 錯誤文字（前 10 列）。
	 *
	 * @param array<int, array<string, mixed>> $rows 規劃。
	 */
	public static function error_text( array $rows ): string {
		$out = [];
		foreach ( $rows as $p ) {
			if ( 'error' === $p['action'] ) {
				$out[] = sprintf( /* translators: 1: 列號 2: 清單 */ __( '第 %1$s 列：%2$s', 'ys-mcp' ), $p['line'], implode( ' ', array_slice( (array) $p['errors'], 0, 3 ) ) );
			}
		}
		return implode( __( '；', 'ys-mcp' ), array_slice( $out, 0, 10 ) ) . ( count( $out ) > 10 ? sprintf( /* translators: %s: 數量 */ __( '（還有 %s 列）', 'ys-mcp' ), count( $out ) - 10 ) : '' );
	}

	/**
	 * 不合格的列（給 AI 的 details）。
	 *
	 * @param array<int, array<string, mixed>> $rows 規劃。
	 * @return array<int, array{row: int, errors: string[]}>
	 */
	private static function error_rows( array $rows ): array {
		$out = [];
		foreach ( $rows as $p ) {
			if ( 'error' === $p['action'] ) {
				$out[] = [
					'row'    => (int) $p['line'],
					'errors' => array_values( (array) $p['errors'] ),
				];
			}
		}
		return array_slice( $out, 0, 50 );
	}
}
