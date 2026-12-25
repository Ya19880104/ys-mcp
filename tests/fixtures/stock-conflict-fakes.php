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
 * - refuse_old｜refuse_v305：YS CART 不收這次修改，同一頁重畫、不轉址；說明是 $refusal。refuse_old 用 3.0.5 以前的提示框，
 *   refuse_v305 用 3.0.5 起的紅字段落，前面另有每頁都有、不是這次結果的紅字（藏起來的通知面板、<template> 裡的確認視窗）。
 * - script：照 script() 給的 get、post 回應（列表動作、後台紀錄、設定頁用）。
 * 另有商品模型替身（YSProduct，讀同一份「資料庫」；update() 可以設成丟例外）與系統日誌替身（YSLogger，記下每一筆給測試核對），
 * 以及 YS CART 後台 REST 的替身（rest_do_request 一律丟例外）、YSCatalogMutationUncertain 替身、$wpdb 替身（YSTestWpdb）、
 * 商品頁籤的資料與狀態替身（YSProductTabRepository、YSProductTabState、YSGlobalTabsSettingsPage；沒有全域頁籤，baseline 由測試直接改），
 * 還有 YS MCP 快取表的替身（YSCacheStore，放在記憶體；1.5.0 起設定頁要先讀過、記下來才能改）。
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

		/** @var mixed */
		private $data;

		/**
		 * @param string $code    代碼。
		 * @param string $message 訊息。
		 * @param mixed  $data    資料（跟 WordPress 一樣可以不給）。
		 */
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
			$this->data    = $data;
		}

		/** 代碼。 */
		public function get_error_code() {
			return $this->code;
		}

		/** 訊息。 */
		public function get_error_message() {
			return $this->message;
		}

		/** 資料（跟 WordPress 一樣，給的是空的就不存，回 null）。 */
		public function get_error_data() {
			return empty( $this->data ) ? null : $this->data;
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

	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}

	/**
	 * @param string $key 鍵。
	 */
	function sanitize_key( $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}

	/**
	 * 跟 WordPress 的 sanitize_text_field() 同一套整理（_sanitize_text_fields，不留換行）：
	 * 不成標籤的 < 轉成 &lt;、拿掉標籤、連續空白（含 tab、換行）壓成一個、去掉前後空白、拿掉 % 加兩位十六進位。
	 *
	 * @param mixed $str 字串。
	 */
	function sanitize_text_field( $str ): string {
		$filtered = (string) $str;
		if ( str_contains( $filtered, '<' ) ) {
			$filtered = (string) preg_replace_callback( '%<[^>]*?((?=<)|>|$)%', static fn( array $m ): string => str_contains( $m[0], '>' ) ? $m[0] : htmlspecialchars( $m[0], ENT_QUOTES, 'UTF-8', false ), $filtered );
			$filtered = str_replace( "<\n", "&lt;\n", strip_tags( $filtered ) );
		}
		$filtered = trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $filtered ) );
		$found    = false;
		while ( preg_match( '/%[a-f0-9]{2}/i', $filtered, $match ) ) {
			$filtered = str_replace( $match[0], '', $filtered );
			$found    = true;
		}
		return $found ? trim( (string) preg_replace( '/ +/', ' ', $filtered ) ) : $filtered;
	}

	/**
	 * 這裡送的名稱只有純文字（例：「A < B」），短代碼檢查只拿它當另一種樣子比對；原樣回傳。
	 *
	 * @param mixed $data 文字。
	 */
	function wp_kses_post( $data ): string {
		return (string) $data;
	}

	/**
	 * 跟 sanitize_text_field() 一樣、但保留換行（這裡只給短代碼檢查當另一種樣子比對）。
	 *
	 * @param mixed $str 字串。
	 */
	function sanitize_textarea_field( $str ): string {
		return implode( "\n", array_map( 'sanitize_text_field', explode( "\n", (string) $str ) ) );
	}

	/**
	 * 網址代稱（這裡的測試商品都是英文代稱，轉小寫、其他字元換成連字號就夠）。
	 *
	 * @param mixed $title 文字。
	 */
	function sanitize_title( $title ): string {
		return trim( (string) preg_replace( '/[^a-z0-9_-]+/', '-', strtolower( (string) $title ) ), '-' );
	}

	/**
	 * @param string $path 路徑。
	 */
	function home_url( $path = '' ): string {
		return 'https://shop.test/' . ltrim( (string) $path, '/' );
	}

	/**
	 * @param string $path 路徑。
	 */
	function site_url( $path = '' ): string {
		return 'https://shop.test/' . ltrim( (string) $path, '/' );
	}

	/**
	 * 過濾器被讀的紀錄：測試用它看存完再檢查有沒有跑。短代碼檢查（YSShortcodeGuard）每次開始都會讀一次時間上限
	 * （ys_mcp_shortcode_check_seconds），記下這一次是從 YSCartTabTools 的哪些方法進來的。測試在送出時歸零，送出前的輸入檢查不算。
	 */
	final class YSTestFilters {

		/** 短代碼檢查讀時間上限的過濾器名稱（YSShortcodeGuard::BUDGET_FILTER）。 */
		public const BUDGET = 'ys_mcp_shortcode_check_seconds';

		/**
		 * 每一次讀過濾器：hook 與呼叫鏈上 YSCartTabTools 的方法（只有 BUDGET 才記方法）。
		 *
		 * @var array<int, array{hook: string, via: string[]}>
		 */
		public static array $calls = [];

		/** 歸零。 */
		public static function reset(): void {
			self::$calls = [];
		}

		/**
		 * 短代碼檢查從 YSCartTabTools::$method 進來的次數。
		 *
		 * @param array<int, array{hook: string, via: string[]}> $calls  紀錄（預設現在的）。
		 * @param string                                         $method 方法名稱。
		 */
		public static function via( array $calls, string $method ): int {
			$n = 0;
			foreach ( $calls as $c ) {
				if ( self::BUDGET === $c['hook'] && in_array( $method, $c['via'], true ) ) {
					++$n;
				}
			}
			return $n;
		}
	}

	/**
	 * 沒有掛任何過濾器：原值照回（1.4.0 的短代碼檢查用它讀時間上限），每次都記進 YSTestFilters。
	 *
	 * @param string $hook  過濾器名稱。
	 * @param mixed  $value 原值。
	 * @param mixed  ...$args 其他參數。
	 * @return mixed
	 */
	function apply_filters( $hook, $value, ...$args ) {
		unset( $args );
		$via = [];
		if ( YSTestFilters::BUDGET === $hook ) {
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
				if ( isset( $frame['class'] ) && 'YangSheep\MCP\Tools\YSCart\YSCartTabTools' === $frame['class'] ) {
					$via[] = (string) $frame['function'];
				}
			}
		}
		YSTestFilters::$calls[] = [
			'hook' => (string) $hook,
			'via'  => $via,
		];
		return $value;
	}

	/** $wpdb 替身：只認工具會用到的幾種唯讀查詢，資料放在 $tables（表名 → id → 列）。 */
	class YSTestWpdb {

		/** @var string */
		public $prefix = 'wp_';

		/** @var string */
		public $last_error = '';

		/** @var array<string, array<int, array<string, mixed>>> */
		public $tables = [];

		/**
		 * 讀了會失敗的表（模擬資料庫沒有正常回覆）：查這些表回 null、last_error 有字。跟真的 wpdb 一樣，每次查詢先清掉 last_error。
		 *
		 * @var string[]
		 */
		public $fail_tables = [];

		/**
		 * 這次查詢的表在 $fail_tables 裡就記下錯誤、回 true。
		 *
		 * @param string $table 表名。
		 */
		private function failed( string $table ): bool {
			$this->last_error = in_array( $table, $this->fail_tables, true ) ? "Table '{$table}' is marked as crashed and should be repaired" : '';
			return '' !== $this->last_error;
		}

		/**
		 * @param string $query   SQL（%d、%s）。
		 * @param mixed  ...$args 值（也可以是一個陣列）。
		 */
		public function prepare( $query, ...$args ): string {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$i = 0;
			return (string) preg_replace_callback(
				'/%[ds]/',
				static function ( array $m ) use ( &$i, $args ): string {
					$v = $args[ $i ] ?? '';
					++$i;
					return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
				},
				(string) $query
			);
		}

		/**
		 * @param string $sql    SQL。
		 * @param string $output ARRAY_A 或物件。
		 * @return array<string, mixed>|object|null
		 */
		public function get_row( $sql, $output = 'OBJECT' ) {
			$this->last_error = '';
			if ( 1 !== preg_match( '/FROM\s+(\S+)\s+WHERE\s+id\s*=\s*(\d+)/i', (string) $sql, $m ) || $this->failed( $m[1] ) ) {
				return null;
			}
			$row = $this->tables[ $m[1] ][ (int) $m[2] ] ?? null;
			if ( null === $row ) {
				return null;
			}
			return 'ARRAY_A' === $output ? $row : (object) $row;
		}

		/**
		 * @param string $sql SQL。
		 * @return string|null
		 */
		public function get_var( $sql ) {
			$this->last_error = '';
			// 也認「WHERE id > N AND 欄位 = '值'」（用名稱找比 N 新的那幾筆）；沒有符合的回 null、last_error 是空的，跟真的資料庫一樣。
			if ( 1 === preg_match( "/SELECT\\s+MAX\\(id\\)\\s+FROM\\s+(\\S+)(?:\\s+WHERE\\s+id\\s*>\\s*(\\d+)\\s+AND\\s+(\\w+)\\s*=\\s*'((?:[^'\\\\]|\\\\.)*)')?/is", (string) $sql, $m ) ) {
				if ( $this->failed( $m[1] ) ) {
					return null;
				}
				$ids = [];
				foreach ( $this->tables[ $m[1] ] ?? [] as $id => $row ) {
					if ( isset( $m[3] ) && ( (int) $id <= (int) $m[2] || stripslashes( $m[4] ) !== (string) ( $row[ $m[3] ] ?? '' ) ) ) {
						continue;
					}
					$ids[] = (int) $id;
				}
				return [] === $ids ? null : (string) max( $ids );
			}
			// 「SELECT COUNT(*) FROM 表 WHERE id > N」：比 N 新的有幾筆。
			if ( 1 === preg_match( '/SELECT\s+COUNT\(\*\)\s+FROM\s+(\S+)\s+WHERE\s+id\s*>\s*(\d+)\s*\z/i', (string) $sql, $m ) ) {
				if ( $this->failed( $m[1] ) ) {
					return null;
				}
				return (string) count( array_filter( array_keys( $this->tables[ $m[1] ] ?? [] ), static fn( $id ): bool => (int) $id > (int) $m[2] ) );
			}
			return null;
		}

		/**
		 * @param string $sql    SQL。
		 * @param string $output 格式。
		 * @return array<int, mixed>
		 */
		public function get_results( $sql, $output = 'OBJECT' ): array {
			unset( $sql, $output );
			return [];
		}

		/**
		 * @param string $text 文字。
		 */
		public function esc_like( $text ): string {
			return addcslashes( (string) $text, '_%\\' );
		}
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

namespace YangSheep\MCP\Database {

	/** 快取表替身：放在記憶體，存進去是 JSON（跟真的一樣）。 */
	final class YSCacheStore {

		/** @var array<string, string> */
		private static array $rows = [];

		/**
		 * @param string $key 鍵。
		 * @return mixed
		 */
		public static function get( string $key ) {
			return isset( self::$rows[ $key ] ) ? json_decode( self::$rows[ $key ], true ) : null;
		}

		/**
		 * @param string $key   鍵。
		 * @param mixed  $value 值。
		 * @param int    $ttl   秒數。
		 */
		public static function set( string $key, $value, int $ttl = 0 ): bool {
			unset( $ttl );
			self::$rows[ $key ] = (string) json_encode( $value, JSON_UNESCAPED_UNICODE );
			return true;
		}

		/**
		 * @param string $key 鍵。
		 */
		public static function delete( string $key ): bool {
			unset( self::$rows[ $key ] );
			return true;
		}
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
			return [ 'publish' => '已上架', 'hidden' => '隱藏', 'draft' => '草稿', 'pending' => '待審核', 'private' => '私人', 'trash' => '已刪除' ];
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

namespace YangSheep\Ecommerce\Services\ProductTabs {

	/**
	 * 商品頁籤資料表替身：預設這個站沒有全域頁籤、商品沒有自己的頁籤；商品的頁籤狀態只記 baseline（測試直接改）。
	 * 存完再檢查的測試在送出時放一段跟送出的不同的純文字（$global_rows 一列全域頁籤、$custom 一個自訂頁籤），讓檢查有東西比。
	 */
	final class YSProductTabRepository {

		/** 商品目前的頁籤 baseline。 */
		public static string $baseline = 'B0';

		/**
		 * 全域頁籤表的列（id、tab_title、tab_content、apply_to、is_active）。
		 *
		 * @var array<int, array<string, mixed>>
		 */
		public static array $global_rows = [];

		/**
		 * 商品自己的頁籤（title、content、active）。
		 *
		 * @var array<int, array<string, mixed>>
		 */
		public static array $custom = [];

		/** @return array<int, array<string, mixed>> */
		public static function global_rows(): array {
			return self::$global_rows;
		}

		/**
		 * @param int $id 商品 ID。
		 * @return array<string, mixed>
		 */
		public static function product_rows( $id ): array {
			unset( $id );
			return [
				'baseline' => self::$baseline,
				'custom'   => self::$custom,
			];
		}
	}

	/** 商品頁籤狀態替身：全域頁籤照資料表替身的列（預設沒有）、商品描述開著；baseline 照資料表替身（canonical、text 不提供，用 MCP 自己的算法）。 */
	final class YSProductTabState {

		/**
		 * 全域頁籤表的每一列都當成一般全域頁籤（預設沒有列，所以沒有位置）。
		 *
		 * @param array<int, array<string, mixed>> $global_rows 全域頁籤列。
		 * @return array<int, array<string, mixed>>
		 */
		public static function positions( $global_rows ): array {
			$out = [];
			foreach ( (array) $global_rows as $row ) {
				$out[] = [
					'type' => 'tab',
					'row'  => $row,
				];
			}
			return $out;
		}

		/**
		 * 商品描述的全站開關（照 YS CART YSProductTabState::description_enabled，3.0.2 起都一樣）。
		 *
		 * @param array<int, array<string, mixed>> $positions positions() 的結果。
		 */
		public static function description_enabled( array $positions ): bool {
			foreach ( $positions as $position ) {
				if ( 'description' === $position['type'] ) {
					return null === $position['row'] || 0 !== (int) ( $position['row']['is_active'] ?? 1 );
				}
			}
			return true;
		}

		/**
		 * @param array<string, string>            $product_rows 商品的頁籤列。
		 * @param array<int, array<string, mixed>> $global_rows  全域頁籤列。
		 * @return array<string, mixed>
		 */
		public static function admin_state( $product_rows, $global_rows ): array {
			unset( $global_rows );
			return [
				'custom'   => array_values( (array) ( $product_rows['custom'] ?? [] ) ),
				'globals'  => [],
				'desc'     => 1,
				'baseline' => (string) ( $product_rows['baseline'] ?? '' ),
			];
		}
	}
}

namespace YangSheep\Ecommerce\Admin {

	/** 商店設定「商品頁籤」分頁的類別（只用來表示 YS CART 有商品頁籤）。 */
	final class YSGlobalTabsSettingsPage {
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

		/** v305｜v305_note｜v305_code｜v305_titledrop｜legacy｜legacy_keep｜get500｜post500｜refuse_old｜refuse_v305｜script。 */
		public static string $mode = 'v305';

		/** refuse_old｜refuse_v305：YS CART 不收這次修改時頁面上的說明。 */
		public static string $refusal = '';

		/**
		 * script：照腳本回應（get：function( string $url ): array{code,body,location}；post：function( string $url, array $pairs ): 同上）。
		 *
		 * @var array{get: callable, post: callable}|null
		 */
		public static ?array $script = null;

		/**
		 * YS CART 每一頁都有、但不是這次結果的紅字（照核心輸出）：重做頁頁首通知面板的錯誤段落（藏起來，YSAdminApp）、
		 * 商品編輯頁 <template> 裡「重新產生規格」確認視窗的紅字（YSProductAdmin）。
		 */
		public const PAGE_NOISE = '<p class="text-danger-emphasis" role="alert" data-ys-notice-error data-ys-notice-error-unknown="伺服器沒有正常回覆，這則通知在本頁維持未讀。請重新載入頁面看通知現在的狀態。" hidden>通知狀態未儲存，請再試一次。</p>'
			. '<template id="ys-ec-variant-generation-template"><div class="modal"><p class="mb-0" data-ys-generation-count="">產生規格組合（共 __COMBOS__ 種）請選擇：</p><p class="text-danger mb-0">重新產生＝清空現有規格、全部重建（原有規格資料會遺失）。</p></div></template>';

		/**
		 * 改用腳本回應。
		 *
		 * @param array<string, mixed>                $row      商品列（YSProduct::find 讀這列）。
		 * @param array{get: callable, post: callable} $handlers 回應。
		 */
		public static function script( array $row, array $handlers ): void {
			self::reset( $row, 'script' );
			self::$script = $handlers;
		}

		/**
		 * YS CART 的錯誤寫法（照核心輸出）。old：3.0.5 以前的提示框（YSAdminNoticePartial）；
		 * v305：3.0.5 起的紅字段落（YSAdminTextPartial tag=p tone=danger；一般頁 text-danger、重做頁 text-danger-emphasis）。
		 *
		 * @param string $core old｜v305｜v305_kh。
		 * @param string $text 說明。
		 */
		public static function error_html( string $core, string $text ): string {
			$e = htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
			if ( 'old' === $core ) {
				return '<div class="ysca-notice ysca-notice--danger alert alert-danger mb-0"><span>' . $e . '</span></div>';
			}
			return '<p class="' . ( 'v305_kh' === $core ? 'text-danger-emphasis' : 'text-danger' ) . ' mb-0" aria-live="assertive">' . $e . '</p>';
		}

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
			self::$script  = null;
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
		 * 是不是被轉回登入頁（1.5.0 起由工作階段判斷）。
		 *
		 * @param array{code:int, location:string} $res 回應。
		 */
		public static function to_login( array $res ): bool {
			return $res['code'] >= 300 && $res['code'] < 400 && false !== strpos( (string) $res['location'], 'wp-login.php' );
		}

		/**
		 * @param string $url 網址。
		 * @return array{code:int, body:string, location:string}
		 */
		public function get( string $url ): array {
			if ( null !== self::$script ) {
				return ( self::$script['get'] )( $url );
			}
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
		 * 按下動作連結（1.4.8；替身跟 get() 一樣）。
		 *
		 * @param string $url 網址。
		 * @return array{code:int, body:string, location:string}
		 */
		public function press( string $url ): array {
			return $this->get( $url );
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
			unset( $referer );
			++self::$posts;
			if ( null !== self::$script ) {
				return ( self::$script['post'] )( $url, $pairs );
			}
			if ( 'refuse_old' === self::$mode || 'refuse_v305' === self::$mode ) {
				$page = self::page(
					[
						'page'   => 'ys-ec-products',
						'action' => 'edit',
						'id'     => (string) self::$row['id'],
					]
				);
				$err  = 'refuse_old' === self::$mode ? self::error_html( 'old', self::$refusal ) : self::PAGE_NOISE . self::error_html( 'v305', self::$refusal );
				return [
					'code'     => 200,
					'body'     => str_replace( '<div class="wrap">', '<div class="wrap">' . $err, $page ),
					'location' => '',
				];
			}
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
