<?php
/**
 * selftest-stock-conflict.php 用的替身（不載入 WordPress）：最少的 WordPress 函式、YS CART 商品模型、模擬的 YS CART 後台
 *
 * 替身後台（YSCartAdminSession）：GET 商品編輯頁照「資料庫」那一列畫表單；POST 照 $mode 存檔，再轉址回編輯頁。
 * - v305：YS CART 3.0.5 起的條件式寫入。表單多一個隱藏欄 stock_qty_original（開表單時的庫存）；
 *   庫存沒改就不寫；有改而且資料庫還是開表單時的值才寫；不是的話不蓋掉、其他欄位照存，
 *   轉址帶 ys_ec_stock_conflict=changed，編輯頁出帶 data-ys-ec-stock-conflict 的紅字（句子與 YS CART 相同）。
 *   沒有隱藏欄時不寫庫存，轉址帶 ys_ec_stock_unapplied＝送來的值。
 * - v305_note：判斷同 v305，但轉址網址不帶代碼、只在編輯頁出紅字（測只靠紅字段落也認得出來）。
 * - v305_code：判斷同 v305，但編輯頁沒有紅字、只有轉址網址的代碼（測只靠代碼也認得出來）。
 * - v305_titledrop：判斷同 v305，但名稱沒有存進去（測其他欄位讀回不一致時照實回報）。
 * - legacy：3.0.5 以前（例如 3.0.2.1.x）。表單沒有隱藏欄，庫存照送來的值直接寫。
 * - legacy_keep：3.0.5 以前，但這次沒有寫庫存（舊版因為其他原因沒套用；讀回不一致要照舊回報）。
 * - get500：開編輯頁就回 HTTP 500（沒有送出任何東西）。post500：送出時回 HTTP 502（送出了，回應裡沒有結果）。
 * 另有商品模型替身（YSProduct，讀同一份「資料庫」；update() 可以設成丟例外）與系統日誌替身（YSLogger，記下每一筆給測試核對），
 * 以及 YS CART 後台 REST 的替身（rest_do_request 一律丟例外）、YSCatalogMutationUncertain 替身。
 *
 * @package YangSheep\MCP
 */

namespace {

	defined( 'ABSPATH' ) || exit;

	/** WP_Error 替身。 */
	class WP_Error {

		/** @var string */
		private $code;

		/** @var string */
		private $message;

		/**
		 * @param string $code    代碼。
		 * @param string $message 訊息。
		 */
		public function __construct( $code = '', $message = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
		}

		/** 代碼。 */
		public function get_error_code() {
			return $this->code;
		}

		/** 訊息。 */
		public function get_error_message() {
			return $this->message;
		}
	}

	/**
	 * @param mixed $thing 值。
	 */
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}

	/**
	 * @param string $url       網址。
	 * @param int    $component 部分。
	 * @return mixed
	 */
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}

	/**
	 * @param mixed $data  資料。
	 * @param int   $flags 旗標。
	 * @param int   $depth 深度。
	 * @return string|false
	 */
	function wp_json_encode( $data, $flags = 0, $depth = 512 ) {
		return json_encode( $data, $flags, $depth );
	}

	/**
	 * @param mixed $value 值。
	 * @return mixed
	 */
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}

	/**
	 * @param mixed ...$args 參數。
	 */
	function wp_cache_delete( ...$args ): bool {
		unset( $args );
		return true;
	}

	/**
	 * @param string $path 路徑。
	 */
	function admin_url( $path = '' ): string {
		return \YangSheep\MCP\Tools\YSCart\YSCartAdminSession::BASE . ltrim( (string) $path, '/' );
	}

	/**
	 * @param string $action 動作。
	 */
	function wp_create_nonce( $action = '' ): string {
		return 'nonce-' . (string) $action;
	}

	/** WP_REST_Request 替身（只記下設定的值）。 */
	class WP_REST_Request {

		/** @var array<string, mixed> */
		public array $set = [];

		/**
		 * @param string $method 方法。
		 * @param string $route  路徑。
		 */
		public function __construct( $method = 'GET', $route = '' ) {
			$this->set = [
				'method' => (string) $method,
				'route'  => (string) $route,
			];
		}

		/**
		 * @param string $name  名稱。
		 * @param string $value 值。
		 */
		public function set_header( $name, $value ): void {
			$this->set[ 'header:' . (string) $name ] = (string) $value;
		}

		/**
		 * @param array<string, mixed> $params 參數。
		 */
		public function set_query_params( $params ): void {
			$this->set['query'] = $params;
		}

		/**
		 * @param string $body 本文。
		 */
		public function set_body( $body ): void {
			$this->set['body'] = (string) $body;
		}

		/**
		 * @param array<string, mixed> $params 參數。
		 */
		public function set_body_params( $params ): void {
			$this->set['body_params'] = $params;
		}
	}

	/**
	 * rest_do_request 替身：YS CART 處理時丟出例外（訊息帶表名與 SQL，測試核對這些不會回給呼叫端）。
	 *
	 * @param WP_REST_Request $request 請求。
	 */
	function rest_do_request( $request ) {
		unset( $request );
		throw new \RuntimeException( 'SELECT * FROM wp_ys_ec_orders WHERE id = 7' );
	}
}

