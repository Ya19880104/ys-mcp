<?php
/**
 * 欄位層：已註冊 meta 的提供者（id＝meta，1.4.0）。
 *
 * 規則照 post-meta-get／post-meta-update（YSPostMetaTools）：
 * - 只列「已註冊、show_in_rest」的 meta（register_meta／register_post_meta／register_term_meta）；文章、分類項目、使用者都適用。
 * - 值照註冊的 JSON schema 驗證與清理（rest_validate_value_from_schema、rest_sanitize_value_from_schema）；single=false 的欄位是陣列。
 * - 逐鍵檢查 edit_{type}_meta（清空時 delete_{type}_meta）；受保護的鍵（YSFieldAccess::is_protected_key）只讀。
 * - 秘密鍵一律遮蔽，個資鍵沒有 include_pii 時遮蔽；遮蔽字串不能寫回。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Modules\YSModulePii;

defined( 'ABSPATH' ) || exit;

final class YSMetaFieldProvider implements YSFieldProvider {

	/** {@inheritDoc} */
	public function id(): string {
		return 'meta';
	}

	/** {@inheritDoc} */
	public function supports( string $object_type, string $subtype ): bool {
		return in_array( $object_type, [ 'post', 'term', 'user' ], true ) && YSFieldAccess::subtype_open( $object_type, $subtype );
	}

	/** {@inheritDoc} */
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		if ( ! $this->supports( $object_type, $subtype ) ) {
			return [];
		}
		$out = [];
		foreach ( self::registered( $object_type, $subtype ) as $key => $args ) {
			$schema    = self::schema( $args );
			$protected = YSFieldAccess::is_protected_key( $key );
			$writable  = ! $protected && YSFieldAccess::meta_cap( $object_type, $subtype, $object_id, $key );
			$out[]     = [
				'name'            => $key,
				'provider'        => 'meta',
				'label'           => '' !== (string) ( $args['label'] ?? '' ) ? (string) $args['label'] : $key,
				'type'            => self::field_type( $schema ),
				'required'        => false,
				'options'         => self::options( $schema ),
				'schema'          => $schema,
				'writable'        => $writable,
				'readonly_reason' => $writable ? '' : ( $protected ? YSFieldAccess::protected_reason( $key ) : '綁定的 WordPress 帳號沒有 edit_' . $object_type . '_meta 權限改這個欄位。' ),
				'pii'             => YSModulePii::is_pii_name( $key ),
				'secret'          => YSSecretMasker::is_secret_name( $key ),
				'storage'         => [
					'kind' => 'meta',
					'key'  => $key,
				],
				'description'     => (string) ( $args['description'] ?? '' ),
			];
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		$reg = self::registered( $object_type, $subtype );
		$id  = is_numeric( $object_id ) ? (int) $object_id : 0;
		$out = [];
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( ! isset( $reg[ $name ] ) ) {
				continue;
			}
			$single = ! empty( $reg[ $name ]['single'] );
			if ( $id <= 0 ) {
				$out[ $name ] = $single ? null : [];
				continue;
			}
			$value = metadata_exists( $object_type, $id, $name ) ? get_metadata( $object_type, $id, $name, $single ) : ( $single ? null : [] );
			if ( ! empty( $opts['raw_secrets'] ) ) {
				// 只給 YSFieldRegistry::hash() 算 HMAC 用，不回給 AI。
				$out[ $name ] = $value;
				continue;
			}
			if ( YSSecretMasker::is_secret_name( $name ) ) {
				$value = YSFieldAccess::masked( $value );
			} elseif ( empty( $opts['include_pii'] ) && YSModulePii::is_pii_name( $name ) ) {
				$value = YSFieldAccess::masked( $value );
			} else {
				$value = YSSecretMasker::mask( $name, $value );
			}
			$out[ $name ] = $value;
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		$reg      = self::registered( $object_type, $subtype );
		$prepared = [];
		$errors   = [];
		foreach ( $values as $name => $value ) {
			$name = (string) $name;
			if ( ! isset( $reg[ $name ] ) ) {
				$errors[] = self::error( $name, 'ys_mcp_fields_unknown', '欄位 ' . $name . ' 不是已註冊（show_in_rest）的 meta。' );
				continue;
			}
			if ( YSFieldAccess::is_protected_key( $name ) ) {
				$errors[] = self::error( $name, 'ys_mcp_fields_readonly', '欄位 ' . $name . ' 只能讀：' . YSFieldAccess::protected_reason( $name ) );
				continue;
			}
			$delete = null === $value;
			if ( ! YSFieldAccess::meta_cap( $object_type, $subtype, $object_id, $name, $delete ) ) {
				$errors[] = self::error( $name, 'ys_mcp_forbidden', '綁定的 WordPress 帳號沒有權限改欄位 ' . $name . '（需要 ' . ( $delete ? 'delete_' : 'edit_' ) . $object_type . '_meta）。' );
				continue;
			}
			if ( $delete ) {
				$prepared[ $name ] = null;
				continue;
			}
			if ( YSSecretMasker::holds_mask( $value ) ) {
				$errors[] = self::error( $name, 'ys_mcp_masked_value', '欄位 ' . $name . ' 的值含遮蔽字串（' . YSSecretMasker::MARK . '…），不能寫回。' );
				continue;
			}
			$schema = self::schema( $reg[ $name ] );
			$valid  = rest_validate_value_from_schema( $value, $schema, $name );
			if ( is_wp_error( $valid ) ) {
				$errors[] = self::error( $name, 'ys_mcp_fields_invalid', '欄位 ' . $name . ' 的值不符合型別：' . $valid->get_error_message() );
				continue;
			}
			$prepared[ $name ] = rest_sanitize_value_from_schema( $value, $schema, $name );
		}
		return [
			'prepared' => $prepared,
			'errors'   => $errors,
			'warnings' => [],
			'after'    => $prepared, // 清理後的值（預覽顯示這個，不是 AI 原本送的字串）。
		];
	}

	/** {@inheritDoc} */
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		$id = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( $id <= 0 ) {
			return new \WP_Error( 'ys_mcp_fields_object_id', '寫入欄位要有物件 ID（新物件請先建立再寫）。' );
		}
		$reg = self::registered( $object_type, $subtype );
		foreach ( $prepared as $name => $value ) {
			$name = (string) $name;
			if ( ! isset( $reg[ $name ] ) ) {
				return new \WP_Error( 'ys_mcp_fields_unknown', '欄位 ' . $name . ' 不是已註冊的 meta，沒有寫入。' );
			}
			if ( null === $value ) {
				delete_metadata( $object_type, $id, $name );
				if ( metadata_exists( $object_type, $id, $name ) ) {
					return new \WP_Error( 'ys_mcp_fields_write_failed', '欄位 ' . $name . ' 刪不掉。' );
				}
				continue;
			}
			if ( ! empty( $reg[ $name ]['single'] ) ) {
				$done = update_metadata( $object_type, $id, $name, wp_slash( $value ) );
				if ( false === $done && ! self::same( get_metadata( $object_type, $id, $name, true ), sanitize_meta( $name, $value, $object_type, $subtype ) ) ) {
					return new \WP_Error( 'ys_mcp_fields_write_failed', '欄位 ' . $name . ' 寫不進去（可能被其他外掛擋下）。' );
				}
				continue;
			}
			delete_metadata( $object_type, $id, $name );
			foreach ( (array) $value as $item ) {
				if ( false === add_metadata( $object_type, $id, $name, wp_slash( $item ) ) ) {
					return new \WP_Error( 'ys_mcp_fields_write_failed', '欄位 ' . $name . ' 寫不進去（可能被其他外掛擋下）。' );
				}
			}
		}
		return true;
	}

	/**
	 * 已註冊且 show_in_rest 的 meta（類型專屬＋共用）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function registered( string $object_type, string $subtype ): array {
		if ( ! in_array( $object_type, [ 'post', 'term', 'user' ], true ) ) {
			return [];
		}
		$all = get_registered_meta_keys( $object_type, '' );
		if ( '' !== $subtype ) {
			$all = array_merge( $all, get_registered_meta_keys( $object_type, $subtype ) );
		}
		$out = [];
		foreach ( $all as $key => $args ) {
			if ( is_array( $args ) && ! empty( $args['show_in_rest'] ) ) {
				$out[ (string) $key ] = $args;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * 欄位的 JSON schema（照 WP_REST_Meta_Fields 的規則；single=false 包成陣列）。
	 *
	 * @param array<string, mixed> $args 註冊參數。
	 * @return array<string, mixed>
	 */
	public static function schema( array $args ): array {
		$rest   = is_array( $args['show_in_rest'] ?? null ) ? $args['show_in_rest'] : [];
		$schema = is_array( $rest['schema'] ?? null ) ? $rest['schema'] : [];
		if ( ! isset( $schema['type'] ) ) {
			$schema['type'] = (string) ( $args['type'] ?? 'string' );
		}
		if ( empty( $args['single'] ) ) {
			$schema = [
				'type'  => 'array',
				'items' => $schema,
			];
		}
		return $schema;
	}

	/**
	 * schema 對應的欄位型別。
	 *
	 * @param array<string, mixed> $schema JSON schema。
	 */
	private static function field_type( array $schema ): string {
		$type = is_array( $schema['type'] ?? null ) ? (string) ( $schema['type'][0] ?? 'string' ) : (string) ( $schema['type'] ?? 'string' );
		if ( 'array' === $type ) {
			return is_array( $schema['items']['enum'] ?? null ) ? 'multiselect' : 'json';
		}
		if ( is_array( $schema['enum'] ?? null ) ) {
			return 'select';
		}
		switch ( $type ) {
			case 'integer':
			case 'number':
				return 'number';
			case 'boolean':
				return 'boolean';
			case 'object':
				return 'json';
		}
		$format = (string) ( $schema['format'] ?? '' );
		if ( 'date-time' === $format ) {
			return 'datetime';
		}
		if ( 'uri' === $format ) {
			return 'url';
		}
		if ( 'email' === $format ) {
			return 'email';
		}
		if ( 'hex-color' === $format ) {
			return 'color';
		}
		return 'text';
	}

	/**
	 * enum 轉成選項（值 => 值）。
	 *
	 * @param array<string, mixed> $schema JSON schema。
	 * @return array<string, string>
	 */
	private static function options( array $schema ): array {
		$enum = is_array( $schema['enum'] ?? null ) ? $schema['enum'] : ( is_array( $schema['items']['enum'] ?? null ) ? $schema['items']['enum'] : [] );
		$out  = [];
		foreach ( $enum as $value ) {
			if ( is_scalar( $value ) ) {
				$out[ (string) $value ] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * 兩個值存起來是否一樣。
	 *
	 * @param mixed $a 值。
	 * @param mixed $b 值。
	 */
	private static function same( $a, $b ): bool {
		return maybe_serialize( is_scalar( $a ) ? (string) $a : $a ) === maybe_serialize( is_scalar( $b ) ? (string) $b : $b );
	}

	/**
	 * 錯誤列。
	 *
	 * @return array{name: string, code: string, message: string}
	 */
	private static function error( string $name, string $code, string $message ): array {
		return [
			'name'    => $name,
			'code'    => $code,
			'message' => $message,
		];
	}
}
