<?php
/**
 * 結構化內容模型的登錄處（0.3.0-beta.1）
 *
 * 模組用註冊點 `ys_mcp_register` 的 content_models 宣告（優先，見 docs/module-contract.md；YSModuleRegistrations 先核對
 * meta_key 用自己的前綴、文章類型是自己註冊的或 post、page），或用相容的 filter `ys_mcp_content_models` 宣告
 * 「某些文章類型的某個 meta 存的是一串區塊」：
 *
 *     add_filter( 'ys_mcp_content_models', function ( array $models ): array {
 *         $models['my-builder'] = [
 *             'label'      => '我的建構器',
 *             'post_types' => [ 'my_page' ],
 *             'meta_key'   => '_my_blocks',
 *             'format'     => 'json',                // 或 php-serialized
 *             'keys'       => [ 'id' => 'uid', 'type' => 'type', 'data' => 'data', 'style' => 'style' ],
 *             'schema'     => [ 'hero' => [ 'label' => 'Hero', 'fields' => [ 'title' => [ 'type' => 'text', 'max' => 200 ] ] ] ],
 *             'defaults'   => fn( string $type ): array => [ 'data' => [], 'style' => [] ],
 *             'sanitize'   => fn( array $items, int $post_id ): array => $items,   // 選填
 *             'save'       => fn( int $post_id, array $items ) => true,             // 選填
 *         ];
 *         return $models;
 *     } );
 *
 * 完整契約見 docs/content-model.md。宣告是 PHP 層的行為設定（callable、存檔路徑），只能用 filter，不能用 skills 檔或設定頁宣告。
 *
 * 防線：
 * - 模型宣告的文章類型若是交易類型或不公開類型（YSPostTools::is_restricted_type）、或結構性的核心類型（附件、修訂、版型…），
 *   一律不收（列在 blocked_post_types，工具碰不到）。
 * - meta_key 不能是 WordPress 核心或 YS MCP 自己的內部 meta（_wp_、_edit_、_ys_mcp_ 開頭、_thumbnail_id）。
 * - 同一個文章類型＋meta_key 只認第一個宣告；模型代稱只收小寫英數、底線與連字號。
 * - 註冊點的模型排在 filter 前面：同代稱以註冊為準（filter 的不收），同類型＋meta 也是註冊的先占；註冊的模型帶 module（模組代稱）。
 *
 * 結果在同一個請求內快取（wp_loaded 之前不快取，避免太早被讀到時還沒有人掛 filter、文章類型還沒註冊）。
 *
 * @package YangSheep\MCP\Tools\Content
 */

namespace YangSheep\MCP\Tools\Content;

use YangSheep\MCP\Tools\Core\YSPostTools;

defined( 'ABSPATH' ) || exit;

final class YSContentModels {

	/** filter 名稱。 */
	public const FILTER = 'ys_mcp_content_models';

	/** 支援的儲存格式。 */
	public const FORMATS = [ 'json', 'php-serialized' ];

	/** 結構性的核心類型：當成內容模型沒有意義，也不能讓 AI 改。 */
	private const STRUCTURAL_TYPES = [
		'attachment',
		'revision',
		'nav_menu_item',
		'custom_css',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_template',
		'wp_template_part',
		'wp_global_styles',
		'wp_navigation',
		'wp_font_family',
		'wp_font_face',
	];

	/** 不能當模型 meta 的前綴（WordPress 核心與 YS MCP 自己的內部 meta）。 */
	private const RESERVED_META_PREFIXES = [ '_wp_', '_edit_', '_ys_mcp_', 'ys_mcp_' ];

	/** @var array<string, array<string, mixed>>|null 清理過的模型（同一請求快取）。 */
	private static ?array $cache = null;

