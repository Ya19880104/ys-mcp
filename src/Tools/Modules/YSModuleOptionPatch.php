<?php
/**
 * module-option-patch 的計算引擎（純函式，方便測試）
 *
 * 規則（設計稿 §4）：
 * - path 是陣列（字串鍵或整數索引），不能空、最多 12 段；每段都要存在，最後指到葉節點（字串、整數、浮點數、布林）。
 * - 型別不准變：字串→字串、整數→整數、浮點數→數字（整數也可以）、布林→布林。原值是 null 時，要 schema 給型別才能寫。
 * - 新增鍵：只有 register_setting 的 schema 允許（該層 properties 有這個鍵、或 additionalProperties 不是 false）；
 *   刪除鍵（delete=true）：schema 允許而且鍵不在 required。沒有 schema 一律不准。
 * - 路徑任何一段是秘密名稱（YSSecretMasker::is_secret_name）就拒絕；新值裡有遮蔽字串就拒絕。
 * - 同一個路徑（或一條是另一條的上層）只能出現一次。
 * 回傳新值與逐列的前後值；寫入、封鎖清單、kses、大小檢查在 YSModuleOptionTools（走 YSOptionTools::can_update）。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSModuleOptionPatch {

	/** 一次最多幾筆修改。 */
	public const MAX_CHANGES = 20;

	/** 路徑最多幾段。 */
	public const MAX_DEPTH = 12;

	/**
	 * 套用修改。
	 *
	 * @param mixed                     $value   目前的值。
	 * @param array<int, mixed>         $changes 修改：[{path: [...], value: …} 或 {path: [...], delete: true}]。
	 * @param array<string, mixed>|null $schema  register_setting 的 schema（沒有＝null）。
	 * @return array{value: mixed, rows: array<int, array<string, mixed>>}|\WP_Error
	 */
	public static function apply( $value, array $changes, ?array $schema ) {
		if ( [] === $changes ) {
			return new \WP_Error( 'ys_mcp_patch_empty', 'changes 不能是空的。' );
		}
		if ( count( $changes ) > self::MAX_CHANGES ) {
			return new \WP_Error( 'ys_mcp_patch_too_many', '一次最多改 ' . self::MAX_CHANGES . ' 個值。' );
		}
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'ys_mcp_patch_scalar_option', '這個設定整個是單一值（不是陣列或物件），沒有可以逐項修改的葉節點；整份換掉請到後台改。' );
		}
		$rows  = [];
		$seen  = [];
		$index = 0;
		foreach ( $changes as $change ) {
			++$index;
			if ( ! is_array( $change ) || ! isset( $change['path'] ) || ! is_array( $change['path'] ) ) {
				return new \WP_Error( 'ys_mcp_patch_bad_change', '第 ' . $index . ' 筆修改的格式不對（要有 path 陣列）。' );
			}
			$path = array_values( $change['path'] );
			$bad  = self::check_path( $path );
			if ( null !== $bad ) {
				return new \WP_Error( 'ys_mcp_patch_bad_path', '第 ' . $index . ' 筆：' . $bad );
			}
			$label = self::label( $path );
			$flat  = implode( "\x1f", array_map( 'strval', $path ) ) . "\x1f";
			foreach ( $seen as $other => $other_label ) {
				if ( 0 === strpos( $flat, (string) $other ) || 0 === strpos( (string) $other, $flat ) ) {
					return new \WP_Error( 'ys_mcp_patch_overlap', '路徑 ' . $label . ' 和 ' . $other_label . ' 重疊，同一個值一次只能改一筆。' );
				}
			}
			$seen[ $flat ] = $label;
			$delete = ! empty( $change['delete'] );
			if ( ! $delete && ! array_key_exists( 'value', $change ) ) {
				return new \WP_Error( 'ys_mcp_patch_bad_change', '第 ' . $index . ' 筆缺少 value（要刪除鍵請給 delete: true）。' );
			}
			$new = $delete ? null : $change['value'];
			if ( ! $delete && YSSecretMasker::holds_mask( $new ) ) {
				return new \WP_Error( 'ys_mcp_patch_masked', '路徑 ' . $label . ' 的新值裡有遮蔽字串（[ys-mcp-masked…]），遮蔽值不能寫回。' );
			}
			$result = self::apply_one( $value, $path, $new, $delete, $schema, $label );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$was = $result['row']['before'];
			if ( is_string( $was ) && ( YSSecretMasker::is_secret_value( $was, self::in_licence( $path ) ) || YSSecretMasker::is_stored_key( end( $path ), $was ) ) ) {
				return new \WP_Error( 'ys_mcp_patch_bad_path', '第 ' . $index . ' 筆：' . $label . ' 現在的值是金鑰或授權碼，不能用 MCP 修改，請到後台處理。' );
			}
			$value  = $result['value'];
			$rows[] = $result['row'];
		}
		return [
			'value' => $value,
			'rows'  => $rows,
		];
	}

	/**
	 * 值的雜湊（樂觀鎖）：序列化後以站台鹽做 HMAC（值裡可能有遮蔽的秘密，純 md5 可以離線猜短值）。
	 *
	 * @param mixed $value 值。
	 */
	public static function value_hash( $value ): string {
		return substr( hash_hmac( 'sha256', (string) maybe_serialize( $value ), wp_salt( 'auth' ) . '|ys-mcp-module-option' ), 0, 40 );
	}

	/**
	 * 路徑的顯示文字（a › b › 0）。
	 *
	 * @param array<int, mixed> $path 路徑。
	 */
	public static function label( array $path ): string {
		return implode( ' › ', array_map( 'strval', $path ) );
	}

	/**
	 * 這個路徑是不是在授權資料裡（授權碼要遮，也不能改）。
	 *
	 * @param array<int, mixed> $path 路徑。
	 */
	public static function in_licence( array $path ): bool {
		return [] !== array_filter( $path, static fn( $one ): bool => is_string( $one ) && YSSecretMasker::is_licence_name( $one ) );
	}

	/**
	 * 型別名稱（給訊息與比對用）。
	 *
	 * @param mixed $value 值。
	 */
	public static function type_of( $value ): string {
		if ( is_bool( $value ) ) {
			return 'boolean';
		}
		if ( is_int( $value ) ) {
			return 'integer';
		}
		if ( is_float( $value ) ) {
			return 'number';
		}
		if ( is_string( $value ) ) {
			return 'string';
		}
		if ( null === $value ) {
			return 'null';
		}
		return is_array( $value ) ? 'array' : 'object';
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 路徑格式：非空、段數上限、每段是非空字串或非負整數、不是秘密名稱。
	 *
	 * @param array<int, mixed> $path 路徑。
	 */
	private static function check_path( array $path ): ?string {
		if ( [] === $path ) {
			return 'path 不能是空的（要指到某個葉節點，例 ["retention_days"]）。';
		}
		if ( count( $path ) > self::MAX_DEPTH ) {
			return 'path 最多 ' . self::MAX_DEPTH . ' 段。';
		}
		foreach ( $path as $segment ) {
			if ( is_int( $segment ) ) {
				if ( $segment < 0 ) {
					return '索引不能是負數。';
				}
				continue;
			}
			if ( ! is_string( $segment ) || '' === $segment || strlen( $segment ) > 191 ) {
				return 'path 的每一段要是鍵名（字串）或清單索引（整數）。';
			}
			if ( YSSecretMasker::is_secret_name( $segment ) ) {
				return '「' . $segment . '」看起來是密碼、金鑰或 token 類的欄位，不能用 MCP 修改，請到後台處理。';
			}
		}
		return null;
	}

	/**
	 * 套用一筆。
	 *
	 * @param array<mixed>              $value  目前的值（頂層陣列）。
	 * @param array<int, mixed>         $path   路徑。
	 * @param mixed                     $new    新值。
	 * @param bool                      $delete 是否刪除鍵。
	 * @param array<string, mixed>|null $schema 頂層 schema。
	 * @param string                    $label  路徑文字。
	 * @return array{value: array<mixed>, row: array<string, mixed>}|\WP_Error
	 */
	private static function apply_one( array $value, array $path, $new, bool $delete, ?array $schema, string $label ) {
		$full   = $path;
		$last   = array_pop( $path );
		$parent = &$value;
		$sub    = $schema;
		foreach ( $path as $segment ) {
			$key = self::existing_key( $parent, $segment );
			if ( null === $key ) {
				return new \WP_Error( 'ys_mcp_patch_missing', '路徑 ' . $label . ' 不存在（' . $segment . ' 這一層找不到）。不能新增中間層。' );
			}
			if ( ! is_array( $parent[ $key ] ) ) {
				return new \WP_Error( 'ys_mcp_patch_missing', '路徑 ' . $label . ' 不存在（' . $segment . ' 是單一值，底下沒有東西）。' );
			}
			$sub    = self::child_schema( $sub, $key );
			$parent = &$parent[ $key ];
		}
		$key    = self::existing_key( $parent, $last );
		$exists = null !== $key;
		$leaf   = self::child_schema( $sub, $exists ? $key : $last );

		if ( $delete ) {
			if ( ! $exists ) {
				return new \WP_Error( 'ys_mcp_patch_missing', '路徑 ' . $label . ' 不存在，沒有東西可以刪。' );
			}
			if ( ! self::schema_allows_delete( $sub, (string) $key ) ) {
				return new \WP_Error( 'ys_mcp_patch_no_delete', '不能刪除 ' . $label . '：只能改既有鍵的值；刪除鍵要這個設定的 register_setting schema 允許（鍵不是必填）。' );
			}
			$before = $parent[ $key ];
			if ( is_array( $before ) ) {
				return new \WP_Error( 'ys_mcp_patch_not_leaf', '不能刪除 ' . $label . '：它底下還有其他值（只能刪葉節點）。' );
			}
			unset( $parent[ $key ] );
			return [
				'value' => $value,
				'row'   => [
					'path'   => $full,
					'label'  => $label,
					'action' => 'delete',
					'before' => $before,
					'after'  => null,
				],
			];
		}

		if ( ! $exists ) {
			if ( ! self::schema_allows_add( $sub, $last ) ) {
				return new \WP_Error( 'ys_mcp_patch_no_add', '不能新增 ' . $label . '：只能改既有鍵的值；新增鍵要這個設定的 register_setting schema 允許。' );
			}
			if ( is_array( $new ) || is_object( $new ) ) {
				return new \WP_Error( 'ys_mcp_patch_not_leaf', '新增的 ' . $label . ' 只能是單一值（字串、數字、布林）。' );
			}
			if ( null !== $leaf && ! self::schema_type_ok( $leaf, $new ) ) {
				return new \WP_Error( 'ys_mcp_patch_type', '新增的 ' . $label . ' 型別不符合 schema（給的是 ' . self::type_of( $new ) . '）。' );
			}
			$parent[ $last ] = $new;
			return [
				'value' => $value,
				'row'   => [
					'path'   => $full,
					'label'  => $label,
					'action' => 'add',
					'before' => null,
					'after'  => $new,
				],
			];
		}

		$before = $parent[ $key ];
		if ( is_array( $before ) || is_object( $before ) ) {
			return new \WP_Error( 'ys_mcp_patch_not_leaf', $label . ' 底下還有其他值，不是葉節點；請把路徑寫到要改的那一個值。' );
		}
		if ( is_array( $new ) || is_object( $new ) ) {
			return new \WP_Error( 'ys_mcp_patch_type', $label . ' 原本是 ' . self::type_of( $before ) . '，只能換成同型別的單一值。' );
		}
		$type_error = self::type_error( $before, $new, $leaf );
		if ( null !== $type_error ) {
			return new \WP_Error( 'ys_mcp_patch_type', $label . '：' . $type_error );
		}
		if ( is_float( $before ) && is_int( $new ) ) {
			$new = (float) $new;
		}
		$parent[ $key ] = $new;
		return [
			'value' => $value,
			'row'   => [
				'path'   => $full,
				'label'  => $label,
				'action' => 'set',
				'before' => $before,
				'after'  => $new,
			],
		];
	}

	/**
	 * 型別比對：不准變型別；原值 null 時看 schema。
	 *
	 * @param mixed                     $before 原值。
	 * @param mixed                     $new    新值。
	 * @param array<string, mixed>|null $leaf   這個鍵的 schema。
	 */
	private static function type_error( $before, $new, ?array $leaf ): ?string {
		if ( null === $before ) {
			if ( null === $leaf || ! isset( $leaf['type'] ) ) {
				return '原值是 null，看不出該是什麼型別；這種值只有 register_setting 的 schema 有寫型別時才能改。';
			}
			return self::schema_type_ok( $leaf, $new ) ? null : '型別不符合 schema（給的是 ' . self::type_of( $new ) . '）。';
		}
		if ( null === $new ) {
			return null !== $leaf && self::schema_type_ok( $leaf, null ) ? null : '不能改成 null（型別不准變）。';
		}
		$old = self::type_of( $before );
		$got = self::type_of( $new );
		if ( 'number' === $old && in_array( $got, [ 'number', 'integer' ], true ) ) {
			return null;
		}
		if ( $old !== $got ) {
			return '型別不准變：原本是 ' . $old . '，給的是 ' . $got . '（字串改字串、數字改數字、布林改布林）。';
		}
		if ( null !== $leaf && ! self::schema_type_ok( $leaf, $new ) ) {
			return '值不符合 register_setting 的 schema。';
		}
		return null;
	}

	/**
	 * 值符不符合 schema 的 type／enum（只看這兩項；完整驗證在寫入前用 rest_validate_value_from_schema 對整份）。
	 *
	 * @param array<string, mixed> $leaf  schema。
	 * @param mixed                $value 值。
	 */
	private static function schema_type_ok( array $leaf, $value ): bool {
		if ( isset( $leaf['enum'] ) && is_array( $leaf['enum'] ) && ! in_array( $value, $leaf['enum'], true ) ) {
			return false;
		}
		if ( ! isset( $leaf['type'] ) ) {
			return true;
		}
		$got = self::type_of( $value );
		foreach ( (array) $leaf['type'] as $type ) {
			$type = (string) $type;
			if ( $type === $got || ( 'number' === $type && 'integer' === $got ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 鍵存在時回實際的鍵（整數索引也接受字串數字），不存在回 null。
	 *
	 * @param array<mixed> $parent  上層。
	 * @param mixed        $segment 路徑段。
	 * @return int|string|null
	 */
	private static function existing_key( array $parent, $segment ) {
		if ( array_key_exists( $segment, $parent ) ) {
			return $segment;
		}
		if ( is_string( $segment ) && ctype_digit( $segment ) && array_key_exists( (int) $segment, $parent ) ) {
			return (int) $segment;
		}
		return null;
	}

	/**
	 * 下一層的 schema。
	 *
	 * @param array<string, mixed>|null $schema 這層。
	 * @param mixed                     $key    鍵。
	 * @return array<string, mixed>|null
	 */
	private static function child_schema( ?array $schema, $key ): ?array {
		if ( null === $schema ) {
			return null;
		}
		if ( is_int( $key ) && isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			return $schema['items'];
		}
		if ( isset( $schema['properties'][ $key ] ) && is_array( $schema['properties'][ $key ] ) ) {
			return $schema['properties'][ $key ];
		}
		if ( isset( $schema['additionalProperties'] ) && is_array( $schema['additionalProperties'] ) ) {
			return $schema['additionalProperties'];
		}
		return null;
	}

	/**
	 * schema 允許新增這個鍵嗎：要有 schema 且是物件；properties 有這個鍵、或 additionalProperties 不是 false。
	 *
	 * @param array<string, mixed>|null $schema 上層 schema。
	 * @param mixed                     $key    鍵。
	 */
	private static function schema_allows_add( ?array $schema, $key ): bool {
		if ( null === $schema || ! is_string( $key ) || ! in_array( 'object', (array) ( $schema['type'] ?? [] ), true ) ) {
			return false;
		}
		if ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) && array_key_exists( $key, $schema['properties'] ) ) {
			return true;
		}
		return array_key_exists( 'additionalProperties', $schema ) && false !== $schema['additionalProperties'];
	}

	/**
	 * schema 允許刪除這個鍵嗎：可以新增（同一套）而且不是 required。
	 *
	 * @param array<string, mixed>|null $schema 上層 schema。
	 * @param string                    $key    鍵。
	 */
	private static function schema_allows_delete( ?array $schema, string $key ): bool {
		if ( ! self::schema_allows_add( $schema, $key ) ) {
			return false;
		}
		return ! ( isset( $schema['required'] ) && is_array( $schema['required'] ) && in_array( $key, $schema['required'], true ) );
	}
}
