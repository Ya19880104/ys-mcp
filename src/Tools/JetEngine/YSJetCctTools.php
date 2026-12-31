<?php
/**
 * JetEngine 工具包：內容類型（CCT）工具——列類型、讀資料、新增／修改、刪除。
 *
 * 一律走 JetEngine 自己的 API：
 * - 查詢：CCT 的 DB 物件（Factory::prepare_query_args、DB::query、DB::count）。
 * - 寫入：Item_Handler::update_item（後台儲存同一條路：欄位過濾、單篇文章同步、create-item／update-item／updated-item hook）。
 * - 刪除：Item_Handler::raw_delete_item（同後台刪除：連對應的單篇文章一起刪，觸發 delete-item hook）。
 * - 權限：Factory::user_has_access()（CCT 設定的 capability，沒設＝manage_options，再過 JetEngine 的 filter）。
 * 樂觀鎖：整列內容的 hash（items-list 回的 hash，建議用）或 cct_modified，至少帶一個；兩個都帶就兩個都要對。
 * 寫後讀回比對，不一致就還原（新增的刪掉、修改的改回原值，再跟寫入前整列比）。
 * 個資欄位預設遮蔽（include_pii 要 manage_options），名稱像秘密的欄位一律遮蔽、不給寫；
 * filter ys_mcp_jetengine_readable_fields 限制的欄位讀不到也不給寫。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Tools\JetEngine;

defined( 'ABSPATH' ) || exit;

/**
 * CCT 工具。
 */
final class YSJetCctTools {

	/** 每頁最多幾筆。 */
	public const PER_PAGE_MAX = 100;

	/** 可以排序的欄位。 */
	public const ORDERBY = [ '_ID', 'cct_created', 'cct_modified' ];

	/** 關鍵字搜尋的欄位類型。 */
	private const SEARCH_TYPES = [ 'text', 'textarea', 'wysiwyg' ];

	/** 錯誤訊息最多列幾個欄位。 */
	private const MAX_ERRORS = 10;

	/* ───────────── 權限 ───────────── */

	/**
	 * jetengine-cct-list：能動任何一個 CCT 就能列（列表只列能動的）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function list_permission( $input = null ) {
		$manager = YSJetEnv::cct_manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}
		if ( '' !== self::slug_of( $input ) ) {
			return self::item_permission( $input );
		}
		$types = YSJetEnv::cct_types();
		if ( [] === $types ) {
			return current_user_can( 'manage_options' ) ? true : self::forbidden_any();
		}
		foreach ( $types as $factory ) {
			if ( true === YSJetEnv::cct_access( $factory ) ) {
				return true;
			}
		}
		return self::forbidden_any();
	}

	/**
	 * 單一 CCT 的工具（讀資料、存、刪）：照 JetEngine 對這個 CCT 的權限。
	 * 找不到的 CCT 交給執行回「找不到」（這裡回錯誤會被當成權限不足）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function item_permission( $input = null ) {
		$manager = YSJetEnv::cct_manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}
		$factory = YSJetEnv::cct( self::slug_of( $input ) );
		if ( is_wp_error( $factory ) ) {
			return true;
		}
		return YSJetEnv::cct_access( $factory );
	}

	/**
	 * 一個 CCT 都不能動。
	 */
	private static function forbidden_any(): \WP_Error {
		return new \WP_Error( 'ys_mcp_jet_forbidden', '綁定的 WordPress 帳號沒有任何 JetEngine 內容類型（CCT）的權限（JetEngine 預設要 manage_options）。' );
	}

	/**
	 * 輸入裡的 CCT 代稱。
	 *
	 * @param mixed $input 輸入。
	 */
	private static function slug_of( $input ): string {
		return is_array( $input ) && isset( $input['cct'] ) && is_string( $input['cct'] ) ? $input['cct'] : '';
	}

	/* ───────────── jetengine-cct-list ───────────── */

	/**
	 * 列出能動的 CCT 與欄位定義。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_types( $input = null ) {
		$manager = YSJetEnv::cct_manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}
		$slug = self::slug_of( $input );
		if ( '' !== $slug ) {
			$factory = YSJetEnv::cct( $slug );
			if ( is_wp_error( $factory ) ) {
				return $factory;
			}
			$access = YSJetEnv::cct_access( $factory );
			if ( is_wp_error( $access ) ) {
				return $access;
			}
			$factories = [ $slug => $factory ];
		} else {
			$factories = YSJetEnv::cct_types();
		}
		$out = [];
		foreach ( $factories as $factory ) {
			if ( true === YSJetEnv::cct_access( $factory ) ) {
				$out[] = self::describe_type( $factory );
			}
		}
		return [
			'content_types' => $out,
			'note'          => '寫入前看 fields 的 type、required、options、input；writable 為 false 的欄位不能用這個工具寫（blocked_reason 或 note 有原因）。pii 為 true 的欄位是個資，jetengine-cct-items-list 預設遮蔽；secret 為 true 的欄位一律遮蔽、不能寫；readable 為 false 的欄位網站不給讀也不給寫。',
		];
	}

	/**
	 * 一個 CCT 的說明。
	 *
	 * @param object $factory JetEngine 的 Factory。
	 * @return array<string, mixed>
	 */
	private static function describe_type( $factory ): array {
		$data   = YSJetFields::data_fields( (array) $factory->fields );
		$access = self::field_access( $factory, $data );
		$fields = [];
		foreach ( $data as $name => $field ) {
			$desc             = YSJetGuard::flag_described( YSJetFields::describe( $field ), $field, true );
			$desc['readable'] = $access[ $name ]['readable'];
			$reason           = self::blocked_reason( $access[ $name ] );
			if ( '' !== $reason ) {
				$desc['writable']       = false;
				$desc['blocked_reason'] = $reason;
			}
			$fields[] = $desc;
		}
		$count = null;
		if ( $factory->db->is_table_exists() ) {
			$count = (int) YSJetEnv::cct_query( $factory, static fn( $db ) => $db->count( [] ) );
		}
		return [
			'slug'       => (string) $factory->get_arg( 'slug' ),
			'name'       => YSJetEnv::cct_name( $factory ),
			'count'      => $count,
			'capability' => (string) $factory->user_cap(),
			'has_single' => (bool) $factory->get_arg( 'has_single' ),
			'statuses'   => array_map( 'strval', array_keys( (array) $factory->get_statuses() ) ),
			'fields'     => $fields,
		];
	}

