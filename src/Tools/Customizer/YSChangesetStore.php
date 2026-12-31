<?php
/**
 * YS MCP 建的自訂器草稿（customize_changeset）的存取（1.1.0）
 *
 * 格式照核心 WP_Customize_Manager::save_changeset_post()：post_type customize_changeset、post_name＝UUID、
 * post_content＝JSON，theme_mod 的鍵寫成「主題::設定 ID」、其他設定用原本的 ID，每筆 {value, type, user_id, date_modified_gmt}。
 * 新建照核心用 manager 的 preserve_insert_changeset_post_content 保住內容（kses 等 content_save_pre 過濾會弄壞 JSON）；
 * 更新是條件式寫入（UPDATE … WHERE SHA2(post_content)＝讀到的 changeset_revision），讀取之後被改過就拒收，不會蓋掉別人的內容。
 * 草稿是 draft；發布時先用同樣的條件把狀態改成 pending 鎖住（claim），發布中別的請求改不到、也發布不了。
 * 自訂器不會自動接上 YS 草稿，從預覽網址打開時也不能在自訂器發布或存檔（YSCustomizerGuard），只能用 MCP 發布（blocksy-changeset-publish）。
 * 本外掛另外記一個 post meta（_ys_mcp_changeset）：種類（theme／widgets）、主題、每個鍵建立草稿時的舊值雜湊、
 * 建立者（created_agent、created_user）與最後更新的代理、帳號（agent_id、user_id）。
 * 這些工具只處理有這個標記的草稿；別人在自訂器存的草稿不碰。
 * changeset_revision＝post_content 的 sha256：更新、發布、丟棄都要帶。
 * 草稿放超過 EXPIRE_DAYS 天（從建立算）由每日清理自動丟棄（purge_expired）。
 *
 * @package YangSheep\MCP\Tools\Customizer
 */

namespace YangSheep\MCP\Tools\Customizer;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Auth\YSRequestContext;

defined( 'ABSPATH' ) || exit;

final class YSChangesetStore {

	/** 本外掛的標記（post meta）。 */
	public const META = '_ys_mcp_changeset';

	/** 草稿從建立起放超過幾天就自動丟棄。 */
	public const EXPIRE_DAYS = 7;

	/** 每次清理最多丟幾份。 */
	private const PURGE_BATCH = 50;

	/** 種類：主題設定（Blocksy）。 */
	public const KIND_THEME = 'theme';

	/** 種類：小工具。 */
	public const KIND_WIDGETS = 'widgets';

	/**
	 * theme_mod 在草稿裡的鍵。
	 *
	 * @param string $setting_id 設定 ID。
	 */
	public static function theme_key( string $setting_id ): string {
		return get_stylesheet() . '::' . $setting_id;
	}

	/**
	 * 草稿的 revision。
	 *
	 * @param \WP_Post $post changeset。
	 */
	public static function revision( \WP_Post $post ): string {
		return hash( 'sha256', (string) $post->post_content );
	}