	/**
	 * 全部清理過的模型（代稱 => 模型）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$raw        = [];
		$registered = [];
		try {
			// 註冊點（0.3.0-beta.1）：已核對歸屬的模型，排在 filter 前面。
			$registered = \YangSheep\MCP\Tools\Modules\YSModuleRegistrations::content_models();
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：讀註冊點的內容模型時拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$registered = [];
		}
		try {
			/**
			 * 結構化內容模型。鍵是模型代稱，值是宣告（見檔頭與 docs/content-model.md）。
			 * 註冊點宣告的模型不經過這個 filter（filter 改不到註冊的模型），同代稱以註冊為準。
			 *
			 * @param array<string, array<string, mixed>> $models 目前的模型。
			 */
			$raw = apply_filters( self::FILTER, [] );
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：ys_mcp_content_models 的回呼拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			$raw = [];
		}
		$merged = $registered;
		foreach ( is_array( $raw ) ? $raw : [] as $slug => $decl ) {
			if ( ! isset( $merged[ (string) $slug ] ) ) {
				$merged[ (string) $slug ] = $decl;
			}
		}
		$out  = [];
		$seen = [];
		foreach ( $merged as $slug => $decl ) {
			$model = self::normalize( (string) $slug, $decl );
			if ( null === $model ) {
				continue;
			}
			if ( isset( $registered[ (string) $slug ] ) ) {
				$model['module'] = (string) ( $registered[ (string) $slug ]['module'] ?? '' );
			}
			// 同一個類型＋meta_key 只認第一個。
			$types = [];
			foreach ( $model['post_types'] as $type ) {
				$pair = $type . '|' . $model['meta_key'];
				if ( isset( $seen[ $pair ] ) ) {
					$model['blocked_post_types'][ $type ] = '同一個類型與 meta 已經由模型「' . $seen[ $pair ] . '」宣告';
					continue;
				}
				$seen[ $pair ] = $model['slug'];
				$types[]       = $type;
			}
			$model['post_types'] = $types;
			$out[ $model['slug'] ] = $model;
		}
		// init 跑完（wp_loaded）才快取：init 期間外掛的文章類型可能還沒註冊，太早算的結果會把類型當成「沒有註冊」擋掉。
		// 註冊收集中（sec030）也不快取：那時收下的註冊還不完整。
		if ( did_action( 'wp_loaded' ) && ! ( class_exists( \YangSheep\MCP\Tools\Modules\YSModuleRegistrations::class, false ) && \YangSheep\MCP\Tools\Modules\YSModuleRegistrations::collecting() ) ) {
			self::$cache = $out;
		}
		return $out;
	}

	/** 清掉請求內快取（自我測試、filter 改變後用）。 */
	public static function reset(): void {
		self::$cache = null;
	}

	/**
	 * 有可以用的模型（至少一個模型有開放的文章類型）。工具包的依賴判斷用。
	 */
	public static function any(): bool {
		foreach ( self::all() as $model ) {
			if ( [] !== $model['post_types'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 取一個模型。
	 *
	 * @param string $slug 模型代稱。
	 * @return array<string, mixed>|null
	 */
	public static function get( string $slug ): ?array {
		return self::all()[ $slug ] ?? null;
	}

	/**
	 * 某個文章類型的模型（可能不只一個：不同的 meta）。
	 *
	 * @param string $post_type 文章類型。
	 * @return array<string, array<string, mixed>>
	 */
	public static function for_post_type( string $post_type ): array {
		$out = [];
		foreach ( self::all() as $slug => $model ) {
			if ( in_array( $post_type, $model['post_types'], true ) ) {
				$out[ $slug ] = $model;
			}
		}
		return $out;
	}

	/**
	 * 型別定義（schema 是 callable 時第一次用到才呼叫，結果放回快取）。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @return array<string, array<string, mixed>> 型別 => [label, description, fields, style, insertable, hint]
	 */
	public static function types( array $model ): array {
		$slug = (string) $model['slug'];
		if ( isset( self::$cache[ $slug ]['_types'] ) ) {
			return self::$cache[ $slug ]['_types'];
		}
		$raw   = self::resolve( $model['schema'] ?? [], 'schema', $slug );
		$style = self::common_style( $model );
		$out   = [];
		foreach ( is_array( $raw ) ? $raw : [] as $type => $decl ) {
			$type = (string) $type;
			if ( ! preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $type ) ) {
				continue;
			}
			$decl          = is_array( $decl ) ? $decl : [];
			$own_style     = YSContentSchema::normalize_fields( $decl['style'] ?? [] );
			$out[ $type ] = [
				'label'       => mb_substr( (string) ( $decl['label'] ?? $type ), 0, 80 ),
				'description' => mb_substr( (string) ( $decl['description'] ?? '' ), 0, 500 ),
				'hint'        => mb_substr( (string) ( $model['labels'][ $type ] ?? '' ), 0, 1000 ),
				'fields'      => YSContentSchema::normalize_fields( $decl['fields'] ?? [] ),
				'style'       => array_merge( $style, $own_style ),
				'insertable'  => ! array_key_exists( 'insertable', $decl ) || (bool) $decl['insertable'],
			];
		}
		if ( isset( self::$cache[ $slug ] ) ) {
			self::$cache[ $slug ]['_types'] = $out;
		}
		return $out;
	}

	/**
	 * 每個型別都能用的樣式欄位（模型的 style_schema；型別自己的 style 另外合併在 types() 裡）。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @return array<string, array<string, mixed>>
	 */
	public static function common_style( array $model ): array {
		$slug = (string) $model['slug'];
		if ( isset( self::$cache[ $slug ]['_style'] ) ) {
			return self::$cache[ $slug ]['_style'];
		}
		$style = YSContentSchema::normalize_fields( self::resolve( $model['style_schema'] ?? [], 'style_schema', $slug ) );
		if ( isset( self::$cache[ $slug ] ) ) {
			self::$cache[ $slug ]['_style'] = $style;
		}
		return $style;
	}

	/**
	 * 新區塊的預設資料與樣式。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param string               $type  型別。
	 * @return array{data: array<string, mixed>, style: array<string, mixed>}
	 */
	public static function defaults( array $model, string $type ): array {
		$raw = $model['defaults'] ?? null;
		if ( is_callable( $raw ) ) {
			try {
				$raw = call_user_func( $raw, $type );
			} catch ( \Throwable $e ) {
				error_log( 'YS MCP：內容模型 ' . $model['slug'] . ' 的 defaults 拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				$raw = [];
			}
		} elseif ( is_array( $raw ) ) {
			$raw = $raw[ $type ] ?? [];
		} else {
			$raw = [];
		}
		$raw = is_array( $raw ) ? $raw : [];
		return [
			'data'  => is_array( $raw['data'] ?? null ) ? $raw['data'] : [],
			'style' => is_array( $raw['style'] ?? null ) ? $raw['style'] : [],
		];
	}

	/**
	 * 這個類型能不能當內容模型（交易、不公開、結構性的類型不行）。
	 *
	 * @param string $type 文章類型。
	 * @return string 空字串＝可以；否則是原因。
	 */
	public static function type_block_reason( string $type ): string {
		if ( ! post_type_exists( $type ) ) {
			return '類型沒有註冊';
		}
		if ( in_array( $type, self::STRUCTURAL_TYPES, true ) ) {
			return '結構性的核心類型';
		}
		if ( YSPostTools::is_transaction_type( $type ) ) {
			return '交易類型（訂單、優惠券、訂閱或 YS CART）';
		}
		if ( YSPostTools::is_hidden_type( $type ) ) {
			return '不公開的類型（public 與 publicly_queryable 都是 false；可能是表單收到的個資）';
		}
		return '';
	}

	/**
	 * 清理一個宣告；不能用的回 null。
	 *
	 * @param string $slug 代稱。
	 * @param mixed  $decl 宣告。
	 * @return array<string, mixed>|null
	 */
	public static function normalize( string $slug, $decl ): ?array {
		if ( ! is_array( $decl ) || ! preg_match( '/^[a-z0-9][a-z0-9_\-]{0,39}$/', $slug ) ) {
			return null;
		}
		$meta_key = is_string( $decl['meta_key'] ?? null ) ? trim( (string) $decl['meta_key'] ) : '';
		if ( '' === $meta_key || strlen( $meta_key ) > 191 || '_thumbnail_id' === $meta_key ) {
			return null;
		}
		foreach ( self::RESERVED_META_PREFIXES as $prefix ) {
			if ( 0 === strpos( $meta_key, $prefix ) ) {
				return null;
			}
		}
		$format = (string) ( $decl['format'] ?? '' );
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			return null;
		}
		$keys = is_array( $decl['keys'] ?? null ) ? $decl['keys'] : [];
		$keys = [
			'id'    => self::key_name( $keys['id'] ?? '' ),
			'type'  => self::key_name( $keys['type'] ?? 'type' ),
			'data'  => self::key_name( $keys['data'] ?? 'data' ),
			'style' => self::key_name( $keys['style'] ?? 'style' ),
		];
		if ( '' === $keys['type'] || '' === $keys['data'] || count( array_filter( $keys ) ) !== count( array_unique( array_filter( $keys ) ) ) ) {
			return null;
		}
		$types   = [];
		$blocked = [];
		foreach ( (array) ( $decl['post_types'] ?? [] ) as $type ) {
			if ( ! is_string( $type ) || ! preg_match( '/^[a-z0-9_\-]{1,20}$/', $type ) ) {
				continue;
			}
			$why = self::type_block_reason( $type );
			if ( '' !== $why ) {
				$blocked[ $type ] = $why;
				continue;
			}
			$types[ $type ] = $type;
		}
		$callable = static fn( $v ) => is_callable( $v ) ? $v : null;
		$labels   = [];
		foreach ( (array) ( $decl['labels'] ?? [] ) as $type => $text ) {
			if ( is_scalar( $text ) ) {
				$labels[ (string) $type ] = (string) $text;
			}
		}
		$json_flags = isset( $decl['json_flags'] ) && is_int( $decl['json_flags'] ) ? $decl['json_flags'] : null;
		return [
			'slug'               => $slug,
			'label'              => mb_substr( is_scalar( $decl['label'] ?? null ) ? (string) $decl['label'] : $slug, 0, 80 ),
			'description'        => mb_substr( is_scalar( $decl['description'] ?? null ) ? (string) $decl['description'] : '', 0, 1000 ),
			'source'             => mb_substr( is_scalar( $decl['source'] ?? null ) ? (string) $decl['source'] : '', 0, 120 ),
			'post_types'         => array_values( $types ),
			'blocked_post_types' => $blocked,
			'meta_key'           => $meta_key,
			'format'             => $format,
			'keys'               => $keys,
			'schema'             => is_callable( $decl['schema'] ?? null ) || is_array( $decl['schema'] ?? null ) ? $decl['schema'] : [],
			'style_schema'       => is_callable( $decl['style_schema'] ?? null ) || is_array( $decl['style_schema'] ?? null ) ? $decl['style_schema'] : [],
			'defaults'           => is_callable( $decl['defaults'] ?? null ) || is_array( $decl['defaults'] ?? null ) ? $decl['defaults'] : null,
			'sanitize'           => $callable( $decl['sanitize'] ?? null ),
			'save'               => $callable( $decl['save'] ?? null ),
			'render_preview'     => $callable( $decl['render_preview'] ?? null ),
			'extras'             => $callable( $decl['extras'] ?? null ),
			'id_generator'       => $callable( $decl['id_generator'] ?? null ),
			'labels'             => $labels,
			'json_flags'         => $json_flags,
		];
	}

	/**
	 * 區塊的鍵名（空字串＝沒有）。
	 *
	 * @param mixed $name 名稱。
	 */
	private static function key_name( $name ): string {
		return is_string( $name ) && preg_match( '/^[A-Za-z0-9_\-]{1,40}$/', $name ) ? $name : '';
	}

	/**
	 * 陣列或 callable 的宣告值（callable 拋例外時記錄並當空陣列）。
	 *
	 * @param mixed  $value 值。
	 * @param string $what  哪一項（記錄用）。
	 * @param string $slug  模型代稱。
	 * @return array<mixed>
	 */
	private static function resolve( $value, string $what, string $slug ): array {
		if ( is_callable( $value ) ) {
			try {
				$value = call_user_func( $value );
			} catch ( \Throwable $e ) {
				error_log( 'YS MCP：內容模型 ' . $slug . ' 的 ' . $what . ' 拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				$value = [];
			}
		}
		return is_array( $value ) ? $value : [];
	}
}