	/* ───────────── jetengine-cct-items-list ───────────── */

	/**
	 * 讀 CCT 的資料（分頁）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function items( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$factory = YSJetEnv::cct( self::slug_of( $input ) );
		if ( is_wp_error( $factory ) ) {
			return $factory;
		}
		$access = YSJetEnv::cct_access( $factory );
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$show_pii = true === ( $input['include_pii'] ?? false );
		if ( $show_pii && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'ys_mcp_jet_pii_forbidden', 'include_pii 只有網站管理員（manage_options）能用。不帶 include_pii 時個資欄位會遮蔽，其他欄位照常回。' );
		}
		$data     = YSJetFields::data_fields( (array) $factory->fields );
		$fmap     = self::field_access( $factory, $data );
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		$per_page = min( self::PER_PAGE_MAX, max( 1, (int) ( $input['per_page'] ?? 20 ) ) );
		$where    = [];
		$status   = (string) ( $input['status'] ?? 'any' );
		if ( in_array( $status, array_map( 'strval', array_keys( (array) $factory->get_statuses() ) ), true ) ) {
			$where[] = [
				'field'    => 'cct_status',
				'operator' => '=',
				'value'    => $status,
			];
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $input['ids'] ?? [] ) ) ) ) );
		if ( [] !== $ids ) {
			$where[] = [
				'field'    => '_ID',
				'operator' => 'IN',
				'value'    => $ids,
				'type'     => 'integer',
			];
		}
		$args    = [] !== $where ? (array) $factory->prepare_query_args( $where ) : [];
		$keyword = trim( (string) ( $input['search'] ?? '' ) );
		$query   = $args;
		$base    = [
			'cct'      => (string) $factory->get_arg( 'slug' ),
			'name'     => YSJetEnv::cct_name( $factory ),
			'page'     => $page,
			'per_page' => $per_page,
		];
		if ( '' !== $keyword ) {
			// 只搜讀得到的文字欄位；秘密欄位不搜，個資欄位要 include_pii 才搜（免得用搜尋猜出遮蔽的值）。
			$cols = [];
			foreach ( $data as $name => $field ) {
				if ( in_array( (string) ( $field['type'] ?? '' ), self::SEARCH_TYPES, true ) && $fmap[ $name ]['readable'] && ! YSJetGuard::hidden( $field, $show_pii ) ) {
					$cols[] = (string) $name;
				}
			}
			if ( [] === $cols ) {
				// JetEngine 沒給搜尋欄位時會搜整張表，所以這裡直接回空的。
				return $base + [
					'total'    => 0,
					'has_more' => false,
					'items'    => [],
					'note'     => '這個內容類型沒有可以搜尋的文字欄位（個資欄位要帶 include_pii 才搜）。',
				];
			}
			$query['_cct_search'] = [
				'keyword' => $keyword,
				'fields'  => $cols,
			];
		}
		$orderby = (string) ( $input['orderby'] ?? '_ID' );
		$orderby = in_array( $orderby, self::ORDERBY, true ) ? $orderby : '_ID';
		$order   = 'asc' === strtolower( (string) ( $input['order'] ?? 'desc' ) ) ? 'asc' : 'desc';
		$rows    = (array) YSJetEnv::cct_query(
			$factory,
			static fn( $db ) => $db->query(
				$query,
				$per_page + 1,
				( $page - 1 ) * $per_page,
				[
					[
						'orderby' => $orderby,
						'order'   => $order,
					],
				]
			)
		);
		$has_more = count( $rows ) > $per_page;
		$items    = [];
		foreach ( array_slice( $rows, 0, $per_page ) as $row ) {
			$items[] = self::format_item( $factory, is_object( $row ) ? get_object_vars( $row ) : (array) $row, $fmap, $show_pii );
		}
		$total = null;
		if ( '' === $keyword ) {
			$total = (int) YSJetEnv::cct_query( $factory, static fn( $db ) => $db->count( $args ) );
		}
		return $base + [
			'total'    => $total,
			'has_more' => $has_more,
			'items'    => $items,
		];
	}

	/**
	 * 一筆資料給 AI 看的樣子：系統欄位只回 ID 與時間（作者只回 ID）、欄位值（個資、秘密遮蔽，網站限制的欄位不回）、圖片網址、整列 hash。
	 *
	 * @param object                                $factory  JetEngine 的 Factory。
	 * @param array<string, mixed>                  $row      資料庫的一列。
	 * @param array<string, array<string, bool>>    $fmap     self::field_access() 的結果。
	 * @param bool                                  $show_pii 個資回原值。
	 * @return array<string, mixed>
	 */
	private static function format_item( $factory, array $row, array $fmap, bool $show_pii ): array {
		$values = [];
		$media  = [];
		foreach ( YSJetFields::data_fields( (array) $factory->fields ) as $name => $field ) {
			if ( empty( $fmap[ $name ]['readable'] ) ) {
				continue;
			}
			$value = YSJetGuard::mask_value( $field, $row[ $name ] ?? null, $show_pii );
			if ( ! YSJetGuard::hidden( $field, $show_pii ) ) {
				$media = array_merge( $media, YSJetFields::media_refs( $field, $value, (string) $name ) );
				$value = self::out_value( $factory, $field, $value );
			}
			$values[ $name ] = $value;
		}
		$out = [
			'_ID'           => (int) ( $row['_ID'] ?? 0 ),
			'cct_status'    => (string) ( $row['cct_status'] ?? '' ),
			'cct_author_id' => (int) ( $row['cct_author_id'] ?? 0 ),
			'cct_created'   => (string) ( $row['cct_created'] ?? '' ),
			'cct_modified'  => (string) ( $row['cct_modified'] ?? '' ),
		];
		if ( $factory->get_arg( 'has_single' ) ) {
			$out['cct_single_post_id'] = (int) ( $row['cct_single_post_id'] ?? 0 );
		}
		$out['hash']   = self::row_hash( $factory, $row );
		$out['fields'] = $values;
		$out['media']  = $media;
		return $out;
	}

