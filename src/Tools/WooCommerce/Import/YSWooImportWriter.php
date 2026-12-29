<?php
/**
 * 商品匯入：照規劃寫一列（WooCommerce CRUD），失敗整列退回。
 *
 * 順序：（更新）拿圖片鎖、拍快照 → 分類與屬性選項（需要時新增）→ 屬性、預設屬性、一般欄位、關聯、現有圖片 → 存檔 →
 * 品牌、圖片計畫 → 變體（逐個存、圖片、欄位層）→ 同步可變商品價格 → Rank Math → 欄位層 commit → 讀回核對。
 * 任何一步失敗：欄位層用快照還原；新增的商品與變體刪掉；既有的商品與變體只還原這一列真的寫過的東西（審查 8）：
 * 寫入期間用 added／updated／deleted_post_meta、set_object_terms、post_updated 記下這個程序對它們寫了哪些 meta 鍵、分類法、文章欄位，
 * 還原時只把這些鍵、分類法、欄位寫回快照的值（同時間別的程序改的庫存、銷量等沒被這一列寫過的鍵不動），
 * 寫回的鍵有 WooCommerce 查詢表的欄位時重算查詢表那一列；這一列補上的圖片替代文字拿掉；
 * 這一列新增、沒有任何物件掛著的分類與屬性選項刪掉（YSWooImportTerms::delete_unused）。
 * 帶代號（$tag，YSWooImportPartial）時：新建的商品與變體第一次存檔就帶簽過的標記（stamp），每次存檔後在工作紀錄認領（claim），
 * 整列成功才拿掉；寫的時候拿著這一列的鎖。程序在中途被砍掉時，下次匯入前 YSWooImportPartial::clean() 核對通過的移到垃圾桶。
 * 關聯商品指到同一批後面才建的 SKU：先記著（deferred），整批寫完由呼叫端補（YSWooImportLinks::apply_deferred）。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Import\YSImportImageJob;
use YangSheep\MCP\Import\YSImportLock;

defined( 'ABSPATH' ) || exit;

final class YSWooImportWriter {

	/** 寫完讀回核對的屬性（描述、名稱會被 WordPress 的存檔過濾調整，不比）。 */
	private const VERIFY = [ 'sku', 'status', 'regular_price', 'sale_price', 'manage_stock', 'stock_quantity', 'catalog_visibility', 'featured', 'tax_status', 'tax_class', 'weight', 'length', 'width', 'height', 'shipping_class_id', 'global_unique_id', 'backorders' ];

	/** 快照時記下的文章欄位。 */
	private const POST_FIELDS = [ 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'menu_order', 'comment_status', 'post_parent', 'post_password', 'post_modified', 'post_modified_gmt' ];

	/** 拿鎖時資料庫放掉了先前拿著的鎖、又拿不回來（YSImportLock::FAIL_LOST）的訊息。 */
	public const LOCK_LOST = '拿鎖時資料庫放掉了先前拿著的鎖，而且拿不回來（同一條連線不能同時拿多把具名鎖，要 MySQL 5.7.5 或 MariaDB 10.0.2 以上），已經全部放掉；這一列沒有寫入。';

	/** 寫回後要重算 WooCommerce 查詢表（wc_product_meta_lookup）的 meta 鍵。 */
	private const LOOKUP_META = [ '_sku', '_global_unique_id', '_regular_price', '_sale_price', '_price', '_sale_price_dates_from', '_sale_price_dates_to', 'total_sales', '_wc_average_rating', '_wc_rating_count', '_stock', '_stock_status', '_manage_stock', '_downloadable', '_virtual', '_tax_status', '_tax_class' ];

	/** @var array<int, array{meta: array<string, bool>, tax: array<string, bool>, post: array<string, bool>}> 這一列寫入期間，既有物件被寫到的 meta 鍵、分類法、文章欄位。 */
	private static array $touched = [];

	/** @var bool 追蹤用的 hook 掛了沒。 */
	private static bool $hooked = false;

	/**
	 * 寫一列。
	 *
	 * @param array<string, mixed> $p         YSWooImportPlanner 的一列。
	 * @param callable             $image_job 回傳圖片工作 id（第一次需要時才建立）：fn(): string。
	 * @param string               $tag       半成品標記（YSWooImportPartial；空字串＝不標）。
	 * @return array<string, mixed> 結果：row、index、action（created／updated／skipped／failed）、product_id、sku、name、errors、warnings、notes（說明，不是警告）、
	 *                              image_objects（要背景下載圖片的物件）、deferred（延後的關聯）。
	 */
	public static function write( array $p, callable $image_job, string $tag = '' ): array {
		$out = [
			'row'           => (int) $p['line'],
			'index'         => (int) $p['index'],
			'action'        => 'failed',
			'product_id'    => (int) $p['product_id'],
			'sku'           => (string) $p['sku'],
			'name'          => (string) $p['name'],
			'errors'        => (array) $p['errors'],
			'warnings'      => (array) $p['warnings'],
			'notes'         => (array) ( $p['notes'] ?? [] ),
			'image_objects' => [],
			'deferred'      => [],
		];
		if ( 'skip' === $p['action'] ) {
			$out['action'] = 'skipped';
			return $out;
		}
		if ( 'error' === $p['action'] || [] !== $p['errors'] ) {
			return $out;
		}
		$update = 'update' === $p['action'];
		$id     = (int) $p['product_id'];
		$part   = '';
		if ( '' !== $tag ) {
			$part = YSWooImportPartial::begin( $tag );
			if ( '' === $part ) {
				$out['errors'][] = self::busy( '這一列正在由另一個請求寫入，這次沒有寫。等那個請求跑完再送這一列。' );
				return $out;
			}
		}
		$lock = '';
		if ( $update ) {
			$lock = YSImportLock::wait( YSImportImageJob::lock_name( $id ), YSImportImageJob::LOCK_TTL, YSImportImageJob::LOCK_WAIT );
			if ( '' === $lock ) {
				if ( '' !== $part ) {
					YSWooImportPartial::end( $tag, $part );
				}
				$out['errors'][] = self::busy( "商品 #{$id} 正在掛背景下載的圖片，請稍後再匯入這一列。" );
				return $out;
			}
			YSImportImageJob::flush( $id );
		}
		$state = [
			'tag'                => $tag,
			'created_product'    => 0,
			'created_variations' => [],
			'snapshots'          => [],
			'touched'            => [],
			'field_snaps'        => [],
			'created_terms'      => [],
			'alts'               => [],
		];
		try {
			$done = self::write_row( $p, $image_job, $state, $out );
		} catch ( \Throwable $e ) {
			$done            = false;
			$out['errors'][] = '寫入時出錯：' . self::message( $e );
		}
		$state['touched'] = self::$touched;
		self::$touched    = [];
		if ( $done ) {
			YSWooImportPartial::unmark( $tag, array_merge( [ (int) $state['created_product'] ], (array) $state['created_variations'] ) );
		} else {
			self::rollback( $state, $out );
			if ( '' !== $tag ) {
				YSWooImportPartial::release( $tag ); // 退回時新建的已經刪掉，認領不再需要。
			}
			$out['action']        = 'failed';
			$out['image_objects'] = [];
			$out['deferred']      = [];
			if ( ! $update ) {
				$out['product_id'] = 0;
			}
		}
		if ( '' !== $lock ) {
			YSImportLock::release( YSImportImageJob::lock_name( $id ), $lock );
		}
		if ( '' !== $part ) {
			YSWooImportPartial::end( $tag, $part );
		}
		return $out;
	}

	/**
	 * 開始追蹤這一列寫到既有物件的哪些東西（拍完快照之後）。
	 *
	 * @param int[] $ids 既有的商品與變體。
	 */
	private static function track( array $ids ): void {
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'added_post_meta', [ self::class, 'on_meta' ], 10, 3 );
			add_action( 'updated_post_meta', [ self::class, 'on_meta' ], 10, 3 );
			add_action( 'deleted_post_meta', [ self::class, 'on_meta' ], 10, 3 );
			add_action( 'set_object_terms', [ self::class, 'on_terms' ], 10, 4 );
			add_action( 'post_updated', [ self::class, 'on_post' ], 10, 3 );
		}
		self::$touched = [];
		foreach ( $ids as $id ) {
			self::$touched[ (int) $id ] = [
				'meta' => [],
				'tax'  => [],
				'post' => [],
			];
		}
	}

	/**
	 * hook：meta 新增、修改、刪除（只記追蹤中的物件）。
	 *
	 * @param mixed  $meta_id   meta id（刪除時是陣列）。
	 * @param int    $object_id 物件。
	 * @param string $meta_key  鍵。
	 */
	public static function on_meta( $meta_id, $object_id = 0, $meta_key = '' ): void {
		unset( $meta_id );
		$oid = (int) $object_id;
		if ( isset( self::$touched[ $oid ] ) ) {
			self::$touched[ $oid ]['meta'][ (string) $meta_key ] = true;
		}
	}

	/**
	 * hook：設定物件的分類。
	 *
	 * @param int    $object_id 物件。
	 * @param mixed  $terms     詞。
	 * @param mixed  $tt_ids    term_taxonomy id。
	 * @param string $taxonomy  分類法。
	 */
	public static function on_terms( $object_id, $terms = null, $tt_ids = null, $taxonomy = '' ): void {
		unset( $terms, $tt_ids );
		$oid = (int) $object_id;
		if ( isset( self::$touched[ $oid ] ) ) {
			self::$touched[ $oid ]['tax'][ (string) $taxonomy ] = true;
		}
	}

	/**
	 * hook：文章更新（記改到的欄位）。
	 *
	 * @param int      $post_id 文章。
	 * @param \WP_Post $after   改之後。
	 * @param \WP_Post $before  改之前。
	 */
	public static function on_post( $post_id, $after = null, $before = null ): void {
		$oid = (int) $post_id;
		if ( ! isset( self::$touched[ $oid ] ) || ! $after instanceof \WP_Post || ! $before instanceof \WP_Post ) {
			return;
		}
		foreach ( self::POST_FIELDS as $field ) {
			if ( (string) $after->{$field} !== (string) $before->{$field} ) {
				self::$touched[ $oid ]['post'][ $field ] = true;
			}
		}
	}

	/**
	 * 本體。回 false＝失敗（錯誤已寫進 $out）。
	 *
	 * @param array<string, mixed> $p         規劃。
	 * @param callable             $image_job 圖片工作 id。
	 * @param array<string, mixed> $state     （傳址）還原需要的東西。
	 * @param array<string, mixed> $out       （傳址）結果。
	 */
	private static function write_row( array $p, callable $image_job, array &$state, array &$out ): bool {
		$update = 'update' === $p['action'];
		$create = (bool) $p['create_terms'];
		if ( $update ) {
			$product = wc_get_product( (int) $p['product_id'] );
			if ( ! $product instanceof \WC_Product ) {
				$out['errors'][] = "商品 #{$p['product_id']} 讀不到。";
				return false;
			}
			$state['snapshots'][ $product->get_id() ] = self::snapshot( $product->get_id() );
			foreach ( $p['variations'] as $v ) {
				if ( (int) $v['id'] > 0 ) {
					$state['snapshots'][ (int) $v['id'] ] = self::snapshot( (int) $v['id'] );
				}
			}
			self::track( array_keys( $state['snapshots'] ) );
		} else {
			$class   = \WC_Product_Factory::get_product_classname( 0, (string) $p['type'] );
			$product = new $class();
			if ( ! $product instanceof \WC_Product ) {
				$out['errors'][] = '不能建立 ' . $p['type'] . ' 類型的商品。';
				return false;
			}
			// 半成品標記：第一次存檔就帶，整列成功才拿掉（審查 4）。
			if ( '' !== (string) $state['tag'] ) {
				YSWooImportPartial::stamp( $product, (string) $state['tag'] );
			}
		}
		$keep_old = $update && in_array( (string) $p['status_before'], YSWooImportPlanner::LIVE, true );

		// 分類、標籤（品牌存檔後設）。
		$term_ids = [];
		foreach ( $p['terms'] as $taxonomy => $values ) {
			$made = [];
			$ids  = YSWooImportTerms::resolve_for_write( (string) $taxonomy, (array) $values, $create, $made );
			$state['created_terms'][ $taxonomy ] = array_merge( $state['created_terms'][ $taxonomy ] ?? [], $made );
			if ( is_wp_error( $ids ) ) {
				$out['errors'][] = YSWooImportTerms::label( (string) $taxonomy ) . '：' . $ids->get_error_message();
				return false;
			}
			$term_ids[ $taxonomy ] = $ids;
		}
		if ( isset( $term_ids[ YSWooImportTerms::CAT ] ) ) {
			$product->set_category_ids( $term_ids[ YSWooImportTerms::CAT ] );
		}
		if ( isset( $term_ids[ YSWooImportTerms::TAG ] ) ) {
			$product->set_tag_ids( $term_ids[ YSWooImportTerms::TAG ] );
		}

		// 屬性。
		$maps = [];
		if ( null !== $p['attributes'] || [] !== $p['variations'] || null !== $p['default_attrs'] ) {
			$list  = null !== $p['attributes'] ? $p['attributes'] : $p['attr_list'];
			$built = YSWooImportAttributes::build( $list, $create, $state['created_terms'] );
			if ( is_wp_error( $built ) ) {
				$out['errors'][] = $built->get_error_message();
				return false;
			}
			$maps = $built['maps'];
			if ( null !== $p['attributes'] ) {
				$product->set_attributes( $built['objects'] );
				YSWooImportWoomp::fill( $product, $built['objects'] );
			}
		}
		if ( null !== $p['default_attrs'] ) {
			$defaults = YSWooImportAttributes::stored( $p['default_attrs'], $maps );
			if ( is_wp_error( $defaults ) ) {
				$out['errors'][] = 'default_attributes：' . $defaults->get_error_message();
				return false;
			}
			$product->set_default_attributes( $defaults );
		}

		// 一般欄位。
		$set = $product->set_props( $p['props'] );
		if ( is_wp_error( $set ) ) {
			$out['errors'][] = '欄位不合 WooCommerce 的規則：' . implode( ' ', $set->get_error_messages() );
			return false;
		}
		if ( '' !== (string) $p['import_key'] ) {
			$product->update_meta_data( YSWooImportPlanner::META_IMPORT_KEY, (string) $p['import_key'] );
		}
		foreach ( $p['links'] as $field => $plan ) {
			$ids = array_map( 'intval', (array) $plan['ids'] );
			if ( 'upsell_skus' === $field ) {
				$product->set_upsell_ids( $ids );
			} elseif ( 'cross_sell_skus' === $field ) {
				$product->set_cross_sell_ids( $ids );
			} elseif ( $product->is_type( 'grouped' ) ) {
				$product->set_children( $ids );
			}
			if ( [] !== $plan['deferred'] ) {
				$out['deferred'][ $field ] = $plan;
			}
		}
		if ( null !== $p['images'] ) {
			YSWooImportImages::set_now( $product, $p['images'], $keep_old, $state['alts'] );
		}

		// 存檔。
		$id = (int) $product->save();
		if ( $id <= 0 ) {
			$out['errors'][] = '商品存不進去。';
			return false;
		}
		if ( ! $update ) {
			$state['created_product'] = $id;
			if ( ! self::claim( $state, $out ) ) {
				return false;
			}
		}
		$out['product_id'] = $id;
		if ( isset( $term_ids[ YSWooImportTerms::BRAND ] ) ) {
			$set = wp_set_object_terms( $id, $term_ids[ YSWooImportTerms::BRAND ], YSWooImportTerms::BRAND, false );
			if ( is_wp_error( $set ) ) {
				$out['errors'][] = '品牌設定失敗：' . $set->get_error_message();
				return false;
			}
		}
		if ( null !== $p['images'] && YSWooImportImages::store_plan( $id, $p['images'], YSWooImportImages::pending( $p['images'] ) > 0 ? (string) $image_job() : '', $keep_old ) ) {
			$out['image_objects'][] = $id;
		}

		// 變體。
		if ( [] !== $p['variations'] ) {
			foreach ( $p['variations'] as $v ) {
				if ( ! self::write_variation( $id, $v, $maps, $keep_old, $image_job, $state, $out ) ) {
					return false;
				}
			}
			\WC_Product_Variable::sync( $id );
			// 同步會再存一次父商品（修改時間變了）：新建的商品重新認領，記下最後存檔的時間。
			if ( ! $update && ! self::claim( $state, $out ) ) {
				return false;
			}
		}

		// Rank Math。
		if ( is_array( $p['rank_math'] ) && [] !== $p['rank_math'] ) {
			$rm = YSWooImportRankMath::write( $id, $p['rank_math'] );
			if ( is_wp_error( $rm ) ) {
				$out['errors'][] = $rm->get_error_message();
				return false;
			}
		}

		// 欄位層。
		if ( is_array( $p['fields'] ) && is_array( $p['fields']['prep'] ?? null ) ) {
			$state['field_snaps'][] = [ 'product', $id, YSWooImportFields::snapshot( 'product', $id, $p['fields']['prep'] ) ];
			$done                   = YSWooImportFields::commit( 'product', $id, $p['fields']['prep'] );
			if ( is_wp_error( $done ) ) {
				$out['errors'][] = 'fields：' . $done->get_error_message();
				return false;
			}
		}

		// 讀回核對。
		YSImportImageJob::flush( $id );
		$fresh = wc_get_product( $id );
		if ( ! $fresh instanceof \WC_Product ) {
			$out['errors'][] = '存檔後讀不到商品。';
			return false;
		}
		$bad = self::verify( $fresh, $p['props'] );
		if ( '' !== $bad ) {
			$out['errors'][] = '存檔後讀回不一致（可能被其他外掛改寫）：' . $bad;
			return false;
		}
		if ( isset( $p['props']['slug'] ) && '' !== $p['props']['slug'] && $fresh->get_slug( 'edit' ) !== $p['props']['slug'] ) {
			$out['warnings'][] = '代稱 ' . $p['props']['slug'] . ' 已經有人用了，WordPress 改成 ' . rawurldecode( (string) $fresh->get_slug( 'edit' ) ) . '。';
		}
		$out['action'] = $update ? 'updated' : 'created';
		$out['sku']    = (string) $fresh->get_sku( 'edit' );
		$out['name']   = mb_substr( (string) $fresh->get_name( 'edit' ), 0, 80 );
		if ( [] !== $p['term_creates'] ) {
			$out['warnings'][] = '新增了：' . implode( '、', $p['term_creates'] ) . '。';
		}
		return true;
	}

	/**
	 * 寫一個變體。
	 *
	 * @param int                                  $parent_id 父商品。
	 * @param array<string, mixed>                 $v         規劃的變體。
	 * @param array<string, array<string, string>> $maps      屬性值對照。
	 * @param bool                                 $keep_old  父商品已上架。
	 * @param callable                             $image_job 圖片工作 id。
	 * @param array<string, mixed>                 $state     （傳址）。
	 * @param array<string, mixed>                 $out       （傳址）。
	 */
	private static function write_variation( int $parent_id, array $v, array $maps, bool $keep_old, callable $image_job, array &$state, array &$out ): bool {
		$label     = 'variations[' . (int) $v['index'] . ']';
		$variation = (int) $v['id'] > 0 ? wc_get_product( (int) $v['id'] ) : new \WC_Product_Variation();
		if ( ! $variation instanceof \WC_Product_Variation ) {
			$out['errors'][] = "{$label}：變體 #{$v['id']} 讀不到。";
			return false;
		}
		if ( (int) $v['id'] <= 0 && '' !== (string) $state['tag'] ) {
			YSWooImportPartial::stamp( $variation, (string) $state['tag'] );
		}
		$variation->set_parent_id( $parent_id );
		if ( ! empty( $v['set_values'] ) ) {
			$stored = YSWooImportAttributes::stored( (array) $v['values'], $maps );
			if ( is_wp_error( $stored ) ) {
				$out['errors'][] = "{$label}：" . $stored->get_error_message();
				return false;
			}
			$variation->set_attributes( $stored );
		}
		$set = $variation->set_props( (array) $v['props'] );
		if ( is_wp_error( $set ) ) {
			$out['errors'][] = "{$label}：" . implode( ' ', $set->get_error_messages() );
			return false;
		}
		$lock = '';
		if ( null !== $v['image'] ) {
			$live = $keep_old && (int) $v['id'] > 0;
			YSWooImportImages::set_now( $variation, $v['image'], $live, $state['alts'] );
			if ( (int) $v['id'] > 0 ) {
				$lock = YSImportLock::wait( YSImportImageJob::lock_name( (int) $v['id'] ), YSImportImageJob::LOCK_TTL, YSImportImageJob::LOCK_WAIT );
				if ( '' === $lock ) {
					$out['errors'][] = self::busy( "{$label}：變體 #{$v['id']} 正在掛背景下載的圖片，請稍後再匯入。" );
					return false;
				}
			}
		}
		try {
			$vid = (int) $variation->save();
			if ( $vid <= 0 ) {
				$out['errors'][] = "{$label}：變體存不進去。";
				return false;
			}
			if ( (int) $v['id'] <= 0 ) {
				$state['created_variations'][] = $vid;
				if ( ! self::claim( $state, $out ) ) {
					return false;
				}
			}
			if ( null !== $v['image'] && YSWooImportImages::store_plan( $vid, $v['image'], YSWooImportImages::pending( $v['image'] ) > 0 ? (string) $image_job() : '', $keep_old && (int) $v['id'] > 0 ) ) {
				$out['image_objects'][] = $vid;
			}
		} finally {
			if ( '' !== $lock ) {
				YSImportLock::release( YSImportImageJob::lock_name( (int) $v['id'] ), $lock );
			}
		}
		if ( is_array( $v['fields'] ) && is_array( $v['fields']['prep'] ?? null ) ) {
			$state['field_snaps'][] = [ 'product_variation', $vid, YSWooImportFields::snapshot( 'product_variation', $vid, $v['fields']['prep'] ) ];
			$done                   = YSWooImportFields::commit( 'product_variation', $vid, $v['fields']['prep'] );
			if ( is_wp_error( $done ) ) {
				$out['errors'][] = "{$label}.fields：" . $done->get_error_message();
				return false;
			}
		}
		YSImportImageJob::flush( $vid );
		$fresh = wc_get_product( $vid );
		$bad   = $fresh instanceof \WC_Product ? self::verify( $fresh, (array) $v['props'] ) : '讀不到';
		if ( '' !== $bad ) {
			$out['errors'][] = "{$label}：存檔後讀回不一致：{$bad}";
			return false;
		}
		return true;
	}

	/**
	 * 讀回核對。
	 *
	 * @param \WC_Product          $product 商品。
	 * @param array<string, mixed> $props   這次設的。
	 * @return string 不一致的說明；一致回空字串。
	 */
	private static function verify( \WC_Product $product, array $props ): string {
		$bad     = [];
		$managed = true === $product->get_manage_stock( 'edit' ) || 'parent' === $product->get_manage_stock( 'edit' );
		$expired = isset( $props['date_on_sale_to'] ) && '' !== (string) $props['date_on_sale_to'] && (string) $props['date_on_sale_to'] < current_time( 'mysql' );
		foreach ( self::VERIFY as $prop ) {
			if ( ! array_key_exists( $prop, $props ) ) {
				continue;
			}
			// WooCommerce 自己的規則會改掉的：沒管理庫存時清掉數量與缺貨下單；特價期間已過時清掉特價。
			if ( 'stock_quantity' === $prop && ( '' === $props[ $prop ] || ! $managed ) ) {
				continue;
			}
			if ( 'backorders' === $prop && ! $managed ) {
				continue;
			}
			if ( 'sale_price' === $prop && $expired ) {
				continue;
			}
			$getter = 'get_' . $prop;
			if ( ! is_callable( [ $product, $getter ] ) ) {
				continue;
			}
			$now  = $product->{$getter}( 'edit' );
			$want = $props[ $prop ];
			if ( is_bool( $want ) ) {
				$same = (bool) $now === $want || ( 'manage_stock' === $prop && $want === ( 'parent' !== $now && (bool) $now ) );
			} elseif ( in_array( $prop, [ 'regular_price', 'sale_price', 'weight', 'length', 'width', 'height' ], true ) && '' !== (string) $want ) {
				$same = 0 === \YangSheep\MCP\Tools\WooCommerce\YSWooHelper::money_cmp( (string) $now, (string) $want ) && '' !== (string) $now;
			} else {
				$same = (string) $now === (string) $want;
			}
			if ( ! $same ) {
				$bad[] = $prop . '（要 ' . YSWooImportPlanner::show( $want ) . '，存了 ' . YSWooImportPlanner::show( $now ) . '）';
			}
		}
		return implode( '；', $bad );
	}

	/**
	 * 拿不到鎖的訊息：碰到舊版資料庫（同一條連線不能同時拿多把具名鎖）時照實說，不說成「別人在寫」；
	 * 先前拿著的鎖（背景工作的 run_、這一列的 part_）拿不回來、已經全部放掉時也照說。
	 *
	 * @param string $default 一般情況的訊息。
	 */
	private static function busy( string $default ): string {
		if ( YSImportLock::FAIL_LOST === YSImportLock::last_failure() ) {
			return self::LOCK_LOST;
		}
		return YSImportLock::nesting_broken() ? '資料庫版本太舊：同一條連線不能同時拿多把具名鎖（要 MySQL 5.7.5 或 MariaDB 10.0.2 以上），這一列沒有寫入。' : $default;
	}

	/**
	 * 新建的物件存檔之後在工作紀錄認領（半成品核對用；YSWooImportPartial::claim()）。
	 *
	 * @param array<string, mixed> $state 寫入時記下的。
	 * @param array<string, mixed> $out   （傳址）結果。
	 * @return bool 寫進去了（沒帶代號也回 true）。
	 */
	private static function claim( array $state, array &$out ): bool {
		if ( '' === (string) $state['tag'] ) {
			return true;
		}
		$ids = array_merge( [ (int) $state['created_product'] ], (array) $state['created_variations'] );
		if ( YSWooImportPartial::claim( (string) $state['tag'], $ids ) ) {
			return true;
		}
		$out['errors'][] = '匯入工作的資料寫不進資料庫（半成品認領），這一列沒有寫入。';
		return false;
	}

	/**
	 * 失敗還原。
	 *
	 * @param array<string, mixed> $state 寫入時記下的。
	 * @param array<string, mixed> $out   （傳址）結果。
	 */
	private static function rollback( array $state, array &$out ): void {
		foreach ( array_reverse( (array) $state['field_snaps'] ) as [ $subtype, $oid, $snap ] ) {
			try {
				$back = YSWooImportFields::restore( (string) $subtype, (int) $oid, (array) $snap );
				if ( is_wp_error( $back ) ) {
					$out['errors'][] = '欄位層沒能完全還原：' . $back->get_error_message();
				}
			} catch ( \Throwable $e ) {
				$out['errors'][] = '欄位層還原時出錯：' . self::message( $e );
			}
		}
		foreach ( array_reverse( (array) $state['created_variations'] ) as $vid ) {
			wp_delete_post( (int) $vid, true );
		}
		if ( (int) $state['created_product'] > 0 ) {
			$product = wc_get_product( (int) $state['created_product'] );
			if ( $product instanceof \WC_Product ) {
				foreach ( $product->get_children() as $cid ) {
					if ( 'product_variation' === get_post_type( (int) $cid ) ) {
						wp_delete_post( (int) $cid, true );
					}
				}
				$product->delete( true );
			}
			wp_delete_post( (int) $state['created_product'], true );
		}
		foreach ( (array) $state['snapshots'] as $oid => $snap ) {
			try {
				self::restore( (int) $oid, (array) $snap, (array) ( $state['touched'][ (int) $oid ] ?? [] ) );
			} catch ( \Throwable $e ) {
				$out['errors'][] = '#' . (int) $oid . ' 還原時出錯：' . self::message( $e ) . '（請到後台確認這個商品）';
			}
		}
		YSWooImportImages::undo_alts( (array) ( $state['alts'] ?? [] ) );
		foreach ( (array) $state['created_terms'] as $taxonomy => $ids ) {
			if ( [] !== $ids ) {
				YSWooImportTerms::delete_unused( (string) $taxonomy, array_map( 'intval', (array) $ids ) );
			}
		}
		if ( [] !== $state['snapshots'] || (int) $state['created_product'] > 0 ) {
			$out['errors'][] = '這一列已整個退回（沒有留下寫了一半的資料）。';
		}
	}

	/**
	 * 快照：文章列的欄位、全部 meta（原始字串）、所有分類。
	 *
	 * @param int $id 商品或變體。
	 * @return array<string, mixed>
	 */
	public static function snapshot( int $id ): array {
		global $wpdb;
		$post  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$meta  = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$terms = [];
		$type  = is_array( $post ) ? (string) $post['post_type'] : '';
		foreach ( '' !== $type ? get_object_taxonomies( $type ) : [] as $taxonomy ) {
			$ids                = wp_get_object_terms( $id, $taxonomy, [ 'fields' => 'ids' ] );
			$terms[ $taxonomy ] = is_array( $ids ) ? array_map( 'intval', $ids ) : [];
		}
		return [
			'post'  => is_array( $post ) ? array_intersect_key( $post, array_flip( self::POST_FIELDS ) ) : null,
			'meta'  => is_array( $meta ) ? $meta : [],
			'terms' => $terms,
		];
	}

	/**
	 * 用快照寫回這一列寫過的東西（審查 8）：只寫回 $touched 記的 meta 鍵、分類法、文章欄位；修改時間一律改回快照的時間
	 *（樂觀鎖用的 date_modified 不變）。寫回的鍵有查詢表的欄位時重算 wc_product_meta_lookup 那一列。
	 *
	 * @param int                  $id      商品或變體。
	 * @param array<string, mixed> $snap    snapshot()。
	 * @param array<string, mixed> $touched 這一列寫過的：meta（鍵 => true）、tax（分類法 => true）、post（欄位 => true）。
	 */
	public static function restore( int $id, array $snap, array $touched ): void {
		global $wpdb;
		if ( ! is_array( $snap['post'] ?? null ) ) {
			return;
		}
		$fields = array_intersect_key( $snap['post'], (array) ( $touched['post'] ?? [] ) );
		$fields = array_merge(
			$fields,
			[
				'post_modified'     => (string) $snap['post']['post_modified'],
				'post_modified_gmt' => (string) $snap['post']['post_modified_gmt'],
			]
		);
		$keys = array_map( 'strval', array_keys( (array) ( $touched['meta'] ?? [] ) ) );
		foreach ( $keys as $key ) {
			// 只刪這個鍵名本身（BINARY：資料庫比對不分大小寫與全形半形，變形鍵名的 meta 不是這一列寫的，不能跟著刪）。
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND BINARY meta_key = %s", $id, $key, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( (array) $snap['meta'] as $row ) {
				if ( (string) $row['meta_key'] !== $key ) {
					continue;
				}
				$data = [
					'post_id'    => $id,
					'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
					'meta_value' => (string) $row['meta_value'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value
				];
				$mid  = (int) ( $row['meta_id'] ?? 0 );
				// 用原本的 meta_id 寫回（別的資料用 meta_id 指到這一列，例：Rank Math 的 rank_math_shortcode_schema_*）；
				// 那個 id 已經被別列用掉才讓資料庫給新的。
				if ( $mid > 0 && null === $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_id = %d", $mid ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->insert( $wpdb->postmeta, [ 'meta_id' => $mid ] + $data, [ '%d', '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				} else {
					$wpdb->insert( $wpdb->postmeta, $data, [ '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
		}
		foreach ( array_keys( (array) ( $touched['tax'] ?? [] ) ) as $taxonomy ) {
			if ( taxonomy_exists( (string) $taxonomy ) ) {
				wp_set_object_terms( $id, array_map( 'intval', (array) ( $snap['terms'][ $taxonomy ] ?? [] ) ), (string) $taxonomy, false );
			}
		}
		$wpdb->update( $wpdb->posts, $fields, [ 'ID' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		YSImportImageJob::flush( $id );
		if ( class_exists( '\WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::invalidate_cache_group( 'object_' . $id ); // WooCommerce 物件的 meta 快取。
		}
		if ( [] !== array_intersect( $keys, self::LOOKUP_META ) ) {
			self::refresh_lookup( $id );
		}
	}

	/**
	 * 重算 WooCommerce 查詢表（wc_product_meta_lookup）的一列（WooCommerce 只在存檔時有改到這些欄位才重算，
	 * 直接寫回 meta 之後要自己叫；方法是 protected，用綁定的 closure 呼叫）。
	 *
	 * @param int $id 商品或變體。
	 */
	private static function refresh_lookup( int $id ): void {
		if ( ! class_exists( '\WC_Product_Data_Store_CPT' ) || ! method_exists( '\WC_Product_Data_Store_CPT', 'update_lookup_table' ) ) {
			return;
		}
		try {
			$store = new \WC_Product_Data_Store_CPT();
			$call  = \Closure::bind(
				function ( int $object_id ): void {
					wp_cache_delete( 'lookup_table', 'object_' . $object_id );
					$this->update_lookup_table( $object_id, 'wc_product_meta_lookup' );
				},
				$store,
				\WC_Product_Data_Store_CPT::class
			);
			if ( $call instanceof \Closure ) {
				$call( $id );
			}
		} catch ( \Throwable $e ) {
			self::message( $e );
		}
	}

	/**
	 * 例外訊息：原文只寫 PHP 錯誤紀錄，不回給 AI；回的是 WooCommerce 的錯誤碼或例外類別名。
	 *
	 * @param \Throwable $e 例外。
	 */
	public static function message( \Throwable $e ): string {
		error_log( 'YS MCP：商品匯入 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		if ( $e instanceof \WC_Data_Exception ) {
			return 'WooCommerce 錯誤碼 ' . sanitize_key( (string) $e->getErrorCode() ) . '（詳情在網站的 PHP 錯誤紀錄）';
		}
		return '例外 ' . get_class( $e ) . '（詳情在網站的 PHP 錯誤紀錄）';
	}
}