namespace YangSheep\Ecommerce\Services\Projection {

	/** YS CART 寫入商品資料時「提交結果沒有回覆」的例外替身。 */
	final class YSCatalogMutationUncertain extends \RuntimeException {}
}

namespace YangSheep\Ecommerce\Models {

	use YangSheep\MCP\Tools\YSCart\YSCartAdminSession;

	/** 商品模型替身：讀替身後台的那一列。 */
	final class YSProduct {

		/**
		 * @param int $id 商品 ID。
		 * @return object|null
		 */
		public static function find( $id ) {
			$row = YSCartAdminSession::$row;
			return (int) ( $row['id'] ?? 0 ) === (int) $id ? (object) $row : null;
		}

		/**
		 * @param int $id 商品 ID。
		 */
		public static function forget( $id ): void {
			unset( $id );
		}

		/**
		 * 寫入時要丟的例外（null＝照常寫入）。
		 *
		 * @var \Throwable|null
		 */
		public static $update_throws = null;

		/**
		 * @param int                  $id   商品 ID。
		 * @param array<string, mixed> $data 欄位。
		 */
		public static function update( $id, $data ): bool {
			if ( null !== self::$update_throws ) {
				throw self::$update_throws;
			}
			foreach ( (array) $data as $k => $v ) {
				YSCartAdminSession::$row[ $k ] = $v;
			}
			unset( $id );
			return true;
		}

		/**
		 * @param string $type 類型。
		 */
		public static function is_variant_managed_type( $type ): bool {
			return in_array( (string) $type, [ 'variable', 'subscription' ], true );
		}

		/** @return array<string, string> */
		public static function get_type_labels(): array {
			return [ 'simple' => '一般商品' ];
		}

		/** @return array<string, string> */
		public static function get_status_labels(): array {
			return [ 'publish' => '已上架' ];
		}

		/**
		 * @param int $id 商品 ID。
		 * @return int[]
		 */
		public static function get_category_ids( $id ): array {
			unset( $id );
			return [];
		}

		/**
		 * @param object $product 商品。
		 * @return mixed
		 */
		public static function get_current_price( $product ) {
			return $product->price ?? null;
		}

		/**
		 * @param object $product 商品。
		 */
		public static function is_on_sale( $product ): bool {
			unset( $product );
			return false;
		}
	}
}

namespace YangSheep\Ecommerce\Utils {

	/** YS CART 系統日誌替身：記下每一筆，給測試核對。 */
	final class YSLogger {

		/**
		 * 寫過的日誌。
		 *
		 * @var array<int, array{channel:string, message:string, context:array<string, mixed>}>
		 */
		public static array $lines = [];

		/**
		 * @param string               $channel 頻道。
		 * @param string               $message 訊息。
		 * @param array<string, mixed> $context 內容。
		 */
		public static function info( $channel, $message, $context = [] ): void {
			self::$lines[] = [
				'channel' => (string) $channel,
				'message' => (string) $message,
				'context' => (array) $context,
			];
		}
	}
}

namespace YangSheep\MCP\Tools\YSCart {

