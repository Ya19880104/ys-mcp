<?php
/**
 * JetEngine 工具包：meta box 欄位提供者（欄位層，id＝jetengine）。
 *
 * 認領文章、分類項目、使用者上的 JetEngine 欄位（一欄一個 meta），來源：
 * - JetEngine 建的文章類型、分類法自己帶的欄位（jet_engine()->cpt／taxonomies->get_meta_fields_for_object()）；
 * - Meta Boxes 頁建的 meta box（option jet_engine_meta_boxes）：object_type post 看 allowed_post_type、
 *   tax 看 allowed_tax、user 全部使用者；再照 meta box 的顯示條件（指定文章、排除文章、使用者角色、文章有某些分類詞）判斷這個物件有沒有這個 meta box。
 *   條件照 JetEngine 後台的判斷：角色條件看綁定帳號的角色（編輯使用者時看被編輯的使用者）；物件 ID 0（新物件）時「指定文章」不成立、
 *   「文章有分類詞」先算成立（JetEngine 在編輯畫面上也是即時判斷）。
 *
 * 儲存格式照 JetEngine 後台儲存（Cherry 框架的 save_meta_option／save_meta／update_meta）：
 * - 先用 YSJetFields::prepare() 驗證並轉成後台表單送出的格式，再用 JetEngine 自己的欄位定義（Jet_Engine_CPT_Meta::prepare_meta_fields）
 *   照 Cherry 的 sanitize_meta 清理：repeater 走 Jet_Engine_Repeater_Utils::walk_repeater_value（項目鍵 item-N，不認得的子欄位丟掉）、
 *   checkbox 設成 is_array 時存選中的 key 陣列（否則存「key => 'true'／'false'」）、date／datetime-local 設成 is_timestamp 時走
 *   cx_{post|term|user}_meta/strtotime（JetEngine 照網站時區轉時間戳）、其他照欄位的 sanitize_callback（text 是 wp_kses_post、
 *   wysiwyg 是 wpautop＋wp_kses_post、media／gallery 的 both 存 {id, url}），沒有就 sanitize_text_field。
 * - 清空（null、''、空陣列）存空字串（同後台沒送值時 update_*_meta( false )）；checkbox 例外（存空陣列或全部 'false'）。
 *   本來就沒有存值的欄位清空時不寫（讀到的 null 原樣送回不會多出空的 meta）。
 * - 時間欄位（time）在 meta box 不轉時間戳（Cherry 只轉 date、datetime-local），所以 time 的 is_timestamp 不算。
 * - 跟後台不同的地方：值照「沒有跳脫的原值」清理再寫入（後台是對加了反斜線的 $_POST 清理），反斜線、引號照原樣保留；
 *   不觸發 cx_post_meta/before_save_meta 這類儲存事件（例：地圖模組的地址預先轉座標要到後台存一次）。
 *
 * 只能讀的：repeater 設成子欄位分開存（save separate）、有其他程式接手存法的欄位（cx_post_meta/pre_process_key）、
 * 名稱像密碼金鑰的欄位（含 repeater 子欄位）、受保護的 meta 鍵、這個工具不支援的欄位類型。
 * 選項頁不走欄位層（用 jetengine-options-get／update）。
 *
 * @package YangSheep\MCP\Tools\JetEngine
 */

namespace YangSheep\MCP\Tools\JetEngine;

use YangSheep\MCP\Fields\YSFieldAccess;
use YangSheep\MCP\Fields\YSFieldProvider;

defined( 'ABSPATH' ) || exit;

/**
 * JetEngine meta box 欄位提供者。
 */
final class YSJetMetaProvider implements YSFieldProvider {

	/** @var array<string, array<string, array<string, mixed>>|null> 欄位設定雜湊 => JetEngine（Cherry）的欄位定義。 */
	private static array $cherry = [];

	/** {@inheritDoc} */
	public function id(): string {
		return 'jetengine';
	}

	/** {@inheritDoc} */
	public function supports( string $object_type, string $subtype ): bool {
		return YSJetEnv::jet_loaded()
			&& in_array( $object_type, [ 'post', 'term', 'user' ], true )
			&& YSFieldAccess::subtype_open( $object_type, $subtype );
	}

