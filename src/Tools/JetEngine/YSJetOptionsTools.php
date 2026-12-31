<?php
/**
 * JetEngine 工具包：選項頁（Options Page）工具——列選項頁、讀值、修改。
 *
 * 一律走 JetEngine 自己的 API：
 * - 讀：Jet_Engine_Options_Page_Factory::get()（同前台與後台讀值的路）。
 * - 寫：Jet_Engine_Options_Page_Factory::update_options()（後台儲存同一條路：每個欄位的 sanitize callback、
 *   default／separate 兩種儲存方式、jet-engine/options-pages/updated hook）。
 * - 權限：選項頁設定的 capability（JetEngine 註冊選單與儲存時用的同一個）。
 * 樂觀鎖用目前值的 hash（網站金鑰 HMAC）；寫後讀回比對，不一致就把原本的 option 原樣放回。
 * 欄位存放的 option 受 YS MCP 的 option 保護（網站核心、WooCommerce、ys_…）或名稱像秘密的，不給寫；
 * 名稱像秘密的欄位讀取時遮蔽；filter ys_mcp_jetengine_readable_fields 限制的欄位讀不到也不給寫。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Tools\JetEngine;

defined( 'ABSPATH' ) || exit;

/**
 * 選項頁工具。
 */
final class YSJetOptionsTools {

	/** option 不存在的記號。 */
	private const NONE = '__ys_mcp_jet_none__';

	/* ───────────── 權限 ───────────── */

	/**
	 * jetengine-options-pages-list：能動任何一個選項頁就能列（列表只列能動的）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function pages_permission( $input = null ) {
		$component = YSJetEnv::options_component();
		if ( is_wp_error( $component ) ) {
			return $component;
		}
		$pages = YSJetEnv::options_pages();
		if ( [] === $pages ) {
			return current_user_can( 'manage_options' ) ? true : self::forbidden_any();
		}
		foreach ( $pages as $page ) {
			if ( true === YSJetEnv::options_access( $page ) ) {
				return true;
			}
		}
		return self::forbidden_any();
	}

	/**
	 * 單一選項頁（讀、改）：照這個選項頁的 capability。找不到的交給執行回「找不到」。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function page_permission( $input = null ) {
		$component = YSJetEnv::options_component();
		if ( is_wp_error( $component ) ) {
			return $component;
		}
		$page = YSJetEnv::options_page( self::slug_of( $input ) );
		if ( is_wp_error( $page ) ) {
			return true;
		}
		return YSJetEnv::options_access( $page );
	}

	/**
	 * 一個選項頁都不能動。
	 */
	private static function forbidden_any(): \WP_Error {
		return new \WP_Error( 'ys_mcp_jet_forbidden', '綁定的 WordPress 帳號沒有任何 JetEngine 選項頁的權限（選項頁設定的能力，預設 manage_options）。' );
	}

	/**
	 * 輸入裡的選項頁代稱。
	 *
	 * @param mixed $input 輸入。
	 */
	private static function slug_of( $input ): string {
		return is_array( $input ) && isset( $input['page'] ) && is_string( $input['page'] ) ? $input['page'] : '';
	}

	/* ───────────── jetengine-options-pages-list ───────────── */

	/**
	 * 列出能動的選項頁與欄位定義。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function pages_list( $input = null ) {
		$component = YSJetEnv::options_component();
		if ( is_wp_error( $component ) ) {
			return $component;
		}
		$out = [];
		foreach ( YSJetEnv::options_pages() as $page ) {
			if ( true === YSJetEnv::options_access( $page ) ) {
				$out[] = self::describe_page( $page );
			}
		}
		return [
			'pages' => $out,
			'note'  => '讀值用 ys-mcp/jetengine-options-get（會回修改要帶的 hash）；寫入前看 fields 的 type、options、input。writable 為 false 的欄位不能用這個工具寫（blocked_reason 或 note 有原因：存放的 option 受保護、名稱像秘密、網站限制讀取）；secret 為 true 的欄位讀取時遮蔽。',
		];
	}

	/**
	 * 一個選項頁的說明。
	 *
	 * @param object $page 選項頁。
	 * @return array<string, mixed>
	 */
	private static function describe_page( $page ): array {
		$fields  = YSJetFields::data_fields( (array) $page->meta_box );
		$storage = self::storage( $page );
		$names   = [ (string) $page->slug ];
		if ( 'separate' === $storage ) {
			$names = [];
			foreach ( array_keys( $fields ) as $name ) {
				$names[] = (string) $page->get_separate_option_name( $name );
			}
		}
		$access    = self::field_access( $page, $fields );
		$described = [];
		foreach ( $fields as $name => $field ) {
			$desc             = YSJetGuard::flag_described( YSJetFields::describe( $field ), $field, false );
			$desc['readable'] = $access[ $name ]['readable'];
			if ( '' !== $access[ $name ]['blocked'] ) {
				$desc['writable']       = false;
				$desc['blocked_reason'] = $access[ $name ]['blocked'];
			}
			$described[] = $desc;
		}
		return [
			'slug'         => (string) $page->slug,
			'name'         => YSJetEnv::page_name( $page ),
			'capability'   => YSJetEnv::page_capability( $page ),
			'storage_type' => $storage,
			'option_names' => $names,
			'fields'       => $described,
		];
	}

