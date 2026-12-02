<?php
/**
 * multilingual：讀字串、搜尋字串、寫譯文、偵測頁面字串
 *
 * TP 的字串：原文表 trp_original_strings；原文與文章的關聯在 trp_original_meta（meta_key=post_parent_id、
 * meta_value=文章 ID，只有 the_content／標題這類被 TP 包成 trp-post-container 的字串才有）；各語言的譯文在
 * trp_dictionary_{預設}_{目標}，以 original_id 對回原文。同一段原文多頁共用同一筆。
 *
 * 讀取一律 $wpdb（不走 WP_Query，避開 ys-tp content_rules 的 pre_get_posts 排除）；表名經 TP 的 get_table_name*() 取得。
 *
 * @package YangSheep\MCP\Tools\Multilingual
 */

namespace YangSheep\MCP\Tools\Multilingual;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSMultilingualStrings {

	/** 一篇文章最多處理的字串數（超過就截斷並註明）。 */
	public const MAX_POST_STRINGS = 5000;

	/** IN 查詢每批 ID 數。 */
	private const CHUNK = 500;

	/* ───────────── 權限 ───────────── */

	/**
	 * TP 翻譯權限。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return true|\WP_Error
	 */
	public static function can_translate( $input = null ) {
		unset( $input );
		return YSPermission::cap( YSMultilingualEnv::translating_cap(), '使用 TranslatePress 翻譯' );
	}

	/**
	 * TP 翻譯權限＋這篇的 edit_post。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_translate_post( $input = null ) {
		$check = self::can_translate();
		if ( true !== $check ) {
			return $check;
		}
		$post = YSMultilingualEnv::resolve_post( YSPermission::int_arg( $input, 'post_id' ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return YSPermission::object_cap( 'edit_post', $post->ID, '編輯這篇內容' );
	}

	/* ───────────── 共用：一篇文章的字串 ───────────── */

