<?php
/**
 * YS CART 檔案匯入測試用的替身（selftest-160-yscart-file.php；不載入 WordPress、不載入 YS CART）。
 *
 * - 商品、規格、分類放在 SQLite（記憶體裡），查詢真的跑：欄位名稱跟 YS CART 3.0.5.1／3.0.6 的資料表相同。
 * - 檢查用真的 YSCartImportPlanner（跟 yscart-products-import 同一套）。
 * - 寫入：預設用替身 YSCartImportRunner（照計畫改 SQLite 裡的資料），可以指定途中發生什麼事；
 *   YS_YSCART_REAL_RUNNER 有定義時不用替身，測真的 run_row() 跟下載圖片、時間預算有關的部分。
 * 背景工作表、具名鎖、排程用 import-loop-fakes.php 的。
 *
 * @package YangSheep\MCP
 */

namespace {

	defined( 'ABSPATH' ) || exit;

	require_once __DIR__ . '/import-loop-fakes.php';
	define( 'YS_ECOMMERCE_VERSION', '3.0.6' );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'MINUTE_IN_SECONDS', 60 );

	/** 商品資料在 SQLite、工作與鎖在記憶體裡的 $wpdb。 */
	final class YSCartFileWpdb extends YSLoopWpdb {

		public \PDO $db;

		/** @var string[] 查過的 SQL（測有沒有一件一件查）。 */
		public array $seen = [];

		/** 查商品資料時壞掉。 */
		public bool $broken = false;

		public function __construct() {
			$this->db = new \PDO( 'sqlite::memory:', null, null, [ \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_STRINGIFY_FETCHES => true ] );
			$this->db->exec( "CREATE TABLE wp_ys_ec_products ( id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT COLLATE NOCASE NOT NULL DEFAULT '', slug TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'simple', status TEXT NOT NULL DEFAULT 'draft',
				short_description TEXT, description TEXT, sku TEXT COLLATE NOCASE, price TEXT, sale_price TEXT, cost_price TEXT, sale_price_from TEXT, sale_price_to TEXT, stock_qty INTEGER NOT NULL DEFAULT -1,
				low_stock_threshold INTEGER DEFAULT 5, image_url TEXT, gallery_urls TEXT, category_ids TEXT, sort_order INTEGER NOT NULL DEFAULT 0, is_featured INTEGER NOT NULL DEFAULT 0, no_credit INTEGER NOT NULL DEFAULT 0,
				no_coupon INTEGER NOT NULL DEFAULT 0, no_discount INTEGER NOT NULL DEFAULT 0, is_virtual INTEGER NOT NULL DEFAULT 0, weight TEXT, length TEXT, width TEXT, height TEXT, seo_title TEXT, seo_description TEXT,
				og_title TEXT, og_description TEXT, og_image_url TEXT, robots_directives TEXT, created_at TEXT NOT NULL DEFAULT '2026-10-01 10:00:00', updated_at TEXT NOT NULL DEFAULT '2026-10-02 10:00:00' )" );
			$this->db->exec( "CREATE TABLE wp_ys_ec_product_variants ( id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL, attributes TEXT NOT NULL DEFAULT '{}', label TEXT, sku TEXT COLLATE NOCASE, price TEXT NOT NULL DEFAULT '0.00',
				sale_price TEXT, cost_price TEXT, sale_price_from TEXT, sale_price_to TEXT, stock_qty INTEGER NOT NULL DEFAULT -1, weight TEXT, sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1 )" );
			$this->db->exec( 'CREATE TABLE wp_ys_ec_product_attributes ( id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL, attribute_name TEXT NOT NULL, attribute_values TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0 )' );
			$this->db->exec( 'CREATE TABLE wp_ys_ec_categories ( id INTEGER PRIMARY KEY, parent_id INTEGER, name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1 )' );
			$this->db->exec( 'CREATE TABLE wp_ys_ec_product_categories ( product_id INTEGER NOT NULL, category_id INTEGER NOT NULL, PRIMARY KEY ( product_id, category_id ) )' );
			// 跟 YS CART 一樣有索引（5,000 件的時間才有意義）。
			$this->db->exec( 'CREATE INDEX p_sku ON wp_ys_ec_products ( sku ); CREATE INDEX p_slug ON wp_ys_ec_products ( slug ); CREATE INDEX v_product ON wp_ys_ec_product_variants ( product_id ); CREATE INDEX v_sku ON wp_ys_ec_product_variants ( sku )' );
			$this->db->exec( 'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT )' );
		}

		/** @param string $sql SQL（可能帶 prepare() 的參數）。 */
		private function run( string $sql ): \PDOStatement {
			[ $q, $a ]    = $this->split( $sql );
			$this->seen[] = $q;
			if ( $this->broken ) {
				throw new \PDOException( 'server has gone away' );
			}
			$st = $this->db->prepare( str_replace( [ "'%d'", "'%s'", '%d', '%s' ], '?', $q ) );
			$st->execute( array_values( $a ) );
			return $st;
		}
		private static function ours( string $sql ): bool {
			return false !== strpos( $sql, 'wp_ys_ec_' ) || false !== strpos( $sql, 'wp_postmeta' );
		}
		public function get_results( $sql, $out = 'OBJECT' ) {
			$this->last_error = '';
			try {
				return $this->run( (string) $sql )->fetchAll( 'ARRAY_A' === $out ? \PDO::FETCH_ASSOC : \PDO::FETCH_OBJ );
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage();
				return $this->broken ? null : throw $e;
			}
		}
		public function get_row( $sql, $out = 'OBJECT' ) {
			if ( ! self::ours( (string) $sql ) ) {
				return parent::get_row( $sql, $out );
			}
			return $this->get_results( $sql, $out )[0] ?? null;
		}
		public function get_col( $sql ) {
			return self::ours( (string) $sql ) ? $this->run( (string) $sql )->fetchAll( \PDO::FETCH_COLUMN ) : parent::get_col( $sql );
		}
		public function get_var( $sql ) {
			return self::ours( (string) $sql ) ? ( $this->get_col( $sql )[0] ?? null ) : parent::get_var( $sql );
		}

		/**
		 * 寫一列（測試準備資料、替身寫入用）。
		 *
		 * @param string               $table 表（不含前綴）。
		 * @param array<string, mixed> $row   內容；有 id 而且已經存在＝更新。
		 */
		public function put( string $table, array $row ): int {
			$id  = (int) ( $row['id'] ?? 0 );
			$old = $id > 0 && $this->db->query( "SELECT 1 FROM wp_ys_ec_{$table} WHERE id = {$id}" )->fetchColumn();
			if ( $old ) {
				unset( $row['id'] );
				$this->db->prepare( "UPDATE wp_ys_ec_{$table} SET " . implode( ', ', array_map( static fn( $k ) => "{$k} = ?", array_keys( $row ) ) ) . " WHERE id = {$id}" )->execute( array_values( $row ) );
				return $id;
			}
			$this->db->prepare( "INSERT INTO wp_ys_ec_{$table} (" . implode( ', ', array_keys( $row ) ) . ') VALUES (' . implode( ', ', array_fill( 0, count( $row ), '?' ) ) . ')' )->execute( array_values( $row ) );
			return (int) $this->db->lastInsertId();
		}

		/** @param int $id 商品。 */
		public function product( int $id ): array {
			return (array) $this->db->query( "SELECT * FROM wp_ys_ec_products WHERE id = {$id}" )->fetch( \PDO::FETCH_ASSOC );
		}

		/** @param int $id 規格。 */
		public function variant( int $id ): array {
			return (array) $this->db->query( "SELECT * FROM wp_ys_ec_product_variants WHERE id = {$id}" )->fetch( \PDO::FETCH_ASSOC );
		}
	}

	/** 媒體庫：附件 ID => 網址。 */
	final class YSCartFileMedia {
		/** @var array<int, string> */
		public static array $images = [];

		/** 花時間到某個時間點。用忙等：Windows 的 usleep() 一次最少十幾毫秒，量不準。 */
		public static function spend( float $until ): void {
			while ( microtime( true ) < $until ) {
				continue;
			}
		}
	}

	function wp_attachment_is_image( $id ): bool {
		return isset( YSCartFileMedia::$images[ (int) $id ] );
	}
	function wp_get_attachment_url( $id ) {
		return YSCartFileMedia::$images[ (int) $id ] ?? false;
	}
	function update_post_meta( $id, $key, $value ) {
		$GLOBALS['wpdb']->db->prepare( 'INSERT INTO wp_postmeta ( post_id, meta_key, meta_value ) VALUES ( ?, ?, ? )' )->execute( [ (int) $id, $key, $value ] );
		return true;
	}
	function esc_url_raw( $u ) {
		return (string) $u;
	}
	function wp_unslash( $v ) {
		return $v;
	}
	function wp_parse_url( $u, $c = -1 ) {
		return parse_url( (string) $u, $c );
	}
	function wp_cache_delete( ...$a ): bool {
		unset( $a );
		return true;
	}
	function sanitize_text_field( $s ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', strip_tags( (string) $s ) ) );
	}
	/** 跟 WordPress 一樣：拿掉標籤，也拿掉 %xx（網址裡的中文、空白會不見）。 */
	function sanitize_textarea_field( $s ): string {
		$s = trim( strip_tags( (string) $s ) );
		if ( 1 !== preg_match( '/%[a-f0-9]{2}/i', $s ) ) {
			return $s;
		}
		while ( 1 === preg_match( '/%[a-f0-9]{2}/i', $s, $m ) ) {
			$s = str_replace( $m[0], '', $s );
		}
		return trim( (string) preg_replace( '/ +/', ' ', $s ) );
	}
	function sanitize_title( $s ): string {
		return strtolower( (string) $s );
	}
	function sanitize_key( $k ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) );
	}
	/** 只留常用的標籤（表格也留；input、script 這些拿掉）。 */
	function wp_kses_post( $s ): string {
		return strip_tags( (string) $s, '<p><br><ul><ol><li><a><b><strong><em><i><h2><h3><table><tbody><tr><td><th><img><span><div>' );
	}
	function wp_strip_all_tags( $s ): string {
		return strip_tags( (string) $s );
	}
	function home_url( $p = '' ): string {
		return 'https://shop.test/' . ltrim( (string) $p, '/' );
	}
	function site_url( $p = '' ): string {
		return home_url( $p );
	}
	function admin_url( $p = '' ): string {
		return home_url( 'wp-admin/' . $p );
	}
	function current_time( $f ) {
		unset( $f );
		return '2026-12-24 20:00:00';
	}
	function do_action( ...$a ) {
		unset( $a );
	}
}

