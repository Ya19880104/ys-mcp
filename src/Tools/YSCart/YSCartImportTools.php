<?php
/**
 * YS CART 批次上架工具（1.4.0）：yscart-products-import-preview（讀）、yscart-products-import（寫，最多 20 列）。
 *
 * 一列＝一件商品：新增（product-create 的欄位、規格、庫存）或更新既有商品（product-update 的欄位、價格、規格、庫存），
 * 每列可以一起帶 tabs（這件商品自己的頁籤、全域頁籤在這件的狀態、要不要顯示描述），也可以設 status（draft｜publish）。
 * 檢查與寫入都用單件工具同一套（YSCartImportPlanner、YSCartImportRunner）。
 *
 * - 驗證（ys_validate，核准前只讀）：有任何一列不合格整批不執行、不開核准單；預覽工具逐列列出哪裡不合格。
 * - 核准（ys_approval_when）：有列會上架、或更新到不是草稿的商品 → 要核准；只建草稿或改草稿 → 照授權。
 * - 依輸入升級（ys_risk_when）：改既有商品的價格或規格 → 破壞性、只限網站管理員核准。
 * - 預覽（ys_preview）：頁籤的 HTML 原文與連結去向排最前面（同樣內容只列一次），再逐列列出改前→改後。
 * - 執行：整批拿具名鎖（同一個網站同時只跑一批）後逐列寫入，一列失敗不影響其他列；結果逐列列出 result、written、failed_step。
 *
 * 權限：manage_options＋YS CART 商品頁看得到；會更新既有商品時（on_existing=update）每件都要通過 YS CART 的逐商品判斷。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Database\YSDbLock;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSCartImportTools {

	/** 一次最多幾列。 */
	public const MAX_ROWS = YSCartImportPlanner::MAX_ROWS;

	/** 整批新的或改過內容的頁籤，不同的內容最多幾段。 */
	public const MAX_TAB_SOURCES = YSCartImportPlanner::MAX_TAB_SOURCES;

	/** 另一批正在執行時最多等幾秒（算在這次的時間預算裡）。 */
	public const LOCK_WAIT = 5;

	/* ───────────── 權限 ───────────── */

	/**
	 * 預覽：商品頁看得到（各列對到的商品能不能改，在預覽結果逐列標出）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_preview( $input = null ) {
		unset( $input );
		return YSCartEnv::can( YSCartEnv::PAGE_PRODUCTS, '預覽批次上架' );
	}

	/**
	 * 執行：商品頁看得到；on_existing=update 時，每一列對到的既有商品都要通過 YS CART 的逐商品判斷。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_import( $input = null ) {
		$base = YSCartEnv::can( YSCartEnv::PAGE_PRODUCTS, '批次上架商品' );
		if ( true !== $base ) {
			return $base;
		}
		$input = is_array( $input ) ? $input : [];
		if ( 'update' !== ( $input['on_existing'] ?? 'skip' ) ) {
			return true;
		}
		foreach ( self::target_ids( $input ) as $id ) {
			$ok = YSCartEnv::can_product( $id, '修改這個商品' );
			if ( true !== $ok ) {
				return $ok;
			}
		}
		return true;
	}

	/**
	 * 各列對到的既有商品 ID。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return int[]
	 */
	private static function target_ids( array $input ): array {
		$by_id = 'id' === ( $input['match_by'] ?? 'sku' );
		$out   = [];
		foreach ( array_slice( (array) ( $input['rows'] ?? [] ), 0, YSCartImportPlanner::MAX_ROWS ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( $by_id ) {
				$id = (int) ( $row['product_id'] ?? 0 );
				if ( $id > 0 ) {
					$out[] = $id;
				}
				continue;
			}
			$sku = trim( (string) ( $row['sku'] ?? '' ) );
			if ( '' !== $sku ) {
				$out = array_merge( $out, YSCartImportPlanner::ids_by_sku( $sku ) );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/* ───────────── 預覽工具 ───────────── */

	/**
	 * yscart-products-import-preview：逐列判斷新增／更新／略過，列出會改什麼、錯誤，以及執行要帶的 hash 與頁籤 baseline。不寫入。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview( $input = null ): array {
		$plan   = YSCartImportPlanner::plan( $input, false );
		$rows   = [];
		$counts = [
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
			'error'  => 0,
		];
		foreach ( $plan['rows'] as $r ) {
			++$counts[ $r['action'] ];
			$rows[] = [
				'index'         => $r['index'],
				'action'        => $r['action'],
				'product_id'    => $r['product_id'] > 0 ? $r['product_id'] : null,
				'sku'           => $r['sku'],
				'title'         => $r['title'],
				'status'        => $r['status'],
				'hash'          => $r['hash'],
				'tabs_baseline' => $r['tabs_baseline'],
				'steps'         => $r['steps'],
				'changes'       => $r['changes'],
				'errors'        => $r['errors'],
				'notes'         => $r['notes'],
			];
		}
		return [
			'match_by'           => $plan['match_by'],
			'on_existing'        => $plan['on_existing'],
			'rows'               => $rows,
			'batch_errors'       => $plan['batch_errors'],
			'counts'             => $counts,
			'needs_approval'     => $plan['needs_approval'],
			'approval_reasons'   => $plan['approval_reasons'],
			'admin_only'         => $plan['admin_only'],
			'admin_only_reasons' => $plan['admin_only_reasons'],
			'next'               => [] === $plan['batch_errors'] && 0 === $plan['errors']
				? '可以用 yscart-products-import 送出同樣的 rows：更新的列帶上這裡的 hash（expected_hash），有 tabs 的更新列帶上 tabs_baseline（tabs.expected_baseline）。'
				: '先修正 errors 與 batch_errors 再送；yscart-products-import 只要有一列不合格就整批不執行。',
		];
	}

	/* ───────────── 寫入工具的回呼 ───────────── */

	/**
	 * 核准前驗證（只讀）：有任何一列不合格，整批不執行、不開核准單。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$plan = YSCartImportPlanner::plan( $input, true );
		$msgs = $plan['batch_errors'];
		foreach ( $plan['rows'] as $r ) {
			$msgs = array_merge( $msgs, $r['errors'] );
		}
		if ( [] === $msgs ) {
			return true;
		}
		$n = (int) $plan['errors'];
		return new \WP_Error(
			'ys_mcp_invalid_input',
			( $n > 0 ? "有 {$n} 列不合格，" : '' ) . '整批沒有執行：' . implode( '；', array_slice( $msgs, 0, 6 ) )
				. ( count( $msgs ) > 6 ? '…（共 ' . count( $msgs ) . ' 項，用 yscart-products-import-preview 看每一列）' : '' )
		);
	}

	/**
	 * 這一次要不要核准：有列會上架、或更新到不是草稿的商品。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function approval_when( $input = null ): bool {
		$plan = YSCartImportPlanner::plan( $input, true );
		return [] !== $plan['batch_errors'] || $plan['errors'] > 0 || $plan['needs_approval'];
	}

	/**
	 * 依輸入升級：改既有商品的價格或規格 → 破壞性（只限網站管理員核准）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function risk_when( $input = null ): ?string {
		$plan = YSCartImportPlanner::plan( $input, true );
		return [] === $plan['batch_errors'] && 0 === $plan['errors'] && $plan['admin_only'] ? YSAbilityPolicy::RISK_DESTRUCTIVE : null;
	}

	/**
	 * 核准單預覽：頁籤 HTML 原文與去向在最前面（同樣內容只列一次），再逐列列出改前→改後。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function approval_preview( $input = null ) {
		$ok = self::validate( $input );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$plan = YSCartImportPlanner::plan( $input, true );
		$src  = [];
		foreach ( $plan['sources'] as $s ) {
			$src = array_merge( $src, YSCartTabTools::source_rows( sprintf( /* translators: 1: 第幾列（可能好幾個） 2: 哪一個頁籤 */ __( '第 %1$s 列 %2$s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $s['rows'] ), $s['label'] ), (string) $s['html'] ) );
		}
		$rows    = [];
		$counts  = [
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
		];
		$publish = 0;
		$notes   = [];
		foreach ( $plan['rows'] as $r ) {
			++$counts[ $r['action'] ];
			$publish += 'publish' === $r['target_status'] ? 1 : 0;
			$head     = match ( $r['action'] ) {
				/* translators: 1: 第幾列 2: 商品名稱 */
				'create' => sprintf( __( '第 %1$s 列：新增「%2$s」', 'ys-mcp' ), $r['index'], $r['title'] ),
				/* translators: 1: 第幾列 2: 商品 ID 3: 商品名稱 */
				'update' => sprintf( __( '第 %1$s 列：更新 #%2$s「%3$s」', 'ys-mcp' ), $r['index'], $r['product_id'], $r['title'] ),
				/* translators: 1: 第幾列 2: 商品 ID 3: 商品名稱 */
				default  => sprintf( __( '第 %1$s 列：略過 #%2$s「%3$s」', 'ys-mcp' ), $r['index'], $r['product_id'], $r['title'] ),
			};
			$value    = 'skip' === $r['action'] ? __( '對到既有商品，on_existing=skip，不寫入。', 'ys-mcp' ) : implode( "\n", $r['changes'] );
			$rows[]   = [
				'label' => $head,
				'value' => mb_strlen( $value ) > 3800 ? mb_substr( $value, 0, 3800 ) . __( '…（其餘見完整參數）', 'ys-mcp' ) : $value,
				'tone'  => 'skip' === $r['action'] ? 'normal' : ( 'publish' === $r['target_status'] || [] !== $r['escalate'] ? 'danger' : 'warning' ),
			];
			foreach ( $r['notes'] as $note ) {
				$notes[] = sprintf( /* translators: 1: 第幾列 2: 說明 */ __( '第 %1$s 列：%2$s', 'ys-mcp' ), $r['index'], $note );
			}
		}
		$warnings = [ __( '逐列執行：一列失敗不影響其他列；已寫入的列不會因為後面的列失敗而還原（結果逐列列出 written、failed_step）。', 'ys-mcp' ) ];
		if ( $plan['admin_only'] ) {
			$warnings[] = sprintf( /* translators: %s: 哪幾列改了什麼 */ __( '價格與規格影響顧客付的錢，這張單只限網站管理員核准：%s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $plan['admin_only_reasons'] ) );
		}
		if ( $publish > 0 ) {
			$warnings[] = __( '上架後顧客立刻看得到、買得到，會用上面的價格結帳。請確認價格正確再核准。', 'ys-mcp' );
		}
		return [
			'summary'  => $publish > 0
				/* translators: 1: 幾列 2: 新增幾件 3: 更新幾件 4: 略過幾件 5: 上架幾件 */
				? sprintf( __( '批次上架 %1$s 列：新增 %2$s、更新 %3$s、略過 %4$s；上架 %5$s 件', 'ys-mcp' ), count( $plan['rows'] ), $counts['create'], $counts['update'], $counts['skip'], $publish )
				/* translators: 1: 幾列 2: 新增幾件 3: 更新幾件 4: 略過幾件 */
				: sprintf( __( '批次上架 %1$s 列：新增 %2$s、更新 %3$s、略過 %4$s', 'ys-mcp' ), count( $plan['rows'] ), $counts['create'], $counts['update'], $counts['skip'] ),
			'rows'     => YSCartTabTools::preview_rows( $src, $rows ),
			'warnings' => array_merge( $warnings, array_slice( $notes, 0, 15 ) ),
		];
	}

	/**
	 * 整批的具名鎖（同一個網站同時只跑一批；逐列重新規劃與寫入都在鎖裡，兩批不會同時對同一個 SKU 各建一件）。
	 */
	public static function lock_name(): string {
		global $wpdb;
		return 'ys_mcp_ysc_import_' . substr( md5( DB_NAME . '|' . $wpdb->base_prefix ), 0, 12 ) . '_' . get_current_blog_id();
	}

	/**
	 * yscart-products-import：拿整批的鎖後逐列寫入。
	 * 沒有寫好的列（都失敗、沒執行或停在半路）時回錯誤，逐列的 result、error、已處理的圖片放在錯誤的 details；其他情況回逐列結果。
	 * 有停在半路（uncertain）的列時錯誤碼是 ys_mcp_yscart_uncertain，開頭寫有幾列可能已寫入（不說「沒有寫入任何商品」）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function import( $input = null ) {
		$start = microtime( true );
		$lock  = self::lock_name();
		$got   = YSDbLock::get( $lock, self::LOCK_WAIT );
		if ( '1' !== $got ) {
			return null === $got
				? new \WP_Error( 'ys_mcp_yscart_import_lock_failed', '拿不到批次上架的鎖（資料庫錯誤），這批沒有執行、沒有寫入。請稍後再送。' )
				: new \WP_Error( 'ys_mcp_yscart_import_busy', '另一批批次上架正在執行（等了 ' . self::LOCK_WAIT . ' 秒還沒結束），這批沒有執行、沒有寫入。請等一下，先用 yscart-products-import-preview 確認前一批寫了什麼，再重送。' );
		}
		try {
			$res = YSCartImportRunner::run( is_array( $input ) ? $input : [], $start );
		} finally {
			YSDbLock::release( $lock );
		}
		$c = $res['counts'];
		if ( 0 === $c['created'] + $c['updated'] + $c['skipped'] + $c['partial'] && $c['failed'] + $c['not_run'] + $c['uncertain'] > 0 ) {
			$errs    = [];
			$details = [];
			foreach ( $res['results'] as $r ) {
				$e      = (string) ( $r['error'] ?? '' );
				// 1.8.0：檢查就不合格的（failed、沒有 failed_step）原因已經寫了第幾列；看代碼，不看文字開頭。
				$errs[] = ( 'failed' === $r['result'] && null === ( $r['failed_step'] ?? null ) ? '' : '第 ' . $r['index'] . ' 列：' ) . $e;
				// 錯誤回應只留 details（每項最多 8 個純量值）：逐列的結果與已下載進媒體庫的圖片。
				$details[] = [
					'index'       => (int) $r['index'],
					'result'      => (string) $r['result'],
					'product_id'  => (int) ( $r['product_id'] ?? 0 ),
					'sku'         => (string) $r['sku'],
					'title'       => (string) $r['title'],
					'failed_step' => (string) ( $r['failed_step'] ?? '' ),
					'error'       => $e,
					'media_ids'   => implode( ',', YSCartImportRunner::media_ids( (array) ( $r['media'] ?? [] ) ) ),
				];
			}
			// 1.4.0 複審 D2 L5-2：有停在半路（可能已寫入）的列時不能說「沒有寫入任何商品」（呼叫端會整批重送）。
			if ( $c['uncertain'] > 0 ) {
				return new \WP_Error(
					'ys_mcp_yscart_uncertain',
					'有 ' . $c['uncertain'] . ' 列可能已寫入（YS CART 停在半路），請先用 yscart-product-get 重讀核對，不要直接重送這幾列；'
						. ( $c['failed'] + $c['not_run'] > 0 ? '另外 ' . ( $c['failed'] + $c['not_run'] ) . ' 列沒有寫入。' : '' )
						. '（逐列 result 與原因見 details；media_ids 是已經下載進媒體庫的圖片，重送時直接用）：' . implode( '；', array_slice( $errs, 0, 6 ) ),
					[ 'details' => $details ]
				);
			}
			return new \WP_Error(
				'ys_mcp_yscart_import_failed',
				'這批沒有寫入任何商品（逐列原因見 details；media_ids 是已經下載進媒體庫的圖片，重送時直接用）：' . implode( '；', array_slice( $errs, 0, 6 ) ),
				[ 'details' => $details ]
			);
		}
		return $res;
	}
}
