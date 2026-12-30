<?php
/**
 * selftest-170-modules.php 用的替身（只在沒有 WordPress 時用）
 *
 * - 最少的 WordPress 函式：外掛清單、標頭、hook、跳脫、使用者。外掛資料夾是測試當場建的暫存夾，做完刪掉。
 * - YSFake170Db：資料表放在記憶體（MCP 設定、快取、YS CART 訂單與會員、模組的資料表）；寫入設定的次數記下來。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'add_filter' ) ) {
	define( 'YS_FAKE170_NO_WP', true );
	define( 'ARRAY_A', 'ARRAY_A' );
	define( 'ARRAY_N', 'ARRAY_N' );
	define( 'OBJECT', 'OBJECT' );
	define( 'DB_NAME', 'test' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'YS_MCP_VERSION', 'test' );
	define( 'YS_MCP_PLUGIN_URL', 'https://shop.example.test/wp-content/plugins/ys-mcp/' );
	define( 'YS_MCP_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
	define( 'WP_CONTENT_DIR', rtrim( str_replace( '\\', '/', sys_get_temp_dir() ), '/' ) . '/ys-mcp-170-' . getmypid() );
	define( 'WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins' );
	define( 'WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins' );
	mkdir( WP_PLUGIN_DIR, 0777, true );
	mkdir( WPMU_PLUGIN_DIR, 0777, true );
	register_shutdown_function(
		static function (): void {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( WP_CONTENT_DIR, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST ) as $item ) {
				$item->isDir() ? rmdir( (string) $item ) : unlink( (string) $item );
			}
			rmdir( WP_CONTENT_DIR );
		}
	);

	$GLOBALS['ys_fake170'] = [
		'user'      => 1,
		'caps'      => [ 1 => [ 'manage_options' ] ],
		'active'    => [],
		'actions'   => [ 'wp_loaded' => 1 ],
		'schedules' => [],
		'abilities' => [],
		'options'   => [],
	];
	$GLOBALS['wp_filter']         = [];
	$GLOBALS['wp_actions']        = [];
	$GLOBALS['wp_current_filter'] = [];

	// phpcs:disable
	class WP_Error {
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
	/** 跟 WordPress 一樣：callbacks 是「優先順序 => 一串 function、accepted_args」。 */
	class WP_Hook {
		public $callbacks = [];
	}
	class WP_User {
		public $ID           = 0;
		public $roles        = [];
		public $display_name = '';
		public $user_login   = '';
	}

	class WP_Ability {
		private $all;
		protected $execute_callback;
		public function __construct( string $name, array $meta = [], $callback = null ) {
			$this->all              = [ $name, $meta ];
			$this->execute_callback = $callback;
		}
		public function get_meta(): array {
			return $this->all[1];
		}
		public function get_name(): string {
			return $this->all[0];
		}
		public function get_meta_item( $key, $default = null ) {
			return $this->all[1][ $key ] ?? $default;
		}
	}
	/** 有這個類別、$GLOBALS['updraftplus'] 是物件＝UpdraftPlus 啟用中（測試自己放）。 */
	class UpdraftPlus {
	}
	/** 後台動作回應（WordPress 送完就結束；這裡丟出來給測試看）。 */
	class YSFake170Json extends \Exception {
		public $ok;
		public $data;
		public function __construct( bool $ok, $data ) {
			parent::__construct( (string) json_encode( $data, 320 ) );
			$this->ok   = $ok;
			$this->data = $data;
		}
	}

	function wp_send_json_success( $data = null, $status = 200 ): void {
		throw new YSFake170Json( true, $data );
	}
	function wp_send_json_error( $data = null, $status = 200 ): void {
		throw new YSFake170Json( false, $data );
	}
	function check_ajax_referer( $action, $arg = false, $stop = true ) {
		return 1;
	}
	function sanitize_textarea_field( $text ): string {
		return trim( strip_tags( (string) $text ) );
	}
	function disabled( $a, $b = true, $echo = true ): string {
		$out = (string) $a === (string) $b ? ' disabled="disabled"' : '';
		if ( $echo ) {
			echo $out;
		}
		return $out;
	}
	function wp_max_upload_size(): int {
		return 67108864;
	}
	/** 後台頁面替身：$GLOBALS['ys_fake170']['pages'] 是「網址裡有這段字 => 頁面」；送出去的請求記在 sent。 */
	class WP_Session_Tokens {
		public static function get_instance( $user ): self {
			return new self();
		}
		public function create( $expiration ): string {
			return 'token';
		}
		public function destroy( $token ): void {
		}
	}
	/** 沒有註冊任何區塊、版型。 */
	class WP_Block_Type_Registry {
		public static function get_instance(): self {
			return new self();
		}
		public function get_all_registered(): array {
			return [];
		}
		public function get_registered( $name ) {
			return null;
		}
	}
	class_alias( WP_Block_Type_Registry::class, 'WP_Block_Patterns_Registry' );
	/** YS CART 的訂單（3.0.6 的欄名），資料在 wp_ys_ec_orders。 */
	class YSFake170Order {
		public static function forget( $id ): void {
		}
		public static function find( $id ) {
			$row = $GLOBALS['wpdb']->rows['wp_ys_ec_orders'][ (string) $id ] ?? null;
			return null === $row ? null : (object) $row;
		}
	}
	class_alias( 'YSFake170Order', 'YangSheep\Ecommerce\Models\YSOrder' );
	define( 'SECURE_AUTH_COOKIE', 'sec' );
	define( 'AUTH_COOKIE', 'auth' );
	define( 'LOGGED_IN_COOKIE', 'in' );
	function wp_generate_auth_cookie( $user, $expiration, $scheme = 'auth', $token = '' ): string {
		return 'cookie';
	}
	function wp_generate_password( $length = 12, $special = true, $extra = false ): string {
		return substr( bin2hex( random_bytes( 32 ) ), 0, $length );
	}
	function wp_salt( $scheme = 'auth' ): string {
		return 'salt';
	}
	function wp_cache_delete( $key, $group = '' ): bool {
		return true;
	}
	function wp_remote_request( $url, $args = [] ) {
		$GLOBALS['ys_fake170']['sent'][] = [ $args['method'] ?? 'GET', $url ];
		foreach ( $GLOBALS['ys_fake170']['pages'] ?? [] as $part => $html ) {
			if ( false !== strpos( $url, $part ) ) {
				return [ 'code' => 200, 'body' => $html ];
			}
		}
		return [ 'code' => 404, 'body' => '' ];
	}
	function wp_remote_retrieve_header( $res, $name ): string {
		return '';
	}
	function wp_remote_retrieve_response_code( $res ): int {
		return $res['code'];
	}
	function wp_remote_retrieve_body( $res ): string {
		return $res['body'];
	}
	function is_serialized( $data ): bool {
		return is_string( $data ) && 1 === preg_match( '/^(?:[aOs]:\d+:|[bid]:)/', $data );
	}
	function maybe_serialize( $data ) {
		return is_array( $data ) ? serialize( $data ) : $data;
	}
	function is_wp_error( $x ): bool {
		return $x instanceof WP_Error;
	}
	function add_filter( $hook, $fn, $priority = 10, $args = 1 ): bool {
		$GLOBALS['wp_filter'][ $hook ] = $GLOBALS['wp_filter'][ $hook ] ?? new WP_Hook();
		$GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][] = [ 'function' => $fn, 'accepted_args' => $args ];
		ksort( $GLOBALS['wp_filter'][ $hook ]->callbacks );
		return true;
	}
	function add_action( $hook, $fn, $priority = 10, $args = 1 ): bool {
		return add_filter( $hook, $fn, $priority, $args );
	}
	function remove_all_filters( $hook ): bool {
		unset( $GLOBALS['wp_filter'][ $hook ] );
		return true;
	}
	function remove_filter( $hook, $fn, $priority = 10 ): bool {
		$all = isset( $GLOBALS['wp_filter'][ $hook ] ) ? ( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ?? [] ) : [];
		$now = array_filter( $all, static fn( array $one ): bool => $one['function'] !== $fn );
		if ( count( $now ) !== count( $all ) ) {
			$GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] = $now;
		}
		return count( $now ) !== count( $all );
	}
	function remove_action( $hook, $fn, $priority = 10 ): bool {
		return remove_filter( $hook, $fn, $priority );
	}
	function has_filter( $hook, $fn = false ): bool {
		return ! empty( $GLOBALS['wp_filter'][ $hook ]->callbacks );
	}
	function number_format_i18n( $n, $decimals = 0 ): string {
		return number_format( (float) $n, $decimals );
	}
	function get_post_types( $args = [], $output = 'names', $operator = 'and' ): array {
		return [];
	}
	function get_taxonomies( $args = [], $output = 'names', $operator = 'and' ): array {
		return [];
	}
	function get_registered_meta_keys( $type, $subtype = '' ): array {
		return [];
	}
	/** ACF 的欄位：$GLOBALS['ys_fake170']['acf']（欄位陣列，測試自己放）。讀寫值的函式沒有做，所以整體仍算「沒有 ACF」。 */
	function acf_get_field_groups( $screen = [] ): array {
		return [ [ 'title' => '商品資料' ] ];
	}
	function acf_get_fields( $group ): array {
		return $GLOBALS['ys_fake170']['acf'] ?? [];
	}
	/** 註冊過的工具：$GLOBALS['ys_fake170']['abilities']（名稱 => WP_Ability，測試自己放）。 */
	function wp_get_abilities(): array {
		return $GLOBALS['ys_fake170']['abilities'];
	}
	function wp_has_ability( $name ): bool {
		return isset( $GLOBALS['ys_fake170']['abilities'][ $name ] );
	}
	function wp_get_ability( $name ) {
		return $GLOBALS['ys_fake170']['abilities'][ $name ] ?? null;
	}
	function wp_using_ext_object_cache(): bool {
		return false;
	}
	function wp_doing_ajax(): bool {
		return false;
	}
	function apply_filters( $hook, $value, ...$more ) {
		foreach ( isset( $GLOBALS['wp_filter'][ $hook ] ) ? $GLOBALS['wp_filter'][ $hook ]->callbacks : [] as $all ) {
			foreach ( $all as $one ) {
				$value = ( $one['function'] )( $value, ...$more );
			}
		}
		return $value;
	}
	function do_action( $hook, ...$more ): void {
		foreach ( isset( $GLOBALS['wp_filter'][ $hook ] ) ? $GLOBALS['wp_filter'][ $hook ]->callbacks : [] as $all ) {
			foreach ( $all as $one ) {
				( $one['function'] )( ...$more );
			}
		}
	}
	function did_action( $hook ): int {
		return (int) ( $GLOBALS['ys_fake170']['actions'][ $hook ] ?? ( $GLOBALS['wp_actions'][ $hook ] ?? 0 ) );
	}
	function doing_action( $hook = null ): bool {
		return in_array( $hook, $GLOBALS['wp_current_filter'], true );
	}
	function wp_specialchars_decode( $text, $quotes = ENT_NOQUOTES ) {
		return htmlspecialchars_decode( (string) $text, ENT_QUOTES );
	}
	function esc_html( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
	function esc_attr( $text ): string {
		return esc_html( $text );
	}
	function esc_textarea( $text ): string {
		return esc_html( $text );
	}
	function esc_url( $url ): string {
		return esc_html( $url );
	}
	function esc_js( $text ): string {
		return addslashes( (string) $text );
	}
	function selected( $a, $b = true, $echo = true ): string {
		$out = (string) $a === (string) $b ? ' selected="selected"' : '';
		if ( $echo ) {
			echo $out;
		}
		return $out;
	}
	function checked( $a, $b = true, $echo = true ): string {
		$out = (string) $a === (string) $b ? ' checked="checked"' : '';
		if ( $echo ) {
			echo $out;
		}
		return $out;
	}
	function wp_json_encode( $data, $flags = 0, $depth = 512 ) {
		return json_encode( $data, $flags, $depth );
	}
	function wp_unslash( $value ) {
		return $value;
	}
	function absint( $n ): int {
		return abs( (int) $n );
	}
	function sanitize_key( $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
	function sanitize_text_field( $text ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', strip_tags( (string) $text ) ) );
	}
	function wp_strip_all_tags( $text ): string {
		return trim( strip_tags( (string) $text ) );
	}
	function wp_parse_url( $url, $part = -1 ) {
		return parse_url( (string) $url, $part );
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
	function untrailingslashit( $text ): string {
		return rtrim( (string) $text, '/\\' );
	}
	function trailingslashit( $text ): string {
		return untrailingslashit( $text ) . '/';
	}
	function get_bloginfo( $show = '' ): string {
		return '測試商店';
	}
	function is_ssl(): bool {
		return true;
	}
	function add_query_arg( $args, $url = '' ): string {
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( (array) $args );
	}
	function wp_date( $format, $ts = null ): string {
		return gmdate( $format, $ts ?? time() );
	}
	function current_time( $type ): string {
		return gmdate( 'mysql' === $type ? 'Y-m-d H:i:s' : $type );
	}
	function size_format( $bytes ): string {
		return $bytes . ' B';
	}
	function is_multisite(): bool {
		return false;
	}
	function get_current_blog_id(): int {
		return 1;
	}
	function get_current_user_id(): int {
		return (int) $GLOBALS['ys_fake170']['user'];
	}
	function user_can( $user, $cap ): bool {
		return in_array( $cap, $GLOBALS['ys_fake170']['caps'][ (int) ( is_object( $user ) ? $user->ID : $user ) ] ?? [], true );
	}
	function current_user_can( $cap ): bool {
		return user_can( get_current_user_id(), $cap );
	}
	function get_userdata( $id ) {
		if ( ! in_array( (int) $id, [ 1, 2 ], true ) ) {
			return false;
		}
		$user               = new WP_User();
		$user->ID           = (int) $id;
		$user->roles        = [ 1 === (int) $id ? 'administrator' : 'editor' ];
		$user->display_name = 1 === (int) $id ? '管理員' : '編輯';
		$user->user_login   = 'user' . $id;
		return $user;
	}
	/** 網站設定：值在 $GLOBALS['ys_fake170']['options']，wp_options 只放查詢要的欄位。 */
	function get_option( $name, $default = false ) {
		return 'active_plugins' === $name ? apply_filters( 'option_active_plugins', $GLOBALS['ys_fake170']['active'] ) : ( $GLOBALS['ys_fake170']['options'][ $name ] ?? $default );
	}
	function add_option( $name, $value = '', $old = '', $autoload = null ): bool {
		$GLOBALS['ys_fake170']['options'][ $name ]           = $value;
		$GLOBALS['wpdb']->rows['wp_options'][ $name ] = [ 'option_name' => $name, 'bytes' => '20', 'autoload' => 'off' ];
		return true;
	}
	function delete_option( $name ): bool {
		unset( $GLOBALS['ys_fake170']['options'][ $name ], $GLOBALS['wpdb']->rows['wp_options'][ $name ] );
		return true;
	}
	function get_site_transient( $name ) {
		return false;
	}
	function get_registered_settings(): array {
		return $GLOBALS['ys_fake170']['settings'] ?? [];
	}
	function is_plugin_active( $basename ): bool {
		return in_array( $basename, $GLOBALS['ys_fake170']['active'], true );
	}
	function get_file_data( $file, $headers ): array {
		$text = (string) file_get_contents( $file );
		$out  = [];
		foreach ( $headers as $key => $name ) {
			$out[ $key ] = 1 === preg_match( '/^[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':(.*)$/mi', $text, $m ) ? trim( $m[1] ) : '';
		}
		return $out;
	}
	function get_plugins(): array {
		$out = [];
		foreach ( array_merge( glob( WP_PLUGIN_DIR . '/*.php' ), glob( WP_PLUGIN_DIR . '/*/*.php' ) ) as $file ) {
			$head = get_file_data( $file, [ 'Name' => 'Plugin Name', 'TextDomain' => 'Text Domain', 'Version' => 'Version' ] );
			if ( '' !== $head['Name'] ) {
				$out[ substr( str_replace( '\\', '/', $file ), strlen( WP_PLUGIN_DIR ) + 1 ) ] = $head;
			}
		}
		return $out;
	}
	function get_stylesheet(): string {
		return 'plaintheme';
	}
	function get_template(): string {
		return 'plaintheme';
	}
	function get_stylesheet_directory(): string {
		return WP_CONTENT_DIR . '/themes/plaintheme';
	}
	/** 沒有佈景：模組偵測略過佈景那一段。 */
	function wp_get_theme() {
		return new class() {
			public function exists(): bool {
				return false;
			}
		};
	}
	// phpcs:enable

	/** 資料庫替身。 */
	final class YSFake170Db { // phpcs:ignore

		/** @var string */
		public $prefix = 'wp_';
		/** @var string */
		public $base_prefix = 'wp_';
		/** @var string */
		public $options = 'wp_options';
		/** @var string */
		public $last_error = '';
		/** @var array<string, array<string, mixed>> 資料表（全名）=> 鍵 => 列。 */
		public $rows = [];
		/** @var array<string, array<string, string>> 模組的資料表（全名）=> 欄位 => 註解。 */
		public $made = [];
		/** @var array<string, int> 寫入設定的次數（設定鍵 => 次數）。 */
		public $writes = [];
		/** @var string 查到這段文字就失敗；用 ! 開頭的話，碰到就丟出例外。 */
		public $broken = '';

		public function suppress_errors( $on = true ): bool {
			return false;
		}
		public function esc_like( $text ): string {
			return addcslashes( (string) $text, '_%\\' );
		}
		public function prepare( $sql, ...$args ) {
			$args = 1 === count( $args ) && is_array( $args[0] ) ? array_values( $args[0] ) : $args;
			$at   = 0;
			return preg_replace_callback(
				'/%([sd])/',
				static function ( array $m ) use ( $args, &$at ): string {
					$value = $args[ $at++ ] ?? '';
					return 'd' === $m[1] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
				},
				(string) $sql
			);
		}
		public function tables( $scope = 'all', $prefix = true ): array {
			return [ 'posts', 'postmeta', 'options', 'users', 'usermeta', 'comments', 'commentmeta', 'terms', 'termmeta', 'links' ];
		}
		public function replace( $table, $data, $format = null ) {
			$this->last_error = '';
			if ( '' !== $this->broken && false !== strpos( 'REPLACE ' . $table, $this->broken ) ) {
				$this->last_error = 'Lost connection';
				return false;
			}
			$key                            = (string) reset( $data );
			$this->rows[ $table ][ $key ]   = $data;
			$this->writes[ $key ]           = ( $this->writes[ $key ] ?? 0 ) + 1;
			return 1;
		}
		public function delete( $table, $where, $format = null ) {
			unset( $this->rows[ $table ][ (string) reset( $where ) ] );
			return 1;
		}
		public function get_col( $sql = null, $x = 0 ): array {
			return array_map( static fn( array $row ) => array_values( $row )[ $x ] ?? null, (array) $this->get_results( $sql ) );
		}
		public function get_var( $sql = null, $x = 0, $y = 0 ) {
			$row = ( (array) $this->get_results( $sql ) )[0] ?? null;
			return is_array( $row ) ? array_values( $row )[0] : null;
		}
		public function get_row( $sql = null, $output = 'OBJECT', $y = 0 ) {
			$row = ( (array) $this->get_results( $sql ) )[0] ?? null;
			return null === $row || 'OBJECT' !== $output ? $row : (object) $row;
		}
		public function get_results( $sql = null, $output = 'OBJECT' ) {
			$sql              = (string) $sql;
			$this->last_error = '';
			if ( '!' === ( $this->broken[0] ?? '' ) && false !== strpos( $sql, substr( $this->broken, 1 ) ) ) {
				throw new \RuntimeException( '資料庫斷線' );
			}
			if ( '' !== $this->broken && false !== strpos( $sql, $this->broken ) ) {
				$this->last_error = 'Lost connection';
				return null;
			}
			if ( 1 === preg_match( '/^SELECT (GET|RELEASE)_LOCK/', $sql ) ) {
				return [ [ 'got' => '1' ] ];
			}
			if ( 0 === strpos( $sql, 'SELECT CONNECTION_ID()' ) ) {
				return [ array_fill( 0, 1 + substr_count( $sql, 'IS_USED_LOCK(' ), '9' ) ];
			}
			if ( 1 === preg_match( "/^SHOW TABLES LIKE '(.*)'$/s", $sql, $m ) ) {
				$like = stripslashes( stripslashes( $m[1] ) );
				$all  = array_merge( array_keys( $this->made ), array_keys( $this->rows ) );
				$hit  = '%' === substr( $like, -1 ) ? array_filter( $all, static fn( string $t ): bool => 0 === strpos( $t, substr( $like, 0, -1 ) ) ) : array_intersect( $all, [ $like ] );
				sort( $hit );
				return array_map( static fn( string $t ): array => [ 't' => $t ], array_values( $hit ) );
			}
			if ( 1 === preg_match( '/^SHOW (?:FULL )?COLUMNS FROM `(\w+)`$/', $sql, $m ) ) {
				$out = [];
				foreach ( $this->made[ $m[1] ] ?? [] as $name => $comment ) {
					$out[] = [ 'Field' => $name, 'Type' => 'id' === $name ? 'bigint(20)' : 'varchar(200)', 'Null' => 'NO', 'Key' => '', 'Default' => null, 'Extra' => '', 'Comment' => $comment ];
				}
				return $out;
			}
			if ( 1 === preg_match( '/FROM `?(\w+)`?/', $sql, $m ) ) {
				$rows = array_values( $this->rows[ $m[1] ] ?? [] );
				if ( 1 === preg_match( "/WHERE (\w+) = '?([^']*)'?/", $sql, $w ) ) {
					$rows = array_values( array_filter( $rows, static fn( array $row ): bool => (string) ( $row[ $w[1] ] ?? '' ) === $w[2] ) );
				}
				if ( false !== strpos( $sql, 'COUNT(*)' ) ) {
					return [ [ 'n' => (string) count( $rows ) ] ];
				}
				if ( 1 === preg_match( '/^SELECT setting_value /', $sql ) ) {
					return array_map( static fn( array $row ): array => [ 'setting_value' => $row['setting_value'] ], $rows );
				}
				return $rows;
			}
			return [];
		}
		/** 只認「UPDATE 表 SET 欄 = '值', … WHERE id = N [AND 欄 IN ('值', …)]」。 */
		public function query( $sql ) {
			$this->last_error = '';
			if ( 1 !== preg_match( '/^UPDATE (\w+) SET (.*) WHERE id = (\d+)(?: AND (\w+) IN \((.*)\))?$/s', (string) $sql, $m ) || ! isset( $this->rows[ $m[1] ][ $m[3] ] ) ) {
				return 0;
			}
			$row = &$this->rows[ $m[1] ][ $m[3] ];
			if ( isset( $m[4] ) && ! in_array( (string) $row[ $m[4] ], array_map( static fn( string $v ): string => trim( $v, " '" ), explode( ',', $m[5] ) ), true ) ) {
				return 0;
			}
			preg_match_all( "/(\w+) = '((?:[^'\\\\]|\\\\.)*)'/s", $m[2], $set, PREG_SET_ORDER );
			foreach ( $set as $one ) {
				$row[ $one[1] ] = stripslashes( $one[2] );
			}
			return 1;
		}
	}

	$GLOBALS['wpdb'] = new YSFake170Db();
}
