<?php
/**
 * multilingual：譯文寫入（translations-update 與 AI 翻譯共用）
 *
 * 照 TP 翻譯編輯器存檔的順序（includes/class-editor-api-regular-strings.php save_translations_of_strings()）：
 * 清洗 → update_strings( id, translated, status, block_type ) → remove_possible_duplicates( 'regular' )
 * → do_action( 'trp_save_editor_translations_regular_strings', $update_strings, $settings )，讓其他外掛收得到同一個 action。
 *
 * 不走 TP 的 process_strings 類入口：那條路在 TP 開了自動翻譯時會呼叫 TP 的機器翻譯（另一筆費用）。
 *
 * 防衝突：每筆帶 expected_translated（目前譯文），寫入前重讀字典列比對，不符就跳過（skipped_conflicts）。
 * 讀與寫之間仍有極短的空檔（TP 自己的編輯器也沒有鎖），寫完再讀回確認。
 *
 * @package YangSheep\MCP\Tools\Multilingual
 */

namespace YangSheep\MCP\Tools\Multilingual;

use YangSheep\MCP\Tools\YSCachePurger;

defined( 'ABSPATH' ) || exit;

final class YSMultilingualWriter {

	/** @var string[]|null 選單上的字（每次 apply() 重讀）。 */
	private static ?array $menu_labels = null;

