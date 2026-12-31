<?php
/**
 * YS CART 檔案匯入：把網站上的商品、規格、分類整批讀出來給比對用（只讀）。
 *
 * 一次一批（CHUNK 件）讀，用完就放掉：5,000 件商品的描述全部留在記憶體會太大。
 * 停用的規格、垃圾桶裡的商品也讀：後台匯出的檔案裡有它們，比對後要說得出為什麼沒有寫。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Import\YSImportImageFetcher;

defined( 'ABSPATH' ) || exit;

final class YSCartImportSite {

	/** 一批幾件。 */
	public const CHUNK = 100;

	/** 商品的欄位跟資料表欄位不同名的。 */
	private const COLUMNS = [
		'image'   => 'image_url',
		'gallery' => 'gallery_urls',
	];

	/**
	 * 比對用的網站資料（YSCartImportValue 用）。
	 *
	 * @param string   $separator 清單分隔符號。
	 * @param string[] $images    檔案裡的圖片（網址或媒體庫 ID）。
	 * @return array{decimals: int, separator: string, categories: array<int, array{name: string, parent: int}>, images: array<string, array{id: int, url: string}>}
	 */
	public static function context( string $separator, array $images = [] ): array {
		return [
			'decimals'   => YSCartEnv::money_decimals(),
			'separator'  => $separator,
			'categories' => self::categories(),
			'images'     => self::images( $images ),
		];
	}

	/**
	 * 商品（含垃圾桶裡的）。
	 *
	 * @param int[] $ids 商品 ID。
	 * @return array<int, array{id: int, type: string, status: string, hash: string, now: array<string, string>, variants: array<int, array<string, string>>}>
	 *         now：欄位（YSCartImportColumns）=> 內容，沒有值是空字串；variants：規格 ID => 欄位（多 attributes＝屬性的 JSON）。
	 */
	public static function products( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( [] === $ids ) {
			return [];
		}
		$cats = [];
		foreach ( self::rows( 'SELECT product_id, category_id FROM %t WHERE product_id IN (%in) ORDER BY category_id', 'product_categories', $ids ) as $row ) {
			$cats[ (int) $row['product_id'] ][] = (int) $row['category_id'];
		}
		$variants = [];
		$fields   = array_flip( array_merge( array_keys( YSCartImportColumns::VARIANT ), [ 'attributes' ] ) );
		foreach ( self::rows( 'SELECT id, product_id, ' . implode( ', ', array_keys( $fields ) ) . ' FROM %t WHERE product_id IN (%in) ORDER BY sort_order, id', 'product_variants', $ids ) as $row ) {
			$variants[ (int) $row['product_id'] ][ (int) $row['id'] ] = array_map( 'strval', array_intersect_key( $row, $fields ) );
		}
		$out = [];
		foreach ( self::rows( 'SELECT * FROM %t WHERE id IN (%in)', 'products', $ids ) as $row ) {
			$id  = (int) $row['id'];
			$now = [];
			foreach ( array_keys( YSCartImportColumns::PRODUCT ) as $field ) {
				$now[ $field ] = (string) ( $row[ self::COLUMNS[ $field ] ?? $field ] ?? '' );
			}
			$now['category_ids'] = implode( ',', $cats[ $id ] ?? [] );
			$gallery             = json_decode( '' === $now['gallery'] ? '[]' : $now['gallery'], true );
			$now['gallery']      = implode( "\n", array_map( 'strval', array_filter( is_array( $gallery ) ? $gallery : [], 'is_scalar' ) ) );
			$out[ $id ]          = [
				'id'       => $id,
				'type'     => (string) $row['type'],
				'status'   => (string) $row['status'],
				'hash'     => YSCartEnv::product_hash( (object) $row ),
				'now'      => $now,
				'variants' => $variants[ $id ] ?? [],
			];
		}
		return $out;
	}

	/**
	 * 貨號對到的商品（不含垃圾桶；跟 YSCartImportPlanner::ids_by_sku 同樣的規則，一次查很多個）。
	 *
	 * @param string[] $skus 貨號。
	 * @return array<string, int[]> 小寫的貨號 => 商品 ID。
	 */
	public static function ids_by_sku( array $skus ): array {
		$out = [];
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $skus ) ) ), 500 ) as $part ) {
			foreach ( self::rows( "SELECT id, sku FROM %t WHERE sku IN (%in) AND status <> 'trash' ORDER BY id", 'products', $part ) as $row ) {
				$out[ mb_strtolower( (string) $row['sku'] ) ][] = (int) $row['id'];
			}
		}
		return $out;
	}

	/**
	 * 這些貨號在網站上是誰的：商品（不含垃圾桶），跟它們的規格（停用的也算）。
	 *
	 * @param string[] $skus 貨號。
	 * @return array<int, array{sku: string, product: int, variant: int, name: string}> variant 0＝商品自己的貨號；name＝說明用的稱呼。
	 */
	public static function sku_owners( array $skus ): array {
		$out = [];
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $skus ) ) ), 500 ) as $part ) {
			foreach ( self::rows( "SELECT id, sku, title FROM %t WHERE sku IN (%in) AND status <> 'trash' ORDER BY id", 'products', $part ) as $row ) {
				$out[] = [
					'sku'     => (string) $row['sku'],
					'product' => (int) $row['id'],
					'variant' => 0,
					'name'    => sprintf( /* translators: 1: 商品 ID 2: 商品名稱 */ __( '商品 #%1$s「%2$s」', 'ys-mcp' ), $row['id'], $row['title'] ),
				];
			}
			$variants = self::rows( 'SELECT id, product_id, sku, label, is_active FROM %t WHERE sku IN (%in) ORDER BY id', 'product_variants', $part );
			$titles   = [] === $variants ? [] : array_column( self::rows( "SELECT id, title FROM %t WHERE id IN (%in) AND status <> 'trash'", 'products', array_values( array_unique( array_map( 'intval', array_column( $variants, 'product_id' ) ) ) ) ), 'title', 'id' );
			foreach ( $variants as $row ) {
				if ( isset( $titles[ $row['product_id'] ] ) ) {
					$out[] = [
						'sku'     => (string) $row['sku'],
						'product' => (int) $row['product_id'],
						'variant' => (int) $row['id'],
						'name'    => sprintf(
							1 === (int) $row['is_active']
								/* translators: 1: 商品 ID 2: 商品名稱 3: 規格名稱 */
								? __( '商品 #%1$s「%2$s」的規格「%3$s」', 'ys-mcp' )
								/* translators: 1: 商品 ID 2: 商品名稱 3: 規格名稱 */
								: __( '商品 #%1$s「%2$s」的規格「%3$s」（已停用）', 'ys-mcp' ),
							$row['product_id'],
							$titles[ $row['product_id'] ],
							$row['label']
						),
					];
				}
			}
		}
		return $out;
	}

	/** 網站有沒有開成本功能：沒開的話後台商品頁沒有成本欄，寫不進去。 */
	public static function costs(): bool {
		$class = '\YangSheep\Ecommerce\Services\Cost\YSCostService';
		return is_callable( [ $class, 'is_enabled' ] ) && true === $class::is_enabled();
	}

	/**
	 * 0 開頭的貨號（試算表會把 00123 存成 123，新增之前要先看有沒有這種）。
	 *
	 * @return array<string, string> 去掉前面 0 的貨號 => 網站上的貨號。
	 */
	public static function zero_skus(): array {
		$out = [];
		foreach ( self::rows( "SELECT sku FROM %t WHERE sku LIKE '0%' AND status <> 'trash'", 'products', [] ) as $row ) {
			if ( ctype_digit( (string) $row['sku'] ) ) {
				$out[ ltrim( (string) $row['sku'], '0' ) ] = (string) $row['sku'];
			}
		}
		return $out;
	}

	/**
	 * 全部的分類。
	 *
	 * @return array<int, array{name: string, parent: int}>
	 */
	private static function categories(): array {
		$out = [];
		foreach ( self::rows( 'SELECT id, name, parent_id FROM %t', 'categories', [] ) as $row ) {
			$out[ (int) $row['id'] ] = [
				'name'   => (string) $row['name'],
				'parent' => (int) $row['parent_id'],
			];
		}
		return $out;
	}

	/**
	 * 已經在媒體庫的圖片：媒體庫 ID，或以前從同一個網址下載過的（同一個檔案再匯入一次不會重新下載）。
	 *
	 * @param string[] $refs 網址或媒體庫 ID。
	 * @return array<string, array{id: int, url: string}> 檔案裡的內容 => 圖片。
	 */
	private static function images( array $refs ): array {
		global $wpdb;
		$found = [];
		$hash  = [];
		foreach ( array_unique( array_map( 'strval', $refs ) ) as $ref ) {
			if ( ctype_digit( $ref ) ) {
				$found[ $ref ] = (int) $ref;
			} elseif ( 1 === preg_match( '#^https?://#i', $ref ) ) {
				$hash[ YSImportImageFetcher::hash( $ref ) ][] = $ref;
			}
		}
		foreach ( array_chunk( array_map( 'strval', array_keys( $hash ) ), 500 ) as $part ) {
			$in   = implode( ',', array_fill( 0, count( $part ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value, post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value IN ({$in}) ORDER BY post_id DESC", array_merge( [ YSImportImageFetcher::META_HASH ], $part ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $row ) {
				foreach ( $hash[ (string) $row['meta_value'] ] ?? [] as $ref ) {
					$found[ $ref ] = (int) $row['post_id']; // 照 ID 由大到小：有好幾張時留最早的那一張。
				}
			}
		}
		if ( [] !== $found && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_values( array_unique( $found ) ), false, true ); // 一次讀好，不然每張圖各查兩次。
		}
		$out = [];
		foreach ( $found as $ref => $id ) {
			$url = 'attachment' === get_post_type( $id ) && wp_attachment_is_image( $id ) ? (string) wp_get_attachment_url( $id ) : '';
			if ( '' !== $url ) {
				$out[ (string) $ref ] = [
					'id'  => $id,
					'url' => $url,
				];
			}
		}
		return $out;
	}

	/**
	 * 查 YS CART 的一張表。
	 *
	 * @param string                 $sql   %t＝表名、%in＝$in 的值。
	 * @param string                 $table 表（不含前綴）。
	 * @param array<int, int|string> $in    IN 的值；空陣列＝不用。
	 * @return array<int, array<string, mixed>>
	 * @throws YSCartImportProblem 資料庫錯誤。
	 */
	private static function rows( string $sql, string $table, array $in ): array {
		global $wpdb;
		$sql = str_replace( '%t', $wpdb->prefix . 'ys_ec_' . $table, $sql );
		if ( [] !== $in ) {
			$sql = $wpdb->prepare( str_replace( '%in', implode( ',', array_fill( 0, count( $in ), is_int( $in[0] ) ? '%d' : '%s' ) ), $sql ), $in ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- 表名固定，值都經過 prepare。
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			throw new YSCartImportProblem( __( '讀不到 YS CART 的資料（資料庫錯誤），這次沒有比對、沒有寫入。請再試一次。', 'ys-mcp' ) );
		}
		return $rows;
	}
}
