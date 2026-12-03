<?php
/**
 * 主題設定與小工具的版本（revision）與寫前快照（1.1.0）
 *
 * revision：讀取工具回傳、草稿工具的 based_on_revision 要帶回來比對（先讀再改）。一律用資料庫裡存的原始字串算 sha256：
 * - 主題：theme_mods_<目前的主題>；
 * - 小工具：sidebars_widgets 加上所有 widget_* 選項。
 * 快照：發布、還原前把整份 theme_mods_<主題> 與受影響的 sidebars_widgets、widget_* 選項的原始字串存進寫前備份表
 * （YSContentBackups，post_id=0、model=appearance）。還原時照存的字串寫回（update_option，跟 get_option 一樣用 maybe_unserialize 解開；
 * 快照來自選項表本身，信任程度跟選項表一樣），原本沒有的選項刪掉。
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
	 * @return array{row: array<string, mixed>, stylesheet: string, label: string, options: array<string, array{exists: bool, raw: ?string}>}|\WP_Error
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
		return [
			'row'        => $row,
			'stylesheet' => (string) ( $data['stylesheet'] ?? '' ),
			'label'      => (string) ( $data['label'] ?? '' ),
			'options'    => $options,
		];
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
	 * 快照的備份清單（新到舊），附上現在的 restore_revision（還原要帶的 based_on_revision）。
	 *
	 * @param int $limit 筆數。
	 * @return array<int, array<string, mixed>>
	 */
	public static function list_backups( int $limit = 10 ): array {
		$out = [];
		foreach ( YSContentBackups::list_for( 0, self::MODEL, $limit ) as $item ) {
			$loaded = self::load( (int) $item['backup_id'] );
			if ( is_wp_error( $loaded ) ) {
				continue;
			}
			$names = array_keys( $loaded['options'] );
			$out[] = [
				'backup_id'        => (int) $item['backup_id'],
				'created_at'       => $item['created_at'],
				'by'               => $item['by'],
				'tool'             => $item['tool'],
				'label'            => $loaded['label'],
				'stylesheet'       => $loaded['stylesheet'],
				'options'          => $names,
				'restored_at'      => $item['restored_at'],
				'restore_revision' => self::revision_of( $names ),
			];
		}
		return $out;
	}
}
