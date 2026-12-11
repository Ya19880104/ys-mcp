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

	/** @var array<int, array{snap: ?array<string, mixed>, label: string, before_undo: ?callable}> 寫入後、檢查完之前的還原。 */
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
	 * 寫入後、檢查完之前：請求中途結束時 shutdown 照快照還原（新建的刪掉）。
	 *
	 * @param int                       $id          文章 ID。
	 * @param array<string, mixed>|null $snap        寫入前的快照（新建 null）。
	 * @param string                    $label       訊息裡的名稱。
	 * @param callable|null             $before_undo 還原文章前先做的（例：Elementor 換回元素資料）。
	 */
	public static function arm( int $id, ?array $snap, string $label, ?callable $before_undo = null ): void {
		self::$armed[ $id ] = [
			'snap'        => $snap,
			'label'       => $label,
			'before_undo' => $before_undo,
		];
		if ( ! self::$registered ) {
			self::$registered = true;
			register_shutdown_function( [ self::class, 'on_shutdown' ] );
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
				if ( is_callable( $entry['before_undo'] ) ) {
					( $entry['before_undo'] )();
				}
				$msg = self::undo( (int) $id, $entry['snap'], null );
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
		return new \WP_Error( $error->get_error_code(), $error->get_error_message() . $msg, $error->get_error_data() );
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
		return YSShortcodeGuard::recheck_stored( $stored, $before, null === $pool ? $want : [ $want, $pool ], $label );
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
			$set  = [];
			$args = [];
			foreach ( $snap['row'] as $col => $value ) {
				$set[]  = '`' . $col . '` = %s';
				$args[] = (string) $value;
			}
			$args = array_merge( $args, [ $id, $stored['post_content'], $stored['post_title'], $stored['post_excerpt'] ] );
			$sql  = "UPDATE {$wpdb->posts} SET " . implode( ', ', $set ) . ' WHERE ID = %d AND post_content = %s AND post_title = %s AND post_excerpt = %s';
			$done = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			clean_post_cache( $id );
			self::restore_template( $id, $snap['template'] );
			$bad = self::mismatched( $id, $snap );
			if ( [] === $bad ) {
				$msg[] = '已換回寫入前的整篇（標題、內容、摘要、狀態、網址代稱、日期、上層、排序、密碼、範本）。';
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

	/* ───────────── 內部 ───────────── */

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