	/**
	 * 寫一批譯文。
	 *
	 * @param string                           $language 目標語言（呼叫端已驗證）。
	 * @param array<int, array<string, mixed>> $items    每筆 original_id、translated、expected_translated、status（1 或 2）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function apply( string $language, array $items ) {
		$query = YSMultilingualEnv::query();
		if ( ! $query || ! method_exists( $query, 'update_strings' ) || ! method_exists( $query, 'insert_strings' ) ) {
			return new \WP_Error( 'tp_unavailable', 'TranslatePress 的寫入介面不可用。' );
		}
		self::$menu_labels = null;

		$ids       = array_values( array_unique( array_map( static fn( array $i ): int => (int) $i['original_id'], $items ) ) );
		$originals = YSMultilingualStrings::originals( $ids );
		$posts     = YSMultilingualStrings::post_ids_for( $ids );
		$current   = YSMultilingualStrings::dictionary_rows( $ids, $language );

		$results   = [];
		$conflicts = [];
		$pending   = []; // original_id => 要寫的資料
		$to_insert = []; // 字典還沒有這個語言的列的原文
		$seen      = [];
		$can_edit  = [];

		foreach ( $items as $item ) {
			$oid = (int) $item['original_id'];
			if ( isset( $seen[ $oid ] ) ) {
				$results[] = self::item_error( $oid, 'duplicate_item', '同一個 original_id 重複送了兩次，只處理第一筆。' );
				continue;
			}
			$seen[ $oid ] = true;
			if ( ! isset( $originals[ $oid ] ) ) {
				$results[] = self::item_error( $oid, 'original_not_found', '找不到這個 original_id。請先用 multilingual-post-strings-get 或 strings-search 取得正確的 ID。' );
				continue;
			}
			// 關聯的文章，綁定帳號都要能編輯（已刪除的文章不算）。
			$denied = 0;
			foreach ( array_unique( $posts[ $oid ] ?? [] ) as $pid ) {
				if ( ! isset( $can_edit[ $pid ] ) ) {
					$can_edit[ $pid ] = ! ( get_post( $pid ) instanceof \WP_Post ) || current_user_can( 'edit_post', $pid );
				}
				if ( ! $can_edit[ $pid ] ) {
					$denied = $pid;
					break;
				}
			}
			if ( $denied > 0 ) {
				$results[] = self::item_error( $oid, 'forbidden', '這段文字也用在文章 #' . $denied . '，綁定的帳號沒有編輯那篇的權限，不能改。' );
				continue;
			}
			$row      = $current[ $oid ] ?? null;
			$existing = $row && null !== $row['translated'] ? (string) $row['translated'] : '';
			if ( $existing !== (string) $item['expected_translated'] ) {
				$conflicts[] = [
					'original_id'        => $oid,
					'current_translated' => $existing,
					'current_status'     => $row ? (int) $row['status'] : 0,
				];
				continue;
			}
			$clean = self::checked( (string) $item['translated'], $existing, (string) $originals[ $oid ] );
			if ( is_wp_error( $clean ) ) {
				$results[] = self::item_error( $oid, (string) $clean->get_error_code(), $clean->get_error_message() );
				continue;
			}
			$pending[ $oid ] = [
				'translated' => $clean,
				'status'     => '' === $clean ? YSMultilingualEnv::STATUS_NOT_TRANSLATED : (int) $item['status'],
			];
			if ( ! $row ) {
				$to_insert[ $oid ] = $originals[ $oid ];
			}
		}

		// 這個語言還沒有字典列的原文：先用 TP 的 insert_strings 建列（status 0），再取回 id。
		if ( [] !== $to_insert ) {
			$query->insert_strings( array_values( $to_insert ), $language );
			$fresh = YSMultilingualStrings::dictionary_rows( array_keys( $to_insert ), $language );
			foreach ( $to_insert as $oid => $original ) {
				if ( isset( $fresh[ $oid ] ) ) {
					$current[ $oid ] = $fresh[ $oid ];
				} else {
					unset( $pending[ $oid ] );
					$results[] = self::item_error( $oid, 'write_failed', '建立這個語言的字典列失敗。' );
				}
			}
		}

		$update = [];
		foreach ( $pending as $oid => $data ) {
			$row      = $current[ $oid ];
			$update[] = [
				'id'         => (int) $row['id'],
				'original'   => (string) $row['original'],
				'translated' => $data['translated'],
				'status'     => $data['status'],
				'block_type' => (int) $row['block_type'],
			];
		}
		if ( [] !== $update ) {
			$query->update_strings( $update, $language, [ 'id', 'translated', 'status', 'block_type' ] );
			if ( method_exists( $query, 'remove_possible_duplicates' ) ) {
				$query->remove_possible_duplicates( $update, $language, 'regular' );
			}
			do_action( 'trp_save_editor_translations_regular_strings', [ $language => $update ], YSMultilingualEnv::tp_settings() );
		}

		// 讀回確認。
		$shared  = YSMultilingualStrings::shared_counts( array_keys( $pending ) );
		$after   = YSMultilingualStrings::dictionary_rows( array_keys( $pending ), $language );
		$written = 0;
		foreach ( $pending as $oid => $data ) {
			self::mark_pages( $posts[ $oid ] ?? [], (string) ( $originals[ $oid ] ?? '' ) ); // 讀回不符也可能已經改到，一樣清。
			$row = $after[ $oid ] ?? null;
			$got = $row && null !== $row['translated'] ? (string) $row['translated'] : '';
			if ( ! $row || $got !== $data['translated'] || (int) $row['status'] !== $data['status'] ) {
				$results[] = self::item_error( $oid, 'write_failed', '寫入後讀回的內容不符，請重讀後再試。' );
				continue;
			}
			++$written;
			$entry = [
				'original_id'     => $oid,
				'ok'              => true,
				'status'          => $data['status'],
				'status_label'    => YSMultilingualEnv::STATUS_LABELS[ $data['status'] ] ?? (string) $data['status'],
				'shared_by_posts' => $shared[ $oid ] ?? 0,
			];
			if ( ( $shared[ $oid ] ?? 0 ) > 1 ) {
				$entry['warning'] = '這段文字也用在其他 ' . ( $shared[ $oid ] - 1 ) . ' 篇，譯文會一起改。';
			}
			$results[] = $entry;
		}
		usort( $results, static fn( array $a, array $b ): int => $a['original_id'] <=> $b['original_id'] );

		$out = [
			'written'           => $written,
			'failed'            => count( array_filter( $results, static fn( array $r ): bool => empty( $r['ok'] ) ) ),
			'skipped_conflicts' => $conflicts,
			'results'           => $results,
		];
		if ( [] !== $conflicts ) {
			$out['hint'] = '有 ' . count( $conflicts ) . ' 筆的目前譯文和 expected_translated 不同（translation_conflict），沒有寫。請重讀後再決定。';
		}
		return $out;
	}

	/**
	 * 1.4.7：譯文存在 TranslatePress 自己的資料表，YSCachePurger 的 hook 看不到，自己標記要清的頁面：
	 * 用到這段文字的文章（連同各語言的網址）；查不到用在哪篇（選單、頁首、頁尾），或同時是選單上的字，就清整站。
	 *
	 * @param int[]  $post_ids 用到這段文字的文章。
	 * @param string $original 原文。
	 */
	private static function mark_pages( array $post_ids, string $original ): void {
		if ( [] === $post_ids || in_array( self::plain( $original ), self::menu_labels(), true ) ) {
			YSCachePurger::on_site_wide( __( '譯文', 'ys-mcp' ) );
			return;
		}
		foreach ( array_unique( $post_ids ) as $post_id ) {
			YSCachePurger::on_post( (int) $post_id );
		}
	}

