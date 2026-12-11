<?php
/**
 * 內容寫入的共用流程（區塊工具、Navigation 工具；規格 §0.4）
 *
 * 樂觀鎖（expected_hash＝md5(post_content)，和 greenshift 工具同一套）→ 編輯鎖（執行時才看）→
 * 寫前存修訂版 → wp_update_post → 讀回比對（不符就直接寫回原文還原）→ 回傳新的 content_hash 與修訂版。
 *
 * 綁定帳號沒有 unfiltered_html 時 WordPress 存檔會跑 kses：只差在序列化（{}→[]）的不算被改，
 * 標籤或屬性被拿掉就還原並回錯（同 YSGsWriteTools::readback_matches）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

defined( 'ABSPATH' ) || exit;

final class YSContentWriter {

	/**
	 * 檢查文章可以寫：不在垃圾桶、hash 相符、（執行時）沒有別人在編輯器開著。
	 *
	 * @param \WP_Post $post          文章。
	 * @param string   $expected_hash 讀取時拿到的 content_hash。
	 * @param bool     $check_lock    是否檢查編輯鎖（核准前驗證與預覽不看，執行時才看）。
	 * @return true|\WP_Error
	 */
	public static function check_writable( \WP_Post $post, string $expected_hash, bool $check_lock ) {
		if ( 'trash' === $post->post_status ) {
			return new \WP_Error( 'ys_mcp_post_trashed', '這篇在垃圾桶裡，請先用 post-restore 還原。' );
		}
		if ( '' === $expected_hash || ! hash_equals( md5( (string) $post->post_content ), $expected_hash ) ) {
			return new \WP_Error( 'ys_mcp_content_changed', 'content_changed：內容在你讀取之後被改過（或 expected_hash 不對）。請重新讀取（blocks-get／navigation-get），在新內容上重做。' );
		}
		if ( $check_lock ) {
			$locked = self::locked_by( $post->ID );
			if ( '' !== $locked ) {
				return new \WP_Error( 'ys_mcp_post_locked', 'post_locked：' . $locked . ' 正在編輯器開著這篇，請等對方存檔離開再改。' );
			}
		}
		return true;
	}

	/**
	 * 誰正在編輯器開著這篇（自己以外）；沒有回空字串。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function locked_by( int $post_id ): string {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$user_id = wp_check_post_lock( $post_id );
		if ( ! $user_id ) {
			return '';
		}
		$user = get_userdata( (int) $user_id );
		return $user instanceof \WP_User ? (string) $user->display_name : '#' . (int) $user_id;
	}

	/**
	 * 寫入新內容並讀回比對；不符就還原。
	 *
	 * @param \WP_Post $post        文章（寫入前的狀態）。
	 * @param string   $new_content 新內容。
	 * @return array{content_hash: string, revision_id: int, before_revision_id: int, unchanged?: bool}|\WP_Error
	 */
	public static function commit( \WP_Post $post, string $new_content ) {
		global $wpdb;
		$id          = $post->ID;
		$old_content = (string) $post->post_content;
		if ( $new_content === $old_content ) {
			return [
				'content_hash'       => md5( $old_content ),
				'revision_id'        => 0,
				'before_revision_id' => 0,
				'unchanged'          => true,
			];
		}
		$before = wp_revisions_enabled( $post ) ? wp_save_post_revision( $id ) : 0;
		$before = is_int( $before ) ? $before : self::latest_revision( $id );

		$updated = wp_update_post(
			wp_slash(
				[
					'ID'           => $id,
					'post_content' => $new_content,
				]
			),
			true
		);
		$stored = self::stored_content( $id );
		if ( is_wp_error( $updated ) || ! self::readback_matches( $new_content, $stored ) ) {
			// 還原：直接寫回原文（避免還原時又被 kses 改掉）。
			$wpdb->update( $wpdb->posts, [ 'post_content' => $old_content ], [ 'ID' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( $id );
			if ( is_wp_error( $updated ) ) {
				return new \WP_Error( 'ys_mcp_write_failed', '寫入失敗，已還原：' . $updated->get_error_message() );
			}
			return self::kses_error( $new_content, $stored );
		}
		// 1.4.0 複審 D：只差在序列化、讀回算相符時，實際存的再檢查一次會讀資料的短代碼。
		if ( $stored !== $new_content ) {
			$recheck = self::recheck_shortcodes( $id, [ 'post_content' => $new_content ], [ 'post_content' => $old_content ], is_int( $before ) ? $before : 0 );
			if ( null !== $recheck ) {
				return $recheck;
			}
		}
		return [
			'content_hash'       => md5( $stored ),
			'revision_id'        => self::latest_revision( $id ),
			'before_revision_id' => (int) $before,
		];
	}

	/**
	 * 寫入後讀回的內容算不算「就是要寫的那份」（見檔頭）。
	 *
	 * @param string $intended 要寫的內容。
	 * @param string $stored   讀回的內容。
	 */
	public static function readback_matches( string $intended, string $stored ): bool {
		if ( $stored === $intended ) {
			return true;
		}
		if ( current_user_can( 'unfiltered_html' ) ) {
			return false;
		}
		return serialize_blocks( parse_blocks( $stored ) ) === serialize_blocks( parse_blocks( $intended ) );
	}

	/**
	 * 讀回被改掉時的錯誤（多半是綁定帳號沒有 unfiltered_html，kses 拿掉了某些標籤或屬性）。
	 *
	 * @param string $intended 要寫的內容。
	 * @param string $stored   實際存下的內容。
	 */
	public static function kses_error( string $intended, string $stored ): \WP_Error {
		$count = static function ( string $html ): array {
			preg_match_all( '/<([a-z][a-z0-9-]*)\b/i', $html, $m );
			return array_count_values( array_map( 'strtolower', $m[1] ) );
		};
		$a       = $count( $intended );
		$b       = $count( $stored );
		$missing = [];
		foreach ( $a as $tag => $n ) {
			if ( ( $b[ $tag ] ?? 0 ) < $n ) {
				$missing[] = '<' . $tag . '>';
			}
		}
		return new \WP_Error(
			'ys_mcp_kses_stripped',
			'kses_stripped：WordPress 存檔時改掉了部分內容（綁定帳號的 HTML 權限不足' . ( [] !== $missing ? '，被拿掉的標籤：' . implode( '、', array_slice( $missing, 0, 10 ) ) : '' ) . '），已還原，沒有改動。請換成允許的寫法，或請管理員處理。'
		);
	}

	/**
	 * 1.4.0 複審 D：wp_insert_post／wp_update_post 存完，讀回實際存的內容、標題、摘要，再檢查一次會讀資料的短代碼
	 * （YSShortcodeGuard::recheck_stored；綁定帳號沒有 unfiltered_html 時 kses 會拿掉標籤，其他外掛的 content_save_pre 也可能改內容）。
	 * 有新的：新建的整篇刪掉；修改的直接寫資料庫換回寫入前的值（避免還原時又被過濾），並刪掉這次存檔產生、內容是過濾後那份的修訂版本。
	 *
	 * @param int                        $id       文章 ID。
	 * @param array<string, mixed>       $intended 送出的欄位（只看 post_content、post_title、post_excerpt）。
	 * @param array<string, string>|null $before   寫入前的值（新建時 null）。
	 * @param int                        $revision 寫入前最新的修訂版本 ID（比它新的才可能是這次產生的）。
	 */
	public static function recheck_shortcodes( int $id, array $intended, ?array $before, int $revision = 0 ): ?\WP_Error {
		$fields = [];
		foreach ( [ 'post_content', 'post_title', 'post_excerpt' ] as $name ) {
			if ( array_key_exists( $name, $intended ) ) {
				$fields[ $name ] = (string) $intended[ $name ];
			}
		}
		if ( [] === $fields ) {
			return null;
		}
		global $wpdb;
		clean_post_cache( $id );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT post_content, post_title, post_excerpt FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $row ) ) {
			return null;
		}
		$stored = array_map( 'strval', array_intersect_key( $row, $fields ) );
		$old    = null === $before ? null : array_map( 'strval', array_intersect_key( $before, $fields ) );
		$error  = \YangSheep\MCP\Security\YSShortcodeGuard::recheck_stored( $stored, $old, $fields, '文章 #' . $id );
		if ( null === $error ) {
			return null;
		}
		if ( null === $old ) {
			wp_delete_post( $id, true );
			return new \WP_Error( $error->get_error_code(), $error->get_error_message() . '剛建立的 #' . $id . ' 已刪除。', $error->get_error_data() );
		}
		$wpdb->update( $wpdb->posts, $old, [ 'ID' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
		$revisions = wp_get_post_revisions( $id, [ 'numberposts' => 5 ] );
		foreach ( is_array( $revisions ) ? $revisions : [] as $rev ) {
			if ( $rev instanceof \WP_Post && (int) $rev->ID > $revision && ( ! isset( $stored['post_content'] ) || (string) $rev->post_content === $stored['post_content'] ) ) {
				wp_delete_post_revision( $rev->ID );
			}
		}
		return new \WP_Error( $error->get_error_code(), $error->get_error_message() . '已換回寫入前的內容。', $error->get_error_data() );
	}

	/**
	 * 資料庫裡的內容（不經快取）。
	 *
	 * @param int $id 文章 ID。
	 */
	public static function stored_content( int $id ): string {
		global $wpdb;
		clean_post_cache( $id );
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 最新的修訂版 ID。
	 *
	 * @param int $id 文章 ID。
	 */
	public static function latest_revision( int $id ): int {
		$revisions = wp_get_post_revisions(
			$id,
			[
				'numberposts' => 1,
				'fields'      => 'ids',
			]
		);
		return [] === $revisions ? 0 : (int) reset( $revisions );
	}

	/**
	 * 純文字預覽（去標籤、壓空白、截斷）。
	 *
	 * @param string $html HTML。
	 * @param int    $max  最多幾個字。
	 */
	public static function text_preview( string $html, int $max = 80 ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $html ) ) );
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max ) . '…' : $text;
	}
}
