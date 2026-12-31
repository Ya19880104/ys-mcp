<?php
/**
 * 自建模組：設定工具（module-options-get、module-option-patch）（設計稿 §4）
 *
 * - 讀：模組擁有的 option（前綴推斷或 register_setting），秘密遮蔽，大的省略（指定 option 才回完整值）。
 *   value_hash 是樂觀鎖：module-option-patch 要帶，核准到執行之間被改過就拒絕。
 * - 寫：只改既有的葉節點、型別不准變、新增刪除鍵要 register_setting 的 schema 允許、遮蔽值不准寫回、
 *   模組宣告的 readonly_options 不能改；封鎖判斷走 YSModuleOptionGuard（v0.2 int2：自建模組自己的 ys_* 設定放行，
 *   產品型外掛與核心、金流物流照擋）；組好完整新值再跑 YSOptionTools::can_update_module_owned()
 *   （模組模式的封鎖清單、秘密欄位、kses、大小、PHP 物件）與 schema 驗證。
 *   永遠要核准；預覽列每一個「路徑：前 → 後」；執行時全部重驗、update_option、讀回比對。
 * - 用 ys_mcp_register 註冊的模組（0.3.0-beta.1）：只列宣告的 option（附說明）；writable=false 的不能改；
 *   可改的每一筆路徑都要在註冊的 schema properties 裡（YSModuleRegistrations::path_allowed）。
 *   註冊沒有生效時分不出哪些沒宣告、哪些唯讀，讀寫都先不開放（1.7.0，YSModuleMemory）。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Core\YSOptionTools;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSModuleOptionTools {

	/** 清單裡直接附值的大小上限（序列化後）。 */
	private const INLINE_BYTES = 4096;

	/** 指定 option 時回值的上限。 */
	private const SINGLE_BYTES = 262144;

	/* ───────────── module-options-get ───────────── */

	/**
	 * module-options-get。
	 *
	 * @param mixed $input 輸入（module、option 選填）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$slug  = strtolower( (string) ( $input['module'] ?? '' ) );
		if ( null === YSModuleRegistry::info( $slug ) ) {
			return YSModuleTools::not_found( $slug );
		}
		$lost = YSModuleMemory::lost_error( $slug ); // 1.7.0
		if ( null !== $lost ) {
			return $lost;
		}
		$owned    = YSModuleRegistry::options_of( $slug );
		$readonly = (array) ( YSModuleRegistry::extra( $slug )['readonly_options'] ?? [] );
		$single   = (string) ( $input['option'] ?? '' );
		if ( '' !== $single ) {
			if ( ! isset( $owned[ $single ] ) ) {
				return YSModuleMemory::held_option_error( $slug, $single ) ?? new \WP_Error( 'ys_mcp_module_option_not_owned', '「' . mb_substr( $single, 0, 191 ) . '」不是模組 ' . $slug . ' 的設定（用 module-options-get 不帶 option 看清單）。' );
			}
			$value = get_option( $single );
			$row   = self::describe( $single, $owned[ $single ], $value, $readonly );
			if ( (int) $owned[ $single ]['bytes'] > self::SINGLE_BYTES ) {
				$row['value_omitted'] = '值超過 256 KB，不回傳。';
			} else {
				$row['value'] = YSSecretMasker::mask( $single, $value );
			}
			return [
				'module' => $slug,
				'option' => $row,
				'note'   => self::note( $slug ),
			];
		}
		$rows = [];
		foreach ( $owned as $name => $meta ) {
			$value = get_option( (string) $name );
			$row   = self::describe( (string) $name, $meta, $value, $readonly );
			if ( (int) $meta['bytes'] <= self::INLINE_BYTES ) {
				$row['value'] = YSSecretMasker::mask( (string) $name, $value );
			} else {
				$row['value_omitted'] = '值較大（' . size_format( (int) $meta['bytes'] ) . '），帶 option 參數讀完整值。';
			}
			$rows[ (string) $name ] = $row;
		}
		$extra = YSModuleRegistry::extra( $slug );
		return array_filter(
			[
				'module'      => $slug,
				'options'     => (object) $rows,
				'option_docs' => $extra['option_docs'] ?? null,
				'note'        => self::held_note( $slug ) . self::note( $slug ),
			],
			static fn( $v ) => null !== $v
		);
	}

	/* ───────────── module-option-patch ───────────── */

	/**
	 * 核准前驗證（唯讀防護下呼叫）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$plan = self::plan( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview( $input = null ) {
		$plan = self::plan( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$rows = [];
		foreach ( $plan['rows'] as $row ) {
			$rows[] = [
				'label' => YSModuleOptionPatch::label( $row['path'] ),
				'value' => self::show( self::mask_leaf( $row['path'], $row['before'] ) ) . ' → ' . ( 'delete' === $row['action'] ? __( '（刪除這個鍵）', 'ys-mcp' ) : self::show( self::mask_leaf( $row['path'], $row['after'] ) ) ),
				'tone'  => 'delete' === $row['action'] ? 'danger' : ( 'add' === $row['action'] ? 'warning' : 'normal' ),
			];
		}
		return [
			'summary'  => sprintf( /* translators: 1: 模組 2: 設定名稱 3: 欄位數 */ __( '修改模組 %1$s 的設定「%2$s」：%3$s 個欄位', 'ys-mcp' ), $plan['module'], $plan['option'], count( $rows ) ),
			'rows'     => $rows,
			'warnings' => $plan['warnings'],
		];
	}

	/**
	 * module-option-patch。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function patch( $input = null ) {
		$plan = self::plan( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$name    = $plan['option'];
		$changed = update_option( $name, $plan['value'] );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$stored  = get_option( $name );
		$same    = YSModuleOptionPatch::value_hash( $stored ) === YSModuleOptionPatch::value_hash( $plan['value'] );
		$results = [];
		foreach ( $plan['rows'] as $row ) {
			$actual    = self::at_path( $stored, $row['path'] );
			$results[] = [
				'path'     => $row['path'],
				'action'   => $row['action'],
				'before'   => self::mask_leaf( $row['path'], $row['before'] ),
				'expected' => 'delete' === $row['action'] ? null : self::mask_leaf( $row['path'], $row['after'] ),
				'stored'   => $actual['exists'] ? self::mask_leaf( $row['path'], $actual['value'] ) : null,
				'match'    => 'delete' === $row['action'] ? ! $actual['exists'] : ( $actual['exists'] && $actual['value'] === $row['after'] ),
			];
		}
		return [
			'module'     => $plan['module'],
			'option'     => $name,
			'changed'    => (bool) $changed,
			'readback'   => $same ? 'match' : 'sanitized',
			'changes'    => $results,
			'value_hash' => YSModuleOptionPatch::value_hash( $stored ),
			'message'    => $same
				? '已修改「' . $name . '」，讀回一致。'
				: '已送出修改，但模組存檔時調整了值（sanitize）；changes 的 stored 是實際存的值。',
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 全部檢查，組出新值。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan( $input ) {
		$cap = YSPermission::cap( 'manage_options', '修改自建模組的設定' );
		if ( true !== $cap ) {
			return $cap;
		}
		$input  = is_array( $input ) ? $input : [];
		$slug   = strtolower( (string) ( $input['module'] ?? '' ) );
		$name   = (string) ( $input['option'] ?? '' );
		$hash   = (string) ( $input['expected_hash'] ?? '' );
		$change = $input['changes'] ?? null;
		if ( null === YSModuleRegistry::info( $slug ) ) {
			return YSModuleTools::not_found( $slug );
		}
		$lost = YSModuleMemory::lost_error( $slug ); // 1.7.0
		if ( null !== $lost ) {
			return $lost;
		}
		$owned = YSModuleRegistry::options_of( $slug );
		if ( ! isset( $owned[ $name ] ) ) {
			return YSModuleMemory::held_option_error( $slug, $name ) ?? new \WP_Error( 'ys_mcp_module_option_not_owned', '「' . mb_substr( $name, 0, 191 ) . '」不是模組 ' . $slug . ' 的設定，或還不存在（不新增 option）。' );
		}
		if ( in_array( $name, (array) ( YSModuleRegistry::extra( $slug )['readonly_options'] ?? [] ), true ) ) {
			return new \WP_Error( 'ys_mcp_module_option_readonly', '模組 ' . $slug . ' 把「' . $name . '」列為唯讀，請到模組的後台頁修改。' );
		}
		// 註冊點（0.3.0-beta.1）：有註冊的模組，宣告唯讀（或被降為唯讀）的不能改；可改的只能改 schema 列出的鍵。
		$registered = YSModuleRegistrations::is_active( $slug );
		if ( $registered && empty( $owned[ $name ]['writable'] ) ) {
			return new \WP_Error( 'ys_mcp_module_option_readonly', '模組 ' . $slug . ' 註冊時「' . $name . '」是唯讀（' . (string) ( $owned[ $name ]['reason'] ?? '模組宣告為唯讀' ) . '），請到模組的後台頁修改。' );
		}
		$blocked = YSModuleOptionGuard::blocked_reason( $name, $slug );
		if ( '' !== $blocked ) {
			return new \WP_Error( 'ys_mcp_option_blocked', '「' . $name . '」不能用 MCP 修改（' . $blocked . '），請到模組的後台頁處理。' );
		}
		if ( YSSecretMasker::is_secret_option( $name ) || YSSecretMasker::is_secret_name( $name ) ) {
			return new \WP_Error( 'ys_mcp_option_secret', '「' . $name . '」看起來是密碼、金鑰或 token 類的設定，不能用 MCP 修改。' );
		}
		if ( ! is_array( $change ) || [] === $change ) {
			return new \WP_Error( 'ys_mcp_patch_empty', 'changes 要是 1～20 筆的陣列。' );
		}
		$missing = new \stdClass();
		$old     = get_option( $name, $missing );
		if ( $old === $missing ) {
			return new \WP_Error( 'ys_mcp_module_option_missing', '「' . $name . '」不存在（不新增 option）。' );
		}
		if ( '' === $hash || ! hash_equals( YSModuleOptionPatch::value_hash( $old ), $hash ) ) {
			return new \WP_Error( 'ys_mcp_module_option_changed', '「' . $name . '」的值跟 expected_hash 不符（被改過，或 expected_hash 沒帶）。請重新用 module-options-get 讀 value_hash 再送。' );
		}
		$schema = $owned[ $name ]['schema'] ?? null;
		$schema = is_array( $schema ) && 'object' === ( $schema['type'] ?? null ) ? $schema : null;
		if ( $registered ) {
			if ( null === $schema ) {
				return new \WP_Error( 'ys_mcp_module_option_readonly', '模組 ' . $slug . ' 註冊的「' . $name . '」沒有 schema，不能改。' );
			}
			foreach ( array_values( $change ) as $i => $row ) {
				$path = is_array( $row ) && is_array( $row['path'] ?? null ) ? array_values( $row['path'] ) : [];
				if ( ! YSModuleRegistrations::path_allowed( $schema, $path ) ) {
					return new \WP_Error( 'ys_mcp_module_option_schema_path', '第 ' . ( $i + 1 ) . ' 筆的路徑不在模組註冊的 schema 裡（只能改 properties 列出的鍵：' . implode( '、', array_map( 'strval', array_keys( (array) ( $schema['properties'] ?? [] ) ) ) ) . '）。' );
				}
			}
		}
		$result = YSModuleOptionPatch::apply( $old, array_values( $change ), $schema );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$can = YSOptionTools::can_update_module_owned(
			[
				'name'  => $name,
				'value' => $result['value'],
			]
		);
		if ( true !== $can ) {
			return $can;
		}
		if ( null !== $schema ) {
			$valid = rest_validate_value_from_schema( $result['value'], $schema, $name );
			if ( is_wp_error( $valid ) ) {
				return new \WP_Error( 'ys_mcp_module_option_schema', '新值不符合模組註冊的設定格式：' . $valid->get_error_message() );
			}
		}
		$warnings = [];
		foreach ( $result['rows'] as $row ) {
			if ( 'set' !== $row['action'] ) {
				$warnings[] = sprintf( 'add' === $row['action'] ? /* translators: %s: 設定的路徑 */ __( '%s：新增鍵（模組的設定格式允許）', 'ys-mcp' ) : /* translators: %s: 設定的路徑 */ __( '%s：刪除鍵（模組的設定格式允許）', 'ys-mcp' ), YSModuleOptionPatch::label( $row['path'] ) );
			}
		}
		return [
			'module'   => $slug,
			'option'   => $name,
			'value'    => $result['value'],
			'rows'     => $result['rows'],
			'warnings' => $warnings,
		];
	}

	/**
	 * 一筆 option 的描述（不含值）。
	 *
	 * @param string               $name     名稱。
	 * @param array<string, mixed> $meta     registry 的資訊。
	 * @param mixed                $value    值。
	 * @param string[]             $readonly 模組宣告的唯讀 option。
	 * @return array<string, mixed>
	 */
	private static function describe( string $name, array $meta, $value, array $readonly ): array {
		$writable = ! empty( $meta['writable'] );
		$reason   = (string) ( $meta['reason'] ?? '' );
		if ( $writable && in_array( $name, $readonly, true ) ) {
			$writable = false;
			$reason   = '模組宣告為唯讀';
		}
		if ( $writable && ! is_array( $value ) ) {
			$writable = false;
			$reason   = '不是陣列型的設定（module-option-patch 只改陣列裡的葉節點）';
		}
		return array_filter(
			[
				'bytes'      => (int) $meta['bytes'],
				'autoload'   => (string) $meta['autoload'],
				'type'       => YSModuleOptionPatch::type_of( $value ),
				'registered'  => ! empty( $meta['registered'] ),
				'declared'    => ! empty( $meta['declared'] ) ? true : null,
				'description' => isset( $meta['description'] ) && '' !== (string) $meta['description'] ? (string) $meta['description'] : null,
				'schema'      => $meta['schema'] ?? null,
				'writable'    => $writable,
				'reason'      => '' !== $reason ? $reason : null,
				'value_hash'  => YSModuleOptionPatch::value_hash( $value ),
			],
			static fn( $v ) => null !== $v
		);
	}

	/**
	 * 共用說明。
	 *
	 * @param string $slug 代稱。
	 */
	private static function note( string $slug ): string {
		return '要改：module-option-patch（module=' . $slug . '、option、expected_hash=value_hash、changes=[{path:[…], value}]）。只改既有的葉節點、型別不能變、遮蔽值不能寫回；永遠要網站管理員核准。模組自己的 ys_ 設定可以改；產品型外掛（YS CART 與 add-on、YS MENU、YS MCP、Hub Client）的設定與核心、金流物流設定在保護清單裡，只能到後台改。'
			. ( YSModuleRegistrations::is_active( $slug ) ? '這個模組用 ys_mcp_register 註冊：只列它宣告的設定，writable=false 的不能改，可改的只能改 schema 的 properties 列出的鍵。' : '' );
	}

	/**
	 * 有設定因為別的模組的註冊沒有生效而沒有列出來時的說明（1.7.0）：不說的話，看起來像這個模組沒有設定。名稱不列（可能是沒宣告過的）。
	 *
	 * @param string $slug 代稱。
	 */
	private static function held_note( string $slug ): string {
		$held = YSModuleRegistry::held_options_of( $slug );
		return [] === $held ? '' : '另外有 ' . count( $held ) . ' 個設定沒有列出來：看名稱是模組「' . implode( '」「', array_unique( $held ) ) . '」的，那個模組的註冊現在沒有生效，所以不開放。請網站管理員到「MCP 系統設定 → 模組註冊」處理。';
	}

	/**
	 * 路徑上的值。
	 *
	 * @param mixed                  $value 值。
	 * @param array<int, int|string> $path  路徑。
	 * @return array{exists: bool, value: mixed}
	 */
	private static function at_path( $value, array $path ): array {
		foreach ( $path as $segment ) {
			if ( ! is_array( $value ) || ! array_key_exists( $segment, $value ) ) {
				return [
					'exists' => false,
					'value'  => null,
				];
			}
			$value = $value[ $segment ];
		}
		return [
			'exists' => true,
			'value'  => $value,
		];
	}

	/**
	 * 葉節點顯示前遮蔽（路徑任何一段像秘密、或值本身被判秘密）。
	 *
	 * @param array<int, int|string> $path  路徑。
	 * @param mixed                  $value 值。
	 * @return mixed
	 */
	private static function mask_leaf( array $path, $value ) {
		foreach ( $path as $segment ) {
			if ( is_string( $segment ) && YSSecretMasker::is_secret_name( $segment ) ) {
				return YSSecretMasker::mask_string( is_scalar( $value ) ? (string) $value : '' );
			}
		}
		return YSSecretMasker::is_stored_key( end( $path ), $value ) ? YSSecretMasker::mask_string( (string) $value ) : YSSecretMasker::mask( YSModuleOptionPatch::in_licence( $path ) ? 'license' : 'option', $value );
	}

	/**
	 * 預覽用的值字串。
	 *
	 * @param mixed $value 值。
	 */
	private static function show( $value ): string {
		if ( null === $value ) {
			return __( '（無）', 'ys-mcp' );
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_string( $value ) ) {
			return '"' . mb_substr( $value, 0, 400 ) . '"';
		}
		return is_scalar( $value ) ? (string) $value : mb_substr( (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE ), 0, 400 );
	}
}
