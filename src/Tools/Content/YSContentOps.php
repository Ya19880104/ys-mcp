<?php
/**
 * 結構化內容的操作（純函式：不讀寫資料庫，除了驗證媒體 ID 存在；0.3.0-beta.1）
 *
 * - uid：模型有持久 ID 鍵（keys.id）就用它；沒有（例如 ys-product-builder，存檔時會丟掉 builder.js 的 uid）、
 *   空白或重複時，依區塊內容推導（'h' + md5(serialize(區塊)) 前 10 碼，相同內容依出現順序加 -2、-3）。
 *   expected_hash 鎖住整份內容，所以同一個 hash 底下推導出來的 uid 是穩定的；改過的區塊 uid 會變，寫入後用回傳的 uids。
 * - ops 依序套用在工作清單上；uid 一律指「這次呼叫開始時」就在的區塊（新增的區塊不能在同一次被引用）。
 *   - update：用 uid 找區塊，data／style 逐欄合併（給的鍵整個取代、null＝刪掉這個鍵；object／map 型欄位再往下合併一層），
 *     沒宣告的欄位、型別不符一律拒收。清單（list）要整份給。
 *   - insert：type＋模型的 defaults(type)＋給的 data／style，放在 position（0 起）、after_uid 或 before_uid（擇一；不給＝最後）。
 *   - move：uid＋目標（position 是移動後的位置；或 after_uid／before_uid）。
 *   - delete：uid（一律要核准，核准單列出被刪區塊的內容摘要）。被刪的 uid 記下來：後面的操作再引用回「已經刪掉」；
 *     新增的區塊（推導 uid 或新的持久 ID）一律避開這次呼叫出現過的 uid（含被刪的），內容一模一樣也不會接手被刪區塊的 uid。
 * - data／style 的值含遮蔽字串（[ys-mcp-masked…]，讀取時遮掉的秘密）一律拒收（ys_mcp_masked_value），跟其他寫入工具一樣。
 *
 * @package YangSheep\MCP\Tools\Content
 */

namespace YangSheep\MCP\Tools\Content;