	/** 替身後台（取代真的登入工作階段；見檔頭）。 */
	final class YSCartAdminSession {

		/** 替身網站的後台網址。 */
		public const BASE = 'https://shop.test/wp-admin/';

		/**
		 * 「資料庫」裡的商品那一列。
		 *
		 * @var array<string, mixed>
		 */
		public static array $row = [];

		/** v305｜v305_note｜v305_code｜v305_titledrop｜legacy｜legacy_keep｜get500｜post500。 */
		public static string $mode = 'v305';

		/**
		 * 開表單之後、送出之前執行一次（模擬這段期間有顧客下單或有人改庫存）。
		 *
		 * @var callable|null
		 */
		public static $between = null;

		/** 送出了幾次。 */
		public static int $posts = 0;

		/** 下一次開編輯頁要出的紅字（v305_note 用；changed 或空字串）。 */
		private static string $note = '';

		/**
		 * 重設替身。
		 *
		 * @param array<string, mixed> $row     商品列。
		 * @param string               $mode    模式。
		 * @param callable|null        $between 送出前執行。
		 */
		public static function reset( array $row, string $mode, ?callable $between = null ): void {
			self::$row     = $row;
			self::$mode    = $mode;
			self::$between = $between;
			self::$posts   = 0;
			self::$note    = '';
		}

		/**
		 * @param callable $fn function( YSCartAdminSession $s )。
		 * @return mixed
		 */
		public static function with( callable $fn ) {
			return $fn( new self() );
		}

		/**
		 * @param string $path admin.php?…
		 */
		public static function admin_url( string $path ): string {
			return self::BASE . ltrim( $path, '/' );
		}

		/**
		 * @param string $url 網址。
		 */
		public static function is_own_admin_url( string $url ): bool {
			return 0 === strpos( $url, self::BASE ) && false === strpos( $url, '..' );
		}

		/**
		 * @param string $url 網址。
		 * @return array{code:int, body:string, location:string}
		 */
		public function get( string $url ): array {
			if ( 'get500' === self::$mode ) {
				return [
					'code'     => 500,
					'body'     => '',
					'location' => '',
				];
			}
			$q = [];
			parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
			if ( 'ys-ec-products' !== ( $q['page'] ?? '' ) || 'edit' !== ( $q['action'] ?? '' ) || (int) ( $q['id'] ?? 0 ) !== (int) self::$row['id'] ) {
				return [
					'code'     => 404,
					'body'     => '<html><body><p>找不到頁面</p></body></html>',
					'location' => '',
				];
			}
			return [
				'code'     => 200,
				'body'     => self::page( $q ),
				'location' => '',
			];
		}

		/**
		 * @param string $url 網址。
		 * @return array{code:int, body:string, location:string, final_url:string}
		 */
		public function get_follow( string $url ): array {
			$res              = $this->get( $url );
			$res['final_url'] = $url;
			return $res;
		}

		/**
		 * 存檔（見檔頭的四種模式）。
		 *
		 * @param string                               $url     送出網址。
		 * @param array<int, array{0:string,1:string}> $pairs   欄位。
		 * @param string                               $referer 表單頁。
		 * @return array{code:int, body:string, location:string}
		 */
		public function post( string $url, array $pairs, string $referer ): array {
			unset( $url, $referer );
			++self::$posts;
			if ( 'post500' === self::$mode ) {
				return [
					'code'     => 502,
					'body'     => '',
					'location' => '',
				];
			}
			if ( null !== self::$between ) {
				$fn            = self::$between;
				self::$between = null;
				$fn();
			}
			$in = [];
			foreach ( $pairs as $pair ) {
				$in[ $pair[0] ] = $pair[1];
			}
			if ( isset( $in['title'] ) && 'v305_titledrop' !== self::$mode ) {
				self::$row['title'] = $in['title'];
			}
			$args = [
				'page'    => 'ys-ec-products',
				'action'  => 'edit',
				'id'      => (string) self::$row['id'],
				'updated' => '1',
			];
			if ( isset( $in['stock_qty'] ) ) {
				$posted = (int) $in['stock_qty'];
				if ( 'legacy' === self::$mode ) {
					self::$row['stock_qty'] = $posted;
				} elseif ( 'legacy_keep' !== self::$mode ) {
					$args += self::conditional_stock( $posted, $in['stock_qty_original'] ?? null );
				}
			}
			if ( 'v305_note' === self::$mode && isset( $args['ys_ec_stock_conflict'] ) ) {
				self::$note = (string) $args['ys_ec_stock_conflict'];
				unset( $args['ys_ec_stock_conflict'] );
			}
			return [
				'code'     => 302,
				'body'     => '',
				'location' => self::BASE . 'admin.php?' . http_build_query( $args ),
			];
		}

