<?php
/**
 * 欄位層：管理員開放給 AI 的自訂欄位清單（1.6.0）。
 *
 * 存在設定表的 open_fields（YSSettings），每筆：
 * object_type（post、term、user）、subtype（文章類型或分類法；user 是空字串）、key（meta 鍵）、label（給 AI 看的名稱）、
 * type（YSOpenFieldValue::TYPES，或 json＝資料結構）、format（是／否的存法、日期格式）、access（read＝只讀、write＝可讀可改）、options（單選的選項）。
 *
 * 讀清單時重新看鍵能不能開（YSOpenFieldRules::blocked()）：以後受保護的鍵變多，早先開放的也跟著失效。
 * 結果記到這個請求結束（一次讀寫會問很多遍）；設定存檔或清快取時 YSSettings 會叫 forget()。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

use YangSheep\MCP\Database\YSSettings;

defined( 'ABSPATH' ) || exit;

final class YSOpenFieldList {

	/** 設定鍵。 */
	public const SETTING = 'open_fields';

	/** 可以開放的物件種類。 */
	public const OBJECT_TYPES = [ 'post', 'term', 'user' ];

	/** 全站最多開放幾個。 */
	public const MAX = 1000;

	/** @var array<string, array<int|string, array<string, mixed>>>|null 開放中的欄位：「種類|子類型」=> [ meta 鍵 => 設定 ]。 */
	private static ?array $open = null;

	/**
	 * 清理清單（YSSettings::sanitize() 用；存之前、讀出來都跑）：不合格的列丟掉、同一個鍵只留第一筆。
	 *
	 * @param mixed $raw 原始值。
	 * @return array<int, array<string, mixed>>
	 */
	public static function normalize( $raw ): array {
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $row ) {
			if ( ! is_array( $row ) || ! in_array( $row['object_type'] ?? '', self::OBJECT_TYPES, true ) || ! is_string( $row['subtype'] ?? null ) || ! is_string( $row['key'] ?? null ) || '' === $row['key'] ) {
				continue;
			}
			$type    = (string) ( $row['type'] ?? '' );
			$format  = (string) ( $row['format'] ?? '' );
			$access  = (string) ( $row['access'] ?? '' );
			$options = 'select' === $type && is_array( $row['options'] ?? null ) ? YSOpenFieldRules::clean_options( $row['options'] ) : [];
			$json    = YSOpenFieldValue::STRUCTURE === $type;
			if ( ! ( $json || isset( YSOpenFieldValue::TYPES[ $type ] ) ) || ! YSOpenFieldValue::format_ok( $type, $format ) || ! isset( YSOpenFieldRules::ACCESS[ $access ] ) || ( 'select' === $type && [] === $options ) ) {
				continue;
			}
			$id = $row['object_type'] . '|' . $row['subtype'] . '|' . $row['key'];
			if ( isset( $out[ $id ] ) ) {
				continue;
			}
			$out[ $id ] = [
				'object_type' => $row['object_type'],
				'subtype'     => $row['subtype'],
				'key'         => $row['key'],
				'label'       => is_string( $row['label'] ?? null ) && '' !== $row['label'] ? $row['label'] : $row['key'],
				'type'        => $type,
				'format'      => in_array( $type, [ 'boolean', 'date' ], true ) ? $format : '',
				'access'      => $json || YSOpenFieldCode::is_name( $row['key'] ) ? 'read' : $access,
				'options'     => $options,
			];
		}
		return array_slice( array_values( $out ), 0, self::MAX );
	}

	/**
	 * 全部開放中的欄位。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		return array_merge( [], ...array_map( 'array_values', array_values( self::open() ) ) );
	}

	/**
	 * 一種內容開放中的欄位（meta 鍵 => 設定）。
	 *
	 * @return array<int|string, array<string, mixed>>
	 */
	public static function rows( string $object_type, string $subtype ): array {
		return self::open()[ $object_type . '|' . $subtype ] ?? [];
	}

	/**
	 * 忘掉這個請求記住的清單。
	 */
	public static function forget(): void {
		self::$open = null;
	}

	/**
	 * 開放中的欄位，照內容類型分好。
	 *
	 * @return array<string, array<int|string, array<string, mixed>>>
	 */
	private static function open(): array {
		if ( null === self::$open ) {
			$list = YSSettings::get( self::SETTING );
			$open = [];
			foreach ( is_array( $list ) ? $list : [] as $row ) {
				if ( '' === YSOpenFieldRules::blocked( $row['key'], $row['subtype'] ) ) {
					$open[ $row['object_type'] . '|' . $row['subtype'] ][ $row['key'] ] = $row;
				}
			}
			self::$open = $open;
		}
		return self::$open;
	}

	/**
	 * 改一種內容的幾個欄位，其他的照舊。
	 *
	 * @param array<int|string, array<string, mixed>|null> $changes meta 鍵 => 新的設定；null＝關掉。
	 * @return true|\WP_Error
	 */
	public static function save( string $object_type, string $subtype, array $changes ) {
		YSSettings::flush_cache(); // 拿最新的清單來合併，不用這個請求早先讀到的。
		$list = [];
		foreach ( self::all() as $row ) {
			$list[ $row['object_type'] . '|' . $row['subtype'] . '|' . $row['key'] ] = $row;
		}
		foreach ( $changes as $key => $row ) {
			$id = $object_type . '|' . $subtype . '|' . $key;
			if ( null === $row ) {
				unset( $list[ $id ] );
				continue;
			}
			$list[ $id ] = [
				'object_type' => $object_type,
				'subtype'     => $subtype,
			] + $row;
		}
		if ( count( $list ) > self::MAX ) {
			return new \WP_Error( 'ys_mcp_open_fields_full', sprintf( /* translators: %s: 上限 */ __( '全站最多開放 %s 個欄位，這次沒有存；請先關掉用不到的。', 'ys-mcp' ), self::MAX ) );
		}
		if ( ! YSSettings::set( self::SETTING, array_values( $list ) ) ) {
			return new \WP_Error( 'ys_mcp_open_fields_save', __( '寫不進設定表，這次沒有存；請再按一次儲存，還是不行就看資料庫的錯誤紀錄。', 'ys-mcp' ) );
		}
		return true;
	}
}