	/**
	 * 整列內容的 hash（樂觀鎖用）：系統欄位與所有資料欄位（含遮蔽、讀不到的），用網站金鑰做 HMAC，
	 * 所以從 hash 猜不出遮蔽的值。cct_modified 是 NULL 的資料也能用。
	 *
	 * @param object               $factory JetEngine 的 Factory。
	 * @param array<string, mixed> $row     資料庫的一列（JetEngine 的 DB::query／get_item 讀出來的樣子）。
	 */
	private static function row_hash( $factory, array $row ): string {
		$cols = array_merge(
			array_values( array_diff( YSJetFields::SERVICE_FIELDS, [ 'cct_slug' ] ) ),
			array_map( 'strval', array_keys( YSJetFields::data_fields( (array) $factory->fields ) ) )
		);
		$canon = [];
		foreach ( $cols as $col ) {
			if ( array_key_exists( $col, $row ) ) {
				$value         = $row[ $col ];
				$canon[ $col ] = null === $value ? null : YSJetFields::canon( $value );
			}
		}
		ksort( $canon, SORT_STRING );
		return wp_hash( 'ys-mcp-jet-cct|' . (string) $factory->get_arg( 'slug' ) . '|' . (string) wp_json_encode( $canon ), 'nonce' );
	}

	/**
	 * 每個資料欄位的讀寫限制。
	 *
	 * @param object                              $factory JetEngine 的 Factory。
	 * @param array<string, array<string, mixed>> $data    資料欄位。
	 * @return array<string, array{readable: bool, secret: bool, pii: bool}>
	 */
	private static function field_access( $factory, array $data ): array {
		$names    = array_map( 'strval', array_keys( $data ) );
		$readable = array_flip( YSJetGuard::readable_names( 'cct', (string) $factory->get_arg( 'slug' ), $names ) );
		$out      = [];
		foreach ( $data as $name => $field ) {
			$out[ (string) $name ] = [
				'readable' => isset( $readable[ (string) $name ] ),
				'secret'   => YSJetGuard::has_secret( $field ),
				'pii'      => YSJetGuard::is_pii_field( $field ),
			];
		}
		return $out;
	}

	/**
	 * 欄位不給寫的原因（秘密、網站限制讀取）；可以寫回空字串。
	 *
	 * @param array{readable: bool, secret: bool, pii: bool} $access 欄位的讀寫限制。
	 */
	private static function blocked_reason( array $access ): string {
		if ( ! $access['readable'] ) {
			return '網站限制 AI 讀這個欄位（filter ys_mcp_jetengine_readable_fields），讀不到的欄位也不能寫。';
		}
		if ( $access['secret'] ) {
			return '欄位名稱像密碼、金鑰或權杖（秘密欄位）：讀取時遮蔽，不能用這個工具寫，請到 JetEngine 後台改。';
		}
		return '';
	}

	/**
	 * 給 AI 看的值：存成 timestamp 的日期轉回寫入時的格式（同 JetEngine 後台編輯畫面）。
	 *
	 * @param object               $factory JetEngine 的 Factory。
	 * @param array<string, mixed> $field   欄位。
	 * @param mixed                $value   存的值。
	 * @return mixed
	 */
	private static function out_value( $factory, array $field, $value ) {
		if ( in_array( (string) ( $field['type'] ?? '' ), [ 'date', 'datetime', 'datetime-local' ], true ) && YSJetFields::truthy( $field['is_timestamp'] ?? false ) && is_numeric( $value ) ) {
			return $factory->maybe_from_timestamp( $value, $field );
		}
		return $value;
	}

	/* ───────────── jetengine-cct-item-save ───────────── */

