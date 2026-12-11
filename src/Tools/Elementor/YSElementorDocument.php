<?php
/**
 * elementor 工具包：讀頁面、寫入前的鎖、經 Elementor Document 存檔、讀回驗證、失敗還原、修訂版
 *
 * 寫入流程（規格 §0.4、§2.2、§2.5）：
 * 1. 鎖：expected_hash（_elementor_data 的 md5）＋expected_modified（post_modified_gmt）都要對；
 *    別人在編輯器開著（wp_check_post_lock）、Elementor 自己的「編輯器有未存變更」守門（elementor/mcp/pre_execute_guard，
 *    Elementor 4.4 的公開 filter，我們只呼叫不註冊）、本外掛的 ys_mcp_elementor_pre_write 任一擋下就不寫。
 * 2. 寫前強制存一份修訂版（Elementor 會把 _elementor_data 一起複製到修訂版，後台「修訂版本」可還原）。
 * 3. \Elementor\Plugin::$instance->documents->get( $id, false )->save( [ 'elements' => $tree ] )：只傳 elements，
 *    不傳 settings（會整包覆蓋頁面設定）。
 * 4. 讀回：元素數與 ID 都要對（Elementor 4.2 有回成功卻存成空的情形；未註冊的元件會被 Elementor 默默丟掉）。
 *    不對就把寫前的原始 meta 寫回去（唯一一處直接寫 meta：還原用，與 miniOrange 相同）。
 * 5. 重產這頁的 CSS、通知 Elementor 編輯器「這頁被 AI 改過」（開著的編輯器存檔時會提示衝突）、寫後再存一份修訂版。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSElementorDocument {

	public const DATA_KEY = '_elementor_data';

	/**
	 * 讀一頁。
	 *
	 * @param mixed $input 輸入（取 post_id）。
	 * @return array{post: \WP_Post, raw: string, tree: array<int, mixed>, hash: string, modified: string, is_elementor: bool}|\WP_Error
	 */
	public static function load( $input ) {
		$id   = YSPermission::int_arg( $input, 'post_id' );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || in_array( $post->post_status, [ 'auto-draft', 'trash', 'inherit' ], true ) || YSElementorPermission::restricted_type( $post->post_type ) ) {
			return new \WP_Error( 'ys_mcp_post_not_found', '找不到文章或頁面 #' . $id . '（或已在垃圾桶，或是訂單、優惠券這類交易資料）。' );
		}
		wp_cache_delete( $post->ID, 'post_meta' );
		$raw  = get_post_meta( $post->ID, self::DATA_KEY, true );
		$raw  = is_string( $raw ) ? $raw : ( is_array( $raw ) ? (string) wp_json_encode( $raw ) : '' );
		$tree = '' !== $raw ? json_decode( $raw, true ) : [];
		if ( ! is_array( $tree ) ) {
			return new \WP_Error( 'ys_mcp_elementor_data_invalid', '這頁的 Elementor 資料不是合法的 JSON，無法安全讀寫；請使用者在 Elementor 編輯器開啟並重新存檔。' );
		}
		return [
			'post'         => $post,
			'raw'          => $raw,
			'tree'         => array_values( $tree ),
			'hash'         => md5( $raw ),
			'modified'     => (string) $post->post_modified_gmt,
			'is_elementor' => 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ),
		];
	}

	/**
	 * 其他使用者正在編輯器開著這頁時回他的 ID，否則 0。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function locked_by( int $post_id ): int {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		return (int) wp_check_post_lock( $post_id );
	}

	/**
	 * 寫入前：讀頁面＋所有的鎖。核准後重送也會再跑一次（規格 §0.4 第 4 步）。
	 * $check_locks=false 時（核准前驗證、核准單預覽）不看「有人正在編輯器開著」這類暫時的鎖（核准後執行時會再檢查）；
	 * 樂觀鎖與 ys_mcp_elementor_pre_write 守門照樣檢查。
	 *
	 * @param mixed $input       輸入。
	 * @param bool  $check_locks 是否檢查編輯器鎖（wp_check_post_lock 與 Elementor 的 pre_execute_guard）。
	 * @return array{post: \WP_Post, raw: string, tree: array<int, mixed>, hash: string, modified: string, is_elementor: bool}|\WP_Error
	 */
	public static function prepare_write( $input, bool $check_locks = true ) {
		$doc = self::load( $input );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		if ( ! $doc['is_elementor'] ) {
			return new \WP_Error( 'not_elementor', '這頁不是用 Elementor 編輯的（_elementor_edit_mode 不是 builder）。不要擅自轉換；請使用者決定是否在 Elementor 開啟它。' );
		}
		$expected_hash     = is_array( $input ) && is_string( $input['expected_hash'] ?? null ) ? trim( $input['expected_hash'] ) : '';
		$expected_modified = is_array( $input ) && is_string( $input['expected_modified'] ?? null ) ? trim( $input['expected_modified'] ) : '';
		if ( '' === $expected_hash || '' === $expected_modified ) {
			return new \WP_Error( 'ys_mcp_missing_lock', '缺少 expected_hash 或 expected_modified：請先 page-read，原樣帶回 hash 與 modified_gmt。' );
		}
		$expected_ts = strtotime( $expected_modified . ' UTC' );
		$actual_ts   = strtotime( $doc['modified'] . ' UTC' );
		if ( ! hash_equals( $doc['hash'], $expected_hash ) || false === $expected_ts || abs( (int) $actual_ts - (int) $expected_ts ) > 1 ) {
			return new \WP_Error( 'content_changed', '這頁在你讀取之後被改過了（目前 hash ' . $doc['hash'] . '、modified_gmt ' . $doc['modified'] . '）。請重新 page-read，在最新版本上改。' );
		}
		// 1.2.0：有比正式版新的待發布內容（Elementor 官方工具或編輯器留下的自動儲存修訂版）就不寫：
		// 這時改正式版，之後 elementor/publish-document 會把待發布內容整份蓋回去，YS 的改動就不見了。
		$pending = self::pending_draft( $doc['post'] );
		if ( null !== $pending ) {
			$who  = $pending['user_id'] > 0 ? get_userdata( $pending['user_id'] ) : false;
			$name = ( $who ? $who->display_name : '另一位使用者' ) . '（使用者 #' . $pending['user_id'] . '）';
			$head = '這頁有比正式版新的待發布內容（自動儲存修訂版 #' . $pending['id'] . '，' . $name . '，' . $pending['modified_gmt'] . ' UTC；'
				. '通常是 Elementor 官方 MCP 工具改了已發布的頁面，或有人在 Elementor 編輯器改了沒發布）。現在改正式版的話，之後發布待發布內容會把這次的改動蓋掉，所以沒有寫入。';
			$tail = '同一頁請不要混用 Elementor 官方工具與 YS 的 elementor 工具。';
			if ( $pending['user_id'] > 0 && get_current_user_id() !== $pending['user_id'] ) {
				// 1.2.0 審查 M9：別人留下的待發布內容，綁定帳號發布不到（publish-document 只發布自己的）、在編輯器也看不到他的自動儲存，捨棄不了。
				return new \WP_Error(
					'elementor_pending_draft',
					$head . '這份待發布內容是 ' . $name . ' 留下的，不是綁定帳號的：elementor/publish-document 只發布綁定帳號自己的待發布內容，綁定帳號在 Elementor 編輯器也看不到、捨棄不了別人的。'
					. '請使用者聯絡 ' . $name . '，請他到 Elementor 編輯器打開這頁，發布或捨棄他未發布的變更；處理完再重新 page-read。' . $tail
				);
			}
			return new \WP_Error(
				'elementor_pending_draft',
				$head . '請先處理待發布內容：要保留就用 elementor/publish-document 發布（要核准；只會發布綁定帳號自己的待發布內容），不要的話請使用者在 Elementor 編輯器打開這頁捨棄未發布的變更；處理完再重新 page-read。'
				. $tail
			);
		}
		if ( $check_locks ) {
			$holder = self::locked_by( $doc['post']->ID );
			if ( $holder > 0 ) {
				$user = get_userdata( $holder );
				return new \WP_Error( 'post_locked', ( $user ? $user->display_name : '另一位使用者' ) . ' 正在編輯器開著這頁。沒有存檔，避免蓋掉他還沒存的內容；請等他存檔或離開後再試。' );
			}
			$guard = apply_filters( 'elementor/mcp/pre_execute_guard', null, [ 'post_id' => $doc['post']->ID ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Elementor 自己的公開 filter，只呼叫
			if ( is_wp_error( $guard ) ) {
				return new \WP_Error( 'post_locked', 'Elementor 編輯器裡這頁有還沒存的變更（' . $guard->get_error_code() . '）。沒有存檔；請使用者先在編輯器存檔或放棄變更，再重新 page-read。' );
			}
		}
		/**
		 * Elementor 寫入前的額外守門。回 WP_Error 就不寫。
		 *
		 * @param null|\WP_Error $error   預設 null。
		 * @param int            $post_id 文章 ID。
		 * @param mixed          $input   工具輸入。
		 */
		$own = apply_filters( 'ys_mcp_elementor_pre_write', null, $doc['post']->ID, $input );
		if ( is_wp_error( $own ) ) {
			return $own;
		}
		return $doc;
	}

	/**
	 * 1.2.0：這頁有沒有比正式版新的待發布內容：任何使用者的自動儲存修訂版（post_type=revision、post_name 是「<ID>-autosave…」，
	 * 跟 WordPress 的 wp_get_post_autosave 同一個判斷），修改時間不早於正式版（同一秒也算，寧可多擋）。
	 * Elementor 4.4 的官方工具改已發布（publish、private）的頁面時寫在這種修訂版裡，elementor/publish-document 再整份搬回正式版。
	 * 沒有回 null；有的話回最新那份。
	 *
	 * @param \WP_Post $post 正式版文章。
	 * @return array{id: int, user_id: int, modified_gmt: string}|null
	 */
	public static function pending_draft( \WP_Post $post ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- 每次都要讀最新的
			$wpdb->prepare(
				"SELECT ID, post_author, post_modified_gmt FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_status = 'inherit' AND post_name LIKE %s AND post_modified_gmt >= %s ORDER BY post_modified_gmt DESC, ID DESC LIMIT 1",
				$post->ID,
				$wpdb->esc_like( $post->ID . '-autosave' ) . '%',
				(string) $post->post_modified_gmt
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		return [
			'id'           => (int) $row['ID'],
			'user_id'      => (int) $row['post_author'],
			'modified_gmt' => (string) $row['post_modified_gmt'],
		];
	}

	/**
	 * 確保有一份修訂版保存「目前的 Elementor 資料」：最新一份修訂版已經是這個內容就沿用，
	 * 否則強制存一份（就算文章內容沒變）。Elementor 會在建立修訂版時把它的 meta 一起複製過去。
	 *
	 * @param int    $post_id 文章 ID。
	 * @param string $raw     目前的 _elementor_data 原始值。
	 */
	public static function snapshot_revision( int $post_id, string $raw ): int {
		$latest = wp_get_post_revisions(
			$post_id,
			[
				'numberposts' => 1,
				'orderby'     => 'ID',
				'order'       => 'DESC',
			]
		);
		$latest = is_array( $latest ) ? reset( $latest ) : false;
		if ( $latest instanceof \WP_Post && (string) get_post_meta( $latest->ID, self::DATA_KEY, true ) === $raw ) {
			return (int) $latest->ID;
		}
		add_filter( 'wp_save_post_revision_check_for_changes', '__return_false', 99 );
		$revision = wp_save_post_revision( $post_id );
		remove_filter( 'wp_save_post_revision_check_for_changes', '__return_false', 99 );
		return is_int( $revision ) ? $revision : 0;
	}

	/**
	 * 經 Elementor Document 存檔並驗證。
	 *
	 * @param \WP_Post          $post       文章。
	 * @param array<int, mixed> $tree       新的元素樹。
	 * @param string            $snapshot   寫前的原始 _elementor_data（失敗還原用）。
	 * @param string[]          $expect_ids 存完一定要找得到的元素 ID。
	 * @return array{hash: string, modified_gmt: string, revision_before: int, revision_after: int, tree: array<int, mixed>, warnings: string[]}|\WP_Error
	 */
	public static function save( \WP_Post $post, array $tree, string $snapshot, array $expect_ids = [] ) {
		$post_id  = (int) $post->ID;
		$warnings = [];
		$tree     = array_values( $tree );

		$before = self::snapshot_revision( $post_id, $snapshot );
		if ( $before <= 0 ) {
			$warnings[] = '這頁沒有開修訂版本（或 WordPress 拒絕建立），改之前的版本無法從後台「修訂版本」還原。';
		}

		$document = \Elementor\Plugin::$instance->documents->get( $post_id, false );
		if ( ! $document ) {
			return new \WP_Error( 'document_unavailable', 'Elementor 無法把這篇當成可編輯的文件開啟，沒有存檔。' );
		}
		// 1.4.0 複審 D1：存檔前的整列快照（Elementor 存檔會把元件的純文字寫進文章內容、產生修訂版本）；
		// 存檔失敗、讀回不對、存完讀回再檢查不過時連文章內容一起換回、刪掉這次產生的修訂版本（YSPostRollback）。
		// 存檔後、檢查完之前請求中斷（逾時、致命錯誤）也在 shutdown 照快照還原。
		// 1.4.0 複審 D2 S6：shutdown 時元素資料也是條件還原：資料庫裡還是這個請求存進去的那份（arm 記下的寫入值）才換回。
		$snap = \YangSheep\MCP\Tools\Core\YSPostRollback::snapshot( $post_id );
		if ( null !== $snap ) {
			\YangSheep\MCP\Tools\Core\YSPostRollback::arm(
				$post_id,
				$snap,
				'Elementor 頁面',
				static function ( array $meta ) use ( $post_id, $snapshot ): string {
					$rows = $meta[ self::DATA_KEY ] ?? null;
					if ( null === $rows ) {
						return '沒有記到這個請求存進去的元素資料，元素資料沒有動。';
					}
					return 1 === count( $rows ) ? self::restore_if( $post_id, $snapshot, (string) $rows[0] ) : '元素資料存完不是一筆，沒有動，請到 Elementor 編輯器確認。';
				},
				[ self::DATA_KEY ]
			);
		}
		try {
			$ok = $document->save( [ 'elements' => $tree ] ); // 只傳 elements：傳 settings 會整包覆蓋頁面設定。
		} catch ( \Throwable $e ) {
			self::restore( $post_id, $snapshot );
			$rest = self::undo_post( $post_id, $snap, null, null );
			// Elementor 的例外原文只寫 error_log，回給 AI 的是固定文字（1.4.0 複審 D2 L3：文章列的還原結果接在後面）。
			return \YangSheep\MCP\Security\YSErrorSanitizer::from_exception( 'elementor_save_failed', 'Elementor 存檔時出錯，已還原成改之前的版本（Elementor 的訊息只記在伺服器的錯誤紀錄，不回給 AI）。' . $rest, 'Elementor 存檔 #' . (int) $post_id, $e );
		}
		if ( true !== $ok ) {
			self::restore( $post_id, $snapshot );
			$rest = self::undo_post( $post_id, $snap, null, null );
			return new \WP_Error( 'elementor_save_refused', 'Elementor 拒絕存檔（綁定帳號不能用 Elementor 編輯這頁，或 Elementor 的角色管理排除了這個角色），已還原。' . $rest );
		}

		// 讀回驗證。
		wp_cache_delete( $post_id, 'post_meta' );
		$stored = get_post_meta( $post_id, self::DATA_KEY, true );
		$stored = is_string( $stored ) ? $stored : '';
		$fresh  = '' !== $stored ? json_decode( $stored, true ) : null;
		$fresh  = is_array( $fresh ) ? array_values( $fresh ) : null;
		if ( null === $fresh || ( [] === $fresh && [] !== $tree ) ) {
			self::restore( $post_id, $snapshot );
			$rest = self::undo_post( $post_id, $snap, null, $stored );
			return new \WP_Error( 'elementor_save_empty', 'Elementor 回報存檔成功，但讀回是空的（已知的 Elementor 4.2 問題）。已還原成改之前的版本。' . $rest );
		}
		$want = YSElementorTree::count_nodes( $tree );
		$got  = YSElementorTree::count_nodes( $fresh );
		$ids  = YSElementorTree::collect_ids( $fresh );
		$miss = array_values( array_filter( $expect_ids, static fn( $id ): bool => ! isset( $ids[ (string) $id ] ) ) );
		if ( $want !== $got || [] !== $miss ) {
			self::restore( $post_id, $snapshot );
			$rest = self::undo_post( $post_id, $snap, null, $stored );
			return new \WP_Error( 'verify_failed', '存檔後讀回的元素數（' . $got . '）跟送出的（' . $want . '）不一樣' . ( [] !== $miss ? '，少了 ' . implode( '、', array_slice( $miss, 0, 10 ) ) : '' ) . '（Elementor 會丟掉不認得的元素）。已還原成改之前的版本。' . $rest );
		}
		// 1.4.0 複審 D：實際存下的值再檢查一次會讀資料的短代碼（綁定帳號沒有 unfiltered_html 時 Elementor 存檔跑 kses_post_deep，
		// 拿掉標籤之後才拼出來的；其他外掛的 elementor/document/before_save 也可能改資料）。基準是寫入前的資料庫值與送出的樹。
		$before_tree = '' !== $snapshot ? json_decode( $snapshot, true ) : null;
		// 1.4.0 複審 D3：實際執行偵測時 global $post 是這一頁（gallery 這類短代碼照前台的樣子跑）。
		$recheck = \YangSheep\MCP\Security\YSShortcodeGuard::recheck_stored( $fresh, is_array( $before_tree ) ? $before_tree : null, $tree, 'Elementor 元素資料', null, get_post( $post_id ) );
		// 1.4.0 複審 D1：Elementor 存檔順手寫進文章內容的純文字（db.php get_plain_text_from_data 會刪 div、span、i 標籤與「 class="…"」，
		// 可以把名稱的兩段接起來；RSS、搜尋摘要、關掉 Elementor 時輸出、跑短代碼）也再檢查：基準是寫入前的文章內容與存下的元素資料。
		$text = null;
		if ( null === $recheck && null !== $snap ) {
			$recheck = \YangSheep\MCP\Tools\Core\YSPostRollback::find( $post_id, $snap, [], 'Elementor 寫進文章內容的純文字（#' . $post_id . '）', $fresh, $text );
		}
		if ( null !== $recheck ) {
			$meta = self::restore_if( $post_id, $snapshot, $stored );
			$rest = self::undo_post( $post_id, $snap, $text, $stored );
			return \YangSheep\MCP\Security\YSShortcodeGuard::with_outcome( $recheck, $meta . $rest );
		}
		\YangSheep\MCP\Tools\Core\YSPostRollback::disarm( $post_id );

		// 重產 CSS。
		if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
			try {
				\Elementor\Core\Files\CSS\Post::create( $post_id )->update();
			} catch ( \Throwable $e ) {
				$warnings[] = '已存檔，但 Elementor 沒能重產這頁的 CSS；下次有人瀏覽時會自動重產。';
			}
		}
		// 讓開著這頁的 Elementor 編輯器知道「被 AI 改過」，它存檔時會提示衝突，不會默默蓋回去。
		if ( class_exists( '\Elementor\Modules\Mcp\Utils\Editor_Sync_State' ) && method_exists( '\Elementor\Modules\Mcp\Utils\Editor_Sync_State', 'set_mcp_mutation' ) ) {
			\Elementor\Modules\Mcp\Utils\Editor_Sync_State::set_mcp_mutation( $post_id );
		}

		$after = self::snapshot_revision( $post_id, $stored );
		clean_post_cache( $post_id );
		$post_now = get_post( $post_id );
		return [
			'hash'            => md5( $stored ),
			'modified_gmt'    => $post_now instanceof \WP_Post ? (string) $post_now->post_modified_gmt : '',
			'revision_before' => $before,
			'revision_after'  => $after,
			'tree'            => $fresh,
			'warnings'        => $warnings,
		];
	}

	/**
	 * 還原成寫前的原始 meta，並清掉這頁的 CSS 與元素快取。
	 *
	 * @param int    $post_id  文章 ID。
	 * @param string $snapshot 寫前的原始值。
	 */
	public static function restore( int $post_id, string $snapshot ): void {
		if ( '' === $snapshot ) {
			delete_post_meta( $post_id, self::DATA_KEY );
		} else {
			update_metadata( 'post', $post_id, self::DATA_KEY, wp_slash( $snapshot ) );
		}
		delete_post_meta( $post_id, '_elementor_element_cache' );
		if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
			try {
				\Elementor\Core\Files\CSS\Post::create( $post_id )->delete();
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		wp_cache_delete( $post_id, 'post_meta' );
	}

	/**
	 * 1.4.0 複審 D1：元素資料的條件還原：資料庫裡還是這次存的那份才換回寫入前的（免得蓋掉別人之後的存檔），清元素快取與 CSS，讀回核對。
	 * 1.4.0 複審 D3：比對用 BINARY（meta_value 的定序不分大小寫，別人只改了大小寫的存檔也會被當成同一份蓋掉）。
	 *
	 * @param int    $post_id  文章 ID。
	 * @param string $snapshot 寫前的原始值（空字串＝原本沒有）。
	 * @param string $stored   這次存完讀回的原始值。
	 * @return string 給 AI 的說明。
	 */
	private static function restore_if( int $post_id, string $snapshot, string $stored ): string {
		global $wpdb;
		if ( '' === $snapshot ) {
			$done = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s", $post_id, self::DATA_KEY, $stored ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = BINARY %s", $snapshot, $post_id, self::DATA_KEY, $stored ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		wp_cache_delete( $post_id, 'post_meta' );
		delete_post_meta( $post_id, '_elementor_element_cache' );
		if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
			try {
				\Elementor\Core\Files\CSS\Post::create( $post_id )->delete();
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		wp_cache_delete( $post_id, 'post_meta' );
		$now = get_post_meta( $post_id, self::DATA_KEY, true );
		$now = is_string( $now ) ? $now : '';
		if ( $now === $snapshot ) {
			return '元素資料已還原成改之前的版本。';
		}
		return 0 === (int) $done
			? '元素資料沒有還原：存完之後這頁又被存過（可能有人同時在改），為了不蓋掉別人的修改沒有動，請立刻重讀確認。'
			: '還原元素資料後讀回跟改之前不同，請到 Elementor 編輯器確認。';
	}

	/**
	 * 1.4.0 複審 D1：連 Elementor 存檔順手改的也換回：文章那一列（Elementor 把元件的純文字存進 post_content，RSS、關掉 Elementor 時會輸出、
	 * 跑短代碼）照寫入前的快照換回，刪掉這次存檔產生的修訂版本（修訂版本帶著這次存的元素資料，從 Elementor 的修訂紀錄套用就又寫回去；
	 * 只刪元素資料等於這次讀回值的），清頁面快取（YSPostRollback::undo）。解除 shutdown 還原。
	 *
	 * @param int                        $post_id 文章 ID。
	 * @param array<string, mixed>|null  $snap    寫入前的快照。
	 * @param array<string, string>|null $text    檢查時讀到的標題、內容、摘要（null＝重讀）。
	 * @param string|null                $stored  這次存完讀回的元素資料（null＝不知道，修訂版本只看內容）。
	 * @return string 給 AI 的說明。
	 */
	private static function undo_post( int $post_id, ?array $snap, ?array $text, ?string $stored ): string {
		if ( null === $snap ) {
			return '';
		}
		$match = null === $stored ? null : static fn( \WP_Post $rev ): bool => (string) get_post_meta( $rev->ID, self::DATA_KEY, true ) === $stored;
		$msg   = \YangSheep\MCP\Tools\Core\YSPostRollback::undo( $post_id, $snap, $text, $match );
		\YangSheep\MCP\Tools\Core\YSPostRollback::disarm( $post_id );
		return $msg;
	}
	/**
	 * 寫入成功後的共同回傳。
	 *
	 * @param \WP_Post             $post  文章。
	 * @param array<string, mixed> $saved save() 的結果。
	 * @param array<string, mixed> $extra 各工具多回的欄位。
	 * @return array<string, mixed>
	 */
	public static function result( \WP_Post $post, array $saved, array $extra = [] ): array {
		return array_merge(
			[
				'post_id'         => (int) $post->ID,
				'hash'            => $saved['hash'],
				'modified_gmt'    => $saved['modified_gmt'],
				'revision_before' => $saved['revision_before'],
				'revision_after'  => $saved['revision_after'],
				'view_url'        => (string) get_permalink( $post->ID ),
			],
			$extra,
			[ 'warnings' => array_values( array_merge( $saved['warnings'], (array) ( $extra['warnings'] ?? [] ) ) ) ]
		);
	}
}
