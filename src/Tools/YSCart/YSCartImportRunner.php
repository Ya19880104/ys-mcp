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
 * 時間預算（budget()）：用完就不開始下一列、也不再下載這一列剩下的圖片；那一列與之後的列不寫入、標 not_run（已下載的圖片列在 media）。
 * 庫存用 mode=adjust 加減時，已套用的每一項列在 stock_applied（後面的項目失敗時重送前要拿掉，不然會再加減一次）。
 * 整批的具名鎖在 YSCartImportTools::import()（逐列重新規劃與寫入都在鎖裡）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartImportRunner {

	/**
	 * 整批的時間預算上限（秒）：用完就不開始下一列、不再下載圖片。
	 * 比反向代理常見的 100 秒逾時（例如 Cloudflare 524）短很多：最後一列開始後還要送表單、讀回、上架，最多再下載一張圖。
	 */
	public const TIME_BUDGET = 60;

	/** PHP 執行時間上限很短時的最低預算（秒）。 */
	public const MIN_BUDGET = 5;

	/**
	 * 執行整批。
	 *
	 * @param array<string, mixed> $input 工具輸入（已經過驗證）。
	 * @param float|null           $start 這次執行開始的時間（microtime(true)；含等鎖的時間）；null＝現在。
	 * @return array<string, mixed>
	 */
	public static function run( array $input, ?float $start = null ): array {
		$match_by    = 'id' === ( $input['match_by'] ?? 'sku' ) ? 'id' : 'sku';
		$on_existing = 'update' === ( $input['on_existing'] ?? 'skip' ) ? 'update' : 'skip';
		$rows        = array_values( (array) ( $input['rows'] ?? [] ) );
		$deadline    = ( $start ?? microtime( true ) ) + self::budget();
		$stopped     = false;
		$results     = [];
		$seen        = [
			'sku' => [],
			'id'  => [],
		];
		foreach ( $rows as $i => $row ) {
			$index = $i + 1;
			if ( $stopped || microtime( true ) > $deadline ) {
				$results[] = self::blank( $index, [ 'result' => 'not_run', 'error' => '整批超過時間預算，這一列沒有執行（沒有寫入）。請重新預覽後重送這幾列。' ] );
				continue;
			}
			$plan = YSCartImportPlanner::plan_row( is_array( $row ) ? $row : [], $index, $match_by, $on_existing, true, $seen );
			$out  = self::run_row( $plan, $deadline );
			// 這一列下載圖片時預算用完：後面的列也不開始。
			$stopped   = 'not_run' === $out['result'];
			$results[] = $out;
		}
		$counts = [
			'created'   => 0,
			'updated'   => 0,
			'skipped'   => 0,
			'partial'   => 0,
			'uncertain' => 0,
			'failed'    => 0,
			'not_run'   => 0,
		];
		$retry  = [];
		foreach ( $results as $r ) {
			++$counts[ $r['result'] ];
			if ( isset( $r['retry'] ) ) {
				$retry[] = '第 ' . $r['index'] . ' 列：' . $r['retry'];
			}
		}
		$out = [
			'results' => $results,
			'counts'  => $counts,
			'note'    => '逐列執行：一列失敗不影響其他列；partial 的列前面的步驟已寫入（written），從 failed_step 那一步起沒有寫入，不會自動還原。要補做請重新預覽後只送那幾列。'
				. 'uncertain 的列 failed_step 那一步可能已經寫入（YS CART 停在半路），先用 yscart-product-get 重讀核對，不要直接重送。',
		];
		if ( [] !== $retry ) {
			$out['retry'] = implode( ' ', $retry );
		}
		return $out;
	}

	/**
	 * 這次執行的時間預算（秒）：TIME_BUDGET 與 PHP 執行時間上限減 15 秒取小的（沒有上限時＝TIME_BUDGET），最少 MIN_BUDGET。
	 * 篩選器 ys_mcp_yscart_import_budget 只能調短（主機前面的代理逾時更短時；也給測試用），調長不採用。
	 */
	public static function budget(): int {
		$limit  = (int) ini_get( 'max_execution_time' );
		$budget = $limit > 0 ? max( self::MIN_BUDGET, min( self::TIME_BUDGET, $limit - 15 ) ) : self::TIME_BUDGET;
		$short  = (int) apply_filters( 'ys_mcp_yscart_import_budget', $budget );
		return max( 1, min( $budget, $short ) );
	}

	/**
	 * 一列（1.6.0 起檔案匯入的背景執行也用；呼叫端要先拿到 YSCartImportTools::lock_name() 的鎖）。
	 *
	 * @param array<string, mixed> $plan     YSCartImportPlanner::plan_row()。
	 * @param float                $deadline 截止時間（microtime(true)）。
	 * @param bool                 $hold     圖片都下載好、但過了截止時間：true＝先不寫商品（回 not_run，圖片在 media，下次直接用）；false＝照寫。
	 * @return array<string, mixed>
	 */
	public static function run_row( array $plan, float $deadline, bool $hold = false ): array {
		$plan['hold'] = $hold;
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
		$was      = $creating ? null : YSCartProductTools::fresh_product( (int) $plan['product_id'] );
		$unsure   = false;
		foreach ( $plan['steps'] as $step ) {
			$done = self::step( $step, $plan, $out, $deadline );
			if ( true !== $done ) {
				if ( 'ys_mcp_yscart_time_budget' === $done->get_error_code() && [] === $out['written'] && null === $out['partially_written'] ) {
					// 下載圖片前預算用完：這一列沒有寫入商品（已處理好的圖片在 media）。
					$out['result'] = 'not_run';
					$out['error']  = $done->get_error_message() . '這一列沒有寫入商品，之後的列也沒有執行。請重新預覽後重送這幾列；'
						. ( [] !== self::media_ids( $out['media'] ?? [] ) ? '已下載進媒體庫的圖片在 media，重送時改用其中的 attachment_id，不用再下載。' : '' );
					$out['retry']  = '沒有寫入，可以重送' . ( [] !== self::media_ids( $out['media'] ?? [] ) ? '（圖片改用 media 裡的 attachment_id）' : '' ) . '。';
					return $out;
				}
				$out['failed_step'] = $step;
				$out['error']       = $done->get_error_message();
				$unsure             = 'ys_mcp_yscart_uncertain' === $done->get_error_code();
				break;
			}
			$out['written'][] = $step;
		}
		if ( null !== $out['failed_step'] ) {
			// 1.4.0 複審 D2 L5-2：YS CART 回報停在半路（可能已寫入）的那一步標 uncertain，不標 failed（failed＝這一列沒有寫入，呼叫端會直接重送）。
			// 這一步本身寫了一部分（商品本體已存、子項目沒存好、前幾項庫存已調）也算 partial。
			if ( $unsure ) {
				$out['result'] = 'uncertain';
			} else {
				$out['result'] = [] === $out['written'] && null === $out['partially_written'] ? 'failed' : 'partial';
			}
		} else {
			$out['result'] = $creating ? 'created' : 'updated';
		}
		$retry = [];
		if ( 'uncertain' === $out['result'] ) {
			$retry[] = $out['failed_step'] . ' 這一步可能已經寫入（YS CART 停在半路）：先用 ' . ( null !== $out['product_id']
				? 'yscart-product-get' . ( null !== $plan['tabs'] ? ' 與 yscart-product-tabs-get' : '' ) . '（商品 #' . (int) $out['product_id'] . '）重讀核對'
				: 'yscart-products-list（用' . ( '' !== (string) $plan['sku'] ? ' SKU ' : '名稱' ) . '搜尋）找有沒有剛建立的商品，找到就不要再送' ) . '，不要直接重送這一列。';
		}
		if ( $creating && '' === (string) $plan['sku'] && null !== $out['product_id'] ) {
			$retry[] = '這一列沒有 SKU，已建立商品 #' . (int) $out['product_id'] . '；不要再送這一列（沒有 SKU 對不到，重送會再建立一件）。';
		}
		if ( 'partial' === $out['result'] && [] !== ( $out['stock_applied'] ?? [] ) && 'stock' === $out['failed_step'] ) {
			$retry[] = 'stock 裡已套用的項目（stock_applied）重送前要拿掉，不然 mode=adjust 會再加減一次。';
		}
		if ( [] !== $retry ) {
			$out['retry'] = implode( ' ', $retry );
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
		if ( $id > 0 && ( [] !== $out['written'] || null !== $out['partially_written'] || $unsure ) ) {
			// 1.4.7：只存了一部分、或結果待確認的也要清。1.4.8：上架那一步沒有拿到結果時，現在讀到的可能還是草稿，照整站算。
			$unsure && 'status' === $out['failed_step'] ? YSCartPageCache::site( __( '商品|清快取', 'ys-mcp' ) ) : YSCartPageCache::product( $id, $was );
		}
		return $out;
	}

	/**
	 * 一個步驟。
	 *
	 * @param string               $step     步驟。
	 * @param array<string, mixed> $plan     計畫。
	 * @param array<string, mixed> $out      這一列的結果（就地補上）。
	 * @param float                $deadline 截止時間（下載圖片前看）。
	 * @return true|\WP_Error
	 */
	private static function step( string $step, array $plan, array &$out, float $deadline ) {
		$id = (int) ( $out['product_id'] ?? 0 );
		switch ( $step ) {
			case 'create':
				return self::create( $plan, $out, $deadline );
			case 'update':
				return self::update( $plan, $out, $deadline );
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
				// 已套用的每一項照實列出（mode=adjust 重送會再加減一次，AI 要知道哪些已經做了）。
				$out['stock_applied'] = [];
				foreach ( $plan['stock'] as $k => $item ) {
					YSCartProductTools::fresh_product( $id );
					$res = YSCartProductTools::update_stock( $item + [ 'product_id' => $id ] );
					if ( is_wp_error( $res ) ) {
						$n = $k + 1;
						if ( [] !== $out['stock_applied'] ) {
							$out['partially_written'] = 'stock';
						}
						return new \WP_Error(
							$res->get_error_code(),
							"stock 第 {$n} 項：" . $res->get_error_message()
								. ( [] !== $out['stock_applied'] ? '（前面 ' . count( $out['stock_applied'] ) . ' 項已寫入，列在 stock_applied；重送前把它們拿掉，不然 mode=adjust 會再加減一次）' : '' )
						);
					}
					if ( ! empty( $res['changed'] ) ) {
						$out['stock_applied'][] = [
							'variant_id' => isset( $res['variant_id'] ) ? (int) $res['variant_id'] : null,
							'mode'       => 'set' === ( $item['mode'] ?? 'adjust' ) ? 'set' : 'adjust',
							'delta'      => (int) $res['delta'],
							'before'     => (int) $res['before'],
							'after'      => null === $res['stock_qty'] ? null : (int) $res['stock_qty'], // null＝加減好了，但讀不到現在的數量（1.4.8）。
						];
						$out['warnings'] = array_merge( $out['warnings'], (array) ( $res['warnings'] ?? [] ) );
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
	 * @param array<string, mixed> $plan     計畫。
	 * @param array<string, mixed> $out      結果（就地補上 product_id、警告、頁籤核對）。
	 * @param float                $deadline 截止時間（下載圖片前看）。
	 * @return true|\WP_Error
	 */
	private static function create( array $plan, array &$out, float $deadline ) {
		$media = self::media( $plan, $out, $deadline );
		if ( is_wp_error( $media ) ) {
			return $media;
		}
		// 新增那一步回錯誤時用來找回（只認送出之後才出現的商品，見 find_created()）。
		$since = [ self::max_product_id(), (string) current_time( 'mysql' ) ];
		$res   = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $plan, $media ) {
				return YSCartProductForm::submit( $s, 0, (array) $plan['form'], static fn( YSCartForm $form ) => self::fill( $form, $plan, $media ) );
			}
		);
		if ( [] !== $media ) {
			$out['media'] = YSCartProductTools::media_report( $media );
		}
		if ( is_wp_error( $res ) ) {
			return self::maybe_created( $plan, $out, $res, $since );
		}
		$id = (int) ( $res['query']['id'] ?? 0 );
		if ( ! YSCartProductTools::created_ok( $res['query'] ) || $id <= 0 ) {
			// 1.4.0 複審 D2 L5-7：YS CART 停在半路（商品可能已建立）回 ys_mcp_yscart_uncertain，不當成拒絕。
			$halt = YSCartProductTools::form_halt( $res );
			$fail = null !== $halt
				? YSCartProductTools::halt_error( $halt, '新增商品', 'yscart-product-get' )
				: YSCartFormOps::refused( $res['notices'], '新增商品', 'YS CART 沒有建立商品（沒有回到編輯頁）。' );
			return self::maybe_created( $plan, $out, $fail, $since, $id );
		}
		$out['product_id'] = $id;
		$recheck           = self::recheck_row( $plan, $out, null );
		if ( null !== $recheck ) {
			$out['warnings'] = array_merge( $out['warnings'], array_filter( [ $res['short'] ] ) );
			return $recheck;
		}
		return self::after_form( $plan, $out, $res, 'create' );
	}

	/**
	 * 更新：編輯頁同一次送出；欄位讀回比對。
	 *
	 * @param array<string, mixed> $plan     計畫。
	 * @param array<string, mixed> $out      結果。
	 * @param float                $deadline 截止時間（下載圖片前看）。
	 * @return true|\WP_Error
	 */
	private static function update( array $plan, array &$out, float $deadline ) {
		$id    = (int) $out['product_id'];
		$media = self::media( $plan, $out, $deadline );
		if ( is_wp_error( $media ) ) {
			return $media;
		}
		$prior = YSCartProductTools::fresh_product( $id ); // 1.4.0 複審 D1：存完讀回再檢查不過時換回的值。
		$res   = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $plan, $media, $id ) {
				$r = YSCartProductForm::submit(
					$s,
					$id,
					(array) $plan['form'],
					static function ( YSCartForm $form ) use ( $plan, $media, $id ) {
						if ( (string) $id !== (string) $form->value( 'product_id' ) ) {
							return new \WP_Error( 'ys_mcp_yscart_form_missing', '後台編輯頁開的不是這個商品。' );
						}
						return self::fill( $form, $plan, $media );
					}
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
			// 1.4.0 複審 D2 L5、L5-7：YS CART 停在半路（子項目沒存好、「商品已儲存，但…」、「提交結果待確認」）：可能已經寫入，
			// 先讀回再檢查（有新的會讀資料的短代碼就換回），再回 ys_mcp_yscart_uncertain（這一列標 uncertain，不是 failed）。
			$halt = YSCartProductTools::form_halt( $res );
			if ( null !== $halt ) {
				$recheck = self::recheck_row( $plan, $out, $prior ? $prior : null );
				if ( null !== $recheck ) {
					return $recheck;
				}
				if ( $halt['saved'] ) {
					$out['partially_written'] = 'update';
				}
				return YSCartProductTools::halt_error( $halt, '修改商品', 'yscart-product-get' . ( null !== $plan['tabs'] ? ' 與 yscart-product-tabs-get' : '' ), $res['short'] );
			}
			return YSCartFormOps::refused( $res['notices'], '修改商品', 'YS CART 沒有儲存這次修改。' );
		}
		$recheck = self::recheck_row( $plan, $out, $prior ? $prior : null );
		if ( null !== $recheck ) {
			$out['warnings'] = array_merge( $out['warnings'], array_filter( [ $res['short'] ] ) );
			return $recheck;
		}
		$res['readback'] = YSCartDescriptionReadback::apply( is_array( $res['readback'] ?? null ) ? $res['readback'] : null, $id, (array) $plan['form'] ); // 描述看資料庫（表單顯示值不準）。
		if ( is_array( $res['readback'] ?? null ) && ! $res['readback']['verified'] ) {
			$out['warnings'][] = '已儲存，但讀回這些欄位和送出的不同（YS CART 可能正規化或過濾了內容）：' . implode( '、', array_slice( (array) $res['readback']['differs'], 0, 10 ) ) . '。';
		}
		return self::after_form( $plan, $out, $res, 'update' );
	}

	/**
	 * 1.4.0 複審 D1：表單存完讀回描述、短描述與頁籤，再檢查一次會讀資料的短代碼（跟單件工具同一套：
	 * YSCartWriteTools::recheck_saved、YSCartTabTools::recheck_product_tabs）。有新的：新增的商品整筆刪掉（這一列沒有寫入）；
	 * 修改的換回寫入前的描述、短描述、頁籤（其他欄位、圖片照存，這一列算 partial）。
	 *
	 * @param array<string, mixed> $plan  計畫。
	 * @param array<string, mixed> $out   結果（就地補上）。
	 * @param object|null          $prior 修改前的商品列（新增 null）。
	 * @param bool                 $may_delete 新增的不過時可不可以整筆刪掉（事後用 SKU／名稱找到的不一定是這次建立的：false，只清空描述）。
	 */
	private static function recheck_row( array $plan, array &$out, ?object $prior, bool $may_delete = true ): ?\WP_Error {
		$id   = (int) $out['product_id'];
		$form = (array) $plan['form'];
		$old  = null;
		if ( null !== $prior ) {
			$old = [];
			foreach ( YSCartWriteTools::RECHECK_FIELDS as $field ) {
				if ( array_key_exists( $field, $form ) ) {
					$old[ $field ] = (string) ( $prior->{$field} ?? '' );
				}
			}
		}
		// 1.4.0 複審 D2 S4：描述與頁籤兩個都檢查、不過的都換回（以前描述不過就不看頁籤，修改時頁籤裡的新短代碼留著）。
		// 先描述（直接寫資料表），再頁籤（後台表單送出時描述已經是換回的值）；新增的描述不過時商品已經刪掉，頁籤讀不到就不用看。
		$errors = [];
		$desc   = null === $old || [] !== $old ? YSCartWriteTools::recheck_saved( $id, $old, $form, '商品 #' . $id, $may_delete ) : null;
		if ( null !== $desc ) {
			$errors[] = $desc;
		}
		if ( null !== $plan['tabs'] ) {
			$tabs = YSCartTabTools::recheck_product_tabs( $id, (array) ( $plan['tabs']['state'] ?? [] ), (array) $plan['tabs']['plan'], null !== $prior );
			if ( null !== $tabs && null === $prior ) {
				$row  = \YangSheep\Ecommerce\Models\YSProduct::find( $id );
				$tabs = \YangSheep\MCP\Security\YSShortcodeGuard::with_outcome(
					$tabs,
					! $row ? '剛建立的商品 #' . $id . ' 已刪除。' : ( $may_delete
						? YSCartWriteTools::drop_new( $id, [ 'description' => '', 'short_description' => '' ], $row )
						: '商品 #' . $id . ' 是送出後用 SKU／名稱找到的，不一定是這次建立的，所以沒有刪除、頁籤也沒動（仍是草稿）；請立刻到 YS CART 後台核對：是這次建立的就刪掉。' )
				);
			}
			if ( null !== $tabs ) {
				$errors[] = $tabs;
			}
		}
		if ( [] === $errors ) {
			return null;
		}
		$error = \YangSheep\MCP\Security\YSShortcodeGuard::combine( ...$errors );
		if ( null === $prior ) {
			$out['product_id'] = \YangSheep\Ecommerce\Models\YSProduct::find( $id ) ? $id : null;
		} else {
			$out['partially_written'] = 'update';
		}
		return $error;
	}

	/**
	 * 表單送出之後：YS CART 回報子項目沒存好、簡短描述的格式沒有保住，就算這一步失敗（商品本體已存）；頁籤讀回比對 baseline。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @param array<string, mixed> $out  結果。
	 * @param array<string, mixed> $res  YSCartProductForm::submit() 的結果。
	 * @param string               $step 哪一步（create｜update）。
	 * @return true|\WP_Error
	 */
	private static function after_form( array $plan, array &$out, array $res, string $step ) {
		$query           = $res['query'];
		$out['warnings'] = array_merge( $out['warnings'], YSCartProductTools::redirect_warnings( $query ) );
		$out['warnings'] = array_merge( $out['warnings'], array_map( 'strval', (array) ( $plan['form_warnings'] ?? [] ) ) );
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
			return new \WP_Error( 'ys_mcp_yscart_write_refused', 'YS CART 回報商品本體已存，但這部分沒有存成：' . $failed . '（attributes＝屬性、variants＝規格、digital＝數位檔案、tabs＝頁籤）。請到後台或用讀取工具核對。' . $res['short'] );
		}
		if ( '' !== $res['short'] ) {
			$out['partially_written'] = $step;
			return new \WP_Error( 'ys_mcp_yscart_short_description', '其他要改的已經存了。' . $res['short'] );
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
	 * 下載或對應這一列的圖片（看截止時間）；出錯時已處理好的圖片也記進 media（照實回報、重送可用 attachment_id）。
	 *
	 * @param array<string, mixed> $plan     計畫。
	 * @param array<string, mixed> $out      結果。
	 * @param float                $deadline 截止時間。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function media( array $plan, array &$out, float $deadline ) {
		$media = YSCartProductTools::resolve_media( $plan['media'], $deadline );
		if ( is_wp_error( $media ) ) {
			$done = (array) ( $media->get_error_data()['done'] ?? [] );
			if ( [] !== self::media_ids( $done ) ) {
				$out['media'] = YSCartProductTools::media_report( $done );
			}
		} elseif ( ! empty( $plan['hold'] ) && microtime( true ) >= $deadline && self::downloaded( $media ) ) {
			// 1.6.0：下載圖片就把時間用完了，這一列留到下一段再寫。
			$out['media'] = YSCartProductTools::media_report( $media );
			return new \WP_Error( 'ys_mcp_yscart_time_budget', '圖片下載好了，這次執行的時間預算也用完了。' );
		}
		return $media;
	}

	/**
	 * 這一列有沒有剛下載進媒體庫的圖片。
	 *
	 * @param array<string, mixed> $media 圖片。
	 */
	private static function downloaded( array $media ): bool {
		foreach ( array_merge( [ $media['image'] ?? null ], (array) ( $media['gallery'] ?? [] ) ) as $img ) {
			if ( is_array( $img ) && ! empty( $img['sideloaded'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * media_report() 裡的媒體庫 ID。
	 *
	 * @param array<string, mixed> $media 圖片。
	 * @return int[]
	 */
	public static function media_ids( array $media ): array {
		$ids = [];
		foreach ( array_merge( [ $media['image'] ?? null ], (array) ( $media['gallery'] ?? [] ) ) as $img ) {
			if ( is_array( $img ) && (int) ( $img['attachment_id'] ?? 0 ) > 0 ) {
				$ids[] = (int) $img['attachment_id'];
			}
		}
		return $ids;
	}

	/**
	 * 新增那一步回錯誤時，再查一次：商品其實建立了（例如送出後連線中斷、YS CART 停在半路）就照實回報
	 * （uncertain、partially_written=create）。1.4.0 複審 D2 L5-7：找到的商品照存好的路徑讀回再檢查（有新的會讀資料的短代碼就整筆刪掉）。
	 *
	 * @param array<string, mixed>     $plan  計畫。
	 * @param array<string, mixed>     $out   結果。
	 * @param \WP_Error                $err   錯誤。
	 * @param array{0:int, 1:string}   $since 送出前的最大商品 ID 與時間（YS CART 的 created_at 同一個時區）。
	 * @param int                      $hint  導回網址的商品 ID（YS CART 子項目沒存好時導回編輯頁；沒有＝0）。
	 * @return true|\WP_Error
	 */
	private static function maybe_created( array $plan, array &$out, \WP_Error $err, array $since, int $hint = 0 ) {
		$own = $hint > $since[0];
		$id  = $own ? $hint : self::find_created( (string) $plan['sku'], (string) $plan['title'], $since[0], $since[1] );
		if ( null !== $id ) {
			$out['product_id'] = $id;
			$recheck           = self::recheck_row( $plan, $out, null, $own );
			if ( null !== $recheck ) {
				return $recheck;
			}
			$out['warnings'][]        = '新增那一步沒有正常完成，但送出之後站上出現了同樣' . ( '' !== (string) $plan['sku'] ? ' SKU 與' : '' ) . '名稱的商品 #' . $id . '（可能已建立），請用 yscart-product-get 核對，不要直接重送這一列。';
			$out['partially_written'] = 'create';
			return new \WP_Error( 'ys_mcp_yscart_uncertain', $err->get_error_message() );
		}
		return $err;
	}

	/**
	 * 找這次送出後才建立的商品：有 SKU 用 SKU、沒有就用名稱；只認 ID 大於送出前的最大 ID、建立時間不早於送出前、
	 * 名稱相同、而且剛好一件。YS CART 的商品不記建立者（商品表沒有作者欄位、新增不寫修訂與日誌），
	 * 所以用「送出前的最大 ID」代替：整批在具名鎖裡，別的批次上架不會同時建立；剩下的是同一時間有人在後台建立同 SKU 同名稱的商品。
	 *
	 * @param string $sku           SKU（空字串＝用名稱）。
	 * @param string $title         名稱（這一列送出的）。
	 * @param int    $max_id_before 送出前的最大商品 ID。
	 * @param string $started_at    送出前的時間（current_time('mysql')）。
	 */
	public static function find_created( string $sku, string $title, int $max_id_before, string $started_at ): ?int {
		global $wpdb;
		$table = $wpdb->prefix . 'ys_ec_products';
		if ( '' === $sku && '' === $title ) {
			return null;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀、表名來自 YS CART
		$rows = '' !== $sku
			? $wpdb->get_results( $wpdb->prepare( "SELECT id, title, created_at FROM {$table} WHERE sku = %s AND status <> 'trash' AND id > %d ORDER BY id LIMIT 3", $sku, $max_id_before ) )
			: $wpdb->get_results( $wpdb->prepare( "SELECT id, title, created_at FROM {$table} WHERE title = %s AND status <> 'trash' AND id > %d ORDER BY id LIMIT 3", $title, $max_id_before ) );
		// phpcs:enable
		if ( ! is_array( $rows ) || 1 !== count( $rows ) ) {
			return null;
		}
		$got = (string) $rows[0]->title;
		if ( ( $got !== $title && $got !== sanitize_text_field( $title ) ) || (string) $rows[0]->created_at < $started_at ) {
			return null;
		}
		return (int) $rows[0]->id;
	}

	/**
	 * 現在的最大商品 ID（含垃圾桶）。product-create 停在半路時找回商品也用。
	 */
	public static function max_product_id(): int {
		global $wpdb;
		$table = $wpdb->prefix . 'ys_ec_products';
		return (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀、表名來自 YS CART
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
