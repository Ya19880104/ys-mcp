<?php
/**
 * 圖片背景下載：每個物件（商品或變體）一個動作。
 *
 * 物件的 meta `_ys_mcp_import_image_plan` 記這次要掛的每張圖（順序、網址、替代文字、狀態）與所屬工作；寫商品時一起存，
 * 之後 start() 排下載動作。下載完照原本的順序掛上（第一張是主圖，其餘是相簿；變體只有一張）。
 * 失敗重試 2 次（連不上、逾時、429、5xx 才重試）。
 * 下載在鎖外做；下載完拿物件的鎖（img_<id>，寫商品圖片時也拿同一把）、清快取重讀計畫：
 * 計畫已經屬於別的工作（或被清掉）就放棄，不掛圖也不寫計畫（已下載的附件留在媒體庫，下次同網址直接重用）。
 * 已上架商品換圖（計畫有 keep_old）：舊圖先留著，下載全部結束而且有成功的才換；全部失敗保留舊圖。
 * 工作被取消：還沒下載的不再下載，計畫標成結束（目前掛著的圖不動）。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

defined( 'ABSPATH' ) || exit;

final class YSImportImageJob {

	public const META_PLAN = '_ys_mcp_import_image_plan';

	/** 第一次＋重試 2 次。 */
	public const MAX_ATTEMPTS = 3;

	/** 重試間隔（秒，乘上第幾次）。 */
	public const RETRY_DELAY = 60;

	/** 圖片鎖的有效秒數。 */
	public const LOCK_TTL = 60;

	/** 等鎖最多幾秒。 */
	public const LOCK_WAIT = 10.0;

	/**
	 * 物件圖片鎖的名稱（寫商品圖片、寫圖片計畫、掛圖都拿這把）。
	 *
	 * @param int $object_id 商品或變體。
	 */
	public static function lock_name( int $object_id ): string {
		return 'img_' . $object_id;
	}

	/**
	 * 清快取重讀圖片計畫。
	 *
	 * @param int $object_id 商品或變體。
	 * @return array<string, mixed>|null
	 */
	public static function read_plan( int $object_id ): ?array {
		wp_cache_delete( $object_id, 'post_meta' );
		$plan = get_post_meta( $object_id, self::META_PLAN, true );
		return is_array( $plan ) ? $plan : null;
	}

	/**
	 * 新的圖片計畫（寫商品時存進 meta）。
	 *
	 * @param string                           $job_id   工作 id。
	 * @param array<int, array<string, mixed>> $slots    圖片：url、alt、title、attachment_id、state（done／pending）。
	 * @param bool                             $keep_old 已上架：全部下載完才換圖。
	 * @return array<string, mixed>
	 */
	public static function plan( string $job_id, array $slots, bool $keep_old ): array {
		$out = [];
		foreach ( $slots as $s ) {
			$out[] = [
				'url'           => (string) ( $s['url'] ?? '' ),
				'alt'           => (string) ( $s['alt'] ?? '' ),
				'title'         => (string) ( $s['title'] ?? '' ),
				'attachment_id' => (int) ( $s['attachment_id'] ?? 0 ),
				'state'         => (string) ( $s['state'] ?? 'pending' ),
				'error'         => '',
			];
		}
		return [
			'job'         => $job_id,
			'status'      => 'pending',
			'slots'       => $out,
			'keep_old'    => $keep_old,
			'note'        => '',
			'updated_gmt' => gmdate( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * 計畫裡已經有附件的圖（照順序）。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @return int[]
	 */
	public static function resolved_ids( array $plan ): array {
		$ids = [];
		foreach ( (array) ( $plan['slots'] ?? [] ) as $s ) {
			if ( 'done' === ( $s['state'] ?? '' ) && (int) ( $s['attachment_id'] ?? 0 ) > 0 ) {
				$ids[] = (int) $s['attachment_id'];
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * 計畫裡有幾張還要下載。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 */
	public static function pending_in_plan( array $plan ): int {
		$n = 0;
		foreach ( (array) ( $plan['slots'] ?? [] ) as $s ) {
			if ( in_array( $s['state'] ?? '', [ 'pending', 'retry' ], true ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * 排下載動作（物件的計畫在寫商品時已經存好、記著這個工作）。
	 *
	 * @param string $job_id     工作 id。
	 * @param int[]  $object_ids 有圖要下載的物件。
	 */
	public static function start( string $job_id, array $object_ids ): void {
		$object_ids = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) );
		if ( [] === $object_ids ) {
			return;
		}
		YSImportJobs::add_image_ids( $job_id, $object_ids );
		foreach ( $object_ids as $oid ) {
			YSImportJobs::enqueue( YSImportJobs::HOOK_IMAGES, [ $job_id, $oid, 1 ] );
		}
		YSImportJobs::schedule_watch( $job_id );
	}

	/**
	 * 動作：下載一個物件的圖片。下載在鎖外；掛圖與寫計畫在鎖內，先重讀計畫確認還是這個工作。
	 *
	 * @param string $job_id    工作 id。
	 * @param int    $object_id 商品或變體。
	 * @param int    $attempt   第幾次（1 起算）。
	 * @return bool 還有要重試的（run_now 用）。
	 */
	public static function handle( $job_id, $object_id, $attempt = 1 ): bool {
		$job_id    = (string) $job_id;
		$object_id = (int) $object_id;
		$attempt   = max( 1, (int) $attempt );
		$plan      = self::read_plan( $object_id );
		if ( null === $plan || ( $plan['job'] ?? '' ) !== $job_id || 'done' === ( $plan['status'] ?? '' ) ) {
			return false; // 被新的工作取代、已經做完、或物件沒了。
		}
		$job = YSImportJobs::get( $job_id );
		if ( null === $job || ! empty( $job['cancelled'] ) ) {
			self::close( $object_id, $job_id, '工作已取消，沒有下載的圖片不再下載。' );
			return false;
		}
		// 建立工作的代理被撤銷、停用或刪除：整個工作取消（cancel() 會把每個物件的計畫標成結束）。
		if ( YSImportJobs::stop_if_agent_gone( $job_id, $job ) ) {
			return false;
		}
		$product = wc_get_product( $object_id );
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}
		// 背景動作沒有登入的使用者：用建立工作的帳號（附件作者、能力檢查）。
		$restore_user = get_current_user_id();
		$owner        = (int) ( $job['user_id'] ?? 0 );
		if ( $owner > 0 && $owner !== $restore_user ) {
			wp_set_current_user( $owner );
		}
		try {
			// 1.4.7：背景動作不經過工具呼叫，掛圖之後自己清商品的頁面。
			return \YangSheep\MCP\Tools\YSCachePurger::track( static fn(): bool => self::download_and_apply( $job_id, $product, $plan, $attempt ) );
		} finally {
			if ( $owner > 0 && $owner !== $restore_user ) {
				wp_set_current_user( $restore_user );
			}
		}
	}

	/**
	 * handle() 的本體。
	 *
	 * @param string               $job_id  工作 id。
	 * @param \WC_Product          $product 商品或變體。
	 * @param array<string, mixed> $plan    計畫。
	 * @param int                  $attempt 第幾次。
	 */
	private static function download_and_apply( string $job_id, \WC_Product $product, array $plan, int $attempt ): bool {
		$object_id = $product->get_id();
		$title     = (string) $product->get_name( 'edit' );
		// 1. 下載（不拿鎖：下載可能很久，別的請求照樣能改這個商品）。
		$results = [];
		$retry   = false;
		foreach ( (array) $plan['slots'] as $i => $slot ) {
			if ( ! in_array( $slot['state'] ?? '', [ 'pending', 'retry' ], true ) ) {
				continue;
			}
			$got = YSImportImageFetcher::fetch( (string) $slot['url'], $object_id, (string) $slot['alt'], '' !== (string) ( $slot['title'] ?? '' ) ? (string) $slot['title'] : $title );
			if ( is_wp_error( $got ) ) {
				$data          = $got->get_error_data();
				$can_retry     = is_array( $data ) && true === ( $data['retry'] ?? false ) && $attempt < self::MAX_ATTEMPTS;
				$results[ $i ] = [
					'state'         => $can_retry ? 'retry' : 'failed',
					'attachment_id' => 0,
					'error'         => $got->get_error_message() . ( $can_retry ? "（第 {$attempt} 次，稍後重試）" : ( $attempt > 1 ? "（試了 {$attempt} 次）" : '' ) ),
				];
				$retry         = $retry || $can_retry;
				continue;
			}
			$results[ $i ] = [
				'state'         => 'done',
				'attachment_id' => (int) $got,
				'error'         => '',
			];
		}

		// 2. 拿鎖、重讀計畫：下載期間被換掉了就放棄（不掛圖、不寫計畫）。
		$lock = YSImportLock::wait( self::lock_name( $object_id ), self::LOCK_TTL, self::LOCK_WAIT );
		if ( '' === $lock ) {
			// 一直拿不到鎖：稍後整個重來（下載過的圖會照網址重用，不重抓）。
			if ( $attempt < self::MAX_ATTEMPTS ) {
				YSImportJobs::later( YSImportJobs::HOOK_IMAGES, [ $job_id, $object_id, $attempt + 1 ], self::RETRY_DELAY * $attempt );
				return true;
			}
			self::log( "圖片工作 {$job_id}：物件 #{$object_id} 一直拿不到圖片鎖，這次下載的圖片沒有掛上。" );
			return false;
		}
		$finished = false;
		try {
			$fresh = self::read_plan( $object_id );
			if ( null === $fresh || ( $fresh['job'] ?? '' ) !== $job_id || 'done' === ( $fresh['status'] ?? '' ) ) {
				self::log( "圖片工作 {$job_id}：物件 #{$object_id} 在下載期間換了圖片，這個工作放棄它（已下載的附件留在媒體庫）。" );
				return false;
			}
			$plan = $fresh;
			foreach ( $results as $i => $r ) {
				if ( isset( $plan['slots'][ $i ] ) && in_array( $plan['slots'][ $i ]['state'] ?? '', [ 'pending', 'retry' ], true ) ) {
					$plan['slots'][ $i ] = array_merge( $plan['slots'][ $i ], $r );
				}
			}
			self::flush( $object_id );
			$product = wc_get_product( $object_id );
			if ( ! $product instanceof \WC_Product ) {
				return false;
			}
			$ids  = self::resolved_ids( $plan );
			$keep = ! empty( $plan['keep_old'] );
			if ( ! $keep ) {
				self::apply( $product, $ids ); // 照原本的順序掛上，下載一張掛一張。
			}
			$plan['updated_gmt'] = gmdate( 'Y-m-d H:i:s' );
			if ( $retry ) {
				update_post_meta( $object_id, self::META_PLAN, $plan );
				YSImportJobs::later( YSImportJobs::HOOK_IMAGES, [ $job_id, $object_id, $attempt + 1 ], self::RETRY_DELAY * $attempt );
				return true;
			}
			$plan['status'] = 'done';
			if ( $keep ) {
				if ( [] !== $ids ) {
					self::apply( $product, $ids );
				} else {
					$plan['note'] = '圖片全部下載失敗，保留原本的圖片。';
				}
			} elseif ( [] === $ids && [] !== $plan['slots'] ) {
				$plan['note'] = '圖片全部下載失敗，商品沒有圖片。';
			}
			update_post_meta( $object_id, self::META_PLAN, $plan );
			$finished = true;
		} finally {
			YSImportLock::release( self::lock_name( $object_id ), $lock );
			if ( $finished ) {
				YSImportJobs::maybe_finish( $job_id );
			}
		}
		return false;
	}

	/**
	 * 把圖片掛到商品（跟目前一樣就不存）。變體只有主圖。
	 *
	 * @param \WC_Product $product 商品或變體。
	 * @param int[]       $ids     附件（第一張主圖）。
	 */
	public static function apply( \WC_Product $product, array $ids ): void {
		$main    = $ids[0] ?? 0;
		$gallery = $product->is_type( 'variation' ) ? [] : array_slice( $ids, 1 );
		if ( (int) $product->get_image_id( 'edit' ) === $main && array_map( 'intval', (array) $product->get_gallery_image_ids( 'edit' ) ) === $gallery ) {
			return;
		}
		$product->set_image_id( $main > 0 ? $main : '' );
		if ( ! $product->is_type( 'variation' ) ) {
			$product->set_gallery_image_ids( $gallery );
		}
		$product->save();
	}

	/**
	 * 把一個物件的計畫標成結束（取消時用；目前掛著的圖不動）。
	 *
	 * @param int    $object_id 物件。
	 * @param string $job_id    工作 id（計畫要屬於它才動）。
	 * @param string $note      說明。
	 */
	private static function close( int $object_id, string $job_id, string $note ): void {
		$lock = YSImportLock::wait( self::lock_name( $object_id ), self::LOCK_TTL, self::LOCK_WAIT );
		try {
			$plan = self::read_plan( $object_id );
			if ( null === $plan || ( $plan['job'] ?? '' ) !== $job_id || 'done' === ( $plan['status'] ?? '' ) ) {
				return;
			}
			foreach ( $plan['slots'] as $i => $s ) {
				if ( in_array( $s['state'] ?? '', [ 'pending', 'retry' ], true ) ) {
					$plan['slots'][ $i ]['state'] = 'cancelled';
				}
			}
			$plan['status']      = 'done';
			$plan['note']        = $note;
			$plan['updated_gmt'] = gmdate( 'Y-m-d H:i:s' );
			update_post_meta( $object_id, self::META_PLAN, $plan );
		} finally {
			YSImportLock::release( self::lock_name( $object_id ), $lock );
		}
	}

	/**
	 * 工作取消：這個工作每個還沒結束的計畫都標成結束。
	 *
	 * @param string $job_id 工作 id。
	 */
	public static function cancel_plans( string $job_id ): void {
		foreach ( YSImportJobs::image_ids( $job_id ) as $oid ) {
			self::close( $oid, $job_id, '工作已取消，沒有下載的圖片不再下載。' );
		}
	}

	/**
	 * 工作刪除：物件上屬於這個工作的計畫 meta 拿掉。
	 *
	 * @param string $job_id 工作 id。
	 */
	public static function forget_plans( string $job_id ): void {
		foreach ( YSImportJobs::image_ids( $job_id ) as $oid ) {
			$plan = self::read_plan( $oid );
			if ( is_array( $plan ) && ( $plan['job'] ?? '' ) === $job_id ) {
				delete_post_meta( $oid, self::META_PLAN );
			}
		}
	}

	/**
	 * 這個工作還有幾個物件的圖片沒結束（物件刪掉了不算）。
	 *
	 * @param string $job_id 工作 id。
	 */
	public static function pending_objects( string $job_id ): int {
		$n = 0;
		foreach ( YSImportJobs::image_ids( $job_id ) as $oid ) {
			$plan = self::read_plan( $oid );
			if ( is_array( $plan ) && ( $plan['job'] ?? '' ) === $job_id && 'done' !== ( $plan['status'] ?? '' ) && null !== get_post( $oid ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * 計畫還沒結束、卻沒有排著或正在跑的下載動作的物件（看門狗重排）。
	 *
	 * @param string $job_id 工作 id。
	 * @return int[]
	 */
	public static function stuck_objects( string $job_id ): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return [];
		}
		$live = [];
		foreach ( YSImportJobs::live_actions( YSImportJobs::HOOK_IMAGES, $job_id ) as $action ) {
			$live[ (int) ( $action['args'][1] ?? 0 ) ] = true;
		}
		$out = [];
		foreach ( YSImportJobs::image_ids( $job_id ) as $oid ) {
			if ( isset( $live[ $oid ] ) || YSImportLock::held( self::lock_name( $oid ) ) ) {
				continue;
			}
			$plan = self::read_plan( $oid );
			if ( is_array( $plan ) && ( $plan['job'] ?? '' ) === $job_id && 'done' !== ( $plan['status'] ?? '' ) && null !== get_post( $oid ) ) {
				$out[] = $oid;
			}
		}
		return $out;
	}

	/**
	 * 圖片進度（job-get 用）：計數與失敗清單（分頁）。
	 *
	 * @param string $job_id 工作 id。
	 * @param int    $offset 失敗清單從第幾筆開始。
	 * @param int    $limit  最多幾筆。
	 * @return array{objects: int, done: int, failed: int, pending: int, images: int, downloaded: int, failures: array<int, array<string, mixed>>, failures_total: int}
	 */
	public static function report( string $job_id, int $offset = 0, int $limit = 50 ): array {
		$out      = [
			'objects'    => 0,
			'done'       => 0,
			'failed'     => 0,
			'pending'    => 0,
			'images'     => 0,
			'downloaded' => 0,
		];
		$failures = [];
		foreach ( YSImportJobs::image_ids( $job_id ) as $oid ) {
			++$out['objects'];
			$plan = self::read_plan( $oid );
			if ( null === get_post( $oid ) ) {
				++$out['failed'];
				$failures[] = [
					'object_id' => $oid,
					'image'     => 0,
					'url'       => '',
					'reason'    => '商品已經刪除。',
				];
				continue;
			}
			if ( ! is_array( $plan ) || ( $plan['job'] ?? '' ) !== $job_id ) {
				++$out['done']; // 之後又換了圖片（新的工作），這個工作不再處理它。
				continue;
			}
			$bad = 0;
			$ok  = 0;
			foreach ( (array) $plan['slots'] as $n => $s ) {
				++$out['images'];
				$state = (string) ( $s['state'] ?? '' );
				if ( 'done' === $state ) {
					++$ok;
				} elseif ( 'failed' === $state ) {
					++$bad;
					$failures[] = [
						'object_id' => $oid,
						'image'     => $n + 1,
						'url'       => (string) $s['url'],
						'reason'    => (string) $s['error'],
					];
				}
			}
			$out['downloaded'] += $ok;
			if ( 'done' !== ( $plan['status'] ?? '' ) ) {
				++$out['pending'];
			} elseif ( $bad > 0 && 0 === $ok ) {
				++$out['failed'];
			} else {
				++$out['done'];
			}
		}
		$out['failures_total'] = count( $failures );
		$out['failures']       = array_slice( $failures, max( 0, $offset ), max( 0, $limit ) );
		return $out;
	}

	/**
	 * 清商品的快取（讀到資料庫裡的最新值）。
	 *
	 * @param int $object_id 物件。
	 */
	public static function flush( int $object_id ): void {
		clean_post_cache( $object_id );
		wp_cache_delete( $object_id, 'post_meta' );
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $object_id );
		}
		wp_cache_delete( 'woocommerce_product_' . $object_id, 'products' );
	}

	/**
	 * 記到 WooCommerce 的記錄（來源 ys-mcp-import）。
	 *
	 * @param string $message 訊息。
	 */
	public static function log( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->info( $message, [ 'source' => 'ys-mcp-import' ] );
		}
	}
}