	/**
	 * 寫入計畫（驗證、樂觀鎖、轉成 JetEngine 的送出格式、算出預期存的值）。ys_validate、ys_preview、執行共用，只讀。
	 *
	 * @param mixed $input      輸入。
	 * @param bool  $check_lock 要不要檢查樂觀鎖（風險判斷只看內容，不看鎖）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function plan_save( $input, bool $check_lock = true ) {
		$input   = is_array( $input ) ? $input : [];
		$factory = YSJetEnv::cct( self::slug_of( $input ) );
		if ( is_wp_error( $factory ) ) {
			return $factory;
		}
		$slug  = (string) $factory->get_arg( 'slug' );
		$data  = YSJetFields::data_fields( (array) $factory->fields );
		$fmap  = self::field_access( $factory, $data );
		$given = $input['fields'] ?? [];
		if ( is_object( $given ) ) {
			$given = get_object_vars( $given );
		}
		if ( ! is_array( $given ) ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_fields', 'fields 要是物件（欄位名 => 值）。' );
		}
		$item_id = (int) ( $input['item_id'] ?? 0 );
		$before  = null;
		if ( $item_id > 0 ) {
			$before = YSJetEnv::cct_item( $factory, $item_id );
			if ( null === $before ) {
				return self::not_found( $factory, $item_id );
			}
			$lock = $check_lock ? self::lock_check( $factory, $before, $input ) : true;
			if ( is_wp_error( $lock ) ) {
				return $lock;
			}
		}
		$statuses = array_map( 'strval', array_keys( (array) $factory->get_statuses() ) );
		if ( isset( $input['status'] ) ) {
			$status = (string) $input['status'];
			if ( ! in_array( $status, $statuses, true ) ) {
				return new \WP_Error( 'ys_mcp_jet_invalid_status', sprintf( 'status 只能是 %s。', implode( '、', $statuses ) ) );
			}
		} else {
			$status = null !== $before ? (string) $before['cct_status'] : 'publish';
			// 跟 JetEngine 存的時候一樣：不認得的狀態存成 publish。
			$status = in_array( $status, $statuses, true ) ? $status : 'publish';
		}
		if ( [] === $given && ( null === $before || ! isset( $input['status'] ) ) ) {
			return new \WP_Error(
				'ys_mcp_jet_no_fields',
				null === $before
					? '新增要在 fields 給欄位值（欄位定義看 ys-mcp/jetengine-cct-list）。'
					: '沒有要改的東西：fields 給要改的欄位，或給 status。'
			);
		}
		$errors = [];
		$codes  = [];
		$submit = [];
		// wysiwyg 交給 YSHtmlGuard、其他字串欄位交給 YSShortcodeGuard，跟這筆目前存的值比（新增時沒有舊值）。
		YSJetFields::html_begin( $data, null !== $before ? $before : [] );
		foreach ( $given as $name => $value ) {
			$name = (string) $name;
			if ( in_array( $name, YSJetFields::SERVICE_FIELDS, true ) ) {
				$errors[] = sprintf( '「%s」是系統欄位，不能用 fields 寫（狀態用 status 參數）。', $name );
				continue;
			}
			if ( ! isset( $data[ $name ] ) ) {
				$errors[] = sprintf( '「%s」不是內容類型「%s」的欄位。可用：%s', YSJetFields::cut( $name, 60 ), $slug, implode( '、', array_keys( array_filter( $fmap, static fn( $a ) => $a['readable'] ) ) ) );
				continue;
			}
			$reason = self::blocked_reason( $fmap[ $name ] );
			if ( '' !== $reason ) {
				$errors[] = sprintf( '「%s」不能寫：%s', $name, $reason );
				continue;
			}
			$prepared = YSJetFields::prepare( $data[ $name ], $value, $name );
			if ( is_wp_error( $prepared ) ) {
				$errors[] = $prepared->get_error_message();
				$codes[]  = $prepared->get_error_code();
				continue;
			}
			$submit[ $name ] = $prepared;
		}
		if ( null === $before ) {
			// 新增：沒給的欄位存空值（必填的會被擋），跟後台空白表單按儲存一樣。
			foreach ( $data as $name => $field ) {
				if ( array_key_exists( $name, $given ) || ! YSJetFields::writable( $field ) || '' !== self::blocked_reason( $fmap[ $name ] ) ) {
					continue;
				}
				$prepared = YSJetFields::prepare( $field, null, $name );
				if ( is_wp_error( $prepared ) ) {
					$errors[] = $prepared->get_error_message();
					$codes[]  = $prepared->get_error_code();
					continue;
				}
				$submit[ $name ] = $prepared;
			}
		}
		if ( [] !== $errors ) {
			return self::field_errors( $errors, $codes );
		}
		$formatted = (array) $factory->get_formatted_fields();
		$handler   = $factory->get_item_handler();
		$expected  = [];
		foreach ( $submit as $name => $prepared ) {
			$def               = is_array( $formatted[ $name ] ?? null ) ? $formatted[ $name ] : $data[ $name ];
			$value             = $handler->sanitize_field_value( $prepared, $def );
			$expected[ $name ] = apply_filters( 'jet-engine/custom-content-types/update-item/sanitize-field-value', $value, $name, $def );
		}
		return [
			'factory'  => $factory,
			'slug'     => $slug,
			'name'     => YSJetEnv::cct_name( $factory ),
			'fields'   => $data,
			'access'   => $fmap,
			'item_id'  => $item_id,
			'before'   => $before,
			'submit'   => $submit,
			'expected' => $expected,
			'status'   => $status,
			'warnings' => YSJetFields::html_warnings(),
		];
	}

	/**
	 * ys_validate：存之前（開核准單前、核准後重送時）的檢查。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_save( $input ) {
		$plan = self::plan_save( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * ys_preview：每個欄位前 → 後。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_save( $input ) {
		$plan = self::plan_save( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$factory  = $plan['factory'];
		$create   = null === $plan['before'];
		$rows     = [];
		$warnings = $plan['warnings'];
		if ( $create ) {
			$rows[] = YSJetPreview::row( __( '狀態', 'ys-mcp' ), $plan['status'] );
		} elseif ( $plan['status'] !== (string) $plan['before']['cct_status'] ) {
			$rows[] = YSJetPreview::row( __( '狀態', 'ys-mcp' ), (string) $plan['before']['cct_status'] . ' → ' . $plan['status'], 'warning' );
		}
		$entries = [];
		foreach ( $plan['expected'] as $name => $value ) {
			$field = $plan['fields'][ $name ];
			$new   = self::out_value( $factory, $field, $value );
			$old   = $create ? null : self::out_value( $factory, $field, $plan['before'][ $name ] ?? null );
			if ( ! $create && ! YSJetFields::same( $old, $new ) ) {
				// 個資的原值不放進預覽（預覽也會回給 AI）。
				$old = YSJetGuard::mask_value( $field, $old, false );
			}
			$entries[] = [
				'field'  => $field,
				'before' => $old,
				'after'  => $new,
			];
		}
		$rows = array_merge( $rows, YSJetPreview::fields_rows( $entries, $create, $warnings ) );
		if ( $factory->get_arg( 'has_single' ) ) {
			$warnings[] = __( '這個內容類型有對應的單篇文章，JetEngine 會一起新增或更新那篇文章。', 'ys-mcp' );
		}
		$summary = $create
			? sprintf( /* translators: 1: 內容類型名稱 2: 代稱 */ __( '新增內容類型「%1$s」（%2$s）的一筆資料', 'ys-mcp' ), $plan['name'], $plan['slug'] )
			: sprintf( /* translators: 1: 內容類型名稱 2: 代稱 3: 資料 ID 4: 幾個欄位 */ __( '修改內容類型「%1$s」（%2$s）第 #%3$d 筆：%4$d 個欄位', 'ys-mcp' ), $plan['name'], $plan['slug'], $plan['item_id'], count( $plan['expected'] ) );
		return YSJetPreview::build( $summary, $rows, $warnings );
	}

	/**
	 * 執行：交給 JetEngine 的 Item_Handler::update_item，讀回比對。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function save( $input = null ) {
		$plan = self::plan_save( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$factory = $plan['factory'];
		$handler = $factory->get_item_handler();
		$itemarr = $plan['submit'];
		$create  = null === $plan['before'];
		if ( ! $create ) {
			$itemarr['_ID'] = $plan['item_id'];
		}
		$itemarr['cct_status'] = $plan['status'];
		// 1.4.0 複審 D1：有對應單篇文章的類型，JetEngine 存檔時把欄位寫進那篇的標題、內容（wp_insert_post／wp_update_post，經過 kses）：
		// 寫入前記下那篇的整列快照，存完一起讀回再檢查。
		$single      = (bool) $factory->get_arg( 'has_single' );
		$single_id   = $single && ! $create ? (int) ( $plan['before']['cct_single_post_id'] ?? 0 ) : 0;
		$single_snap = $single_id > 0 ? \YangSheep\MCP\Tools\Core\YSPostRollback::snapshot( $single_id ) : null;
		$result      = YSJetEnv::cct_query( $factory, static fn() => $handler->update_item( $itemarr ) );
		if ( is_wp_error( $result ) ) {
			return new \WP_Error( 'ys_mcp_jet_save_failed', 'JetEngine 沒有存成功：' . YSJetFields::cut( $result->get_error_message(), 300 ) );
		}
		$id = is_numeric( $result ) ? (int) $result : 0;
		if ( $id <= 0 ) {
			return new \WP_Error( 'ys_mcp_jet_save_failed', 'JetEngine 沒有存成功（沒有回傳資料 ID），沒有寫入。' );
		}
		$after = YSJetEnv::cct_item( $factory, $id );
		if ( null === $after || in_array( 'publish', [ (string) ( $after['cct_status'] ?? '' ), (string) ( $plan['before']['cct_status'] ?? '' ) ], true ) ) {
			\YangSheep\MCP\Tools\YSCachePurger::on_plugin_table( sprintf( /* translators: %s: 代稱 */ __( 'JetEngine 內容類型 %s', 'ys-mcp' ), $plan['slug'] ) ); // 1.4.7：草稿不清。
		}
		$bad   = null === $after ? [ '整筆讀不到' ] : self::mismatches( $plan, $after );
		if ( [] !== $bad ) {
			$undo = self::undo( $plan, $id, $after );
			return new \WP_Error(
				'ys_mcp_jet_readback_mismatch',
				sprintf( '存完讀回的值跟預期不一樣（%s），可能有別的外掛在儲存時改了資料。%s', implode( '、', $bad ), $undo )
			);
		}
		// 1.4.0 複審 D：實際存下的整筆（JetEngine 存檔會把所有欄位重跑一次清理，item-to-update 也可能改）再檢查一次會讀資料的短代碼；
		// 基準是寫入前的那筆與送出的欄位。有新的就跟讀回不一致一樣還原。
		$recheck = \YangSheep\MCP\Security\YSShortcodeGuard::recheck_stored( $after, $plan['before'], $plan['submit'], sprintf( '內容類型「%s」的資料', $plan['slug'] ) );
		if ( null !== $recheck ) {
			$undo = self::undo( $plan, $id, $after );
			return \YangSheep\MCP\Security\YSShortcodeGuard::with_outcome( $recheck, $undo );
		}
		$recheck = $single ? self::recheck_single( $plan, $after, $single_id, $single_snap ) : null;
		if ( null !== $recheck ) {
			return $recheck;
		}
		return [
			'action' => $create ? 'created' : 'updated',
			'cct'    => $plan['slug'],
			'item'   => self::format_item( $factory, $after, $plan['access'], false ),
			'note'   => '這是存完讀回的值（個資遮蔽）。JetEngine 存的時候會把這筆所有欄位（包括這次沒送的）都重跑一次過濾，跟後台按儲存一樣，所以沒送的欄位存的格式可能跟原本略有不同（例：空的勾選框）。下次修改帶 item.hash 當 expected_hash。',
		];
	}

	/**
	 * ys_risk_when（存）：修改時原本有值的欄位被清空、repeater 項目變少或某項子欄位被清空 → 破壞性（一定要核准、只有管理員能核准）。
	 * 只看內容不看樂觀鎖；輸入不合格回 null（交給驗證擋）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function risk_when_save( $input ): ?string {
		$plan = self::plan_save( $input, false );
		if ( is_wp_error( $plan ) || null === $plan['before'] ) {
			return null;
		}
		foreach ( $plan['expected'] as $name => $value ) {
			$field  = $plan['fields'][ $name ];
			$before = $plan['before'][ $name ] ?? null;
			if ( ! self::stored_same( $field, $value, $before ) && YSJetGuard::loses_data( $field, $before, $value ) ) {
				return 'destructive';
			}
		}
		return null;
	}

	/**
	 * 讀回比對：預期存的值與狀態。
	 *
	 * @param array<string, mixed> $plan  計畫。
	 * @param array<string, mixed> $after 讀回的一列。
	 * @return array<int, string> 不一致的欄位名。
	 */
	private static function mismatches( array $plan, array $after ): array {
		$bad = [];
		foreach ( $plan['expected'] as $name => $value ) {
			if ( ! array_key_exists( $name, $after ) || ! self::stored_same( $plan['fields'][ $name ], $value, $after[ $name ] ) ) {
				$bad[] = $name;
			}
		}
		if ( (string) ( $after['cct_status'] ?? '' ) !== $plan['status'] ) {
			$bad[] = 'cct_status';
		}
		return $bad;
	}

	/**
	 * 存進資料庫後算不算一樣：數字欄位（JetEngine 開成 BIGINT／DECIMAL 的）比數值，空值可能讀回 0 或 NULL。
	 *
	 * @param array<string, mixed> $field    欄位。
	 * @param mixed                $expected 預期。
	 * @param mixed                $actual   讀回。
	 */
	private static function stored_same( array $field, $expected, $actual ): bool {
		if ( self::numeric_column( $field ) ) {
			if ( YSJetFields::is_empty( $expected ) ) {
				return YSJetFields::is_empty( $actual ) || '0' === (string) $actual;
			}
			if ( is_numeric( $expected ) && is_numeric( $actual ) ) {
				return abs( (float) $expected - (float) $actual ) < 0.000001;
			}
		}
		return YSJetFields::same( $expected, $actual );
	}

	/**
	 * JetEngine 把這個欄位開成數字欄（同 Data::get_sql_columns_from_fields）。
	 *
	 * @param array<string, mixed> $field 欄位。
	 */
	private static function numeric_column( array $field ): bool {
		$type = (string) ( $field['type'] ?? '' );
		if ( 'number' === $type ) {
			return true;
		}
		if ( in_array( $type, [ 'date', 'time', 'datetime', 'datetime-local' ], true ) ) {
			return YSJetFields::truthy( $field['is_timestamp'] ?? false );
		}
		return 'media' === $type && 'id' === YSJetFields::value_format( $field );
	}

	/**
	 * 1.4.0 複審 D1：對應的單篇文章（JetEngine 存檔時把標題欄位、內容欄位寫進去）存完讀回再檢查會讀資料的短代碼。
	 * 基準：寫入前那篇的值、這筆存下的對應欄位與送出的欄位。不過：先把那篇照寫入前的整列快照換回（YSPostRollback），
	 * 再照讀回不一致的方式還原這筆（新增的連那篇一起刪掉；修改的改回原值，JetEngine 會再同步那篇）；那篇是這次新建的、還在就刪掉。
	 *
	 * @param array<string, mixed>      $plan  計畫。
	 * @param array<string, mixed>      $after 存完讀回的這筆。
	 * @param int                       $was   寫入前對應的文章 ID（沒有 0）。
	 * @param array<string, mixed>|null $snap  寫入前那篇的快照。
	 */
	private static function recheck_single( array $plan, array $after, int $was, ?array $snap ): ?\WP_Error {
		$factory = $plan['factory'];
		$post_id = (int) ( $after['cct_single_post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return null;
		}
		$snap     = $post_id === $was ? $snap : null;
		$intended = [];
		foreach ( [ 'post_title' => 'related_post_type_title', 'post_content' => 'related_post_type_content' ] as $col => $arg ) {
			$field = (string) $factory->get_arg( $arg );
			if ( '' !== $field ) {
				$intended[ $col ] = is_scalar( $after[ $field ] ?? null ) ? (string) $after[ $field ] : '';
			}
		}
		$label = sprintf( '內容類型「%s」對應的單篇文章 #%d', $plan['slug'], $post_id );
		$text  = null;
		$error = \YangSheep\MCP\Tools\Core\YSPostRollback::find( $post_id, $snap, $intended, $label, $plan['submit'], $text );
		if ( null === $error ) {
			return null;
		}
		// 先換回那篇（條件寫入要比對這次存的內容；刪修訂版本也認這次存的內容），再還原這筆（JetEngine 改回原值時會再同步那篇，同步的是原值）。
		$undo = null !== $snap ? \YangSheep\MCP\Tools\Core\YSPostRollback::undo( $post_id, $snap, $text ) : '';
		$undo .= self::undo( $plan, (int) ( $after['_ID'] ?? 0 ), $after );
		if ( null === $snap && get_post( $post_id ) instanceof \WP_Post ) {
			$undo .= \YangSheep\MCP\Tools\Core\YSPostRollback::undo( $post_id, null, null );
		} elseif ( null === $snap ) {
			$undo .= sprintf( '對應的單篇文章 #%d 已一起刪除。', $post_id );
		}
		return \YangSheep\MCP\Security\YSShortcodeGuard::with_outcome( $error, $undo );
	}

	/**
	 * 讀回不一致時還原：新增的刪掉（Item_Handler::raw_delete_item），修改的用 JetEngine 改回原值。
	 *
	 * @param array<string, mixed>      $plan   計畫。
	 * @param int                       $id     資料 ID。
	 * @param array<string, mixed>|null $expect 存完讀回的那筆（修改時：資料表裡還是這份才改回；null＝不比）。
	 * @return string 給 AI 的說明。
	 */
	private static function undo( array $plan, int $id, ?array $expect = null ): string {
		$factory = $plan['factory'];
		$handler = $factory->get_item_handler();
		// 1.4.0 複審 D2 L4：修改的先讀再寫：資料表裡這筆跟存完讀回的不一樣（存完之後又被改過）就不蓋。
		if ( null !== $plan['before'] && null !== $expect ) {
			$now = YSJetEnv::cct_item( $factory, $id );
			foreach ( array_merge( array_keys( $plan['fields'] ), [ 'cct_status' ] ) as $name ) {
				if ( ! is_array( $now ) || ( $now[ $name ] ?? null ) !== ( $expect[ $name ] ?? null ) ) {
					return sprintf( '沒有改回：第 #%d 筆存完之後又被改過（可能有人同時在改），為了不蓋掉別人的修改沒有動，請立刻重讀確認，必要時到 JetEngine 後台處理。', $id );
				}
			}
		}
		if ( null === $plan['before'] ) {
			YSJetEnv::cct_query(
				$factory,
				static function () use ( $handler, $id ) {
					$handler->raw_delete_item( $id );
				}
			);
			return null === YSJetEnv::cct_item( $factory, $id )
				? '剛新增的那筆已刪掉，沒有留下資料。'
				: sprintf( '剛新增的第 #%d 筆刪不掉，請到 JetEngine 後台檢查。', $id );
		}
		$restore = [
			'_ID'        => $id,
			'cct_status' => (string) $plan['before']['cct_status'],
		];
		// 整列改回寫入前的值（沒送的欄位也帶，免得儲存時被別的外掛改到的沒還原）。
		foreach ( array_keys( $plan['fields'] ) as $name ) {
			if ( array_key_exists( $name, $plan['before'] ) ) {
				$restore[ $name ] = $plan['before'][ $name ];
			}
		}
		$result = YSJetEnv::cct_query( $factory, static fn() => $handler->update_item( $restore ) );
		$now    = YSJetEnv::cct_item( $factory, $id );
		$ok     = ! is_wp_error( $result ) && is_array( $now ) && self::row_restored( $plan, $now );
		return $ok
			? '已改回寫入前的值。'
			: sprintf( '改回原值也沒有成功，請到 JetEngine 後台檢查第 #%d 筆。', $id );
	}

	/**
	 * 還原後跟寫入前的整列快照比（寬鬆）：狀態一樣；每個資料欄位跟原值一樣、都是空值，
	 * 或等於 JetEngine 對原值重跑過濾的結果（update_item 會重跑沒送的欄位，例：空的勾選框）。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @param array<string, mixed> $now  還原後讀回的一列。
	 */
	private static function row_restored( array $plan, array $now ): bool {
		if ( (string) ( $now['cct_status'] ?? '' ) !== (string) $plan['before']['cct_status'] ) {
			return false;
		}
		$factory   = $plan['factory'];
		$handler   = $factory->get_item_handler();
		$formatted = (array) $factory->get_formatted_fields();
		foreach ( $plan['fields'] as $name => $field ) {
			$before = $plan['before'][ $name ] ?? null;
			$actual = $now[ $name ] ?? null;
			if ( self::loose_same( $field, $before, $actual ) ) {
				continue;
			}
			$def        = is_array( $formatted[ $name ] ?? null ) ? $formatted[ $name ] : $field;
			$refiltered = apply_filters( 'jet-engine/custom-content-types/update-item/sanitize-field-value', $handler->sanitize_field_value( $before, $def ), $name, $def );
			if ( ! self::loose_same( $field, $refiltered, $actual ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 寬鬆比對：存起來一樣，或兩邊都是空值。
	 *
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $a     值。
	 * @param mixed                $b     值。
	 */
	private static function loose_same( array $field, $a, $b ): bool {
		return self::stored_same( $field, $a, $b ) || ( YSJetFields::is_empty( $a ) && YSJetFields::is_empty( $b ) );
	}

	/* ───────────── jetengine-cct-item-delete ───────────── */

	/**
	 * 刪除計畫：資料要在、樂觀鎖要對。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function plan_delete( $input ) {
		$input   = is_array( $input ) ? $input : [];
		$factory = YSJetEnv::cct( self::slug_of( $input ) );
		if ( is_wp_error( $factory ) ) {
			return $factory;
		}
		$item_id = (int) ( $input['item_id'] ?? 0 );
		$before  = YSJetEnv::cct_item( $factory, $item_id );
		if ( null === $before ) {
			return self::not_found( $factory, $item_id );
		}
		$lock = self::lock_check( $factory, $before, $input );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$data = YSJetFields::data_fields( (array) $factory->fields );
		return [
			'factory' => $factory,
			'slug'    => (string) $factory->get_arg( 'slug' ),
			'name'    => YSJetEnv::cct_name( $factory ),
			'fields'  => $data,
			'access'  => self::field_access( $factory, $data ),
			'item_id' => $item_id,
			'before'  => $before,
		];
	}

	/**
	 * ys_validate（刪除）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_delete( $input ) {
		$plan = self::plan_delete( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * ys_preview（刪除）：列出要刪的內容。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_delete( $input ) {
		$plan = self::plan_delete( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$factory = $plan['factory'];
		$rows    = [ YSJetPreview::row( __( '狀態', 'ys-mcp' ), (string) $plan['before']['cct_status'] ) ];
		foreach ( $plan['fields'] as $name => $field ) {
			if ( empty( $plan['access'][ $name ]['readable'] ) ) {
				continue;
			}
			// 個資、秘密不放進預覽（預覽也會回給 AI）。
			$value  = YSJetGuard::mask_value( $field, $plan['before'][ $name ] ?? null, false );
			$rows[] = YSJetPreview::row(
				sprintf( /* translators: 1: 欄位標題 2: 欄位名 */ __( '%1$s（%2$s）', 'ys-mcp' ), YSJetFields::title( $field ), $name ),
				YSJetGuard::hidden( $field, false ) ? (string) ( is_scalar( $value ) ? $value : '' ) : YSJetFields::display( $field, self::out_value( $factory, $field, $value ) )
			);
		}
		$warnings = [ __( '刪除後不能復原。', 'ys-mcp' ) ];
		if ( $factory->get_arg( 'has_single' ) && ! empty( $plan['before']['cct_single_post_id'] ) ) {
			$warnings[] = sprintf( /* translators: %d: 文章 ID */ __( '對應的單篇文章 #%d 也會一起刪除。', 'ys-mcp' ), (int) $plan['before']['cct_single_post_id'] );
		}
		return YSJetPreview::build(
			sprintf( /* translators: 1: 內容類型名稱 2: 代稱 3: 資料 ID */ __( '刪除內容類型「%1$s」（%2$s）第 #%3$d 筆（不能復原）', 'ys-mcp' ), $plan['name'], $plan['slug'], $plan['item_id'] ),
			$rows,
			$warnings
		);
	}

	/**
	 * 執行刪除：交給 JetEngine 的 Item_Handler::raw_delete_item，讀回確認沒了。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$plan = self::plan_delete( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$factory = $plan['factory'];
		$handler = $factory->get_item_handler();
		$id      = (int) $plan['item_id'];
		YSJetEnv::cct_query(
			$factory,
			static function () use ( $handler, $id ) {
				$handler->raw_delete_item( $id );
			}
		);
		if ( 'publish' === (string) ( $plan['before']['cct_status'] ?? '' ) ) {
			\YangSheep\MCP\Tools\YSCachePurger::on_plugin_table( sprintf( /* translators: %s: 代稱 */ __( 'JetEngine 內容類型 %s', 'ys-mcp' ), $plan['slug'] ) ); // 1.4.7
		}
		if ( null !== YSJetEnv::cct_item( $factory, $id ) ) {
			return new \WP_Error( 'ys_mcp_jet_delete_failed', sprintf( 'JetEngine 沒有刪掉第 #%d 筆（讀回還在）。', $id ) );
		}
		return [
			'deleted'      => true,
			'cct'          => $plan['slug'],
			'item_id'      => $id,
			'deleted_item' => self::format_item( $factory, $plan['before'], $plan['access'], false ),
		];
	}

	/* ───────────── 共用 ───────────── */

	/**
	 * 樂觀鎖：expected_hash（整列內容的 hash，建議）或 expected_modified（cct_modified）至少帶一個；
	 * 兩個都帶就兩個都要對。cct_modified 是 NULL 的資料只能用 expected_hash。
	 *
	 * @param object               $factory JetEngine 的 Factory。
	 * @param array<string, mixed> $before  目前的一列。
	 * @param array<string, mixed> $input   輸入。
	 * @return true|\WP_Error
	 */
	private static function lock_check( $factory, array $before, array $input ) {
		$hash     = strtolower( trim( (string) ( $input['expected_hash'] ?? '' ) ) );
		$modified = trim( (string) ( $input['expected_modified'] ?? '' ) );
		if ( '' === $hash && '' === $modified ) {
			return new \WP_Error( 'ys_mcp_jet_expected_modified_required', '修改或刪除要帶樂觀鎖：先用 ys-mcp/jetengine-cct-items-list 讀這筆，把它的 hash 原樣帶成 expected_hash（建議；也可以帶 cct_modified 當 expected_modified）。' );
		}
		$stale = '這筆資料在你讀取之後被改過（%s），沒有寫入。請用 ys-mcp/jetengine-cct-items-list 重讀後再送。';
		if ( '' !== $hash && ! hash_equals( self::row_hash( $factory, $before ), $hash ) ) {
			return new \WP_Error( 'ys_mcp_jet_stale', sprintf( $stale, 'expected_hash 跟目前內容的 hash 不一樣' ) );
		}
		if ( '' !== $modified ) {
			$current = (string) ( $before['cct_modified'] ?? '' );
			if ( $modified !== $current ) {
				return new \WP_Error( 'ys_mcp_jet_stale', sprintf( $stale, sprintf( '目前 cct_modified 是 %s，你給的是 %s', '' === $current ? '（空）' : $current, $modified ) ) );
			}
		}
		return true;
	}

	/**
	 * 找不到資料。
	 *
	 * @param object $factory JetEngine 的 Factory。
	 * @param int    $id      資料 ID。
	 */
	private static function not_found( $factory, int $id ): \WP_Error {
		return new \WP_Error( 'ys_mcp_jet_item_not_found', sprintf( '內容類型「%s」找不到第 #%d 筆資料（可能已刪除）。用 ys-mcp/jetengine-cct-items-list 查。', YSJetEnv::cct_name( $factory ), $id ) );
	}

	/**
	 * 欄位驗證錯誤（一次列出，最多 10 個）。
	 *
	 * @param array<int, string> $errors 錯誤訊息。
	 * @param array<int, string> $codes  各個錯誤的錯誤碼（有短代碼的就用 ys_mcp_data_shortcode）。
	 */
	public static function field_errors( array $errors, array $codes = [] ): \WP_Error {
		$shown = array_slice( $errors, 0, self::MAX_ERRORS );
		$more  = count( $errors ) - count( $shown );
		return new \WP_Error(
			// 1.4.0 第五次審查 F1：有會讀資料的短代碼時用它的錯誤碼（跟其他寫入工具一樣，不能核准）。
			in_array( \YangSheep\MCP\Security\YSShortcodeGuard::CODE, $codes, true ) ? \YangSheep\MCP\Security\YSShortcodeGuard::CODE : 'ys_mcp_jet_invalid_fields',
			sprintf( '有 %d 個欄位不合格，沒有寫入：', count( $errors ) ) . "\n" . implode( "\n", $shown ) . ( $more > 0 ? "\n" . sprintf( '…另有 %d 個。', $more ) : '' )
		);
	}
}
