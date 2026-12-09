<?php
/**
 * YS CART 批次上架的執行（1.4.0）：逐列寫入，一列失敗不影響已寫好的列，結果逐列回報。
 *
 * 每一列執行前重算一次計畫（YSCartImportPlanner，strict）：核准之後商品被改過、SKU 被別人先用掉，這一列就不寫、標 failed。
 * 步驟（每一步都是單件工具同一條路）：
 * - create：YS CART 新增商品頁，商品欄位、圖片、規格、頁籤同一次送出（按「儲存草稿」）；頁籤送出後讀回比對 baseline。
 * - update：YS CART 編輯頁，欄位、圖片、規格、頁籤同一次送出；欄位讀回比對、頁籤比對 baseline。
 * - price：product-price-update（YSProduct::update，帶這一列開始時讀到的 hash 與價格）。
 * - stock：product-stock-update（結帳同一組原子條件）。
 * - status：product-status-update（商品列表的批次動作，YS CART 的上架檢查照常跑）。
 * 前面的步驟寫好、後面的失敗：標 partial，written 列出已寫的步驟、failed_step 是失敗的那一步（已寫的不還原，照實回報）。
 * 整批超過時間預算時，還沒開始的列不執行、標 not_run（請 AI 重送那幾列）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartImportRunner {

	/** 整批的時間預算上限（秒）：超過就不開始下一列；PHP 的執行時間上限比較短時照它再留 15 秒（見 budget()）。 */
	public const TIME_BUDGET = 100;

	/**
	 * 執行整批。
	 *
	 * @param array<string, mixed> $input 工具輸入（已經過驗證）。
	 * @return array<string, mixed>
	 */
	public static function run( array $input ): array {
		$match_by    = 'id' === ( $input['match_by'] ?? 'sku' ) ? 'id' : 'sku';
		$on_existing = 'update' === ( $input['on_existing'] ?? 'skip' ) ? 'update' : 'skip';
		$rows        = array_values( (array) ( $input['rows'] ?? [] ) );
		$start       = microtime( true );
		$budget      = self::budget();
		$results     = [];
		$seen        = [
			'sku' => [],
			'id'  => [],
		];
		foreach ( $rows as $i => $row ) {
			$index = $i + 1;
			if ( microtime( true ) - $start > $budget ) {
				$results[] = self::blank( $index, [ 'result' => 'not_run', 'error' => '整批超過時間預算，這一列沒有執行（沒有寫入）。請重新預覽後重送這幾列。' ] );
				continue;
			}
			$plan      = YSCartImportPlanner::plan_row( is_array( $row ) ? $row : [], $index, $match_by, $on_existing, true, $seen );
			$results[] = self::run_row( $plan );
		}
		$counts = [
			'created' => 0,
			'updated' => 0,
			'skipped' => 0,
			'partial' => 0,
			'failed'  => 0,
			'not_run' => 0,
		];
		foreach ( $results as $r ) {
			++$counts[ $r['result'] ];
		}
		return [
			'results' => $results,
			'counts'  => $counts,
			'note'    => '逐列執行：一列失敗不影響其他列；partial 的列前面的步驟已寫入（written），從 failed_step 那一步起沒有寫入，不會自動還原。要補做請重新預覽後只送那幾列。',
		];
	}

	/**
	 * 這次執行的時間預算（秒）：TIME_BUDGET 與 PHP 執行時間上限減 15 秒取小的，最少 10 秒。
	 */
	public static function budget(): int {
		$limit = (int) ini_get( 'max_execution_time' );
		return $limit > 0 ? max( 10, min( self::TIME_BUDGET, $limit - 15 ) ) : self::TIME_BUDGET;
	}

	/**
	 * 一列。
	 *
	 * @param array<string, mixed> $plan YSCartImportPlanner::plan_row()。
	 * @return array<string, mixed>
	 */
	private static function run_row( array $plan ): array {
		$out = self::blank(
			(int) $plan['index'],
			[
				'action'     => (string) $plan['action'],
				'product_id' => (int) $plan['product_id'] > 0 ? (int) $plan['product_id'] : null,
				'sku'        => (string) $plan['sku'],
				'title'      => (string) $plan['title'],
			]
		);
		if ( [] !== $plan['errors'] ) {
			$out['result'] = 'failed';
			$out['error']  = implode( '；', $plan['errors'] );
			return $out;
		}
		if ( 'skip' === $plan['action'] ) {
			$out['result'] = 'skipped';
			return $out;
		}
		$creating = 'create' === $plan['action'];
		foreach ( $plan['steps'] as $step ) {
			$done = self::step( $step, $plan, $out );
			if ( true !== $done ) {
				$out['failed_step'] = $step;
				$out['error']       = $done->get_error_message();
				break;
			}
			$out['written'][] = $step;
		}
		if ( null !== $out['failed_step'] ) {
			// 這一步本身寫了一部分（商品本體已存、子項目沒存好）也算 partial。
			$out['result'] = [] === $out['written'] && null === $out['partially_written'] ? 'failed' : 'partial';
		} else {
			$out['result'] = $creating ? 'created' : 'updated';
		}
		$id = (int) ( $out['product_id'] ?? 0 );
		if ( $id > 0 ) {
			$p             = YSCartProductTools::fresh_product( $id );
			$out['hash']   = $p ? YSCartEnv::product_hash( $p ) : null;
			$out['status'] = $p ? (string) $p->status : null;
			if ( null !== $plan['tabs'] ) {
				$t                    = YSCartTabTools::product_get( [ 'product_id' => $id ] );
				$out['tabs_baseline'] = is_array( $t ) ? (string) $t['baseline'] : null;
			}
		}
		if ( [] !== $out['written'] ) {
			YSCartFormOps::log(
				'YS MCP 批次上架：' . ( $creating ? '新增' : '修改' ) . '商品 #' . $id . '（' . implode( '、', $out['written'] ) . ( null !== $out['failed_step'] ? '；' . $out['failed_step'] . ' 失敗' : '' ) . '）',
				[
					'product_id' => $id,
					'sku'        => mb_substr( (string) $plan['sku'], 0, 100 ),
					'title'      => mb_substr( (string) $plan['title'], 0, 100 ),
					'steps'      => $out['written'],
				]
			);
		}
		return $out;
	}

	/**
	 * 一個步驟。
	 *
	 * @param string               $step 步驟。
	 * @param array<string, mixed> $plan 計畫。
	 * @param array<string, mixed> $out  這一列的結果（就地補上）。
	 * @return true|\WP_Error
	 */
	private static function step( string $step, array $plan, array &$out ) {
		$id = (int) ( $out['product_id'] ?? 0 );
		switch ( $step ) {
			case 'create':
				return self::create( $plan, $out );
			case 'update':
				return self::update( $plan, $out );
			case 'price':
				$p = YSCartProductTools::fresh_product( $id );
				if ( ! $p ) {
					return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個商品。' );
				}
				// 這一列開始時已核過 expected_hash（含價格）；前面的步驟是自己寫的，用寫完後的 hash 與價格。
				$res = YSCartWriteTools::update_price(
					(array) $plan['price'] + [
						'product_id'          => $id,
						'expected_hash'       => YSCartEnv::product_hash( $p ),
						'expected_price'      => YSCartEnv::money( $p->price ?? null ),
						'expected_sale_price' => YSCartEnv::money( $p->sale_price ?? null ),
					]
				);
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$out['warnings'] = array_merge( $out['warnings'], (array) ( $res['warnings'] ?? [] ) );
				return true;
			case 'stock':
				foreach ( $plan['stock'] as $k => $item ) {
					YSCartProductTools::fresh_product( $id );
					$res = YSCartProductTools::update_stock( $item + [ 'product_id' => $id ] );
					if ( is_wp_error( $res ) ) {
						$n = $k + 1;
						return new \WP_Error( $res->get_error_code(), "stock 第 {$n} 項：" . $res->get_error_message() . ( $k > 0 ? "（前 {$k} 項已寫入）" : '' ) );
					}
				}
				return true;
			case 'status':
				YSCartProductTools::fresh_product( $id );
				$res = YSCartProductTools::update_status(
					[
						'product_id' => $id,
						'status'     => (string) $plan['target_status'],
					]
				);
				return is_wp_error( $res ) ? $res : true;
		}
		return new \WP_Error( 'ys_mcp_invalid_input', '不認得的步驟：' . $step );
	}

	/**
	 * 新增：新增商品頁同一次送出（儲存草稿）。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @param array<string, mixed> $out  結果（就地補上 product_id、警告、頁籤核對）。
	 * @return true|\WP_Error
	 */
	private static function create( array $plan, array &$out ) {
		$media = YSCartProductTools::resolve_media( $plan['media'] );
		if ( is_wp_error( $media ) ) {
			return $media;
		}
		$res = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $plan, $media ) {
				return YSCartFormOps::submit_form(
					$s,
					'admin.php?page=' . YSCartEnv::PAGE_PRODUCTS . '&action=new',
					YSCartProductTools::MATCH,
					static fn( YSCartForm $form ) => self::fill( $form, $plan, $media ),
					[ 'save_draft', '1' ]
				);
			}
		);
		if ( [] !== $media ) {
			$out['media'] = YSCartProductTools::media_report( $media );
		}
		if ( is_wp_error( $res ) ) {
			return self::maybe_created( $plan, $out, $res );
		}
		$id = (int) ( $res['query']['id'] ?? 0 );
		if ( ! YSCartProductTools::created_ok( $res['query'] ) || $id <= 0 ) {
			$fail = YSCartFormOps::failure( $res['notices'], '新增商品' ) ?? new \WP_Error( 'ys_mcp_yscart_write_refused', 'YS CART 沒有建立商品（沒有回到編輯頁）。' . self::hint( $res['notices'] ) );
			return self::maybe_created( $plan, $out, $fail );
		}
		$out['product_id'] = $id;
		return self::after_form( $plan, $out, $res['query'], 'create' );
	}

	/**
	 * 更新：編輯頁同一次送出；欄位讀回比對。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @param array<string, mixed> $out  結果。
	 * @return true|\WP_Error
	 */
	private static function update( array $plan, array &$out ) {
		$id    = (int) $out['product_id'];
		$media = YSCartProductTools::resolve_media( $plan['media'] );
		if ( is_wp_error( $media ) ) {
			return $media;
		}
		$res = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $plan, $media, $id ) {
				$r = YSCartFormOps::submit_form(
					$s,
					YSCartProductTools::edit_path( $id ),
					YSCartProductTools::MATCH,
					static function ( YSCartForm $form ) use ( $plan, $media, $id ) {
						if ( (string) $id !== (string) $form->value( 'product_id' ) ) {
							return new \WP_Error( 'ys_mcp_yscart_form_missing', '後台編輯頁開的不是這個商品。' );
						}
						return self::fill( $form, $plan, $media );
					},
					null
				);
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				$r['readback'] = '1' === ( $r['query']['updated'] ?? '' ) && [] !== $plan['form'] ? YSCartFormOps::readback( $s, YSCartProductTools::edit_path( $id ), YSCartProductTools::MATCH, $plan['form'] ) : null;
				return $r;
			}
		);
		if ( [] !== $media ) {
			$out['media'] = YSCartProductTools::media_report( $media );
		}
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( '1' !== ( $res['query']['updated'] ?? '' ) || $id !== (int) ( $res['query']['id'] ?? 0 ) ) {
			$text = YSCartAdmin::first_text( $res['notices'], [ 'danger', 'warning', 'info' ] );
			if ( false !== strpos( $text, '還不確定' ) ) {
				return new \WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 回報寫入結果還不確定：' . $text . ' 請先用 yscart-product-get 與 yscart-product-tabs-get 核對，不要直接再送一次。' );
			}
			return YSCartFormOps::failure( $res['notices'], '修改商品' ) ?? new \WP_Error( 'ys_mcp_yscart_write_refused', 'YS CART 沒有儲存這次修改。' . self::hint( $res['notices'] ) );
		}
		if ( is_array( $res['readback'] ?? null ) && ! $res['readback']['verified'] ) {
			$out['warnings'][] = '已儲存，但讀回這些欄位和送出的不同（YS CART 可能正規化或過濾了內容）：' . implode( '、', array_slice( (array) $res['readback']['differs'], 0, 10 ) ) . '。';
		}
		return self::after_form( $plan, $out, $res['query'], 'update' );
	}

	/**
	 * 表單送出之後：YS CART 回報子項目沒存好就算這一步失敗（商品本體已存）；頁籤讀回比對 baseline。
	 *
	 * @param array<string, mixed>  $plan  計畫。
	 * @param array<string, mixed>  $out   結果。
	 * @param array<string, string> $query 送出後的網址參數。
	 * @param string                $step  哪一步（create｜update）。
	 * @return true|\WP_Error
	 */
	private static function after_form( array $plan, array &$out, array $query, string $step ) {
		$out['warnings'] = array_merge( $out['warnings'], YSCartProductTools::redirect_warnings( $query ) );
		if ( null !== $plan['tabs'] ) {
			// 計畫的警告（舊內容本來就有的不安全 HTML、被 WordPress 過濾調整過）和單件工具一樣回給 AI。
			$out['warnings'] = array_merge( $out['warnings'], array_map( static fn( $w ) => '頁籤：' . (string) $w, (array) ( $plan['tabs']['plan']['warnings'] ?? [] ) ) );
			$t                    = YSCartTabTools::product_get( [ 'product_id' => (int) $out['product_id'] ] );
			$out['tabs_verified'] = is_array( $t ) && hash_equals( YSCartTabTools::state_baseline( $plan['tabs']['plan'] ), (string) $t['baseline'] );
			if ( ! $out['tabs_verified'] ) {
				$out['warnings'][] = '頁籤已送出，但讀回的頁籤和送出的不同（YS CART 可能依綁定帳號的權限過濾了內容），請用 yscart-product-tabs-get 核對。';
			}
		}
		$failed = sanitize_text_field( (string) ( $query['ys_ec_children_failed'] ?? '' ) );
		if ( '' !== $failed ) {
			// 商品本體已存：這一步算寫入了一部分，列標 partial（written 不含這一步，partially_written 與 failed_step 是它）。
			$out['partially_written'] = $step;
			return new \WP_Error( 'ys_mcp_yscart_write_refused', 'YS CART 回報商品本體已存，但這部分沒有存成：' . $failed . '（attributes＝屬性、variants＝規格、digital＝數位檔案、tabs＝頁籤）。請到後台或用讀取工具核對。' );
		}
		return true;
	}

	/**
	 * 把這一列的變更填進商品表單：欄位、圖片、規格，最後頁籤（完整性標記移到最後）。
	 *
	 * @param YSCartForm           $form  表單。
	 * @param array<string, mixed> $plan  計畫。
	 * @param array<string, mixed> $media 下載好的圖片。
	 * @return true|\WP_Error
	 */
	private static function fill( YSCartForm $form, array $plan, array $media ) {
		$ok = YSCartFormOps::apply( $form, (array) $plan['form'], null, YSCartProductTools::HIDDEN_OK );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$ok = YSCartProductTools::apply_media( $form, $media );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( null !== $plan['variants'] ) {
			$ok = YSCartProductTools::apply_variant_plan( $form, $plan['variants'] );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		if ( null !== $plan['tabs'] ) {
			if ( ! $form->has( 'ys_ec_tabs_present' ) ) {
				return new \WP_Error( 'ys_mcp_yscart_form_missing', '商品頁上沒有頁籤區塊（YS CART 讀不到頁籤資料時不顯示）。請到後台重新整理頁面確認。' );
			}
			if ( ! hash_equals( (string) $plan['tabs']['state']['baseline'], (string) $form->value( 'ys_ec_tabs_baseline' ) ) ) {
				return new \WP_Error( 'ys_mcp_conflict', '這件商品的頁籤在讀取之後被改過（baseline 不同），請重新預覽後再送。' );
			}
			YSCartTabTools::apply_product( $form, $plan['tabs']['plan'] );
		}
		return true;
	}

	/**
	 * 新增那一步回錯誤時，再用 SKU 查一次：商品其實建立了（例如送出後連線中斷）就照實回報。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @param array<string, mixed> $out  結果。
	 * @param \WP_Error            $err  錯誤。
	 * @return true|\WP_Error
	 */
	private static function maybe_created( array $plan, array &$out, \WP_Error $err ) {
		$sku = (string) $plan['sku'];
		$ids = '' !== $sku ? YSCartImportPlanner::ids_by_sku( $sku ) : [];
		if ( 1 === count( $ids ) ) {
			$out['product_id'] = $ids[0];
			$out['warnings'][] = '新增那一步回報失敗，但站上已經有這個 SKU 的商品 #' . $ids[0] . '（可能已建立），請用 yscart-product-get 核對。';
			$out['partially_written'] = 'create';
			return new \WP_Error( 'ys_mcp_yscart_uncertain', $err->get_error_message() );
		}
		return $err;
	}

	/**
	 * YS CART 提示摘要。
	 *
	 * @param array<int, array{tone:string,text:string}> $notices 提示。
	 */
	private static function hint( array $notices ): string {
		$text = YSCartAdmin::first_text( $notices, [ 'danger', 'warning', 'info' ] );
		return '' !== $text ? '（YS CART：' . $text . '）' : '';
	}

	/**
	 * 一列結果的初值。
	 *
	 * @param int                  $index 第幾列。
	 * @param array<string, mixed> $set   要覆寫的。
	 * @return array<string, mixed>
	 */
	private static function blank( int $index, array $set = [] ): array {
		return $set + [
			'index'             => $index,
			'action'            => '',
			'product_id'        => null,
			'sku'               => '',
			'title'             => '',
			'result'            => '',
			'written'           => [],
			'partially_written' => null,
			'failed_step'       => null,
			'error'             => null,
			'warnings'          => [],
			'hash'              => null,
			'status'            => null,
			'tabs_baseline'     => null,
			'tabs_verified'     => null,
		];
	}
}