	/**
	 * 儲存方式：default（整頁存一個 option）或 separate（每個欄位各存一個 option）。
	 *
	 * @param object $page 選項頁。
	 */
	private static function storage( $page ): string {
		return 'separate' === (string) ( $page->storage_type ?? 'default' ) ? 'separate' : 'default';
	}

	/**
	 * 每個欄位的讀寫限制：網站限制讀取、名稱像秘密、存放的 option 受保護。
	 *
	 * @param object                              $page   選項頁。
	 * @param array<string, array<string, mixed>> $fields 資料欄位。
	 * @return array<string, array{readable: bool, secret: bool, blocked: string}> blocked＝不能寫的原因（空字串＝可以寫）。
	 */
	private static function field_access( $page, array $fields ): array {
		$names    = array_map( 'strval', array_keys( $fields ) );
		$readable = array_flip( YSJetGuard::readable_names( 'options', (string) $page->slug, $names ) );
		$options  = self::option_names( $page, $names );
		$out      = [];
		foreach ( $fields as $name => $field ) {
			$name    = (string) $name;
			$secret  = YSJetGuard::has_secret( $field );
			$blocked = '';
			if ( ! isset( $readable[ $name ] ) ) {
				$blocked = '網站限制 AI 讀這個欄位（filter ys_mcp_jetengine_readable_fields），讀不到的欄位也不能寫。';
			} elseif ( $secret ) {
				$blocked = '欄位名稱像密碼、金鑰或權杖（秘密欄位）：讀取時遮蔽，不能用這個工具寫，請到 JetEngine 後台改。';
			} else {
				$blocked = YSJetGuard::option_block_reason( $options[ $name ] );
			}
			$out[ $name ] = [
				'readable' => isset( $readable[ $name ] ),
				'secret'   => $secret,
				'blocked'  => $blocked,
			];
		}
		return $out;
	}

	/* ───────────── jetengine-options-get ───────────── */

