<?php
/**
 * core：欄位層工具（1.4.0）——fields-schema、fields-get、fields-update。
 *
 * 欄位來自 YangSheep\MCP\Fields\YSFieldRegistry：已註冊的 meta、模組宣告（ys_mcp_register 的 fields）、ACF、其他工具包加的（例 JetEngine）、
 * 網站管理員在後台「自訂欄位」開放的（1.6.0）。
 * - 物件：post（subtype＝文章類型，含商品與變體）、term（subtype＝分類法）、user、option（ACF PRO 選項頁，subtype＝選項頁的 post_id）。
 * - 權限：物件層（edit_post／edit_term／edit_user／選項頁的 capability）＋提供者逐欄檢查；include_pii 要 manage_options。
 * - fields-update：要帶 fields-get 的 hash（expected_hash，樂觀鎖）；先全部驗證，有一個不過就整批不寫；寫入失敗會還原已寫的。
 *   已上線的物件（文章是 publish、private、future；已存在的分類項目、使用者；選項頁）要核准（approval_when；誰能核准照核准規則），草稿、待審照授權；
 *   清空欄位、清單類（repeater、flexible、相簿、多選…）項目變少、group 或列裡的子欄位清空、整個換掉的物件少了有值的鍵時升成破壞性（risk_when：一定要核准，而且只有網站管理員能核准）。
 *   模組 compute 回的 props（WooCommerce 商品價格、重量、尺寸）在欄位寫完後套到商品上；失敗時欄位也還原。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Fields\YSAcfFieldProvider;
use YangSheep\MCP\Fields\YSFieldAccess;
use YangSheep\MCP\Fields\YSFieldRegistry;
use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSErrorSanitizer;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSFieldTools {

	/** 一次最多改幾個欄位。 */
	public const MAX_UPDATE = 100;

	/** 一次最多讀幾個名稱。 */
	public const MAX_NAMES = 200;

	/** 預覽每個值最多幾個字。 */
	private const PREVIEW_CHARS = 600;

	/** 整組換掉的清單類型（項目變少算破壞性）。 */
	private const LIST_TYPES = [ 'repeater', 'flexible', 'gallery', 'posts', 'terms', 'users', 'multiselect', 'checkbox' ];

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$object = [
			'object_type' => [
				'type'        => 'string',
				'enum'        => YSFieldAccess::OBJECT_TYPES,
				'description' => 'post（文章、頁面、自訂類型、商品、變體）、term（分類項目）、user（使用者）、option（ACF PRO 選項頁）。',
			],
			'subtype'     => [
				'type'        => 'string',
				'maxLength'   => 100,
				'description' => 'post＝文章類型（有 object_id 可省略）、term＝分類法（有 object_id 可省略）、user 留空、option＝選項頁的 post_id（例 options；fields-schema 不帶 subtype 會列出有哪些）。',
			],
			'object_id'   => [
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => '文章、分類項目或使用者 ID（option 不用）。',
			],
		];
		return [
			'fields-schema' => [
				'label'        => '欄位清單',
				'description'  => '列出一個物件可以用的自訂欄位（已註冊的 meta、模組宣告的欄位、ACF、網站管理員開放的其他外掛欄位）：每個欄位的 name（fields-get／fields-update 用這個）、type、label、options（選項）、schema（值的格式）、writable 與不能寫的原因、pii（個資）、secret、storage（存在哪裡）。ACF 依欄位群組的位置規則判斷，給 object_id 才準（例：只套某個分類的文章）。object_type 是 option 時不帶 subtype 會列出 ACF 選項頁。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => $object,
					'required'             => [ 'object_type' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'schema' ],
				'permission'   => [ self::class, 'can_schema' ],
			],
			'fields-get'    => [
				'label'        => '讀取欄位值',
				'description'  => '讀一個物件的自訂欄位值（名稱照 fields-schema）。回傳 values（名稱 => 值；秘密一律遮蔽，個資沒有 include_pii 時遮蔽）與 hash（fields-update 的 expected_hash 要用）。日期是 YYYY-MM-DD；圖片、檔案、文章、分類、使用者是 ID；ACF group 是 { 子欄位: 值 }、repeater 是列的陣列。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => $object + [
						'names'       => [
							'type'        => 'array',
							'items'       => [
								'type'      => 'string',
								'maxLength' => 200,
							],
							'maxItems'    => self::MAX_NAMES,
							'description' => '只讀這些欄位（選填，預設全部）。',
						],
						'include_pii' => [
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'true＝顯示個資欄位（電話、地址、Email…）的原值；要 manage_options。',
						],
					],
					'required'             => [ 'object_type' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'get' ],
				'permission'   => [ self::class, 'can_get' ],
			],
			'fields-update' => [
				'label'         => '修改欄位值',
				'description'   => '修改一個物件的自訂欄位：values 是 { 名稱: 新值 }（名稱照 fields-schema，null＝清空），要帶 fields-get 的 hash（expected_hash；讀取後被改過就拒絕）。先全部驗證，有一個不過就整批不寫；寫到一半失敗會把已寫的還原。只送要改的欄位；ACF group 只寫有送的子欄位；repeater、flexible 的列照位置對應（每列沒送的子欄位保留原值，少送的列刪掉）；相簿、多選是整組換掉；ACF 雙向關聯加入、移除的對方都要能編輯。模組宣告了計算（compute）的欄位群組，送了任何一個欄位或輸入就重算整組，可能連帶改商品價格。已上線的物件（已發佈、私密、排程的文章與其變體、已存在的分類項目與使用者、選項頁）要核准（誰能核准照網站的核准規則，角色設成本人核准的可以自己核准），草稿、待審照授權（自動就直接寫）；清空有值的欄位、清單類（repeater、flexible、相簿、多選、多篇文章…）項目變少、group 或列裡的子欄位清空、整個換掉的物件值少了原本有值的鍵，算破壞性操作：不管授權怎麼設都要核准，而且只有網站管理員能核准。',
				'risk'          => YSAbilityPolicy::RISK_WRITE,
				'capability'    => 'edit_posts',
				'idempotent'    => true,
				'input_schema'  => [
					'type'                 => 'object',
					'properties'           => $object + [
						'values'        => [
							'type'                 => 'object',
							'minProperties'        => 1,
							'maxProperties'        => self::MAX_UPDATE,
							'additionalProperties' => true,
							'description'          => '{ "名稱": 新值 }；null＝清空。最多 ' . self::MAX_UPDATE . ' 個。',
						],
						'expected_hash' => [
							'type'        => 'string',
							'pattern'     => '^[a-f0-9]{64}$',
							'description' => 'fields-get 回傳的 hash（樂觀鎖）。',
						],
					],
					'required'             => [ 'object_type', 'values', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'       => [ self::class, 'update' ],
				'permission'    => [ self::class, 'can_update' ],
				'validate'      => [ self::class, 'validate_update' ],
				'preview'       => [ self::class, 'preview_update' ],
				'approval_when' => [ self::class, 'approval_when_update' ],
				'risk_when'     => [ self::class, 'risk_when_update' ],
				'risk_reason'   => '會清空原本有內容的欄位，或讓清單變少',
			],
		];
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * fields-schema：物件層權限（option 不帶 subtype 只列選項頁，不用額外權限）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_schema( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		if ( 'option' === ( $input['object_type'] ?? '' ) && '' === (string) ( $input['subtype'] ?? '' ) ) {
			return true;
		}
		return self::object_permission( $input, false );
	}

	/**
	 * fields-get：物件層權限；include_pii 要 manage_options。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_get( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		if ( ! empty( $input['include_pii'] ) && ! current_user_can( 'manage_options' ) ) {
			return YSPermission::deny( 'manage_options', '讀取個資欄位（include_pii）' );
		}
		return self::object_permission( $input, true );
	}

	/**
	 * fields-update：物件層權限（逐欄的權限在驗證時檢查）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_update( $input = null ) {
		return self::object_permission( is_array( $input ) ? $input : [], true );
	}

	/* ───────────── fields-schema ───────────── */

	/**
	 * fields-schema。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function schema( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$type  = (string) ( $input['object_type'] ?? '' );
		if ( 'option' === $type && '' === (string) ( $input['subtype'] ?? '' ) ) {
			$pages = [];
			foreach ( YSAcfFieldProvider::available() ? YSAcfFieldProvider::option_pages() : [] as $pid => $page ) {
				$pages[] = [
					'subtype' => (string) $pid,
					'title'   => $page['title'],
				];
			}
			return [
				'object_type'  => 'option',
				'option_pages' => $pages,
				'note'         => [] === $pages ? '這個網站沒有綁定帳號能用的 ACF 選項頁（選項頁要 ACF PRO）。' : '用 subtype＝上面的 subtype 讀這頁的欄位。',
			];
		}
		$obj = self::resolve( $input, false );
		if ( is_wp_error( $obj ) ) {
			return $obj;
		}
		$fields = YSFieldRegistry::schema( $obj['object_type'], $obj['subtype'], $obj['object_id'] );
		return [
			'object_type' => $obj['object_type'],
			'subtype'     => $obj['subtype'],
			'object_id'   => $obj['object_id'],
			'count'       => count( $fields ),
			'fields'      => $fields,
			'note'        => [] === $fields ? '這個物件沒有可用的自訂欄位（meta 要 register_meta 且 show_in_rest；ACF 要欄位群組的位置規則對得上；模組要在 ys_mcp_register 宣告 fields；其他外掛寫的欄位，請網站管理員到「MCP 系統設定 → 自訂欄位」開放）。' : '寫入用 fields-update（先 fields-get 拿 hash）。',
		];
	}

	/* ───────────── fields-get ───────────── */

	/**
	 * fields-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$obj   = self::resolve( $input, true );
		if ( is_wp_error( $obj ) ) {
			return $obj;
		}
		$pii    = ! empty( $input['include_pii'] ) && current_user_can( 'manage_options' );
		$names  = array_values( array_unique( array_map( 'strval', is_array( $input['names'] ?? null ) ? $input['names'] : [] ) ) );
		$schema = YSFieldRegistry::schema( $obj['object_type'], $obj['subtype'], $obj['object_id'] );
		$known  = array_column( $schema, null, 'name' );
		$values = YSFieldRegistry::get( $obj['object_type'], $obj['subtype'], $obj['object_id'], $names, [ 'include_pii' => $pii ] );
		$masked = [];
		foreach ( $values as $name => $value ) {
			if ( null !== $value && YSSecretMasker::holds_mask( $value ) ) {
				$masked[] = (string) $name;
			}
		}
		return [
			'object_type' => $obj['object_type'],
			'subtype'     => $obj['subtype'],
			'object_id'   => $obj['object_id'],
			'values'      => (object) $values,
			'unknown'     => array_values( array_diff( $names, array_keys( $known ) ) ),
			'masked'      => $masked,
			'hash'        => YSFieldRegistry::hash( $obj['object_type'], $obj['subtype'], $obj['object_id'] ),
			'note'        => [] !== $masked ? 'masked 裡的欄位是秘密或個資（' . ( $pii ? '秘密一律遮蔽' : '個資要 include_pii 才顯示' ) . '），遮蔽字串不能寫回。' : '',
		];
	}

	/* ───────────── fields-update ───────────── */

	/**
	 * fields-update 的核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * fields-update 要不要核准：已上線的物件要；草稿、待審不用。輸入有誤一律要（執行時會被拒絕）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function approval_when_update( $input = null ): bool {
		$input = is_array( $input ) ? $input : [];
		$obj   = self::resolve( $input, true );
		return is_wp_error( $obj ) || YSFieldAccess::is_live( $obj['object_type'], $obj['subtype'], $obj['object_id'] );
	}

	/**
	 * fields-update 依輸入升級風險：清空有值的欄位、清單類（repeater、flexible、相簿、關聯、多選、checkbox、陣列）項目變少、列或 group 裡的子欄位清空、整個換掉的物件少了有值的鍵 → 破壞性（見 loses()）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function risk_when_update( $input = null ): ?string {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return null; // 核准前驗證已經擋掉。
		}
		return [] !== self::destructive( $plan ) ? YSAbilityPolicy::RISK_DESTRUCTIVE : null;
	}

	/**
	 * 1.4.0：其他會寫欄位的工具（posts-import）沿用同一套「會清空或縮短」的判斷：給 YSFieldRegistry::prepare() 的 before、after。
	 *
	 * @param string               $type    物件類型（post…）。
	 * @param string               $subtype 子類型（文章類型…）。
	 * @param int|string           $id      物件 ID。
	 * @param array<string, mixed> $prep    prepare() 的結果（用到 before、after）。
	 * @return string[] 會清空或縮短的欄位名稱。
	 */
	public static function destructive_names( string $type, string $subtype, $id, array $prep ): array {
		return self::destructive(
			[
				'schema' => YSFieldRegistry::schema( $type, $subtype, $id ),
				'prep'   => [
					'before' => is_array( $prep['before'] ?? null ) ? $prep['before'] : [],
					'after'  => is_array( $prep['after'] ?? null ) ? $prep['after'] : [],
				],
				'props'  => [],
			]
		);
	}

	/**
	 * fields-update 的核准單預覽（每個欄位 前 → 後）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview_update( $input = null ): array {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return [
				'summary'  => __( '修改欄位（輸入有誤，執行時會被拒絕）', 'ys-mcp' ),
				'rows'     => [],
				'warnings' => [ $plan->get_error_message() ],
			];
		}
		$obj   = $plan['object'];
		$prep  = $plan['prep'];
		$labels = array_column( $plan['schema'], 'label', 'name' );
		$danger = array_fill_keys( self::destructive( $plan ), true );
		$rows   = [];
		foreach ( $prep['after'] as $name => $after ) {
			$rows[] = [
				'label' => mb_substr( sprintf( /* translators: 1: 名稱 2: 鍵名 */ __( '%1$s（%2$s）', 'ys-mcp' ), (string) ( $labels[ $name ] ?? $name ), $name ), 0, 80 ),
				'value' => self::show( $prep['before'][ $name ] ?? null ) . ' → ' . self::show( $after ),
				'tone'  => isset( $danger[ $name ] ) ? 'danger' : 'normal',
			];
		}
		foreach ( $plan['props'] as $prop => $pair ) {
			$rows[] = [
				'label' => sprintf( /* translators: %s: 商品欄位 */ __( '商品 %s', 'ys-mcp' ), $prop ),
				'value' => self::show( $pair['before'] ) . ' → ' . self::show( $pair['after'] ),
				'tone'  => 'warning',
			];
		}
		$warnings = $prep['warnings'];
		if ( [] !== $danger ) {
			$warnings[] = sprintf( /* translators: %s: 欄位名單 */ __( '會清空或變少的欄位：%s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_keys( $danger ) ) );
		}
		$hidden = [];
		foreach ( $prep['after'] as $name => $after ) {
			if ( YSSecretMasker::holds_mask( $after ) || YSSecretMasker::holds_mask( $prep['before'][ $name ] ?? null ) ) {
				$hidden[] = (string) $name;
			}
		}
		if ( [] !== $hidden ) {
			$warnings[] = sprintf( /* translators: %s: 欄位名單 */ __( '個資或秘密欄位（%s）的前後值在核准單上遮蔽，不顯示原值。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $hidden ) );
		}
		if ( [] !== $plan['props'] ) {
			$warnings[] = sprintf( /* translators: %s: 商品欄位名單 */ __( '模組的計算會改商品的%s（前台價格立刻變）。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_keys( $plan['props'] ) ) );
		}
		return [
			'summary'  => sprintf( [] !== $plan['props'] ? /* translators: 1: 改哪一個 2: 數量 */ __( '修改%1$s的 %2$s 個欄位與商品價格', 'ys-mcp' ) : /* translators: 1: 改哪一個 2: 數量 */ __( '修改%1$s的 %2$s 個欄位', 'ys-mcp' ), self::object_label( $obj ), count( $prep['after'] ) ),
			'rows'     => $rows,
			'warnings' => array_values( array_unique( $warnings ) ),
		];
	}

	/**
	 * fields-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$obj  = $plan['object'];
		$prep = $plan['prep'];
		[ $type, $sub, $id ] = [ $obj['object_type'], $obj['subtype'], $obj['object_id'] ];
		$snap = YSFieldRegistry::snapshot( $type, $sub, $id, $prep );
		$done = YSFieldRegistry::commit( $type, $sub, $id, $prep );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$props = [];
		if ( [] !== $plan['props'] ) {
			$applied = self::apply_props( (int) $id, array_map( static fn( array $pair ) => $pair['after'], $plan['props'] ) );
			if ( is_wp_error( $applied ) ) {
				$back = YSFieldRegistry::restore( $type, $sub, $id, $snap );
				return new \WP_Error(
					'ys_mcp_fields_props_failed',
					'商品價格或尺寸寫不進去：' . $applied->get_error_message() . ( true === $back ? '欄位已還原，什麼都沒改。' : '欄位沒能完整還原（' . $back->get_error_message() . '），請重新讀取確認。' )
				);
			}
			$props = $applied;
		}
		$names    = array_keys( $prep['after'] );
		$now      = YSFieldRegistry::get( $type, $sub, $id, $names );
		$warnings = $prep['warnings'];
		foreach ( $prep['after'] as $name => $want ) {
			if ( ! is_array( $want ) && ! self::loosely_same( $want, $now[ $name ] ?? null ) ) {
				$warnings[] = '欄位 ' . $name . ' 讀回來的值跟送出的不同（可能被外掛改寫）：' . self::show( $now[ $name ] ?? null ) . '。';
			}
		}
		return [
			'message'     => '已修改' . self::object_label( $obj ) . '的欄位：' . implode( '、', $names ) . ( [] !== $props ? '；商品 ' . implode( '、', array_keys( $props ) ) . ' 也更新了' : '' ) . '。',
			'object_type' => $type,
			'subtype'     => $sub,
			'object_id'   => $id,
			'before'      => (object) $prep['before'],
			'after'       => (object) $now,
			'props'       => (object) $props,
			'hash'        => YSFieldRegistry::hash( $type, $sub, $id ),
			'warnings'    => array_values( array_unique( $warnings ) ),
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 驗證並算出要寫什麼（核准前驗證、預覽、風險、執行共用；只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan( array $input ) {
		$obj = self::resolve( $input, true );
		if ( is_wp_error( $obj ) ) {
			return $obj;
		}
		$values = is_array( $input['values'] ?? null ) ? $input['values'] : [];
		if ( [] === $values ) {
			return new \WP_Error( 'ys_mcp_fields_empty', 'values 是空的：請給 { "欄位名稱": 新值 }（名稱用 fields-schema 查）。' );
		}
		if ( count( $values ) > self::MAX_UPDATE ) {
			return new \WP_Error( 'ys_mcp_too_many', '一次最多改 ' . self::MAX_UPDATE . ' 個欄位。' );
		}
		if ( ! YSCanonicalJson::depth_ok( $values ) ) {
			return new \WP_Error( 'ys_mcp_fields_invalid', 'values 巢狀太深。' );
		}
		[ $type, $sub, $id ] = [ $obj['object_type'], $obj['subtype'], $obj['object_id'] ];
		$hash = YSFieldRegistry::hash( $type, $sub, $id );
		if ( ! is_string( $input['expected_hash'] ?? null ) || ! hash_equals( $hash, (string) $input['expected_hash'] ) ) {
			return new \WP_Error( 'ys_mcp_fields_content_changed', 'content_changed：讀取之後欄位被改過（或 expected_hash 不對），沒有寫入。請重新呼叫 fields-get 拿新的 hash，確認現在的值再改。' );
		}
		$prep = YSFieldRegistry::prepare( $type, $sub, $id, $values );
		if ( [] !== $prep['errors'] ) {
			return new \WP_Error( 'ys_mcp_fields_invalid', '沒有寫入：' . YSFieldRegistry::errors_text( $prep['errors'] ), [ 'errors' => $prep['errors'] ] );
		}
		$props = [];
		if ( [] !== $prep['props'] ) {
			$current = self::product_props( (int) $id, array_keys( $prep['props'] ) );
			if ( is_wp_error( $current ) ) {
				return $current;
			}
			foreach ( $prep['props'] as $prop => $value ) {
				$props[ $prop ] = [
					'before' => $current[ $prop ] ?? '',
					'after'  => (string) $value,
				];
			}
		}
		return [
			'object' => $obj,
			'prep'   => $prep,
			'props'  => $props,
			'schema' => YSFieldRegistry::schema( $type, $sub, $id ),
		];
	}

	/**
	 * 會清空或縮短的欄位（名稱）。
	 *
	 * @param array<string, mixed> $plan plan()。
	 * @return string[]
	 */
	private static function destructive( array $plan ): array {
		$types   = array_column( $plan['schema'], 'type', 'name' );
		$schemas = array_column( $plan['schema'], 'schema', 'name' );
		$out     = [];
		foreach ( $plan['prep']['after'] as $name => $after ) {
			$before = $plan['prep']['before'][ $name ] ?? null;
			$schema = is_array( $schemas[ $name ] ?? null ) ? $schemas[ $name ] : [];
			// 清單類（repeater、flexible、相簿、多選、多篇文章／分類／使用者）就算 schema 沒寫 array 也當清單比。
			if ( in_array( $types[ $name ] ?? '', self::LIST_TYPES, true ) && ! isset( $schema['type'] ) ) {
				$schema['type'] = 'array';
			}
			if ( self::loses( $schema, $after, $before, 0 ) ) {
				$out[] = (string) $name;
			}
		}
		foreach ( $plan['props'] as $prop => $pair ) {
			if ( '' === (string) $pair['after'] && '' !== (string) $pair['before'] ) {
				$out[] = 'props.' . $prop;
			}
		}
		return $out;
	}

	/**
	 * 部分寫入的物件值（group）有沒有清掉東西（只看送了的子欄位；細節見 loses()）。
	 *
	 * @param array<string, mixed> $schema 這一層的 JSON schema（看 properties）。
	 * @param array<string, mixed> $after  送來的值。
	 * @param array<string, mixed> $before 目前的值。
	 */
	private static function clears_part( array $schema, array $after, array $before, int $depth ): bool {
		return self::loses( [ YSAcfFieldProvider::PARTIAL => true ] + $schema, $after, $before, $depth );
	}

	/**
	 * 寫入之後會不會丟掉原本有的值（破壞性）：
	 * - 有值的變成空（null、""、[]；遮蔽後的個資也算有值）；
	 * - 清單（陣列）項目變少；每一項再往下比（repeater、flexible 的列）；flexible 同一位置換了版型而原本那列有值；
	 * - 物件：schema 標了 YSAcfFieldProvider::PARTIAL 的（ACF group、repeater／flexible 的每一列）只比送了的鍵，沒送的保留原值；
	 *   沒標的（整個換掉：link、物件型 meta、模組的 json）原本有值的鍵沒送也算丟掉。
	 *
	 * @param array<string, mixed> $schema 這一層的 JSON schema。
	 * @param mixed                $after  送來的值。
	 * @param mixed                $before 目前的值。
	 */
	private static function loses( array $schema, $after, $before, int $depth ): bool {
		if ( self::is_empty( $after ) ) {
			return ! self::is_empty( $before );
		}
		if ( $depth > 8 || ! is_array( $after ) || ! is_array( $before ) ) {
			return false;
		}
		$kind = is_string( $schema['type'] ?? null ) ? $schema['type'] : '';
		if ( '' === $kind ) {
			// PHP 8.0 沒有 array_is_list：鍵是 0..n-1 才當清單。
			$list = static fn( array $a ): bool => array_keys( $a ) === range( 0, count( $a ) - 1 ) || [] === $a;
			$kind = $list( $before ) && $list( $after ) ? 'array' : 'object';
		}
		if ( 'array' === $kind ) {
			if ( count( $after ) < count( $before ) ) {
				return true;
			}
			$items = is_array( $schema['items'] ?? null ) ? $schema['items'] : [];
			foreach ( array_values( $after ) as $i => $item_after ) {
				$item_before = array_values( $before )[ $i ] ?? null;
				if ( ! is_array( $item_after ) || ! is_array( $item_before ) ) {
					continue;
				}
				$item_schema = $items;
				if ( is_array( $items['oneOf'] ?? null ) ) {
					// flexible：照這一列的版型挑 schema；同一位置換了版型，原本那列的值會被清掉。
					$layout = (string) ( $item_after['acf_fc_layout'] ?? '' );
					if ( $layout !== (string) ( $item_before['acf_fc_layout'] ?? '' ) ) {
						$rest = $item_before;
						unset( $rest['acf_fc_layout'] );
						if ( [] !== array_filter( $rest, static fn( $v ): bool => ! self::is_empty( $v ) ) ) {
							return true;
						}
						continue;
					}
					foreach ( $items['oneOf'] as $one ) {
						if ( is_array( $one ) && $layout === (string) ( $one['properties']['acf_fc_layout']['const'] ?? '' ) ) {
							$item_schema = $one;
						}
					}
				}
				if ( self::loses( $item_schema, $item_after, $item_before, $depth + 1 ) ) {
					return true;
				}
			}
			return false;
		}
		$props   = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : [];
		$partial = ! empty( $schema[ YSAcfFieldProvider::PARTIAL ] );
		$keys    = $partial ? array_keys( $after ) : array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) );
		foreach ( $keys as $key ) {
			$sub_schema = is_array( $props[ $key ] ?? null ) ? $props[ $key ] : [];
			if ( self::loses( $sub_schema, $after[ $key ] ?? null, $before[ $key ] ?? null, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 解析輸入的物件（post／term／user 讀寫時要有 object_id）。
	 *
	 * @param array<string, mixed> $input    輸入。
	 * @param bool                 $need_id  一定要有物件。
	 * @return array{object_type: string, subtype: string, object_id: int|string}|\WP_Error
	 */
	private static function resolve( array $input, bool $need_id ) {
		$type = (string) ( $input['object_type'] ?? '' );
		$id   = YSPermission::int_arg( $input, 'object_id' );
		if ( $need_id && 'option' !== $type && $id <= 0 ) {
			return new \WP_Error( 'ys_mcp_fields_object_id', 'object_id 要給（文章、分類項目或使用者 ID）。' );
		}
		$obj = YSFieldAccess::resolve( $type, (string) ( $input['subtype'] ?? '' ), $id );
		if ( is_wp_error( $obj ) ) {
			return $obj;
		}
		if ( 'option' === $obj['object_type'] && ! isset( ( YSAcfFieldProvider::available() ? YSAcfFieldProvider::option_pages() : [] )[ $obj['subtype'] ] ) ) {
			return new \WP_Error( 'ys_mcp_fields_subtype', '沒有 subtype 是「' . mb_substr( $obj['subtype'], 0, 60 ) . '」的 ACF 選項頁（或綁定帳號沒有那頁的權限）。用 fields-schema（object_type＝option、不帶 subtype）看有哪些。' );
		}
		if ( 'post' === $obj['object_type'] && (int) $obj['object_id'] > 0 && 'trash' === get_post_status( (int) $obj['object_id'] ) ) {
			return new \WP_Error( 'ys_mcp_post_trashed', '這篇在垃圾桶裡，請先用 post-restore 還原。' );
		}
		return $obj;
	}

	/**
	 * 物件層權限。
	 *
	 * @param array<string, mixed> $input   輸入。
	 * @param bool                 $need_id 一定要有物件。
	 * @return true|\WP_Error
	 */
	private static function object_permission( array $input, bool $need_id ) {
		$obj = self::resolve( $input, $need_id );
		if ( is_wp_error( $obj ) ) {
			return $obj;
		}
		return YSFieldAccess::can_edit( $obj['object_type'], $obj['subtype'], $obj['object_id'], YSFieldRegistry::option_cap( YSFieldRegistry::providers(), $obj['object_type'], $obj['subtype'] ) );
	}

	/**
	 * 商品目前的 props（字串；日期 YYYY-MM-DD）。
	 *
	 * @param string[] $props 屬性。
	 * @return array<string, string>|\WP_Error
	 */
	private static function product_props( int $id, array $props ) {
		$product = function_exists( 'wc_get_product' ) && $id > 0 ? wc_get_product( $id ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return new \WP_Error( 'ys_mcp_fields_props', '模組的計算回了商品價格或尺寸，但 #' . $id . ' 不是 WooCommerce 商品（新商品請先建立再寫欄位）。' );
		}
		$out = [];
		foreach ( $props as $prop ) {
			$getter = 'get_' . $prop;
			$value  = method_exists( $product, $getter ) ? $product->{$getter}( 'edit' ) : '';
			$out[ $prop ] = $value instanceof \DateTimeInterface ? $value->format( 'Y-m-d' ) : ( null === $value ? '' : (string) $value );
		}
		return $out;
	}

	/**
	 * 套 props 到商品並讀回。
	 *
	 * @param array<string, string> $props 屬性 => 新值。
	 * @return array<string, array{before: string, after: string}>|\WP_Error
	 */
	private static function apply_props( int $id, array $props ) {
		$before = self::product_props( $id, array_keys( $props ) );
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		$product = wc_get_product( $id );
		try {
			$set = [];
			foreach ( $props as $prop => $value ) {
				$set[ $prop ] = '' === $value && in_array( $prop, [ 'date_on_sale_from', 'date_on_sale_to' ], true ) ? null : $value;
			}
			$errors = $product->set_props( $set );
			if ( is_wp_error( $errors ) ) {
				return $errors;
			}
			$product->save();
		} catch ( \Throwable $e ) {
			// 例外原文只寫進伺服器的 error_log，回給 AI 的是固定文字。
			return YSErrorSanitizer::from_exception( 'ys_mcp_fields_props', '商品存檔時出錯（細節記在伺服器的錯誤紀錄）。', '欄位層套用商品 #' . $id . ' 的屬性', $e );
		}
		$after = self::product_props( $id, array_keys( $props ) );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		$out = [];
		foreach ( $props as $prop => $value ) {
			if ( ! self::loosely_same( $value, $after[ $prop ] ?? '' ) ) {
				// 讀回不一致：把商品改回原本的值。
				try {
					$product = wc_get_product( $id );
					$product->set_props( array_map( static fn( $v ) => '' === $v ? null : $v, $before ) );
					$product->save();
				} catch ( \Throwable $e ) {
					unset( $e );
				}
				return new \WP_Error( 'ys_mcp_fields_props', $prop . ' 存進去後讀回不一致（' . ( $after[ $prop ] ?? '' ) . '，可能被其他外掛改寫），商品已改回原本的值。' );
			}
			$out[ $prop ] = [
				'before' => $before[ $prop ] ?? '',
				'after'  => $after[ $prop ] ?? '',
			];
		}
		return $out;
	}

	/**
	 * 兩個值大致相同（數字字串與數字、true 與 '1' 算一樣）。
	 *
	 * @param mixed $a 值。
	 * @param mixed $b 值。
	 */
	private static function loosely_same( $a, $b ): bool {
		$norm = static function ( $v ) {
			if ( is_bool( $v ) ) {
				return $v ? '1' : '';
			}
			if ( is_int( $v ) || is_float( $v ) || ( is_string( $v ) && is_numeric( $v ) ) ) {
				return (string) ( 0 + $v );
			}
			return null === $v ? '' : $v;
		};
		return $norm( $a ) === $norm( $b );
	}

	/**
	 * 預覽顯示的值。
	 *
	 * @param mixed $value 值。
	 */
	private static function show( $value ): string {
		if ( null === $value || '' === $value || [] === $value ) {
			return __( '（空）', 'ys-mcp' );
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		$text = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return mb_strlen( $text ) > self::PREVIEW_CHARS ? mb_substr( $text, 0, self::PREVIEW_CHARS ) . sprintf( /* translators: %s: 字數 */ __( '…（共 %s 字）', 'ys-mcp' ), mb_strlen( $text ) ) : $text;
	}

	/**
	 * 物件的稱呼（訊息用）。
	 *
	 * @param array<string, mixed> $obj 物件。
	 */
	private static function object_label( array $obj ): string {
		switch ( $obj['object_type'] ) {
			case 'post':
				return sprintf( /* translators: 1: 標題 2: 類型 3: 編號 */ __( '「%1$s」（%2$s #%3$s）', 'ys-mcp' ), mb_substr( wp_strip_all_tags( (string) get_the_title( (int) $obj['object_id'] ) ), 0, 60 ), $obj['subtype'], $obj['object_id'] );
			case 'term':
				$term = get_term( (int) $obj['object_id'] );
				return sprintf( /* translators: 1: 名稱 2: 分類法 3: 編號 */ __( '分類項目「%1$s」（%2$s #%3$s）', 'ys-mcp' ), $term instanceof \WP_Term ? mb_substr( $term->name, 0, 60 ) : '', $obj['subtype'], $obj['object_id'] );
			case 'user':
				return sprintf( /* translators: %s: 編號 */ __( '使用者 #%s', 'ys-mcp' ), $obj['object_id'] );
		}
		return sprintf( /* translators: %s: 選項頁代稱 */ __( '選項頁 %s', 'ys-mcp' ), $obj['subtype'] );
	}

	/**
	 * 清空的值。
	 *
	 * @param mixed $value 值。
	 */
	private static function is_empty( $value ): bool {
		return null === $value || '' === $value || [] === $value;
	}
}