	/**
	 * 一篇文章在某語言的所有字串（依 original_id 排序）。
	 *
	 * @param int    $post_id  文章 ID。
	 * @param string $language 目標語言。
	 * @return array{rows: array<int, array<string, mixed>>, truncated: bool}
	 */
	public static function post_rows( int $post_id, string $language ): array {
		global $wpdb;
		$meta = YSMultilingualEnv::original_meta_table();
		if ( '' === $meta ) {
			return [ 'rows' => [], 'truncated' => false ];
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 表名來自 TP
		$ids       = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT original_id FROM {$meta} WHERE meta_key = %s AND meta_value = %s ORDER BY original_id ASC", YSMultilingualEnv::META_POST_PARENT, (string) $post_id ) ) );
		$truncated = count( $ids ) > self::MAX_POST_STRINGS;
		if ( $truncated ) {
			$ids = array_slice( $ids, 0, self::MAX_POST_STRINGS );
		}
		return [
			'rows'      => self::rows_for_originals( $ids, $language ),
			'truncated' => $truncated,
		];
	}

	/**
	 * 一組 original_id 在某語言的字串（原文、目前譯文、狀態、共用篇數）。
	 *
	 * @param int[]  $original_ids original_id。
	 * @param string $language     目標語言。
	 * @return array<int, array<string, mixed>> 依 original_id 排序。
	 */
	public static function rows_for_originals( array $original_ids, string $language ): array {
		$original_ids = array_values( array_unique( array_filter( array_map( 'intval', $original_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( [] === $original_ids ) {
			return [];
		}
		sort( $original_ids );
		$originals = self::originals( $original_ids );
		$dict      = self::dictionary_rows( $original_ids, $language );
		$shared    = self::shared_counts( $original_ids );

		$rows = [];
		foreach ( $original_ids as $oid ) {
			if ( ! isset( $originals[ $oid ] ) ) {
				continue; // 原文已被 TP 清掉的孤兒關聯
			}
			$d      = $dict[ $oid ] ?? null;
			$rows[] = [
				'original_id'     => $oid,
				'original'        => $originals[ $oid ],
				'dictionary_id'   => $d ? (int) $d['id'] : 0,
				'translated'      => $d && null !== $d['translated'] ? (string) $d['translated'] : '',
				'status'          => $d ? (int) $d['status'] : YSMultilingualEnv::STATUS_NOT_TRANSLATED,
				'block_type'      => $d ? (int) $d['block_type'] : 0,
				'shared_by_posts' => $shared[ $oid ] ?? 0,
			];
		}
		return $rows;
	}

	/**
	 * 原文。
	 *
	 * @param int[] $ids original_id。
	 * @return array<int, string>
	 */
	public static function originals( array $ids ): array {
		global $wpdb;
		$table = YSMultilingualEnv::original_table();
		$out   = [];
		if ( '' === $table ) {
			return $out;
		}
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 表名來自 TP、ID 已轉整數
			foreach ( (array) $wpdb->get_results( "SELECT id, original FROM {$table} WHERE id IN ({$in})", ARRAY_A ) as $row ) {
				$out[ (int) $row['id'] ] = (string) $row['original'];
			}
		}
		return $out;
	}

	/**
	 * 字典列（同一個 original_id 有多列時取 id 最大的）。
	 *
	 * @param int[]  $ids      original_id。
	 * @param string $language 目標語言。
	 * @return array<int, array<string, mixed>>
	 */
	public static function dictionary_rows( array $ids, string $language ): array {
		global $wpdb;
		$table = YSMultilingualEnv::dictionary_table( $language );
		$out   = [];
		if ( '' === $table ) {
			return $out;
		}
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 表名來自 TP、ID 已轉整數
			foreach ( (array) $wpdb->get_results( "SELECT id, original_id, original, translated, status, block_type FROM {$table} WHERE original_id IN ({$in}) ORDER BY id ASC", ARRAY_A ) as $row ) {
				$out[ (int) $row['original_id'] ] = $row;
			}
		}
		return $out;
	}

	/**
	 * 每個 original_id 關聯幾篇文章。
	 *
	 * @param int[] $ids original_id。
	 * @return array<int, int>
	 */
	public static function shared_counts( array $ids ): array {
		global $wpdb;
		$meta = YSMultilingualEnv::original_meta_table();
		$out  = [];
		if ( '' === $meta ) {
			return $out;
		}
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 表名來自 TP、ID 已轉整數
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT original_id, COUNT(DISTINCT meta_value) AS c FROM {$meta} WHERE meta_key = %s AND original_id IN ({$in}) GROUP BY original_id", YSMultilingualEnv::META_POST_PARENT ), ARRAY_A );
			foreach ( $rows as $row ) {
				$out[ (int) $row['original_id'] ] = (int) $row['c'];
			}
		}
		return $out;
	}

	/**
	 * 每個 original_id 關聯的文章 ID。
	 *
	 * @param int[] $ids original_id。
	 * @return array<int, int[]>
	 */
	public static function post_ids_for( array $ids ): array {
		global $wpdb;
		$meta = YSMultilingualEnv::original_meta_table();
		$out  = [];
		if ( '' === $meta || [] === $ids ) {
			return $out;
		}
		foreach ( array_chunk( array_map( 'intval', $ids ), self::CHUNK ) as $chunk ) {
			$in = implode( ',', $chunk );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 表名來自 TP、ID 已轉整數
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT original_id, meta_value FROM {$meta} WHERE meta_key = %s AND original_id IN ({$in})", YSMultilingualEnv::META_POST_PARENT ), ARRAY_A );
			foreach ( $rows as $row ) {
				$out[ (int) $row['original_id'] ][] = (int) $row['meta_value'];
			}
		}
		return $out;
	}

	/**
	 * 一列字串的輸出格式。
	 *
	 * @param array<string, mixed> $row 列。
	 * @return array<string, mixed>
	 */
	private static function present( array $row ): array {
		$status = (int) $row['status'];
		return [
			'original_id'     => (int) $row['original_id'],
			'original'        => (string) $row['original'],
			'translated'      => (string) $row['translated'],
			'status'          => $status,
			'status_label'    => YSMultilingualEnv::STATUS_LABELS[ $status ] ?? (string) $status,
			'block_type'      => (int) $row['block_type'],
			'shared_by_posts' => (int) $row['shared_by_posts'],
		];
	}

	/* ───────────── #2 post-strings-get ───────────── */

	/**
	 * 讀某頁某語言的原文與譯文。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function post_strings( $input ) {
		$post = YSMultilingualEnv::resolve_post( YSPermission::int_arg( $input, 'post_id' ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$language = YSMultilingualEnv::str_arg( $input, 'language' );
		$ok       = YSMultilingualEnv::check_target_language( $language );
		if ( true !== $ok ) {
			return $ok;
		}
		$statuses = YSMultilingualEnv::status_arg( $input, 'status', [] );
		$page     = YSMultilingualEnv::int_arg( $input, 'page', 1, 1, 100000 );
		$per_page = YSMultilingualEnv::int_arg( $input, 'per_page', 50, 1, 200 );

		$data   = self::post_rows( $post->ID, $language );
		$rows   = $data['rows'];
		$counts = [];
		foreach ( YSMultilingualEnv::STATUS_LABELS as $code => $label ) {
			$counts[ $label ] = 0;
		}
		foreach ( $rows as $row ) {
			$label            = YSMultilingualEnv::STATUS_LABELS[ (int) $row['status'] ] ?? (string) $row['status'];
			$counts[ $label ] = ( $counts[ $label ] ?? 0 ) + 1;
		}
		if ( [] !== $statuses ) {
			$rows = array_values( array_filter( $rows, static fn( array $r ): bool => in_array( (int) $r['status'], $statuses, true ) ) );
		}
		$total = count( $rows );
		$items = array_map( [ self::class, 'present' ], array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ) );

		$out = [
			'post'       => YSMultilingualEnv::post_summary( $post ),
			'language'   => $language,
			'discovered' => [] !== $data['rows'],
			'counts'     => $counts,
			'total'      => $total,
			'page'       => $page,
			'per_page'   => $per_page,
			'has_more'   => $page * $per_page < $total,
			'items'      => $items,
		];
		if ( [] === $data['rows'] ) {
			$out['hint'] = '這篇還沒被 TranslatePress 偵測過（not_discovered）。已發佈的頁面請先呼叫 multilingual-post-discover。';
		}
		if ( $data['truncated'] ) {
			$out['hint'] = '這篇字串超過 ' . self::MAX_POST_STRINGS . ' 筆，只處理前 ' . self::MAX_POST_STRINGS . ' 筆。';
		}
		$shared = count( array_filter( $items, static fn( array $i ): bool => $i['shared_by_posts'] > 1 ) );
		if ( $shared > 0 ) {
			$out['note'] = '有 ' . $shared . ' 筆字串也用在其他頁面（shared_by_posts > 1），改譯文會一起影響那些頁面。';
		}
		return $out;
	}

	/* ───────────── #3 strings-search ───────────── */

	/**
	 * 全站搜尋原文或譯文（一般字串；外掛與主題文字 gettext 不在範圍）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function search( $input ) {
		global $wpdb;
		$language = YSMultilingualEnv::str_arg( $input, 'language' );
		$ok       = YSMultilingualEnv::check_target_language( $language );
		if ( true !== $ok ) {
			return $ok;
		}
		$query = trim( YSMultilingualEnv::str_arg( $input, 'query' ) );
		if ( mb_strlen( $query ) < 2 ) {
			return new \WP_Error( 'query_too_short', '搜尋字至少 2 個字。' );
		}
		$in       = YSMultilingualEnv::str_arg( $input, 'in', 'both' );
		$in       = in_array( $in, [ 'original', 'translated', 'both' ], true ) ? $in : 'both';
		$page     = YSMultilingualEnv::int_arg( $input, 'page', 1, 1, 100000 );
		$per_page = YSMultilingualEnv::int_arg( $input, 'per_page', 50, 1, 200 );
		$table    = YSMultilingualEnv::dictionary_table( $language );
		$like     = '%' . $wpdb->esc_like( mb_substr( $query, 0, 200 ) ) . '%';

		if ( 'original' === $in ) {
			$where = $wpdb->prepare( 'original LIKE %s', $like );
		} elseif ( 'translated' === $in ) {
			$where = $wpdb->prepare( 'translated LIKE %s', $like );
		} else {
			$where = $wpdb->prepare( '( original LIKE %s OR translated LIKE %s )', $like, $like );
		}
		$where .= ' AND original_id IS NOT NULL';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 表名來自 TP、條件已 prepare
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
		$found = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, original_id, original, translated, status, block_type FROM {$table} WHERE {$where} ORDER BY id ASC LIMIT %d OFFSET %d", $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
		// phpcs:enable

		$oids     = array_map( static fn( array $r ): int => (int) $r['original_id'], $found );
		$post_map = self::post_ids_for( $oids );
		$can      = [];
		$items    = [];
		foreach ( $found as $row ) {
			$oid   = (int) $row['original_id'];
			$posts = $post_map[ $oid ] ?? [];
			$shown = [];
			foreach ( $posts as $pid ) {
				if ( ! isset( $can[ $pid ] ) ) {
					$can[ $pid ] = $pid > 0 && get_post( $pid ) instanceof \WP_Post && ! \YangSheep\MCP\Tools\Core\YSPostTools::is_restricted_type( (string) get_post_type( $pid ) ) && current_user_can( 'edit_post', $pid );
				}
				if ( $can[ $pid ] && count( $shown ) < 10 ) {
					$shown[] = $pid;
				}
			}
			$item             = self::present(
				[
					'original_id'     => $oid,
					'original'        => (string) $row['original'],
					'translated'      => null !== $row['translated'] ? (string) $row['translated'] : '',
					'status'          => (int) $row['status'],
					'block_type'      => (int) $row['block_type'],
					'shared_by_posts' => count( array_unique( $posts ) ),
				]
			);
			$item['post_ids'] = $shown;
			$items[]          = $item;
		}
		return [
			'language' => $language,
			'query'    => $query,
			'in'       => $in,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $page * $per_page < $total,
			'items'    => $items,
			'note'     => '只搜尋頁面內容類字串；外掛與主題的介面文字（gettext）不在範圍。post_ids 只列綁定帳號能編輯的文章（最多 10 篇）。',
		];
	}

	/* ───────────── #6 translations-update ───────────── */

	/**
	 * 寫譯文。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input ) {
		$language = YSMultilingualEnv::str_arg( $input, 'language' );
		$ok       = YSMultilingualEnv::check_target_language( $language );
		if ( true !== $ok ) {
			return $ok;
		}
		$raw = is_array( $input ) && isset( $input['items'] ) && is_array( $input['items'] ) ? $input['items'] : [];
		if ( [] === $raw || count( $raw ) > 200 ) {
			return new \WP_Error( 'invalid_items', 'items 要有 1～200 筆。' );
		}
		$items = [];
		foreach ( $raw as $i => $item ) {
			if ( ! is_array( $item ) || ! isset( $item['original_id'], $item['translated'] ) || ! array_key_exists( 'expected_translated', $item ) ) {
				return new \WP_Error( 'invalid_items', '第 ' . ( (int) $i + 1 ) . ' 筆缺少 original_id、translated 或 expected_translated。' );
			}
			$items[] = [
				'original_id'         => (int) $item['original_id'],
				'translated'          => is_scalar( $item['translated'] ) ? (string) $item['translated'] : '',
				'expected_translated' => is_scalar( $item['expected_translated'] ) ? (string) $item['expected_translated'] : '',
				'status'              => ! empty( $item['reviewed'] ) ? YSMultilingualEnv::STATUS_REVIEWED : YSMultilingualEnv::STATUS_MACHINE,
			];
		}
		$result = YSMultilingualWriter::apply( $language, $items );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['language'] = $language;
		return $result;
	}

	/* ───────────── #7 post-discover ───────────── */

	/**
	 * 讓 TP 偵測某頁的字串：伺服器端以各語言網址請求一次這頁。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function discover( $input ) {
		$post = YSMultilingualEnv::resolve_post( YSPermission::int_arg( $input, 'post_id' ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'private' === $post->post_status ) {
			return new \WP_Error( 'need_login', '這篇是私密內容，伺服器端請求看不到內容，無法偵測。請使用者登入後用 TranslatePress 翻譯編輯器打開這頁一次。' );
		}
		if ( 'publish' !== $post->post_status ) {
			return new \WP_Error( 'not_published', '這篇還沒發佈（目前：' . $post->post_status . '），無法偵測字串。v0.1 只支援已發佈的頁面。' );
		}
		if ( ! is_post_type_viewable( $post->post_type ) ) {
			return new \WP_Error( 'not_viewable', '這個內容類型在前台沒有網址，TranslatePress 偵測不到。' );
		}
		if ( YSMultilingualEnv::tp_machine_translation_on() ) {
			return new \WP_Error( 'tp_auto_translation_on', 'TranslatePress 的「自動翻譯」開著：伺服器端瀏覽頁面會觸發 TranslatePress 的機器翻譯（會計費）。請使用者先到「設定 → TranslatePress → 自動翻譯」關閉，或改用 multilingual-ai-translate-estimate／ai-translate-post（有估價與核准）。' );
		}

		$targets = YSMultilingualEnv::target_languages();
		$asked   = is_array( $input ) && isset( $input['languages'] ) && is_array( $input['languages'] ) ? array_map( 'strval', $input['languages'] ) : [];
		$langs   = [] !== $asked ? array_values( array_unique( $asked ) ) : $targets;
		foreach ( $langs as $lang ) {
			$ok = YSMultilingualEnv::match_language( $lang, $targets );
			if ( true !== $ok ) {
				return $ok;
			}
		}

		$permalink = (string) get_permalink( $post );
		$home_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$before    = self::count_post_originals( $post->ID );

		// TP 一天只替同一個網址記一次「原文↔文章」關聯（transient）；改過內容後要重新偵測，先清掉。
		delete_transient( 'processed_original_string_meta_post_id_for_' . hash( 'md4', $permalink ) );

		$results = [];
		foreach ( $langs as $lang ) {
			$url = YSMultilingualEnv::url_for_language( $lang, $permalink );
			delete_transient( 'processed_original_string_meta_post_id_for_' . hash( 'md4', $url ) );
			if ( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== strtolower( $home_host ) ) {
				$results[] = [
					'language'    => $lang,
					'url'         => $url,
					'http_status' => 0,
					'note'        => '網址不是本站，略過。',
				];
				continue;
			}
			$dict_before = count( self::dictionary_rows( self::post_original_ids( $post->ID ), $lang ) );
			$response    = wp_remote_get(
				add_query_arg( 'ys_mcp_discover', wp_generate_password( 8, false, false ), $url ),
				[
					'timeout'     => 20,
					'redirection' => 0,
					'user-agent'  => 'YS-MCP/' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '0' ) . '; ' . home_url( '/' ),
					'headers'     => [ 'Cache-Control' => 'no-cache' ],
				]
			);
			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$note = '';
			if ( is_wp_error( $response ) ) {
				$note = '請求失敗：' . mb_substr( $response->get_error_message(), 0, 150 );
			} elseif ( $code >= 300 && $code < 400 ) {
				$note = '這個語言被重導（可能這篇在這個語言被隱藏），沒有偵測。';
			} elseif ( 200 !== $code ) {
				$note = '頁面回 HTTP ' . $code . '，可能沒有偵測到。';
			}
			$results[] = [
				'language'          => $lang,
				'url'               => $url,
				'http_status'       => $code,
				'dictionary_before' => $dict_before,
				'dictionary_after'  => count( self::dictionary_rows( self::post_original_ids( $post->ID ), $lang ) ),
				'note'              => $note,
			];
		}
		$after = self::count_post_originals( $post->ID );
		return [
			'post'          => YSMultilingualEnv::post_summary( $post ),
			'strings_before' => $before,
			'strings_after'  => $after,
			'new_strings'    => max( 0, $after - $before ),
			'languages'      => $results,
			'hint'           => 0 === $after ? '偵測後仍沒有字串：可能頁面有快取、TranslatePress 沒處理這個網址，或內容不在 the_content 裡。' : '接著用 multilingual-post-strings-get 讀字串。',
		];
	}

	/**
	 * 這篇關聯的 original_id。
	 *
	 * @param int $post_id 文章 ID。
	 * @return int[]
	 */
	public static function post_original_ids( int $post_id ): array {
		global $wpdb;
		$meta = YSMultilingualEnv::original_meta_table();
		if ( '' === $meta ) {
			return [];
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- 表名來自 TP
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT original_id FROM {$meta} WHERE meta_key = %s AND meta_value = %s", YSMultilingualEnv::META_POST_PARENT, (string) $post_id ) ) );
	}

	/**
	 * 這篇關聯幾筆原文。
	 *
	 * @param int $post_id 文章 ID。
	 */
	private static function count_post_originals( int $post_id ): int {
		return count( self::post_original_ids( $post_id ) );
	}
}