	/** {@inheritDoc} */
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		if ( ! $this->supports( $object_type, $subtype ) ) {
			return [];
		}
		$out = [];
		foreach ( self::defs( $object_type, $subtype, self::id_of( $object_id ) ) as $name => $def ) {
			$field  = $def['field'];
			$reason = $def['reason'];
			$out[]  = [
				'name'            => $name,
				'provider'        => 'jetengine',
				'label'           => YSJetFields::cut( wp_strip_all_tags( YSJetFields::title( $field ) ), 200 ),
				'type'            => self::field_type( $field ),
				'required'        => YSJetFields::truthy( $field['is_required'] ?? false ),
				'options'         => self::options_map( $field ),
				'schema'          => self::json_schema( $field, 0 ),
				'writable'        => '' === $reason,
				'readonly_reason' => $reason,
				'pii'             => YSJetGuard::is_pii_field( $field ),
				'secret'          => YSJetGuard::is_secret_field( $field ),
				'storage'         => [
					'kind' => 'jet',
					'key'  => $name,
				],
				'description'     => self::description( $field, $def['box'] ),
			];
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		if ( ! $this->supports( $object_type, $subtype ) ) {
			return [];
		}
		$id   = self::id_of( $object_id );
		$defs = self::defs( $object_type, $subtype, $id );
		$want = [] === $names ? array_keys( $defs ) : array_map( 'strval', $names );
		$out  = [];
		foreach ( $want as $name ) {
			if ( ! isset( $defs[ $name ] ) ) {
				continue;
			}
			$field = $defs[ $name ]['field'];
			if ( $id <= 0 || ! metadata_exists( $object_type, $id, $name ) ) {
				$out[ $name ] = null;
				continue;
			}
			$value = self::output( $object_type, $field, get_metadata( $object_type, $id, $name, true ), 0 );
			// raw_secrets：只有 YSFieldRegistry::hash() 這樣讀（算 HMAC，值不回給 AI），不遮。
			$out[ $name ] = ! empty( $opts['raw_secrets'] ) ? $value : YSJetGuard::mask_value( $field, $value, ! empty( $opts['include_pii'] ) );
		}
		return $out;
	}

