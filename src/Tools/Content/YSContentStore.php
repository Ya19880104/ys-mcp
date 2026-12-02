<?php
/**
 * 結構化內容的儲存層：讀原始 meta、依格式解碼與編碼、雜湊、寫入、讀回（0.3.0-beta.1）
 *
 * - content_hash＝md5(資料庫裡 meta_value 的原始字串)；沒有這個 meta 時是 md5('')。
 *   讀原始值一律直接查 postmeta（不經物件快取），同一篇同一個 meta 有多列時拒絕（分不出哪一列才是內容）。
 * - php-serialized：meta_value 是 PHP 序列化的陣列（WordPress update_post_meta 存陣列的樣子）。
 *   解碼不允許物件（allowed_classes=false），解出物件一律拒絕；寫入時交給 update_post_meta 序列化，格式照舊、不會變成 JSON。
 * - json：meta_value 是 JSON 字串。解碼時空物件 {} 保留成 stdClass（重新編碼還是 {}，不會變成 []）；
 *   編碼旗標沿用原值的寫法（有沒有跳脫中文與斜線、有沒有縮排），模型可用 json_flags 固定。
 * - 寫入：模型有 save 就交給它（走外掛自己的存檔路徑），沒有就 update_post_meta（值先 wp_slash，反斜線不會被吃掉）。
 * - 還原：寫回備份的原始字串；php-serialized 經 update_post_meta（重新序列化後跟原字串相同），不同時直接寫回原字串。
 *
 * @package YangSheep\MCP\Tools\Content
 */

namespace YangSheep\MCP\Tools\Content;

defined( 'ABSPATH' ) || exit;

final class YSContentStore {

	/** 預設的 JSON 編碼旗標（原值看不出來時）。 */
	public const DEFAULT_JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

	/**
	 * 讀原始 meta（不經快取）。
	 *
	 * @param int    $post_id  文章 ID。
	 * @param string $meta_key meta 名稱。
	 * @return array{exists: bool, raw: string, meta_id: int, rows: int}
	 */
	public static function read_raw( int $post_id, string $meta_key ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 2", $post_id, $meta_key ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = is_array( $rows ) ? $rows : [];
		if ( [] === $rows ) {
			return [ 'exists' => false, 'raw' => '', 'meta_id' => 0, 'rows' => 0 ];
		}
		return [
			'exists'  => true,
			'raw'     => (string) $rows[0]['meta_value'],
			'meta_id' => (int) $rows[0]['meta_id'],
			'rows'    => count( $rows ),
		];
	}

	/**
	 * 原始字串的雜湊。
	 *
	 * @param string $raw 原始字串。
	 */
	public static function hash( string $raw ): string {
		return md5( $raw );
	}

	/**
	 * 讀一篇的區塊（含原始字串與雜湊）。
	 *
	 * @param array<string, mixed> $model   模型。
	 * @param int                  $post_id 文章 ID。
	 * @return array{items: array<int, mixed>, raw: string, exists: bool, hash: string, meta_id: int}|\WP_Error
	 */
	public static function load( array $model, int $post_id ) {
		$row = self::read_raw( $post_id, (string) $model['meta_key'] );
		if ( $row['rows'] > 1 ) {
			return new \WP_Error( 'ys_mcp_content_multiple_rows', '這篇的 ' . $model['meta_key'] . ' 有不只一列（不是單一值），分不出哪一列才是內容，不處理。請到後台檢查。' );
		}
		$items = $row['exists'] ? self::decode( (string) $model['format'], $row['raw'] ) : [];
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		return [
			'items'   => $items,
			'raw'     => $row['raw'],
			'exists'  => $row['exists'],
			'hash'    => self::hash( $row['raw'] ),
			'meta_id' => $row['meta_id'],
		];
	}