namespace YangSheep\Ecommerce\Models {

	/** 商品模型：只有工具會用到的讀取。 */
	final class YSProduct {
		public static function find( int $id ): ?object {
			$row = $GLOBALS['wpdb']->product( $id );
			return isset( $row['id'] ) ? (object) $row : null;
		}
		/** @return array<string, string> 商品表單的狀態下拉（去掉 trash）；3.0.5.1 與 3.0.6 一樣。 */
		public static function get_status_labels(): array {
			return [ 'publish' => '已發佈', 'hidden' => '隱藏', 'draft' => '草稿', 'pending' => '待審核', 'private' => '私人', 'trash' => '已刪除' ];
		}
		public static function is_variant_managed_type( string $type ): bool {
			return in_array( $type, [ 'variable', 'subscription' ], true );
		}
		public static function get_category_ids( int $id ): array {
			return array_map( 'intval', $GLOBALS['wpdb']->db->query( "SELECT category_id FROM wp_ys_ec_product_categories WHERE product_id = {$id} ORDER BY category_id" )->fetchAll( \PDO::FETCH_COLUMN ) );
		}
		/** 直接寫資料庫（簡短描述寫回用）；$update 可以換成失敗、沒有真的寫。 */
		public static function update( int $id, array $data ): bool {
			if ( is_callable( self::$update ) ) {
				return (bool) call_user_func( self::$update, $id, $data );
			}
			$GLOBALS['wpdb']->put( 'products', [ 'id' => $id ] + $data );
			return true;
		}
		/** @var callable|null */
		public static $update = null;
		public static function take_catalog_failure(): ?string {
			return null;
		}
	}
	final class YSOrder {}
}

