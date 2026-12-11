<?php
/**
 * 存完讀回再檢查會讀資料的短代碼，不過就還原（1.4.0 複審 D1，共用）
 *
 * 文章、頁面、媒體、Elementor 頁面、JetEngine CCT 對應的單篇文章，存檔時會再經過 WordPress 的 kses（綁定帳號沒有 unfiltered_html）、
 * Elementor、其他外掛的存檔 filter；過濾後才拼出來的會讀資料的短代碼，寫入前看送出的值不一定看得到。這裡在寫入後：
 * 1. 讀回資料庫實際存的標題、內容、摘要，跟寫入前的值與送出的值比（YSShortcodeGuard::recheck_stored，比短代碼本身）。
 * 2. 有新的：修改的把寫入前的整列快照（標題、內容、摘要、狀態、網址代稱、日期、上層、排序、密碼、範本）直接寫回資料庫
 *    （條件寫入：資料庫還是這次存的那份才換，免得蓋掉別人之後的修改）；新建的整篇刪掉，刪不掉就改成草稿並清空。
 *    刪掉這次存檔產生的修訂版本（比寫入前最新的修訂版本新、作者是綁定帳號、不是自動儲存、內容是這次存的那份）。
 *    換回、刪除都讀回核對，對不上就照實寫在訊息裡。最後清這篇的頁面快取（含寫入後那一刻的網址）。
 * 3. 寫入到檢查完之間請求中途結束（逾時、致命錯誤）：shutdown 時照快照還原（arm／disarm）。
 *    1.4.0 複審 D2 S6：shutdown 的條件是 arm 之後這個請求自己寫進去的值（wp_insert_post_data 記下的標題、內容、摘要；
 *    arm 時指定的 meta 在寫入後讀回的列）：資料庫還是這些值才換回，沒有記到寫入就不動文章列。
 *
 * 換不回來的：存檔時其他外掛跑過的動作（發布通知、分類計數、外部同步…）、post_modified（留著，記錄有寫過）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSShortcodeGuard;
use YangSheep\MCP\Tools\YSCachePurger;

defined( 'ABSPATH' ) || exit;

final class YSPostRollback {

	/** 讀回再檢查的欄位。 */
	public const TEXT = [ 'post_content', 'post_title', 'post_excerpt' ];

	/** 還原時換回的欄位（wp_posts 整列快照）。 */
	private const COLUMNS = [ 'post_content', 'post_title', 'post_excerpt', 'post_status', 'post_name', 'post_date', 'post_date_gmt', 'post_parent', 'menu_order', 'post_password' ];

	/** 欄位的中文名（訊息用）。 */
	private const LABELS = [
		'post_content'  => '內容',
		'post_title'    => '標題',
		'post_excerpt'  => '摘要',
		'post_status'   => '狀態',
		'post_name'     => '網址代稱',
		'post_date'     => '日期',
		'post_date_gmt' => '日期（GMT）',
		'post_parent'   => '上層',
		'menu_order'    => '排序',
		'post_password' => '密碼',
		'template'      => '範本',
	];

	/** 範本的 meta。 */
	private const TEMPLATE = '_wp_page_template';

	/** 1.4.0 複審 D2 L7：文章列裡不會執行短代碼的欄位（舊短代碼從這些欄位搬到內容不算照收過）。 */
	public const TEXT_ONLY = [ 'post_title', 'post_excerpt' ];

	/**
	 * @var array<int, array{snap: ?array<string, mixed>, label: string, before_undo: ?callable, watch: string[], written: ?array<string, string>, meta: array<string, string[]>}>
	 * 寫入後、檢查完之前的還原；written、meta 是 arm 之後這個請求寫進去的值（S6）。
	 */
	private static array $armed = [];

	/** shutdown 已經登記。 */
	private static bool $registered = false;

	/**
	 * 寫入前的快照：整列欄位、範本、最新的修訂版本 ID、綁定帳號。找不到文章回 null。
	 *
	 * @param int $id 文章 ID。
	 * @return array{id: int, row: array<string, string>, template: ?string, revision: int, user: int}|null
	 */
	public static function snapshot( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_array( $row ) ) {
			return null;
		}
		$template = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", $id, self::TEMPLATE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$cols     = [];
		foreach ( self::COLUMNS as $col ) {
			$cols[ $col ] = (string) ( $row[ $col ] ?? '' );
		}
		return [
			'id'       => $id,
			'row'      => $cols,
			'template' => null === $template ? null : (string) $template,
			'revision' => self::max_revision( $id ),
			'user'     => get_current_user_id(),
		];
	}

	/**
	 * 這篇目前最新（ID 最大）的修訂版本，沒有回 0（含自動儲存；之後產生的 ID 一定比它大）。
	 *
	 * @param int $id 文章 ID。
	 */
	public static function max_revision( int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision'", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 寫入前：請求中途結束時 shutdown 照快照還原（新建的刪掉）。要在寫入之前叫（寫入時記下這次寫進去的值，S6）。
	 *
	 * @param int                       $id          文章 ID。
	 * @param array<string, mixed>|null $snap        寫入前的快照（新建 null）。
	 * @param string                    $label       訊息裡的名稱。
	 * @param callable|null             $before_undo 還原文章前先做的（收這個請求寫進 $watch 的 meta 列：鍵 => 讀回的列，回說明；例：Elementor 條件換回元素資料）。
	 * @param string[]                  $watch       要記下寫入值的 meta 鍵。
	 */
	public static function arm( int $id, ?array $snap, string $label, ?callable $before_undo = null, array $watch = [] ): void {
		self::$armed[ $id ] = [
			'snap'        => $snap,
			'label'       => $label,
			'before_undo' => $before_undo,
			'watch'       => array_values( array_map( 'strval', $watch ) ),
			'written'     => null,
			'meta'        => [],
		];
		if ( ! self::$registered ) {
			self::$registered = true;
			register_shutdown_function( [ self::class, 'on_shutdown' ] );
			// 1.4.0 複審 D3：媒體（附件）存檔走 wp_insert_attachment_data，不經 wp_insert_post_data：兩個都記。
			add_filter( 'wp_insert_post_data', [ self::class, 'capture_row' ], PHP_INT_MAX, 2 );
			add_filter( 'wp_insert_attachment_data', [ self::class, 'capture_row' ], PHP_INT_MAX, 2 );
			foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
				add_action( $hook, [ self::class, 'capture_meta' ], PHP_INT_MAX, 3 );
			}
		}
	}

	/**
	 * 1.4.0 複審 D2 S6：wp_insert_post 真正寫進資料庫的標題、內容、摘要（filter 之後、wp_unslash 之前的那份）記在 arm 的文章上。
	 * 1.4.0 複審 D3：媒體的 wp_insert_attachment_data 也掛這個（參數一樣：要寫的欄位、參數）。
	 *
	 * @param array<string, mixed> $data    要寫的欄位（slashed）。
	 * @param array<string, mixed> $postarr 參數。
	 * @return array<string, mixed>
	 */
	public static function capture_row( $data, $postarr ) {
		$id = is_array( $postarr ) ? (int) ( $postarr['ID'] ?? 0 ) : 0;
		if ( $id > 0 && isset( self::$armed[ $id ] ) && is_array( $data ) ) {
			$row = [];
			foreach ( self::TEXT as $col ) {
				$row[ $col ] = (string) wp_unslash( (string) ( $data[ $col ] ?? '' ) );
			}
			self::$armed[ $id ]['written'] = $row;
		}
		return $data;
	}

	/**
	 * 1.4.0 複審 D2 S6：arm 時指定的 meta 一寫入就讀回那個鍵現在的列（這個請求寫進去的值）。
	 *
	 * @param mixed  $meta_id   meta ID。
	 * @param int    $object_id 文章 ID。
	 * @param string $meta_key  鍵。
	 */
	public static function capture_meta( $meta_id, $object_id, $meta_key ): void {
		$id  = (int) $object_id;
		$key = (string) $meta_key;
		if ( isset( self::$armed[ $id ] ) && in_array( $key, self::$armed[ $id ]['watch'], true ) ) {
			self::$armed[ $id ]['meta'][ $key ] = self::meta_rows( $id, [ $key ] )[ $key ];
		}
	}

	/**
	 * 檢查完（通過或已經還原）。
	 *
	 * @param int $id 文章 ID。
	 */
	public static function disarm( int $id ): void {
		unset( self::$armed[ $id ] );
	}

	/**
	 * 1.4.0 複審 D2：arm 之後這個請求寫進 $watch 的 meta 列（鍵 => 讀回的列；沒寫過的鍵沒有）。
	 *
	 * @param int $id 文章 ID。
	 * @return array<string, string[]>
	 */
	public static function written_meta( int $id ): array {
		return self::$armed[ $id ]['meta'] ?? [];
	}

	/** 請求結束時還有沒檢查完的寫入（中途逾時、致命錯誤）：照快照還原，寫進錯誤紀錄。 */
	public static function on_shutdown(): void {
		if ( [] === self::$armed ) {
			return;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 30 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 有些主機停用。
		}
		foreach ( self::$armed as $id => $entry ) {
			unset( self::$armed[ $id ] );
			try {
				$msg = '';
				if ( is_callable( $entry['before_undo'] ) ) {
					$msg .= (string) ( $entry['before_undo'] )( $entry['meta'] );
				}
				// 1.4.0 複審 D2 S6：條件是這個請求寫進去的值（以前重讀目前的值當條件，等於無條件換回，會蓋掉別人之後的修改）。
				if ( null !== $entry['snap'] && null === $entry['written'] ) {
					$msg .= '沒有記到這個請求寫進文章列的值（可能還沒寫），文章列沒有動。';
				} else {
					$msg .= self::undo( (int) $id, $entry['snap'], $entry['written'] );
				}
			} catch ( \Throwable $e ) {
				$msg = '還原時出錯（' . get_class( $e ) . '）';
			}
			error_log( 'YS MCP：' . $entry['label'] . ' #' . (int) $id . ' 寫入後還沒檢查完請求就結束了，已照寫入前的快照處理：' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * 讀回再檢查，有新的就還原並回 WP_Error（訊息附上還原結果）；沒有回 null。不管結果都解除 arm。
	 *
	 * @param int                       $id       文章 ID。
	 * @param array<string, mixed>|null $snap     寫入前的快照（新建 null）。
	 * @param array<string, mixed>      $intended 送出、寫入前檢查過的欄位（只看 TEXT；沒送的當成寫入前的值）。
	 * @param string                    $label    訊息裡的名稱。
	 * @param mixed                     $pool     另外的基準（寫入前檢查過的其他值，例：Elementor 存的元素資料）。
	 */
	public static function recheck( int $id, ?array $snap, array $intended, string $label, $pool = null ): ?\WP_Error {
		$stored = null;
		$error  = self::find( $id, $snap, $intended, $label, $pool, $stored );
		if ( null === $error ) {
			self::disarm( $id );
			return null;
		}
		$msg = self::undo( $id, $snap, $stored );
		self::disarm( $id );
		return \YangSheep\MCP\Security\YSShortcodeGuard::with_outcome( $error, $msg );
	}

	/**
	 * 只檢查不還原（呼叫端要先換回別的資料時用）。$stored 帶回讀到的標題、內容、摘要（undo 的條件寫入用）。
	 *
	 * @param int                        $id       文章 ID。
	 * @param array<string, mixed>|null  $snap     寫入前的快照。
	 * @param array<string, mixed>       $intended 送出的欄位。
	 * @param string                     $label    訊息裡的名稱。
	 * @param mixed                      $pool     另外的基準。
	 * @param array<string, string>|null $stored   讀到的值。
	 */
	public static function find( int $id, ?array $snap, array $intended, string $label, $pool = null, ?array &$stored = null ): ?\WP_Error {
		$stored = self::text_row( $id );
		if ( null === $stored ) {
			return null;
		}
		$before = null === $snap ? null : array_intersect_key( $snap['row'], array_flip( self::TEXT ) );
		$want   = [];
		foreach ( self::TEXT as $col ) {
			$want[ $col ] = array_key_exists( $col, $intended ) ? (string) $intended[ $col ] : ( null === $before ? '' : (string) $before[ $col ] );
		}
		if ( $stored === $want && null === $pool ) {
			return null;
		}
		// 1.4.0 複審 D2 L7：標題、摘要不會執行短代碼，跟內容（與另外的基準，例：Elementor 元素資料）分開比。
		// 1.4.0 複審 D3：實際執行偵測時 global $post 是這一篇。
		$target = get_post( $id );
		return YSShortcodeGuard::recheck_stored( $stored, $before, null === $pool ? $want : [ $want, $pool ], $label, YSShortcodeGuard::run_groups( self::TEXT_ONLY ), $target instanceof \WP_Post ? $target : null );
	}

	/**
	 * 還原（修改：換回整列快照；新建：刪掉），刪掉這次產生的修訂版本，清頁面快取。回給 AI 的說明。
	 *
	 * @param int                        $id     文章 ID。
	 * @param array<string, mixed>|null  $snap   寫入前的快照（新建 null）。
	 * @param array<string, string>|null $stored 檢查時讀到的標題、內容、摘要（條件寫入用；null＝重讀，例如 shutdown）。
	 * @param callable|null              $match  修訂版本另外要符合的條件（例：Elementor 的元素資料等於這次存的）。
	 */
	public static function undo( int $id, ?array $snap, ?array $stored, ?callable $match = null ): string {
		global $wpdb;
		$stored = $stored ?? self::text_row( $id );
		$urls   = self::urls( $id );
		if ( null === $snap ) {
			$msg = self::remove_new( $id );
			self::purge( $id, $urls );
			return $msg;
		}
		$msg = [];
		if ( null === $stored ) {
			return '這篇讀不到了（可能被刪除），沒有還原，請到後台確認。';
		}
		$changed = [] !== self::mismatched( $id, $snap );
		if ( $changed ) {
			// 條件寫入：資料庫裡還是這次存的標題、內容、摘要才換回。
			// 1.4.0 複審 D3：用 BINARY 比（欄位的定序不分大小寫，別人只改了大小寫的存檔也會被當成同一份蓋掉）。
			$set  = [];
			$args = [];
			foreach ( $snap['row'] as $col => $value ) {
				$set[]  = '`' . $col . '` = %s';
				$args[] = (string) $value;
			}
			$args = array_merge( $args, [ $id, $stored['post_content'], $stored['post_title'], $stored['post_excerpt'] ] );
			$sql  = "UPDATE {$wpdb->posts} SET " . implode( ', ', $set ) . ' WHERE ID = %d AND BINARY post_content = BINARY %s AND BINARY post_title = BINARY %s AND BINARY post_excerpt = BINARY %s';
			$done = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			clean_post_cache( $id );
			self::restore_template( $id, $snap['template'] );
			if ( 1 === (int) $done ) {
				self::reschedule( $id );
			}
			$bad = self::mismatched( $id, $snap );
			if ( [] === $bad ) {
				$msg[] = '已換回寫入前的整篇（標題、內容、摘要、狀態、網址代稱、日期、上層、排序、密碼、範本）。';
			} elseif ( false === $done ) {
				// 1.4.0 複審 D2 L2：SQL 本身失敗（不是條件不符）。
				$msg[] = '換回寫入前的整篇時資料庫寫入失敗，沒有換回（' . implode( '、', $bad ) . '跟寫入前不同）。請立刻到後台確認並改回去。';
			} elseif ( 1 !== (int) $done ) {
				$msg[] = '沒有換回：存完之後這篇又被改過（可能有人同時在改），為了不蓋掉別人的修改沒有動（' . implode( '、', $bad ) . '跟寫入前不同）。請立刻重讀確認，必要時到後台處理。';
			} else {
				$msg[] = '已換回寫入前的內容，但這些欄位讀回跟寫入前不同：' . implode( '、', $bad ) . '，請到後台確認。';
			}
		}
		$revs = self::drop_revisions( $id, $snap, $stored, $match );
		if ( '' !== $revs ) {
			$msg[]   = $revs;
			$changed = true;
		}
		if ( $changed ) {
			self::purge( $id, $urls );
		}
		return implode( '', $msg );
	}

	/**
	 * 1.4.0 複審 D2 S5：文章這些 meta 鍵在資料庫裡的原始列（照 meta_id 排序；不經快取、不解序列化）。沒有的鍵是空陣列。
	 * 1.4.0 複審 D3：值是 NULL 的列保留 null（以前轉成空字串，換回時 NULL 變成空字串）；鍵用 BINARY 比（定序不分大小寫）。
	 *
	 * @param int      $id   文章 ID。
	 * @param string[] $keys 鍵。
	 * @return array<string, array<int, string|null>>
	 */
	public static function meta_rows( int $id, array $keys ): array {
		global $wpdb;
		$out = array_fill_keys( array_map( 'strval', $keys ), [] );
		if ( [] === $out ) {
			return [];
		}
		$marks = implode( ', ', array_fill( 0, count( $out ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ( {$marks} ) AND BINARY meta_key IN ( {$marks} ) ORDER BY meta_id ASC", array_merge( [ $id ], array_keys( $out ), array_keys( $out ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$key = (string) $row['meta_key'];
			if ( array_key_exists( $key, $out ) ) {
				$out[ $key ][] = null === $row['meta_value'] ? null : (string) $row['meta_value'];
			}
		}
		return $out;
	}

	/**
	 * 1.4.0 複審 D2 S5：meta 的條件換回：每個鍵資料庫裡還是這次寫進去的列（$written）才換回寫入前的列（$before）；
	 * 已經是寫入前的不動；變成別的（別人之後改過，或沒有記到這次寫入）不動並寫進說明。換回後讀回核對，清 meta 快取；
	 * 有 Elementor 的鍵時清它的元素快取與 CSS。
	 *
	 * 1.4.0 複審 D3：每個鍵在一個交易裡換（SELECT … FOR UPDATE 鎖住讀到的列）；不支援交易時也逐列條件刪除（meta_id 加 BINARY 值，
	 * 刪不到就是被改過：已經刪的照原值寫回、不換）。NULL 的列照 NULL 寫回。
	 *
	 * @param int                                   $id      文章 ID。
	 * @param array<string, array<int, string|null>> $before  寫入前的列（meta_rows()）。
	 * @param array<string, array<int, string|null>> $written 這次寫進去的列（讀回的 meta_rows()；沒記到的鍵不換）。
	 * @return string 給 AI 的說明。
	 */
	public static function meta_restore_if( int $id, array $before, array $written ): string {
		if ( [] === $before ) {
			return '';
		}
		$now      = self::meta_rows( $id, array_keys( $before ) );
		$done     = [];
		$conflict = [];
		$failed   = [];
		foreach ( $before as $key => $rows ) {
			$key = (string) $key;
			$cur = $now[ $key ] ?? [];
			if ( $cur === $rows ) {
				continue;
			}
			if ( ! array_key_exists( $key, $written ) || $cur !== $written[ $key ] ) {
				$conflict[] = $key;
				continue;
			}
			$swap = self::meta_swap( $id, $key, $written[ $key ], $rows );
			if ( true === $swap ) {
				$done[] = $key;
			} elseif ( false === $swap ) {
				$conflict[] = $key;
			} else {
				$failed[] = $key;
			}
		}
		wp_cache_delete( $id, 'post_meta' );
		if ( [] === $done && [] === $conflict && [] === $failed ) {
			return '';
		}
		$after = self::meta_rows( $id, $done );
		$bad   = [];
		foreach ( $done as $key ) {
			if ( ( $after[ $key ] ?? [] ) !== $before[ $key ] ) {
				$bad[] = $key;
			}
		}
		$elementor = [] !== array_filter( $done, static fn( string $key ): bool => 0 === strpos( $key, '_elementor' ) );
		if ( $elementor ) {
			delete_post_meta( $id, '_elementor_element_cache' );
			if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
				try {
					\Elementor\Core\Files\CSS\Post::create( $id )->delete();
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
			wp_cache_delete( $id, 'post_meta' );
		}
		$list = static fn( array $keys ): string => implode( '、', array_slice( $keys, 0, 5 ) ) . ( count( $keys ) > 5 ? ' 等 ' . count( $keys ) . ' 個' : '' );
		$msg  = '';
		if ( [] !== $done ) {
			$ok   = array_values( array_diff( $done, $bad ) );
			$msg .= [] !== $ok ? '一起寫回的 meta（' . $list( $ok ) . '）已換回寫入前的值。' : '';
			$msg .= [] !== $bad ? '這些 meta 換回後讀回跟寫入前不同：' . $list( $bad ) . '，請到後台確認。' : '';
		}
		if ( [] !== $conflict ) {
			$msg .= '這些 meta 沒有換回（存完之後又被改過，或沒有記到這次寫入的值）：' . $list( $conflict ) . '，請立刻重讀確認。';
		}
		if ( [] !== $failed ) {
			$msg .= '這些 meta 換回時資料庫寫入失敗，可能沒有換回：' . $list( $failed ) . '，請立刻到後台確認並改回去。';
		}
		return $msg;
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 1.4.0 複審 D3：一個 meta 鍵的條件換回：資料庫裡這個鍵的列還是 $expect（照 meta_id 順序，NULL 算 null）才刪掉、寫回 $rows。
	 * 支援交易時在交易裡做（讀列時 FOR UPDATE）；每一列都用 meta_id 加 BINARY 值（或 IS NULL）條件刪除，刪不到（被改過）就不換：
	 * 有交易的整個撤銷，沒有交易的把已經刪的照原值寫回。回 true（換了）、false（被改過，沒換）、null（資料庫出錯）。
	 *
	 * @param int                     $id     文章 ID。
	 * @param string                  $key    鍵。
	 * @param array<int, string|null> $expect 這次寫進去的列。
	 * @param array<int, string|null> $rows   要寫回的列（寫入前的）。
	 */
	private static function meta_swap( int $id, string $key, array $expect, array $rows ): ?bool {
		global $wpdb;
		$tx     = false !== $wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok     = false;
		$gone   = [];
		$put    = 0;
		$result = null;
		try {
			$cur = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND BINARY meta_key = %s ORDER BY meta_id ASC" . ( $tx ? ' FOR UPDATE' : '' ), $id, $key, $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( ! is_array( $cur ) ) {
				return null;
			}
			$vals = array_map( static fn( array $row ): ?string => null === $row['meta_value'] ? null : (string) $row['meta_value'], $cur );
			if ( $vals !== array_values( $expect ) ) {
				$result = false;
				return false;
			}
			foreach ( $cur as $row ) {
				$n = null === $row['meta_value']
					? $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_id = %d AND post_id = %d AND meta_value IS NULL", (int) $row['meta_id'], $id ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					: $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_id = %d AND post_id = %d AND BINARY meta_value = BINARY %s", (int) $row['meta_id'], $id, (string) $row['meta_value'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( 1 !== (int) $n ) {
					$result = false === $n ? null : false;
					return $result;
				}
				$gone[] = $row['meta_value'];
			}
			foreach ( $rows as $value ) {
				// wpdb::insert 的 null 寫成 SQL NULL。
				if ( false === $wpdb->insert( $wpdb->postmeta, [ 'post_id' => $id, 'meta_key' => $key, 'meta_value' => $value ] ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_query_meta_key, WordPress.DB.SlowDBQuery.slow_query_meta_value
					return null;
				}
				++$put;
			}
			$ok = true;
			return true;
		} finally {
			if ( $tx ) {
				$wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} elseif ( ! $ok && [] !== $gone && 0 === $put ) {
				// 沒有交易：沒換成（被改過或出錯）時，已經刪的照原值寫回（meta_id 會變）。
				foreach ( $gone as $value ) {
					$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $id, 'meta_key' => $key, 'meta_value' => $value ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_query_meta_key, WordPress.DB.SlowDBQuery.slow_query_meta_value
				}
			}
		}
	}

	/**
	 * 1.4.0 複審 D2 L6：換回狀態、日期後重排排程發佈：先清掉這篇的 publish_future_post，還原後是排程（future）就照還原後的日期再排一次
	 * （同核心 _future_post_hook）。
	 *
	 * @param int $id 文章 ID。
	 */
	private static function reschedule( int $id ): void {
		wp_clear_scheduled_hook( 'publish_future_post', [ $id ] );
		$post = get_post( $id );
		if ( $post instanceof \WP_Post && 'future' === $post->post_status ) {
			wp_schedule_single_event( (int) strtotime( get_gmt_from_date( $post->post_date ) . ' GMT' ), 'publish_future_post', [ $id ] );
		}
	}

	/**
	 * 資料庫裡的標題、內容、摘要（不經快取）。
	 *
	 * @param int $id 文章 ID。
	 * @return array<string, string>|null
	 */
	private static function text_row( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT post_content, post_title, post_excerpt FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return is_array( $row ) ? array_map( 'strval', $row ) : null;
	}

	/**
	 * 新建的整篇刪掉；刪不掉就改成草稿並清空標題、內容、摘要。
	 *
	 * @param int $id 文章 ID。
	 */
	private static function remove_new( int $id ): string {
		global $wpdb;
		wp_clear_scheduled_hook( 'publish_future_post', [ $id ] ); // 1.4.0 複審 D2 L6：改成排程時排下的發佈。
		wp_delete_post( $id, true );
		clean_post_cache( $id );
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 0 === $left ) {
			return '剛建立的 #' . $id . ' 已刪除。';
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			[
				'post_status'  => 'draft',
				'post_content' => '',
				'post_title'   => '',
				'post_excerpt' => '',
			],
			[ 'ID' => $id ]
		);
		clean_post_cache( $id );
		$now   = self::text_row( $id );
		$draft = 'draft' === (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $now && $draft && '' === implode( '', $now )
			? '剛建立的 #' . $id . ' 刪不掉（可能被其他外掛擋下），已改成草稿並清空標題、內容、摘要，請到後台刪除。'
			: '剛建立的 #' . $id . ' 刪不掉，改成草稿並清空也沒有成功，請立刻到後台刪除這篇。';
	}

	/**
	 * 範本 meta 換回寫入前的值（原本沒有就刪掉）。
	 *
	 * @param int         $id       文章 ID。
	 * @param string|null $template 寫入前的範本。
	 */
	private static function restore_template( int $id, ?string $template ): void {
		$now = metadata_exists( 'post', $id, self::TEMPLATE ) ? (string) get_post_meta( $id, self::TEMPLATE, true ) : null;
		if ( $now === $template ) {
			return;
		}
		if ( null === $template ) {
			delete_post_meta( $id, self::TEMPLATE );
		} else {
			update_post_meta( $id, self::TEMPLATE, wp_slash( $template ) );
		}
	}

	/**
	 * 換回後跟快照對不上的欄位（中文名）。
	 *
	 * @param int                  $id   文章 ID。
	 * @param array<string, mixed> $snap 快照。
	 * @return string[]
	 */
	private static function mismatched( int $id, array $snap ): array {
		clean_post_cache( $id );
		$now = self::snapshot( $id );
		if ( null === $now ) {
			return [ '整篇讀不到' ];
		}
		$bad = [];
		foreach ( $snap['row'] as $col => $value ) {
			if ( (string) ( $now['row'][ $col ] ?? '' ) !== (string) $value ) {
				$bad[] = self::LABELS[ $col ] ?? $col;
			}
		}
		if ( $now['template'] !== $snap['template'] ) {
			$bad[] = self::LABELS['template'];
		}
		return $bad;
	}

	/**
	 * 刪掉這次存檔產生的修訂版本：比寫入前最新的新、作者是綁定帳號、不是自動儲存、內容是這次存的那份（另外的條件 $match）。
	 *
	 * @param int                   $id     文章 ID。
	 * @param array<string, mixed>  $snap   快照。
	 * @param array<string, string> $stored 這次存的標題、內容、摘要。
	 * @param callable|null         $match  另外的條件（收修訂版本的 \WP_Post）。
	 */
	private static function drop_revisions( int $id, array $snap, array $stored, ?callable $match ): string {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND ID > %d ORDER BY ID ASC", $id, (int) $snap['revision'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$done = 0;
		$fail = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$rev = get_post( (int) $row->ID );
			if ( ! $rev instanceof \WP_Post || (int) $rev->post_author !== (int) $snap['user'] || false !== strpos( (string) $rev->post_name, '-autosave-' ) ) {
				continue;
			}
			if ( (string) $rev->post_content !== $stored['post_content'] || ( null !== $match && ! $match( $rev ) ) ) {
				continue;
			}
			wp_delete_post_revision( $rev->ID );
			clean_post_cache( $rev->ID );
			if ( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID = %d", $rev->ID ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				++$done;
			} else {
				$fail[] = '#' . $rev->ID;
			}
		}
		if ( [] !== $fail ) {
			return '這次存檔產生的修訂版本 ' . implode( '、', $fail ) . ' 刪不掉（裡面是過濾後的內容，不要用它還原），請到後台刪除。';
		}
		return $done > 0 ? '這次存檔產生的修訂版本（' . $done . ' 份）已刪除。' : '';
	}

	/**
	 * 這篇公開時的網址與會列出它的頁面（還原或刪除前記下，清快取用）。
	 *
	 * @param int $id 文章 ID。
	 * @return string[]
	 */
	private static function urls( int $id ): array {
		if ( ! class_exists( YSCachePurger::class ) ) {
			return [];
		}
		clean_post_cache( $id );
		return array_values( array_unique( array_merge( YSCachePurger::post_urls( $id ), YSCachePurger::related_urls( $id ) ) ) );
	}

	/**
	 * 清這篇的頁面快取（寫入後那一刻公開的網址＋還原後的網址）。工具回錯誤時呼叫端不會清，這裡主動清。
	 *
	 * @param int      $id   文章 ID。
	 * @param string[] $urls 還原前記下的網址。
	 */
	private static function purge( int $id, array $urls ): void {
		$exists = get_post( $id ) instanceof \WP_Post;
		if ( ! class_exists( YSCachePurger::class ) || ( ! $exists && [] === $urls ) ) {
			return;
		}
		try {
			YSCachePurger::report( $exists ? [ $id ] : [], false, $urls );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
