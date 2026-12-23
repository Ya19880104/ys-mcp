<?php
/**
 * 欄位層：模組宣告的欄位（id＝module:<代稱>，1.4.0）。
 *
 * 一個有 fields 宣告（通過核對、模組在清單裡）的模組一個提供者。宣告格式與核對見 YSModuleFieldDecl。
 * - 欄位存在 meta（單一值）；權限看物件層（模組宣告本身就是「這些鍵可以給 AI 寫」的授權，不再看 edit_*_meta）。
 * - 輸入欄位（input）不存，只給 compute；fields-schema 會列（storage.kind＝input），fields-get 沒有值。
 * - compute：同一組只要送了任何一個欄位或輸入就跑；收到這組送來的值（清理過）與 ctx { object_id、object_type、subtype、existing（這組欄位目前的值）}；
 *   回傳 meta（只能是這組宣告的鍵，照 schema 驗證；null＝刪除）與 props（只限 WooCommerce 商品與變體的 YSModuleFieldDecl::PROPS）。
 *   compute 回的 meta 蓋過 AI 送的同名值。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

use YangSheep\MCP\Security\YSErrorSanitizer;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Modules\YSModulePii;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;

defined( 'ABSPATH' ) || exit;

final class YSModuleFieldProvider implements YSFieldProvider {

	/** @var string 模組代稱。 */
	private string $slug;

	/** @var array<string, array<string, mixed>> 通過核對的群組。 */
	private array $groups;

	/**
	 * @param string                              $slug   模組代稱。
	 * @param array<string, array<string, mixed>> $groups YSModuleFieldDecl::check() 的結果。
	 */
	public function __construct( string $slug, array $groups ) {
		$this->slug   = $slug;
		$this->groups = $groups;
	}

	/**
	 * 所有有 fields 宣告的模組（模組清單裡、通過核對的）。
	 *
	 * @return YSModuleFieldProvider[]
	 */
	public static function all(): array {
		if ( ! class_exists( YSModuleRegistrations::class ) || YSModuleRegistrations::collecting() ) {
			return [];
		}
		$out = [];
		foreach ( array_keys( YSModuleRegistrations::registered() ) as $slug ) {
			$slug = (string) $slug;
			if ( ! YSModuleRegistrations::is_active( $slug ) ) {
				continue;
			}
			$mod = YSModuleRegistrations::module( $slug );
			if ( is_array( $mod ) && is_array( $mod['fields'] ?? null ) && [] !== $mod['fields'] ) {
				$out[] = new self( $slug, $mod['fields'] );
			}
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function id(): string {
		return 'module:' . $this->slug;
	}

	/** {@inheritDoc} */
	public function supports( string $object_type, string $subtype ): bool {
		return [] !== $this->matching( $object_type, $subtype ) && YSFieldAccess::subtype_open( $object_type, $subtype );
	}

	/** {@inheritDoc} */
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		if ( ! $this->supports( $object_type, $subtype ) ) {
			return [];
		}
		$out = [];
		foreach ( $this->matching( $object_type, $subtype ) as $group => $decl ) {
			$deny = self::user_denied( $decl, $object_type, $object_id );
			foreach ( $decl['fields'] as $key => $field ) {
				$out[] = $this->def( (string) $key, $field, (string) $group, $decl, false, $deny );
			}
			foreach ( $decl['input'] as $name => $field ) {
				$out[] = $this->def( (string) $name, $field, (string) $group, $decl, true, $deny );
			}
		}
		return $out;
	}

	/**
	 * 使用者的模組欄位：要能編輯其他使用者（edit_users）；模組宣告 self_editable 時本人也可以改自己的。
	 * 物件層的 edit_user 對本人永遠成立，模組欄位又不看逐鍵權限，不另外擋的話作者就能改自己的會員等級之類的欄位。
	 *
	 * @param array<string, mixed> $decl      群組宣告。
	 * @param int|string           $object_id 物件 ID。
	 * @return string 不能改的原因（空字串＝可以）。
	 */
	private static function user_denied( array $decl, string $object_type, $object_id ): string {
		if ( 'user' !== $object_type || current_user_can( 'edit_users' ) ) {
			return '';
		}
		$id = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( ! empty( $decl['self_editable'] ) && $id > 0 && get_current_user_id() === $id ) {
			return '';
		}
		return '使用者的模組欄位要有編輯使用者的權限（edit_users）才能改' . ( empty( $decl['self_editable'] ) ? '，這組也沒有開放本人修改（模組沒有宣告 self_editable）。' : '；這組只開放本人改自己的。' );
	}

	/** {@inheritDoc} */
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		$keys = $this->keys( $object_type, $subtype );
		$id   = is_numeric( $object_id ) ? (int) $object_id : 0;
		$out  = [];
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( ! isset( $keys[ $name ] ) ) {
				continue;
			}
			$value = $id > 0 && metadata_exists( $object_type, $id, $name ) ? get_metadata( $object_type, $id, $name, true ) : null;
			if ( ( ! empty( $keys[ $name ]['pii'] ) || YSModulePii::is_pii_name( $name ) ) && empty( $opts['include_pii'] ) ) {
				$value = YSFieldAccess::masked( $value );
			}
			$out[ $name ] = $value;
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		$prepared = [];
		$props    = [];
		$errors   = [];
		$id       = is_numeric( $object_id ) ? (int) $object_id : 0;
		foreach ( $this->matching( $object_type, $subtype ) as $group => $decl ) {
			$mine = array_intersect_key( $values, $decl['fields'] + $decl['input'] );
			if ( [] === $mine ) {
				continue;
			}
			$deny = self::user_denied( $decl, $object_type, $object_id );
			if ( '' !== $deny ) {
				foreach ( array_keys( $mine ) as $name ) {
					$errors[] = self::error( (string) $name, 'ys_mcp_fields_readonly', '欄位 ' . $name . ' 只能讀：' . $deny );
				}
				continue;
			}
			$clean = [];
			$bad   = false;
			foreach ( $mine as $name => $value ) {
				$name  = (string) $name;
				$field = $decl['fields'][ $name ] ?? $decl['input'][ $name ];
				$check = $this->clean( $name, $value, $field );
				if ( is_wp_error( $check ) ) {
					$errors[] = self::error( $name, $check->get_error_code(), $check->get_error_message() );
					$bad      = true;
					continue;
				}
				if ( isset( $decl['fields'][ $name ] ) && empty( $field['writable'] ) ) {
					$errors[] = self::error( $name, 'ys_mcp_fields_readonly', '欄位 ' . $name . ' 由模組計算，不能直接寫。' );
					$bad      = true;
					continue;
				}
				$clean[ $name ] = $check;
			}
			if ( $bad ) {
				continue;
			}
			$meta = array_intersect_key( $clean, $decl['fields'] );
			if ( is_callable( $decl['compute'] ) ) {
				$existing = [];
				foreach ( array_keys( $decl['fields'] ) as $key ) {
					$existing[ $key ] = $id > 0 && metadata_exists( $object_type, $id, (string) $key ) ? get_metadata( $object_type, $id, (string) $key, true ) : null;
				}
				try {
					$res = call_user_func(
						$decl['compute'],
						$clean,
						[
							'object_id'   => $id,
							'object_type' => $object_type,
							'subtype'     => $subtype,
							'group'       => (string) $group,
							'existing'    => $existing,
							// 批次匯入：這一列自己給的商品屬性，與使用者選的「價格不一樣時照哪邊」（row、computed；空＝沒選，或不是匯入）。
							'row_props'   => is_array( $ctx['row_props'] ?? null ) ? $ctx['row_props'] : [],
							'price_from'  => in_array( $ctx['price_from'] ?? '', [ 'row', 'computed' ], true ) ? (string) $ctx['price_from'] : '',
						]
					);
				} catch ( \Throwable $e ) {
					// 例外原文只寫進伺服器的 error_log，回給 AI 的是固定文字。
					$errors[] = self::error( '', 'ys_mcp_fields_compute', YSErrorSanitizer::from_exception( 'ys_mcp_fields_compute', '模組「' . $this->slug . '」的計算（' . $group . '）出錯（細節記在伺服器的錯誤紀錄）。', '模組 ' . $this->slug . ' 的欄位計算 ' . $group, $e )->get_error_message() );
					continue;
				}
				if ( is_wp_error( $res ) ) {
					$errors[] = self::error( '', 'ys_mcp_fields_compute', '模組「' . $this->slug . '」的計算（' . $group . '）拒絕：' . mb_substr( wp_strip_all_tags( $res->get_error_message() ), 0, 300 ) );
					continue;
				}
				if ( ! is_array( $res ) || [] !== array_diff( array_keys( $res ), [ 'meta', 'props' ] ) ) {
					$errors[] = self::error( '', 'ys_mcp_fields_compute', '模組「' . $this->slug . '」的計算（' . $group . '）回傳格式不對（要是 { meta?, props? }）。' );
					continue;
				}
				foreach ( is_array( $res['meta'] ?? null ) ? $res['meta'] : [] as $key => $value ) {
					$key = (string) $key;
					if ( ! isset( $decl['fields'][ $key ] ) ) {
						$errors[] = self::error( '', 'ys_mcp_fields_compute', '模組「' . $this->slug . '」的計算回了沒宣告的鍵 ' . mb_substr( $key, 0, 60 ) . '。' );
						continue;
					}
					$check = $this->clean( $key, $value, $decl['fields'][ $key ] );
					if ( is_wp_error( $check ) ) {
						$errors[] = self::error( $key, 'ys_mcp_fields_compute', '模組「' . $this->slug . '」算出的 ' . $key . ' 不對：' . $check->get_error_message() );
						continue;
					}
					$meta[ $key ] = $check;
				}
				$got = $this->props( is_array( $res['props'] ?? null ) ? $res['props'] : [], $subtype );
				if ( is_wp_error( $got ) ) {
					$errors[] = self::error( '', $got->get_error_code(), $got->get_error_message() );
					continue;
				}
				$props = array_merge( $props, $got );
			}
			$prepared = array_merge( $prepared, $meta );
		}
		return [
			'prepared' => $prepared,
			'props'    => $props,
			'errors'   => $errors,
			'warnings' => [],
			'after'    => $prepared,
		];
	}

	/** {@inheritDoc} */
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		$id   = is_numeric( $object_id ) ? (int) $object_id : 0;
		$keys = $this->keys( $object_type, $subtype );
		if ( $id <= 0 ) {
			return new \WP_Error( 'ys_mcp_fields_object_id', '寫入欄位要有物件 ID（新物件請先建立再寫）。' );
		}
		foreach ( $this->matching( $object_type, $subtype ) as $decl ) {
			$deny = [] !== array_intersect_key( $prepared, $decl['fields'] ) ? self::user_denied( $decl, $object_type, $id ) : '';
			if ( '' !== $deny ) {
				return new \WP_Error( 'ys_mcp_forbidden', $deny );
			}
		}
		foreach ( $prepared as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $keys[ $key ] ) || ! empty( $keys[ $key ]['input'] ) ) {
				return new \WP_Error( 'ys_mcp_fields_unknown', '欄位 ' . $key . ' 不是模組「' . $this->slug . '」宣告的鍵，沒有寫入。' );
			}
			if ( null === $value ) {
				delete_metadata( $object_type, $id, $key );
				continue;
			}
			$done = update_metadata( $object_type, $id, $key, wp_slash( $value ) );
			if ( false === $done && maybe_serialize( get_metadata( $object_type, $id, $key, true ) ) !== maybe_serialize( is_bool( $value ) ? ( $value ? '1' : '' ) : ( is_scalar( $value ) ? (string) $value : $value ) ) ) {
				return new \WP_Error( 'ys_mcp_fields_write_failed', '欄位 ' . $key . ' 寫不進去（可能被其他外掛擋下）。' );
			}
		}
		return true;
	}

	/**
	 * 這個物件適用的群組。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function matching( string $object_type, string $subtype ): array {
		$out = [];
		foreach ( $this->groups as $group => $decl ) {
			if ( $object_type === ( $decl['object_type'] ?? '' ) && in_array( $subtype, (array) ( $decl['subtypes'] ?? [] ), true ) ) {
				$out[ (string) $group ] = $decl;
			}
		}
		return $out;
	}

	/**
	 * 這個物件的鍵與輸入 => { pii, input }。
	 *
	 * @return array<string, array{pii: bool, input: bool}>
	 */
	private function keys( string $object_type, string $subtype ): array {
		$out = [];
		foreach ( $this->matching( $object_type, $subtype ) as $decl ) {
			foreach ( $decl['fields'] as $key => $field ) {
				$out[ (string) $key ] = [
					'pii'   => ! empty( $field['pii'] ),
					'input' => false,
				];
			}
			foreach ( $decl['input'] as $name => $unused ) {
				$out[ (string) $name ] = $out[ (string) $name ] ?? [
					'pii'   => false,
					'input' => true,
				];
			}
		}
		return $out;
	}

	/**
	 * 欄位定義。
	 *
	 * @param array<string, mixed> $field 宣告。
	 * @param array<string, mixed> $decl  群組宣告。
	 * @param string               $deny  使用者欄位不能改的原因（user_denied；空字串＝沒限制）。
	 * @return array<string, mixed>
	 */
	private function def( string $name, array $field, string $group, array $decl, bool $input, string $deny = '' ): array {
		$writable = ( $input || ! empty( $field['writable'] ) ) && '' === $deny;
		$desc     = (string) $field['description'];
		$note     = '模組「' . $this->slug . '」群組「' . $decl['label'] . '」' . ( $input ? '的輸入欄位：只給計算用，不會存' : '' ) . ( is_callable( $decl['compute'] ) && ! $input ? '（送這組任何欄位都會重算）' : '' );
		return [
			'name'            => $name,
			'provider'        => $this->id(),
			'label'           => '' !== (string) $field['label'] ? (string) $field['label'] : $name,
			'type'            => (string) $field['type'],
			'required'        => ! empty( $field['required'] ),
			'options'         => (array) $field['options'],
			'schema'          => (array) $field['schema'],
			'writable'        => $writable,
			'readonly_reason' => $writable ? '' : ( '' !== $deny ? $deny : '由模組的計算產生，請改這組的其他欄位或輸入。' ),
			'pii'             => ! $input && ( ! empty( $field['pii'] ) || YSModulePii::is_pii_name( $name ) ),
			'secret'          => false,
			'storage'         => [
				'kind' => $input ? 'input' : 'meta',
				'key'  => $name,
			],
			'description'     => trim( $note . ( '' !== $desc ? '。' . $desc : '' ) ),
			'group'           => $group,
		];
	}

	/**
	 * 驗證並清理一個值（null＝刪除，必填欄位不能刪）。
	 *
	 * @param mixed                $value 值。
	 * @param array<string, mixed> $field 宣告。
	 * @return mixed|\WP_Error
	 */
	private function clean( string $name, $value, array $field ) {
		if ( null === $value ) {
			return ! empty( $field['required'] ) ? new \WP_Error( 'ys_mcp_fields_required', '欄位 ' . $name . ' 是必填，不能清空。' ) : null;
		}
		if ( YSSecretMasker::holds_mask( $value ) ) {
			return new \WP_Error( 'ys_mcp_masked_value', '欄位 ' . $name . ' 的值含遮蔽字串，不能寫回。' );
		}
		$schema = (array) $field['schema'];
		$valid  = rest_validate_value_from_schema( $value, $schema, $name );
		if ( is_wp_error( $valid ) ) {
			return new \WP_Error( 'ys_mcp_fields_invalid', '欄位 ' . $name . ' 的值不符合型別：' . $valid->get_error_message() );
		}
		$clean = rest_sanitize_value_from_schema( $value, $schema, $name );
		$why   = self::target_problem( (string) $field['type'], $clean );
		return '' === $why ? $clean : new \WP_Error( 'ys_mcp_fields_invalid', '欄位 ' . $name . '：' . $why );
	}

	/**
	 * 指向其他物件的型別（文章、附件、分類項目、使用者）：目標要存在；文章與附件還要讀得到（read_post，別人的私密或草稿不行）。
	 * 找不到與沒權限用同一句話，免得被拿來探測。
	 *
	 * @param mixed $value 清理過的值（ID 或 ID 陣列）。
	 * @return string 問題（空字串＝沒問題）。
	 */
	private static function target_problem( string $type, $value ): string {
		$kinds = [
			'post'    => 'post',
			'posts'   => 'post',
			'image'   => 'image',
			'gallery' => 'image',
			'file'    => 'file',
			'term'    => 'term',
			'terms'   => 'term',
			'user'    => 'user',
			'users'   => 'user',
		];
		if ( ! isset( $kinds[ $type ] ) || null === $value || '' === $value ) {
			return '';
		}
		foreach ( is_array( $value ) ? $value : [ $value ] as $item ) {
			$id = is_numeric( $item ) ? (int) $item : 0;
			switch ( $kinds[ $type ] ) {
				case 'post':
					$post = $id > 0 ? get_post( $id ) : null;
					$ok   = $post instanceof \WP_Post && ! in_array( $post->post_status, [ 'trash', 'auto-draft' ], true ) && 'attachment' !== $post->post_type
						&& ! YSPostTools::is_transaction_type( $post->post_type ) && current_user_can( 'read_post', $id );
					if ( ! $ok ) {
						return '文章 #' . $id . ' 不存在或你沒有權限讀（不能是附件或交易資料）。';
					}
					break;
				case 'image':
				case 'file':
					$post = $id > 0 ? get_post( $id ) : null;
					$ok   = $post instanceof \WP_Post && 'attachment' === $post->post_type && 'trash' !== $post->post_status && current_user_can( 'read_post', $id );
					if ( ! $ok ) {
						return '媒體庫附件 #' . $id . ' 不存在或你沒有權限讀（先用媒體工具上傳）。';
					}
					if ( 'image' === $kinds[ $type ] && ! wp_attachment_is_image( $id ) ) {
						return '附件 #' . $id . ' 不是圖片。';
					}
					break;
				case 'term':
					if ( ! ( $id > 0 && get_term( $id ) instanceof \WP_Term ) ) {
						return '分類項目 #' . $id . ' 不存在。';
					}
					break;
				case 'user':
					if ( ! ( $id > 0 && get_userdata( $id ) instanceof \WP_User ) ) {
						return '使用者 #' . $id . ' 不存在。';
					}
					break;
			}
		}
		return '';
	}

	/**
	 * compute 回傳的 props（白名單、只限商品與變體、值的格式）。
	 *
	 * @param array<string, mixed> $raw props。
	 * @return array<string, string>|\WP_Error
	 */
	private function props( array $raw, string $subtype ) {
		if ( [] === $raw ) {
			return [];
		}
		if ( ! in_array( $subtype, [ 'product', 'product_variation' ], true ) || ! function_exists( 'wc_get_product' ) ) {
			return new \WP_Error( 'ys_mcp_fields_props', '模組「' . $this->slug . '」的計算回了 props，但 props 只能用在 WooCommerce 商品與變體。' );
		}
		$out = [];
		foreach ( $raw as $prop => $value ) {
			$prop = (string) $prop;
			if ( ! in_array( $prop, YSModuleFieldDecl::PROPS, true ) ) {
				return new \WP_Error( 'ys_mcp_fields_props', '模組「' . $this->slug . '」的計算回了不開放的 props「' . mb_substr( $prop, 0, 40 ) . '」（只能是 ' . implode( '、', YSModuleFieldDecl::PROPS ) . '）。' );
			}
			$text = is_int( $value ) || is_float( $value ) ? (string) $value : ( is_string( $value ) ? trim( $value ) : null );
			if ( null === $text ) {
				return new \WP_Error( 'ys_mcp_fields_props', 'props.' . $prop . ' 要是數字或字串。' );
			}
			if ( in_array( $prop, [ 'date_on_sale_from', 'date_on_sale_to' ], true ) ) {
				if ( '' !== $text && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $text ) ) {
					return new \WP_Error( 'ys_mcp_fields_props', 'props.' . $prop . ' 要是 YYYY-MM-DD 或空字串。' );
				}
			} elseif ( '' !== $text && ( ! is_numeric( $text ) || (float) $text < 0 ) ) {
				return new \WP_Error( 'ys_mcp_fields_props', 'props.' . $prop . ' 要是 0 以上的數字或空字串（' . mb_substr( $text, 0, 30 ) . '）。' );
			}
			$out[ $prop ] = $text;
		}
		return $out;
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
