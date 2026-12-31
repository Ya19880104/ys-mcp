<?php
/**
 * 文章批次匯入：posts-import-preview（讀）、posts-import（寫）（1.4.0）
 *
 * 取代 WP All Import 匯文章：一次最多 20 列，每列可以給標題、內文（可下載內文外部圖片並換網址）、摘要、代稱、狀態、日期、作者、
 * 分類（ID、名稱或「父 > 子」路徑，可自動新建）、主圖（網址下載或媒體 ID）、自訂欄位（欄位層）、Rank Math SEO。
 *
 * 流程：
 * 1. 規劃（YSPostImportPlan，只讀）：比對、驗證、權限、要不要核准；權限回呼、核准前驗證、核准條件、核准預覽、預覽工具共用。
 *    驗證錯誤（任何一列）→ 整批不執行、不開核准單；錯誤訊息逐列列出。
 * 2. 執行：拿匯入鎖（資料庫 GET_LOCK，同一個站同時只跑一批）→ 清掉這次匯入類型裡上次中斷留下的半成品（YSPostImportPartial：核對通過的移到垃圾桶，其他只拿掉標記）→
 *    拿到鎖後重新規劃，跟權限、驗證、核准時看到的不一樣就整批中止；經核准執行時每列的比對結果也要跟核准單記的一樣
 *   （YSPostImportApproval）→
 *    逐列：內文圖 → 主圖 → 文章（post-create／post-update 同一套寫入；新建先存草稿、匯入鍵與半成品標記一起寫，更新沿用原狀態）→
 *    作者 → 分類 → 主圖設定 → 匯入鍵 → Rank Math → 自訂欄位 → 附加圖片 → 最後才改成最終狀態（發佈、排程、私密）→
 *    拿掉半成品標記 → 讀回核對。
 *    某一列執行時失敗（下載主圖失敗、寫入被擋…）：這一列還原（新建的刪掉、改的放回原值、這一列新下載的圖與新建的分類刪掉），
 *    標「失敗」，繼續下一列。
 * 3. 時間預算（time_budget_seconds，預設 20 秒）：每列開始前與每張圖下載前檢查，用完就停：
 *    正在處理的那一列還原、它和後面的列標「未處理」，回 next_index；AI 用剩下的列再呼叫一次
 *   （比對＋on_existing 讓重送安全：建好的列會被略過或更新，已下載的圖用來源網址沿用、不重複下載）。
 * 4. 分類計數延後到整批結束才算（wp_defer_term_counting）。
 *
 * 核准：任何一列（略過的不算）寫成發佈／排程／私密，或改到目前是發佈／排程／私密的文章 → 這一次要核准；全部是草稿、待審就照授權自動。
 * 依輸入升級成破壞性（risk_when；一定要核准、只有網站管理員能核准）：任何一列的 fields 會清空有值的欄位、或讓清單類欄位項目變少
 *（判斷沿用 fields-update 的 YSFieldTools::destructive_names）。Rank Math（含 robots 改成 noindex）不升級。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Database\YSDbLock;
use YangSheep\MCP\Tools\RankMath\YSRankMathImport;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSPostImportTools {

	/** 拿匯入鎖最多等幾秒。 */
	private const LOCK_WAIT = 5;

	/** 結果狀態的中文。 */
	private const STATUS_LABELS = [
		'created'       => '已建立',
		'updated'       => '已更新',
		'skipped'       => '略過（已存在）',
		'failed'        => '失敗（已還原）',
		'not_processed' => '未處理',
	];

	/** 動作的中文。 */
	private const ACTION_LABELS = [
		'create' => '新建',
		'update' => '更新',
		'skip'   => '略過（已存在）',
		''       => '無法處理',
	];

	/**
	 * 動作的顯示名稱（1.8.0，跟著目前語言；鍵同 ACTION_LABELS）。
	 *
	 * @return array<string, string>
	 */
	private static function action_labels(): array {
		return [
			'create' => __( '新建', 'ys-mcp' ),
			'update' => __( '更新', 'ys-mcp' ),
			'skip'   => __( '略過（已存在）', 'ys-mcp' ),
			''       => __( '無法處理', 'ys-mcp' ),
		];
	}

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		return [
			'posts-import-preview' => [
				'label'        => '預覽文章批次匯入',
				'description'  => '試算 posts-import 會怎麼做（不寫入）：每一列是新建、更新還是略過、比對到哪一篇、狀態前後、分類（哪些要新建）、要下載的圖片、Rank Math、自訂欄位、'
					. '錯誤與警告、整批要不要核准；既有文章回 hash（posts-import 的列帶 expected_hash 可防止預覽後被別人改過）。參數跟 posts-import 一樣。匯入前先預覽一次。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => self::input_schema( false ),
				'execute'      => [ self::class, 'preview_tool' ],
				'permission'   => [ self::class, 'can_preview' ],
			],
			'posts-import'         => [
				'label'         => '批次匯入文章',
				'description'   => '一次匯入最多 20 篇文章或自訂類型（取代 WP All Import）：標題、內文、摘要、代稱、狀態、日期、作者、分類（ID、名稱或「父 > 子」路徑；create_missing_terms 自動新建）、'
					. '主圖（featured_image.url 下載到媒體庫或 attachment_id）、內文外部圖片下載並換網址（download_content_images，每列最多 10 張）、自訂欄位（fields）、Rank Math（rank_math）。'
					. '用 import_key（來源的唯一編號）、slug 或 id 比對既有文章，on_existing=skip 略過（預設）或 update 更新，重送安全。'
					. '任何一列驗證不過就整批不執行；執行時某列失敗只還原那一列。有列要發佈、排程、私密，或改到已上線的文章時要管理員核准；全部草稿自動。'
					. 'fields 會清空既有文章有值的欄位、或讓清單類欄位（repeater、相簿、多選…）項目變少時算破壞性操作，一定要核准、只有網站管理員能核准。'
					. '核准之後比對到的文章變了（例：先建了同 slug 的文章），整批不執行，要重新預覽再送。'
					. '時間預算用完會停（status=partial、next_index），用剩下的列再呼叫一次。先用 posts-import-preview 試算；詳細用法讀指引 posts-import。',
				'risk'          => YSAbilityPolicy::RISK_WRITE,
				'capability'    => 'edit_posts',
				'idempotent'    => true,
				'input_schema'  => self::input_schema( true ),
				'execute'       => [ self::class, 'import' ],
				'permission'    => [ self::class, 'can_import' ],
				'validate'      => [ self::class, 'validate' ],
				'approval_when' => [ self::class, 'approval_when' ],
				'risk_when'     => [ self::class, 'risk_when' ],
				'risk_reason'   => '會清空文章原本有內容的欄位，或讓清單變少',
				'preview'       => [ self::class, 'approval_preview' ],
			],
		];
	}

	/**
	 * 輸入 schema。
	 *
	 * @param bool $write 寫入工具（多 time_budget_seconds）。
	 * @return array<string, mixed>
	 */
	private static function input_schema( bool $write ): array {
		$row = [
			'type'                 => 'object',
			'properties'           => [
				'post_type'               => [ 'type' => 'string', 'maxLength' => 40, 'description' => '類型（post、page 或開放的自訂類型）；預設 post（match_by=id 時預設沿用找到的那篇）。' ],
				'id'                      => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'match_by=id 時：要更新的文章 ID。' ],
				'import_key'              => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => '來源資料的唯一編號（例：原站文章 ID、原網址）；存在 meta _ys_mcp_import_key，match_by=import_key（預設）用它比對。' ],
				'expected_hash'           => [ 'type' => 'string', 'maxLength' => 64, 'description' => '選填：posts-import-preview 回的 hash；既有文章在預覽後被改過就拒絕這一批。' ],
				'title'                   => [ 'type' => 'string', 'maxLength' => 1000, 'description' => '標題（新建必填）。' ],
				'slug'                    => [ 'type' => 'string', 'maxLength' => 200, 'description' => '網址代稱（match_by=slug 時必填）。' ],
				'content'                 => [ 'type' => 'string', 'maxLength' => 1000000, 'description' => '內文（區塊編輯器 HTML 或一般 HTML）；檢查同 post-create（不安全的 HTML 拒收）。' ],
				'download_content_images' => [ 'type' => 'boolean', 'description' => 'true＝把 content 裡外部網站的 <img> 下載到媒體庫並換成本站網址（每列最多 10 張；同一網址只下載一次；失敗或被擋的保留原網址並回警告）。' ],
				'excerpt'                 => [ 'type' => 'string', 'maxLength' => 10000, 'description' => '摘要。' ],
				'status'                  => [ 'type' => 'string', 'enum' => YSPostImportPlan::STATUSES, 'description' => '狀態；新建預設 draft、更新預設不變。publish／future／private 要核准。' ],
				'date'                    => [ 'type' => 'string', 'maxLength' => 25, 'description' => '發佈時間（網站時區 YYYY-MM-DD HH:MM:SS）；status=future 必填。' ],
				'author'                  => [ 'type' => [ 'integer', 'string' ], 'maxLength' => 100, 'description' => '作者：使用者 ID（有 list_users 的帳號也可以給登入帳號或 Email；設成別人要有 edit_others_posts）；沒給＝新建用綁定帳號、更新不變。' ],
				'taxonomies'              => [
					'type'                 => 'object',
					'maxProperties'        => 10,
					'additionalProperties' => [
						'type'     => [ 'array', 'string', 'integer' ],
						'items'    => [ 'type' => [ 'integer', 'string' ], 'maxLength' => 300 ],
						'maxItems' => 100,
					],
					'description'          => '分類 {分類法: [項目…]}，例 {"category": ["新聞 > 國際"], "post_tag": ["AI", "WordPress"]}。項目是 ID、名稱或「父 > 子」路徑；給了的分類法整份取代，[] 清空；沒給的分類法不動。',
				],
				'featured_image'          => [
					'type'                 => 'object',
					'properties'           => [
						'url'           => [ 'type' => 'string', 'maxLength' => 2048, 'description' => '圖片網址（http／https，下載到媒體庫；之前下載過同一網址就沿用）。' ],
						'attachment_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => '已在媒體庫的圖片 ID；0＝移除主圖。' ],
						'alt'           => [ 'type' => 'string', 'maxLength' => 500, 'description' => '替代文字。' ],
						'title'         => [ 'type' => 'string', 'maxLength' => 200, 'description' => '媒體標題（只用在新下載的）。' ],
					],
					'additionalProperties' => false,
					'description'          => '主圖（精選圖片）：url 或 attachment_id 擇一。下載失敗這一列算失敗（整列還原）。',
				],
				'fields'                  => [
					'type'                 => 'object',
					'maxProperties'        => 100,
					'description'          => '自訂欄位 {欄位名: 值}（ACF、JetEngine 等，由欄位層寫入；欄位名與格式用 fields-schema 查）。',
				],
				'rank_math'               => YSRankMathImport::schema(),
			],
			'additionalProperties' => false,
		];
		$props = [
			'rows'                 => [
				'type'        => 'array',
				'minItems'    => 1,
				'maxItems'    => YSPostImportPlan::MAX_ROWS,
				'items'       => $row,
				'description' => '要匯入的列（1～' . YSPostImportPlan::MAX_ROWS . ' 列；整個請求最多 1 MB，內文很長時減少列數）。',
			],
			'match_by'             => [ 'type' => 'string', 'enum' => YSPostImportPlan::MATCH_BY, 'default' => 'import_key', 'description' => '怎麼找既有文章：import_key（預設，同一個類型裡唯一、不含垃圾桶；沒給 post_type 當成 post）、slug（同類型的網址代稱）、id。' ],
			'on_existing'          => [ 'type' => 'string', 'enum' => YSPostImportPlan::ON_EXISTING, 'default' => 'skip', 'description' => '找到既有文章時：skip 略過（預設）、update 只改這一列有給的欄位。' ],
			'create_missing_terms' => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝找不到的分類、標籤自動新建（要有管理分類的權限）。' ],
		];
		if ( $write ) {
			$props['time_budget_seconds'] = [
				'type'        => 'integer',
				'minimum'     => YSPostImportPlan::BUDGET_MIN,
				'maximum'     => YSPostImportPlan::BUDGET_MAX,
				'default'     => YSPostImportPlan::BUDGET_DEFAULT,
				'description' => '這次最多花幾秒（預設 20）；用完就停，回 next_index，用剩下的列再呼叫。',
			];
		}
		return [
			'type'                 => 'object',
			'properties'           => $props,
			'required'             => [ 'rows' ],
			'additionalProperties' => false,
		];
	}

	/* ───────────── 權限、驗證、核准 ───────────── */

	/**
	 * posts-import-preview 權限：edit_posts（逐列的權限問題列在結果裡）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_preview( $input = null ) {
		return YSPermission::cap( 'edit_posts', '預覽文章匯入' );
	}

	/**
	 * posts-import 權限：edit_posts，加上每一列的逐物件權限（建立、改這篇、發佈、設作者、分類、新建分類、上傳、Rank Math）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_import( $input = null ) {
		$check = YSPermission::cap( 'edit_posts', '匯入文章' );
		if ( true !== $check ) {
			return $check;
		}
		$plan = YSPostImportPlan::build( $input );
		$deny = [];
		foreach ( $plan['rows'] as $row ) {
			foreach ( array_unique( $row['forbidden'] ) as $message ) {
				$deny[] = '第 ' . ( $row['index'] + 1 ) . ' 列：' . $message;
			}
		}
		if ( [] === $deny ) {
			return true;
		}
		return new \WP_Error( 'ys_mcp_forbidden', self::join( $deny ) );
	}

	/**
	 * posts-import 的核准前驗證：任何一列有錯誤就整批不執行（不開核准單）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$plan = YSPostImportPlan::build( $input );
		return self::plan_errors( $plan, false );
	}

	/**
	 * 這一次要不要核准：有列（略過的不算）寫成發佈／排程／私密，或改到目前是發佈／排程／私密的文章。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function approval_when( $input = null ): bool {
		$plan = YSPostImportPlan::build( $input );
		foreach ( $plan['rows'] as $row ) {
			if ( 'skip' !== $row['action'] && ! empty( $row['needs_approval'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 依輸入升級風險：任何一列的 fields 會清空既有文章有值的欄位、或讓清單類欄位項目變少 → 破壞性
	 *（一定要核准、只有網站管理員能核准，YSToolCaller::input_escalation）。Rank Math（含 robots 改成 noindex）不升級。
	 * 輸入不合格回 null（交給驗證擋）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function risk_when( $input = null ): ?string {
		$plan = YSPostImportPlan::build( $input );
		if ( true !== self::plan_errors( $plan, false ) ) {
			return null;
		}
		foreach ( $plan['rows'] as $row ) {
			if ( [] !== self::cleared_fields( $row ) ) {
				return YSAbilityPolicy::RISK_DESTRUCTIVE;
			}
		}
		return null;
	}

	/**
	 * 一列的 fields 會清空或縮短的欄位（YSPostImportPlan::cleared_fields）。
	 *
	 * @param array<string, mixed> $r 列的規劃。
	 * @return string[]
	 */
	private static function cleared_fields( array $r ): array {
		return YSPostImportPlan::cleared_fields( $r );
	}

	/**
	 * 規劃裡的錯誤（含權限）整理成一個 WP_Error。
	 *
	 * @param array<string, mixed> $plan      規劃。
	 * @param bool                 $forbidden 也算權限問題。
	 * @return true|\WP_Error
	 */
	private static function plan_errors( array $plan, bool $forbidden ) {
		$lines   = $plan['batch_errors'];
		$details = [];
		foreach ( $plan['rows'] as $row ) {
			$list = $row['errors'];
			if ( $forbidden ) {
				$list = array_merge( $list, $row['forbidden'] );
			}
			foreach ( array_unique( $list ) as $message ) {
				$lines[]   = '第 ' . ( $row['index'] + 1 ) . ' 列：' . $message;
				$details[] = [
					'kind'    => 'row',
					'index'   => (int) $row['index'],
					'message' => mb_substr( (string) $message, 0, 300 ),
				];
			}
		}
		if ( [] === $lines ) {
			return true;
		}
		return new \WP_Error( 'ys_mcp_import_invalid', '沒有匯入任何一列（整批要全部通過檢查才執行）：' . self::join( $lines ), [ 'details' => array_slice( $details, 0, 60 ) ] );
	}

	/**
	 * 多則訊息接成一段（最多 15 則）。
	 *
	 * @param string[] $lines 訊息。
	 */
	private static function join( array $lines ): string {
		$more = count( $lines ) - 15;
		return implode( ' ', array_slice( $lines, 0, 15 ) ) . ( $more > 0 ? ' …另有 ' . $more . ' 則。' : '' );
	}

	/* ───────────── 預覽 ───────────── */

	/**
	 * posts-import-preview。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview_tool( $input = null ) {
		$plan   = YSPostImportPlan::build( $input );
		$rows   = [];
		$counts = [ 'create' => 0, 'update' => 0, 'skip' => 0, 'invalid' => 0 ];
		$valid  = [] === $plan['batch_errors'];
		$needs  = false;
		$danger = false;
		foreach ( $plan['rows'] as $r ) {
			$problems = array_values( array_unique( array_merge( $r['errors'], $r['forbidden'] ) ) );
			if ( [] !== $problems ) {
				++$counts['invalid'];
				$valid = false;
			} else {
				++$counts[ '' !== $r['action'] ? $r['action'] : 'invalid' ];
			}
			$cleared  = [] === $problems ? self::cleared_fields( $r ) : [];
			$row_need = ( 'skip' !== $r['action'] && ! empty( $r['needs_approval'] ) ) || [] !== $cleared;
			if ( $row_need ) {
				$needs = true;
			}
			if ( [] !== $cleared ) {
				$danger = true;
			}
			$post   = $r['post'];
			$one    = [
				'index'          => (int) $r['index'],
				'action'         => '' !== $r['action'] ? $r['action'] : 'invalid',
				'match'          => $r['match'],
				'post_id'        => $post instanceof \WP_Post ? (int) $post->ID : 0,
				'post_type'      => $r['post_type'],
				'title'          => $r['title'],
				'status_before'  => $post instanceof \WP_Post ? $post->post_status : '',
				'status_after'   => 'skip' === $r['action'] || '' === $r['action'] ? ( $post instanceof \WP_Post ? $post->post_status : '' ) : $r['final_status'],
				'needs_approval' => $row_need,
				'clears_fields'  => $cleared,
				'changes'        => 'skip' === $r['action'] || '' === $r['action'] ? [] : self::changes( $r ),
				'errors'         => $problems,
				'warnings'       => array_values( array_unique( $r['warnings'] ) ),
			];
			if ( $post instanceof \WP_Post ) {
				$one['hash'] = YSPostImportPlan::hash( $post );
				$one['link'] = (string) get_permalink( $post );
			}
			$rows[] = $one;
		}
		$message = '預覽 ' . count( $plan['rows'] ) . ' 列：新建 ' . $counts['create'] . '、更新 ' . $counts['update'] . '、略過 ' . $counts['skip'] . '、有問題 ' . $counts['invalid'] . '。'
			. ( $valid ? ( $needs ? '可以匯入，這一批要管理員核准（有列會發佈、排程、私密，或改到已上線的文章，或會清空、縮短自訂欄位）。' : '可以匯入，全部是草稿或待審，照授權執行。' ) : '有問題的列要先修正（整批要全部通過才會執行）。' )
			. ( $valid && $danger ? '有列的 fields 會清空或縮短既有的自訂欄位（看各列 clears_fields），只有網站管理員能核准。' : '' );
		return [
			'message'        => $message,
			'valid'          => $valid,
			'needs_approval' => $valid && $needs,
			'destructive'    => $valid && $danger,
			'options'        => $plan['options'],
			'counts'         => $counts,
			'batch_errors'   => $plan['batch_errors'],
			'rows'           => $rows,
		];
	}

	/**
	 * 核准單預覽（只讀）：每一列一行，寫明新建／更新哪一篇、狀態前後、改了哪些欄位。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function approval_preview( $input = null ) {
		$plan  = YSPostImportPlan::build( $input );
		$check = self::plan_errors( $plan, true );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$rows     = [];
		$warnings = [];
		$counts   = [ 'create' => 0, 'update' => 0, 'skip' => 0 ];
		$live     = 0;
		foreach ( $plan['rows'] as $r ) {
			++$counts[ $r['action'] ];
			$post   = $r['post'];
			$is_live = 'skip' !== $r['action'] && ! empty( $r['needs_approval'] );
			if ( $is_live ) {
				++$live;
			}
			$head = $post instanceof \WP_Post
				? sprintf( /* translators: 1: 編號 2: 標題 3: 類型 4: 狀態 */ __( '#%1$s「%2$s」（%3$s，%4$s）', 'ys-mcp' ), $post->ID, mb_substr( $post->post_title, 0, 80 ), $post->post_type, YSPostTools::status_label( $post->post_status ) )
				: sprintf( /* translators: 1: 類型 2: 標題 */ __( '%1$s「%2$s」', 'ys-mcp' ), $r['post_type'], mb_substr( $r['title'], 0, 80 ) );
			$value = $head;
			if ( 'skip' !== $r['action'] ) {
				$value .= "\n" . implode( "\n", self::changes( $r ) );
			}
			$cleared = self::cleared_fields( $r );
			if ( [] !== $cleared ) {
				$value     .= "\n" . sprintf( /* translators: %s: 欄位名單 */ __( '會清空或縮短的欄位：%s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $cleared ) );
				$warnings[] = sprintf( /* translators: 1: 列號 2: 欄位名單 */ __( '第 %1$s 列會清空或變少的欄位：%2$s。只有網站管理員能核准。', 'ys-mcp' ), $r['index'] + 1, implode( __( '、', 'ys-mcp' ), $cleared ) );
			}
			$rows[] = [
				'label' => sprintf( /* translators: 1: 列號 2: 動作 */ __( '第 %1$s 列：%2$s', 'ys-mcp' ), $r['index'] + 1, self::action_labels()[ $r['action'] ] ),
				'value' => $value,
				'tone'  => [] !== $cleared ? 'danger' : ( $is_live ? 'warning' : 'normal' ),
			];
			foreach ( array_unique( $r['warnings'] ) as $warning ) {
				$warnings[] = sprintf( /* translators: 1: 列號 2: 提醒 */ __( '第 %1$s 列：%2$s', 'ys-mcp' ), $r['index'] + 1, $warning );
			}
		}
		return [
			'summary'                    => sprintf( /* translators: 1: 總列數 2: 新建 3: 更新 4: 略過 5: 上線內容的列數 */ __( '批次匯入 %1$s 列：新建 %2$s、更新 %3$s、略過 %4$s；其中 %5$s 列是上線內容（發佈、排程、私密）。', 'ys-mcp' ), count( $plan['rows'] ), $counts['create'], $counts['update'], $counts['skip'], $live ),
			'rows'                       => $rows,
			'warnings'                   => $warnings,
			// 伺服器端紀錄（不顯示）：每列比對到的文章（動作、ID、修改時間、內容 hash），經核准執行時重新規劃再比（YSPostImportApproval）。
			YSApprovalPreview::STATE_KEY => YSPostImportApproval::state( $plan ),
		];
	}

	/**
	 * 一列會改什麼（給預覽與核准單；前 → 後）。
	 *
	 * @param array<string, mixed> $r 列的規劃。
	 * @return string[]
	 */
	private static function changes( array $r ): array {
		$post   = $r['post'];
		$fields = $r['post_fields'];
		$out    = [];
		$before = $post instanceof \WP_Post ? YSPostTools::status_label( $post->post_status ) : __( '（新建）', 'ys-mcp' );
		if ( ! $post instanceof \WP_Post || isset( $fields['status'] ) ) {
			$out[] = sprintf( /* translators: 1: 原本的狀態 2: 之後的狀態 */ __( '狀態：%1$s → %2$s', 'ys-mcp' ), $before, YSPostTools::status_label( (string) $r['final_status'] ) );
		}
		if ( isset( $fields['title'] ) && ( ! $post instanceof \WP_Post || $fields['title'] !== $post->post_title ) ) {
			$out[] = $post instanceof \WP_Post
				? sprintf( /* translators: 1: 原本的標題 2: 之後的標題 */ __( '標題：「%1$s」→ 「%2$s」', 'ys-mcp' ), mb_substr( $post->post_title, 0, 80 ), mb_substr( (string) $fields['title'], 0, 80 ) )
				: sprintf( /* translators: %s: 標題 */ __( '標題：「%s」', 'ys-mcp' ), mb_substr( (string) $fields['title'], 0, 80 ) );
		}
		if ( isset( $fields['slug'] ) ) {
			$out[] = sprintf( /* translators: %s: 代稱 */ __( '代稱：%s', 'ys-mcp' ), ( $post instanceof \WP_Post && '' !== $post->post_name ? $post->post_name . ' → ' : '' ) . $fields['slug'] );
		}
		if ( isset( $fields['date'] ) ) {
			$out[] = sprintf( /* translators: %s: 日期 */ __( '日期：%s', 'ys-mcp' ), ( $post instanceof \WP_Post ? $post->post_date . ' → ' : '' ) . $fields['date'] );
		}
		if ( isset( $fields['content'] ) ) {
			$new   = (string) $fields['content'];
			$size  = $post instanceof \WP_Post
				? ( $new === $post->post_content ? __( '不變', 'ys-mcp' ) : sprintf( /* translators: 1: 原本的字數 2: 之後的字數 */ __( '%1$s 字 → %2$s 字', 'ys-mcp' ), mb_strlen( $post->post_content ), mb_strlen( $new ) ) )
				: sprintf( /* translators: %s: 字數 */ __( '%s 字', 'ys-mcp' ), mb_strlen( $new ) );
			$out[] = [] !== $r['content_images']
				? sprintf( /* translators: 1: 字數前後 2: 圖片張數 */ __( '內文：%1$s；下載內文外部圖片 %2$s 張並換成本站網址', 'ys-mcp' ), $size, count( $r['content_images'] ) )
				: sprintf( /* translators: %s: 字數前後 */ __( '內文：%s', 'ys-mcp' ), $size );
		}
		if ( isset( $fields['excerpt'] ) ) {
			$out[] = sprintf( /* translators: %s: 摘要 */ __( '摘要：%s', 'ys-mcp' ), mb_substr( (string) $fields['excerpt'], 0, 120 ) );
		}
		if ( $r['author'] > 0 ) {
			// 顯示名稱只給有 list_users 的帳號看（預覽工具的結果會回給 AI）。
			$user  = current_user_can( 'list_users' ) ? get_userdata( (int) $r['author'] ) : null;
			$out[] = sprintf( /* translators: %s: 作者 */ __( '作者：%s', 'ys-mcp' ), ( $post instanceof \WP_Post ? '#' . (int) $post->post_author . ' → ' : '' ) . ( $user instanceof \WP_User ? sprintf( /* translators: 1: 編號 2: 顯示名稱 */ __( '%1$s（%2$s）', 'ys-mcp' ), '#' . (int) $r['author'], $user->display_name ) : '#' . (int) $r['author'] ) );
		}
		foreach ( $r['taxonomies'] as $tax => $tp ) {
			$labels = [];
			foreach ( $tp['items'] as $item ) {
				$labels[] = [] !== $item['create'] ? sprintf( /* translators: %s: 分類項目 */ __( '%s（新建）', 'ys-mcp' ), $item['label'] ) : $item['label'];
			}
			$old = '';
			if ( $post instanceof \WP_Post ) {
				$terms = wp_get_object_terms( $post->ID, (string) $tax, [ 'fields' => 'names' ] );
				$old   = ( is_array( $terms ) && [] !== $terms ? implode( __( '、', 'ys-mcp' ), $terms ) : __( '（無）', 'ys-mcp' ) ) . ' → ';
			}
			$out[] = sprintf( /* translators: 1: 分類法 2: 項目前後 */ __( '%1$s：%2$s', 'ys-mcp' ), $tax, $old . ( [] !== $labels ? implode( __( '、', 'ys-mcp' ), $labels ) : __( '（清空）', 'ys-mcp' ) ) );
		}
		if ( is_array( $r['featured'] ) ) {
			$f     = $r['featured'];
			$image = 'url' === $f['mode']
				? ( $f['reuse'] > 0 ? sprintf( /* translators: 1: 媒體編號 2: 網址 */ __( '沿用之前下載的媒體 #%1$s（%2$s）', 'ys-mcp' ), $f['reuse'], mb_substr( $f['url'], 0, 200 ) ) : sprintf( /* translators: %s: 網址 */ __( '下載 %s', 'ys-mcp' ), mb_substr( $f['url'], 0, 200 ) ) )
				: ( 'id' === $f['mode'] ? sprintf( /* translators: %s: 媒體編號 */ __( '媒體 #%s', 'ys-mcp' ), $f['id'] ) : __( '移除', 'ys-mcp' ) );
			$out[] = '' !== $f['alt']
				? sprintf( /* translators: 1: 圖片 2: 替代文字 */ __( '主圖：%1$s；替代文字「%2$s」', 'ys-mcp' ), $image, mb_substr( $f['alt'], 0, 80 ) )
				: sprintf( /* translators: %s: 圖片 */ __( '主圖：%s', 'ys-mcp' ), $image );
		}
		if ( [] !== $r['rank_math'] || [] !== $r['primary'] ) {
			$parts = [];
			foreach ( $r['rank_math'] as $key => $value ) {
				$old     = $post instanceof \WP_Post ? self::show( YSRankMathImport::current( (int) $post->ID, (string) $key ) ) . ' → ' : '';
				$parts[] = sprintf( /* translators: 1: 欄位 2: 值前後 */ __( '%1$s：%2$s', 'ys-mcp' ), $key, $old . self::show( $value ) );
			}
			foreach ( $r['primary'] as $tax => $ref ) {
				$old = '';
				if ( $post instanceof \WP_Post ) {
					$was  = YSRankMathImport::current_primary( (int) $post->ID, (string) $tax );
					$term = $was > 0 ? get_term( $was, (string) $tax ) : null;
					$old  = ( $term instanceof \WP_Term ? sprintf( /* translators: %s: 分類項目 */ __( '「%s」', 'ys-mcp' ), YSPostImportTerms::path_label( $term ) ) : __( '（無）', 'ys-mcp' ) ) . ' → ';
				}
				$parts[] = sprintf( /* translators: 1: 分類法 2: 項目前後 */ __( '主要分類 %1$s：%2$s', 'ys-mcp' ), $tax, $old . sprintf( /* translators: %s: 分類項目 */ __( '「%s」', 'ys-mcp' ), $ref['label'] ) );
			}
			$out[] = sprintf( /* translators: %s: 欄位前後 */ __( 'Rank Math：%s', 'ys-mcp' ), implode( __( '；', 'ys-mcp' ), $parts ) );
		}
		if ( [] !== $r['fields'] ) {
			$parts = [];
			$after = [] !== $r['fields_after'] ? $r['fields_after'] : $r['fields'];
			foreach ( $after as $name => $value ) {
				$old     = $post instanceof \WP_Post ? self::show( $r['fields_before'][ $name ] ?? null ) . ' → ' : '';
				$parts[] = sprintf( /* translators: 1: 欄位 2: 值前後 */ __( '%1$s：%2$s', 'ys-mcp' ), $name, $old . self::show( $value ) );
			}
			$out[] = sprintf( /* translators: %s: 欄位前後 */ __( '自訂欄位：%s', 'ys-mcp' ), implode( __( '；', 'ys-mcp' ), $parts ) );
		}
		if ( '' !== $r['import_key'] ) {
			$out[] = sprintf( /* translators: %s: 匯入鍵 */ __( 'import_key：%s', 'ys-mcp' ), mb_substr( $r['import_key'], 0, 120 ) );
		}
		return $out;
	}

	/**
	 * 預覽裡顯示一個值（舊值、新值）：沒有值寫（無），字串加引號，陣列接成一行；最多 120 字。
	 *
	 * @param mixed $value 值。
	 */
	private static function show( $value ): string {
		if ( null === $value || '' === $value || [] === $value ) {
			return __( '（無）', 'ys-mcp' );
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_array( $value ) ) {
			$list = array_is_list( $value ) && [] === array_filter( $value, static fn( $v ) => ! is_scalar( $v ) )
				? implode( ', ', array_map( 'strval', $value ) )
				: (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			return sprintf( /* translators: %s: 值 */ __( '「%s」', 'ys-mcp' ), mb_substr( $list, 0, 120 ) );
		}
		return sprintf( /* translators: %s: 值 */ __( '「%s」', 'ys-mcp' ), mb_substr( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE ), 0, 120 ) );
	}

	/* ───────────── 執行 ───────────── */

	/**
	 * posts-import。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function import( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		// 權限、驗證、核准條件看到的那一份（同一個請求的規劃快取；沒有就現算）。
		$seen = YSPostImportPlan::build( $input );
		$bad  = self::plan_errors( $seen, true );
		if ( is_wp_error( $bad ) ) {
			return $bad;
		}
		$lock = self::lock_name();
		if ( '1' !== YSDbLock::get( $lock, self::LOCK_WAIT ) ) {
			return new \WP_Error( 'ys_mcp_import_busy', '另一批 posts-import 正在執行（同一個網站一次只跑一批），這一批沒有執行。請等幾秒再呼叫。' );
		}
		$results    = [];
		$counts     = array_fill_keys( array_keys( self::STATUS_LABELS ), 0 );
		$stopped    = null;
		$term_defer = false;
		$job        = '';
		$cleaned    = [
			'trashed' => [],
			'kept'    => [],
		];
		try {
			// 拿著鎖：這次匯入的文章類型裡，核對通過的半成品（簽章、認領、建立與修改時間都對）一定是上次中斷留下的，移到垃圾桶；
			// 核對沒過的只拿掉標記、文章不動（YSPostImportPartial）。
			$cleaned = YSPostImportPartial::clean( array_column( $seen['rows'], 'post_type' ) );
			// 拿到鎖之後重新規劃（先清掉比對到的文章的快取，讀資料庫現在的值）：等鎖的時候別的請求可能已經建了同一篇、改了狀態；
			// 動作、對象、要不要核准、內容 hash 有變就整批不做（防止重複建立，也防止核准時看到的跟實際做的不一樣）。
			foreach ( $seen['rows'] as $r ) {
				if ( $r['post'] instanceof \WP_Post ) {
					clean_post_cache( (int) $r['post']->ID );
				}
			}
			$plan = YSPostImportPlan::build( $input, true );
			$bad  = self::plan_errors( $plan, true );
			if ( is_wp_error( $bad ) ) {
				return $bad;
			}
			$drift = self::plan_drift( $seen, $plan );
			if ( is_wp_error( $drift ) ) {
				return $drift;
			}
			// 經核准執行：每列比對到的文章要跟開核准單時一樣（核准「新建」之後有人先建了同 slug、同匯入鍵的文章、或改了要更新的那篇 → 不做）。
			$approved = YSPostImportApproval::check( $plan );
			if ( is_wp_error( $approved ) ) {
				return $approved;
			}
			$opt      = $plan['options'];
			$deadline = microtime( true ) + (int) $opt['time_budget'];
			YSPostImportMedia::reset( $deadline );
			YSPostImportTerms::reset();
			wp_defer_term_counting( true );
			$term_defer = true;
			foreach ( $plan['rows'] as $n => $r ) {
				if ( null !== $stopped ) {
					$one = self::result( $r, 'not_processed' );
				} elseif ( 'skip' === $r['action'] ) {
					$one = self::result( $r, 'skipped' );
				} elseif ( microtime( true ) >= $deadline ) {
					$one = self::result( $r, 'not_processed' );
				} else {
					// 第一次要新建文章時才建這一批的工作紀錄（記寫到一半的文章；寫不進去時照樣匯入，只是沒有半成品標記）。
					if ( '' === $job && 'create' === $r['action'] ) {
						$job = YSPostImportPartial::start();
					}
					$one = self::run_row( $r, $job );
				}
				if ( 'not_processed' === $one['status'] && null === $stopped ) {
					$stopped = (int) $n;
				}
				++$counts[ $one['status'] ];
				$results[] = $one;
			}
		} finally {
			if ( $term_defer ) {
				wp_defer_term_counting( false );
			}
			// 每一列都寫完或還原了就刪掉這一批的工作紀錄（例外中斷時留著認領，下次匯入核對後清）。
			YSPostImportPartial::finish( $job );
			YSDbLock::release( $lock );
			YSPostImportPlan::flush();
		}

		$done = $counts['created'] + $counts['updated'] + $counts['skipped'];
		if ( 0 === $done && $counts['failed'] > 0 ) {
			$lines = [];
			foreach ( $results as $one ) {
				if ( 'failed' === $one['status'] ) {
					$lines[] = '第 ' . ( $one['index'] + 1 ) . ' 列：' . $one['error']['message'];
				}
			}
			return new \WP_Error( 'ys_mcp_import_failed', '每一列都失敗（都已還原，沒有留下半套資料）：' . self::join( $lines ) );
		}
		$complete = null === $stopped;
		$message  = '匯入 ' . count( $results ) . ' 列：建立 ' . $counts['created'] . '、更新 ' . $counts['updated'] . '、略過 ' . $counts['skipped'] . '、失敗 ' . $counts['failed'] . '、未處理 ' . $counts['not_processed'] . '。';
		if ( ! $complete ) {
			$message .= '時間預算用完，停在第 ' . ( $stopped + 1 ) . ' 列：請把 rows 從索引 ' . $stopped . '（next_index）起的 ' . $counts['not_processed'] . ' 列再送一次（同樣的 match_by、on_existing）。';
		}
		if ( $counts['failed'] > 0 ) {
			$message .= '失敗的列已還原，看 results 的 error 修正後再送那幾列。';
		}
		$out = [
			'message'    => $message,
			'status'     => ( $complete && 0 === $counts['failed'] ) ? 'ok' : 'partial',
			'complete'   => $complete,
			'next_index' => $complete ? null : $stopped,
			'counts'     => $counts,
			'results'    => $results,
		];
		if ( [] !== $cleaned['trashed'] ) {
			// 只列目前帳號能編輯的（別人匯入留下的只說篇數）。
			$mine                   = array_values( array_filter( $cleaned['trashed'], static fn( int $id ): bool => current_user_can( 'edit_post', $id ) ) );
			$out['message']        .= '另外把上次匯入中斷留下的 ' . count( $cleaned['trashed'] ) . ' 篇半成品移到垃圾桶' . ( [] !== $mine ? '（#' . implode( '、#', $mine ) . '）' : '' ) . '。';
			$out['cleaned_partial'] = $mine;
		}
		if ( [] !== $cleaned['kept'] ) {
			$out['message'] .= '另有 ' . count( $cleaned['kept'] ) . ' 篇帶著半成品標記、但沒通過核對或已經上線：只拿掉標記，文章沒動。';
		}
		return $out;
	}

	/**
	 * 匯入鎖的名稱（資料庫 GET_LOCK；加上站台短雜湊，同一台資料庫伺服器上的別站不互卡）。
	 */
	private static function lock_name(): string {
		global $wpdb;
		return 'ys_mcp_pimport_' . substr( md5( DB_NAME . '|' . $wpdb->base_prefix ), 0, 6 ) . '_' . get_current_blog_id();
	}

	/**
	 * 鎖前（權限、驗證、核准看到的）與鎖後的規劃比對：每一列的動作、對象文章、要不要核准、最後狀態、對象的內容 hash 都要一樣。
	 *
	 * @param array<string, mixed> $before 鎖前的規劃。
	 * @param array<string, mixed> $after  鎖後重新規劃。
	 * @return true|\WP_Error
	 */
	private static function plan_drift( array $before, array $after ) {
		$lines = [];
		if ( count( $before['rows'] ) !== count( $after['rows'] ) ) {
			$lines[] = '列數不同。';
		}
		foreach ( $after['rows'] as $n => $r ) {
			$old = $before['rows'][ $n ] ?? null;
			if ( ! is_array( $old ) ) {
				continue;
			}
			$what = [];
			if ( $old['action'] !== $r['action'] ) {
				$what[] = '動作（' . self::ACTION_LABELS[ $old['action'] ] . ' → ' . self::ACTION_LABELS[ $r['action'] ] . '）';
			}
			$old_id = $old['post'] instanceof \WP_Post ? (int) $old['post']->ID : 0;
			$new_id = $r['post'] instanceof \WP_Post ? (int) $r['post']->ID : 0;
			if ( $old_id !== $new_id ) {
				$what[] = '對到的文章';
			} elseif ( $old['post'] instanceof \WP_Post && $r['post'] instanceof \WP_Post && YSPostImportPlan::hash( $old['post'] ) !== YSPostImportPlan::hash( $r['post'] ) ) {
				$what[] = '對到的文章內容（hash）';
			}
			if ( (bool) $old['needs_approval'] !== (bool) $r['needs_approval'] || $old['final_status'] !== $r['final_status'] ) {
				$what[] = '最後狀態或要不要核准';
			}
			if ( [] !== $what ) {
				$lines[] = '第 ' . ( (int) $r['index'] + 1 ) . ' 列的' . implode( '、', $what ) . '變了。';
			}
		}
		if ( [] === $lines ) {
			return true;
		}
		return new \WP_Error( 'ys_mcp_import_changed', '整批中止，沒有寫入：檢查與核准之後、開始執行之前，網站上的資料變了（可能有另一個請求剛匯入或改了同一篇）。' . self::join( $lines ) . '請先用 posts-import-preview 重新預覽，再送一次。' );
	}

	/**
	 * 結果列的骨架。
	 *
	 * @param array<string, mixed> $r      列的規劃。
	 * @param string               $status 狀態。
	 * @return array<string, mixed>
	 */
	private static function result( array $r, string $status ): array {
		$post = $r['post'];
		return [
			'index'       => (int) $r['index'],
			'status'      => $status,
			'label'       => self::STATUS_LABELS[ $status ],
			'action'      => $r['action'],
			'match'       => $r['match'],
			'post_id'     => $post instanceof \WP_Post ? (int) $post->ID : 0,
			'post_type'   => $r['post_type'],
			'title'       => $r['title'],
			'post_status' => $post instanceof \WP_Post ? $post->post_status : '',
			'warnings'    => [],
		];
	}

	/**
	 * 執行一列。失敗時還原這一列、回 failed；時間用完回 not_processed（也還原）。
	 *
	 * @param array<string, mixed> $r   列的規劃。
	 * @param string               $job 這一批記半成品的工作紀錄（YSPostImportPartial；空字串＝不標記）。
	 * @return array<string, mixed>
	 */
	private static function run_row( array $r, string $job ): array {
		$out      = self::result( $r, 'failed' );
		$post     = $r['post'];
		$is_new   = ! $post instanceof \WP_Post;
		$post_id  = $is_new ? 0 : (int) $post->ID;
		$index    = (int) $r['index'];
		$mark     = $is_new && '' !== $job;
		$media    = [];
		$terms    = [];
		$warnings = $r['warnings'];
		$snap     = $is_new ? null : self::snapshot( $post, $r );
		$fields   = $r['post_fields'];
		$fail     = static function ( \WP_Error $e, string $status = 'failed' ) use ( &$out, &$post_id, &$media, &$terms, &$warnings, $snap, $r, $mark, $job, $index ): array {
			self::rollback( $r, $post_id, $snap, $media, $terms );
			if ( $mark ) {
				YSPostImportPartial::release( $job, $index ); // 新建的文章已經刪掉。
			}
			$out['status']   = $status;
			$out['label']    = self::STATUS_LABELS[ $status ];
			$out['post_id']  = $snap ? $post_id : 0;
			$out['error']    = [
				'code'    => (string) $e->get_error_code(),
				'message' => $e->get_error_message(),
			];
			$out['warnings'] = array_values( array_unique( $warnings ) );
			return $out;
		};

		// 1. 內文圖片。
		if ( [] !== $r['content_images'] && isset( $fields['content'] ) ) {
			$loc = YSPostImportMedia::localize_content( (string) $fields['content'], $media, $warnings );
			if ( is_wp_error( $loc ) ) {
				return $fail( $loc, YSPostImportMedia::BUDGET_CODE === $loc->get_error_code() ? 'not_processed' : 'failed' );
			}
			$fields['content']        = $loc['content'];
			$out['content_images'] = [
				'downloaded' => $loc['downloaded'],
				'reused'     => $loc['reused'],
				'failed'     => $loc['failed'],
			];
		}

		// 2. 主圖（網址）。
		$featured = null;
		if ( is_array( $r['featured'] ) ) {
			$f = $r['featured'];
			if ( 'url' === $f['mode'] ) {
				$got = YSPostImportMedia::obtain( $f['url'], [ 'alt' => $f['alt'], 'title' => $f['title'] ], $media );
				if ( is_wp_error( $got ) ) {
					if ( YSPostImportMedia::BUDGET_CODE === $got->get_error_code() ) {
						return $fail( $got, 'not_processed' );
					}
					return $fail( new \WP_Error( (string) $got->get_error_code(), 'featured_image：' . $got->get_error_message() ) );
				}
				$featured            = (int) $got['id'];
				$out['featured_image'] = [
					'attachment_id' => $featured,
					'reused'        => $got['reused'],
				];
			} else {
				$featured = 'id' === $f['mode'] ? (int) $f['id'] : 0;
			}
		}

		// 3. 文章本身（post-create／post-update 同一套）。
		// 上線狀態最後才改：新建先存成草稿（要發佈、排程、私密的），更新沿用原狀態；分類、主圖、Rank Math、欄位都寫完才改成最終狀態，
		// 發佈時其他外掛（通知、社群自動貼文）看到的是完整的文章，中途失敗也不會有半套內容上線。
		$late = [];
		if ( $is_new ) {
			if ( in_array( $r['final_status'], YSPostImportPlan::LIVE, true ) ) {
				$late['status']   = $r['final_status'];
				$fields['status'] = 'draft';
				if ( isset( $fields['date'] ) ) {
					$late['date'] = $fields['date'];
				}
			}
		} elseif ( isset( $fields['status'] ) ) {
			$late['status'] = $fields['status'];
			unset( $fields['status'] );
			if ( isset( $fields['date'] ) ) {
				$late['date'] = $fields['date'];
				unset( $fields['date'] );
			}
		}
		if ( $is_new ) {
			// 匯入鍵、簽過的半成品標記跟文章同一次 wp_insert_post 寫入（meta_input），建好馬上在工作紀錄認領：程序在這之後被中斷，
			// 這篇帶著核對得過的標記，重送時規劃把它當成不存在、拿到鎖後移到垃圾桶再重新建立（YSPostImportPartial），
			// 不會被當成已存在而略過，也不會重複。
			$meta = [];
			if ( $mark ) {
				$meta[ YSPostImportPartial::META ] = YSPostImportPartial::make( $job, $index, (string) $r['post_type'] );
			}
			if ( '' !== $r['import_key'] ) {
				$meta[ YSPostImportPlan::KEY_META ] = $r['import_key'];
			}
			$made = YSPostTools::create_post( [ 'post_type' => $r['post_type'] ] + $fields, $meta );
			if ( is_wp_error( $made ) ) {
				return $fail( $made );
			}
			$post_id  = (int) ( $made['post']['id'] ?? 0 );
			$warnings = array_merge( $warnings, (array) ( $made['warnings'] ?? [] ) );
			if ( $post_id <= 0 ) {
				return $fail( new \WP_Error( 'ys_mcp_import_failed', '建立後拿不到文章 ID。' ) );
			}
			if ( $mark && ! YSPostImportPartial::claim( $job, $index, $post_id ) ) {
				return $fail( new \WP_Error( 'ys_mcp_import_failed', '記錄寫到一半的文章失敗（資料庫寫不進去），這一列沒有匯入。' ) );
			}
		} elseif ( [] !== $fields ) {
			$done = YSPostTools::update_post( [ 'post_id' => $post_id ] + $fields );
			if ( is_wp_error( $done ) ) {
				return $fail( $done );
			}
			$warnings = array_merge( $warnings, (array) ( $done['warnings'] ?? [] ) );
		}

		// 4. 作者。
		if ( $r['author'] > 0 ) {
			$set = wp_update_post(
				[
					'ID'          => $post_id,
					'post_author' => (int) $r['author'],
				],
				true
			);
			if ( is_wp_error( $set ) ) {
				return $fail( $set );
			}
			// 改作者會動到修改時間（浮動日期的草稿連建立時間也會重設）：更新認領。
			if ( $mark ) {
				YSPostImportPartial::claim( $job, $index, $post_id );
			}
		}

		// 5. 分類。
		$term_ids = [];
		$term_map = [];
		foreach ( $r['taxonomies'] as $tax => $tp ) {
			$ensured = YSPostImportTerms::ensure( $tp );
			if ( is_wp_error( $ensured ) ) {
				return $fail( $ensured );
			}
			$terms = array_merge( $terms, $ensured['created'] );
			$set   = wp_set_object_terms( $post_id, $ensured['ids'], (string) $tax, false );
			if ( is_wp_error( $set ) ) {
				return $fail( $set );
			}
			$term_ids[ $tax ] = $ensured['ids'];
			$term_map[ $tax ] = $ensured['map'];
		}
		if ( [] !== $terms ) {
			$out['terms_created'] = array_map( static fn( $t ) => $t['taxonomy'] . '：' . $t['label'] . '（#' . $t['term_id'] . '）', $terms );
		}

		// 6. 主圖設定。
		if ( null !== $featured ) {
			if ( $featured > 0 ) {
				if ( ! set_post_thumbnail( $post_id, $featured ) && (int) get_post_thumbnail_id( $post_id ) !== $featured ) {
					return $fail( new \WP_Error( 'ys_mcp_featured_failed', 'featured_image：設定主圖失敗。' ) );
				}
				if ( 'id' === $r['featured']['mode'] && '' !== $r['featured']['alt'] ) {
					update_post_meta( $featured, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( $r['featured']['alt'] ) ) );
				}
			} else {
				delete_post_thumbnail( $post_id );
			}
		}

		// 7. 匯入鍵（新建的已經跟文章一起寫了；更新的不一樣才寫）。
		if ( ! $is_new && '' !== $r['import_key'] && (string) get_post_meta( $post_id, YSPostImportPlan::KEY_META, true ) !== $r['import_key'] ) {
			update_post_meta( $post_id, YSPostImportPlan::KEY_META, wp_slash( $r['import_key'] ) );
		}

		// 8. Rank Math（主要分類：新建的分類用剛拿到的 ID）。
		if ( [] !== $r['rank_math'] || [] !== $r['primary'] ) {
			$primary = [];
			foreach ( $r['primary'] as $tax => $ref ) {
				$id = (int) $ref['id'];
				if ( $id <= 0 ) {
					$id = (int) ( $term_map[ $tax ][ YSPostImportPlan::norm_label( (string) $ref['label'] ) ] ?? 0 );
				}
				if ( $id <= 0 ) {
					return $fail( new \WP_Error( 'ys_mcp_rm_primary_invalid', 'rank_math.primary_terms.' . $tax . '：找不到「' . $ref['label'] . '」的分類 ID。' ) );
				}
				$primary[ $tax ] = $id;
			}
			$seo = YSRankMathImport::apply( $post_id, $r['rank_math'], $primary );
			if ( is_wp_error( $seo ) ) {
				return $fail( $seo );
			}
			$out['rank_math'] = $seo['written'];
			$warnings         = array_merge( $warnings, $seo['warnings'] );
		}

		// 9. 自訂欄位（欄位層；最後寫，失敗時欄位層自己還原它寫的，這裡還原其他）。
		if ( [] !== $r['fields'] ) {
			$written = YSPostImportPlan::fields_commit( $r['post_type'], $post_id, $r['fields'] );
			if ( is_wp_error( $written ) ) {
				return $fail( $written );
			}
			$out['fields']  = $written['written'];
			$warnings       = array_merge( $warnings, $written['warnings'] );
		}

		// 10. 新下載的圖附加到這篇。
		YSPostImportMedia::attach( $media, $post_id );
		// 改最終狀態前再更新一次認領（欄位層、其他外掛在存檔時可能動到修改時間）。
		if ( $mark ) {
			YSPostImportPartial::claim( $job, $index, $post_id );
		}

		// 11. 最後才改成最終狀態（發佈、排程、私密；更新時的狀態變更）。
		if ( [] !== $late ) {
			$done = YSPostTools::update_post( [ 'post_id' => $post_id ] + $late );
			if ( is_wp_error( $done ) ) {
				return $fail( $done );
			}
		}
		// 整列寫完：拿掉半成品標記與認領（新建的才有）。
		if ( $mark ) {
			YSPostImportPartial::done( $job, $index, $post_id );
		}

		// 12. 讀回核對。
		clean_post_cache( $post_id );
		$fresh = get_post( $post_id );
		if ( ! $fresh instanceof \WP_Post ) {
			return $fail( new \WP_Error( 'ys_mcp_import_failed', '寫入後讀不到 #' . $post_id . '。' ) );
		}
		$warnings = array_merge( $warnings, self::readback( $fresh, $r, $term_ids, $featured ) );

		$out['status']      = $is_new ? 'created' : 'updated';
		$out['label']       = self::STATUS_LABELS[ $out['status'] ];
		$out['post_id']     = $post_id;
		$out['title']       = $fresh->post_title;
		$out['post_status'] = $fresh->post_status;
		$out['link']        = (string) get_permalink( $fresh );
		$out['hash']        = YSPostImportPlan::hash( $fresh );
		$out['warnings']    = array_values( array_unique( array_map( 'strval', $warnings ) ) );
		return $out;
	}

	/**
	 * 讀回核對：狀態、分類、主圖、匯入鍵。不一致回警告（通常是別的外掛在儲存時改了值）。
	 *
	 * @param \WP_Post             $fresh    讀回的文章。
	 * @param array<string, mixed> $r        列的規劃。
	 * @param array<string, int[]> $term_ids 寫入的分類。
	 * @param int|null             $featured 寫入的主圖（null＝沒動）。
	 * @return string[]
	 */
	private static function readback( \WP_Post $fresh, array $r, array $term_ids, ?int $featured ): array {
		$out = [];
		if ( $fresh->post_status !== $r['final_status'] && ! ( 'future' === $r['final_status'] && 'publish' === $fresh->post_status ) ) {
			$out[] = 'readback_mismatch：狀態讀回是 ' . $fresh->post_status . '，不是 ' . $r['final_status'] . '（可能被其他外掛改了）。';
		}
		foreach ( $term_ids as $tax => $ids ) {
			$now = wp_get_object_terms( $fresh->ID, (string) $tax, [ 'fields' => 'ids' ] );
			$now = is_array( $now ) ? array_map( 'intval', $now ) : [];
			sort( $now );
			$ids = array_map( 'intval', $ids );
			sort( $ids );
			if ( $now !== $ids ) {
				$out[] = 'readback_mismatch：' . $tax . ' 讀回是 [' . implode( ',', $now ) . ']，不是 [' . implode( ',', $ids ) . ']（可能被其他外掛改了）。';
			}
		}
		if ( null !== $featured && (int) get_post_thumbnail_id( $fresh->ID ) !== $featured ) {
			$out[] = 'readback_mismatch：主圖讀回是 #' . (int) get_post_thumbnail_id( $fresh->ID ) . '，不是 #' . $featured . '。';
		}
		if ( '' !== $r['import_key'] && (string) get_post_meta( $fresh->ID, YSPostImportPlan::KEY_META, true ) !== $r['import_key'] ) {
			$out[] = 'readback_mismatch：import_key 讀回不一致。';
		}
		return $out;
	}

	/**
	 * 更新前的快照（失敗時還原用）。
	 *
	 * @param \WP_Post             $post 文章。
	 * @param array<string, mixed> $r    列的規劃。
	 * @return array<string, mixed>
	 */
	private static function snapshot( \WP_Post $post, array $r ): array {
		$terms = [];
		foreach ( array_keys( $r['taxonomies'] ) as $tax ) {
			$ids             = wp_get_object_terms( $post->ID, (string) $tax, [ 'fields' => 'ids' ] );
			$terms[ $tax ] = is_array( $ids ) ? array_map( 'intval', $ids ) : [];
		}
		$alt = null;
		if ( is_array( $r['featured'] ) && 'id' === $r['featured']['mode'] && '' !== $r['featured']['alt'] ) {
			$alt = [ (int) $r['featured']['id'], (string) get_post_meta( (int) $r['featured']['id'], '_wp_attachment_image_alt', true ) ];
		}
		return [
			'post'      => [
				'post_title'    => $post->post_title,
				'post_content'  => $post->post_content,
				'post_excerpt'  => $post->post_excerpt,
				'post_name'     => $post->post_name,
				'post_status'   => $post->post_status,
				'post_date'     => $post->post_date,
				'post_date_gmt' => $post->post_date_gmt,
				'post_author'   => (int) $post->post_author,
			],
			'terms'     => $terms,
			'thumbnail' => (int) get_post_thumbnail_id( $post->ID ),
			'key'       => metadata_exists( 'post', $post->ID, YSPostImportPlan::KEY_META ) ? (string) get_post_meta( $post->ID, YSPostImportPlan::KEY_META, true ) : null,
			'rank_math' => [] !== $r['rank_math'] || [] !== $r['primary'] ? YSRankMathImport::snapshot( $post->ID ) : null,
			'alt'       => $alt,
		];
	}

	/**
	 * 還原一列：新建的整篇刪掉；更新的放回快照；這一列新建的分類、新下載的圖刪掉。
	 *
	 * @param array<string, mixed>                 $r       列的規劃。
	 * @param int                                  $post_id 文章 ID（新建還沒建成時 0）。
	 * @param array<string, mixed>|null            $snap    更新前的快照（新建時 null）。
	 * @param int[]                                $media   這一列新下載的附件。
	 * @param array<int, array<string, mixed>>     $terms   這一列新建的分類。
	 */
	private static function rollback( array $r, int $post_id, ?array $snap, array $media, array $terms ): void {
		if ( $post_id > 0 && null === $snap ) {
			wp_delete_post( $post_id, true );
		} elseif ( $post_id > 0 && is_array( $snap ) ) {
			$current = get_post( $post_id );
			$restore = [];
			foreach ( $snap['post'] as $field => $value ) {
				if ( $current instanceof \WP_Post && (string) $current->$field !== (string) $value ) {
					$restore[ $field ] = $value;
				}
			}
			if ( [] !== $restore ) {
				if ( isset( $restore['post_date'] ) || isset( $restore['post_date_gmt'] ) ) {
					$restore['post_date']     = $snap['post']['post_date'];
					$restore['post_date_gmt'] = $snap['post']['post_date_gmt'];
					$restore['edit_date']     = true;
				}
				wp_update_post( wp_slash( [ 'ID' => $post_id ] + $restore ) );
			}
			foreach ( $snap['terms'] as $tax => $ids ) {
				wp_set_object_terms( $post_id, $ids, (string) $tax, false );
			}
			if ( is_array( $r['featured'] ) ) {
				if ( $snap['thumbnail'] > 0 ) {
					set_post_thumbnail( $post_id, $snap['thumbnail'] );
				} else {
					delete_post_thumbnail( $post_id );
				}
			}
			if ( null === $snap['key'] ) {
				delete_post_meta( $post_id, YSPostImportPlan::KEY_META );
			} else {
				update_post_meta( $post_id, YSPostImportPlan::KEY_META, wp_slash( $snap['key'] ) );
			}
			if ( is_array( $snap['rank_math'] ) ) {
				YSRankMathImport::restore( $post_id, $snap['rank_math'] );
			}
			if ( is_array( $snap['alt'] ) ) {
				update_post_meta( $snap['alt'][0], '_wp_attachment_image_alt', wp_slash( $snap['alt'][1] ) );
			}
		}
		YSPostImportTerms::forget( $terms );
		YSPostImportMedia::forget( $media );
	}
}