	/**
	 * 找本外掛建的草稿。
	 *
	 * @param string $uuid UUID。
	 * @return array{post: \WP_Post, data: array<string, mixed>, meta: array<string, mixed>}|\WP_Error
	 */
	public static function find( string $uuid ) {
		global $wpdb;
		if ( ! wp_is_uuid( $uuid ) ) {
			return new \WP_Error( 'ys_mcp_changeset_missing', 'changeset_uuid 格式不對（要是草稿工具回的 UUID）。' );
		}
		$id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'customize_changeset' AND post_name = %s ORDER BY ID DESC LIMIT 1", $uuid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'ys_mcp_changeset_missing', '找不到草稿 ' . $uuid . '（可能已經發布、丟棄或刪除；用 blocksy-changeset-get 看現有的草稿）。' );
		}
		$meta = get_post_meta( $id, self::META, true );
		if ( ! is_array( $meta ) || ! in_array( $meta['kind'] ?? '', [ self::KIND_THEME, self::KIND_WIDGETS ], true ) ) {
			return new \WP_Error( 'ys_mcp_changeset_foreign', '草稿 ' . $uuid . ' 不是 YS MCP 建的，這些工具不處理（請到「外觀 → 自訂」處理）。' );
		}
		$data = json_decode( (string) $post->post_content, true );
		if ( ! is_array( $data ) ) {
			$data = [];
		}
		return [
			'post' => $post,
			'data' => $data,
			'meta' => $meta,
		];
	}

	/**
	 * 草稿現在可不可以改、發布或丟棄：要是 draft、changeset_revision 對得上、沒有別人正在自訂器編輯。
	 *
	 * @param array{post: \WP_Post} $found    find() 的結果。
	 * @param string                $revision 帶來的 changeset_revision。
	 * @return true|\WP_Error
	 */
	public static function check_editable( array $found, string $revision ) {
		$post = $found['post'];
		if ( 'pending' === $post->post_status ) {
			return new \WP_Error( 'ys_mcp_changeset_closed', '草稿 ' . $post->post_name . ' 正在發布（或上一次發布中斷），現在不能改、發布或丟棄；請用 blocksy-changeset-get 看狀態（中斷的草稿 ' . self::EXPIRE_DAYS . ' 天後自動丟棄）。' );
		}
		if ( 'draft' !== $post->post_status ) {
			return new \WP_Error( 'ys_mcp_changeset_closed', '草稿 ' . $post->post_name . ' 的狀態是 ' . $post->post_status . '（已經發布或丟棄），不能再改、發布或丟棄。' );
		}
		if ( ! hash_equals( self::revision( $post ), $revision ) ) {
			return new \WP_Error( 'ys_mcp_revision_stale', '草稿 ' . $post->post_name . ' 已經被改過（changeset_revision 對不上），請先用 blocksy-changeset-get 重讀。' );
		}
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$lock = wp_check_post_lock( $post->ID );
		if ( $lock ) {
			$user = get_userdata( (int) $lock );
			return new \WP_Error( 'ys_mcp_changeset_locked', '有人（' . ( $user instanceof \WP_User ? $user->display_name : '#' . (int) $lock ) . '）正在「外觀 → 自訂」編輯這份草稿，先不要改；請他存好或關掉之後再試。' );
		}
		return true;
	}

	/**
	 * 寫草稿（新建或更新）。
	 * - 新建照核心：wp_insert_post，用 manager 的 preserve_insert_changeset_post_content 保住內容（kses 等過濾會弄壞 JSON）。
	 * - 更新是條件式寫入：UPDATE … WHERE ID、還是 draft、SHA2(post_content)＝$expected_revision；影響 0 列（讀取之後被改過、
	 *   或正在發布）就回 ys_mcp_revision_stale，不蓋掉別人的內容。直接寫資料表，不經過任何內容過濾。
	 *
	 * @param \WP_Customize_Manager $manager           manager。
	 * @param \WP_Post|null         $existing          既有草稿（null＝新建）。
	 * @param array<string, mixed>  $data              整份草稿內容。
	 * @param array<string, mixed>  $meta              本外掛的標記。
	 * @param string                $expected_revision 更新時：讀到的 changeset_revision（空字串＝用 $existing 的內容算）。
	 * @return \WP_Post|\WP_Error
	 */
	public static function save( \WP_Customize_Manager $manager, ?\WP_Post $existing, array $data, array $meta, string $expected_revision = '' ) {
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		if ( ! is_string( $json ) ) {
			return new \WP_Error( 'ys_mcp_changeset_encode', '草稿內容無法轉成 JSON，沒有存。' );
		}
		if ( $existing instanceof \WP_Post ) {
			$id      = (int) $existing->ID;
			$written = self::write_if_unchanged( $id, $json, '' !== $expected_revision ? $expected_revision : self::revision( $existing ) );
			if ( is_wp_error( $written ) ) {
				return $written;
			}
		} else {
			$post = [
				'post_content' => $json,
				'post_type'    => 'customize_changeset',
				'post_status'  => 'draft',
				'post_name'    => wp_generate_uuid4(),
				'post_title'   => 'YS MCP ' . ( self::KIND_WIDGETS === ( $meta['kind'] ?? '' ) ? '小工具' : '主題設定' ) . '草稿',
				'post_author'  => get_current_user_id(),
			];
			$keep = [ $manager, 'preserve_insert_changeset_post_content' ];
			add_filter( 'wp_insert_post_data', $keep, 5, 3 );
			try {
				$id = wp_insert_post( wp_slash( $post ), true );
			} finally {
				remove_filter( 'wp_insert_post_data', $keep, 5 );
			}
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$id                    = (int) $id;
			$meta['created_agent'] = YSRequestContext::agent_id();
			$meta['created_user']  = get_current_user_id();
		}
		$meta['agent_id']   = YSRequestContext::agent_id();
		$meta['user_id']    = get_current_user_id();
		$meta['stylesheet'] = get_stylesheet();
		$meta['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		update_post_meta( $id, self::META, wp_slash( $meta ) );
		clean_post_cache( $id );
		$saved = get_post( $id );
		if ( ! $saved instanceof \WP_Post || ! is_array( json_decode( (string) $saved->post_content, true ) ) ) {
			return new \WP_Error( 'ys_mcp_changeset_encode', '草稿存進去之後讀回來不是合法的 JSON（可能被其他外掛的過濾改掉），請用 blocksy-changeset-get 確認。' );
		}
		return $saved;
	}

	/**
	 * 條件式更新草稿內容（CAS）。
	 *
	 * @param int    $id       changeset 文章 ID。
	 * @param string $json     新的內容。
	 * @param string $expected 讀到的 changeset_revision。
	 * @return true|\WP_Error
	 */
	private static function write_if_unchanged( int $id, string $json, string $expected ) {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) ) {
			return self::stale_error();
		}
		$rows = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} SET post_content = %s, post_modified = %s, post_modified_gmt = %s WHERE ID = %d AND post_type = 'customize_changeset' AND post_status = 'draft' AND SHA2(post_content, 256) = %s",
				$json,
				current_time( 'mysql' ),
				current_time( 'mysql', true ),
				$id,
				$expected
			)
		);
		clean_post_cache( $id );
		if ( false === $rows ) {
			return new \WP_Error( 'ys_mcp_changeset_save_failed', '草稿存不進去（資料庫錯誤），沒有改。' );
		}
		if ( 0 === (int) $rows ) {
			// 影響 0 列：條件不成立（被改過、不是 draft），或內容與時間都跟這次一樣（同一秒存同樣的內容）——後者算成功。
			$now = $wpdb->get_row( $wpdb->prepare( "SELECT post_status, post_content FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! is_array( $now ) || 'draft' !== $now['post_status'] || ! hash_equals( hash( 'sha256', $json ), hash( 'sha256', (string) $now['post_content'] ) ) ) {
				return self::stale_error();
			}
		}
		return true;
	}

	/** 草稿被改過的錯誤。 */
	private static function stale_error(): \WP_Error {
		return new \WP_Error( 'ys_mcp_revision_stale', '草稿在你讀取之後被改過（或正在發布），沒有存。請用 blocksy-changeset-get 重讀，帶新的 changeset_revision 再改。' );
	}

	/**
	 * 發布前鎖住草稿：draft → pending，條件是內容的 sha256 等於核准時的 changeset_revision（CAS）。
	 * 鎖住之後草稿工具改不到（只改 draft）、別的發布也鎖不到；發布沒完成要 release()。
	 *
	 * @param int    $id       changeset 文章 ID。
	 * @param string $revision 核准時的 changeset_revision。
	 * @return bool 鎖到了。
	 */
	public static function claim( int $id, string $revision ): bool {
		global $wpdb;
		if ( $id <= 0 || ! preg_match( '/^[a-f0-9]{64}$/', $revision ) ) {
			return false;
		}
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_status = 'pending' WHERE ID = %d AND post_type = 'customize_changeset' AND post_status = 'draft' AND SHA2(post_content, 256) = %s", $id, $revision ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		return 1 === (int) $rows;
	}

	/**
	 * 放開鎖：狀態改回 draft（只在狀態是 $from 其中之一時）。
	 *
	 * @param int      $id   changeset 文章 ID。
	 * @param string[] $from 可以改回 draft 的狀態（預設只有 pending；發布中途出錯、站上沒變時連 publish 也改回）。
	 * @return bool 改回了。
	 */
	public static function release( int $id, array $from = [ 'pending' ] ): bool {
		global $wpdb;
		$from = array_values( array_intersect( $from, [ 'pending', 'publish' ] ) );
		if ( $id <= 0 || [] === $from ) {
			return false;
		}
		$in   = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_status = 'draft' WHERE ID = %d AND post_type = 'customize_changeset' AND post_status IN ({$in})", array_merge( [ $id ], $from ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 佔位符
		clean_post_cache( $id );
		return 1 === (int) $rows;
	}

	/**
	 * 這篇是不是本外掛建的草稿（有 _ys_mcp_changeset 標記）。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function is_ys( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}
		$meta = get_post_meta( $post_id, self::META, true );
		return is_array( $meta ) && in_array( $meta['kind'] ?? '', [ self::KIND_THEME, self::KIND_WIDGETS ], true );
	}

	/**
	 * 草稿的建立者與最後更新者（代理名稱、帳號顯示名稱）。舊草稿沒有建立者紀錄時用最後更新者與作者。
	 *
	 * @param \WP_Post             $post changeset。
	 * @param array<string, mixed> $meta 本外掛的標記。
	 * @return array{created_by: array<string, mixed>, updated_by: array<string, mixed>}
	 */
	public static function people( \WP_Post $post, array $meta ): array {
		return [
			'created_by' => self::person( (int) ( $meta['created_agent'] ?? $meta['agent_id'] ?? 0 ), (int) ( $meta['created_user'] ?? $post->post_author ) ),
			'updated_by' => self::person( (int) ( $meta['agent_id'] ?? 0 ), (int) ( $meta['user_id'] ?? 0 ) ),
		];
	}

	/**
	 * 一個人（代理＋帳號）。
	 *
	 * @param int $agent_id 代理 ID。
	 * @param int $user_id  帳號 ID。
	 * @return array{agent_id: int, agent: string, user_id: int, user: string}
	 */
	private static function person( int $agent_id, int $user_id ): array {
		$agent = $agent_id > 0 ? YSAgentRepository::find( $agent_id ) : null;
		$user  = $user_id > 0 ? get_userdata( $user_id ) : false;
		return [
			'agent_id' => $agent_id,
			'agent'    => is_array( $agent ) ? (string) ( $agent['name'] ?? '' ) : '',
			'user_id'  => $user_id,
			'user'     => $user instanceof \WP_User ? (string) $user->display_name : '',
		];
	}

	/**
	 * 一行字的建立者（核准單用）。
	 *
	 * @param array{agent_id: int, agent: string, user_id: int, user: string} $person people() 的 created_by。
	 */
	public static function person_text( array $person ): string {
		$agent = $person['agent_id'] > 0 ? sprintf( /* translators: 1: 代理名稱 2: 代理 ID */ __( '代理「%1$s」#%2$s', 'ys-mcp' ), '' !== $person['agent'] ? $person['agent'] : __( '（已刪除）', 'ys-mcp' ), $person['agent_id'] ) : __( '不是代理建的', 'ys-mcp' );
		$user  = $person['user_id'] > 0 ? sprintf( /* translators: 1: 帳號名稱 2: 帳號 ID */ __( '帳號 %1$s #%2$s', 'ys-mcp' ), '' !== $person['user'] ? $person['user'] : __( '（已刪除）', 'ys-mcp' ), $person['user_id'] ) : __( '沒有帳號', 'ys-mcp' );
		return $agent . __( '，', 'ys-mcp' ) . $user;
	}

	/**
	 * 草稿放了幾天（從建立算；草稿的 post_date 是站台時間）與自動丟棄的時間。
	 *
	 * @param \WP_Post $post changeset。
	 * @return array{created_at: string, age_days: int, expires_at: string}
	 */
	public static function age( \WP_Post $post ): array {
		$created = strtotime( get_gmt_from_date( (string) $post->post_date ) . ' UTC' );
		$created = false === $created ? time() : $created;
		return [
			'created_at' => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $created ), 'Y-m-d H:i:s' ),
			'age_days'   => max( 0, (int) floor( ( time() - $created ) / DAY_IN_SECONDS ) ),
			'expires_at' => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $created + self::EXPIRE_DAYS * DAY_IN_SECONDS ), 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * 標記裡的 updated_at（存的是 UTC）換成站台時間，跟 created_at、expires_at、backups[] 的時間一致。
	 *
	 * @param array<string, mixed> $meta 本外掛的標記。
	 */
	public static function updated_at( array $meta ): string {
		$gmt = (string) ( $meta['updated_at'] ?? '' );
		return '' === $gmt ? '' : get_date_from_gmt( $gmt, 'Y-m-d H:i:s' );
	}

	/**
	 * 每日清理：丟棄放超過 EXPIRE_DAYS 天的 YS 草稿（draft，或發布中斷留下的 pending）。只動有本外掛標記的草稿。
	 *
	 * @return int 丟棄的份數。
	 */
	public static function purge_expired(): int {
		global $wpdb;
		$cutoff = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() - self::EXPIRE_DAYS * DAY_IN_SECONDS ), 'Y-m-d H:i:s' );
		$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'customize_changeset' AND p.post_status IN ('draft','pending') AND p.post_date < %s ORDER BY p.ID ASC LIMIT %d", self::META, $cutoff, self::PURGE_BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids    = array_values( array_filter( array_map( 'intval', (array) $ids ), [ self::class, 'is_ys' ] ) );
		if ( [] === $ids ) {
			return 0;
		}
		$manager = YSCustomizerContext::manager();
		if ( is_wp_error( $manager ) ) {
			return 0;
		}
		$done = 0;
		foreach ( $ids as $id ) {
			$result = $manager->trash_changeset_post( $id );
			clean_post_cache( $id );
			$post = get_post( $id );
			if ( false !== $result && ! is_wp_error( $result ) && ( ! $post instanceof \WP_Post || 'trash' === $post->post_status ) ) {
				++$done;
			}
		}
		return $done;
	}

	/**
	 * 一筆草稿內容。
	 *
	 * @param mixed  $value 值。
	 * @param string $type  設定的 type（theme_mod、option）。
	 * @return array<string, mixed>
	 */
	public static function entry( $value, string $type ): array {
		return [
			'value'             => $value,
			'type'              => $type,
			'user_id'           => get_current_user_id(),
			'date_modified_gmt' => gmdate( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * 本外掛建、還沒發布的草稿（新到舊；含發布中或發布中斷的 pending）。
	 *
	 * @param int $limit 筆數。
	 * @return \WP_Post[]
	 */
	public static function drafts( int $limit = 20 ): array {
		$posts = get_posts(
			[
				'post_type'        => 'customize_changeset',
				'post_status'      => [ 'draft', 'pending' ],
				'meta_key'         => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'numberposts'      => max( 1, min( 50, $limit ) ),
				'orderby'          => 'ID',
				'order'            => 'DESC',
				'suppress_filters' => true,
			]
		);
		return array_values( array_filter( (array) $posts, static fn( $p ): bool => $p instanceof \WP_Post ) );
	}

	/**
	 * 預覽網址：自訂器（看得到每個設定的控制項）與前台（直接看頁面）。
	 *
	 * @param string $uuid UUID。
	 * @return array{preview_url: string, front_preview_url: string}
	 */
	public static function preview_urls( string $uuid ): array {
		return [
			'preview_url'       => admin_url( 'customize.php?changeset_uuid=' . rawurlencode( $uuid ) ),
			'front_preview_url' => add_query_arg( 'customize_changeset_uuid', rawurlencode( $uuid ), home_url( '/' ) ),
		];
	}
}
