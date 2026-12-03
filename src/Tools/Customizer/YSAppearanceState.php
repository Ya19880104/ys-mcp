<?php
/**
 * 主題設定與小工具的版本（revision）與寫前快照（1.1.0）
 *
 * revision：讀取工具回傳、草稿工具的 based_on_revision 要帶回來比對（先讀再改）。一律用資料庫裡存的原始字串算 sha256：
 * - 主題：theme_mods_<目前的主題>；
 * - 小工具：sidebars_widgets 加上所有 widget_* 選項。
 * 快照：發布、還原前把整份 theme_mods_<主題> 與受影響的 sidebars_widgets、widget_* 選項的原始字串存進寫前備份表
 * （YSContentBackups，post_id=0、model=appearance）。
 * 寫完之後（record_after）在同一份快照補記：每個選項每個最上層鍵在「寫完當下」的雜湊（after），以及這次改到的鍵（changed＝
 * 草稿的鍵加上寫前寫後實際不同的鍵）。不另開欄位，資料表不升級。
 * 還原：
 * - 預設只還原 changed 的鍵（write_back_keys）：其他鍵（例如發布之後別人改的）保留；現在跟 after 不同的鍵（drift）列給人看。
 * - full：整份照存的字串寫回（write_back；update_option，跟 get_option 一樣用 maybe_unserialize 解開；
 *   快照來自選項表本身，信任程度跟選項表一樣），原本沒有的選項刪掉。
 *
 * @package YangSheep\MCP\Tools\Customizer
 */

namespace YangSheep\MCP\Tools\Customizer;

use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Tools\Content\YSContentBackups;

defined( 'ABSPATH' ) || exit;

final class YSAppearanceState {

	/** 備份表的 model。 */
	public const MODEL = 'appearance';

	/** 快照格式版本。 */
	private const FORMAT = 1;

	/** 選項的值不是陣列時，逐鍵雜湊裡用這個鍵代表整個值。 */
	public const WHOLE = '@value';

	/** 目前主題的 theme_mods 選項名稱。 */
	public static function theme_option(): string {
		return 'theme_mods_' . get_stylesheet();
	}

	/**
	 * 選項在資料庫裡的原始字串（沒有這個選項回 null）。
	 *
	 * @param string $name 選項名稱。
	 */
	public static function raw( string $name ): ?string {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null === $raw ? null : (string) $raw;
	}

	/**
	 * 一組選項的 revision（名稱排序、原始字串）。
	 *
	 * @param string[] $names 選項名稱。
	 */
	public static function revision_of( array $names ): string {
		$names = array_values( array_unique( array_map( 'strval', $names ) ) );
		sort( $names, SORT_STRING );
		$parts = [];
		foreach ( $names as $name ) {
			$raw            = self::raw( $name );
			$parts[ $name ] = null === $raw ? null : hash( 'sha256', $raw );
		}
		return hash( 'sha256', (string) wp_json_encode( $parts ) );
	}

	/** 主題設定的 revision。 */
	public static function theme_revision(): string {
		return self::revision_of( [ self::theme_option() ] );
	}