namespace YangSheep\Ecommerce\Services\Cost {
	final class YSCostService {
		public static bool $on = true;
		public static function is_enabled(): bool {
			return self::$on;
		}
	}
}

namespace YangSheep\Ecommerce\Services\Projection {
	final class YSCatalogMutationUncertain extends \RuntimeException {}
}

namespace YangSheep\Ecommerce\Permission {
	final class YSMenuRouter {
		public static bool $ok = true;
		public static function current_user_can_access_admin_slug( string $slug ): bool {
			unset( $slug );
			return self::$ok;
		}
	}
}

namespace YangSheep\Ecommerce\Api\Admin {
	final class YSAdminRestAuth {
		/** @var int[] 不能改的商品。 */
		public static array $locked = [];
		public static function can_edit_product( int $id ): bool {
			return ! in_array( $id, self::$locked, true );
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSPriceHelper {
		public static int $decimals = 0;
		public static function input_decimals(): int {
			return self::$decimals;
		}
	}
}

namespace YangSheep\MCP\Tools\Core {

	/** 下載圖片：照網址回附件，可以指定花多久、會不會失敗。 */
	final class YSMediaUploader {
		/** @var string[] 下載過的網址。 */
		public static array $log = [];
		/** 每張花幾毫秒。 */
		public static int $ms = 0;
		/** @var array<int, float> 第幾張 => 這一張下載到什麼時間點（microtime）；不受機器快慢影響。 */
		public static array $until = [];
		public static function from_url( string $url, string $title = '', array $opts = [] ) {
			unset( $title, $opts );
			self::$log[] = $url;
			\YSCartFileMedia::spend( max( microtime( true ) + self::$ms / 1000, self::$until[ count( self::$log ) ] ?? 0 ) );
			if ( false !== strpos( $url, 'missing' ) ) {
				return new \WP_Error( 'ys_mcp_download_failed', '下載失敗：HTTP 404' );
			}
			$id = 900 + count( self::$log );
			\YSCartFileMedia::$images[ $id ] = 'https://shop.test/wp-content/uploads/' . $id . '.jpg';
			\YSLoopWorld::$files[ $id ]      = $id . '.jpg';
			return [ 'id' => $id, 'url' => \YSCartFileMedia::$images[ $id ] ];
		}
	}
}

namespace YangSheep\MCP\Tools\YSCart {

