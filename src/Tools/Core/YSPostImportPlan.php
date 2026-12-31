<?php
/**
 * posts-import：逐列規劃（1.4.0；只讀）
 *
 * 權限、核准前驗證、核准條件、核准預覽、posts-import-preview、執行都用同一份規劃（build），判斷不會各寫一套：
 * - 比對：match_by=import_key（meta _ys_mcp_import_key，同一個類型裡唯一、不含垃圾桶，大小寫有分）／slug（同類型的代稱）／id；
 *   同一批裡同一個比對值、同一個類型的 import_key 都只能出現一次；上次中斷留下的半成品（YSPostImportPartial）當成不存在；
 * - 比對到的文章目前帳號不能編輯（edit_post）：一律回「找不到或沒有權限」，不回 ID、標題、狀態、hash、連結（略過的列也一樣）；
 * - 動作：找到 → on_existing=update 改、skip 略過；找不到 → 新建（match_by=id 找不到是錯誤）；
 * - 內文、標題、摘要的不安全 HTML 與區塊檢查：直接用 post-create／post-update 的驗證（YSPostTools::validate_create／validate_update）；
 * - 分類：YSPostImportTerms（ID、名稱、「父 > 子」路徑；create_missing_terms 才新建）；
 * - 主圖：網址（下載）或媒體 ID；網址的靜態檢查在這裡，完整的 SSRF 檢查在下載時（YSMediaUploader）；
 * - Rank Math：YSRankMathImport（重用 Rank Math 工具包的驗證與寫入）；
 * - 自訂欄位：欄位層（YSFieldRegistry::prepare，只讀）；
 * - 權限（forbidden，給 permission 回呼）與其他錯誤（errors，給驗證回呼）分開記；
 * - 要核准：最後狀態是發佈／排程／私密，或改到目前是發佈／排程／私密的文章（同 post-update 的條件核准精神：上線內容的改動要人看過）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Fields\YSFieldRegistry;
use YangSheep\MCP\Tools\RankMath\YSRankMathImport;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSPostImportPlan {

	/** 一次最多幾列。 */
	public const MAX_ROWS = 20;

	/** 匯入鍵的 meta。 */
	public const KEY_META = '_ys_mcp_import_key';

	/** 比對方式。 */
	public const MATCH_BY = [ 'import_key', 'slug', 'id' ];

	/** 已存在時。 */
	public const ON_EXISTING = [ 'skip', 'update' ];

	/** 可寫的狀態（同 post-create）。 */
	public const STATUSES = [ 'draft', 'pending', 'private', 'publish', 'future' ];

	/** 上線狀態：寫成這些、或改到目前是這些的文章要核准。 */
	public const LIVE = [ 'publish', 'future', 'private' ];

	/** 時間預算（秒）。 */
	public const BUDGET_DEFAULT = 20;
	public const BUDGET_MIN     = 2;
	public const BUDGET_MAX     = 40;

	/** PHP 執行時間上限要留的秒數（時間預算不超過上限減這個數；同 YS CART 匯入）。 */
	public const BUDGET_RESERVE = 15;

	/** 比對到但不能編輯、或找不到時的統一訊息（不透露文章存不存在、是哪一篇）。 */
	public const NO_ACCESS = '比對到的文章找不到或沒有權限';

	/**
	 * 同一個請求裡的規劃快取（權限、驗證、核准條件、預覽連續呼叫；執行一律重算）。
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $cache = [];

	/**
	 * 選項（套預設值）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{match_by: string, on_existing: string, create_missing_terms: bool, time_budget: int}
	 */
	public static function options( array $input ): array {
		$match  = isset( $input['match_by'] ) && in_array( $input['match_by'], self::MATCH_BY, true ) ? $input['match_by'] : 'import_key';
		$exists = isset( $input['on_existing'] ) && in_array( $input['on_existing'], self::ON_EXISTING, true ) ? $input['on_existing'] : 'skip';
		$budget = isset( $input['time_budget_seconds'] ) && is_numeric( $input['time_budget_seconds'] ) ? (int) $input['time_budget_seconds'] : self::BUDGET_DEFAULT;
		return [
			'match_by'             => $match,
			'on_existing'          => $exists,
			'create_missing_terms' => ! empty( $input['create_missing_terms'] ),
			'time_budget'          => self::budget( $budget ),
		];
	}

	/**
	 * 這次的時間預算（秒）：要求的值夾在 BUDGET_MIN～BUDGET_MAX，再不超過 PHP 執行時間上限減 BUDGET_RESERVE
	 * （同 YSCartImportRunner::budget；上限 0＝不限制，例如 WP-CLI）。
	 *
	 * @param int $requested 要求的秒數。
	 */
	public static function budget( int $requested ): int {
		$budget = max( self::BUDGET_MIN, min( self::BUDGET_MAX, $requested ) );
		$limit  = (int) ini_get( 'max_execution_time' );
		return $limit > 0 ? max( self::BUDGET_MIN, min( $budget, $limit - self::BUDGET_RESERVE ) ) : $budget;
	}

	/**
	 * 整批規劃。
	 *
	 * @param mixed $input 輸入。
	 * @param bool  $fresh 不用快取（執行時）。
	 * @return array{options: array<string, mixed>, rows: array<int, array<string, mixed>>, batch_errors: string[]}
	 */
	public static function build( $input, bool $fresh = false ): array {
		$input = is_array( $input ) ? $input : [];
		$key   = md5( (string) wp_json_encode( $input ) . '|' . get_current_user_id() );
		if ( ! $fresh && isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$opt   = self::options( $input );
		$rows  = isset( $input['rows'] ) && is_array( $input['rows'] ) ? array_values( $input['rows'] ) : [];
		$batch = [];
		if ( [] === $rows ) {
			$batch[] = 'rows 是空的：至少要有一列。';
		} elseif ( count( $rows ) > self::MAX_ROWS ) {
			$batch[] = '一次最多 ' . self::MAX_ROWS . ' 列（這次 ' . count( $rows ) . ' 列），請分批呼叫。';
			$rows    = [];
		}
		$plans   = [];
		$seen    = [];
		$targets = [];
		$keys    = [];
		foreach ( $rows as $i => $row ) {
			$plan = self::row( is_array( $row ) ? $row : [], (int) $i, $opt );
			if ( '' !== $plan['match_value'] ) {
				$dup = $plan['match_value'];
				if ( isset( $seen[ $dup ] ) ) {
					$plan['errors'][] = '跟第 ' . ( $seen[ $dup ] + 1 ) . ' 列的 ' . $opt['match_by'] . ' 相同（同一批同一個比對值只能出現一次）。';
				} else {
					$seen[ $dup ] = (int) $i;
				}
			}
			// 比對方式不是 import_key 時，要寫入的 import_key 在同一批同一個類型裡也不能重複（不然兩篇會拿到同一個鍵）。
			if ( 'import_key' !== $opt['match_by'] && '' !== $plan['import_key'] && in_array( $plan['action'], [ 'create', 'update' ], true ) ) {
				$k = $plan['post_type'] . '|' . $plan['import_key'];
				if ( isset( $keys[ $k ] ) ) {
					$plan['errors'][] = '跟第 ' . ( $keys[ $k ] + 1 ) . ' 列的 import_key 相同（同一批同一個類型的 import_key 只能出現一次）。';
				} else {
					$keys[ $k ] = (int) $i;
				}
			}
			if ( $plan['post'] instanceof \WP_Post && 'skip' !== $plan['action'] ) {
				$target = (int) $plan['post']->ID;
				if ( isset( $targets[ $target ] ) ) {
					$plan['errors'][] = '跟第 ' . ( $targets[ $target ] + 1 ) . ' 列改的是同一篇（#' . $target . '）。';
				} else {
					$targets[ $target ] = (int) $i;
				}
			}
			if ( [] !== $plan['errors'] ) {
				$plan['needs_approval'] = false;
			}
			$plans[] = $plan;
		}
		$out = [
			'options'      => $opt,
			'rows'         => $plans,
			'batch_errors' => $batch,
		];
		if ( count( self::$cache ) > 8 ) {
			self::$cache = [];
		}
		self::$cache[ $key ] = $out;
		return $out;
	}

	/** 清快取（測具、執行後）。 */
	public static function flush(): void {
		self::$cache = [];
	}

	/**
	 * 一列的規劃。
	 *
	 * @param array<string, mixed> $row 列。
	 * @param int                  $i   第幾列（0 起）。
	 * @param array<string, mixed> $opt 選項。
	 * @return array<string, mixed>
	 */
	private static function row( array $row, int $i, array $opt ): array {
		$p = [
			'index'          => $i,
			'action'         => '',
			'post'           => null,
			'post_type'      => '',
			'match'          => '',
			'match_value'    => '',
			'import_key'     => isset( $row['import_key'] ) && is_scalar( $row['import_key'] ) ? trim( (string) $row['import_key'] ) : '',
			'post_fields'    => [],
			'final_status'   => '',
			'author'         => 0,
			'taxonomies'     => [],
			'featured'       => null,
			'content_images' => [],
			'rank_math'      => [],
			'primary'        => [],
			'fields'         => [],
			'fields_before'  => [],
			'fields_after'   => [],
			'errors'         => [],
			'forbidden'      => [],
			'warnings'       => [],
			'needs_approval' => false,
			'title'          => isset( $row['title'] ) && is_scalar( $row['title'] ) ? (string) $row['title'] : '',
		];

		// ── 比對 ──
		$type_name = isset( $row['post_type'] ) && is_string( $row['post_type'] ) ? trim( $row['post_type'] ) : '';
		$found     = self::match( $row, $opt, $type_name );
		if ( is_string( $found ) ) {
			$p['errors'][] = $found;
			return $p;
		}
		$post             = $found['post'];
		$p['match']       = $found['match'];
		$p['match_value'] = $found['value'];
		if ( '' === $type_name ) {
			$type_name = $post instanceof \WP_Post ? $post->post_type : 'post';
		}
		$type = 'attachment' === $type_name ? new \WP_Error( 'ys_mcp_post_type_not_allowed', '媒體（attachment）不能用 posts-import 建立；圖片用 featured_image 或 media-sideload。' ) : YSPostTools::type_object( $type_name );
		if ( is_wp_error( $type ) ) {
			$p['errors'][] = $type->get_error_message();
			return $p;
		}
		$p['post_type'] = $type->name;
		if ( $post instanceof \WP_Post && $post->post_type !== $type->name ) {
			$p['errors'][] = $p['match'] . ' 找到的是 #' . $post->ID . '（類型 ' . $post->post_type . '），不是這一列的 ' . $type->name . '。';
			return $p;
		}
		if ( $post instanceof \WP_Post && 'trash' === $post->post_status ) {
			$p['errors'][] = $p['match'] . ' 找到的 #' . $post->ID . ' 在垃圾桶裡：請先從後台還原或永久刪除，再匯入。';
			return $p;
		}
		$p['post'] = $post;
		if ( $post instanceof \WP_Post ) {
			$p['action'] = 'update' === $opt['on_existing'] ? 'update' : 'skip';
			if ( '' === $p['title'] ) {
				$p['title'] = $post->post_title;
			}
		} elseif ( 'id' === $opt['match_by'] ) {
			$p['errors'][] = self::no_access( 'id #' . (int) ( $row['id'] ?? 0 ) ) . 'match_by=id 只能改既有的；要新建請用 import_key 或 slug 比對。';
			return $p;
		} else {
			$p['action'] = 'create';
		}
		if ( 'skip' === $p['action'] ) {
			return $p;
		}

		// 匯入鍵不能被同類型的別篇用掉（比對方式不是 import_key 時）；那一篇不能編輯時不說是哪一篇。
		if ( '' !== $p['import_key'] && 'import_key' !== $opt['match_by'] ) {
			$owner = self::find_by_key( $p['import_key'], $type->name );
			if ( is_string( $owner ) ) {
				$p['errors'][] = $owner;
			} elseif ( $owner instanceof \WP_Post && ( ! $post instanceof \WP_Post || $owner->ID !== $post->ID ) ) {
				$p['errors'][] = 'import_key 已經用在' . ( current_user_can( 'edit_post', $owner->ID ) ? ' #' . $owner->ID : '同類型的另一篇' ) . '，不能再給另一篇。';
			}
		}

		// 樂觀鎖。
		if ( $post instanceof \WP_Post && isset( $row['expected_hash'] ) && is_string( $row['expected_hash'] ) && '' !== $row['expected_hash'] && ! hash_equals( self::hash( $post ), $row['expected_hash'] ) ) {
			$p['errors'][] = 'content_changed：#' . $post->ID . ' 在 posts-import-preview 之後被改過（expected_hash 不對）。請重新預覽拿新的 hash。';
		}

		self::plan_post_fields( $p, $row, $type, $post );
		self::plan_author( $p, $row, $type, $post );
		self::plan_taxonomies( $p, $row, $type, $opt );
		self::plan_featured( $p, $row, $type );
		self::plan_content_images( $p, $row );
		self::plan_rank_math( $p, $row, $type, $post );
		self::plan_fields( $p, $row, $type, $post );

		// 文章本身的權限（同 post-create／post-update）。
		$check = $post instanceof \WP_Post
			? YSPostTools::can_update( [ 'post_id' => $post->ID ] + ( isset( $p['post_fields']['status'] ) ? [ 'status' => $p['post_fields']['status'] ] : [] ) )
			: YSPostTools::can_create( [ 'post_type' => $type->name, 'status' => $p['final_status'] ] );
		if ( true !== $check ) {
			$p['forbidden'][] = is_wp_error( $check ) ? $check->get_error_message() : '沒有權限。';
		}

		$p['needs_approval'] = in_array( $p['final_status'], self::LIVE, true ) || ( $post instanceof \WP_Post && in_array( $post->post_status, self::LIVE, true ) );
		return $p;
	}

	/**
	 * 找比對的文章。回字串＝錯誤。
	 *
	 * @param array<string, mixed> $row       列。
	 * @param array<string, mixed> $opt       選項。
	 * @param string               $type_name 列的類型（可能是空的）。
	 * @return array{post: \WP_Post|null, match: string, value: string}|string
	 */
	private static function match( array $row, array $opt, string $type_name ) {
		$type = '' !== $type_name ? $type_name : 'post';
		switch ( $opt['match_by'] ) {
			case 'id':
				$id = isset( $row['id'] ) && is_numeric( $row['id'] ) ? (int) $row['id'] : 0;
				if ( $id <= 0 ) {
					return 'match_by=id 時每一列都要有 id。';
				}
				$label = 'id #' . $id;
				$post  = get_post( $id );
				// 找不到、類型不開放、不能編輯、中斷留下且核對通過的半成品（執行時會移到垃圾桶）：同一句話（match_by=id 只能改既有的）。
				if ( ! $post instanceof \WP_Post || 'auto-draft' === $post->post_status || ! in_array( $post->post_type, YSPostTools::allowed_post_types(), true ) || ! current_user_can( 'edit_post', $post->ID ) || YSPostImportPartial::is_partial( (int) $post->ID ) ) {
					return self::no_access( $label ) . 'match_by=id 只能改既有的；要新建請用 import_key 或 slug 比對。';
				}
				return [
					'post'  => $post,
					'match' => $label,
					'value' => 'id:' . $id,
				];
			case 'slug':
				$raw  = isset( $row['slug'] ) && is_scalar( $row['slug'] ) ? (string) $row['slug'] : '';
				$slug = sanitize_title( $raw );
				if ( '' === $slug ) {
					return 'match_by=slug 時每一列都要有 slug（網址代稱）。';
				}
				$label = 'slug「' . $slug . '」';
				$posts = get_posts(
					[
						'name'             => $slug,
						'post_type'        => $type,
						'post_status'      => self::STATUSES,
						'numberposts'      => 3,
						'orderby'          => 'ID',
						'order'            => 'ASC',
						'suppress_filters' => true,
						'no_found_rows'    => true,
					]
				);
				// 中斷留下的半成品當成不存在（YSPostImportPartial）。
				$posts = array_values( array_filter( $posts, static fn( $p ): bool => $p instanceof \WP_Post && ! YSPostImportPartial::is_partial( (int) $p->ID ) ) );
				if ( count( $posts ) > 1 ) {
					return $label . '在 ' . $type . ' 有不只一篇' . self::editable_ids( $posts ) . '，請改用 id 或 import_key 比對。';
				}
				$post = $posts[0] ?? null;
				if ( $post instanceof \WP_Post && ! current_user_can( 'edit_post', $post->ID ) ) {
					return self::no_access( $label );
				}
				return [
					'post'  => $post,
					'match' => $label,
					'value' => 'slug:' . $type . ':' . $slug,
				];
			default:
				$key = isset( $row['import_key'] ) && is_scalar( $row['import_key'] ) ? trim( (string) $row['import_key'] ) : '';
				if ( '' === $key ) {
					return 'match_by=import_key 時每一列都要有 import_key（來源資料的唯一編號，例：原站文章 ID 或網址）。';
				}
				$label = 'import_key「' . mb_substr( $key, 0, 60 ) . '」';
				$post  = self::find_by_key( $key, $type );
				if ( is_string( $post ) ) {
					return $post;
				}
				if ( $post instanceof \WP_Post && ! current_user_can( 'edit_post', $post->ID ) ) {
					return self::no_access( $label );
				}
				return [
					'post'  => $post,
					'match' => $label,
					'value' => 'key:' . $type . ':' . $key,
				];
		}
	}

	/**
	 * 統一的「找不到或沒有權限」訊息（只帶這一列自己給的比對值）。
	 *
	 * @param string $label 比對值的說明。
	 */
	private static function no_access( string $label ): string {
		return self::NO_ACCESS . '（' . $label . '）。';
	}

	/**
	 * 不只一篇時列出目前帳號能編輯的那幾篇（不能編輯的不列 ID）。
	 *
	 * @param \WP_Post[] $posts 文章。
	 */
	private static function editable_ids( array $posts ): string {
		$ids = [];
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && current_user_can( 'edit_post', $post->ID ) ) {
				$ids[] = '#' . $post->ID;
			}
		}
		return [] === $ids ? '' : '（你能編輯的：' . implode( '、', $ids ) . '）';
	}

	/**
	 * 一列的 fields 會清空或縮短的欄位（只有更新既有文章會有；新建沒有舊值）。判斷沿用 fields-update（YSFieldTools::destructive_names）。
	 *
	 * @param array<string, mixed> $r 列的規劃。
	 * @return string[]
	 */
	public static function cleared_fields( array $r ): array {
		if ( 'update' !== $r['action'] || ! $r['post'] instanceof \WP_Post || [] === $r['fields_after'] ) {
			return [];
		}
		return YSFieldTools::destructive_names(
			'post',
			(string) $r['post_type'],
			(int) $r['post']->ID,
			[
				'before' => $r['fields_before'],
				'after'  => $r['fields_after'],
			]
		);
	}

	/**
	 * 用匯入鍵找文章：同一個類型、不含垃圾桶與自動草稿，大小寫有分（meta key 用 BINARY 比對；值在資料庫比對後再用 PHP 嚴格核對）。回字串＝錯誤（不只一篇）。
	 *
	 * @param string $key       匯入鍵。
	 * @param string $post_type 類型。
	 * @return \WP_Post|null|string
	 */
	public static function find_by_key( string $key, string $post_type ) {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND BINARY m.meta_key = %s AND m.meta_value = %s AND p.post_type = %s AND p.post_status NOT IN ( 'trash', 'auto-draft' ) ORDER BY p.ID ASC LIMIT 50",
				self::KEY_META,
				self::KEY_META,
				$key,
				$post_type
			)
		);
		$ids = [];
		foreach ( (array) $rows as $row ) {
			// 資料庫的定序不分大小寫、尾端空白也算相等：這裡逐字核對。中斷留下的半成品當成不存在（YSPostImportPartial）。
			if ( isset( $row->meta_value ) && $key === (string) $row->meta_value && ! YSPostImportPartial::is_partial( (int) $row->ID ) ) {
				$ids[ (int) $row->ID ] = (int) $row->ID;
			}
		}
		$ids = array_values( $ids );
		if ( count( $ids ) > 1 ) {
			$posts = array_filter( array_map( 'get_post', $ids ) );
			return 'import_key「' . mb_substr( $key, 0, 60 ) . '」在 ' . $post_type . ' 對到不只一篇' . self::editable_ids( $posts ) . '，請改用 id 比對，或先用 post-meta 工具整理。';
		}
		$post = [] !== $ids ? get_post( $ids[0] ) : null;
		return $post instanceof \WP_Post ? $post : null;
	}

	/**
	 * 樂觀鎖的 hash（posts-import-preview 回給 AI，列的 expected_hash 帶回來）。
	 *
	 * @param \WP_Post $post 文章。
	 */
	public static function hash( \WP_Post $post ): string {
		return md5( $post->post_modified_gmt . '|' . $post->post_status . '|' . md5( $post->post_content ) . '|' . $post->post_title . '|' . $post->post_excerpt . '|' . $post->post_name );
	}

	/**
	 * 標題、內文、摘要、代稱、狀態、日期。
	 *
	 * @param array<string, mixed> $p    規劃（傳參考）。
	 * @param array<string, mixed> $row  列。
	 * @param \WP_Post_Type        $type 類型。
	 * @param \WP_Post|null        $post 既有文章。
	 */
	private static function plan_post_fields( array &$p, array $row, \WP_Post_Type $type, ?\WP_Post $post ): void {
		$fields = [];
		foreach ( [ 'title', 'content', 'excerpt' ] as $key ) {
			if ( array_key_exists( $key, $row ) && is_string( $row[ $key ] ) ) {
				$fields[ $key ] = $row[ $key ];
			}
		}
		if ( isset( $row['slug'] ) && is_scalar( $row['slug'] ) && '' !== trim( (string) $row['slug'] ) ) {
			$slug = sanitize_title( (string) $row['slug'] );
			if ( '' === $slug ) {
				$p['errors'][] = 'slug「' . mb_substr( (string) $row['slug'], 0, 60 ) . '」轉成網址代稱後是空的。';
			} elseif ( ! $post instanceof \WP_Post || $slug !== $post->post_name ) {
				$fields['slug'] = $slug;
			}
		}
		if ( isset( $row['status'] ) && is_string( $row['status'] ) && '' !== $row['status'] ) {
			if ( ! in_array( $row['status'], self::STATUSES, true ) ) {
				$p['errors'][] = 'status 只能是：' . implode( '、', self::STATUSES ) . '。';
			} elseif ( ! $post instanceof \WP_Post || $row['status'] !== $post->post_status ) {
				$fields['status'] = $row['status'];
			}
		}
		if ( isset( $row['date'] ) && is_string( $row['date'] ) && '' !== trim( $row['date'] ) ) {
			$date = trim( $row['date'] );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $date ) ) {
				$p['errors'][] = 'date 格式要是 YYYY-MM-DD HH:MM:SS（網站時區）。';
			} else {
				$fields['date'] = $date;
			}
		}
		if ( ! $post instanceof \WP_Post && '' === trim( (string) ( $fields['title'] ?? '' ) ) ) {
			$p['errors'][] = '新建要有 title。';
		}
		$final = $fields['status'] ?? ( $post instanceof \WP_Post ? $post->post_status : 'draft' );
		if ( 'future' === $final && ! isset( $fields['date'] ) && ( ! $post instanceof \WP_Post || 'future' !== $post->post_status ) ) {
			$p['errors'][] = '排程發佈（status=future）要一起給 date。';
		}
		if ( 'future' === $final && isset( $fields['date'] ) && strtotime( get_gmt_from_date( str_replace( 'T', ' ', $fields['date'] ) ) . ' UTC' ) <= time() ) {
			$p['warnings'][] = __( 'date 已經過了：status=future 會被 WordPress 直接發佈。', 'ys-mcp' );
		}
		$p['final_status'] = $final;
		$p['post_fields']  = $fields;

		// 不安全 HTML、區塊檢查（同 post-create／post-update；update 跟資料庫舊值比）。
		$check = array_intersect_key( $fields, array_flip( [ 'title', 'content', 'excerpt' ] ) );
		if ( [] !== $check ) {
			$result = $post instanceof \WP_Post
				? YSPostTools::validate_update( [ 'post_id' => $post->ID ] + $check )
				: YSPostTools::validate_create( [ 'post_type' => $type->name ] + $check );
			if ( is_wp_error( $result ) ) {
				$p['errors'][] = $result->get_error_message();
			}
		}
	}

	/**
	 * 作者：使用者 ID、登入帳號、Email 或代稱；要有這個類型的編輯權限；設成別人要 edit_others_posts。
	 *
	 * @param array<string, mixed> $p    規劃（傳參考）。
	 * @param array<string, mixed> $row  列。
	 * @param \WP_Post_Type        $type 類型。
	 * @param \WP_Post|null        $post 既有文章。
	 */
	private static function plan_author( array &$p, array $row, \WP_Post_Type $type, ?\WP_Post $post ): void {
		if ( ! isset( $row['author'] ) || '' === $row['author'] || ( ! is_int( $row['author'] ) && ! is_string( $row['author'] ) ) ) {
			return;
		}
		$user  = self::find_user( $row['author'] );
		$lists = current_user_can( 'list_users' );
		// 沒有 list_users 的帳號：找不到與不能當作者同一句話，不透露帳號存不存在、有什麼權限。
		$vague = '找不到可以當作者的使用者「' . mb_substr( (string) $row['author'], 0, 60 ) . '」（沒有 list_users 權限時只能給使用者 ID，而且他要能編輯' . $type->labels->name . '）。';
		if ( ! $user instanceof \WP_User ) {
			$p['errors'][] = $lists ? '找不到作者「' . mb_substr( (string) $row['author'], 0, 60 ) . '」（給使用者 ID、登入帳號或 Email）。' : $vague;
			return;
		}
		if ( ! user_can( $user, $type->cap->edit_posts ) ) {
			$p['errors'][] = $lists ? '作者 #' . $user->ID . ' 沒有編輯' . $type->labels->name . '的權限，不能當作者。' : $vague;
			return;
		}
		$current = $post instanceof \WP_Post ? (int) $post->post_author : get_current_user_id();
		if ( $user->ID === $current ) {
			return;
		}
		$p['author'] = (int) $user->ID;
		if ( $user->ID !== get_current_user_id() || $post instanceof \WP_Post ) {
			$check = YSPermission::cap( $type->cap->edit_others_posts, '把作者設成別人' );
			if ( true !== $check ) {
				$p['forbidden'][] = $check->get_error_message();
			}
		}
	}

	/**
	 * 找使用者：ID 一律可以；登入帳號、Email、代稱只給有 list_users 的帳號（不然可以拿來試出誰有帳號）。
	 *
	 * @param int|string $who ID、登入帳號、Email、代稱。
	 */
	private static function find_user( $who ): ?\WP_User {
		if ( is_int( $who ) || ctype_digit( trim( (string) $who ) ) ) {
			$user = get_userdata( (int) $who );
			return $user instanceof \WP_User ? $user : null;
		}
		if ( ! current_user_can( 'list_users' ) ) {
			return null;
		}
		$who = trim( (string) $who );
		foreach ( false !== strpos( $who, '@' ) ? [ 'email', 'login' ] : [ 'login', 'slug' ] as $field ) {
			$user = get_user_by( $field, $who );
			if ( $user instanceof \WP_User ) {
				return $user;
			}
		}
		return null;
	}

	/**
	 * 分類法。
	 *
	 * @param array<string, mixed> $p    規劃（傳參考）。
	 * @param array<string, mixed> $row  列。
	 * @param \WP_Post_Type        $type 類型。
	 * @param array<string, mixed> $opt  選項。
	 */
	private static function plan_taxonomies( array &$p, array $row, \WP_Post_Type $type, array $opt ): void {
		if ( ! isset( $row['taxonomies'] ) || ! is_array( $row['taxonomies'] ) ) {
			return;
		}
		foreach ( $row['taxonomies'] as $tax => $items ) {
			$tax  = (string) $tax;
			$plan = YSPostImportTerms::plan_taxonomy( $type->name, $tax, is_array( $items ) ? $items : [ $items ], (bool) $opt['create_missing_terms'] );
			foreach ( $plan['errors'] as $error ) {
				$p['errors'][] = 'taxonomies.' . $error;
			}
			$object = get_taxonomy( $tax );
			if ( $object instanceof \WP_Taxonomy && [] === $plan['errors'] ) {
				$check = YSPermission::cap( $object->cap->assign_terms, '設定' . $object->labels->name );
				if ( true !== $check ) {
					$p['forbidden'][] = $check->get_error_message();
				}
				if ( $plan['creates'] > 0 ) {
					$check = YSPermission::cap( $object->cap->manage_terms, '新建' . $object->labels->name );
					if ( true !== $check ) {
						$p['forbidden'][] = $check->get_error_message();
					}
				}
			}
			$p['taxonomies'][ $tax ] = $plan;
		}
	}

	/**
	 * 主圖。
	 *
	 * @param array<string, mixed> $p    規劃（傳參考）。
	 * @param array<string, mixed> $row  列。
	 * @param \WP_Post_Type        $type 類型。
	 */
	private static function plan_featured( array &$p, array $row, \WP_Post_Type $type ): void {
		if ( ! isset( $row['featured_image'] ) || ! is_array( $row['featured_image'] ) ) {
			return;
		}
		$fi    = $row['featured_image'];
		$url   = isset( $fi['url'] ) && is_string( $fi['url'] ) ? trim( $fi['url'] ) : '';
		$id    = isset( $fi['attachment_id'] ) && is_numeric( $fi['attachment_id'] ) ? (int) $fi['attachment_id'] : null;
		$alt   = isset( $fi['alt'] ) && is_string( $fi['alt'] ) ? trim( $fi['alt'] ) : '';
		$title = isset( $fi['title'] ) && is_string( $fi['title'] ) ? trim( $fi['title'] ) : '';
		if ( '' !== $url && null !== $id ) {
			$p['errors'][] = 'featured_image 只能給 url 或 attachment_id 其中一個。';
			return;
		}
		if ( '' === $url && null === $id ) {
			$p['errors'][] = 'featured_image 要有 url（下載）或 attachment_id（已在媒體庫；0＝移除主圖）。';
			return;
		}
		if ( ! post_type_supports( $p['post_type'], 'thumbnail' ) ) {
			$p['errors'][] = $type->labels->name . '不支援精選圖片（featured_image）。';
			return;
		}
		// 1.4.0 第五次審查 F1：替代文字與標題也不收會讀資料的短代碼（存進附件，會被動態標籤、巨集接出去；給 attachment_id 時跟媒體目前的替代文字比）。
		$old_alt = null !== $id && $id > 0 && metadata_exists( 'post', $id, '_wp_attachment_image_alt' ) ? [ 'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ] : null;
		$sc      = \YangSheep\MCP\Security\YSShortcodeGuard::check_value(
			[
				'alt'   => $alt,
				'title' => $title,
			],
			$old_alt,
			'featured_image'
		);
		if ( is_wp_error( $sc ) ) {
			$p['errors'][] = $sc->get_error_message();
			return;
		}
		$p['warnings'] = array_merge( $p['warnings'], $sc );
		if ( '' !== $url ) {
			$bad = YSPostImportMedia::static_url_error( $url );
			if ( '' !== $bad ) {
				$p['errors'][] = 'featured_image.url：' . $bad;
				return;
			}
			$check = YSPermission::cap( 'upload_files', '下載圖片到媒體庫' );
			if ( true !== $check ) {
				$p['forbidden'][] = $check->get_error_message();
			}
			$p['featured'] = [
				'mode'   => 'url',
				'url'    => $url,
				'id'     => 0,
				'reuse'  => YSPostImportMedia::find_by_source( $url ),
				'alt'    => $alt,
				'title'  => $title,
			];
			return;
		}
		if ( 0 === $id ) {
			$p['featured'] = [
				'mode' => 'remove',
				'url'  => '',
				'id'   => 0,
				'alt'  => '',
				'title' => '',
			];
			return;
		}
		if ( $id < 0 || 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) ) {
			$p['errors'][] = 'featured_image.attachment_id：媒體 #' . $id . ' 不存在或不是圖片。';
			return;
		}
		if ( '' !== $alt ) {
			$check = YSPermission::object_cap( 'edit_post', $id, '修改媒體 #' . $id . ' 的替代文字' );
			if ( true !== $check ) {
				$p['forbidden'][] = $check->get_error_message();
			}
		}
		$p['featured'] = [
			'mode'  => 'id',
			'url'   => '',
			'id'    => $id,
			'alt'   => $alt,
			'title' => '',
		];
	}

	/**
	 * 內文圖片下載。
	 *
	 * @param array<string, mixed> $p   規劃（傳參考）。
	 * @param array<string, mixed> $row 列。
	 */
	private static function plan_content_images( array &$p, array $row ): void {
		if ( empty( $row['download_content_images'] ) ) {
			return;
		}
		if ( ! isset( $p['post_fields']['content'] ) ) {
			$p['warnings'][] = __( 'download_content_images 只處理這一列送來的 content；這一列沒有 content，略過。', 'ys-mcp' );
			return;
		}
		$found = YSPostImportMedia::content_images( (string) $p['post_fields']['content'] );
		if ( [] !== $found['extra'] ) {
			$p['warnings'][] = sprintf( /* translators: 1: 圖片張數 2: 上限 */ __( '內文有 %1$s 張外部圖片，每列只下載前 %2$s 張，其餘保留原網址。', 'ys-mcp' ), count( $found['urls'] ) + count( $found['extra'] ), YSPostImportMedia::MAX_CONTENT_IMAGES );
		}
		foreach ( $found['urls'] as $url ) {
			$bad = YSPostImportMedia::static_url_error( 0 === strpos( $url, '//' ) ? 'https:' . $url : $url );
			if ( '' !== $bad ) {
				$p['warnings'][] = sprintf( /* translators: 1: 圖片網址 2: 原因 */ __( '內文圖片 %1$s 不會下載（%2$s），保留原網址。', 'ys-mcp' ), mb_substr( $url, 0, 120 ), $bad );
			}
		}
		if ( [] !== $found['urls'] ) {
			$check = YSPermission::cap( 'upload_files', '下載內文圖片到媒體庫' );
			if ( true !== $check ) {
				$p['forbidden'][] = $check->get_error_message();
			}
		}
		$p['content_images'] = $found['urls'];
	}

	/**
	 * Rank Math。
	 *
	 * @param array<string, mixed> $p    規劃（傳參考）。
	 * @param array<string, mixed> $row  列。
	 * @param \WP_Post_Type        $type 類型。
	 * @param \WP_Post|null        $post 既有文章。
	 */
	private static function plan_rank_math( array &$p, array $row, \WP_Post_Type $type, ?\WP_Post $post ): void {
		if ( ! isset( $row['rank_math'] ) || ! is_array( $row['rank_math'] ) ) {
			return;
		}
		$rm    = YSRankMathImport::clean( $row['rank_math'] );
		$check = YSRankMathImport::check( $rm, $type->name );
		foreach ( $check['errors'] as $error ) {
			$p['errors'][] = $error;
		}
		$p['warnings'] = array_merge( $p['warnings'], $check['warnings'] );
		if ( [] === $rm || ! YSRankMathImport::active() || [] !== $check['errors'] ) {
			return;
		}
		foreach ( YSRankMathImport::caps( $rm ) as $cap => $what ) {
			$allowed = YSPermission::cap( $cap, $what );
			if ( true !== $allowed ) {
				$p['forbidden'][] = $allowed->get_error_message();
			}
		}
		if ( isset( $rm['primary_terms'] ) && is_array( $rm['primary_terms'] ) ) {
			foreach ( $rm['primary_terms'] as $tax => $ref ) {
				$resolved = self::primary_ref( $p, (string) $tax, $ref, $post );
				if ( is_string( $resolved ) ) {
					$p['errors'][] = 'rank_math.primary_terms.' . $tax . '：' . $resolved;
					continue;
				}
				$p['primary'][ (string) $tax ] = $resolved;
			}
			unset( $rm['primary_terms'] );
		}
		$p['rank_math'] = $rm;
	}

	/**
	 * 主要分類的參照：要在這一列的 taxonomies 裡（或更新時已經掛在這篇）。
	 *
	 * @param array<string, mixed> $p    規劃。
	 * @param string               $tax  分類法。
	 * @param mixed                $ref  ID 或路徑。
	 * @param \WP_Post|null        $post 既有文章。
	 * @return array{id: int, label: string}|string
	 */
	private static function primary_ref( array $p, string $tax, $ref, ?\WP_Post $post ) {
		$is_id = is_int( $ref ) || ( is_string( $ref ) && ctype_digit( trim( $ref ) ) );
		$label = $is_id ? '' : self::norm_label( (string) $ref );
		if ( isset( $p['taxonomies'][ $tax ] ) ) {
			foreach ( $p['taxonomies'][ $tax ]['items'] as $item ) {
				if ( ( $is_id && (int) $ref > 0 && (int) $item['term_id'] === (int) $ref ) || ( ! $is_id && self::norm_label( (string) $item['label'] ) === $label ) ) {
					return [
						'id'    => (int) $item['term_id'],
						'label' => (string) $item['label'],
					];
				}
			}
			return '「' . mb_substr( (string) $ref, 0, 60 ) . '」不在這一列的 taxonomies.' . $tax . ' 裡。';
		}
		if ( ! $post instanceof \WP_Post ) {
			return '主要分類要在這一列的 taxonomies.' . $tax . ' 裡一起給。';
		}
		$current = wp_get_object_terms( $post->ID, $tax, [ 'fields' => 'all' ] );
		foreach ( is_array( $current ) ? $current : [] as $term ) {
			if ( ( $is_id && (int) $term->term_id === (int) $ref ) || ( ! $is_id && ( self::norm_label( YSPostImportTerms::path_label( $term ) ) === $label || self::norm_label( $term->name ) === $label ) ) ) {
				return [
					'id'    => (int) $term->term_id,
					'label' => YSPostImportTerms::path_label( $term ),
				];
			}
		}
		return '「' . mb_substr( (string) $ref, 0, 60 ) . '」沒有掛在 #' . $post->ID . '（主要分類要是這篇的分類之一）。';
	}

	/**
	 * 路徑比對用的正規化（小寫、「>」前後空白統一）。
	 *
	 * @param string $label 路徑。
	 */
	public static function norm_label( string $label ): string {
		return mb_strtolower( implode( ' > ', array_map( 'trim', explode( '>', trim( $label ) ) ) ) );
	}

	/**
	 * 自訂欄位（欄位層）。
	 *
	 * @param array<string, mixed> $p    規劃（傳參考）。
	 * @param array<string, mixed> $row  列。
	 * @param \WP_Post_Type        $type 類型。
	 * @param \WP_Post|null        $post 既有文章。
	 */
	private static function plan_fields( array &$p, array $row, \WP_Post_Type $type, ?\WP_Post $post ): void {
		if ( ! isset( $row['fields'] ) || ! is_array( $row['fields'] ) || [] === $row['fields'] ) {
			return;
		}
		$prep = self::fields_prepare( $type->name, $post instanceof \WP_Post ? $post->ID : 0, $row['fields'] );
		foreach ( $prep['errors'] as $error ) {
			$p['errors'][] = 'fields.' . $error;
		}
		$p['warnings'] = array_merge( $p['warnings'], $prep['warnings'] );
		$p['fields']   = $row['fields'];
		// 給預覽與核准單的舊值 → 新值（欄位層已照 AI 可見的規則遮蔽）。
		$full                 = is_array( $prep['prepared'] ) ? $prep['prepared'] : [];
		$p['fields_before']   = (array) ( $full['before'] ?? [] );
		$p['fields_after']    = (array) ( $full['after'] ?? [] );
	}

	/**
	 * 欄位層的準備（只讀）。欄位層還沒有時一律錯誤。
	 *
	 * @param string               $post_type 類型。
	 * @param int                  $post_id   文章 ID（新建時 0）。
	 * @param array<string, mixed> $values    欄位值。
	 * @return array{prepared: mixed, errors: string[], warnings: string[]}
	 */
	public static function fields_prepare( string $post_type, int $post_id, array $values ): array {
		if ( ! class_exists( YSFieldRegistry::class ) ) {
			return [
				'prepared' => null,
				'errors'   => [ '這個版本還沒有自訂欄位層，fields 不能用（其他欄位照常匯入請拿掉 fields）。' ],
				'warnings' => [],
			];
		}
		$out = YSFieldRegistry::prepare( 'post', $post_type, $post_id, $values, [ 'source' => 'posts-import' ] );
		if ( is_wp_error( $out ) ) {
			return [
				'prepared' => null,
				'errors'   => [ $out->get_error_message() ],
				'warnings' => [],
			];
		}
		$out      = is_array( $out ) ? $out : [];
		$errors   = [];
		$warnings = [];
		foreach ( (array) ( $out['errors'] ?? [] ) as $error ) {
			// 欄位層的錯誤是 { name, code, message }（物件層的 name 是空字串）。
			if ( is_array( $error ) ) {
				$name     = isset( $error['name'] ) && is_scalar( $error['name'] ) ? (string) $error['name'] : '';
				$message  = isset( $error['message'] ) && is_scalar( $error['message'] ) ? (string) $error['message'] : (string) ( $error['code'] ?? '欄位不合規。' );
				$errors[] = ( '' !== $name && false === strpos( $message, $name ) ? $name . '：' : '' ) . $message;
			} else {
				$errors[] = (string) $error;
			}
		}
		foreach ( (array) ( $out['warnings'] ?? [] ) as $warning ) {
			$warnings[] = is_scalar( $warning ) ? (string) $warning : (string) wp_json_encode( $warning );
		}
		if ( ! empty( $out['props'] ) ) {
			$warnings[] = sprintf( /* translators: %s: 欄位名單 */ __( 'fields 裡的 %s 是文章本身的欄位，請放在列的對應欄位（title、content…），這裡不寫。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_map( 'strval', array_keys( (array) $out['props'] ) ) ) );
		}
		return [
			'prepared' => $out,
			'errors'   => $errors,
			'warnings' => $warnings,
		];
	}

	/**
	 * 欄位層寫入（執行時用真的文章 ID 重新準備，再把 prepare() 整個回傳值交給 commit()；commit 失敗時欄位層自己還原它寫過的）。
	 *
	 * @param string               $post_type 類型。
	 * @param int                  $post_id   文章 ID。
	 * @param array<string, mixed> $values    欄位值。
	 * @return array{written: string[], warnings: string[]}|\WP_Error
	 */
	public static function fields_commit( string $post_type, int $post_id, array $values ) {
		$prep = self::fields_prepare( $post_type, $post_id, $values );
		if ( [] !== $prep['errors'] ) {
			return new \WP_Error( 'ys_mcp_fields_invalid', 'fields：' . implode( '；', $prep['errors'] ) );
		}
		$full = is_array( $prep['prepared'] ) ? $prep['prepared'] : [];
		$done = YSFieldRegistry::commit( 'post', $post_type, $post_id, $full );
		if ( is_wp_error( $done ) ) {
			return new \WP_Error( (string) $done->get_error_code(), 'fields：' . $done->get_error_message() );
		}
		return [
			'written'  => array_values( array_map( 'strval', array_keys( (array) ( $full['after'] ?? [] ) ) ) ),
			'warnings' => $prep['warnings'],
		];
	}
}
