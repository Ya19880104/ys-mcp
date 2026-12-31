<?php
/**
 * core：受控 REST 通道（rest-routes-list、rest-request；v0.2）
 *
 * rest-request 用 rest_do_request 在站內呼叫 REST 路由，身分是代理的綁定帳號（路由自己的 permission_callback 照常跑）。
 * 預設全拒：代理除了被授權 rest-request 這個工具，還要被授權「方法類別＋路由前綴」（後台代理頁或 wp ys-mcp route-grant）。
 * 這一次的風險與模式由動態政策算出（GET＝read、POST／PUT／PATCH＝write、DELETE＝destructive；模式照最長的那個路由授權）。
 * 封鎖清單見 YSRestRoutes。分派期間清空 Authorization 與 X-YS-MCP-Key 標頭，掛 rest_request_before_callbacks 確認
 * 實際分派的 handler 就是授權檢查時的那一個。回應先遮蔽秘密、超過 100 KB 就截。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Security\YSReadOnlyGuard;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSRestTools {

	/** 回應上限（位元組，JSON）。 */
	public const MAX_RESPONSE_BYTES = 102400;

	/** 集合型 GET 沒給 per_page 時的預設。 */
	public const DEFAULT_PER_PAGE = 10;

	/** 不轉送的參數（由 REST 伺服器解讀的控制參數）。 */
	private const DROP_PARAMS = [ '_embed', '_envelope', '_jsonp', '_method', '_wpnonce', '_locale' ];

	/** 分派期間清空的伺服器變數（目標路由讀不到代理金鑰）。 */
	private const HIDDEN_SERVER_KEYS = [ 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_YS_MCP_KEY', 'PHP_AUTH_USER', 'PHP_AUTH_PW' ];

	/**
	 * 0.3.0-beta.12：WordPress 核心控制器確定是純文字的參數（不看危險網址；HTML、事件屬性照查；其他參數第 1 層不管鍵名都看）。
	 * 依據（WordPress 7.1）：這些欄位沒有區塊綁定來源（core/post-meta 只綁 meta、core/post-data 只有 date／modified／link、
	 * core/term-data 是分類項目），核心也不把它們當網址輸出：媒體 alt_text 進 alt 屬性（esc_attr）；留言作者名稱與內容
	 * （comment_author 濾鏡有 esc_html、內容走 comment_text 濾鏡）；選單項目的 attr_title（title 屬性，esc_attr）、description。
	 * 只列 REST 通道寫得到的控制器：/wp/v2/settings 全部方法封鎖、/wp/v2/users 只准 GET（YSRestRoutes），不列。
	 * 分類項目（WP_REST_Terms_Controller）的 name、description 刻意不列：core/term-data 綁定會把 esc_html 後的名稱放進
	 * core/button 的 url（esc_html 不處理 javascript:）。
	 */
	private const REST_TEXT_FIELDS = [
		'WP_REST_Attachments_Controller' => [ 'alt_text' ],
		'WP_REST_Comments_Controller'    => [ 'author_name', 'content' ],
		'WP_REST_Menu_Items_Controller'  => [ 'attr_title', 'description' ],
	];

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$cat = 'ys-mcp-core-rest';
		return [
			'rest-routes-list' => [
				'label'        => '列出可用的 REST 路由',
				'description'  => '列出這個代理被授權的 REST 路由（方法類別、路由前綴、模式）。給 route（樣板，例：/wp/v2/posts/{id}）回傳那條路由各方法的參數說明。scope=all 列出網站全部路由與能不能授權（綁定帳號要有 manage_options）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'read',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'scope'     => [ 'type' => 'string', 'enum' => [ 'granted', 'all' ], 'default' => 'granted' ],
						'namespace' => [ 'type' => 'string', 'maxLength' => 100, 'description' => '只列這個 namespace（例：/wp/v2）。' ],
						'search'    => [ 'type' => 'string', 'maxLength' => 100 ],
						'route'     => [ 'type' => 'string', 'maxLength' => 300, 'description' => '路由樣板；給了就回參數說明。' ],
						'page'      => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_routes' ],
				'permission'   => [ self::class, 'can_list' ],
			],
			'rest-request'     => [
				'label'        => '呼叫 REST 路由',
				'description'  => '以綁定帳號身分在站內呼叫一條 REST 路由（例：GET /wp/v2/posts、POST /wp/v2/pages/12）。路由要先被管理員授權（rest-routes-list 看得到）；GET 是讀、POST／PUT／PATCH 是寫、DELETE 是刪除（預設要核准）。GET／DELETE 的 params 當查詢參數，其他當 JSON 本文。集合沒給 per_page 時一次 10 筆；回應超過 100 KB 會截短，用 fields（_fields）只取需要的欄位。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'read',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'method' => [ 'type' => 'string', 'enum' => [ 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ] ],
						'path'   => [ 'type' => 'string', 'minLength' => 2, 'maxLength' => 500, 'pattern' => '^/', 'description' => '實際路徑（不含 /wp-json 與查詢字串），例：/wp/v2/posts/12。' ],
						'params' => [ 'type' => 'object', 'description' => '參數（GET／DELETE 當查詢參數，其他當 JSON 本文）。' ],
						'fields' => [ 'type' => 'string', 'maxLength' => 500, 'description' => '只回這些欄位（逗號分隔，等於 _fields）。' ],
					],
					'required'             => [ 'method', 'path' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'request' ],
				'permission'   => static fn() => YSPermission::cap( 'read', '呼叫 REST 路由' ),
				'validate'     => [ self::class, 'validate' ],
				'preview'      => [ self::class, 'preview' ],
				'policy'       => [ self::class, 'policy' ],
			],
		];
	}

	/**
	 * rest-routes-list 的權限：scope=all 要 manage_options。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_list( $input = null ) {
		if ( 'all' === YSPostTools::str_arg( $input, 'scope', 'granted' ) ) {
			return YSPermission::cap( 'manage_options', '列出網站全部 REST 路由' );
		}
		return YSPermission::cap( 'read', '列出 REST 路由' );
	}

	/* ───────────── 列 ───────────── */

	/**
	 * rest-routes-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_routes( $input = null ) {
		$scope  = YSPostTools::str_arg( $input, 'scope', 'granted' );
		$route  = YSPostTools::str_arg( $input, 'route' );
		$grants = YSRequestContext::route_grants();
		if ( '' !== $route ) {
			$described = YSRestRoutes::describe( $route );
			if ( null === $described ) {
				return new \WP_Error( 'ys_mcp_route_unknown', '網站沒有這個路由樣板：' . mb_substr( $route, 0, 120 ) . '（用 rest-routes-list 看樣板寫法）。' );
			}
			$allowed = [];
			foreach ( YSRestRoutes::CATEGORIES as $category ) {
				$match              = YSRestRoutes::match_grant( $grants, $category, $route );
				$blocked            = YSRestRoutes::blocked( $route, $category );
				$allowed[ $category ] = '' !== $blocked ? 'blocked' : ( null === $match ? 'not_granted' : $match[1] );
			}
			if ( 'all' !== $scope && [] === array_filter( $allowed, static fn( $v ) => in_array( $v, [ 'auto', 'approval' ], true ) ) ) {
				return new \WP_Error( 'ys_mcp_route_not_granted', '這個代理沒有被授權 ' . $route . '（請管理員到代理頁的「REST 路由授權」授權）。' );
			}
			return $described + [ 'access' => $allowed ];
		}

		$namespace = YSPostTools::str_arg( $input, 'namespace' );
		$search    = strtolower( YSPostTools::str_arg( $input, 'search' ) );
		$page      = max( 1, YSPermission::int_arg( $input, 'page' ) ?: 1 );
		$per_page  = 200;
		$rows      = [];
		foreach ( YSRestRoutes::table() as $entry ) {
			if ( '' !== $namespace && ! YSRestRoutes::covers( '/' . trim( $namespace, '/' ), $entry['template'] ) ) {
				continue;
			}
			if ( '' !== $search && false === strpos( strtolower( $entry['template'] ), $search ) ) {
				continue;
			}
			$access = [];
			foreach ( YSRestRoutes::CATEGORIES as $category ) {
				$has = false;
				foreach ( $entry['methods'] as $method ) {
					if ( YSRestRoutes::category( $method ) === $category ) {
						$has = true;
						break;
					}
				}
				if ( ! $has ) {
					continue;
				}
				$blocked = YSRestRoutes::blocked( $entry['template'], $category );
				$match   = YSRestRoutes::match_grant( $grants, $category, $entry['template'] );
				if ( '' !== $blocked ) {
					$access[ $category ] = 'blocked';
				} else {
					$access[ $category ] = null === $match ? 'not_granted' : $match[1];
				}
			}
			$granted = array_filter( $access, static fn( $v ) => in_array( $v, [ 'auto', 'approval' ], true ) );
			if ( 'all' !== $scope && [] === $granted ) {
				continue;
			}
			$rows[] = [
				'route'     => $entry['template'],
				'namespace' => $entry['namespace'],
				'access'    => 'all' === $scope ? $access : $granted,
			];
		}
		$total = count( $rows );
		$grant_list = [];
		foreach ( $grants as $key => $mode ) {
			$grant_list[] = [
				'grant' => (string) $key,
				'mode'  => (string) $mode,
			];
		}
		return [
			'scope'  => $scope,
			'grants' => $grant_list,
			'total'  => $total,
			'page'   => $page,
			'pages'  => (int) max( 1, ceil( $total / $per_page ) ),
			'routes' => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'hint'   => [] === $grants ? '這個代理還沒有任何 REST 路由授權；請管理員到 YS MCP 代理頁的「REST 路由授權」授權需要的路由。' : '用 route 參數看某條路由的參數說明。',
		];
	}

	/* ───────────── 呼叫 ───────────── */

	/**
	 * 檢查並解析一次呼叫：路徑格式、路由存在、沒被封鎖、有授權。
	 *
	 * @param mixed $input       輸入。
	 * @param bool  $check_grant 是否檢查授權。
	 * @return array{method: string, category: string, path: string, pattern: string, template: string, handler: array<string, mixed>, grant: string, mode: string}|\WP_Error
	 */
	public static function plan( $input, bool $check_grant = true ) {
		$method   = strtoupper( YSPostTools::str_arg( $input, 'method' ) );
		$category = YSRestRoutes::category( $method );
		if ( '' === $category ) {
			return new \WP_Error( 'ys_mcp_rest_bad_method', '方法只能是 GET、POST、PUT、PATCH、DELETE。' );
		}
		$path = YSPostTools::str_arg( $input, 'path' );
		if ( ! self::path_ok( $path ) ) {
			return new \WP_Error( 'ys_mcp_rest_bad_path', '路徑格式不對：要 / 開頭、不含 /wp-json、查詢字串（?）、#、..、反斜線或空白，例：/wp/v2/posts/12。' );
		}
		$path   = '/' . ltrim( untrailingslashit( $path ), '/' );
		$reason = YSRestRoutes::blocked( $path, $category );
		if ( '' !== $reason ) {
			return new \WP_Error( 'ys_mcp_rest_blocked', $method . ' ' . $path . ' 不能透過 YS MCP 呼叫：' . $reason );
		}
		$resolved = YSRestRoutes::resolve( $method, $path );
		if ( null === $resolved ) {
			return new \WP_Error( 'ys_mcp_rest_no_route', '網站沒有 ' . $method . ' ' . $path . ' 這條路由（或它不接受這個方法）。' );
		}
		$reason = YSRestRoutes::blocked( $resolved['template'], $category );
		if ( '' !== $reason ) {
			return new \WP_Error( 'ys_mcp_rest_blocked', $method . ' ' . $resolved['template'] . ' 不能透過 YS MCP 呼叫：' . $reason );
		}
		$grant = '';
		$mode  = YSAbilityPolicy::MODE_APPROVAL;
		if ( $check_grant ) {
			$match = YSRestRoutes::match_grant( YSRequestContext::route_grants(), $category, $resolved['template'] );
			if ( null === $match ) {
				return new \WP_Error( 'ys_mcp_rest_not_granted', '這個代理沒有被授權 ' . $category . ' ' . $resolved['template'] . '（請管理員到代理頁的「REST 路由授權」授權；用 rest-routes-list 看已授權的路由）。' );
			}
			$grant = $match[0];
			$mode  = YSAbilityPolicy::MODE_AUTO === $match[1] ? YSAbilityPolicy::MODE_AUTO : YSAbilityPolicy::MODE_APPROVAL;
		}
		return [
			'method'   => $method,
			'category' => $category,
			'path'     => $path,
			'pattern'  => $resolved['pattern'],
			'template' => $resolved['template'],
			'handler'  => $resolved['handler'],
			'grant'    => $grant,
			'mode'     => $mode,
		];
	}

	/**
	 * 路徑格式。
	 *
	 * @param string $path 路徑。
	 */
	public static function path_ok( string $path ): bool {
		if ( '' === $path || '/' !== $path[0] || strlen( $path ) > 500 ) {
			return false;
		}
		if ( preg_match( '#[\s?\#\\\\\x00-\x1f\x7f]#', $path ) || false !== strpos( $path, '..' ) ) {
			return false;
		}
		if ( 0 === stripos( ltrim( $path, '/' ), 'wp-json' ) ) {
			return false;
		}
		return 1 === preg_match( '#^/[A-Za-z0-9._~%:@!$&\'()*+,;=/-]+$#', $path );
	}

	/**
	 * 風險：方法類別對應。
	 *
	 * @param string $category 方法類別。
	 */
	public static function risk_for( string $category ): string {
		if ( 'GET' === $category ) {
			return YSAbilityPolicy::RISK_READ;
		}
		return 'POST' === $category ? YSAbilityPolicy::RISK_WRITE : YSAbilityPolicy::RISK_DESTRUCTIVE;
	}

	/**
	 * 動態政策（ys_dynamic_policy）：這一次的風險與模式。
	 *
	 * @param mixed $input 輸入。
	 * @return array{risk: string, mode: string}|\WP_Error
	 */
	public static function policy( $input = null ) {
		$plan = self::plan( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		return [
			'risk' => self::risk_for( $plan['category'] ),
			'mode' => $plan['mode'],
		];
	}

	/**
	 * 核准前驗證：路徑、路由、封鎖、參數格式（授權在動態政策檢查）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$plan = self::plan( $input, false );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( is_array( $input ) && isset( $input['params'] ) && ! is_array( $input['params'] ) ) {
			return new \WP_Error( 'ys_mcp_rest_bad_params', 'params 要是物件。' );
		}
		if ( is_array( $input ) && isset( $input['params'] ) && YSSecretMasker::holds_mask( $input['params'] ) ) {
			return new \WP_Error( 'ys_mcp_masked_value', 'params 裡有遮蔽字串（[ys-mcp-masked…]），不能送出。' );
		}
		$conflict = self::param_conflict( $plan, self::params( $input ) );
		if ( is_wp_error( $conflict ) ) {
			return $conflict;
		}
		// 1.4.0：本外掛自己的 meta（_ys_mcp_ 開頭，例：匯入的半成品標記、匯入鍵）不能從 REST 通道寫。
		$internal = 'GET' === $plan['method'] ? '' : self::internal_meta( self::params( $input ) );
		if ( self::TOO_DEEP === $internal ) {
			return new \WP_Error( 'ys_mcp_rest_too_deep', 'params 巢狀超過 10 層，看不完裡面有沒有不能從這裡寫的 meta 鍵，不收。請把資料攤平一點再送。' );
		}
		if ( '' !== $internal ) {
			return new \WP_Error( 'ys_mcp_rest_internal_meta', 'params 裡有 YS MCP 內部用的 meta 鍵（' . $internal . '，_ys_mcp_ 開頭），不能透過 rest-request 寫。' );
		}
		// 1.4.0 審查 E10：Elementor 自己的 meta（_elementor_data、_elementor_page_settings…）不收，同 post-meta-update（任何深度、不分大小寫）。
		$builder = 'GET' === $plan['method'] ? '' : self::internal_meta( self::params( $input ), 0, '_elementor_' );
		if ( '' !== $builder ) {
			return YSPostMetaTools::builder_meta_error( $builder ) ?? new \WP_Error( 'ys_mcp_meta_builder_owned', 'params 裡有 Elementor 自己的 meta（' . $builder . '），不能透過 rest-request 寫。' );
		}
		$blocks = self::content_check( $plan, self::params( $input ) );
		return is_wp_error( $blocks ) ? $blocks : true;
	}

	/** internal_meta() 的回傳值：巢狀超過 10 層、看不完（拒收）。 */
	public const TOO_DEEP = '(too deep)';

	/**
	 * 1.4.0：參數裡有沒有本外掛內部用的 meta 鍵（_ys_mcp_ 開頭）。鍵名先正規化再比（meta_key_hits()：資料庫比對 meta_key
	 * 不分大小寫、不分全形半形與重音、忽略零寬與控制字元、也不看結尾空白）。看任何深度（批次的 create／update／requests[].body）的
	 * meta（鍵＝meta key）、meta_data（每項的 key）與 meta_key；巢狀超過 10 層看不完，回 TOO_DEEP（拒收，不放行）。
	 * 1.4.0 審查 E10：前綴可以換（_elementor_：Elementor 自己的 meta 也不能從 REST 通道寫）。
	 *
	 * @param array<mixed> $params 參數。
	 * @param int          $depth  第幾層。
	 * @param string       $prefix 要找的前綴（小寫）。
	 * @return string 第一個找到的鍵；TOO_DEEP＝太深看不完；空字串＝沒有。
	 */
	public static function internal_meta( array $params, int $depth = 0, string $prefix = '_ys_mcp_' ): string {
		if ( $depth > 10 ) {
			return self::TOO_DEEP;
		}
		$bad = static fn( $key ): bool => is_string( $key ) && self::meta_key_hits( $key, $prefix );
		foreach ( $params as $key => $value ) {
			$key = strtolower( (string) $key );
			if ( 'meta' === $key && is_array( $value ) ) {
				foreach ( array_keys( $value ) as $mk ) {
					if ( $bad( (string) $mk ) ) {
						return (string) $mk;
					}
				}
			}
			if ( 'meta_data' === $key && is_array( $value ) ) {
				foreach ( $value as $item ) {
					if ( is_array( $item ) && $bad( $item['key'] ?? null ) ) {
						return (string) $item['key'];
					}
				}
			}
			if ( 'meta_key' === $key && $bad( $value ) ) {
				return (string) $value;
			}
			if ( is_array( $value ) ) {
				$found = self::internal_meta( $value, $depth + 1, $prefix );
				if ( '' !== $found ) {
					return $found;
				}
			}
		}
		return '';
	}

	/**
	 * 1.4.0 複審：meta 鍵名在資料庫比對時會不會等於 $prefix 開頭的鍵（寧嚴）。
	 * 資料庫（utf8mb4_unicode_ci、unicode_520_ci、0900_ai_ci）比對 meta_key 時不分大小寫、全形半形與重音，圈字、數學字母等相容字元
	 * 當成一般字母，零寬與控制字元當成沒有，結尾空白不算；寫 meta 時用的是這種比對（update_metadata 先查有沒有這個鍵再改值），
	 * 變形的鍵名會改到正式鍵名那一筆。所以先正規化再比前綴：拿掉不合法的 UTF-8 → NFKC（有 intl 時）→ 全形英數符號與全形空白轉半形
	 * （沒有 intl 也做）→ remove_accents → 拿掉控制字元、格式字元（零寬）與附加符號 → 小寫 → 去前後空白。
	 * 正規化之後還有非 ASCII 字元的（沒有 intl、或正規化沒處理到的字）也算：去掉非 ASCII 後含前綴的每個字（ys 與 mcp；elementor），
	 * 或開頭是前綴少一兩個字（那一兩個字可能就是被換掉的）。
	 *
	 * @param string    $key    meta 鍵。
	 * @param string    $prefix 前綴（例 _ys_mcp_、_elementor_）。
	 * @param bool|null $intl   測具用：false＝當成沒有 intl。
	 */
	public static function meta_key_hits( string $key, string $prefix = '_ys_mcp_', ?bool $intl = null ): bool {
		$prefix = strtolower( $prefix );
		if ( '' === $prefix ) {
			return false;
		}
		$k = $key;
		if ( ! mb_check_encoding( $k, 'UTF-8' ) ) {
			// 資料庫寫入時會拿掉不合法的位元組，這裡也拿掉。
			$sub = mb_substitute_character();
			mb_substitute_character( 'none' );
			$k = (string) mb_convert_encoding( $k, 'UTF-8', 'UTF-8' );
			mb_substitute_character( $sub );
		}
		if ( false !== $intl && class_exists( '\Normalizer' ) ) {
			$n = \Normalizer::normalize( $k, \Normalizer::FORM_KC );
			$k = is_string( $n ) ? $n : $k;
		}
		$k = (string) preg_replace_callback( '/[\x{FF01}-\x{FF5E}]/u', static fn( array $m ): string => chr( mb_ord( $m[0], 'UTF-8' ) - 0xFEE0 ), $k );
		$k = str_replace( "\u{3000}", ' ', $k );
		if ( function_exists( 'remove_accents' ) ) {
			$k = remove_accents( $k );
		}
		$k = trim( strtolower( (string) preg_replace( '/[\x00-\x1F\x7F]|[\p{Cf}\p{Mn}\p{Me}]/u', '', $k ) ) );
		if ( 0 === strpos( $k, $prefix ) ) {
			return true;
		}
		if ( ! preg_match( '/[^\x00-\x7F]/', $k ) ) {
			return false;
		}
		$ascii = (string) preg_replace( '/[^\x00-\x7F]/u', '', $k );
		$words = array_filter( explode( '_', trim( $prefix, '_' ) ), 'strlen' );
		if ( [] !== $words && [] === array_filter( $words, static fn( string $w ): bool => false === strpos( $ascii, $w ) ) ) {
			return true;
		}
		foreach ( self::prefix_variants( $prefix ) as $v ) {
			if ( 0 === strpos( $ascii, $v ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 前綴少一個或兩個字的各種寫法（meta_key_hits() 用；短於 4 字的不算，太短會誤擋）。
	 *
	 * @param string $prefix 前綴。
	 * @return string[]
	 */
	private static function prefix_variants( string $prefix ): array {
		static $cache = [];
		if ( isset( $cache[ $prefix ] ) ) {
			return $cache[ $prefix ];
		}
		$out = [];
		$len = strlen( $prefix );
		for ( $i = 0; $i < $len; $i++ ) {
			$one         = substr( $prefix, 0, $i ) . substr( $prefix, $i + 1 );
			$out[ $one ] = true;
			for ( $j = $i; $j < $len - 1; $j++ ) {
				$out[ substr( $one, 0, $j ) . substr( $one, $j + 1 ) ] = true;
			}
		}
		$cache[ $prefix ] = array_values( array_filter( array_keys( $out ), static fn( string $v ): bool => strlen( $v ) >= 4 ) );
		return $cache[ $prefix ];
	}

	/**
	 * 0.3.0-beta.10：路徑裡的參數（路由正則的具名群組，例 /wp/v2/posts/(?P<id>[\d]+) 的 id）。
	 *
	 * @param array<string, mixed> $plan plan()。
	 * @return array<string, string>
	 */
	public static function url_params( array $plan ): array {
		$pattern = (string) ( $plan['pattern'] ?? '' );
		if ( '' === $pattern || ! preg_match( '@^' . $pattern . '$@i', (string) $plan['path'], $m ) ) {
			return [];
		}
		$out = [];
		foreach ( $m as $key => $value ) {
			if ( is_string( $key ) ) {
				$out[ $key ] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * 0.3.0-beta.10：params 跟路徑參數同名但值不同就拒收。
	 *
	 * WP_REST_Request::get_param() 的優先順序是 JSON 內文、POST、GET、路徑、預設值：params 裡的 id 會蓋過路徑裡的 id，
	 * 實際改到的對象跟路徑（授權、核准單、跟舊內容比對看的）不同。同值照收。
	 *
	 * @param array<string, mixed> $plan   plan()。
	 * @param array<string, mixed> $params 參數。
	 * @return true|\WP_Error
	 */
	public static function param_conflict( array $plan, array $params ) {
		foreach ( self::url_params( $plan ) as $key => $value ) {
			if ( ! array_key_exists( $key, $params ) ) {
				continue;
			}
			$given = $params[ $key ];
			if ( is_scalar( $given ) && ! is_bool( $given ) && (string) $given === $value ) {
				continue;
			}
			return new \WP_Error(
				'ys_mcp_rest_param_conflict',
				'params.' . $key . ' 跟路徑裡的 ' . $key . '（' . mb_substr( $value, 0, 40 ) . '）不同，沒有送出：WordPress 會用 params 的值，實際改到的對象跟路徑不同。請拿掉 params.' . $key . '，或改路徑。',
				[
					'details' => [
						[
							'kind'    => 'param_conflict',
							'field'   => 'params.' . $key,
							'message' => '路徑是 ' . mb_substr( $value, 0, 40 ) . '，params 是 ' . mb_substr( is_scalar( $given ) ? var_export( $given, true ) : gettype( $given ), 0, 40 ),
						],
					],
				]
			);
		}
		return true;
	}

	/**
	 * 寫入文章類內容的區塊檢查（0.3.0-beta.8，同 post-create 的 content）：寫入方法、路由的處理器是文章類控制器
	 * （WP_REST_Posts_Controller 與子類別；附件看 description）或範本控制器（WP_REST_Templates_Controller）、params 有送內容
	 * （字串或 {raw: …}）才檢查。其他路由不知道哪個參數會存成區塊內容，不檢查區塊。
	 * 0.3.0-beta.9：不安全 HTML（YSHtmlGuard）所有寫入路由的所有參數都查；文章類的 content、title、excerpt、caption、description
	 * 跟資料庫裡的舊值比，原本就有的只警告。
	 *
	 * @param array<string, mixed> $plan   plan()。
	 * @param array<string, mixed> $params 參數。
	 * @return true|\WP_Error
	 */
	private static function content_check( array $plan, array $params ) {
		if ( in_array( (string) $plan['method'], [ 'GET', 'HEAD', 'OPTIONS', 'DELETE' ], true ) ) {
			return true;
		}
		$callback = $plan['handler']['callback'] ?? null;
		$owner    = is_array( $callback ) && isset( $callback[0] ) && is_object( $callback[0] ) ? $callback[0] : null;
		$is_post  = $owner instanceof \WP_REST_Posts_Controller || $owner instanceof \WP_REST_Templates_Controller;
		// 0.3.0-beta.9：其他參數（任何路由；文章類的內文、標題、摘要、說明另外跟舊值比）一律跑不安全 HTML 檢查（YSHtmlGuard，嚴格；
		// 不知道舊值，送回原本就有的也擋）。
		// 只排除下面會跟舊值比的欄位（附件的內文欄位是 description，一般文章是 content）。
		$owned  = $owner instanceof \WP_REST_Attachments_Controller ? [ 'description', 'title', 'excerpt', 'caption' ] : [ 'content', 'title', 'excerpt', 'caption' ];
		$others = $is_post ? array_diff_key( $params, array_flip( $owned ) ) : $params;
		// 編碼過的值（小工具的 form_data 是網址編碼字串、instance.encoded 是 base64 的序列化資料）解開再查，不然 %3Cscript%3E 看不到。
		$decoded = self::decoded_params( $params );
		if ( [] !== $decoded ) {
			$others['（解碼後）'] = $decoded;
		}
		// 0.3.0-beta.12：每個參數的值（第 1 層）不管鍵名都看危險網址（url_depth 1）；只有 WordPress 核心控制器確定是純文字的欄位不看
		// （REST_TEXT_FIELDS，類別要完全相同，子類別不算）。
		$texts  = array_map( static fn( string $k ): array => [ $k ], self::REST_TEXT_FIELDS[ is_object( $owner ) ? get_class( $owner ) : '' ] ?? [] );
		$unsafe = [] === $others ? [] : YSHtmlGuard::check_value( $others, null, 'params', false, 1, $texts );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		// 0.3.0-beta.12：params.meta 的每個值（區塊綁定 core/post-meta 會把 meta 值直接放進 core/button 的 url）也不管鍵名都看
		// （同 post-meta-update；上面那次 meta 在第 1 層，裡面的值照鍵名排除）。
		if ( isset( $params['meta'] ) && is_array( $params['meta'] ) && [] !== $params['meta'] ) {
			$meta = YSHtmlGuard::check_value( $params['meta'], null, 'params.meta', false, 1 );
			if ( is_wp_error( $meta ) ) {
				return $meta;
			}
		}
		if ( $owner instanceof \WP_REST_Attachments_Controller ) {
			$field = 'description';
		} elseif ( $is_post ) {
			$field = 'content';
		} else {
			return true;
		}
		$update = is_array( $callback ) && 'update_item' === ( $callback[1] ?? '' );
		// 0.3.0-beta.9：改既有內容時跟資料庫裡的舊值比，只擋新增或改動的部分。
		// 0.3.0-beta.10：用路由正則取出路徑裡的 id（params 的 id 跟它不同已經在 param_conflict() 拒收）。
		// 0.3.0-beta.11：不再退回「路徑最後一段數字」：範本的 id 是 theme//slug（/wp/v2/templates/x//404 會抓到 ID 404 的別篇文章，
		// 拿別篇的舊內容當基準，裡面原本就有的不安全 HTML 會被當成舊的放行）。範本用 get_block_template() 的內容；
		// 文章類只認路由的 id 群組（純數字）；其他（沒有 id 群組、找不到）一律嚴格比對（舊值當空的）。
		$old = $update ? self::old_values( $owner, self::url_params( $plan ) ) : null;
		// 0.3.0-beta.9：標題、摘要、說明（caption）也跑不安全 HTML 檢查（YSHtmlGuard，一律嚴格）。
		foreach ( [ 'title' => 'post_title', 'excerpt' => 'post_excerpt', 'caption' => 'post_excerpt' ] as $key => $column ) {
			$text = self::param_text( $params, $key );
			if ( null === $text ) {
				continue;
			}
			$unsafe = YSHtmlGuard::check_document( $text, null !== $old ? (string) $old[ $column ] : '', 'params.' . $key );
			if ( is_wp_error( $unsafe ) ) {
				return $unsafe;
			}
		}
		$value = self::param_text( $params, $field );
		if ( null === $value ) {
			return true;
		}
		$check = YSBlockTools::check_content(
			$value,
			[
				'field'  => 'params.' . $field,
				'update' => $update,
				'old'    => null !== $old ? (string) $old['post_content'] : '',
			]
		);
		return is_wp_error( $check ) ? $check : true;
	}

	/**
	 * 0.3.0-beta.11：update_item 改的那筆的舊值（post_title、post_excerpt、post_content）；不知道是哪筆或找不到回 null（嚴格比對）。
	 *
	 * - 範本（WP_REST_Templates_Controller）：路由的 id（theme//slug）照控制器的 _sanitize_template_id() 正規化，
	 *   用 get_block_template( id, wp_template／wp_template_part ) 的 content、title、description。
	 * - 文章類（WP_REST_Posts_Controller）：只認路由的 id 群組而且是純數字；找到、而且帳號能編輯才算。
	 *
	 * @param object|null           $owner 路由的控制器。
	 * @param array<string, string> $ids   url_params()。
	 * @return array{post_title: string, post_excerpt: string, post_content: string}|null
	 */
	private static function old_values( $owner, array $ids ): ?array {
		if ( ! isset( $ids['id'] ) || '' === $ids['id'] ) {
			return null;
		}
		if ( $owner instanceof \WP_REST_Templates_Controller ) {
			$type = self::template_type( $owner );
			if ( '' === $type || ! function_exists( 'get_block_template' ) ) {
				return null;
			}
			$id       = method_exists( $owner, '_sanitize_template_id' ) ? (string) $owner->_sanitize_template_id( $ids['id'] ) : $ids['id'];
			$template = get_block_template( $id, $type );
			if ( ! $template instanceof \WP_Block_Template ) {
				return null;
			}
			return [
				'post_title'   => (string) $template->title,
				'post_excerpt' => (string) $template->description,
				'post_content' => (string) $template->content,
			];
		}
		if ( ! $owner instanceof \WP_REST_Posts_Controller || ! ctype_digit( $ids['id'] ) ) {
			return null;
		}
		$found = get_post( (int) $ids['id'] );
		if ( ! $found instanceof \WP_Post || ! current_user_can( 'edit_post', $found->ID ) ) {
			return null;
		}
		return [
			'post_title'   => (string) $found->post_title,
			'post_excerpt' => (string) $found->post_excerpt,
			'post_content' => (string) $found->post_content,
		];
	}

	/**
	 * 0.3.0-beta.11：範本控制器管的文章類型（protected $post_type；只認 wp_template、wp_template_part，讀不到回空字串）。
	 *
	 * @param \WP_REST_Templates_Controller $owner 控制器。
	 */
	private static function template_type( \WP_REST_Templates_Controller $owner ): string {
		try {
			$read = \Closure::bind(
				function () {
					return property_exists( $this, 'post_type' ) ? $this->post_type : null;
				},
				$owner,
				\WP_REST_Templates_Controller::class
			);
			$type = null !== $read ? $read() : null;
		} catch ( \Throwable $e ) {
			$type = null;
		}
		return is_string( $type ) && in_array( $type, [ 'wp_template', 'wp_template_part' ], true ) ? $type : '';
	}

	/**
	 * 文章類參數的文字（字串或 {raw: …}；沒送或不是字串回 null）。
	 *
	 * @param array<string, mixed> $params 參數。
	 * @param string               $key    參數名。
	 */
	private static function param_text( array $params, string $key ): ?string {
		if ( ! array_key_exists( $key, $params ) ) {
			return null;
		}
		$value = is_array( $params[ $key ] ) ? ( $params[ $key ]['raw'] ?? null ) : $params[ $key ];
		return is_string( $value ) ? $value : null;
	}

	/**
	 * 0.3.0-beta.9：參數裡編碼過的值解開（任何深度，含 /batch/v1 的 requests[].body）：form_data（網址編碼字串，
	 * 小工具表單）用 parse_str；instance.encoded（base64 的 PHP 序列化資料，/wp/v2/widgets）解 base64 再 unserialize
	 * （allowed_classes=false，不建立任何物件）。解不開的照原樣不管（WordPress 也收不下）。
	 *
	 * @param array<mixed> $params 參數。
	 * @param int          $depth  第幾層。
	 * @return array<string, mixed> 路徑 => 解開的值。
	 */
	public static function decoded_params( array $params, int $depth = 0 ): array {
		$out = [];
		if ( $depth > 8 ) {
			return $out;
		}
		foreach ( $params as $key => $value ) {
			$key = (string) $key;
			if ( 'form_data' === $key && is_string( $value ) && '' !== $value ) {
				$parsed = [];
				parse_str( $value, $parsed );
				$out[ $key ] = $parsed;
			} elseif ( 'encoded' === $key && is_string( $value ) && '' !== $value ) {
				// 0.3.0-beta.10：跟 WordPress 一樣用寬鬆的 base64_decode（WP_REST_Widgets_Controller 不給 strict，雜字元照跳過），
				// 嚴格模式解不開的寫法 WordPress 照樣收。
				$raw = base64_decode( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- 解開小工具 instance 才能檢查
				if ( is_string( $raw ) && '' !== $raw ) {
					$data = @unserialize( $raw, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- 不建立物件；解不開回 false
					if ( false !== $data || 'b:0;' === $raw ) {
						// 物件（__PHP_Incomplete_Class）轉成陣列，屬性也查得到。
						$out[ $key ] = json_decode( (string) wp_json_encode( $data, JSON_PARTIAL_OUTPUT_ON_ERROR ), true );
					}
				}
			} elseif ( is_array( $value ) ) {
				foreach ( self::decoded_params( $value, $depth + 1 ) as $sub => $decoded ) {
					$out[ $key . '.' . $sub ] = $decoded;
				}
			}
		}
		return $out;
	}

	/**
	 * 參數整理。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	private static function params( $input ): array {
		$params = is_array( $input ) && isset( $input['params'] ) && is_array( $input['params'] ) ? $input['params'] : [];
		foreach ( self::DROP_PARAMS as $key ) {
			unset( $params[ $key ] );
		}
		return $params;
	}

	/**
	 * 核准單預覽：方法、路由、參數；DELETE 另在唯讀守門下 GET 同一路徑列出對象。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview( $input = null ) {
		$plan = self::plan( $input, false );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$params = YSSecretMasker::mask_value( self::params( $input ) );
		$json   = (string) wp_json_encode( $params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$rows   = [
			[ 'label' => __( '方法', 'ys-mcp' ), 'value' => $plan['method'], 'tone' => 'DELETE' === $plan['method'] ? 'danger' : 'warning' ],
			[ 'label' => __( '路由', 'ys-mcp' ), 'value' => $plan['template'] ],
			[ 'label' => __( '路徑', 'ys-mcp' ), 'value' => $plan['path'] ],
			[ 'label' => __( '參數', 'ys-mcp' ), 'value' => '[]' === $json || '{}' === $json ? __( '（無）', 'ys-mcp' ) : mb_substr( $json, 0, 600 ) . ( mb_strlen( $json ) > 600 ? '…' : '' ) ],
		];
		if ( 'DELETE' === $plan['method'] && null !== YSRestRoutes::resolve( 'GET', $plan['path'] ) ) {
			$run    = YSReadOnlyGuard::run( static fn() => rest_do_request( new \WP_REST_Request( 'GET', $plan['path'] ) ) );
			$target = $run['result'];
			if ( $target instanceof \WP_REST_Response && ! $target->is_error() ) {
				foreach ( self::target_summary( $target->get_data() ) as $label => $value ) {
					$rows[] = [ 'label' => $label, 'value' => $value, 'tone' => 'danger' ];
				}
			}
		}
		return [
			'summary'  => $plan['method'] . ' ' . $plan['path'],
			'rows'     => $rows,
			'warnings' => 'DELETE' === $plan['method'] ? [ __( '刪除類 REST 請求：有些路由會直接永久刪除（例如 force=true），請確認對象。', 'ys-mcp' ) ] : [],
		];
	}

	/**
	 * 刪除對象摘要（id、標題或名稱、slug、狀態、類型）。
	 *
	 * @param mixed $data GET 回來的資料。
	 * @return array<string, string>
	 */
	private static function target_summary( $data ): array {
		if ( ! is_array( $data ) ) {
			return [];
		}
		$out = [];
		foreach ( [ 'id' => __( '對象 ID', 'ys-mcp' ), 'title' => __( '標題', 'ys-mcp' ), 'name' => __( '名稱', 'ys-mcp' ), 'slug' => __( '代稱', 'ys-mcp' ), 'status' => __( '狀態', 'ys-mcp' ), 'type' => __( '類型', 'ys-mcp' ) ] as $key => $label ) {
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}
			$value = $data[ $key ];
			if ( is_array( $value ) ) {
				$value = $value['rendered'] ?? $value['raw'] ?? '';
			}
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				$out[ $label ] = mb_substr( wp_strip_all_tags( (string) $value ), 0, 120 );
			}
		}
		return $out;
	}

	/**
	 * rest-request。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function request( $input = null ) {
		$checked = self::validate( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$plan = self::plan( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$params  = self::params( $input );
		$request = new \WP_REST_Request( $plan['method'], $plan['path'] );
		$query   = [];
		$fields  = trim( YSPostTools::str_arg( $input, 'fields' ) );
		if ( '' !== $fields ) {
			$query['_fields'] = $fields;
		}
		if ( 'GET' === $plan['method'] || 'DELETE' === $plan['method'] ) {
			$query = array_merge( $params, $query );
		} else {
			$request->set_body_params( $params );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( (object) $params ) );
		}
		if ( 'GET' === $plan['method'] && ! isset( $query['per_page'] ) && isset( $plan['handler']['args']['per_page'] ) ) {
			$query['per_page'] = self::DEFAULT_PER_PAGE;
		}
		if ( [] !== $query ) {
			$request->set_query_params( $query );
		}

		$expected = $plan['handler'];
		$guard    = static function ( $response, $handler, $current ) use ( $request, $expected ) {
			if ( $current !== $request ) {
				return $response; // 目標路由自己再呼叫的 REST 請求不在這裡管。
			}
			$same = isset( $handler['callback'], $expected['callback'] ) && $handler['callback'] === $expected['callback']
				&& ( $handler['methods'] ?? null ) === ( $expected['methods'] ?? null );
			if ( ! $same ) {
				return new \WP_Error( 'ys_mcp_rest_route_mismatch', '實際分派的路由和授權檢查的不同，已中止。', [ 'status' => 403 ] );
			}
			return $response;
		};
		add_filter( 'rest_request_before_callbacks', $guard, PHP_INT_MAX, 3 );
		$saved = [];
		foreach ( self::HIDDEN_SERVER_KEYS as $key ) {
			$saved[ $key ] = array_key_exists( $key, $_SERVER ) ? $_SERVER[ $key ] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- 原樣保存、事後放回。
			$_SERVER[ $key ] = '';
		}
		try {
			$response = rest_do_request( $request );
		} finally {
			foreach ( $saved as $key => $value ) {
				if ( null === $value ) {
					unset( $_SERVER[ $key ] );
				} else {
					$_SERVER[ $key ] = $value;
				}
			}
			remove_filter( 'rest_request_before_callbacks', $guard, PHP_INT_MAX );
		}

		$status = $response->get_status();
		$data   = YSSecretMasker::mask_value( $response->get_data() );
		if ( $response->is_error() ) {
			$code    = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : 'ys_mcp_rest_request_failed';
			$message = is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : 'REST 請求失敗。';
			return new \WP_Error( $code, $message . '（HTTP ' . $status . '）', [ 'status' => $status ] );
		}
		$trimmed = self::trim( $data );
		if ( is_wp_error( $trimmed ) ) {
			return $trimmed;
		}
		$headers = $response->get_headers();
		$result  = [
			'method' => $plan['method'],
			'route'  => $plan['template'],
			'status' => $status,
			'data'   => $trimmed['data'],
		];
		if ( isset( $headers['X-WP-Total'] ) ) {
			$result['total'] = (int) $headers['X-WP-Total'];
		}
		if ( isset( $headers['X-WP-TotalPages'] ) ) {
			$result['total_pages'] = (int) $headers['X-WP-TotalPages'];
		}
		if ( '' !== $trimmed['notice'] ) {
			$result['notice'] = $trimmed['notice'];
		}
		return $result;
	}

	/**
	 * 回應太大就截：清單對半截到放得下並附說明；單筆太大回錯（請用 fields）。
	 *
	 * @param mixed $data 資料。
	 * @return array{data: mixed, notice: string}|\WP_Error
	 */
	public static function trim( $data ) {
		$encoded = wp_json_encode( $data );
		if ( ! is_string( $encoded ) || strlen( $encoded ) <= self::MAX_RESPONSE_BYTES ) {
			return [
				'data'   => $data,
				'notice' => '',
			];
		}
		if ( ! is_array( $data ) || ! YSCanonicalJson::is_list( $data ) ) {
			return new \WP_Error( 'ys_mcp_rest_too_large', '回應超過 100 KB；請用 fields 只取需要的欄位（例：id,title,status）。' );
		}
		$total = count( $data );
		while ( count( $data ) > 1 ) {
			$data    = array_slice( $data, 0, (int) floor( count( $data ) / 2 ) );
			$encoded = wp_json_encode( $data );
			if ( is_string( $encoded ) && strlen( $encoded ) <= self::MAX_RESPONSE_BYTES ) {
				break;
			}
		}
		if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_RESPONSE_BYTES ) {
			return new \WP_Error( 'ys_mcp_rest_too_large', '單筆資料就超過 100 KB；請用 fields 只取需要的欄位。' );
		}
		return [
			'data'   => $data,
			'notice' => '回應太大，只回前 ' . count( $data ) . ' 筆（這頁共 ' . $total . ' 筆）；請用 fields 或較小的 per_page。',
		];
	}
}