	/**
	 * 讀選項頁目前的值。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$page = YSJetEnv::options_page( self::slug_of( $input ) );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$access = YSJetEnv::options_access( $page );
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$fields = YSJetFields::data_fields( (array) $page->meta_box );
		$values = self::current_values( $page, $fields );
		$access = self::field_access( $page, $fields );
		[ $out, $media ] = self::visible( $page, $fields, $values, array_keys( $fields ), $access );
		return [
			'page'         => (string) $page->slug,
			'name'         => YSJetEnv::page_name( $page ),
			'storage_type' => self::storage( $page ),
			'values'       => $out,
			'hash'         => self::hash( $page, $values ),
			'media'        => $media,
		];
	}

	/**
	 * 給 AI 看的值與圖片：網站限制讀取的欄位不回，名稱像秘密的欄位遮蔽（repeater 裡的秘密子欄位也遮）。
	 *
	 * @param object                                     $page   選項頁。
	 * @param array<string, array<string, mixed>>        $fields 資料欄位。
	 * @param array<string, mixed>                       $values 目前的值。
	 * @param array<int, string>                         $names  要回的欄位。
	 * @param array<string, array<string, mixed>>        $access self::field_access() 的結果。
	 * @return array{0: array<string, mixed>, 1: array<int, mixed>}
	 */
	private static function visible( $page, array $fields, array $values, array $names, array $access ): array {
		$out   = [];
		$media = [];
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( ! isset( $fields[ $name ] ) || empty( $access[ $name ]['readable'] ) ) {
				continue;
			}
			$field = $fields[ $name ];
			$value = YSJetGuard::mask_value( $field, $values[ $name ] ?? null, true );
			if ( ! YSJetGuard::hidden( $field, true ) ) {
				$media = array_merge( $media, YSJetFields::media_refs( $field, $value, $name ) );
				$value = self::out_value( $page, $field, $value );
			}
			$out[ $name ] = $value;
		}
		return [ $out, $media ];
	}

	/**
	 * 目前的值（JetEngine 的 get()，先清它的快取，讀到的是資料庫現在的值）。
	 *
	 * @param object                              $page   選項頁。
	 * @param array<string, array<string, mixed>> $fields 資料欄位。
	 * @return array<string, mixed>
	 */
	private static function current_values( $page, array $fields ): array {
		$page->options = null;
		$values        = [];
		foreach ( array_keys( $fields ) as $name ) {
			$values[ $name ] = $page->get( $name, null );
		}
		$page->options = null;
		return $values;
	}

	/**
	 * 樂觀鎖的 hash（目前所有欄位的值，含遮蔽與讀不到的）：用網站金鑰做 HMAC，從 hash 猜不出遮蔽的值。
	 *
	 * @param object               $page   選項頁。
	 * @param array<string, mixed> $values 值。
	 */
	private static function hash( $page, array $values ): string {
		return wp_hash( 'ys-mcp-jet-options|' . (string) $page->slug . '|' . (string) wp_json_encode( YSJetFields::canon( $values ) ), 'nonce' );
	}

	/**
	 * 給 AI 看的值：存成 timestamp 的日期轉回寫入時的格式（同 JetEngine 後台）。
	 *
	 * @param object               $page  選項頁。
	 * @param array<string, mixed> $field 欄位。
	 * @param mixed                $value 存的值。
	 * @return mixed
	 */
	private static function out_value( $page, array $field, $value ) {
		$type = (string) ( $field['type'] ?? '' );
		if ( in_array( $type, [ 'date', 'datetime-local' ], true ) && YSJetFields::truthy( $field['is_timestamp'] ?? false ) && is_numeric( $value ) && (int) $value > 0 ) {
			return $page->get_date( 'date' === $type ? 'Y-m-d' : 'Y-m-d\TH:i', (int) $value );
		}
		return $value;
	}

	/* ───────────── jetengine-options-update ───────────── */

	/**
	 * 寫入計畫（樂觀鎖、驗證、轉成 JetEngine 的送出格式、算出預期存的值）。ys_validate、ys_preview、執行共用，只讀。
	 *
	 * @param mixed $input      輸入。
	 * @param bool  $check_lock 要不要檢查樂觀鎖（風險判斷只看內容，不看鎖）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function plan_update( $input, bool $check_lock = true ) {
		$input = is_array( $input ) ? $input : [];
		$page  = YSJetEnv::options_page( self::slug_of( $input ) );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$fields = YSJetFields::data_fields( (array) $page->meta_box );
		$given  = $input['values'] ?? [];
		if ( is_object( $given ) ) {
			$given = get_object_vars( $given );
		}
		if ( ! is_array( $given ) || [] === $given ) {
			return new \WP_Error( 'ys_mcp_jet_no_fields', 'values 要給要改的欄位（欄位名 => 值）。' );
		}
		$values = self::current_values( $page, $fields );
		$hash   = self::hash( $page, $values );
		$want   = strtolower( trim( (string) ( $input['expected_hash'] ?? '' ) ) );
		if ( $check_lock && ! hash_equals( $hash, $want ) ) {
			return new \WP_Error(
				'ys_mcp_jet_stale',
				sprintf( '選項頁「%s」的值在你讀取之後被改過（hash 不同），沒有寫入。請用 ys-mcp/jetengine-options-get 重讀，照新的值調整後帶新的 hash 再送。', YSJetEnv::page_name( $page ) )
			);
		}
		$access          = self::field_access( $page, $fields );
		$prepared_fields = (array) $page->get_prepared_fields();
		$errors          = [];
		$submit          = [];
		$expected        = [];
		$codes           = [];
		// wysiwyg 交給 YSHtmlGuard、其他字串欄位交給 YSShortcodeGuard，跟選項頁目前的值比。
		YSJetFields::html_begin( $fields, $values );
		foreach ( $given as $name => $value ) {
			$name = (string) $name;
			if ( ! isset( $fields[ $name ] ) ) {
				$errors[] = sprintf( '「%s」不是選項頁「%s」的欄位。可用：%s', YSJetFields::cut( $name, 60 ), (string) $page->slug, implode( '、', array_keys( array_filter( $access, static fn( $a ) => $a['readable'] ) ) ) );
				continue;
			}
			if ( '' !== $access[ $name ]['blocked'] ) {
				$errors[] = sprintf( '「%s」不能寫：%s', $name, $access[ $name ]['blocked'] );
				continue;
			}
			if ( ! is_array( $prepared_fields[ $name ] ?? null ) ) {
				$errors[] = sprintf( '「%s」：JetEngine 沒有載入這個欄位，不能寫。', $name );
				continue;
			}
			$prepared = YSJetFields::prepare( $fields[ $name ], $value, $name );
			if ( is_wp_error( $prepared ) ) {
				$errors[] = $prepared->get_error_message();
				$codes[]  = $prepared->get_error_code();
				continue;
			}
			$submit[ $name ] = $prepared;
			// 跟後台一樣：送出的值帶斜線（magic quotes），過 JetEngine 的 sanitize，原樣存進 option；讀的時候 get() 去斜線。
			$expected[ $name ] = $page->maybe_apply_sanitize_callback( wp_slash( $prepared ), $prepared_fields[ $name ] );
		}
		if ( [] !== $errors ) {
			return YSJetCctTools::field_errors( $errors, $codes );
		}
		return [
			'page'     => $page,
			'slug'     => (string) $page->slug,
			'name'     => YSJetEnv::page_name( $page ),
			'fields'   => $fields,
			'access'   => $access,
			'values'   => $values,
			'hash'     => $hash,
			'submit'   => $submit,
			'expected' => $expected,
			'warnings' => YSJetFields::html_warnings(),
		];
	}

	/**
	 * ys_risk_when：原本有值的欄位被清空、repeater 項目變少或某項子欄位被清空 → 破壞性（一定要核准、只有管理員能核准）。
	 * 只看內容不看樂觀鎖；輸入不合格回 null（交給驗證擋）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function risk_when_update( $input ): ?string {
		$plan = self::plan_update( $input, false );
		if ( is_wp_error( $plan ) ) {
			return null;
		}
		foreach ( $plan['expected'] as $name => $value ) {
			if ( YSJetGuard::loses_data( $plan['fields'][ $name ], $plan['values'][ $name ] ?? null, wp_unslash( $value ) ) ) {
				return 'destructive';
			}
		}
		return null;
	}

	/**
	 * ys_validate。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input ) {
		$plan = self::plan_update( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * ys_preview：每個欄位前 → 後；repeater 每一項一列，附縮圖網址。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_update( $input ) {
		$plan = self::plan_update( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$page    = $plan['page'];
		$entries = [];
		foreach ( $plan['expected'] as $name => $value ) {
			$field     = $plan['fields'][ $name ];
			$entries[] = [
				'field'  => $field,
				'before' => self::out_value( $page, $field, $plan['values'][ $name ] ?? null ),
				'after'  => self::out_value( $page, $field, wp_unslash( $value ) ),
			];
		}
		$warnings = $plan['warnings'];
		$rows     = YSJetPreview::fields_rows( $entries, false, $warnings );
		return YSJetPreview::build(
			sprintf( /* translators: 1: 選項頁名稱 2: 代稱 3: 幾個欄位 */ __( '修改選項頁「%1$s」（%2$s）：%3$d 個欄位', 'ys-mcp' ), $plan['name'], $plan['slug'], count( $plan['expected'] ) ),
			$rows,
			$warnings
		);
	}

	/**
	 * 執行：交給 JetEngine 的 update_options（不動沒給的欄位），讀回比對。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$plan = self::plan_update( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$page     = $plan['page'];
		$names    = array_keys( $plan['submit'] );
		$snapshot = self::snapshot( $page, $names );
		// JetEngine 3.9 的 update_options() 直接讀 $page->page['autoload_option']；舊版選項頁設定沒有這個鍵，
		// 後台儲存時一樣是 null（不改 autoload）。這裡先補 null 再還原，免得 PHP 報未定義鍵。
		$shim = ! array_key_exists( 'autoload_option', (array) $page->page );
		if ( $shim ) {
			$page->page['autoload_option'] = null;
		}
		try {
			$page->update_options( wp_slash( $plan['submit'] ), false, true );
		} finally {
			if ( $shim ) {
				unset( $page->page['autoload_option'] );
			}
		}
		$stored = self::stored_values( $page, $names );
		$bad    = [];
		foreach ( $plan['expected'] as $name => $value ) {
			if ( ! YSJetFields::same( $value, $stored[ $name ] ?? null ) ) {
				$bad[] = $name;
			}
		}
		if ( [] !== $bad ) {
			$undo = self::restore( $page, $snapshot );
			return new \WP_Error(
				'ys_mcp_jet_readback_mismatch',
				sprintf( '存完讀回的值跟預期不一樣（%s），可能有別的外掛在儲存時改了資料。%s', implode( '、', $bad ), $undo )
			);
		}
		$fields          = $plan['fields'];
		$values          = self::current_values( $page, $fields );
		[ $out, $media ] = self::visible( $page, $fields, $values, $names, $plan['access'] );
		return [
			'page'    => $plan['slug'],
			'updated' => $names,
			'values'  => $out,
			'hash'    => self::hash( $page, $values ),
			'media'   => $media,
		];
	}

	/**
	 * 要寫的欄位存在哪些 option。
	 *
	 * @param object             $page  選項頁。
	 * @param array<int, string> $names 欄位名。
	 * @return array<string, string> 欄位名 => option 名（default 儲存時都是選項頁代稱）。
	 */
	private static function option_names( $page, array $names ): array {
		$out = [];
		foreach ( $names as $name ) {
			$out[ $name ] = 'separate' === self::storage( $page ) ? (string) $page->get_separate_option_name( $name ) : (string) $page->slug;
		}
		return $out;
	}

	/**
	 * 寫入前的原始 option（還原用）。
	 *
	 * @param object             $page  選項頁。
	 * @param array<int, string> $names 要寫的欄位。
	 * @return array<string, mixed> option 名 => 原始值（不存在＝NONE）。
	 */
	private static function snapshot( $page, array $names ): array {
		$out = [];
		foreach ( array_unique( array_values( self::option_names( $page, $names ) ) ) as $option ) {
			$out[ $option ] = get_option( $option, self::NONE );
		}
		return $out;
	}

	/**
	 * 寫完存在 option 裡的值（還沒去斜線，跟預期值同一個格式）。
	 *
	 * @param object             $page  選項頁。
	 * @param array<int, string> $names 欄位名。
	 * @return array<string, mixed>
	 */
	private static function stored_values( $page, array $names ): array {
		$out = [];
		if ( 'separate' === self::storage( $page ) ) {
			foreach ( self::option_names( $page, $names ) as $name => $option ) {
				$out[ $name ] = get_option( $option, null );
			}
			return $out;
		}
		$all = get_option( (string) $page->slug, [] );
		foreach ( $names as $name ) {
			$out[ $name ] = is_array( $all ) && array_key_exists( $name, $all ) ? $all[ $name ] : null;
		}
		return $out;
	}

	/**
	 * 讀回不一致時把原本的 option 原樣放回（不存在的刪掉），再發 JetEngine 的 updated hook，讓聽這個 hook 的程式跟著更新。
	 *
	 * @param object               $page     選項頁。
	 * @param array<string, mixed> $snapshot 寫入前的原始 option。
	 * @return string 給 AI 的說明。
	 */
	private static function restore( $page, array $snapshot ): string {
		foreach ( $snapshot as $option => $value ) {
			if ( self::NONE === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value );
			}
		}
		$page->options = null;
		$ok            = true;
		foreach ( $snapshot as $option => $value ) {
			$ok = $ok && maybe_serialize( $value ) === maybe_serialize( get_option( $option, self::NONE ) );
		}
		do_action( 'jet-engine/options-pages/updated/' . $page->slug, $page );
		do_action( 'jet-engine/options-pages/updated', $page );
		return $ok ? '已改回寫入前的值。' : '改回原值也沒有成功，請到 JetEngine 後台檢查這個選項頁。';
	}
}