	/**
	 * 解碼。
	 *
	 * @param string $format 格式。
	 * @param string $raw    原始字串。
	 * @return array<int, mixed>|\WP_Error
	 */
	public static function decode( string $format, string $raw ) {
		if ( '' === $raw ) {
			return [];
		}
		if ( 'php-serialized' === $format ) {
			if ( ! is_serialized( $raw ) ) {
				return new \WP_Error( 'ys_mcp_content_format_mismatch', '格式不符：模型宣告 php-serialized，但存的不是 PHP 序列化資料（可能是 JSON 或純文字）。沒有處理。' );
			}
			$value = @unserialize( trim( $raw ), [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- 不允許物件；解不開時下面回錯
			if ( false === $value && 'b:0;' !== trim( $raw ) ) {
				return new \WP_Error( 'ys_mcp_content_format_mismatch', '存的 PHP 序列化資料解不開（可能已經損壞），沒有處理。' );
			}
			if ( self::has_object( $value ) ) {
				return new \WP_Error( 'ys_mcp_content_format_mismatch', '存的資料裡有 PHP 物件，YS MCP 不處理（只支援陣列與純量）。' );
			}
		} else {
			if ( is_serialized( $raw ) ) {
				return new \WP_Error( 'ys_mcp_content_format_mismatch', '格式不符：模型宣告 json，但存的是 PHP 序列化資料。沒有處理。' );
			}
			$decoded = json_decode( $raw, false, 512, JSON_BIGINT_AS_STRING );
			if ( JSON_ERROR_NONE !== json_last_error() ) {
				return new \WP_Error( 'ys_mcp_content_format_mismatch', '存的 JSON 解不開（' . json_last_error_msg() . '），沒有處理。' );
			}
			$value = self::from_json( $decoded );
		}
		if ( ! is_array( $value ) || ( [] !== $value && ! array_is_list( $value ) ) ) {
			return new \WP_Error( 'ys_mcp_content_format_mismatch', '存的內容不是區塊清單（最外層要是陣列），沒有處理。' );
		}
		foreach ( $value as $i => $item ) {
			if ( ! is_array( $item ) ) {
				return new \WP_Error( 'ys_mcp_content_format_mismatch', '第 ' . ( $i + 1 ) . ' 個區塊不是物件，沒有處理。' );
			}
		}
		return $value;
	}

	/**
	 * 編碼（寫入前、比對用）。php-serialized 回 PHP 值本身（交給 update_post_meta 序列化）。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param array<int, mixed>    $items 區塊。
	 * @param string               $raw   目前的原始字串（判斷 JSON 寫法）。
	 * @return string
	 */
	public static function encode_json( array $model, array $items, string $raw ): string {
		$flags = is_int( $model['json_flags'] ?? null ) ? (int) $model['json_flags'] : self::json_flags_like( $raw );
		$json  = wp_json_encode( $items, $flags );
		return is_string( $json ) ? $json : '';
	}

	/**
	 * 照原值的寫法推 JSON 旗標：中文有沒有被跳脫成 \uXXXX、斜線有沒有 \/、有沒有縮排。看不出來用預設（不跳脫）。
	 *
	 * @param string $raw 原始 JSON。
	 */
	public static function json_flags_like( string $raw ): int {
		$flags = self::DEFAULT_JSON_FLAGS;
		if ( '' === $raw ) {
			return $flags;
		}
		$escaped_unicode = 1 === preg_match( '/\\\\u(?:00[89a-f][0-9a-f]|0[1-9a-f][0-9a-f]{2}|[1-9a-f][0-9a-f]{3})/i', $raw );
		$raw_unicode     = 1 === preg_match( '/[\x80-\xff]/', $raw );
		if ( $escaped_unicode && ! $raw_unicode ) {
			$flags &= ~JSON_UNESCAPED_UNICODE;
		}
		if ( false !== strpos( $raw, '\\/' ) ) {
			$flags &= ~JSON_UNESCAPED_SLASHES;
		}
		if ( 1 === preg_match( '/^[\[{]\r?\n\s+/', ltrim( $raw ) ) ) {
			$flags |= JSON_PRETTY_PRINT;
		}
		return $flags;
	}

	/**
	 * 兩份區塊在這個格式下是不是同一份內容（php-serialized 比序列化字串、json 比編碼字串）。
	 *
	 * @param string            $format 格式。
	 * @param array<int, mixed> $a      區塊。
	 * @param array<int, mixed> $b      區塊。
	 */
	public static function same( string $format, array $a, array $b ): bool {
		return self::fingerprint( $format, $a ) === self::fingerprint( $format, $b );
	}

	/**
	 * 內容指紋（比對用）。
	 *
	 * @param string $format 格式。
	 * @param mixed  $value  值。
	 */
	public static function fingerprint( string $format, $value ): string {
		if ( 'php-serialized' === $format ) {
			return md5( serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 只用來比對
		}
		return md5( (string) wp_json_encode( $value, self::DEFAULT_JSON_FLAGS ) );
	}

	/**
	 * 寫入新的區塊（模型有 save 就交給它）。
	 *
	 * @param array<string, mixed> $model   模型。
	 * @param int                  $post_id 文章 ID。
	 * @param array<int, mixed>    $items   清理過的區塊。
	 * @param string               $raw     寫入前的原始字串（JSON 寫法）。
	 * @return true|\WP_Error
	 */
	public static function write( array $model, int $post_id, array $items, string $raw ) {
		if ( is_callable( $model['save'] ?? null ) ) {
			try {
				$result = call_user_func( $model['save'], $post_id, $items );
			} catch ( \Throwable $e ) {
				// 例外原文只寫 error_log，回給 AI 的是固定文字。
				return \YangSheep\MCP\Security\YSErrorSanitizer::from_exception( 'ys_mcp_content_save_failed', '模型的存檔回呼出錯，詳細內容只記在伺服器的錯誤紀錄（error_log），不回給 AI。', '內容模型 ' . (string) ( $model['slug'] ?? '' ) . ' 的存檔回呼', $e );
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( false === $result ) {
				return new \WP_Error( 'ys_mcp_content_save_failed', '模型的存檔回呼回報失敗。' );
			}
			self::forget_cache( $post_id );
			return true;
		}
		$value = 'json' === $model['format'] ? self::encode_json( $model, $items, $raw ) : $items;
		if ( 'json' === $model['format'] && '' === $value ) {
			return new \WP_Error( 'ys_mcp_content_save_failed', '區塊無法編碼成 JSON，沒有寫入。' );
		}
		update_post_meta( $post_id, (string) $model['meta_key'], wp_slash( $value ) );
		self::forget_cache( $post_id );
		return true;
	}

	/**
	 * 把原始字串寫回去（失敗還原、content-restore 用）。先經 WordPress 的 meta API，讀回不是同一個字串時直接寫回原字串。
	 *
	 * @param array<string, mixed> $model   模型。
	 * @param int                  $post_id 文章 ID。
	 * @param bool                 $exists  原本有沒有這個 meta。
	 * @param string               $raw     原始字串。
	 * @return bool 讀回跟原字串相同。
	 */
	public static function put_raw( array $model, int $post_id, bool $exists, string $raw ): bool {
		global $wpdb;
		$key = (string) $model['meta_key'];
		if ( ! $exists ) {
			delete_post_meta( $post_id, $key );
			self::forget_cache( $post_id );
			return ! self::read_raw( $post_id, $key )['exists'];
		}
		if ( 'php-serialized' === $model['format'] && is_serialized( $raw ) ) {
			$value = @unserialize( trim( $raw ), [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			update_post_meta( $post_id, $key, wp_slash( $value ) );
		} else {
			update_post_meta( $post_id, $key, wp_slash( $raw ) );
		}
		self::forget_cache( $post_id );
		$row = self::read_raw( $post_id, $key );
		if ( $row['exists'] && $row['raw'] === $raw ) {
			return true;
		}
		// 重新序列化跟原字串不同（例如舊版 PHP 寫的浮點數）：直接寫回原字串。
		if ( $row['exists'] ) {
			$wpdb->update( $wpdb->postmeta, [ 'meta_value' => $raw ], [ 'meta_id' => $row['meta_id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		} else {
			$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $post_id, 'meta_key' => $key, 'meta_value' => $raw ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		}
		self::forget_cache( $post_id );
		$row = self::read_raw( $post_id, $key );
		return $row['exists'] && $row['raw'] === $raw;
	}

	/**
	 * 清這篇的 meta 快取。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function forget_cache( int $post_id ): void {
		wp_cache_delete( $post_id, 'post_meta' );
	}

	/**
	 * JSON 解出來的值 → PHP 陣列；空物件保留成 stdClass（重新編碼還是 {}）。
	 *
	 * @param mixed $value 值。
	 * @return mixed
	 */
	public static function from_json( $value ) {
		if ( $value instanceof \stdClass ) {
			$props = get_object_vars( $value );
			if ( [] === $props ) {
				return new \stdClass();
			}
			$out = [];
			foreach ( $props as $key => $sub ) {
				$out[ $key ] = self::from_json( $sub );
			}
			return $out;
		}
		if ( is_array( $value ) ) {
			return array_map( [ self::class, 'from_json' ], $value );
		}
		return $value;
	}

	/**
	 * 有沒有物件（stdClass 以外的；序列化資料不准帶物件）。
	 *
	 * @param mixed $value 值。
	 * @param int   $depth 深度。
	 */
	private static function has_object( $value, int $depth = 0 ): bool {
		if ( is_object( $value ) ) {
			return true;
		}
		if ( ! is_array( $value ) || $depth > 64 ) {
			return false;
		}
		foreach ( $value as $sub ) {
			if ( self::has_object( $sub, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}
}
