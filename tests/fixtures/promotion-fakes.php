<?php
/**
 * selftest-160-cards.php 用的替身
 *
 * - 沒有 WordPress 時：最少的 WordPress 函式與 YS MCP 快取表（放在記憶體）。
 * - 沒有 YS CART 時：YS CART 判斷「這個類型用得到哪些欄位」的四個類別、金額收幾位小數（內容照 YS CART 3.0.6；有真的就用真的）。
 * - YSCardsDb：YS CART 的資料表用測試給的內容，其他查詢照舊交給真的資料庫；可以指定哪些查詢要失敗。
 *
 * @package YangSheep\MCP
 */

namespace {
	defined( 'ABSPATH' ) || exit;

	if ( ! function_exists( 'add_filter' ) ) {
		define( 'YS_CARDS_NO_WP', true );
		define( 'ARRAY_A', 'ARRAY_A' );
		$GLOBALS['ys_cards_filters'] = [];

		class WP_Error { // phpcs:ignore
			/** @var array{0: string, 1: string, 2: mixed} */
			private $all;
			public function __construct( $code = '', $message = '', $data = '' ) {
				$this->all = [ (string) $code, (string) $message, $data ];
			}
			public function get_error_code() {
				return $this->all[0];
			}
			public function get_error_message() {
				return $this->all[1];
			}
			public function get_error_data() {
				return $this->all[2];
			}
		}

		function is_wp_error( $x ): bool { // phpcs:disable
			return $x instanceof WP_Error;
		}
		function add_filter( $hook, $fn, $priority = 10, $args = 1 ): bool {
			$GLOBALS['ys_cards_filters'][ $hook ][ $priority ][] = $fn;
			ksort( $GLOBALS['ys_cards_filters'][ $hook ] );
			return true;
		}
		function remove_filter( $hook, $fn, $priority = 10 ): bool {
			$all = $GLOBALS['ys_cards_filters'][ $hook ][ $priority ] ?? [];
			$GLOBALS['ys_cards_filters'][ $hook ][ $priority ] = array_values( array_filter( $all, static fn( $one ): bool => $one !== $fn ) );
			return true;
		}
		function apply_filters( $hook, $value, ...$more ) {
			foreach ( $GLOBALS['ys_cards_filters'][ $hook ] ?? [] as $all ) {
				foreach ( $all as $fn ) {
					$value = $fn( $value, ...$more );
				}
			}
			return $value;
		}
		function wp_json_encode( $data, $flags = 0, $depth = 512 ) {
			return json_encode( $data, $flags, $depth );
		}
		function current_time( $type ): string {
			return gmdate( 'mysql' === $type ? 'Y-m-d H:i:s' : $type );
		}
		function wp_parse_url( $url, $part = -1 ) {
			return parse_url( $url, $part );
		}
		function admin_url( $path = '' ): string {
			return 'https://shop.example.test/wp-admin/' . $path;
		}
		function home_url( $path = '' ): string {
			return 'https://shop.example.test' . $path;
		}
		function site_url( $path = '' ): string {
			return home_url( $path );
		}
		function rest_url( $path = '' ): string {
			return home_url( '/wp-json/' . $path );
		}
		function sanitize_key( $key ): string {
			return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
		}
		function esc_url_raw( $url, $protocols = null ): string {
			return str_replace( [ ' ', '"', "'", '<', '>' ], '', (string) $url );
		}
		function sanitize_textarea_field( $text ): string {
			return trim( strip_tags( (string) $text ) );
		}
		function wp_kses_post( $text ): string {
			return (string) preg_replace( '~<(script|iframe)\b.*?>~is', '', (string) $text );
		} // phpcs:enable
	}

	/** 資料庫替身。 */
	final class YSCardsDb { // phpcs:ignore

		/** @var string */
		public $prefix = 'wp_';
		/** @var string */
		public $last_error = '';
		/** @var string */
		public $last_query = '';
		/** @var array<string, array<int, array<string, mixed>>> 資料表（不含前綴）=> 列。 */
		public $tables = [];
		/** @var string 查到這張表就失敗。 */
		public $broken = '';
		/** @var string[] 送到資料庫的查詢。 */
		public $sent = [];
		/** @var object|null 真的資料庫。 */
		private $real;