	/**
	 * 小工具的選項名稱：sidebars_widgets、資料庫裡所有 widget_*、加上已註冊的小工具（還沒存過也算）。
	 *
	 * @return string[]
	 */
	public static function widget_options(): array {
		global $wpdb, $wp_widget_factory;
		$names = (array) $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'widget\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( isset( $wp_widget_factory->widgets ) && is_array( $wp_widget_factory->widgets ) ) {
			foreach ( $wp_widget_factory->widgets as $widget ) {
				if ( isset( $widget->option_name ) && is_string( $widget->option_name ) ) {
					$names[] = $widget->option_name;
				}
			}
		}
		$names[] = 'sidebars_widgets';
		$names   = array_values( array_unique( array_map( 'strval', $names ) ) );
		sort( $names, SORT_STRING );
		return $names;
	}

	/** 小工具的 revision。 */
	public static function widgets_revision(): string {
		return self::revision_of( self::widget_options() );
	}

	/**
	 * 一個值的雜湊（草稿記下的「建立時的舊值」，發布時比對有沒有被改過）。沒有值用固定字串。
	 *
	 * @param bool  $exists 有沒有這個值。
	 * @param mixed $value  值。
	 */
	public static function value_hash( bool $exists, $value ): string {
		return $exists ? YSCanonicalJson::hash( $value ) : 'missing';
	}

	/**
	 * 存快照。
	 *
	 * @param string[] $names   選項名稱。
	 * @param string   $ability 哪個工具。
	 * @param string   $label   說明（例：發布草稿 uuid）。
	 * @return int|\WP_Error 備份 ID。
	 */
	public static function snapshot( array $names, string $ability, string $label ) {
		$names = array_values( array_unique( array_map( 'strval', $names ) ) );
		sort( $names, SORT_STRING );
		$payload = [
			'format'     => self::FORMAT,
			'stylesheet' => get_stylesheet(),
			'label'      => mb_substr( $label, 0, 200 ),
			'options'    => [],
		];
		foreach ( $names as $name ) {
			$raw                          = self::raw( $name );
			$payload['options'][ $name ] = null === $raw ? [ 'exists' => false ] : [
				'exists' => true,
				'b64'    => base64_encode( $raw ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- 原始字串可能不是合法 UTF-8
			];
		}
		$json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			return new \WP_Error( 'ys_mcp_appearance_backup_failed', '寫前快照產生失敗，所以沒有寫入。' );
		}
		return YSContentBackups::create( 0, self::MODEL, mb_substr( implode( ',', $names ), 0, 191 ), true, $json, $ability );
	}

	/**
	 * 讀一份快照。
	 *
	 * @param int $id 備份 ID。
	 * @return array{row: array<string, mixed>, stylesheet: string, label: string, options: array<string, array{exists: bool, raw: ?string}>, after: ?array<string, ?array<string, string>>, changed: array<string, string[]>}|\WP_Error
	 */
	public static function load( int $id ) {
		$row = YSContentBackups::find( $id, 0, self::MODEL );
		if ( ! is_array( $row ) ) {
			return new \WP_Error( 'ys_mcp_appearance_backup_missing', '找不到快照 #' . $id . '（請用 blocksy-changeset-get 看可以還原的快照）。' );
		}
		$data = json_decode( (string) $row['raw_value'], true );
		if ( ! is_array( $data ) || self::FORMAT !== (int) ( $data['format'] ?? 0 ) || ! is_array( $data['options'] ?? null ) ) {
			return new \WP_Error( 'ys_mcp_appearance_backup_invalid', '快照 #' . $id . ' 的格式不對，不能還原。' );
		}
		$options = [];
		foreach ( $data['options'] as $name => $entry ) {
			$name = (string) $name;
			if ( ! self::restorable_name( $name ) || ! is_array( $entry ) ) {
				return new \WP_Error( 'ys_mcp_appearance_backup_invalid', '快照 #' . $id . ' 裡有不是主題設定或小工具的選項（' . $name . '），不能還原。' );
			}
			$raw = null;
			if ( ! empty( $entry['exists'] ) ) {
				$raw = base64_decode( (string) ( $entry['b64'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				if ( false === $raw ) {
					return new \WP_Error( 'ys_mcp_appearance_backup_invalid', '快照 #' . $id . ' 的 ' . $name . ' 解不開，不能還原。' );
				}
			}
			$options[ $name ] = [
				'exists' => ! empty( $entry['exists'] ),
				'raw'    => $raw,
			];
		}
		$after   = null;
		$changed = [];
		if ( is_array( $data['after'] ?? null ) && is_array( $data['changed'] ?? null ) ) {
			$after = [];
			foreach ( array_keys( $options ) as $name ) {
				$hashes         = $data['after'][ $name ] ?? null;
				$after[ $name ] = is_array( $hashes ) ? array_map( 'strval', $hashes ) : null;
				$changed[ $name ] = array_values( array_map( 'strval', (array) ( $data['changed'][ $name ] ?? [] ) ) );
			}
		}
		return [
			'row'        => $row,
			'stylesheet' => (string) ( $data['stylesheet'] ?? '' ),
			'label'      => (string) ( $data['label'] ?? '' ),
			'options'    => $options,
			'after'      => $after,
			'changed'    => $changed,
		];
	}

	/**
	 * 一個選項每個最上層鍵的雜湊（沒有這個選項回 null；值不是陣列時只有 WHOLE 一個鍵）。
	 *
	 * @param string|null $raw 原始字串。
	 * @return array<string, string>|null
	 */
	public static function key_hashes( ?string $raw ): ?array {
		if ( null === $raw ) {
			return null;
		}
		$value = maybe_unserialize( $raw );
		if ( ! is_array( $value ) ) {
			return [ self::WHOLE => self::hash_any( $value ) ];
		}
		$out = [];
		foreach ( $value as $key => $item ) {
			$out[ (string) $key ] = self::hash_any( $item );
		}
		return $out;
	}

	/**
	 * 任何值的雜湊（太深的結構改用 serialize）。
	 *
	 * @param mixed $value 值。
	 */
	private static function hash_any( $value ): string {
		try {
			return YSCanonicalJson::hash( $value );
		} catch ( \Throwable $e ) {
			return hash( 'sha256', serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 只用來算雜湊
		}
	}

	/**
	 * 兩組逐鍵雜湊不一樣的鍵（新增、刪除、改過）。
	 *
	 * @param array<string, string>|null $a 一組。
	 * @param array<string, string>|null $b 另一組。
	 * @return string[]
	 */
	private static function diff_keys( ?array $a, ?array $b ): array {
		$a    = $a ?? [];
		$b    = $b ?? [];
		$keys = [];
		foreach ( array_keys( $a + $b ) as $key ) {
			if ( ! isset( $a[ $key ], $b[ $key ] ) || $a[ $key ] !== $b[ $key ] ) {
				$keys[] = (string) $key;
			}
		}
		return $keys;
	}

	/**
	 * 寫完之後在快照補記 after（每個鍵寫完當下的雜湊）與 changed（這次改到的鍵）。
	 *
	 * @param int                     $id         備份 ID。
	 * @param array<string, string[]> $extra_keys 一定算「改到」的鍵（選項名稱 => 最上層鍵；例：草稿的鍵），沒有實際變動也算。
	 * @return bool 有記下。
	 */
	public static function record_after( int $id, array $extra_keys = [] ): bool {
		$row  = YSContentBackups::find( $id, 0, self::MODEL );
		$data = is_array( $row ) ? json_decode( (string) $row['raw_value'], true ) : null;
		if ( ! is_array( $data ) || ! is_array( $data['options'] ?? null ) ) {
			return false;
		}
		wp_cache_delete( 'alloptions', 'options' );
		$after   = [];
		$changed = [];
		foreach ( $data['options'] as $name => $entry ) {
			$name   = (string) $name;
			$before = is_array( $entry ) && ! empty( $entry['exists'] ) ? base64_decode( (string) ( $entry['b64'] ?? '' ), true ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			wp_cache_delete( $name, 'options' );
			$now              = self::key_hashes( self::raw( $name ) );
			$after[ $name ]   = $now;
			$keys             = self::diff_keys( false === $before ? null : self::key_hashes( $before ), $now );
			$changed[ $name ] = array_values( array_unique( array_merge( $keys, array_map( 'strval', (array) ( $extra_keys[ $name ] ?? [] ) ) ) ) );
		}
		$data['after']    = $after;
		$data['changed']  = $changed;
		$data['after_at'] = gmdate( 'Y-m-d H:i:s' );
		$json             = wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		return is_string( $json ) && YSContentBackups::replace_raw( $id, $json );
	}

	/**
	 * 現在的逐鍵雜湊。
	 *
	 * @param string[] $names 選項名稱。
	 * @return array<string, ?array<string, string>>
	 */
	public static function current_key_hashes( array $names ): array {
		wp_cache_delete( 'alloptions', 'options' );
		$out = [];
		foreach ( $names as $name ) {
			$out[ $name ] = self::key_hashes( self::raw( (string) $name ) );
		}
		return $out;
	}

	/**
	 * 快照寫完之後被改過的鍵（現在跟 after 不同）。沒有 after 回空陣列。
	 *
	 * @param array<string, mixed>                       $loaded  load() 的結果。
	 * @param array<string, ?array<string, string>>|null $current 現在的逐鍵雜湊（null＝現在讀）。
	 * @return array<string, string[]> 選項名稱 => 鍵。
	 */
	public static function drift( array $loaded, ?array $current = null ): array {
		if ( ! is_array( $loaded['after'] ?? null ) ) {
			return [];
		}
		$current = $current ?? self::current_key_hashes( array_keys( $loaded['options'] ) );
		$out     = [];
		foreach ( $loaded['after'] as $name => $hashes ) {
			$keys = self::diff_keys( $hashes, $current[ $name ] ?? null );
			if ( [] !== $keys ) {
				$out[ $name ] = $keys;
			}
		}
		return $out;
	}

	/**
	 * 鍵的顯示名稱：主題設定只寫設定 ID（例 colorPalette），其他寫「選項[鍵]」（例 widget_block[57]、sidebars_widgets[sidebar-1]）。
	 *
	 * @param string $name 選項名稱。
	 * @param string $key  最上層鍵。
	 */
	public static function key_label( string $name, string $key ): string {
		if ( self::WHOLE === $key ) {
			return $name;
		}
		return 0 === strpos( $name, 'theme_mods_' ) ? $key : $name . '[' . $key . ']';
	}

	/**
	 * 一組「選項 => 鍵」的顯示名稱。
	 *
	 * @param array<string, string[]> $keys 選項名稱 => 鍵。
	 * @return string[]
	 */
	public static function labels( array $keys ): array {
		$out = [];
		foreach ( $keys as $name => $list ) {
			foreach ( (array) $list as $key ) {
				$out[] = self::key_label( (string) $name, (string) $key );
			}
		}
		return $out;
	}

	/**
	 * 只把指定的鍵換回快照的值（快照沒有的鍵拿掉），其他鍵保留現在的值。
	 * 值不是陣列（或要換 WHOLE）時整個選項換回。結果的鍵順序照快照（快照沒有的鍵接在後面）。
	 *
	 * @param array<string, array{exists: bool, raw: ?string}> $options 快照的選項。
	 * @param array<string, string[]>                          $keys    選項名稱 => 要換回的鍵。
	 * @return string[] 換回之後跟快照對不上的鍵（顯示名稱）。
	 */
	public static function write_back_keys( array $options, array $keys ): array {
		foreach ( $options as $name => $entry ) {
			$list = array_values( array_map( 'strval', (array) ( $keys[ $name ] ?? [] ) ) );
			if ( [] === $list ) {
				continue;
			}
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( $name, 'options' );
			$snap    = $entry['exists'] ? maybe_unserialize( (string) $entry['raw'] ) : null;
			$now_raw = self::raw( $name );
			$now     = null === $now_raw ? null : maybe_unserialize( $now_raw );
			if ( in_array( self::WHOLE, $list, true ) || ( null !== $snap && ! is_array( $snap ) ) || ( null !== $now && ! is_array( $now ) ) ) {
				self::write_back( [ $name => $entry ] );
				continue;
			}
			$snap   = is_array( $snap ) ? $snap : [];
			$result = is_array( $now ) ? $now : [];
			foreach ( $list as $key ) {
				if ( array_key_exists( $key, $snap ) ) {
					$result[ $key ] = $snap[ $key ];
				} else {
					unset( $result[ $key ] );
				}
			}
			$ordered = [];
			foreach ( array_keys( $snap ) as $key ) {
				if ( array_key_exists( $key, $result ) ) {
					$ordered[ $key ] = $result[ $key ];
				}
			}
			foreach ( $result as $key => $value ) {
				if ( ! array_key_exists( $key, $ordered ) ) {
					$ordered[ $key ] = $value;
				}
			}
			if ( ! $entry['exists'] && [] === $ordered ) {
				if ( null !== $now_raw ) {
					delete_option( $name );
				}
			} elseif ( null === $now || serialize( $ordered ) !== serialize( $now ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 只用來比對
				update_option( $name, $ordered );
			}
		}
		return self::mismatched_keys( $options, $keys );
	}

	/**
	 * 指定的鍵現在跟快照不一樣的（顯示名稱）。
	 *
	 * @param array<string, array{exists: bool, raw: ?string}> $options 快照的選項。
	 * @param array<string, string[]>                          $keys    選項名稱 => 鍵。
	 * @return string[]
	 */
	public static function mismatched_keys( array $options, array $keys ): array {
		wp_cache_delete( 'alloptions', 'options' );
		$bad = [];
		foreach ( $options as $name => $entry ) {
			$list = array_values( array_map( 'strval', (array) ( $keys[ $name ] ?? [] ) ) );
			if ( [] === $list ) {
				continue;
			}
			wp_cache_delete( $name, 'options' );
			$snap    = $entry['exists'] ? maybe_unserialize( (string) $entry['raw'] ) : null;
			$now_raw = self::raw( $name );
			$now     = null === $now_raw ? null : maybe_unserialize( $now_raw );
			if ( in_array( self::WHOLE, $list, true ) || ( null !== $snap && ! is_array( $snap ) ) || ( null !== $now && ! is_array( $now ) ) ) {
				if ( [] !== self::mismatched( [ $name => $entry ] ) ) {
					$bad[] = $name;
				}
				continue;
			}
			foreach ( $list as $key ) {
				$in_snap = is_array( $snap ) && array_key_exists( $key, $snap );
				$in_now  = is_array( $now ) && array_key_exists( $key, $now );
				if ( $in_snap !== $in_now || ( $in_snap && self::hash_any( $snap[ $key ] ) !== self::hash_any( $now[ $key ] ) ) ) {
					$bad[] = self::key_label( $name, $key );
				}
			}
		}
		return $bad;
	}

	/**
	 * 快照只能還原這些選項：theme_mods_*、sidebars_widgets、widget_*。
	 *
	 * @param string $name 選項名稱。
	 */
	public static function restorable_name( string $name ): bool {
		return 'sidebars_widgets' === $name || 1 === preg_match( '/^(theme_mods_|widget_)[A-Za-z0-9_\-]{1,150}$/', $name );
	}

	/**
	 * 照快照寫回。
	 *
	 * @param array<string, array{exists: bool, raw: ?string}> $options 快照的選項。
	 * @return string[] 跟快照不一樣、寫回失敗的選項。
	 */
	public static function write_back( array $options ): array {
		foreach ( $options as $name => $entry ) {
			// 先清選項快取：update_option 拿快取的舊值比，快取跟資料庫不一樣時會以為沒變而不寫。
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( $name, 'options' );
			if ( $entry['exists'] ) {
				if ( self::raw( $name ) !== $entry['raw'] ) {
					update_option( $name, maybe_unserialize( (string) $entry['raw'] ) );
				}
			} elseif ( null !== self::raw( $name ) ) {
				delete_option( $name );
			}
		}
		return self::mismatched( $options );
	}

	/**
	 * 跟快照不一樣的選項（清掉選項快取後直接讀資料庫；原始字串一樣，或解開後的值一樣都算一樣）。
	 *
	 * @param array<string, array{exists: bool, raw: ?string}> $options 快照的選項。
	 * @return string[]
	 */
	public static function mismatched( array $options ): array {
		wp_cache_delete( 'alloptions', 'options' );
		$bad = [];
		foreach ( $options as $name => $entry ) {
			wp_cache_delete( $name, 'options' );
			$now = self::raw( $name );
			if ( ! $entry['exists'] ) {
				if ( null !== $now ) {
					$bad[] = $name;
				}
				continue;
			}
			if ( null === $now || ( $now !== $entry['raw'] && YSCanonicalJson::encode( maybe_unserialize( $now ) ) !== YSCanonicalJson::encode( maybe_unserialize( (string) $entry['raw'] ) ) ) ) {
				$bad[] = $name;
			}
		}
		return $bad;
	}

	/**
	 * 快照的備份清單（新到舊），附上現在的 restore_revision（還原要帶的 based_on_revision）、
	 * 這次改到的鍵（changed，預設還原只換回這些）與寫完之後被改過的鍵（changed_since）。
	 *
	 * @param int $limit 筆數。
	 * @return array<int, array<string, mixed>>
	 */
	public static function list_backups( int $limit = 10 ): array {
		$out     = [];
		$current = [];
		foreach ( YSContentBackups::list_for( 0, self::MODEL, $limit ) as $item ) {
			$loaded = self::load( (int) $item['backup_id'] );
			if ( is_wp_error( $loaded ) ) {
				continue;
			}
			$names = array_keys( $loaded['options'] );
			$missing = array_diff( $names, array_keys( $current ) );
			if ( [] !== $missing ) {
				$current += self::current_key_hashes( $missing );
			}
			$recorded = is_array( $loaded['after'] );
			$out[]    = [
				'backup_id'        => (int) $item['backup_id'],
				'created_at'       => $item['created_at'],
				'by'               => $item['by'],
				'tool'             => $item['tool'],
				'label'            => $loaded['label'],
				'stylesheet'       => $loaded['stylesheet'],
				'options'          => $names,
				'restored_at'      => $item['restored_at'],
				'restore_revision' => self::revision_of( $names ),
				'after_recorded'   => $recorded,
				'changed'          => $recorded ? self::labels( $loaded['changed'] ) : null,
				'changed_since'    => $recorded ? self::labels( self::drift( $loaded, array_intersect_key( $current, array_flip( $names ) ) ) ) : null,
			];
		}
		return $out;
	}
}
