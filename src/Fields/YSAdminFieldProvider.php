<?php
/**
 * 欄位層：管理員在後台開放的自訂欄位（id＝site，1.6.0）。
 *
 * 別的外掛自己寫、沒有註冊的 meta，網站管理員在「MCP 系統設定 → 自訂欄位」勾選之後，AI 就能用 fields-schema、fields-get、
 * fields-update 與批次匯入的 fields 讀寫。規則跟已註冊的 meta（YSMetaFieldProvider）一樣：個資預設遮蔽、金鑰一律遮蔽、
 * 遮蔽字串不能寫回、不安全的 HTML 由 YSFieldRegistry::prepare() 統一擋；存程式碼的欄位只能讀（YSOpenFieldCode）。
 *
 * 權限：
 * - 要能編輯這個物件（YSFieldAccess::can_edit()）。
 * - 使用者的欄位，讀和改都另外要 edit_users：本人能編輯自己的個人資料，但不能替自己升等級、也不該看到給他的內部評語。
 * - 沒有 _ 開頭的鍵，照 WordPress 的逐鍵權限（edit_{type}_meta；別的外掛擋下的照樣擋）。
 * - _ 開頭的鍵，WordPress 一律不准改；管理員開放了就放行。那個外掛自己規定了誰能改（auth_callback）的，照它的規定。
 *
 * 排在所有來源最後：同一個鍵別的來源也開放時，用別的來源的。
 * 還原交給 YSFieldRegistry（照 storage 拍 meta 的原始值）。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Modules\YSModulePii;

defined( 'ABSPATH' ) || exit;

final class YSAdminFieldProvider implements YSFieldProvider {

	/** 提供者代稱。 */
	public const ID = 'site';

	/** {@inheritDoc} */
	public function id(): string {
		return self::ID;
	}

	/** {@inheritDoc} */
	public function supports( string $object_type, string $subtype ): bool {
		return [] !== self::open( $object_type, $subtype );
	}

	/** {@inheritDoc} */
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		$out = [];
		foreach ( self::open( $object_type, $subtype ) as $key => $row ) {
			$key   = (string) $key;
			$deny  = self::denied( $row, $object_type, $subtype, $object_id );
			$out[] = [
				'name'            => $key,
				'provider'        => self::ID,
				'label'           => $row['label'],
				'type'            => $row['type'],
				'required'        => false,
				'options'         => $row['options'],
				'schema'          => YSModuleFieldDecl::schema_for( $row['type'], $row['options'] ),
				'writable'        => null === $deny,
				'readonly_reason' => null === $deny ? '' : $deny->get_error_message(),
				'pii'             => YSModulePii::is_pii_name( $key ),
				'secret'          => false,
				'storage'         => [
					'kind' => 'meta',
					'key'  => $key,
				],
				'description'     => '',
			];
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		$open = self::open( $object_type, $subtype );
		$out  = [];
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( ! isset( $open[ $name ] ) ) {
				continue;
			}
			$rows = self::stored( $object_type, $object_id, $name );
			if ( ! empty( $opts['raw_secrets'] ) ) {
				// 只給 YSFieldRegistry::hash() 算 HMAC 用，不回給 AI。
				$out[ $name ] = $rows;
				continue;
			}
			$value        = count( $rows ) > 1 ? $rows : ( $rows[0] ?? null );
			$out[ $name ] = self::visible( $name, YSOpenFieldValue::to_ai( $open[ $name ], $value ), ! empty( $opts['include_pii'] ) );
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		$open     = self::open( $object_type, $subtype );
		$prepared = [];
		$after    = [];
		$errors   = [];
		foreach ( $values as $name => $value ) {
			$name  = (string) $name;
			$check = isset( $open[ $name ] ) ? self::denied( $open[ $name ], $object_type, $subtype, $object_id, null === $value ) : new \WP_Error( 'ys_mcp_fields_unknown', '欄位 ' . $name . ' 沒有開放。' );
			if ( null === $check && null !== $value ) {
				$check = YSSecretMasker::holds_mask( $value ) ? new \WP_Error( 'ys_mcp_masked_value', '欄位 ' . $name . ' 的值含遮蔽字串（' . YSSecretMasker::MARK . '…），不能寫回。' ) : self::storable( $open[ $name ], $value );
			}
			if ( is_wp_error( $check ) ) {
				$errors[] = [
					'name'    => $name,
					'code'    => (string) $check->get_error_code(),
					'message' => $check->get_error_message(),
				];
				continue;
			}
			$prepared[ $name ] = $check;
			$after[ $name ]    = YSOpenFieldValue::to_ai( $open[ $name ], $check );
		}
		return [
			'prepared' => $prepared,
			'errors'   => $errors,
			'warnings' => [],
			'after'    => $after, // 給 AI 看的格式（預覽的寫入前後才對得起來），不是網站的存法。
		];
	}

	/** {@inheritDoc} */
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		$id = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( $id <= 0 ) {
			return new \WP_Error( 'ys_mcp_fields_object_id', '寫入欄位要有物件 ID（新物件請先建立再寫）。' );
		}
		$open = self::open( $object_type, $subtype );
		foreach ( $prepared as $name => $value ) {
			$name = (string) $name;
			// 驗證完到寫入之間，管理員可能關掉了、別人可能改過這一件，寫之前再看一次。
			$deny = isset( $open[ $name ] ) ? self::denied( $open[ $name ], $object_type, $subtype, $id, null === $value ) : new \WP_Error( 'ys_mcp_fields_unknown', '欄位 ' . $name . ' 沒有開放，沒有寫入。' );
			if ( null !== $deny ) {
				return $deny;
			}
			if ( null === $value ) {
				delete_metadata( $object_type, $id, $name );
				if ( metadata_exists( $object_type, $id, $name ) ) {
					return new \WP_Error( 'ys_mcp_fields_write_failed', '欄位 ' . $name . ' 刪不掉（可能被其他外掛擋下）。' );
				}
				continue;
			}
			// update_metadata 值沒變也回 false，讀回來比對才知道有沒有寫進去。
			if ( false !== update_metadata( $object_type, $id, $name, wp_slash( $value ) ) ) {
				continue;
			}
			$want = sanitize_meta( $name, $value, $object_type, $subtype );
			if ( [ is_scalar( $want ) ? (string) $want : $want ] !== self::stored( $object_type, $id, $name ) ) {
				return new \WP_Error( 'ys_mcp_fields_write_failed', '欄位 ' . $name . ' 寫不進去（可能被其他外掛擋下）。' );
			}
		}
		return true;
	}

	/**
	 * 這種內容開放中、現在的帳號能用的欄位（交易資料、不公開的類型一律沒有；使用者的欄位要 edit_users）。
	 *
	 * @return array<int|string, array<string, mixed>>
	 */
	private static function open( string $object_type, string $subtype ): array {
		if ( 'user' === $object_type && ! current_user_can( 'edit_users' ) ) {
			return [];
		}
		$rows = YSOpenFieldList::rows( $object_type, $subtype );
		return [] !== $rows && YSFieldAccess::subtype_open( $object_type, $subtype ) ? $rows : [];
	}

	/**
	 * 這個物件現有的每一筆值。
	 *
	 * @param int|string $object_id 物件 ID（0＝還沒建立）。
	 * @return array<int, mixed>
	 */
	private static function stored( string $object_type, $object_id, string $key ): array {
		$id = is_numeric( $object_id ) ? (int) $object_id : 0;
		return $id > 0 && metadata_exists( $object_type, $id, $key ) ? array_values( (array) get_metadata( $object_type, $id, $key, false ) ) : [];
	}

	/**
	 * 不能改的原因；null＝可以改。
	 *
	 * @param array<string, mixed> $row       開放設定。
	 * @param int|string           $object_id 物件 ID。
	 * @param bool                 $delete    要刪掉。
	 */
	private static function denied( array $row, string $object_type, string $subtype, $object_id, bool $delete = false ): ?\WP_Error {
		if ( 'write' !== $row['access'] ) {
			return new \WP_Error( 'ys_mcp_fields_readonly', YSOpenFieldValue::STRUCTURE === $row['type'] ? '現有的值是陣列或整包資料，只能讀。' : '網站管理員只開放讀取。' );
		}
		$can = YSFieldAccess::can_edit( $object_type, $subtype, $object_id );
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$rule = '_' !== $row['key'][0] || YSFieldAccess::has_meta_rule( $object_type, $subtype, $row['key'] );
		if ( $rule && ! YSFieldAccess::meta_cap( $object_type, $subtype, $object_id, $row['key'], $delete ) ) {
			return YSFieldAccess::deny( ( $delete ? 'delete_' : 'edit_' ) . $object_type . '_meta', '改欄位 ' . $row['key'] );
		}
		$why = YSOpenFieldRules::object_problem( $row['key'], self::stored( $object_type, $object_id, $row['key'] ) );
		return '' !== $why ? new \WP_Error( 'ys_mcp_fields_readonly', $why ) : null;
	}

	/**
	 * AI 給的值 → 網站的存法；圖片另外看附件在不在、能不能讀、是不是圖片。
	 *
	 * @param array<string, mixed> $row   開放設定。
	 * @param mixed                $value 值。
	 * @return string|\WP_Error
	 */
	private static function storable( array $row, $value ) {
		$text = YSOpenFieldValue::to_store( $row, $value );
		if ( is_wp_error( $text ) || 'image' !== $row['type'] || '' === $text ) {
			return $text;
		}
		$post = get_post( (int) $text );
		$ok   = $post instanceof \WP_Post && 'attachment' === $post->post_type && 'trash' !== $post->post_status && current_user_can( 'read_post', $post->ID ) && wp_attachment_is_image( $post->ID );
		return $ok ? $text : new \WP_Error( 'ys_mcp_fields_invalid', '欄位 ' . $row['key'] . '：媒體庫沒有圖片 #' . $text . '，或你沒有權限讀（先用媒體工具上傳）。' );
	}

	/**
	 * 給 AI 看的值：個資照 include_pii、金鑰一律遮蔽；陣列與 JSON 裡面的也逐鍵看，沒有鍵名的看值。
	 *
	 * @param mixed $value 值。
	 * @return mixed
	 */
	private static function visible( string $name, $value, bool $include_pii ) {
		if ( ( ! $include_pii && YSModulePii::is_pii_name( $name ) ) || ( is_string( $value ) && YSOpenFieldRules::is_secret( $name, $value ) ) ) {
			return YSFieldAccess::masked( $value );
		}
		$value = YSSecretMasker::mask( $name, $value );
		if ( $include_pii || ! YSOpenFieldValue::is_structure( $value ) ) {
			return $value;
		}
		// 陣列或整包資料裡面的電話、地址：管理員在後台只看得到「這是陣列」，不會知道裡面有個資。
		$text   = is_string( $value ) ? $value : (string) wp_json_encode( $value );
		$masked = YSModulePii::mask_row( [ 'value' => $text ], [ 'value' => 'longtext' ], false )['row']['value'];
		if ( $masked !== $text ) {
			$value = is_string( $value ) ? $masked : json_decode( $masked, true );
		}
		return self::hide_contacts( $value );
	}

	/**
	 * 陣列、JSON 裡沒有鍵名的字串（例如 [ '王小明', '0912…' ]），像電話或 Email 的遮掉。
	 *
	 * @param mixed $value 陣列、物件，或 JSON、序列化字串。
	 * @return mixed
	 */
	private static function hide_contacts( $value ) {
		[ $kind, $list ] = is_string( $value ) ? YSSecretMasker::decode_embedded( $value ) : [ '', json_decode( (string) wp_json_encode( $value ), true ) ];
		if ( ! is_array( $list ) ) {
			return $value;
		}
		$found = false;
		array_walk_recursive(
			$list,
			static function ( &$item, $key ) use ( &$found ): void {
				if ( is_int( $key ) && is_string( $item ) && YSModulePii::has_contact( $item ) ) {
					$item  = YSFieldAccess::masked( $item );
					$found = true;
				}
			}
		);
		if ( ! $found ) {
			return $value;
		}
		return 'json' === $kind ? (string) wp_json_encode( $list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : ( 'serialized' === $kind ? serialize( $list ) : $list ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 照原來的存法給 AI 看，不寫回
	}
}