		/**
		 * YS CART 3.0.5 的條件式寫入（照 YSProductAdmin::product_stock_condition 與協調器的比對）。
		 *
		 * @param int         $posted   送來的庫存。
		 * @param string|null $original 開表單時的庫存（隱藏欄）。
		 * @return array<string, string> 要加在轉址網址上的代碼。
		 */
		private static function conditional_stock( int $posted, ?string $original ): array {
			if ( null === $original ) {
				return [ 'ys_ec_stock_unapplied' => (string) $posted ];
			}
			if ( (int) $original === $posted ) {
				return [];
			}
			$now = (int) self::$row['stock_qty'];
			if ( $now === (int) $original ) {
				self::$row['stock_qty'] = $posted;
				return [];
			}
			return $now === $posted ? [] : [ 'ys_ec_stock_conflict' => 'changed' ];
		}

		/**
		 * 商品編輯頁。
		 *
		 * @param array<string, mixed> $q 網址參數。
		 */
		private static function page( array $q ): string {
			$row   = self::$row;
			$now   = (int) $row['stock_qty'];
			$lines = [];
			if ( 0 === strpos( self::$mode, 'v305' ) && 'v305_code' !== self::$mode ) {
				$flag = (string) ( $q['ys_ec_stock_conflict'] ?? self::$note );
				if ( 'changed' === $flag ) {
					$lines[] = '庫存在你編輯期間已變成 ' . $now . '，這次沒有套用你填的庫存，請確認後再存。';
				} elseif ( isset( $q['ys_ec_stock_unapplied'] ) && (int) $q['ys_ec_stock_unapplied'] !== $now ) {
					$lines[] = '目前庫存是 ' . $now . '，這次沒有套用你填的 ' . (int) $q['ys_ec_stock_unapplied'] . '。請確認庫存後再存一次。';
				}
				self::$note = '';
			}
			$e    = static fn( $v ): string => htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' );
			$html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>編輯商品</title></head><body><div class="wrap">';
			if ( '1' === (string) ( $q['updated'] ?? '' ) ) {
				$html .= '<div class="ysca-notice ysca-notice--success"><p>商品已更新成功。</p></div>';
			}
			foreach ( $lines as $line ) {
				$html .= '<p class="text-danger mb-0" data-ys-ec-stock-conflict="">' . $e( $line ) . '</p>';
			}
			$action = self::BASE . 'admin.php?page=ys-ec-products&action=edit&id=' . (int) $row['id'];
			$html  .= '<form method="post" id="ys-ec-product-form" action="' . $e( $action ) . '">';
			$html  .= '<input type="hidden" name="_ys_ec_product_nonce" value="nonce-test">';
			$html  .= '<input type="hidden" name="product_id" value="' . (int) $row['id'] . '">';
			if ( 0 === strpos( self::$mode, 'v305' ) ) {
				$html .= '<input type="hidden" name="stock_qty_original" value="' . $now . '">';
			}
			$html .= '<input type="hidden" name="image_url" value="' . $e( $row['image_url'] ?? '' ) . '">';
			$html .= '<label for="ys-f-title">商品名稱</label><input type="text" id="ys-f-title" name="title" value="' . $e( $row['title'] ) . '">';
			$html .= '<label for="ys-f-stock">庫存數量</label><input type="number" id="ys-f-stock" name="stock_qty" value="' . $now . '" min="' . min( -1, $now ) . '">';
			$html .= '<button type="submit" name="save_product" value="1">更新商品</button>';
			$html .= '</form></div></body></html>';
			return $html;
		}
	}
}
