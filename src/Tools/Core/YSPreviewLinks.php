<?php
/**
 * core：免登入預覽連結（v0.2）
 *
 * 給草稿、待審、排程的內容產生有時效的預覽網址，讓沒有帳號的人（客戶、同事）看 AI 做好的頁面。
 * - 權杖 32 bytes 隨機（64 字 hex），只存 sha256；文章 meta _ys_mcp_preview_tokens，每篇最多 5 條（超過丟最舊的）。
 * - 時效 1～168 小時（預設 48）；文章發佈、移到垃圾桶或撤銷後就失效。
 * - 前台：網址帶 ys_mcp_preview 且權杖對得上時，把這篇在這次查詢裡當成已發佈顯示（posts_results，參考 Public Post Preview 的做法）；
 *   回 no-store、X-Robots-Tag noindex、Referrer-Policy no-referrer，wp_robots 加 noindex，不做 canonical 轉址（會把權杖弄丟）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSPreviewLinks {

	/** 權杖存放的 post meta（解除安裝且打開刪資料時一併刪除）。 */
	public const META = '_ys_mcp_preview_tokens';

	/** 網址參數。 */
	public const QUERY_VAR = 'ys_mcp_preview';

	/** 每篇最多幾條。 */
	public const MAX_PER_POST = 5;

	/** 可以產生預覽連結的狀態。 */
	public const STATUSES = [ 'draft', 'pending', 'future' ];

	/** 這次請求是否正在顯示預覽。 */
	private static bool $active = false;

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$post_id = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '文章或頁面 ID。',
		];
		return [
			'preview-link-create' => [
				'label'        => '建立免登入預覽連結',
				'description'  => '給草稿、待審或排程的內容產生有時效的預覽網址（不用登入就能看，搜尋引擎不會收錄）。時效 1～168 小時，預設 48；每篇最多 5 條。發佈、移到垃圾桶或撤銷後失效。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id' => $post_id,
						'hours'   => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 168, 'default' => 48 ],
					],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'create' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
			],
			'preview-link-revoke' => [
				'label'        => '撤銷預覽連結',
				'description'  => '撤銷一篇內容的全部免登入預覽連結。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'post_id' => $post_id ],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'revoke' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
			],
		];
	}

	/** 前台 hook（主檔呼叫）。 */
	public static function register(): void {
		add_filter( 'query_vars', [ self::class, 'query_vars' ] );
		add_filter( 'posts_results', [ self::class, 'posts_results' ], 10, 2 );
		add_action( 'template_redirect', [ self::class, 'template_redirect' ], 0 );
		add_filter( 'wp_robots', [ self::class, 'wp_robots' ], 99 );
		add_filter( 'redirect_canonical', [ self::class, 'redirect_canonical' ], 99 );
	}

	/**
	 * preview-link-create。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! in_array( $post->post_status, self::STATUSES, true ) ) {
			return new \WP_Error( 'ys_mcp_preview_status', '只有草稿、待審、排程的內容需要預覽連結（目前：' . YSPostTools::status_label( $post->post_status ) . '）。已發佈的直接用網址：' . get_permalink( $post ) );
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type instanceof \WP_Post_Type || ! $type->publicly_queryable && 'page' !== $post->post_type ) {
			return new \WP_Error( 'ys_mcp_preview_type', '這個內容類型在前台沒有頁面，不能產生預覽連結。' );
		}
		$hours  = max( 1, min( 168, YSPermission::int_arg( $input, 'hours' ) ?: 48 ) );
		$token  = bin2hex( random_bytes( 32 ) );
		$now    = time();
		$tokens = self::tokens( $post->ID );
		$tokens = array_values( array_filter( $tokens, static fn( array $t ): bool => (int) $t['expires'] > $now ) );
		while ( count( $tokens ) >= self::MAX_PER_POST ) {
			array_shift( $tokens );
		}
		$tokens[] = [
			'hash'    => hash( 'sha256', $token ),
			'expires' => $now + $hours * HOUR_IN_SECONDS,
			'created' => $now,
			'user'    => get_current_user_id(),
		];
		update_post_meta( $post->ID, self::META, $tokens );
		return [
			'message'    => '已建立預覽連結（' . $hours . ' 小時內有效）。把網址給使用者；不用登入就能看，搜尋引擎不會收錄。',
			'post_id'    => $post->ID,
			'url'        => self::url( $post, $token ),
			'expires_at' => wp_date( 'Y-m-d H:i', $now + $hours * HOUR_IN_SECONDS ),
			'active'     => count( $tokens ),
		];
	}

	/**
	 * preview-link-revoke。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function revoke( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$count = count( self::tokens( $post->ID ) );
		delete_post_meta( $post->ID, self::META );
		return [
			'message' => 0 === $count ? '#' . $post->ID . ' 沒有預覽連結。' : '已撤銷 #' . $post->ID . ' 的 ' . $count . ' 條預覽連結。',
			'post_id' => $post->ID,
			'revoked' => $count,
		];
	}

	/**
	 * 預覽網址。
	 *
	 * @param \WP_Post $post  文章。
	 * @param string   $token 權杖原文。
	 */
	public static function url( \WP_Post $post, string $token ): string {
		$args = 'page' === $post->post_type
			? [ 'page_id' => $post->ID ]
			: [
				'p'         => $post->ID,
				'post_type' => $post->post_type,
			];
		$args[ self::QUERY_VAR ] = $token;
		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * 這篇的有效權杖紀錄。
	 *
	 * @param int $post_id 文章 ID。
	 * @return array<int, array{hash: string, expires: int, created: int, user: int}>
	 */
	public static function tokens( int $post_id ): array {
		$raw = get_post_meta( $post_id, self::META, true );
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $row ) {
			if ( is_array( $row ) && isset( $row['hash'], $row['expires'] ) && is_string( $row['hash'] ) && 64 === strlen( $row['hash'] ) ) {
				$out[] = [
					'hash'    => $row['hash'],
					'expires' => (int) $row['expires'],
					'created' => (int) ( $row['created'] ?? 0 ),
					'user'    => (int) ( $row['user'] ?? 0 ),
				];
			}
		}
		return $out;
	}

	/**
	 * 權杖對這篇是否有效（狀態也要還在可預覽的範圍）。
	 *
	 * @param \WP_Post $post  文章。
	 * @param string   $token 權杖原文。
	 */
	public static function valid( \WP_Post $post, string $token ): bool {
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $token ) || ! in_array( $post->post_status, self::STATUSES, true ) ) {
			return false;
		}
		$hash = hash( 'sha256', $token );
		$now  = time();
		foreach ( self::tokens( $post->ID ) as $row ) {
			if ( $row['expires'] > $now && hash_equals( $row['hash'], $hash ) ) {
				return true;
			}
		}
		return false;
	}

	/* ───────────── 前台 ───────────── */

	/**
	 * 註冊網址參數。
	 *
	 * @param string[] $vars 參數。
	 * @return string[]
	 */
	public static function query_vars( $vars ) {
		$vars   = is_array( $vars ) ? $vars : [];
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * 主查詢只查到一篇、權杖有效時，把它在這次查詢裡當成已發佈。
	 *
	 * @param \WP_Post[] $posts 結果。
	 * @param \WP_Query  $query 查詢。
	 * @return \WP_Post[]
	 */
	public static function posts_results( $posts, $query ) {
		if ( ! is_array( $posts ) || 1 !== count( $posts ) || ! $query instanceof \WP_Query || ! $query->is_main_query() || is_admin() ) {
			return $posts;
		}
		$token = (string) $query->get( self::QUERY_VAR );
		if ( '' === $token || ! ( $query->is_single() || $query->is_page() ) ) {
			return $posts;
		}
		$post = $posts[0];
		if ( ! $post instanceof \WP_Post || ! self::valid( $post, $token ) ) {
			return $posts;
		}
		self::$active      = true;
		$copy              = clone $post;
		$copy->post_status = 'publish';
		return [ $copy ];
	}

	/** 預覽頁不快取、不收錄、不帶 referrer。 */
	public static function template_redirect(): void {
		if ( ! self::$active ) {
			return;
		}
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow', true );
			header( 'Referrer-Policy: no-referrer', true );
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- 快取外掛共用常數
		}
	}

	/**
	 * 預覽頁加 noindex。
	 *
	 * @param array<string, mixed> $robots robots 指令。
	 * @return array<string, mixed>
	 */
	public static function wp_robots( $robots ) {
		if ( ! self::$active ) {
			return $robots;
		}
		$robots             = is_array( $robots ) ? $robots : [];
		$robots['noindex']  = true;
		$robots['nofollow'] = true;
		unset( $robots['index'], $robots['follow'] );
		return $robots;
	}

	/**
	 * 預覽中不做 canonical 轉址（轉到漂亮網址會丟掉權杖）。
	 *
	 * @param string|false $redirect 轉址目標。
	 * @return string|false
	 */
	public static function redirect_canonical( $redirect ) {
		return self::$active ? false : $redirect;
	}
}
