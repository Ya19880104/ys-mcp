<?php
/**
 * 商品匯入：照規劃寫一列（WooCommerce CRUD），失敗整列退回。
 *
 * 順序：（更新）拿圖片鎖、拍快照 → 分類與屬性選項（需要時新增）→ 屬性、預設屬性、一般欄位、關聯、現有圖片 → 存檔 →
 * 品牌、圖片計畫 → 變體（逐個存、圖片、欄位層）→ 同步可變商品價格 → Rank Math → 欄位層 commit → 讀回核對。
 * 任何一步失敗：欄位層用快照還原；新增的商品與變體刪掉；既有的商品與變體用快照（文章列、全部 meta、分類）原樣寫回再存一次
 *（WooCommerce 的查詢表跟著更新）；這一列新增、沒有被用到的分類與屬性選項刪掉。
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

	/**
	 * 寫一列。
	 *
	 * @param array<string, mixed> $p         YSWooImportPlanner 的一列。
	 * @param callable             $image_job 回傳圖片工作 id（第一次需要時才建立）：fn(): string。
	 * @return array<string, mixed> 結果：row、index、action（created／updated／skipped／failed）、product_id、sku、name、errors、warnings、
	 *                              image_objects（要背景下載圖片的物件）、deferred（延後的關聯）。
	 */
	public static function write( array $p, callable $image_job ): array {
		$out = [
			'row'           => (int) $p['line'],
			'index'         => (int) $p['index'],
			'action'        => 'failed',
			'product_id'    => (int) $p['product_id'],
			'sku'           => (string) $p['sku'],
			'name'          => (string) $p['name'],
			'errors'        => (array) $p['errors'],
			'warnings'      => (array) $p['warnings'],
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
		$lock   = '';
		if ( $update ) {
			$lock = YSImportLock::wait( YSImportImageJob::lock_name( $id ), YSImportImageJob::LOCK_TTL, YSImportImageJob::LOCK_WAIT );
			if ( '' === $lock ) {
				$out['errors'][] = "商品 #{$id} 正在掛背景下載的圖片，請稍後再匯入這一列。";
				return $out;
			}
			YSImportImageJob::flush( $id );
		}
		$state = [
			'created_product'    => 0,
			'created_variations' => [],
			'snapshots'          => [],
			'field_snaps'        => [],
			'created_terms'      => [],
		];
		try {
			$done = self::write_row( $p, $image_job, $state, $out );
		} catch ( \Throwable $e ) {
			$done            = false;
			$out['errors'][] = '寫入時出錯：' . self::message( $e );
		}
		if ( ! $done ) {
			self::rollback( $state, $out );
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
		return $out;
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
		} else {
			$class   = \WC_Product_Factory::get_product_classname( 0, (string) $p['type'] );
			$product = new $class();
			if ( ! $product instanceof \WC_Product ) {
				$out['errors'][] = '不能建立 ' . $p['type'] . ' 類型的商品。';
				return false;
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
			YSWooImportImages::set_now( $product, $p['images'], $keep_old );
		}

		// 存檔。
		$id = (int) $product->save();
		if ( $id <= 0 ) {
			$out['errors'][] = '商品存不進去。';
			return false;
		}
		if ( ! $update ) {
			$state['created_product'] = $id;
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
			YSWooImportImages::set_now( $variation, $v['image'], $live );
			if ( (int) $v['id'] > 0 ) {
				$lock = YSImportLock::wait( YSImportImageJob::lock_name( (int) $v['id'] ), YSImportImageJob::LOCK_TTL, YSImportImageJob::LOCK_WAIT );
				if ( '' === $lock ) {
					$out['errors'][] = "{$label}：變體 #{$v['id']} 正在掛背景下載的圖片，請稍後再匯入。";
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
				self::restore( (int) $oid, (array) $snap );
			} catch ( \Throwable $e ) {
				$out['errors'][] = '#' . (int) $oid . ' 還原時出錯：' . self::message( $e ) . '（請到後台確認這個商品）';
			}
		}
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
		$meta  = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
	 * 用快照寫回，再讓 WooCommerce 存一次（更新查詢表與快取）。
	 *
	 * @param int                  $id   商品或變體。
	 * @param array<string, mixed> $snap snapshot()。
	 */
	public static function restore( int $id, array $snap ): void {
		global $wpdb;
		if ( ! is_array( $snap['post'] ?? null ) ) {
			return;
		}
		$wpdb->update( $wpdb->posts, $snap['post'], [ 'ID' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->postmeta, [ 'post_id' => $id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $snap['meta'] as $row ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->postmeta,
				[
					'post_id'    => $id,
					'meta_key'   => (string) $row['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
					'meta_value' => (string) $row['meta_value'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value
				],
				[ '%d', '%s', '%s' ]
			);
		}
		foreach ( (array) $snap['terms'] as $taxonomy => $ids ) {
			if ( taxonomy_exists( (string) $taxonomy ) ) {
				wp_set_object_terms( $id, array_map( 'intval', (array) $ids ), (string) $taxonomy, false );
			}
		}
		YSImportImageJob::flush( $id );
		$product = wc_get_product( $id );
		if ( $product instanceof \WC_Product ) {
			$product->save();
			// 存檔會改修改時間：改回快照的時間（樂觀鎖用的 date_modified 不變）。
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->posts,
				[
					'post_modified'     => (string) $snap['post']['post_modified'],
					'post_modified_gmt' => (string) $snap['post']['post_modified_gmt'],
				],
				[ 'ID' => $id ]
			);
			YSImportImageJob::flush( $id );
		}
	}

	/**
	 * 例外訊息（WC_Data_Exception 的訊息給人看；其他只給類別名，不洩漏路徑）。
	 *
	 * @param \Throwable $e 例外。
	 */
	private static function message( \Throwable $e ): string {
		if ( $e instanceof \WC_Data_Exception ) {
			return wp_strip_all_tags( $e->getMessage() );
		}
		return get_class( $e );
	}
}