	/** {@inheritDoc} */
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		$out = [
			'prepared' => [],
			'errors'   => [],
			'warnings' => [],
			'after'    => [],
		];
		if ( ! $this->supports( $object_type, $subtype ) ) {
			$out['errors'][] = self::error( '', 'ys_mcp_jet_inactive', 'JetEngine 沒有啟用，或這種物件不開放給欄位工具。' );
			return $out;
		}
		$id      = self::id_of( $object_id );
		$defs    = self::defs( $object_type, $subtype, $id );
		$fields  = [];
		$current = [];
		foreach ( array_keys( $values ) as $name ) {
			$name = (string) $name;
			if ( isset( $defs[ $name ] ) ) {
				$fields[ $name ] = $defs[ $name ]['field'];
				if ( $id > 0 && metadata_exists( $object_type, $id, $name ) ) {
					$current[ $name ] = get_metadata( $object_type, $id, $name, true );
				}
			}
		}
		YSJetFields::html_begin( $fields, $current );
		foreach ( $values as $name => $value ) {
			$name = (string) $name;
			if ( ! isset( $defs[ $name ] ) ) {
				$out['errors'][] = self::error( $name, 'ys_mcp_fields_unknown', '欄位 ' . YSJetFields::cut( $name, 80 ) . ' 不是這個物件上的 JetEngine 欄位（meta box 沒有套到這個物件，或條件不符）。' );
				continue;
			}
			$def = $defs[ $name ];
			if ( '' !== $def['reason'] ) {
				$out['errors'][] = self::error( $name, 'ys_mcp_fields_readonly', '欄位 ' . $name . ' 只能讀：' . $def['reason'] );
				continue;
			}
			$form = YSJetFields::prepare( $def['field'], $value, $name );
			if ( is_wp_error( $form ) ) {
				$out['errors'][] = self::error( $name, (string) $form->get_error_code(), $form->get_error_message() );
				continue;
			}
			if ( YSJetFields::is_empty( $value ) && ( $id <= 0 || ! metadata_exists( $object_type, $id, $name ) ) ) {
				// 清空一個本來就沒有存值的欄位：不寫（讀到的 null 原樣送回，不會多出一筆空的 meta、讀回也還是 null）。
				$out['after'][ $name ] = null;
				continue;
			}
			$stored = self::store_value( $object_type, $def, $form );
			if ( is_wp_error( $stored ) ) {
				$out['errors'][] = self::error( $name, (string) $stored->get_error_code(), $stored->get_error_message() );
				continue;
			}
			$after                   = self::output( $object_type, $def['field'], $stored, 0 );
			$out['prepared'][ $name ] = $stored;
			$out['after'][ $name ]    = $after;
			$type                    = (string) ( $def['field']['type'] ?? '' );
			if ( in_array( $type, [ 'text', 'textarea' ], true ) && is_string( $value ) && is_string( $after ) && $after !== $value ) {
				$out['warnings'][] = sprintf( '欄位 %s：照 JetEngine 的清理規則，存進去會是「%s」（跟送的不完全一樣）。', $name, YSJetFields::cut( $after, 120 ) );
			}
		}
		$out['warnings'] = array_values( array_unique( array_merge( $out['warnings'], YSJetFields::html_warnings() ) ) );
		return $out;
	}

	/** {@inheritDoc} */
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		$id = self::id_of( $object_id );
		if ( $id <= 0 ) {
			return new \WP_Error( 'ys_mcp_fields_object_id', '寫入 JetEngine 欄位要有物件 ID（新物件請先建立再寫）。' );
		}
		if ( ! $this->supports( $object_type, $subtype ) ) {
			return new \WP_Error( 'ys_mcp_jet_inactive', 'JetEngine 沒有啟用，或這種物件不開放給欄位工具，沒有寫入。' );
		}
		$defs = self::defs( $object_type, $subtype, $id );
		foreach ( array_keys( $prepared ) as $name ) {
			$name = (string) $name;
			if ( ! isset( $defs[ $name ] ) || '' !== $defs[ $name ]['reason'] ) {
				return new \WP_Error( 'ys_mcp_fields_readonly', '欄位 ' . YSJetFields::cut( $name, 80 ) . ' 現在不是這個物件上能寫的 JetEngine 欄位（meta box 設定或條件可能改了），沒有寫入。' );
			}
		}
		foreach ( $prepared as $name => $stored ) {
			$name = (string) $name;
			update_metadata( $object_type, $id, $name, wp_slash( $stored ) );
			$now = metadata_exists( $object_type, $id, $name ) ? get_metadata( $object_type, $id, $name, true ) : null;
			if ( null === $now || ! YSJetFields::same( $now, $stored ) ) {
				return new \WP_Error( 'ys_mcp_fields_write_failed', '欄位 ' . $name . ' 寫完讀回跟預期不一樣（可能被其他外掛在儲存時改掉）。' );
			}
		}
		return true;
	}

	/* ───────────── 欄位來源 ───────────── */

	/**
	 * 物件 ID。
	 *
	 * @param mixed $object_id 物件 ID。
	 */
	private static function id_of( $object_id ): int {
		return is_numeric( $object_id ) ? max( 0, (int) $object_id ) : 0;
	}

	/**
	 * 這個物件上的 JetEngine 欄位：名稱 => { field（JetEngine 欄位設定）, cherry（儲存用的欄位定義）, box（來源名稱）, reason（只能讀的原因） }。
	 * 同名欄位出現在兩個 meta box 時只留第一個（後台兩個都會存同一個 meta 鍵）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function defs( string $object_type, string $subtype, int $id ): array {
		if ( ! YSJetEnv::jet_loaded() ) {
			return [];
		}
		$out = [];
		foreach ( self::boxes( $object_type, $subtype, $id ) as $box ) {
			$cherry = self::cherry( $box['fields'] );
			foreach ( YSJetFields::data_fields( $box['fields'] ) as $name => $field ) {
				$name = (string) $name;
				if ( isset( $out[ $name ] ) ) {
					continue;
				}
				$field        = self::normalize( $field, 0 );
				$def          = null !== $cherry && isset( $cherry[ $name ] ) && is_array( $cherry[ $name ] ) ? $cherry[ $name ] : null;
				$out[ $name ] = [
					'field'  => $field,
					'cherry' => $def,
					'box'    => $box['title'],
					'reason' => self::readonly_reason( $object_type, $name, $field, $def ),
				];
			}
		}
		return $out;
	}

	/**
	 * 套到這個物件的欄位來源（依序：文章類型／分類法自己的欄位、Meta Boxes 頁建的 meta box）。
	 *
	 * @return array<int, array{title: string, fields: array<int|string, mixed>}>
	 */
	private static function boxes( string $object_type, string $subtype, int $id ): array {
		$out    = [];
		$engine = jet_engine();
		if ( 'post' === $object_type || 'term' === $object_type ) {
			$component = 'post' === $object_type ? ( $engine->cpt ?? null ) : ( $engine->taxonomies ?? null );
			if ( is_object( $component ) && method_exists( $component, 'get_meta_fields_for_object' ) ) {
				$own = $component->get_meta_fields_for_object( $subtype );
				if ( is_array( $own ) && [] !== $own ) {
					$out[] = [
						'title'  => ( 'post' === $object_type ? '文章類型 ' : '分類法 ' ) . $subtype . ' 的欄位',
						'fields' => $own,
					];
				}
			}
		}
		$manager = $engine->meta_boxes ?? null;
		if ( ! is_object( $manager ) ) {
			return $out;
		}
		$option = is_object( $manager->data ?? null ) && is_string( $manager->data->option_name ?? null ) ? $manager->data->option_name : 'jet_engine_meta_boxes';
		$raw    = get_option( $option, [] );
		foreach ( is_array( $raw ) ? $raw : [] as $box ) {
			if ( ! is_array( $box ) || ! is_array( $box['args'] ?? null ) || ! is_array( $box['meta_fields'] ?? null ) ) {
				continue;
			}
			$args = $box['args'];
			$kind = (string) ( $args['object_type'] ?? 'post' );
			if ( 'post' === $kind ) {
				$ok = 'post' === $object_type && in_array( $subtype, array_map( 'strval', (array) ( $args['allowed_post_type'] ?? [] ) ), true );
			} elseif ( 'tax' === $kind || 'taxonomy' === $kind ) {
				$ok = 'term' === $object_type && in_array( $subtype, array_map( 'strval', (array) ( $args['allowed_tax'] ?? [] ) ), true );
			} elseif ( 'user' === $kind ) {
				$ok = 'user' === $object_type;
			} else {
				$ok = false; // 其他來源（例：WooCommerce 商品資料面板）存法不同，不認領。
			}
			if ( ! $ok || ! self::conditions_ok( $args, $object_type, $id ) ) {
				continue;
			}
			$fields = apply_filters( 'jet-engine/meta-boxes/raw-fields', $box['meta_fields'], $manager ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- JetEngine 的 hook
			$title  = is_string( $args['name'] ?? null ) && '' !== $args['name'] ? $args['name'] : (string) ( $box['id'] ?? 'meta box' );
			$out[]  = [
				'title'  => 'meta box「' . YSJetFields::cut( wp_strip_all_tags( $title ), 80 ) . '」',
				'fields' => is_array( $fields ) ? $fields : [],
			];
		}
		return $out;
	}

	/**
	 * meta box 的顯示條件（照 JetEngine 的條件類別；沒認得的條件當成立）。
	 *
	 * @param array<string, mixed> $args meta box 設定。
	 */
	private static function conditions_ok( array $args, string $object_type, int $id ): bool {
		foreach ( (array) ( $args['active_conditions'] ?? [] ) as $key ) {
			switch ( (string) $key ) {
				case 'allowed_posts':
					if ( 'post' === $object_type && ! ( $id > 0 && in_array( (string) $id, self::strings( $args['allowed_posts'] ?? [] ), true ) ) ) {
						return false;
					}
					break;
				case 'excluded_posts':
					if ( 'post' === $object_type && $id > 0 && in_array( (string) $id, self::strings( $args['excluded_posts'] ?? [] ), true ) ) {
						return false;
					}
					break;
				case 'include_roles':
					if ( [] === array_intersect( self::roles( $object_type, $id ), self::strings( $args['include_roles'] ?? [] ) ) ) {
						return false;
					}
					break;
				case 'exclude_roles':
					if ( [] !== array_intersect( self::roles( $object_type, $id ), self::strings( $args['exclude_roles'] ?? [] ) ) ) {
						return false;
					}
					break;
				case 'post_has_terms':
					if ( 'post' === $object_type && $id > 0 && ! self::has_terms( $args, $id ) ) {
						return false;
					}
					break;
			}
		}
		return true;
	}

	/**
	 * 純量清單轉字串。
	 *
	 * @param mixed $list 清單。
	 * @return string[]
	 */
	private static function strings( $list ): array {
		$out = [];
		foreach ( (array) $list as $item ) {
			if ( is_scalar( $item ) ) {
				$out[] = (string) $item;
			}
		}
		return $out;
	}

	/**
	 * 角色條件看誰的角色：編輯使用者時看被編輯的使用者，其他看綁定帳號（同 JetEngine 後台）。
	 *
	 * @return string[]
	 */
	private static function roles( string $object_type, int $id ): array {
		$user = 'user' === $object_type && $id > 0 ? get_userdata( $id ) : wp_get_current_user();
		return $user instanceof \WP_User ? array_map( 'strval', (array) $user->roles ) : [];
	}

	/**
	 * 「文章有分類詞」條件。
	 *
	 * @param array<string, mixed> $args meta box 設定。
	 */
	private static function has_terms( array $args, int $id ): bool {
		$tax = (string) ( $args['post_has_terms__tax'] ?? '' );
		if ( '' === $tax ) {
			return true;
		}
		$terms = taxonomy_exists( $tax ) ? wp_get_object_terms( $id, $tax, [ 'fields' => 'ids' ] ) : [];
		$terms = is_array( $terms ) ? self::strings( $terms ) : [];
		$check = $args['post_has_terms__terms'] ?? [];
		if ( empty( $check ) ) {
			return [] !== $terms;
		}
		$check = apply_filters( 'jet-engine/meta-boxes/conditions/post-has-terms/check-terms', $check, $tax ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- JetEngine 的 hook
		return [] !== array_intersect( $terms, self::strings( $check ) );
	}

	/**
	 * JetEngine（Cherry 框架）的欄位定義：用 JetEngine 自己的 Jet_Engine_CPT_Meta::prepare_meta_fields()，
	 * 拿到跟後台儲存一樣的 sanitize_callback、is_array、is_timestamp、repeater 子欄位。
	 *
	 * @param array<int|string, mixed> $raw 欄位設定。
	 * @return array<string, array<string, mixed>>|null
	 */
	private static function cherry( array $raw ): ?array {
		$key = md5( (string) wp_json_encode( $raw ) );
		if ( array_key_exists( $key, self::$cherry ) ) {
			return self::$cherry[ $key ];
		}
		$manager = jet_engine()->meta_boxes ?? null;
		if ( ! class_exists( '\Jet_Engine_CPT_Meta' ) && is_object( $manager ) && method_exists( $manager, 'component_path' ) ) {
			$path = (string) $manager->component_path( 'post.php' );
			if ( is_readable( $path ) ) {
				require_once $path;
			}
		}
		$out = null;
		if ( class_exists( '\Jet_Engine_CPT_Meta' ) ) {
			try {
				$instance = new \Jet_Engine_CPT_Meta(); // 不帶參數：建構子直接返回，不註冊 meta box。
				$prepared = $instance->prepare_meta_fields( $raw );
				remove_action( 'admin_enqueue_scripts', [ $instance, 'enqueue_date_assets' ] );
				$out = is_array( $prepared ) ? $prepared : null;
			} catch ( \Throwable $e ) {
				unset( $e );
				$out = null;
			}
		}
		self::$cherry[ $key ] = $out;
		return $out;
	}

	/**
	 * 欄位設定的 meta box 版：time 的 is_timestamp 不算（Cherry 只轉 date、datetime-local）。
	 *
	 * @param array<string, mixed> $field 欄位設定。
	 * @param int                  $depth repeater 層數。
	 * @return array<string, mixed>
	 */
	private static function normalize( array $field, int $depth ): array {
		$type = (string) ( $field['type'] ?? '' );
		if ( 'time' === $type ) {
			unset( $field['is_timestamp'] );
		}
		if ( 'repeater' === $type && $depth < YSJetFields::MAX_DEPTH + 1 ) {
			foreach ( [ 'repeater-fields', 'fields' ] as $key ) {
				if ( is_array( $field[ $key ] ?? null ) ) {
					foreach ( $field[ $key ] as $i => $child ) {
						if ( is_array( $child ) ) {
							$field[ $key ][ $i ] = self::normalize( $child, $depth + 1 );
						}
					}
				}
			}
		}
		return $field;
	}

	/**
	 * 只能讀的原因（空字串＝能寫）。
	 *
	 * @param array<string, mixed>      $field  欄位設定。
	 * @param array<string, mixed>|null $cherry 儲存用的欄位定義。
	 */
	private static function readonly_reason( string $object_type, string $name, array $field, ?array $cherry ): string {
		$type = (string) ( $field['type'] ?? '' );
		if ( YSFieldAccess::is_protected_key( $name ) ) {
			return YSFieldAccess::protected_reason( $name );
		}
		if ( YSJetGuard::has_secret( $field ) ) {
			return '名稱像密碼或金鑰（含 repeater 子欄位），讀取時遮蔽，不給寫（免得把遮蔽字串寫回去）。';
		}
		if ( 'repeater' === $type && YSJetFields::truthy( $field['repeater_save_separate'] ?? false ) ) {
			return 'repeater 設成每個子欄位分開存（save separate），這個工具不寫，請到 JetEngine 後台改。';
		}
		$hook = 'post' === $object_type ? 'cx_post_meta/pre_process_key/' . $name : ( 'user' === $object_type ? 'jet-engine/user-meta/preprocess/' . $name : '' );
		if ( '' !== $hook && has_filter( $hook ) ) {
			return 'JetEngine 用自己的方式存這個欄位（例：進階日期、舊版關聯），不能用欄位工具寫，請到 JetEngine 後台改。';
		}
		if ( ! YSJetFields::writable( $field ) ) {
			return sprintf( '欄位類型「%s」不能用欄位工具寫，請到 JetEngine 後台改。', YSJetFields::cut( $type, 40 ) );
		}
		if ( null === $cherry ) {
			return '讀不到 JetEngine 的欄位定義（儲存規則），不能寫。';
		}
		return '';
	}

	/* ───────────── 儲存格式 ───────────── */

	/**
	 * 後台表單格式 → 存進資料庫的值（照 Cherry 的 save 流程）。
	 *
	 * @param array<string, mixed> $def  defs() 的一筆。
	 * @param mixed                $form YSJetFields::prepare() 的結果。
	 * @return mixed|\WP_Error
	 */
	private static function store_value( string $object_type, array $def, $form ) {
		$type = (string) ( $def['field']['type'] ?? '' );
		if ( ! in_array( $type, [ 'checkbox', 'checkbox-raw' ], true ) && YSJetFields::is_empty( $form ) ) {
			return '';
		}
		$value = self::sanitize( $object_type, (array) $def['cherry'], $form, 0 );
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		if ( false === $value || null === $value ) {
			return new \WP_Error( 'ys_mcp_jet_invalid_value', sprintf( '%s：JetEngine 轉換這個值失敗（例：日期轉不成時間戳）。', (string) ( $def['field']['name'] ?? '' ) ) );
		}
		return $value;
	}

	/**
	 * Cherry 的 sanitize_meta（repeater、checkbox is_array、時間戳、sanitize_callback、預設 sanitize_text_field）。
	 *
	 * @param array<string, mixed> $cf    Cherry 欄位定義。
	 * @param mixed                $value 表單值。
	 * @param int                  $depth repeater 層數。
	 * @return mixed
	 */
	private static function sanitize( string $object_type, array $cf, $value, int $depth ) {
		$type = (string) ( $cf['type'] ?? '' );
		if ( 'repeater' === $type ) {
			if ( ! class_exists( '\Jet_Engine_Repeater_Utils' ) || $depth > YSJetFields::MAX_DEPTH ) {
				return new \WP_Error( 'ys_mcp_jet_field_unsupported', 'JetEngine 的 repeater 工具沒有載入，沒有寫入。' );
			}
			return \Jet_Engine_Repeater_Utils::walk_repeater_value(
				$value,
				$cf,
				static function ( $leaf_value, $leaf_field ) use ( $object_type, $depth ) {
					return self::sanitize( $object_type, is_array( $leaf_field ) ? $leaf_field : [], $leaf_value, $depth + 1 );
				}
			);
		}
		if ( 'checkbox' === $type && ! empty( $cf['is_array'] ) ) {
			$result = [];
			foreach ( is_array( $value ) ? $value : [] as $key => $flag ) {
				if ( filter_var( $flag, FILTER_VALIDATE_BOOLEAN ) ) {
					$result[] = $key;
				}
			}
			return $result;
		}
		if ( self::to_timestamp( $cf ) ) {
			$hook = 'cx_' . $object_type . '_meta/strtotime';
			return apply_filters( $hook, strtotime( (string) $value ), $value ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- JetEngine（Cherry）的 hook
		}
		$callback = $cf['sanitize_callback'] ?? null;
		if ( ! empty( $callback ) && is_callable( $callback ) ) {
			return call_user_func( $callback, $value, (string) ( $cf['name'] ?? '' ), $cf );
		}
		return is_array( $value ) ? $value : sanitize_text_field( (string) $value );
	}

	/**
	 * Cherry 的 to_timestamp：date、datetime-local 設成 is_timestamp。
	 *
	 * @param array<string, mixed> $cf Cherry 欄位定義。
	 */
	private static function to_timestamp( array $cf ): bool {
		return true === ( $cf['is_timestamp'] ?? null ) && in_array( (string) ( $cf['input_type'] ?? '' ), [ 'date', 'datetime-local' ], true );
	}

	/**
	 * 存的值 → 給 AI 看（也是寫入時收的格式，讀了可以原樣送回）。
	 *
	 * @param array<string, mixed> $field  欄位設定。
	 * @param mixed                $stored 存的值。
	 * @param int                  $depth  repeater 層數。
	 * @return mixed
	 */
	private static function output( string $object_type, array $field, $stored, int $depth ) {
		$type     = (string) ( $field['type'] ?? '' );
		$multiple = YSJetFields::truthy( $field['is_multiple'] ?? false );
		switch ( $type ) {
			case 'switcher':
				return YSJetFields::truthy( $stored );
			case 'checkbox':
			case 'checkbox-raw':
				return self::checked_keys( $stored );
			case 'select':
				if ( $multiple ) {
					return YSJetFields::is_empty( $stored ) ? [] : self::strings( is_array( $stored ) ? array_values( $stored ) : [ $stored ] );
				}
				return is_scalar( $stored ) ? (string) $stored : $stored;
			case 'number':
				if ( is_string( $stored ) && is_numeric( trim( $stored ) ) ) {
					return trim( $stored ) + 0;
				}
				return YSJetFields::is_empty( $stored ) ? null : $stored;
			case 'date':
			case 'datetime-local':
				if ( YSJetFields::truthy( $field['is_timestamp'] ?? false ) && is_numeric( $stored ) && '' !== (string) $stored ) {
					$format = 'date' === $type ? 'Y-m-d' : 'Y-m-d\TH:i';
					$hook   = 'cx_' . $object_type . '_meta/date';
					return (string) apply_filters( $hook, gmdate( $format, (int) $stored ), (int) $stored, $format ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- JetEngine（Cherry）的 hook
				}
				return is_scalar( $stored ) ? (string) $stored : $stored;
			case 'media':
				return self::media_out( $field, $stored );
			case 'gallery':
				return self::gallery_out( $field, $stored );
			case 'posts':
				$ids = [];
				foreach ( is_array( $stored ) ? $stored : ( YSJetFields::is_empty( $stored ) ? [] : [ $stored ] ) as $one ) {
					if ( is_numeric( $one ) ) {
						$ids[] = (int) $one;
					}
				}
				return $multiple ? $ids : ( $ids[0] ?? null );
			case 'repeater':
				if ( ! is_array( $stored ) || $depth > YSJetFields::MAX_DEPTH ) {
					return [];
				}
				$children = YSJetFields::children( $field );
				$items    = [];
				foreach ( $stored as $item ) {
					if ( ! is_array( $item ) ) {
						continue;
					}
					$row = [];
					foreach ( $children as $name => $child ) {
						$row[ $name ] = array_key_exists( $name, $item ) ? self::output( $object_type, $child, $item[ $name ], $depth + 1 ) : null;
					}
					$items[] = $row;
				}
				return $items;
		}
		return is_scalar( $stored ) ? (string) $stored : $stored;
	}

	/**
	 * checkbox 的值 → 選中的 key 陣列（兩種存法：key 陣列，或「key => 'true'／'false'」）。
	 *
	 * @param mixed $stored 存的值。
	 * @return string[]
	 */
	private static function checked_keys( $stored ): array {
		if ( ! is_array( $stored ) ) {
			return YSJetFields::is_empty( $stored ) ? [] : [ (string) $stored ];
		}
		if ( array_is_list( $stored ) ) {
			return self::strings( $stored );
		}
		$out = [];
		foreach ( $stored as $key => $flag ) {
			if ( filter_var( $flag, FILTER_VALIDATE_BOOLEAN ) ) {
				$out[] = (string) $key;
			}
		}
		return $out;
	}

	/**
	 * 單張圖片：id 存法回附件 ID；url、both 存法回 {id, url}（id 找不到時是 0）。
	 *
	 * @param array<string, mixed> $field  欄位設定。
	 * @param mixed                $stored 存的值。
	 * @return mixed
	 */
	private static function media_out( array $field, $stored ) {
		if ( YSJetFields::is_empty( $stored ) ) {
			return null;
		}
		if ( is_array( $stored ) ) {
			return [
				'id'  => isset( $stored['id'] ) && is_numeric( $stored['id'] ) ? (int) $stored['id'] : 0,
				'url' => isset( $stored['url'] ) && is_string( $stored['url'] ) ? $stored['url'] : '',
			];
		}
		if ( is_numeric( $stored ) && 'url' !== YSJetFields::value_format( $field ) ) {
			return (int) $stored;
		}
		$url = (string) $stored;
		return [
			'id'  => (int) attachment_url_to_postid( $url ),
			'url' => $url,
		];
	}

	/**
	 * 圖庫：id 存法回附件 ID 陣列；url、both 存法回 [{id, url}]。
	 *
	 * @param array<string, mixed> $field  欄位設定。
	 * @param mixed                $stored 存的值。
	 * @return array<int, mixed>
	 */
	private static function gallery_out( array $field, $stored ): array {
		if ( YSJetFields::is_empty( $stored ) ) {
			return [];
		}
		if ( is_array( $stored ) ) {
			$out = [];
			foreach ( $stored as $one ) {
				if ( is_array( $one ) ) {
					$out[] = self::media_out( $field, $one );
				} elseif ( is_numeric( $one ) ) {
					$out[] = (int) $one;
				}
			}
			return $out;
		}
		$parts = array_values( array_filter( array_map( 'trim', explode( ',', (string) $stored ) ), static fn( string $p ): bool => '' !== $p ) );
		if ( 'url' === YSJetFields::value_format( $field ) ) {
			return array_map( static fn( string $url ): array => [ 'id' => (int) attachment_url_to_postid( $url ), 'url' => $url ], $parts );
		}
		return array_values( array_map( 'intval', array_filter( $parts, 'is_numeric' ) ) );
	}

	/* ───────────── 欄位定義（給 AI 看） ───────────── */

	/**
	 * 欄位層的型別。
	 *
	 * @param array<string, mixed> $field 欄位設定。
	 */
	private static function field_type( array $field ): string {
		$type     = (string) ( $field['type'] ?? '' );
		$multiple = YSJetFields::truthy( $field['is_multiple'] ?? false );
		switch ( $type ) {
			case 'text':
				return YSJetFields::is_url_field( $field ) ? 'url' : 'text';
			case 'textarea':
			case 'wysiwyg':
			case 'number':
			case 'radio':
			case 'date':
			case 'time':
			case 'gallery':
			case 'repeater':
				return $type;
			case 'switcher':
				return 'boolean';
			case 'checkbox':
			case 'checkbox-raw':
				return 'checkbox';
			case 'select':
				return $multiple ? 'multiselect' : 'select';
			case 'datetime':
			case 'datetime-local':
				return 'datetime';
			case 'colorpicker':
				return 'color';
			case 'iconpicker':
				return 'text';
			case 'media':
				return 'image';
			case 'posts':
				return $multiple ? 'posts' : 'post';
		}
		return 'json';
	}

	/**
	 * 選項（key => 顯示文字；動態來源取不到時空陣列）。
	 *
	 * @param array<string, mixed> $field 欄位設定。
	 * @return array<string, string>
	 */
	private static function options_map( array $field ): array {
		if ( ! in_array( (string) ( $field['type'] ?? '' ), [ 'select', 'radio', 'checkbox', 'checkbox-raw' ], true ) ) {
			return [];
		}
		$options = YSJetFields::options( $field );
		return null === $options ? [] : array_slice( $options, 0, YSJetFields::MAX_OPTIONS_SHOWN, true );
	}

	/**
	 * 寫入值的 JSON schema。
	 *
	 * @param array<string, mixed> $field 欄位設定。
	 * @param int                  $depth repeater 層數。
	 * @return array<string, mixed>
	 */
	private static function json_schema( array $field, int $depth ): array {
		$type     = (string) ( $field['type'] ?? '' );
		$multiple = YSJetFields::truthy( $field['is_multiple'] ?? false );
		$options  = YSJetFields::options( $field );
		$enum     = null !== $options && ! YSJetFields::truthy( $field['allow_custom'] ?? false ) ? array_map( 'strval', array_keys( $options ) ) : null;
		switch ( $type ) {
			case 'switcher':
				return [ 'type' => 'boolean' ];
			case 'number':
				$schema = [ 'type' => 'number' ];
				if ( isset( $field['min_value'] ) && is_numeric( $field['min_value'] ) ) {
					$schema['minimum'] = $field['min_value'] + 0;
				}
				if ( isset( $field['max_value'] ) && is_numeric( $field['max_value'] ) ) {
					$schema['maximum'] = $field['max_value'] + 0;
				}
				return $schema;
			case 'checkbox':
			case 'checkbox-raw':
				$items = [ 'type' => 'string' ];
				if ( null !== $enum ) {
					$items['enum'] = $enum;
				}
				return [
					'type'  => 'array',
					'items' => $items,
				];
			case 'select':
			case 'radio':
				$one = [ 'type' => 'string' ];
				if ( null !== $enum ) {
					$one['enum'] = $enum;
				}
				return 'select' === $type && $multiple ? [
					'type'  => 'array',
					'items' => $one,
				] : $one;
			case 'date':
				return [
					'type'    => 'string',
					'pattern' => '^\d{4}-\d{2}-\d{2}$',
				];
			case 'time':
				return [
					'type'    => 'string',
					'pattern' => '^\d{2}:\d{2}$',
				];
			case 'datetime':
			case 'datetime-local':
				return [
					'type'    => 'string',
					'pattern' => '^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$',
				];
			case 'media':
				return [
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => '附件 ID',
				];
			case 'gallery':
				return [
					'type'     => 'array',
					'items'    => [
						'type'    => 'integer',
						'minimum' => 1,
					],
					'maxItems' => YSJetFields::MAX_GALLERY,
				];
			case 'posts':
				$one = [
					'type'    => 'integer',
					'minimum' => 1,
				];
				return $multiple ? [
					'type'  => 'array',
					'items' => $one,
				] : $one;
			case 'repeater':
				$properties = [];
				if ( $depth < YSJetFields::MAX_DEPTH ) {
					foreach ( YSJetFields::children( $field ) as $name => $child ) {
						$properties[ $name ] = self::json_schema( self::normalize( $child, $depth + 1 ), $depth + 1 );
					}
				}
				return [
					'type'     => 'array',
					'maxItems' => YSJetFields::MAX_REPEATER_ITEMS,
					'items'    => [
						'type'                 => 'object',
						'properties'           => (object) $properties,
						'additionalProperties' => false,
					],
				];
			case 'text':
			case 'textarea':
			case 'wysiwyg':
			case 'colorpicker':
			case 'iconpicker':
				$schema = [ 'type' => 'string' ];
				if ( ! empty( $field['max_length'] ) && in_array( $type, [ 'text', 'textarea' ], true ) ) {
					$schema['maxLength'] = absint( $field['max_length'] );
				}
				return $schema;
		}
		return [];
	}

	/**
	 * 欄位說明：來源、JetEngine 的說明、寫入格式、存法。
	 *
	 * @param array<string, mixed> $field 欄位設定。
	 * @param string               $box   來源名稱。
	 */
	private static function description( array $field, string $box ): string {
		$desc  = YSJetFields::describe( $field );
		$parts = [ 'JetEngine ' . $box ];
		if ( ! empty( $desc['description'] ) ) {
			$parts[] = (string) $desc['description'];
		}
		if ( ! empty( $desc['input'] ) ) {
			$parts[] = '寫入格式：' . (string) $desc['input'];
		}
		$type = (string) ( $field['type'] ?? '' );
		if ( 'media' === $type || 'gallery' === $type ) {
			$parts[] = '存法 ' . YSJetFields::value_format( $field ) . '（寫入一律給附件 ID；讀到的 {id, url} 也可以原樣送回）';
		}
		if ( in_array( $type, [ 'date', 'datetime-local' ], true ) && YSJetFields::truthy( $field['is_timestamp'] ?? false ) ) {
			$parts[] = '存成時間戳（照網站時區），讀寫都用上面的日期格式';
		}
		if ( 'checkbox' === $type ) {
			$parts[] = YSJetFields::truthy( $field['is_array'] ?? false ) ? '存成選中的 key 陣列' : '存成每個選項 true／false';
		}
		return YSJetFields::cut( implode( '；', $parts ), 600 );
	}

	/**
	 * 錯誤列（登錄的格式）。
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
