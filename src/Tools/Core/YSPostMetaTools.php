<?php
/**
 * core：文章自訂欄位（post meta，v0.2）
 *
 * 寫入只收「已註冊且 show_in_rest」的 key（register_post_meta／register_meta），依註冊的 schema 驗證與清理，
 * 逐 key 檢查 edit_post_meta（受保護的 _ 開頭欄位要有 auth_callback 放行）。
 * 沒註冊的欄位只能讀：鍵名像秘密的值遮蔽、長值截斷，不能寫（不知道型別與誰在用，寫錯會弄壞外掛資料）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSPostMetaTools {

	/** 未註冊欄位的值最多回幾個字。 */
	private const MAX_VALUE_CHARS = 1000;

	/** 一次最多列幾個未註冊欄位。 */
	private const MAX_UNREGISTERED = 200;

	/** 一次最多改幾個 key。 */
	private const MAX_UPDATE_KEYS = 30;

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$post_id = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '文章或頁面 ID。',
		];
		return [
			'post-meta-get'    => [
				'label'        => '讀取自訂欄位',
				'description'  => '讀一篇內容的自訂欄位。registered：已註冊（show_in_rest）的欄位，附型別 schema 與能不能寫；unregistered：其他欄位（只能讀，鍵名像密碼或金鑰的值會遮蔽、長值截斷）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'              => $post_id,
						'keys'                 => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'maxItems' => 100, 'description' => '只讀這些 key（選填）。' ],
						'include_unregistered' => [ 'type' => 'boolean', 'default' => true, 'description' => 'false＝只回已註冊的欄位。' ],
					],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'get_meta' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
			],
			'post-meta-update' => [
				'label'        => '修改自訂欄位',
				'description'  => '修改已註冊（show_in_rest）的自訂欄位：meta 物件的每個 key 給新值，null＝刪除。值依註冊的型別驗證；沒註冊的欄位不能寫（先用 post-meta-get 或 post-types-list 看哪些能寫）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id' => $post_id,
						'meta'    => [
							'type'                 => 'object',
							'description'          => '{ "key": 新值 }；null＝刪除。最多 30 個 key。',
							'additionalProperties' => true,
						],
					],
					'required'             => [ 'post_id', 'meta' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update_meta' ],
				'permission'   => [ self::class, 'can_update' ],
			],
		];
	}

	/**
	 * 這個類型可寫的已註冊欄位摘要（post-types-list 用）。
	 *
	 * @param string $post_type 類型。
	 * @return array<int, array<string, mixed>>
	 */
	public static function registered_summary( string $post_type ): array {
		$out = [];
		foreach ( self::registered( $post_type ) as $key => $args ) {
			$out[] = [
				'key'    => $key,
				'type'   => (string) ( $args['type'] ?? 'string' ),
				'single' => ! empty( $args['single'] ),
			];
		}
		return $out;
	}

	/**
	 * 1.4.0：頁面編輯器自己的資料（Elementor 的 _elementor_data、_elementor_page_settings、_elementor_conditions… 都以 _elementor_ 開頭；
	 * Elementor 4 把幾個註冊成 show_in_rest）不能用 post-meta-update（或 rest-request 的 meta）直接寫：直接寫會跳過 Elementor 工具的
	 * 元件、資料來源、動態標籤與短代碼規則（例：JetEngine listing 範本的 listing_link_custom_url 會跑短代碼與巨集）。不是的回 null。
	 *
	 * @param string $key meta 鍵。
	 */
	public static function builder_meta_error( string $key ): ?\WP_Error {
		// 不分大小寫、忽略前後空白（資料庫比對 meta_key 不分大小寫）。
		if ( 0 !== stripos( trim( $key ), '_elementor_' ) ) {
			return null;
		}
		return new \WP_Error(
			'ys_mcp_meta_builder_owned',
			'欄位 ' . mb_substr( $key, 0, 60 ) . ' 是 Elementor 自己的資料（元素、頁面設定、顯示條件），不能直接寫：直接寫會跳過 Elementor 工具的元件、資料來源與短代碼檢查。'
			. '元素請用 elementor-* 寫入工具；頁面設定請用 Elementor 官方的 update-page-settings（有授權時）或請使用者在 Elementor 編輯器修改。沒有寫入。'
		);
	}

	/**
	 * 已註冊且 show_in_rest 的欄位（類型專屬＋所有類型共用）。
	 *
	 * @param string $post_type 類型。
	 * @return array<string, array<string, mixed>>
	 */
	public static function registered( string $post_type ): array {
		$all = array_merge( get_registered_meta_keys( 'post', '' ), get_registered_meta_keys( 'post', $post_type ) );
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
	 * 欄位的 JSON schema（照 WP_REST_Meta_Fields 的規則）。
	 *
	 * @param array<string, mixed> $args 註冊參數。
	 * @return array<string, mixed>
	 */
	public static function schema( array $args ): array {
		$rest   = is_array( $args['show_in_rest'] ?? null ) ? $args['show_in_rest'] : [];
		$schema = is_array( $rest['schema'] ?? null ) ? $rest['schema'] : [];
		$type   = (string) ( $args['type'] ?? 'string' );
		if ( ! isset( $schema['type'] ) ) {
			$schema['type'] = $type;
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
	 * post-meta-update 權限：edit_post＋每個 key 的 edit_post_meta（刪除時 delete_post_meta）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_update( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$check = YSPermission::object_cap( 'edit_post', $post->ID, '編輯這篇內容' );
		if ( true !== $check ) {
			return $check;
		}
		$meta = is_array( $input ) && is_array( $input['meta'] ?? null ) ? $input['meta'] : [];
		foreach ( $meta as $key => $value ) {
			$cap = null === $value ? 'delete_post_meta' : 'edit_post_meta';
			if ( ! current_user_can( $cap, $post->ID, (string) $key ) ) {
				return YSPermission::deny( $cap . ' ' . mb_substr( (string) $key, 0, 60 ), '修改這個自訂欄位' );
			}
		}
		return true;
	}

	/**
	 * post-meta-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_meta( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$only = is_array( $input ) && is_array( $input['keys'] ?? null ) ? array_map( 'strval', $input['keys'] ) : [];
		$reg  = self::registered( $post->post_type );
		$out  = [];
		foreach ( $reg as $key => $args ) {
			if ( [] !== $only && ! in_array( $key, $only, true ) ) {
				continue;
			}
			$single = ! empty( $args['single'] );
			$value  = get_post_meta( $post->ID, $key, $single );
			$out[]  = [
				'key'      => $key,
				'value'    => YSSecretMasker::mask( $key, $value ),
				'schema'   => self::schema( $args ),
				'writable' => current_user_can( 'edit_post_meta', $post->ID, $key ),
			];
		}
		$result = [
			'post_id'    => $post->ID,
			'registered' => $out,
		];
		if ( ! ( is_array( $input ) && false === ( $input['include_unregistered'] ?? true ) ) ) {
			$other = [];
			$cut   = false;
			foreach ( get_post_meta( $post->ID ) as $key => $values ) {
				$key = (string) $key;
				if ( isset( $reg[ $key ] ) || ( [] !== $only && ! in_array( $key, $only, true ) ) ) {
					continue;
				}
				if ( count( $other ) >= self::MAX_UNREGISTERED ) {
					$cut = true;
					break;
				}
				$vals = [];
				foreach ( (array) $values as $raw ) {
					$vals[] = self::truncate( YSSecretMasker::mask( $key, maybe_unserialize( $raw ) ) );
				}
				$other[] = [
					'key'       => $key,
					'value'     => 1 === count( $vals ) ? $vals[0] : $vals,
					'protected' => is_protected_meta( $key, 'post' ),
				];
			}
			$result['unregistered']           = $other;
			$result['unregistered_truncated'] = $cut;
			$result['note']                   = 'unregistered 欄位只能讀；要寫的欄位需要外掛或主題用 register_post_meta（show_in_rest）註冊。';
		}
		return $result;
	}

	/**
	 * post-meta-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_meta( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return new \WP_Error( 'ys_mcp_post_trashed', '這篇在垃圾桶裡，請先用 post-restore 還原。' );
		}
		$meta = is_array( $input ) && is_array( $input['meta'] ?? null ) ? $input['meta'] : [];
		if ( [] === $meta ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', 'meta 是空的：請給 { "key": 新值 }。' );
		}
		if ( count( $meta ) > self::MAX_UPDATE_KEYS ) {
			return new \WP_Error( 'ys_mcp_too_many', '一次最多改 ' . self::MAX_UPDATE_KEYS . ' 個欄位。' );
		}
		$reg   = self::registered( $post->post_type );
		$clean = [];
		// 先全部驗證，有一個不過就整批不寫。
		foreach ( $meta as $key => $value ) {
			$key = (string) $key;
			$own = self::builder_meta_error( $key );
			if ( null !== $own ) {
				return $own;
			}
			if ( ! isset( $reg[ $key ] ) ) {
				return new \WP_Error( 'ys_mcp_meta_not_registered', '欄位 ' . mb_substr( $key, 0, 60 ) . ' 沒有註冊（show_in_rest），不能用 YS MCP 寫入。可寫的：' . ( [] === $reg ? '（無）' : implode( '、', array_slice( array_keys( $reg ), 0, 30 ) ) ) . '。' );
			}
			if ( null === $value ) {
				$clean[ $key ] = null;
				continue;
			}
			if ( YSSecretMasker::holds_mask( $value ) ) {
				return new \WP_Error( 'ys_mcp_masked_value', '欄位 ' . $key . ' 的值含遮蔽字串（' . YSSecretMasker::MARK . '…），不能寫回。' );
			}
			$schema = self::schema( $reg[ $key ] );
			$valid  = rest_validate_value_from_schema( $value, $schema, $key );
			if ( is_wp_error( $valid ) ) {
				return new \WP_Error( 'ys_mcp_meta_invalid', '欄位 ' . $key . ' 的值不符合型別：' . $valid->get_error_message() );
			}
			$clean[ $key ] = rest_sanitize_value_from_schema( $value, $schema, $key );
		}
		// 0.3.0-beta.9：不安全 HTML（YSHtmlGuard；佈景或外掛可能原樣輸出自訂欄位），跟原值比，原本就有的照收。
		$writes = array_filter( $clean, static fn( $v ) => null !== $v );
		$olds   = [];
		foreach ( array_keys( $writes ) as $key ) {
			$olds[ $key ] = get_post_meta( $post->ID, (string) $key, ! empty( $reg[ $key ]['single'] ) );
		}
		// 0.3.0-beta.11：每個欄位的值（第 1 層）不管鍵名都看危險網址：區塊綁定（core/post-meta）會把 meta 值放進 core/button 的 url。
		$unsafe = [] === $writes ? [] : \YangSheep\MCP\Security\YSHtmlGuard::check_value( $writes, $olds, 'meta', false, 1 );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}

		$changed = [];
		foreach ( $clean as $key => $value ) {
			if ( null === $value ) {
				delete_post_meta( $post->ID, $key );
				$changed[ $key ] = null;
				continue;
			}
			if ( ! empty( $reg[ $key ]['single'] ) ) {
				update_post_meta( $post->ID, $key, wp_slash( $value ) );
			} else {
				delete_post_meta( $post->ID, $key );
				foreach ( (array) $value as $item ) {
					add_post_meta( $post->ID, $key, wp_slash( $item ) );
				}
			}
			$changed[ $key ] = get_post_meta( $post->ID, $key, ! empty( $reg[ $key ]['single'] ) );
		}
		return [
			'message' => '已修改 #' . $post->ID . ' 的自訂欄位：' . implode( '、', array_keys( $changed ) ) . '。',
			'post_id' => $post->ID,
			'values'  => YSSecretMasker::mask_value( $changed ),
		];
	}

	/**
	 * 截斷長字串（陣列裡的字串也截）。
	 *
	 * @param mixed $value 值。
	 * @param int   $depth 深度。
	 * @return mixed
	 */
	private static function truncate( $value, int $depth = 0 ) {
		if ( is_string( $value ) ) {
			return mb_strlen( $value ) > self::MAX_VALUE_CHARS ? mb_substr( $value, 0, self::MAX_VALUE_CHARS ) . '…（共 ' . mb_strlen( $value ) . ' 字，已截斷）' : $value;
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			if ( $depth > 6 ) {
				return '…（太深，已省略）';
			}
			$out = [];
			$n   = 0;
			foreach ( $value as $k => $v ) {
				if ( ++$n > 100 ) {
					$out['…'] = '（共 ' . count( $value ) . ' 項，已截斷）';
					break;
				}
				$out[ $k ] = self::truncate( $v, $depth + 1 );
			}
			return $out;
		}
		return $value;
	}
}