	/**
	 * 選單上的字（傳統選單、區塊導覽，與導覽裡的頁面清單）。選單印在每一頁上，TranslatePress 只記得這段文字用在哪幾篇文章：
	 * 頁面標題「聯絡我們」常常也是選單文字，改了譯文每一頁都會變。
	 *
	 * @return string[]
	 */
	private static function menu_labels(): array {
		if ( null === self::$menu_labels ) {
			$labels = [];
			foreach ( wp_get_nav_menus() as $menu ) {
				foreach ( (array) wp_get_nav_menu_items( $menu ) as $item ) {
					$labels[] = is_object( $item ) ? (string) ( $item->title ?? '' ) : '';
				}
			}
			foreach ( get_posts( [ 'post_type' => 'wp_navigation', 'post_status' => 'publish', 'numberposts' => 20 ] ) as $nav ) {
				preg_match_all( '/"label":("(?:[^"\\\\]|\\\\.)*")/', (string) $nav->post_content, $m );
				$labels = array_merge( $labels, array_map( static fn( string $j ): string => (string) json_decode( $j ), $m[1] ) );
				if ( str_contains( (string) $nav->post_content, 'wp:page-list' ) ) {
					$labels = array_merge( $labels, wp_list_pluck( (array) get_pages(), 'post_title' ) );
				}
			}
			self::$menu_labels = array_values( array_unique( array_filter( array_map( [ self::class, 'plain' ], $labels ) ) ) );
		}
		return self::$menu_labels;
	}

	/**
	 * 去掉標籤與 HTML 實體，比對文字用。
	 *
	 * @param string $text 文字。
	 */
	private static function plain( string $text ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * 0.3.0-beta.10：一筆譯文的檢查與清洗（apply() 用；translations-update 與 AI 翻譯共用）：清洗前查一次不安全 HTML、
	 * 清洗（clean()）、清洗後跟原本不同時再查一次。回要存的譯文，或 WP_Error（ys_mcp_unsafe_html、translation_rejected）。
	 *
	 * @param string $translated 要寫的譯文。
	 * @param string $existing   目前的譯文（沒有時空字串）。
	 * @param string $original   原文。
	 * @return string|\WP_Error
	 */
	public static function checked( string $translated, string $existing, string $original ) {
		// 0.3.0-beta.9：不安全的 HTML 拒收（不靠 clean() 的清洗偷偷拿掉）；原文或目前譯文就有的照收。
		$unsafe = self::unsafe_error( $translated, $existing, $original );
		if ( null !== $unsafe ) {
			return new \WP_Error( \YangSheep\MCP\Security\YSHtmlGuard::CODE, $unsafe );
		}
		$clean = self::clean( $translated );
		if ( '' === $clean && '' !== trim( $translated ) ) {
			return new \WP_Error( 'translation_rejected', '譯文清洗後是空的（可能只有不允許的 HTML，例如 script）。' );
		}
		// 0.3.0-beta.10：清洗（TranslatePress 的 trp_sanitize_string 或 wp_kses_post）之後才是要存的譯文，不同時再查一次
		// （清洗可能解開實體、把拆開的字串接成新的標籤或屬性）。
		$unsafe = $clean !== $translated ? self::unsafe_error( $clean, $existing, $original ) : null;
		if ( null !== $unsafe ) {
			return new \WP_Error( \YangSheep\MCP\Security\YSHtmlGuard::CODE, '清洗後的' . $unsafe );
		}
		return $clean;
	}

	/**
	 * 0.3.0-beta.9：譯文的不安全 HTML 檢查（YSHtmlGuard）。跟原文與目前的譯文比：
	 * 譯文照搬原文裡就有的（例如管理員放的追蹤連結）只警告、不擋；新寫的拒收。純函式（只看傳進來的字串）。
	 *
	 * @param string $translated 要寫的譯文。
	 * @param string $existing   目前的譯文（沒有時空字串）。
	 * @param string $original   原文。
	 * @return string|null 錯誤訊息；沒問題回 null。
	 */
	public static function unsafe_error( string $translated, string $existing, string $original ): ?string {
		$check = \YangSheep\MCP\Security\YSHtmlGuard::check_document( $translated, $original . "\n" . $existing, 'translated' );
		return is_wp_error( $check ) ? $check->get_error_message() : null;
	}

	/**
	 * 譯文清洗（同 TP 編輯器：網址用 esc_url_raw，其他用 trp_sanitize_string）。
	 *
	 * @param string $text 譯文。
	 */
	public static function clean( string $text ): string {
		if ( '' === trim( $text ) ) {
			return '';
		}
		if ( filter_var( $text, FILTER_VALIDATE_URL ) ) {
			return (string) esc_url_raw( $text );
		}
		if ( function_exists( 'trp_sanitize_string' ) ) {
			return (string) trp_sanitize_string( $text );
		}
		return trim( (string) wp_kses_post( $text ) );
	}

	/**
	 * 單筆錯誤。
	 *
	 * @param int    $original_id original_id。
	 * @param string $code        代碼。
	 * @param string $message     訊息。
	 * @return array<string, mixed>
	 */
	private static function item_error( int $original_id, string $code, string $message ): array {
		return [
			'original_id' => $original_id,
			'ok'          => false,
			'error'       => $code,
			'message'     => $message,
		];
	}
}
