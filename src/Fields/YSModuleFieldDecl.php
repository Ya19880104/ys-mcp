<?php
/**
 * 欄位層：模組註冊 ys_mcp_register 的 fields 鍵（1.4.0）的核對。
 *
 * 格式（contract 仍是 1）：
 *   'fields' => [
 *     '<群組代稱>' => [
 *       'label'       => '…',
 *       'object_type' => 'post'|'term'|'user',
 *       'subtypes'    => [ 文章類型或分類法… ]（user 不給）,
 *       'fields'      => [ '<meta 鍵>' => [ type, label, schema?, description?, required?, options?, writable?, pii? ] ],
 *       'input'       => [ '<名稱>' => [ type, label, schema?, description?, required?, options? ] ]（選填；不存，只給 compute）,
 *       'compute'     => callable（選填）：fn( array $values, array $ctx ): array{ meta?: array, props?: array }|\WP_Error,
 *       'self_editable' => true（選填，只有 object_type user）：開放本人改自己的這組欄位；沒宣告時要 edit_users（能編輯其他使用者）才能改。
 *     ],
 *   ]
 *
 * 規則：
 * - 群組代稱小寫英數、底線、連字號，最多 20 組；每組最多 100 個欄位、50 個輸入。
 * - object_type 只能 post、term、user；subtypes 要存在，交易類型（訂單、優惠券…）不收。
 * - 鍵可以不是模組自己的前綴，但不能是受保護的鍵（YSFieldAccess::is_protected_key）或看起來是秘密的鍵。
 * - 同一個 meta 鍵（同 object_type、subtypes 有重疊）被兩個模組宣告：兩邊都拒收。同一個模組的兩個群組重複：後面的拒收。
 * - compute 要定義在模組自己的資料夾（跟 abilities 的執行回呼同一套歸屬核對）；沒有 compute 時 input 不收。
 * - compute 的 $ctx：object_id、object_type、subtype、group、existing（這組每個 meta 鍵目前的值）；1.4.9 起批次匯入另外給
 *   row_props（這一列自己給的 PROPS，驗證過的字串）與 price_from（使用者選的 on_price_conflict：row＝照這一列、computed＝用算出的；空＝沒選）。
 *   price_from 是 row 時，算出的價格本來就不會套；模組可以看 row_props，讓自己存的結果欄跟這一列的價格一致。
 * - 沒給 schema 時照 type 產生；有給的要有 type、巢狀不超過 YSCanonicalJson::MAX_DEPTH、JSON 不超過 5000 字。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Modules\YSModuleOwnership;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;

defined( 'ABSPATH' ) || exit;

final class YSModuleFieldDecl {

	/** 上限。 */
	public const MAX_GROUPS = 20;
	public const MAX_FIELDS = 100;
	public const MAX_INPUTS = 50;

	/** 模組欄位能用的型別（結構型的 repeater、group、flexible 請用 json）。 */
	public const TYPES = [ 'text', 'textarea', 'wysiwyg', 'number', 'boolean', 'select', 'multiselect', 'checkbox', 'radio', 'date', 'datetime', 'time', 'color', 'url', 'email', 'image', 'gallery', 'file', 'post', 'posts', 'term', 'terms', 'user', 'users', 'json' ];

	/** compute 能回傳的物件屬性（只在 WooCommerce 商品與變體上）。 */
	public const PROPS = [ 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'weight', 'length', 'width', 'height' ];

	/**
	 * 核對一個模組的 fields 宣告。
	 *
	 * @param string                              $slug   模組代稱。
	 * @param string                              $id     模組完整身分。
	 * @param mixed                               $raw    宣告。
	 * @param array<string, mixed>                $others 其他模組的原始 fields 宣告（代稱 => 宣告）。
	 * @param callable                            $reject fn( section, item, reason )。
	 * @return array<string, array<string, mixed>> 群組代稱 => { label, object_type, subtypes, fields, input, compute }。
	 */
	public static function check( string $slug, string $id, $raw, array $others, callable $reject ): array {
		if ( ! is_array( $raw ) ) {
			$reject( 'fields', '*', __( '要是陣列：群組代稱 => 宣告，沒有採用', 'ys-mcp' ) );
			return [];
		}
		$taken = self::foreign_keys( $others );
		$out   = [];
		$mine  = []; // 這個模組已經採用的鍵：object_type => 鍵 => subtypes。
		foreach ( $raw as $group => $decl ) {
			$group = (string) $group;
			if ( ! preg_match( '/^[a-z0-9_-]{1,60}$/', $group ) ) {
				$reject( 'fields', $group, __( '群組代稱要是小寫英數、底線或連字號（1～60 字）', 'ys-mcp' ) );
				continue;
			}
			if ( count( $out ) >= self::MAX_GROUPS ) {
				$reject( 'fields', $group, sprintf( /* translators: %s: 組數 */ __( '超過 %s 組，沒有採用', 'ys-mcp' ), self::MAX_GROUPS ) );
				continue;
			}
			if ( ! is_array( $decl ) ) {
				$reject( 'fields', $group, __( '宣告要是陣列', 'ys-mcp' ) );
				continue;
			}
			$type = (string) ( $decl['object_type'] ?? '' );
			if ( ! in_array( $type, [ 'post', 'term', 'user' ], true ) ) {
				$reject( 'fields', $group, __( 'object_type 只能是 post、term 或 user', 'ys-mcp' ) );
				continue;
			}
			$subtypes = self::subtypes( $type, $decl['subtypes'] ?? [], $group, $reject );
			if ( null === $subtypes ) {
				continue;
			}
			$compute = null;
			if ( array_key_exists( 'compute', $decl ) && null !== $decl['compute'] ) {
				if ( ! is_callable( $decl['compute'] ) ) {
					$reject( 'fields', $group . '.compute', __( 'compute 不是可以呼叫的回呼', 'ys-mcp' ) );
					continue;
				}
				$file  = YSModuleRegistrations::callback_file( $decl['compute'] );
				$owner = '' !== $file ? YSModuleOwnership::owner_of_file( $file ) : null;
				if ( null === $owner || $owner['id'] !== $id ) {
					$reject( 'fields', $group . '.compute', null !== $owner ? sprintf( /* translators: %s: 外掛或佈景的識別 */ __( 'compute 回呼不在這個模組的資料夾裡（在「%s」），整組沒有採用', 'ys-mcp' ), $owner['id'] ) : __( 'compute 回呼不在這個模組的資料夾裡，整組沒有採用', 'ys-mcp' ) );
					continue;
				}
				$compute = $decl['compute'];
			}
			$fields = [];
			foreach ( is_array( $decl['fields'] ?? null ) ? $decl['fields'] : [] as $key => $field ) {
				$key = (string) $key;
				$why = self::key_problem( $key );
				if ( '' === $why && count( $fields ) >= self::MAX_FIELDS ) {
					$why = sprintf( /* translators: %s: 個數 */ __( '超過 %s 個欄位', 'ys-mcp' ), self::MAX_FIELDS );
				}
				if ( '' === $why ) {
					foreach ( $taken[ $type ][ $key ] ?? [] as $other => $their ) {
						if ( 'user' === $type || [] !== array_intersect( $their, $subtypes ) ) {
							$why = sprintf( /* translators: %s: 模組代稱 */ __( '模組「%s」也宣告了這個鍵，兩邊都不採用（請協調由一個模組宣告）', 'ys-mcp' ), $other );
							break;
						}
					}
				}
				if ( '' === $why && isset( $mine[ $type ][ $key ] ) && ( 'user' === $type || [] !== array_intersect( $mine[ $type ][ $key ], $subtypes ) ) ) {
					$why = __( '同一個模組的另一個群組已經宣告了這個鍵', 'ys-mcp' );
				}
				$clean = '' === $why ? self::field( $field, $why ) : null;
				if ( null === $clean ) {
					$reject( 'fields', $group . '.' . $key, $why );
					continue;
				}
				$clean['writable'] = ! array_key_exists( 'writable', (array) $field ) || ! empty( $field['writable'] );
				$clean['pii']      = ! empty( $field['pii'] );
				$fields[ $key ]    = $clean;
				$mine[ $type ][ $key ] = array_merge( $mine[ $type ][ $key ] ?? [], $subtypes );
			}
			$inputs = [];
			foreach ( is_array( $decl['input'] ?? null ) ? $decl['input'] : [] as $name => $field ) {
				$name = (string) $name;
				$why  = '';
				if ( null === $compute ) {
					$why = __( '沒有 compute，輸入欄位用不到', 'ys-mcp' );
				} elseif ( ! preg_match( '/^[a-z][a-z0-9_]{0,59}$/', $name ) ) {
					$why = __( '輸入名稱要是小寫英數或底線、字母開頭（1～60 字）', 'ys-mcp' );
				} elseif ( isset( $fields[ $name ] ) ) {
					$why = __( '跟同組的欄位鍵同名', 'ys-mcp' );
				} elseif ( count( $inputs ) >= self::MAX_INPUTS ) {
					$why = sprintf( /* translators: %s: 個數 */ __( '超過 %s 個輸入', 'ys-mcp' ), self::MAX_INPUTS );
				}
				$clean = '' === $why ? self::field( $field, $why ) : null;
				if ( null === $clean ) {
					$reject( 'fields', $group . '.input.' . $name, $why );
					continue;
				}
				$clean['writable'] = true;
				$clean['pii']      = false;
				$inputs[ $name ]   = $clean;
			}
			if ( [] === $fields ) {
				$reject( 'fields', $group, __( '沒有任何可用的欄位，整組沒有採用', 'ys-mcp' ) );
				continue;
			}
			// 使用者欄位預設只有能編輯其他使用者的人（edit_users）能改；模組明確宣告 self_editable => true 才開放本人改自己的。
			$self = array_key_exists( 'self_editable', $decl ) ? $decl['self_editable'] : false;
			if ( false !== $self && ( 'user' !== $type || true !== $self ) ) {
				$reject( 'fields', $group . '.self_editable', 'user' !== $type ? __( 'self_editable 只有 object_type 是 user 的群組能用，沒有採用（群組照常採用）', 'ys-mcp' ) : __( 'self_editable 要是 true 或 false，沒有採用（本人不能改）', 'ys-mcp' ) );
			}
			$out[ $group ] = [
				'label'         => mb_substr( is_scalar( $decl['label'] ?? null ) ? wp_strip_all_tags( (string) $decl['label'] ) : $group, 0, 100 ),
				'object_type'   => $type,
				'subtypes'      => $subtypes,
				'fields'        => $fields,
				'input'         => $inputs,
				'compute'       => $compute,
				'self_editable' => 'user' === $type && true === $self,
			];
		}
		unset( $slug );
		return $out;
	}

	/**
	 * 鍵的問題（沒問題回空字串）。
	 *
	 * @param string $key meta 鍵。
	 */
	public static function key_problem( string $key ): string {
		if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_-]{0,99}$/', $key ) ) {
			return __( '鍵要是英數、底線或連字號，字母或底線開頭（1～100 字）', 'ys-mcp' );
		}
		if ( YSFieldAccess::is_protected_key( $key ) ) {
			return sprintf( /* translators: %s: 原因 */ __( '受保護的鍵：%s', 'ys-mcp' ), YSFieldAccess::protected_reason_label( $key ) );
		}
		if ( YSSecretMasker::is_secret_name( $key ) ) {
			return __( '鍵名看起來是秘密（密碼、金鑰、token），不開放給 AI 寫', 'ys-mcp' );
		}
		return '';
	}

	/**
	 * 子類型清單（不合格回 null，已經記了拒收）。
	 *
	 * @param mixed $raw 宣告。
	 * @return string[]|null
	 */
	private static function subtypes( string $type, $raw, string $group, callable $reject ): ?array {
		if ( 'user' === $type ) {
			if ( ! empty( $raw ) ) {
				$reject( 'fields', $group . '.subtypes', __( 'object_type 是 user 時不要給 subtypes', 'ys-mcp' ) );
				return null;
			}
			return [ '' ];
		}
		if ( ! is_array( $raw ) || [] === $raw ) {
			$reject( 'fields', $group . '.subtypes', 'post' === $type ? __( 'subtypes 要是文章類型的陣列', 'ys-mcp' ) : __( 'subtypes 要是分類法的陣列', 'ys-mcp' ) );
			return null;
		}
		$out = [];
		foreach ( $raw as $sub ) {
			$sub = is_string( $sub ) ? $sub : '';
			$ok  = 'post' === $type ? post_type_exists( $sub ) && ! YSPostTools::is_transaction_type( $sub ) : taxonomy_exists( $sub );
			if ( ! $ok ) {
				$reject( 'fields', $group . '.subtypes', sprintf( 'post' === $type ? /* translators: %s: 宣告的名稱 */ __( '「%s」不存在或是交易類型（訂單、優惠券…）', 'ys-mcp' ) : /* translators: %s: 宣告的名稱 */ __( '「%s」分類法不存在', 'ys-mcp' ), mb_substr( $sub, 0, 40 ) ) );
				continue;
			}
			$out[ $sub ] = $sub;
		}
		if ( [] === $out ) {
			return null;
		}
		return array_values( $out );
	}

	/**
	 * 一個欄位或輸入的宣告（不合格回 null，$why 寫原因）。
	 *
	 * @param mixed  $raw 宣告。
	 * @param string $why 原因（傳址）。
	 * @return array<string, mixed>|null
	 */
	private static function field( $raw, string &$why ): ?array {
		if ( ! is_array( $raw ) ) {
			$why = __( '宣告要是陣列（type、label…）', 'ys-mcp' );
			return null;
		}
		$type = (string) ( $raw['type'] ?? '' );
		if ( ! in_array( $type, self::TYPES, true ) ) {
			$why = sprintf( /* translators: %s: 型別清單 */ __( 'type 要是 %s 之一', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), self::TYPES ) );
			return null;
		}
		$options = [];
		foreach ( is_array( $raw['options'] ?? null ) ? $raw['options'] : [] as $value => $label ) {
			if ( count( $options ) >= 200 ) {
				break;
			}
			$options[ (string) $value ] = mb_substr( is_scalar( $label ) ? (string) $label : (string) $value, 0, 100 );
		}
		if ( in_array( $type, [ 'select', 'multiselect', 'checkbox', 'radio' ], true ) && [] === $options ) {
			$why = sprintf( /* translators: %s: 欄位型別 */ __( '%s 要給 options（值 => 標籤）', 'ys-mcp' ), $type );
			return null;
		}
		if ( isset( $raw['schema'] ) ) {
			$schema = $raw['schema'];
			if ( ! is_array( $schema ) || ! isset( $schema['type'] ) || ! YSCanonicalJson::depth_ok( $schema ) || strlen( (string) wp_json_encode( $schema ) ) > 5000 ) {
				$why = __( 'schema 要是有 type 的 JSON schema（不超過 5000 字）', 'ys-mcp' );
				return null;
			}
		} else {
			$schema = self::schema_for( $type, $options );
		}
		return [
			'type'        => $type,
			'label'       => mb_substr( is_scalar( $raw['label'] ?? null ) ? wp_strip_all_tags( (string) $raw['label'] ) : '', 0, 100 ),
			'description' => mb_substr( is_scalar( $raw['description'] ?? null ) ? wp_strip_all_tags( (string) $raw['description'] ) : '', 0, 500 ),
			'required'    => ! empty( $raw['required'] ),
			'options'     => $options,
			'schema'      => $schema,
		];
	}

	/**
	 * 型別對應的 JSON schema。
	 *
	 * @param array<string, string> $options 選項。
	 * @return array<string, mixed>
	 */
	public static function schema_for( string $type, array $options = [] ): array {
		$enum = array_map( 'strval', array_keys( $options ) );
		switch ( $type ) {
			case 'number':
				return [ 'type' => 'number' ];
			case 'boolean':
				return [ 'type' => 'boolean' ];
			case 'select':
			case 'radio':
				return [
					'type' => 'string',
					'enum' => $enum,
				];
			case 'multiselect':
			case 'checkbox':
				return [
					'type'        => 'array',
					'items'       => [
						'type' => 'string',
						'enum' => $enum,
					],
					'uniqueItems' => true,
				];
			case 'date':
				return [
					'type'    => 'string',
					'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
				];
			case 'datetime':
				return [
					'type'   => 'string',
					'format' => 'date-time',
				];
			case 'time':
				return [
					'type'    => 'string',
					'pattern' => '^[0-9]{2}:[0-9]{2}(:[0-9]{2})?$',
				];
			case 'color':
				return [
					'type'   => 'string',
					'format' => 'hex-color',
				];
			case 'url':
				return [
					'type'   => 'string',
					'format' => 'uri',
				];
			case 'email':
				return [
					'type'   => 'string',
					'format' => 'email',
				];
			case 'image':
			case 'file':
			case 'post':
			case 'term':
			case 'user':
				return [
					'type'    => 'integer',
					'minimum' => 1,
				];
			case 'gallery':
			case 'posts':
			case 'terms':
			case 'users':
				return [
					'type'     => 'array',
					'items'    => [
						'type'    => 'integer',
						'minimum' => 1,
					],
					'maxItems' => 200,
				];
			case 'json':
				return [ 'type' => [ 'object', 'array', 'string', 'number', 'boolean' ] ];
		}
		return [
			'type'      => 'string',
			'maxLength' => 'text' === $type ? 1000 : 100000,
		];
	}

	/**
	 * 其他模組宣告的鍵：object_type => 鍵 => 模組代稱 => subtypes（照原始宣告，不驗證；對方宣告錯也算撞）。
	 *
	 * @param array<string, mixed> $others 代稱 => 原始 fields 宣告。
	 * @return array<string, array<string, array<string, string[]>>>
	 */
	private static function foreign_keys( array $others ): array {
		$out = [];
		foreach ( $others as $other => $raw ) {
			foreach ( is_array( $raw ) ? $raw : [] as $decl ) {
				if ( ! is_array( $decl ) || ! is_array( $decl['fields'] ?? null ) ) {
					continue;
				}
				$type = (string) ( $decl['object_type'] ?? '' );
				$subs = 'user' === $type ? [ '' ] : array_values( array_filter( (array) ( $decl['subtypes'] ?? [] ), 'is_string' ) );
				foreach ( array_keys( $decl['fields'] ) as $key ) {
					$out[ $type ][ (string) $key ][ (string) $other ] = array_merge( $out[ $type ][ (string) $key ][ (string) $other ] ?? [], $subs );
				}
			}
		}
		return $out;
	}
}