	if ( defined( 'YS_YSCART_REAL_RUNNER' ) ) {

		/** 後台連線：記下有沒有走到送出商品這一步，一律回錯誤（真的表單在測試站測）。 */
		final class YSCartAdminSession {
			public static int $opened = 0;
			/** 後台商品頁的 HTML；空的＝一律回錯誤。 */
			public static string $form = '';
			/** @var array<int, array<int, array{0:string,1:string}>> 送出的欄位。 */
			public static array $got = [];
			public static function with( callable $do ) {
				++self::$opened;
				return '' === self::$form ? new \WP_Error( 'ys_mcp_test_session', '走到送出表單' ) : $do( new self() );
			}
			public static function admin_url( string $path ): string {
				return admin_url( $path );
			}
			public static function to_login( array $res ): bool {
				return false === $res;
			}
			public function get_follow( string $url ) {
				return [ 'code' => 200, 'body' => '<html><body>' . self::$form . '</body></html>', 'location' => '', 'final_url' => $url ];
			}
			public function post( string $url, array $pairs, string $referer ) {
				unset( $url, $referer );
				self::$got[] = $pairs;
				return new \WP_Error( 'ys_mcp_test_session', '送出了' );
			}
		}
	} else {

		/** 寫入：照計畫改 SQLite 裡的資料；圖片與時間預算的規則跟真的 run_row() 一樣。 */
		final class YSCartImportRunner {
			/** @var array<int, array<string, mixed>> 收到的計畫。 */
			public static array $plans = [];
			/** @var callable|null 寫入前後：( 'before'|'after', 計畫 )；回陣列＝直接當結果。 */
			public static $during = null;
			/** 每件花幾毫秒。 */
			public static int $ms = 0;

			public static function run_row( array $plan, float $deadline, bool $hold = false ): array {
				self::$plans[] = $plan;
				$out = [
					'index' => $plan['index'], 'action' => $plan['action'], 'product_id' => $plan['product_id'] > 0 ? $plan['product_id'] : null, 'sku' => $plan['sku'], 'title' => $plan['title'],
					'result' => 'failed', 'written' => [], 'partially_written' => null, 'failed_step' => null, 'error' => null, 'warnings' => [], 'hash' => null, 'status' => null,
				];
				if ( [] !== $plan['errors'] ) {
					return [ 'error' => implode( '；', $plan['errors'] ) ] + $out;
				}
				$media = [];
				$new   = false;
				foreach ( [ 'image' => [ $plan['media']['image'] ?? null ], 'gallery' => $plan['media']['gallery'] ?? [] ] as $where => $list ) {
					foreach ( $list as $ref ) {
						if ( is_string( $ref ) && microtime( true ) >= $deadline ) {
							return [ 'result' => 'not_run', 'media' => $media ] + $out;
						}
						$got = is_string( $ref ) ? \YangSheep\MCP\Tools\Core\YSMediaUploader::from_url( $ref ) : [ 'id' => $ref ];
						if ( is_wp_error( $got ) ) {
							return [ 'error' => $got->get_error_message(), 'failed_step' => 'update', 'media' => $media ] + $out;
						}
						if ( null !== $ref ) {
							$img = [ 'url' => \YSCartFileMedia::$images[ (int) $got['id'] ] ?? '', 'attachment_id' => (int) $got['id'], 'sideloaded' => is_string( $ref ) ];
							$new = $new || is_string( $ref );
							'image' === $where ? $media['image'] = $img : $media['gallery'][] = $img;
						}
					}
				}
				if ( [] !== $media ) {
					$out['media'] = $media;
				}
				if ( $hold && $new && microtime( true ) >= $deadline ) {
					return [ 'result' => 'not_run' ] + $out;
				}
				$x = is_callable( self::$during ) ? call_user_func( self::$during, 'before', $plan ) : null;
				if ( is_array( $x ) ) {
					return $x + $out;
				}
				\YSCartFileMedia::spend( microtime( true ) + self::$ms / 1000 );
				$id                = self::store( $plan, $media );
				$out['product_id'] = $id;
				$out['result']     = 'create' === $plan['action'] ? 'created' : 'updated';
				$out['written']    = $plan['steps'];
				$x = is_callable( self::$during ) ? call_user_func( self::$during, 'after', $plan ) : null;
				return is_array( $x ) ? $x + $out : $out;
			}

			/** 照計畫寫。 */
			private static function store( array $plan, array $media ): int {
				$db  = $GLOBALS['wpdb'];
				$row = [];
				foreach ( $plan['form'] as $field => $v ) {
					if ( false === strpos( $field, '[' ) ) {
						$row[ $field ] = is_bool( $v ) ? (int) $v : ( '' === $v ? null : $v );
					} elseif ( 'robots_directives[]' === $field ) {
						$row['robots_directives'] = implode( ',', $v );
					}
				}
				foreach ( (array) $plan['price'] as $k => $v ) {
					$row[ $k ] = $v;
				}
				foreach ( [ 'price', 'sale_price' ] as $k ) {
					$row[ $k ] = isset( $row[ $k ] ) ? number_format( (float) $row[ $k ], 2, '.', '' ) : ( $row[ $k ] ?? null );
				}
				foreach ( [ 'sale_price_from' => ' 00:00:00', 'sale_price_to' => ' 23:59:59' ] as $k => $time ) {
					if ( isset( $row[ $k ] ) ) {
						$row[ $k ] .= $time;
					}
				}
				if ( array_key_exists( 'image', $plan['media'] ) ) {
					$row['image_url'] = $media['image']['url'] ?? null;
				}
				if ( array_key_exists( 'gallery', $plan['media'] ) ) {
					$row['gallery_urls'] = json_encode( array_column( $media['gallery'] ?? [], 'url' ) );
				}
				foreach ( $plan['stock'] as $s ) {
					if ( ! isset( $s['variant_id'] ) ) {
						$row['stock_qty'] = $s['quantity'];
					} else {
						$db->put( 'product_variants', [ 'id' => $s['variant_id'], 'stock_qty' => $s['quantity'] ] );
					}
				}
				if ( null !== $plan['target_status'] ) {
					$row['status'] = $plan['target_status'];
				}
				if ( 'create' !== $plan['action'] ) {
					foreach ( [ 'price', 'sale_price' ] as $k ) {
						if ( ! array_key_exists( $k, (array) $plan['price'] ) ) {
							unset( $row[ $k ] );
						}
					}
					$row['id'] = $plan['product_id'];
				} else {
					$row['slug'] = $row['slug'] ?? 'p-' . md5( (string) $row['title'] );
				}
				$id = 'create' !== $plan['action'] && [ 'id' ] === array_keys( $row ) ? (int) $plan['product_id'] : $db->put( 'products', $row );
				if ( isset( $plan['form']['category_ids[]'] ) ) {
					$db->db->exec( "DELETE FROM wp_ys_ec_product_categories WHERE product_id = {$id}" );
					foreach ( $plan['form']['category_ids[]'] as $c ) {
						$db->put( 'product_categories', [ 'product_id' => $id, 'category_id' => (int) $c ] );
					}
				}
				foreach ( $plan['variants']['update'] ?? [] as $vid => $v ) {
					$v = array_map( static fn( $x ) => '' === $x ? null : $x, $v );
					foreach ( [ 'price', 'sale_price', 'cost_price' ] as $k ) {
						if ( isset( $v[ $k ] ) ) {
							$v[ $k ] = number_format( (float) $v[ $k ], 2, '.', '' );
						}
					}
					$db->put( 'product_variants', [ 'id' => $vid ] + $v );
				}
				foreach ( $plan['variants']['add'] ?? [] as $v ) {
					self::add( $id, $v );
				}
				if ( 'create' === $plan['action'] ) {
					foreach ( (array) ( $plan['row']['attributes'] ?? [] ) as $a ) {
						$db->put( 'product_attributes', [ 'product_id' => $id, 'attribute_name' => $a['name'], 'attribute_values' => json_encode( $a['values'], JSON_UNESCAPED_UNICODE ) ] );
					}
					foreach ( (array) ( $plan['row']['variants'] ?? [] ) as $v ) {
						self::add( $id, $v + [ 'price' => $plan['row']['price'] ?? 0 ] );
					}
				}
				return $id;
			}
			private static function add( int $id, array $v ): void {
				$money = static fn( $x ) => null === $x || '' === $x ? null : number_format( (float) $x, 2, '.', '' );
				$GLOBALS['wpdb']->put(
					'product_variants',
					[
						'product_id'      => $id,
						'attributes'      => json_encode( $v['attributes'], JSON_UNESCAPED_UNICODE ),
						'label'           => implode( ' / ', $v['attributes'] ),
						'sku'             => $v['sku'] ?? '',
						'price'           => $money( $v['price'] ),
						'sale_price'      => $money( $v['sale_price'] ?? null ),
						'sale_price_from' => isset( $v['sale_price_from'] ) ? $v['sale_price_from'] . ' 00:00:00' : null,
						'sale_price_to'   => isset( $v['sale_price_to'] ) ? $v['sale_price_to'] . ' 23:59:59' : null,
						'cost_price'      => $money( $v['cost_price'] ?? null ),
						'weight'          => $v['weight'] ?? null,
						'stock_qty'       => $v['stock_qty'] ?? -1,
					]
				);
			}
		}
	}
}