		public function __construct( $real = null ) {
			$this->real   = is_object( $real ) ? $real : null;
			$this->prefix = null !== $this->real ? $this->real->prefix : 'wp_';
		}
		public function __call( string $name, array $args ) {
			return null === $this->real ? null : $this->real->$name( ...$args );
		}
		public function __get( string $name ) {
			return null === $this->real ? null : $this->real->$name;
		}
		public function esc_like( $text ) {
			return addcslashes( (string) $text, '_%\\' );
		}
		public function prepare( $sql, ...$args ) {
			$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
			return null !== $this->real ? $this->real->prepare( $sql, $args ) : vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
		}
		/** 查一次：跟 wpdb 一樣先過 query filter、再清掉上一次的錯誤。 */
		public function get_results( $sql = null, $output = 'OBJECT' ) {
			if ( null !== $this->real && false === strpos( (string) $sql, $this->prefix . 'ys_ec_' ) && false === strpos( (string) $sql, 'cards_' ) ) {
				return $this->real->get_results( $sql, $output );
			}
			$sql              = apply_filters( 'query', (string) $sql );
			$this->sent[]     = $sql;
			$this->last_query = $sql;
			$this->last_error = '';
			if ( '' !== $this->broken && false !== strpos( $sql, $this->broken ) ) {
				$this->last_error = 'Lost connection';
				return null;
			}
			preg_match( '/FROM ' . preg_quote( $this->prefix, '/' ) . '(\w+)/', $sql, $table );
			preg_match( '/ id (?:=|IN) \(?([\d, ]+)\)?/', $sql, $ids );
			$want = isset( $ids[1] ) ? array_map( 'intval', explode( ',', $ids[1] ) ) : null;
			$own  = 1 === preg_match( '/ (discount_id|campaign_id) = (\d+)/', $sql, $by ); // 規則、加價購商品：只要這一筆的。
			$name = 1 === preg_match( '/(\w+) AS name/', $sql, $as ) ? $as[1] : '';
			$menu = false !== strpos( $sql, ' status IN (' ); // 後台的商品選單：草稿不列。
			$out  = [];
			foreach ( $this->tables[ $table[1] ?? '' ] ?? [] as $row ) {
				if ( ( null === $want || in_array( (int) $row['id'], $want, true ) ) && ( ! $own || (int) $by[2] === (int) $row[ $by[1] ] ) && ! ( $menu && 'draft' === ( $row['status'] ?? '' ) ) ) {
					$out[] = '' === $name ? $row : [ 'id' => (string) $row['id'], 'name' => $row[ $name ] ];
				}
			}
			return $out;
		}
		public function get_row( $sql = null, $output = 'OBJECT', $y = 0 ) {
			if ( null !== $this->real && false === strpos( (string) $sql, $this->prefix . 'ys_ec_' ) ) {
				return $this->real->get_row( $sql, $output, $y );
			}
			return ( (array) $this->get_results( $sql, $output ) )[0] ?? null;
		}
		public function get_var( $sql = null, $x = 0, $y = 0 ) {
			if ( null !== $this->real && false === strpos( (string) $sql, $this->prefix . 'ys_ec_' ) && false === strpos( (string) $sql, 'cards_' ) ) {
				return $this->real->get_var( $sql, $x, $y );
			}
			$row = ( (array) $this->get_results( $sql ) )[0] ?? null;
			return is_array( $row ) ? array_values( $row )[0] : null;
		}
	}
}

namespace YangSheep\MCP\Database {
	if ( defined( 'YS_CARDS_NO_WP' ) ) {
		final class YSCacheStore { // phpcs:ignore
			/** @var array<string, string> */
			public static $kept = [];
			public static function get( string $key ) {
				return isset( self::$kept[ $key ] ) ? json_decode( self::$kept[ $key ], true ) : null;
			}
			public static function set( string $key, $value, int $ttl = 0 ): bool {
				self::$kept[ $key ] = (string) json_encode( $value );
				return true;
			}
			public static function delete( string $key ): void {
				unset( self::$kept[ $key ] );
			}
		}
	}
}

namespace YangSheep\Ecommerce {
	if ( ! class_exists( YSEcommerce::class ) ) {
		final class YSEcommerce { // phpcs:ignore
			/** @var array<string, array<string, mixed>> 真的也是這個名字，測試直接換掉它。 */
			private static array $settings_cache = [];
			public static function get_instance(): self {
				return new self();
			}
			public function get_setting( string $key, $default = null ) {
				return self::$settings_cache[ ( $GLOBALS['wpdb']->prefix ?? 'wp_' ) . 'ys_ec_settings' ][ $key ] ?? $default;
			}
		}
	}
}

namespace YangSheep\Ecommerce\Services\Cart {
	if ( ! class_exists( YSConfiguredPartitionCatalog::class ) ) {
		final class YSConfiguredPartitionCatalog { // phpcs:ignore
			/** @var array<string, mixed>|null 真的也是這個名字，測試直接換掉它。 */
			private static ?array $request_memo = null;
			public static function read(): array {
				return self::$request_memo ?? [ 'state' => 'off', 'authoritative' => false, 'partitions' => [] ];
			}
		}
	}
}