use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSContentOps {

	/** 一次最多幾個操作。 */
	public const MAX_OPS = 50;

	/** 操作種類。 */
	public const KINDS = [ 'update', 'insert', 'move', 'delete' ];

	/**
	 * 每個區塊的 uid（索引對應 items）。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param array<int, mixed>    $items 區塊。
	 * @return array<int, string>
	 */
	public static function uids( array $model, array $items ): array {
		$id_key = (string) $model['keys']['id'];
		$out    = [];
		$seen   = [];
		foreach ( array_values( $items ) as $i => $item ) {
			$uid = '';
			if ( '' !== $id_key && is_array( $item ) && isset( $item[ $id_key ] ) && ( is_string( $item[ $id_key ] ) || is_int( $item[ $id_key ] ) ) ) {
				$uid = mb_substr( (string) $item[ $id_key ], 0, 80 );
			}
			if ( '' === $uid || isset( $seen[ $uid ] ) ) {
				$uid = self::unique( self::derived( $item ), $seen );
			}
			$seen[ $uid ] = true;
			$out[ $i ]    = $uid;
		}
		return $out;
	}

	/**
	 * 依內容推導的 uid。
	 *
	 * @param mixed $item 區塊。
	 */
	public static function derived( $item ): string {
		return 'h' . substr( md5( serialize( $item ) ), 0, 10 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 只用來算雜湊
	}

	/**
	 * 套用操作。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param array<int, mixed>    $items 目前的區塊。
	 * @param array<int, mixed>    $ops   操作。
	 * @return array{entries: array<int, array<string, mixed>>, log: array<int, array<string, mixed>>, deleted: int}|\WP_Error
	 */
	public static function apply( array $model, array $items, array $ops ) {
		if ( [] === $ops ) {
			return new \WP_Error( 'ys_mcp_content_no_ops', 'ops 是空的：至少要一個操作（update、insert、move、delete）。' );
		}
		if ( count( $ops ) > self::MAX_OPS ) {
			return new \WP_Error( 'ys_mcp_content_too_many_ops', '一次最多 ' . self::MAX_OPS . ' 個操作，請分幾次送。' );
		}
		$types = YSContentModels::types( $model );
		$keys  = $model['keys'];
		$json  = 'json' === $model['format'];
		$uids  = self::uids( $model, $items );
		$list  = [];
		foreach ( array_values( $items ) as $i => $item ) {
			$list[] = [
				'uid'     => $uids[ $i ],
				'item'    => $item,
				'orig'    => $i,
				'new'     => false,
				'touched' => false,
				'patch'   => [ 'data' => [], 'style' => [] ],
			];
		}
		$original = array_column( $list, 'uid' );
		$used     = array_fill_keys( $original, true ); // 這次呼叫出現過的 uid（含被刪的）：新區塊一律避開。
		$gone     = []; // 這次前面的操作刪掉的 uid。
		$log      = [];
		$deleted  = 0;
		$new_n    = 0;
		foreach ( array_values( $ops ) as $n => $op ) {
			$no   = $n + 1;
			$op   = is_array( $op ) ? $op : [];
			$kind = (string) ( $op['op'] ?? '' );
			$at   = "第 {$no} 個操作（{$kind}）";
			if ( ! in_array( $kind, self::KINDS, true ) ) {
				return new \WP_Error( 'ys_mcp_content_bad_op', "第 {$no} 個操作的 op 要是 update、insert、move 或 delete。" );
			}
			if ( 'insert' !== $kind ) {
				$uid = (string) ( $op['uid'] ?? '' );
				$idx = self::find( $list, $uid );
				if ( $idx < 0 ) {
					return self::uid_error( $at, $uid, $gone );
				}
			}
			switch ( $kind ) {
				case 'update':
					$type = self::type_of( $model, $list[ $idx ]['item'] );
					if ( ! isset( $types[ $type ] ) ) {
						return new \WP_Error( 'ys_mcp_content_undeclared_type', "{$at}：區塊 {$uid} 的型別「{$type}」沒有在模型的 schema 裡宣告，不能改欄位（可以移動或刪除）。" );
					}
					$has_data  = isset( $op['data'] ) && is_array( $op['data'] );
					$has_style = isset( $op['style'] ) && is_array( $op['style'] );
					if ( ! $has_data && ! $has_style ) {
						return new \WP_Error( 'ys_mcp_content_nothing', "{$at}：update 至少要給 data 或 style。" );
					}
					$before = $list[ $idx ]['item'];
					$item   = $before;
					if ( $has_data ) {
						$merged = self::merge_fields( $item[ $keys['data'] ] ?? [], $op['data'], $types[ $type ]['fields'], 'data', $at, $json );
						if ( is_wp_error( $merged ) ) {
							return $merged;
						}
						$item[ $keys['data'] ]           = $merged;
						$list[ $idx ]['patch']['data'] = array_merge( $list[ $idx ]['patch']['data'], array_fill_keys( array_map( 'strval', array_keys( $op['data'] ) ), true ) );
					}
					if ( $has_style ) {
						if ( '' === (string) $keys['style'] ) {
							return new \WP_Error( 'ys_mcp_content_no_style', "{$at}：這個模型的區塊沒有樣式（style），不能改。" );
						}
						$merged = self::merge_fields( $item[ $keys['style'] ] ?? [], $op['style'], $types[ $type ]['style'], 'style', $at, $json );
						if ( is_wp_error( $merged ) ) {
							return $merged;
						}
						$item[ $keys['style'] ]           = $merged;
						$list[ $idx ]['patch']['style'] = array_merge( $list[ $idx ]['patch']['style'], array_fill_keys( array_map( 'strval', array_keys( $op['style'] ) ), true ) );
					}
					$list[ $idx ]['item']    = $item;
					$list[ $idx ]['touched'] = true;
					$log[]                   = [
						'kind'   => 'update',
						'uid'    => $uid,
						'type'   => $type,
						'before' => $before,
						'data'   => $has_data ? array_map( 'strval', array_keys( $op['data'] ) ) : [],
						'style'  => $has_style ? array_map( 'strval', array_keys( $op['style'] ) ) : [],
						'ref'    => $list[ $idx ]['uid'],
					];
					break;

				case 'insert':
					$type = (string) ( $op['type'] ?? '' );
					if ( ! isset( $types[ $type ] ) ) {
						return new \WP_Error( 'ys_mcp_content_undeclared_type', "{$at}：沒有「{$type}」這個區塊型別。可以用的：" . implode( '、', array_keys( array_filter( $types, static fn( $t ) => $t['insertable'] ) ) ) . '。' );
					}
					if ( ! $types[ $type ]['insertable'] ) {
						return new \WP_Error( 'ys_mcp_content_not_insertable', "{$at}：「{$type}」是舊版或停用的型別，不能新增（請改用其他型別）。" );
					}
					$target = self::target( $list, $op, $at, count( $list ) );
					if ( is_wp_error( $target ) ) {
						return $target;
					}
					$defaults = YSContentModels::defaults( $model, $type );
					$data     = self::merge_fields( $defaults['data'], is_array( $op['data'] ?? null ) ? $op['data'] : [], $types[ $type ]['fields'], 'data', $at, $json );
					if ( is_wp_error( $data ) ) {
						return $data;
					}
					$style = [];
					if ( '' !== (string) $keys['style'] ) {
						$style = self::merge_fields( $defaults['style'], is_array( $op['style'] ?? null ) ? $op['style'] : [], $types[ $type ]['style'], 'style', $at, $json );
						if ( is_wp_error( $style ) ) {
							return $style;
						}
					} elseif ( ! empty( $op['style'] ) ) {
						return new \WP_Error( 'ys_mcp_content_no_style', "{$at}：這個模型的區塊沒有樣式（style）。" );
					}
					$item = [];
					if ( '' !== (string) $keys['id'] ) {
						$item[ $keys['id'] ] = self::new_id( $model, $used );
					}
					$item[ $keys['type'] ] = $type;
					$item[ $keys['data'] ] = self::empty_shape( $model, $data );
					if ( '' !== (string) $keys['style'] ) {
						$item[ $keys['style'] ] = self::empty_shape( $model, $style );
					}
					++$new_n;
					$uid          = '' !== (string) $keys['id'] ? (string) $item[ $keys['id'] ] : self::unique( self::derived( $item ), $used );
					$used[ $uid ] = true;
					array_splice(
						$list,
						$target,
						0,
						[
							[
								'uid'     => $uid,
								'item'    => $item,
								'orig'    => null,
								'new'     => true,
								'touched' => true,
								'patch'   => [
									'data'  => array_fill_keys( array_map( 'strval', array_keys( is_array( $op['data'] ?? null ) ? $op['data'] : [] ) ), true ),
									'style' => array_fill_keys( array_map( 'strval', array_keys( is_array( $op['style'] ?? null ) ? $op['style'] : [] ) ), true ),
								],
							],
						]
					);
					$log[] = [
						'kind'     => 'insert',
						'uid'      => $uid,
						'type'     => $type,
						'position' => $target,
						'data'     => array_map( 'strval', array_keys( is_array( $op['data'] ?? null ) ? $op['data'] : [] ) ),
						'style'    => array_map( 'strval', array_keys( is_array( $op['style'] ?? null ) ? $op['style'] : [] ) ),
						'ref'      => $uid,
					];
					break;

				case 'move':
					if ( ! isset( $op['position'] ) && ! isset( $op['after_uid'] ) && ! isset( $op['before_uid'] ) ) {
						return new \WP_Error( 'ys_mcp_content_no_target', "{$at}：move 要給 position、after_uid 或 before_uid 其中一個。" );
					}
					if ( $uid === (string) ( $op['after_uid'] ?? '' ) || $uid === (string) ( $op['before_uid'] ?? '' ) ) {
						return new \WP_Error( 'ys_mcp_content_bad_target', "{$at}：不能相對自己移動。" );
					}
					$entry = $list[ $idx ];
					array_splice( $list, $idx, 1 );
					$target = self::target( $list, $op, $at, count( $list ) );
					if ( is_wp_error( $target ) ) {
						return $target;
					}
					array_splice( $list, $target, 0, [ $entry ] );
					$log[] = [
						'kind' => 'move',
						'uid'  => $uid,
						'type' => self::type_of( $model, $entry['item'] ),
						'from' => $idx,
						'to'   => $target,
						'ref'  => $uid,
					];
					break;

				case 'delete':
					$entry = $list[ $idx ];
					array_splice( $list, $idx, 1 );
					$gone[ $uid ] = true;
					++$deleted;
					$log[] = [
						'kind'   => 'delete',
						'uid'    => $uid,
						'type'   => self::type_of( $model, $entry['item'] ),
						'before' => $entry['item'],
						'from'   => $idx,
						'ref'    => $uid,
					];
					break;
			}
		}
		return [
			'entries' => $list,
			'log'     => $log,
			'deleted' => $deleted,
		];
	}

	/**
	 * 合併一組欄位（data 或 style）。
	 *
	 * @param mixed                               $current 目前的值。
	 * @param array<string, mixed>                $patch   要改的欄位。
	 * @param array<string, array<string, mixed>> $fields  欄位定義。
	 * @param string                              $prefix  路徑前綴（data／style）。
	 * @param string                              $at      哪個操作（訊息用）。
	 * @param bool                                $json    JSON 模型：本來是物件、改完變空的，存成 {}（不會變成 []）。
	 * @return mixed|\WP_Error
	 */
	public static function merge_fields( $current, array $patch, array $fields, string $prefix, string $at, bool $json = false ) {
		$was_object = $current instanceof \stdClass || ( $json && is_array( $current ) && [] !== $current );
		$out        = self::as_map( $current );
		foreach ( $patch as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $fields[ $key ] ) ) {
				$error = YSContentSchema::undeclared( $prefix . '.' . $key, array_keys( $fields ) );
				return new \WP_Error( $error->get_error_code(), $at . '：' . $error->get_error_message() );
			}
			if ( null === $value ) {
				unset( $out[ $key ] );
				continue;
			}
			if ( YSSecretMasker::holds_mask( $value ) ) {
				return new \WP_Error( 'ys_mcp_masked_value', $at . '：' . $prefix . '.' . $key . ' 的值含遮蔽字串（' . YSSecretMasker::MARK . '…）。遮蔽字串不是真正的值，不能寫回；請給實際的內容，或不要改這個欄位。' );
			}
			$def = $fields[ $key ];
			$ok  = YSContentSchema::validate( $def, $value, $prefix . '.' . $key );
			if ( true !== $ok ) {
				return new \WP_Error( $ok->get_error_code(), $at . '：' . $ok->get_error_message() );
			}
			if ( in_array( $def['type'], [ 'object', 'map' ], true ) && isset( $out[ $key ] ) && ( is_array( $out[ $key ] ) || $out[ $key ] instanceof \stdClass ) ) {
				$sub_object = $out[ $key ] instanceof \stdClass || ( $json && [] !== $out[ $key ] );
				$sub        = self::as_map( $out[ $key ] );
				foreach ( (array) $value as $sub_key => $sub_value ) {
					if ( null === $sub_value ) {
						unset( $sub[ $sub_key ] );
					} else {
						$sub[ $sub_key ] = $sub_value;
					}
				}
				$out[ $key ] = ( [] === $sub && $sub_object ) ? new \stdClass() : $sub;
				continue;
			}
			if ( in_array( $def['type'], [ 'object', 'map' ], true ) ) {
				$value = array_filter( (array) $value, static fn( $v ) => null !== $v );
				if ( $json && [] === $value ) {
					$value = new \stdClass();
				}
			}
			$out[ $key ] = $value;
		}
		return ( [] === $out && $was_object ) ? new \stdClass() : $out;
	}

	/**
	 * 物件或陣列 → 陣列（其他 → 空陣列）。
	 *
	 * @param mixed $value 值。
	 * @return array<mixed>
	 */
	public static function as_map( $value ): array {
		if ( $value instanceof \stdClass ) {
			return get_object_vars( $value );
		}
		return is_array( $value ) ? $value : [];
	}

	/**
	 * 區塊的型別。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param mixed                $item  區塊。
	 */
	public static function type_of( array $model, $item ): string {
		$value = is_array( $item ) ? ( $item[ $model['keys']['type'] ] ?? '' ) : '';
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * 區塊的 data（陣列）。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param mixed                $item  區塊。
	 * @return array<mixed>
	 */
	public static function data_of( array $model, $item ): array {
		return is_array( $item ) ? self::as_map( $item[ $model['keys']['data'] ] ?? [] ) : [];
	}

	/**
	 * 區塊的 style（陣列；模型沒有 style 回空陣列）。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param mixed                $item  區塊。
	 * @return array<mixed>
	 */
	public static function style_of( array $model, $item ): array {
		$key = (string) $model['keys']['style'];
		return '' !== $key && is_array( $item ) ? self::as_map( $item[ $key ] ?? [] ) : [];
	}

	/**
	 * 區塊的文字摘要（data 裡的字串，去標籤、壓空白、截斷）。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param mixed                $item  區塊。
	 * @param int                  $max   字數上限。
	 */
	public static function text_preview( array $model, $item, int $max = 80 ): string {
		$parts = [];
		$walk  = static function ( $value, int $depth ) use ( &$walk, &$parts ): void {
			if ( $depth > 4 || count( $parts ) > 40 ) {
				return;
			}
			if ( is_string( $value ) && '' !== trim( $value ) && ! preg_match( '/^(#|https?:|\/|[0-9.]+(px|rem|em|%)?$)/i', trim( $value ) ) ) {
				$parts[] = $value;
			} elseif ( is_array( $value ) || $value instanceof \stdClass ) {
				foreach ( (array) $value as $sub ) {
					$walk( $sub, $depth + 1 );
				}
			}
		};
		$walk( self::data_of( $model, $item ), 0 );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( implode( __( ' ／ ', 'ys-mcp' ), $parts ) ) ) );
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max ) . '…' : $text;
	}

	/**
	 * 值的一行文字（核准預覽用；字串壓空白、陣列轉 JSON，超過上限截斷）。
	 *
	 * @param mixed $value 值。
	 * @param int   $max   字數上限。
	 */
	public static function fmt( $value, int $max = 160 ): string {
		if ( null === $value ) {
			return __( '（無）', 'ys-mcp' );
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_string( $value ) ) {
			$text = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
			$text = '' === $text ? __( '（空白）', 'ys-mcp' ) : $text;
		} elseif ( is_scalar( $value ) ) {
			$text = (string) $value;
		} else {
			$text = (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max ) . sprintf( /* translators: %s: 字數 */ __( '…（共 %s 字）', 'ys-mcp' ), mb_strlen( $text ) ) : $text;
	}

	/**
	 * 寬鬆比較用的正規化：純量一律轉字串（1 與 "1" 一樣）、stdClass 轉陣列。
	 *
	 * @param mixed $value 值。
	 * @return mixed
	 */
	public static function loose( $value ) {
		if ( $value instanceof \stdClass ) {
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			return array_map( [ self::class, 'loose' ], $value );
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		return null === $value ? '' : ( is_scalar( $value ) ? (string) $value : '' );
	}

	/**
	 * 位置（0 起；放在這個位置之前）。position、after_uid、before_uid 擇一，都沒給＝最後。
	 *
	 * @param array<int, array<string, mixed>> $list  工作清單。
	 * @param array<string, mixed>             $op    操作。
	 * @param string                           $at    哪個操作。
	 * @param int                              $count 目前幾塊。
	 * @return int|\WP_Error
	 */
	private static function target( array $list, array $op, string $at, int $count ) {
		$given = array_filter( [ 'position', 'after_uid', 'before_uid' ], static fn( string $k ): bool => isset( $op[ $k ] ) && '' !== $op[ $k ] );
		if ( count( $given ) > 1 ) {
			return new \WP_Error( 'ys_mcp_content_bad_target', "{$at}：position、after_uid、before_uid 只能給一個。" );
		}
		if ( isset( $op['after_uid'] ) && '' !== $op['after_uid'] ) {
			$idx = self::find( $list, (string) $op['after_uid'] );
			return $idx < 0 ? new \WP_Error( 'ys_mcp_content_uid_not_found', "{$at}：after_uid「" . mb_substr( (string) $op['after_uid'], 0, 40 ) . '」找不到。' ) : $idx + 1;
		}
		if ( isset( $op['before_uid'] ) && '' !== $op['before_uid'] ) {
			$idx = self::find( $list, (string) $op['before_uid'] );
			return $idx < 0 ? new \WP_Error( 'ys_mcp_content_uid_not_found', "{$at}：before_uid「" . mb_substr( (string) $op['before_uid'], 0, 40 ) . '」找不到。' ) : $idx;
		}
		if ( isset( $op['position'] ) && '' !== $op['position'] ) {
			if ( ! YSContentSchema::is_intlike( $op['position'] ) || (int) $op['position'] < 0 || (int) $op['position'] > $count ) {
				return new \WP_Error( 'ys_mcp_content_bad_target', "{$at}：position 要在 0 到 {$count} 之間（0＝最前面，{$count}＝最後面）。" );
			}
			return (int) $op['position'];
		}
		return $count;
	}

	/**
	 * 依 uid 找工作清單的索引（找不到 -1）。
	 *
	 * @param array<int, array<string, mixed>> $list 工作清單。
	 * @param string                           $uid  uid。
	 */
	private static function find( array $list, string $uid ): int {
		if ( '' === $uid ) {
			return -1;
		}
		foreach ( $list as $i => $entry ) {
			if ( $entry['uid'] === $uid ) {
				return (int) $i;
			}
		}
		return -1;
	}

	/**
	 * uid 找不到的錯誤（區分「本來就沒有」與「這次前面的操作已經刪掉」）。
	 *
	 * @param string              $at   哪個操作。
	 * @param string              $uid  uid。
	 * @param array<string, bool> $gone 這次前面的操作刪掉的 uid。
	 */
	private static function uid_error( string $at, string $uid, array $gone ): \WP_Error {
		if ( '' === $uid ) {
			return new \WP_Error( 'ys_mcp_content_uid_not_found', "{$at}：要給 uid（content-get 回傳的區塊 uid）。" );
		}
		if ( isset( $gone[ $uid ] ) ) {
			return new \WP_Error( 'ys_mcp_content_uid_not_found', "{$at}：區塊 {$uid} 已刪除（在這次前面的操作已經刪掉了），不能再引用。" );
		}
		return new \WP_Error( 'ys_mcp_content_uid_not_found', "{$at}：找不到區塊 " . mb_substr( $uid, 0, 40 ) . '。uid 要用這次 content-get 回傳的（沒有持久 ID 的模型，區塊改過之後 uid 會變）；同一次呼叫裡新增的區塊不能被後面的操作引用。' );
	}

	/**
	 * 不重複的 uid。
	 *
	 * @param string              $base 基底。
	 * @param array<string, bool> $seen 已用的。
	 */
	private static function unique( string $base, array $seen ): string {
		$uid = $base;
		$n   = 2;
		while ( isset( $seen[ $uid ] ) ) {
			$uid = $base . '-' . $n;
			++$n;
		}
		return $uid;
	}

	/**
	 * 新區塊的持久 ID（模型有 id_generator 用它；否則 'b' + 9 碼小寫英數）。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param array<string, bool>  $used  這次呼叫出現過的 uid（含被刪的；新 ID 一律避開）。
	 */
	private static function new_id( array $model, array $used ): string {
		for ( $i = 0; $i < 20; $i++ ) {
			$id = '';
			if ( is_callable( $model['id_generator'] ?? null ) ) {
				try {
					$id = (string) call_user_func( $model['id_generator'] );
				} catch ( \Throwable $e ) {
					$id = '';
				}
			}
			if ( '' === $id ) {
				$id = 'b' . strtolower( wp_generate_password( 9, false, false ) );
			}
			if ( ! isset( $used[ $id ] ) ) {
				return $id;
			}
		}
		return 'b' . substr( md5( uniqid( '', true ) ), 0, 12 );
	}

	/**
	 * 新區塊的空 data／style：JSON 模型存成 {}（物件），PHP 序列化照 PHP 的空陣列。
	 *
	 * @param array<string, mixed> $model 模型。
	 * @param mixed                $value 值。
	 * @return mixed
	 */
	private static function empty_shape( array $model, $value ) {
		if ( 'json' === $model['format'] && is_array( $value ) && [] === $value ) {
			return new \stdClass();
		}
		return $value;
	}
}
