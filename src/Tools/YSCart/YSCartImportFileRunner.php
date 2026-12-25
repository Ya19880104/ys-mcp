<?php
/**
 * YS CART 檔案匯入的背景執行：一件商品怎麼處理（鎖、游標、進度、時間預算、中斷接回、取消在 YSImportFileLoop）。
 *
 * 每一件：
 * 1. 再讀一次網站上的商品，跟核准時記下的比（hash、每個要改的格子、要新增的規格與貨號還沒有人用）；核准之後有人改過就不寫，說明原因。
 * 2. 跟 yscart-products-import 同一條路檢查、寫入（YSCartImportPlanner、YSCartImportRunner），結果的分類與說明也一樣。
 * 3. 圖片在寫入那一件時同步下載；下載就把時間用完了，已下載的換成媒體庫 ID 存回工作，下一段接著寫，不重複下載。
 *
 * 跟 yscart-products-import 用同一把鎖（一個網站同時只跑一批）：被占用時過一會再試，不算失敗。
 * 寫入是在另一個程序（後台表單）做的，這邊的程序被砍掉時不知道寫好了沒有：不重試，看網站上的內容照實說（interrupted()）。
 *
 * 一件存的資料：{ line, action（create、update、skip、error）, id, sku, name, row, hash, was, why, errors, notes }（YSCartImportFilePlan）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Import\YSImportFileLoop;
use YangSheep\MCP\Import\YSImportFileRows;
use YangSheep\MCP\Import\YSImportImageFetcher;
use YangSheep\MCP\Import\YSImportJobs;

defined( 'ABSPATH' ) || exit;

final class YSCartImportFileRunner extends YSImportFileRows {

	/** 工作紀錄裡的種類（YSImportJobs::RUNNERS）。 */
	public const KEY = 'yscart-products';

	/** 結果分類（和 yscart-products-import 相同；沒有 not_run：時間用完的留到下一段）。 */
	public const ACTIONS = [ 'created', 'updated', 'skipped', 'partial', 'uncertain', 'failed' ];

	/** 核准之後商品被改過。 */
	public const CHANGED = '核准之後有人改過這件商品，沒有寫入。請確認商品現在的內容，再把這一件重新匯入。';

	/** 鎖被占用時幾秒後再試。 */
	public const RETRY = 60;

	/** 每一件至少給幾秒：一段的時間快用完時，圖片多的商品也一定下載得到下一張，不會停在原地。 */
	private const MIN_SECONDS = 3;

	/**
	 * 跑一段。
	 *
	 * @param string $job_id 工作 id。
	 * @return bool 還沒做完（要再排一次）。
	 */
	public static function run( string $job_id ): bool {
		return YSImportFileLoop::run( new self( $job_id ) );
	}

	/**
	 * 跟 yscart-products-import 同一把鎖。
	 *
	 * @param string $job_id 不用（一個網站一把）。
	 */
	public static function lock_name( string $job_id ): string {
		unset( $job_id );
		return YSCartImportTools::lock_name();
	}

	/** 別的批次正在寫：過一會再試。 */
	public function busy(): void {
		$state = YSImportJobs::part( $this->job_id, 's' );
		YSImportJobs::later( YSImportJobs::HOOK_RUN, [ $this->job_id, is_array( $state ) ? (int) ( $state['runs'] ?? 0 ) : 0 ], self::RETRY );
	}

	/**
	 * 沒有整個檔案共用的選項：每一件要改什麼，建立工作時就算好了。
	 *
	 * @param array<string, mixed> $job 工作紀錄。
	 */
	public function open( array $job ): void {
		unset( $job );
	}

	/**
	 * 略過與不合格的不花時間；要寫的一件算 1，每張要下載的圖片再加 1。
	 *
	 * @param mixed $item 一件。
	 */
	public function weight( $item ): int {
		if ( ! is_array( $item ) || ! in_array( $item['action'] ?? '', [ 'create', 'update' ], true ) ) {
			return 0;
		}
		return 1 + count( array_filter( array_merge( [ $item['row']['image'] ?? null ], (array) ( $item['row']['gallery'] ?? [] ) ), 'is_string' ) );
	}

	/**
	 * 一件。
	 *
	 * @param array<string, mixed> $item     一件。
	 * @param float                $deadline 這一段的截止時間。
	 * @return array<string, mixed>
	 */
	public function row( array $item, float $deadline ): array {
		if ( 0 === $this->weight( $item ) ) {
			return [ 'result' => $this->untouched( $item ) ];
		}
		try {
			$can  = YSCartEnv::can( YSCartEnv::PAGE_PRODUCTS, '從檔案匯入商品' );
			$stop = true === $can ? self::changed( $item ) : $can->get_error_message();
			$plan = '' === $stop ? YSCartImportFilePlan::check( $item ) : [];
		} catch ( YSCartImportProblem $e ) {
			$stop = $e->text;
		} catch ( \Throwable $e ) {
			error_log( '[YS MCP] YS CART 檔案匯入第 ' . (int) $item['line'] . ' 行，檢查時出錯：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$stop = '檢查這件商品時程式出錯，沒有寫入。錯誤內容記在網站的 PHP 錯誤紀錄。';
		}
		if ( '' !== $stop ) {
			return [ 'result' => $this->failed( $item, [ $stop ] ) ];
		}
		try {
			$res = YSCartImportRunner::run_row( $plan, max( $deadline, microtime( true ) + self::MIN_SECONDS ), true );
		} catch ( \Throwable $e ) {
			error_log( '[YS MCP] YS CART 檔案匯入第 ' . (int) $item['line'] . ' 行，寫入時出錯：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return [ 'result' => [ 'action' => 'uncertain' ] + $this->failed( $item, [ '寫入這件商品時程式出錯，可能已經寫了一部分。請先用 yscart-product-get 確認內容，不要直接再匯入。錯誤內容記在網站的 PHP 錯誤紀錄。' ] ) ];
		}
		$item = self::keep_images( $item, (array) ( $res['media'] ?? [] ) );
		return 'not_run' === $res['result'] ? [ 'again' => $item ] : [ 'result' => $this->report( $item, $res ) ];
	}

	/**
	 * 上一段做到這一件時程序中斷：不重試，看網站上現在的內容說清楚。
	 *
	 * @param array<string, mixed> $item 一件。
	 * @return array<string, mixed>
	 */
	public function interrupted( array $item ): array {
		if ( 0 === $this->weight( $item ) ) {
			return $this->untouched( $item );
		}
		$why = '處理到這一件時程序中斷（可能逾時或記憶體不足），';
		try {
			if ( 'create' === $item['action'] ) {
				$ids = YSCartImportPlanner::ids_by_sku( (string) $item['sku'] );
				if ( [] === $ids ) {
					return $this->failed( $item, [ $why . "網站上沒有貨號「{$item['sku']}」的商品，沒有建立。可以把這一件再匯入一次。" ] );
				}
				return [
					'action'     => 'uncertain',
					'product_id' => $ids[0],
				] + $this->failed( $item, [ $why . "網站上有貨號「{$item['sku']}」的商品 #" . implode( '、#', $ids ) . '，可能是這次建立的，內容不一定完整。請用 yscart-product-get 確認，不要再新增一次。' ] );
			}
			$added = self::added( $item, YSCartImportSite::products( [ (int) $item['id'] ] )[ (int) $item['id'] ] ?? null );
			if ( [] !== $added ) {
				return [ 'action' => 'uncertain' ] + $this->failed( $item, [ $why . '網站上已經有要新增的規格 ' . implode( '、', $added ) . '，可能是這次加的，內容不一定完整。請先用 yscart-product-get 確認，不要直接再匯入。' ] );
			}
			if ( '' === self::changed( $item ) ) {
				return $this->failed( $item, [ $why . '網站上的內容還是原本的，沒有寫入。可以把這一件再匯入一次。' ] );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return [ 'action' => 'uncertain' ] + $this->failed( $item, [ $why . '可能已經寫了一部分。請先用 yscart-product-get 確認內容，再決定要不要重新匯入。' ] );
	}

	/** 進度寫不進資料庫的說明。 */
	public function write_failed(): string {
		return '進度寫不進資料庫（資料表 ' . YSImportJobs::table() . '），工作停止；已經寫好的商品留著。請網站管理員檢查資料庫，再用同一個檔案匯入一次（已經寫好的會略過）。';
	}

	/**
	 * 失敗的結果。
	 *
	 * @param array<string, mixed> $item   一件。
	 * @param string[]             $errors 原因。
	 * @return array<string, mixed>
	 */
	public function failed( array $item, array $errors ): array {
		return [
			'row'        => (int) ( $item['line'] ?? 0 ),
			'action'     => 'failed',
			'product_id' => (int) ( $item['id'] ?? 0 ) > 0 ? (int) $item['id'] : null,
			'sku'        => (string) ( $item['sku'] ?? '' ),
			'name'       => (string) ( $item['name'] ?? '' ),
			'errors'     => $errors,
			'warnings'   => array_map( 'strval', (array) ( $item['notes'] ?? [] ) ),
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 建立工作時就決定不寫的：不合格，或沒有要改的。
	 *
	 * @param array<string, mixed> $item 一件。
	 * @return array<string, mixed>
	 */
	private function untouched( array $item ): array {
		if ( 'skip' !== ( $item['action'] ?? '' ) ) {
			return $this->failed( $item, [] === (array) ( $item['errors'] ?? [] ) ? [ '這一件的資料不見了。' ] : (array) $item['errors'] );
		}
		return [ 'action' => 'skipped' ] + $this->failed( $item, [] ) + [ 'notes' => [ (string) $item['why'] ] ];
	}

	/**
	 * 核准之後商品有沒有被改過、要用的貨號有沒有被用掉；空字串＝沒有。
	 *
	 * @param array<string, mixed> $item 一件。
	 */
	private static function changed( array $item ): string {
		if ( 'update' !== $item['action'] ) {
			return YSCartImportSkus::taken( $item );
		}
		$product = YSCartImportSite::products( [ (int) $item['id'] ] )[ (int) $item['id'] ] ?? null;
		if ( null === $product || 'trash' === $product['status'] ) {
			return "商品 #{$item['id']} 在核准之後被刪除了，沒有寫入。";
		}
		$added = self::added( $item, $product );
		if ( [] !== $added ) {
			return '核准之後已經有人加了這個規格：' . implode( '、', $added ) . '，這一件沒有寫入。請確認商品現在的規格，再把還要改的重新匯入。';
		}
		if ( $product['hash'] !== $item['hash'] ) {
			return self::CHANGED;
		}
		foreach ( (array) $item['was'] as $path => $was ) {
			$now = YSCartImportDiff::now( $product, (string) $path );
			if ( $now !== $was ) {
				return 1 === preg_match( '/(?:^|\.)stock_qty$/', (string) $path )
					? "核准之後庫存變了（核准時 {$was}，現在 " . ( $now ?? '讀不到' ) . '，可能有人下單），沒有寫入。請重新匯出，再把這一件匯入一次。'
					: self::CHANGED;
			}
		}
		return YSCartImportSkus::taken( $item );
	}

	/**
	 * 要新增的規格，網站上現在已經有的。
	 *
	 * @param array<string, mixed>      $item    一件。
	 * @param array<string, mixed>|null $product 網站上的。
	 * @return string[] 規格 ID 與標籤。
	 */
	private static function added( array $item, ?array $product ): array {
		$out = [];
		foreach ( array_keys( (array) $item['was'] ) as $path ) {
			if ( '+' === ( (string) $path )[0] ) {
				$out[] = YSCartImportDiff::now( $product, (string) $path );
			}
		}
		return array_values( array_filter( $out ) );
	}

	/**
	 * 寫入的結果 → 查進度看到的一列。
	 *
	 * @param array<string, mixed> $item 一件。
	 * @param array<string, mixed> $res  YSCartImportRunner::run_row()。
	 * @return array<string, mixed>
	 */
	private function report( array $item, array $res ): array {
		$rest = [ $res['retry'] ?? '' ];
		if ( null !== $res['error'] && 'publish' === ( $item['row']['status'] ?? '' ) && 'draft' === ( $res['status'] ?? '' ) ) {
			$rest[] = '這件商品現在是草稿，還沒有改成「已發佈」。';
		}
		$out = [
			'action'     => (string) $res['result'],
			'product_id' => $res['product_id'],
			'errors'     => null === $res['error'] ? [] : [ (string) preg_replace( '/^第 \d+ 列：/u', '', (string) $res['error'] ) ],
			'warnings'   => array_values( array_unique( array_map( 'strval', array_merge( (array) $item['notes'], $res['warnings'], array_filter( $rest ) ) ) ) ),
		] + $this->failed( $item, [] );
		foreach ( [ 'written', 'partially_written', 'failed_step', 'stock_applied' ] as $key ) {
			if ( ! empty( $res[ $key ] ) && ( 'written' !== $key || in_array( $res['result'], [ 'partial', 'uncertain' ], true ) ) ) {
				$out[ $key ] = $res[ $key ];
			}
		}
		return $out;
	}

	/**
	 * 剛下載進媒體庫的圖片：網址換成媒體庫 ID，並在附件記下來源（之後同一個網址不會再下載一次）。
	 *
	 * @param array<string, mixed> $item  一件。
	 * @param array<string, mixed> $media YSCartProductTools::media_report()。
	 * @return array<string, mixed>
	 */
	private static function keep_images( array $item, array $media ): array {
		$swap = static function ( $ref, $got ) {
			$id = is_array( $got ) ? (int) ( $got['attachment_id'] ?? 0 ) : 0;
			if ( ! is_string( $ref ) || $id <= 0 ) {
				return $ref;
			}
			if ( ! empty( $got['sideloaded'] ) ) {
				update_post_meta( $id, YSImportImageFetcher::META_HASH, YSImportImageFetcher::hash( $ref ) );
				update_post_meta( $id, YSImportImageFetcher::META_URL, esc_url_raw( $ref ) );
			}
			return $id;
		};
		if ( isset( $item['row']['image'] ) ) {
			$item['row']['image'] = $swap( $item['row']['image'], $media['image'] ?? null );
		}
		foreach ( (array) ( $item['row']['gallery'] ?? [] ) as $k => $ref ) {
			$item['row']['gallery'][ $k ] = $swap( $ref, $media['gallery'][ $k ] ?? null );
		}
		return $item;
	}
}