namespace YangSheep\Ecommerce\Services\Discount {
	if ( ! class_exists( YSLayerTargetingGate::class ) ) {
		final class YSLayerTargetingGate { // phpcs:ignore
			public static function decode( $raw ): ?array {
				$all = is_string( $raw ) ? json_decode( $raw ) : null;
				return is_array( $all ) && $all === array_filter( $all, 'is_string' ) ? $all : null;
			}
		}
	}
	if ( ! class_exists( YSDiscountAdminPolicy::class ) ) {
		final class YSDiscountAdminPolicy { // phpcs:ignore
			private const FIELDS = [
				'simple'         => [ 'discount_method', 'discount_value', 'max_discount' ],
				'product_amount' => [ 'discount_method', 'discount_value', 'min_amount', 'max_discount' ],
				'order_amount'   => [ 'discount_method', 'discount_value', 'min_amount', 'max_discount' ],
				'bundle'         => [ 'discount_method', 'discount_value', 'min_qty', 'is_cyclic' ],
				'second_half'    => [ 'discount_value' ],
				'nth_item'       => [ 'nth_tiers', 'is_cyclic' ],
				'set'            => [ 'discount_method', 'discount_value', 'set_target_qty', 'is_cyclic' ],
				'cross_category' => [ 'discount_method', 'discount_value', 'cross_groups', 'is_cyclic' ],
				'buy_x_get_y'    => [ 'buy_qty', 'free_qty', 'is_cyclic' ],
				'step_discount'  => [ 'max_discount' ],
				'free_shipping'  => [ 'min_amount', 'min_qty', 'shipping_method_ids' ],
				'gift'           => [ 'min_amount', 'min_qty', 'gift_mode', 'free_qty', 'is_cyclic' ],
			];
			private const ALL    = [ 'discount_method', 'discount_value', 'min_amount', 'min_qty', 'max_discount', 'is_cyclic', 'nth_tiers', 'set_target_qty', 'cross_groups', 'buy_qty', 'free_qty', 'gift_mode', 'shipping_method_ids' ];
			private const SCOPE  = [ 'products' => [ 'apply_product_ids' ], 'categories' => [ 'apply_category_ids' ], 'mixed' => [ 'apply_product_ids', 'apply_category_ids' ] ];
			public static function form_fields_in_use( string $type, string $gift_mode, string $scope ): array {
				$use = [];
				foreach ( self::ALL as $field ) {
					$use[ $field ] = in_array( $field, self::FIELDS[ $type ] ?? [], true );
				}
				if ( 'gift' === $type && 'cheapest' !== $gift_mode ) {
					$use['free_qty']  = false;
					$use['is_cyclic'] = false;
				}
				$use['rules']      = 'step_discount' === $type || ( 'gift' === $type && 'cheapest' !== $gift_mode );
				$use['bxgy_rules'] = 'buy_x_get_y' === $type;
				foreach ( [ 'apply_product_ids', 'apply_category_ids' ] as $field ) {
					$use[ $field ] = in_array( $field, self::SCOPE[ $scope ] ?? [], true );
				}
				$use['exclusive'] = ! ( 'gift' === $type && 'cheapest' !== $gift_mode );
				return $use;
			}
			public static function variant_scope_in_use( string $type, string $scope ): bool {
				return 'free_shipping' === $type && in_array( $scope, [ 'products', 'mixed' ], true );
			}
		}
	}
}

namespace YangSheep\Ecommerce\Services\Credit {
	if ( ! class_exists( YSCreditRuleFields::class ) ) {
		final class YSCreditRuleFields { // phpcs:ignore
			public const EVENT_TYPES = [ 'register', 'first_purchase', 'birthday', 'birthday_fill' ];
		}
	}
	if ( ! class_exists( YSCreditCampaignFields::class ) ) {
		final class YSCreditCampaignFields { // phpcs:ignore
			public const BY_TYPE           = [ 'multiplier' => [ 'multiplier' ], 'bonus' => [ 'bonus_amount' ], 'fixed' => [ 'bonus_amount' ] ];
			public const PRIORITY_TRIGGERS = [ 'register', 'first_purchase', 'birthday_fill' ];
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	if ( ! class_exists( YSPriceHelper::class ) ) {
		final class YSPriceHelper { // phpcs:ignore
			/** @var int 新台幣不收小數。 */
			public static $places = 0;
			public static function input_decimals( ?string $currency = null ): int {
				return self::$places;
			}
		}
	}
}

namespace YangSheep\Ecommerce\Admin {
	if ( defined( 'YS_CARDS_NO_WP' ) ) {
		final class YSCouponAdmin { // phpcs:ignore
			/** YS CART 3.0.6 起有這一段：優惠券固定金額的小數太多就拒絕（這裡只看有沒有）。 */
			private static function fixed_discount_decimal_places(): int { // phpcs:ignore
				return 0;
			}
		}
	}
}

namespace YangSheep\Ecommerce\Services\Addon {
	if ( ! class_exists( YSAddonCampaignFields::class ) ) {
		final class YSAddonCampaignFields { // phpcs:ignore
			public const BY_TRIGGER = [ 'always' => [], 'amount' => [ 'trigger_amount' ], 'qty' => [ 'trigger_qty' ], 'product' => [ 'trigger_product_ids' ], 'category' => [ 'trigger_category_ids' ] ];
		}
	}
}
